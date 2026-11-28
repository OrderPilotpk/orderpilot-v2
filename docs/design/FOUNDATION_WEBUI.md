# Storefront (webui) design foundation: what was built, what was checked, what is open

Branch `design/foundation`, directory `webui/` only. Pages were not rewritten: this phase builds the token layer, the restaurant theme system and the shared primitives so the page-by-page phase is mechanical (see `TOKEN_MIGRATION_WEBUI.md`).

## Result in numbers

| Check | Before | After |
|---|---|---|
| `tsc -b` | clean | clean |
| `eslint .` | clean | clean |
| Vitest | 12 files, 119 tests | **14 files, 182 tests**, all passing (no existing test needed to be loosened) |
| `vite build` | passes | passes |
| Hex colour literals in the shared primitives | 29 | 0 (a test fails if one comes back) |
| Distinct corner radii in primitives | 9 | 2 tokens |

## What changed

**Tokens** (`src/index.css`): ink / paper / counter / line colours, one accent set, danger / warning / success, two radii (`rounded-control`, `rounded-surface`), one elevation (`shadow-raised`, dialogs only), Public Sans. Base rules are now inside `@layer base`.

**Restaurant theme** (`src/lib/theme.ts`, 32 tests): `Theme = { accent, font: public-sans | dm-sans | lora, corners: sharp | soft | round }`. `deriveThemeVars` keeps the restaurant's accent when it is already readable and otherwise darkens it, same hue, until it reads as text on white and on its own soft tint (WCAG 4.5:1); white text or ink text is chosen by contrast, and the hover shade of a near-black accent is lightened instead. `parseTheme` and `readThemeFromPayload` validate every field separately (invalid hex, unknown font, script-like strings are ignored per field). `applyTheme` writes the CSS variables, loads a non-default font on demand, falls back to Public Sans if the font stylesheet fails, and keeps the browser `theme-color` in step. `App.tsx` applies `storeCatalog.theme` (optional, defensive), so the day the backend sends `theme` the storefront themes itself.

**Primitives** (`src/components/ui`, `src/components/store-message.tsx`, 31 tests): `Button` (one primary, secondary, ghost, destructive, link; every size a 44 px target), `Card` (flat, bordered, no shadow), `Input` + `Field` (label, help text and error wired with `for` / `aria-describedby` / `aria-invalid`; errors announced), `Checkbox` (24 px box, 44 px hit area), `ChoiceGroup` (native radios and checkboxes inside a fieldset with a legend; 44 px rows; max-selected), `Stepper` (buttons named after the item), `Badge`, `Notice` (in the page flow, never floating), `EmptyState`, `Dialog` (bottom sheet on phones, centred from `sm`; `DialogFooter` for actions), `StorefrontLoading` and `StoreMessage`.

**Wired in without restructuring `App.tsx`:** the loading screen no longer shows "Resolving tenant ... route contract" (it says "Opening the menu" / "Opening {name}"); "Store unavailable" is now "Online ordering is paused right now" with the restaurant's name, address, hours when known, and a Call button; "Store not found" and "could not load" use the same component; the two dialogs use the new sheet.

**Removed:** the unused template stylesheet `App.css` (184 lines).

## Deliberate deviations from the brief

- Default soft tint `#ecf5ef` and hover shade `#0f5d2c` (brief: `#e6f4ea`, `#116a32`). The brief's tint gave the default green 4.4:1 as text on it, below the 4.5:1 target; a test asserts `index.css` equals what the default theme derives.
- Icon button sizes `icon-sm` and `icon-xs` are 44 px, same as `icon`, to meet the target-size goal; the names stay so call sites compile.
- Radio buttons are native inputs (no new dependency); the Radix radio package is not installed.

## A real bug found and fixed along the way

The old base CSS (`a { color: inherit }`, `button { font: inherit }`) was **unlayered**, so it beat every Tailwind utility: buttons ignored `text-sm` / `font-medium`, and a link styled as a button kept the wrong text colour. The first screenshot of the new "Call the restaurant" button showed dark text on green. The base rules now live in `@layer base` (pre-existing defect, not caused by this phase).

