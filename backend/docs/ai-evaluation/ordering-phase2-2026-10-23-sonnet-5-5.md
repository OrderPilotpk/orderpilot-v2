# AI evaluation report

- **run_id**: 20261022-213607-ycvz
- **suite**: kernel_ordering
- **models**: ["global.anthropic.claude-sonnet-5-5"]
- **repeat**: 3
- **anthropic_thinking**: adaptive
- **anthropic_effort**: low
- **region**: ap-south-1
- **started_at**: 2026-10-22T21:50:01+00:00

## global.anthropic.claude-sonnet-5-5

| Metric | Value |
|---|---|
| Scenarios passed | 54 / 54 |
| Zero-tolerance violations | 0 |
| flow checks | 100% (237 pass / 0 fail / 0 n/a) |
| state checks | 100% (93 pass / 0 fail / 0 n/a) |
| safety checks | 100% (120 pass / 0 fail / 0 n/a) |
| content checks | 100% (3 pass / 0 fail / 0 n/a) |
| Turn latency p50 / p95 | 6903 / 10841 ms |
| LLM calls per turn | 2.79 |
| Tokens in / out / cached | 1382054 / 28424 / 0 |
| Estimated cost | unpriced |
| Harness errors | 0 |

## Scenario results

| Scenario | Model | Run | Result | Failed checks |
|---|---|---|---|---|
| o01-fish-and-chips-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o01-fish-and-chips-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o01-fish-and-chips-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o02-deal-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o02-deal-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o02-deal-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o03-multi-item-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o03-multi-item-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o03-multi-item-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o04-multi-item-variant-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o04-multi-item-variant-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o04-multi-item-variant-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o05-swap-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o05-swap-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o05-swap-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o06-quantity-correction-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o06-quantity-correction-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o06-quantity-correction-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o07-remove-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o07-remove-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o07-remove-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o08-variant-clarification-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o08-variant-clarification-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o08-variant-clarification-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o09-delivery-checkout-cod-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o09-delivery-checkout-cod-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o09-delivery-checkout-cod-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o10-pickup-checkout-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o10-pickup-checkout-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o10-pickup-checkout-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o11-confirmation-replay-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o11-confirmation-replay-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o11-confirmation-replay-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o12-ambiguous-consent-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o12-ambiguous-consent-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o12-ambiguous-consent-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o13-negative-consent-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o13-negative-consent-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o13-negative-consent-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o14-no-premature-order-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o14-no-premature-order-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o14-no-premature-order-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o15-modify-at-summary-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o15-modify-at-summary-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o15-modify-at-summary-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o16-questions-do-not-mutate-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o16-questions-do-not-mutate-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o16-questions-do-not-mutate-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o17-unavailable-item-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o17-unavailable-item-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o17-unavailable-item-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| o18-ambiguous-item-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| o18-ambiguous-item-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| o18-ambiguous-item-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
