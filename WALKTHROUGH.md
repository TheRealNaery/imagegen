# Walkthrough: how Imagegen works and why

This explains every decision in the app, in the order a request meets them. Where
the brief left something open, the choice and its reason are written down here.

## The shape of it

- **Web app** (Laravel 13 + Inertia + Vue 3): pages, the price estimate, holds, the
  webhook endpoint, the admin report.
- **Queue worker**: sends each generation to Pixelforge and retries it safely.
- **Scheduler**: runs the reconciler every minute, which polls Pixelforge for anything
  that has gone quiet.
- **Postgres**: the queue lives here too (the `database` driver), so a job is as
  durable as the row it is about, and there is one fewer service to run.

Everything that changes money or status runs on the server. The browser only shows
what the server worked out.

## 1. Money

**Unit: integer nanodollars** (`$1 = 1,000,000,000`), stored as `bigint`.
Pixelforge prices are exact decimals with nine places (`"0.169080000"`), so a
nanodollar is exactly its smallest step. Integers can't drift the way floats do, and
they add up exactly in SQL `SUM`. The parse is strict: `Money::fromUsd` rejects
anything finer than a nanodollar instead of rounding it quietly.

**One rounding rule.** The user's price is Pixelforge's cost × 1.25, rounded half-up
to the nanodollar (`PricingCalculator::userPrice`). Today's rates make every cost a
multiple of 4 nanodollars, so the 25% is always exact and the rule never actually
rounds; it is there so a future rate can't produce a fraction that each part of
the code rounds differently.

**Display.** Amounts show with 4 decimals (`$0.0864`) and the exact 9-decimal value on
hover. The server sends both strings, so nanodollars never become JavaScript numbers.

## 2. The price before you submit

The brief asks for an estimate before submitting, but the real price depends on
tokens that are only known afterwards. So the form shows a **range**:

