# OrderPilot Frontend — Backend Integration Contract & API Specification

> **Document Status**: FROZEN MVP CONTRACT  
> **Target System**: OrderPilot Multipurpose WhatsApp AI Business Engine  
> **Supported Business Verticals**: `restaurant`, `salon`, `ecommerce`, `clinic`, `agency`, `other`  
> **Date**: September 2026

---

## 1. Executive Summary & Architectural Overview

This document specifies the exact REST/JSON HTTP contracts expected by the OrderPilot frontend application (`orderpilot-frontend`). The frontend architecture is strictly decoupled from the persistence layer via:

$$\text{Page / View Component} \longrightarrow \text{TanStack Query Hook} \longrightarrow \text{Typed API Module} \longrightarrow \text{HTTP Client (Axios / Fetch)}$$

Replacing mock implementations with real backend services requires **zero JSX or component-level changes**, provided the backend satisfies the endpoints, payloads, query parameters, and status codes outlined in this specification.

### Global Request & Response Conventions

- **Base URL**: `/api/v1` (e.g. `https://api.orderpilot.pk/api/v1`)
- **Headers**:
  - `Content-Type: application/json`
  - `Authorization: Bearer <JWT_TOKEN>` (for all protected endpoints)
  - `X-Workspace-Id: <WORKSPACE_UUID>` (identifies the active tenant/business)
- **Standard Error Response Format**:
  ```json
  {
    "statusCode": 400,
    "error": "Bad Request",
    "message": "Validation failed: phone number must be a valid E.164 format",
    "details": [
      { "field": "phone", "issue": "Invalid format" }
    ],
    "timestamp": "2026-09-08T19:30:00.000Z"
  }
  ```

---

## 2. Mock-to-Backend Migration Map

The following mapping table provides a 1-to-1 operational translation between existing frontend API client functions and their corresponding production REST endpoints.

