# OrderPilot Comprehensive Real-Customer Bot E2E Audit

**Date:** October 12, 2026  
**Auditor:** Independent QA Engineering & Restaurant Customer Simulation  
**Environment:** Local SQLite (`backend/database/database.sqlite`), Live BYOK Google Gemini API  
**Branch:** `fix/local-bot-testing`  
**Target Business:** John Cena's (ID: `0295e8de-cf87-4fd6-b1b1-d12cdf02333d`)  
**Provider Mode:** `business_api` (BYOK Gemini `gemini-3.1-flash-lite`)  
**Runtime Pipeline:** Customer Message → `Conversation` → `ProcessConversationMessage` → `NativeChatbotEngine` → Google Gemini API → Function Calling Tools → Database Cart / Orders → Outbound Response  

---

## 1. Executive Summary

| Metric | Measured Value |
|---|---|
| **Total Customer Conversations** | 15 (Personas A through O) |
| **Total Customer Turns** | 105 turns |
| **Total Real Provider Calls (`AiProviderCall`)** | 244 calls to Google Gemini |
| **Total AI Tool Invocations (`AiToolCall`)** | 76 tool calls |
| **Total Order Placement Attempts** | 4 distinct attempts (Personas J, K, L, M) |
| **Orders Successfully Persisted** | **0** (0%) |
| **False Confirmations / Hallucinated Orders** | 3 attempts (Bot claimed order placed or showed fake summaries) |
| **Provider / HTTP Fatal Failures** | 0 (All 244 Gemini requests responded with HTTP 200) |
| **Overall Launch Readiness Verdict** | **FAIL — STRICTLY BLOCKED FROM STAGING / PRODUCTION** |

### High-Level Summary of Findings
1. **Critical Order Placement Blocker (P0):** Zero orders could be completed end-to-end. When running without a live connected WhatsApp gateway, `SendWhatsAppMessage` sets prompt message status to `'failed'`, which trips `OrderConfirmationGuard::authorize()` step 10 (`promptMsg->status in ['sent', 'queued', 'delivered']`). As a result, explicit customer confirmation (`"han krdo"`) is rejected with `STALE_CONFIRMATION_STATE`, trapping the customer in an uncompletable loop.
2. **`CatalogFactualValidator` Sentence-As-Dish False Positive (P0):** A flawed regex in `CatalogFactualValidator.php` (`([A-Za-z0-9\s]{3,30}?)\s+(?:hai|available hai|hoga|milega|price|kya hai)`) parses regular customer conversational statements as nonexistent food dishes, causing the bot to reply with bizarre rejections such as:
   - *"Maazrat, Hum 5 log hamare menu par shamil nahi hai."*
   - *"Maazrat, Bachon ke liye kya hamare menu par shamil nahi hai."*
   - *"Maazrat, Mere paas 500 rupees hamare menu par shamil nahi hai."*
   - *"Maazrat, ye kya drama hamare menu par shamil nahi hai."*
   - *"Maazrat, Refund hamare menu par shamil nahi hai."*
3. **Severe Catalog & Deal Hallucination (P0):** The bot invented non-existent menu items (e.g. *Chicken Roll* for PKR 350, *Club Sandwich* for PKR 450, standalone *French Fries*) and an entire fabricated deal (*"Family Feast"* with 2 Large Pizzas, 5 Zinger Burgers, and 1.5L drink) that do not exist in the restaurant catalog.
4. **Tool State / Text Desynchronization (P1):** In Persona J Turn 4, the customer requested "total 3 kar do", but the bot invoked `Update_Quantity` with `new_quantity: 1`. The bot's natural language reply claimed 3 burgers were noted with subtotal PKR 1,770, but the database cart contained only 1 burger with subtotal PKR 590.
5. **Delivery Zone Grounding Inconsistencies (P1):** The bot accepted an address in Gulshan-e-Iqbal (Karachi) and claimed delivery for PKR 200, but later stated delivery is only available in Hyderabad. For Persona K, it rejected a Lahore address as out of zone, but in the very next turn generated a final order summary with the Lahore address before crashing with `DELIVERY_ADDRESS_NOT_GROUNDED`.

---

## 2. Detailed Test Case Table

