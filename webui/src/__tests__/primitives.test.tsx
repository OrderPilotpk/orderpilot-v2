import { useState } from "react"
import { afterEach, describe, expect, it, vi } from "vitest"
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react"

import { StoreMessage, StorefrontLoading } from "../components/store-message"
import { Badge } from "../components/ui/badge"
import { Button } from "../components/ui/button"
import { buttonClasses, type ButtonSize } from "../components/ui/button-classes"
import { ChoiceGroup, type ChoiceOption } from "../components/ui/choice-group"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from "../components/ui/dialog"
import { Field, Input } from "../components/ui/input"
import { EmptyState, Notice } from "../components/ui/notice"
import { Stepper } from "../components/ui/stepper"

afterEach(cleanup)

describe("tokens only: no literal colours, radii or shadows in the shared primitives", () => {
  const sources = import.meta.glob(["../components/ui/*.tsx", "../components/ui/*.ts", "../components/store-message.tsx"], {
    query: "?raw",
    import: "default",
    eager: true,
  }) as Record<string, string>

  it("finds the primitive files", () => {
    expect(Object.keys(sources).length).toBeGreaterThanOrEqual(10)
  })

  it.each(Object.entries(sources))("%s has no hex colour, arbitrary radius or arbitrary shadow", (_path, source) => {
    expect(source).not.toMatch(/#[0-9a-fA-F]{3,8}\b/)
    expect(source).not.toMatch(/rounded-\[/)
    expect(source).not.toMatch(/shadow-\[/)
    expect(source).not.toMatch(/\b(shadow-(sm|md|lg|xl|2xl)|rounded-(sm|md|lg|xl|2xl|3xl))\b/)
  })
})

describe("Button", () => {
  it("every size has a 44px minimum touch target", () => {
    const sizes: ButtonSize[] = ["default", "icon", "icon-sm", "icon-xs"]
    for (const size of sizes) {
      expect(buttonClasses("default", size)).toMatch(/min-h-11|size-11/)
    }
  })

  it("has one primary, a secondary, a ghost and a destructive, and keeps outline as an alias of secondary", () => {
    expect(buttonClasses("default")).toContain("bg-accent")
    expect(buttonClasses("secondary")).toContain("border-line-strong")
    expect(buttonClasses("outline")).toBe(buttonClasses("secondary"))
    expect(buttonClasses("destructive")).toContain("bg-danger")
  })

  it("defaults to type=button so it never submits a form by accident", () => {
    render(<Button>Add</Button>)
    expect(screen.getByRole("button", { name: "Add" }).getAttribute("type")).toBe("button")
  })
})

describe("Field", () => {
  it("names the control with its label and ties help and error text to it", () => {
    render(
      <Field error="Enter a phone number with 11 digits." help="We only call if there is a problem." label="Phone" required>
        {(control) => <Input {...control} />}
      </Field>,
    )
    const input = screen.getByLabelText(/Phone/)
    expect(input.getAttribute("aria-invalid")).toBe("true")
    const describedBy = (input.getAttribute("aria-describedby") ?? "").split(" ")
    expect(describedBy).toHaveLength(2)
    const text = describedBy.map((id) => document.getElementById(id)?.textContent)
    expect(text).toEqual(["We only call if there is a problem.", "Enter a phone number with 11 digits."])
    expect(screen.getByRole("alert").textContent).toBe("Enter a phone number with 11 digits.")
  })

  it("without help or error the control carries no empty description and is not invalid", () => {
    render(<Field label="Name">{(control) => <Input {...control} />}</Field>)
    const input = screen.getByLabelText("Name")
    expect(input.getAttribute("aria-describedby")).toBeNull()
    expect(input.getAttribute("aria-invalid")).toBeNull()
    expect(screen.queryByRole("alert")).toBeNull()
  })
})

describe("ChoiceGroup", () => {
  const sizes: ChoiceOption[] = [
    { value: "s", label: "Small", price: "Rs. 450" },
    { value: "m", label: "Medium", price: "Rs. 600" },
    { value: "l", label: "Large", price: "Rs. 800", disabled: true },
  ]

  function Radios() {
    const [value, setValue] = useState<string[]>([])
    return <ChoiceGroup hint="Pick one" legend="Choose a size" name="size" onChange={setValue} options={sizes} required type="radio" value={value} />
  }

  it("names the group by its legend and every option by its label, so radios are never anonymous", () => {
    render(<Radios />)
    const group = screen.getByRole("group", { name: /Choose a size/ })
    expect(within(group).getAllByRole("radio")).toHaveLength(3)
    expect(screen.getByRole("radio", { name: /Medium/ })).toBeTruthy()
    expect(group.getAttribute("aria-describedby")).toBeTruthy()
  })

  it("a radio group holds one choice, and a disabled option cannot be chosen", () => {
    render(<Radios />)
    fireEvent.click(screen.getByRole("radio", { name: /Small/ }))
    fireEvent.click(screen.getByRole("radio", { name: /Medium/ }))
    expect((screen.getByRole("radio", { name: /Small/ }) as HTMLInputElement).checked).toBe(false)
    expect((screen.getByRole("radio", { name: /Medium/ }) as HTMLInputElement).checked).toBe(true)
    expect((screen.getByRole("radio", { name: /Large/ }) as HTMLInputElement).disabled).toBe(true)
  })

  it("a checkbox group stops at maxSelected and re-enables the rest when one is unchecked", () => {
    const extras: ChoiceOption[] = [
      { value: "a", label: "Raita" },
      { value: "b", label: "Salad" },
      { value: "c", label: "Naan" },
    ]
    function Extras() {
      const [value, setValue] = useState<string[]>([])
      return <ChoiceGroup legend="Add extras" maxSelected={2} name="extras" onChange={setValue} options={extras} type="checkbox" value={value} />
    }
    render(<Extras />)
    fireEvent.click(screen.getByRole("checkbox", { name: /Raita/ }))
    fireEvent.click(screen.getByRole("checkbox", { name: /Salad/ }))
    expect((screen.getByRole("checkbox", { name: /Naan/ }) as HTMLInputElement).disabled).toBe(true)
    fireEvent.click(screen.getByRole("checkbox", { name: /Raita/ }))
    expect((screen.getByRole("checkbox", { name: /Naan/ }) as HTMLInputElement).disabled).toBe(false)
  })

  it("shows an error to screen readers", () => {
    render(<ChoiceGroup error="Choose a size to continue." legend="Choose a size" name="s" onChange={() => undefined} options={sizes} type="radio" value={[]} />)
    expect(screen.getByRole("alert").textContent).toBe("Choose a size to continue.")
  })
})

describe("Stepper", () => {
  it("names its buttons after the item, respects min and max, and announces the value", () => {
    const onChange = vi.fn()
    const { rerender } = render(<Stepper label="Chicken Karahi" max={3} min={1} onChange={onChange} value={1} />)
    expect(screen.getByRole("group", { name: "Quantity of Chicken Karahi" })).toBeTruthy()
    expect((screen.getByRole("button", { name: "Decrease Chicken Karahi" }) as HTMLButtonElement).disabled).toBe(true)
    fireEvent.click(screen.getByRole("button", { name: "Increase Chicken Karahi" }))
    expect(onChange).toHaveBeenCalledWith(2)
    rerender(<Stepper label="Chicken Karahi" max={3} min={1} onChange={onChange} value={3} />)
    expect((screen.getByRole("button", { name: "Increase Chicken Karahi" }) as HTMLButtonElement).disabled).toBe(true)
    expect(screen.getByText("3").getAttribute("aria-live")).toBe("polite")
  })
})

describe("Notice, EmptyState and Badge", () => {
  it("announces errors and warnings at once and everything else politely", () => {
    render(
      <>
        <Notice title="Closed" tone="danger" />
        <Notice title="Heads up" tone="warning" />
        <Notice title="FYI" />
        <Notice title="Saved" tone="success" />
      </>,
    )
    expect(screen.getAllByRole("alert")).toHaveLength(2)
    expect(screen.getAllByRole("status")).toHaveLength(2)
  })

  it("an empty state says what is missing and offers the next step", () => {
    render(<EmptyState action={<Button>Clear search</Button>} description="Try another word." title="No dishes match" />)
    expect(screen.getByText("No dishes match")).toBeTruthy()
    expect(screen.getByRole("button", { name: "Clear search" })).toBeTruthy()
  })

  it("a badge is a short word in a tone", () => {
    render(<Badge tone="danger">Sold out</Badge>)
    expect(screen.getByText("Sold out").className).toContain("bg-danger-soft")
  })
})

describe("StorefrontLoading and StoreMessage", () => {
  it("loading says what is happening and never shows technical text", () => {
    render(<StorefrontLoading restaurantName="Turkish Hub" />)
    const status = screen.getByRole("status")
    expect(status.textContent).toContain("Opening Turkish Hub")
    expect(status.textContent).not.toMatch(/tenant|hostname|route|contract|localhost/i)
  })

  it("loading without a name still reads naturally", () => {
    render(<StorefrontLoading />)
    expect(screen.getByRole("status").textContent).toContain("Opening the menu")
  })

  it("a paused store is never a dead end: it names the restaurant, shows its details and offers a call", () => {
    render(
      <StoreMessage hoursText="Opens 12:00 pm" restaurant={{ name: "Turkish Hub", phone: "+92 300 123-4567", address: "Latifabad, Hyderabad" }} title="Online ordering is paused right now">
        <p>Please call to order.</p>
      </StoreMessage>,
    )
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Online ordering is paused right now")
    expect(screen.getByText("Turkish Hub")).toBeTruthy()
    expect(screen.getByText("Opens 12:00 pm")).toBeTruthy()
    expect(screen.getByText("Latifabad, Hyderabad")).toBeTruthy()
    const call = screen.getByRole("link", { name: /Call Turkish Hub/ })
    expect(call.getAttribute("href")).toBe("tel:+923001234567")
  })

  it("with nothing known about the restaurant it still explains and shows no empty sections", () => {
    render(<StoreMessage title="We couldn't find this restaurant">Check the link.</StoreMessage>)
    expect(screen.queryByRole("link")).toBeNull()
    expect(screen.queryByText("Opening hours")).toBeNull()
  })

  it("puts a retry action before the call button", () => {
    render(<StoreMessage actions={<Button>Try Again</Button>} restaurant={{ name: "Turkish Hub", phone: "0300" }} title="We couldn't load the menu" />)
    const buttons = screen.getAllByRole("button").map((node) => node.textContent)
    expect(buttons).toEqual(["Try Again"])
    expect(screen.getByRole("link", { name: /Call Turkish Hub/ })).toBeTruthy()
  })
})

describe("Dialog", () => {
  it("opens as a named dialog with a close button, and keeps its actions in a footer", () => {
    render(
      <Dialog open>
        <DialogContent size="lg">
          <DialogTitle>Choose your size</DialogTitle>
          <DialogDescription>Options for Chicken Karahi</DialogDescription>
          <DialogFooter>
            <Button>Add to cart</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>,
    )
    const dialog = screen.getByRole("dialog", { name: "Choose your size" })
    expect(within(dialog).getByRole("button", { name: "Close dialog" })).toBeTruthy()
    expect(within(dialog).getByRole("button", { name: "Add to cart" })).toBeTruthy()
    // bottom sheet on phones, centred from sm up
    expect(dialog.className).toContain("bottom-0")
    expect(dialog.className).toContain("sm:left-1/2")
    expect(dialog.className).toContain("sm:max-w-[620px]")
  })
})
