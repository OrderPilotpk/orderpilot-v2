import { defineConfig } from '@playwright/test';

// UI pass 2 (owner billing-model door, both directions) against the already-running local servers (no webServer, no global setup).
export default defineConfig({ testDir: '.', testMatch: 'ui2.spec.ts', timeout: 120_000, reporter: 'line', workers: 1, use: { trace: 'off' } });