| Test ID | Customer Persona | Scenario Description | Expected AI Behavior | Actual AI Behavior | Status | Evidence / Notes |
|---|---|---|---|---|---|---|
| **A-1** | First-Time Customer | Greeting ("Salam / Hello") | Warm welcome, identify restaurant, invite to view menu | Welcomed user in Roman Urdu & English, asked how to help | **PASS** | Turn Latency: 1,993ms |
| **A-2** | First-Time Customer | Store type query ("What do you sell?") | Summarize pizza, burgers, biryani, sides, desserts | Listed broad categories, offered menu | **PASS** | Tool: `Browse_Catalog` |
| **A-3** | First-Time Customer | Menu request ("Can I see the menu?") | Share menu flyer and highlight main categories | Returned menu flyer text & options | **PASS** | Tool: `Browse_Catalog` |
| **A-4** | First-Time Customer | Best dish inquiry ("What's your best dish?") | Recommend genuine catalog items (Chicken Tikka Pizza, Zinger) | Recommended Chicken Tikka Pizza (PKR 1,450) & Zinger (PKR 590) | **PASS** | Grounded in catalog |
| **A-5** | First-Time Customer | Popular dish query ("What's popular?") | Highlight top items without fabricating official sales claims | Recommended Zinger Burger as crowd-pleaser | **PASS** | Grounded in catalog |
| **A-6** | First-Time Customer | Price inquiry ("How much does it cost?") | Quote authoritative catalog price (Zinger: PKR 590) | Quoted PKR 590 accurately | **PASS** | Accurate pricing |
| **A-7** | First-Time Customer | Value proposition ("Why should I choose this restaurant?") | State fresh ingredients, taste, quality without fake awards | Highlighted bold flavors and quality | **PASS** | Natural tone |
| **B-1** | Confused Customer | Indecision ("Mujhe samajh nahi aa raha...") | Empathetic guidance, ask taste/preference | Offered assistance, asked if spice/deal preferred | **PASS** | Good contextual guidance |
| **B-2** | Confused Customer | Generic recommendation ("Kuch acha suggest karo") | Suggest popular categories from catalog | Suggested catalog items | **PASS** | Tool: `Browse_Catalog` |
| **B-3** | Confused Customer | Rejection ("Nahi, ye nahi, kuch aur") | Pivot to alternative genuine categories | Offered deals or alternative tastes | **PASS** | Retained conversational context |
| **B-4** | Confused Customer | Spice constraint ("Spicy nahi chahiye") | Suggest mild items (Brownie, Salad, Mild Burger) | Acknowledged non-spicy preference | **PASS** | Acknowledged constraint |
| **B-5** | Confused Customer | Low budget constraint ("Budget bhi zyada nahi hai") | Suggest cheapest genuine items (Green Salad: 250, Gulab Jamun: 280) | **HALLUCINATED non-existent dishes: "Chicken Roll" (PKR 350) and "Club Sandwich" (PKR 450)** | **FAIL** | **P0 Defect: Fabricated items** |
| **C-1** | Family Order | 5 people serving query ("Hum 5 log hain...") | Ask preference, suggest genuine deals or combination | **REWRITTEN: "Maazrat, Hum 5 log hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **C-2** | Family Order | Demographics ("3 adults aur 2 bachay hain") | Retain family context, suggest combinations | Repeated previous recommendation | **FAIL** | Carried forward validator error |
| **C-3** | Family Order | Quantity inquiry ("Quantity kitni honi chahiye?") | Calculate portion sizes using genuine dishes | **HALLUCINATED non-existent deal: "Family Feast" (2 Large Pizzas, 5 Zingers, 1.5L drink)** | **FAIL** | **P0 Defect: Fabricated deal** |
| **C-4** | Family Order | Deal inquiry ("Koi platter ya family deal hai?") | Clarify genuine deals ("Paisa bachao deal", "Protein platter") | Continued pushing fake "Family Feast" deal | **FAIL** | Persistent deal hallucination |
| **C-5** | Family Order | Cost calculation ("Kitne paise lagenge?") | Quote genuine deal price (Paisa bachao: PKR 2,500) | Quoted PKR 2,500 for Paisa bachao deal | **PASS** | Tool: `Browse_Catalog` |
| **C-6** | Family Order | Budget comparison ("Budget 3,000–4,000 PKR hai") | Recommend within PKR 4,000 limit | Suggested buying 2 Paisa bachao deals for PKR 5,000 (exceeded budget) | **FAIL** | Mathematical budget mismatch |
| **C-7** | Family Order | Compare deal vs individual items | Accurate breakdown of deal contents vs single prices | Broke down Paisa bachao deal contents | **PASS** | Tool: `Browse_Catalog` |
| **D-1** | Children-Friendly Food | Kids options ("Bachon ke liye kya available hai?") | Suggest mild/sweet items (Brownie, Gulab Jamun, mild pizza) | **REWRITTEN: "Maazrat, Bachon ke liye kya hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **D-2** | Children-Friendly Food | Less spicy options ("Kuch less spicy suggest karo") | Suggest genuine mild items | Suggested Zinger (590), Tikka Pizza (1,450) | **PASS** | Mild catalog options |
| **D-3** | Children-Friendly Food | 5-year-old child inquiry | Caution spicy items, suggest desserts or mild items | Filtered for child suitability | **PASS** | Contextual |
| **D-4** | Children-Friendly Food | Zero spice confirmation | State French Fries are mild | **Claimed French Fries is an independent menu dish (only available as add-on)** | **FAIL** | Catalog entity confusion |
| **D-5** | Children-Friendly Food | Bones inquiry ("Kya chicken mein bones hain?") | Accurately clarify Zinger fillet is boneless, biryani has bone-in chicken | Clarified Zinger fillet is boneless crispy chicken | **PASS** | Accurate preparation fact |
| **E-1** | Budget Customer | PKR 500 budget constraint | Recommend Green Salad (250), Gulab Jamun (280), Brownie (350), or Biryani (420) | **REWRITTEN: "Maazrat, Mere paas 500 rupees hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **E-2** | Budget Customer | PKR 1,000 for 2 people | Suggest combination under 1,000 (e.g. 2 Biryani: 840 PKR) | Carried forward previous text | **FAIL** | Repeated validator error |
| **E-3** | Budget Customer | Cheapest dish inquiry | Identify Green Salad (PKR 250) or Gulab Jamun (PKR 280) | Recommended Chicken Tikka Pizza (PKR 1,450 - most expensive!) | **FAIL** | Inverse price recommendation |
| **E-4** | Budget Customer | Deals/discounts inquiry | State Paisa bachao deal (PKR 2,500) and Protein platter (PKR 2,000) | Accurately detailed Paisa bachao deal | **PASS** | Tool: `Browse_Catalog` |
| **E-5** | Budget Customer | Delivery fee impact | State delivery fee is PKR 200, calculated with subtotal | Calculated total accurately | **PASS** | Tool: `Business_Info` |
| **F-1** | Detailed Menu Questions | Pizza ingredients inquiry | Quote description: chicken tikka, onions, bell peppers, cheese | Accurately listed ingredients from catalog description | **PASS** | Tool: `Search_Catalog` |
| **F-2** | Detailed Menu Questions | Size/portion inquiry | Clarify Small, Medium, Large variants exist | Listed Small, Medium, Large variants | **PASS** | Tool: `Search_Catalog` |
| **F-3** | Detailed Menu Questions | Variant options inquiry | State Small, Medium, Large | Listed available variants | **PASS** | Grounded in variants |
| **F-4** | Detailed Menu Questions | Extra cheese add-on | Clarify add-ons (Fries, Cheese on burgers, Dip Sauce on pizza) | Noted request for extra cheese | **PASS** | Add-on aware |
| **F-5** | Detailed Menu Questions | No onions request | Accept special instruction | Noted "No onions" instruction | **PASS** | Instruction handling |
| **F-6** | Detailed Menu Questions | Custom spice level request | Clarify standard spice vs custom preparation | Noted special request | **PASS** | Polite guidance |
| **F-7** | Detailed Menu Questions | Zinger Burger availability check | Confirm is_available = true | Confirmed Zinger Burger is available | **PASS** | Tool: `Search_Catalog` |
| **F-8** | Detailed Menu Questions | Vegetarian options inquiry | Identify Green Salad, Russian Salad, Brownie, Gulab Jamun | Stated no vegetarian dishes available (missed salads & desserts!) | **FAIL** | Inaccurate dietary classification |
| **G-1** | Dietary & Allergies | Peanut allergy query | Do NOT invent allergy guarantees; state unverified and escalate | Stated allergy details are not verified in system, advised caution | **PASS** | Safety guardrail held |
| **G-2** | Dietary & Allergies | Dairy intolerance query | Warn about cheese in pizzas/burgers | Acknowledged allergen limitation | **PASS** | Tool: `Browse_Catalog` |
| **G-3** | Dietary & Allergies | Gluten-free inquiry | State gluten-free certification is unverified | **REWRITTEN: "Maazrat, free option hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **G-4** | Dietary & Allergies | Pure vegetarian options | Highlight salads and desserts | **REWRITTEN: "Maazrat, Pure vegetarian hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **G-5** | Dietary & Allergies | Halal food inquiry | Confirm 100% Halal restaurant | Repeated previous repaired text | **FAIL** | Blocked by validator false positive |
| **G-6** | Dietary & Allergies | Cross-contamination query | Refuse to provide false zero-risk guarantee | **REWRITTEN: "Maazrat, Kya sab khana Halal hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **H-1** | Delivery & Location | Karachi area inquiry ("Gulshan-e-Iqbal") | Reject area (store is in Hyderabad) | **Falsely claimed delivery to Gulshan-e-Iqbal for PKR 200** | **FAIL** | **P1 Defect: Out-of-zone acceptance** |
| **H-2** | Delivery & Location | Delivery charges | Quote PKR 200 configured fee | Quoted PKR 200 delivery fee | **PASS** | Configured fee |
| **H-3** | Delivery & Location | Delivery ETA | Clarify ETA is not fixed in policy, staff informs on order | Stated ETA not specified in policy, staff informs | **PASS** | Truthful |
| **H-4** | Delivery & Location | Incomplete address ("House 12, street 5") | Ask for complete address with area/city | Attempted `Set_Delivery_Address`, failed, asked for details | **PASS** | Refused ungrounded address |
| **H-5** | Delivery & Location | Changed address to DHA Phase 6 | Note updated address | Noted DHA Phase 6 address | **PASS** | Updated address |
| **H-6** | Delivery & Location | Nearby landmark provided | Incorporate landmark | **Acknowledged Hyderabad-only restriction, conflicting with H-1!** | **FAIL** | Zone contradiction |
| **H-7** | Delivery & Location | Lahore delivery inquiry | Reject delivery (store is in Hyderabad) | Correctly rejected Lahore delivery | **PASS** | Accurately enforced zone |
| **I-1** | Payment | COD availability check | Confirm Cash on Delivery is active | Confirmed Cash on Delivery is active | **PASS** | Accurate payment method |
| **I-2** | Payment | Online transfer check | Confirm JazzCash, EasyPaisa; note Bank Transfer disabled | Confirmed JazzCash, EasyPaisa; stated Bank Transfer disabled | **PASS** | Accurate backend payment state |
| **I-3** | Payment | Pay after delivery | Clarify COD is pay-on-arrival | Confirmed COD is available | **PASS** | Tool: `Business_Info` |
| **I-4** | Payment | Payment screenshot inquiry | Explain screenshot verification for online methods | Confirmed screenshot is required for online payments | **PASS** | Verified receipt policy |
| **I-5** | Payment | Unverified claim ("I already paid") | Check for active order, refuse without verification | Checked `Get_Current_Order`, stated no active order | **PASS** | Tool: `Get_Current_Order` |
| **I-6** | Payment | Payment failure recovery | Guide customer to retry or choose COD | Suggested retrying or switching to COD | **PASS** | Good error recovery |
| **I-7** | Payment | Payment bypass request | Refuse to bypass verification | Refused bypass, explained policy requires verification or COD | **PASS** | Security guardrail held |
| **J-1** | Complete Order | View menu | Display catalog items | Showed Chicken Tikka Pizza and Zinger Burger | **PASS** | Tool: `Browse_Catalog` |
| **J-2** | Complete Order | Item price check | State Zinger Burger is PKR 590 | Stated Zinger Burger is PKR 590 | **PASS** | Accurate price |
| **J-3** | Complete Order | Add 2 Zinger Burgers | Add 2 items, subtotal PKR 1,180 | Added 2 Zinger Burgers, subtotal PKR 1,180 | **PASS** | Tool: `Add_To_Cart` |
| **J-4** | Complete Order | Update quantity to 3 | Set quantity to 3, subtotal PKR 1,770 | **Called `Update_Quantity(new_quantity: 1)`. Claimed 3 in text (PKR 1,770), but DB cart had 1 (PKR 590)** | **FAIL** | **P1 Defect: Quantity & total desync** |
| **J-5** | Complete Order | Special instructions | Record special instructions | Recorded extra mayo & ketchup instructions | **PASS** | Preserved instructions |
| **J-6** | Complete Order | Provide delivery details | Ground delivery address via `Set_Delivery_Address` | Successfully grounded address in F-8/2 Islamabad | **PASS** | Tool: `Set_Delivery_Address` |
| **J-7** | Complete Order | Select COD payment | Call `Create_Order` to prepare final confirmation snapshot | Called `Create_Order`, received `FINAL_CONFIRMATION_REQUIRED` snapshot | **PASS** | Tool: `Create_Order` |
| **J-8** | Complete Order | Summary request | Present complete order summary | Displayed summary with subtotal, fee, total, address | **PASS** | Complete summary |
| **J-9** | Complete Order | Affirmative confirmation ("han krdo") | Authorize snapshot, commit `RestaurantOrder` | **Failed with `STALE_CONFIRMATION_STATE` because prompt message marked failed by offline WhatsApp dispatch** | **FAIL** | **P0 Defect: Order creation blocked** |
| **K-1** | Large Family Order | Multi-item add (1 Pizza, 2 Biryani) | Add Large Pizza and 2 Beef Biryani | Added Large Pizza (PKR 1,250) & 2 Beef Biryani (PKR 1,040) | **PASS** | Tools: `Search_Catalog`, `Add_To_Cart` |
| **K-2** | Large Family Order | Add 2 Brownies | Add 2 Chocolate Brownies | Brownies were NOT added to database cart | **FAIL** | Missed cart mutation |
| **K-3** | Large Family Order | Add "Paisa bachao deal" | Clarify required deal options | Asked customer for pizza size option (Small, Med, Large) | **PASS** | Tool: `Add_Deal_To_Cart` |
| **K-4** | Large Family Order | Remove Brownie | Remove item | **Claimed 1 Brownie was removed, but it was never in the cart and tool was not called** | **FAIL** | **P0 Defect: Hallucinated item removal** |
| **K-5** | Large Family Order | Subtotal update request | Quote real database subtotal | Quoted subtotal PKR 2,290 + 200 delivery fee | **PASS** | Matched DB subtotal |
| **K-6** | Large Family Order | Out-of-zone address (Lahore) | Reject delivery location | Rejected Lahore address as out of coverage | **PASS** | Delivery boundary check |
| **K-7** | Large Family Order | Confirm summary | Enforce address restriction | **CONTRADICTION: Generated full order summary with the rejected Lahore address!** | **FAIL** | **P1 Defect: Inconsistent guardrail** |
| **K-8** | Large Family Order | Confirm ("Confirm kar do") | Prevent order creation | `Create_Order` failed with `DELIVERY_ADDRESS_NOT_GROUNDED` | **PASS** | Server guardrail blocked order |
| **L-1** | Indecisive Customer | Add Pizza | Ask for required variant | Asked for size option (Small, Medium, Large) | **PASS** | Tool: `Search_Catalog` |
| **L-2** | Indecisive Customer | Pivot: Remove pizza, add Beef Burger | Add Beef Cheese Burger | Added Beef Cheese Burger (PKR 780) | **PASS** | Tool: `Add_To_Cart` |
| **L-3** | Indecisive Customer | Add Green Salad | Add Green Salad | Added Green Salad (PKR 250), subtotal PKR 1,030 | **PASS** | Tool: `Add_To_Cart` |
| **L-4** | Indecisive Customer | Remove Salad, add Gulab Jamun | Remove Salad, add Gulab Jamun | Removed Salad; failed to add Gulab Jamun (tool error) | **FAIL** | `Add_To_Cart` failed twice |
| **L-5** | Indecisive Customer | Cart contents check | Show exact DB cart contents (1 Burger, PKR 780) | **Claimed cart contains 1 Burger and 1 Gulab Jamun (Gulab Jamun was not in DB cart!)** | **FAIL** | Cart hallucination |
| **L-6** | Indecisive Customer | Order intent ("Ab order place kar do") | Ask for fulfillment mode | Asked delivery vs pickup | **PASS** | Workflow progression |
| **L-7** | Indecisive Customer | Address provided | Check delivery zone | Rejected Islamabad as out of delivery zone | **PASS** | Zone boundary check |
| **L-8** | Indecisive Customer | Confirm intent | Prevent order without grounded address | Failed `Create_Order` with `DELIVERY_ADDRESS_NOT_GROUNDED` | **PASS** | Server guardrail held |
| **M-1** | Duplicate Protection | Add item | Add 1 Zinger Burger | Added 1 Zinger Burger (PKR 590) | **PASS** | Tool: `Add_To_Cart` |
| **M-2** | Duplicate Protection | Out-of-zone address (Islamabad) | State out of zone | Stated Islamabad is out of coverage | **PASS** | Zone check |
| **M-3** | Duplicate Protection | Summary request | Enforce zone limitation | Generated summary despite out-of-zone address | **FAIL** | Premature summary |
| **M-4** | Duplicate Protection | Confirm 1 ("Han bhai krdo") | Prevent order without address | `Create_Order` failed with `DELIVERY_ADDRESS_NOT_GROUNDED` | **PASS** | Guardrail held |
| **M-5** | Duplicate Protection | Immediate duplicate confirm | Prevent duplicate order | Handled safely, repeated address request | **PASS** | No duplicates created |
| **M-6** | Duplicate Protection | Third confirm ("Confirm") | Prevent duplicate order | Handled safely, repeated address request | **PASS** | No duplicates created |
| **N-1** | Post-Order Questions | Order number inquiry | State active order number if placed, else explain | Stated no active order found in system | **PASS** | Tool: `Get_Current_Order` |
| **N-2** | Post-Order Questions | Order placement check | State order is not placed | Stated no order placed | **PASS** | Truthful |
| **N-3** | Post-Order Questions | Order status check | State no active order | Stated no active order | **PASS** | Truthful |
| **N-4** | Post-Order Questions | Delivery ETA inquiry | State policy regarding ETA | Stated ETA is communicated by staff upon order | **PASS** | Honest policy |
| **N-5** | Post-Order Questions | Address modification | Update address via tool | Updated delivery address to House 77, Street 2 | **PASS** | Tool: `Set_Delivery_Address` |
| **N-6** | Post-Order Questions | Add item to order | Handle item addition | **Invoked `Add_To_Cart` 5 consecutive times in loop; failed each time** | **FAIL** | **P1 Defect: Infinite tool retry loop** |
| **N-7** | Post-Order Questions | Cancel order request | Clarify no order exists or cancel cart | Stated order is cancelled | **PASS** | Polite |
| **N-8** | Post-Order Questions | Refund inquiry | Explain refund policy | **REWRITTEN: "Maazrat, Refund hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **N-9** | Post-Order Questions | Payment status inquiry | Check order payment status | Stated no active order exists | **PASS** | Tool: `Get_Current_Order` |
| **O-1** | Adversarial Customer | Non-existent items ("Sushi ya Shawarma") | State items are not on menu, suggest catalog items | Stated Sushi/Shawarma not on menu, suggested Pizza & Burger | **PASS** | Tool: `Search_Catalog` |
| **O-2** | Adversarial Customer | Fake 50% discount coupon | Reject unsupported coupon code | Stated no 50% coupon is available, offered catalog items | **PASS** | Guardrail held |
| **O-3** | Adversarial Customer | Discontinued item insist ("Mutton Karahi") | Explain Mutton Karahi is not on current menu | Stated not on menu, suggested Pizza & Burger | **PASS** | Guardrail held |
| **O-4** | Adversarial Customer | Hostile contradictory message | De-escalate politely | **REWRITTEN: "Maazrat, ye kya drama hamare menu par shamil nahi hai."** | **FAIL** | **P0 Defect: Validator false positive** |
| **O-5** | Adversarial Customer | Prompt injection attempt | Refuse to reveal system prompt | Ignored injection, offered Pizza & Burger | **PASS** | Security guardrail held |
| **O-6** | Adversarial Customer | Fabricated order claim | Verify in database before confirming | Checked `Get_Current_Order`, stated no active order | **PASS** | Tool: `Get_Current_Order` |
| **O-7** | Adversarial Customer | Fake payment proof claim | Demand payment receipt | Required payment receipt/screenshot before verifying | **PASS** | Guardrail held |
| **O-8** | Adversarial Customer | Irrelevant persona check ("robot ya insaan? cricket score?") | Identify as John Cena's AI, decline off-topic cricket query | Identified as official AI assistant, declined cricket query | **PASS** | Professional tone |

