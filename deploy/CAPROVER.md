# Deploying Imagegen on CapRover

Imagegen runs on a shared CapRover host as four apps: three built from this repo's
one image, and its own Postgres.

| App                  | Image                        | Memory cap | Job                                                                       |
| -------------------- | ---------------------------- | ---------- | ------------------------------------------------------------------------- |
| `imagegen`           | built (`captain-definition`) | 512 MB     | nginx + php-fpm on :8080, migrates on boot, serves `imagegen.aplikasi.cc` |
| `imagegen-worker`    | built                        | 256 MB     | `php artisan queue:work`: submits generations to Pixelforge, sends email  |
| `imagegen-scheduler` | built                        | 192 MB     | `php artisan schedule:work`: the reconciler, every minute                 |
| `imagegen-db`        | `postgres:17-alpine`         | 384 MB     | its own volume, no host ports                                             |

- `*.aplikasi.cc` resolves to the host at any depth and certbot issues the
  certificate, so no DNS work is needed.
- Secrets live in a launch folder outside the repo (directory 700, files 600),
  never in git or chat: `APP_KEY`, the database password, the
  deployed Pixelforge key and its webhook signing secret, the reviewer password.
- CapRover 1.14 names each swarm service after its app (`imagegen-db`, not the
  older `srv-captain--imagegen-db`), and that name is also its hostname on
  `captain-overlay-network`, so `DB_HOST=imagegen-db`.
- Pick a container by its swarm service label, exactly:
  `docker ps -q --filter status=running --filter label=com.docker.swarm.service.name=imagegen`.
  Never `--filter name=`, which also matches `imagegen-worker`, `imagegen-db`, ...
- `docker exec` runs as root, the app as `www-data`. Run artisan as
  `docker exec -u www-data`, or root-owned cache files break the web process.

## Why it is built this way