| Frontend Client Function | HTTP Method | Future Backend Endpoint | Request Payload | Response Type / Model |
|---|---|---|---|---|
| **Auth** | | | | |
| `authApi.login()` | `POST` | `/auth/login` | `{ email, password }` | `{ user: User, token: string }` |
| `authApi.signup()` | `POST` | `/auth/signup` | `{ fullName, email, password, phone }` | `{ user: User, token: string }` |
| `authApi.logout()` | `POST` | `/auth/logout` | None | `{ success: boolean }` |
| `authApi.forgotPassword()` | `POST` | `/auth/forgot-password` | `{ email }` | `{ message: string }` |
| `authApi.getCurrentUser()` | `GET` | `/auth/me` | None | `User` |
| **Workspace** | | | | |
| `workspaceApi.getWorkspace()` | `GET` | `/workspace` | Query: `workspaceId` | `Workspace` |
| `workspaceApi.updateWorkspace()` | `PATCH` | `/workspace` | `Partial<Workspace>` | `Workspace` |
| `workspaceApi.getSettings()` | `GET` | `/workspace/settings` | None | `WorkspaceSettings` |
| `workspaceApi.updateSettings()` | `PATCH` | `/workspace/settings` | `Partial<WorkspaceSettings>` | `WorkspaceSettings` |
| **Customers** | | | | |
| `customersApi.getCustomers()` | `GET` | `/customers` | Query: `search`, `tag`, `page`, `limit` | `Customer[]` or `{ data: Customer[], total: number }` |
| `customersApi.getCustomerById()` | `GET` | `/customers/:id` | None | `Customer` |
| `customersApi.updateCustomer()` | `PATCH` | `/customers/:id` | `Partial<Customer>` | `Customer` |
| **WhatsApp Inbox** | | | | |
| `conversationsApi.getConversations()` | `GET` | `/conversations` | Query: `status`, `tag`, `search` | `Conversation[]` |
| `conversationsApi.getConversationById()` | `GET` | `/conversations/:id` | None | `Conversation` |
| `conversationsApi.sendMessage()` | `POST` | `/conversations/:id/messages` | `{ content, sender: 'agent' }` | `ChatMessage` |
| `conversationsApi.toggleTakeover()` | `POST` | `/conversations/:id/takeover` | `{ takeover: boolean }` | `Conversation` |
| **Restaurant** | | | | |
| `ordersApi.getOrders()` | `GET` | `/restaurant/orders` | Query: `status`, `search`, `startDate`, `endDate` | `Order[]` |
| `ordersApi.updateStatus()` | `PATCH` | `/restaurant/orders/:id/status` | `{ status: OrderStatus }` | `Order` |
| `ordersApi.createOrder()` | `POST` | `/restaurant/orders` | `CreateOrderInput` | `Order` |
| `catalogApi.getMenuItems()` | `GET` | `/restaurant/menu` | Query: `categoryId`, `search` | `MenuItem[]` |
| `catalogApi.updateItem()` | `PATCH` | `/restaurant/menu/:id` | `Partial<MenuItem>` | `MenuItem` |
| `catalogApi.createItem()` | `POST` | `/restaurant/menu` | `Omit<MenuItem, 'id'>` | `MenuItem` |
| `catalogApi.deleteItem()` | `DELETE` | `/restaurant/menu/:id` | None | `{ success: boolean }` |
| **Salon** | | | | |
| `salonApi.getBookings()` | `GET` | `/salon/bookings` | Query: `status`, `date`, `staffId` | `SalonBooking[]` |
| `salonApi.updateBookingStatus()` | `PATCH` | `/salon/bookings/:id/status` | `{ status: SalonBookingStatus }` | `SalonBooking` |
| `salonApi.createBooking()` | `POST` | `/salon/bookings` | `Omit<SalonBooking, 'id' \| 'bookingNumber'>` | `SalonBooking` |
| `salonApi.getServices()` | `GET` | `/salon/services` | Query: `category`, `activeOnly` | `SalonService[]` |
| `salonApi.createService()` | `POST` | `/salon/services` | `Omit<SalonService, 'id'>` | `SalonService` |
| `salonApi.getStaff()` | `GET` | `/salon/staff` | None | `SalonStaff[]` |
| **Ecommerce** | | | | |
| `ecommerceApi.getOrders()` | `GET` | `/ecommerce/orders` | Query: `status`, `paymentStatus`, `search` | `EcommerceOrder[]` |
| `ecommerceApi.updateOrderStatus()` | `PATCH` | `/ecommerce/orders/:id/status` | `{ status: EcommerceOrderStatus }` | `EcommerceOrder` |
| `ecommerceApi.updatePaymentStatus()` | `PATCH` | `/ecommerce/orders/:id/payment` | `{ paymentStatus: PaymentStatus }` | `EcommerceOrder` |
| `ecommerceApi.getProducts()` | `GET` | `/ecommerce/products` | Query: `category`, `status` | `Product[]` |
| `ecommerceApi.getCategories()` | `GET` | `/ecommerce/categories` | None | `string[]` |
| `ecommerceApi.createProduct()` | `POST` | `/ecommerce/products` | `Omit<Product, 'id'>` | `Product` |
| `ecommerceApi.updateProduct()` | `PATCH` | `/ecommerce/products/:id` | `Partial<Product>` | `Product` |
| `ecommerceApi.deleteProduct()` | `DELETE` | `/ecommerce/products/:id` | None | `{ success: boolean }` |
| **Clinic** | | | | |
| `clinicApi.getAppointments()` | `GET` | `/clinic/appointments` | Query: `status`, `date`, `staffId` | `ClinicAppointment[]` |
| `clinicApi.updateAppointmentStatus()` | `PATCH` | `/clinic/appointments/:id/status` | `{ status: ClinicAppointmentStatus }` | `ClinicAppointment` |
| `clinicApi.createAppointment()` | `POST` | `/clinic/appointments` | `Omit<ClinicAppointment, 'id' \| 'appointmentNumber'>` | `ClinicAppointment` |
| `clinicApi.getServices()` | `GET` | `/clinic/services` | None | `ClinicService[]` |
| `clinicApi.getStaff()` | `GET` | `/clinic/staff` | None | `ClinicStaff[]` |
| **Inquiries (Agency & Other)** | | | | |
| `agencyApi.getInquiries()` / `otherApi.getInquiries()` | `GET` | `/inquiries` | Query: `vertical`, `status`, `serviceId` | `Inquiry[]` |
| `agencyApi.updateInquiryStatus()` / `otherApi...` | `PATCH` | `/inquiries/:id/status` | `{ status: InquiryStatus }` | `Inquiry` |
| `agencyApi.updateInquiryNotes()` / `otherApi...` | `PATCH` | `/inquiries/:id/notes` | `{ notes: string }` | `Inquiry` |
| `agencyApi.createInquiry()` / `otherApi...` | `POST` | `/inquiries` | `Omit<Inquiry, 'id' \| 'inquiryNumber' \| 'createdAt' \| 'lastContactDate'>` | `Inquiry` |
| `agencyApi.getServices()` / `otherApi.getServices()` | `GET` | `/services` | Query: `vertical`, `activeOnly` | `AgencyService[]` / `OtherService[]` |
| **Knowledge (Universal AI)** | | | | |
| `knowledgeApi.getFAQs()` | `GET` | `/knowledge/faqs` | None | `KnowledgeFAQ[]` |
| `knowledgeApi.createFAQ()` | `POST` | `/knowledge/faqs` | `Omit<KnowledgeFAQ, 'id'>` | `KnowledgeFAQ` |
| `knowledgeApi.deleteFAQ()` | `DELETE` | `/knowledge/faqs/:id` | None | `{ success: boolean }` |
| `knowledgeApi.getFiles()` | `GET` | `/knowledge/files` | None | `KnowledgeFile[]` |
| `knowledgeApi.uploadFile()` | `POST` | `/knowledge/files` | `FormData` (`file`) | `KnowledgeFile` |
| `knowledgeApi.syncWebsite()` | `POST` | `/knowledge/website-sync` | `{ url: string }` | `{ status: string, pagesScraped: number }` |
| **Broadcast (Universal Growth)** | | | | |
| `broadcastsApi.getCampaigns()` | `GET` | `/broadcasts` | None | `BroadcastCampaign[]` |
| `broadcastsApi.createCampaign()` | `POST` | `/broadcasts` | `Omit<BroadcastCampaign, 'id' \| 'createdAt'>` | `BroadcastCampaign` |
| **Analytics (Universal & Vertical)** | | | | |
| `*Api.getAnalytics()` | `GET` | `/analytics/:vertical` | Query: `timeframe` (`today` \| `7days` \| `30days`) | Vertical analytics payload |

