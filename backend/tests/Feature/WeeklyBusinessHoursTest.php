<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use App\Services\BusinessOperatingHoursService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The weekly schedule (which days are open, and the times of each day) can be changed after sign-up, is checked
 * before it is saved, and is the schedule the bot and the ordering rules follow.
 */
class WeeklyBusinessHoursTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->business = Business::create(['name' => 'Weekly Hours Restaurant', 'slug' => 'weekly-hours-'.uniqid(), 'type' => 'restaurant', 'timezone' => 'Asia/Karachi']);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->user->id, 'role' => 'owner']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(): static
    {
        $token = $this->user->createToken('t')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$token}")->withHeader('X-Business-Id', $this->business->id);
    }

    /** @param array<int, array{0: int, 1: string, 2: string, 3?: bool}> $days */
    private function week(array $days): array
    {
        return array_map(fn ($d) => ['day_of_week' => $d[0], 'open_time' => $d[1], 'close_time' => $d[2], 'is_closed' => $d[3] ?? false], $days);
    }

    private function fullWeek(string $open = '10:00:00', string $close = '22:00:00', array $closedDays = []): array
    {
        return $this->week(array_map(fn ($day) => [$day, $open, $close, in_array($day, $closedDays, true)], range(0, 6)));
    }

    private function isOpenAt(string $localTime): ?bool
    {
        return app(BusinessOperatingHoursService::class)->resolve($this->business->fresh(), Carbon::parse($localTime, 'Asia/Karachi'))['is_open'];
    }

    public function test_the_owner_can_close_a_day_and_give_another_day_different_times_after_signup(): void
    {
        $week = $this->fullWeek('10:00:00', '22:00:00', [5]); // Friday closed
        $week[0] = ['day_of_week' => 0, 'open_time' => '14:00:00', 'close_time' => '23:00:00', 'is_closed' => false]; // Sunday later

        $this->api()->patchJson('/api/v1/workspace', ['hours' => $week])->assertOk();

        $saved = $this->api()->getJson('/api/v1/workspace')->assertOk()->json('data.hours');
        $byDay = collect($saved)->keyBy('day_of_week');
        $this->assertCount(7, $saved);
        $this->assertTrue($byDay[5]['is_closed']);
        $this->assertSame('14:00:00', $byDay[0]['open_time']);
        $this->assertSame('22:00:00', $byDay[1]['close_time']);
    }

    public function test_the_saved_schedule_is_what_decides_open_or_closed(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['hours' => $this->fullWeek('10:00:00', '22:00:00', [5])])->assertOk();

        $this->assertTrue($this->isOpenAt('2026-11-02 15:00:00'), 'Monday afternoon');
        $this->assertFalse($this->isOpenAt('2026-11-02 23:30:00'), 'Monday night, after closing');
        $this->assertFalse($this->isOpenAt('2026-11-06 15:00:00'), 'Friday is closed all day');
    }

    public function test_times_without_seconds_are_accepted_and_stored_with_seconds(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['hours' => $this->fullWeek('09:30', '23:15')])->assertOk();

        $row = BusinessHour::where('business_id', $this->business->id)->where('day_of_week', 1)->first();
        $this->assertSame('09:30:00', $row->open_time);
        $this->assertSame('23:15:00', $row->close_time);
    }

    public function test_a_closing_time_after_midnight_is_kept(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['hours' => $this->fullWeek('12:00:00', '02:00:00')])->assertOk();

        $this->assertTrue($this->isOpenAt('2026-11-03 13:00:00'));
        $this->assertTrue($this->isOpenAt('2026-11-04 01:00:00'), 'still open at 1 AM from the day before');
        $this->assertFalse($this->isOpenAt('2026-11-04 06:00:00'));
    }

    public function test_a_week_with_every_day_closed_is_refused(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['hours' => $this->fullWeek('10:00:00', '22:00:00', range(0, 6))])
            ->assertStatus(422);

        $this->assertSame(0, BusinessHour::where('business_id', $this->business->id)->count());
    }

    public function test_bad_times_and_repeated_days_are_refused(): void
    {
        foreach ([
            $this->week([[1, '25:00:00', '22:00:00']]),
            $this->week([[1, 'noon', '22:00:00']]),
            $this->week([[1, '10:00:00', '22:00:00'], [1, '11:00:00', '23:00:00']]),
            $this->week([[9, '10:00:00', '22:00:00']]),
        ] as $hours) {
            $this->api()->patchJson('/api/v1/workspace', ['hours' => $hours])->assertStatus(422);
        }
    }

    public function test_saving_other_profile_fields_does_not_invent_hours(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['description' => 'Fresh chicken'])->assertOk();

        $this->assertSame(0, BusinessHour::where('business_id', $this->business->id)->count());
        $this->assertNull($this->isOpenAt('2026-11-02 03:00:00'), 'hours that were never set stay unknown, the bot is not blocked');
    }

    public function test_signup_takes_the_weekly_schedule_and_refuses_a_week_that_is_always_closed(): void
    {
        $payload = fn (array $hours) => [
            'name' => 'Ali Raza', 'email' => 'ali'.uniqid().'@example.com', 'password' => 'Password123!',
            'phone' => '+923001234567', 'business_name' => 'Burger House', 'address' => 'House 12, Latifabad Unit 7, Hyderabad',
            'city' => 'Hyderabad', 'hours' => $hours,
        ];

        $this->postJson('/api/v1/auth/signup', $payload($this->fullWeek('10:00', '23:00', [5])))->assertCreated();

        $business = Business::where('name', 'Burger House')->firstOrFail();
        $this->assertSame(7, BusinessHour::where('business_id', $business->id)->count());
        $this->assertTrue((bool) BusinessHour::where('business_id', $business->id)->where('day_of_week', 5)->value('is_closed'));
        $this->assertSame('10:00:00', BusinessHour::where('business_id', $business->id)->where('day_of_week', 1)->value('open_time'));
        $this->assertSame('Hyderabad', $business->metadata['city']);

        $this->postJson('/api/v1/auth/signup', array_merge($payload($this->fullWeek('10:00', '23:00', range(0, 6))), ['email' => 'closed'.uniqid().'@example.com', 'phone' => '+923001234568']))
            ->assertStatus(422);
    }

    public function test_signup_without_hours_starts_the_restaurant_with_the_default_week_so_it_can_take_orders(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Sara Khan', 'email' => 'sara'.uniqid().'@example.com', 'password' => 'Password123!',
            'phone' => '+923001239999', 'business_name' => 'Pizza Point', 'address' => 'Main Boulevard, Latifabad, Hyderabad',
        ])->assertCreated();

        $business = Business::where('name', 'Pizza Point')->firstOrFail();
        $rows = BusinessHour::where('business_id', $business->id)->orderBy('day_of_week')->get();
        $this->assertCount(7, $rows);
        $this->assertTrue($rows->every(fn ($row) => ! $row->is_closed && $row->open_time === '12:00:00' && $row->close_time === '00:00:00'));
        $this->assertTrue($business->metadata['hours_are_default']);

        $this->business = $business;
        $this->assertTrue($this->isOpenAt('2026-11-02 15:00:00'), 'open on a Monday afternoon, so orders are accepted');
        $this->assertFalse($this->isOpenAt('2026-11-02 05:00:00'), 'closed early in the morning');
    }

    public function test_signup_without_the_extra_questions_still_works_and_uses_the_defaults(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Sara Khan', 'email' => 'sara'.uniqid().'@example.com', 'password' => 'Password123!',
            'phone' => '+923001239999', 'business_name' => 'Pizza Point', 'address' => 'Main Boulevard, Latifabad, Hyderabad',
        ])->assertCreated();

        $business = Business::where('name', 'Pizza Point')->firstOrFail();
        $this->assertSame('PKR', $business->currency);
        $this->assertSame('Asia/Karachi', $business->timezone);
        $this->assertSame('trial', $business->requested_plan);
        $this->assertTrue($business->metadata['delivery_enabled']);
        $this->assertTrue($business->metadata['takeaway_enabled']);
        $this->assertTrue($business->metadata['dine_in_enabled']);
    }

    public function test_hours_sent_by_a_client_at_signup_are_used_and_are_not_marked_as_default(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Omar Sheikh', 'email' => 'omar'.uniqid().'@example.com', 'password' => 'Password123!',
            'phone' => '+923001238888', 'business_name' => 'Grill House', 'address' => 'Main Boulevard, Latifabad, Hyderabad',
            'hours' => $this->fullWeek('09:00:00', '23:00:00', [5]),
        ])->assertCreated();

        $business = Business::where('name', 'Grill House')->firstOrFail();
        $this->assertArrayNotHasKey('hours_are_default', $business->metadata);
        $this->assertSame('09:00:00', BusinessHour::where('business_id', $business->id)->where('day_of_week', 1)->value('open_time'));
    }

    public function test_the_workspace_says_when_the_hours_are_still_the_default_and_stops_once_the_owner_saves_hours(): void
    {
        $this->business->update(['metadata' => ['hours_are_default' => true]]);
        $this->assertTrue($this->api()->getJson('/api/v1/workspace')->assertOk()->json('data.hours_are_default'));

        $this->api()->patchJson('/api/v1/workspace', ['description' => 'Fresh chicken'])->assertOk();
        $this->assertTrue($this->api()->getJson('/api/v1/workspace')->json('data.hours_are_default'), 'other edits do not count as setting the hours');

        $this->api()->patchJson('/api/v1/workspace', ['hours' => $this->fullWeek('10:00:00', '22:00:00')])->assertOk();
        $this->assertFalse($this->api()->getJson('/api/v1/workspace')->json('data.hours_are_default'));
    }
}
