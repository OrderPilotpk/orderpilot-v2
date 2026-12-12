import { defineConfig } from '@playwright/test';

export default defineConfig({ testDir: '.', testMatch: 'audit5.spec.ts', timeout: 300_000, reporter: 'line', workers: 1, use: { trace: 'off' } });
