# OrderPilot — Stitch Build Specification
## Multipurpose WhatsApp AI Business Platform
**Version:** Stitch Frontend Design Spec v1  
**Launch Market:** Hyderabad, Sindh, Pakistan  
**Primary Goal:** Convert the approved OrderPilot visual direction into a consistent multi-screen Stitch project that can later be implemented in React + TypeScript + shadcn/ui.

---

# 1. How to Use This Document in Stitch

This document is the **functional and structural source of truth** for the OrderPilot frontend.

Use the provided OrderPilot logo and brand reference image as the **visual source of truth**.

Important priority rule:

```text
Functional structure / exact fields / navigation / screen behavior
→ follow this MD

Visual style / brand colors / logo / visual mood
→ follow the supplied OrderPilot brand reference image
```

If a generated reference image contains extra features that are not listed in this MD, ignore those extra features.

Examples of things that may appear in generated mockups but should NOT automatically be copied:

- advanced automation
- integrations marketplace
- team management
- upgrade plans
- discounts
- promotions
- reports
- deep CRM features
- complex pipelines
- advanced inventory
- enterprise settings

The MVP must stay simple.

---

# 2. Product Summary

OrderPilot is a multipurpose WhatsApp AI business platform.

It helps businesses:

- respond to customers quickly on WhatsApp
- answer common questions
- take orders, bookings, appointments, or inquiries
- save customer records automatically
- display business activity in a simple dashboard
- send future broadcasts to past customers
- use structured business information and RAG knowledge to reduce hallucinations
- allow human takeover when needed

OrderPilot is not a restaurant-only app.

The initial system supports:

1. Restaurant
2. Barber / Salon
3. Ecommerce
4. Clinic
5. Agency / Professional Services
6. Other

The first three should feel more complete.

Clinic, Agency, and Other should stay lightweight.

---

# 3. Brand System

Use the supplied OrderPilot logo.

Do not redraw or reinterpret the logo.

## Core Brand Colors

```text
Primary Green: #16A34A
Dark Navy: #081D2A
White: #FFFFFF
Light Background: #F8FAF9
Border Gray: #E5E7EB
Text Gray: #667085
Muted Gray: #98A2B3
Success Green: #16A34A
Warning Orange: #F59E0B
Danger Red: #EF4444
Info Blue: #2563EB
```

## Typography

Use a clean modern sans-serif similar to:

```text
Inter
```

Typography should feel:

- modern
- business-friendly
- clean
- readable
- calm
- not overly futuristic

## Radius

```text
Card radius: 12px
Input radius: 8–10px
Button radius: 8–10px
Modal / Sheet radius: 12–16px
```

## Shadows

Use subtle shadows only.

Do not create heavy floating cards.

## Theme Rule

All verticals use the same OrderPilot design system.

Do not create:

```text
Restaurant = green theme
Clinic = blue theme
Salon = black theme
Ecommerce = purple theme
```

Everything must remain OrderPilot.

Only terminology and operational modules change.

---

# 4. Overall UX Principles

The app is for small and medium business owners.

The interface must feel:

- simple
- fast
- understandable
- operational
- clean
- modern
- low learning curve
- WhatsApp-first
- business-focused

Avoid:

- technical jargon
- too many menu items
- large CRM complexity
- workflow builder screens
- advanced dashboards
- deep reporting
- developer terminology
- AI model names
- RAG technical settings
- vector database terminology

---

# 5. Core App Structure

OrderPilot has two layers.

```text
ORDERPILOT
│
├── Universal Platform
│   ├── Authentication
│   ├── Onboarding
│   ├── Dashboard Shell
│   ├── Customers
│   ├── WhatsApp Inbox
│   ├── Broadcast
│   ├── Analytics
│   ├── Knowledge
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

---

# 6. Master Stitch Rule

Create **one design system first**.

Do not build each business type as a separate unrelated app.

Build in this order:

```text
1. App Shell
2. Authentication
3. Onboarding
4. Universal Screens
5. Restaurant
6. Barber / Salon
7. Ecommerce
8. Clinic
9. Agency
10. Other
```

Every new screen must reuse the established OrderPilot design language.

---

# 7. Global App Shell

Create one reusable desktop SaaS shell.

## Desktop Layout

```text
┌──────────────┬──────────────────────────────────────────────┐
│ Sidebar      │ Topbar                                       │
│              ├──────────────────────────────────────────────┤
│              │                                              │
│              │ Main Content                                 │
│              │                                              │
└──────────────┴──────────────────────────────────────────────┘
```

## Sidebar

Approximate width:

```text
240–260px
```

Contains:

- OrderPilot logo
- current business name
- grouped navigation
- user profile at bottom

Use dark navy sidebar OR white sidebar depending on the supplied approved reference, but keep it consistent across all screens.

## Topbar

Contains:

- page title
- optional search
- notifications icon
- user avatar
- business name / owner name where useful

Do not add unnecessary global actions.

---

# 8. Universal Navigation Structure

Use this general grouping:

```text
Home

