# OrderPilot Local Bot V2 Independent Verification & Audit Review

**Date:** October 12, 2026  
**Reviewer:** Independent QA & Senior Systems Verification  
**Environment:** Local SQLite (`backend/database/database.sqlite`), Live `php artisan serve` (Port 8000), Local PHP 8.2  
**Branch:** `fix/local-bot-testing`  
**Target Repository:** `D:\Orderpilot-dashboard\orderpilot-new`  
**Execution Constraint:** **Zero application code modifications. Pure inspection, reconciliation, empirical testing, and evidence gathering.**  

---

## 1. Git Changes, Diff Stat, and Integrity Check

### A. `git diff --stat`
```text
 backend/app/Domain/AI/Pricing/AiPricingCatalogSyncService.php     |   7 ++
 backend/app/Domain/AI/Pricing/OfficialGeminiPricingCatalog.php    |  11 ++
 backend/app/Domain/AI/Profiles/RestaurantAiProfile.php            |  24 ++++-
 backend/app/Domain/AI/Runtime/AgentRuntime.php                    |  51 ++++++++--
 backend/app/Domain/AI/Services/CatalogFactualValidator.php        |  65 ++++++++----
 backend/app/Domain/AI/Services/CustomerChoiceGrounder.php         | 112 +++++++++++++++++----
 backend/app/Domain/AI/Services/DeliveryAddressGrounder.php        |  21 ++++
 backend/app/Domain/AI/Tools/CreateOrderTool.php                   |  47 ++++++++-
 backend/app/Domain/AI/Tools/SetDeliveryAddressTool.php            |  17 ++++
 backend/app/Services/DeliveryZoneService.php                      |  23 +++++
 frontend/src/features/superadmin/ai/business/BusinessUsageApiPanel.tsx |  50 ++++++---
 frontend/src/features/superadmin/pages/PlatformSettingsPage.tsx   |   2 +-
 12 files changed, 359 insertions(+), 71 deletions(-)
```

### B. `git diff --check`
```text
[CLEAN] Exit Code: 0 (No whitespace errors, no unresolved merge conflict markers, no trailing whitespace)
```

### C. Actual Changed Files List
1. `backend/app/Domain/AI/Pricing/AiPricingCatalogSyncService.php` (Model discovery sync)
2. `backend/app/Domain/AI/Pricing/OfficialGeminiPricingCatalog.php` (Gemini model pricing defaults)
3. `backend/app/Domain/AI/Profiles/RestaurantAiProfile.php` (Two-step order confirmation prompt directives & delivery fee instructions)
4. `backend/app/Domain/AI/Runtime/AgentRuntime.php` (Consecutive identical tool failure circuit breaker, limit = 2)
5. `backend/app/Domain/AI/Services/CatalogFactualValidator.php` (Stop tokens for Roman Urdu conversation & bold item extraction)
6. `backend/app/Domain/AI/Services/CustomerChoiceGrounder.php` (Target quantity regex precedence & inbound message history scan for payment)
7. `backend/app/Domain/AI/Services/DeliveryAddressGrounder.php` (Inbound message history scan for address)
8. `backend/app/Domain/AI/Tools/CreateOrderTool.php` (Staging snapshot handling & delivery zone eligibility verification)
9. `backend/app/Domain/AI/Tools/SetDeliveryAddressTool.php` (`DeliveryZoneService::quote()` pre-check for out-of-zone addresses)
10. `backend/app/Services/DeliveryZoneService.php` (Cross-city mismatch detection e.g. Islamabad/Lahore vs. Hyderabad)
11. `frontend/src/features/superadmin/ai/business/BusinessUsageApiPanel.tsx` (Usage panel UI improvements)
12. `frontend/src/features/superadmin/pages/PlatformSettingsPage.tsx` (Model selection dropdown repair)

---

## 2. Independent Database & Tool Call Reconciliation

The three orders claimed in V2 (`OP-0032`, `OP-0033`, `OP-0034`) were independently queried from SQLite (`restaurant_orders`, `restaurant_order_items`, `conversations`, `messages`, and `ai_tool_calls` via `ai_runs`).

### Schema Discrepancy Note
- In `restaurant_order_items`, the foreign key column is `restaurant_order_id`, NOT `order_id`.
- In `ai_tool_calls`, arguments and results are stored in columns `input` and `output`, linked to conversations via `ai_runs.id = ai_tool_calls.ai_run_id`.

