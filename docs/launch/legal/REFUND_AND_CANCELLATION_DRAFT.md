# OrderPilot Refund and Cancellation Policy (DRAFT)

> DRAFT. This text must be reviewed and corrected by a qualified Pakistani lawyer before it is published. It is not legal advice. Every item marked `[OWNER TO CONFIRM: ...]` could not be proven from the code or documents in this repository. No refund rule has been decided in the repository; every refund statement below is a proposal for the owner to accept or change.

Effective date: [OWNER TO CONFIRM]

## 1. Two different relationships

- Between OrderPilot and a restaurant: wallet top-ups, commission, trial, closing the account (sections 2 to 6).
- Between a restaurant and its own customer: food orders, cancellations and refunds. These are decided by the restaurant, not by OrderPilot (section 7).

## 2. Free trial

The free trial lasts 14 days from the approval of the restaurant account. There is nothing to refund during the trial. [OWNER TO CONFIRM: whether any charges (commission, AI, WhatsApp) apply during the trial.]

## 3. Wallet top-ups

- A top-up is credited after OrderPilot has checked the proof of payment. A top-up that cannot be verified is rejected and nothing is credited. [Code fact: payments have a proof record and a verification step.]
- [OWNER TO CONFIRM: Is a wallet balance refundable? Proposal: unused balance can be refunded to the same bank or wallet account it came from, on request from the account owner, after the last order is settled, minus bank fees, within [OWNER TO CONFIRM: number] working days. Alternative: top-ups are non-refundable except for errors. The owner must choose and a lawyer must check this against consumer and financial rules.]
- A top-up credited by mistake, or a duplicate transfer, will be corrected or refunded. [OWNER TO CONFIRM.]
- Wallet balance does not expire. [OWNER TO CONFIRM: no expiry rule was found in the code.]

## 4. Commission charges

- A commission is held from the wallet when a paid order is created and charged when the order is completed.
- If an order is cancelled before completion, the held amount is released back to the available balance. If a completed order is later reversed, OrderPilot can reverse the commission. [Code fact: the wallet lifecycle has release and reverse-settlement operations.] [OWNER TO CONFIRM: who may request a reversal, the time limit, and how a restaurant asks for it, for example through support within [OWNER TO CONFIRM: days].]
- Disputes about a charge: the restaurant contacts contact@orderpilot.pk; we reply within [OWNER TO CONFIRM: days].

## 5. Cancelling the service

- A restaurant can stop using OrderPilot at any time. There is no cancellation fee. [OWNER TO CONFIRM.]
- Any remaining balance is handled as in section 3.
- We may suspend an account that is paused for low balance, or that breaks the Terms. Orders already accepted are the restaurant's responsibility.
- [OWNER TO CONFIRM: how an account is closed (self service or through support), and the date data is deleted.]

## 6. Service problems

If the service was down or wrong because of OrderPilot, the restaurant may ask for a correction of charges made during that time. [OWNER TO CONFIRM: whether any credit or compensation is offered. We recommend not promising service credits at launch.]

## 7. Customer orders (restaurant policy)

- A customer buys from the restaurant. The restaurant decides whether an order can be cancelled or refunded.
- What the software supports today: a customer using the table QR menu can ask to cancel or change an order by giving a reason (ordered by mistake, no longer needed, duplicate order, other); the restaurant accepts or rejects. Orders have statuses including cancelled, and payment statuses including refunded. [Code fact: `StorefrontController` table order change and cancel request; `restaurant_orders.status` and `payment_status`.]
- Customers pay the restaurant directly (cash on delivery or transfer). OrderPilot does not collect or refund customer food payments. [OWNER TO CONFIRM: no online payment for customers exists at launch; the code reviewed has no payment gateway for customers.]
- Restaurants should publish their own cancellation window and refund rules. [OWNER TO CONFIRM: whether OrderPilot adds a field in the restaurant settings for this, and whether the checkout page should show it. Not found in the code.]

## 8. Contact

Support email: contact@orderpilot.pk. Company: 100xlift. [OWNER TO CONFIRM: support WhatsApp number, hours.]
