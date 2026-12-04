import { describe, expect, it } from "vitest"

import { addOnKindOf, suggestForCart } from "../features/storefront/mealSuggestions"

// The shape of a real restaurant menu (the categories of the test restaurant), with a few dishes in each.
const categories = [
  { id: "bbq", name: "BBQ & Karahi" },
  { id: "biryani", name: "Biryani & Rice" },
  { id: "burgers", name: "Burgers" },
  { id: "pizza", name: "Pizza" },
  { id: "rolls", name: "Rolls" },
  { id: "sides", name: "Sides & Fries" },
  { id: "breads", name: "Breads" },
  { id: "desserts", name: "Desserts" },
  { id: "drinks", name: "Beverages" },
]
const dish = (id: string, categoryId: string, name = id, variants?: unknown[]) => ({ id, categoryId, name, variants })
const products = [
  dish("tikka", "bbq", "Chicken Tikka"), dish("karahi", "bbq", "Chicken Karahi"), dish("seekh", "bbq", "Beef Seekh Kabab"),
  dish("pulao", "biryani", "Chicken Pulao"),
  dish("zinger", "burgers", "Crispy Zinger Fillet"), dish("beef-burger", "burgers", "Gourmet Beef Burger"),
  dish("margherita", "pizza", "Margherita", [{ id: "s" }, { id: "l" }]), dish("tikka-pizza", "pizza", "Chicken Tikka Pizza"),
  dish("paratha-roll", "rolls", "Chicken Tikka Paratha Roll"),
  dish("fries", "sides", "Masala Fries"), dish("coleslaw", "sides", "Coleslaw"),
  dish("naan", "breads", "Plain Naan"), dish("roti", "breads", "Roti"),
  dish("kheer", "desserts", "Kheer"),
  dish("cola", "drinks", "Cola"), dish("lassi", "drinks", "Sweet Lassi"),
]
const cart = (...ids: string[]) => new Set(ids)
const ids = (list: Array<{ id: string }>) => list.map((p) => p.id)

describe("complete your meal: what the cart is missing", () => {
  it("a karahi or BBQ cart is offered bread first, then a side and a drink", () => {
    expect(ids(suggestForCart(products, categories, cart("karahi", "seekh")))).toEqual(["naan", "fries", "cola"])
  })

  it("a burger cart is offered fries, a drink and a dessert, not bread", () => {
    expect(ids(suggestForCart(products, categories, cart("zinger")))).toEqual(["fries", "cola", "kheer"])
  })

  it("a pizza with Tikka in its name is still a pizza: no bread first", () => {
    expect(ids(suggestForCart(products, categories, cart("tikka-pizza")))).toEqual(["fries", "cola", "kheer"])
  })

  it("never offers a kind the cart already has", () => {
    expect(ids(suggestForCart(products, categories, cart("zinger", "cola")))).toEqual(["fries", "kheer", "naan"])
    expect(ids(suggestForCart(products, categories, cart("karahi", "naan", "fries")))).toEqual(["cola", "kheer"])
  })

  it("offers nothing when the meal is already complete", () => {
    expect(suggestForCart(products, categories, cart("karahi", "naan", "fries", "cola", "kheer"))).toEqual([])
  })

  it("offers one dish per kind, the first in menu order, never one already in the cart, and never one that needs a size", () => {
    expect(ids(suggestForCart(products, categories, cart("zinger", "fries")))).toEqual(["cola", "kheer", "naan"])
    expect(ids(suggestForCart(products, categories, cart("zinger"), 2))).toEqual(["fries", "cola"])
    const sizedDrinks = [dish("big-cola", "drinks", "Cola", [{ id: "1l" }]), ...products.filter((p) => p.categoryId !== "drinks")]
    expect(ids(suggestForCart(sizedDrinks, categories, cart("zinger")))).toEqual(["fries", "kheer", "naan"])
  })

  it("a cart with only a drink is offered main dishes from different categories", () => {
    expect(ids(suggestForCart(products, categories, cart("cola")))).toEqual(["tikka", "pulao", "zinger"])
  })

  it("a menu without any add-on category falls back to one dish from each category the cart has nothing from", () => {
    const mains = categories.filter((c) => ["bbq", "biryani", "burgers", "pizza"].includes(c.id))
    expect(ids(suggestForCart(products, mains, cart("karahi")))).toEqual(["pulao", "zinger", "tikka-pizza"])
  })

  it("an empty cart gets nothing", () => {
    expect(suggestForCart(products, categories, cart())).toEqual([])
  })
})

describe("what a category sells, from its name", () => {
  it("recognises drinks, bread, desserts and sides, and leaves main dishes alone", () => {
    expect(addOnKindOf("Beverages")).toBe("drink")
    expect(addOnKindOf("Cold Drinks")).toBe("drink")
    expect(addOnKindOf("Breads")).toBe("bread")
    expect(addOnKindOf("Naan & Roti")).toBe("bread")
    expect(addOnKindOf("Desserts")).toBe("dessert")
    expect(addOnKindOf("Sides & Fries")).toBe("side")
    for (const main of ["BBQ & Karahi", "Biryani & Rice", "Burgers", "Pizza", "Rolls", "Steaks", "Deals"]) expect(addOnKindOf(main), main).toBeNull()
  })
})
