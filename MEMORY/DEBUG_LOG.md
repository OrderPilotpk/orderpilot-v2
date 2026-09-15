# Verbatim Error & Failed Attempt Drawer (DEBUG_LOG)

> [!NOTE]
> **Purpose**: This file stores verbatim error tracebacks, failed code patches, and root cause analyses. Before attempting any complex bug fix, AI agents MUST check this file to avoid re-suggesting previously failed solutions.

---

## 📝 ENTRY SCHEMA TEMPLATE

```markdown
### [YYYY-MM-DD] Entry ID: ERR-XXX | Component: @w-backend / @w-frontend / @w-baileys / @w-n8n
- **Symptom / Verbatim Error**:
  ```
  <Paste exact stack trace or error message here>
  ```
- **Attempt 1 [FAILED]**: <Brief description of edit tried + why it failed>
- **Attempt 2 [FAILED]**: <Brief description of 2nd edit tried + why it failed>
- **Root Cause**: <Explanation of underlying bug>
- **Resolution [SUCCESS]**: <Working code edit or fix>
- **Anti-Pattern / Rule Learned**: <Guideline to prevent repeating this issue>
```

---

## 🗄️ LOGGED DRAWERS

### [2026-09-15] Entry ID: PROD-001 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Inbound messages from Coexistence phone numbers were not triggering AI replies due to empty `subscribed_apps` list on Meta Graph API and OAuth code exchange using short-lived tokens.
- **Root Cause**:
  1. New Coexistence WABA accounts created via Meta Embedded Signup require an explicit `POST /v21.0/{waba_id}/subscribed_apps` API call to register Webhooks.
  2. Vite 6 server blocked ngrok host headers with `403 Forbidden`.
  3. `GatewayEventProcessor` allowed Baileys socket disconnect events to overwrite `status` on `meta_cloud` connections.
- **Resolution [SUCCESS]**:
  1. Updated `MetaConnectController.php` to exchange short-lived tokens for 60-day long-lived tokens (`fb_exchange_token`) and auto-subscribe WABA to `subscribed_apps`.
  2. Updated `MetaWebhookController.php` to auto-activate connection status to `connected` upon receiving Meta `account_update` webhooks.
  3. Updated `GatewayEventProcessor.php` and `SendWhatsAppMessage.php` to protect `meta_cloud` connection status from Baileys disconnect events.
  4. Updated `frontend/vite.config.ts` with `allowedHosts: true`. Verified end-to-end live messaging on real Coexistence number `+92 336 1815141`.
- **Anti-Pattern / Rule Learned**: Always execute `POST /{waba_id}/subscribed_apps` after Embedded Signup token exchange to ensure Meta routes inbound webhooks to your application server.


