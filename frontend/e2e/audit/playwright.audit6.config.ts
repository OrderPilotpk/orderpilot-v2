import { defineConfig } from '@playwright/test';

export default defineConfig({ testDir: '.', testMatch: 'audit6.spec.ts', timeout: 180_000, reporter: 'line', workers: 1, use: { trace: 'off' } });
