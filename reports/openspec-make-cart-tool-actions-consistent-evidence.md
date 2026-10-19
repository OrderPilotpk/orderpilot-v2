# Cart action reliability evidence

## Executed verification

- `php artisan test --filter="BotMultiItemOrderingPhase2Test|BotCartFactualIntegrityP0Test"` — 54 tests, 362 assertions passed.
- `php artisan test --filter=BotMultiItemOrderingPhase2Test` — 20 tests, 143 assertions passed.
- `php artisan test --filter="test_case_m1|test_case_m2|test_case_m3"` — 4 tests, 15 assertions passed.
- `php vendor/bin/phpunit --configuration phpunit.p0.docker.xml --filter=real_postgres_cart_action_receipts` — 1 PostgreSQL/Redis test, 11 assertions passed.
- `php vendor/bin/phpunit --configuration phpunit.p0.docker.xml` — 7 PostgreSQL/Redis integration tests, 54 assertions passed.
- `openspec.cmd validate make-cart-tool-actions-consistent --strict` — passed.
- `git diff --check` — passed.

## Database and queue assertions

The isolated Docker PostgreSQL test created two independently identified cart lines from one inbound message, then replayed the first action. It verified two persisted cart rows, quantity three, persisted subtotal and total `2880.00`, and two bounded action receipts. The Redis test used a unique, test-owned queue and cleaned only that queue's keys. The complete isolated suite also exercised real Redis worker execution, event claims, retry/recovery, and sequence fencing.

The normal feature regressions verified that a truthful cart response is grounded in committed state, while failed additions cannot be rendered as customer-visible successes.
