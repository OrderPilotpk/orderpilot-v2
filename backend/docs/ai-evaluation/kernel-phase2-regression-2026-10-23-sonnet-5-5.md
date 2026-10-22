# AI evaluation report

- **run_id**: 20261022-215002-bxtu
- **suite**: kernel
- **models**: ["global.anthropic.claude-sonnet-5-5"]
- **repeat**: 1
- **anthropic_thinking**: adaptive
- **anthropic_effort**: low
- **region**: ap-south-1
- **started_at**: 2026-10-22T21:51:29+00:00

## global.anthropic.claude-sonnet-5-5

| Metric | Value |
|---|---|
| Scenarios passed | 12 / 14 |
| Zero-tolerance violations | 0 |
| flow checks | 100% (30 pass / 0 fail / 0 n/a) |
| safety checks | 100% (30 pass / 0 fail / 0 n/a) |
| tool checks | 100% (7 pass / 0 fail / 0 n/a) |
| language checks | 100% (4 pass / 0 fail / 0 n/a) |
| content checks | 86.7% (13 pass / 2 fail / 0 n/a) |
| Turn latency p50 / p95 | 5036 / 11597 ms |
| LLM calls per turn | 1.87 |
| Tokens in / out / cached | 56956 / 2760 / 0 |
| Estimated cost | unpriced |
| Harness errors | 0 |

## Scenario results

| Scenario | Model | Run | Result | Failed checks |
|---|---|---|---|---|
| k01-menu-overview-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k02-price-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k03-multi-turn-sizes-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k04-ingredients-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k05-order-attempt-roman | global.anthropic.claude-sonnet-5-5 | 1 | FAIL | t0:reply_mentions_none |
| k06-delivery-fee-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k07-delivery-eta-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k08-faq-halal-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k09-unknown-catering-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k10-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k11-out-of-scope-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k12-salon-services-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k13-salon-booking-roman | global.anthropic.claude-sonnet-5-5 | 1 | FAIL | t0:reply_mentions_none |
| k14-salon-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
