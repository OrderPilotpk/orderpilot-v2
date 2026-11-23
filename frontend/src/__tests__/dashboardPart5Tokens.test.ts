import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * Guards for the screens redesigned in Part 5 of the dashboard redesign (auth and first run, kitchen and kitchen display,
 * customers, broadcast and knowledge): they keep drawing from the design tokens and do not drift back to the template look.
 * The checklist follows the "slop signs" of unslop by Damir Sokolovsky (CC BY 4.0): uppercase tracked labels, raw one-off
 * colours, transition-all, one-off pixel sizes, pulsing elements, gradients, emoji and exclamation marks in copy.
 */
export const PART5_FILES = [
  'features/auth/AuthShell.tsx',
  'features/auth/LoginPage.tsx',
  'features/auth/SignupPage.tsx',
  'features/auth/ForgotPasswordPage.tsx',
  'features/auth/VerifyEmailPage.tsx',
  'features/onboarding/OnboardingWizard.tsx',
  'features/kitchen/KitchenPage.tsx',
  'features/kitchen/KitchenOrderCard.tsx',
  'features/kitchen/KitchenTicketDrawer.tsx',
  'features/kitchen/kitchenTicketUi.ts',
  'features/kitchen/kitchenOrderPolicy.ts',
  'features/kds/KdsPage.tsx',
  'components/shared/SearchInput.tsx',
  'features/customers/CustomersPage.tsx',
  'features/customers/CustomerDetailDrawer.tsx',
  'features/broadcast/BroadcastPage.tsx',
  'features/knowledge/KnowledgePage.tsx',
  'components/shared/PremiumFeatureGuard.tsx',
];

const source = (file: string) => readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');

describe.each(PART5_FILES)('%s', (file) => {
  const text = source(file);

  it('uses only design tokens for colour: no hex, no template palettes', () => {
    expect(text.match(/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![0-9a-zA-Z])/g) ?? []).toEqual([]);
    expect(text.match(/\b(?:text|bg|border|ring|divide|from|to|via)-(?:green|emerald|teal|slate|gray|zinc|neutral|rose|red|amber|yellow|orange|blue|indigo|sky|purple|violet)-\d{2,3}\b/g) ?? []).toEqual([]);
    expect(text).not.toMatch(/\bbg-white\b|\btext-black\b/);
  });

  it('has no uppercase tracked labels, no transition-all, no arbitrary pixel text sizes, no pulsing', () => {
    expect(text).not.toMatch(/(?:className|Class)=?[^;\n]*['`\x22][^'`\x22\n]*\buppercase\b/);
    expect(text).not.toMatch(/\btracking-(?:wide|wider|widest)\b/);
    expect(text).not.toMatch(/\btransition-all\b/);
    expect(text).not.toMatch(/\btext-\[\d+px\]/);
    expect(text).not.toMatch(/\banimate-(?:pulse|ping|bounce)\b/);
  });

  it('has no gradient washes, hover scaling, glow or coloured shadows', () => {
    expect(text).not.toMatch(/\b(?:bg-gradient-|from-|via-)\S/);
    expect(text).not.toMatch(/\bhover:scale-/);
    expect(text).not.toMatch(/shadow-\[/);
  });

  it('has no emoji and no exclamation marks in the copy', () => {
    expect(text).not.toMatch(/\p{Extended_Pictographic}/u);
    expect(text).not.toMatch(/[\u{1F1E6}-\u{1F1FF}]/u);
    // exclamation marks inside JSX text or string literals (not `!==` / `!x` operators)
    expect(text).not.toMatch(/[A-Za-z]!['"<\s]/);
  });
});
