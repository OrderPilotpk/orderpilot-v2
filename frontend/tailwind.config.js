/** @type {import('tailwindcss').Config} */
export default {
  darkMode: ["class"],
  content: [
    "./index.html",
    "./src/**/*.{js,ts,jsx,tsx}",
  ],
  theme: {
    extend: {
      colors: {
        brand: {
          primary: "#16A34A",
          "primary-hover": "#15803D",
          "primary-light": "#DCFCE7",
          navy: "#081D2A",
          "navy-hover": "#0e2c3e",
          "navy-light": "#13374d",
          bg: "#F8FAF9",
          card: "#FFFFFF",
          border: "#E5E7EB",
          "border-dark": "#D1D5DB",
          slate: "#1E293B",
          muted: "#667085",
          placeholder: "#98A2B3",
        },
        status: {
          success: "#16A34A",
          "success-bg": "#DCFCE7",
          "success-text": "#15803D",
          warning: "#F59E0B",
          "warning-bg": "#FEF3C7",
          "warning-text": "#B45309",
          danger: "#EF4444",
          "danger-bg": "#FEE2E2",
          "danger-text": "#B91C1C",
          info: "#2563EB",
          "info-bg": "#DBEAFE",
          "info-text": "#1D4ED8",
        },
      },
      borderRadius: {
        lg: "0.5rem",    /* 8px */
        xl: "0.75rem",   /* 12px */
        "2xl": "1rem",   /* 16px */
      },
      fontFamily: {
        sans: ["Inter", "-apple-system", "BlinkMacSystemFont", "Segoe UI", "Roboto", "sans-serif"],
      },
      boxShadow: {
        subtle: "0 1px 2px 0 rgba(16, 24, 40, 0.04)",
        card: "0 1px 3px 0 rgba(16, 24, 40, 0.06), 0 1px 2px -1px rgba(16, 24, 40, 0.06)",
        dropdown: "0 4px 6px -2px rgba(16, 24, 40, 0.03), 0 12px 16px -4px rgba(16, 24, 40, 0.08)",
        modal: "0 20px 24px -4px rgba(16, 24, 40, 0.08), 0 8px 8px -4px rgba(16, 24, 40, 0.03)",
      },
    },
  },
  plugins: [
    require("@tailwindcss/forms")({
      strategy: "class",
    }),
  ],
};
