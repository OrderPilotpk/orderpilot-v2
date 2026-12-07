import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react"

import App from "../App"
import { CustomerCheckoutPage } from "../features/storefront/customer-checkout-page"
import { CustomerOrderTrackingPage } from "../features/storefront/customer-order-tracking-page"
import { ensureCheckoutAttemptKey } from "../lib/checkoutAttempt"
import { methodPaymentLine, receiptFileError } from "../lib/paymentMethods"
import { saveOrderTracking } from "../lib/trackingStorage"
import type { StorefrontPaymentMethod } from "../lib/api"

vi.mock("../lib/tableSessionStorage", () => ({
  getTableSessionCredential: vi.fn(() => null),
  saveTableSessionCredential: vi.fn(),
  clearTableSessionCredential: vi.fn(),
}))

const items = [{ id: "i1", name: "Classic Burger", imageUrl: "", quantity: 1, unitPrice: 500 }]

const CASH: StorefrontPaymentMethod = { code: "cod", name: "Cash on Delivery" }
const JAZZ: StorefrontPaymentMethod = { code: "jazzcash", name: "JazzCash", account_title: "Burger Joint", account_number: "03001234567", requires_receipt: true }
const EASY: StorefrontPaymentMethod = { code: "easypaisa", name: "EasyPaisa", account_title: "Burger Joint EP", account_number: "03451234567", requires_receipt: true }
const BANK: StorefrontPaymentMethod = { code: "bank_transfer", name: "Bank Transfer", requires_receipt: true }
const ALL = [CASH, JAZZ, EASY, BANK]
const BANK_DETAILS = { bankName: "Meezan Bank", accountTitle: "Burger Joint Pvt", accountNumber: "0101-555", iban: "PK36MEZN0001010000555" }

function mockClipboard() {
  const writeText = vi.fn().mockResolvedValue(undefined)
  Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } })
  return writeText
}

