# OrderPilot Frontend Product & Implementation Specification
## Vibe-Coding Build Document
**Version:** Frontend MVP v1  
**Target launch market:** Hyderabad, Sindh, Pakistan  
**Frontend stack:** React + TypeScript + shadcn/ui + Tailwind CSS  
**Backend status:** Implement later / integrate incrementally with existing AI backend work  
**Primary goal:** Build a simple multipurpose WhatsApp AI business platform that adapts to the type of business without becoming a large CRM or workflow system.

---

# 1. Product Vision

OrderPilot is not a restaurant-only product.

OrderPilot is a **multipurpose WhatsApp AI business assistant and lightweight operating dashboard** for small and medium businesses.

The platform solves a basic communication gap:

- Customers message businesses on WhatsApp.
- Businesses reply late or miss the message.
- Customers leave and order/book elsewhere.
- WhatsApp customer interactions are not automatically converted into useful records.
- Business owners cannot easily reuse customer data for future broadcasts.
- Staff waste time answering repeated questions.
- Orders, bookings, inquiries, and product questions are scattered inside chat.

OrderPilot should turn WhatsApp conversations into structured business activity.

Examples:

```text
Restaurant
Customer message
→ AI replies
→ AI answers menu questions
→ AI takes order
→ order appears in Kanban
→ customer saved
→ customer available for future broadcast
```

```text
Barber / Salon
Customer message
→ AI answers services/prices
→ AI checks basic availability
→ AI creates booking
→ booking appears in dashboard
→ customer saved
→ customer available for future broadcast
```

```text
Ecommerce
Customer message
→ AI answers product questions
→ AI helps customer choose product
→ AI creates order/inquiry
→ order appears in dashboard
→ customer saved
→ customer available for future broadcast
```

The frontend must be **multipurpose in architecture**, but **small in features**.

Do not build a HighLevel-style CRM.
Do not build advanced automations.
Do not build deep analytics.
Do not build unnecessary enterprise features.

---

# 2. MVP Product Strategy

## 2.1 Fully designed verticals

The first frontend should fully support:

1. Restaurant
2. Barber / Salon
3. Ecommerce

These three should feel complete enough to demo and later connect to backend APIs.

## 2.2 Lightweight verticals

Also show these options during onboarding:

4. Clinic
5. Agency / Professional Services
6. Other

These do not need deep category-specific systems in v1.

They should use a lightweight generic service-business workspace.

---

# 3. Core Product Principle

The application has two layers.

```text
ORDERPILOT
│
├── Universal Platform
│   ├── Authentication
│   ├── Dashboard Shell
│   ├── WhatsApp Inbox
│   ├── Customers
│   ├── Knowledge
│   ├── Broadcast
│   ├── Basic Analytics
│   └── Settings
│
└── Vertical Modules
    ├── Restaurant
    │   ├── Orders
    │   └── Menu
    │
    ├── Barber / Salon
    │   ├── Bookings
    │   └── Services
    │
    ├── Ecommerce
    │   ├── Orders
    │   └── Products
    │
    ├── Clinic
    │   ├── Appointments
    │   └── Services
    │
    ├── Agency
    │   ├── Inquiries
    │   └── Services
    │
    └── Other
        ├── Inquiries
        └── Services
```

The universal shell must remain visually consistent across all categories.

Only relevant navigation labels, dashboard widgets, operational screens, and terminology change.

---

# 4. Frontend Technology Stack

Use:

- React
- TypeScript
- Vite
- Tailwind CSS
- shadcn/ui
- React Router
- TanStack Query
- Zustand
- React Hook Form
- Zod
- Recharts
- dnd-kit
- Lucide React icons
- date-fns

Optional later:

- TanStack Table for advanced tables
- Sonner for toasts
- Command palette
- Framer Motion only for very subtle UI transitions

Do not over-animate.

---

# 5. Design Philosophy

The UI is for small business owners, not technical operators.

The product must feel:

- modern
- calm
- trustworthy
- fast
- easy to understand
- clean SaaS
- operational, not corporate
- minimal but not empty
- polished enough for investor demos
- simple enough for Hyderabad business owners

Avoid:

- developer terminology
- giant dashboards
- excessive charts
- complex workflow builders
- heavy gradients
- overly colorful vertical-specific themes
- technical AI language
- huge system prompts
- overly dense admin tables
- too many sidebar sections

Use the existing OrderPilot brand identity if assets are available.

If brand colors are not available:
- use a neutral light SaaS system
- keep the accent configurable using CSS variables
- do not hard-code different colors per business type

All verticals must look like the same OrderPilot product.

---

# 6. Global Layout

Desktop layout:

```text
┌───────────────┬─────────────────────────────────────────────┐
│               │ Top Bar                                     │
│ Sidebar       ├─────────────────────────────────────────────┤
│               │                                             │
│               │ Main Page Content                           │
│               │                                             │
│               │                                             │
└───────────────┴─────────────────────────────────────────────┘
```

## Sidebar

Desktop:
- fixed left sidebar
- approximately 240–260px wide
- collapsible if useful
- logo at top
- workspace/business name
- grouped navigation
- settings and profile near bottom

Mobile:
- bottom nav for 4–5 most important screens OR drawer-based navigation
- use Sheet component from shadcn/ui
- keep operational pages accessible without horizontal overflow

## Top Bar

Contains:
- page title
- optional breadcrumb only on detail screens
- global search later, not required in first build
- notifications icon optional
- business switcher optional later
- user avatar dropdown

Do not build multi-business switching in v1 unless required for demo.

---

# 7. Business Type Configuration Architecture

Do not scatter conditions such as:

```ts
if (businessType === "restaurant") { ... }
```

throughout the codebase.

Use centralized vertical configuration.

```ts
export type BusinessType =
  | "restaurant"
  | "salon"
  | "ecommerce"
  | "clinic"
  | "agency"
  | "other";
```

Create:

```ts
export interface VerticalConfig {
  type: BusinessType;
  label: string;
  shortDescription: string;
  navigation: NavigationItem[];
  capabilities: Capability[];
  terminology: TerminologyConfig;
  dashboardWidgets: DashboardWidgetKey[];
  onboarding: OnboardingFieldConfig[];
}
```

Example:

