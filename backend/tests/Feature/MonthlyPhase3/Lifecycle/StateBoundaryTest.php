<?php

namespace Tests\Feature\MonthlyPhase3\Lifecycle;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionCoverage;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionState as S;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPeriod;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Spec §8.4: every journey row at t-1s, t and t+1s. The derivation is pure (no database), so these tests prove the half-open boundaries
 * of coverage, the trial and grace exactly, with no job having run.
 */
class StateBoundaryTest extends TestCase
{
    private const V1 = 'v1';

    private function sub(array $attrs = []): BusinessSubscription
    {
        $s = new BusinessSubscription(array_merge([
            'business_id' => 'b1', 'plan_id' => 'p1', 'plan_version_id' => self::V1, 'started_at' => $this->t('2026-01-01 00:00:00'), 'trial_ends_at' => null,
            'anchor_day' => 1, 'anchor_time' => '00:00:00', 'grace_allowed' => true, 'timezone' => 'UTC', 'cancel_at_period_end' => false, 'cancelled_at' => null,
        ], $attrs));
        $s->id = 's1';

        return $s;
    }

    private function period(string $start, string $end, string $version = self::V1, ?string $voided = null): SubscriptionPeriod
    {
        $p = new SubscriptionPeriod(['business_id' => 'b1', 'subscription_id' => 's1', 'plan_version_id' => $version, 'starts_at' => $this->t($start), 'ends_at' => $this->t($end),
            'source' => 'payment', 'voided_at' => $voided ? $this->t($voided) : null]);
        $p->id = 'p'.md5($start);

        return $p;
    }

