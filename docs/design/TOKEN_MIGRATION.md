# Moving the screens onto the design tokens

Phase 1 (this foundation) defines the tokens and moves the **shared** files onto them: the UI kit (`components/ui`) and the app shell
(`components/layout`). The screens still use the old classes. This document is the plan for moving them, so each later phase is
mechanical instead of a redesign argument.

## What already works without touching a screen

- Every `brand-*` and `status-*` class now resolves to a token (see the `DEPRECATED aliases` block in `tailwind.config.js`). The 1,300+
  `brand-*` uses on screens therefore already follow the theme (accent, readable text) and the new neutral palette.
- Every Tailwind radius step maps onto two radii (`--radius-control` 8px, `--radius-surface` 12px), so `rounded-lg`, `rounded-xl`,
  `rounded-2xl`, `rounded-3xl` and `rounded-md` collapse into those two on every screen. A theme can change both at once.
- Every ordinary shadow (`shadow`, `shadow-sm`, `shadow-card`) is `none`; only `shadow-md` and up (menus, dialogs) use the one raised shadow.
- Phones get 44px controls and 16px inputs from one rule in `index.css` (opt out with `data-compact`, never below 36px).

## What the screens still do (the work left)

Counts are classes in non-test `.tsx` files under `frontend/src` (190 files), measured with `scripts/migrate-tokens.py`'s patterns:

| Pattern | Uses | Why it matters |
|---|---|---|
| `gray / slate / zinc / neutral` colour classes | 4,181 | Cool greys that are close to, but not, the tokens; invisible to a theme |
| Other palette colours (`rose, red, amber, blue, indigo, purple, ...`) | 1,885 | Status colours that should be `danger / warning / success`, plus blue, indigo and purple that have no meaning in this design |
| Arbitrary hex classes (`bg-[#16A34A]` ...) | 709 | Hard-coded brand colours; a theme cannot reach them |
| Direct green classes (`emerald / green / teal`) | 683 | The accent, hard-coded |
| Arbitrary text sizes (`text-[10px]` ...) | 824 | Most are under the 14px body floor |
| `uppercase` | 418 | Tracked all-caps micro-labels (the design uses sentence case) |

### Where it is concentrated (colour classes per file, top 15)

| File | Total | hex | green | gray | other |
|---|---:|---:|---:|---:|---:|
| `features/settings/SettingsPage.tsx` | 593 | 109 | 57 | 330 | 97 |
| `features/inbox/WhatsAppInbox.tsx` | 322 | 22 | 29 | 152 | 119 |
| `features/superadmin/finance/AccountProtectionSection.tsx` | 197 | 0 | 14 | 85 | 98 |
| `features/knowledge/KnowledgePage.tsx` | 170 | 26 | 14 | 97 | 33 |
| `features/settings/StorefrontCustomDomainSection.tsx` | 154 | 0 | 20 | 63 | 71 |
| `features/orders/OrderDetailDrawer.tsx` | 150 | 13 | 4 | 93 | 40 |
| `features/dashboard/RestaurantDashboard.tsx` | 146 | 10 | 24 | 76 | 36 |
| `features/superadmin/finance/FinanceCosts.tsx` | 132 | 0 | 18 | 74 | 40 |
| `features/superadmin/finance/RestaurantBillingSections.tsx` | 131 | 0 | 10 | 89 | 32 |
| `features/superadmin/pages/Business360DetailPage.tsx` | 129 | 0 | 27 | 15 | 87 |
| `features/clinic/AppointmentsPage.tsx` | 127 | 28 | 8 | 76 | 15 |
| `features/orders/OrdersKanban.tsx` | 127 | 4 | 10 | 73 | 40 |
| `features/superadmin/pages/PlatformSettingsPage.tsx` | 119 | 24 | 4 | 81 | 10 |
| `features/catalog/MenuPage.tsx` | 118 | 13 | 10 | 69 | 26 |
| `features/superadmin/ai/AiDiagnostics.tsx` | 116 | 15 | 1 | 86 | 14 |

