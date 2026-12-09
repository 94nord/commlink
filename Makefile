COMPOSE = docker compose
CERT_DIR = server/docker/nginx/certs

# Which simulator app-test builds onto. Override per machine —
# `make app-test SIMULATOR="iPhone 16 Pro"` — since the name has to match one
# Xcode has actually provisioned.
SIMULATOR ?= iPhone 17

.PHONY: install dev stop build unit test-up test test-ui test-down certs app-install app-dev app-test devtools boost

install: app-install ## First-time setup: web/app deps + Playwright browser
	cd web && npm install
	npm install
	npx playwright install chromium

dev: certs ## Start the dev stack (https://localhost:8443 API, http://localhost:5173 web)
	$(COMPOSE) --profile dev up -d --build

stop: ## Stop the dev stack
	$(COMPOSE) --profile dev down

build: ## Build web/ production assets
	cd web && npm run build

unit: ## Fast PHPUnit suite (SQLite in-memory, no containers)
	cd server && php artisan test

# Dev and test never run at the same time: starting the test stack stops dev
# first, and tearing it down starts dev again. The images are built (with
# visible output) and the API waited for before Playwright runs, so a slow
# first build never hits Playwright's webServer timeout. Only run on demand —
# the build is the slow part.
TEST_API_URL = http://localhost:$${TEST_HTTP_PORT:-9080}/up

test-up: stop ## Stop dev, then build + start the test stack and wait for its API
	$(COMPOSE) --profile test up -d --build
	@echo "Waiting for the test API…"; i=0; \
	until curl -fs $(TEST_API_URL) >/dev/null; do \
		i=$$((i+1)); [ $$i -ge 300 ] && { echo "Test API not up after 300s"; exit 1; }; sleep 1; \
	done

test: ## Full E2E cycle: stop dev → build + start test stack → Playwright → teardown → start dev
	$(MAKE) test-up && npx playwright test; status=$$?; $(MAKE) test-down; exit $$status

test-ui: test-up ## Interactive Playwright UI; leaves the test stack running (end with make test-down)
	npx playwright test --ui

test-down: ## Tear down the test stack and start the dev stack again
	$(COMPOSE) --profile test down -v
	$(MAKE) dev

# The Expo dev server stays on the host, deliberately unlike web/: it needs
# LAN reachability for physical devices and the native toolchain (Simulator,
# adb) that lives outside Docker. Point it at the API with EXPO_PUBLIC_API_URL
# in app/.env — see app/.env.example for the value per target.
app-install: ## app/ npm dependencies
	cd app && npm install

app-dev: ## Expo dev server for app/ (runs on the host, not in Docker)
	cd app && npx expo start

# Maestro drives the iOS Simulator, so this stays on the host for the same
# reason app-dev does. Only api-test comes up: the app authenticates with a
# bearer token, never the session cookie web-test exists to serve. The build
# is Release so the JS bundle — and EXPO_PUBLIC_API_URL with it — is embedded
# rather than served by a Metro process this target would then have to babysit.
# LANG is pinned because CocoaPods dies on a non-UTF-8 locale, which is what a
# non-interactive shell (and most CI runners) hands it.
# See app/.maestro/README.md for the one-time prebuild and CLI install.
app-test: ## iOS Simulator E2E: stop dev → test API → seed → build+install → maestro → teardown → start dev
	@command -v maestro >/dev/null 2>&1 || { echo "maestro not found — see app/.maestro/README.md"; exit 1; }
	@test -d app/ios || { echo "app/ios missing — run: cd app && npx expo prebuild --clean --platform ios"; exit 1; }
	$(MAKE) stop
	$(COMPOSE) --profile test up -d --build api-test
	@echo "Waiting for the test API…"; i=0; \
	until curl -fs $(TEST_API_URL) >/dev/null; do \
		i=$$((i+1)); [ $$i -ge 300 ] && { echo "Test API not up after 300s"; exit 1; }; sleep 1; \
	done
	node app/e2e/seed.mjs && \
	(cd app && EXPO_PUBLIC_API_URL=http://localhost:$${TEST_HTTP_PORT:-9080} LANG=en_US.UTF-8 \
		npx expo run:ios --configuration Release --device "$(SIMULATOR)") && \
	maestro test app/.maestro; status=$$?; $(MAKE) test-down; exit $$status

# Fakes a customer texting or emailing in against the dev stack's API
# (routes/dev.php, local-environment only) — host-run for the same reason
# as app/: it's a separate small app, not part of the product.
devtools: ## Dev inbound simulator UI (http://localhost:5174), needs `make dev` running
	cd devtools && npm install && npm run dev

# Laravel Boost's skills are generated from the installed packages. Boost
# writes relative to the Laravel app root (server/), but Claude Code discovers
# skills at the repo root, so the second step copies them up. The copies are
# committed — never edit them by hand, rerun this instead. Boost's guidelines
# (a block written into CLAUDE.md) stay off in server/boost.json: the skills
# carry the same rules.
boost: ## Regenerate Boost skills and copy them into .claude/skills (needs `make dev`)
	$(COMPOSE) exec -T app-dev php artisan boost:update --no-discover
	@for s in $$(ls server/.claude/skills); do \
		mkdir -p .claude/skills/$$s && cp -R server/.claude/skills/$$s/. .claude/skills/$$s/; \
	done
	@echo "Boost skills refreshed in .claude/skills"

certs: $(CERT_DIR)/localhost.crt ## Locally-trusted TLS certificate (mkcert) for dev nginx

$(CERT_DIR)/localhost.crt:
	mkdir -p $(CERT_DIR)
	mkcert -install
	mkcert -cert-file $(CERT_DIR)/localhost.crt \
		-key-file $(CERT_DIR)/localhost.key \
		localhost 127.0.0.1
