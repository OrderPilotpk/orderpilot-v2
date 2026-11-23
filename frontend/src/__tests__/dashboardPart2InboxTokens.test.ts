import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * Template-look guards for the inbox files, the same checklist as Part 1 (the "slop signs" of unslop by Damir Sokolovsky, CC BY 4.0).
 */
const FILES = ['features/inbox/WhatsAppInbox.tsx', 'features/inbox/ActiveOrderReceiptCard.tsx', 'features/inbox/SecureMedia.tsx'];
const source = (file: string) => readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');

describe.each(FILES)('%s draws from the design tokens', (file) => {
  const text = source(file);

  it('has no hex colours, template palettes or white surfaces', () => {
    expect(text.match(/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![0-9a-zA-Z])/g) ?? []).toEqual([]);
    expect(text.match(/\b(?:text|bg|border|ring|divide|from|to|via)-(?:green|emerald|teal|slate|gray|zinc|neutral|rose|red|amber|yellow|orange|blue|indigo|sky|purple|violet)-\d{2,3}\b/g) ?? []).toEqual([]);
    expect(text).not.toMatch(/\bbg-white\b|\btext-black\b/);
    expect(text).not.toMatch(/\b(?:brand|status)-[a-z]/);
  });

  it('has no uppercase tracked labels, transition-all, pulsing or one-off pixel text sizes', () => {
    expect(text).not.toMatch(/\buppercase\b/);
    expect(text).not.toMatch(/\btracking-(?:wide|wider|widest)\b/);
    expect(text).not.toMatch(/\btransition-all\b/);
    expect(text).not.toMatch(/\banimate-pulse\b/);
    expect(text).not.toMatch(/\btext-\[\d+px\]/);
  });

  it('has no gradients, hover scaling or coloured shadows', () => {
    expect(text).not.toMatch(/\b(?:bg-gradient-|from-|via-)\S/);
    expect(text).not.toMatch(/\bhover:scale-/);
    expect(text).not.toMatch(/shadow-\[/);
  });

  it('has no emoji in the screen copy', () => {
    expect(text).not.toMatch(/\p{Extended_Pictographic}/u);
  });
});
