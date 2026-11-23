# Part 1 screenshots (Home and Orders)

Captured with Playwright (system Chrome) against mocked API responses, fixture restaurant "Burger Barn". No backend was used.

Re-taken in the Part 1b pass (mock orders now add up like the server's: subtotal + delivery fee - discount = total):

- `home-*`, `orders-board-*`, `order-sheet-*`
- `new-order-empty-*`, `new-order-errors-*` (Place order pressed with nothing filled), `new-order-filled-*`

From the first Part 1 run and not re-taken (their mock totals were wrong: a delivery order's total left out the fee):

- `orders-board-confirmed-390`, `orders-filters-open-*`, `orders-filter-active-*`, `orders-list-*`

Suffix is the viewport width: 390 (phone) and 1440 (desktop). `metrics.json` has the measured counts per re-taken screen.

The PNGs and `metrics.json` are kept out of git on purpose. Only this README is meant to be tracked.