describe("Checkout payment options", () => {
  afterEach(cleanup)

  it("cash only (or no list) looks like before: one Cash on Delivery option, no icons, no panel", () => {
    for (const methods of [undefined, [CASH]]) {
      cleanup()
      render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} paymentMethods={methods} />)
      const group = screen.getByRole("group", { name: "How will you pay?" })
      expect(within(group).getAllByRole("radio")).toHaveLength(1)
      expect(within(group).getByText("Cash on Delivery")).toBeTruthy()
      expect(within(group).getByText("Pay when your order arrives.")).toBeTruthy()
      expect(group.querySelector("svg")).toBeNull()
      expect(screen.queryByTestId("online-payment-panel")).toBeNull()
    }
  })

  it("lists every offered method as a card with an icon, cash first and selected", () => {
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} paymentMethods={ALL} />)
    const group = screen.getByRole("group", { name: "How will you pay?" })
    const radios = within(group).getAllByRole("radio") as HTMLInputElement[]
    expect(radios.map((radio) => radio.value)).toEqual(["cod", "jazzcash", "easypaisa", "bank_transfer"])
    expect(radios[0].checked).toBe(true)
    expect(within(group).getByText("Cash on Delivery")).toBeTruthy()
    expect(within(group).getByText("JazzCash")).toBeTruthy()
    expect(within(group).getByText("EasyPaisa")).toBeTruthy()
    expect(within(group).getByText("Bank Transfer")).toBeTruthy()
    expect(within(group).getByText("Pay from your JazzCash app, then send us a screenshot")).toBeTruthy()
    expect(group.querySelector(".lucide-banknote")).toBeTruthy()
    expect(group.querySelectorAll(".lucide-smartphone")).toHaveLength(2)
    expect(group.querySelector(".lucide-landmark")).toBeTruthy()
    expect(screen.queryByTestId("online-payment-panel")).toBeNull()
  })

  it("pickup names the cash option Pay at Pickup", () => {
    render(<CustomerCheckoutPage fulfillmentMode="pickup" items={items} paymentMethods={ALL} />)
    expect(screen.getByText("Pay at Pickup")).toBeTruthy()
    expect(screen.getByText("Pay at the restaurant counter.")).toBeTruthy()
  })

  it("defaults to the first offered method when cash is not offered", () => {
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} paymentMethods={[JAZZ, BANK]} />)
    const radios = screen.getAllByRole("radio") as HTMLInputElement[]
    expect(radios.map((radio) => radio.checked)).toEqual([true, false])
    expect(screen.getByTestId("online-payment-panel")).toBeTruthy()
  })

  it("dine-in and table add-on orders keep the single Pay at Table option", () => {
    render(<CustomerCheckoutPage isDineIn items={items} paymentMethods={ALL} tableNumber="7" />)
    expect(screen.getAllByRole("radio")).toHaveLength(1)
    expect(screen.getByText("Pay at Table")).toBeTruthy()
    expect(screen.queryByText("JazzCash")).toBeNull()
    cleanup()
    render(<CustomerCheckoutPage isDineIn isSupplementalOrder items={items} paymentMethods={ALL} tableNumber="7" />)
    expect(screen.queryAllByRole("radio")).toHaveLength(0)
    expect(screen.getByText("Pay at Table")).toBeTruthy()
  })

  it("a JazzCash choice shows the account, a copy button, the owner's note and what happens next", async () => {
    const writeText = mockClipboard()
    render(<CustomerCheckoutPage fulfillmentMode="delivery" items={items} paymentInstructions="Write your order number in the note." paymentMethods={ALL} />)
    fireEvent.click(screen.getByRole("radio", { name: /JazzCash/ }))
    const panel = screen.getByTestId("online-payment-panel")
    expect(within(panel).getByText("Burger Joint")).toBeTruthy()
    expect(within(panel).getByText("03001234567")).toBeTruthy()
    expect(within(panel).getByText("Write your order number in the note.")).toBeTruthy()
    expect(panel.textContent).toContain("After you place your order, you will upload a screenshot of your payment on the next page. The restaurant starts your order once it checks the payment.")
    fireEvent.click(within(panel).getByRole("button", { name: "Copy account number" }))
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("03001234567"))
    fireEvent.click(within(panel).getByRole("button", { name: "Copy account title" }))
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("Burger Joint"))
    expect(screen.getByTestId("summary-payment").textContent).toBe("Pay with JazzCash")
  })

  it("a bank transfer choice shows bank name, title, account number and IBAN with copy buttons", async () => {
    const writeText = mockClipboard()
    render(<CustomerCheckoutPage bankDetails={BANK_DETAILS} fulfillmentMode="pickup" items={items} paymentMethods={ALL} />)
    fireEvent.click(screen.getByRole("radio", { name: /Bank Transfer/ }))
    const panel = screen.getByTestId("online-payment-panel")
    for (const text of ["Meezan Bank", "Burger Joint Pvt", "0101-555", "PK36MEZN0001010000555"]) expect(within(panel).getByText(text)).toBeTruthy()
    fireEvent.click(within(panel).getByRole("button", { name: "Copy IBAN" }))
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("PK36MEZN0001010000555"))
    // the old receipt-at-checkout panel is gone
    expect(screen.queryByText(/Upload Receipt/i)).toBeNull()
    expect(screen.queryByLabelText(/Transfer receipt file/i)).toBeNull()
  })

  it("bank details come from the method itself when it carries them", () => {
    const bank = { ...BANK, bank_name: "HBL", account_title: "Method Title", account_number: "999-1", iban: "PK00HABB0000000999" }
    render(<CustomerCheckoutPage bankDetails={null} fulfillmentMode="pickup" items={items} paymentMethods={[CASH, bank]} />)
    fireEvent.click(screen.getByRole("radio", { name: /Bank Transfer/ }))
    const panel = screen.getByTestId("online-payment-panel")
    for (const text of ["HBL", "Method Title", "999-1", "PK00HABB0000000999"]) expect(within(panel).getByText(text)).toBeTruthy()
  })

  it("places the order with the chosen method code and no receipt field", () => {
    for (const code of ["cod", "jazzcash", "easypaisa", "bank_transfer"]) {
      cleanup()
      const onPlaceOrder = vi.fn()
      render(<CustomerCheckoutPage bankDetails={BANK_DETAILS} fulfillmentMode="pickup" items={items} onPlaceOrder={onPlaceOrder} paymentMethods={ALL} />)
      fireEvent.change(screen.getByLabelText(/full name/i), { target: { value: "Ali" } })
      fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
      fireEvent.click(screen.getByRole("radio", { name: new RegExp(`^${code === "cod" ? "Pay at Pickup" : code === "jazzcash" ? "JazzCash" : code === "easypaisa" ? "EasyPaisa" : "Bank Transfer"}`) }))
      fireEvent.click(screen.getByRole("button", { name: /Place Order • Rs\. 500/ }))
      expect(onPlaceOrder).toHaveBeenCalledTimes(1)
      const payload = onPlaceOrder.mock.calls[0][0]
      expect(payload.paymentMethod).toBe(code)
      expect("paymentReceipt" in payload).toBe(false)
    }
  })

  it("dine-in always sends cod even when online methods are in the list", () => {
    const onPlaceOrder = vi.fn()
    render(<CustomerCheckoutPage isDineIn items={items} onPlaceOrder={onPlaceOrder} paymentMethods={ALL} tableNumber="7" />)
    fireEvent.change(screen.getByPlaceholderText("Enter your name"), { target: { value: "Ali" } })
    fireEvent.change(screen.getByPlaceholderText("+92 300 1234567"), { target: { value: "03001234567" } })
    fireEvent.click(screen.getByRole("button", { name: /Place Order/ }))
    expect(onPlaceOrder).toHaveBeenCalledWith(expect.objectContaining({ paymentMethod: "cod" }))
  })
})

