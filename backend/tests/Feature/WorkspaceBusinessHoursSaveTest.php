<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use App\Services\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Business Profile form sends one opening and one closing time. They used to be accepted and
 * silently dropped, so every refresh brought the old hours back.
 */
class WorkspaceBusinessHoursSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Hours Save Restaurant',
            'slug' => 'hours-save-'.uniqid(),
            'type' => 'restaurant',
            'timezone' => 'Asia/Karachi',
        ]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->user->id, 'role' => 'owner']);
    }

    private function api(): static
    {
        $token = $this->user->createToken('t')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$token}")->withHeader('X-Business-Id', $this->business->id);
    }

    private function seedWeek(string $open, string $close, array $closedDays = []): void
    {
        for ($d = 0; $d <= 6; $d++) {
            BusinessHour::create([
                'business_id' => $this->business->id,
                'day_of_week' => $d,
                'open_time' => $open,
                'close_time' => $close,
                'is_closed' => in_array($d, $closedDays, true),
            ]);
        }
    }

    public function test_saved_times_are_returned_after_a_reload(): void
    {
        $this->seedWeek('12:00:00', '03:00:00');

        $this->api()->patchJson('/api/v1/workspace', ['opening_time' => '09:30', 'closing_time' => '23:15'])->assertOk();

        $data = $this->api()->getJson('/api/v1/workspace')->assertOk()->json('data');
        $this->assertSame('9:30 AM', $data['opening_time']);
        $this->assertSame('11:15 PM', $data['closing_time']);
        $this->assertSame('09:30', $data['opening_time_24h']);
        $this->assertSame('23:15', $data['closing_time_24h']);
        $this->assertSame(7, BusinessHour::where('business_id', $this->business->id)->where('open_time', '09:30:00')->where('close_time', '23:15:00')->count());
    }

    public function test_the_form_value_can_be_sent_back_unchanged_in_either_format(): void
    {
        $this->seedWeek('12:00:00', '03:00:00');

        foreach ([['12:00', '03:00'], ['12:00 PM', '3:00 AM'], ['12:00:00', '03:00:00']] as [$open, $close]) {
            $this->api()->patchJson('/api/v1/workspace', ['opening_time' => $open, 'closing_time' => $close])->assertOk();
            $data = $this->api()->getJson('/api/v1/workspace')->json('data');
            $this->assertSame('12:00', $data['opening_time_24h'], "{$open} / {$close}");
            $this->assertSame('03:00', $data['closing_time_24h'], "{$open} / {$close}");
        }
    }

    public function test_a_day_marked_closed_stays_closed(): void
    {
        $this->seedWeek('10:00:00', '22:00:00', [5]);

        $this->api()->patchJson('/api/v1/workspace', ['opening_time' => '11:00', 'closing_time' => '21:00'])->assertOk();

        $friday = BusinessHour::where('business_id', $this->business->id)->where('day_of_week', 5)->first();
        $this->assertTrue($friday->is_closed);
        $this->assertSame('11:00:00', $friday->open_time);
        $this->assertFalse((bool) BusinessHour::where('business_id', $this->business->id)->where('day_of_week', 2)->value('is_closed'));
    }

    public function test_a_business_with_no_hours_yet_gets_seven_open_days(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['opening_time' => '10:00', 'closing_time' => '22:00'])->assertOk();

        $rows = BusinessHour::where('business_id', $this->business->id)->get();
        $this->assertCount(7, $rows);
        $this->assertSame(0, $rows->where('is_closed', true)->count());
        $this->assertSame('10:00', $this->api()->getJson('/api/v1/workspace')->json('data.opening_time_24h'));
    }

    public function test_a_late_night_closing_time_is_kept(): void
    {
        $this->api()->patchJson('/api/v1/workspace', ['opening_time' => '12:00', 'closing_time' => '03:00'])->assertOk();

        $this->assertSame('03:00', $this->api()->getJson('/api/v1/workspace')->json('data.closing_time_24h'));
    }

    public function test_blank_times_leave_the_saved_hours_alone(): void
    {
        $this->seedWeek('10:00:00', '22:00:00');

        $this->api()->patchJson('/api/v1/workspace', ['opening_time' => null, 'closing_time' => null, 'prep_time_minutes' => 25])->assertOk();

        $this->assertSame(7, BusinessHour::where('business_id', $this->business->id)->where('open_time', '10:00:00')->count());
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function invalidTimes(): array
    {
        return [
            'only opening' => [['opening_time' => '10:00']],
            'only closing' => [['closing_time' => '22:00']],
            'not a time' => [['opening_time' => 'abc', 'closing_time' => '22:00']],
            'hour 25' => [['opening_time' => '25:00', 'closing_time' => '22:00']],
            'same time' => [['opening_time' => '10:00', 'closing_time' => '10:00']],
        ];
    }

    /** @dataProvider invalidTimes */
    public function test_invalid_times_are_rejected_and_nothing_changes(array $payload): void
    {
        $this->seedWeek('10:00:00', '22:00:00');

        $this->api()->patchJson('/api/v1/workspace', $payload)->assertStatus(422);

        $this->assertSame(7, BusinessHour::where('business_id', $this->business->id)->where('open_time', '10:00:00')->count());
    }

    public function test_the_clock_parser(): void
    {
        $this->assertSame('09:05:00', WorkspaceService::normalizeClockTime('9:05'));
        $this->assertSame('00:30:00', WorkspaceService::normalizeClockTime('12:30 AM'));
        $this->assertSame('12:30:00', WorkspaceService::normalizeClockTime('12:30 pm'));
        $this->assertSame('15:00', WorkspaceService::normalizeClockTime('3:00 PM', 'H:i'));
        $this->assertNull(WorkspaceService::normalizeClockTime(''));
        $this->assertNull(WorkspaceService::normalizeClockTime(null));
        $this->assertNull(WorkspaceService::normalizeClockTime('13:00 PM'));
        $this->assertNull(WorkspaceService::normalizeClockTime('24:00'));
    }
}
