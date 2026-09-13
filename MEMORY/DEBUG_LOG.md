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










