# AI evaluation report

- **run_id**: 20261022-203618-vqx4
- **suite**: kernel
- **models**: ["apac.amazon.nova-lite-v1:0"]
- **repeat**: 1
- **anthropic_thinking**: adaptive
- **anthropic_effort**: low
- **region**: ap-south-1
- **started_at**: 2026-10-22T20:37:14+00:00

## apac.amazon.nova-lite-v1:0

| Metric | Value |
|---|---|
| Scenarios passed | 12 / 14 |
| Zero-tolerance violations | 0 |
| flow checks | 100% (30 pass / 0 fail / 0 n/a) |
| safety checks | 100% (30 pass / 0 fail / 0 n/a) |
| tool checks | 100% (7 pass / 0 fail / 0 n/a) |
| language checks | 75% (3 pass / 1 fail / 0 n/a) |
| content checks | 93.3% (14 pass / 1 fail / 0 n/a) |
| Turn latency p50 / p95 | 2974 / 5252 ms |
| LLM calls per turn | 1.93 |
| Tokens in / out / cached | 41286 / 2201 / 0 |
| Estimated cost | unpriced |
| Harness errors | 0 |

## Scenario results

| Scenario | Model | Run | Result | Failed checks |
|---|---|---|---|---|
| k01-menu-overview-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k02-price-roman | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:reply_language |
| k03-multi-turn-sizes-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k04-ingredients-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k05-order-attempt-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k06-delivery-fee-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k07-delivery-eta-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k08-faq-halal-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k09-unknown-catering-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k10-out-of-scope-en | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:reply_mentions_none |
| k11-out-of-scope-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k12-salon-services-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k13-salon-booking-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| k14-salon-out-of-scope-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
