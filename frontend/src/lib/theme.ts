/**
 * Restaurant theme: the few choices an owner may make, turned into the CSS variables the design tokens read (src/index.css).
 *
 * The owner picks an accent colour, one of three fonts and a corner style. Nothing else changes, and whatever they pick can never
 * produce unreadable text: the accent is darkened until it reaches AA contrast (4.5:1) against white, and the "soft" and "on accent"
 * colours are derived from it, never chosen. This file is pure maths plus one function that writes the variables.
 */

export type ThemeFont = 'public-sans' | 'dm-sans' | 'lora';
export type ThemeCorners = 'sharp' | 'soft' | 'round';

export interface Theme {
  accent: string;
  font: ThemeFont;
  corners: ThemeCorners;
}

export const DEFAULT_THEME: Theme = { accent: '#15803D', font: 'public-sans', corners: 'soft' };

/** Control = buttons, fields, chips. Surface = panels, dialogs, sheets. */
export const CORNER_SETS: Record<ThemeCorners, { control: number; surface: number }> = {
  sharp: { control: 4, surface: 6 },
  soft: { control: 8, surface: 12 },
  round: { control: 12, surface: 20 },
};

export const FONT_STACKS: Record<ThemeFont, string> = {
  'public-sans': "'Public Sans', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif",
  'dm-sans': "'DM Sans', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif",
  lora: "'Lora', Georgia, 'Times New Roman', serif",
};

export const INK = '#12202B';
const WHITE = '#FFFFFF';
const AA_TEXT = 4.5;

type Rgb = [number, number, number];

/** `#rrggbb` (or `#rgb`) to channels; null for anything else. */
export function parseHex(value: unknown): Rgb | null {
  if (typeof value !== 'string') return null;
  const text = value.trim();
  const long = /^#([0-9a-f]{6})$/i.exec(text);
  if (long) {
    const n = parseInt(long[1], 16);

    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
  }
  const short = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/i.exec(text);
  if (short) return [parseInt(short[1] + short[1], 16), parseInt(short[2] + short[2], 16), parseInt(short[3] + short[3], 16)];

  return null;
}

export function toHex([r, g, b]: Rgb): string {
  return `#${[r, g, b].map((c) => Math.max(0, Math.min(255, Math.round(c))).toString(16).padStart(2, '0')).join('').toUpperCase()}`;
}

const channel = (c: number): number => {
  const s = c / 255;

  return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
};

/** WCAG relative luminance. */
export function luminance([r, g, b]: Rgb): number {
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

/** WCAG contrast ratio, 1 to 21. */
export function contrast(a: Rgb, b: Rgb): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);

  return (hi + 0.05) / (lo + 0.05);
}

const mix = (a: Rgb, b: Rgb, amount: number): Rgb => [a[0] + (b[0] - a[0]) * amount, a[1] + (b[1] - a[1]) * amount, a[2] + (b[2] - a[2]) * amount];

/** Darkens a colour (towards black) in small steps until it reaches `ratio` against `against`. */
function darkenUntil(color: Rgb, against: Rgb, ratio: number): Rgb {
  let current = color;
  for (let i = 0; i < 60 && contrast(current, against) < ratio; i += 1) current = mix(current, [0, 0, 0], 0.04);

  return current;
}

const rgbChannels = (c: Rgb): string => c.map((v) => Math.round(v)).join(' ');

/** The CSS variables for a theme. Pure: same input, same output. An invalid accent falls back to the default accent. */
export function deriveThemeVars(theme: Partial<Theme> = {}): Record<string, string> {
  const accentInput = parseHex(theme.accent) ?? (parseHex(DEFAULT_THEME.accent) as Rgb);
  const white = parseHex(WHITE) as Rgb;
  const ink = parseHex(INK) as Rgb;

  // The accent is used as button colour AND as link/text colour on white, so it must read on white.
  const accent = darkenUntil(accentInput, white, AA_TEXT);
  // Text on the accent: white or ink, whichever reads better (after the darkening above this is always white).
  const onAccent = contrast(accent, white) >= contrast(accent, ink) ? white : ink;
  const soft = mix(white, accent, 0.1);
  // Hover/pressed and the text colour used on the soft tint: darker, and itself readable on the tint.
  const strong = darkenUntil(mix(accent, [0, 0, 0], 0.14), soft, AA_TEXT);

  const corners = CORNER_SETS[theme.corners as ThemeCorners] ?? CORNER_SETS[DEFAULT_THEME.corners];
  const font = FONT_STACKS[theme.font as ThemeFont] ?? FONT_STACKS[DEFAULT_THEME.font];

  return {
    '--accent': toHex(accent),
    '--accent-rgb': rgbChannels(accent),
    '--accent-strong': toHex(strong),
    '--accent-strong-rgb': rgbChannels(strong),
    '--accent-soft': toHex(soft),
    '--accent-soft-rgb': rgbChannels(soft),
    '--on-accent': toHex(onAccent),
    '--on-accent-rgb': rgbChannels(onAccent),
    '--radius-control': `${corners.control}px`,
    '--radius-surface': `${corners.surface}px`,
    '--font-sans': font,
  };
}

/** Writes the theme onto an element (the page root by default). */
export function applyTheme(theme: Partial<Theme> = DEFAULT_THEME, element: HTMLElement = document.documentElement): void {
  for (const [name, value] of Object.entries(deriveThemeVars(theme))) element.style.setProperty(name, value);
}