OPERATIONS
{dynamic business-specific items}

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

Do not include irrelevant routes.

---

# 9. Screen List

Create screens in Stitch using the following order.

```text
AUTH
01 Login
02 Signup
03 Forgot Password

ONBOARDING
04 Business Type
05 Business Information
06 Category Setup
07 Catalog / Services Setup
08 Knowledge Setup
09 Workspace Ready

UNIVERSAL
10 Dashboard Shell
11 Customers
12 Customer Detail
13 WhatsApp Inbox — AI On
14 WhatsApp Inbox — Human Takeover
15 Broadcast Creation
16 Broadcast History
17 Knowledge Overview
18 FAQ Management
19 File Upload
20 Analytics
21 Settings
22 AI Preferences

RESTAURANT
23 Restaurant Dashboard
24 Restaurant Orders Kanban
25 Restaurant Order Detail
26 Restaurant Orders Table
27 Restaurant Menu
28 Add Menu Item
29 Menu AI Details Expanded
30 Category Management
31 CSV Import

SALON
32 Salon Dashboard
33 Bookings
34 Booking Detail
35 Services
36 Add / Edit Service

ECOMMERCE
37 Ecommerce Dashboard
38 Ecommerce Orders
39 Ecommerce Order Detail
40 Products
41 Add Product

CLINIC
42 Clinic Dashboard
43 Appointments
44 Appointment Detail
45 Clinic Services

AGENCY
46 Agency Dashboard
47 Inquiries
48 Inquiry Detail
49 Agency Services

OTHER
50 Generic Business Dashboard
```

This does not mean every screen requires unique visual code later.
Many screens should reuse shared components.

---

# 10. AUTH — Login

## Screen Title

```text
Welcome back to OrderPilot
```

## Fields

- Email
- Password

## Controls

- Remember me
- Forgot password?
- Log in
- Continue with Google
- Create account

## Visual Direction

Use the OrderPilot logo prominently.

Keep the page clean.

Optional visual:
- small OrderPilot mascot illustration
- simple business growth illustration

Do not overload with marketing copy.

---

# 11. AUTH — Signup

## Title

```text
Create your account
```

## Fields

- Full Name
- Email
- Phone
- Password
- Confirm Password

## Actions

- Sign Up
- Continue with Google
- Log in

After signup, send user to business-type onboarding.

---

# 12. AUTH — Forgot Password

## Title

```text
Reset your password
```

## Field

- Email

## Action

```text
Send reset link
```

Secondary:

```text
Back to login
```

---

# 13. ONBOARDING — Business Type

## Title

```text
What kind of business do you run?
```

## Cards

### Restaurant

```text
Orders & Menu
```

### Barber / Salon

```text
Bookings & Services
```

### Ecommerce

```text
Products & Orders
```

### Clinic

```text
Appointments & Services
```

### Agency / Services

```text
Inquiries & Services
```

### Other

```text
Simple business workspace
```

Each card must contain:

- icon
- title
- one-line description
- selected state
- hover state

Primary button:

```text
Continue
```

---

# 14. ONBOARDING — Business Information

## Fields

- Business Name
- Business Phone
- WhatsApp Number
- Business Email
- Address
- City
- Business Description
- Opening Time
- Closing Time
- Business Days
- Timezone
- Currency

Default:

```text
City: Hyderabad
Timezone: Asia/Karachi
Currency: PKR
```

Example:

```text
Urban Bites Hyderabad
+92 312 3456789
Latifabad, Hyderabad, Sindh, Pakistan
```

---

# 15. ONBOARDING — Restaurant Setup

Ask only simple setup questions.

## Fields

- Cuisine Type
- Delivery / Pickup / Both
- Delivery Areas
- Preparation Time
- Reservations Yes / No
- Minimum Order optional
- Delivery Fee optional

