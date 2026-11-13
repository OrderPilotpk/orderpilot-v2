/// <reference types="vitest/config" />
import { fileURLToPath, URL } from "node:url"
import { defineConfig } from "vite"
import react from "@vitejs/plugin-react"
import tailwindcss from "@tailwindcss/vite"

// https://vite.dev/config/
export default defineConfig({
  plugins: [react(), tailwindcss()],
  resolve: {
    alias: {
      "@": fileURLToPath(new URL("./src", import.meta.url)),
    },
  },
  test: {
    environment: "jsdom",
    globals: true,
    // Tests must not depend on a developer's local .env / .env.local. On localhost the storefront takes its slug from
    // VITE_STOREFRONT_SLUG and skips /resolve; a real dev slug there made the cart tests read a different storage key.
    // Empty here, every test resolves the tenant through the mocked /resolve, as it does on a real host.
    env: { VITE_STOREFRONT_SLUG: "" },
  },
})
