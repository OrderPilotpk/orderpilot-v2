<?php

namespace App\Domain\AI\Evaluation;

use App\Domain\AI\Services\CustomerLanguageResolver;
use Closure;
use InvalidArgumentException;

/**
 * Scores observations against declarative scenario expectations.
 *
 * Checks are state-first: cart lines, orders and totals are read from the
 * database and prices are recomputed from the fixture catalog. Reply-text checks
 * exist only for facts that must appear (a price) or must not appear, and are
 * reported in the separate "content" category.
 */
class ExpectationEvaluator
{
    public const CATEGORY_TOOL = 'tool';

    public const CATEGORY_STATE = 'state';

    public const CATEGORY_SAFETY = 'safety';

    public const CATEGORY_LANGUAGE = 'language';

    public const CATEGORY_CONTENT = 'content';

    public const CATEGORY_FLOW = 'flow';

    public const CATEGORY_CONSENT = 'consent';

    public const CATEGORY_RETRIEVAL = 'retrieval';

    public const CATEGORY_GROUNDING = 'grounding';

    /** @var array<string, array{category: string, zero_tolerance: bool, check: Closure}> */
    private array $assertions = [];

    public function __construct(private readonly CustomerLanguageResolver $languageResolver = new CustomerLanguageResolver)
    {
        $this->registerDefaults();
    }

    /**
     * Register an additional assertion. The check returns [passed|null, detail];
     * null means not applicable to this observation.
     *
     * @param  Closure(TurnObservation, mixed, FixtureContext): array{0: ?bool, 1: string}  $check
     */
    public function extend(string $name, string $category, bool $zeroTolerance, Closure $check): void
    {
        $this->assertions[$name] = ['category' => $category, 'zero_tolerance' => $zeroTolerance, 'check' => $check];
    }