describe("Idempotency key per payment choice", () => {
  const base = { tableNumber: "web-storefront", tableToken: "", customerName: "Ali", customerPhone: "0300", items: [{ menu_item_id: "p1", quantity: 1 }] }

  it("a changed payment method is a new attempt, the same one is a replay", () => {
    const cash = ensureCheckoutAttemptKey({ fingerprint: null, idempotencyKey: null }, { ...base, paymentMethod: "cod" })
    expect(ensureCheckoutAttemptKey(cash, { ...base, paymentMethod: "cod" }).idempotencyKey).toBe(cash.idempotencyKey)
    const jazz = ensureCheckoutAttemptKey(cash, { ...base, paymentMethod: "jazzcash" })
    const easy = ensureCheckoutAttemptKey(jazz, { ...base, paymentMethod: "easypaisa" })
    const bank = ensureCheckoutAttemptKey(easy, { ...base, paymentMethod: "bank_transfer" })
    expect(new Set([cash, jazz, easy, bank].map((state) => state.idempotencyKey)).size).toBe(4)
  })
})

function jsonResponse(data: unknown, status = 200) {
  return new Response(JSON.stringify({ data }), { status, headers: { "Content-Type": "application/json" } })
}

const menu = {
  restaurant: {
    id: "r1", name: "Burger Joint", slug: "burger-joint", currencyLabel: "Rs.", isOpen: true,
    deliveryFee: 150, deliveryEnabled: true, takeawayEnabled: true, address: "x", phone: "0300", rating: 4.5,
    imageUrl: null, heroImageUrl: null, webOnlinePayments: true, paymentMethods: ALL, paymentInstructions: null, bankDetails: BANK_DETAILS,
  },
  categories: [{ id: "cat-1", name: "Burgers", itemCount: 1 }],
  products: [{ id: "prod-1", categoryId: "cat-1", name: "Classic Burger", description: "d", price: 500, imageUrl: null }],
  deals: [],
}

describe("Place order through the app", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })
  afterEach(cleanup)

  async function placeWith(label: RegExp) {
    let body: Record<string, unknown> | null = null
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
      const url = String(input)
      if (url.includes("/resolve")) return jsonResponse({ slug: "burger-joint" })
      if (url.includes("/delivery-quote")) return jsonResponse({ fee: 100, area: "Area", minimumOrder: null })
      if (url.includes("/web-orders")) {
        body = JSON.parse(String(init?.body))
        return jsonResponse({ id: "o1", orderNumber: "OP-1", status: "new", trackingToken: "tok" }, 201)
      }
      if (url.includes("/menu")) return jsonResponse(menu)
      return jsonResponse({})
    })
    window.history.pushState({}, "", "/")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.change(await screen.findByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByPlaceholderText("Street, Sector, Apartment/House No."), { target: { value: "House 1, Street 2" } })
    fireEvent.click(screen.getByRole("radio", { name: label }))
    await waitFor(() => expect((screen.getByRole("button", { name: /Place Order/i }) as HTMLButtonElement).disabled).toBe(false))
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
    await waitFor(() => expect(body).not.toBeNull())
    // the token is remembered where the tracking page reads it
    await waitFor(() => expect(window.location.pathname).toBe("/order/o1/track"))
    expect(window.localStorage.getItem("orderpilot:tracking:o1")).toContain("tok")
    return body as unknown as Record<string, unknown>
  }

  it.each([
    [/Cash on Delivery/, "cod"],
    [/JazzCash/, "jazzcash"],
    [/EasyPaisa/, "easypaisa"],
    [/Bank Transfer/, "bank_transfer"],
  ])("sends payment_method for %s and a key", async (label, code) => {
    const body = await placeWith(label)
    expect(body.payment_method).toBe(code)
    expect(typeof body.idempotency_key).toBe("string")
  })
})

