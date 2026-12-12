import { defineConfig } from '@playwright/test';

// Pass 2 audit against the already-running local servers (no webServer, no global setup).
export default defineConfig({ testDir: '.', testMatch: 'audit2.spec.ts', timeout: 240_000, reporter: 'line', use: { trace: 'off' } });
