---
name: Modern Pakistani Commerce Operational System
colors:
  surface: '#f9f9ff'
  surface-dim: '#d0daf2'
  surface-bright: '#f9f9ff'
  surface-container-lowest: '#ffffff'
  surface-container-low: '#f0f3ff'
  surface-container: '#e8eeff'
  surface-container-high: '#dfe8ff'
  surface-container-highest: '#d9e3fb'
  on-surface: '#111c2d'
  on-surface-variant: '#3e4a3d'
  inverse-surface: '#273143'
  inverse-on-surface: '#ecf0ff'
  outline: '#6e7b6c'
  outline-variant: '#bdcaba'
  surface-tint: '#006e2d'
  primary: '#006b2c'
  on-primary: '#ffffff'
  primary-container: '#00873a'
  on-primary-container: '#f7fff2'
  inverse-primary: '#62df7d'
  secondary: '#4d6170'
  on-secondary: '#ffffff'
  secondary-container: '#cee2f4'
  on-secondary-container: '#526574'
  tertiary: '#0051d5'
  on-tertiary: '#ffffff'
  tertiary-container: '#316bf3'
  on-tertiary-container: '#fefcff'
  error: '#ba1a1a'
  on-error: '#ffffff'
  error-container: '#ffdad6'
  on-error-container: '#93000a'
  primary-fixed: '#7ffc97'
  primary-fixed-dim: '#62df7d'
  on-primary-fixed: '#002109'
  on-primary-fixed-variant: '#005320'
  secondary-fixed: '#d1e5f7'
  secondary-fixed-dim: '#b5c9db'
  on-secondary-fixed: '#081d2a'
  on-secondary-fixed-variant: '#364957'
  tertiary-fixed: '#dbe1ff'
  tertiary-fixed-dim: '#b4c5ff'
  on-tertiary-fixed: '#00174b'
  on-tertiary-fixed-variant: '#003ea8'
  background: '#f9f9ff'
  on-background: '#111c2d'
  surface-variant: '#d9e3fb'
  canvas-bg: '#F8FAF9'
  surface-card: '#FFFFFF'
  border-subtle: '#E5E7EB'
  text-dark: '#081D2A'
  text-slate: '#1E293B'
  text-muted: '#667085'
  text-placeholder: '#98A2B3'
  status-success: '#16A34A'
  status-warning: '#F59E0B'
  status-danger: '#EF4444'
  status-info: '#2563EB'
typography:
  display-lg:
    fontFamily: Inter
    fontSize: 32px
    fontWeight: '700'
    lineHeight: 40px
    letterSpacing: -0.02em
  display-lg-mobile:
    fontFamily: Inter
    fontSize: 26px
    fontWeight: '700'
    lineHeight: 34px
    letterSpacing: -0.015em
  headline-lg:
    fontFamily: Inter
    fontSize: 24px
    fontWeight: '600'
    lineHeight: 32px
    letterSpacing: -0.015em
  headline-md:
    fontFamily: Inter
    fontSize: 20px
    fontWeight: '600'
    lineHeight: 28px
    letterSpacing: -0.01em
  headline-sm:
    fontFamily: Inter
    fontSize: 16px
    fontWeight: '600'
    lineHeight: 24px
    letterSpacing: 0em
  body-lg:
    fontFamily: Inter
    fontSize: 16px
    fontWeight: '400'
    lineHeight: 24px
  body-md:
    fontFamily: Inter
    fontSize: 14px
    fontWeight: '400'
    lineHeight: 20px
  body-md-medium:
    fontFamily: Inter
    fontSize: 14px
    fontWeight: '500'
    lineHeight: 20px
  body-sm:
    fontFamily: Inter
    fontSize: 13px
    fontWeight: '400'
    lineHeight: 18px
  label-md:
    fontFamily: Inter
    fontSize: 12px
    fontWeight: '600'
    lineHeight: 16px
    letterSpacing: 0.02em
  label-sm:
    fontFamily: Inter
    fontSize: 11px
    fontWeight: '500'
    lineHeight: 14px
    letterSpacing: 0.01em
  mono-data:
    fontFamily: Inter
    fontSize: 13px
    fontWeight: '500'
    lineHeight: 18px
    letterSpacing: -0.01em
