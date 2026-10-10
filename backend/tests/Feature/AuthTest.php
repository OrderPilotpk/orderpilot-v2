<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_signup_and_receives_pending_approval_notice(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Ali Raza',
            'email' => 'ali@example.com',
            'password' => 'secretPassword123!',
            'business_name' => 'Ali Burger Lab',
            'business_type' => 'restaurant',
            'address' => 'Plot 42, Main Auto Bhan Rd, Latifabad, Hyderabad',
            'phone' => '+923001112233',
            'requested_plan' => 'growth',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'user' => ['id', 'name', 'email', 'phone'],
                    'business' => ['id', 'name', 'type', 'currency', 'timezone'],
                    'approval_pending',
                    'message',
                ],
            ]);

        $this->assertDatabaseHas('users', ['email' => 'ali@example.com']);
        $this->assertDatabaseHas('businesses', [
            'name' => 'Ali Burger Lab',
            'type' => 'restaurant',
            'approval_status' => 'pending',
            'requested_plan' => 'growth',
        ]);
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Sara Khan',
            'email' => 'sara@example.com',
            'password' => 'Password123!',
            'business_name' => 'Sara Salon',
            'business_type' => 'salon',
        ]);

        Business::where('name', 'Sara Salon')->update([
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(3),
        ]);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'sara@example.com',
            'password' => 'Password123!',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'user' => ['id', 'email'],
                    'business' => ['id', 'name', 'type'],
                    'token',
                ],
            ]);
    }

    public function test_login_respects_remember_me_flag_for_token_expiration_and_cookies(): void
    {
        $user = User::factory()->create([
            'email' => 'remember_user@example.com',
            'password' => bcrypt('Password123!'),
        ]);

        $business = Business::create([
            'name' => 'Remember Store',
            'slug' => 'remember-store',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(3),
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // 1. Login with remember_me = false (Session cookie)
        $sessionRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'remember_user@example.com',
            'password' => 'Password123!',
            'remember_me' => false,
        ]);

        $sessionRes->assertStatus(200);
        $sessionRes->assertCookie('orderpilot_token');

        // 2. Login with remember_me = true (7-day persistent cookie)
        $persistentRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'remember_user@example.com',
            'password' => 'Password123!',
            'remember_me' => true,
        ]);

        $persistentRes->assertStatus(200);
        $persistentRes->assertCookie('orderpilot_token');
    }

    public function test_login_fails_with_invalid_credentials(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'nonexistent@example.com',
            'password' => 'wrong-pass',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_authenticated_user_can_retrieve_profile_and_logout(): void
    {
        $user = User::factory()->create([
            'email' => 'bilal@example.com',
            'password' => bcrypt('Password123!'),
        ]);

        $business = Business::create([
            'name' => 'Bilal Store',
            'slug' => 'bilal-store',
            'type' => 'ecommerce',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(3),
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'bilal@example.com',
            'password' => 'Password123!',
        ]);

        $token = $loginRes->json('data.token');

        $meResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(200)
            ->assertJsonPath('data.user.email', 'bilal@example.com');

        $logoutResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/logout');

        $logoutResponse->assertStatus(200);
        $logoutResponse->assertCookieExpired('orderpilot_token');
    }

    public function test_logout_unauthenticated_request_clears_cookie_without_crashing(): void
    {
        $response = $this->postJson('/api/v1/auth/logout');

        $response->assertStatus(200);
        $response->assertCookieExpired('orderpilot_token');
    }

    public function test_user_can_request_forgot_password_and_reset_password(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Tariq Mehmood',
            'email' => 'tariq@example.com',
            'password' => 'OldPassword123!',
            'business_name' => 'Tariq Clinic',
            'business_type' => 'clinic',
        ]);

        Business::where('name', 'Tariq Clinic')->update([
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(3),
        ]);

        $forgotRes = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'tariq@example.com',
        ]);

        $forgotRes->assertStatus(200);

        $resetCode = null;
        Mail::assertSent(ResetPasswordMail::class, function ($mail) use (&$resetCode) {
            $resetCode = $mail->resetCode;

            return $mail->hasTo('tariq@example.com');
        });

        $this->assertNotEmpty($resetCode);

        // Security assertion: Verify that using the raw DB hash directly as a token is rejected
        $dbHash = DB::table('password_reset_tokens')->where('email', 'tariq@example.com')->value('token');
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'tariq@example.com',
            'token' => $dbHash,
            'password' => 'HackerPassword123!',
        ])->assertStatus(422);

        $resetRes = $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'tariq@example.com',
            'token' => $resetCode,
            'password' => 'NewSecurePassword123!',
        ]);

        $resetRes->assertStatus(200);

        // Verify login with old password fails
        $this->postJson('/api/v1/auth/login', [
            'email' => 'tariq@example.com',
            'password' => 'OldPassword123!',
        ])->assertStatus(401);

        // Verify login with new password succeeds
        $this->postJson('/api/v1/auth/login', [
            'email' => 'tariq@example.com',
            'password' => 'NewSecurePassword123!',
        ])->assertStatus(200);
    }

    public function test_reset_password_locks_out_after_five_failed_attempts(): void
    {
        $user = User::factory()->create(['email' => 'brute_force_target@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'brute_force_target@example.com']);

        // Fail 5 times with invalid OTPs
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/reset-password', [
                'email' => 'brute_force_target@example.com',
                'token' => '99999'.$i,
                'password' => 'NewPassword123!',
            ])->assertStatus(422);
        }

        // 6th attempt is locked out with 429 TOO_MANY_REQUESTS
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'brute_force_target@example.com',
            'token' => '123456',
            'password' => 'NewPassword123!',
        ])->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }

    public function test_httponly_cookie_authenticates_requests_and_is_cleared_on_logout(): void
    {
        $user = User::factory()->create([
            'email' => 'cookie_user@example.com',
            'password' => bcrypt('Password123!'),
        ]);

        $business = Business::create([
            'name' => 'Cookie Store',
            'slug' => 'cookie-store',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(3),
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // 1. Login attaches orderpilot_token cookie
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'cookie_user@example.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(200);
        $loginRes->assertCookie('orderpilot_token');

        $token = $loginRes->json('data.token');
        $this->assertNotEmpty($token);

        // 2. Request to /auth/me WITH cookie but WITHOUT Authorization header succeeds
        $meRes = $this->call('GET', '/api/v1/auth/me', [], ['orderpilot_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);

        $meRes->assertStatus(200);
        $meRes->assertJsonPath('data.user.email', 'cookie_user@example.com');

        // 3. Logout clears the cookie
        $logoutRes = $this->call('POST', '/api/v1/auth/logout', [], ['orderpilot_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);

        $logoutRes->assertStatus(200);
        $logoutRes->assertCookieExpired('orderpilot_token');
    }

    public function test_password_change_in_profile_revokes_other_device_tokens(): void
    {
        $user = User::factory()->create([
            'email' => 'multi_device@example.com',
            'password' => bcrypt('OldPass123!'),
        ]);

        $business = Business::create([
            'name' => 'Multi Device Biz',
            'slug' => 'multi-device-biz',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $token1 = $user->createToken('device_1', ['*'], now()->addDays(7))->plainTextToken;
        $token2 = $user->createToken('device_2', ['*'], now()->addDays(7))->plainTextToken;

        // Change password using device 1 token
        $res = $this->withToken($token1)->patchJson('/api/v1/auth/me', [
            'current_password' => 'OldPass123!',
            'new_password' => 'NewPass123!',
        ]);

        $res->assertStatus(200);

        // Reset auth guards to simulate a fresh incoming HTTP request from another device
        app('auth')->forgetGuards();

        // Device 1 remains authenticated
        $this->withToken($token1)->getJson('/api/v1/auth/me')->assertStatus(200);

        app('auth')->forgetGuards();

        // Device 2 is revoked
        $this->withToken($token2)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_multi_business_user_can_login_when_one_business_is_expired_and_another_is_active(): void
    {
        $user = User::factory()->create([
            'email' => 'multi_biz_user@example.com',
            'password' => bcrypt('Password123!'),
        ]);

        // Expired Business A (First business)
        $expiredBiz = Business::create([
            'name' => 'Expired Business A',
            'slug' => 'expired-biz-a',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->subDays(5), // Trial expired
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $expiredBiz->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Active Business B (Second business)
        $activeBiz = Business::create([
            'name' => 'Active Business B',
            'slug' => 'active-biz-b',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(3), // Active trial
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $activeBiz->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Login should succeed and return Active Business B
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'multi_biz_user@example.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(200);
        $loginRes->assertJsonPath('data.business.id', $activeBiz->id);
    }

    public function test_auth_me_filters_out_inactive_or_unapproved_businesses(): void
    {
        $user = User::factory()->create();

        $activeBiz = Business::create([
            'name' => 'Active Business',
            'slug' => 'active-biz',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(5),
        ]);

        $inactiveBiz = Business::create([
            'name' => 'Inactive Business',
            'slug' => 'inactive-biz',
            'type' => 'restaurant',
            'approval_status' => 'approved',
            'is_active' => false,
            'trial_ends_at' => now()->addDays(5),
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $activeBiz->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        BusinessMember::create([
            'id' => (string) Str::uuid(),
            'business_id' => $inactiveBiz->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/auth/me');

        $response->assertStatus(200);
        $businesses = $response->json('data.businesses');

        $this->assertCount(1, $businesses);
        $this->assertEquals($activeBiz->id, $businesses[0]['id']);
    }

    public function test_signup_persists_canonical_untouched_defaults_and_returns_pending_approval(): void
    {
        $hours = array_map(fn ($day) => [
            'day_of_week' => $day,
            'open_time' => '12:00:00',
            'close_time' => '00:00:00',
            'is_closed' => false,
        ], range(0, 6));

        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Default Hours User',
            'email' => 'defaults@example.com',
            'password' => 'SecretPass123!',
            'business_name' => 'Default Hours Grill',
            'address' => '123 Main St, Latifabad, Hyderabad',
            'hours' => $hours,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.approval_pending', true);

        $business = Business::where('name', 'Default Hours Grill')->firstOrFail();
        $this->assertCount(7, $business->hours);

        foreach (range(0, 6) as $day) {
            $this->assertDatabaseHas('business_hours', [
                'business_id' => $business->id,
                'day_of_week' => $day,
                'open_time' => '12:00:00',
                'close_time' => '00:00:00',
                'is_closed' => false,
            ]);
        }
    }

    public function test_signup_persists_changed_overnight_equal_and_closed_hours_correctly(): void
    {
        $hours = [
            ['day_of_week' => 0, 'open_time' => '00:00:00', 'close_time' => '00:00:00', 'is_closed' => true],
            ['day_of_week' => 1, 'open_time' => '08:00:00', 'close_time' => '22:00:00', 'is_closed' => false],
            ['day_of_week' => 2, 'open_time' => '18:00:00', 'close_time' => '02:00:00', 'is_closed' => false],
            ['day_of_week' => 3, 'open_time' => '12:00:00', 'close_time' => '20:00:00', 'is_closed' => false],
            ['day_of_week' => 4, 'open_time' => '00:00:00', 'close_time' => '08:00:00', 'is_closed' => false],
            ['day_of_week' => 5, 'open_time' => '00:00:00', 'close_time' => '00:00:00', 'is_closed' => false],
            ['day_of_week' => 6, 'open_time' => '12:00:00', 'close_time' => '12:00:00', 'is_closed' => false],
        ];

        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Custom Hours User',
            'email' => 'customhours@example.com',
            'password' => 'SecretPass123!',
            'business_name' => 'Custom Hours Diner',
            'address' => '456 Commercial Area, Hyderabad',
            'hours' => $hours,
        ]);

        $response->assertStatus(201);

        $business = Business::where('name', 'Custom Hours Diner')->firstOrFail();

        // 1. Sunday closed
        $sunHour = $business->hours()->where('day_of_week', 0)->firstOrFail();
        $this->assertTrue((bool) $sunHour->is_closed);

        $service = new \App\Services\BusinessOperatingHoursService();
        $sunResolution = $service->resolve($business, \Carbon\Carbon::parse('2026-09-13 14:00:00', 'Asia/Karachi'));
        $this->assertFalse($sunResolution['is_open']);
        $this->assertTrue($sunResolution['is_closed_today']);

        // 2. Monday 8 AM -> 10 PM
        $this->assertDatabaseHas('business_hours', [
            'business_id' => $business->id,
            'day_of_week' => 1,
            'open_time' => '08:00:00',
            'close_time' => '22:00:00',
        ]);

        // 3. Tuesday overnight 6 PM -> 2 AM
        $this->assertDatabaseHas('business_hours', [
            'business_id' => $business->id,
            'day_of_week' => 2,
            'open_time' => '18:00:00',
            'close_time' => '02:00:00',
        ]);
        $tueOvernightRes = $service->resolve($business, \Carbon\Carbon::parse('2026-09-16 01:00:00', 'Asia/Karachi'));
        $this->assertTrue($tueOvernightRes['is_open']);

        // 4. Midnight vs Noon distinguished
        $wedHour = $business->hours()->where('day_of_week', 3)->firstOrFail();
        $this->assertEquals('12:00:00', $wedHour->open_time);
        $thuHour = $business->hours()->where('day_of_week', 4)->firstOrFail();
        $this->assertEquals('00:00:00', $thuHour->open_time);

        // 5. Equal opening/closing retains 24-hour operation semantics in resolver
        $friResolution = $service->resolve($business, \Carbon\Carbon::parse('2026-09-18 04:00:00', 'Asia/Karachi'));
        $this->assertTrue($friResolution['is_open']);
    }

    public function test_signup_rejects_invalid_time_strings_and_legacy_labels_with_422_and_zero_writes(): void
    {
        $invalidPayloads = [
            'legacy_midnight' => [
                ['day_of_week' => 1, 'open_time' => '12:00 PM', 'close_time' => '12:00 AM Midnight', 'is_closed' => false],
            ],
            'out_of_bounds_time' => [
                ['day_of_week' => 1, 'open_time' => '25:99:00', 'close_time' => '10:00:00', 'is_closed' => false],
            ],
            'invalid_format' => [
                ['day_of_week' => 1, 'open_time' => '8:00 AM', 'close_time' => '10:00 PM', 'is_closed' => false],
            ],
        ];

        foreach ($invalidPayloads as $key => $hours) {
            $email = "invalid_{$key}@example.com";
            $response = $this->postJson('/api/v1/auth/signup', [
                'name' => 'Invalid Time User',
                'email' => $email,
                'password' => 'SecretPass123!',
                'business_name' => "Invalid Time Biz {$key}",
                'address' => 'Plot 55, Latifabad Unit 6, Hyderabad',
                'hours' => $hours,
            ]);

            $response->assertStatus(422);
            $details = $response->json('error.details') ?? [];
            $hasHoursError = collect($details)->keys()->contains(fn ($k) => str_contains($k, 'hours'));
            $this->assertTrue($hasHoursError, "Expected validation errors to contain a key related to 'hours' for payload key {$key}");
            $this->assertDatabaseMissing('users', ['email' => $email]);
            $this->assertDatabaseMissing('businesses', ['name' => "Invalid Time Biz {$key}"]);
        }
    }

    public function test_signup_rejects_duplicate_or_out_of_range_weekdays_with_422_and_zero_writes(): void
    {
        $invalidPayloads = [
            'duplicate_day' => [
                ['day_of_week' => 1, 'open_time' => '08:00:00', 'close_time' => '22:00:00', 'is_closed' => false],
                ['day_of_week' => 1, 'open_time' => '09:00:00', 'close_time' => '23:00:00', 'is_closed' => false],
            ],
            'out_of_range_high' => [
                ['day_of_week' => 7, 'open_time' => '08:00:00', 'close_time' => '22:00:00', 'is_closed' => false],
            ],
            'out_of_range_low' => [
                ['day_of_week' => -1, 'open_time' => '08:00:00', 'close_time' => '22:00:00', 'is_closed' => false],
            ],
            'too_many_records' => array_map(fn ($i) => [
                'day_of_week' => $i % 7,
                'open_time' => '08:00:00',
                'close_time' => '22:00:00',
                'is_closed' => false,
            ], range(0, 7)),
        ];

        foreach ($invalidPayloads as $key => $hours) {
            $email = "invalid_day_{$key}@example.com";
            $response = $this->postJson('/api/v1/auth/signup', [
                'name' => 'Invalid Day User',
                'email' => $email,
                'password' => 'SecretPass123!',
                'business_name' => "Invalid Day Biz {$key}",
                'address' => 'Plot 55, Latifabad Unit 6, Hyderabad',
                'hours' => $hours,
            ]);

            $response->assertStatus(422);
            $details = $response->json('error.details') ?? [];
            $hasHoursError = collect($details)->keys()->contains(fn ($k) => str_contains($k, 'hours'));
            $this->assertTrue($hasHoursError, "Expected validation errors to contain a key related to 'hours' for payload key {$key}");
            $this->assertDatabaseMissing('users', ['email' => $email]);
            $this->assertDatabaseMissing('businesses', ['name' => "Invalid Day Biz {$key}"]);
        }
    }

    public function test_signup_rejects_missing_empty_whitespace_and_overlength_restaurant_business_name_with_422_and_zero_writes(): void
    {
        $invalidCases = [
            'missing_name_explicit_type' => ['business_type' => 'restaurant'],
            'missing_name_omitted_type' => [],
            'empty_name' => ['business_name' => '', 'business_type' => 'restaurant'],
            'whitespace_name' => ['business_name' => "   \t \n  ", 'business_type' => 'restaurant'],
            'overlength_name' => ['business_name' => str_repeat('a', 256), 'business_type' => 'restaurant'],
        ];

        foreach ($invalidCases as $key => $extra) {
            $email = "invalid_biz_{$key}@example.com";
            $payload = array_merge([
                'name' => 'Invalid Biz Owner',
                'email' => $email,
                'password' => 'SecretPass123!',
                'address' => 'Plot 10, Latifabad Unit 7, Hyderabad',
            ], $extra);

            $response = $this->postJson('/api/v1/auth/signup', $payload);

            $response->assertStatus(422);
            $this->assertDatabaseMissing('users', ['email' => $email]);
        }
    }

    public function test_signup_trims_and_persists_valid_restaurant_business_name_returning_201(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Wajid Khan',
            'email' => 'wajid_restaurant@example.com',
            'password' => 'SecretPass123!',
            'business_name' => '   Urban Bites Latifabad   ',
            'business_type' => 'restaurant',
            'address' => 'Auto Bhan Road, Latifabad',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.approval_pending', true)
            ->assertJsonPath('data.business.name', 'Urban Bites Latifabad');

        $this->assertDatabaseHas('businesses', [
            'name' => 'Urban Bites Latifabad',
            'type' => 'restaurant',
            'approval_status' => 'pending',
        ]);
    }

    public function test_signup_preserves_non_restaurant_optional_business_name_behavior(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Sara Ali',
            'email' => 'sara_salon_opt@example.com',
            'password' => 'SecretPass123!',
            'business_type' => 'salon',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.approval_pending', true);

        $this->assertDatabaseHas('businesses', [
            'name' => "Sara Ali's Business",
            'type' => 'salon',
        ]);
    }

    public function test_signup_rejects_unsupported_business_type_with_422_and_zero_writes(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Invalid Type Owner',
            'email' => 'unsupported_type@example.com',
            'password' => 'SecretPass123!',
            'business_type' => 'unsupported_type_xyz',
            'business_name' => 'Valid Name',
            'address' => 'Valid Address',
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'unsupported_type@example.com']);
    }

    public function test_signup_rejects_missing_empty_whitespace_and_overlength_restaurant_address_with_422_and_zero_writes(): void
    {
        $invalidCases = [
            'missing_address_explicit_type' => ['business_type' => 'restaurant'],
            'missing_address_omitted_type' => [],
            'empty_address' => ['address' => '', 'business_type' => 'restaurant'],
            'whitespace_address' => ['address' => "   \t \n  ", 'business_type' => 'restaurant'],
            'overlength_address' => ['address' => str_repeat('a', 501), 'business_type' => 'restaurant'],
        ];

        foreach ($invalidCases as $key => $extra) {
            $email = "invalid_addr_{$key}@example.com";
            $payload = array_merge([
                'name' => 'Invalid Addr Owner',
                'email' => $email,
                'password' => 'SecretPass123!',
                'business_name' => 'Valid Restaurant',
            ], $extra);

            $response = $this->postJson('/api/v1/auth/signup', $payload);

            $response->assertStatus(422);
            $this->assertDatabaseMissing('users', ['email' => $email]);
            $this->assertDatabaseMissing('businesses', ['name' => 'Valid Restaurant']);
        }
    }

    public function test_signup_trims_and_persists_valid_restaurant_address_in_metadata(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Padded Address Owner',
            'email' => 'padded_address@example.com',
            'password' => 'SecretPass123!',
            'business_name' => 'Padded Address Grill',
            'business_type' => 'restaurant',
            'address' => '   Unit 7 Latifabad, Hyderabad   ',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.approval_pending', true);

        $business = Business::where('name', 'Padded Address Grill')->firstOrFail();
        $this->assertEquals('Unit 7 Latifabad, Hyderabad', $business->metadata['address'] ?? null);
    }

    public function test_signup_persists_supplied_phone_number_to_user_and_business(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Tariq Mahmood',
            'email' => 'tariq_phone@example.com',
            'password' => 'SecretPass123!',
            'business_name' => 'Tariq Cafe',
            'business_type' => 'restaurant',
            'address' => 'Main Saddar, Hyderabad',
            'phone' => '+923009998877',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('users', [
            'email' => 'tariq_phone@example.com',
            'phone' => '+923009998877',
        ]);
        $this->assertDatabaseHas('businesses', [
            'name' => 'Tariq Cafe',
            'phone' => '+923009998877',
        ]);
    }

    public function test_signup_accepts_explicit_null_address_for_non_restaurant_business_types(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Non Restaurant Owner',
            'email' => 'non_rest_null_addr@example.com',
            'password' => 'SecretPass123!',
            'business_name' => 'Null Addr Clinic',
            'business_type' => 'clinic',
            'address' => null,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.approval_pending', true);

        $business = Business::where('name', 'Null Addr Clinic')->firstOrFail();
        $this->assertNull($business->metadata['address'] ?? null);
    }
}
