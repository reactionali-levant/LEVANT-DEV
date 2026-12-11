import { defineConfig, devices } from '@playwright/test';

/**
 * The browser suite.
 *
 * Everything here that looks like fussiness is a defence against a flaky
 * screenshot, and a flaky screenshot is worse than no screenshot: it teaches
 * people to re-run the suite, and a re-run habit is how a real regression gets
 * waved through.
 *
 * Pinned deliberately:
 *
 *   - one browser, installed at a known version by `npx playwright install`
 *   - fixed viewports rather than whatever the machine has
 *   - `TZ` and a frozen locale, so a date never renders differently
 *   - deterministic seed data, from UiFixtureSeeder
 *   - animations disabled at capture time
 *   - fonts awaited — Manoto loads over the network in dev, and a screenshot
 *     taken mid-swap captures the fallback face and diffs against everything
 *
 * `--update-snapshots` is deliberately NOT wired into a script. Updating a
 * baseline is a decision someone should make while looking at the image.
 */
const PORT = 8899;

export default defineConfig({
    testDir: './tests/e2e',
    // One worker: the suite shares a single database and a single server, so
    // parallel tests would race each other's fixture rather than the code.
    workers: 1,
    fullyParallel: false,
    // Retries hide flake. If something here is unstable, that is the finding.
    retries: 0,
    reporter: [['list']],

    // The suite boots the app itself, so `npm run test:e2e` is one command on a
    // clean checkout rather than a paragraph of setup in a README nobody reads.
    webServer: {
        command: `php artisan serve --port=${PORT} --env=local`,
        url: `http://127.0.0.1:${PORT}/login`,
        reuseExistingServer: true,
        timeout: 120_000,
        env: {
            DB_DATABASE: 'starlink_helper_ui',
            APP_ENV: 'local',
            // Sanctum only treats a request as session-authenticated when its
            // host is in `sanctum.stateful`, which ships with the :8000 ports.
            // Without this the suite's own port is treated as token traffic and
            // every API call returns 401 — an application fault that is entirely
            // the harness's, and one that cost an hour to tell apart from a real
            // permissions bug.
            SANCTUM_STATEFUL_DOMAINS: `127.0.0.1:${PORT},localhost:${PORT}`,
        },
    },

    use: {
        baseURL: `http://127.0.0.1:${PORT}`,
        locale: 'ar',
        timezoneId: 'Asia/Damascus',
        // Kept only for a failure. A trace per run would fill the disk and the
        // suite is fast enough to reproduce by re-running the one case.
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },

    expect: {
        toHaveScreenshot: {
            // Anti-aliasing differs by a hair between runs on the same machine
            // and by more between machines. This is loose enough to absorb that
            // and tight enough that a colour change, a moved element or a
            // clipped label still fails.
            maxDiffPixelRatio: 0.01,
            animations: 'disabled',
            caret: 'hide',
        },
    },

    /**
     * The four sizes the engineer asked for. A tablet is not a nice-to-have
     * here: the forms are used on one in the field, which is why 44px targets
     * and reachable primary actions are treated as defects rather than polish.
     */
    projects: [
        {
            name: 'desktop',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } },
        },
        {
            name: 'laptop',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1024, height: 768 } },
        },
        /*
         * `hasTouch` on the two small projects, which is what makes
         * `(pointer: coarse)` true in Chromium.
         *
         * Without it these were desktop browsers at a small size, so every
         * pointer-conditional rule in the sheet took its fine-pointer branch —
         * and the assertion that a compact button returns to a 44px target on
         * touch could never run. It skipped, and reported a pass.
         *
         * These projects stand for a phone and a tablet in the field. Saying so
         * to the browser is the least the suite can do.
         */
        {
            name: 'tablet',
            use: { ...devices['Desktop Chrome'], viewport: { width: 820, height: 1180 }, hasTouch: true },
        },
        {
            name: 'phone',
            use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, hasTouch: true },
        },
    ],
});
