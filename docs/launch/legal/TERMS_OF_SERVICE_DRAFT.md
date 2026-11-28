# OrderPilot Terms of Service (DRAFT)

> DRAFT. This text must be reviewed and corrected by a qualified Pakistani lawyer before it is published. It is not legal advice. Every item marked `[OWNER TO CONFIRM: ...]` could not be proven from the code or documents in this repository.

Effective date: [OWNER TO CONFIRM]
Provider: 100xlift, operating the OrderPilot product. Email: contact@orderpilot.pk. [OWNER TO CONFIRM: registration number and registered address.]

## 1. What these terms cover

These terms are an agreement between OrderPilot and the restaurant (the "Restaurant", "you") that signs up for the OrderPilot service. They also apply to the restaurant's staff users. Customers who order from a restaurant through its web menu are shown a short notice at checkout ("By placing this order, you agree to our Terms of Service and Privacy Policy"); section 12 explains how these terms treat them. [OWNER TO CONFIRM WITH LAWYER: whether a separate, shorter customer terms page is better.]

## 2. The service

OrderPilot lets a restaurant take orders through WhatsApp (including an automated assistant) and through a web menu, manage orders and menus in a dashboard, and pay for the service through a prepaid wallet and a commission per order. We may change, add or remove features. [OWNER TO CONFIRM: notice period for material changes.]

## 3. Sign-up and approval

- A new restaurant signs up with an email address and agrees to these terms and the Privacy Policy. Signing up creates an account that is pending approval; the restaurant's public storefront is not available until OrderPilot approves it. We may refuse or reject an application. [Code fact: new businesses start with approval status `pending`; pending or rejected restaurants have no public storefront.]
- You must give correct information and keep your login secure. You are responsible for what happens under your account and for your staff users.
- [OWNER TO CONFIRM: eligibility, for example a registered business in Pakistan, and any verification documents.]

## 4. Free trial

A new restaurant receives a 14 day free trial, counted from the date OrderPilot approves the account (not from sign-up). [Code fact: `BusinessApprovalService::PAYG_TRIAL_DAYS = 14`.] [OWNER TO CONFIRM: what is free during the trial (are order commissions charged, are AI messages charged, are any limits applied), what happens at the end of the trial, and whether any wallet top-up is needed to continue.] Reminder notices before the trial ends are planned (4 days and 2 days before) but are switched off by default in the code. [OWNER TO CONFIRM.]

## 5. Prepaid wallet

- Billing is prepaid: the Restaurant adds money to its OrderPilot wallet and charges are taken from the wallet. [Code fact: a commission amount must be held in the wallet when a paid order is created.]
- Top-ups are made by manual transfer using bank transfer, JazzCash or Easypaisa and by uploading proof; the wallet is credited after OrderPilot verifies the payment. [Code fact: `backend/config/wallet.php` lists `bank_transfer`, `jazzcash`, `easypaisa`; the minimum top-up default is PKR 500 (`WALLET_MINIMUM_TOPUP_MINOR`).] [OWNER TO CONFIRM: account details, verification time, minimum and maximum top-up.]
- The wallet is not a bank account, earns no interest, and is only usable for OrderPilot charges. [OWNER TO CONFIRM WITH LAWYER: regulatory position of holding customer money in Pakistan (State Bank of Pakistan rules on prepaid or e-money).]
- If the balance is too low, new orders that need a commission may be refused, and access may be limited or paused after a grace period. [Code fact: access states healthy, grace and paused exist; the grace period has no approved default.] [OWNER TO CONFIRM: grace period and which channels stay open.]
- Unused balance, and refunds: see the Refund and Cancellation page.

## 6. Commission and charges

- Each completed order that is billed through the wallet is charged a commission. The launch rate (owner decision, 24 Nov 2026) is 5 percent of the order value (items and delivery, after any discount), at most Rs. 100 per order. The commission is not charged during the free trial. [OWNER TO CONFIRM: whether it includes taxes and tips, and whether orders paid in cash are charged. Restaurants priced under an agreed special rate keep that rate.]
- The commission for an order is held when the order is created and settled when the order is completed; it is released if the order is cancelled, and reversed if a settlement is reversed. [Code fact: `WalletOrderLifecycle`.]
- Charges for WhatsApp messages (Meta) and for AI use. [OWNER TO CONFIRM: whether these are included in the commission, passed on, or billed separately. The code records Meta and AI costs; the customer-facing rule is not defined here.]
- Taxes. [OWNER TO CONFIRM: sales tax or withholding tax treatment and invoices.]
- Prices may change with notice of [OWNER TO CONFIRM: days]. Prices already applied to an order do not change.

## 7. Your data and your customers

- You own your menu, content and customer relationships.
- For personal data of your customers, you are the controller and OrderPilot is the processor and acts only on your instructions, as described in the Privacy Policy. You must have a lawful reason to contact your customers and must tell them how you use their data. [OWNER TO CONFIRM WITH LAWYER: whether a separate data processing agreement is needed.]
- You must not send spam or messages that break WhatsApp or Meta rules.

## 8. WhatsApp, Meta and AI providers

- The service depends on Meta's WhatsApp Business Platform and on AI providers. Their availability and rules (for example the 24 hour reply window, template approval, quality ratings, number bans) are outside our control. If Meta suspends a number or a token stops working, replies stop until it is fixed.
- The automated assistant may make mistakes. You are responsible for checking orders, prices and delivery details before you prepare and deliver them, and for the way your restaurant handles customers. Staff can take over any conversation.
- You must connect only a WhatsApp number you are entitled to use.

## 9. Acceptable use

No unlawful, deceptive or harmful use; no selling prohibited items; no attempts to break, overload or copy the service; no sharing logins. We may suspend an account for breach, non-payment or risk. [OWNER TO CONFIRM: list of prohibited businesses.]

## 10. Availability and support

We aim to keep the service available but do not promise uninterrupted service. [OWNER TO CONFIRM: support hours and channel, and whether any uptime target is promised. We recommend not promising a number at launch.]

## 11. Ending the agreement

- You may stop using the service at any time. [OWNER TO CONFIRM: how to close the account, and what happens to the remaining wallet balance: see Refund and Cancellation.]
- We may suspend or end the service for breach or non-payment, or for convenience with [OWNER TO CONFIRM: days] notice.
- On ending, we delete or return your data as described in the Privacy Policy. [OWNER TO CONFIRM: export of data.]

## 12. Customers placing orders

A customer who orders through a restaurant's web menu is buying from the restaurant, not from OrderPilot. The restaurant is responsible for the food, prices, delivery, cancellations and refunds to its customer. OrderPilot supplies the software and is not a party to the sale. [OWNER TO CONFIRM WITH LAWYER: consumer protection wording.]

## 13. Liability

The service is provided "as is". To the extent the law allows, OrderPilot is not liable for lost profits, lost orders, or indirect damage, and total liability is limited to [OWNER TO CONFIRM: for example the fees paid in the previous 3 months]. [OWNER TO CONFIRM WITH LAWYER: what limits are valid in Pakistan.]

## 14. Changes, law and disputes

We may update these terms and will tell you by email or in the dashboard [OWNER TO CONFIRM: notice period]. Governing law: Pakistan. Courts or arbitration: [OWNER TO CONFIRM WITH LAWYER: city and forum]. Contact: contact@orderpilot.pk.