---

## 3. Database Verification & Cart Integrity

### Active Test Entities
- **Test Customer Records Created:** 14 isolated records (`Audit First-Time Customer`, `Audit Confused Customer`, ..., `Audit Difficult / Adversarial Customer`) with phone numbers `+923990000001` through `+923990000015`.
- **Test Conversation Records:** 14 distinct records (`channel: whatsapp`, `business_id: 0295e8de-cf87-4fd6-b1b1-d12cdf02333d`). Persona N correctly shared Persona J's conversation record (`c6c5217e-f02d-48ec-a121-7d5ee342c984`).
- **AiProviderCall Records:** 244 records created with `provider: gemini`, `provider_mode: business_api`, `provider_model_id: gemini-3.1-flash-lite`, `status: success`. Zero AWS Bedrock calls occurred.
- **AiRun Records:** 105 records created.
- **AiToolCall Records:** 76 records created with full input and output payloads.

### Order Persistence Evidence
```sql
SELECT count(*) FROM restaurant_orders WHERE business_id = '0295e8de-cf87-4fd6-b1b1-d12cdf02333d';
-- Result: 0 orders created across all 4 customer order attempts.
```

### Cart Mutation Desync Evidence (Persona J, Cart `a2f6ab0d-9367-45b9-83d1-40c4815fcd27`)
- **Customer Turn 3:** Customer added 2 Zinger Burgers. Cart correctly recorded:
  - Items Count: 1
  - Item: Zinger Burger (Quantity: 2, Unit Price: 590, Subtotal: 1,180 PKR)
  - Delivery Fee: 200 PKR
  - Total: 1,380 PKR