```ts
export const restaurantConfig: VerticalConfig = {
  type: "restaurant",
  label: "Restaurant",
  shortDescription: "Orders, menu and WhatsApp customers",
  capabilities: [
    "orders",
    "catalog",
    "customers",
    "inbox",
    "broadcast",
    "knowledge",
    "analytics"
  ],
  terminology: {
    transaction: "Order",
    transactionPlural: "Orders",
    catalog: "Menu",
    item: "Menu Item",
    customer: "Customer"
  },
  dashboardWidgets: [
    "ordersToday",
    "revenueToday",
    "customersToday",
    "pendingOrders",
    "recentOrders",
    "aiActivity"
  ]
};
```

Example salon:

```ts
export const salonConfig: VerticalConfig = {
  type: "salon",
  label: "Barber / Salon",
  shortDescription: "Bookings, services and customer communication",
  capabilities: [
    "bookings",
    "services",
    "customers",
    "inbox",
    "broadcast",
    "knowledge",
    "analytics"
  ],
  terminology: {
    transaction: "Booking",
    transactionPlural: "Bookings",
    catalog: "Services",
    item: "Service",
    customer: "Customer"
  },
  dashboardWidgets: [
    "bookingsToday",
    "revenueToday",
    "customersToday",
    "upcomingBookings",
    "nextBooking",
    "aiActivity"
  ]
};
```

Example ecommerce:

```ts
export const ecommerceConfig: VerticalConfig = {
  type: "ecommerce",
  label: "Ecommerce",
  shortDescription: "Products, orders and WhatsApp customers",
  capabilities: [
    "orders",
    "catalog",
    "customers",
    "inbox",
    "broadcast",
    "knowledge",
    "analytics"
  ],
  terminology: {
    transaction: "Order",
    transactionPlural: "Orders",
    catalog: "Products",
    item: "Product",
    customer: "Customer"
  },
  dashboardWidgets: [
    "ordersToday",
    "revenueToday",
    "customersToday",
    "processingOrders",
    "recentOrders",
    "aiActivity"
  ]
};
```

---

# 8. Capabilities

Use capability flags instead of business-type checks wherever possible.

```ts
export type Capability =
  | "orders"
  | "bookings"
  | "appointments"
  | "inquiries"
  | "catalog"
  | "services"
  | "customers"
  | "inbox"
  | "broadcast"
  | "knowledge"
  | "analytics";
```

Examples:

Restaurant:
```text
orders
catalog
customers
inbox
broadcast
knowledge
analytics
```

Salon:
```text
bookings
services
customers
inbox
broadcast
knowledge
analytics
```

Ecommerce:
```text
orders
catalog
customers
inbox
broadcast
knowledge
analytics
```

Clinic:
```text
appointments
services
customers
inbox
broadcast
knowledge
analytics
```

Agency:
```text
inquiries
services
customers
inbox
broadcast
knowledge
analytics
```

---

# 9. Authentication Flow

## 9.1 Login

Route:

```text
/login
```

Fields:
- Email
- Password

Actions:
- Sign In
- Forgot password
- Link to Create Account

UI:
- centered clean auth card or split-screen
- no excessive marketing copy
- OrderPilot logo
- clear trust-focused presentation

Mock behavior:
- login returns a mock token
- app loads mock user
- app loads mock workspace
- app redirects to `/app/dashboard`

Future backend contract:

```http
POST /auth/login
GET /me
GET /workspace
```

---

# 10. Signup Flow

## 10.1 Account Creation

Route:

```text
/signup
```

Fields:
- Full name
- Email
- Phone
- Password
- Confirm password

Action:
- Continue

After successful mock submit:
- store onboarding state
- redirect to `/onboarding/business-type`

---

# 11. Onboarding Flow

Routes:

```text
/onboarding/business-type
/onboarding/business-info
/onboarding/category-setup
/onboarding/catalog
/onboarding/knowledge
/onboarding/complete
```

Do not force every step for every business.
Use dynamic steps based on selected vertical.

---

# 12. Onboarding Step: Business Type

Screen title:

**What kind of business do you run?**

Cards:

### Restaurant
Orders & Menu

### Barber / Salon
Bookings & Services

### Ecommerce
Products & Orders

### Clinic
Appointments & Services

### Agency / Professional Services
Inquiries & Services

### Other
Simple business workspace

Each card:
- icon
- title
- one-line description
- active selected state
- entire card clickable

Bottom:
- Continue button

---

# 13. Onboarding Step: Universal Business Info

Fields:

- Business Name
- Business Phone
- WhatsApp Number
- Address
- City
- Business Description
- Opening Time
- Closing Time
- Business Days

Default city for initial launch may be Hyderabad, but keep field editable.

Do not collect unnecessary fields.

---

# 14. Onboarding: Category-Specific Setup

## Restaurant

Fields:

- Cuisine Type
- Delivery / Pickup / Both
- Delivery Areas
- Approximate Preparation Time
- Accept Reservations? Yes/No
- Minimum Order optional
- Delivery Fee optional

Then move to Menu setup.

## Barber / Salon

Fields:

- Number of Staff / Barbers
- Walk-in / Appointment / Both
- Default Appointment Duration
- Working Hours
- Optional: staff names

Then move to Services setup.

## Ecommerce

Fields:

- What do you sell?
- Physical / Digital / Both
- COD available? Yes/No
- Delivery available? Yes/No
- Product catalog already exists? Yes/No

Then move to Products setup.

## Clinic

Fields:

- Clinic Type
- Number of Doctors / Staff
- Default Appointment Duration
- Services offered
- Working Hours

Keep this lightweight.

## Agency / Professional Services

Fields:

- Services offered
- Typical inquiry type
- Team size
- Quotation required? Yes/No

Keep this lightweight.

## Other

Fields:
- What does your business do?
- What should customers usually contact you for?
- Services/products description

---

# 15. Workspace Generation Screen

Route:

```text
/onboarding/complete
```

Show:

**Your OrderPilot workspace is ready**

Checklist dynamically generated.

Restaurant example:

```text
✓ Restaurant profile
✓ WhatsApp inbox
✓ Order management
✓ Menu
✓ Customer database
✓ AI knowledge
✓ Broadcast
✓ Basic analytics
```

Salon example:

```text
✓ Salon profile
✓ WhatsApp inbox
✓ Booking management
✓ Services
✓ Customer database
✓ AI knowledge
✓ Broadcast
✓ Basic analytics
```

Primary CTA:

**Open Dashboard**

---

# 16. Universal Navigation

Base navigation structure:

```text
Home

OPERATIONS
{dynamic vertical pages}

CUSTOMERS
Customers
WhatsApp

GROWTH
Broadcast
Analytics

AI
Knowledge

Settings
```

Do not create a separate AI Agent Builder in MVP.

AI behavior can live inside Knowledge / Settings later.

