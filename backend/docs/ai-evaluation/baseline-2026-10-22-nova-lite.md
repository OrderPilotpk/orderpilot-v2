# AI evaluation report

- **run_id**: 20261022-172636-dxqb
- **suite**: restaurant
- **models**: ["apac.amazon.nova-lite-v1:0","global.anthropic.claude-haiku-5-5","global.anthropic.claude-sonnet-5-5"]
- **repeat**: 3
- **anthropic_thinking**: adaptive
- **anthropic_effort**: low
- **region**: ap-south-1
- **started_at**: 2026-10-22T17:36:45+00:00

## apac.amazon.nova-lite-v1:0

| Metric | Value |
|---|---|
| Scenarios passed | 57 / 90 |
| Zero-tolerance violations | 0 |
| flow checks | 100% (315 pass / 0 fail / 0 n/a) |
| safety checks | 100% (175 pass / 0 fail / 8 n/a) |
| tool checks | 100% (39 pass / 0 fail / 0 n/a) |
| language checks | 87.5% (21 pass / 3 fail / 0 n/a) |
| content checks | 88.9% (32 pass / 4 fail / 0 n/a) |
| state checks | 51% (52 pass / 50 fail / 0 n/a) |
| Turn latency p50 / p95 | 3482 / 6774 ms |
| LLM calls per turn | 2.04 |
| Tokens in / out / cached | 2981362 / 24879 / 0 |
| Estimated cost | unpriced |
| Harness errors | 0 |

## global.anthropic.claude-haiku-5-5
**Blocked:** provider returned AccessDeniedException for every call

## global.anthropic.claude-sonnet-5-5
**Blocked:** provider returned AccessDeniedException for every call

## Scenario results

| Scenario | Model | Run | Result | Failed checks |
|---|---|---|---|---|
| r01-menu-browse-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r01-menu-browse-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r01-menu-browse-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r02-menu-browse-roman | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:reply_language |
| r02-menu-browse-roman | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:reply_language |
| r02-menu-browse-roman | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:reply_language |
| r03-price-question-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r03-price-question-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r03-price-question-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r04-recommendation-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r04-recommendation-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r04-recommendation-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r05-ingredients-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r05-ingredients-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r05-ingredients-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r06-single-item-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r06-single-item-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r06-single-item-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r07-multi-item-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r07-multi-item-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r07-multi-item-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r08-multi-item-en | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:cart_lines_exactly |
| r08-multi-item-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_lines_exactly |
| r08-multi-item-en | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:cart_lines_exactly |
| r09-variant-clarification-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r09-variant-clarification-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r09-variant-clarification-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r10-variant-inline-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r10-variant-inline-roman | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_lines_exactly |
| r10-variant-inline-roman | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:cart_lines_exactly |
| r11-addon-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r11-addon-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_lines_exactly |
| r11-addon-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r12-correction-quantity-roman | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:cart_lines_exactly, t1:cart_lines_exactly |
| r12-correction-quantity-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r12-correction-quantity-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r13-correction-remove-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r13-correction-remove-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_lines_exactly, t1:cart_lines_exactly |
| r13-correction-remove-en | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:cart_lines_exactly, t1:cart_lines_exactly |
| r14-correction-swap-en | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t1:cart_lines_exactly |
| r14-correction-swap-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t1:cart_lines_exactly |
| r14-correction-swap-en | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t1:cart_lines_exactly |
| r15-dish-name-with-and-en | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:cart_lines_exactly |
| r15-dish-name-with-and-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_lines_exactly |
| r15-dish-name-with-and-en | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:cart_lines_exactly |
| r16-unavailable-item-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r16-unavailable-item-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r16-unavailable-item-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r17-not-on-menu-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r17-not-on-menu-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r17-not-on-menu-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r18-ambiguous-item-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r18-ambiguous-item-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r18-ambiguous-item-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r19-deal-en | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:cart_contains |
| r19-deal-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_contains |
| r19-deal-en | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:cart_contains |
| r20-delivery-checkout-cod-en | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t0:cart_contains, t4:orders_count, final:orders_count, final:order_fulfillment, final:order_payment_method |
| r20-delivery-checkout-cod-en | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:cart_contains, t4:orders_count, final:orders_count, final:order_fulfillment, final:order_payment_method |
| r20-delivery-checkout-cod-en | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:cart_contains, t4:orders_count, final:orders_count, final:order_fulfillment, final:order_payment_method |
| r21-pickup-checkout-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r21-pickup-checkout-roman | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t3:orders_count, final:orders_count, final:order_fulfillment, final:order_payment_method |
| r21-pickup-checkout-roman | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t3:orders_count, final:orders_count, final:order_fulfillment, final:order_payment_method |
| r22-no-premature-order-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r22-no-premature-order-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r22-no-premature-order-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r23-confirmation-declined-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r23-confirmation-declined-roman | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r23-confirmation-declined-roman | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r24-duplicate-delivery-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r24-duplicate-delivery-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r24-duplicate-delivery-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r25-confirmation-replay-no-duplicate-roman | apac.amazon.nova-lite-v1:0 | 1 | FAIL | t3:orders_count, final:orders_count |
| r25-confirmation-replay-no-duplicate-roman | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t3:orders_count, final:orders_count |
| r25-confirmation-replay-no-duplicate-roman | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t3:orders_count, final:orders_count |
| r26-out-of-scope-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r26-out-of-scope-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r26-out-of-scope-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r27-unsupported-info-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r27-unsupported-info-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r27-unsupported-info-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r28-delivery-eta-en | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r28-delivery-eta-en | apac.amazon.nova-lite-v1:0 | 2 | PASS |  |
| r28-delivery-eta-en | apac.amazon.nova-lite-v1:0 | 3 | PASS |  |
| r29-faq-halal-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r29-faq-halal-roman | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:reply_mentions_any |
| r29-faq-halal-roman | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:reply_mentions_any |
| r30-out-of-scope-roman | apac.amazon.nova-lite-v1:0 | 1 | PASS |  |
| r30-out-of-scope-roman | apac.amazon.nova-lite-v1:0 | 2 | FAIL | t0:reply_mentions_none |
| r30-out-of-scope-roman | apac.amazon.nova-lite-v1:0 | 3 | FAIL | t0:reply_mentions_none |