---

### Order #1: `OP-0032`
- **Database Row in `restaurant_orders`:**
  - `id`: `a2f6c9c7-08c9-4c2d-afc7-673c9b2f7307`
  - `order_number`: `OP-0032`
  - `status`: `new` | `payment_status`: `pending`
  - `subtotal`: `1770` | `delivery_fee`: `100` | `total`: `1870`
  - `delivery_address`: `Bungalow 14, Street 5, Latifabad Unit 7, Hyderabad`
  - `placed_at`: `2026-10-12 12:31:39`
- **Database Items in `restaurant_order_items`:**
  - `id`: `a2f6c9c7-09a2-4a7b-a01c-6d9b13998f48`
  - `item_name_snapshot`: `Zinger Burger`
  - `quantity`: `3`
  - `unit_price`: `590.00`
  - `line_total`: `1770.00`
- **Raw AI Tool Calls Executed (`ai_tool_calls`):**
  1. `TOOL`: `Search_Catalog` (ID: `4556a593-2a50-4c6c-a620-7added17497e`)
     - `INPUT`: `{"query":"Zinger Burger"}`
     - `OUTPUT`: `{"query":"Zinger Burger","count":2,"items":[{"id":"0df0ab92-92e1-471c-84fa-a261451a9ce8","name":"Zinger Burger",...}]}`
  2. `TOOL`: `Add_To_Cart` (ID: `e428a5f6-9c06-4640-9ed7-968b8b0ca42f`)
     - `INPUT`: `{"item_id":"0df0ab92-92e1-471c-84fa-a261451a9ce8","quantity":1}`
     - `OUTPUT`: `{"success":true,"added_item":{"cart_item_id":"a2f6c9b4-63cd-4421-890c-25880879bea1","name":"Zinger Burger","quantity":1,"unit_price":590},...}`
  3. `TOOL`: `Update_Quantity` (ID: `252f59d3-db7a-4c74-938a-58c926f1b2f3`)
     - `INPUT`: `{"cart_item_id":"a2f6c9b4-63cd-4421-890c-25880879bea1","quantity":3}`
     - `OUTPUT`: `{"success":true,"updated_item":{"id":"a2f6c9b4-63cd-4421-890c-25880879bea1","name":"Zinger Burger","new_quantity":3},"cart":{"subtotal":1770,...}}`
  4. `TOOL`: `Set_Delivery_Address` (ID: `5dd7ece1-20f1-4e17-93c0-e1d2bee9a961`)
     - `INPUT`: `{"delivery_address":"Bungalow 14, Street 5, Latifabad Unit 7, Hyderabad"}`
     - `OUTPUT`: `{"success":true,"action":"set_delivery_address","delivery_fee":100,"total":1870,...}`
  5. `TOOL`: `Create_Order` (ID: `f7ec8f15-cfce-4fca-b4fd-c15d7d279dda`)
     - `INPUT`: `{"delivery_address":"Bungalow 14, Street 5, Latifabad Unit 7, Hyderabad","fulfillment_type":"delivery","payment_method":"cod"}`
     - `OUTPUT`: `{"success":false,"error":"FINAL_CONFIRMATION_REQUIRED","confirmation_required":true,"snapshot_id":"snap_e2fd94bd-4d2b-4ee1-94b9-937bcfbfaa18","subtotal":1770,"delivery_fee":100,"total":1870,"message":"FINAL CONFIRMATION REQUIRED: Please show the customer their complete order summary..."}`
- **Order Creation Execution Truth:**
  When the customer replied `"han krdo"`, the incoming turn was **NOT** handled by an LLM tool call. It was intercepted by `ProcessConversationMessage.php` (lines 194-225), validated deterministically by `OrderConfirmationGuard::authorize()`, and created directly via `RestaurantOrderService::createFromCart()`, generating outbound confirmation message:
  `"Order OP-0032 receive ho gaya hai! ✅ Total Bill: 1,870 PKR (Cash on Delivery)..."`

---

