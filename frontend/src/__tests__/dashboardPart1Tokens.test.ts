import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * Guards for the Home and Orders screens (Part 1 of the dashboard redesign): they must keep drawing from the design tokens and
 * must not drift back to the template look. The checklist is the "slop signs" of unslop by Damir Sokolovsky (CC BY 4.0):
 * uppercase tracked labels, raw one-off colours, transition-all, one-off pixel sizes, emoji and exclamation marks in copy.
 */
const FILES = [
  'features/dashboard/RestaurantDashboard.tsx',
  'features/dashboard/homeModel.ts',
  'features/orders/OrdersPage.tsx',
  'features/orders/OrdersKanban.tsx',
  'features/orders/OrderBoardCard.tsx',
  'features/orders/OrdersTable.tsx',
  'features/orders/OrderDetailDrawer.tsx',
  'features/orders/OrderSheetParts.tsx',
  'features/orders/orderStatusUi.tsx',
  'features/orders/TableRequestsPanel.tsx',
  'features/orders/OpenTablesPanel.tsx',
];

const source = (file: string) => readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');

describe.each(FILES)('%s', (file) => {
  const text = source(file);

  it('uses only design tokens for colour: no hex, no template palettes', () => {
    expect(text.match(/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![0-9a-zA-Z])/g) ?? []).toEqual([]);
    expect(text.match(/\b(?:text|bg|border|ring|divide|from|to|via)-(?:green|emerald|teal|slate|gray|zinc|neutral|rose|red|amber|yellow|orange|blue|indigo|sky|purple|violet)-\d{2,3}\b/g) ?? []).toEqual([]);
    expect(text).not.toMatch(/\bbg-white\b|\btext-black\b/);
  });

  it('has no uppercase tracked labels, no transition-all, no arbitrary pixel text sizes', () => {
    expect(text).not.toMatch(/\buppercase\b/);
    expect(text).not.toMatch(/\btracking-(?:wide|wider|widest)\b/);
    expect(text).not.toMatch(/\btransition-all\b/);
    expect(text).not.toMatch(/\btext-\[\d+px\]/);
  });

  it('has no gradient washes, hover scaling, glow or coloured shadows', () => {
    expect(text).not.toMatch(/\b(?:bg-gradient-|from-|via-)\S/);
    expect(text).not.toMatch(/\bhover:scale-/);
    expect(text).not.toMatch(/shadow-\[/);
  });

  it('has no emoji in the screen copy', () => {
    expect(text).not.toMatch(/\p{Extended_Pictographic}/u);
  });
});

describe('the Home copy', () => {
  const text = source('features/dashboard/RestaurantDashboard.tsx');

  it('never asks for attention with an exclamation mark, and never promises a comparison it does not have', () => {
    // exclamation marks inside JSX text or string literals (not `!==` / `!x` operators)
    expect(text).not.toMatch(/[A-Za-z]!['"<\s]/);
    expect(text).not.toContain('New activity');
    expect(text).not.toMatch(/vs yesterday/i);
  });
});
