# Mobile E2E (Maestro)

Black-box E2E for `app/`, driving a real build on the iOS Simulator. The
counterpart of the Playwright suite in `tests/e2e/` — same backend, same
test-only endpoints, same "build it, point it at the test stack, drive the
real thing" shape.

iOS only for now. Android needs a `package` in `app.json` and an
`app/android/` project, neither of which exists yet.

## Prerequisites

Three one-time steps per machine. `make app-test` checks the first two and
fails with a pointer rather than doing them for you — both are slow, and one
rewrites native project files.

**1. Install the Maestro CLI.** A standalone JVM binary, not an npm package,
so unlike Playwright it is not installed by `make install`:

```bash
brew tap mobile-dev-inc/tap && brew install mobile-dev-inc/tap/maestro
```

The tap is not optional. **`brew install maestro` installs a different
product** — an unrelated "AI agent command center" that happens to own the
short name in homebrew-cask. Always install the fully-qualified
`mobile-dev-inc/tap/maestro`. The vendor's own installer
(`curl -Ls "https://get.maestro.mobile.dev" | bash`) works too.

Homebrew pulls in `openjdk` as a dependency, but it is keg-only — nothing
lands where macOS looks for a JVM, so `maestro` exits with "Unable to locate
a Java Runtime" until `JAVA_HOME` is set. Add this to your shell profile:

```bash
export JAVA_HOME=$(brew --prefix openjdk)
```

The Makefile deliberately doesn't set this: hardcoding one machine's JDK path
into a shared target is worse than the one-line profile entry.

**2. Generate the native iOS project.**

```bash
cd app && npx expo prebuild --clean --platform ios
```

Required, not optional: `app/ios/` is gitignored, and any copy left over from
before the Commlink rename still carries the old `com.anonymous.client-book`
bundle id, which no longer matches `app.json`. Maestro launches the app *by*
bundle id, so a stale project means every flow fails to find the app at all.

Re-run it whenever `app.json`'s `ios` block, `scheme`, `plugins`, or the
native dependencies in `package.json` change. `--platform ios` keeps an
unwanted `android/` from being generated.

Note the guard in the Makefile only catches a **missing** `app/ios/`, not a
stale one — if flows fail to launch, this is the first thing to re-run.

**3. A provisioned simulator** matching `SIMULATOR` in the Makefile
(default `iPhone 17`). Create one in Xcode, or override:

```bash
make app-test SIMULATOR="iPhone 16 Pro"
```

## Running

```bash
make app-test
```

It chains, in order: bring up `api-test` (which cascades `app-test` and
`db-test`) → wait for `/up` → `node app/e2e/seed.mjs` to reset and seed the
database → build the app in Release with `EXPO_PUBLIC_API_URL` pointed at the
test API and install it on the simulator → `maestro test app/.maestro` → tear
the stack down and re-raise Maestro's exit code, pass or fail.

Two things worth knowing:

- **Only `api-test` comes up**, not `web-test`. The app authenticates with a
  bearer token (`POST /api/mobile/token`), so it never needs the session
  cookie the web stack exists to serve.
- **`EXPO_PUBLIC_API_URL` is overridden at the build invocation**, never by
  editing `app/.env`. Expo leaves an already-set environment variable alone,
  so the override wins and `app/.env` stays pointed at the dev stack for
  everyday `make app-dev` work. The variable is inlined into the bundle at
  build time — the same way `web-test` bakes in `VITE_API_URL` — which is why
  the build is Release: a Debug build would serve JS from a live Metro
  process this target would then have to start and stop.

If a run leaves the stack up (an interrupted build, say), `docker compose
--profile test down -v` clears it.

### Writing and debugging flows interactively

```bash
maestro studio
```

Maestro's element inspector, run against whatever build is already installed
on the simulator. It is an authoring tool, not a test runner — there is no
real analogue to `make test-ui`, so it gets documented here rather than
wrapped in a Make target.

## Conventions

**One flow per behavior**, named for the behavior in kebab-case:
`login-success.yaml`, not `test-1.yaml`. Mirrors the one-spec-per-feature
convention in `tests/e2e/`.

**Select by `testID` for anything you tap or type into**; assert on visible
text for stable copy. Interactive elements get an id because a flow that
taps `'Log in'` breaks the moment somebody rewords a button — but don't add
`testID` to headings and body copy no flow ever touches. The testIDs that
exist today live in `app/src/app/login.tsx` and `app/src/app/(app)/index.tsx`.

**Start every flow with `launchApp: { clearState: true }`.** The bearer token
in SecureStore is the only client-side state that outlives a relaunch, and
Maestro has nothing like Playwright's `storageState` reuse, so a flow that
skips this inherits whatever the flow before it happened to leave logged in.
Flow order is not something to depend on.

**Factor shared steps into subflows with `runFlow`**, don't copy-paste them —
see `logout.yaml`, which reuses `login-success.yaml` rather than restating
the login steps. (A flow used as a subflow still runs standalone too; that is
fine and costs one extra launch.)

**Comment the *why*, not the *what*.** `- tapOn: id: 'login-submit'` needs no
gloss; the reason a flow asserts one particular error string does. Same idiom
as the specs in `tests/e2e/`.

**Every flow declares its own `appId` header.** Four repetitions of
`com.anonymous.commlink` is the standard Maestro layout and keeps each file
runnable on its own (`maestro test app/.maestro/logout.yaml`).

## Backend state

`app/e2e/seed.mjs` calls `/_test/reset` then `/_test/seed` — the same
test-only endpoints Playwright uses (`server/routes/testing.php`, loaded only
in the testing environment). Nothing mobile-specific was needed: they are
channel- and client-agnostic already.

The seeded user's credentials are duplicated as literals in the login flows,
because Maestro YAML has no way to import a shared constant the way a spec
imports `tests/e2e/fixtures.ts`. **Change one, change the other.**

## Adding flows as the inbox lands

`app/` is a shell — login, a placeholder home screen, logout — so auth is the
whole surface there is to cover today. As inbox screens arrive:

1. Add `testID` to the new interactive elements the flow will drive, and
   nothing more.
2. Add one flow file per behavior, following the conventions above.
3. Extend `app/e2e/seed.mjs` for whatever state the flow needs — inbound
   messages, customers, modules — using the `/_test/*` routes that already
   exist. Prefer extending the shared seed over per-flow setup: the suite runs
   against one database, exactly as the Playwright suite does.
