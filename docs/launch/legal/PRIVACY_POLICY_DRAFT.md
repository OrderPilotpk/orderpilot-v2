# OrderPilot Privacy Policy (DRAFT)

> DRAFT. This text must be reviewed and corrected by a qualified Pakistani lawyer before it is published. It is not legal advice. Every item marked `[OWNER TO CONFIRM: ...]` is something the code or documents in this repository could not prove. Facts below come from the code (file paths in the notes at the end); anything else is a placeholder.

Effective date: [OWNER TO CONFIRM: date, planned launch 28 November 2026]
Last updated: [OWNER TO CONFIRM]

## 1. Who we are and who is responsible for what

OrderPilot ("OrderPilot", "we", "us") provides software that lets restaurants take orders from their customers through WhatsApp and through a web menu (a storefront page), and manage those orders in a dashboard.

Legal entity: [OWNER TO CONFIRM: registered company name, registration number, registered address, contact email, contact phone]. Privacy contact: [OWNER TO CONFIRM: email address, for example privacy@orderpilot.pk].

There are two roles:

- Restaurants are the controllers of the data about their own customers (the people who message or order from them). The restaurant decides why and how that data is used.
- OrderPilot is the processor for that customer data: we process it only to provide the service to the restaurant and on the restaurant's instructions.
- OrderPilot is the controller of the data about the restaurant's own staff and account (sign-up, login, billing, wallet, support).

If you are a customer of a restaurant and want to see, correct or delete your data, please contact the restaurant first. We will help the restaurant answer you. [OWNER TO CONFIRM: whether OrderPilot will also accept requests directly from restaurant customers and forward them.]

## 2. What data we handle

For restaurant customers (processed for the restaurant):

- Name, WhatsApp phone number, and optionally email, as given in WhatsApp or at checkout.
- Delivery address and area, order notes, special instructions.
- Order history: items, quantities, prices, totals, order status, payment method, payment status, times.
- Messages exchanged with the restaurant's WhatsApp number: text, voice notes, images and documents (for example a payment receipt screenshot). Voice notes may be transcribed.
- Payment receipt images or reference numbers a customer sends to prove a bank or mobile-wallet transfer to the restaurant.
- On the web menu: a cart, last order and order tracking information are kept in the customer's own browser storage so the page can continue where they left off. [OWNER TO CONFIRM: whether any analytics or advertising cookies or scripts are used on the storefront; none were found in the code reviewed.]

For restaurants and their staff (OrderPilot is the controller):

- Account name, email address, password (stored hashed), restaurant name, business phone, address and settings, staff roles, login security data such as two-factor details for administrators.
- Wallet and billing records: top-up requests and proof of transfer (receipt image, reference), wallet balance and ledger, per-order commission charges, statements, notifications we sent.
- The restaurant's menu, prices, knowledge base content, uploaded pictures and logos.
- Technical data: server logs and error logs (see section 7).

We do not intend to collect payment card numbers. [OWNER TO CONFIRM: no card payments are processed by OrderPilot. The code reviewed contains no online payment gateway for customers; customers pay the restaurant (cash on delivery or transfer) and the restaurant tops up its OrderPilot wallet by bank transfer, JazzCash or Easypaisa and uploads proof.]

## 3. Why we use the data

- To receive and show orders, send order updates and answer customer messages for the restaurant.
- To operate the automated assistant (see section 5).
- To bill restaurants: the wallet, the per-order commission and statements.
- To keep the service secure, prevent abuse, fix problems and send service alerts.
- To meet legal obligations. [OWNER TO CONFIRM: tax and record-keeping duties.]

