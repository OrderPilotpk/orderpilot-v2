# Website Tab Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A dashboard **Website** tab where owners set brand colour, heading/body fonts, up to 5 slider banners and an announcement bar, with a live preview of the real storefront.

**Architecture:** Settings live in `business.metadata.website`; banner files in storage (logo pattern) referenced by id. The storefront menu response carries `theme`, `banners`, `announcement`; `webui` applies them. The dashboard embeds the real storefront (`?preview=1`) in an iframe and posts draft settings to it.

**Tech Stack:** Laravel (PHP 8.2, PHPUnit), React + Vite + Vitest in `webui/` (storefront) and `frontend/` (dashboard), TanStack Query in the dashboard.

**Spec:** `docs/superpowers/specs/2026-12-07-website-tab-design.md`

## Global Constraints
- Fonts allowed (both dropdowns, same list): `poppins`, `dm-sans`, `inter`, `lora`, `playfair-display`, `montserrat`. Defaults: heading `poppins`, body `dm-sans`. Same font for both is allowed.
- Default brand colour: `#15803d` (existing `DEFAULT_THEME.accent`). The `webui/src/lib/theme.ts` contrast guard (`readableAccent`) must keep applying.
- Banners: max 5; JPG/PNG/WebP only (no SVG); max 2 MB; recommended 1200x600 (2:1), cover-cropped never rejected for ratio; server converts to WebP; auto-slide 5 seconds; drag-and-drop reorder.
- Announcement: `{ enabled: bool, text: string }`, text max 120 characters, rendered as plain text (never HTML).
- Banner fallback order on the storefront: custom banners, else existing `metadata.banner_url`, else one static default image. `banner_url` is never deleted. Dish-photo slides are removed.
- Roles: `business.role:owner,manager` for write endpoints. No new billing/subscription gating.
- Preview mode: only when `?preview=1` and inside an iframe; disables placing orders, payment initiation, WhatsApp redirects, analytics. postMessage checked by exact `event.origin` allowlist (never `*`) AND `event.source`.
- Existing storefront fields, QR/table ordering, WhatsApp ordering and public menu behaviour stay unchanged.
- Abandoned (never-saved) banner uploads purged after 24 hours.

## Review Focus
- Another restaurant's banner id sent in a save request: rejected (422), nothing saved. (Task 3)
- Malformed or partial `metadata.website` (old/hand-edited, bad font, 7 banners, non-string text): storefront still renders with defaults per field, never errors. (Tasks 1, 3, 4)
- Announcement text containing `<script>` or HTML: shown as literal text. (Task 5)
- Preview message from a wrong origin, or from a window that is not the parent: ignored. (Task 6)
- Every banner image fails to load: storefront falls back to the default image, no broken-image icon. (Task 5)
- Restaurant with only `banner_url` and no website settings: sees its cover, one slide, no dish photos. (Tasks 3, 5)

## File Structure
Backend (`backend/`):
- Create `app/Services/WebsiteSettingsService.php`: defaults, normalize, validate-and-save, public payload (theme/banners/announcement with fallback).
- Create `app/Services/WebsiteBannerService.php`: store/delete/response/purge for banner files.
- Create `app/Http/Controllers/Api/V1/WebsiteSettingsController.php`: dashboard get/save/upload/delete.
- Create `app/Http/Controllers/Api/V1/WebsiteBannerController.php`: public media `show`.
- Create `app/Console/Commands/PurgeAbandonedWebsiteBanners.php` (+ schedule in `routes/console.php`).
- Modify `routes/api.php`, `StorefrontController.php` (menu response).
- Tests: `tests/Feature/WebsiteSettingsTest.php`, `WebsiteBannerTest.php`, `StorefrontWebsiteThemeTest.php`.

Storefront (`webui/src/`):
- Modify `lib/theme.ts`, `lib/api.ts` (types), `App.tsx`, `features/storefront/customer-menu-page.tsx`.
- Create `features/storefront/announcement-bar.tsx`, `lib/previewMode.ts`, `assets/default-banner.svg`.
- Tests: `__tests__/theme.test.ts` (extend), `websiteBranding.test.tsx`, `previewMode.test.tsx`.

