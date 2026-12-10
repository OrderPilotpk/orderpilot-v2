import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'path';

// Tests must never reach a real API. The production deploy workflow exports VITE_API_URL (the build step needs it) to the whole
// job, so tests used to send their unmocked requests to the production API, get a 401 and end the test session. Under vitest the
// variable is dropped before the config is evaluated, so the app falls back to its relative '/api/v1' base, as in CI.
if (process.env.VITEST) delete process.env.VITE_API_URL;

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [react()],
  test: {
    include: ['src/**/*.{test,spec}.{ts,tsx}'],
    exclude: ['e2e/**', 'node_modules/**'],
  },
  resolve: {
    alias: {
      '@': path.resolve(__dirname, './src'),
    },
  },
  server: {
    port: Number(process.env.VITE_DEV_PORT ?? 5173),
    host: true,
    allowedHosts: true,
    proxy: {
      '/api': {
        target: process.env.VITE_PROXY_TARGET ?? 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      '/storage': {
        target: process.env.VITE_PROXY_TARGET ?? 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
});
