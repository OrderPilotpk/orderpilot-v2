import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * Guards for the menu screens (Part 3 of the dashboard redesign) and the Part 3 inbox follow-ups. The checklist is the "slop signs"
 * of unslop by Damir Sokolovsky (CC BY 4.0): uppercase tracked labels, raw one-off colours, transition-all, one-off pixel sizes,
 * glows and coloured shadows, emoji in copy.
 */
const MENU_FILES = [
  'features/catalog/MenuPage.tsx',
  'features/catalog/MenuItemForm.tsx',
  'features/catalog/CategoryFormModal.tsx',
  'features/catalog/AddOnsManagementModal.tsx',
  'features/catalog/DealsManagementSection.tsx',
  'features/catalog/ManageDealGroupsModal.tsx',
  'features/catalog/CSVImportDialog.tsx',
  'features/catalog/MenuFlyerUploader.tsx',
];

const source = (file: string) => readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');

describe.each(MENU_FILES)('%s', (file) => {
  const text = source(file);

  it('uses only design tokens for colour: no hex, no template palettes, no classes that do not exist', () => {
    expect(text.match(/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![0-9a-zA-Z])/g) ?? []).toEqual([]);
    expect(text.match(/\b(?:text|bg|border|ring|divide|from|to|via|fill|stroke)-(?:green|emerald|teal|slate|gray|zinc|neutral|rose|red|amber|yellow|orange|blue|indigo|sky|purple|violet)-\d{2,3}\b/g) ?? []).toEqual([]);
    expect(text).not.toMatch(/\bbg-white\b|\btext-black\b/);
    // brand-bg-surface / brand-bg-card / brand-rose-500 / brand-emerald-500 were never defined: the deal toast had no background.
    expect(text).not.toMatch(/\bbrand-(?:bg-surface|bg-card|rose-\d+|emerald-\d+)\b/);
    expect(text).not.toMatch(/\bdark:/);
  });

  it('has no uppercase tracked labels, no transition-all, no arbitrary pixel text sizes', () => {
    expect(text).not.toMatch(/\buppercase\b/);
    expect(text).not.toMatch(/\btracking-(?:wide|wider|widest)\b/);
    expect(text).not.toMatch(/\btransition-all\b/);
    expect(text).not.toMatch(/\btext-\[\d+px\]/);
  });

  it('has no gradient washes, hover scaling, glow or coloured shadows', () => {
    expect(text).not.toMatch(/\bbg-gradient-/);
    expect(text).not.toMatch(/\bhover:scale-|\bactive:scale-/);
    expect(text).not.toMatch(/shadow-\[/);
  });

  it('has no emoji in the screen copy', () => {
    expect(text).not.toMatch(/\p{Extended_Pictographic}/u);
  });
});

describe('the menu page and the dish editor', () => {
  it('use no decorative pulse and no flame or sparkle icons', () => {
    for (const file of ['features/catalog/MenuPage.tsx', 'features/catalog/MenuItemForm.tsx', 'features/catalog/DealsManagementSection.tsx']) {
      const text = source(file);
      expect(text).not.toMatch(/\banimate-pulse\b/);
      expect(text).not.toMatch(/\bFlame\b|\bSparkles\b/);
    }
  });
});

describe('inbox follow-ups', () => {
  const inbox = source('features/inbox/WhatsAppInbox.tsx');

  it('the chat filters wrap instead of scrolling out of sight', () => {
    const line = inbox.split('\n').find((l) => l.includes('data-testid="inbox-filters"')) ?? '';
    expect(line).toMatch(/\bflex-wrap\b/);
    expect(line).not.toMatch(/overflow-x-auto|scrollbar-none/);
  });

  it('on phones the header keeps only options and details next to the name; search and select stay reachable in the options menu', () => {
    const search = inbox.slice(inbox.indexOf('aria-label="Search inside this conversation"') - 400, inbox.indexOf('aria-label="Search inside this conversation"') + 400);
    expect(search).toMatch(/hidden sm:inline-flex/);
    const select = inbox.slice(inbox.indexOf('aria-label="Select messages to delete"') - 200, inbox.indexOf('aria-label="Select messages to delete"') + 300);
    expect(select).toMatch(/hidden sm:inline-flex/);
    expect(inbox).toContain('data-testid="inbox-thread-menu-phone-tools"');
    expect(inbox).toContain("'Search messages'");
    expect(inbox).toContain("'Select messages'");
  });

  it('the sidebar shows no invented unread count for WhatsApp', () => {
    const sidebar = source('components/layout/Sidebar.tsx');
    expect(sidebar).not.toMatch(/>\s*12\s*</);
    expect(sidebar).not.toMatch(/isActive \? 'bg-accent' : 'bg-accent'/);
  });
});
