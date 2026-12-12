import { defineConfig } from '@playwright/test';

export default defineConfig({ testDir: '.', testMatch: 'audit7.spec.ts', timeout: 900_000, reporter: 'line', workers: 1, use: { trace: 'off' } });
