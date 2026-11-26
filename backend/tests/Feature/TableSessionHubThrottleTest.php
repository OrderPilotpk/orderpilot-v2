<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** PERF-004: the table hub limit is per table-session token, not per shared restaurant IP. */
class TableSessionHubThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function hub(?string $token)
    {
        $headers = $token ? ['X-Table-Session-Token' => $token] : [];

        return $this->withHeaders($headers)->getJson('/api/v1/storefront/no-such-restaurant/table/session?table_number=1');
    }

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('table-hub-token:'.sha1('token-a'));
        RateLimiter::clear('table-hub-token:'.sha1('token-b'));
    }

    public function test_one_token_is_limited_but_another_phone_on_the_same_ip_is_not(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->assertNotSame(429, $this->hub('token-a')->getStatusCode());
        }
        $this->hub('token-a')->assertStatus(429);

        // A second guest on the same wifi (same IP) is unaffected.
        $this->assertNotSame(429, $this->hub('token-b')->getStatusCode());
    }

    public function test_a_poll_every_ten_seconds_for_two_minutes_per_phone_is_never_limited_even_for_many_phones(): void
    {
        // Old limit: 60 per IP per minute total. Eight phones polling every 10 s is 48 a minute from one IP, and the tokens are counted apart.
        foreach (range(1, 8) as $phone) {
            for ($poll = 0; $poll < 12; $poll++) {
                $this->assertNotSame(429, $this->hub("phone-{$phone}")->getStatusCode());
            }
        }
    }

    public function test_requests_without_a_token_fall_back_to_a_per_ip_limit(): void
    {
        RateLimiter::clear('table-hub-ip:127.0.0.1');
        for ($i = 0; $i < 120; $i++) {
            $this->assertNotSame(429, $this->hub(null)->getStatusCode());
        }
        $this->hub(null)->assertStatus(429);
    }
}
