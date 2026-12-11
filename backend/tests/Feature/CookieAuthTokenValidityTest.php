<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The HttpOnly login cookie is validated exactly like a bearer token: an expired token is
 * rejected and logging out revokes it, so a leaked cookie stops working.
 */
class CookieAuthTokenValidityTest extends TestCase
{
    use RefreshDatabase;

    private function login(): string
    {
        $user = User::factory()->create(['email' => 'cookie_validity@example.com', 'password' => bcrypt('Password123!')]);
        $business = Business::create(['name' => 'Cookie Validity Store', 'slug' => 'cookie-validity', 'type' => 'restaurant', 'approval_status' => 'approved', 'is_active' => true, 'trial_ends_at' => now()->addDays(3)]);
        BusinessMember::create(['id' => (string) Str::uuid(), 'business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        $token = $this->postJson('/api/v1/auth/login', ['email' => 'cookie_validity@example.com', 'password' => 'Password123!'])->assertOk()->json('data.token');
        $this->assertNotEmpty($token);

        return $token;
    }

    /** Each real request boots a fresh app; inside one test the auth guards would remember the previous user. */
    private function meWithCookie(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->call('GET', '/api/v1/auth/me', [], ['orderpilot_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    private function logoutWithCookie(string $token)
    {
        return $this->call('POST', '/api/v1/auth/logout', [], ['orderpilot_token' => $token], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);   // the SPA always sends this header (CSRF defence)
    }

    public function test_a_valid_cookie_still_authenticates(): void
    {
        $token = $this->login();

        $this->meWithCookie($token)->assertOk()->assertJsonPath('data.user.email', 'cookie_validity@example.com');
    }

    public function test_an_expired_token_in_the_cookie_is_rejected(): void
    {
        $token = $this->login();
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);

        $this->meWithCookie($token)->assertStatus(401);
    }

    public function test_a_token_older_than_the_global_expiry_in_the_cookie_is_rejected(): void
    {
        $token = $this->login();
        config(['sanctum.expiration' => 60]);
        DB::table('personal_access_tokens')->update(['expires_at' => null, 'created_at' => now()->subHours(2)]);

        $this->meWithCookie($token)->assertStatus(401);
    }

    public function test_the_same_expired_token_is_rejected_as_a_bearer_token_too(): void
    {
        $token = $this->login();
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);

        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])->assertStatus(401);
    }

    public function test_logout_with_the_cookie_revokes_the_token(): void
    {
        $token = $this->login();
        $this->assertSame(1, DB::table('personal_access_tokens')->count());

        $this->logoutWithCookie($token)->assertOk()->assertCookieExpired('orderpilot_token');

        $this->assertSame(0, DB::table('personal_access_tokens')->count(), 'The token row is deleted, not just the browser cookie.');
        $this->meWithCookie($token)->assertStatus(401);
    }

    public function test_logout_with_an_expired_cookie_does_not_crash_and_clears_the_cookie(): void
    {
        $token = $this->login();
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);

        $this->logoutWithCookie($token)->assertOk()->assertCookieExpired('orderpilot_token');
    }

    public function test_a_garbage_cookie_is_ignored(): void
    {
        $this->meWithCookie('not-a-real-token')->assertStatus(401);
        $this->meWithCookie('123|definitely-wrong-secret')->assertStatus(401);
    }
}
