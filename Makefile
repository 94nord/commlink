COMPOSE = docker compose
CERT_DIR = server/docker/nginx/certs

# Which simulator app-test builds onto. Override per machine —
# `make app-test SIMULATOR="iPhone 16 Pro"` — since the name has to match one
# Xcode has actually provisioned.
SIMULATOR ?= iPhone 17

.PHONY: install dev stop build unit test test-ui certs app-install app-dev app-test devtools boost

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

test: ## Full E2E cycle: test stack (built by Docker) → Playwright → teardown
	npx playwright test; status=$$?; $(COMPOSE) --profile test down -v; exit $$status

test-ui: ## Interactive Playwright UI; leaves the test stack running
	npx playwright test --ui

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
app-test: ## iOS Simulator E2E: test stack → seed → build+install → maestro → teardown
	@command -v maestro >/dev/null 2>&1 || { echo "maestro not found — see app/.maestro/README.md"; exit 1; }
	@test -d app/ios || { echo "app/ios missing — run: cd app && npx expo prebuild --clean --platform ios"; exit 1; }
	$(COMPOSE) --profile test up -d --build api-test
	until curl -fs http://localhost:$${TEST_HTTP_PORT:-9080}/up >/dev/null; do sleep 1; done
	node app/e2e/seed.mjs
	cd app && EXPO_PUBLIC_API_URL=http://localhost:$${TEST_HTTP_PORT:-9080} LANG=en_US.UTF-8 \
		npx expo run:ios --configuration Release --device "$(SIMULATOR)"
	maestro test app/.maestro; status=$$?; $(COMPOSE) --profile test down -v; exit $$status

# Fakes a customer texting or emailing in against the dev stack's API
# (routes/dev.php, local-environment only) — host-run for the same reason
# as app/: it's a separate small app, not part of the product.
devtools: ## Dev inbound simulator UI (http://localhost:5174), needs `make dev` running
	cd devtools && npm install && npm run dev

# Laravel Boost's guidelines and skills are generated from the installed
# packages, so they are gitignored and rebuilt here rather than committed.
# Claude Code discovers skills at the repo root, but Boost writes relative to
# the Laravel app root (server/), so the second step links them up.
boost: ## Regenerate Boost guidelines + skills and relink them (needs `make dev`)
	$(COMPOSE) exec -T app-dev php artisan boost:update
	@mkdir -p .claude/skills
	@for s in $$(ls server/.claude/skills); do \
		ln -sfn ../../server/.claude/skills/$$s .claude/skills/$$s; \
	done
	@echo "Boost resources refreshed and linked into .claude/skills"

certs: $(CERT_DIR)/localhost.crt ## Locally-trusted TLS certificate (mkcert) for dev nginx

$(CERT_DIR)/localhost.crt:
	mkdir -p $(CERT_DIR)
	mkcert -install
	mkcert -cert-file $(CERT_DIR)/localhost.crt \
		-key-file $(CERT_DIR)/localhost.key \
		localhost 127.0.0.1
