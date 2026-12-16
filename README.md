# Imagegen

An image generator on top of [Pixelforge](https://pixelforge.promptedit.dev/docs),
built for PromptEdit's Senior Product Engineer take-home. Users write a prompt, see
the price range before they submit, and watch the image arrive. They pay
Pixelforge's exact cost plus 25%, and failed images are free.

Laravel 13, Vue 3, Inertia, Tailwind and Postgres, with a queue worker and a
scheduler. Both stretch goals are built: the admin report (checked against
`GET /v1/usage`) and credit balances with **Buy credits** that block generating
when a user can't afford it.

**Live:** https://imagegen.aplikasi.cc

**Design decisions in plain English:** [WALKTHROUGH.md](WALKTHROUGH.md).
**How it is deployed:** [deploy/CAPROVER.md](deploy/CAPROVER.md).

## Trying it as a reviewer

1. **Sign in** with the reviewer account from the application form. It is an admin,
   so it also sees the **Report** page. It has about $9.80 of test credits left
   after six example images, one for each test keyword below, so the history and
   the report already show successes, free failures and a matching day.
   You can also register your own account with a real email address. Imagegen
   emails you a link to confirm it (check spam if it doesn't arrive in a minute),
   and the app opens once you click it. The account starts at $0.00: use
   **Credits → Add test credits**, a fake checkout that takes no payment.
   **Forgot password** on the sign-in page emails a reset link the same way. It
   gives every address the same answer, so it can't be used to find out who has
   an account here.
2. **Generate.** As you type, the right-hand panel shows the cheapest and dearest
   price, with the tokens and rates behind it. The button says the most it can
   cost. That maximum is held from your balance until the image finishes; then you
   are charged the actual amount and the rest is released.
   **Reference images** take pasted URLs, as the brief asks, or an **upload**. Uploads
   go beyond the brief; [WALKTHROUGH section 14](WALKTHROUGH.md#14-beyond-the-brief-uploading-a-reference-image)
   says why, and how to switch them off.
3. **Watch it live.** The page refreshes itself every 2.5 seconds while anything is
   in flight, and stops when nothing is.
4. **Try Pixelforge's test keywords** in a prompt:

    | Put this in the prompt | What should happen here                                                                                   |
    | ---------------------- | --------------------------------------------------------------------------------------------------------- |
    | `[fail]`               | Accepted, then fails. Shown as failed, **not charged**, hold released.                                    |
    | `[slow]`               | Takes longer; the status stays live until it finishes.                                                    |
    | `[duplicate]`          | Webhooks delivered twice. Recorded once, charged once.                                                    |
    | `[blocked]`            | Refused for content policy. Failed straight away, not charged.                                            |
    | `[overloaded]`         | Pixelforge answers 503. Retried with backoff using the same idempotency key, then succeeds or fails free. |
    | `[succeed]`            | Never fails at random.                                                                                    |

5. **Check the money.** **Report** (admins only) shows, per UTC day and per user,
   what users were charged, what Pixelforge charged us, and the profit. Each day's
   provider cost is set against `GET /v1/usage` and marked **Matches** only when it
   is identical to the nanodollar and every token total agrees. Hover any amount to
   see its exact nine-decimal value.

The same check runs from the command line on the server, ending with
`ALL DAYS MATCH` or the days that differ:

```bash
php artisan pixelforge:usage-check            # the last 30 days
php artisan pixelforge:usage-check 2026-12-01 2026-12-15
```

## Where the important code is

| Concern                                                     | Code                                                                                       |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| Exact money (integer nanodollars) and the one rounding rule | `app/Support/Money.php`, `app/Pricing/PricingCalculator.php`                               |
| Price estimate before submit                                | `PricingCalculator::estimate`, `GenerationController::estimate`                            |
| Holds and blocking when a user can't afford it              | `app/Generations/StartGeneration.php`, `app/Credits/CreditLedger.php`                      |
| Submitting with retries, backoff and idempotency            | `app/Jobs/SubmitGenerationToPixelforge.php`, `app/Generations/SubmissionProblem.php`       |
| One place every status change goes through                  | `app/Generations/GenerationStateMachine.php`                                               |
| Webhook signature check                                     | `app/Pixelforge/WebhookSignature.php`, `app/Http/Middleware/VerifyPixelforgeSignature.php` |
| Duplicate and out-of-order webhooks                         | `app/Pixelforge/WebhookProcessor.php`                                                      |
| Polling when webhooks don't arrive                          | `app/Console/Commands/ReconcileGenerations.php`                                            |
| Admin report and the usage check                            | `app/Reports/`, `app/Console/Commands/CheckUsage.php`                                      |
| Reference image uploads (beyond the brief)                  | `app/References/`, `app/Http/Controllers/ReferenceUploadController.php`                    |

## Running it locally

Requirements: PHP 8.4 with `pdo_pgsql` and `bcmath`, Composer, Node 22, Postgres.

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
createdb imagegen && createdb imagegen_test
php artisan migrate
npm run build
```

Set `PIXELFORGE_API_KEY` in `.env` to a key made for local use (one key per
environment, so the deployed app's numbers match its own `/v1/usage`). Webhooks
need a public URL, so either point the key's webhook URL at a tunnel
(`ngrok http 8000`, then `https://<tunnel>/webhooks/pixelforge`) and set
`PIXELFORGE_WEBHOOK_SECRET`, or skip webhooks: the reconciler polls anything that
goes quiet for 45 seconds.

Run the three processes:

```bash
php artisan serve
php artisan queue:work
php artisan schedule:work
```

Create an admin with starting credits (the password is asked for, hidden):

```bash
php artisan imagegen:reviewer you@example.com
```

## Tests

```bash
php artisan test                 # Pest, against the imagegen_test Postgres database
vendor/bin/pint --test           # code style
vendor/bin/phpstan analyse       # Larastan, level 7
npm run check && npm run types:check
```

The tests never call Pixelforge: every request is faked with the documented
payloads, and stray requests fail the test.
