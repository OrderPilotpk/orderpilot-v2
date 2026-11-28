# Storefront (webui): token migration guide

Foundation phase output. The shared primitives and the token layer are done; the storefront pages still use literal colours, radii and shadows. This document is the work list and the translation rules for the page-by-page phase, so each page can be migrated mechanically.

Counts were generated from `webui/src` (non-test files) after the foundation changes. "Before" is `HEAD` (develop `18a3735`).

## What changed already

| | Before | After |
|---|---|---|
| Hex colour literals in the shared primitives (`components/ui/*`) | 29 (button 18, input 5, checkbox 4, card 2) | 0 (a test now fails if one returns) |
| Hex literals in `index.css` as colours of the page | 4 | 0 literals in components; tokens only |
| Hex literals in pages, `App.tsx`, `dish-image.tsx` | 387 | **371** (not touched in this phase, except the store messages in `App.tsx`: 39 to 27) |
| Stray unused stylesheet `App.css` (184 lines, many hex values) | present | removed |
| Radius scale | 9 distinct | 2 tokens (`rounded-control`, `rounded-surface`) in primitives |
| Shadows in primitives | 3 kinds | 1 token (`shadow-raised`), dialogs only |

## Tokens (`src/index.css`)

Colours: `ink`, `ink-muted`, `ink-subtle`, `paper`, `counter`, `line`, `line-strong`, `accent`, `accent-strong`, `accent-soft`, `on-accent`, `danger(-soft)`, `warning(-soft)`, `success(-soft)`.
Shape: `rounded-control` (buttons, inputs, chips, badges), `rounded-surface` (panels, sheets, dialogs). Elevation: `shadow-raised` only for things that float.
Font: `font-sans` (set by the restaurant's theme). The restaurant can change `accent*`, the two radii and the font; nothing else.

`accent`, `accent-strong`, `accent-soft` and `on-accent` are derived together from the restaurant's accent by `src/lib/theme.ts`, which guarantees 4.5:1 contrast. Spec deviation (deliberate): the default soft tint is `#ecf5ef` and the hover shade `#0f5d2c`, not `#e6f4ea` / `#116a32`, because the specified tint gave the default green only 4.4:1 as text on it. A test checks that `index.css` defaults equal what the default theme derives.

## Remaining hard-coded values, per file

Columns: hex literals | `rounded-[..]` | named radii (`rounded-lg`, `xl`…) | `shadow-[..]` | named shadows (`shadow-sm`…) | arbitrary font sizes `text-[Npx]` | gradients | `backdrop-blur` | `uppercase`.

| File | hex | rounded-[] | rounded-named | shadow-[] | shadow-named | text-[Npx] | gradient | blur | uppercase |
|---|---|---|---|---|---|---|---|---|---|
| `features/storefront/customer-checkout-page.tsx` | 76 | 2 | 19 | 1 | 5 | 3 | 0 | 0 | 0 |
| `features/storefront/customer-menu-page.tsx` | 76 | 2 | 16 | 4 | 9 | 5 | 0 | 0 | 0 |
| `features/storefront/customer-order-tracking-page.tsx` | 71 | 0 | 10 | 1 | 2 | 3 | 0 | 1 | 1 |
| `features/storefront/customer-product-customization-dialog.tsx` | 57 | 0 | 5 | 0 | 0 | 1 | 0 | 0 | 3 |
| `features/storefront/customer-table-hub-page.tsx` | 33 | 0 | 27 | 0 | 7 | 4 | 0 | 0 | 3 |
| `features/storefront/customer-deal-dialog.tsx` | 28 | 0 | 5 | 0 | 0 | 1 | 5 | 0 | 1 |
| `App.tsx` | 27 | 0 | 5 | 0 | 1 | 0 | 0 | 0 | 0 |
| `components/dish-image.tsx` | 3 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 |
| **Total** | **371** | 6 | 87 | 6 | 24 | 17 | 5 | 1 | 8 |

43 distinct hex values; the 8 below are 70% of all uses.

## Translation rules: old to token

### Colours

| Old value(s) (uses) | Role | Token class |
|---|---|---|
| `#196e19` (88), `#16a34a` (13), `#15803d` (3) | brand green: buttons, links, selected borders, prices | `bg-accent` / `text-accent` / `border-accent`. With `/5` or `/10` opacity (selected-row tint) use `bg-accent-soft`. |
| `#145c14` (4), `#24552f` (3), `#005407` (2) | hover / pressed green | `bg-accent-strong` / `hover:bg-accent-strong` |
| `#141e17` (40), `#000000` (1) | primary text | `text-ink` |
| `#40493c` (49), `#59635a` (31), `#26323f` (2), `#304665` (4) | secondary text | `text-ink-muted` |
| `#707a6b` (5), `#95a093` (3), `#7a8678` (1), `#9bb09b` (1), `#647a9d` (2), `#5f7497` (1) | placeholder, tertiary, disabled | `text-ink-subtle` |
| `#bfcab8` (35), `#cbd8c7` (2), `#d8ddd2` (2) | borders of inputs and selectable rows | `border-line-strong` |
| `#d9e4d6` (20), `#dae6da` (3), `#e0ebe0` (1), `#e6ece5` (1), `#edf1eb` (3) | borders and dividers of panels | `border-line` |
| `#ebf7eb` (12), `#e5f1e5` (9), `#bfeec6` (7), `#a0f791` (1), `#3d6748` (1) | hover / selected / tinted background | `bg-counter` for neutral hover, `bg-accent-soft` for selected |
| `#f1fcf1` (8), `#f7fbf7` (2), `#f4f7f4` (3), `#f4fbf4` (1), `#eef3ff` (2), `#e7eeff` (1) | page and section backgrounds | `bg-counter` (page) or `bg-paper` (panel) |
| `#25d366` (2), `#1ebe5b` (1), `#20bd5a` (1) | WhatsApp brand green | keep as the only literal colours (WhatsApp buttons must look like WhatsApp). Wrap them in one `WhatsAppButton`. |
| `white`, `bg-white`, `text-white` on green | | `bg-paper`, `text-on-accent` |
| `red-*`, `amber-*`, `emerald-*` Tailwind palette classes | status | `text-danger` / `bg-danger-soft`, `text-warning` / `bg-warning-soft`, `text-success` / `bg-success-soft` |

### Shape and elevation

| Old | New |
|---|---|
| `rounded-sm`, `rounded-md`, `rounded-lg`, `rounded-[8..10px]` | `rounded-control` |
| `rounded-xl`, `rounded-2xl`, `rounded-3xl`, `rounded-[12..24px]` | `rounded-surface` |
| `rounded-full` | only for avatars, round icon badges and spinners |
| `shadow-sm`, `shadow-md`, `shadow-lg`, `shadow-xl`, `shadow-2xl`, `shadow-[..]` on ordinary panels | delete (the 1px `border-line` is the edge) |
| Shadow on a sticky bar, a floating cart button or a menu | `shadow-raised` |
| `backdrop-blur`, `bg-gradient-*`, `from-* to-*` | delete; flat `bg-paper` or `bg-counter` |

### Text

| Old | New |
|---|---|
| `uppercase tracking-wider` section labels (8) | sentence case, `font-semibold text-ink` |
| `text-[10px]`…`text-[13px]` (17) | `text-sm` (14px) or `text-xs` (12px, only for meta such as an order number) |
| Prices | `font-bold tabular-nums` |

### Primitives to use instead of hand-built markup

| Hand-built today | Use |
|---|---|
| Label + input + red text under it | `Field` (wires label, help text and `aria-describedby`/`aria-invalid`; error text is announced) |
| Radio and checkbox rows (size, extras, deal items) | `ChoiceGroup` (fieldset legend names the group; 44px rows; max-selected) |
| Quantity buttons with `size="icon-xs"` | `Stepper` (named buttons, min/max) |
| Yellow/red banner `div`s | `Notice` |
| "No results" blank areas | `EmptyState` with an action |
| Fixed-size centred modal | `Dialog` (bottom sheet on phones) with `DialogFooter` for the actions |
| Full-page "store unavailable / not found / could not load" | `StoreMessage` |
| Spinner / text while the store loads | `StorefrontLoading` |

## Suggested order for the page phase

1. `customer-menu-page.tsx` (76 hex): the worst audit finding is its 5,951 px phone layout. Change the layout first (compact rows, sticky category bar), then migrate colours in the same pass.
2. `customer-product-customization-dialog.tsx` and `customer-deal-dialog.tsx` (85): already on the new `Dialog`; swap their radio and checkbox rows for `ChoiceGroup`.
3. `customer-checkout-page.tsx` (76): `Field` for every input, visible reasons for a disabled "Place order", per-field errors on blur and on submit.
4. `customer-order-tracking-page.tsx` (71): remove the shop's bottom bar after ordering.
5. `customer-table-hub-page.tsx` (33, the most named radii: 27).
6. `App.tsx` remaining literal colours (27), mostly the trial-expired and table-QR screens: convert them to `StoreMessage`.

Guard: when a file is fully migrated, add it to a "tokens only" test (the same pattern as in `src/__tests__/primitives.test.tsx`) so a literal colour cannot come back.

## Caveats found while migrating

- The Radix `Checkbox` is a `button`: it takes its accessible name from a wrapping `<label>`. Every current call site is label-wrapped, so names are present; new code should use `ChoiceGroup`.
- `Button` sizes `icon-sm` and `icon-xs` are now 44 px like `icon`. Call sites that passed `className="size-8"` style overrides lose the fight with the size class or win it depending on CSS order; the page phase should remove those overrides.
- With the `round` corner style, a 24 px checkbox becomes a circle (radius 12 px). Acceptable; if it reads wrong in review, give the checkbox a fixed `rounded-control` cap.