Legal basis wording depends on the applicable law. [OWNER TO CONFIRM WITH LAWYER: Pakistan's data protection law status at publication (the Personal Data Protection Bill), and any consent wording needed.]

## 4. Who we share data with

We use these providers to run the service. We do not sell personal data.

- Meta Platforms (WhatsApp Business Platform / Cloud API): to send and receive WhatsApp messages and media for the restaurant. The code also supports a second, non-Meta WhatsApp connection method (a "Baileys" gateway). [OWNER TO CONFIRM: whether this second method is used for any restaurant in production, because it affects what must be said here.]
- Amazon Web Services: hosting (servers, database, file storage, email-related and logging services), and Amazon Bedrock for AI models. Our configuration defaults to the AWS region `ap-south-1` (Mumbai). [OWNER TO CONFIRM: the real production region and that data is stored there.]
- AI model providers: Amazon Bedrock (Anthropic Claude models and Amazon Titan text embeddings) is configured for the assistant. The code also contains a Google Gemini integration and its configuration (`GEMINI_API_KEY`). [OWNER TO CONFIRM: which AI providers are actually switched on in production; remove the ones not used.]
- Email delivery provider for sign-up, password reset and billing notices. [OWNER TO CONFIRM: provider name.]
- Google Maps. The storefront code has an optional Google Maps key setting. [OWNER TO CONFIRM: whether it is used in production; if yes, say that address search is sent to Google.]
- The restaurant itself, and its staff users, see its customers' data.
- Authorities where the law requires. [OWNER TO CONFIRM WITH LAWYER.]

## 5. Automated assistant and AI

Messages that a customer sends to a restaurant on WhatsApp may be read by an AI assistant that answers questions about the menu and helps build an order. To do this, message text, menu content, the restaurant's knowledge base and parts of the order draft are sent to the AI provider. Voice notes may be converted to text. The assistant works for the restaurant, and restaurant staff can take over a conversation. Orders created through the assistant are confirmed with the customer before they are placed.

We do not use customer messages to train our own models. [OWNER TO CONFIRM: and confirm that the AI provider's terms for the configured account do not allow training on the data; check Amazon Bedrock and, if used, Google terms.]

## 6. How long we keep data

Facts from the code defaults (the production settings may differ):

- WhatsApp message text and stored voice data are replaced with a placeholder after 90 days (setting `MESSAGE_RETENTION_DAYS`, daily job at 03:00). The conversation, the order and counts remain. Images and documents are kept, because they may be a payment receipt an order refers to. [OWNER TO CONFIRM: that production uses 90 days.]
- Raw WhatsApp gateway events are deleted after 14 days (failed ones after 90 days).
- Captured WhatsApp billing facts from Meta are deleted after 400 days.
- Billing notification records: 400 days is the approved period, but the code only reports it and does not delete anything yet. [OWNER TO CONFIRM.]
- Orders, customers, wallet ledger and statements: no automatic deletion was found. [OWNER TO CONFIRM: retention period for orders and customer records, and for financial records (tax law often requires several years).]
- When a restaurant account is permanently deleted by OrderPilot staff, the business, its user accounts, voice notes and media files are removed. [OWNER TO CONFIRM: the procedure, how long backups keep the data, and whether restaurants can request deletion themselves.]

## 7. Security

- Access to the dashboard needs a login; administrator accounts support two-factor authentication.
- WhatsApp access tokens stored for a restaurant are encrypted in the database.
- Traffic uses HTTPS. [OWNER TO CONFIRM.]
- We try to keep secrets, full phone numbers and payment details out of logs; some log lines may still contain personal data for a limited time. [Internal note: see `docs/launch/MONITORING_AND_ALERTS.md` section 5 and fix the findings before publishing this sentence.]
- No system is perfectly secure. [OWNER TO CONFIRM WITH LAWYER: breach notification promise and timeline.]

## 8. Your rights

Depending on the law that applies, people may have the right to ask what data is held about them, to correct it, to delete it, and to object. Customers should contact the restaurant. Restaurants and staff can contact us at [OWNER TO CONFIRM: privacy email]. We will answer within [OWNER TO CONFIRM: days].

## 9. Children

The service is for businesses. It is not directed at children. [OWNER TO CONFIRM.]

## 10. International transfers

Data may be processed outside Pakistan by the providers in section 4. [OWNER TO CONFIRM WITH LAWYER: what Pakistani law requires for this.]

## 11. Changes and contact

We will post changes on this page and update the date. Contact: [OWNER TO CONFIRM: company name, address, email, phone].

---

Notes for the owner (delete before publishing): where each fact comes from.
- Customer fields (name, phone, email, notes, address, area): `backend/database/migrations/2026_09_10_181000_create_orderpilot_core_tables.php`, `2026_09_11_020000_create_phase4_carts_and_orders_tables.php`, `2026_09_18_210000_add_address_columns_to_customers_table.php`.
- Receipts and payment proofs: `2026_09_15_020000_add_manual_payment_fields_to_restaurant_orders_table.php`, `2026_10_02_000013_create_commercial_payment_proofs_table.php`.
- Retention: `backend/config/services.php` (lines for `message_retention_days`, `event_retention_days`, `billing_capture_retention_days`), `backend/app/Console/Commands/ScrubOldMessagesCommand.php`, `backend/routes/console.php`, `backend/config/commercial_notifications.php`.
- Business deletion: `backend/app/Http/Controllers/Api/V1/SuperAdminController.php` (purge business, near line 1000).
- AI providers: `backend/config/ai.php`, `.github/workflows/deploy-backend-aws.yml` (Bedrock settings), `backend/app/Domain/AI/Clients/`.
- WhatsApp: `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php`, `BaileysWhatsAppGateway.php`.
- Wallet top-up methods: `backend/config/wallet.php`.
- Encrypted tokens: `backend/app/Models/WhatsAppConnection.php` (`meta_access_token` is cast `encrypted`).
- Browser storage on the storefront: `webui/src` (keys beginning `orderpilot:cart`, `orderpilot:last-order`, `orderpilot:tracking`).