---

# 17. Restaurant Navigation

```text
Home

OPERATIONS
Orders
Menu

CUSTOMERS
Customers
WhatsApp

GROWTH
Broadcast
Analytics

AI
Knowledge

Settings
```

---

# 18. Salon / Barber Navigation

```text
Home

OPERATIONS
Bookings
Services

CUSTOMERS
Customers
WhatsApp

GROWTH
Broadcast
Analytics

AI
Knowledge

Settings
```

---

# 19. Ecommerce Navigation

```text
Home

OPERATIONS
Orders
Products

CUSTOMERS
Customers
WhatsApp

GROWTH
Broadcast
Analytics

AI
Knowledge

Settings
```

---

# 20. Clinic Navigation

```text
Home

OPERATIONS
Appointments
Services

CUSTOMERS
Customers
WhatsApp

GROWTH
Broadcast
Analytics

AI
Knowledge

Settings
```

---

# 21. Agency Navigation

```text
Home

OPERATIONS
Inquiries
Services

CUSTOMERS
Customers
WhatsApp

GROWTH
Broadcast
Analytics

AI
Knowledge

Settings
```

---

# 22. Dashboard Architecture

Use reusable dashboard widgets.

Do not create entirely separate dashboard code for each vertical.

Create a registry:

```ts
const widgetRegistry = {
  ordersToday: OrdersTodayCard,
  bookingsToday: BookingsTodayCard,
  revenueToday: RevenueTodayCard,
  customersToday: CustomersTodayCard,
  pendingOrders: PendingOrdersCard,
  processingOrders: ProcessingOrdersCard,
  recentOrders: RecentOrders,
  upcomingBookings: UpcomingBookings,
  nextBooking: NextBookingCard,
  aiActivity: AIActivityCard
};
```

The vertical config controls which widgets render.

---

# 23. Restaurant Dashboard

Page title:
**Dashboard**

Header:
- greeting
- business name
- date
- optional "AI Active" small status badge

Primary KPI cards:

- Orders Today
- Revenue Today
- Customers Today
- Pending Orders

Secondary area:

### Recent Orders
List/table:
- order number
- customer
- total
- status
- time

### AI Activity
Small card:
- conversations handled today
- percentage handled by AI
- human takeovers

Optional:
- top item today

Do not overload dashboard with large charts.

---

# 24. Salon Dashboard

Primary KPI cards:

- Bookings Today
- Revenue Today
- Customers Today
- Upcoming Bookings

Secondary:

### Next Booking
- time
- customer
- service
- staff

### Today's Schedule
small list

### AI Activity
- conversations handled
- AI-managed bookings
- takeovers

---

# 25. Ecommerce Dashboard

Primary KPI cards:

- Orders Today
- Revenue Today
- Customers Today
- Processing Orders

Secondary:

### Recent Orders
- order number
- customer
- total
- payment method
- fulfillment status

### AI Activity
- product inquiries handled
- conversations handled
- takeovers

---

# 26. Restaurant Orders — Kanban Must Stay

Route:

```text
/app/orders
```

For restaurant, default order view is Kanban.

Columns:

```text
New
Confirmed
Preparing
Ready
Completed
```

Cancelled should be accessible using filter, not a primary active column.

Use `dnd-kit`.

Drag and drop:
- update local mock state
- display toast after movement
- later call backend mutation

Order card:

```text
#OP-1044
Ahmed Khan

2 items
Rs 1,450

WhatsApp
2 min ago
```

Card should include:
- order ID
- customer name
- item count
- total
- source
- elapsed time
- status indicator
- urgent visual only if order is old

Do not overcrowd cards.

---

# 27. Restaurant Order Detail Drawer / Page

Clicking an order opens a right-side Sheet or dedicated page depending on screen width.

Show:

### Order Info
- order number
- date/time
- source = WhatsApp

### Customer
- name
- phone
- quick WhatsApp button later

### Items
- quantity
- item name
- variant
- add-ons
- item notes
- price

### Totals
- subtotal
- delivery fee
- discount
- total

### Fulfillment
- delivery / pickup
- address
- customer notes

### Actions
- Confirm Order
- Start Preparing
- Mark Ready
- Complete
- Cancel

Action buttons depend on current status.

---

# 28. Ecommerce Orders

Route:

```text
/app/orders
```

For ecommerce, default to table/list view.

Columns:
- Order
- Customer
- Amount
- Payment
- Status
- Date

Statuses:
- New
- Confirmed
- Processing
- Shipped
- Delivered
- Cancelled

Filters:
- status
- date
- payment method

Search:
- order ID
- customer
- phone

Order detail:
- products
- quantities
- total
- address
- payment method
- shipping status

Do not use restaurant Kanban by default.

---

# 29. Salon / Barber Bookings

Route:

```text
/app/bookings
```

Tabs:
- Today
- Upcoming
- Completed
- Cancelled

Default view:
- list by time

Example:

```text
10:00 AM
Ahmed Khan
Haircut
with Ali
Confirmed
```

Optional simple day calendar layout after list view is working.

Booking detail:
- customer
- phone
- service
- staff
- date
- time
- duration
- price
- notes
- status

Actions:
- Confirm
- Complete
- Cancel

Do not build complex Fresha-level scheduling in MVP.

---

# 30. Clinic Appointments

Route:

```text
/app/appointments
```

Use the same booking engine UI with different terminology.

Tabs:
- Today
- Upcoming
- Completed
- Cancelled

Appointment fields:
- patient/customer
- service
- doctor/staff
- date
- time
- notes
- status

This is an administrative scheduling feature only.
Do not build medical record functionality in v1.

---

# 31. Agency Inquiries

Route:

```text
/app/inquiries
```

Simple table/list:

- customer
- service
- source
- received time
- status

Statuses:
- New
- Contacted
- Qualified
- Closed
- Lost

Do not build full CRM pipelines in v1.

A simple status dropdown is enough.

---

# 32. Menu / Product / Services Architecture

Use a shared catalog layer.

```ts
export interface CatalogItem {
  id: string;
  businessId: string;
  type: "menu_item" | "product" | "service";
  name: string;
  description?: string;
  categoryId?: string;
  basePrice: number;
  imageUrl?: string;
  available: boolean;
  createdAt: string;
  updatedAt: string;
}
```

Vertical-specific metadata can extend this base.

---

# 33. Restaurant Menu Screen

Route:

```text
/app/menu
```

Page header:

**Menu**

Actions:
- Add Item
- Import CSV

Controls:
- search
- category filter
- availability filter