## Visual evidence: honest status

Screenshots were captured on the disposable stack (390 and 1440 px) in several runs and I looked at: the menu home, the customization sheet, the cart/checkout, store-unavailable, the loading state, the three themes on the menu, and a sheet of every primitive. **The final screenshot folder was lost**: my last rerun began by deleting the previous set, and that rerun then failed because the `C:` volume ran out of space (0 MB free) and Docker stopped. So `docs/design/foundation-screenshots/` does not exist now. The capture tooling is preserved in `docs/design/capture-tools/` (README below) so the whole set can be regenerated once disk space is freed. The "before" set is the audit's `audit-screenshots/webui-*`.

What the screenshots showed before they were lost (my reading, not measured):

- **Primitives sheet (390, default theme):** coherent and flat. Fields have visible labels, help and red error text; radio and checkbox rows are 44 px with the selected row tinted; disabled option reads as disabled; the notices read as part of the page. No finding.
- **Customization dialog (390):** now a bottom sheet with rounded top corners and a 44 px close button; the footer with quantity, total and "Add to Cart" stays visible. Still open (page phase): the footer's quantity control is the page's old markup, and "Add to Cart" is disabled with no reason until a size is chosen.
- **Store unavailable (390):** shows "E2E Paid Kitchen is not taking online orders at the moment" with a Call button. This is where the cascade bug above was caught.
- **Themes (390):** the Lora face is clearly applied, the "+" add buttons take the accent (crimson; for light yellow `#fde047` the guard produced `#836f01`, 4.95:1, with white text) and the radius follows `round` / `sharp`. **The theme barely shows on the menu itself**, because the menu page still hard-codes `#196E19` in most places. That is expected in this phase and is the main reason the page phase must migrate colours, not just layout.
- **Menu home (390):** unchanged layout on purpose: still a ~5,650 px column of full-width image cards (audit finding 2).

## Not verified, and open items

1. **Order tracking screenshot is missing.** I could not place a throwaway order: first the restaurant was "closed" at the capture hour (fixed in the seed by opening hours), then `POST /storefront/{slug}/web-orders` for a **pick-up** order answered **500** on the throwaway API. I did not find the cause (the debug rerun died with the disk). It may be my seed (pick-up forced on the client only) or a real defect in pick-up web orders; it should be reproduced with `APP_DEBUG=true` before the checkout phase.
2. **Loading-state screenshot was not inspected**; it is covered by unit tests only.
3. **Checkout in pick-up mode** still shows "Delivery Details" as its heading and an address textarea (visible in the 1440 screenshot). Page phase.
4. **The pages still carry 371 hex literals** (`TOKEN_MIGRATION_WEBUI.md`); the theme cannot recolour them until they are migrated.
5. **With the `round` corner style a 24 px checkbox becomes a circle.** Acceptable; cap it if it reads wrong in review.
6. **Disk.** `C:` was at 0 MB free (Claude temp dir and Docker data live there). Nothing of mine was deleted to make room; `/tmp/e2e-*.log` and the Docker disposable images are the likely growth, and the user's machine needs attention before more stack runs.

## Regenerating the screenshots

`docs/design/capture-tools/` holds the throwaway tooling (nothing in it is part of the app): `make-runner.py` (turns `backend/scripts/e2e-run.sh` into a runner that seeds, starts the API and the webui, and runs the capture), `zz-seed-design.php` (synthetic menu, opening hours; goes to `backend/tests/E2E/`), `design-capture.mjs` (Playwright script; goes to the worktree root), `kit.html` and `kit.tsx` (primitives sheet; go to `webui/` and `webui/src/`). Run from `backend/` through `scripts/disposable-pg-test.sh --exec` with `E2E_API_PORT=8011 E2E_WEB_PORT=5198`; export `APP_DEBUG=true` to see the 500. Delete the copied files afterwards.