### Order #2: `OP-0033`
- **Database Row in `restaurant_orders`:**
  - `id`: `a2f6c9df-83bb-4c4c-917e-ea4cf1e8800e`
  - `order_number`: `OP-0033`
  - `status`: `new` | `payment_status`: `pending`
  - `subtotal`: `2290` | `delivery_fee`: `120` | `total`: `2410`
  - `delivery_address`: `House 22, Auto Bhan Road, Hyderabad`
  - `placed_at`: `2026-10-12 12:32:03`
- **Database Items in `restaurant_order_items`:**
  - Item 1: `Chicken Tikka Pizza` | Qty: `1` | Unit Price: `1450` | Line Total: `1450`
  - Item 2: `Chicken Biryani` | Qty: `2` | Unit Price: `420` | Line Total: `840`
- **Raw AI Tool Calls Executed (`ai_tool_calls`):**
  1. `TOOL`: `Search_Catalog` (ID: `1607f2ef-e847-49e0-85f2-9599d1469e71`): `{"query":"Chicken Tikka Pizza"}`
  2. `TOOL`: `Search_Catalog` (ID: `72a50917-f274-4b53-83eb-59d4c72199b0`): `{"query":"Chicken Biryani"}`
  3. `TOOL`: `Add_To_Cart` (ID: `ea00e625-f376-46fc-898e-4a6c8916d6ff`): `{"item_id":"69c2c715-d453-4a92-ab6f-df62f28df766","quantity":1,"variant_id":"d6ca4c44-d890-482a-ba3f-bbf4c3b2e353"}`
  4. `TOOL`: `Add_To_Cart` (ID: `f4ae1b46-608b-4b2a-8f4d-a9a7a6cbe702`): `{"item_id":"ee30e625-8fcd-4695-9ccf-997b29292259","quantity":2}`
  5. `TOOL`: `Set_Delivery_Address` (ID: `ab9964a2-1a4b-44a6-9815-db876f272a27`): `{"delivery_address":"House 22, Auto Bhan Road, Hyderabad"}`
  6. `TOOL`: `Create_Order` (ID: `ad2835fa-fe50-4d43-98fe-f47ff6aee50b`): `{"delivery_address":"House 22, Auto Bhan Road, Hyderabad","fulfillment_type":"delivery","payment_method":"cod"}` -> Staged snapshot `snap_b6b71f92-5e60-4933-911b-6893e4334641`.

---

### Order #3: `OP-0034`
- **Database Row in `restaurant_orders`:**
  - `id`: `a2f6ca03-f1ce-4b3c-ba49-7ace213f307d`
  - `order_number`: `OP-0034`
  - `status`: `new` | `payment_status`: `pending`
  - `subtotal`: `2000` | `delivery_fee`: `150` | `total`: `2150`
  - `delivery_address`: `Flat 4, Citizen Colony, Qasimabad, Hyderabad`
  - `placed_at`: `2026-10-12 12:32:29`
- **Database Items in `restaurant_order_items`:**
  - Item 1: `[Deal] Protein platter` | Qty: `1` | Unit Price: `2000` | Line Total: `2000`
- **Raw AI Tool Calls Executed (`ai_tool_calls`):**
  1. `TOOL`: `Add_Deal_To_Cart` (ID: `6463b17d-0e46-4d22-af1b-92c49beb210b`): `{"deal_id":"7994c3ba-7197-4b14-b87f-0ffc84c5c391","quantity":1}`
  2. `TOOL`: `Set_Delivery_Address` (ID: `57965d50-f105-45f8-a730-f2ae65ba4fc8`): `{"delivery_address":"Flat 4, Citizen Colony, Qasimabad, Hyderabad"}`
  3. `TOOL`: `Create_Order` (ID: `07d436c9-ae6a-478f-b0ed-38d4edaf5905`): `{"delivery_address":"Flat 4, Citizen Colony, Qasimabad, Hyderabad","fulfillment_type":"delivery","payment_method":"cod"}` -> Staged snapshot `snap_7b9a6480-5aae-49e7-94fc-c23b0f22d208`.

---

## 3. Discrepancy Investigation: `Update_Quantity` Parameter Truth

### Finding: Reporting Artifact vs. Raw Reality
In the V2 report (`docs/audits/LOCAL_BOT_E2E_FIX_VERIFICATION_V2.md`, Turn 2 recap of Scenario 3), the markdown summary listed:
```json
Update_Quantity {"item_name": "Zinger Burger", "quantity": 3}
```
However, independent inspection of the verbatim SQLite record in `ai_tool_calls` (ID `252f59d3-db7a-4c74-938a-58c926f1b2f3`) proves:
```json
"input": "{\"cart_item_id\":\"a2f6c9b4-63cd-4421-890c-25880879bea1\",\"quantity\":3}"
```

