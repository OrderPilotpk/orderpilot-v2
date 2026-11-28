/** @type {import('tailwindcss').Config} */

// Every colour is a CSS variable (see src/index.css) so a restaurant theme can change the accent without a rebuild.
// The `-rgb` twin lets Tailwind keep supporting opacity modifiers such as bg-accent/10.
const token = (name) => `rgb(var(--${name}-rgb) / <alpha-value>)`;

export default {
  darkMode: ["class"],
  content: [
    "./index.html",
    "./src/**/*.{js,ts,jsx,tsx}",
  ],
  theme: {
    extend: {
      colors: {
        // The design tokens. New code uses only these.
        ink: { DEFAULT: token("ink"), muted: token("ink-muted"), subtle: token("ink-subtle") },
        paper: token("paper"),
        counter: token("counter"),
        line: { DEFAULT: token("line"), strong: token("line-strong") },
        accent: { DEFAULT: token("accent"), strong: token("accent-strong"), soft: token("accent-soft"), on: token("on-accent") },
        danger: { DEFAULT: token("danger"), soft: token("danger-soft") },
        warning: { DEFAULT: token("warning"), soft: token("warning-soft") },
        success: { DEFAULT: token("success"), soft: token("success-soft") },

        // DEPRECATED aliases: unmigrated screens still use these names. They now resolve to the tokens above, so every screen already
        // follows the theme. Do not use them in new code; docs/design/TOKEN_MIGRATION.md has the old-to-new mapping.
        brand: {
          primary: token("accent"),
          "primary-hover": token("accent-strong"),
          "primary-light": token("accent-soft"),
          navy: token("ink"),
          "navy-hover": token("ink-muted"),
          "navy-light": token("ink-muted"),
          bg: token("counter"),
          card: token("paper"),
          border: token("line"),
          "border-dark": token("line-strong"),
          slate: token("ink"),
          muted: token("ink-muted"),
          placeholder: token("ink-subtle"),
        },
        status: {
          success: token("success"),
          "success-bg": token("success-soft"),
          "success-text": token("success"),
          warning: token("warning"),
          "warning-bg": token("warning-soft"),
          "warning-text": token("warning"),
          danger: token("danger"),
          "danger-bg": token("danger-soft"),
          "danger-text": token("danger"),
          // The design has no blue tone; kept only so unmigrated screens keep compiling. Migrate these to neutral.
          info: "#2563EB",
          "info-bg": "#DBEAFE",
          "info-text": "#1D4ED8",
        },
      },
      // Two corner radii exist: control (buttons, fields, chips) and surface (panels, dialogs). Every Tailwind step maps onto one of them.
      borderRadius: {
        sm: "calc(var(--radius-control) / 2)",
        DEFAULT: "var(--radius-control)",
        md: "var(--radius-control)",
        lg: "var(--radius-control)",
        xl: "var(--radius-surface)",
        "2xl": "var(--radius-surface)",
        "3xl": "var(--radius-surface)",
        control: "var(--radius-control)",
        surface: "var(--radius-surface)",
      },
      fontFamily: {
        sans: ["Public Sans", "Inter", "-apple-system", "BlinkMacSystemFont", "Segoe UI", "Roboto", "sans-serif"],
      },
      // Ordinary surfaces are flat (a 1px line border carries them). Only overlays are raised.
      boxShadow: {
        sm: "none",
        DEFAULT: "none",
        subtle: "none",
        card: "none",
        md: "var(--shadow-raised)",
        lg: "var(--shadow-raised)",
        xl: "var(--shadow-raised)",
        "2xl": "var(--shadow-raised)",
        dropdown: "var(--shadow-raised)",
        modal: "var(--shadow-raised)",
        raised: "var(--shadow-raised)",
      },
    },
  },
  plugins: [
    require("@tailwindcss/forms")({
      strategy: "class",
    }),
  ],
};
