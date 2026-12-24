import { defineConfig } from '@playwright/test';

export default defineConfig({ testDir: '.', testMatch: 'audit3.spec.ts', timeout: 120_000, reporter: 'line', use: { trace: 'off' } });