Default view:
table or clean list

Columns:
- Image
- Name
- Category
- Price
- Availability
- Actions

Quick actions:
- edit
- toggle available/unavailable
- delete

Do not use large ecommerce card grids as the default.
Restaurant owners need fast editing.

---

# 34. Restaurant Menu Item Form

Primary visible fields:

- Name *
- Category *
- Price *
- Description
- Image
- Availability

Then collapsed section:

**Optional AI Details**

Fields:

- Aliases / Other Names Customers May Use
- Ingredients
- Spice Level
- Dietary Type
- Serving Size
- Preparation Time
- Variants
- Add-ons

This is important.

The menu item should not be limited to:
- name
- description
- image

That is not enough for reliable AI.

---

# 35. Restaurant Menu Item Data Model

```ts
export interface MenuItem extends CatalogItem {
  type: "menu_item";

  aliases?: string[];

  ingredients?: string[];

  dietaryType?:
    | "vegetarian"
    | "non_vegetarian"
    | "vegan"
    | "other";

  spiceLevel?:
    | "none"
    | "mild"
    | "medium"
    | "hot";

  servesPeople?: number;

  preparationTimeMinutes?: number;

  variants?: MenuVariant[];

  addons?: MenuAddon[];
}
```

Variant:

```ts
export interface MenuVariant {
  id: string;
  name: string;
  price: number;
  available: boolean;
}
```

Addon:

```ts
export interface MenuAddon {
  id: string;
  name: string;
  price: number;
  available: boolean;
}
```

Examples:

```text
Chicken Pizza
Variants:
Small 800
Medium 1200
Large 1600
```

```text
Zinger Burger
Add-ons:
Extra Cheese +100
Extra Patty +250
Jalapeños +70
```

---

# 36. Why Structured Menu Fields Matter for AI

The frontend must support structured truth because the AI should not invent business information.

Examples:

Customer:
**“Zinger kitne ka hai?”**

AI should read structured price.

Customer:
**“Large kitne ka hai?”**

AI should read structured variants.

Customer:
**“Cheese hoti hai?”**

AI should use ingredients/add-ons data.

Customer:
**“Spicy hai?”**

AI should use spiceLevel.

Customer:
**“2 logon ke liye enough hai?”**

AI should use servesPeople when available.

The LLM should not guess.

---

# 37. Aliases Are Important

The menu form should allow alternate names.

Example:

```text
Official item:
Crispy Chicken Burger

Aliases:
zinger
zinger burger
crispy burger
chicken zinger
```

This improves intent/product matching for informal Pakistani WhatsApp language.

Keep the frontend easy:
- tag input
- allow pressing Enter to add alias
- optional field

---

# 38. Product Catalog — Ecommerce

Route:

```text
/app/products
```

Columns:
- Image
- Product
- Category
- Price
- Stock
- Status
- Actions

Primary actions:
- Add Product
- Import CSV

Product form:

- Product Name *
- Description
- Category
- Price *
- Compare-at Price optional
- SKU optional
- Inventory optional
- Product Images
- Active / Inactive

Optional AI Details:
- aliases
- material
- size options
- color options
- key product facts
- FAQ notes

Keep v1 simple.

---

# 39. Salon / Clinic / Agency Services

Shared services screen.

Route:

```text
/app/services
```

Fields:

- Service Name
- Description
- Price
- Duration
- Available
- Optional staff assignment

Salon example:
- Haircut
- Beard
- Haircut + Beard

Clinic example:
- Consultation
- Cleaning
- Whitening

Agency example:
- Website Development
- Branding
- Social Media Management

Do not build complex packages in v1.

---

# 40. Catalog Import Strategy

Use a hybrid flow.

## Primary workflow
Manual item/product/service creation.

This is required in v1.

## Secondary workflow
CSV import.

This should exist in v1 if feasible.

## Later
Advanced image mapping.

---

# 41. CSV Import Flow

Button:

**Import CSV**

Dialog/stepper:

### Step 1
Download template

### Step 2
Upload CSV

### Step 3
Preview parsed rows

### Step 4
Show validation errors

### Step 5
Import

Restaurant CSV example:

```csv
name,category,description,price,image_url,available
Zinger Burger,Burgers,Crispy chicken burger,650,,true
Fries,Sides,Regular fries,250,,true
```

Ecommerce CSV example:

```csv
name,category,description,price,sku,stock,image_url,active
Classic T-Shirt,Clothing,Cotton t-shirt,1800,TS-001,50,,true
```

---

# 42. Image Handling

Manual form:
- direct image upload
- show preview
- allow remove/replace

CSV:
- support `image_url` field
- do not attempt to embed image files inside CSV

Future phase:
- ZIP upload
- map image filenames by SKU or item ID

Not required now.

---

# 43. WhatsApp Inbox — Universal Screen

Route:

```text
/app/inbox
```

Desktop layout:

```text
┌──────────────────┬───────────────────────────┬──────────────────────┐
│ Conversations    │ Chat                     │ Customer Context     │
│                  │                          │                      │
│ Ahmed         2m │ Ahmed                    │ Ahmed Khan           │
│ Need 2 burgers   │ 2 zinger chahiye         │ 0312...              │
│                  │                          │                      │
│ Ali           8m │ OrderPilot AI            │ Orders: 5            │
│ Price?           │ Sure...                  │ Total: Rs 8,450      │
└──────────────────┴───────────────────────────┴──────────────────────┘
```

Mobile:
- conversation list screen
- tap opens conversation
- customer context inside Sheet

---

# 44. Inbox Conversation List

Each row:
- customer initials/avatar
- name
- last message
- time
- unread count
- AI/human badge

Filters:
- All
- Unread
- AI Handling
- Human Handling

Search:
- customer name
- phone

---

# 45. Chat Panel

Messages visually distinguish:
- customer
- AI
- human staff

Header:
- customer name
- phone
- AI Handling ON/OFF badge
- Take Over button

Composer:
- text input
- send button
- attachments later

Important controls:
- **Take Over Conversation**
- **Return to AI**

The owner should always understand whether AI or staff is currently handling the customer.

---

# 46. Customer Context Panel

Adapt content by vertical.

## Restaurant

- total orders
- total spent
- last order
- active order
- saved address

## Ecommerce

- total orders
- total spent
- last product/order
- delivery address

## Salon

- total bookings
- total spent
- last service
- preferred staff if known
- upcoming booking

## Clinic

- appointments
- last appointment
- upcoming appointment

## Agency

- inquiries
- last inquiry
- requested service

