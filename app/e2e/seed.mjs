/**
 * Backend state for the Maestro suite — the mobile counterpart of
 * tests/e2e/fixtures.ts, which Playwright's auth.setup.ts calls.
 *
 * Maestro YAML is a poor place to orchestrate HTTP, so this runs as a discrete
 * step before `maestro test` rather than from inside a flow (see the app-test
 * target in the Makefile). Plain Node, no dependencies: `app/` should not grow
 * a test-runner toolchain just to POST twice.
 */

/** The Laravel API the simulator build was pointed at. */
const API_BASE_URL = `http://localhost:${process.env.TEST_HTTP_PORT ?? 9080}`;

/**
 * Throwaway credentials for the isolated test database — not secrets.
 *
 * These are duplicated as literals in the login flows, because Maestro YAML
 * cannot import a shared constant the way a spec imports fixtures.ts. Change
 * one, change .maestro/login-*.yaml too.
 */
const testUser = {
    corporation: 'E2E Mobile',
    name: 'E2E Mobile Admin',
    email: 'mobile-admin@e2e.test',
    password: 'e2e-password',
};

async function post(path, body) {
    const response = await fetch(`${API_BASE_URL}${path}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    if (!response.ok) {
        throw new Error(`${path} failed: ${response.status}`);
    }
}

// The test container fresh-migrates on boot, but reset again anyway: the stack
// is reused between runs when it is already up, exactly the case auth.setup.ts
// resets for on the web side.
await post('/_test/reset');
await post('/_test/seed', testUser);

console.log(`Seeded ${API_BASE_URL} for the Maestro suite.`);