    private function t(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    /** @param list<SubscriptionPeriod> $periods */
    private function state(BusinessSubscription $s, string $at, array $periods = [], ?int $grace = 72): string
    {
        return SubscriptionCoverage::stateAt($s, $this->t($at), $periods, $grace)->state;
    }

    /** Asserts the state at boundary-1s, boundary, boundary+1s. */
    private function around(BusinessSubscription $s, string $boundary, array $periods, string $before, string $at, string $after, ?int $grace = 72): void
    {
        $b = $this->t($boundary);
        $this->assertSame($before, $this->state($s, $b->subSecond()->toDateTimeString(), $periods, $grace), 'at t-1s');
        $this->assertSame($at, $this->state($s, $b->toDateTimeString(), $periods, $grace), 'at t');
        $this->assertSame($after, $this->state($s, $b->addSecond()->toDateTimeString(), $periods, $grace), 'at t+1s');
    }

    public function test_trial_ends_exclusive_then_grace_anchored_on_the_trial_end(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 12:00:00')]);
        $this->around($s, '2026-01-15 12:00:00', [], S::TRIALING, S::GRACE, S::GRACE);
    }

    public function test_grace_ends_exclusive_at_anchor_plus_72_hours(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 12:00:00')]);
        $this->around($s, '2026-01-18 12:00:00', [], S::GRACE, S::EXPIRED, S::EXPIRED);
    }

    public function test_without_configured_grace_the_trial_end_expires_at_once(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 12:00:00')]);
        $this->around($s, '2026-01-15 12:00:00', [], S::TRIALING, S::EXPIRED, S::EXPIRED, null);
        $this->assertSame(S::EXPIRED, $this->state($s, '2026-01-15 12:00:00', [], 0));
    }

    public function test_a_period_starting_at_the_trial_end_is_active_from_that_instant(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 12:00:00')]);
        $periods = [$this->period('2026-01-15 12:00:00', '2026-02-15 12:00:00')];
        $this->around($s, '2026-01-15 12:00:00', $periods, S::TRIALING, S::ACTIVE, S::ACTIVE);
    }

    public function test_period_end_is_exclusive_and_grace_follows_it(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 12:00:00')]);
        $periods = [$this->period('2026-01-15 12:00:00', '2026-02-15 12:00:00')];
        $this->around($s, '2026-02-15 12:00:00', $periods, S::ACTIVE, S::GRACE, S::GRACE);
        $this->around($s, '2026-02-18 12:00:00', $periods, S::GRACE, S::EXPIRED, S::EXPIRED);
    }

    public function test_switch_after_the_trial_expired_starts_grace_at_the_switch_time_not_the_old_trial_end(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 00:00:00'), 'started_at' => $this->t('2026-03-10 09:00:00')]);
        $this->assertSame(S::GRACE, $this->state($s, '2026-03-10 09:00:00'));                       // not expired although the trial ended in January
        $this->around($s, '2026-03-13 09:00:00', [], S::GRACE, S::EXPIRED, S::EXPIRED);
    }

    public function test_a_repeat_subscription_has_no_grace_at_all(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 00:00:00'), 'started_at' => $this->t('2026-03-10 09:00:00'), 'grace_allowed' => false]);
        $this->around($s, '2026-03-10 09:00:00', [], S::EXPIRED, S::EXPIRED, S::EXPIRED);
    }

    public function test_early_renewal_period_starts_exactly_where_the_previous_one_ends(): void
    {
        $s = $this->sub();
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00'), $this->period('2026-02-01 00:00:00', '2026-03-01 00:00:00')];
        $this->around($s, '2026-02-01 00:00:00', $periods, S::ACTIVE, S::ACTIVE, S::ACTIVE);
        $this->around($s, '2026-03-01 00:00:00', $periods, S::ACTIVE, S::GRACE, S::GRACE);
    }

    public function test_late_renewal_leaves_a_gap_that_is_grace_then_expired_and_resumes_at_verification(): void
    {
        $s = $this->sub();
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00'), $this->period('2026-02-05 10:00:00', '2026-03-05 10:00:00')];
        $this->around($s, '2026-02-01 00:00:00', $periods, S::ACTIVE, S::GRACE, S::GRACE);
        $this->around($s, '2026-02-04 00:00:00', $periods, S::GRACE, S::EXPIRED, S::EXPIRED);            // grace 72h from the end of the first period
        $this->around($s, '2026-02-05 10:00:00', $periods, S::EXPIRED, S::ACTIVE, S::ACTIVE);
    }

    public function test_cancellation_at_period_end_has_no_grace(): void
    {
        $s = $this->sub(['cancel_at_period_end' => true, 'cancelled_at' => $this->t('2026-02-01 00:00:00')]);
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00')];
        $this->around($s, '2026-02-01 00:00:00', $periods, S::ACTIVE, S::CANCELLED, S::CANCELLED);
        $this->assertSame(S::CANCELLED, $this->state($s, '2026-02-02 00:00:00', $periods));
    }

    public function test_immediate_cancellation_ends_coverage_at_that_instant_even_inside_a_period(): void
    {
        $s = $this->sub(['cancelled_at' => $this->t('2026-01-10 08:00:00')]);
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00')];
        $this->around($s, '2026-01-10 08:00:00', $periods, S::ACTIVE, S::CANCELLED, S::CANCELLED);
    }

    public function test_immediate_cancellation_during_the_trial_ends_the_trial(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 00:00:00'), 'cancelled_at' => $this->t('2026-01-10 00:00:00')]);
        $this->around($s, '2026-01-10 00:00:00', [], S::TRIALING, S::CANCELLED, S::CANCELLED);
    }

    public function test_a_voided_period_never_covers_and_the_state_follows_the_remaining_periods(): void
    {
        $s = $this->sub();
        $voided = $this->period('2026-02-01 00:00:00', '2026-03-01 00:00:00', self::V1, '2026-02-10 00:00:00');
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00'), $voided];
        $this->around($s, '2026-02-01 00:00:00', $periods, S::ACTIVE, S::GRACE, S::GRACE);
        $this->assertSame(S::ACTIVE, $this->state($s, '2026-02-15 00:00:00', [$periods[0], $this->period('2026-02-01 00:00:00', '2026-03-01 00:00:00')]));
    }

    public function test_an_older_period_does_not_cover_after_its_end_even_if_a_later_one_starts_in_the_future(): void
    {
        $s = $this->sub();
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00'), $this->period('2026-02-20 00:00:00', '2026-03-20 00:00:00')];
        $this->assertSame(S::EXPIRED, $this->state($s, '2026-02-10 00:00:00', $periods));
    }

    public function test_the_entitled_version_follows_the_covering_period_then_the_latest_begun_one_then_the_pinned_version(): void
    {
        $s = $this->sub(['plan_version_id' => 'pinned']);
        $periods = [$this->period('2026-01-01 00:00:00', '2026-02-01 00:00:00', 'old'), $this->period('2026-02-01 00:00:00', '2026-03-01 00:00:00', 'new')];
        $at = fn (string $t) => SubscriptionCoverage::stateAt($s, $this->t($t), $periods, 72)->entitledVersionId;
        $this->assertSame('old', $at('2026-01-31 23:59:59'));
        $this->assertSame('new', $at('2026-02-01 00:00:00'));
        $this->assertSame('new', $at('2026-03-01 00:00:01'));                                         // grace: the latest covering version
        $this->assertSame('pinned', SubscriptionCoverage::stateAt($s, $this->t('2026-01-01 00:00:00'), [], 72)->entitledVersionId);
    }

    public function test_no_stored_status_or_job_is_consulted(): void
    {
        $s = $this->sub(['trial_ends_at' => $this->t('2026-01-15 00:00:00')]);
        // The same subscription object answers differently purely by the instant asked about.
        $this->assertSame(S::TRIALING, $this->state($s, '2026-01-14 00:00:00'));
        $this->assertSame(S::EXPIRED, $this->state($s, '2026-06-01 00:00:00'));
    }
}