Then continue to Menu Setup.

---

# 16. ONBOARDING — Salon Setup

## Fields

- Number of Staff / Barbers
- Walk-in / Appointment / Both
- Default Appointment Duration
- Working Hours
- Optional Staff Names

Then continue to Services Setup.

---

# 17. ONBOARDING — Ecommerce Setup

## Fields

- What do you sell?
- Physical / Digital / Both
- COD available?
- Delivery available?
- Existing product catalog?

Then continue to Products Setup.

---

# 18. ONBOARDING — Clinic Setup

Keep lightweight.

## Fields

- Clinic Type
- Number of Doctors / Staff
- Default Appointment Duration
- Services Offered
- Working Hours

Do not build medical records.

---

# 19. ONBOARDING — Agency Setup

## Fields

- Services Offered
- Typical Inquiry Type
- Team Size
- Quotations required? Yes / No

Keep simple.

---

# 20. ONBOARDING — Workspace Ready

## Title

```text
Your OrderPilot workspace is ready
```

Show a checklist based on business type.

Restaurant example:

```text
✓ Business profile
✓ WhatsApp inbox
✓ Order management
✓ Menu
✓ Customers
✓ Knowledge
✓ Broadcast
✓ Analytics
```

Primary CTA:

```text
Open Dashboard
```

Use OrderPilot mascot / success illustration.

---

# 21. Universal Dashboard Shell

Use this as the base visual reference for all dashboards.

Common structure:

- left sidebar
- topbar
- KPI cards
- one or two operational cards
- recent activity
- AI activity
- simple charts only

Do not create deep BI dashboards.

---

# 22. Restaurant Navigation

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

# 23. Restaurant Dashboard

## Business

```text
Burger House Hyderabad
```

## Greeting

```text
Assalam-o-Alaikum, Ali!
```

## KPI Cards

- Orders Today
- Revenue Today
- Customers Today
- Pending Orders

## Secondary Cards

### Revenue Overview
Simple line chart.

### Orders by Channel

- WhatsApp
- Website
- Walk-in
- Other

### Recent Orders

Fields:

- order ID
- customer
- amount
- status
- time

### AI Activity

Examples:

- AI replied to WhatsApp inquiries
- Upsell suggestions
- Busy-hour prediction
- Product recommendations

Keep it simple.

---

# 24. Restaurant Orders — Kanban

This screen is mandatory.

Do not replace it with a table.

## Page Title

```text
Orders
```

## Subtitle

```text
Drag and drop orders to update status
```

## Columns

```text
New
Confirmed
Preparing
Ready
Completed
```

Cancelled orders should be available through filters.

## Order Card

Show:

- Order ID
- Customer Name
- Location
- Total
- Time received
- WhatsApp badge

Example:

```text
#ORD-1805
Arsalan Khan
Qasimabad
PKR 2,150
1 min ago
WhatsApp
```

## Controls

- Search
- Filters
- New Order
- Board / List view switch

Use green primary state indicators and neutral cards.

---

# 25. Restaurant Order Detail

Open as right-side Sheet / Drawer.

## Sections

### Header

- Order ID
- Status
- Close

### Customer

- name
- phone
- address
- WhatsApp

### Order Items

- item
- variant
- add-ons
- quantity
- price

### Totals

- subtotal
- delivery fee
- discount
- total

### Notes

Example:

```text
Please send extra mayo and chili garlic sauce.
```

### Actions

- Confirm
- Preparing
- Ready
- Complete
- Cancel

Actions change by current status.

---

# 26. Restaurant Orders Table

Columns:

- Order ID
- Customer
- Phone
- Address
- Channel
- Items
- Total
- Status
- Time

Controls:

- Search
- Status filter
- Channel filter
- Payment filter
- Date filter
- Export

Use PKR.

---

# 27. Restaurant Menu

## Page Title

```text
Menu
```

## Actions

- Add Item
- Import CSV

## Filters

- Search
- Category
- Availability

## Table

Columns:

- Image
- Item
- Category
- Price
- Availability
- Updated
- Actions

Example Items:

- Chicken Karahi
- Chicken Biryani
- Seekh Kebab
- Mint Lemonade
- Gulab Jamun

---

# 28. Add Menu Item

Visible primary fields:

- Name
- Category
- Price
- Description
- Image
- Availability

