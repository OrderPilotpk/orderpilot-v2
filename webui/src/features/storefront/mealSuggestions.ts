/**
 * "Complete your meal": what to offer a customer who already has something in the cart.
 *
 * A meal is a main dish plus what usually goes with it: bread with a karahi or BBQ, fries or a side with a burger, a drink, a dessert.
 * So we look at what the cart is MISSING and offer one dish for each missing kind, from the restaurant's own menu:
 *   - the kind of a dish comes from the NAME of its category (Beverages, Breads, Sides & Fries, Desserts ...);
 *   - a kind the cart already has is not offered again;
 *   - what goes first depends on the cart: bread first with karahi / BBQ / handi, fries or a side first otherwise;
 *   - within a kind, the first dish in menu order (the owner puts the best ones first) that has no size to choose (it can be added with
 *     one tap);
 *   - at most `limit` dishes, never a dish that is already in the cart.
 * When the cart has only add-ons (just a drink) it offers a main dish from a category the cart has nothing from. When the menu has no
 * add-on categories at all it offers one dish from each category the cart has nothing from, so the section is still of some use.
 * When the cart already has every kind, it offers nothing: the meal is complete.
 */
export interface SuggestableProduct {
  id: string
  categoryId: string
  name: string
  variants?: unknown[]
}

export interface SuggestableCategory {
  id: string
  name: string
}

export type AddOnKind = "side" | "bread" | "drink" | "dessert"

const KIND_PATTERNS: Array<[AddOnKind, RegExp]> = [
  ["drink", /beverage|drink|juice|shake|soda|lassi|chai|tea\b|coffee|mocktail|water/i],
  ["bread", /bread|naan|roti|paratha|kulcha/i],
  ["dessert", /dessert|sweet|ice.?cream|kheer|cake|halwa|kulfi|brownie/i],
  ["side", /\bside|fries|salad|raita|dip|sauce/i],
]

/** What a category sells, from its name: a drink, bread, dessert or side; null for a main dish category. */
export function addOnKindOf(categoryName: string): AddOnKind | null {
  for (const [kind, pattern] of KIND_PATTERNS) {
    if (pattern.test(categoryName)) return kind
  }

  return null
}

/** A karahi / BBQ style category: bread goes with it. Judged by the CATEGORY, so a "Chicken Tikka Pizza" is still a pizza. */
const DESI_MAIN = /karahi|bbq|barbe|handi|curry|nihari|korma|qorma|tandoor|kabab|kebab/i

export function suggestForCart<P extends SuggestableProduct>(
  products: P[],
  categories: SuggestableCategory[],
  cartProductIds: ReadonlySet<string>,
  limit = 3,
): P[] {
  if (cartProductIds.size === 0) return []

  const kindByCategory = new Map(categories.map((category) => [category.id, addOnKindOf(category.name)] as const))
  const categoryName = new Map(categories.map((category) => [category.id, category.name] as const))
  const inCart = products.filter((product) => cartProductIds.has(product.id))
  const cartKinds = new Set<AddOnKind>()
  let cartHasMain = false
  let cartHasDesiMain = false
  const cartMainCategories = new Set<string>()

  for (const product of inCart) {
    const kind = kindByCategory.get(product.categoryId) ?? null
    if (kind) {
      cartKinds.add(kind)
    } else {
      cartHasMain = true
      cartMainCategories.add(product.categoryId)
      if (DESI_MAIN.test(categoryName.get(product.categoryId) ?? "")) cartHasDesiMain = true
    }
  }

  const available = products.filter((product) => !cartProductIds.has(product.id) && !product.variants?.length)
  const firstOfKind = (kind: AddOnKind) => available.find((product) => kindByCategory.get(product.categoryId) === kind)
  const menuHasAddOns = categories.some((category) => addOnKindOf(category.name) !== null)

  // Only add-ons in the cart (a drink): offer a main dish from a category the cart has nothing from.
  if (!cartHasMain && menuHasAddOns) return onePerCategory(available, (product) => kindByCategory.get(product.categoryId) === null, cartMainCategories, limit)

  if (!menuHasAddOns) return onePerCategory(available, () => true, new Set(inCart.map((product) => product.categoryId)), limit)

  const order: AddOnKind[] = cartHasDesiMain ? ["bread", "side", "drink", "dessert"] : ["side", "drink", "dessert", "bread"]
  const picks: P[] = []
  for (const kind of order) {
    if (picks.length >= limit) break
    if (cartKinds.has(kind)) continue
    const pick = firstOfKind(kind)
    if (pick) picks.push(pick)
  }

  return picks
}

/** The first dish of each category (menu order) that passes `eligible`, skipping the categories in `skip`. */
function onePerCategory<P extends SuggestableProduct>(available: P[], eligible: (product: P) => boolean, skip: ReadonlySet<string>, limit: number): P[] {
  const seen = new Set(skip)
  const picks: P[] = []
  for (const product of available) {
    if (picks.length >= limit) break
    if (!eligible(product) || seen.has(product.categoryId)) continue
    seen.add(product.categoryId)
    picks.push(product)
  }

  return picks
}