describe("Tracking page payment states", () => {
  afterEach(cleanup)

  const instructions = { methodName: "JazzCash", accountTitle: "Burger Joint", accountNumber: "03001234567", instructions: "Add your order number." }
  const track = (props: Record<string, unknown> = {}) =>
    render(<CustomerOrderTrackingPage fulfillmentMode="delivery" items={items.map((item) => ({ ...item, unitPrice: 500 }))} orderId="#OP-9" paymentMethod="jazzcash" totalAmount={650} {...props} />)

  it("awaiting_receipt: a prominent upload card with the account details and copy buttons", async () => {
    const writeText = mockClipboard()
    track({ paymentStatus: "awaiting_receipt", paymentInstructions: instructions, onUploadReceipt: vi.fn() })
    const card = screen.getByRole("region", { name: "Send your payment screenshot" })
    expect(within(card).getByRole("heading", { name: "Send your payment screenshot" })).toBeTruthy()
    expect(within(card).getByText("03001234567")).toBeTruthy()
    expect(within(card).getByText("Add your order number.")).toBeTruthy()
    expect(within(card).getByRole("button", { name: "Choose screenshot" })).toBeTruthy()
    fireEvent.click(within(card).getByRole("button", { name: "Copy account number" }))
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("03001234567"))
    const payment = screen.getByRole("region", { name: "Payment" })
    expect(payment.textContent).toContain("Pay with JazzCash")
    expect(payment.textContent).toContain("Waiting for your screenshot")
  })

  it("verification_pending: says it is being checked and has no upload form", () => {
    track({ paymentStatus: "verification_pending", paymentInstructions: null, onUploadReceipt: vi.fn() })
    expect(screen.getByText("We got your screenshot. The restaurant is checking your payment.")).toBeTruthy()
    expect(screen.queryByRole("button", { name: "Choose screenshot" })).toBeNull()
    expect(screen.queryByTestId("payment-upload-card")).toBeNull()
  })

  it("paid: Payment confirmed, nothing to upload", () => {
    track({ paymentStatus: "paid", onUploadReceipt: vi.fn() })
    expect(within(screen.getByRole("region", { name: "Payment" })).getByText("Payment confirmed")).toBeTruthy()
    expect(screen.queryByTestId("payment-upload-card")).toBeNull()
    expect(screen.queryByRole("button", { name: "Choose screenshot" })).toBeNull()
  })

  it("rejected: says so, shows the reason and offers a new screenshot", () => {
    track({ paymentStatus: "rejected", paymentRejectionReason: "The amount does not match.", paymentInstructions: instructions, onUploadReceipt: vi.fn() })
    expect(screen.getByText("The restaurant could not confirm this payment")).toBeTruthy()
    expect(screen.getByTestId("payment-rejection-reason").textContent).toBe("The amount does not match.")
    expect(screen.getByRole("heading", { name: "Send a new screenshot" })).toBeTruthy()
    expect(screen.getByRole("button", { name: "Choose screenshot" })).toBeTruthy()
  })

  it("without payment instructions (method switched off) there is no upload form, only the status text", () => {
    track({ paymentStatus: "awaiting_receipt", paymentInstructions: null, onUploadReceipt: vi.fn() })
    expect(screen.queryByTestId("payment-upload-card")).toBeNull()
    expect(screen.queryByRole("button", { name: "Choose screenshot" })).toBeNull()
    expect(screen.getByRole("region", { name: "Payment" }).textContent).toContain("Waiting for your screenshot")
    cleanup()
    track({ paymentStatus: "rejected", paymentRejectionReason: "Wrong amount.", paymentInstructions: null, onUploadReceipt: vi.fn() })
    expect(screen.getByTestId("payment-rejection-reason").textContent).toBe("Wrong amount.")
    expect(screen.queryByRole("button", { name: "Choose screenshot" })).toBeNull()
  })

  it("rejected without a reason still reads well", () => {
    track({ paymentStatus: "rejected", paymentRejectionReason: null, onUploadReceipt: vi.fn() })
    expect(screen.getByText("The restaurant could not confirm this payment")).toBeTruthy()
    expect(screen.queryByTestId("payment-rejection-reason")).toBeNull()
  })

  it("cash orders (any status) and dine-in orders show nothing new", () => {
    for (const status of ["pending", "awaiting_receipt", "paid"]) {
      cleanup()
      render(<CustomerOrderTrackingPage fulfillmentMode="pickup" items={items} orderId="#OP-9" onUploadReceipt={vi.fn()} paymentMethod="cod" paymentStatus={status} />)
      expect(screen.queryByTestId("payment-upload-card")).toBeNull()
      expect(screen.queryByTestId("payment-checking-card")).toBeNull()
    }
    cleanup()
    render(<CustomerOrderTrackingPage isDineIn items={items} onUploadReceipt={vi.fn()} paymentMethod="jazzcash" paymentStatus="awaiting_receipt" tableNumber="4" />)
    expect(screen.queryByTestId("payment-upload-card")).toBeNull()
  })

  it("names the method in the payment line", () => {
    expect(methodPaymentLine("jazzcash", "delivery")).toBe("Pay with JazzCash")
    expect(methodPaymentLine("easypaisa", "pickup")).toBe("Pay with EasyPaisa")
    expect(methodPaymentLine("bank_transfer", "delivery")).toBe("Pay with Bank Transfer")
    expect(methodPaymentLine("cod", "delivery")).toBe("Cash on delivery")
    expect(methodPaymentLine("cod", "pickup")).toBe("Pay at pickup")
  })
})