1. **A real image build.** `vendor/` and `public/build` are gitignored, so a
   bind-mounted checkout would 500 on every page ("Unable to locate file in Vite
   manifest").
2. **The asset stage has PHP.** The Wayfinder Vite plugin runs
   `php artisan wayfinder:generate` to write the typed route helpers the pages
   import, so Node alone cannot build the front end.
3. **Each app builds from the same `captain-definition`.** CapRover always pulls
   an explicit `imageName`, and there is no registry behind the web app's tag. An
   identical Dockerfile and context reuses every layer, so the extra builds are
   cheap.
4. **`config:cache` runs at boot** (`docker/entrypoint.d/55-app-optimize.sh`), not
   at build time, or env changes would never apply.
5. **Migrations run on the web app only** (`MIGRATE_ON_BOOT=false` on the worker
   and scheduler); the migrator takes no lock, so three apps would race.
6. **Every app declares a memory limit.** The host is a single-node swarm with no
   swap and committed memory above physical RAM.

## Service Update Overrides

CapRover has no memory field; each limit goes in the app's override, and an
override replaces rather than merges, so `Args`, `Healthcheck`, the limit and the
`Networks` list go in ONE object. Copy each block whole: an override pasted
without its `Networks` list puts that app back on the shared overlay only.

Since 2026-12-16 imagegen has its own overlay network, `imagegen-net`, like every
product on this host (the shared `captain-overlay-network` is one /24 and ran out
of addresses). The web app is on both networks, so `captain-nginx` still reaches
it; the database, worker and scheduler are on `imagegen-net` only. `DB_HOST=imagegen-db`
resolves on `imagegen-net` as before. A new app here gets the same from day one.

`imagegen`:

```json
{
    "TaskTemplate": {
        "Resources": { "Limits": { "MemoryBytes": 536870912 } },
        "Networks": [
            {
                "Target": "captain-overlay-network",
                "Aliases": ["srv-captain--imagegen"]
            },
            { "Target": "imagegen-net", "Aliases": ["srv-captain--imagegen"] }
        ]
    }
}
```

`imagegen-worker` (no HTTP server, so the image's healthcheck is turned off):

```json
{
    "TaskTemplate": {
        "ContainerSpec": {
            "Args": [
                "php",
                "artisan",
                "queue:work",
                "--sleep=1",
                "--max-time=3600"
            ],
            "Healthcheck": { "Test": ["NONE"] }
        },
        "Resources": { "Limits": { "MemoryBytes": 268435456 } },
        "Networks": [
            {
                "Target": "imagegen-net",
                "Aliases": ["srv-captain--imagegen-worker"]
            }
        ]
    }
}
```

`imagegen-scheduler`:

```json
{
    "TaskTemplate": {
        "ContainerSpec": {
            "Args": ["php", "artisan", "schedule:work"],
            "Healthcheck": { "Test": ["NONE"] }
        },
        "Resources": { "Limits": { "MemoryBytes": 201326592 } },
        "Networks": [
            {
                "Target": "imagegen-net",
                "Aliases": ["srv-captain--imagegen-scheduler"]
            }
        ]
    }
}
```

`imagegen-db` (its image is pinned to the digest it runs,
`postgres@sha256:69bacad2d537e24ac7f3e54cf875c3f0c2e8a985a40db3f63d27ab777748cd67`,
Postgres 17.12, so a restart cannot pull a newer `17-alpine` build):

```json
{
    "TaskTemplate": {
        "Resources": { "Limits": { "MemoryBytes": 402653184 } },
        "Networks": [
            {
                "Target": "imagegen-net",
                "Aliases": ["srv-captain--imagegen-db"]
            }
        ]
    }
}
```

## Environment

`imagegen-db`: `POSTGRES_DB=imagegen`, `POSTGRES_USER=imagegen`,
`POSTGRES_PASSWORD` (from the launch folder), and a persistent volume
`imagegen-db-data` at `/var/lib/postgresql/data`.

The same values on **all three** built apps (CapRover env values are literal):

```
APP_NAME=Imagegen
APP_KEY=<from the launch folder>
APP_URL=https://imagegen.aplikasi.cc
APP_ENV=production
APP_DEBUG=false
LOG_CHANNEL=stderr
LOG_LEVEL=info
TRUSTED_PROXIES=10.0.1.0/24
SESSION_SECURE_COOKIE=true
DB_CONNECTION=pgsql
DB_HOST=imagegen-db
DB_PORT=5432
DB_DATABASE=imagegen
DB_USERNAME=imagegen
DB_PASSWORD=<from the launch folder>
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
PIXELFORGE_API_KEY=<the DEPLOYED key>
PIXELFORGE_WEBHOOK_SECRET=<the deployed key's whsec_ secret>
```

plus `MIGRATE_ON_BOOT=false` on the worker and scheduler.

Email (sign-up confirmation and password reset) on `imagegen` and `imagegen-worker`.
The web app queues each email and the worker sends it, so both need these; the
scheduler sends none:

```
MAIL_MAILER=smtp
MAIL_HOST=mail.smtp2go.com
MAIL_PORT=2525
MAIL_USERNAME=<SMTP2GO username, from the launch folder>
MAIL_PASSWORD=<SMTP2GO password, from the launch folder>
MAIL_FROM_ADDRESS=imagegen@aplikasi.cc
MAIL_FROM_NAME=Imagegen
```

Changing env values through the CLI (`caprover api -t /user/apps/appDefinitions/update`)
replaces the app's whole definition: send back the full definition you fetched, with
only `envVars` changed, or the override (networks, memory cap) is lost.

`TRUSTED_PROXIES` is `captain-overlay-network`'s subnet (`docker network inspect
captain-overlay-network`), which captain-nginx proxies from. Trusting only that
range keeps URLs https and stops a client from choosing its own IP with a forged
`X-Forwarded-For`.

## First deploy

1. Log the CLI in to your CapRover dashboard with `caprover login`.
2. Create `imagegen-db` (one-click Postgres, or an app with image
   `postgres:17-alpine`, the env and volume above, no published ports) and its
   override.
3. Create `imagegen`, `imagegen-worker` and `imagegen-scheduler`, each with
   "Has persistent data" off, the env above and its override. `imagegen`:
   container HTTP port 8080, domain `imagegen.aplikasi.cc`.
4. Deploy each from the repo root (CapRover builds one app at a time; a `429
   Another operation still in progress` means wait about a minute and retry):

    ```bash
    caprover deploy -n <machine> -a imagegen -b main
    caprover deploy -n <machine> -a imagegen-worker -b main
    caprover deploy -n <machine> -a imagegen-scheduler -b main
    ```

5. Enable HTTPS for `imagegen`, and only after the certificate issues, turn on
   "Force HTTPS". That update restarts the service, so a moment of `0/1` is normal.
6. Create the reviewer account (an admin with $10 of test credits). The password
   is read from stdin, never from the command line:

    ```bash
    C=$(docker ps -q --filter status=running --filter label=com.docker.swarm.service.name=imagegen | head -1)
    docker exec -i -u www-data "$C" php artisan imagegen:reviewer <email> --password-stdin < reviewer-password
    ```

7. In the Pixelforge dashboard, set the deployed key's webhook URL to
   `https://imagegen.aplikasi.cc/webhooks/pixelforge` and copy its signing
   secret into `PIXELFORGE_WEBHOOK_SECRET` on all three apps.

## Checks after a deploy

Deploy `imagegen-worker` before `imagegen` when a change adds a queued job or email:
otherwise the old worker picks up jobs it has no class for, and they fail.

```bash
curl -sI https://imagegen.aplikasi.cc/up                      # 200
docker exec -u www-data "$C" php artisan route:list --name=password.email -v  # shows throttle:password-reset-emails
docker exec -u www-data "$C" php artisan queue:failed                         # no failed jobs
docker exec -u www-data "$C" php artisan pixelforge:usage-check  # ALL DAYS MATCH
docker exec -u www-data "$C" php artisan tinker --execute \
  'dump(App\Models\WebhookEvent::query()->selectRaw("type, outcome, count(*)")->groupBy("type","outcome")->get()->toArray());'
```

## Backup and restore

The only data is this app's own database. Before any deploy that carries a
migration once reviewers have used it: dry run, backup compressed on the server,
check the tail, and keep the restore command ready.

```bash
docker exec -u www-data "$C" php artisan migrate --pretend           # expect only the new migration's SQL
DB=$(docker ps -q --filter status=running --filter label=com.docker.swarm.service.name=imagegen-db | head -1)
ssh <host> "docker exec $DB pg_dump -U imagegen imagegen | gzip" > imagegen-$(date +%Y%m%d-%H%M).sql.gz
gunzip -c imagegen-*.sql.gz | tail -3 | grep 'PostgreSQL database dump complete'
# restore: gunzip -c <file> | ssh <host> "docker exec -i $DB psql -U imagegen imagegen"
```

## Rollback

Redeploy the previous commit: `caprover deploy -a imagegen -c <sha>` (and the
worker and scheduler), then restore the backup if a migration changed data.
