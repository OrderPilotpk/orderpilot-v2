<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Behind the AWS load balancer the client address comes from the END of X-Forwarded-For (added by the load
 * balancer itself). Whatever a client puts at the front of that header must not change who the app thinks it is,
 * or every limit that counts requests per address could be walked around.
 */
class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_test/client-ip', fn (Request $request) => response()->json(['ip' => $request->ip(), 'secure' => $request->isSecure(), 'host' => $request->getHost()]));
    }

    private function viaLoadBalancer(string $forwardedFor, string $peer = '172.31.20.5'): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $peer])
            ->withHeaders(['X-Forwarded-For' => $forwardedFor, 'X-Forwarded-Proto' => 'https'])
            ->getJson('/_test/client-ip')
            ->assertOk()
            ->json();
    }

    public function test_the_real_client_address_is_the_one_the_load_balancer_added(): void
    {
        $this->assertSame('203.0.113.9', $this->viaLoadBalancer('203.0.113.9')['ip']);
    }

    public function test_addresses_a_client_puts_in_front_of_the_header_are_ignored(): void
    {
        $this->assertSame('203.0.113.9', $this->viaLoadBalancer('9.9.9.9, 8.8.8.8, 203.0.113.9')['ip']);
        $this->assertSame('203.0.113.9', $this->viaLoadBalancer('10.0.0.1, 203.0.113.9')['ip']);
    }

    public function test_the_forwarded_scheme_is_still_honoured_from_the_load_balancer(): void
    {
        $this->assertTrue($this->viaLoadBalancer('203.0.113.9')['secure']);
    }

    public function test_a_sender_outside_the_private_ranges_is_not_trusted_at_all(): void
    {
        $result = $this->viaLoadBalancer('1.1.1.1', '198.51.100.77');

        $this->assertSame('198.51.100.77', $result['ip']);
        $this->assertFalse($result['secure']);
    }

    public function test_the_forwarded_host_header_is_not_trusted(): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '172.31.20.5'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Host' => 'evil.example'])
            ->getJson('/_test/client-ip')
            ->assertOk()
            ->json();

        $this->assertNotSame('evil.example', $response['host']);
    }

    public function test_changing_the_front_of_the_header_does_not_get_around_a_request_limit(): void
    {
        $menu = '/api/v1/storefront/no-such-restaurant/menu';

        for ($i = 1; $i <= 240; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '172.31.20.5'])
                ->withHeaders(['X-Forwarded-For' => "10.9.8.{$i}, 203.0.113.50"])
                ->getJson($menu)
                ->assertStatus(404);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '172.31.20.5'])
            ->withHeaders(['X-Forwarded-For' => '10.9.9.1, 203.0.113.50'])
            ->getJson($menu)
            ->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '172.31.20.5'])
            ->withHeaders(['X-Forwarded-For' => '10.9.9.1, 203.0.113.51'])
            ->getJson($menu)
            ->assertStatus(404);
    }
}
