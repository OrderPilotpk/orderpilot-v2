# Part 3 screenshots (Menu)

Captured with Playwright (system Chrome) against mocked API responses, fixture restaurant "Burger Barn" (13 dishes in 4 categories,
3 add-ons, 2 deals; sizes priced on their own, deal savings = original price - deal price). No backend, Docker or staging was used.
Dish photos are generated placeholders.

- `menu-top-*`: the menu, all categories.
- `menu-category-*`: one category selected ("Karahi and BBQ").
- `menu-search-empty-*`: a search with no match.
- `menu-more-open-*`: the More menu (Categories, Add-ons, Import from CSV, Upload a menu flyer).
- `item-new-errors-*`: New dish with Save pressed and nothing filled.
- `item-edit-filled-*`, `item-edit-addons-*`: editing a dish with two sizes and two add-ons (top, then scrolled to Add-ons).
- `categories-*`: the category manager.
- `deals-*`: the Deals view.
- `menu-empty-*`: a restaurant with no dishes.
- `inbox-options-phone-390`: the phone conversation options menu with search and select moved into it.
- Suffix is the viewport width: 390 (phone) and 1440 (desktop). `metrics.json` has the measured counts per screen (when a sheet,
  dialog or menu is open, the page behind it is hidden from assistive technology, so the counts cover the overlay only).

The PNGs and `metrics.json` are kept out of git on purpose. Only this README is meant to be tracked.