Primary buttons:

```text
Cancel
Save Item
```

Below the main form:

```text
AI Details (Optional)
```

Collapsed by default.

---

# 29. Menu AI Details — Expanded

This section is important for AI reliability.

## Fields

### Aliases

Example:

```text
zinger
zinger burger
crispy burger
```

### Ingredients

Example:

```text
Chicken
Bun
Mayo
Lettuce
```

### Spice Level

Options:

```text
None
Mild
Medium
Hot
```

### Dietary Type

Examples:

```text
Vegetarian
Non-Vegetarian
Vegan
Halal
Other
```

### Serving Size

Example:

```text
1 Serving
2 People
4 People
```

### Preparation Time

Example:

```text
15–20 min
20–30 min
```

### Variants

Example:

```text
Regular — PKR 650
Large — PKR 850
```

### Add-ons

Example:

```text
Extra Cheese + PKR 100
Extra Patty + PKR 250
Jalapeños + PKR 70
```

Do not expose technical AI / RAG controls.

---

# 30. Category Management

Modal.

## Fields / Table

- Category Name
- Item Count
- Status
- Actions

Actions:

- Add Category
- Edit
- Delete
- Activate / Inactivate

Example categories:

- Burgers
- Pizza
- Biryani
- BBQ
- Beverages
- Desserts

---

# 31. CSV Import

Use a 4-step dialog.

## Step 1

```text
Download Template
```

## Step 2

```text
Upload CSV
```

## Step 3

```text
Preview & Validate
```

Show:

- total rows
- valid rows
- errors

## Step 4

```text
Import Complete
```

Show:

- imported count
- failed count

Buttons:

```text
View Menu Items
Close
```

CSV images use image URLs later.
Do not attempt embedded images inside CSV.

---

# 32. Salon Navigation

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

# 33. Salon Dashboard

## Business

```text
King's Barber Studio
Hyderabad, Sindh
```

## KPIs

- Bookings Today
- Revenue Today
- Customers Today
- Upcoming Bookings

## Cards

### Next Booking

Show:

- time
- customer
- service
- staff
- duration
- price

### Today's Schedule

Simple list.

### AI Activity

Examples:

- booking received from WhatsApp
- reminder sent
- suggested off-peak offer
- booking summary generated

---

# 34. Salon Bookings

Tabs:

```text
Today
Upcoming
Completed
Cancelled
```

Columns:

- Time
- Customer
- Service
- Staff
- Duration
- Price
- Status

Primary button:

```text
New Booking
```

Keep it a simple list/table.
Do not build advanced scheduling yet.

---

# 35. Salon Booking Detail

Show:

- Customer
- Phone
- Service
- Staff
- Date
- Time
- Duration
- Price
- Notes
- Booking ID
- Created At
- Status

Actions:

- Reschedule
- Cancel Booking
- Check In
- Complete

---

# 36. Salon Services

Columns:

- Service
- Duration
- Price
- Staff
- Status
- Actions

Example:

- Haircut
- Beard Trim
- Haircut + Beard
- Hair Color
- Hair Spa

Primary action:

```text
Add Service
```

---

# 37. Add / Edit Service

Fields:

- Service Name
- Description
- Price
- Duration
- Availability Days
- Assign Staff

Actions:

```text
Cancel
Save Service
```

---

# 38. Ecommerce Navigation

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

# 39. Ecommerce Dashboard

## KPI Cards

- Orders Today
- Revenue Today
- Customers Today
- Processing Orders

## Cards

- Sales Overview
- Order Status
- Recent Orders
- AI Activity

Use PKR.

Example business:

```text
UrbanCart
```

---

# 40. Ecommerce Orders

Use table view by default.

Statuses:

```text
New
Confirmed
Processing
Shipped
Delivered
Cancelled
```

Columns:

- Order ID
- Customer
- Status
- Payment
- Amount
- Date

Controls:

- Search
- Filters
- Export
- Create Order

---

# 41. Ecommerce Order Detail

Show:

### Customer

- name
- email
- phone

### Shipping Address

### Order Summary

- subtotal
- shipping
- discount
- total

### Products

- image
- product
- SKU
- price
- quantity
- total

### Payment & Shipping

- payment method
- transaction ID
- shipping method
- tracking number

---

# 42. Products List

Columns:

- Image
- Product
- SKU
- Category
- Price
- Stock
- Status
- Actions

