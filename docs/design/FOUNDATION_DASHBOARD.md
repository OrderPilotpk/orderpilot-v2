# Dashboard design foundation (phase 2a)

Branch `design/foundation`, `frontend/` only. This is the base the rest of the redesign builds on: tokens, a calmer UI kit, a calmer app
shell, and the fix for the worst usability finding in the audit. It is deliberately **not** a redesign of the screens (that is phase 3,
see `TOKEN_MIGRATION.md`).

## Critique of the plan before building it

The plan (ink on paper, one action colour, flat bordered surfaces, the order as a kitchen chit, Public Sans) was reviewed against the
audit and against the generic AI-dashboard defaults:

- **Palette.** Green + navy is the brand and the SaaS default at the same time. Kept, because the brand stays, and because the accent is now a
  single variable an owner can change; the identity comes from the structure (flat bordered paper, no card-per-everything, no gradients,
  sentence-case labels) rather than from a novel colour. Cream, terracotta, near-black-with-acid-accent were not used.
- **Public Sans** is not on the usual default list, has clear tabular digits for amounts, and is readable at 14px. Kept. DM Sans and Lora are the two
  alternatives an owner can pick, so the choice of font is a real setting, not a fixed look.
- **The chit** is the one memorable element. It is defined (`.chit` in `index.css`) but **not applied to any screen yet**: applying it to the
  order cards is part of migrating Orders, and doing it here without touching the screens would have been decoration with no purpose.
- **Shadows.** Removing them makes everything flatter; the risk is a dull page. Accepted: borders carry the structure and the one raised
  shadow is kept for overlays, where elevation means something.
- **Adjusted from the plan:** the plan said "no decorative badges". The `Live` pill in the sidebar is kept, restyled as a plain neutral chip, because
  it tells the owner which page is live; the badge kit is down to four tones.

## What changed

**Tokens** (`index.css`, `tailwind.config.js`): ink / ink-muted / ink-subtle, paper, counter, line / line-strong, accent (+ strong, soft, on),
danger, warning, success (+ soft), two radii, one raised shadow, Public Sans. Every colour exists as a hex and as RGB channels so opacity modifiers
still work. Old `brand-*` and `status-*` names are kept as deprecated aliases that resolve to the tokens, so unmigrated screens already follow
the theme. Tailwind's radius steps all map onto the two radii and every ordinary shadow step is `none`, so those two rules reach every screen
at once. A global phone rule gives every control 44px and every text field 16px (`data-compact` opts out, never under 36px). One focus ring.
Reduced motion is respected.

**Theme model** (`lib/theme.ts`): `Theme = { accent, font, corners }`, defaults, `deriveThemeVars`, `applyTheme`. Whatever accent an owner picks is
darkened until it reads at 4.5:1 on white; "on accent" and the soft tint are derived, never chosen. 10 unit tests (readable for yellow, white, black,
neon and 8 other risky colours; invalid input falls back to the defaults; hex and channel twins stay in step). The dashboard keeps the
OrderPilot default: no owner theme is wired in yet and there is no editor.

**UI kit** (`components/ui`): button (one primary, one quiet, one destructive; 44px on phones; `navy` is now an alias of the primary so the same action is
never two colours), badge (four tones), card (flat), input (16px / 44px on phones, visible error state), password input, switch (44px tap area), tabs, table
(sentence-case headers), dialog, sheet, accordion, confirm modal, skeleton. Public props and exports are unchanged.

**App shell** (`components/layout`): sidebar with larger tap targets and a clear current page (soft accent tint and a bar), no uppercase group labels,
no purple, banners made flat and non-sticky with the same accent action button, and the top bar's menu button at 44px.

**Finding #1 fixed.** The floating "N things need your action" panel (it covered more than half of a phone, hid Save and Confirm, and swallowed taps) is now
a strip at the top of the page content: one line with the count and a Review / Hide toggle, open to the same Confirm / Reject / View / Verify /
Open chat actions. It never floats (a test asserts no `fixed`, `absolute`, `sticky`, `z-*` or `pointer-events-none` anywhere inside it), every control in it is
44px on a phone, and the sound, repeat, silence, viewed and dismissed behaviour is unchanged. The drag-to-move feature and its saved position went with
the popup.

**Related fixes found while capturing.**
- The order board's next-step button (Confirm / Start preparing / Mark ready) was navy while the same action in the alert was green (audit finding #7). It is the
  accent button now, and card buttons are 44px on phones.
- The menu item form's Save / Cancel stay visible at the bottom of the dialog while the long form scrolls (they were below the fold).
- **Render loop** (audit bug): `useCatalog` returned `data ?? []`, a new array on every render while the menu was loading, and `MenuItemForm`'s reset
  effect depends on it and sets state: "Maximum update depth exceeded". The hook now returns shared empty arrays. Two regression tests; with the old code the
  test run does not even finish (the loop hangs it), which is the proof that the test sees the bug.