By area: superadmin 2,388, settings 1,151, catalog 666, **orders 530**, **inbox 385**, ecommerce 359, **dashboard 337**, clinic 267,
salon 218, knowledge 170, inquiries 161, customers 148. The restaurant owner's daily screens are orders, inbox, catalog and dashboard
(about 1,900 of the 7,458 colour classes); that is the order to migrate them in.

## The mapping rule

| Old | New | Notes |
|---|---|---|
| `text-slate/gray-900, 800, 700` | `text-ink` | |
| `text-slate/gray-600, 500` | `text-ink-muted` | |
| `text-slate/gray-400, 300`, `placeholder-*` | `text-ink-subtle` | Never for body text: 4.6:1 on white at best |
| `bg-white` | `bg-paper` | |
| `bg-slate/gray-50, 100` | `bg-counter` | Page background and quiet fills |
| `border / divide / ring-slate/gray-100, 200` | `border-line` | |
| `border-slate/gray-300` | `border-line-strong` | Inputs, secondary buttons |
| `bg-[#16A34A]`, `bg-emerald/green-500, 600` | `bg-accent` | The one action colour |
| `hover:bg-[#15803D]`, `hover:bg-emerald/green-700` | `hover:bg-accent-strong` | |
| `bg-emerald/green-50, 100` | `bg-accent-soft` | Selected rows, soft highlights |
| `text-emerald/green-600 ... 800`, `text-[#16A34A]` | `text-accent-strong` | Links and positive text on white |
| `bg-rose/red-50, 100` / `text-rose/red-600 ... 800` / `border-rose/red-*` | `bg-danger-soft` / `text-danger` / `border-danger/30` | Errors, rejected, destructive |
| `bg-amber/yellow/orange-50, 100` / `text-amber-600 ... 900` | `bg-warning-soft` / `text-warning` | Waiting, needs attention |
| `bg-blue/sky/indigo-*`, `purple/violet-*`, `pink`, `cyan` | decide per use | Informational: neutral (`bg-counter text-ink`). A brand highlight: `accent`. Never keep a new colour family |
| `shadow-sm / shadow / shadow-card` on a surface | delete it | Flat surfaces carry a `border border-line` instead |
| `shadow-md ... shadow-2xl` | keep, only on menus, popovers and dialogs | Resolves to the single raised shadow |
| `rounded-2xl`, `rounded-3xl` | `rounded-xl` (surface) | Already identical in effect; clean it up when you touch the file |
| `text-[10px]`, `text-[11px]` | `text-xs` (12px) for meta, `text-sm` (14px) for anything people must read | The floor for body text is 14px |
| `uppercase tracking-wide / tracking-wider` labels | sentence case, `text-xs font-semibold text-ink-muted` | |
| gradients, `backdrop-blur`, icon chips behind every KPI | remove | Decoration with no information |

`frontend/scripts/migrate-tokens.py` applies the colour rows above that are safe to automate (gray, slate, green, red, amber, the brand
hex values). It never touches layout, copy, radius or shadow, and it does not rewrite the blue / indigo / violet / purple families.
Run it with `--dry-run` first, then review the diff and the screenshots; the rows marked "decide per use" and the type-size rows stay manual.

## Order of work

1. Orders (`OrdersKanban`, `OrderBoardCard`, `OrderDetailDrawer`): the order becomes the chit (`.chit` in `index.css`).
2. Inbox (`WhatsAppInbox`), then Dashboard (`RestaurantDashboard`), then Catalog (`MenuPage`, `MenuItemForm`, `DealsManagementSection`).
3. Settings (`SettingsPage` is one 593-class file: split it by section while migrating).
4. Everything else, with the SuperAdmin console last.

A screen is done when it has no `[#...]` class, no raw green, no `slate / gray` class, no text under 12px and no `uppercase`
label, and its phone screenshot has no control under 44px.