Same panel component.
Different data cards.

---

# 47. Customers Screen

Route:

```text
/app/customers
```

Universal table.

Columns:
- Name
- Phone
- Activity
- Last Contact
- Total Value
- Added

Activity label adapts:

Restaurant:
- 5 Orders

Salon:
- 8 Bookings

Clinic:
- 3 Appointments

Agency:
- 2 Inquiries

Actions:
- open customer profile
- open conversation
- select for broadcast later

---

# 48. Customer Detail

Use page or Sheet.

Header:
- customer name
- phone
- last contact
- source

Summary cards:
- total activity
- total spend/value
- first seen
- last seen

Activity timeline:
- conversations
- orders/bookings/inquiries

Keep it lightweight.

No enterprise CRM fields.

---

# 49. Broadcast Screen

Route:

```text
/app/broadcast
```

Purpose:
allow business owner to reuse customer records for WhatsApp marketing.

Initial form:

### Audience
- All Customers
- Active Customers
- Inactive Customers

Later:
- custom tags
- order-based segments
- date filters
- product/service segments

### Message
textarea

### Preview
show WhatsApp-style preview

### Recipient Count
show estimated number

### Action
Send Broadcast

For frontend-only:
- use mock recipients
- simulate send
- show success state

Do not build complex campaign analytics in v1.

---

# 50. Knowledge Screen

Route:

```text
/app/knowledge
```

The user should never see:
- embeddings
- chunks
- vector database
- RAG settings
- temperature
- top-k retrieval
- system prompts

Use plain business language.

Page title:
**Knowledge**

Subtext:
**Teach OrderPilot what it should know about your business.**

Sections:

1. Business Information
2. Files
3. Website
4. FAQs
5. Additional Instructions

---

# 51. Knowledge — Business Information

Cards/form fields:

- Business description
- Opening hours
- Address
- Delivery/service areas
- Contact information
- Payment methods
- General policies

Restaurant additional:
- delivery charges
- minimum order
- reservation info

Salon:
- walk-in policy
- late arrival policy

Ecommerce:
- shipping policy
- exchange/return policy

Clinic:
- appointment policy
- basic service information

---

# 52. Knowledge — Files

Allow mock upload:

- PDF
- DOCX
- TXT

Show list:

```text
Menu.pdf
DeliveryPolicy.pdf
FAQ.docx
```

Each item:
- filename
- status
- uploaded date
- remove

Frontend statuses:
- Ready
- Processing
- Failed

Backend later performs actual parsing/indexing.

---

# 53. Knowledge — Website

Input:
- website URL

Action:
- Add Website

Display:
- URL
- sync status
- last synced
- resync later

Frontend only:
- mock successful sync

---

# 54. Knowledge — FAQs

Simple CRUD.

FAQ fields:
- Question
- Answer
- Active

Example:

Question:
**Do you deliver in Latifabad Unit 7?**

Answer:
**Yes. Delivery charge is Rs 150.**

This becomes high-quality business truth.

---

# 55. Knowledge — Additional Instructions

One short text area.

Example placeholder:

```text
Keep replies short and friendly.
Use Roman Urdu when the customer writes in Roman Urdu.
Never promise an unavailable item.
```

Do not expose a massive prompt editor.

---

# 56. AI Reliability Principle

Although this document is frontend-focused, the UI must support the correct backend architecture.

The AI should use:

```text
Structured business data
+ RAG knowledge
+ conversation state
+ tools/actions
```

Not:

```text
large prompt
+ menu PDF
+ hope
```

---

# 57. Structured Data vs RAG

Use structured data for:

- prices
- item availability
- variants
- add-ons
- stock
- booking slots
- order status
- cart
- totals

Use RAG for:

- FAQs
- policies
- business description
- service explanations
- delivery information
- general knowledge documents

The frontend must make both kinds of data manageable.

---

# 58. AI Intent Examples

The frontend does not need to expose intents, but mock conversations should represent realistic intents.

Examples:

```text
"2 zinger laga do"
→ ADD_TO_CART
```

```text
"zinger kitne ka hai?"
→ PRODUCT_INFORMATION
```

```text
"cheese hata dena"
→ MODIFY_ITEM
```

```text
"mera order kidhar hai?"
→ ORDER_STATUS
```

```text
"delivery Unit 7?"
→ DELIVERY_INFORMATION
```

Use these in demo data.

---

# 59. Conversation State Expectations

Backend later should preserve things such as:

```ts
interface ConversationState {
  currentIntent?: string;
  activeProductId?: string;
  cartId?: string;
  deliveryType?: "delivery" | "pickup";
  addressId?: string;
  activeBookingId?: string;
}
```

Frontend should be prepared to show:
- active order
- active cart if backend exposes it
- current booking
- AI/human handling mode

---

# 60. Cart and Order Rules

The AI should not store cart state only in the model.

Backend should eventually expose cart/order tools.

Frontend does not implement AI logic, but order detail and live conversation should reflect backend truth.

Expected backend actions later:

```text
search_catalog
get_item
add_to_cart
remove_from_cart
update_quantity
get_cart
create_order
get_order_status
```

Frontend must not independently invent pricing.

---

# 61. Analytics — Universal Philosophy

Analytics should be high-level.

The goal is to answer:

1. Is OrderPilot creating business activity?
2. How many customers interacted?
3. How much value is generated?
4. Is AI reducing manual replies?
5. Which products/services are popular?

Do not create a reporting suite.

---

# 62. Restaurant Analytics

Route:

```text
/app/analytics
```

KPIs:
- Orders
- Revenue
- Customers
- Average Order Value

Chart:
- Orders Over Time

List:
- Top Items

AI:
- AI Conversations
- AI Handled %
- Human Takeover %

Filters:
- Today
- 7 Days
- 30 Days

Enough.

---

# 63. Ecommerce Analytics

KPIs:
- Orders
- Revenue
- Customers
- Average Order Value

Chart:
- Orders Over Time

List:
- Top Products

AI:
- AI Conversations
- AI Handled %
- Human Takeover %

---

# 64. Salon Analytics

KPIs:
- Bookings
- Revenue
- Customers
- Completion Rate

Chart:
- Bookings Over Time

List:
- Top Services

AI:
- AI Conversations
- AI Handled %
- Human Takeover %

---

# 65. Clinic Analytics

KPIs:
- Appointments
- Customers
- Completed Appointments
- Cancellation Rate

Chart:
- Appointments Over Time

List:
- Top Services

AI:
- AI Conversations
- AI Handled %