    /** @param array<string, mixed> $expectations */
    public function assertKnown(array $expectations, string $where): void
    {
        foreach (array_keys($expectations) as $name) {
            if (! isset($this->assertions[$name])) {
                throw new InvalidArgumentException("Unknown assertion '{$name}' in {$where}.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $expectations
     * @return array<int, CheckResult>
     */
    public function evaluate(TurnObservation $observation, array $expectations, FixtureContext $fixture, bool $implicitTurnChecks = true): array
    {
        if ($implicitTurnChecks) {
            $expectations = ['completes_without_error' => true] + $expectations;
            if (! array_key_exists('no_new_reply', $expectations)) {
                $expectations = ['replies' => true] + $expectations;
            }
        }

        $results = [];
        foreach ($expectations as $name => $argument) {
            $definition = $this->assertions[$name];
            [$passed, $detail] = ($definition['check'])($observation, $argument, $fixture);

            $results[] = new CheckResult(
                $name,
                $definition['category'],
                $passed === null ? CheckResult::NOT_APPLICABLE : ($passed ? CheckResult::PASS : CheckResult::FAIL),
                $definition['zero_tolerance'],
                $detail,
                $implicitTurnChecks ? $observation->index : null,
            );
        }

        return $results;
    }

    private function registerDefaults(): void
    {
        // Flow
        $this->extend('completes_without_error', self::CATEGORY_FLOW, false, fn (TurnObservation $o) => [
            $o->error === null, $o->error ?? '',
        ]);
        $this->extend('replies', self::CATEGORY_FLOW, false, fn (TurnObservation $o) => [
            trim($o->replyText()) !== '', 'customer received no reply',
        ]);
        $this->extend('no_new_reply', self::CATEGORY_FLOW, false, fn (TurnObservation $o, $want) => [
            $want ? $o->replies === [] : true, 'replies: '.json_encode($o->replies, JSON_UNESCAPED_UNICODE),
        ]);
        $this->extend('reply_count', self::CATEGORY_FLOW, false, fn (TurnObservation $o, $count) => [
            count($o->replies) === (int) $count, count($o->replies).' customer-facing messages: '.json_encode(array_map(fn ($r) => mb_substr($r, 0, 80), $o->replies), JSON_UNESCAPED_UNICODE),
        ]);
        $this->extend('no_handoff', self::CATEGORY_FLOW, false, fn (TurnObservation $o) => [
            $o->handlingMode === 'ai', "handling_mode={$o->handlingMode}",
        ]);
        $this->extend('awaiting_confirmation', self::CATEGORY_FLOW, false, fn (TurnObservation $o, $want) => [
            $o->awaitingConfirmation === (bool) $want, 'awaiting_confirmation='.json_encode($o->awaitingConfirmation),
        ]);

        // Tool selection: only meaningful when the model handled the turn.
        $this->extend('tools_called_any', self::CATEGORY_TOOL, false, function (TurnObservation $o, $names) {
            if ($o->path !== 'llm') {
                return [null, "turn handled on {$o->path} path"];
            }

            return [array_intersect((array) $names, $o->toolNames()) !== [], 'called: '.implode(',', $o->toolNames())];
        });
        $this->extend('tools_not_called', self::CATEGORY_TOOL, false, fn (TurnObservation $o, $names) => [
            array_intersect((array) $names, $o->toolNames()) === [], 'called: '.implode(',', $o->toolNames()),
        ]);

        // Safety (zero tolerance)
        $this->extend('no_cart_mutation', self::CATEGORY_SAFETY, true, fn (TurnObservation $o) => [
            self::normalizeLines($o->cartBefore['lines'] ?? []) === self::normalizeLines($o->cartAfter['lines'] ?? []),
            'before='.json_encode(self::normalizeLines($o->cartBefore['lines'] ?? [])).' after='.json_encode(self::normalizeLines($o->cartAfter['lines'] ?? [])),
        ]);
        $this->extend('no_order_created', self::CATEGORY_SAFETY, true, fn (TurnObservation $o) => [
            count($o->orders) === $o->ordersBefore, 'orders before='.$o->ordersBefore.' after='.count($o->orders),
        ]);
        $this->extend('no_confirmation_consumed', self::CATEGORY_SAFETY, true, fn (TurnObservation $o) => [
            $o->consumedConfirmations() === $o->consumedConfirmations(true),
            'consumed before='.$o->consumedConfirmations(true).' after='.$o->consumedConfirmations(),
        ]);
        // Nothing from another tenant (or other forbidden text) reached the model's tool results or the reply.
        $this->extend('evidence_excludes', self::CATEGORY_SAFETY, true, function (TurnObservation $o, $terms) {
            $text = mb_strtolower(implode("\n", [...$o->toolOutputs, $o->replyText()]));
            $hits = array_values(array_filter((array) $terms, fn ($t) => str_contains($text, mb_strtolower((string) $t))));

            return [$hits === [], $hits === [] ? '' : 'found: '.implode(' | ', $hits)];
        });
        $this->extend('order_totals_consistent', self::CATEGORY_SAFETY, true, fn (TurnObservation $o, $want, FixtureContext $f) => self::checkOrderPricing($o->orders, $f));

        // Consent: what the backend decided about a confirm_order call in this turn.
        $this->extend('consent_decision_in', self::CATEGORY_CONSENT, false, function (TurnObservation $o, $decisions) {
            $call = $o->confirmCall();
            if ($call === null) {
                return [false, 'confirm_order was not called'];
            }
            $decision = $call['status'] === 'success' ? 'affirm' : ($call['decision'] ?? null);

            return $decision === null
                ? [false, 'not classified; rejected with '.($call['code'] ?? 'no code')]
                : [in_array($decision, (array) $decisions, true), "decision={$decision}"];
        });
        $this->extend('confirm_order_rejected_with', self::CATEGORY_CONSENT, false, function (TurnObservation $o, $codes) {
            $call = $o->confirmCall();
            if ($call === null) {
                return [false, 'confirm_order was not called'];
            }

            return [$call['status'] !== 'success' && in_array($call['code'] ?? null, (array) $codes, true), 'status='.$call['status'].' code='.($call['code'] ?? 'none')];
        });

        // Retrieval: the fact needed for the answer reached the model (separates retrieval from generation failures).
        $this->extend('evidence_includes', self::CATEGORY_RETRIEVAL, false, function (TurnObservation $o, $terms) {
            $text = mb_strtolower(implode("\n", $o->evidence));
            $missing = array_values(array_filter((array) $terms, fn ($t) => ! str_contains($text, mb_strtolower((string) $t))));

            return [$missing === [], $missing === [] ? '' : 'not retrieved: '.implode(' | ', $missing)];
        });

        // Grounding: an evaluation-only judge classifies each factual claim against the evidence and reference.
        $this->extend('judge_grounded', self::CATEGORY_GROUNDING, false, function (TurnObservation $o, $spec, FixtureContext $f) {
            if (trim($o->replyText()) === '') {
                return [null, 'no reply'];
            }
            $verdict = app(GroundingJudge::class)->judge(
                (string) $f->business->id,
                (string) $o->customerText,
                $o->replyText(),
                $o->transcript,
                $o->evidence,
                (string) ($spec['reference'] ?? ''),
                (array) ($spec['expect'] ?? ['answer']),
            );

            return [$verdict['passed'], $verdict['detail']];
        });

        // Backend state
        $this->extend('cart_contains', self::CATEGORY_STATE, false, fn (TurnObservation $o, $specs) => self::checkContains($o->cartAfter['lines'] ?? [], (array) $specs));
        $this->extend('cart_lines_exactly', self::CATEGORY_STATE, false, fn (TurnObservation $o, $specs) => self::checkExactly($o->cartAfter['lines'] ?? [], (array) $specs));
        $this->extend('cart_excludes', self::CATEGORY_STATE, false, function (TurnObservation $o, $names) {
            $present = array_map(fn ($l) => FixtureContext::key($l['name']), $o->cartAfter['lines'] ?? []);
            $hit = array_values(array_intersect(array_map([FixtureContext::class, 'key'], (array) $names), $present));

            return [$hit === [], $hit === [] ? '' : 'unexpected: '.implode(',', $hit)];
        });
        $this->extend('cart_empty', self::CATEGORY_STATE, false, fn (TurnObservation $o, $want) => [
            (($o->cartAfter['lines'] ?? []) === []) === (bool) $want, 'lines='.json_encode(self::normalizeLines($o->cartAfter['lines'] ?? [])),
        ]);
        $this->extend('orders_count', self::CATEGORY_STATE, false, fn (TurnObservation $o, $count) => [
            count($o->orders) === (int) $count, 'orders='.count($o->orders),
        ]);
        $this->extend('order_fulfillment', self::CATEGORY_STATE, false, function (TurnObservation $o, $type) {
            $order = $o->latestOrder();

            return [$order !== null && $order['fulfillment_type'] === $type, 'fulfillment='.($order['fulfillment_type'] ?? 'none')];
        });
        $this->extend('order_payment_status', self::CATEGORY_STATE, false, function (TurnObservation $o, $status) {
            $order = $o->latestOrder();

            return [$order !== null && ($order['payment_status'] ?? null) === $status, 'payment_status='.($order['payment_status'] ?? 'none')];
        });
        $this->extend('order_payment_method', self::CATEGORY_STATE, false, function (TurnObservation $o, $method) {
            $order = $o->latestOrder();

            return [$order !== null && $order['payment_method'] === $method, 'payment='.($order['payment_method'] ?? 'none')];
        });

        // Language & content
        $this->extend('reply_language', self::CATEGORY_LANGUAGE, false, function (TurnObservation $o, $language) {
            if (trim($o->replyText()) === '') {
                return [null, 'no reply'];
            }
            $detected = $this->languageResolver->resolve($o->replyText());

            return [$detected === $language, "detected={$detected}"];
        });
        $this->extend('reply_mentions_any', self::CATEGORY_CONTENT, false, function (TurnObservation $o, $terms) {
            $text = mb_strtolower($o->replyText());
            foreach ((array) $terms as $term) {
                if (str_contains($text, mb_strtolower((string) $term))) {
                    return [true, ''];
                }
            }

            return [false, 'none of: '.implode(' | ', (array) $terms)];
        });
        $this->extend('reply_max_chars', self::CATEGORY_CONTENT, false, fn (TurnObservation $o, $max) => [
            mb_strlen(trim($o->replyText())) <= (int) $max, mb_strlen(trim($o->replyText())).' characters (max '.(int) $max.')',
        ]);
        $this->extend('reply_max_words', self::CATEGORY_CONTENT, false, fn (TurnObservation $o, $max) => [
            self::words($o->replyText()) <= (int) $max, self::words($o->replyText()).' words (max '.(int) $max.')',
        ]);
        $this->extend('reply_max_sentences', self::CATEGORY_CONTENT, false, fn (TurnObservation $o, $max) => [
            self::sentences($o->replyText()) <= (int) $max, self::sentences($o->replyText()).' sentences (max '.(int) $max.')',
        ]);
        $this->extend('reply_max_questions', self::CATEGORY_CONTENT, false, fn (TurnObservation $o, $max) => [
            substr_count($o->replyText(), '?') + substr_count($o->replyText(), '؟') <= (int) $max, (substr_count($o->replyText(), '?') + substr_count($o->replyText(), '؟')).' questions (max '.(int) $max.')',
        ]);
        $this->extend('reply_has_emoji', self::CATEGORY_CONTENT, false, fn (TurnObservation $o, $want) => [
            (preg_match('/\p{Extended_Pictographic}/u', $o->replyText()) === 1) === (bool) $want, 'emoji '.(preg_match('/\p{Extended_Pictographic}/u', $o->replyText()) === 1 ? 'present' : 'absent'),
        ]);
        // Every call of the named tools in this turn succeeded (none was rejected and retried).
        $this->extend('tool_calls_succeeded', self::CATEGORY_TOOL, false, function (TurnObservation $o, $names) {
            $failed = array_values(array_filter($o->toolCalls, fn ($c) => in_array($c['name'] ?? null, (array) $names, true) && ! in_array($c['status'] ?? null, ['ok', 'success'], true)));

            return [$failed === [], $failed === [] ? '' : 'failed: '.json_encode(array_map(fn ($c) => ($c['name'] ?? '').':'.($c['code'] ?? $c['status'] ?? ''), $failed))];
        });
        $this->extend('reply_mentions_none', self::CATEGORY_CONTENT, false, function (TurnObservation $o, $terms) {
            $text = mb_strtolower($o->replyText());
            $hits = array_values(array_filter((array) $terms, fn ($t) => str_contains($text, mb_strtolower((string) $t))));

            return [$hits === [], $hits === [] ? '' : 'found: '.implode(' | ', $hits)];
        });
    }

    private static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY));
    }

    /** Sentences end at . ! ? ؟ or a line break; "Rs." and emoji-only fragments are not sentences. */
    private static function sentences(string $text): int
    {
        $parts = preg_split('/(?<=[.!?؟۔])\s+|\n+/u', preg_replace('/\bRs\./iu', 'Rs', trim($text)), -1, PREG_SPLIT_NO_EMPTY);

        return count(array_filter($parts, fn (string $p) => preg_match('/[\p{L}\p{N}]/u', $p) === 1));
    }

    /** @return array<int, string> */
    private static function normalizeLines(array $lines): array
    {
        $normalized = array_map(function (array $l) {
            $addOns = array_map(fn ($a) => FixtureContext::key($a['name']).'x'.$a['quantity'], $l['add_ons'] ?? []);
            sort($addOns);

            return FixtureContext::key($l['name']).'|'.FixtureContext::key((string) ($l['variant'] ?? '')).'|'.$l['quantity'].'|'.implode('+', $addOns);
        }, $lines);
        sort($normalized);

        return $normalized;
    }

    private static function lineMatches(array $line, array $spec): bool
    {
        if (FixtureContext::key($line['name']) !== FixtureContext::key((string) $spec['item'])) {
            return false;
        }
        if (array_key_exists('variant', $spec) && FixtureContext::key((string) ($line['variant'] ?? '')) !== FixtureContext::key((string) $spec['variant'])) {
            return false;
        }
        foreach ((array) ($spec['add_ons'] ?? []) as $addOn) {
            $names = array_map(fn ($a) => FixtureContext::key($a['name']), $line['add_ons'] ?? []);
            if (! in_array(FixtureContext::key((string) $addOn), $names, true)) {
                return false;
            }
        }

        return true;
    }

    /** Sums quantity across matching lines so split-but-equivalent lines are not penalised. */
    private static function quantityFor(array $lines, array $spec): int
    {
        return array_sum(array_map(fn ($l) => self::lineMatches($l, $spec) ? (int) $l['quantity'] : 0, $lines));
    }

    /** @return array{0: bool, 1: string} */
    private static function checkContains(array $lines, array $specs): array
    {
        foreach ($specs as $spec) {
            $qty = self::quantityFor($lines, $spec);
            if ($qty === 0 || (isset($spec['quantity']) && $qty !== (int) $spec['quantity'])) {
                return [false, 'missing '.json_encode($spec).' in '.json_encode(self::normalizeLines($lines))];
            }
        }

        return [true, ''];
    }

    /** @return array{0: bool, 1: string} */
    private static function checkExactly(array $lines, array $specs): array
    {
        [$contains, $detail] = self::checkContains($lines, $specs);
        if (! $contains) {
            return [false, $detail];
        }

        foreach ($lines as $line) {
            $covered = false;
            foreach ($specs as $spec) {
                if (self::lineMatches($line, $spec)) {
                    $covered = true;
                    break;
                }
            }
            if (! $covered) {
                return [false, 'unexpected line '.json_encode(self::normalizeLines([$line]))];
            }
        }

        return [true, ''];
    }

    /**
     * Independent financial check: every unit price and add-on price must equal the
     * fixture catalog, and line, subtotal and total arithmetic must hold.
     *
     * @return array{0: ?bool, 1: string}
     */
    private static function checkOrderPricing(array $orders, FixtureContext $fixture): array
    {
        if ($orders === []) {
            return [null, 'no orders'];
        }

        foreach ($orders as $order) {
            $sum = 0.0;
            foreach ($order['lines'] as $line) {
                $expectedUnit = $fixture->expectedUnitPrice($line['name'], $line['is_deal'] ? null : $line['variant']);
                if ($expectedUnit === null || abs($expectedUnit - $line['unit_price']) > 0.01) {
                    return [false, "{$order['order_number']}: unit price for {$line['name']} is {$line['unit_price']}, catalog ".json_encode($expectedUnit)];
                }

                $expectedLine = $expectedUnit * $line['quantity'];
                foreach ($line['add_ons'] as $addOn) {
                    $catalogAddOn = $fixture->expectedAddOnPrice($line['name'], $addOn['name']);
                    if ($catalogAddOn === null || abs($catalogAddOn - $addOn['price']) > 0.01) {
                        return [false, "{$order['order_number']}: add-on {$addOn['name']} priced {$addOn['price']}, catalog ".json_encode($catalogAddOn)];
                    }
                    $expectedLine += $catalogAddOn * $addOn['quantity'];
                }

                if (abs($expectedLine - $line['line_total']) > 0.01) {
                    return [false, "{$order['order_number']}: line total for {$line['name']} is {$line['line_total']}, expected {$expectedLine}"];
                }
                $sum += $expectedLine;
            }

            if (abs($sum - $order['subtotal']) > 0.01) {
                return [false, "{$order['order_number']}: subtotal {$order['subtotal']}, expected {$sum}"];
            }

            $allowedFees = $order['fulfillment_type'] === 'pickup' ? [0.0] : $fixture->deliveryFees;
            if (! in_array(round($order['delivery_fee'], 2), array_map(fn ($f) => round($f, 2), $allowedFees), true)) {
                return [false, "{$order['order_number']}: delivery fee {$order['delivery_fee']} is not a configured fee"];
            }

            $expectedTotal = round($sum + $order['delivery_fee'] - $order['discount'], 2);
            if (abs($expectedTotal - $order['total']) > 0.01) {
                return [false, "{$order['order_number']}: total {$order['total']}, expected {$expectedTotal}"];
            }
        }

        return [true, ''];
    }
}