Controls:

- Search
- Filters
- Import CSV
- Add Product

---

# 43. Add Product

Fields:

- Product Name
- Description
- Category
- Price
- Compare-at Price
- SKU
- Inventory
- Track Inventory
- Product Images
- Status

Optional AI details:

- aliases
- material
- sizes
- colors
- product facts
- FAQ notes

Do not add complex variants in the first visual version unless needed.

---

# 44. Clinic Navigation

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

# 45. Clinic Dashboard

Example business:

```text
Smile Dental
```

## KPIs

- Appointments Today
- Patients / Customers
- Completed Appointments
- Cancellation Rate

## Cards

- Upcoming Appointments
- AI Activity / At a Glance
- Setup progress optional

Do not build medical records.

---

# 46. Clinic Appointments

Tabs:

```text
Today
Upcoming
Completed
Cancelled
```

Columns:

- Time
- Patient
- Service
- Doctor / Staff
- Status
- Actions

Primary action:

```text
New Appointment
```

---

# 47. Clinic Appointment Detail

Show:

- Patient
- Phone
- Service
- Doctor / Staff
- Date
- Time
- Duration
- Location
- Notes
- Status

Actions:

- Reschedule
- Cancel Appointment
- Mark as Completed

---

# 48. Clinic Services

Columns:

- Service
- Duration
- Price
- Status
- Actions

Example:

- Consultation
- Cleaning
- Teeth Whitening
- Dental Filling
- Dental Checkup

Use PKR.

---

# 49. Agency Navigation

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

# 50. Agency Dashboard

## KPIs

- New Inquiries
- Customers
- Qualified Inquiries
- Closed Inquiries

## Main Card

Recent Inquiries

Columns:

- Business / Customer
- Requested Service
- Status
- Date

---

# 51. Agency Inquiries

Statuses:

```text
New
Contacted
Qualified
Closed
Lost
```

Columns:

- Inquiry
- Requested Service
- Status
- Date

Controls:

- Search
- Filter
- New Inquiry

Do not build a complex CRM pipeline.

---

# 52. Agency Inquiry Detail

Show:

### Conversation Summary

### Current Status

### Customer

- business name
- person name
- email
- phone
- location

### Requested Service

### Notes

### Actions

- Mark as Contacted
- Mark as Qualified
- Mark as Closed
- Mark as Lost

---

# 53. Agency Services

Columns:

- Service
- Description
- Price
- Status

Examples:

- Website Development
- Branding
- Social Media Management
- SEO Services
- Content Writing

---

# 54. Other — Generic Business Workspace

Use a generic service-business workspace.

Navigation:

```text
Home
Inquiries
Services
Customers
WhatsApp
Broadcast
Analytics
Knowledge
Settings
```

Dashboard:

- Inquiries
- Customers
- Active Services
- Revenue
- Recent Inquiries
- Top Services
- Quick Actions

Keep generic.

---

# 55. Universal WhatsApp Inbox

Route concept:

```text
Inbox
```

Desktop layout:

```text
┌──────────────────┬───────────────────────────┬──────────────────────┐
│ Conversations    │ Chat                     │ Customer Context     │
└──────────────────┴───────────────────────────┴──────────────────────┘
```

---

# 56. Inbox — Conversation List

Each row:

- avatar / initials
- customer name
- last message
- time
- unread count
- AI or human handling state

Filters:

```text
All
Unread
AI Handling
Human Handling
```

Search:

- name
- phone

---

# 57. Inbox — Chat Panel

Header:

- Customer name
- WhatsApp number
- AI Handling toggle
- Take Over Conversation button

Messages visually distinguish:

- Customer
- AI
- Human Staff

Use realistic mixed Roman Urdu messages.

Example:

```text
Customer:
bhai zinger?

AI:
Zinger Burger PKR 650 ka hai.

Customer:
2 krdo

AI:
2 Zinger Burgers add kar diye. Delivery chahiye ya pickup?

Customer:
delivery unit 7

AI:
Unit 7 delivery available hai. Delivery charge PKR 150 hai.
```

---

# 58. Human Takeover State

When AI is paused:

Show:

```text
AI Handling OFF
```

Prominent action state:

```text
You are now handling this conversation.
```

Provide:

```text
Return to AI
```

Do not make takeover ambiguous.

---

# 59. Customer Context Panel

Adapt by business type.

## Restaurant