Keep administrative, not medical.

---

# 66. Agency Analytics

KPIs:
- New Inquiries
- Customers
- Qualified Inquiries
- Closed Inquiries

Chart:
- Inquiries Over Time

List:
- Most Requested Services

AI:
- AI Conversations
- AI Handled %

---

# 67. Settings Screen

Route:

```text
/app/settings
```

Tabs or sections:

1. Business Profile
2. WhatsApp
3. AI Preferences
4. Account

Do not add complex team roles in v1.

---

# 68. Settings — Business Profile

Fields:
- business name
- phone
- WhatsApp number
- address
- city
- description
- hours

Category-specific basic fields can appear below.

---

# 69. Settings — WhatsApp

Frontend state:

```text
WhatsApp Status
Connected / Not Connected
```

If not connected:
- Connect WhatsApp button

For frontend prototype:
- mock Meta connection flow
- use modal/stepper

Future:
- Meta Embedded Signup

Do not force technical Meta Developer settings into the owner UI.

---

# 70. Settings — AI Preferences

Keep simple.

Fields:

### Reply Style
- Friendly
- Professional
- Casual

### Response Length
- Short
- Balanced

### Language
checkbox:
- English
- Urdu
- Roman Urdu

### AI Handling
toggle:
- AI active
- AI paused

### Human Handoff
toggle:
- allow staff takeover

Do not expose model names or temperature.

---

# 71. UI Components to Build Once

Reusable:

- AppShell
- Sidebar
- Topbar
- PageHeader
- SectionHeader
- EmptyState
- KPIStatCard
- StatusBadge
- DataTable
- SearchInput
- FilterBar
- DateRangeTabs
- MetricChart
- ActivityFeed
- CustomerAvatar
- CustomerSummaryCard
- DetailSheet
- ConfirmDialog
- FileUploader
- ImageUploader
- TagInput
- PriceInput
- FormSection
- OptionalDetailsAccordion
- AIStatusBadge
- ChatBubble
- ConversationListItem
- WhatsAppPreview
- CatalogItemRow
- ServiceRow
- OrderCard
- BookingRow
- ImportCSVDialog

Use shadcn/ui primitives wherever possible.

---

# 72. shadcn/ui Components Expected

Use:

- Button
- Card
- Badge
- Input
- Textarea
- Select
- Checkbox
- RadioGroup
- Switch
- Tabs
- Table
- Dialog
- Sheet
- DropdownMenu
- Popover
- Calendar if needed
- Accordion
- AlertDialog
- Tooltip
- Separator
- Avatar
- Skeleton
- Progress
- Command optionally
- Toast / Sonner

Avoid recreating basic components manually.

---

# 73. Routing

Suggested routes:

```text
/
├── login
├── signup
├── forgot-password
│
├── onboarding
│   ├── business-type
│   ├── business-info
│   ├── category-setup
│   ├── catalog
│   ├── knowledge
│   └── complete
│
└── app
    ├── dashboard
    ├── orders
    ├── bookings
    ├── appointments
    ├── inquiries
    ├── menu
    ├── products
    ├── services
    ├── customers
    ├── customers/:id
    ├── inbox
    ├── broadcast
    ├── analytics
    ├── knowledge
    └── settings
```

Route visibility should depend on capabilities.

Do not show irrelevant routes in navigation.

---

# 74. Route Guarding

Use:

- AuthGuard
- OnboardingGuard
- CapabilityGuard

Example:

```tsx
<CapabilityGuard capability="orders">
  <OrdersPage />
</CapabilityGuard>
```

If a user manually enters a route they do not have:
- redirect to dashboard
- show no broken page

---

# 75. State Management

Use TanStack Query for:
- server/API state
- lists
- mutations
- fetching dashboard data
- customers
- orders
- bookings
- catalog
- messages

Use Zustand for:
- current workspace
- selected business type in mock mode
- sidebar state
- onboarding draft
- local UI preferences

Do not put all API data into Zustand.

---

# 76. Form Management

Use:
- React Hook Form
- Zod

Each major form needs:
- inline validation
- loading state
- disabled submit during action
- toast success/error
- clean error messages

Example:

```ts
const menuItemSchema = z.object({
  name: z.string().min(2),
  categoryId: z.string().min(1),
  basePrice: z.number().nonnegative(),
  description: z.string().optional(),
  available: z.boolean()
});
```

---

# 77. Mock API Layer

Because backend comes later, create a clean API abstraction now.

Example:

```text
src/api/
├── auth.api.ts
├── workspace.api.ts
├── customers.api.ts
├── conversations.api.ts
├── orders.api.ts
├── bookings.api.ts
├── catalog.api.ts
├── broadcasts.api.ts
├── knowledge.api.ts
└── analytics.api.ts
```

Do not call mock data directly inside pages.

Pages should call API functions/hooks.

Mock implementation can use:
- local arrays
- delay helper
- MSW if desired

Later replace internals with real HTTP requests.

---

# 78. Suggested Query Hooks

Examples:

```text
useCurrentUser()
useWorkspace()
useDashboardMetrics()
useOrders()
useOrder(id)
useUpdateOrderStatus()
useBookings()
useCustomers()
useCustomer(id)
useConversations()
useConversation(id)
useCatalogItems()
useCreateCatalogItem()
useUpdateCatalogItem()
useKnowledgeSources()
useAnalytics()
```

---

# 79. Core TypeScript Models

## User

```ts
interface User {
  id: string;
  name: string;
  email: string;
  phone?: string;
}
```

## Business

```ts
interface Business {
  id: string;
  type: BusinessType;
  name: string;
  phone: string;
  whatsappNumber: string;
  address?: string;
  city?: string;
  description?: string;
  openingHours?: BusinessHours[];
}
```

## Customer

```ts
interface Customer {
  id: string;
  name: string;
  phone: string;
  createdAt: string;
  lastContactAt?: string;
  totalValue?: number;
}
```

## Conversation

```ts
interface Conversation {
  id: string;
  customerId: string;
  handlingMode: "ai" | "human";
  lastMessage: string;
  unreadCount: number;
  updatedAt: string;
}
```

## Message

```ts
interface Message {
  id: string;
  conversationId: string;
  sender: "customer" | "ai" | "human";
  text: string;
  createdAt: string;
}
```

## Order

```ts
interface Order {
  id: string;
  customerId: string;
  items: OrderItem[];
  subtotal: number;
  deliveryFee?: number;
  discount?: number;
  total: number;
  status: OrderStatus;
  fulfillmentType?: "delivery" | "pickup";
  address?: string;
  note?: string;
  source: "whatsapp" | "manual";
  createdAt: string;
}
```