rounded:
  sm: 0.125rem
  DEFAULT: 0.25rem
  md: 0.375rem
  lg: 0.5rem
  xl: 0.75rem
  full: 9999px
spacing:
  sidebar-width: 250px
  topbar-height: 64px
  gutter-xs: 0.25rem
  gutter-sm: 0.5rem
  gutter-md: 1rem
  gutter-lg: 1.5rem
  gutter-xl: 2rem
  panel-inbox-left: 320px
  panel-inbox-right: 340px
  page-pad-desktop: 1.5rem
  page-pad-mobile: 1rem
---

## Brand & Style

This design system delivers a calm, high-efficiency operational workspace tailored for SMB business owners and operators across Pakistan (spanning restaurants, retail salons, e-commerce brands, medical clinics, and professional agencies). The design ethos balances the approachable directness of conversational WhatsApp commerce with the crisp discipline of modern utility dashboards.

### Aesthetic Style: Minimalist Utility SaaS (shadcn-inspired)
- **Visual Tenor**: Clean, utilitarian, and distraction-free. The interface avoids speculative tech tropes, complex gradients, or AI gimmicks. Instead, it prioritizes legibility, scannable tabular data, reliable form layouts, and high-contrast status feedback.
- **Operational Focus**: Designed to feel immediate and lightweight, enabling fast order turnaround, immediate human takeover of customer chats, and rapid inventory updates.
- **Localization Directness**: Native support for Pakistani currency formats (`PKR 52,430`), standard local phone formatting (`+92 3XX XXXXXXX`), and bilingual Roman Urdu / English conversation threads.

## Colors

The color palette is built around two primary visual pillars: WhatsApp-aligned Primary Green (`#16A34A`) and deep, structured Dark Navy (`#081D2A`). 

### Core Roles
- **Primary (`#16A34A`)**: The primary brand action color, used for affirmative buttons, primary checkmarks, active navigation pills, WhatsApp branding touchpoints, and positive performance metrics.
- **Secondary (`#081D2A`)**: The foundational structural tone, providing commanding weight for high-contrast dark sidebars, primary titles, and high-priority action toggles.
- **Canvas & Surfaces**: The background relies on an ultra-soft cool tint (`#F8FAF9`), contrasting sharply against pure white surface cards (`#FFFFFF`) framed by precise boundaries (`#E5E7EB`).
- **Semantic Feedback**:
  - **Success (`#16A34A`)**: Delivered orders, active listings, verified numbers, and connected bots.
  - **Warning (`#F59E0B`)**: Pending inquiries, low inventory thresholds, and waiting queues.
  - **Danger (`#EF4444`)**: Cancelled orders, inactive categories, and failed syncs.
  - **Info (`#2563EB`)**: In-transit packages, customer metadata chips, and system announcements.

## Typography

The typography is built entirely on `Inter` to provide maximum clarity across dense data tables, rapid chat bubbles, and business reports.

- **Numerics and Currency**: Currency values use `body-md-medium` or `headline-md` with tabular numerals enabled to maintain vertical alignment in order lists.
- **Chat Copy**: WhatsApp message bubbles utilize `body-md` with relaxed line spacing (1.42) to comfortably accommodate colloquial English, Roman Urdu abbreviations, and emoji tokens without line clipping.
- **Section Headers & Tables**: Column headers use uppercase or sentence-case `label-md` in `#667085`, maintaining a distinct visual gap from table cell content in `#081D2A`.

## Layout & Spacing

The layout is built on a high-density, multi-panel workspace architecture designed for desktop resolution (1280px+) with graceful single-column reflow for mobile devices.

### Structural Shell Architecture
- **Navigation Shell**: A fixed 250px vertical sidebar paired with a 64px horizontal top header containing workspace context switchers, global search (`Ctrl/Cmd + K`), and profile controls.
- **Three-Panel Omnichannel Inbox**:
  - Left panel (320px): Search, filters, conversation list, and read states.
  - Middle panel (Fluid): Interactive WhatsApp chat thread with AI/Operator status banner and multi-action composer.
  - Right panel (340px): Persistent customer profile, lifetime value stats, delivery address, order history, and quick action cards.
- **Data Densities**:
  - Tables use compact row padding (12px top/bottom) with rigid column boundaries.
  - Form grids run on a two-column desktop pattern that collapses into a single-column flow on viewports under 768px.

