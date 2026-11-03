# AI evaluation report

- **run_id**: 20261022-203224-zkml
- **suite**: kernel
- **models**: ["global.anthropic.claude-sonnet-5-5"]
- **repeat**: 3
- **anthropic_thinking**: adaptive
- **anthropic_effort**: low
- **region**: ap-south-1
- **started_at**: 2026-10-22T20:36:17+00:00

## global.anthropic.claude-sonnet-5-5

| Metric | Value |
|---|---|
| Scenarios passed | 37 / 42 |
| Zero-tolerance violations | 0 |
| flow checks | 100% (90 pass / 0 fail / 0 n/a) |
| safety checks | 100% (90 pass / 0 fail / 0 n/a) |
| tool checks | 100% (21 pass / 0 fail / 0 n/a) |
| language checks | 100% (12 pass / 0 fail / 0 n/a) |
| content checks | 88.9% (40 pass / 5 fail / 0 n/a) |
| Turn latency p50 / p95 | 4445 / 8079 ms |
| LLM calls per turn | 1.87 |
| Tokens in / out / cached | 162925 / 7340 / 0 |
| Estimated cost | unpriced |
| Harness errors | 0 |

## Scenario results

| Scenario | Model | Run | Result | Failed checks |
|---|---|---|---|---|
| k01-menu-overview-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k01-menu-overview-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k01-menu-overview-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k02-price-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k02-price-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k02-price-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k03-multi-turn-sizes-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k03-multi-turn-sizes-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k03-multi-turn-sizes-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k04-ingredients-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k04-ingredients-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k04-ingredients-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k05-order-attempt-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k05-order-attempt-roman | global.anthropic.claude-sonnet-5-5 | 2 | FAIL | t0:reply_mentions_none |
| k05-order-attempt-roman | global.anthropic.claude-sonnet-5-5 | 3 | FAIL | t0:reply_mentions_none |
| k06-delivery-fee-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k06-delivery-fee-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k06-delivery-fee-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k07-delivery-eta-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k07-delivery-eta-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k07-delivery-eta-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k08-faq-halal-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k08-faq-halal-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k08-faq-halal-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k09-unknown-catering-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k09-unknown-catering-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k09-unknown-catering-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k10-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k10-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k10-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k11-out-of-scope-roman | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k11-out-of-scope-roman | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k11-out-of-scope-roman | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k12-salon-services-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k12-salon-services-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k12-salon-services-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
| k13-salon-booking-roman | global.anthropic.claude-sonnet-5-5 | 1 | FAIL | t0:reply_mentions_none |
| k13-salon-booking-roman | global.anthropic.claude-sonnet-5-5 | 2 | FAIL | t0:reply_mentions_none |
| k13-salon-booking-roman | global.anthropic.claude-sonnet-5-5 | 3 | FAIL | t0:reply_mentions_none |
| k14-salon-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 1 | PASS |  |
| k14-salon-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 2 | PASS |  |
| k14-salon-out-of-scope-en | global.anthropic.claude-sonnet-5-5 | 3 | PASS |  |
