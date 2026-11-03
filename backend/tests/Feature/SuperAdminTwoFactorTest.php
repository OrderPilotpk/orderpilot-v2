<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // the ASCII text 12345678901234567890

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.superadmin.two_factor_required' => true]);
    }

    private function superAdmin(bool $withTwoFactor = false): User
    {
        $user = User::create([
            'name' => 'Root', 'email' => 'root@example.com', 'password' => Hash::make('Str0ng!Pass'), 'is_superadmin' => true,
        ]);
        if ($withTwoFactor) {
            $user->forceFill(['two_factor_secret' => self::RFC_SECRET, 'two_factor_confirmed_at' => now()])->save();
        }

        return $user->fresh();
    }

    private function currentCode(): string
    {
        return Totp::code(self::RFC_SECRET, Totp::currentStep());
    }

    private function login(string $password = 'Str0ng!Pass')
    {
        return $this->postJson('/api/v1/auth/login', ['email' => 'root@example.com', 'password' => $password]);
    }

    public function test_totp_matches_the_rfc_6238_test_values(): void
    {
        $this->assertSame('287082', Totp::code(self::RFC_SECRET, Totp::currentStep(59)));
        $this->assertSame('081804', Totp::code(self::RFC_SECRET, Totp::currentStep(1111111109)));
        $this->assertSame('050471', Totp::code(self::RFC_SECRET, Totp::currentStep(1111111111)));
    }

    public function test_a_code_is_accepted_once_and_a_neighbour_step_is_tolerated(): void
    {
        $step = Totp::verify(self::RFC_SECRET, '287082', null, 59);
        $this->assertSame(1, $step);
        $this->assertNull(Totp::verify(self::RFC_SECRET, '287082', $step, 59), 'same code twice');
        $this->assertSame(1, Totp::verify(self::RFC_SECRET, '287082', null, 59 + 30), 'one step later still ok');
        $this->assertNull(Totp::verify(self::RFC_SECRET, '287082', null, 59 + 120), 'far later refused');
        $this->assertNull(Totp::verify(self::RFC_SECRET, 'abcdef', null, 59));
    }

    public function test_password_alone_does_not_sign_in_a_superadmin_with_two_factor(): void
    {
        $this->superAdmin(true);

        $response = $this->login()->assertOk();

        $this->assertTrue($response->json('data.two_factor_required'));
        $this->assertNull($response->json('data.token'));
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_the_code_completes_sign_in_with_a_short_session(): void
    {
        $this->superAdmin(true);
        $challenge = $this->login()->json('data.challenge');

        $response = $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->currentCode()])->assertOk();

        $this->assertNotEmpty($response->json('data.token'));
        $token = DB::table('personal_access_tokens')->first();
        $this->assertTrue(Carbon::parse($token->expires_at)->lt(now()->addHours(13)));

        // The same ticket cannot be used again.
        $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->currentCode()])->assertStatus(401);
    }

    public function test_a_wrong_code_five_times_burns_the_ticket(): void
    {
        $this->superAdmin(true);
        $challenge = $this->login()->json('data.challenge');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->currentCode()])->assertStatus(401);
    }

    public function test_new_tickets_cannot_keep_guessing_codes_for_the_same_account(): void
    {
        $this->superAdmin(true);
        // The per-minute limit of the whole auth group would stop this loop first.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        for ($i = 0; $i < 10; $i++) {
            $challenge = $this->login()->json('data.challenge');
            $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(401);
        }

        // Even the right code is refused until the pause is over.
        $challenge = $this->login()->json('data.challenge');
        $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $challenge, 'code' => $this->currentCode()])->assertStatus(401);
    }

    public function test_a_recovery_code_works_once(): void
    {
        $user = $this->superAdmin();
        Sanctum::actingAs($user);
        $setup = $this->postJson('/api/v1/auth/2fa/setup')->assertOk()->json('data');
        $codes = $this->postJson('/api/v1/auth/2fa/enable', ['code' => Totp::code($setup['secret'], Totp::currentStep())])->assertOk()->json('data.recovery_codes');
        $this->assertCount(8, $codes);

        $first = $this->login()->json('data.challenge');
        $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $first, 'code' => $codes[0]])->assertOk();

        $second = $this->login()->json('data.challenge');
        $this->postJson('/api/v1/auth/2fa/verify', ['challenge' => $second, 'code' => $codes[0]])->assertStatus(401);
    }

    public function test_setup_flow_enables_two_factor_only_with_a_right_code(): void
    {
        $user = $this->superAdmin();
        Sanctum::actingAs($user);

        $setup = $this->postJson('/api/v1/auth/2fa/setup')->assertOk()->json('data');
        $this->assertStringStartsWith('otpauth://totp/OrderPilot:', $setup['otpauth_uri']);

        $this->postJson('/api/v1/auth/2fa/enable', ['code' => '000000'])->assertStatus(422);
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());

        $this->postJson('/api/v1/auth/2fa/enable', ['code' => Totp::code($setup['secret'], Totp::currentStep())])->assertOk();
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        // Already on: it cannot be replaced from a stolen session.
        $this->postJson('/api/v1/auth/2fa/setup')->assertStatus(409);
    }

    public function test_the_superadmin_area_is_closed_until_two_factor_is_set_up(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/superadmin/businesses')->assertStatus(403)->assertJsonPath('error.code', 'TWO_FACTOR_SETUP_REQUIRED');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user.two_factor_setup_required', true);
    }

    public function test_the_superadmin_area_opens_with_two_factor_on(): void
    {
        Sanctum::actingAs($this->superAdmin(true));

        $this->getJson('/api/v1/superadmin/businesses')->assertOk();
    }

    public function test_the_switch_can_be_turned_off_for_local_work(): void
    {
        config(['security.superadmin.two_factor_required' => false]);
        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/superadmin/businesses')->assertOk();
    }

    public function test_wrong_passwords_pause_sign_in_for_that_email_and_address_only(): void
    {
        $this->superAdmin();

        for ($i = 0; $i < 5; $i++) {
            $this->login('wrong-password')->assertStatus(401);
        }

        $this->login('Str0ng!Pass')->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_LOGIN_ATTEMPTS');
        // A different network address is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->login('Str0ng!Pass')->assertOk();
    }

    public function test_the_emergency_command_removes_two_factor_and_sessions(): void
    {
        $user = $this->superAdmin(true);
        $user->createToken('t');

        $this->artisan('superadmin:reset-2fa', ['email' => 'root@example.com'])->assertSuccessful();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
        $this->assertSame(0, $user->tokens()->count());
    }
}
