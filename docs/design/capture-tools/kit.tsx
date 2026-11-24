// TEMPORARY: a sheet of every shared primitive, to review the design system and the restaurant theme. Deleted after the screenshots.
import { useState } from "react"
import { createRoot } from "react-dom/client"

import "./index.css"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { buttonClasses } from "@/components/ui/button-classes"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { ChoiceGroup } from "@/components/ui/choice-group"
import { Field, Input } from "@/components/ui/input"
import { EmptyState, Notice } from "@/components/ui/notice"
import { Stepper } from "@/components/ui/stepper"
import { applyTheme, parseTheme } from "@/lib/theme"

const params = new URLSearchParams(window.location.search)
applyTheme(params.has("accent") || params.has("font") || params.has("corners") ? parseTheme({ accent: params.get("accent"), font: params.get("font"), corners: params.get("corners") }) : null)

function Kit() {
  const [size, setSize] = useState<string[]>(["m"])
  const [extras, setExtras] = useState<string[]>(["raita"])
  const [qty, setQty] = useState(2)
  return (
    <main className="mx-auto max-w-3xl space-y-6 p-4">
      <h1 className="text-2xl font-semibold">Primitives</h1>

      <Card>
        <CardHeader>
          <CardTitle>Buttons</CardTitle>
        </CardHeader>
        <CardContent className="flex flex-wrap gap-3">
          <Button>Add to cart</Button>
          <Button variant="secondary">View menu</Button>
          <Button variant="ghost">Cancel</Button>
          <Button variant="destructive">Remove</Button>
          <Button variant="link">Terms of service</Button>
          <Button disabled>Place order</Button>
          <a className={buttonClasses("default")} href="tel:0300">
            Call the restaurant
          </a>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Checkout fields</CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <Field help="Used only to call you about this order." label="Phone number" required>
            {(control) => <Input {...control} defaultValue="" inputMode="tel" placeholder="0300 1234567" />}
          </Field>
          <Field error="Enter an 11-digit mobile number, like 0300 1234567." label="Phone number (with an error)" required>
            {(control) => <Input {...control} defaultValue="123" inputMode="tel" />}
          </Field>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="space-y-6 pt-5">
          <ChoiceGroup hint="Pick one." legend="Choose a size" name="size" onChange={setSize} options={[{ value: "h", label: "Half", price: "Rs. 1,250" }, { value: "m", label: "Full", price: "Rs. 2,300" }, { value: "x", label: "Family (sold out)", price: "Rs. 4,000", disabled: true }]} required type="radio" value={size} />
          <ChoiceGroup hint="Optional. Pick up to 2." legend="Add extras" maxSelected={2} name="extras" onChange={setExtras} options={[{ value: "raita", label: "Raita", price: "+Rs. 80" }, { value: "salad", label: "Salad", price: "+Rs. 60" }, { value: "naan", label: "Extra naan", price: "+Rs. 60" }]} type="checkbox" value={extras} />
        </CardContent>
      </Card>

      <Card>
        <CardContent className="flex flex-wrap items-center justify-between gap-4 pt-5">
          <div>
            <p className="font-semibold">Chicken Karahi, Full</p>
            <p className="text-sm text-ink-muted">Rs. 2,300 each</p>
          </div>
          <Stepper label="Chicken Karahi" min={1} onChange={setQty} value={qty} />
          <p className="text-lg font-bold tabular-nums">Rs. {(2300 * qty).toLocaleString("en-PK")}</p>
        </CardContent>
      </Card>

      <div className="flex flex-wrap gap-2">
        <Badge>Half</Badge>
        <Badge tone="accent">Popular</Badge>
        <Badge tone="success">Open now</Badge>
        <Badge tone="warning">Closes in 20 minutes</Badge>
        <Badge tone="danger">Sold out</Badge>
      </div>

      <div className="space-y-3">
        <Notice title="Delivery fee is added after you enter your address.">Pick-up has no fee.</Notice>
        <Notice title="Order received" tone="success">We will confirm it shortly.</Notice>
        <Notice action={<Button size="default" variant="secondary">Review cart</Button>} title="A price changed since you opened the menu" tone="warning">Check your cart before you order.</Notice>
        <Notice title="We could not place your order" tone="danger">Your cart is saved. Check your connection and try again.</Notice>
      </div>

      <EmptyState action={<Button variant="secondary">Clear search</Button>} description="Try another word, or clear the search to see the whole menu." title="No dishes match “karai”" />
    </main>
  )
}

createRoot(document.getElementById("root")!).render(<Kit />)