| Part             | Known before? | How it is estimated                                                                  |
| ---------------- | ------------- | ------------------------------------------------------------------------------------ |
| Prompt text      | roughly       | `ceil(characters / 4)` tokens, ±15% (Pixelforge's stated variance), rounded outwards |
| Reference images | exactly       | 765 tokens each                                                                      |
| Image output     | exactly       | fixed by size and quality                                                            |
| Reasoning        | a range       | Pixelforge's published min and max for the quality                                   |

Rounding the range outwards matters: the maximum is what gets held from the balance
(section 3), so it must never be too low.

- **Rates come from `GET /v1/pricing`**, not constants, cached for 10 minutes. The last
  good copy is kept, so a short Pixelforge outage doesn't stop new generations. If there
  has never been a copy, generating pauses with a clear message rather than guessing.
- **The estimate is computed in PHP only** (`POST /generations/estimate`, called
  300 ms after the user stops typing). One implementation of the maths means the
  number on the button is the number the server holds.
- Characters are counted as Unicode code points on both sides, so the 4,000-character
  limit counts an emoji as one character in the form and on the server.

## 3. Balances, holds and blocking

- **Hold the maximum at submit.** A generation holds its maximum estimated price while
  it is in flight. **Available = balance − holds.** When it finishes the hold disappears:
  on success the user is charged the **actual** price, on failure nothing.
- **Holds are not rows.** A hold is just "this generation is pending, queued or
  processing", summed from `estimate_max_nanos`. There is nothing to release, so nothing
  can be forgotten.
- **Blocking.** At submit the user row is locked (`SELECT … FOR UPDATE`), the available
  amount is worked out, and the generation is created only if it covers the maximum.
  Two tabs submitting at once queue on that lock, so they can't both spend the same
  dollar. Otherwise the user gets "This could cost up to $X, but you have $Y available",
  and the button is disabled with **Buy credits** next to it.
- **The ledger is append-only.** Every change to a balance is one `credit_transactions`
  row (purchase or charge) with the balance after it, written in the same transaction as
  the cached `users.balance_nanos`, under the same lock. A test checks the balance always
  equals the sum of its ledger.
- **Charged once, enforced twice.** The state machine charges only on the move into
  `succeeded`, and `credit_transactions.generation_id` is `UNIQUE`, so a second charge
  for the same image is impossible even if code gets it wrong.
- **Buy credits** adds a $5, $10 or $25 pack with no payment (the brief asks for a fake
  purchase). New accounts start at $0.00; the reviewer account starts with $10.

**One edge, on purpose.** The charge is the actual price, not capped at the hold. The
hold is worked out from our copy of Pixelforge's price list (cached for 10 minutes),
but Pixelforge fixes a generation's rates only when it creates it, which can be later
if the job waits for a free slot. If Pixelforge raised its rates in that gap, the actual
price could pass the hold and the balance could dip below zero. We charge it anyway,
because Pixelforge bills us the new rate and the rule is cost + 25%; capping it would
quietly sell below cost. The ledger shows the charge, and the next generation is blocked
until credits are added. The other choice, capping the charge at the amount shown, is a
one-line change in the state machine if the business prefers it.

## 4. Sending a generation to Pixelforge

`StartGeneration` creates the row and dispatches `SubmitGenerationToPixelforge`. The
job is queued **after the transaction commits**, so it can never run against a row that
isn't there yet.

**Idempotency.** Every try sends the same body with `Idempotency-Key` = our own ULID.
Pixelforge creates at most one generation per key, however often we ask, and a replay
returns the existing one. Our ULID also goes in `metadata.generation_id`, so a webhook
that arrives before the create response can still find its row.

**What each error means for the user's money** (`SubmissionProblem`):

| Pixelforge says                                  | What we do                                                                          | Charged?                   |
| ------------------------------------------------ | ----------------------------------------------------------------------------------- | -------------------------- |
| 202 Accepted, or a replay                        | Record it through the state machine                                                 | Later, the actual price    |
| `content_policy_violation`, `validation_failed`  | Fail it now, with Pixelforge's reason                                               | No                         |
| `daily_limit_exceeded`                           | Fail it now ("resets at 00:00 UTC")                                                 | No                         |
| `overloaded` (503), `rate_limit_exceeded` (429)  | Retry after `max(Retry-After, 2^try)` seconds, capped at 60; after 5 tries, fail it | No                         |
| `concurrency_limit_exceeded` (429)               | Wait `Retry-After` (5 s) and try again; not counted as a try                        | -                          |
| No answer (timeout, connection reset, other 5xx) | Retry with the **same key**; **never** fail it ourselves                            | Only if Pixelforge made it |

**The rule that protects money:** once a try may have reached Pixelforge without a clear
answer, the generation might exist and be billed. So the job sets a write-ahead flag
(`submit_outcome_unknown`) _before_ sending, and only clears it when Pixelforge answers
definitively. While it is set, the job never marks the generation failed. Failing it
would release the hold while Pixelforge might still bill us. Only Pixelforge's own word
(a replay, a webhook, a poll) ends it. Any answer settles the question: if the
generation exists, a re-send with the same key gets it back as a replay. The one
exception is a hard cap. After 20 tries in all, over more than an hour, with Pixelforge
answering none of them, the reconciler fails it free (section 7). By then Pixelforge is
down, not slow. Even then, if Pixelforge later reports that it made the image, that
report wins and the user is charged (section 5).

**Staying under Pixelforge's limits.** The limits are per _account_: 60 requests a
minute, 3 generations in flight. The worker counts our own queued and processing
generations and waits 5 seconds when there are already 3, instead of spending a request
to be told so. Every call made with the API key shares a 50-a-minute limiter, leaving
headroom under the account's 60. The public pricing call doesn't use the key, so it
sits outside the limiter.

The job is bounded by **time** (30 minutes, `retryUntil`), not a fixed number of tries,
because waiting for a free slot isn't a failure.

## 5. One state machine for every status change

The create response, each webhook and each poll all go through
`GenerationStateMachine::apply`. The rules:

1. **Statuses only move forward:** pending → queued → processing → succeeded or failed.
   Anything else is ignored. A late `generation.processing` after `generation.succeeded`
   does nothing, and so does a slow 202 that arrives after the webhook already finished
   the job.
2. **Final is final.** Succeeded and failed never change, with one exception: a
   failure that was only our own guess (the reconciler giving up on an unanswered
   submission, `provider_unreachable`) gives way if Pixelforge later says the image
   succeeded. Pixelforge has billed us for it then, so the user pays for it. A failure
   Pixelforge itself reported never changes.
3. **The row is locked** for the whole change, so two reports about the same generation
   apply one after the other, never interleaved.
4. **Money moves once**, on the move into a final state.
5. **The cost comes from the generation itself:** its own `usage` × its own `rates`,
   exactly as Pixelforge bills it, not today's price list.

## 6. Webhooks

**Signature.** `Pixelforge-Signature: t=<unix time>,v1=<hex>` where `v1` is
HMAC-SHA256 of `<t>.<raw body>` with the key's `whsec_` secret. We compute it over the
**raw** body (not re-encoded JSON) and compare in constant time (`hash_equals`). Any
`v1` may match, so a secret rotation that sends two still works. Timestamps more than 5
minutes away are rejected, so an old captured request can't be replayed. A bad or
missing signature gets 400 and stores nothing.

**The route is stateless:** no session, cookies or CSRF. The signature is the
authentication.

**Exactly once per event.** In ONE transaction:

1. Insert the event with its `evt_` id as the primary key, using
   `INSERT … ON CONFLICT DO NOTHING`. If nothing was inserted, it is a duplicate:
   answer 200 and stop. This also holds when two deliveries arrive at the same moment.
   The database, not a "check then insert" in PHP, decides which one wins.
2. Find the generation by our ULID in `metadata`, else by Pixelforge's id.
3. Apply it through the state machine (section 5). We go by the **status inside the
   generation object**, not the event's name.
4. Record the outcome (applied, ignored, unmatched, ping).

If anything throws, the whole transaction rolls back, including the event row, and we
answer 500. Pixelforge retries (10 s, 30 s, 2 min, 10 min, 15 min), and nothing is
half-recorded. The work is a few indexed queries, well inside Pixelforge's 10-second
deadline.

## 7. When webhooks don't arrive

Pixelforge says delivery isn't guaranteed. `pixelforge:reconcile` runs every minute
(`withoutOverlapping`):

- It polls `GET /v1/generations/{id}` for queued or processing generations not heard
  from for 45 seconds, oldest first, 20 per run, so polling can't use up the rate limit.
  The result goes through the same state machine.
- It re-sends pending generations idle for 5 minutes. This is safe because it reuses
  the same idempotency key.
- After 20 tries in all it fails a generation free (`provider_unreachable`). Each
  resend reuses the key, so if Pixelforge had made the image, any one of those tries
  would have got it back as a replay. If a success still arrives later, it overrides
  the give-up (section 5).
- One generation it can't apply (say, a success with no usage) is logged and moved to
  the back of the line. It can't stop the other polls or the resends.

So the app reaches the right state with webhooks, without them, or with both, and both
together can't charge twice.

## 8. Live status in the browser

While anything is in flight, the Generate page reloads only its `generations` and
`credits` props every 2.5 seconds (Inertia `usePoll`, a partial reload). It stops when
nothing is in flight. No websocket server to run, which is the simplest thing that is
live enough for jobs that take 5 to 30 seconds.

## 9. The admin report

The brief asks for credit spend, provider cost and profit per day and per user, with
provider costs that match `GET /v1/usage`.

- **Days are UTC and follow the day Pixelforge completed the image**, because that is
  the day `/v1/usage` bills it on. An image created at 23:59 and finished at 00:01 lands
  on the second day, here and there.
- **The charge goes in the same bucket as its cost**, so each day's profit is the
  margin on that day's images.
- **Each day is compared with `/v1/usage`** to the nanodollar, plus all four token
  totals. There is no tolerance, because both sides are exact. The page shows
  "Matches", or exactly how far off a day is.
- **In-flight images are flagged.** Pixelforge may bill an image a moment before its
  webhook reaches us, so today can differ for a minute. The report says how many are
  still in flight.
- **One API key per environment.** `/v1/usage` reports per key, so the deployed app
  has its own key and its numbers can match exactly. A local test on the same key would
  show up as a difference.
- `php artisan pixelforge:usage-check` prints the same comparison and ends with
  `ALL DAYS MATCH`, or names the days that differ and exits non-zero.

Only admins (`users.is_admin`) can open it; everyone else gets 403.

## 10. Security

- Accounts come from the starter kit (Fortify). **A new account must confirm its
  email**: sign-up emails a link, and the app opens only once it is clicked
  (`verified` on every app route in `routes/web.php`). Until then its pages send the
  person to "check your email", which says where the link went and links to Profile
  to fix a mistyped address, and the Generate page's own JSON requests answer 403.
  Changing the email sends a link to the new address, and the app waits for it again.
- **Email** goes through SMTP2GO, from `imagegen@aplikasi.cc`. The confirmation and
  password reset emails are queued on the worker (`App\Notifications\*Queued`, 3 tries),
  so a slow or unreachable mail server never holds up or breaks sign-up. The mail
  account is shared with other apps on the same host, so the forms that send mail
  are limited: Forgot password to 5 emails an hour per network and 3 per address,
  confirmation emails to 5 an hour per account, and opening confirmation links to 6 a
  minute, each counted apart. Fortify's Forgot password route has no limit and no
  setting for one, so `FortifyServiceProvider::configureForgotPassword` adds it once
  the routes load; the route cache built at each container start carries it too.
- **Forgot password doesn't say who has an account.** Fortify's own answer did: "We
  can't find a user with that email address" for an unknown one, "Please wait before
  retrying" for a real one asked twice in a minute, and a real one took about 0.2 s
  longer, because making the link hashes a token with bcrypt. The same hook now points
  the route at `Auth\PasswordResetLinkController`, which queues
  `SendPasswordResetLink` and answers every valid address with the same sentence at
  once; the worker looks the account up afterwards and sends nothing for an unknown
  one. The address is encrypted while it waits in the queue. Sign-up still says when
  an address is taken, as almost every site does; hiding that too would mean emailing
  the owner instead of answering, which is out of scope here.
- Each user sees only their own generations and ledger.
- **Errors look like the app.** Inertia shows any response that isn't an Inertia page
  raw in a pop-up, so a rate limit or a forbidden page used to appear as Laravel's bare
  error page. A form that hits a rate limit (429) or an expired session (419) now
  stays on its page with a message saying when to try again (in minutes when the
  wait is long, as after Forgot password's hourly limit). 403, 404 and 429 pages
  (and 500 and 503 in production) render an app-styled Error page, and webhooks and
  other JSON callers keep JSON errors (`AppServiceProvider::configureErrorPages`).
  An uploaded image's link that has expired, or was copied short, is a 403 too, but
  its page says "This link has expired" and how to get a new one, not that the page is
  for admins.
  A signed-in user sees the error inside the app, with the sidebar; a fallback route
  makes unknown addresses load the session too. Sign-up always lands on Generate
  (`App\Http\Responses\RegisterResponse`), never on a page the visitor tried while
  signed out, such as the admin-only report.
- **Deleting an account keeps its billing records.** Pixelforge still bills for what
  it made, including images in flight when the account went, so the report must keep
  seeing them. The account is anonymised instead: name, email, password, two-factor
  and passkeys are wiped, it can't sign in, and the email is free to register again.
  An account with no generations or purchases is simply deleted. The foreign keys
  refuse to delete billing rows, so this can't be undone by accident.
- Rate limits per user: 20 generations, 120 estimates and 10 credit purchases a minute.
  Each limit has its own name. Laravel's unnamed limits share one count per user, so
  the estimates sent while typing a prompt used to use up Generate's 20.
- Sign-up is open to anyone with an inbox, so each network (IP address) can make 5
  accounts an hour and 10 a day. Enough for an office of reviewers; not enough to farm
  accounts or to send confirmation emails in bulk.
- CSRF on every web form; the webhook proves itself with its signature instead.
- Inputs are validated at the edge: prompt up to 4,000 characters; size and quality
  from fixed lists; up to 4 reference URLs, http(s) only.
- Secrets come from the environment and never enter git or the image. The deploy reads
  them from CapRover's env.
- Behind CapRover's nginx, only its network range is trusted for `X-Forwarded-*`, so a
  client can't pick its own IP to dodge the rate limits.

## 11. Deploying

CapRover on a shared host, four apps: the web app, the worker and the scheduler come
from one image, plus their own Postgres. Each one has a memory limit. Caches are built
at boot, not at build time, so env changes take effect. Migrations run on the web app
only. Details and commands: [deploy/CAPROVER.md](deploy/CAPROVER.md).

## 12. How it is tested

Pest on Postgres (the same database as production, because the code relies on
`ON CONFLICT`, row locks and `FILTER`). Pixelforge is faked with the payloads from its
docs, and any request that isn't faked fails the test. The money tests use the docs'
own worked examples: the usage day of `0.169080000`, and the maximum of `0.373875000`,
which becomes `0.467343750` for the user.

For each guard that protects money, the guard was switched off once to check that its
test fails, then restored. That covered the ×1.25, the forward-only status rule, the
signature's timestamp check, the unknown-outcome rule and the report's completion-day
bucket.

## 13. What I left out, and what I'd do next

- **Images aren't stored.** Pixelforge's URLs expire after 24 hours and the brief says
  that is fine; history shows "image expired" after that. Next: copy them to object
  storage on success.
- **Polling, not websockets.** Fine at this scale. Next: Reverb, pushing a status event
  from the state machine.
- **Fake purchases.** Next: Stripe Checkout, crediting the ledger from its webhook with
  the same exactly-once pattern as section 6.
- **Holds are summed live.** That is cheap at this size. A busy service would keep a
  held amount on the user row, updated under the same lock.
- **One worker.** The account allows only 3 generations in flight anyway; more workers
  would only wait for slots. Scaling out is still safe: the submit job holds a lock per
  generation (`WithoutOverlapping`), so a resend can never race the first try.

## 14. Beyond the brief: uploading a reference image

The brief asks for "optional reference image URLs", and URLs are what Pixelforge's API
takes. I built URL fields first, as asked. Testing it as a user, the gap was plain:
most people have the image on their phone or laptop, not at a public address, so a URL
field sends them off to host it somewhere first. So the form also takes an upload. It
sits beside the URL field without changing it, and it can be switched off or removed
in a few minutes.

**How it works.**

- The server turns the upload into an https link and puts it in the same list as
  pasted URLs. Pricing (765 tokens per image), holds and the request to Pixelforge
  treat it exactly like a pasted URL. Nothing in the money path changed.
- Each image is decoded and re-saved as WebP, at most 2048 pixels a side. Only the
  pixels survive: EXIF, GPS and anything hidden in the file are dropped. A phone photo
  is turned the right way up first, because the EXIF that says which way is up goes too.
- JPG, PNG and WebP are accepted, up to 5 MB and 4096 pixels a side. The size is read
  from the file header before decoding, so a huge image never reaches memory; the
  largest allowed image peaked at 112 MB of PHP's 256 MB. SVG is refused: it can carry
  scripts.
- The link is a Laravel temporary signed URL that works for 24 hours, as long as
  Pixelforge's own image links. Anyone holding it can open the image, as a provider
  fetching references would. A changed or expired link answers 403. The image is
  served as `image/webp` with `nosniff`, private caching and `noindex`.
- The link is made once, at upload, and stored as the reference. A retry must send
  Pixelforge the same body under the same Idempotency-Key (section 4), so a link is
  never signed again, and only the form checks that it still works: an expired upload
  shows an error on its field before anything is held. A resend after the image is gone
  sends the same link, which is what Pixelforge expects.
- Images are stored in Postgres, not on disk, because the web container has no lasting
  disk here, so they survive deploys. Laravel's `model:prune` deletes them hourly, an
  hour after their links expire, and closing an account deletes that user's uploads at
  once. A database backup taken in that day still holds them until the backup itself
  is deleted, and links appear in proxy access logs, though they stop working after
  24 hours.
- Limits against abuse: 20 uploads a minute, and 30 images or 20 MB a day, for each
  user; 1 GB stored in total; and requests over 8 MB refused before PHP reads them. Decoding the largest
  image takes about 112 MB for half a second, so only one image decodes at a time
  across the app: parallel uploads queue for a few seconds instead of adding up past the
  container's 512 MB. The image link is limited to 60 requests a minute per visitor,
  and its signature is checked before the image is read.
- Sign-up is open, so the 1 GB cap must not be within reach of one person making
  accounts. Each account gets 20 MB a day, so filling it takes 50 accounts, and one
  network (IP address) can make only 5 accounts an hour and 10 a day. Filling the cap
  would take five networks working for a day; if it happens, uploads pause, pasted URLs
  keep working, and the cap logs a warning.

Pixelforge's docs say it doesn't download reference images, so in this demo only the
user's own browser opens the link, for the thumbnail. With a provider that does fetch
them, the same links work unchanged. In production I would keep the files in object
storage (S3 or R2) and use its presigned URLs; nothing else would change.

The same check as section 12 was run on the new guards: removing the signature check,
pruning too early, skipping the account clean-up, skipping the expiry check, or
dropping the per-account budget each made its test fail.

**Switching it off.** Set `REFERENCE_UPLOADS=false` and restart. The upload button
disappears, the upload routes answer 404, and pasted URLs work as before.

**Removing it.** Delete `app/References/`, `ReferenceUploadController`,
`StoreReferenceUploadRequest`, the `ReferenceUpload` model and factory,
`ReferenceUploader.vue`, `tests/Feature/References/` and `tests/Fixtures/Images.php`.
Then remove the two `references` routes, the prune line in `routes/console.php`, the
`after()` check in `StoreGenerationRequest` and the `referenceUploads()` lines in
`User`, and roll back the `create_reference_uploads_table` migration. `gd` and `exif`
can then leave the Dockerfile.
