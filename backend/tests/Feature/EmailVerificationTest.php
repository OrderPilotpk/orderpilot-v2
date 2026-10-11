<?php

namespace Tests\Feature;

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
}
