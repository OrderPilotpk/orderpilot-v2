// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { CORNER_SETS, DEFAULT_THEME, applyTheme, contrast, deriveThemeVars, parseHex, type Theme } from '../lib/theme';

const channels = (value: string) => value.split(' ').map(Number) as [number, number, number];
const hex = (value: string) => parseHex(value) as [number, number, number];

describe('theme: what an owner may choose', () => {
  it('the default theme is the OrderPilot look', () => {
    expect(DEFAULT_THEME).toEqual({ accent: '#15803D', font: 'public-sans', corners: 'soft' });
    const vars = deriveThemeVars(DEFAULT_THEME);
    expect(vars['--accent']).toBe('#15803D');
    expect(vars['--on-accent']).toBe('#FFFFFF');
    expect(vars['--radius-control']).toBe('8px');
    expect(vars['--radius-surface']).toBe('12px');
    expect(vars['--font-sans']).toContain('Public Sans');
  });

  it('an empty or invalid theme falls back to the defaults instead of throwing', () => {
    const fallback = deriveThemeVars(DEFAULT_THEME);
    expect(deriveThemeVars({})).toEqual(fallback);
    expect(deriveThemeVars({ accent: 'not-a-colour' })).toEqual(fallback);
    expect(deriveThemeVars({ accent: '#12', font: 'comic-sans' as never, corners: 'wavy' as never })).toEqual(fallback);
    expect(deriveThemeVars({ accent: 42 as never })).toEqual(fallback);
  });

  it('accepts the short hex form', () => {
    expect(parseHex('#0a0')).toEqual([0, 170, 0]);
    expect(parseHex('#0A0A0A')).toEqual([10, 10, 10]);
    expect(parseHex('0A0A0A')).toBeNull();
  });

  it('never produces unreadable text: every accent reaches 4.5:1 on white, and text on the accent and on the soft tint is readable', () => {
    const risky = ['#FFFF00', '#FFD700', '#F5F5F5', '#FFFFFF', '#7CFC00', '#00FFFF', '#FF69B4', '#FFA500', '#000000', '#15803D', '#0000FF', '#FF0000', '#E6E6FA'];
    for (const accent of risky) {
      const vars = deriveThemeVars({ accent });
      const white = hex('#FFFFFF');
      expect(contrast(hex(vars['--accent']), white), `accent ${accent} on white`).toBeGreaterThanOrEqual(4.5);
      expect(contrast(hex(vars['--accent']), hex(vars['--on-accent'])), `on-accent for ${accent}`).toBeGreaterThanOrEqual(4.5);
      expect(contrast(hex(vars['--accent-strong']), hex(vars['--accent-soft'])), `strong on soft for ${accent}`).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('an accent that is already readable is kept as chosen', () => {
    expect(deriveThemeVars({ accent: '#7A1F2B' })['--accent']).toBe('#7A1F2B');
  });

  it('keeps the hex and the channel twin of every colour in step (Tailwind opacity modifiers read the channels)', () => {
    const vars = deriveThemeVars({ accent: '#B45309' });
    for (const name of ['accent', 'accent-strong', 'accent-soft', 'on-accent']) {
      expect(channels(vars[`--${name}-rgb`])).toEqual(hex(vars[`--${name}`]));
    }
  });

  it('corner styles map onto exactly two radii each', () => {
    expect(CORNER_SETS).toEqual({ sharp: { control: 4, surface: 6 }, soft: { control: 8, surface: 12 }, round: { control: 12, surface: 20 } });
    expect(deriveThemeVars({ corners: 'sharp' })['--radius-surface']).toBe('6px');
    expect(deriveThemeVars({ corners: 'round' })['--radius-control']).toBe('12px');
  });

  it('the three fonts map to three different stacks', () => {
    const stacks = (['public-sans', 'dm-sans', 'lora'] as const).map((font) => deriveThemeVars({ font })['--font-sans']);
    expect(new Set(stacks).size).toBe(3);
    expect(stacks[2]).toContain('Lora');
  });

  it('is pure: the same theme gives the same variables', () => {
    const theme: Theme = { accent: '#1D4ED8', font: 'dm-sans', corners: 'round' };
    expect(deriveThemeVars(theme)).toEqual(deriveThemeVars({ ...theme }));
  });

  it('applyTheme writes the variables on the element it is given', () => {
    const element = document.createElement('div');
    applyTheme({ accent: '#7A1F2B', font: 'lora', corners: 'sharp' }, element);
    expect(element.style.getPropertyValue('--accent')).toBe('#7A1F2B');
    expect(element.style.getPropertyValue('--radius-control')).toBe('4px');
    expect(element.style.getPropertyValue('--font-sans')).toContain('Lora');
  });
});
