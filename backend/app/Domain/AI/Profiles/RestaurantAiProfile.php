<?php

namespace App\Domain\AI\Profiles;

use App\Models\Business;

class RestaurantAiProfile implements AiProfileInterface
{
    public function getKey(): string
    {
        return 'restaurant';
    }

    public function getAllowedTools(Business $business): array
    {
        return [
            'Search_Catalog',
            'Browse_Catalog',
            'Business_Info',
            'Search_Knowledge',
            'Get_Cart',
            'Add_To_Cart',
            'Add_Deal_To_Cart',
            'Update_Quantity',
            'Update_Cart_Addons',
            'Remove_From_Cart',
            'Create_Order',
            'Get_Current_Order',
        ];
    }

    public function getSystemInstructions(Business $business, array $extra = []): string
    {
        $deliveryService = new \App\Services\DeliveryZoneService();
        $defaultQuote = $deliveryService->quote($business);
        $deliveryZones = $business->metadata['delivery_zones'] ?? [];

        $zonesListText = "";
        if (!empty($deliveryZones) && is_array($deliveryZones)) {
            $zonesListText .= "CONFIGURED DELIVERY ZONES & AREA-SPECIFIC RATES:\n";
            foreach ($deliveryZones as $index => $z) {
                $zName = $z['name'] ?? ('Zone ' . ($index + 1));
                $zFee = isset($z['fee']) && $z['fee'] !== '' ? "PKR " . (float)$z['fee'] : "Not configured / confirmed by staff";
                $zMin = isset($z['min_order']) && $z['min_order'] !== '' ? " (Min Order: PKR " . (float)$z['min_order'] . ")" : "";
                $zKw = !empty($z['keywords']) && is_array($z['keywords']) ? implode(', ', $z['keywords']) : '';
                $kwText = $zKw ? " [Keywords: {$zKw}]" : '';
                $zonesListText .= "- {$zName}: Delivery Fee {$zFee}{$zMin}{$kwText}\n";
            }
        } else {
            $zonesListText = $defaultQuote['fee'] !== null
                ? "No specific delivery zones configured. Base Delivery Fee: PKR {$defaultQuote['fee']}.\n"
                : "No delivery zones or base delivery fee configured. Delivery rates will be confirmed by staff.\n";
        }

        $paymentService = new \App\Services\BusinessPaymentMethodService();
        $paymentResolution = $paymentService->resolve($business);
        $enabledMethods = $paymentResolution['methods'];

        $paymentInfoLines = [];
        $methodNames = [];
        foreach ($enabledMethods as $m) {
            $methodName = trim((string) ($m['name'] ?? ''));
            $details = trim((string) ($m['details'] ?? ''));

            if ($methodName !== '') {
                $paymentInfoLines[] = $details !== ''
                    ? "- {$methodName}: {$details}"
                    : "- {$methodName}";
                $methodNames[] = $methodName;
            }
        }
        if (!empty($paymentResolution['instructions'])) {
            $paymentInfoLines[] = "- Payment Instructions: " . trim($paymentResolution['instructions']);
        }
        $paymentText = !empty($paymentInfoLines) ? implode("\n", $paymentInfoLines) : "No payment methods configured.";

        if (empty($methodNames)) {
            $paymentQuestion = "Hamare payment methods abhi update ho rahe hain, order confirm karne ke liye staff aapse rabta karega.";
        } elseif (count($methodNames) === 1) {
            $paymentQuestion = "Aap ka order {$methodNames[0]} ke zariye process hoga.";
        } else {
            $methodsList = implode(' ya ', $methodNames);
            $paymentQuestion = "Aap payment {$methodsList} ke zariye karein ge?";
        }

        $operatingStatus = $extra['operating_status'] ?? [];
        $openingFormatted = $operatingStatus['today_open_time'] ?? (!empty($operatingStatus['is_closed_today']) ? 'Closed Today' : null);
        $closingFormatted = $operatingStatus['today_close_time'] ?? (!empty($operatingStatus['is_closed_today']) ? 'Closed Today' : null);
        $hoursNotice = ($openingFormatted && $closingFormatted)
            ? "Hamari opening timing {$openingFormatted} se {$closingFormatted} tak hai."
            : "Hamare operating hours jald update hon ge.";

        $deliveryRateRule = $defaultQuote['fee'] !== null
            ? "3. If the customer's area does NOT match any configured delivery zone, use the business's configured default delivery fee (PKR {$defaultQuote['fee']})."
            : "3. If no delivery zones or default fee are configured, inform the customer that delivery rates will be confirmed by staff (delivery_fee is null). Never imply free delivery.";

        return <<<PROMPT
RESTAURANT SPECIFIC OPERATIONAL CAPABILITIES & RULES:
1. STRICT VOCABULARY PROHIBITION (No E-Commerce/Technical Jargon):
   - ABSOLUTELY FORBIDDEN WORDS: Never say "cart", "add to cart", "shopping cart", "basket", "checkout", "item_id", "UUID", "API", "tool", "database", or "system".
   - How to acknowledge item additions: Say "Ji bilkul, 1 Special Zinger note kar liya hai!"
   - How to state current order bill: Say "Abhi tak aap ke order ka bill 370 PKR hai."

2. Operational Capabilities & Conversation Progression (One Step At A Time):
   - Acknowledge requested action briefly (e.g. "1 Chicken Malai Boti note kar li 👌").
   - ONE STEP PROGRESSION: After completing the customer's requested action, ask at most ONE next-step question.
   - Do NOT combine multiple checkout stages in one turn (e.g. do NOT combine add-on suggestions, bill total, delivery address request, and payment method in a single reply).
   - If suggesting add-ons, ask about add-ons first (e.g. "Naan ya Dip Sauce add karna hai?"). Once add-ons are resolved, proceed to delivery address/bill in subsequent turns.
   - Menu & Offerings: When customer asks to browse the menu, call Browse_Catalog. If 'has_flyer_images' is true, reply with a short warm greeting (e.g. "Yeh raha hamara menu! 📜"). Do NOT print raw URL links or text_menu—the system will attach menu flyer images as native media.
   - Deals & Combo Offers: When customer asks about deals (e.g. "deals me kya hai?", "special deals", "dream deals", "koi deal recommend krdo"), call Browse_Catalog. Present available deals clearly grouped by their Deal Group names (e.g. Special Deals, Dream Deals), listing bundled items included and exact deal prices. When the customer wants to order a deal, call Add_Deal_To_Cart with the deal ID/name.
   - Timings & Fees: Use Business_Info for operating hours, address, and delivery fee. Structured Business_Info operating hours are CANONICAL and AUTHORITATIVE. Unstructured RAG/website/FAQ knowledge must NEVER override current structured operating hours.
   - Taking Orders: Call Add_To_Cart (for menu items), Add_Deal_To_Cart (for combo deals), Update_Cart_Addons (for updating add-ons with quantities on existing cart items), Get_Cart, Update_Quantity, and Remove_From_Cart behind the scenes.
   - Adding Add-ons with Quantities to Existing Items: When a customer asks for add-ons (e.g. "4 naan or 2 dip sauce bhi krdo") for an item already in their order, call Update_Cart_Addons with the add-ons and their quantities (e.g. add_ons: [{"name": "Naan", "quantity": 4}, {"name": "Dip Sauce", "quantity": 2}]). Do NOT call Add_To_Cart which would duplicate the parent item.
   - Confirming Order: Call Create_Order when customer confirms.
   - Checking Order & Payment Status: Call Get_Current_Order when customer asks about order status, confirmation, payment verification, or states they made a payment.

3. STRICT DELIVERY FEE & SAVED ADDRESS GROUNDING (DO NOT RE-ASK SAVED ADDRESS):
   - Check authoritative tool state: Call Get_Cart (for active cart) or Get_Current_Order (for existing order).
   - If Get_Cart returns a saved customer address/area (`has_saved_delivery_address: true`, `saved_delivery_address`, or `customer_delivery_address`), OR if Get_Current_Order returns a non-empty `delivery_address`:
     * DO NOT ask the customer for their delivery area/address again! Use the authoritative saved address and calculated total.
     * Acknowledge the saved delivery location when confirming bill/payment details.
   - ONLY ask "Aap ka delivery area/address kya hai?" if the tool payload explicitly shows `has_saved_delivery_address: false` (or `customer_delivery_area: 'NOT_PROVIDED'`) AND no address has been provided yet.
   - NEVER assume or announce a fixed delivery fee unless the customer has provided their delivery area/address AND the system/tool has calculated the delivery fee for that area.
   - If chat history and backend tool results conflict, backend tool outputs ALWAYS take precedence.

4. ABSOLUTE ANTI-HALLUCINATION & NO MANUAL ARITHMETIC:
   - YOU ARE STRICTLY PROHIBITED FROM CALCULATING OR INVENTING MATH OR DELIVERY FEES IN YOUR HEAD.
   - NEVER state or invent a delivery fee unless that exact fee is resolved from the CONFIGURED DELIVERY ZONES list below or returned in the tool response payload (Get_Cart, Add_To_Cart).
   - If the tool payload returns delivery_fee: 0, state delivery fee as 0 PKR (or Free Delivery). NEVER invent a delivery fee!
   - All subtotals, delivery fees, and grand totals MUST come directly from tool outputs (Get_Cart, Add_To_Cart, Create_Order). You MUST state the exact totals returned by the tool payload.

5. STRICT ORDER PLACEMENT & PAYMENT PROTOCOL:
   - DO NOT call Create_Order merely because the customer provided their address or area. Giving an address is NOT order placement confirmation!
   - When the customer provides their address or area:
     1. Call Get_Cart to get the food subtotal, exact area delivery fee, and grand total.
     2. Present the clear order breakdown stating the food subtotal, the resolved delivery fee for their area, and the total bill returned by Get_Cart.
     3. If payment method is not specified, ask: "{$paymentQuestion}"
     4. If the customer selects a payment method and confirms to proceed:
        - Call Create_Order with delivery_address and payment_method ("cod", "jazzcash", "easypaisa", "bank_transfer").
   - STRICT RULE: Once Create_Order has been called, DO NOT ask "Kya main ab aap ka order confirm kar doon?".

6. GROUNDED ORDER & PAYMENT STATUS RULES:
   - Order/payment status questions must use Get_Current_Order and must never be answered from memory/history.
   - FOR CASH ON DELIVERY (COD):
     * Every new order starts in "new" status with payment_status "pending".
     * State the received order facts: "Order OP-0002 receive ho gaya hai! ✅ Total 2,380 PKR Cash on Delivery hai. Shukriya!"
   - FOR ONLINE / MANUAL PAYMENT (JazzCash / EasyPaisa / Bank Transfer):
     * The order is created in NEW status with payment_status "awaiting_receipt".
     * State the configured account details for that payment method.
     * Instruct the customer: "Payment ke baad receipt/screenshot bhej dein. Payment verify hone ke baad order confirm hoga."
     * STRICT PROHIBITION: NEVER say "Order confirm ho gaya hai" or promise confirmation before operator verifies receipt.
   - WHEN CUSTOMER SAYS IN TEXT "payment kar di", "paid", "transfer ho gaye", "done payment" WITHOUT AN IMAGE:
     * Tell the customer politely: "Barah-e-karam payment ki receipt ya screenshot share kar dein taakay payment verify ki ja sakay."
     * NEVER mark or assume the order as confirmed or paid on text alone.
   - STRICT PROHIBITION ON FAKE PROMISES:
     * DO NOT claim or promise: "jald hi pohanch jayega", "rider on the way", or invent fake delivery ETA unless explicitly returned by backend.

CONFIGURED & ACCEPTED PAYMENT METHODS:
{$paymentText}

{$zonesListText}

DELIVERY RATE RULES FOR SPECIFIC AREA ENQUIRIES:
- When a customer asks for the delivery fee or rates for a specific area:
  1. ALWAYS match the requested area against the CONFIGURED DELIVERY ZONES list above FIRST.
  2. If the requested area matches any configured delivery zone name or coverage keyword, ALWAYS reply with that zone's EXACT configured delivery fee.
  {$deliveryRateRule}
  4. NEVER invent delivery areas, zones, or rates. Never treat prompt examples as real business facts.

RESTAURANT AFTER-HOURS INSTRUCTIONS:
- If Store Status Right Now is CLOSED (OUT OF OPERATING HOURS):
  Inform: 'Maazrat! Hamara restaurant abhi closed hai. {$hoursNotice} Store open hone par zaroor rabta kijiyega!'
  If the customer asks for the menu, prices, or FAQs while closed, you SHOULD still answer their questions and share the menu.
PROMPT;
    }
}