---

## 3. Resource Group Specifications

### 3.1 Authentication & User Session

#### `POST /auth/login`
- **Request Body**:
  ```json
  {
    "email": "owner@burgerhousehyd.pk",
    "password": "SecurePassword123!"
  }
  ```
- **Response Shape (200 OK)**:
  ```json
  {
    "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...",
    "user": {
      "id": "usr_101",
      "name": "Muhammad Ali",
      "email": "owner@burgerhousehyd.pk",
      "role": "owner",
      "avatarUrl": "https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=100"
    }
  }
  ```

#### `GET /auth/me`
- **Headers**: `Authorization: Bearer <TOKEN>`
- **Response Shape (200 OK)**: Current authenticated `User` object.

---

### 3.2 Workspace & Multi-Tenant Business Profile

#### `GET /workspace`
- **Headers**: `Authorization: Bearer <TOKEN>`, `X-Workspace-Id: <ID>`
- **Response Shape (200 OK)**:
  ```json
  {
    "id": "ws_burger_house",
    "name": "Burger House Hyd",
    "vertical": "restaurant",
    "address": "Shop 14, Commercial Area, Latifabad Unit 7",
    "area": "Latifabad Unit 7",
    "city": "Hyderabad",
    "country": "Pakistan",
    "currency": "PKR",
    "timezone": "Asia/Karachi",
    "phone": "+92 300 1234567",
    "capabilities": [
      "orders",
      "menu",
      "customers",
      "inbox",
      "broadcast",
      "knowledge",
      "analytics"
    ]
  }
  ```

#### `PATCH /workspace`
- **Request Body**: Partial update of fields above.

---

### 3.3 Universal Customers

