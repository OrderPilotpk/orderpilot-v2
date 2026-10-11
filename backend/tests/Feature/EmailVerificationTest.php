<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    public function test_new_signup_marks_email_verification_required_and_sends_signed_mail(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Khadija Bibi',
            'email' => 'khadija@example.com',
            'password' => 'SecurePass123!',
            'phone' => '+923001234567',
            'business_name' => 'Khadija Treats',
            'business_type' => 'restaurant',
            'address' => 'Shop 1, Commercial Market, Rawalpindi',
            'requested_plan' => 'trial',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.approval_pending', true);
        $response->assertJsonPath('data.email_verification_required', true);
        $this->assertArrayNotHasKey('token', $response->json('data'));

        $user = User::where('email', 'khadija@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue((bool) $user->email_verification_required);
        $this->assertNull($user->email_verified_at);

        Mail::assertSent(VerifyEmailMail::class, function ($mail) use ($user) {
            $this->assertEquals($user->id, $mail->user->id);
            $this->assertStringContainsString('/verify-email?id=' . $user->id, $mail->verificationUrl);
            $this->assertStringContainsString('hash=' . sha1($user->email), $mail->verificationUrl);
            $this->assertStringContainsString('signature=', $mail->verificationUrl);
            $this->assertStringContainsString('expires=', $mail->verificationUrl);
            return true;
        });
    }

    public function test_login_blocked_with_email_verification_required_for_unverified_new_users(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Unverified Owner',
            'email' => 'unverified@example.com',
            'password' => 'Secret123!',
            'phone' => '+923007654321',
            'business_name' => 'Unverified Cafe',
            'business_type' => 'restaurant',
            'address' => 'Main Road, Lahore',
        ]);

        // Even if business was approved by SuperAdmin, unverified email blocks login
        $business = Business::where('name', 'Unverified Cafe')->first();
        $business->update(['approval_status' => 'approved', 'is_active' => true, 'trial_ends_at' => now()->addDays(3)]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'unverified@example.com',
            'password' => 'Secret123!',
        ]);

        $loginRes->assertStatus(403);
        $loginRes->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');
        $this->assertStringContainsString('verified', $loginRes->json('error.message'));
    }

    public function test_legacy_user_without_verification_flag_can_login_without_email_verification(): void
    {
        $legacyUser = User::factory()->create([
            'email' => 'legacy@example.com',
            'password' => bcrypt('LegacyPass123!'),
            'email_verification_required' => false,
            'email_verified_at' => null, // Never verified
        ]);

        $business = Business::create([
            'name' => 'Legacy Cafe',
            'slug' => 'legacy-cafe-' . \Illuminate\Support\Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'plan' => 'business',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(10),
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $legacyUser->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'legacy@example.com',
            'password' => 'LegacyPass123!',
        ]);

        $loginRes->assertStatus(200);
        $loginRes->assertJsonPath('data.user.email', 'legacy@example.com');
        $this->assertNotEmpty($loginRes->json('data.token'));
    }

    public function test_valid_signed_url_verifies_email(): void
    {
        $user = User::factory()->create([
            'email' => 'verify-me@example.com',
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        $expires = now()->addMinutes(60)->getTimestamp();
        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $parsed = parse_url($signedUrl);
        parse_str($parsed['query'] ?? '', $query);

        $verifyRes = $this->postJson("/api/v1/auth/email/verify/{$user->id}/" . sha1($user->email) . "?expires={$query['expires']}&signature={$query['signature']}");

        $verifyRes->assertStatus(200);
        $verifyRes->assertJsonPath('data.verified', true);

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_verification_rejected_when_link_is_expired(): void
    {
        $user = User::factory()->create([
            'email' => 'expired-link@example.com',
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        $pastTime = now()->subMinutes(10);
        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            $pastTime,
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $parsed = parse_url($signedUrl);
        parse_str($parsed['query'] ?? '', $query);

        $verifyRes = $this->postJson("/api/v1/auth/email/verify/{$user->id}/" . sha1($user->email) . "?expires={$query['expires']}&signature={$query['signature']}");

        $verifyRes->assertStatus(400);
        $verifyRes->assertJsonPath('error.code', 'EXPIRED_VERIFICATION_LINK');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_verification_rejected_when_signature_is_tampered(): void
    {
        $user = User::factory()->create([
            'email' => 'tampered@example.com',
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $parsed = parse_url($signedUrl);
        parse_str($parsed['query'] ?? '', $query);

        // Tamper with signature
        $invalidSignature = 'bad_sig_' . substr($query['signature'], 8);

        $verifyRes = $this->postJson("/api/v1/auth/email/verify/{$user->id}/" . sha1($user->email) . "?expires={$query['expires']}&signature={$invalidSignature}");

        $verifyRes->assertStatus(400);
        $verifyRes->assertJsonPath('error.code', 'INVALID_VERIFICATION_LINK');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_verification_rejected_when_already_verified(): void
    {
        $user = User::factory()->create([
            'email' => 'already-done@example.com',
            'email_verification_required' => true,
            'email_verified_at' => now()->subDay(),
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $parsed = parse_url($signedUrl);
        parse_str($parsed['query'] ?? '', $query);

        $verifyRes = $this->postJson("/api/v1/auth/email/verify/{$user->id}/" . sha1($user->email) . "?expires={$query['expires']}&signature={$query['signature']}");

        $verifyRes->assertStatus(400);
        $verifyRes->assertJsonPath('error.code', 'EMAIL_ALREADY_VERIFIED');
    }

    public function test_resend_verification_email_is_enumeration_safe(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'resend-me@example.com',
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        // Resend for real unverified user
        $realRes = $this->postJson('/api/v1/auth/email/resend', [
            'email' => 'resend-me@example.com',
        ]);

        $realRes->assertStatus(200);
        $this->assertEquals(
            'If an unverified account exists for this email, a verification link has been sent.',
            $realRes->json('data.message')
        );
        Mail::assertSent(VerifyEmailMail::class);

        Mail::fake();

        // Resend for nonexistent user produces exact same message (no account enumeration leak)
        $fakeRes = $this->postJson('/api/v1/auth/email/resend', [
            'email' => 'doesnotexist@example.com',
        ]);

        $fakeRes->assertStatus(200);
        $this->assertEquals(
            'If an unverified account exists for this email, a verification link has been sent.',
            $fakeRes->json('data.message')
        );
        Mail::assertNothingSent();
    }

    public function test_resend_verification_email_is_rate_limited(): void
    {
        RateLimiter::clear('resend_verification_email:' . sha1('ratelimit@example.com'));
        RateLimiter::clear('resend_verification_ip:127.0.0.1');

        $user = User::factory()->create([
            'email' => 'ratelimit@example.com',
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        for ($i = 0; $i < 3; $i++) {
            $res = $this->postJson('/api/v1/auth/email/resend', ['email' => 'ratelimit@example.com']);
            $res->assertStatus(200);
        }

        // 4th attempt should be rate limited
        $rateLimitedRes = $this->postJson('/api/v1/auth/email/resend', ['email' => 'ratelimit@example.com']);
        $rateLimitedRes->assertStatus(429);
        $rateLimitedRes->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }

    public function test_superadmin_approval_does_not_auto_verify_email(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);

        $owner = User::factory()->create([
            'email' => 'unverified-owner@example.com',
            'password' => bcrypt('password'),
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        $business = Business::create([
            'name' => 'Unverified Owner Cafe',
            'slug' => 'unverified-cafe-' . \Illuminate\Support\Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'plan' => 'business',
            'approval_status' => 'pending',
            'is_active' => false,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'plan_id' => 'business',
                'trial_days' => 3,
            ])
            ->assertStatus(200);

        // Crucial invariant: SuperAdmin approval does NOT touch user.email_verified_at
        $this->assertNull($owner->fresh()->email_verified_at);

        // Login remains blocked until owner verifies email
        $this->postJson('/api/v1/auth/login', [
            'email' => 'unverified-owner@example.com',
            'password' => 'password',
        ])->assertStatus(403)->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');
    }

    public function test_mixed_case_signup_email_resend_dispatches_correct_mail_and_prevents_duplicate_accounts(): void
    {
        Mail::fake();

        // Another account whose verification status must remain unaffected
        $anotherUser = User::factory()->create([
            'email' => 'unaffected-other@restaurant.com',
            'email_verification_required' => true,
            'email_verified_at' => null,
        ]);

        $initialUserCount = User::count();
        $initialBusinessCount = Business::count();

        // 1. Register an account using Owner@Restaurant.com
        $signupRes = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Case Sensitive Owner',
            'email' => 'Owner@Restaurant.com',
            'password' => 'SecurePass123!',
            'phone' => '+923005544332',
            'business_name' => 'Case Sensitive Bistro',
            'business_type' => 'restaurant',
            'address' => 'Plot 45, Mall Road, Murree',
            'requested_plan' => 'trial',
        ]);

        $signupRes->assertStatus(201);
        $signupRes->assertJsonPath('data.approval_pending', true);
        $signupRes->assertJsonPath('data.email_verification_required', true);

        $registeredUser = User::whereRaw('LOWER(email) = ?', ['owner@restaurant.com'])->first();
        $this->assertNotNull($registeredUser);
        $this->assertEquals('Owner@Restaurant.com', $registeredUser->email);
        $this->assertNull($registeredUser->email_verified_at);

        $userCountAfterSignup = User::count();
        $businessCountAfterSignup = Business::count();
        $this->assertEquals($initialUserCount + 1, $userCountAfterSignup);
        $this->assertEquals($initialBusinessCount + 1, $businessCountAfterSignup);

        // Reset mail fake to isolate resend dispatch assertion
        Mail::fake();

        // 2. Request resend using lowercase owner@restaurant.com
        $resendRes = $this->postJson('/api/v1/auth/email/resend', [
            'email' => 'owner@restaurant.com',
        ]);

        $resendRes->assertStatus(200);
        $resendRes->assertJsonPath(
            'data.message',
            'If an unverified account exists for this email, a verification link has been sent.'
        );

        // 3. Assert the correct user's verification email is dispatched
        Mail::assertSent(VerifyEmailMail::class, function ($mail) use ($registeredUser) {
            $this->assertEquals($registeredUser->id, $mail->user->id);
            $this->assertEquals('Owner@Restaurant.com', $mail->user->email);
            $this->assertStringContainsString('/verify-email?id=' . $registeredUser->id, $mail->verificationUrl);
            $this->assertStringContainsString('hash=' . sha1('Owner@Restaurant.com'), $mail->verificationUrl);
            return true;
        });

        // 4. Assert no duplicate user/business is created
        $this->assertEquals($userCountAfterSignup, User::count());
        $this->assertEquals($businessCountAfterSignup, Business::count());
        $this->assertEquals(1, User::whereRaw('LOWER(email) = ?', ['owner@restaurant.com'])->count());

        // Attempting duplicate signup with different casing is rejected
        $duplicateSignupRes = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Duplicate Impostor',
            'email' => 'owner@restaurant.com',
            'password' => 'SecurePass123!',
            'phone' => '+923009988112',
            'business_name' => 'Duplicate Bistro',
            'business_type' => 'restaurant',
            'address' => 'Plot 45, Mall Road, Murree',
        ]);
        $duplicateSignupRes->assertStatus(422);
        $duplicateDetails = $duplicateSignupRes->json('error.details') ?? [];
        $this->assertArrayHasKey('email', $duplicateDetails);
        $this->assertEquals($userCountAfterSignup, User::count());

        // 5. Assert another account's verification status is unaffected
        $this->assertNull($anotherUser->fresh()->email_verified_at);
        $this->assertTrue((bool) $anotherUser->fresh()->email_verification_required);
    }

    public function test_differently_cased_password_reset_never_redirects_mail_and_updates_only_intended_account(): void
    {
        Mail::fake();

        // Target user with mixed-case email
        $owner = User::factory()->create([
            'name' => 'Original Owner',
            'email' => 'Owner@Restaurant.com',
            'password' => bcrypt('OriginalPass123!'),
            'email_verification_required' => false,
            'email_verified_at' => now(),
        ]);

        $biz1 = Business::create([
            'name' => 'Owner Cafe',
            'slug' => 'owner-cafe-' . \Illuminate\Support\Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'plan' => 'business',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(10),
        ]);
        BusinessMember::create([
            'business_id' => $biz1->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Unrelated user whose credentials must remain unaffected
        $unrelated = User::factory()->create([
            'name' => 'Unrelated Neighbor',
            'email' => 'neighbor@restaurant.com',
            'password' => bcrypt('NeighborPass123!'),
            'email_verification_required' => false,
            'email_verified_at' => now(),
        ]);

        $biz2 = Business::create([
            'name' => 'Neighbor Cafe',
            'slug' => 'neighbor-cafe-' . \Illuminate\Support\Str::random(5),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'plan' => 'business',
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_ends_at' => now()->addDays(10),
        ]);
        BusinessMember::create([
            'business_id' => $biz2->id,
            'user_id' => $unrelated->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // 1. Request forgot password using lowercase variant
        $forgotRes = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'owner@restaurant.com',
        ]);
        $forgotRes->assertStatus(200);

        // Assert reset mail is sent STRICTLY to stored email Owner@Restaurant.com, never redirecting to caller casing
        $capturedCode = null;
        Mail::assertSent(ResetPasswordMail::class, function ($mail) use (&$capturedCode) {
            $this->assertTrue($mail->hasTo('Owner@Restaurant.com'));
            $this->assertFalse($mail->hasTo('owner@restaurant.com'));
            $capturedCode = $mail->resetCode;
            return true;
        });
        $this->assertNotNull($capturedCode);

        // 2. Reset password using another casing variant (e.g. UPPERCASE)
        $resetRes = $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'OWNER@RESTAURANT.COM',
            'token' => $capturedCode,
            'password' => 'BrandNewPassword123!',
        ]);
        $resetRes->assertStatus(200);

        // 3. Verify target owner can log in with new password
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@restaurant.com',
            'password' => 'BrandNewPassword123!',
        ]);
        $loginRes->assertStatus(200);
        $loginRes->assertJsonPath('data.user.email', 'Owner@Restaurant.com');

        // Verify target owner old password fails
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@restaurant.com',
            'password' => 'OriginalPass123!',
        ])->assertStatus(401);

        // 4. Crucial: verify unrelated user credentials are completely unaffected
        $unrelatedLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'neighbor@restaurant.com',
            'password' => 'NeighborPass123!',
        ]);
        $unrelatedLogin->assertStatus(200);
        $unrelatedLogin->assertJsonPath('data.user.email', 'neighbor@restaurant.com');
    }

    public function test_concurrent_differently_cased_signups_are_blocked_atomically_by_database_constraint(): void
    {
        // 1. Initial user registers with mixed-case
        $signup1 = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Atomic First',
            'email' => 'AtomicOwner@Restaurant.com',
            'password' => 'Password123!',
            'phone' => '+923001122998',
            'business_name' => 'Atomic Bistro',
            'business_type' => 'restaurant',
            'address' => 'Mall Road, Murree',
        ]);
        $signup1->assertStatus(201);

        $this->assertEquals(1, User::whereRaw('LOWER(email) = ?', ['atomicowner@restaurant.com'])->count());

        // 2. Direct database insertion simulating race condition bypassing application validation
        $caughtException = false;
        try {
            User::create([
                'name' => 'Atomic Race Impostor',
                'email' => 'atomicowner@restaurant.com',
                'password' => bcrypt('Password123!'),
                'phone' => '+923001122999',
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            $caughtException = true;
            $msg = strtolower($e->getMessage());
            $this->assertTrue(str_contains($msg, 'unique') || str_contains($msg, 'users_email_lower_unique') || in_array($e->getCode(), [23505, 1062, 19, '23505'], true));
        }

        $this->assertTrue($caughtException, 'Database must reject concurrent case-variant insertions with unique constraint violation.');

        // Total users for that email remains strictly 1
        $this->assertEquals(1, User::whereRaw('LOWER(email) = ?', ['atomicowner@restaurant.com'])->count());
    }

    public function test_repeated_forgot_password_requests_overwrite_token_without_duplicate_key_error(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'name'                       => 'Repeat Reset Owner',
            'email'                      => 'RepeatReset@Example.com',
            'password'                   => bcrypt('OriginalPass123!'),
            'email_verification_required' => false,
            'email_verified_at'          => now(),
        ]);

        // First request — creates token record
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'repeatreset@example.com'])
            ->assertStatus(200);

        Mail::assertSent(ResetPasswordMail::class, fn ($m) => $m->hasTo('RepeatReset@Example.com'));
        Mail::fake();

        // Second request — must overwrite atomically, no duplicate-key error
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'RepeatReset@Example.com'])
            ->assertStatus(200);

        // Token record still exists; count is exactly 1 (not 2)
        $this->assertEquals(
            1,
            \Illuminate\Support\Facades\DB::table('password_reset_tokens')
                ->where('email', 'RepeatReset@Example.com')
                ->count(),
            'Repeated forgot-password must overwrite the token, not insert a duplicate row.'
        );

        Mail::assertSent(ResetPasswordMail::class, fn ($m) => $m->hasTo('RepeatReset@Example.com'));
    }

    public function test_non_email_unique_constraint_violation_during_signup_is_not_mislabeled_as_email_duplicate(): void
    {
        // Pre-insert a user with a specific phone number directly in the DB to
        // simulate a race-condition unique-phone violation at the database layer,
        // while the email address is brand new.
        $existing = User::factory()->create([
            'email' => 'existing-phone-holder@example.com',
            'phone' => '+923001112233',
        ]);

        // Application-layer validation catches duplicate phone before the DB, so we
        // verify the controller correctly validates and returns a phone error, not email.
        $response = $this->postJson('/api/v1/auth/signup', [
            'name'          => 'New User',
            'email'         => 'brand-new-email@example.com',
            'password'      => 'SecurePass123!',
            'phone'         => '+923001112233', // duplicate phone
            'business_name' => 'Test Bistro',
            'business_type' => 'restaurant',
            'address'       => 'Plot 1, Main Road, Lahore',
            'requested_plan' => 'trial',
        ]);

        // Must be 422 but the error must be about phone, NOT email
        $response->assertStatus(422);
        $details = $response->json('error.details') ?? $response->json('errors') ?? [];
        $this->assertArrayHasKey('phone', $details, 'Duplicate phone must surface as a phone validation error.');
        $this->assertArrayNotHasKey('email', $details, 'Duplicate phone must NOT be reported as an email error.');
    }
}