## Elevation & Depth

This system avoids dramatic skeuomorphic depth, drop shadows, or heavy blurs. Visual structure is maintained through crisp hairline borders and whisper-quiet elevation tiers.

### Depth Hierarchy
- **Level 0 (Canvas Base)**: Flat `#F8FAF9` without shadow or border.
- **Level 1 (Card & Content Blocks)**: Pure `#FFFFFF` resting on a 1px solid `#E5E7EB` perimeter border. A minimal resting shadow (`0 1px 2px 0 rgba(16, 24, 40, 0.04)`) provides baseline lift.
- **Level 2 (Dropdowns, Popovers & Tooltips)**: Subtle ambient blur (`0 4px 6px -2px rgba(16, 24, 40, 0.03), 0 12px 16px -4px rgba(16, 24, 40, 0.08)`) with a clean 1px border.
- **Level 3 (Slide-over Drawers & Dialogs)**: High-priority z-index layer (`0 20px 24px -4px rgba(16, 24, 40, 0.08), 0 8px 8px -4px rgba(16, 24, 40, 0.03)`), overlaid onto a 40% opacity neutral wash (`rgba(8, 29, 42, 0.4)`).

## Shapes

The design system adopts a balanced, functional corner radius convention that avoids both overly boxy brutalism and aggressive pill-shapes.

### Radius Scale
- **Cards and Containers (`12px`)**: Applied to all primary dashboard cards, Kanban lanes, modal dialogs, and large preview boxes.
- **Form Controls & Buttons (`8px - 10px`)**: Standardized 8px radius across input fields, select dropdowns, icon buttons, and primary action buttons.
- **Badges & Micro-elements (`6px` or `Full Round`)**: Status badges use a subtle `6px` radius or full `rounded-full` pill structure for numeric count indicators.
- **Chat Bubbles (`12px`)**: WhatsApp message bubbles use `12px` rounded corners, with the tail corner reduced to `2px` depending on message ownership (outbound vs. inbound).

## Components

### Buttons
- **Primary**: Solid background in `#16A34A` with white bold text, 8px border radius, and 8px–16px inner padding. Hover state shifts to `#15803D`.
- **Secondary / Outline**: Crisp 1px solid border in `#E5E7EB`, pure white background, and `#081D2A` label text. Hover applies `#F8FAF9`.
- **Destructive**: Subdued light red surface (`#FEF2F2`) with red outline and `#EF4444` label for secondary destructive actions; solid `#EF4444` with white text for irreversible confirmations.

### Form Inputs & Search Fields
- **Default State**: 1px solid `#E5E7EB` border, pure white fill, 8px border radius, placeholder text in `#98A2B3`.
- **Active / Focus State**: 1px solid `#16A34A` border with a subtle 2px tinted ring (`rgba(22, 163, 74, 0.15)`).
- **Prefix / Suffix Elements**: Integrated currency (`PKR`) and country dialing codes (`+92`) locked as non-editable muted text prefixes within the input group.

### Status Badges & Chips
- **Success / Active**: Soft green fill (`#DCFCE7`), deep green text (`#15803D`), 11px font size, semi-bold weight.
- **Pending / Warning**: Amber tint (`#FEF3C7`), dark amber text (`#B45309`).
- **Failed / Cancelled**: Pale red tint (`#FEE2E2`), dark red text (`#B91C1C`).
- **Informational**: Crisp pale blue tint (`#DBEAFE`), deep blue text (`#1D4ED8`).

### Tables & Data Lists
- Header row wrapped in `#F8FAF9` or clean border dividers with uppercase metadata labels.
- Subtle horizontal 1px hairline divider (`#E5E7EB`) between table rows.
- Table row hover state transitions background color smoothly to `#F8FAF9`.

### WhatsApp Chat & Human Handoff Banner
- Distinct visual demarcation between AI-handled customer interactions and human-operator takeovers.
- Outgoing business messages use a pale green wash (`#DCFCE7`) with right alignment; incoming customer queries use pure white cards with left alignment.
- Takeover banners use a high-visibility amber/coral alert ribbon pinned to the top of the chat panel, allowing immediate toggling between autonomous AI replies and direct operator responses.