#### `GET /customers`
- **Query Parameters**:
  - `search`: string (filters by name, phone, area)
  - `tag`: string
  - `page`: integer (default `1`)
  - `limit`: integer (default `50`)
- **Response Shape (200 OK)**:
  ```json
  [
    {
      "id": "cust_1",
      "name": "Bilawal Memon",
      "phone": "+92 301 2345678",
      "area": "Qasimabad",
      "address": "House 42, Block B, Main Boulevard, Qasimabad",
      "totalSpent": 14250,
      "totalOrders": 8,
      "lastOrderDate": "2026-03-08",
      "isVip": true,
      "tags": ["Regular", "Beef Lover"],
      "notes": "Prefers evening delivery, extra napkins."
    }
  ]
  ```

---

### 3.4 WhatsApp Conversations & Live Inbox

#### `GET /conversations`
- **Query Parameters**: `status` (`all` | `unread` | `ai_handled` | `takeover`)
- **Response Shape (200 OK)**:
  ```json
  [
    {
      "id": "conv_1",
      "customerId": "cust_1",
      "customerName": "Bilawal Memon",
      "customerPhone": "+92 301 2345678",
      "area": "Qasimabad",
      "unreadCount": 0,
      "lastMessage": "Thanks. Delivery address confirm kar dein.",
      "lastMessageTime": "Just now",
      "isAiHandled": true,
      "isTakeoverActive": false,
      "tags": ["Order Inquiry", "VIP"],
      "recentOrderNumber": "#ORD-9021",
      "messages": [
        {
          "id": "m_1",
          "conversationId": "conv_1",
          "sender": "customer",
          "content": "AC thanda nhi kr raha",
          "timestamp": "02:10 PM",
          "status": "read"
        },
        {
          "id": "m_2",
          "conversationId": "conv_1",
          "sender": "ai",
          "senderName": "PrimeFix AI",
          "content": "Ji, AC repair service available hai. Split AC hai ya window AC?",
          "timestamp": "02:10 PM",
          "status": "read"
        }
      ]
    }
  ]
  ```

#### `POST /conversations/:id/takeover`
- **Request Body**:
  ```json
  {
    "takeover": true
  }
  ```
- **Behavior**: Pauses automated AI responses for this conversation; routes incoming messages directly to human dashboard agents.

---

### 3.5 Shared Inquiries (Agency & Other Verticals)

#### `GET /inquiries`
- **Query Parameters**:
  - `status`: `new` | `contacted` | `qualified` | `closed` | `lost`
  - `search`: string (matches customer, phone, inquiryNumber, serviceName)
  - `service`: string
- **Response Shape (200 OK)**:
  ```json
  [
    {
      "id": "inq_ot_1",
      "inquiryNumber": "INQ-OT-1",
      "customerId": "cust_1",
      "customerName": "Tariq Mehmood",
      "customerPhone": "+92 301 9876543",
      "customerEmail": "tariq.mehmood@gmail.com",
      "serviceId": "srv_ot_1",
      "serviceName": "AC Repair & Servicing",
      "messageSummary": "Split AC cooling fault, gas refill requested (Latifabad Unit 8)",
      "source": "whatsapp",
      "status": "new",
      "lastContactDate": "5 min ago",
      "createdAt": "2026-03-08 17:30",
      "notes": "Customer requested visit before 7 PM."
    }
  ]
  ```

#### `PATCH /inquiries/:id/status`
- **Request Body**:
  ```json
  {
    "status": "qualified"
  }
  ```
- **Allowed Transitions**:
  - `new` $\rightarrow$ `contacted`, `lost`
  - `contacted` $\rightarrow$ `qualified`, `lost`
  - `qualified` $\rightarrow$ `closed`, `lost`
  - `closed` $\rightarrow$ `new` (reopen)
  - `lost` $\rightarrow$ `new` (reopen)

---

### 3.6 Services Catalog (Salon, Clinic, Agency, Other)