describe("Receipt upload", () => {
  afterEach(cleanup)

  const file = (name: string, type: string, size = 1000) => {
    const created = new File(["x"], name, { type })
    Object.defineProperty(created, "size", { value: size })
    return created
  }
  const pickFile = (selected: File) => {
    const input = screen.getByLabelText("Payment screenshot file") as HTMLInputElement
    fireEvent.change(input, { target: { files: [selected] } })
  }
  const awaiting = (onUploadReceipt: (file: File) => Promise<void>) =>
    render(<CustomerOrderTrackingPage fulfillmentMode="delivery" items={items} onUploadReceipt={onUploadReceipt} orderId="#OP-9" paymentInstructions={{ methodName: "EasyPaisa", accountTitle: "Burger Joint", accountNumber: "03451234567" }} paymentMethod="easypaisa" paymentStatus="awaiting_receipt" />)

  it("checks type and size before anything is sent", () => {
    expect(receiptFileError({ type: "image/png", size: 5 * 1024 * 1024 })).toBeNull()
    expect(receiptFileError({ type: "image/gif", size: 10 })).toMatch(/JPG, PNG, WebP or PDF/)
    expect(receiptFileError({ type: "image/png", size: 5 * 1024 * 1024 + 1 })).toMatch(/5 MB/)
    const upload = vi.fn().mockResolvedValue(undefined)
    awaiting(upload)
    pickFile(file("notes.txt", "text/plain"))
    expect(screen.getByRole("alert").textContent).toMatch(/JPG, PNG, WebP or PDF/)
    pickFile(file("big.png", "image/png", 6 * 1024 * 1024))
    expect(screen.getByRole("alert").textContent).toMatch(/5 MB/)
    expect(screen.queryByRole("button", { name: "Upload" })).toBeNull()
    expect(upload).not.toHaveBeenCalled()
  })

  it("shows the chosen file, then uploads it with a disabled state while sending", async () => {
    let finish: () => void = () => undefined
    const upload = vi.fn(() => new Promise<void>((resolve) => { finish = resolve }))
    awaiting(upload)
    const shot = file("payment.png", "image/png", 250 * 1024)
    pickFile(shot)
    expect(screen.getByTestId("receipt-file-name").textContent).toBe("payment.png")
    expect(screen.getByText("250 KB")).toBeTruthy()
    fireEvent.click(screen.getByRole("button", { name: "Upload" }))
    await waitFor(() => expect((screen.getByRole("button", { name: /Uploading/ }) as HTMLButtonElement).disabled).toBe(true))
    expect(upload).toHaveBeenCalledWith(shot)
    await act(async () => finish())
  })

  it("accepts a dropped file", () => {
    awaiting(vi.fn().mockResolvedValue(undefined))
    const shot = file("slip.pdf", "application/pdf")
    fireEvent.drop(screen.getByTestId("receipt-dropzone"), { dataTransfer: { files: [shot] } })
    expect(screen.getByTestId("receipt-file-name").textContent).toBe("slip.pdf")
  })

  it("shows the API's plain message when the upload fails and keeps the file for another try", async () => {
    const upload = vi.fn().mockRejectedValue(new Error("This order has already been paid."))
    awaiting(upload)
    pickFile(file("payment.jpg", "image/jpeg"))
    fireEvent.click(screen.getByRole("button", { name: "Upload" }))
    await waitFor(() => expect(screen.getByRole("alert").textContent).toBe("This order has already been paid."))
    expect(screen.getByRole("button", { name: "Upload" })).toBeTruthy()
  })
})