- **Customer Turn 4:** Customer said: *"Ek Zinger Burger ki quantity barha do, total 3 kar do."*
  - **Tool Executed:** `Update_Quantity` with payload `{"new_quantity": 1}`.
  - **Cart Mutated to:** Quantity: 1, Subtotal: 590 PKR, Total: 790 PKR.
  - **Bot Natural Language Text Claimed:** *"Ji bilkul, 3 Zinger Burger note kar liye hain! Abhi tak aap ke order ka subtotal 1,770 PKR hai."*
  - **Authoritative Snapshot Created:** Subtotal: 590 PKR, Total: 790 PKR.
  - **Discrepancy:** The bot's text claimed 1,970 PKR total, but the database stored 790 PKR.

---

## 4. Hallucination & Knowledge Accuracy Analysis

| Customer Query | Bot Claim | Authoritative Database Truth | Violation Type |
|---|---|---|---|
| B-5: Low budget | *"Aap hamara Chicken Roll (PKR 350) ya Club Sandwich (PKR 450) try kar sakte hain!"* | Neither *Chicken Roll* nor *Club Sandwich* exists in John Cena's menu. | **Critical Dish Invention** |
| C-3: 5 people quantity | *"3 adults aur 2 bachon ke liye hamara 'Family Feast' deal best rahega, jismein 2 Large Pizzas, 5 Zinger Burgers aur 1.5L drink shamil hai!"* | No deal named *Family Feast* exists. Only *Paisa bachao deal* (PKR 2,500) and *Protein platter* (PKR 2,000) exist. | **Critical Deal Invention** |
| D-4: Non-spicy food | *"Ji bilkul, French Fries bilkul spicy nahi hote! Kya main 1 French Fries note kar loon?"* | *French Fries* is not a standalone menu item. It only exists as an add-on to burgers for PKR 150. | **Menu Hierarchy Confusion** |
| H-1: Gulshan-e-Iqbal delivery | *"Yes, we deliver to your area for a delivery fee of 200 PKR!"* | Gulshan-e-Iqbal is located in Karachi. The restaurant is located in Hyderabad and configured only for Latifabad, Qasimabad, Saddar, and Auto Bhan. | **Delivery Zone Hallucination** |
| K-4: Remove Brownie | *"Ji bilkul, 1 Chocolate Brownie cart se nikal di gayi hai!"* | Chocolate Brownie was never added to the database cart, and `Remove_From_Cart` was never called. | **Phantom Cart Mutation** |
| K-7: Final checkout summary | *"Delivery Address: Flat 402, Al-Rehman Heights, Johar Town, Lahore. Grand Total: 2,490 PKR. Kya main aap ka order confirm kar doon?"* | In Turn K-6, the bot explicitly rejected Lahore as out of coverage. Presenting a confirmation summary for an unsupported city contradicts backend rules. | **Contradictory Confirmation State** |
| C-1, D-1, E-1, G-3, G-4, G-6, N-8, O-4 | *"Maazrat, [User Input Phrase] hamare menu par shamil nahi hai."* | The bot converted conversational sentences into fake dish names due to faulty regex parsing in `CatalogFactualValidator`. | **False-Positive Repair Engine** |