Dashboard (`frontend/src/`):
- Create `features/website/WebsitePage.tsx`, `features/website/BannerList.tsx`, `features/website/PhonePreview.tsx`, `features/website/useWebsiteDraft.ts`, `api/website.api.ts`.
- Modify `app/router.tsx` (both `/website` and `/app/website`), `verticals/restaurant/config.ts` (nav item), `components/layout/navConfig.ts` (title + icon).
- Tests: `__tests__/websiteTab.test.tsx`.

---

### Task 1: Website settings model (defaults, normalize, validate)

**Files:**
- Create: `backend/app/Services/WebsiteSettingsService.php`
- Test: `backend/tests/Feature/WebsiteSettingsTest.php`

**Interfaces:**
- Produces:
  - `WebsiteSettingsService::FONTS` (const array of the 6 slugs), `::DEFAULTS` (`accent '#15803d'`, `headingFont 'poppins'`, `bodyFont 'dm-sans'`, `banners []`, `announcement ['enabled'=>false,'text'=>'']`).
  - `get(Business $business): array` returns normalized settings (every field falls back individually; banners are `[{id}]`, max 5; text coerced to string, trimmed, cut to 120).
  - `validate(array $input): array` throws `Illuminate\Validation\ValidationException` on bad accent (not `#rrggbb`), unknown font, >5 banners, text >120, non-bool enabled; returns clean array.

- [ ] **Step 1: Failing tests** in `WebsiteSettingsTest`: `test_defaults_when_metadata_empty`; `test_malformed_metadata_falls_back_per_field` (bad font, 7 banners, text as array → defaults/truncated, no exception); `test_validate_rejects_bad_accent_font_six_banners_long_text` (each a separate assertion that throws); `test_validate_accepts_same_font_for_heading_and_body`.
- [ ] **Step 2:** Run `cd backend && php artisan test --filter=WebsiteSettingsTest` → FAIL (class missing).
- [ ] **Step 3:** Implement the service above (pure PHP, no DB writes yet).
- [ ] **Step 4:** Run the same command → PASS.
- [ ] **Step 5:** Commit `feat(website): settings model with defaults and validation`.

### Task 2: Banner file storage, media route, purge command

**Files:**
- Create: `backend/app/Services/WebsiteBannerService.php`, `backend/app/Http/Controllers/Api/V1/WebsiteBannerController.php`, `backend/app/Console/Commands/PurgeAbandonedWebsiteBanners.php`
- Modify: `backend/routes/api.php` (next to `media/business-logos`), `backend/routes/console.php`
- Test: `backend/tests/Feature/WebsiteBannerTest.php`