describe("Tracking route and upload through the app", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })
  afterEach(cleanup)

  it("a returning customer sees the upload card, the upload sends the token header and the status refreshes", async () => {
    saveOrderTracking("burger-joint", "o1", "tok-123")
    let paymentStatus = "awaiting_receipt"
    let uploadInit: RequestInit | undefined
    let uploadUrl = ""
    const order = () => ({
      id: "o1", orderNumber: "OP-1", status: "new", fulfillmentType: "delivery", paymentMethod: "jazzcash", paymentStatus,
      paymentRejectionReason: null,
      paymentInstructions: paymentStatus === "awaiting_receipt" ? { methodName: "JazzCash", accountTitle: "Burger Joint", accountNumber: "03001234567" } : null,
      tableNumber: "", items: [{ name: "Classic Burger", quantity: 1, unitPrice: 500, lineTotal: 500, addOns: [] }],
      subtotal: 500, deliveryFee: 100, total: 600, placedAt: new Date().toISOString(), createdAt: new Date().toISOString(),
    })
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
      const url = String(input)
      if (url.includes("/resolve")) return jsonResponse({ slug: "burger-joint" })
      if (url.includes("/payment-receipt")) {
        uploadUrl = url
        uploadInit = init
        paymentStatus = "verification_pending"
        return jsonResponse({ paymentStatus: "verification_pending" })
      }
      if (url.includes("/orders/o1/status")) return jsonResponse(order())
      if (url.includes("/menu")) return jsonResponse(menu)
      return jsonResponse({})
    })
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)
    const card = await screen.findByRole("region", { name: "Send your payment screenshot" })
    expect(within(card).getByText("03001234567")).toBeTruthy()

    const shot = new File(["x"], "payment.png", { type: "image/png" })
    fireEvent.change(screen.getByLabelText("Payment screenshot file"), { target: { files: [shot] } })
    fireEvent.click(screen.getByRole("button", { name: "Upload" }))

    await waitFor(() => expect(screen.getByText("We got your screenshot. The restaurant is checking your payment.")).toBeTruthy())
    expect(uploadUrl).toContain("/orders/o1/payment-receipt")
    expect(uploadInit?.method).toBe("POST")
    expect((uploadInit?.headers as Record<string, string>)["X-Order-Tracking-Token"]).toBe("tok-123")
    expect((uploadInit?.body as FormData).get("receipt")).toBeInstanceOf(File)
    expect(screen.queryByTestId("payment-upload-card")).toBeNull()
  })
})

