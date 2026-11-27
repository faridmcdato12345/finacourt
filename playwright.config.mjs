import { defineConfig, devices } from '@playwright/test';

/**
 * Browser regression tests run only against the disposable Docker test server.
 * See tests/E2E/README.md; this config deliberately has no production default.
 */
export default defineConfig({
    testDir: './tests/E2E',
    fullyParallel: false,
    workers: 1,
    timeout: 45_000,
    expect: { timeout: 8_000 },
    forbidOnly: Boolean(process.env.CI),
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : [['list']],
    use: {
        baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8010',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
        viewport: { width: 1280, height: 900 },
    },
    projects: [
        {
            name: 'desktop-chromium',
            grepInvert: /mobile and keyboard regression/,
            use: { ...devices['Desktop Chrome'] },
        },
        {
            name: 'mobile-chromium',
            grep: /mobile and keyboard regression/,
            use: { ...devices['iPhone 13'], browserName: 'chromium' },
        },
    ],
});