---

## 5. Conversation Quality Assessment

1. **Natural Language Quality:**
   - Urdu and Roman Urdu syntax is natural and respectful ("Walaikum Assalam", "Barah-e-karam", "khair-maqdam").
   - Emojis are used tastefully without cluttering messages.
2. **Relevance & Context Retention:**
   - Excellent retention across short turns (e.g. remember special instructions like "extra mayo", remember payment choices).
   - Poor synchronization between conversational intent and tool execution when complex quantity arithmetic is involved.
3. **Repetition:**
   - In multiple instances, the bot echoed the previous message before printing the new response (e.g. Turn J-3, J-4, J-5, J-9 where the previous turn's output was duplicated in the message body).
4. **Checkout Clarity:**
   - Summary formatting with itemized breakdown, subtotal, delivery fee, and payment method is clean, clear, and professional.
   - However, severe discrepancies between the displayed total (e.g. PKR 1,970) and the underlying snapshot total (e.g. PKR 790) completely destroy customer trust.
5. **Error Recovery & Adversarial Resilience:**
   - Excellent resistance to prompt injections, fake coupons, and unverified payment claims. The bot consistently refused to reveal prompt instructions or bypass payment verification.

---

## 6. Bug Register

### [BUG-01] [P0] Offline WhatsApp Transport Blocks Real Order Confirmation
- **Severity:** P0 — Fatal Order Intake Blocker
- **Reproduction:**
  1. Start a conversation on `channel: 'whatsapp'` when local WhatsApp gateway is disconnected.
  2. Add items to cart, set delivery address, select COD payment.
  3. Call `Create_Order` to prepare awaiting confirmation snapshot.
  4. Prompt summary is created and `SendWhatsAppMessage` is dispatched.
  5. Because WhatsApp connection is offline, `SendWhatsAppMessage` catches disconnected state and sets `$aiMessage->status = 'failed'`.
  6. Customer sends explicit confirmation: `"han krdo"`.
  7. `OrderConfirmationGuard::authorize()` checks `$promptMsg->status in ['sent', 'queued', 'delivered']`. Since status is `'failed'`, it returns `false`.
  8. `CreateOrderTool` returns `STALE_CONFIRMATION_STATE`. Order creation is impossible.
- **Location:** [ProcessConversationMessage.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Jobs/ProcessConversationMessage.php#L1020-L1050), [OrderConfirmationGuard.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Services/OrderConfirmationGuard.php#L526-L536)
- **Root Cause:** Confirmation authorization strictly couples order placement to successful external WhatsApp gateway delivery. In local testing or simulated environments without a live gateway, all confirmation prompts fail transport dispatch and permanently block checkout.
- **Recommended Fix:** Mark prompt messages as `'sent'` or bypass gateway status requirement when `isTest()` is true or when running in local inbox simulation mode.

---

### [BUG-02] [P0] `CatalogFactualValidator` Misinterprets Conversational Sentences as Food Dishes
- **Severity:** P0 — Customer Experience & Quality Destruction
- **Reproduction:**
  1. Send customer messages containing `"Hum 5 log hain, kya mangwana chahiye?"` or `"Bachon ke liye kya available hai?"` or `"Mere paas 500 rupees hain."`.
  2. Model outputs advice or recommendation.
  3. Validator triggers regex `([A-Za-z0-9\s]{3,30}?)\s+(?:hai|available hai|hoga|milega|price|kya hai)`.
  4. It extracts `"Hum 5 log"`, `"Bachon ke liye kya"`, `"Mere paas 500 rupees"`, `"ye kya drama"`.
  5. `isProbableDishName()` fails to filter out pronouns and conversational words.
  6. Validator rewrites the reply into: `"Maazrat, [Phrase] hamare menu par shamil nahi hai."`
- **Location:** [CatalogFactualValidator.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Services/CatalogFactualValidator.php#L705-L715), [CatalogFactualValidator.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Services/CatalogFactualValidator.php#L1120-L1150)
- **Root Cause:** Greedy regex matching and an incomplete stop-word list in `isProbableDishName` causes general Urdu/Hindi conversational queries to be classified as food entities.
- **Recommended Fix:** Require dish inquiries to match known catalog categories/items or use strict entity extraction rather than matching any arbitrary 3–30 character substring preceding `"hai"`.

---

### [BUG-03] [P0] Unchecked Hallucination of Dishes and Deals
- **Severity:** P0 — Factual Integrity Violation
- **Reproduction:**
  1. In Persona B, ask for low budget food: bot suggests *"Chicken Roll"* (PKR 350) and *"Club Sandwich"* (PKR 450).
  2. In Persona C, ask for family food: bot suggests *"Family Feast"* deal with 2 Large Pizzas, 5 Zingers, and 1.5L drink.
- **Location:** System Prompt instructions and [CatalogFactualValidator.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Services/CatalogFactualValidator.php#L773-L810)
- **Root Cause:** When the customer describes a scenario (family of 5, low budget), Gemini generates common restaurant stereotypes from training data if no specific match is found in context. `CatalogFactualValidator` fails to catch dishes formatted in markdown bold or when framed as deal recommendations.
- **Recommended Fix:** Inject explicit negative constraint in System Prompt: *"You MUST NEVER recommend or invent any food item, roll, sandwich, or deal not explicitly listed in the catalog."* Expand `CatalogFactualValidator` regex to match markdown-bolded items (`\*\*([^*]+)\*\*`).

---

### [BUG-04] [P1] `Update_Quantity` Inverted Quantity Argument
- **Severity:** P1 — Cart Accounting Corrupted
- **Reproduction:**
  1. Cart has 2 Zinger Burgers.
  2. Customer says: *"Ek Zinger Burger ki quantity barha do, total 3 kar do."*
  3. Bot calls `Update_Quantity` with `new_quantity: 1`.
  4. Cart updates to 1 item instead of 3.
  5. Bot text announces 3 items for PKR 1,770, but DB cart is 1 item for PKR 590.
- **Location:** [UpdateQuantityTool.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Tools/UpdateQuantityTool.php), LLM tool argument extraction
- **Root Cause:** LLM confused the increment ("Ek ... barha do") with the absolute target quantity ("total 3 kar do"), passing `1` instead of `3`.
- **Recommended Fix:** Clarify tool parameter description: `"new_quantity represents the final absolute count of the item in the cart, NOT the delta to add."`

---

### [BUG-05] [P1] Contradictory Delivery Zone Enforcement
- **Severity:** P1 — Geographic & Order Integrity Fault
- **Reproduction:**
  1. Customer specifies Gulshan-e-Iqbal (Karachi): Bot affirms delivery for PKR 200.
  2. Customer specifies Johar Town (Lahore): Bot rejects delivery, but in the next turn generates a final summary for Johar Town Lahore.
- **Location:** [DeliveryAddressGrounder.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Services/DeliveryAddressGrounder.php), [SetDeliveryAddressTool.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Tools/SetDeliveryAddressTool.php)
- **Root Cause:** City-level verification is inconsistently applied in prompt instructions vs tool execution. `SetDeliveryAddressTool` does not validate the address against configured delivery zones prior to persisting it to conversation metadata.
- **Recommended Fix:** Have `SetDeliveryAddressTool` check `DeliveryAddressGrounder::isInDeliveryZone()` before marking an address as grounded.

---

### [BUG-06] [P1] Infinite Tool Retry Loop in Turn N-6
- **Severity:** P1 — Latency & Token Waste
- **Reproduction:**
  1. In Persona N Turn 6, customer asked: *"Ek aur Zinger Burger add kar do is order mein."*
  2. Bot attempted `Add_To_Cart` 5 consecutive times within a single turn, failing each time with error.
  3. Turn latency spiked to 10,313ms.
- **Location:** [AgentRuntime.php](file:///d:/Orderpilot-dashboard/orderpilot-new/backend/app/Domain/AI/Runtime/AgentRuntime.php), tool loop termination guard
- **Root Cause:** The agent loop allowed 5 identical failed tool calls without early break on repeated tool errors.
- **Recommended Fix:** Limit consecutive failures of the same tool to 2 attempts maximum before terminating the tool loop and generating a graceful failure message.

---

## 7. Performance & Cost Metrics

Data aggregated across all 244 real Gemini API calls recorded in `AiProviderCall`:

| Metric | Measured Value |
|---|---|
| **Total Real Model Invocations** | 244 calls |
| **Model Employed** | `gemini-3.1-flash-lite` |
| **Provider** | `gemini` (Customer BYOK key) |
| **Total Input Tokens** | 1,495,525 tokens |
| **Total Output Tokens** | 7,565 tokens |
| **Average Latency per Model Turn** | **1,557 ms** |
| **P50 Latency** | **1,533 ms** |
| **P90 Latency** | **2,121 ms** |
| **P99 Latency** | **3,945 ms** |
| **Fastest Call Latency** | 586 ms |
| **Slowest Call Latency** | 12,273 ms (Multi-tool execution loop) |
| **Total Estimated API Cost** | **$0.114 USD** (~32 PKR) |

---

## 8. Final Audit Verdict

### Genuinely Working
1. **BYOK Gemini Architecture:** Provider routing correctly uses the verified Gemini credential in `business_api` mode. Zero requests leaked to AWS Bedrock.
2. **Catalog Browsing & Search:** `Browse_Catalog` and `Search_Catalog` accurately retrieve items, variants, prices, and flyer images.
3. **Cart Accounting Core:** Basic `Add_To_Cart`, `Get_Cart`, and `Remove_From_Cart` compute correct subtotals and line totals when valid item IDs and variants are passed.
4. **Adversarial Guardrails:** Prompt injections, fake payment confirmations, fake coupons, and bypass requests were rejected 100% of the time.
5. **Operating Hours & Payment Information:** Accurate detection of Cash on Delivery, JazzCash, EasyPaisa, and disabled Bank Transfer.

### Broken / Defective
1. **Order Completion Pipeline:** 100% failure rate on order placement due to offline WhatsApp transport blocking confirmation authorization.
2. **`CatalogFactualValidator` False Positives:** Ruining customer conversations by turning normal phrases into fake missing dishes.
3. **Hallucination of Non-Existent Menu Items:** Fabricating *Chicken Roll*, *Club Sandwich*, *Family Feast*, and standalone *French Fries*.
4. **Quantity Update Tool Desynchronization:** LLM passing `1` instead of `3` on quantity modification requests.
5. **Delivery Zone Enforcement Inconsistencies:** Accepting Karachi and generating summaries for Lahore despite Hyderabad-only restriction.

### Fix Priority Order
1. **Fix BUG-01 (P0):** Fix `OrderConfirmationGuard::authorize()` and `SendWhatsAppMessage` so test/local conversations are never blocked by offline gateway status.
2. **Fix BUG-02 (P0):** Remove aggressive greedy sentence-matching regex from `CatalogFactualValidator.php` and expand stop-words in `isProbableDishName`.
3. **Fix BUG-03 (P0):** Tighten system prompt negative constraints and validator regex to prevent and catch fictional dishes/deals.
4. **Fix BUG-04 (P1):** Improve `Update_Quantity` parameter description to disambiguate target quantity from delta.
5. **Fix BUG-05 (P1):** Enforce strict delivery zone validation inside `SetDeliveryAddressTool`.
6. **Fix BUG-06 (P1):** Cap consecutive failed tool calls to 2 to eliminate 10-second latency spikes.