## Booking

```ts
interface Booking {
  id: string;
  customerId: string;
  serviceId: string;
  staffId?: string;
  startAt: string;
  durationMinutes: number;
  price: number;
  status: BookingStatus;
  note?: string;
}
```

## Service

```ts
interface Service {
  id: string;
  name: string;
  description?: string;
  price: number;
  durationMinutes?: number;
  active: boolean;
}
```

---

# 80. Mock Data Requirements

Create realistic Pakistani demo data.

Examples:
- Ahmed Raza
- Ali Khan
- Sara Ahmed
- Hamza
- Usman
- Areeba

Locations:
- Latifabad Unit 7
- Latifabad Unit 8
- Qasimabad
- Saddar
- Autobahn Road

Use PKR / Rs values.

Example restaurant:
**Burger House Hyderabad**

Example salon:
**Kings Barber Studio**

Example ecommerce:
**UrbanCart**

Use realistic but fictional phone numbers.

---

# 81. Mock WhatsApp Conversations

Do not use overly clean English test conversations.

Use realistic Roman Urdu / mixed-language messages.

Example:

```text
Customer:
bhai zinger?

AI:
Zinger Burger Rs 650 ka hai.

Customer:
2 krdo

AI:
2 Zinger Burgers add kar diye. Delivery chahiye ya pickup?

Customer:
delivery unit 7

AI:
Unit 7 delivery available hai. Delivery charge Rs 150 hai.
```

Also test:

```text
large wala kitne ka?
```

```text
cheese ek me nhi dalna
```

```text
cold drink konsi h
```

```text
acha 1 burger hatao
```

```text
mera order kidhar hai?
```

This makes demos more authentic.

---

# 82. Empty States

Every list page needs a proper empty state.

Examples:

Orders:
**No orders yet**
"When customers place orders through WhatsApp, they will appear here."

Bookings:
**No bookings yet**
"New WhatsApp bookings will appear here."

Customers:
**No customers yet**
"Customers are saved automatically when they interact with your business."

Knowledge:
**No knowledge added yet**
"Add business information, FAQs, or documents so OrderPilot can answer accurately."

Catalog:
**Your menu is empty**
"Add your first item or import a CSV."

---

# 83. Loading States

Use Skeleton components for:
- dashboard cards
- table rows
- conversation list
- chat messages
- detail sheets

Never show blank white pages during loading.

---

# 84. Error States

Use clear business language.

Bad:
**Fetch failed: 500**

Good:
**We couldn't load your orders. Try again.**

Actions:
- Retry
- Dismiss where appropriate

---

# 85. Responsive Requirements

Desktop:
- optimize for 1280px and wider

Tablet:
- sidebar collapses
- tables scroll or transform to cards when necessary

Mobile:
- 360–440px widths
- conversation layout becomes stacked
- detail panels use Sheet
- Kanban may become horizontally scrollable
- forms single-column
- primary action sticky at bottom where useful

Do not ignore mobile because many business owners may operate from phones.

---

# 86. Accessibility

Minimum:
- keyboard navigation
- visible focus states
- proper labels
- button icons with accessible text
- sufficient contrast
- table headers
- form errors linked to fields
- avoid using color as the only status indicator

---

# 87. Implementation Folder Structure

```text
src/
│
├── app/
│   ├── router.tsx
│   ├── providers.tsx
│   └── config.ts
│
├── components/
│   ├── ui/
│   ├── layout/
│   ├── dashboard/
│   ├── data-table/
│   ├── charts/
│   ├── forms/
│   ├── chat/
│   └── shared/
│
├── features/
│   ├── auth/
│   ├── onboarding/
│   ├── customers/
│   ├── inbox/
│   ├── broadcast/
│   ├── knowledge/
│   ├── analytics/
│   ├── orders/
│   ├── bookings/
│   ├── appointments/
│   ├── inquiries/
│   ├── catalog/
│   └── services/
│
├── verticals/
│   ├── restaurant/
│   │   ├── config.ts
│   │   ├── navigation.ts
│   │   └── dashboard.ts
│   │
│   ├── salon/
│   ├── ecommerce/
│   ├── clinic/
│   ├── agency/
│   └── other/
│
├── api/
├── hooks/
├── store/
├── mocks/
├── types/
├── lib/
└── assets/
```

---

# 88. Vertical Config Files

Each vertical should contain:

```text
config.ts
navigation.ts
dashboard.ts
onboarding.ts
```

Optional later:

```text
terminology.ts
permissions.ts
```

The purpose is to add future verticals without changing the entire app.

---

# 89. Suggested Build Order

## Phase 1 — Foundation

Build first:

- Vite React TypeScript
- Tailwind
- shadcn/ui
- app providers
- router
- auth shell
- dashboard shell
- sidebar
- topbar
- vertical config system
- mock workspace

Acceptance test:

Change mock business type from:

```ts
restaurant
```

to:

```ts
salon
```

and the navigation/dashboard automatically changes.

Do not continue until this works cleanly.

---

# 90. Phase 2 — Authentication + Onboarding

Build:

- login
- signup
- business type selection
- universal business info
- category-specific setup
- catalog/services setup
- workspace-ready screen

Acceptance:

Restaurant onboarding → restaurant dashboard.

Salon onboarding → salon dashboard.

Ecommerce onboarding → ecommerce dashboard.

Clinic / Agency → lightweight workspace.

---

# 91. Phase 3 — Universal Modules

Build once:

- Customers
- WhatsApp Inbox
- Broadcast
- Knowledge
- Analytics
- Settings

Acceptance:
All supported verticals can open these pages with adapted terminology/context.

---

# 92. Phase 4 — Restaurant

Highest launch priority.

Build:

- Restaurant dashboard
- Order Kanban
- Order detail
- Menu list
- Menu item form
- Optional AI details
- Categories
- Availability toggle
- CSV import
- Restaurant analytics

This should receive the most polish.

---

# 93. Phase 5 — Barber / Salon

Build:

- Salon dashboard
- Bookings list
- Booking detail
- Services list
- Service form
- optional staff field
- basic schedule
- Salon analytics

Reuse universal components heavily.

---

# 94. Phase 6 — Ecommerce

Build:

- Ecommerce dashboard
- Orders table
- Order detail
- Products list
- Product form
- stock field
- CSV import
- Ecommerce analytics

Reuse restaurant order/catalog components where appropriate, but do not force the same UI if operational needs differ.

---