## Verification

- `npx tsc --noEmit`: clean. `npm run build`: passes.
- `npx vitest run`: **128 files, 1,185 tests pass** (126 files / 1,155 tests before). Added: `theme.test.ts` (10), `menuItemFormRenderLoop.test.tsx` (2), and the
  alert strip tests (17 in `OrderAlertCenter.test.tsx`, 8 in `orderAlertViewAndPlacement.test.tsx`, which replaces `orderAlertViewAndDrag.test.tsx`: the drag tests
  were deleted on purpose because the popup no longer floats).
- Browser: disposable Postgres + the seeded stack, owner login, synthetic menu (14 items), 7 orders, 2 chats. Phone 390 and desktop 1440. 24 screens.

### Screenshots

- Before (audit, same restaurant and similar data): `docs/design/audit-screenshots/dash-*-390.png` and `-1440.png`.
- After: `docs/design/foundation-screenshots/after-<screen>-<width>.png` (full page) and `after-<screen>-viewport-<width>.png` (what is on screen without scrolling).
  Screens: login, overview, overview-strip-open, orders, order-drawer (see gaps), menu, menu-edit-item, inbox, inbox-conversation, billing, settings, analytics.
- Numbers per screen: `docs/design/foundation-screenshots/after-report.json`.

### Measured, honestly (phone 390, 10 screens)

| | Audit (before) | After |
|---|---|---|
| Controls under 44px | 46% (219 of 473) | 32% (134 of 419). **17% (38 of 225) without the two menu-catalog screens**, which are untouched tables of tiny controls |
| Distinct corner radii on one screen | up to 7 or 8 | 2 to 3 (5 on the open conversation) |
| Text blocks under 14px per screen | 47 | **47. Unchanged.** Screens set their own `text-xs` and `text-[11px]`; only the screen migration changes this |
| Distinct shadows on one screen | up to 5 or 6 | 1 to 7 (menu screens 6 to 7). **Not fixed**: the number counts focus-ring and ring-offset combinations that components still compose |
| Uppercase labels | many | 0 in the kit and shell; still 4 to 16 on overview, settings, analytics (screen-level) |
| Console errors | a 401 on `/kds/session` (kitchen display) | one 401 in the run; its source was not investigated |

The audit measured with its own script; mine counts the same things (interactive elements with a side under 44px, text elements under 14px,
distinct computed radii and shadows). They are comparable in size, not to the digit.

## What still looks generic (not done, on purpose or not yet)

1. **Overview**: icon chips behind every KPI, "New activity" and "0% vs yesterday" pills, "Revenue PKR 0" with 6 orders and no explanation.
2. **Orders**: the filter row (Source / Type / View + two count chips) is heavy; kanban column titles are still uppercase; the order is not drawn as a chit yet.
3. **Menu**: six header actions in several styles, a seven-column table on a phone, 47 small controls and 78 small-text blocks on one phone screen.
4. **Settings and Analytics**: uppercase field labels (16 on Settings); analytics still shows "100% automation" next to "0% takeover".
5. **Billing**: the big solid green wallet card is the heaviest block on the page and predates the tokens; it needs a lighter treatment in the Billing phase.
6. **Text under 14px** on every screen (47 per screen), the biggest remaining readability problem. It needs the screen migration, not another kit change.
7. **The phone order drawer** was not captured (the click on the card did not open it in my run). The strip no longer covers it, and the
   board's Confirm is a 44px accent button, but I have not seen the drawer's own Confirm on a phone.
8. **Theme**: only the loader exists; no editor, nothing wired into the dashboard, fonts DM Sans / Lora are not loaded yet (the font stack falls back).
9. No dark mode.

## Files

Changed: `frontend/index.html`, `frontend/tailwind.config.js`, `frontend/src/index.css`, `components/ui/{accordion,badge,button,card,confirm-modal,dialog,input,password-input,sheet,skeleton,switch,table,tabs}.tsx`,
`components/layout/{AppShell,AuthGuard,HeaderDateFilter,NotificationPopover,NotificationsModal,Sidebar,SuperAdminLayout,Topbar,WhatsAppReconnectBanner}.tsx`,
`features/alerts/OrderAlertCenter.tsx`, `features/orders/OrderBoardCard.tsx`, `features/catalog/MenuItemForm.tsx`, `hooks/useCatalog.ts`,
tests `OrderAlertCenter.test.tsx`, `prepaidWalletUi.test.tsx`.
New: `lib/theme.ts`, `scripts/migrate-tokens.py`, tests `theme.test.ts`, `menuItemFormRenderLoop.test.tsx`, `orderAlertViewAndPlacement.test.tsx`,
docs `TOKEN_MIGRATION.md` and this file. Deleted: `__tests__/orderAlertViewAndDrag.test.tsx` (replaced).