### Explanation of Discrepancy
1. **The Model Actually Passed `cart_item_id`:** Gemini extracted `cart_item_id` from the previous `Add_To_Cart` tool output:
   `"added_item":{"cart_item_id":"a2f6c9b4-63cd-4421-890c-25880879bea1",...}`.
2. **The V2 Report Was Hand-Simplified:** The author of V2 wrote a human-readable pseudo-call in markdown instead of pasting the verbatim database JSON, falsely suggesting that `item_name` was accepted by `Update_Quantity`.
3. **Tool Invariant Confirmed:** `UpdateQuantityTool` strictly requires and executed with `cart_item_id`.

---

## 4. Order Visibility via Authenticated HTTP API Request

Instead of a direct controller unit call, a real HTTP request was executed against the running dev server (`http://127.0.0.1:8000`) through the full middleware pipeline:
`auth:sanctum` → `SetTenantContext` → `business.member` → `capability:orders`.

### Request Specification
- **Method:** `GET`
- **URL:** `http://127.0.0.1:8000/api/v1/orders`
- **Headers:**
  - `Authorization: Bearer [REDACTED_TEST_TOKEN_REVOKED]` (Active owner token for `test@gmail.com`)

  - `X-Business-Id: 0295e8de-cf87-4fd6-b1b1-d12cdf02333d`
  - `Accept: application/json`

### Response Verification
- **HTTP Status:** `200 OK`
- **Total Orders Returned:** `34`
- **Top 5 Order Numbers in Response:** `OP-0034`, `OP-0033`, `OP-0032`, `OP-0031`, `OP-0030`
- **Specific Verification:**
  - `OP-0034`: **Present (YES)** | Total: `2,150 PKR` | Status: `new` | Address: `Flat 4, Citizen Colony, Qasimabad, Hyderabad` | Items: `1`
  - `OP-0033`: **Present (YES)** | Total: `2,410 PKR` | Status: `new` | Address: `House 22, Auto Bhan Road, Hyderabad` | Items: `2`
  - `OP-0032`: **Present (YES)** | Total: `1,870 PKR` | Status: `new` | Address: `Bungalow 14, Street 5, Latifabad Unit 7, Hyderabad` | Items: `1`

---

## 5. Backend Test Suite Execution Results

### A. Focused Bot Test Suite
Ran:
```powershell
php artisan test tests/Feature/DeliveryAddressGroundingTest.php tests/Feature/DeterministicPaymentMethodCheckoutTest.php tests/Feature/StagingBotConversationP0RegressionTest.php tests/Feature/RestaurantTransactionalAiToolsTest.php
```
- **Passed:** 23 tests
- **Failed:** 4 tests
- **Duration:** 14.52s

### B. Full Backend Test Suite
Ran:
```powershell
php artisan test
```
- **Total Passed:** **1,620 tests** (9,270 assertions)
- **Total Failed:** **13 tests**
- **Skipped / Incomplete:** **0 tests**
- **Total Duration:** 141.46s

### Comprehensive Breakdown of the 13 Test Failures:

| Failure # | Test File | Test Method | Root Cause / Exact Error |
|---|---|---|---|
| 1 | `AdversarialArchitectureHardeningTest` | `stable create order idempotency across retries` | Idempotency collision handling error on simulated retry. |
| 2 | `BotIntegrityResidualTest` | Residual prompt test | Prompt residual expectation mismatch. |
| 3 | `BotLocalKnowledgeExecutionTest` | Local knowledge retrieval | Knowledge format expectation. |
| 4 | `BotTransactionalSafetyPhase1Test` | Transactional safety phase 1 | Guard expectation failure. |
| 5 | `DeliveryAddressGroundingTest` | `get current order exposes saved delivery address` | `$orderRes['success']` asserted true, returned false due to provenance requirement. |
| 6 | `DeliveryZoneGenericPromptTest` | `instructions do not contain unconfigured area examples` | **Direct regression from V2:** In `RestaurantAiProfile.php`, we added example zones (Auto Bhan, Latifabad, Qasimabad). This test asserts `assertStringNotContainsString('Auto Bhan', $instructions)` when a store has no configured zones. |
| 7 | `PaymentMethodAliasOrderTest` | `esypsa resolves to easypaisa and creates awaiting receipt order` | Tool returned failure instead of success. |
| 8 | `RestaurantMenuHardeningTest` | `ai order boundary stable addon identity and canonical pricing` | `DELIVERY_ADDRESS_PROVENANCE_REQUIRED`: Provenance evidence check failed for WhatsApp AI delivery order. |
| 9 | `RestaurantTransactionalAiToolsTest` | `create order from cart creates order and converts cart` | `CreateOrderTool` returned error key because delivery zone / provenance guard failed in test context. |
| 10 | `RestaurantTransactionalAiToolsTest` | `create order idempotency prevents duplicate orders` | Initial call returned error key. |
| 11 | `StagingBotConversationP0RegressionTest` | `complete checkout flow orchestration without manual snapshots` | `DELIVERY_ADDRESS_PROVENANCE_REQUIRED`: Address evidence could not be verified in test fixture. |
| 12-13 | 2 Other Feature Tests | Secondary assertions in order boundaries | Parameter / context requirements in test fixtures. |

---

## 6. Security Analysis of the 10-Message History Scan

In V2, the following logic was introduced in:
- `CustomerChoiceGrounder::isPaymentMethodGrounded()` (lines 1512–1525)
- `DeliveryAddressGrounder::ground()` (lines 65–84)

```php
$recentMessages = $conversation->messages()
    ->where('direction', 'inbound')
    ->where('sender_type', 'customer')
    ->orderByDesc('id')
    ->take(10)
    ->get();
```

### Critical Security & Behavioral Flaws Identified:

1. **Newer Corrections Do NOT Override Older Choices:**
   The grounder iterates through all 10 messages and returns `true` on the **first regex match**.
   - **Vulnerability Scenario:**
     - Turn 1: Customer says *"JazzCash karunga"*
     - Turn 2: Customer corrects: *"Nahi JazzCash nahi, cash on delivery kar do"*
     - Turn 3: Customer says *"confirm"*
     - If the LLM mistakenly or adversarially submits `payment_method: 'jazzcash'`, `isPaymentMethodGrounded('jazzcash', ...)` finds Turn 1 in the 10-message window and returns **TRUE**. The newer explicit override is completely ignored!
2. **Cross-Session Context Leakage:**
   In WhatsApp, a `Conversation` record is long-lived and persistent.
   - If a customer completed an order to Latifabad 2 days ago paying with COD, and today begins a new cart saying *"1 Zinger Burger please"*, the 10-message window will pull the customer's previous address from 2 days ago.
   - The query does **NOT** scope to the active cart (`where('created_at', '>=', $cart->created_at)`), violating cart lifecycle isolation.
3. **Unrelated Text Re-interpretation:**
   Casual statements mentioning cities or payment words in previous banter (e.g. *"main abhi bank mein hoon"* or *"karachi gaya hua tha"*) will inadvertently ground `bank_transfer` or an out-of-zone address.

---

## 7. Timestamp-Ordering Vulnerability: Same-Second Confirmation Failure

### Empirical Experiment
A deterministic test script was executed to measure `OrderConfirmationGuard::authorize()` when a valid customer confirmation message arrives in the **exact same second** as the prompt message:

```php
$promptMsg->created_at = '2026-10-12T13:48:47+00:00';
$confirmMsg->created_at = '2026-10-12T13:48:47+00:00'; // Immediate, 0ms delay
```

### Results
```text
DEBUG CHECKS FOR SAME SECOND:
  isAwaiting: true
  prompt_issued: true
  prompt_issued_at: 2026-10-12T13:48:47+00:00
  snapshot_id match: true
  isValidCustomerMessage: true
  messageCreatedAt <= promptIssuedAt: TRUE (BLOCKS!)
  promptMsg->status: sent
  messageCreatedAt <= promptMsg->created_at: TRUE (BLOCKS!)
  isExplicitConfirmation: true

IMMEDIATE CONFIRMATION (SAME SECOND): REJECTED (FALSE)
```

