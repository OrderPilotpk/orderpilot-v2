<?php

namespace Tests\Feature;

use App\Models\RestaurantOrder;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\SeedsTenantAuditData;
use Tests\TestCase;

/**
 * Launch-readiness audit: what each role of the SAME restaurant may do, pinned to what the code declares
 * (route middleware EnsureBusinessRole and RestaurantRbacService::PERMISSION_ROLE_MAP).
 *
 *   action                                              owner  manager  operator
 *   billing / wallet / statements / add-ons (view)       yes    yes      no
 *   wallet top-up request, add-on purchase, AI key       yes    no       no
 *   WhatsApp connect / disconnect / switch               yes    no       no
 *   menu, knowledge, table settings, analytics (write)   yes    yes      no
 *   verify / reject payment, unconfirm, cancel PAID      yes    yes      no   (operator may cancel an UNPAID order)
 *   anything under /superadmin                           no     no       no   (platform administrators only)
 *
 * RestaurantRbacTest and WalletTopUpTest already prove individual cases (workspace fields, WhatsApp disconnect, catalogue, verify
 * payment, wallet top-up submit). This file adds the full route-level matrix, the order actions they do not cover, and the
 * guarantee that a denied action changes nothing.
 */
class RoleLimitLaunchAuditTest extends TestCase
{
    use RefreshDatabase;
    use SeedsTenantAuditData;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // many calls per minute from one user are the point here
        $this->a = $this->makeTenant('ZZA');
    }

    /** method, uri, body, roles that may call it (the others must get 403 FORBIDDEN_ACTION), whether the allowed roles are exercised too. */
    private function matrix(): array
    {
        $om = ['owner', 'manager'];
        $o = ['owner'];

        return [
            ['GET', 'billing/wallet', [], $om, true],
            ['GET', 'billing/wallet/transactions', [], $om, true],
            ['GET', 'billing/wallet/topups', [], $om, true],
            ['GET', 'billing/wallet/topups/{topUp}', [], $om, true],
            ['POST', 'billing/wallet/topups', [], $o, true],
            ['GET', 'billing/overview', [], $om, true],
            ['GET', 'billing/summary', [], $om, true],
            ['GET', 'billing/entitlements', [], $om, true],
            ['GET', 'billing/payments', [], $om, true],
            ['POST', 'billing/payments', [], $om, true],
            ['GET', 'billing/statements', [], $om, true],
            ['GET', 'billing/orders', [], $om, true],
            ['GET', 'billing/notifications', [], $om, true],
            ['GET', 'billing/whatsapp-usage', [], $om, true],
            ['POST', 'billing/addons/{sku}/purchase', [], $o, true],
            ['GET', 'subscription', [], $om, true],
            ['GET', 'subscription/plans', [], $om, true],
            ['GET', 'ai/usage', [], $om, true],
            ['GET', 'ai/provider', [], $om, true],
            ['PATCH', 'ai/provider', [], $o, true],
            ['PUT', 'ai/credential', [], $o, true],
            ['DELETE', 'ai/credential', [], $o, true],
            ['POST', 'whatsapp/connect', [], $o, false],
            ['DELETE', 'whatsapp/connection', [], $o, false],
            ['POST', 'whatsapp/reconnect', [], $o, false],
            ['POST', 'whatsapp/switch-baileys', [], $o, false],
            ['POST', 'whatsapp/meta-connect', [], $o, false],
            ['GET', 'whatsapp/connection/qr', [], $o, false],
            ['POST', 'restaurant/menu/categories', ['name' => 'Role Cat'], $om, true],
            ['POST', 'restaurant/menu/items/bulk-delete', ['ids' => []], $om, true],
            ['POST', 'knowledge/faqs', ['question' => 'Role q?', 'answer' => 'Role a'], $om, true],
            ['DELETE', 'knowledge/faqs/{faq}', [], $om, true],
            ['POST', 'kitchen-stations', ['name' => 'Role Kitchen'], $om, true],
            ['POST', 'kitchen-stations/{station}/revoke', [], $om, true],
            ['PUT', 'table-ordering/settings', ['enabled' => false], $om, true],
            ['PUT', 'table-ordering/domain', [], $om, true],
            ['GET', 'restaurant/analytics', [], $om, true],
            ['POST', 'workspace/logo', [], $om, true],
            ['POST', 'conversations/test', [], $om, true],
            ['POST', 'conversations/{conversation}/block', [], $om, true],
            ['POST', 'conversations/{conversation}/clear', [], $om, true],
            ['GET', 'restaurant/orders/{order}/receipt', [], $om, true],
        ];
    }

    public function test_every_sensitive_route_is_denied_to_the_roles_that_may_not_use_it_and_reaches_the_controller_for_the_others(): void
    {
        $wrong = [];
        foreach ($this->matrix() as [$method, $uri, $body, $allowed, $exerciseAllowed]) {
            $path = '/api/v1/'.preg_replace_callback('/\{(\w+)\}/', fn ($m) => $this->a['ids'][$m[1]] ?? 'some-sku', $uri);
            foreach (['owner', 'manager', 'operator'] as $role) {
                if (in_array($role, $allowed, true) && ! $exerciseAllowed) {
                    continue; // routes that call the WhatsApp gateway or Meta: only the denial is asserted
                }
                $response = $this->actingAs($this->a[$role])->withHeaders(['X-Business-Id' => (string) $this->a['business']->id, 'Accept' => 'application/json'])->json($method, $path, $body);
                $status = $response->getStatusCode();
                if (in_array($role, $allowed, true)) {
                    if (in_array($status, [401, 403], true)) {
                        $wrong[] = "{$role} {$method} {$uri} was refused ({$status}) but the code allows it";
                    }
                } elseif ($status !== 403 || $response->json('error.code') !== 'FORBIDDEN_ACTION') {
                    $wrong[] = "{$role} {$method} {$uri} answered {$status} ".json_encode($response->json('error.code')).' but must be 403 FORBIDDEN_ACTION';
                }
            }
        }

        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    public function test_the_matrix_matches_the_roles_declared_on_the_routes(): void
    {
        $declared = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && (str_contains($middleware, 'business.role:') || str_contains($middleware, 'EnsureBusinessRole:'))) {
                    $roles = explode(',', substr($middleware, strpos($middleware, ':') + 1));
                    sort($roles);
                    $declared[$route->methods()[0].' '.$route->uri()] = $roles;
                }
            }
        }

        $mismatch = [];
        foreach ($this->matrix() as [$method, $uri, , $allowed]) {
            $pattern = '#^api/v1/'.preg_replace('/\\\\\{\w+\\\\\}/', '[^/]+', preg_quote(preg_replace('/\{(\w+)\}/', '{$1}', $uri), '#')).'$#';
            $found = false;
            foreach ($declared as $key => $roles) {
                [$m, $u] = explode(' ', $key, 2);
                if ($m === $method && preg_match($pattern, $u) === 1) {
                    $found = true;
                    $expected = $allowed;
                    sort($expected);
                    if ($expected !== $roles) {
                        $mismatch[] = "{$method} {$uri}: test says ".implode(',', $expected).', route declares '.implode(',', $roles);
                    }
                }
            }
            $this->assertTrue($found, "{$method} {$uri} is not a route with an EnsureBusinessRole restriction any more");
        }

        $this->assertSame([], $mismatch, implode("\n", $mismatch));
    }

    // ---- order actions -----------------------------------------------------------------------------------------------

    public function test_an_operator_cannot_reject_a_payment_unconfirm_or_cancel_a_paid_order_and_nothing_changes(): void
    {
        $pending = $this->order(['payment_status' => 'verification_pending', 'status' => 'pending']);
        $confirmed = $this->order(['payment_status' => 'paid', 'status' => 'confirmed']);
        $paid = $this->order(['payment_status' => 'paid', 'status' => 'confirmed']);
        $before = fn () => RestaurantOrder::withoutGlobalScopes()->whereIn('id', [$pending->id, $confirmed->id, $paid->id])->orderBy('id')->get()->map->only(['id', 'status', 'payment_status', 'updated_at', 'cancelled_at'])->all();
        $snapshot = $before();

        $attempts = [
            ['POST', "restaurant/orders/{$pending->id}/reject-payment", ['rejection_reason' => 'Operator tries']],
            ['POST', "restaurant/orders/{$pending->id}/verify-payment", []],
            ['POST', "restaurant/orders/{$confirmed->id}/unconfirm", []],
            ['POST', "restaurant/orders/{$paid->id}/cancel", ['reason' => 'Operator cancels a paid order']],
            ['PATCH', "restaurant/orders/{$paid->id}/status", ['status' => 'cancelled', 'reason' => 'Operator cancels via status']],
            ['PATCH', "restaurant/orders/{$confirmed->id}/status", ['status' => 'new']],
            ['GET', "restaurant/orders/{$paid->id}/receipt", []],
        ];
        $wrong = [];
        foreach ($attempts as [$method, $uri, $body]) {
            $response = $this->as('operator')->json($method, '/api/v1/'.$uri, $body);
            if ($response->getStatusCode() !== 403) {
                $wrong[] = "operator {$method} {$uri} answered {$response->getStatusCode()}: ".substr((string) $response->baseResponse->getContent(), 0, 200);
            }
        }

        $this->assertSame([], $wrong, implode("\n", $wrong));
        $this->assertEquals($snapshot, $before(), 'A denied operator action changed an order.');
    }

    public function test_an_operator_can_still_cancel_an_unpaid_order_and_a_manager_can_reject_a_payment_and_cancel_a_paid_order(): void
    {
        $unpaid = $this->order(['payment_status' => 'pending', 'status' => 'pending', 'payment_method' => 'cod']);
        $this->as('operator')->postJson("/api/v1/restaurant/orders/{$unpaid->id}/cancel", ['reason' => 'Customer called'])->assertOk();
        $this->assertSame('cancelled', $unpaid->fresh()->status);

        $pending = $this->order(['payment_status' => 'verification_pending', 'status' => 'pending']);
        $this->as('manager')->postJson("/api/v1/restaurant/orders/{$pending->id}/reject-payment", ['rejection_reason' => 'Receipt does not match'])->assertOk();
        $this->assertNotSame('verification_pending', $pending->fresh()->payment_status);

        $paid = $this->order(['payment_status' => 'paid', 'status' => 'confirmed']);
        $response = $this->as('manager')->postJson("/api/v1/restaurant/orders/{$paid->id}/cancel", ['reason' => 'Kitchen closed']);
        $this->assertNotSame(403, $response->getStatusCode(), 'a manager may cancel a paid order (orders.cancel_paid)');
    }

    public function test_a_manager_or_operator_cannot_request_a_wallet_top_up_and_nothing_is_recorded(): void
    {
        $count = WalletTopUp::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->count();
        foreach (['manager', 'operator'] as $role) {
            $this->as($role)->postJson('/api/v1/billing/wallet/topups', [
                'amount_minor' => 100_000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'ROLE-REF-'.$role, 'idempotency_key' => 'role-'.$role,
            ])->assertStatus(403);
        }

        $this->assertSame($count, WalletTopUp::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->count());
    }

    // ---- the platform side ------------------------------------------------------------------------------------------

    public function test_no_restaurant_role_can_reach_any_superadmin_route(): void
    {
        $wrong = [];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/superadmin')) {
                continue;
            }
            // Parameters named business get the caller's own business id so that model binding cannot hide a missing guard behind a 404.
            $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) ($m[1] === 'business' ? $this->a['business']->id : $this->a['ids']['topUp']), $route->uri());
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                foreach (['owner', 'manager', 'operator'] as $role) {
                    $response = $this->as($role)->json($method, $path, []);
                    $checked++;
                    // 404 is accepted only when the route parameter is not a business (a made-up record id cannot be resolved for anyone).
                    $accepted = in_array($response->getStatusCode(), [401, 403], true) || (! str_contains($route->uri(), '{business}') && $response->getStatusCode() === 404);
                    if (! $accepted) {
                        $wrong[] = "{$role} {$method} {$path} answered {$response->getStatusCode()}";
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $wrong, implode("\n", array_slice($wrong, 0, 40)));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function as(string $role): static
    {
        return $this->actingAs($this->a[$role])->withHeaders(['X-Business-Id' => (string) $this->a['business']->id, 'Accept' => 'application/json']);
    }

    /** @param array<string, mixed> $attributes */
    private function order(array $attributes): RestaurantOrder
    {
        return RestaurantOrder::create($attributes + [
            'business_id' => $this->a['business']->id, 'customer_id' => $this->a['ids']['customer'], 'order_number' => 'ROLE-'.uniqid(), 'status' => 'pending',
            'fulfillment_type' => 'pickup', 'subtotal' => 500, 'delivery_fee' => 0, 'discount' => 0, 'total' => 500, 'payment_method' => 'bank_transfer',
            'payment_status' => 'paid', 'payment_receipt_path' => 'receipts/role.jpg', 'source' => 'dashboard', 'placed_at' => now(), 'customer_name' => 'Role Customer',
            'customer_phone' => '+923000000000',
        ]);
    }
}
