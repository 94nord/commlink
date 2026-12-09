# Developer guide

Every command you need to run, test, and operate Commlink locally. The
architecture behind these commands is in [CLAUDE.md](../CLAUDE.md); the
product decisions are in [product.md](product.md).

Three surfaces, three toolchains:

| Surface     | Runs where | Toolchain            |
|-------------|------------|----------------------|
| `server/`   | Docker     | PHP 8.2+ / Composer / Artisan |
| `web/`      | Docker (dev server) | Node / npm / Vite    |
| `app/`      | Host       | Node / npm / Expo    |
| `devtools/` | Host       | Node / npm / Vite    |

---

## 1. First-time setup

Prerequisites on the host: Docker, Node 24+, PHP 8.2+, Composer, `mkcert`.
(`make unit` and `vendor/bin/pint` run PHP on the host, not in the container.)

```bash
# 1. Environment files — copy, then fill in the placeholders.
cp .env.example .env                 # Compose-level vars only (DB name/user/password, ports)
cp server/.env.example server/.env   # Laravel runtime config
cp web/.env.example web/.env         # VITE_API_URL + VITE_REVERB_*
cp app/.env.example app/.env         # EXPO_PUBLIC_API_URL
```

```bash
# 2. PHP dependencies. NOT covered by `make install` — the dev stack mounts
#    ./server over the image's /var/www/html, so vendor/ must exist on the host.
cd server && composer install
```

```bash
# 3. JS dependencies + Playwright browser + app/ deps.
make install
```

```bash
# 4. App key and Reverb credentials (writes into server/.env).
cd server && php artisan key:generate && php artisan reverb:install
```

Copy the generated `REVERB_APP_KEY` into `web/.env` as `VITE_REVERB_KEY` —
they must match or the browser's WebSocket handshake fails and the inbox
silently falls back to polling.

```bash
# 5. Start the stack (also generates the locally-trusted TLS cert via mkcert).
make dev
```

```bash
# 6. Create the MinIO bucket named in server/.env's AWS_BUCKET.
open http://localhost:9001   # login: AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY
```

```bash
# 7. Seed the first corporation + admin user from server/.env's SEED_* vars.
docker compose exec app-dev php artisan db:seed
```

Log in at http://localhost:5173 with `SEED_USER_EMAIL` / `SEED_USER_PASSWORD`.

---

## 2. Daily loop

```bash
make dev
```

```bash
make stop
```

| Surface              | URL                       |
|----------------------|---------------------------|
| Web app (Vite)       | http://localhost:5173     |
| API (HTTPS)          | https://localhost:8443    |
| API (HTTP)           | http://localhost:8080     |
| Mailpit (caught mail)| http://localhost:8025     |
| MinIO console        | http://localhost:9001     |
| Reverb (WebSocket)   | ws://localhost:8090       |
| PostgreSQL           | `localhost:5432`          |
| Devtools simulator   | http://localhost:5174     |

Every port is overridable in the root `.env` — `DEV_HTTPS_PORT`,
`DEV_HTTP_PORT`, `DEV_DB_PORT`, `DEV_MINIO_PORT`, `DEV_MINIO_CONSOLE_PORT`,
`DEV_MAILPIT_PORT`, `DEV_REVERB_PORT`.

`server/` and `web/` are live-mounted: PHP changes and Vite HMR apply without
a rebuild. Rebuild only when a `Dockerfile`, `composer.json`, or
`web/package.json` changes.

---

## 3. Make targets

| Command            | What it does                                                     |
|--------------------|------------------------------------------------------------------|
| `make install`     | `web/` + root + `app/` npm deps, plus the Playwright Chromium browser |
| `make dev`         | Dev stack up (builds images, generates dev TLS certs)             |
| `make stop`        | Dev stack down                                                    |
| `make build`       | `web/` production build                                           |
| `make unit`        | PHPUnit on SQLite in-memory — fast, no containers                 |
| `make test`        | Full E2E cycle: test stack (Docker-built) → Playwright → teardown |
| `make test-ui`     | Playwright UI mode; leaves the test stack running                 |
| `make app-install` | `app/` npm deps                                                   |
| `make app-dev`     | Expo dev server for `app/` (host, not Docker)                     |
| `make app-test`    | `app/` E2E: test stack → seed → Release build → Maestro → teardown |
| `make devtools`    | Dev inbound simulator on :5174 (host; needs `make dev`)           |
| `make certs`       | Generate the mkcert dev certificate (implied by `make dev`)       |
| `make boost`       | Regenerate Laravel Boost guidelines/skills and relink them        |

