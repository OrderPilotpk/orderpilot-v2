import { defineConfig } from '@playwright/test';

export default defineConfig({ testDir: '.', testMatch: 'audit4.spec.ts', timeout: 180_000, reporter: 'line', use: { trace: 'off' } });