describe("Contract errors", () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    window.localStorage.clear()
    window.sessionStorage.clear()
  })
  afterEach(cleanup)

  it("PAYMENT_METHOD_INVALID shows the message, reloads the menu and lets the customer choose again", async () => {
    const alertSpy = vi.spyOn(window, "alert").mockImplementation(() => undefined)
    let menuCalls = 0
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      if (url.includes("/resolve")) return jsonResponse({ slug: "burger-joint" })
      if (url.includes("/delivery-quote")) return jsonResponse({ fee: 100, area: "Area", minimumOrder: null })
      if (url.includes("/web-orders")) {
        return new Response(JSON.stringify({ error: { code: "PAYMENT_METHOD_INVALID", message: "JazzCash is not available right now." } }), { status: 422, headers: { "Content-Type": "application/json" } })
      }
      if (url.includes("/menu")) {
        menuCalls++
        return jsonResponse(menuCalls > 1 ? { ...menu, restaurant: { ...menu.restaurant, paymentMethods: [CASH] } } : menu)
      }
      return jsonResponse({})
    })
    window.history.pushState({}, "", "/")
    render(<App />)
    fireEvent.click(await screen.findByLabelText("Add Classic Burger to cart"))
    fireEvent.click(await screen.findByRole("button", { name: "Done" }))
    fireEvent.click(await screen.findByRole("button", { name: /Proceed to Checkout/i }))
    fireEvent.change(await screen.findByLabelText(/full name/i), { target: { value: "Ali" } })
    fireEvent.change(screen.getByLabelText(/phone/i), { target: { value: "03001234567" } })
    fireEvent.change(screen.getByPlaceholderText("Street, Sector, Apartment/House No."), { target: { value: "House 1, Street 2" } })
    fireEvent.click(screen.getByRole("radio", { name: /JazzCash/ }))
    await waitFor(() => expect((screen.getByRole("button", { name: /Place Order/i }) as HTMLButtonElement).disabled).toBe(false))
    fireEvent.click(screen.getByRole("button", { name: /Place Order/i }))
    expect((await screen.findByTestId("order-error")).textContent).toContain("JazzCash is not available right now.")
    expect(alertSpy).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.getAllByRole("radio")).toHaveLength(1))
    expect(window.location.pathname).toBe("/checkout")
  })

  it("a 429 on the screenshot upload shows a friendly sentence, not the raw server text", async () => {
    saveOrderTracking("burger-joint", "o1", "tok")
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      if (url.includes("/resolve")) return jsonResponse({ slug: "burger-joint" })
      if (url.includes("/payment-receipt")) {
        return new Response(JSON.stringify({ message: "Too Many Attempts." }), { status: 429, headers: { "Content-Type": "application/json" } })
      }
      if (url.includes("/orders/o1/status")) {
        return jsonResponse({
          id: "o1", orderNumber: "OP-1", status: "new", fulfillmentType: "delivery", paymentMethod: "jazzcash", paymentStatus: "awaiting_receipt",
          paymentInstructions: { methodName: "JazzCash", accountTitle: null, accountNumber: "0300" },
          tableNumber: "", items: [], subtotal: 500, deliveryFee: 100, total: 600, placedAt: new Date().toISOString(), createdAt: new Date().toISOString(),
        })
      }
      if (url.includes("/menu")) return jsonResponse(menu)
      return jsonResponse({})
    })
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)
    await screen.findByRole("region", { name: "Send your payment screenshot" })
    fireEvent.change(screen.getByLabelText("Payment screenshot file"), { target: { files: [new File(["x"], "p.png", { type: "image/png" })] } })
    fireEvent.click(screen.getByRole("button", { name: "Upload" }))
    expect(await screen.findByText("Too many tries in a row. Please wait a minute and send the screenshot again.")).toBeTruthy()
    expect(screen.queryByText("Too Many Attempts.")).toBeNull()
  })

  it("RECEIPT_ALREADY_SUBMITTED shows the message and refreshes the status", async () => {
    saveOrderTracking("burger-joint", "o1", "tok")
    let paymentStatus = "awaiting_receipt"
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input)
      if (url.includes("/resolve")) return jsonResponse({ slug: "burger-joint" })
      if (url.includes("/payment-receipt")) {
        paymentStatus = "verification_pending"
        return new Response(JSON.stringify({ error: { code: "RECEIPT_ALREADY_SUBMITTED", message: "Your screenshot is already being checked." } }), { status: 422, headers: { "Content-Type": "application/json" } })
      }
      if (url.includes("/orders/o1/status")) {
        return jsonResponse({
          id: "o1", orderNumber: "OP-1", status: "new", fulfillmentType: "delivery", paymentMethod: "jazzcash", paymentStatus,
          paymentInstructions: paymentStatus === "awaiting_receipt" ? { methodName: "JazzCash", accountTitle: null, accountNumber: "0300" } : null,
          tableNumber: "", items: [], subtotal: 500, deliveryFee: 100, total: 600, placedAt: new Date().toISOString(), createdAt: new Date().toISOString(),
        })
      }
      if (url.includes("/menu")) return jsonResponse(menu)
      return jsonResponse({})
    })
    window.history.pushState({}, "", "/order/o1/track")
    render(<App />)
    await screen.findByRole("region", { name: "Send your payment screenshot" })
    fireEvent.change(screen.getByLabelText("Payment screenshot file"), { target: { files: [new File(["x"], "p.png", { type: "image/png" })] } })
    fireEvent.click(screen.getByRole("button", { name: "Upload" }))
    await waitFor(() => expect(screen.getByText("We got your screenshot. The restaurant is checking your payment.")).toBeTruthy())
  })
})