**Do not run `make unit`, `make test`, or `make app-test` casually** —
`make test` rebuilds Docker images and takes minutes; `make app-test` builds
the iOS app in Release and takes longer.

---

## 4. Docker / Compose

Three profiles: `dev`, `test`, `prod`. Everything below is scoped to a
profile — a bare `docker compose up` starts nothing.

```bash
docker compose --profile dev up -d --build
```

```bash
docker compose --profile dev down
```

```bash
docker compose --profile dev ps
```

```bash
docker compose --profile dev logs -f app-dev
```

```bash
docker compose exec app-dev sh
```

Dev services: `app-dev` (PHP-FPM), `api-dev` (nginx gateway), `web-dev`
(Vite), `db`, `minio`, `mailpit`, `reverb-dev`, `scheduler-dev`.
Test services: `app-test`, `api-test`, `web-test`, `db-test`, `mailpit-test`.

Rebuild one service after a Dockerfile or dependency change:

```bash
docker compose --profile dev up -d --build app-dev
```

Restart a single service (e.g. after editing `server/.env`, which is read at
boot):

```bash
docker compose restart app-dev reverb-dev scheduler-dev
```

Reinstall `web/` node modules inside the container (they live in the
`web-node-modules` volume, shadowing the host's):

```bash
docker compose --profile dev down && docker volume rm commlink_web-node-modules && make dev
```

Wipe the dev database volume and start clean (**destroys local data**):

```bash
docker compose --profile dev down -v
```

Tear the test stack down if a run left it up:

```bash
docker compose --profile test down -v
```

---

## 5. Artisan

Always inside the dev container, so it uses the container's PostgreSQL, MinIO,
and Mailpit rather than whatever the host can reach:

```bash
docker compose exec app-dev php artisan <command>
```

Common ones:

```bash
docker compose exec app-dev php artisan migrate
```

```bash
docker compose exec app-dev php artisan migrate:fresh --seed
```

```bash
docker compose exec app-dev php artisan tinker
```

```bash
docker compose exec app-dev php artisan queue:work
```

```bash
docker compose exec app-dev php artisan pail
```

```bash
docker compose exec app-dev php artisan make:migration create_widgets_table
```

Config is cleared on every dev boot (`entrypoint-dev.sh`), so `config:cache`
is never needed locally. Editing `server/.env` still requires a container
restart — Laravel reads it once at boot.

---

## 6. Provisioning a firm

There is no self-serve signup (D3). Everything is a console command.

Create a corporation with its first admin user:

```bash
docker compose exec app-dev php artisan app:create-corporation --corporation="Acme VVS" --name="Anna" --email=anna@acme.dk
```

Omit `--password` and it prompts. Omit any option and it prompts for that one.

Attach an address the firm is reachable at (buy the number in the Twilio
console first):

```bash
docker compose exec app-dev php artisan app:attach-address --corporation="Acme VVS" --type=phone --address=+4520123456 --primary
```

Email addresses need DNS proof, which doesn't exist yet — `--verified` stamps
it by hand so the channel reads as available in dev:

```bash
docker compose exec app-dev php artisan app:attach-address --corporation="Acme VVS" --type=email --address=kontakt@acme.dk --primary --verified
```

Give an address up:

```bash
docker compose exec app-dev php artisan app:detach-address --corporation="Acme VVS" --type=phone --address=+4520123456
```

Switch a module on or off (`sms` or `email`; disabling freezes the channel but
keeps history):

```bash
docker compose exec app-dev php artisan app:enable-module --corporation="Acme VVS" --module=sms
```

```bash
docker compose exec app-dev php artisan app:disable-module --corporation="Acme VVS" --module=email
```

A firm needs **both** an attached primary address *and* the matching module
enabled before the inbox will send on that channel.

---

## 7. Faking inbound traffic

Nothing in dev touches a real phone or mailbox: `SMS_TRANSPORT=log` and
`EMAIL_TRANSPORT=log` are the defaults, and outbound mail lands in Mailpit.

The simulator UI — pick a firm address, type a message, attach photos:

```bash
make devtools
```

It needs `make dev` running and posts to `routes/dev.php` (`_dev/*`, local
environment only). Open http://localhost:5174.

By hand, if you'd rather curl:

```bash
curl -X POST http://localhost:8080/_dev/inbound-sms -F to=+4533221100 -F from=+4520123456 -F body="Hej, kan I komme i morgen?"
```

Watch what an outbound reply would have put on the wire:

```bash
docker compose exec app-dev php artisan pail
```

---

## 8. Testing

**PHPUnit** — the tight loop. SQLite in-memory, no containers, runs on the
host:

```bash
make unit
```

```bash
cd server && php artisan test --filter=CustomerControllerTest
```

```bash
cd server && php artisan test tests/Feature/Inbox
```

**Playwright** — a real browser against the containerized test stack (SPA on
:9081, API on :9080). `make test` brings the stack up, runs, and tears it
down:

```bash
make test
```

```bash
make test-ui
```

Narrower runs, against a stack Playwright will start and reuse:

```bash
npx playwright test tests/e2e/inbox.spec.ts
```

```bash
npx playwright test --grep "link a customer"
```

```bash
npx playwright test --headed --debug
```

Backend state comes from test-only HTTP endpoints (`/_test/reset`,
`/_test/seed` in `server/routes/testing.php`), and auth is established once in
`tests/e2e/auth.setup.ts` and reused from stored session state. The test
database is fresh-migrated on every boot of the stack.

**Maestro** — `app/` on the iOS Simulator, against the same test stack's API:

```bash
make app-test
```

```bash
make app-test SIMULATOR="iPhone 16 Pro"
```

One-time per machine, before the first run:

```bash
brew tap mobile-dev-inc/tap && brew install mobile-dev-inc/tap/maestro
```

```bash
cd app && npx expo prebuild --clean --platform ios
```

`export JAVA_HOME=$(brew --prefix openjdk)` belongs in your shell profile —
Homebrew's `openjdk` is keg-only and Maestro won't find a JVM without it. Full
details and flow-writing conventions: [app/.maestro/README.md](../app/.maestro/README.md).

---

## 9. Static checks

These are cheap; run them as you go.

```bash
cd web && npx tsc --noEmit
```

```bash
cd web && npm run lint
```

```bash
cd web && npm run format
```

```bash
cd web && npm run build
```

```bash
cd server && vendor/bin/pint
```

```bash
cd server && vendor/bin/pint --test
```

```bash
cd app && npm run lint
```

```bash
cd app && npx tsc --noEmit
```

---

## 10. The mobile app

`app/` is not in Compose and has no Dockerfile — Expo runs on the host because
it needs LAN reachability and the native toolchain.

```bash
make app-dev
```

Then press `i` for the iOS Simulator or scan the QR code with Expo Go. Point
it at the dev stack's **HTTP** port in `app/.env` — the 8443 certificate is
self-signed and a phone will refuse it:

| Target                   | `EXPO_PUBLIC_API_URL`      |
|--------------------------|----------------------------|
| iOS simulator            | `http://localhost:8080`    |
| Android emulator         | `http://10.0.2.2:8080`     |
| Physical device, Expo Go | `http://<your-LAN-IP>:8080`|

Native builds (needed after changing `app.json`, plugins, or native deps):

```bash
cd app && npx expo prebuild --clean --platform ios
```

```bash
cd app && npx expo run:ios
```

---

## 11. Troubleshooting

**Port already in use.** Override the binding in the root `.env` (see the
table in §2) and `make dev` again.

**`web-dev` won't start / stale node modules.** The container's
`node_modules` lives in a named volume, not the host's directory:

```bash
docker compose --profile dev down && docker volume rm commlink_web-node-modules && make dev
```

**Class not found / autoload errors after adding a class.**

```bash
cd server && composer dump-autoload
```

**Changes to `server/.env` have no effect.** Laravel reads it at boot:

```bash
docker compose restart app-dev reverb-dev scheduler-dev
```

**Browser rejects https://localhost:8443.** The cert is generated by mkcert
and needs its local CA installed:

```bash
mkcert -install && rm -rf server/docker/nginx/certs && make dev
```

**Inbox panes don't update live.** Check `reverb-dev` is up and that
`web/.env`'s `VITE_REVERB_KEY` matches `server/.env`'s `REVERB_APP_KEY`. The
slower poll is the fallback, so a mismatch looks like "slow", not "broken".

**Playwright can't reach the stack.** Something left the test profile running
half-up, or the dev profile is squatting on its ports:

```bash
docker compose --profile test down -v
```

**Migrations conflict / local data is wrong.** Reset the dev database:

```bash
docker compose exec app-dev php artisan migrate:fresh --seed
```

**Maestro flows fail to launch the app.** `app/ios/` is stale — the Makefile
only checks that it exists, not that it's current:

```bash
cd app && npx expo prebuild --clean --platform ios
```
