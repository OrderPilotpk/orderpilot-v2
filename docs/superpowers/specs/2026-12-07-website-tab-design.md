# Website tab: basic storefront customization with live preview

Date: 2026-12-07. Status: revision 2 (owner feedback applied), waiting for final approval.

## Intent and why
Restaurant owners should be able to make their public storefront (the `webui` menu page) look like theirs, the way competitors let them: a brand colour, fonts, slider banners and an announcement bar. They do it in a new **Website** tab in the dashboard (`frontend`), with a phone-sized live preview that updates while they edit (desktop), and a full-screen preview button on mobile. Competitor parity, kept to basics. OrderPilot is an ordering-automation product, not a website builder.

## Goals
- New dashboard route/tab "Website" with: brand colour, heading font, body font, slider banners (max 5), announcement bar (text plus on/off toggle).
- Live preview: the real storefront in a phone frame, updated instantly from unsaved edits.
- Save Changes, Reset to defaults, and a warning when leaving with unsaved changes.
- Saved settings reach the real storefront through the existing menu response.

## Non-goals
- No theme picker or marketplace, no custom CSS, no drag-and-drop page builder, no advanced layouts.
- No corner style, logo size, pop-up banners or "hide item photos".
- No permanent live preview on mobile (a Preview button instead).
- No per-page or per-category customization.

## Anti-goals
- A second, hand-built fake menu in the dashboard that drifts from the real storefront.
- A pale brand colour that makes buttons or text unreadable (the contrast guard in `webui/src/lib/theme.ts` keeps applying).
- An owner creating a real order, payment or WhatsApp message while testing the preview.
- Any change to existing restaurants' behaviour, QR/table ordering, WhatsApp ordering, the public menu, billing or subscription rules.

## Constraints / what exists today
- `webui/src/lib/theme.ts` has `Theme {accent, font, corners}`, `parseTheme`, `readThemeFromPayload`, `applyTheme` (darkens pale accents to WCAG AA) and 3 fonts. Nothing on the backend stores or sends `theme`.
- `StorefrontController` (~line 129) builds `imageUrl` and `heroImageUrl` from `metadata.banner_url`; `customer-menu-page.tsx` (~line 874) builds a sliding hero from the cover plus dish photos.
- Business settings live in `business.metadata` (see `WorkspaceService`, `BusinessProfileService`); logo upload goes through `WorkspaceController::uploadLogo` / `BusinessLogoService`, served from `media/business-logos/{id}`.
- Dashboard routes are in `frontend/src/app/router.tsx` (both `/x` and `/app/x` variants).

## Approaches considered
- **A. Real storefront in an iframe, edits sent by postMessage. CHOSEN.** Exact look, nothing duplicated. Cost: a preview mode in `webui`.
- B. Save then reload the iframe. Simple, but not real-time.
- C. A mock menu inside the dashboard. Instant, but a second copy that drifts.

## Design

### Settings and storage
`business.metadata.website = { accent, headingFont, bodyFont, banners: [ {id} ... ], announcement: { enabled, text } }`, validated server side: hex colour; fonts from the allowed list; max 5 banners; announcement text max about 120 characters. No migration expected (metadata JSON).

**Fonts.** Two dropdowns (Heading, Body) offering the same 6 Google fonts: Poppins, DM Sans, Inter, Lora, Playfair Display, Montserrat. Defaults: heading Poppins, body DM Sans. The owner **may pick the same font for both**; only the defaults differ. `theme.ts` moves from one `font` to `headingFont` + `bodyFont` (a CSS variable each). Only the chosen fonts load; system-font fallback if Google Fonts is unreachable.

**Reset to defaults.** Sets draft values back to defaults (default colour, Poppins/DM Sans, no custom banners, announcement off); it only takes effect on the storefront after Save.

### Banners
- Storage is by **media id / storage key**, not free URLs. Each banner belongs to the business (stored under the business, with a business-scoped media route modelled on `media/business-logos/{id}`). On save, the backend verifies every banner id belongs to the same business and rejects others.
- Cleanup: removing a banner deletes its file; uploads never attached to a saved list (abandoned) are purged by a scheduled job after a grace period (e.g. 24 h).
- Specs (defined separately from the logo): recommended 1200 x 600 px (2:1); max 2 MB; JPG, PNG, WebP; max 5; auto-slide 5 seconds; reorder by drag and drop; server converts to WebP and optimizes. Images that are not 2:1 are cover-cropped, not rejected.
- **Storefront fallback order (backward compatible):** custom banners if any, else the restaurant's existing cover image (`metadata.banner_url`), else one static default image shared by all restaurants. Existing `banner_url` is never deleted or migrated away. The dish-photo slides are removed.

### Announcement bar
Text plus an enable/disable toggle. Shown as a bar at the top of the storefront only when enabled and non-empty. Turning it off keeps the text.

### Live preview (approach A)
- Dashboard (desktop): the real storefront in a phone-sized iframe beside the controls. Mobile: no permanent preview; a **Preview Website** button opens a full-screen preview of the unsaved changes.
- Storefront preview mode runs only inside an iframe with `?preview=1`. In preview mode: placing orders, payment initiation, WhatsApp redirects and production analytics are **disabled** (buttons visibly inert or intercepted), so a test cannot create real orders or messages.
- `postMessage` safety, both directions: check `event.origin` against an explicit allowlist (never `*`) **and** `event.source` (storefront accepts only from `window.parent`; dashboard accepts only from its own iframe's `contentWindow`).
- Embedding: the storefront may be framed only by authorized dashboard origins (CSP `frame-ancestors` / equivalent header limited to the preview route); normal storefront pages stay unframeable as they are today, unless they already allow framing.
- Messages carry the draft settings; the storefront applies them exactly as it applies server data.

### API
- Dashboard API: get and save website settings (owner/manager roles, like logo upload); banner upload and delete endpoints.
- Storefront menu response gains `theme` (`accent`, `headingFont`, `bodyFont`), `banners` (resolved URLs, after fallback), and `announcement` (only when enabled). Existing fields stay unchanged.
- No new subscription or billing gating on these endpoints beyond what the dashboard already enforces.

### Dashboard UI
Layout (wide screens): controls column (Brand Appearance: colour picker plus preset swatches, two font selects; Slider Banners; Announcement Bar with toggle; Reset to defaults; Save Changes) and the phone preview beside it. Unsaved-changes warning on route change and browser close.

## Backward compatibility
Restaurants without website settings render exactly as today except the dish-photo slides are gone (cover image, else the default image). Themes, QR/table ordering, WhatsApp ordering and the public menu are otherwise unchanged. Tests must cover: no settings, only `banner_url`, custom banners, and preview mode blocking orders.

## Left to the builder
Exact file/endpoint names; default image asset (the owner may supply one, otherwise a neutral placeholder); image conversion library; scheduled-cleanup mechanism; nav placement of the tab; tests (backend validation and ownership, storefront rendering and fallback, theme contrast, preview origin/source checks, preview blocking orders).
