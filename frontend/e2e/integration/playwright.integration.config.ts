import { defineConfig, devices } from '@playwright/test';

/**
 * Integrated real-backend journeys on the Phase 4 integration branch.
 *   cd frontend && npx playwright test -c e2e/integration/playwright.integration.config.ts [file]
 * global-setup builds the whole stack (SQLite file, seeders, php artisan serve, two Vite servers); global-teardown kills it by PID.
 * Spec files run in name order, one worker: specs share one database and some of them move it forward (they say so).
 */
export default defineConfig({
  testDir: '.',
  testMatch: '*.spec.ts',
  fullyParallel: false,
  retries: 0,
  workers: 1,
  timeout: 180_000,
  expect: { timeout: 15_000 },
  globalSetup: './global-setup.ts',
  globalTeardown: './global-teardown.ts',
  reporter: [['list']],
  use: {
    baseURL: `http://127.0.0.1:${process.env.INT_FRONTEND_PORT ?? 18102}`,
    trace: 'off',
    launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {},
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