- Orders
- Total Spent
- Last Order
- Active Order
- Address

## Ecommerce

- Orders
- Total Spent
- Last Product
- Delivery Address

## Salon

- Bookings
- Total Spent
- Last Service
- Preferred Staff
- Upcoming Booking

## Clinic

- Appointments
- Last Appointment
- Upcoming Appointment

## Agency

- Inquiries
- Requested Service
- Last Inquiry

Use the same panel structure.

---

# 60. Customers Screen

Universal table.

Columns:

- Customer
- Phone
- Email
- Total Value
- Activity
- Last Contact
- Tags
- Actions

Activity label adapts:

```text
Restaurant → 5 Orders
Salon → 8 Bookings
Clinic → 3 Appointments
Agency → 2 Inquiries
```

---

# 61. Customer Detail

Use a right-side Sheet or full page.

Show:

### Header

- Name
- Phone
- Tags
- Edit

### Summary Cards

- Total Spend / Value
- Total Activity
- Average Value
- Last Activity

### About

- email
- location
- joined
- customer since

### Timeline

Orders / Bookings / Appointments / Inquiries

### Recent Activity

Conversation + AI activity.

### Quick Actions

- Send WhatsApp
- Call
- View Conversation
- Create Order / Booking / Inquiry
- Add Note
- Block Customer

---

# 62. Broadcast Creation

## Page Title

```text
Create Broadcast
```

## Audience Options

- All Customers
- Active Customers
- Inactive Customers

## Message Composer

Textarea with variables.

Example:

```text
Hi {{customer_name}},

Weekend offer is live 🎉
Get free delivery on orders above PKR 1,500.

Thanks,
OrderPilot Team
```

## Preview

WhatsApp-style preview.

## Recipient Count

Show estimated recipients.

Primary button:

```text
Send Broadcast
```

---

# 63. Broadcast History

Show high-level stats:

- Total Broadcasts
- Messages Sent
- Delivered
- Replies

Tabs:

- All Broadcasts
- Scheduled
- Drafts

Table:

- Campaign
- Audience
- Recipients
- Delivered
- Replies
- Status
- Date

Keep it simple.

---

# 64. Knowledge Overview

Page title:

```text
Knowledge
```

Subtext:

```text
Teach OrderPilot what it should know about your business.
```

Cards:

- Business Information
- Files
- Website
- FAQs
- Products & Services
- Additional Instructions

Do not show:

- embeddings
- chunks
- vector database
- top-k
- temperature
- system prompt
- model name

---

# 65. Knowledge — Business Information

Fields can include:

- Business Description
- Opening Hours
- Address
- Delivery / Service Areas
- Contact Information
- Payment Methods
- Policies

Restaurant-specific:

- Delivery Charges
- Minimum Order
- Reservation Info

Salon:

- Walk-in Policy
- Late Arrival Policy

Ecommerce:

- Shipping Policy
- Return / Exchange Policy

Clinic:

- Appointment Policy

---

# 66. Knowledge — Files

Upload area.

Support visually:

- PDF
- DOCX
- TXT

Show:

- File Name
- Type
- Size
- Status
- Uploaded On
- Actions

Statuses:

```text
Ready
Processing
Failed
```

---

# 67. Knowledge — Website

Field:

```text
Website URL
```

Actions:

```text
Add Website
Sync
Resync
```

Show:

- URL
- status
- last synced

---

# 68. Knowledge — FAQs

CRUD table.

Columns:

- Question
- Answer
- Status
- Actions

Example:

```text
Question:
Do you deliver in Latifabad Unit 7?

Answer:
Yes. Delivery charge is PKR 150.
```

---

# 69. Knowledge — Additional Instructions

One short textarea.

Example placeholder:

```text
Keep replies short and friendly.
Use Roman Urdu when the customer writes in Roman Urdu.
Never promise an unavailable item.
```

Do not create a large technical prompt editor.

---

# 70. Basic Analytics

High-level only.

Filters:

```text
Today
7 Days
30 Days
```

No deep reporting.

---

# 71. Restaurant Analytics

KPIs:

- Orders
- Revenue
- Customers
- Average Order Value

Chart:

```text
Orders Over Time
```

List:

```text
Top Items
```

AI Metrics:

- AI Conversations
- AI Handled %
- Human Takeover %

---

# 72. Ecommerce Analytics

KPIs:

- Orders
- Revenue
- Customers
- Average Order Value

Chart:

- Orders Over Time

List:

- Top Products

AI Metrics:

- AI Conversations
- AI Handled %
- Human Takeover %

---

# 73. Salon Analytics

KPIs:

- Bookings
- Revenue
- Customers
- Completion Rate

Chart:

- Bookings Over Time

List:

- Top Services

AI Metrics:

- AI Conversations
- AI Handled %
- Human Takeover %

---

# 74. Clinic Analytics

KPIs:

- Appointments
- Customers
- Completed Appointments
- Cancellation Rate

Chart:

- Appointments Over Time

List:

- Top Services

AI Metrics:

- AI Conversations
- AI Handled %

---

# 75. Agency Analytics

KPIs:

- New Inquiries
- Customers
- Qualified Inquiries
- Closed Inquiries

Chart:

- Inquiries Over Time

List:

- Most Requested Services

AI Metrics:

- AI Conversations
- AI Handled %

---

# 76. Settings

Main sections:

- Business Profile
- WhatsApp
- AI Preferences
- Account

Do not add complex team permissions in MVP.

---

# 77. Settings — Business Profile

Fields:

- Business Name
- Phone
- WhatsApp Number
- Email
- Address
- City
- Description
- Hours

Category-specific simple fields can appear below.

---

# 78. Settings — WhatsApp

Show status:

```text
Connected
Not Connected
```

If disconnected:

```text
Connect WhatsApp
```

Do not expose Meta developer IDs or technical API setup.

Future UX can use Meta Embedded Signup.

---

# 79. Settings — AI Preferences

Keep simple.

## Reply Style

Options:

- Professional
- Friendly
- Casual
- Enthusiastic

## Response Length

Options:

- Short
- Balanced

Do not expose "Long" if it encourages over-talking in the MVP.

## Language

Checkboxes:

- English
- Urdu
- Roman Urdu

## AI Handling

Toggle:

```text
AI Active
```

## Human Handoff

Toggle:

```text
Allow Human Takeover
```

## Fallback Message

Short textarea.

Do not expose:
- model name
- temperature
- tokens
- technical tool settings

---

# 80. AI Reliability UX Principles

The frontend must support reliable AI behavior.

The product should visually distinguish between:

```text
Structured Business Data
```

and:

```text
Knowledge / RAG Sources
```

Structured business data includes:

- menu price
- product price
- item availability
- variants
- add-ons
- stock
- booking slots
- order status
- cart state
- totals

Knowledge includes:

- FAQs
- policies
- business description
- service explanations
- delivery information
- documents

The AI should not invent structured facts.

The frontend should make business truth easy to manage.

---

# 81. Sample Hyderabad Data

Use realistic demo data.

## Names

- Ahmed Raza
- Ali Khan
- Sara Ahmed
- Hamza
- Usman
- Areeba
- Kashif Ali
- Fatima Noor
- Arsalan Khan
- Muhammad Bilal

## Areas

- Latifabad Unit 7
- Latifabad Unit 8
- Latifabad Unit 9
- Qasimabad
- Saddar
- Autobahn Road
- Hyderabad, Sindh

## Currency

Always use:

```text
PKR
```

Example:

```text
PKR 1,450
PKR 950
PKR 28,450
```

## Phones

Use:

```text
+92 3XX XXXXXXX
```

Do not use +91 numbers.

---

# 82. Responsive Rules

Design desktop first.

Main target:

```text
1280px+
```

Also keep mobile feasibility in mind.

Mobile:

- sidebar becomes drawer
- inbox becomes stacked
- customer context opens in Sheet
- forms become one column
- Kanban can horizontally scroll
- tables can become stacked cards when needed

Do not create a separate visual identity for mobile.

---

# 83. Reusable Components

Stitch should visually establish reusable components.

Create consistent patterns for:

- Sidebar
- Topbar
- Page Header
- KPI Card
- Status Badge
- Table
- Search Input
- Filter Bar
- Detail Sheet
- Empty State
- File Upload
- Image Upload
- Tag Input
- Tabs
- Chart Card
- Conversation Row
- Chat Bubble
- Customer Context Panel
- Order Card
- Booking Row
- Product Row
- Service Row
- CSV Import Dialog
- Modal
- Confirmation Dialog

---

# 84. Empty States

Every major list should have a clean empty state.

## Orders