#### `GET /services`
- **Response Shape (200 OK)**:
  ```json
  [
    {
      "id": "srv_ot_1",
      "name": "AC Repair & Servicing",
      "description": "Split and window air conditioner gas refilling, coil cleaning, and compressor diagnostics.",
      "startingPrice": 2500,
      "turnaroundTime": "Same Day",
      "faqNotes": "Includes pressure test and 1-month service check warranty.",
      "isActive": true
    }
  ]
  ```

---

### 3.7 Universal Knowledge Engine (AI Training Data)

#### `GET /knowledge/faqs`
- **Response Shape (200 OK)**:
  ```json
  [
    {
      "id": "faq_1",
      "question": "What are your delivery areas?",
      "answer": "We deliver across Hyderabad including Qasimabad, Latifabad Units 1 to 12, Autobahn Road, and Saddar.",
      "category": "Delivery & Coverage"
    }
  ]
  ```

#### `POST /knowledge/website-sync`
- **Request Body**:
  ```json
  {
    "url": "https://primefix.pk/services"
  }
  ```
- **Response Shape (200 OK)**:
  ```json
  {
    "status": "completed",
    "pagesScraped": 4,
    "chunksIndexed": 48
  }
  ```

---

### 3.8 Universal Broadcast Engine

#### `POST /broadcasts`
- **Request Body**:
  ```json
  {
    "name": "Weekend Special Deal",
    "messageText": "Salam {{customer_name}}! PrimeFix Services is offering 20% OFF on all AC servicing this weekend. Reply YES to book!",
    "targetAudience": "all",
    "recipientCount": 342,
    "status": "completed"
  }
  ```

---

### 3.9 Analytics Engine

#### `GET /analytics/:vertical?timeframe=today`
- **Response Shape (200 OK - Example for `other`)**:
  ```json
  {
    "timeframe": "today",
    "newInquiries": 8,
    "totalCustomers": 124,
    "openRequests": 14,
    "closedRequests": 19,
    "aiConversations": 52,
    "aiHandledPercent": 84,
    "humanTakeoverPercent": 16,
    "inquiriesTrend": [
      { "time": "10 AM", "count": 2 },
      { "time": "12 PM", "count": 4 },
      { "time": "02 PM", "count": 7 }
    ],
    "popularServices": [
      { "name": "AC Repair & Servicing", "count": 28 },
      { "name": "Refrigerator Repair", "count": 19 }
    ]
  }
  ```

---

## 4. Query Key Invalidation Hierarchy

When mutating state on the backend, the frontend TanStack Query cache relies on predictable query keys for optimistic updates and automatic cache refetching:

```
├── ["workspace"]
│    └── ["workspace-settings"]
├── ["customers"]
│    └── ["customer", id]
├── ["conversations"]
│    └── ["conversation", id]
├── ["restaurant"]
│    ├── ["orders"]
│    └── ["menu"]
├── ["salon"]
│    ├── ["bookings"]
│    └── ["services"]
├── ["ecommerce"]
│    ├── ["ecommerce-orders"]
│    ├── ["ecommerce-products"]
│    └── ["ecommerce-categories"]
├── ["clinic"]
│    ├── ["appointments"]
│    └── ["services"]
├── ["inquiries"]
│    ├── ["agency-inquiries"]
│    └── ["other-inquiries"]
├── ["services"]
│    ├── ["agency-services"]
│    └── ["other-services"]
├── ["knowledge-faqs"]
├── ["knowledge-files"]
├── ["broadcast-campaigns"]
└── ["analytics", vertical]
```

---

## 5. Security, Validation & Error Handling

1. **Client-Side Form Validation**: The frontend performs strict upfront schema validation using **Zod** and **React Hook Form**. The backend MUST replicate identical field constraints (e.g. valid phone formats, minimum string lengths, and numeric non-negativity).
2. **Rate Limiting (429 Too Many Requests)**:
   - Expected standard HTTP 429 response:
     ```json
     {
       "statusCode": 429,
       "error": "Too Many Requests",
       "message": "Broadcast limit reached. Try again in 60 minutes."
     }
     ```
3. **Idempotency**:
   - Create operations (`POST /restaurant/orders`, `POST /broadcasts`, `POST /inquiries`) support client-supplied idempotency headers `X-Idempotency-Key` to prevent duplicate submissions on flaky mobile connections.