**Interfaces:**
- Consumes: pattern of `BusinessLogoService` (private visibility, disk selection, `SafeUploadExtension`, cache headers).
- Produces:
  - `WebsiteBannerService::store(Business $b, UploadedFile $f): array{id:string,url:string}`: path `website-banners/{business id}/{uuid}.webp`; converts to WebP with GD `imagewebp` when available (cover-resize to max 1200x600 width-limited, never upscale), else stores the validated original; returns id (the uuid) and public url `/api/v1/media/website-banners/{business id}/{id}?v=`.
  - `delete(Business $b, string $id): void`, `exists(Business $b, string $id): bool`, `response(string $businessId, string $id): ?StreamedResponse`, `urlFor(Business $b, string $id): string`, `purgeAbandoned(Carbon $olderThan): int` (files in a business folder not referenced by that business's `metadata.website.banners` and older than the cutoff).
  - Public route `GET media/website-banners/{businessId}/{id}` (throttle like logos), `WebsiteBannerController::show`.
  - Artisan `website:purge-banners`, scheduled hourly, `withoutOverlapping`, `onOneServer`; cutoff 24 h.

- [ ] **Step 1: Failing tests** (`Storage::fake('public')`, helpers copied from `BusinessLogoStorageTest`): `test_store_returns_id_and_servable_url`; `test_delete_removes_file`; `test_purge_removes_only_unreferenced_files_older_than_24h` (referenced old file kept, unreferenced new file kept, unreferenced old file removed); `test_response_404_for_unknown_id_and_for_other_business`.
- [ ] **Step 2:** Run `php artisan test --filter=WebsiteBannerTest` → FAIL.
- [ ] **Step 3:** Implement service, controller, route, command and schedule entry.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `feat(website): banner storage, public media route and abandoned-upload purge`.

### Task 3: Dashboard API and storefront payload

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/WebsiteSettingsController.php`
- Modify: `backend/routes/api.php` (inside the workspace group near line 346), `backend/app/Services/WebsiteSettingsService.php`, `backend/app/Http/Controllers/Api/V1/StorefrontController.php` (menu, near line 129)
- Test: `backend/tests/Feature/WebsiteSettingsTest.php` (extend), `backend/tests/Feature/StorefrontWebsiteThemeTest.php`

**Interfaces:**
- Consumes: Task 1 service, Task 2 banner service.
- Produces (HTTP, all `business.role:owner,manager`, under the authenticated business group):
  - `GET website-settings` → `{ settings: {accent, headingFont, bodyFont, banners:[{id,url}], announcement:{enabled,text}}, defaults: {...}, storefrontUrl: string }` (`storefrontUrl` from `StorefrontUrlResolver::baseUrl`).
  - `PUT website-settings` body `{accent, headingFont, bodyFont, banners:[id...], announcement:{enabled,text}}` → same shape; 422 if validation fails or any banner id does not exist for this business; removed banners' files deleted after a successful save.
  - `POST website-settings/banners` (multipart `banner`; rules `required|file|image|mimes:jpg,jpeg,png,webp|max:2048`; 422 when the business already has 5 saved banners) → `{ id, url }`.
  - `DELETE website-settings/banners/{id}` → 204 (removes the file and the id from saved settings if present).
- Storefront `GET /storefront/{slug}/menu` additionally returns top-level `theme: {accent, headingFont, bodyFont}`, `banners: string[]` (already resolved with the fallback: custom urls, else `[metadata.banner_url]`, else `[]`; the default image is added by the storefront), `announcement: {text}|null` (only when enabled and non-empty). Existing keys unchanged.

- [ ] **Step 1: Failing tests:** `test_put_saves_and_get_returns_settings`; `test_put_with_other_business_banner_id_is_422_and_saves_nothing`; `test_staff_role_cannot_write`; `test_removed_banner_file_is_deleted_on_save`; `test_sixth_banner_upload_rejected`; `test_svg_upload_rejected`; in `StorefrontWebsiteThemeTest`: `test_menu_has_defaults_when_no_settings`; `test_menu_banners_fall_back_to_banner_url`; `test_menu_banners_custom_replace_banner_url`; `test_menu_announcement_hidden_when_disabled`; `test_menu_survives_malformed_website_metadata`; `test_existing_menu_fields_unchanged` (assert `restaurant.heroImageUrl` still present).
- [ ] **Step 2:** Run `php artisan test --filter="WebsiteSettingsTest|StorefrontWebsiteThemeTest"` → FAIL.
- [ ] **Step 3:** Implement controller, routes, `WebsiteSettingsService::save(Business, array)` and `::publicPayload(Business): array`; wire `publicPayload` into `StorefrontController::menu` without touching the existing keys.
- [ ] **Step 4:** Run → PASS; then `php artisan test --filter=Storefront` → PASS (no regressions).
- [ ] **Step 5:** Commit `feat(website): settings API and storefront payload`.

### Task 4: Storefront theme: two fonts

**Files:**
- Modify: `webui/src/lib/theme.ts`, `webui/src/__tests__/theme.test.ts`, `webui/src/index.css` (font variable names if the heading variable does not exist), `webui/src/lib/api.ts` (add `theme`, `banners`, `announcement` to `StorefrontCatalog`)

**Interfaces:**
- Produces: `Theme = { accent: string; headingFont: ThemeFont; bodyFont: ThemeFont; corners: ThemeCorners }`; `ThemeFont` = the 6 slugs; `THEME_FONTS` updated; `DEFAULT_THEME = { accent: '#15803d', headingFont: 'poppins', bodyFont: 'dm-sans', corners: 'soft' }`; `deriveThemeVars` outputs `--font-sans` (body) and `--font-heading`; `loadThemeFont` called for both fonts; `parseTheme` validates each field independently (an old payload with `font` is ignored, not an error). Headings (`h1`-`h3`, restaurant name, section titles) use `var(--font-heading)` via a base CSS rule.
- Consumes: Google Fonts URLs for `inter`, `playfair-display`, `montserrat`, `lora`, `dm-sans`; Poppins is already loaded in `index.html`.

- [ ] **Step 1: Failing tests** in `theme.test.ts`: `parseTheme` keeps valid heading/body, falls back per field on garbage, accepts same font for both; `deriveThemeVars` sets `--font-heading` and `--font-sans` to the matching stacks; `applyTheme` loads both fonts (two `link[data-theme-font]`, one when same); pale accent still darkened (existing test must still pass).
- [ ] **Step 2:** Run `cd webui && npx vitest run src/__tests__/theme.test.ts` → FAIL.
- [ ] **Step 3:** Implement. Update existing references to `Theme.font` (grep `\.font\b` and `font:` in `webui/src`).
- [ ] **Step 4:** Run `npx vitest run` (whole webui suite) → PASS; `npx tsc -p tsconfig.app.json --noEmit` → no errors.
- [ ] **Step 5:** Commit `feat(storefront): separate heading and body fonts in the theme`.

### Task 5: Storefront banners and announcement bar

**Files:**
- Create: `webui/src/features/storefront/announcement-bar.tsx`, `webui/src/assets/default-banner.svg` (neutral placeholder, 2:1)
- Modify: `webui/src/features/storefront/customer-menu-page.tsx` (`CoverCarousel`, `coverSlides` near lines 434 and 874), `webui/src/App.tsx` (pass `storeCatalog.banners` and `storeCatalog.announcement` to the page)
- Test: `webui/src/__tests__/websiteBranding.test.tsx`

**Interfaces:**
- Produces: `AnnouncementBar({ text }: { text: string })` renders a top bar with `role="status"`, text as a React text node (no `dangerouslySetInnerHTML`); the menu page takes new props `banners?: string[]` and `announcement?: { text: string } | null`.
- `CoverCarousel` slides = `banners` (max 5) or, when empty, `[defaultBannerUrl]`; interval changed 4500 to 5000 ms; images with `object-cover`; a failed image is dropped and, when none remain, the default image shows. Dish photos no longer feed the slider. Remove the now-unused `products`-derived slide code.

- [ ] **Step 1: Failing tests:** `test_slider_shows_only_uploaded_banners`; `test_no_banners_shows_default_image`; `test_dish_photos_never_in_slider`; `test_all_banners_failing_falls_back_to_default` (fire `error` on every img); `test_announcement_renders_text_literally` (text `<script>alert(1)</script>` appears as text, no script element); `test_announcement_absent_when_null`; `test_slides_advance_every_5000ms` (fake timers).
- [ ] **Step 2:** Run `cd webui && npx vitest run src/__tests__/websiteBranding.test.tsx` → FAIL.
- [ ] **Step 3:** Implement. Keep the existing pause-on-hover/focus and reduced-motion behaviour.
- [ ] **Step 4:** Run the full webui suite `npx vitest run` → PASS (existing storefront tests that assumed dish-photo slides are updated, and say so in the commit message).
- [ ] **Step 5:** Commit `feat(storefront): uploaded banners, default banner and announcement bar`.

### Task 6: Storefront preview mode

**Files:**
- Create: `webui/src/lib/previewMode.ts`
- Modify: `webui/src/App.tsx` (apply drafts; block ordering), `webui/src/features/storefront/customer-menu-page.tsx` / checkout only where a block cannot live in `App.tsx`
- Test: `webui/src/__tests__/previewMode.test.tsx`
- Config: `VITE_PREVIEW_ALLOWED_ORIGINS` (comma-separated exact origins; dev default `http://localhost:5173,http://127.0.0.1:5173`); add to `webui/README.md`.

**Interfaces:**
- Produces in `previewMode.ts`:
  - `isPreviewMode(): boolean` true only when `window.parent !== window` and `location.search` has `preview=1`.
  - `type PreviewDraft = { theme?: Partial<Theme>; banners?: string[]; announcement?: { text: string } | null }`.
  - `subscribePreview(onDraft: (d: PreviewDraft) => void, allowedOrigins?: string[]): () => void` accepts a `message` only when `event.origin` is in the list AND `event.source === window.parent` AND `event.data?.type === 'orderpilot:website-preview'`; payload re-validated with `parseTheme`, banners limited to 5 http(s)/blob/data-image URLs, text cut to 120.
  - It posts `{type:'orderpilot:preview-ready'}` to each allowed origin (not `*`) once subscribed.
- In `App.tsx`, when `isPreviewMode()`: merged draft overrides `storeCatalog` theme/banners/announcement; `handlePlaceOrder` returns early; payment initiation and WhatsApp `wa.me` links do nothing (link `href` removed, click prevented); any analytics call site found by `grep -rn "gtag\|fbq\|analytics" webui/src` is skipped; a small "Preview" pill shows. Framing: verify whether hosting config in `infra/aws` sends `X-Frame-Options`/`frame-ancestors` for the storefront; if it does, allow the dashboard origins; if it does not (nothing found in this repo), leave as is and note it in the commit message.

- [ ] **Step 1: Failing tests:** `isPreviewMode false outside iframe`; `message from allowed origin and parent is applied`; `message from wrong origin ignored`; `message from allowed origin but source not parent ignored`; `placing an order in preview mode does not call the API` (spy on `fetch`/`placeStorefrontOrder`); `wa.me link not clickable in preview`.
- [ ] **Step 2:** Run `npx vitest run src/__tests__/previewMode.test.tsx` → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the full webui suite and `tsc` → PASS.
- [ ] **Step 5:** Commit `feat(storefront): safe preview mode driven by the dashboard`.

### Task 7: Dashboard Website page: controls, save, reset, unsaved warning

**Files:**
- Create: `frontend/src/api/website.api.ts`, `frontend/src/features/website/useWebsiteDraft.ts`, `frontend/src/features/website/WebsitePage.tsx`
- Modify: `frontend/src/app/router.tsx` (both `website` routes, same wrapping as `settings`), `frontend/src/verticals/restaurant/config.ts` (nav item "Website", `Globe` icon), `frontend/src/components/layout/navConfig.ts` (`'/website': 'Website'` and icon map)
- Test: `frontend/src/__tests__/websiteTab.test.tsx`

**Interfaces:**
- Produces: `websiteApi.get(): Promise<WebsiteSettingsResponse>`, `.save(draft): Promise<WebsiteSettingsResponse>`, `.uploadBanner(file: File): Promise<{id:string;url:string}>`, `.deleteBanner(id: string): Promise<void>` (using `apiClient` from `./http`, endpoints from Task 3).
- `useWebsiteDraft()` returns `{ draft, saved, setField, reset(), save(), dirty, saving, isLoading }`; `reset()` sets the draft to server-provided `defaults` (banners `[]`, announcement disabled) without saving; `dirty` is a deep comparison with `saved`.
- `WebsitePage`: Brand colour (native colour input, hex text field, 8 preset swatches), Heading font and Body font selects (6 fonts, labels e.g. "Playfair Display"), Announcement bar (toggle plus text input with a 120 counter), "Reset to defaults", "Save Changes" (disabled when not dirty or saving). `beforeunload` handler and a router blocker prompt while `dirty`.

- [ ] **Step 1: Failing tests:** controls render with fetched values; changing colour enables Save and calls `save` with the new accent; Reset restores defaults without calling save; same font selectable for both; announcement text is capped at 120; dirty state registers a `beforeunload` handler and removes it after save.
- [ ] **Step 2:** Run `cd frontend && npx vitest run src/__tests__/websiteTab.test.tsx` → FAIL.
- [ ] **Step 3:** Implement; follow `StorefrontCustomDomainSection.tsx` and `SettingsPage.tsx` for component/UI conventions and query setup.
- [ ] **Step 4:** Run `npx vitest run` (frontend) and `npx tsc --noEmit` → PASS.
- [ ] **Step 5:** Commit `feat(dashboard): Website tab with colour, fonts, announcement, reset and unsaved warning`.

### Task 8: Banner manager and live preview

**Files:**
- Create: `frontend/src/features/website/BannerList.tsx`, `frontend/src/features/website/PhonePreview.tsx`
- Modify: `frontend/src/features/website/WebsitePage.tsx`, `frontend/src/features/website/useWebsiteDraft.ts`
- Test: `frontend/src/__tests__/websiteTab.test.tsx` (extend)

**Interfaces:**
- Consumes: Task 6 message contract (`type: 'orderpilot:website-preview'`, payload `{theme:{accent,headingFont,bodyFont}, banners:string[], announcement:{text}|null}`, ready message `orderpilot:preview-ready`), Task 7 hook.
- Produces:
  - `BannerList({ banners, onChange, onUpload, max = 5 })`: upload button (client checks type JPG/PNG/WebP and 2 MB with friendly messages; hint text "Recommended 1200 x 600 px (2:1), JPG, PNG or WebP, up to 2 MB"), thumbnails with remove, drag-and-drop reorder (HTML5 DnD with keyboard-accessible "Move left/right" buttons), disabled upload at 5. Uploads call `uploadBanner` immediately; the returned `{id,url}` joins the draft; remove only changes the draft (file deleted on Save).
  - `PhonePreview({ storefrontUrl, payload })`: phone-sized iframe on `${storefrontUrl}?preview=1`; waits for the ready message from `iframe.contentWindow` and origin = `new URL(storefrontUrl).origin`, then posts the payload with that exact `targetOrigin` on every change; ignores messages from other windows/origins. Shown from the `lg` breakpoint up; below it a "Preview Website" button opens the same component in a full-screen dialog with a Close button.

- [ ] **Step 1: Failing tests:** upload adds a banner and the 6th is blocked; oversized or wrong-type file shows an error and does not call the API; reorder changes draft order; changing colour posts a message to the iframe window with the exact `targetOrigin`; a ready message from another origin or window is ignored (no post); mobile Preview button opens the full-screen preview with the unsaved draft.
- [ ] **Step 2:** Run `npx vitest run src/__tests__/websiteTab.test.tsx` → FAIL on the new tests.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run frontend suite and `tsc` → PASS.
- [ ] **Step 5:** Commit `feat(dashboard): banner manager and live storefront preview`.

### Task 9: End-to-end verification

- [ ] **Step 1:** Backend `cd backend && php artisan test` → all pass. webui `npx vitest run` and `npx tsc -p tsconfig.app.json --noEmit`; frontend `npx vitest run` and `npx tsc --noEmit`; each passes with no new failures.
- [ ] **Step 2:** Run the app locally (backend, webui with `VITE_PREVIEW_ALLOWED_ORIGINS` set to the dashboard origin, dashboard). In the browser: open Website, change colour and fonts, upload 2 banners, toggle the announcement, and confirm the preview updates live without saving; reload, and confirm unsaved changes are gone; Save, and confirm the real storefront shows them; try ordering inside the preview and confirm nothing is sent; open the tab in a narrow window and confirm the Preview button works. Check a restaurant with only `banner_url` shows its cover and no dish slides.
- [ ] **Step 3:** Report what was verified and anything not exercised. Do not claim completion without this output.