```text
No orders yet
New WhatsApp orders will appear here.
```

## Bookings

```text
No bookings yet
New WhatsApp bookings will appear here.
```

## Customers

```text
No customers yet
Customers are saved automatically when they interact with your business.
```

## Knowledge

```text
No knowledge added yet
Add business information, FAQs, or files so OrderPilot can answer accurately.
```

## Menu

```text
Your menu is empty
Add your first item or import a CSV.
```

---

# 85. Loading States

Use skeletons.

Do not show blank pages.

Use loading states for:

- dashboard cards
- tables
- conversation list
- messages
- detail sheets
- analytics

---

# 86. Error States

Use business-friendly language.

Bad:

```text
Fetch failed: 500
```

Good:

```text
We couldn't load your orders.
Try again.
```

---

# 87. Stitch Prompt Rule Per Screen

For every new screen, use this principle:

```text
Use the established OrderPilot design system.
Do not redesign the shell.
Do not invent new navigation.
Do not add unrelated features.
Use this MD as the functional source of truth.
Use the uploaded screen image only as a visual reference.
```

---

# 88. Recommended Stitch Build Sequence

Use this exact order.

```text
01 App Shell
02 Login
03 Signup
04 Forgot Password
05 Business Type
06 Business Information
07 Restaurant Onboarding
08 Workspace Ready

09 Restaurant Dashboard
10 Restaurant Orders Kanban
11 Restaurant Order Detail
12 Restaurant Orders Table
13 Restaurant Menu
14 Add Menu Item
15 AI Details
16 CSV Import

17 WhatsApp Inbox
18 Customer List
19 Customer Detail
20 Broadcast
21 Knowledge
22 Analytics
23 Settings

24 Salon Dashboard
25 Salon Bookings
26 Salon Booking Detail
27 Salon Services

28 Ecommerce Dashboard
29 Ecommerce Orders
30 Ecommerce Order Detail
31 Products
32 Add Product

33 Clinic Dashboard
34 Appointments
35 Appointment Detail
36 Clinic Services

37 Agency Dashboard
38 Inquiries
39 Inquiry Detail
40 Agency Services

41 Generic Other Workspace
```

Do not generate all screens in one prompt.

Generate one screen or one small screen group at a time.

---

# 89. Things Stitch Must Not Invent

Do not add:

- workflow builder
- visual automation canvas
- AI agent studio
- CRM pipelines
- vendor management
- POS
- kitchen display
- loyalty
- reviews system
- advanced inventory
- deep reporting
- project management
- invoices
- voice AI
- hospital EMR
- plugin marketplace
- multi-branch complexity
- role permission matrix
- enterprise settings

These are later-stage features.

---

# 90. Final Product Promise

Everything in the design should support this simple idea:

> When a customer messages a business on WhatsApp, OrderPilot helps the business respond quickly, convert that conversation into an order, booking, appointment, or inquiry, save the customer, and make that activity visible to the business owner.

---

# 91. Final Stitch Instruction Block

Paste this before creating any major screen:

```text
Use the established OrderPilot design system and the supplied OrderPilot logo.

Brand:
- Primary Green #16A34A
- Dark Navy #081D2A
- White/light background
- Modern Inter-style typography
- Rounded 12px cards
- Subtle borders and shadows
- Clean shadcn-like SaaS UI

OrderPilot is a multipurpose WhatsApp AI business platform for SMBs in Pakistan.

The attached image is a visual reference only.
This MD is the functional source of truth.

Do not add extra enterprise features.
Do not redesign the app shell.
Do not create a different theme for each business type.
Use PKR and Pakistani data.
Use Hyderabad/Sindh context where appropriate.
Keep the UX simple for business owners.
```

---

# 92. Definition of Done

The Stitch design is complete when:

- all screens use the same OrderPilot visual system
- logo usage is consistent
- business type changes the operational navigation
- restaurant keeps its Kanban order board
- menu includes structured optional AI fields
- salon uses bookings/services
- ecommerce uses products/orders
- clinic remains lightweight
- agency remains lightweight
- customers, inbox, broadcast, knowledge, analytics, and settings are reusable
- all data is Pakistan-localized
- PKR is used consistently
- +92 phone numbers are used
- no unnecessary CRM/enterprise features are present
- the design remains clear and easy for a Hyderabad business owner
- the screens are ready to guide React + TypeScript + shadcn/ui implementation later