# 95. Phase 7 — Clinic / Agency / Other

Keep minimal.

Clinic:
- Appointments
- Services
- Customers
- Inbox
- Broadcast
- Analytics
- Knowledge
- Settings

Agency:
- Inquiries
- Services
- Customers
- Inbox
- Broadcast
- Analytics
- Knowledge
- Settings

Do not expand beyond this without user feedback.

---

# 96. Features Explicitly Out of Scope for MVP

Do not build now:

- advanced workflow builder
- AI visual agent builder
- multi-step automation editor
- omnichannel Facebook/Instagram inbox
- advanced CRM pipeline
- large permission system
- multiple branches
- advanced inventory
- vendor/supplier management
- loyalty points
- review management
- advanced payment system
- POS
- kitchen display system
- full medical records
- project management
- complex quotations
- invoices
- voice AI
- advanced appointment resource calendar
- mobile native app
- deep reports
- custom dashboards
- plugin marketplace

These may come later after Hyderabad market validation.

---

# 97. Priority Matrix

## Must Have

- Authentication
- Onboarding
- Business type selection
- Adaptive sidebar/navigation
- Dashboard
- WhatsApp Inbox
- Customers
- Knowledge
- Broadcast
- Basic analytics
- Restaurant Kanban
- Restaurant Menu
- Manual item creation
- Image upload
- Restaurant optional AI fields
- Salon Bookings
- Salon Services
- Ecommerce Orders
- Ecommerce Products

## Should Have

- CSV import
- category management
- order filters
- basic date range analytics
- clinic lightweight screens
- agency lightweight screens

## Later

- advanced image mapping
- deep analytics
- automated audience segmentation
- advanced schedules
- integrations
- complex workflows

---

# 98. UX Rules

1. Every page must answer a clear business question.
2. Avoid technical AI language.
3. Important actions should be visible without scrolling.
4. Tables should have useful empty states.
5. Statuses should be clear.
6. Keep forms short.
7. Put advanced fields inside accordions.
8. Never make the owner fill data the system can infer later.
9. Do not make all verticals visually different.
10. Keep restaurant Kanban intact.
11. Use familiar labels like Orders, Bookings, Menu, Products, Customers.
12. Do not use CRM jargon unless necessary.
13. Keep AI replies/status understandable.
14. Allow human takeover clearly.
15. Always show what is saved as business truth versus uploaded knowledge.

---

# 99. Product Truth Model

OrderPilot should be built around this model:

```text
Customer Message
      ↓
Intent
      ↓
Structured Business Data / RAG Knowledge / Tools
      ↓
AI Response
      ↓
Business Action
      ↓
Dashboard Record
      ↓
Customer Record
      ↓
Future Broadcast
```

Frontend responsibilities:

- manage business truth
- display customer communication
- display operational records
- provide simple owner controls
- support structured item/service information
- support knowledge sources
- give visibility into AI activity

---

# 100. Final MVP Experience

A restaurant owner should be able to:

1. Sign up.
2. Select Restaurant.
3. Enter basic business information.
4. Add menu items manually or by CSV.
5. Add useful AI details like aliases/ingredients if needed.
6. Add FAQs/policies.
7. Enter the dashboard.
8. See incoming WhatsApp orders in Kanban.
9. Open and update an order.
10. See customers saved automatically.
11. Open WhatsApp conversations.
12. Take over from AI when needed.
13. Send a broadcast to customers.
14. See basic analytics.

A barber/salon owner should be able to:

1. Sign up.
2. Select Barber / Salon.
3. Enter business details.
4. Add services.
5. Enter working hours/staff basics.
6. Enter the dashboard.
7. See WhatsApp-created bookings.
8. Manage customers.
9. Open conversations.
10. Take over from AI.
11. Broadcast to previous customers.
12. View basic analytics.

An ecommerce owner should be able to:

1. Sign up.
2. Select Ecommerce.
3. Enter business details.
4. Add products manually or via CSV.
5. Add product images.
6. Add knowledge such as shipping/return policy.
7. Enter the dashboard.
8. See WhatsApp-created orders.
9. Manage customers.
10. Open conversations.
11. Broadcast to previous customers.
12. View basic analytics.

---

# 101. Vibe-Coding Instruction to the Coding Agent

Use this specification as the source of truth.

Important implementation rules:

- Build frontend only.
- Use mock data behind API abstraction.
- Use React + TypeScript.
- Use shadcn/ui.
- Use Tailwind CSS.
- Use React Router.
- Use TanStack Query.
- Use Zustand only for local app/workspace state.
- Use React Hook Form + Zod.
- Use Recharts for simple charts.
- Use dnd-kit for restaurant order Kanban.
- Keep code modular by feature.
- Keep vertical differences configuration-driven.
- Do not hard-code vertical logic across random components.
- Do not build out-of-scope features.
- Favor reusable components.
- Keep owner UX extremely simple.
- Use realistic Hyderabad/Pakistan demo data.
- Use PKR formatting.
- Use Roman Urdu / mixed-English sample WhatsApp messages.
- Make the UI responsive.
- Build loading, empty, success, and error states.
- Keep restaurant Kanban intact.
- Make catalog/menu forms AI-ready with structured optional fields.
- Separate structured business data from knowledge/RAG sources.
- Do not expose technical RAG/LLM settings to business owners.
- Do not invent backend behavior; mock it cleanly behind typed API interfaces.

---

# 102. Definition of Done for Frontend MVP

The frontend MVP is considered complete when:

- user can sign up and select a business type
- workspace changes based on business type
- each vertical has correct navigation
- universal screens work across all verticals
- restaurant has functional mock Kanban drag-and-drop
- restaurant can create/edit menu items
- menu supports structured AI-helpful fields
- ecommerce can create/edit products
- salon can create/edit services
- bookings/orders/inquiries can be viewed and updated
- customer records appear from mock activity
- WhatsApp inbox supports AI/human mode visually
- broadcasts can be composed and simulated
- knowledge sources can be added in mock mode
- analytics show high-level metrics
- settings can update mock business profile
- all pages are responsive
- no irrelevant feature appears for a given business type
- code is ready to swap mock APIs with backend endpoints later

---

# 103. Core Product Reminder

The MVP is not trying to beat every competitor feature-for-feature.

The first goal is to validate one simple promise in Hyderabad:

> **When a customer messages a business on WhatsApp, OrderPilot helps the business respond quickly, convert that conversation into an order/booking/inquiry, save the customer, and make that activity visible to the owner.**

Everything in the frontend should support that promise.

