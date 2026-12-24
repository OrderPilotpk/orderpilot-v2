import { defineConfig } from '@playwright/test';

// Audit run against the already-running local servers (no webServer, no global setup).
export default defineConfig({ testDir: '.', testMatch: 'audit.spec.ts', timeout: 180_000, reporter: 'line', use: { trace: 'off' } });