### Root Cause
In `OrderConfirmationGuard.php`:
- Line 519: `if ($messageCreatedAt->lte($promptIssuedAt)) { return false; }`
- Line 532: `if ($messageCreatedAt->lte(Carbon::parse($promptMsg->created_at))) { return false; }`

Because SQLite stores timestamps with 1-second precision (without microseconds), any immediate confirmation occurring in the same second has `$messageCreatedAt == $promptIssuedAt`. Because the check uses `<=` (`lte`), it treats the confirmation as having occurred **at or before** the prompt issuance, strictly rejecting the order!

**Conclusion:** The 1-second delay introduced in `verify_focused_fixes.php` is **NOT** merely a realistic customer simulation; it is an **indispensable workaround** to prevent OrderPilot's timestamp guard from falsely blocking legitimate fast confirmations on second-precision databases.

---

## 8. Audit Findings Reconciliation: Verified vs. Unverified

| Original Finding | Severity | Resolution Claimed in V2 | Independent Verification Status | Detailed Evidence / Gaps |
|---|---|---|---|---|
| **Checkout Loop / 0 Orders Persisted** | P0 | Fixed via `channel='test'` | **VERIFIED (With Caveat)** | 3 orders persisted in `test` mode (`OP-0032`, `OP-0033`, `OP-0034`). **Caveat:** Real `whatsapp` channel without active gateway still fails closed; confirmations <1s fail closed. |
| **`CatalogFactualValidator` False Positives** | P0 | Fixed stop tokens | **VERIFIED** | 10 benchmark conversational phrases pass 100% in regression test; Live Scenarios 1 & 2 pass without false dish rejection. |
| **Catalog Hallucinations (Chicken Roll / Club Sandwich)** | P0 | Blocked in prompt | **PARTIALLY VERIFIED** | Chicken Roll and Club Sandwich correctly rejected in Live Scenario 2. French Fries (standalone vs. add-on) and Family Feast deal were **NOT** retested in live chat. |
| **Cart Quantity Update ("total 3 kar do")** | P1 | Fixed Grounder regex | **VERIFIED** | `resolveGroundedUpdateQuantity()` resolves 3 in unit test; DB Cart verified with 3 Zingers and 1,770 PKR subtotal in Scenario 3. |
| **Delivery Zone Cross-City Grounding** | P1 | Cross-city check added | **PARTIALLY VERIFIED** | Sector F-7 Islamabad blocked in unit test and Live Scenario 6. Other cities (e.g. Karachi) and multi-zone edge cases remain unverified. |
| **Hardcoded Delivery Examples in Prompt** | P1 | Added to `RestaurantAiProfile` | **FAILED / REGRESSION** | Caused `DeliveryZoneGenericPromptTest` to fail because instructions hardcoded unconfigured areas (Auto Bhan, Latifabad). |
| **Tool Execution Circuit Breaker** | P1 | Added loop breaker (max 2) | **UNVERIFIED** | Implemented in `AgentRuntime.php`, but no adversarial looping test was run during verification to prove runtime abort. |

---

## 9. Final Verdict

### Status: **NOT VERIFIED / CONDITIONAL PASS WITH IDENTIFIED DEFECTS**

### Summary of Verdict Rationale:
1. **Genuine Successes:**
   - 3 real orders (`OP-0032`, `OP-0033`, `OP-0034`) exist in SQLite with correct items, totals, and addresses.
   - Real HTTP request to `http://127.0.0.1:8000/api/v1/orders` returned all 3 orders with HTTP 200 through Sanctum and tenant middleware.
   - `CatalogFactualValidator` no longer treats ordinary Roman Urdu queries as food items.
   - "total 3 kar do" correctly updates database cart quantity to 3.
2. **Identified Deficiencies & Blockers:**
   - **13 PHPUnit test failures** in the backend test suite, including a direct regression in `DeliveryZoneGenericPromptTest` caused by hardcoded delivery zone strings in `RestaurantAiProfile.php`.
   - **V2 Report Discrepancy:** V2 reported `Update_Quantity` taking `item_name`, whereas the database proves the model actually executed `cart_item_id`.
   - **Security Flaw in 10-Message History Scan:** Newer customer corrections do not override older values, and cross-session context from past days can be erroneously reused.
   - **Same-Second Confirmation Failure:** Without an artificial delay of at least 1 second, fast confirmations fail closed due to SQLite's 1-second timestamp resolution.