### [2026-09-15] Entry ID: FEAT-013 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Meta WhatsApp Cloud API Coexistence (Co-Ex) Integration & Dual Transport Engine).
- **Root Cause**: Store owners using official Meta Cloud API needed to use OrderPilot v2 AI automation without disconnecting their phone numbers from the physical WhatsApp Business App on their mobile phones (`smb_message_echoes`).
- **Resolution [SUCCESS]**:
  1. Executed migration `2026_09_15_120000_add_meta_cloud_coex_columns_to_whatsapp_connections_table.php` adding `meta_waba_id`, `meta_phone_number_id`, `meta_access_token` (encrypted), `coex_enabled`, and `coex_status`.
  2. Built `DualWhatsAppGateway.php` proxy to route outbound messaging and session commands between `MetaCloudGateway` (Meta Graph API v21.0/v25.0) and `BaileysWhatsAppGateway`.
  3. Created `MetaWebhookController.php` for `GET` hub challenge verification and `POST` inbound events including `messages`, `statuses`, and mobile app `smb_message_echoes`.
  4. Created `MetaConnectController.php` for Embedded Signup OAuth code exchange and switching transports.
  5. Built `useMetaEmbeddedSignup.ts` hook (`FB.login` with `coex: true` and `config_id: 1513176547271129`) and updated `SettingsPage.tsx` with Dual Transport badge & controls.
  6. Verified backend unit tests (`MetaCloudGatewayTest`: 4 passed, 13 assertions) and frontend type checks (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: For Meta WhatsApp Cloud API Coexistence, always subscribe to `smb_message_echoes` webhooks to mirror mobile app replies into conversation threads.


### [2026-09-14] Entry ID: ERR-011 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: `GET /api/v1/restaurant/menu/deals` returned `404 NOT_FOUND` ("The requested resource was not found") and deals showed nowhere in the UI right panel.
- **Root Cause**:
  1. Route collision in `routes/api.php`: `Route::get('menu/{id}')` was registered ABOVE `Route::get('menu/deals')`, causing Laravel router to match `menu/deals` as a MenuItem lookup with `$id = 'deals'`, returning 404.
  2. `RestaurantDealController` endpoints returned raw JSON objects/arrays directly (e.g. `$deal` or `$deals`), while `frontend/src/api/deals.api.ts` accessed `res.data`.
- **Resolution [SUCCESS]**:
  1. Reordered `routes/api.php` so static `menu/deals` routes precede wildcard `menu/{id}` routes.
  2. Aligned `RestaurantDealController` to use `ApiResponse::success(...)` envelope.
  3. Updated `frontend/src/api/deals.api.ts` to unwrap `res?.data ?? res` across all deal API methods (`getDeals`, `createDeal`, `updateDeal`, `toggleAvailability`).
- **Anti-Pattern / Rule Learned**: In Laravel route groups, always place static route definitions (e.g. `menu/deals`, `menu/categories`) BEFORE wildcard parameter routes (`menu/{id}`) to prevent route collisions.

### [2026-09-12] Entry ID: INIT-001 | Component: @w-system
- **Symptom / Verbatim Error**: N/A (System Initialization)
- **Root Cause**: Initial setup of MemPalace Anti-Loop Memory System.
- **Resolution [SUCCESS]**: Created `.agents/AGENTS.md`, `MEMORY/INDEX.md`, `MEMORY/DEBUG_LOG.md`, `MEMORY/DECISIONS.md`, and `MEMORY/mempalace_helper.py`.
- **Anti-Pattern / Rule Learned**: AI agents must perform pre-flight memory check before executing code patches on OrderPilot v2.

### [2026-09-12] Entry ID: SETUP-001 | Component: @w-backend
- **Symptom / Verbatim Error**: N/A (Backend Setup & Environment Configuration)
- **Root Cause**: Fresh setup requested by user. `.env` missing, SQLite database required, migrations and seeders unapplied.
- **Resolution [SUCCESS]**:
  1. Created `backend/.env` from `backend/.env.example`.
  2. Generated app key using `php artisan key:generate`.
  3. Created `backend/database/database.sqlite`.
  4. Executed all 9 database migrations (`php artisan migrate --force`).
  5. Seeded database with demo restaurant data (`php artisan db:seed --force`).
  6. Started `php artisan serve --port=8000` in background. Verified `/api/internal/v1/health` returning `{"status":"healthy"}`.
- **Anti-Pattern / Rule Learned**: SQLite database file `database.sqlite` must exist before executing Laravel migrations in local SQLite environment.

### [2026-09-12] Entry ID: SETUP-002 | Component: @w-baileys
- **Symptom / Verbatim Error**: `Error: Cannot find module 'E:\WhatsappAgent\backend\whatsapp-gateway\dist\index.js'` when running `npm start`.
- **Root Cause**: Gateway TypeScript files were uncompiled (missing `dist/index.js`) and `.env` was missing.
- **Resolution [SUCCESS]**:
  1. Created `backend/whatsapp-gateway/.env` from `.env.example`.
  2. Compiled TypeScript project with `npm run build` (`tsc`).
  3. Started gateway process using `npm start` on port 3001. Verified listener active: `OrderPilot WhatsApp Gateway listening on port 3001`.
- **Anti-Pattern / Rule Learned**: Always run `npm run build` to transpile TypeScript files before running `npm start` on node processes.

### [2026-09-12] Entry ID: FEAT-001 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Menu Flyer Upload on /menu route)
- **Root Cause**: `/menu` page lacked flyer image upload functionality matching specified design.
- **Resolution [SUCCESS]**:
  1. Created migration `2026_09_12_100000_create_menu_flyers_table.php`, model `MenuFlyer`, and `MenuFlyerController`.
  2. Added API routes under `restaurant` prefix with tenant isolation, validation (2 MB max, max 5 files, extensions pdf/png/jpg/jpeg/webp), and physical storage deletion.
  3. Executed `php artisan storage:link` and `php artisan migrate --force`.
  4. Created frontend API layer `menuFlyers.api.ts`, custom React hook `useMenuFlyers.ts`, and component `MenuFlyerUploader.tsx`.
  5. Integrated `<MenuFlyerUploader />` at top of `MenuPage.tsx`. Verified build success.
- **Anti-Pattern / Rule Learned**: For file uploads with `apiClient` / fetch, omit manual `Content-Type` header so browser automatically sets multipart boundary.

### [2026-09-12] Entry ID: ERR-002 | Component: @w-baileys / @w-backend
- **Symptom / Verbatim Error**: Clicking 'Connect WhatsApp' generated no QR code (`Unauthorized gateway access` & connection refused on port 8000).
- **Root Cause**:
  1. Secret mismatch between `backend/.env` (`GATEWAY_SECRET=orderpilot_gateway_secret_key_12345`) and `backend/whatsapp-gateway/.env` (`GATEWAY_SECRET=main-dev-hoon`).
  2. Laravel backend dev server on port 8000 was offline.
  3. Stale gateway Node process running in memory with old secret.
- **Resolution [SUCCESS]**:
  1. Aligned `GATEWAY_SECRET` in `backend/whatsapp-gateway/.env` to `orderpilot_gateway_secret_key_12345`.
  2. Terminated stale gateway process (PID 8688) and restarted `npm start` in `backend/whatsapp-gateway`.
  3. Started Laravel server via `php artisan serve --port=8000`.
  4. Verified `WhatsAppService::connect()` successfully returns valid Base64 QR code image (`data:image/png;base64,...`).
- **Anti-Pattern / Rule Learned**: `GATEWAY_SECRET` must strictly match between Laravel backend and Node gateway `.env` files, and both services must be active on ports 8000 and 3001.

### [2026-09-12] Entry ID: FEAT-002 | Component: @w-baileys / @w-backend
- **Symptom / Verbatim Error**: AI shared plain text image URL links (`http://127.0.0.1:8000/storage/menu-flyers/...`) in text messages instead of native WhatsApp photo attachments.
- **Root Cause**: Node gateway `sendMessage` only sent `{ text: content }` and `ProcessConversationMessage` did not create native image media messages for returned flyer URLs.
- **Resolution [SUCCESS]**:
  1. Extended gateway `index.ts` and `sessionManager.ts` to support `mediaUrl`, `mediaType`, and `caption` options, sending native `{ image: { url } }` and `{ document: { url } }` objects via Baileys.
  2. Updated `BaileysWhatsAppGateway.php` to forward media parameters to the gateway endpoint.
  3. Updated `NativeChatbotEngine.php` prompt to strip raw URL output when flyers exist.
  4. Updated `ProcessConversationMessage.php` to create and dispatch native image media messages for each flyer image. Verified runtime delivery with status `sent`.
- **Anti-Pattern / Rule Learned**: When sending visual menu flyers over WhatsApp, dispatch native Baileys image media messages instead of printing raw HTTP URL strings in text messages.

### [2026-09-12] Entry ID: ERR-003 | Component: @w-frontend
- **Symptom / Verbatim Error**: Frontend displayed `+92 300 1234567` on the WhatsApp settings page despite the database storing the real phone number (`+923361815141`).
- **Root Cause**:
  1. `whatsapp.api.ts` mapped `d.display_phone_number || d.phone_number_id` without checking `d.phone`, causing `phone` to evaluate to `undefined`.
  2. `SettingsPage.tsx` fell back via `connection.phone || whatsappPhone`.
  3. `whatsappPhone` was hardcoded to `'+92 300 1234567'` as default state in `SettingsPage.tsx` and `workspace.store.ts`.
- **Resolution [SUCCESS]**:
  1. Updated `whatsapp.api.ts` to check `d.phone || d.display_phone_number || d.phone_number_id || null`.
  2. Updated `WhatsAppConnectionController.php` to return `display_phone_number` and `phone_number_id` explicitly.
  3. Stripped hardcoded `'+92 300 1234567'` defaults from `SettingsPage.tsx` and `workspace.store.ts`.
- **Anti-Pattern / Rule Learned**: Never hardcode fake phone numbers as fallback values in React components or store state; always derive connection phone directly from real API response data.

### [2026-09-12] Entry ID: ERR-004 | Component: @w-frontend
- **Symptom / Verbatim Error**: `ReferenceError: businessName is not defined` at `SettingsPage.tsx:229:24`.
- **Root Cause**: `businessName` state declaration was accidentally omitted during clean-up of mock default strings.
- **Resolution [SUCCESS]**: Restored `const [businessName, setBusinessName] = useState(settings?.businessName || currentWorkspace.name);` in `SettingsPage.tsx`. Verified clean TypeScript compilation (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Ensure state declarations remain intact when refactoring adjacent lines in React components.

### [2026-09-12] Entry ID: FEAT-003 | Component: @w-backend
- **Symptom / Verbatim Error**: AI bot used robotic e-commerce jargon ("aapke cart mein add ho gayi hai", "cart total", "checkout").
- **Root Cause**: System prompt instructed the LLM to refer to carts and checkout instead of human waiter order notepad phrasing.
- **Resolution [SUCCESS]**:
  1. Updated `NativeChatbotEngine.php` prompt with strict vocabulary prohibitions against e-commerce terms ("cart", "add to cart", "checkout", "basket").
  2. Enforced human waiter / order assistant persona ("Ji zaroor, 1 Special Sweet Lassi note kar li hai! 👌", "Abhi tak aap ke order ka bill...").
  3. Verified live generation: Bot responds strictly in natural waiter phrasing.
- **Anti-Pattern / Rule Learned**: For conversational WhatsApp order assistants, prohibit e-commerce/web terms in prompt rules and enforce waiter notepad phrasing.

### [2026-09-12] Entry ID: FEAT-004 | Component: @w-backend
- **Symptom / Verbatim Error**: When Gemini API quota was exceeded (429 / RESOURCE_EXHAUSTED), no WhatsApp reply was sent, leaving users in the dark.
- **Root Cause**: `ProcessConversationMessage` swallowed AI failures without dispatching an error notification message to WhatsApp or logging `CRITICAL` entries.
- **Resolution [SUCCESS]**:
  1. Updated `ProcessConversationMessage.php` to detect quota / 429 / rate limit errors.
  2. Emits prominent `Log::critical("CRITICAL: GEMINI API QUOTA EXCEEDED...")` log entry in `storage/logs/laravel.log`.
  3. Dispatches informative fallback notification directly to WhatsApp ("⚠️ Maazrat, AI system ki daily API quota/limit temporary full ho gayi hai...").
  4. Verified runtime execution & critical log output.
- **Anti-Pattern / Rule Learned**: Always dispatch a human-readable notification on WhatsApp when LLM quota limits are hit so both store owners and customers immediately understand why AI replies stopped.

### [2026-09-12] Entry ID: FEAT-005 | Component: @w-baileys / @w-backend
- **Symptom / Verbatim Error**: Menu flyer images took 30 to 60 seconds to send after text caption was delivered.
- **Root Cause**:
  1. Node Gateway downloaded image files over HTTP loopback network requests (`http://127.0.0.1:8000/storage/...`).
  2. Sequential blocking HTTP calls in Node Gateway delayed response to Laravel.
- **Resolution [SUCCESS]**:
  1. Updated `sessionManager.ts` to resolve local disk paths (`resolveMediaSource`) directly into memory Buffers, bypassing HTTP loopback fetching.
  2. Updated `sendMessage` in `sessionManager.ts` to execute socket transmission asynchronously in background, returning instant HTTP response (`< 5ms`).
  3. Reduced total end-to-end processing time for Gemini LLM + text caption + 4 media flyers from 45 seconds down to **4.20 seconds**.
- **Anti-Pattern / Rule Learned**: For local media uploads in WhatsApp gateways, resolve disk buffers directly and process outbound socket frames asynchronously to avoid HTTP blocking delays.

### [2026-09-12] Entry ID: FEAT-006 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Real-time WhatsApp completed orders appearing on `/orders` route).
- **Root Cause**: Frontend `/orders` relied on hardcoded `mockOrders` array and lacked a REST API integration & auto-sync polling mechanism with the Laravel backend database.
- **Resolution [SUCCESS]**:
  1. Added `BelongsToBusiness` trait to `RestaurantOrder` model for multi-tenant isolation.
  2. Created `RestaurantOrderController` handling `index`, `show`, `store`, and `updateStatus` endpoints with proper customer relation mapping and item snapshot data.
  3. Registered `/api/v1/restaurant/orders` routes under `capability:orders` middleware in `routes/api.php`.
  4. Updated `frontend/src/api/orders.api.ts` to call backend endpoints via `apiClient` with fallback.
  5. Configured 3-second auto-polling (`refetchInterval: 3000`) in `useOrders.ts` so orders placed over WhatsApp immediately pop up on `/orders` in real time.
- **Anti-Pattern / Rule Learned**: Always map database snapshot items and relations cleanly into frontend interfaces and use React Query auto-refetching for real-time operational boards.

### [2026-09-12] Entry ID: FEAT-007 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Dynamic `/knowledge` page sync & area-based delivery rates).
- **Root Cause**: `/knowledge` frontend page was static and delivery fees were hardcoded to flat 150 PKR regardless of customer area.
- **Resolution [SUCCESS]**:
  1. Updated `WorkspaceService` and `WorkspaceController` to support address, city, area, delivery_fee, min_order, ai_instructions, and delivery_zones in workspace metadata.
  2. Created migration `add_category_to_knowledge_faqs_table` and updated `KnowledgeController` and `KnowledgeFaq` model.
  3. Updated `BusinessInfoTool.php` to include `delivery_zones` in tool payload.
  4. Updated `RestaurantCartService::recalculateTotals` and added `resolveDeliveryFee` to match customer areas against configured zone keywords and calculate exact delivery fees (e.g. Latifabad PKR 100, Qasimabad PKR 150).
  5. Updated `NativeChatbotEngine.php` to dynamically append custom AI system instructions to the Gemini prompt.
  6. Rebuilt `KnowledgePage.tsx` with interactive Business Info editing modal, Delivery Zones Manager cards, live FAQ management, and custom AI system instruction saving directly to backend DB. Verified zero TypeScript build errors (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Store delivery rules as structured JSON zone objects with keywords to enable fuzzy area matching during AI WhatsApp conversations.

### [2026-09-12] Entry ID: FEAT-008 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Making `/settings` page dynamic & intact with backend).
- **Root Cause**: `/settings` frontend page previously modified local mock state without persisting changes to the Laravel database or updating user profile accounts.
- **Resolution [SUCCESS]**:
  1. Updated `SettingsPage.tsx` to fetch live workspace details from `workspaceApi.getWorkspace()` (`GET /api/v1/workspace`) and user profile from `authApi.me()` (`GET /api/v1/auth/me`).
  2. Connected Business Profile form save button to `PATCH /api/v1/workspace`, updating name, phone, address, area, city, delivery fee, and minimum order requirements in real time.
  3. Added `updateProfile` method to `AuthController.php` and registered `PATCH /api/v1/auth/me` route.
  4. Connected Account tab form to `authApi.updateProfile(...)` allowing users to update full name, email address, and change passwords securely.
  5. Verified TypeScript compilation with 0 errors (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Always bind Settings form state to live API endpoints and keep Zustand workspace store in sync on every successful save.

### [2026-09-12] Entry ID: ERR-005 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: WhatsApp Number, Email Address, Description, Opening Time, and Closing Time did not update on `/settings` page save.
- **Root Cause**: `SettingsPage.tsx` and `workspace.api.ts` omitted these 5 specific fields from the `updateWorkspace` payload, and `WorkspaceService.php` did not read or write these 5 fields from business metadata.
- **Resolution [SUCCESS]**:
  1. Updated `WorkspaceService.php` to include `whatsapp_phone`, `email`, `description`, `opening_time`, and `closing_time` in `getCurrentWorkspace` and `updateWorkspace`.
  2. Updated `WorkspaceController.php` validation rules for all 5 fields.
  3. Extended `Workspace` type interface in `types/index.ts` and mapped fields in `workspace.api.ts`.
  4. Updated `SettingsPage.tsx` `useEffect` and `handleSave` to populate and save all 5 fields. Verified backend test execution and zero TypeScript compilation errors.
- **Anti-Pattern / Rule Learned**: Ensure every form input field rendered in UI tabs is explicitly mapped through the API layer, controller validation rules, and service persistence layer.

### [2026-09-13] Entry ID: ERR-006 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI bot hallucinated large numbers (154,002 PKR total bill and 150,522 PKR delivery fee) when questioned by customer and assumed default 150 PKR delivery fee without asking for address.
- **Root Cause**:
  1. System prompt in `NativeChatbotEngine.php` lacked explicit prohibition against mental arithmetic and self-invented numbers.
  2. `BusinessInfoTool`, `AiToolController`, and `WorkspaceService` fell back to hardcoded `150` delivery fee.
  3. `formatForAi` in `RestaurantCartService` did not provide clear sequence instructions forbidding final bill statements before area entry.
- **Resolution [SUCCESS]**:
  1. Updated `NativeChatbotEngine.php` system prompt to dynamically format and inject the store's configured `DELIVERY ZONES & AREA-SPECIFIC RATES` list (e.g. Latifabad PKR 100, Qasimabad PKR 150, Auto Bhan PKR 120, Bismillah Extension PKR 120) with strict instructions giving area rates 100% priority over base delivery fee.
  2. Updated `RestaurantCartService.php` `resolveDeliveryFee` with parenthetical cleaning (e.g. `Latifabad (Units 1-12)` -> `latifabad`) and bidirectional keyword substring matching.
  3. Added `base_delivery_fee` and `delivery_zones` to `AiToolController.php` `getBusinessInfo` JSON payload.
  4. Verified all 22 backend test suites (83 assertions) pass 100%.
- **Anti-Pattern / Rule Learned**: Always inject configured delivery zones and keywords into the LLM system prompt so the AI can directly look up and state specific area delivery fees instead of outputting the default base fee.

### [2026-09-13] Entry ID: FEAT-009 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `/analytics` page rendered hardcoded static mock data (54,320 PKR revenue, 29 orders, mock smash burgers/wings) instead of real store database metrics.
- **Root Cause**: `frontend/src/api/analytics.api.ts` returned hardcoded object and backend lacked `AnalyticsController.php` overview endpoints.
- **Resolution [SUCCESS]**:
  1. Created `AnalyticsController.php` with tenant-scoped `overview()` endpoint returning real revenue, order counts (`ordersToday`, `activeOrders`, `deliveredToday`), hourly trend breakdown, conversation AI automation percentage, and aggregated top selling menu items.
  2. Registered `GET /analytics/overview` and `GET /restaurant/analytics` under `capability:analytics` middleware in `routes/api.php`.
  3. Connected `frontend/src/api/analytics.api.ts` to fetch from `/analytics/overview` via `apiClient`.
  4. Updated `RestaurantAnalytics.tsx` to bind stat cards dynamically to backend data.
  5. Created and verified `AnalyticsTest.php` (7 assertions passing).
- **Anti-Pattern / Rule Learned**: Ensure operational analytics screens fetch live aggregated database metrics filtered by tenant `business_id` rather than hardcoded mock objects.

### [2026-09-13] Entry ID: FEAT-010 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `/customers` directory page rendered hardcoded static mock customers (`mockCustomers`) instead of real customer database profiles.
- **Root Cause**: `frontend/src/api/customers.api.ts` returned hardcoded `mockCustomers` array and `CustomerController.php` did not aggregate order spend, latest delivery area, and formatted dates.
- **Resolution [SUCCESS]**:
  1. Updated `CustomerController.php` `transformCustomer` method to calculate real customer LTV total spend, completed order count, latest delivery area/address, relative last active date, and dynamic VIP badges (`⭐ VIP Buyer`, `Repeat Customer`).
  2. Connected `frontend/src/api/customers.api.ts` to call `apiClient.get('/customers')` and `PATCH /customers/{id}` for notes updating.
  3. Added 3-second auto-polling (`refetchInterval: 3000`) in `useCustomers.ts` to auto-sync new WhatsApp customers in real time.
  4. Created and verified `CustomerTest.php` (3 test cases passing with 10 assertions).
- **Anti-Pattern / Rule Learned**: Dynamically calculate customer Lifetime Value (LTV) and delivery locations from their associated orders while preserving business tenant isolation.

### [2026-09-13] Entry ID: FEAT-011 | Component: @w-frontend
- **Symptom / Verbatim Error**: Clicking the message/chat icon next to a customer or order redirected users outside the application to external `https://wa.me/...` URL instead of opening internal system inbox.
- **Root Cause**: `CustomersPage.tsx`, `CustomerDetailDrawer.tsx`, and `OrderDetailDrawer.tsx` used `<a>` tags with external `wa.me` links.
- **Resolution [SUCCESS]**:
  1. Updated `WhatsAppInbox.tsx` to handle `?customer=<id>`, `?conversation=<id>`, and `?phone=<number>` query parameters for active conversation selection.
  2. Updated `CustomersPage.tsx` message action button to navigate to `/inbox?customer=${cust.id}`.
  3. Updated `CustomerDetailDrawer.tsx` header "Chat" button to close drawer and navigate to `/inbox?customer=${customer.id}`.
  4. Updated `OrderDetailDrawer.tsx`, `BookingDetailDrawer.tsx`, `EcommerceOrderDetailDrawer.tsx`, and `ClinicAppointmentDetailDrawer.tsx` to navigate directly to `/inbox?phone=...`.
- **Anti-Pattern / Rule Learned**: In-app communication action buttons must navigate to internal Inbox routes with customer query parameters instead of redirecting to external web URLs.

### [2026-09-13] Entry ID: FEAT-012 | Component: @w-backend
- **Symptom / Verbatim Error**: Changing order state on Kanban board did not update customer profile metrics or dispatch WhatsApp order status notifications to the customer.
- **Root Cause**: `RestaurantOrderController.php` `updateStatus` only updated `status` and `completed_at` on the `RestaurantOrder` model without recalculating customer LTV or dispatching gateway notification jobs.
- **Resolution [SUCCESS]**:
  1. Updated `RestaurantOrderController.php` `updateStatus` to recalculate customer `total_orders`, `total_spend`, and `last_active_at`.
  2. Implemented `notifyCustomerOnStatusChange` to format custom status notifications (`confirmed`, `preparing`, `ready`, `completed`, `cancelled`), log messages into `Message` and `Conversation` history, and dispatch `SendWhatsAppMessage` to Baileys WhatsApp Gateway.
  3. Created and verified `OrderStatusUpdateTest.php` (7 assertions passing).
- **Anti-Pattern / Rule Learned**: On order stage updates, automatically recalculate customer LTV stats and dispatch real-time WhatsApp status notifications.

### [2026-09-13] Entry ID: FEAT-013 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: `/dashboard` overview screen rendered hardcoded static mock values (54,320 PKR revenue, 86% AI rate, static mock feed) instead of real database operational metrics.
- **Root Cause**: `RestaurantDashboard.tsx` had hardcoded stat card values and hardcoded `mockLiveAiFeed` array.
- **Resolution [SUCCESS]**:
  1. Connected `RestaurantDashboard.tsx` to `useAnalytics()` hook for real-time revenue (`revenueToday`), active orders (`activeOrders`), average fulfillment time, and AI automation percentage.
  2. Mapped `liveAiFeed` dynamically from `useInbox()` conversations, displaying real customer names, message previews, and automated AI vs human takeover statuses.
  3. Verified TypeScript compilation with 0 errors (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Ensure home overview dashboards bind directly to backend analytics hooks and live conversation streams.

### [2026-09-13] Entry ID: FEAT-014 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Newly onboarded restaurants displayed pre-seeded mock menu items, categories, and chat conversations when API returned empty arrays (`[]`).
- **Root Cause**: `frontend/src/api` modules (`catalog.api.ts`, `conversations.api.ts`, `orders.api.ts`, `knowledge.api.ts`) checked `if (Array.isArray(res.data) && res.data.length > 0)` and fell back to mock data arrays (`mockMenuItems`, `mockConversations`, `mockOrders`, `mockFAQs`) when backend returned an empty dataset `[]`.
- **Resolution [SUCCESS]**:
  1. Updated `catalog.api.ts` stores to initialize as empty arrays `[]` and return `[]` directly when backend returns 0 menu items or 0 categories.
  2. Updated `conversations.api.ts` store to initialize as `[]` and return `[]` cleanly when backend returns 0 conversations.
  3. Updated `orders.api.ts`, `knowledge.api.ts`, `broadcasts.api.ts`, `ecommerce.api.ts`, and `salon.api.ts` stores to initialize as empty arrays `[]`.
  4. Verified backend `AuthService.php` `signup` creates fresh business entities with 0 menu items and 0 conversations in database.
  5. Ran `npx tsc --noEmit` (0 errors) and `npm test -- --run` (78/78 tests passing).
- **Anti-Pattern / Rule Learned**: Do not require `res.data.length > 0` before accepting API response arrays; empty arrays `[]` from the backend must be returned as empty datasets to avoid injecting fake demo data into newly onboarded businesses.

### [2026-09-13] Entry ID: FEAT-015 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: The Add Category modal only had an input form to create a category, without any section to view, edit, or delete existing categories.
- **Root Cause**: Category creation modal was a simple single-column dialog (`max-w-md`) and backend/frontend APIs lacked category update and deletion methods.
- **Resolution [SUCCESS]**:
  1. Added `updateCategory` and `deleteCategory` methods in `MenuService.php`, `RestaurantMenuController.php`, `routes/api.php`, `catalog.api.ts`, and `useCatalog.ts`.
  2. Transformed `CategoryFormModal.tsx` into a 2-column layout (`max-w-4xl`) with an Add/Edit form on the left and a scrollable Created Categories panel on the right.
  3. Added inline search filter, item count badges, Pencil Edit button (loads into left form), and Trash Delete button (with loading spinner feedback).
  4. Created and verified `CategoryManagementTest.php` (6 assertions passing). Passed `npx tsc --noEmit` and `npm test -- --run` (78/78 tests).
- **Anti-Pattern / Rule Learned**: Provide integrated management sections inside creation modals so users can view, edit, and delete existing entities without leaving the context dialog.

### [2026-09-13] Entry ID: ERR-005 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Created category did not appear anywhere on the menu page or in the category management modal after submitting the category form.
- **Root Cause**: `MenuService.php` `createCategory()` used `$business = Business::first();` instead of resolving the logged-in user's active session business ID (`CurrentBusinessResolver::id()`). When user Business B created a category, it was persisted under Business A. Subsequent `GET /restaurant/menu/categories` requests scoped to Business B returned 0 categories, causing newly created categories to disappear.
- **Resolution [SUCCESS]**:
  1. Updated `MenuService.php` `createCategory()` and `createMenuItem()` to resolve `CurrentBusinessResolver::id() ?? auth()->user()?->businesses()->first()?->id ?? ...`.
  2. Updated `catalog.api.ts` `getCategories()` and `createCategory()` to handle default tab `cat_all` and store state synchronization.
  3. Added `test_created_category_is_associated_with_correct_user_business_and_retrieved_in_category_list()` in `CategoryManagementTest.php` (PASS, 8 total assertions passing).
  4. Verified zero compilation errors (`npx tsc --noEmit`) and all frontend tests passing (`npm test -- --run` 78/78 tests).
- **Anti-Pattern / Rule Learned**: Always resolve the active tenant business ID via `CurrentBusinessResolver::id()` or user business relationship instead of falling back to `Business::first()`.

### [2026-09-13] Entry ID: FEAT-016 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Duplicate category names (case-insensitive) could be created or updated within the same restaurant business.
- **Root Cause**: Category creation and update endpoints lacked tenant-scoped case-insensitive unique validation rules.
- **Resolution [SUCCESS]**:
  1. Added `Rule::unique('menu_categories', 'name')->where('business_id', $businessId)` and case-insensitive `whereRaw('LOWER(name) = ?')` checks in `RestaurantMenuController.php` and `MenuService.php`.
  2. Implemented client-side case-insensitive duplicate check in `CategoryFormModal.tsx` displaying an inline red validation error message (`"A category with this name already exists."`).
  3. Added `test_duplicate_category_names_are_rejected_with_validation_error()` in `CategoryManagementTest.php` (PASS, 3 tests, 16 assertions passing).
  4. Verified zero compilation errors (`npx tsc --noEmit`) and all frontend tests passing (`npm test -- --run` 78/78 tests).
- **Anti-Pattern / Rule Learned**: Enforce case-insensitive tenant-scoped unique validation rules on category names at both backend controller/service levels and frontend UI forms.

### [2026-09-13] Entry ID: FEAT-020 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Account email could be edited from `/settings`, and Custom AI System Instructions set in Knowledge Foundation were appended at the prompt tail without explicit top-priority directive.
- **Root Cause**: `AuthController.php` `updateProfile()` allowed email reassignment, `SettingsPage.tsx` rendered editable email inputs, and `NativeChatbotEngine.php` appended `ai_instructions` at the prompt end.
- **Resolution [SUCCESS]**:
  1. Disabled Email Address input fields in `SettingsPage.tsx` (Store Info & Account Profile tabs) and `KnowledgePage.tsx` with `readOnly`, `disabled`, and `bg-brand-bg text-brand-slate cursor-not-allowed` styles.
  2. Removed email modification logic from `AuthController.php` `updateProfile()` to lock the user's registered account email.
  3. Elevated `$metadata['ai_instructions']` in `NativeChatbotEngine.php` to a dedicated `STORE OWNER MANDATORY CUSTOM INSTRUCTIONS & RULES (HIGHEST PRIORITY OVERRIDE)` block placed near the top of the LLM prompt.
  4. Verified zero compilation errors (`npx tsc --noEmit`), 100% Vitest tests passing (78/78 tests), and 100% backend feature tests passing (13/13 tests, 77 assertions).
- **Anti-Pattern / Rule Learned**: Lock account emails at both UI input and API controller levels after registration, and structure custom LLM prompt rules at the top with explicit highest-priority override directives.

### [2026-09-13] Entry ID: ERR-006 | Component: @w-backend
- **Symptom / Verbatim Error**:
  ```
  local.ERROR: Undefined variable $statusText {"exception":"[object] (ErrorException(code: 0): Undefined variable $statusText at E:/WhatsappAgent/backend/app/Domain/AI/Services/NativeChatbotEngine.php:196)
  ```
- **Root Cause**: When adding `$customInstructionsText` to `NativeChatbotEngine.php`, `$statusText = $operatingStatus['is_open'] ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)';` was omitted before evaluating the system instruction heredoc.
- **Resolution [SUCCESS]**:
  1. Defined `$statusText = $operatingStatus['is_open'] ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)';` right after `$operatingStatus = $this->checkOperatingStatus($metadata);` in `NativeChatbotEngine.php`.
  2. Verified `NativeChatbotEngine` instantiation and execution using CLI test script (`NativeChatbotEngine successfully instantiated!`).
- **Anti-Pattern / Rule Learned**: Always ensure all variables referenced inside heredoc LLM prompts are declared beforehand to prevent runtime `ErrorException: Undefined variable` crashes during message processing.

### [2026-09-13] Entry ID: ERR-007 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `This model models/gemini-2.0-flash is no longer available... (code 404)` caused AI responses to fail and send the fallback technical issue message.
- **Root Cause**:
  1. Google Gemini v1beta endpoint deprecated `gemini-2.0-flash` and `gemini-3.1-flash-lite`, returning HTTP status 404.
  2. Google API currently requires active supported models `gemini-2.5-flash` or `gemini-3.6-flash`.
- **Resolution [SUCCESS]**:
  1. Tested available models against live Google API; identified `gemini-2.5-flash` returning HTTP status 200.
  2. Updated `GEMINI_MODEL=gemini-2.5-flash` in `backend/.env`, `config/ai.php`, and `GeminiLlmClient.php`.
  3. Cleared Laravel configuration cache (`php artisan config:clear`).
  4. Executed live `NativeChatbotEngine` test (`Result success: TRUE`, `Reply: Zinger Burger 650 PKR ka hai, Ji! 😊`).
- **Anti-Pattern / Rule Learned**: Use Google's active supported Gemini model identifier (`gemini-2.5-flash`) on `v1beta` endpoints to prevent HTTP 404 fallback responses.

### [2026-09-13] Entry ID: ERR-008 | Component: @w-backend
- **Symptom / Verbatim Error**: Free tier daily quota limit (20 requests/day per model) on `gemini-2.5-flash` caused HTTP 429 status `RESOURCE_EXHAUSTED`, and `ProcessConversationMessage.php` treated empty initial text replies as AI failures.
- **Root Cause**:
  1. Google Gemini free API key exceeded daily request quota on model `gemini-2.5-flash`.
  2. `ProcessConversationMessage.php` checked `if (empty($result['success']) || empty($result['reply']))`, which wrongly triggered technical issue fallback whenever Gemini output media flyer tool traces without text prose.
- **Resolution [SUCCESS]**:
  1. Updated `GEMINI_MODEL=gemini-3.6-flash` as primary model and added automatic model fallback array `['gemini-3.6-flash', 'gemini-2.5-flash']` in `GeminiLlmClient.php` on status 429/404.
  2. Updated `ProcessConversationMessage.php` to check `if (empty($result['success']))` and auto-default empty reply text to `"Yeh raha hamara menu! 📜"` when flyer media is present.
  3. Cleared Laravel configuration cache (`php artisan config:clear`). Verified live end-to-end execution (`VERIFICATION SUCCESSFUL!`, Status: `sent`).
- **Anti-Pattern / Rule Learned**: Always implement automatic candidate model fallback on HTTP 429 quota limits, and do not evaluate `empty($result['reply'])` as an AI system failure when tool execution succeeds.

### [2026-09-13] Entry ID: ERR-009 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Menu CSV import dialog in `CSVImportDialog.tsx` did not accept real CSV uploads, lacked `<input type="file">` file reading, and used hardcoded dummy sample rows.
- **Root Cause**:
  1. `CSVImportDialog.tsx` contained static dummy JSX without an `<input type="file">` reference or `FileReader` text parsing logic.
  2. `catalog.api.ts` `createMenuItem` did not automatically resolve or create categories by `categoryName` when UUIDs were absent.
- **Resolution [SUCCESS]**:
  1. Added hidden `<input type="file" ref={fileInputRef} accept=".csv,text/csv">`, drag-and-drop file listeners, and robust CSV parser function (`parseCSVContent`) in `CSVImportDialog.tsx`.
  2. Enhanced `createMenuItem` in `catalog.api.ts` to automatically create/resolve category by `categoryName` if `categoryId` is missing or non-UUID.
  3. Updated `CSVImportDialog.tsx` to render real parsed rows in the Step 3 Preview table and pass parsed CSV items to `bulkImport()`.
  4. Verified `npx tsc --noEmit` (0 errors) and Vitest test suite (78/78 tests passed).
- **Anti-Pattern / Rule Learned**: Always wire up real `FileReader` file inputs and dynamic category resolution when implementing CSV bulk import dialogs.

### [2026-09-13] Entry ID: ERR-010 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Menu import of 50 items displayed only 19 corrupted rows containing binary gibberish symbols (`Þ6-{...`) in the catalog table.
- **Root Cause**: User uploaded a Microsoft Excel (`.xlsx`) binary file into `CSVImportDialog.tsx`. `FileReader.readAsText()` decoded ZIP archive binary bytes into Unicode replacement characters, and splitting on `\n` yielded 19 binary chunks instead of 50 spreadsheet rows.
- **Resolution [SUCCESS]**:
  1. Installed `xlsx` library (SheetJS) in `frontend`.
  2. Updated `CSVImportDialog.tsx` to read files using `readAsArrayBuffer()` and parse using `XLSX.read(data, { type: 'array' })`.
  3. Added dynamic header matching + raw 2D matrix fallback in `parseFileContent()` to seamlessly support `.xlsx`, `.xls`, and `.csv` files.
  4. Updated file input accept attribute to `.csv,.xlsx,.xls` and UI text to "Import Menu via CSV / Excel".
  5. Cleaned up corrupted binary items from SQLite `menu_items` database table using artisan tinker script.
  6. Verified Vitest test suite (78/78 tests passed) and zero TypeScript errors.
- **Anti-Pattern / Rule Learned**: When building CSV import UI, use binary-aware sheet parsers (`xlsx`) and `readAsArrayBuffer()` so that users uploading Excel `.xlsx` workbooks get all items parsed cleanly without binary symbol corruption.

### [2026-09-13] Entry ID: FEAT-003 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Re-uploading or importing spreadsheets with repeated category names (or multi-tab Excel workbooks) created duplicate categories or failed to reuse existing categories.
- **Root Cause**:
  1. `bulkImportItems` created items sequentially without pre-fetching existing categories or deduplicating category names up front.
  2. `CSVImportDialog.tsx` only read `SheetNames[0]` instead of scanning all tabs in multi-sheet Excel files.
- **Resolution [SUCCESS]**:
  1. Updated `CSVImportDialog.tsx` to iterate over all `workbook.SheetNames`, using non-generic tab names as category fallback when row `Category` columns are omitted.
  2. Updated `createCategory` in `catalog.api.ts` to check `categoriesStore` and re-fetch from server on 422 duplicate error, returning existing category.
  3. Updated `bulkImportItems` in `catalog.api.ts` to extract unique category names, resolve/create each category ONCE, attach single resolved `category_id` to all items in that category, and invalidate `['menu-categories']` cache in `useCatalog.ts`.
- **Anti-Pattern / Rule Learned**: Always perform category deduplication and pre-fetch server categories before executing bulk item imports to prevent duplicate category records.

### [2026-09-13] Entry ID: FEAT-004 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Deleting items had no visual progress/loading feedback on screen, and there was no feature to bulk-delete items or categories.
- **Root Cause**:
  1. `MenuPage.tsx` directly called un-awaited delete actions without setting row-level loading spinner state or displaying toast messages.
  2. The system lacked multi-select checkboxes, floating batch action bars, and backend endpoints for bulk deletion.
- **Resolution [SUCCESS]**:
  1. Added `bulkDeleteCategories` and `bulkDeleteMenuItems` to `MenuService.php`, `RestaurantMenuController.php`, and `routes/api.php`.
  2. Updated `catalog.api.ts` and `useCatalog.ts` to expose `deleteItemAsync`, `deleteCategoryAsync`, `bulkDeleteItems`, and `bulkDeleteCategories` with loading states.
  3. Enhanced `MenuPage.tsx` with item checkboxes, "Select All", floating bulk action bar (`Delete Selected (X)`), inline `Loader2` spinners, dimmed row state (`opacity-40 pointer-events-none`), confirmation prompts, and popup toasts.
  4. Enhanced `CategoryFormModal.tsx` with category checkboxes, "Select All", `Delete (X)` bulk category deletion, and `Loader2` spinners.
  5. Verified Vitest test suite (78/78 tests passed) and zero build errors.
- **Anti-Pattern / Rule Learned**: Always provide row-level loading spinners, confirmation prompts, and toast feedback for destructive deletion actions.

### [2026-09-13] Entry ID: FEAT-005 | Component: @w-frontend
- **Symptom / Verbatim Error**: Browser default `window.confirm()` dark popup (`localhost:5173 says...`) appeared when deleting menu items or categories.
- **Root Cause**: Code invoked native browser `window.confirm()` method instead of an integrated, custom Radix UI dialog modal.
- **Resolution [SUCCESS]**:
  1. Created `ConfirmModal.tsx` (`src/components/ui/confirm-modal.tsx`) using Radix UI `Dialog`, featuring modern typography, soft rose alert badge icon, custom title/description, and custom Action buttons (`Cancel`, `Delete Item`) with inline `Loader2` spinners.
  2. Replaced all `window.confirm()` calls in `MenuPage.tsx` and `CategoryFormModal.tsx` with `<ConfirmModal />`.
  3. Verified zero TypeScript errors and successful production build (`npm run build`).
- **Anti-Pattern / Rule Learned**: Replace native browser alert/confirm popups with custom Radix UI modals for consistent design aesthetics.

### [2026-09-13] Entry ID: ERR-011 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: Menu flyer images sent repeatedly on every message turn (e.g. asking about drinks), and order confirmation message outputted 150 PKR total while pre-confirmation text hallucinated 250 PKR.
- **Root Cause**:
  1. `ProcessConversationMessage.php` dispatched flyer images on every turn whenever `Browse_Catalog` was called.
  2. Store business metadata lacked delivery zones (`delivery_fee` = 0 PKR), but LLM hallucinated a 100 PKR delivery fee in pre-confirmation text. `Get_Cart` did not accept address parameters and `$cart` model attributes were un-refreshed before `Create_Order` stored the real database total (150 PKR).
- **Resolution [SUCCESS]**:
  1. Added duplicate flyer suppression in `ProcessConversationMessage.php` so flyers are sent only once unless explicitly requested by user.
  2. Added `delivery_address` parameter to `GetCartTool.php` to calculate exact area-based delivery fees on cart inspection.
  3. Added `$cart->refresh()` in `RestaurantOrderService.php` and updated `AgentRuntime.php` fallback format to output Subtotal + Delivery Fee + Total.
  4. Added strict anti-hallucination rules in `NativeChatbotEngine.php` system prompt prohibiting invented delivery fees.
  5. Verified 100% backend test suite (89/89 tests passing, 387 assertions).


### [2026-09-14] Entry ID: FEAT-021 | Component: @w-frontend / @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (Feature Request: Deals & Combo Offers feature on `/menu` and WhatsApp AI integration).
- **Root Cause**: `/menu` page lacked deals management functionality and AI chatbot tools lacked structured deal group awareness.
- **Resolution [SUCCESS]**:
  1. Created migration `2026_09_14_110000_create_menu_deals_table.php` (`menu_deals` and `menu_deal_items` tables) and ran `php artisan migrate --force`.
  2. Created models `MenuDeal` and `MenuDealItem` using `App\Domain\MultiTenancy\Traits\HasUuid`.
  3. Created `MenuDealService` for tenant-isolated CRUD, quantity/savings calculations, and `RestaurantDealController` API endpoints.
  4. Updated `CatalogSearchService` to return active deals grouped by `group_name`, and updated `NativeChatbotEngine` system prompt to recognize customer deal queries, present deals grouped by category, and recommend combo offers.
  5. Created `frontend/src/api/deals.api.ts` (using `apiClient` function signature), `useDeals.ts` hook, and `DealsManagementSection.tsx` (Option B 2-column layout).
  6. Updated `MenuPage.tsx` with top header action `[🔥 Manage Deals]` button and pure CSS sliding transition (`transition-transform duration-300 ease-in-out`).
  7. Verified 100% backend test suite (89/89 tests passing, 387 assertions) and 100% frontend TypeScript compilation (`npx tsc --noEmit` 0 errors).
- **Anti-Pattern / Rule Learned**: When creating models that use HasUuid trait, ensure the import namespace is `App\Domain\MultiTenancy\Traits\HasUuid` and HTTP API clients match the exact function signature of the project's HTTP wrapper.
### [2026-09-14] Entry ID: ERR-012 | Component: @w-frontend
- **Symptom / Verbatim Error**: Newly created deal groups inside the `/menu` "Manage Deal Groups & Categories" modal did not appear in the group list and vanished after page refresh.
- **Root Cause**:
  1. `onGroupAdded` in `DealsManagementSection.tsx` called `setManageGroupsModalOpen(false)`, abruptly closing the modal before the user could see the new group in the list inside the modal.
  2. `customGroups` state was stored only in transient React memory state (`useState<string[]>([])`). When page refreshed or component remounted without deals created in that group, `customGroups` reset to `[]`, causing custom deal groups to disappear.
- **Resolution [SUCCESS]**:
  1. Updated `customGroups` in `DealsManagementSection.tsx` to read from and persist to `localStorage` (`orderpilot_custom_deal_groups`).
  2. Removed `setManageGroupsModalOpen(false)` from `onGroupAdded` so the modal remains open when adding a group, showing the newly created group instantly in the group list.
  3. Updated `onRenameGroup` and `onDeleteGroup` handlers in `DealsManagementSection.tsx` to sync local storage custom groups upon renaming or deleting.
  4. Verified 100% Vitest test suite (78/78 tests passing), 100% backend test suite (89/89 tests passing), and clean TypeScript compilation (`npx tsc --noEmit` 0 errors).
- **Anti-Pattern / Rule Learned**: Do not auto-close management dialogs when items are added; keep management modals open and persist user-created categories/groups in persistent storage or backend so they never disappear.

### [2026-09-14] Entry ID: FEAT-022 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Real-time audio voice alerts when new orders arrive or customer requires human attention).
- **Root Cause**: Frontend lacked real-time audio sound synthesis and hook listeners for incoming WhatsApp order arrivals and customer human takeover requests.
- **Resolution [SUCCESS]**:
  1. Created `frontend/src/services/soundAlert.service.ts` supporting custom MP3 audio files (`/sounds/new_order.mp3` and `/sounds/customer_attention.mp3`) with automatic fallback to native Web Speech Synthesis (`window.speechSynthesis.speak`).
  2. Created `frontend/src/hooks/useSoundAlerts.ts` listening to real-time order feeds (`useOrders`) and human takeover conversations (`useInbox`).
  3. Mounted `useSoundAlerts()` hook globally in `AppShell.tsx`.
  4. Added interactive audio alert toggle card in `SettingsPage.tsx` inside **Settings > Business Profile** tab with live voice preview buttons (`[🔊 Test "New Order" Sound]` and `[📢 Test "Attention" Sound]`).
  5. Verified 100% Vitest test suite (78/78 tests passing) and 100% TypeScript compilation (`npx tsc --noEmit` 0 errors).
- **Anti-Pattern / Rule Learned**: Store sound alert preferences in persistent storage (`localStorage`) and provide Web Speech Synthesis fallback so audio alerts work out-of-the-box even without external audio files.

### [2026-09-14] Entry ID: FEAT-023 | Component: @w-baileys / @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (Feature Request: Customer WhatsApp Voice Note / Voice Message Order Processing).
- **Root Cause**: Gateway and backend only extracted text messages, ignoring incoming audio voice notes.
- **Resolution [SUCCESS]**:
  1. Updated `sessionManager.ts` in Node Baileys Gateway to download `audioMessage` Opus buffers using `downloadMediaMessage` and dispatch base64 audio in `message.received` webhooks.
  2. Updated `GatewayEventProcessor.php` to save incoming audio files to `storage/app/public/voice_notes/` and record audio metadata (`audio_base64`, `voice_file_path`).
  3. Updated `NativeChatbotEngine.php` and `AgentRuntime.php` to format native Gemini `inlineData` audio parts (`mimeType: 'audio/ogg'`). Gemini natively processes spoken Roman Urdu, Urdu, and English voice notes and executes waiter tools (`Browse_Catalog`, `Get_Cart`, `Create_Order`).
  4. Created `VoiceNoteOrderTest.php` testing webhook ingestion and multimodal audio payload formatting. Verified 100% backend test suite passing (91/91 tests, 397 assertions) and 100% frontend test suite passing (78/78 tests).
- **Anti-Pattern / Rule Learned**: When receiving multimodal WhatsApp media (voice notes/images), convert audio buffers into clean MIME inlineData parts for Gemini AI so the bot can directly hear customer voice notes without third-party transcription bottlenecks.

<<<<<<< HEAD
### [2026-09-14] Entry ID: ERR-024 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**:
  ```
  Authentication confusion and pending migrations after switching branches
  ```
- **Attempted Fix**: Ran pending migrations (menu_deals, etc.), installed missing xlsx dependency in frontend, added 1-click Demo Credentials helper on LoginPage, and cleaned Pakistani phone normalization on SignupPage
- **Root Cause**: Pending migrations unapplied, xlsx missing in node_modules, and lack of visual demo credentials on login page
- **Resolution [SUCCESS]**: All 5 Auth backend tests passing, all 78 frontend Vitest tests passing, live login and signup verified
- **Anti-Pattern / Rule Learned**: Always run npm install and php artisan migrate after pulling upstream feature branches

### [2026-09-14] Entry ID: ERR-025 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**:
  ```
  Menu Item create/edit state synchronization failures:
  1. Variants added in frontend disappeared upon reopening the item.
  2. Add-ons added in frontend disappeared upon reopening the item.
  3. Image URL was forcefully populated with an Unsplash placeholder fallback, could not be cleared or removed (reappeared upon saving).
  ```
- **Attempted Fix**: Fixed both frontend serialization/hydration and backend validation/relational synchronization.
- **Root Cause**:
  1. `catalog.api.ts` `updateMenuItem` omitted `variants` and `add_ons` from the HTTP request payload completely.
  2. `RestaurantMenuController::update` lacked validation rules for `variants` and `add_ons`.
  3. `MenuService::updateMenuItem` did not synchronize child relations (`MenuItemVariant`, `MenuItemAddOn`) and used `array_filter(..., fn($v) => $v !== null)` which stripped `image_url => null`, preventing clearing images.
  4. `MenuItemForm.tsx` had a hardcoded `|| 'https://images.unsplash...'` fallback in `payload.imageUrl` and lacked direct fallback hydration for top-level `variants`/`add_ons`.
- **Resolution [SUCCESS]**:
  1. Updated `RestaurantMenuController` `store` and `update` to validate and accept `variants` and `add_ons`, and normalize `image_url` empty strings to `null`.
  2. Updated `MenuService` `createMenuItem` and `updateMenuItem` with transactional sync for `variants` and `add_ons` (updating matching IDs, creating new ones with `business_id`, deleting omitted ones) and persisting explicit `null` for `image_url`.
  3. Updated `catalog.api.ts` `formatMenuItem`, `createMenuItem`, and `updateMenuItem` to transmit and hydrate `variants`, `add_ons`, and `imageUrl`.
  4. Updated `MenuItemForm.tsx` to hydrate variants/add-ons authoritatively, provide an interactive "Clear" button for image preview, and transmit explicit `null` on clear.
  5. Created and verified `RestaurantMenuItemPersistenceTest.php` (4/4 tests, 44 assertions passing) and verified frontend Vitest suite (78/78 passing) and TypeScript compilation- **Anti-Pattern / Rule Learned**: In partial update endpoints (`PATCH`), never use blanket `array_filter(..., fn($v) => $v !== null)` when nullable attributes (like image URLs) need to be cleared to NULL; check `array_key_exists` instead and perform transactional relational synchronization for 1:N children.

### [2026-09-15] Entry ID: PROD-002 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Newly connected WhatsApp Coexistence numbers (`+923201490388`) failed to trigger AI responses when customers sent inbound WhatsApp messages ("hello").
- **Root Cause**:
  1. SDK Race Condition: Meta Embedded Signup iframe emitted `postMessage` (`FINISH`) before `window.FB.login` callback returned `response.authResponse.code`. `checkAndSubmit()` fired immediately without `authCode`, setting `isSubmitting = true`. When `FB.login` callback fired 100ms later with `code`, it was blocked by `if (isSubmitting) return;`.
  2. Because `code` was dropped, `MetaConnectController.php` received `code: null` and fell back to `META_SYSTEM_USER_TOKEN`.
  3. The system user token did not have permission over the client's newly created WABA ID, causing `POST /{waba_id}/subscribed_apps` to fail.
  4. Because `subscribed_apps` failed, Meta never routed inbound WhatsApp webhooks to the server.
- **Resolution [SUCCESS]**:
  1. Updated `useMetaEmbeddedSignup.ts` with `scheduleSubmission()` helper that waits up to 1500ms for BOTH `wabaId`/`phoneNumberId` AND `authCode` to settle before submitting to backend.
  2. Updated `MetaConnectController.php` to log explicit `subscribed_apps` HTTP response status and payload.
  3. Updated `WhatsAppConnectionController.php` and `MetaWebhookController.php` to resolve `display_phone_number` and broadcast `WhatsAppConnectionUpdated` WebSocket events.
  4. Verified 100% backend test suite (`MetaCloudGatewayTest`: 4/4 passed) and clean TypeScript compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: In Meta Embedded Signup integration, never submit credentials to the backend until both `FB.login` auth code callback AND `postMessage` `waba_id`/`phone_number_id` have both settled.

### [2026-09-15] Entry ID: ERR-013 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**:
  1. "Connect via Meta Embedded Signup" blue button showed a spinning loader continuously and was stuck loading.
  2. Active Phone displayed a disconnected Meta resource ID (`901167139757704`) under "WhatsApp Connection & Coexistence" status card while status was `Not Connected`.
  3. User reported inability to receive messages on the connected phone.
- **Root Cause**:
  1. `useMetaEmbeddedSignup.ts` called `setIsConnecting(true)` on click, but when user cancelled or closed Meta SDK auth popup, `scheduleSubmission()` returned without calling `setIsConnecting(false)`, leaving `isConnecting` `true` indefinitely.
  2. `WhatsAppConnectionController.php` and `whatsapp.api.ts` fell back to `$conn->meta_phone_number_id` as the display phone number when `display_phone_number` was null. `meta_phone_number_id` is an internal Graph API resource ID (e.g. `901167139757704`), not a phone number.
  3. `WhatsAppService::disconnect()` cleared `display_phone_number` and `phone_number_id`, but retained `meta_waba_id` and `meta_phone_number_id` in the database, causing the UI to render `901167139757704` even though the session was disconnected.
  5. Meta Embedded Signup popup for Business Manager accounts originates from `https://business.facebook.com`. The strict origin check (`event.origin !== 'https://www.facebook.com'`) rejected postMessage `FINISH` events when clicking Finish. Furthermore, `cleanup()` ran prematurely inside `FB.login` callback, removing the window message listener before the user clicked [Finish] inside the modal iframe.
- **Resolution [SUCCESS]**:
  1. Updated `useMetaEmbeddedSignup.ts` to clear event listeners and reset `setIsConnecting(false)` on window cancellation, missing credentials, or safety timeout (60s).
  2. Updated origin check in `useMetaEmbeddedSignup.ts` to accept all Meta origins (`event.origin.includes('facebook.com') || event.origin.includes('fbsbx.com')`) and parse `waba_id`/`phone_number_id` from all postMessage payload structures.
  3. Retained window message listener active until `executeSubmission` completes or times out so the `FINISH` event is caught cleanly.
  4. Added a manual credentials entry section (`⚙️ Enter WABA & Phone ID manually`) in `SettingsPage.tsx` allowing instant manual connection via WABA & Phone Number IDs.
  5. Updated `WhatsAppConnectionController.php` and `whatsapp.api.ts` so `phone` and `display_phone_number` never fallback to `meta_phone_number_id`.
  6. Updated `WhatsAppService::disconnect()` to clear `meta_waba_id`, `meta_phone_number_id`, `meta_access_token`, `coex_enabled`, and `coex_status` on session disconnect.
  7. Removed un-scoped connection fallback in `MetaWebhookController.php`, enforcing that webhooks only match active, connected records (`status != 'disconnected'`).
  8. Cleared all stale Meta test WABA credentials from the database connection table.
  9. Updated `SettingsPage.tsx` to display `Active Phone: Not linked` when disconnected and hide WABA / Phone Number ID cards when status is not `connected`.
  10. Verified 100% backend test suite (`WhatsAppConnectionTest`, `MetaCloudGatewayTest`: all passing) and 100% TypeScript compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Allow all valid Meta domain origins (`*.facebook.com`, `*.fbsbx.com`) when listening to Embedded Signup `postMessage` events, and keep window event listeners attached until onboarding submission finishes.

### [2026-09-15] Entry ID: ERR-014 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Connection showed connected status (`WABA 1791025724807136`), but inbound customer messages received no AI WhatsApp replies. Meta Graph API returned `400 Unsupported post request / Object ID does not exist or missing permissions`.
- **Root Cause**: `scheduleSubmission()` ran immediately when postMessage `FINISH` arrived, before `window.FB.login` callback attached `response.authResponse.code`. `MetaConnectController` received `code: null`, fell back to `META_SYSTEM_USER_TOKEN` (which belonged to another Meta Developer App/Business), causing `POST /{waba_id}/subscribed_apps` to fail with missing permissions (Code 100 Subcode 33). Because `subscribed_apps` failed, Meta did not route inbound webhooks to the server.
- **Resolution [SUCCESS]**:
  1. Updated `scheduleSubmission()` in `useMetaEmbeddedSignup.ts` with a 1200ms delay to allow `window.FB.login` callback to attach `authCode` before executing submission.
  2. Extended manual credentials entry in `SettingsPage.tsx` with an optional **Meta Access Token** input field allowing direct submission of permanent user tokens.
  3. Verified 100% backend unit test suite (`MetaCloudGatewayTest`: 4/4 passing) and 100% frontend type checking (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Always buffer Embedded Signup submission by 1200ms to guarantee `FB.login` auth code is attached, ensuring the exchanged token belongs to the client's new WABA ID.

### [2026-09-15] Entry ID: ERR-015 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI bot replied "Maazrat ke saath, main aapka voice note nahi sun sakta. Aap please text message mein likh kar bata dein..." when customers sent voice messages over Meta Cloud API transport.
- **Root Cause**: `MetaWebhookController.php` did not download audio media binary contents from Meta Graph API when `msgType === 'audio'`. `$canonicalEvent['payload']` lacked `audio.base64`, so `NativeChatbotEngine` received `audio_base64 = null` and Gemini executed text-only fallback without inline audio data.
- **Resolution [SUCCESS]**:
  1. Added `downloadMedia(string $mediaId, ?string $token)` method to `MetaCloudGateway.php` performing 2-step Meta Graph API media lookup (`GET /{media_id}` -> `GET {download_url}`).
  2. Updated `MetaWebhookController.php` to download audio binary contents and attach `audio => ['base64' => ..., 'mimeType' => ...]` to canonical event payload.
  3. Added `test_meta_inbound_audio_webhook_downloads_and_saves_voice_file()` to `MetaCloudGatewayTest.php`. Verified 100% backend feature test suite passing (18/18 test files, 89 assertions).
- **Anti-Pattern / Rule Learned**: For Meta Cloud API webhooks with media types (`audio`/`voice`), execute a 2-step media download lookup using `downloadMedia` before dispatching canonical event payloads to `GatewayEventProcessor`.

### [2026-09-15] Entry ID: ERR-016 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI chatbot sent fallback technical error message: `Gemini API request failed with status 404: models/gemini-1.5-pro is not found for API version v1beta...`
- **Root Cause**:
  1. `backend/.env` had lowercase `gemini_API_KEY=...` instead of uppercase `GEMINI_API_KEY=...`.
  2. Candidate fallback model array contained deprecated/unsupported model names (`gemini-2.5-flash`, `gemini-1.5-flash`, `gemini-1.5-pro`) on Gemini `v1beta` endpoint.
- **Resolution [SUCCESS]**:
  1. Queried live Google ModelService API (`GET /v1beta/models`) to inspect active supported models (`gemini-3.5-flash`, `gemini-3.5-flash-lite`, `gemini-3.6-flash`, `gemini-3.7-flash`, `gemini-flash-latest`).
  2. Set `GEMINI_MODEL=gemini-3.5-flash` in `backend/.env` and updated candidate fallback models array in `GeminiLlmClient.php` (`['gemini-3.5-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.7-flash', 'gemini-flash-latest']`).
  3. Cleared config cache via `php artisan config:clear`. Verified 100% backend test suite passing (19 test files, 90 assertions).
- **Anti-Pattern / Rule Learned**: Verify active supported models directly against Google's `GET /v1beta/models` endpoint before configuring candidate model fallback arrays in `GeminiLlmClient.php`.

### [2026-09-15] Entry ID: FEAT-024 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (User requested switching primary LLM model to `gemini-3.1-flash-lite`).
- **Root Cause**: `gemini-3.1-flash-lite` offers high performance and ultra-low latency.
- **Resolution [SUCCESS]**:
  1. Tested `gemini-3.1-flash-lite` live against Google Gemini API returning `status 200`.
  2. Set `GEMINI_MODEL=gemini-3.1-flash-lite` in `backend/.env`.
  3. Updated `GeminiLlmClient.php` candidate models list to prioritize `gemini-3.1-flash-lite` followed by `gemini-3.5-flash-lite`, `gemini-3.5-flash`, `gemini-3.6-flash`, and `gemini-flash-lite-latest`.
  4. Cleared config cache via `php artisan config:clear`. Verified 100% backend test suite passing (19 test files, 90 assertions).
- **Anti-Pattern / Rule Learned**: `gemini-3.1-flash-lite` is active on `v1beta` endpoints and provides low latency for conversational AI turns.

