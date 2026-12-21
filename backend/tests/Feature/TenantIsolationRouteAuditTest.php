<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\KnowledgeFaq;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SeedsTenantAuditData;
use Tests\TestCase;

/**
 * Launch-readiness audit: tenant isolation across EVERY authenticated, tenant-scoped route of /api/v1.
 *
 * Two fully populated restaurants (A and B, see SeedsTenantAuditData) exist. The caller is always the OWNER of A, with
 * X-Business-Id = A. For every route that takes a record id the request is sent with B's id, and the test requires:
 *   - the answer is 403 or 404 (never 2xx, never a validation error that would hide a missing scope check), and
 *   - the answer contains none of B's text or ids, and
 *   - nothing in B changed: a fingerprint of every row that carries a business_id (all tables) is identical before and after.
 * Every tenant-scoped GET route without an id (the list and summary endpoints) is called as A and must contain none of B's data
 * while still containing A's own where A has such data. Write routes that take B's ids in the BODY (bulk delete, add-on attach,
 * order creation) are attacked the same way. The tenant cannot be chosen through a header, a query string or a body field.
 *
 * Self-checking: every tenant route that has an id parameter must appear in ID_ROUTES or in SKIPPED (with the reason). A new route
 * added to routes/api.php without a decision here makes test_every_tenant_route_with_an_id_is_either_attacked_or_skipped fail.
 *
 * COVERAGE (see the tests below):
 *   ai/statements/{statement}                          attacked   billing/orders|payments|statements/{id}(+pdf,+proof)   attacked
 *   billing/wallet/topups/{topUp}(+proof)              attacked   conversations/{id}/... (24 routes incl. messages/media)   attacked
 *   customers/{id}(+notes)                             attacked   kitchen-stations/{station}/pairing-code|revoke           attacked
 *   knowledge/faqs|sources/{id}(+resync)               attacked   orders/{id}/... and restaurant/orders/{id}/... (all)      attacked
 *   restaurant/menu/{id}(+image), categories, deals, flyers, order-change-requests, table-requests, table-sessions          attacked
 *   body-id writes: menu bulk-delete (items, categories, deals), add-on attach/detach, order create with B's customer/item   attacked
 *   no-id GET routes (lists, summaries, settings)      called as A, must hold none of B's data
 *   SKIPPED: billing/addons/{sku}/purchase (global add-on catalogue, not a tenant record; money path covered by add-on tests),
 *            table-ordering/tables/{tableNumber}/rotate-token (a table number inside the caller's own settings, not a record id),
 *            whatsapp/connection/qr and whatsapp/meta-config (call the external gateway / Meta), kds/* (station-token auth, not user auth;
 *            covered by KitchenStationApiTest), storefront/* (public, no tenant session), superadmin/* (platform routes).
 */
class TenantIsolationRouteAuditTest extends TestCase
{
    use RefreshDatabase;
    use SeedsTenantAuditData;

    /** @var array{business: Business, owner: User, manager: User, operator: User, marker: string, ids: array<string, string>} */
    private array $a;

    /** @var array{business: Business, owner: User, manager: User, operator: User, marker: string, ids: array<string, string>} */
    private array $b;

    private const SKIPPED = [
        'POST api/v1/billing/addons/{}/purchase' => 'global add-on catalogue SKU, not a tenant record',
        'POST api/v1/table-ordering/tables/{}/rotate-token' => 'a table number inside the caller\'s own settings, not a record id',
        // Monthly subscription payments: attacked with real cross-tenant data in MonthlyPhase3/Payments/SubscriptionPaymentSubmissionTest.
        'DELETE api/v1/billing/subscription/model-transition/{}' => 'attacked in OwnerTransitionApiTest (404 for another restaurant)',
        'DELETE api/v1/billing/subscription/upgrade-requests/{}' => 'attacked in UpgradeRequestTest (404 for another restaurant)',
        'GET api/v1/billing/subscription/payments/{}' => 'attacked in SubscriptionPaymentSubmissionTest (404 for another restaurant)',
        'GET api/v1/billing/subscription/payments/{}/proof' => 'attacked in SubscriptionPaymentSubmissionTest (404 for another restaurant)',
        'POST api/v1/billing/subscription/invoices/{}/payments' => 'attacked in SubscriptionPaymentSubmissionTest (404 for another restaurant\'s invoice)',
    ];

    /**
     * method, uri (tokens are replaced with B's ids), JSON body. Bodies are valid for the route so that a missing scope check would
     * really succeed; the expected answer is always 403 or 404.
     */
    private function idRoutes(): array
    {
        $routes = [
            ['GET', 'ai/statements/{aiStatement}'],
            ['DELETE', 'website-settings/banners/{banner}'],
            ['GET', 'billing/orders/{billingOrder}'],
            ['GET', 'billing/payments/{payment}'],
            ['GET', 'billing/payments/{payment}/proof'],
            ['POST', 'billing/payments/{payment}/proof', ['file' => '__upload__']],
            ['GET', 'billing/subscription/invoices/{subscriptionInvoice}'],
            ['GET', 'billing/subscription/invoices/{subscriptionInvoice}/pdf'],
            ['GET', 'billing/subscription/payments/{subscriptionPayment}/receipt'],
            ['GET', 'billing/statements/{statement}'],
            ['GET', 'billing/statements/{statement}/pdf'],
            ['GET', 'billing/wallet/topups/{topUp}'],
            ['GET', 'billing/wallet/topups/{topUp}/proof'],

            ['GET', 'conversations/{conversation}'],
            ['GET', 'conversations/{conversation}/active-order'],
            ['POST', 'conversations/{conversation}/archive'],
            ['POST', 'conversations/{conversation}/block'],
            ['POST', 'conversations/{conversation}/clear'],
            ['GET', 'conversations/{conversation}/messages'],
            ['POST', 'conversations/{conversation}/messages', ['content' => 'HIJACK reply']],
            ['POST', 'conversations/{conversation}/messages/bulk-delete', ['ids' => ['{message}']]],
            ['GET', 'conversations/{conversation}/messages/search?q=secret'],
            ['GET', 'conversations/{conversation}/messages/{message}/context'],
            ['GET', 'conversations/{conversation}/messages/{message}/media'],
            ['POST', 'conversations/{conversation}/pause-ai'],
            ['POST', 'conversations/{conversation}/pin'],
            ['GET', 'conversations/{conversation}/presence'],
            ['GET', 'conversations/{conversation}/profile-picture'],
            ['POST', 'conversations/{conversation}/read'],
            ['POST', 'conversations/{conversation}/resume-ai'],
            ['POST', 'conversations/{conversation}/return-to-ai'],
            ['GET', 'conversations/{conversation}/search-messages?q=secret'],
            ['POST', 'conversations/{conversation}/takeover'],
            ['POST', 'conversations/{conversation}/unarchive'],
            ['POST', 'conversations/{conversation}/unblock'],
            ['POST', 'conversations/{conversation}/unpin'],
            ['POST', 'conversations/{conversation}/unread'],

            ['GET', 'customers/{customer}'],
            ['PATCH', 'customers/{customer}', ['name' => 'HIJACKED']],
            ['PATCH', 'customers/{customer}/notes', ['notes' => 'HIJACKED']],

            ['POST', 'kitchen-stations/{station}/pairing-code'],
            ['POST', 'kitchen-stations/{station}/revoke'],

            ['PUT', 'knowledge/faqs/{faq}', ['question' => 'HIJACKED?', 'answer' => 'HIJACKED']],
            ['PATCH', 'knowledge/faqs/{faq}', ['question' => 'HIJACKED?', 'answer' => 'HIJACKED']],
            ['DELETE', 'knowledge/faqs/{faq}'],
            ['DELETE', 'knowledge/sources/{source}'],
            ['POST', 'knowledge/sources/{source}/resync'],

            ['DELETE', 'restaurant/menu-flyers/{flyer}'],
            ['GET', 'restaurant/menu-image-imports/{menuimport}'],
            ['PATCH', 'restaurant/menu/categories/{category}', ['name' => 'HIJACKED']],
            ['DELETE', 'restaurant/menu/categories/{category}'],
            ['PATCH', 'restaurant/menu/deals/{deal}', ['name' => 'HIJACKED', 'price' => 1]],
            ['DELETE', 'restaurant/menu/deals/{deal}'],
            ['PATCH', 'restaurant/menu/deals/{deal}/availability', ['is_available' => false]],
            ['POST', 'restaurant/menu/deals/{deal}/image', ['image' => '__upload__']],
            ['DELETE', 'restaurant/menu/deals/{deal}/image'],
            ['GET', 'restaurant/menu/{item}'],
            ['PATCH', 'restaurant/menu/{item}', ['name' => 'HIJACKED', 'price' => 1]],
            ['DELETE', 'restaurant/menu/{item}'],
            ['POST', 'restaurant/menu/{item}/image', ['image' => '__upload__']],
            ['DELETE', 'restaurant/menu/{item}/image'],

            ['POST', 'restaurant/order-change-requests/{changeRequest}/acknowledge'],
            ['POST', 'restaurant/order-change-requests/{changeRequest}/reject', ['rejection_reason' => 'HIJACKED reason']],
            ['POST', 'restaurant/order-change-requests/{changeRequest}/resolve', ['note' => 'HIJACKED']],
            ['POST', 'restaurant/table-requests/{serviceRequest}/acknowledge'],
            ['POST', 'restaurant/table-requests/{serviceRequest}/resolve'],
            ['GET', 'restaurant/table-sessions/{session}/bill'],
            ['POST', 'restaurant/table-sessions/{session}/settle-and-close'],
            ['GET', 'table-sessions/{session}/bill'],
            ['POST', 'table-sessions/{session}/settle-and-close'],
        ];

        // The order routes exist twice: /orders/... and /restaurant/orders/...
        foreach (['orders', 'restaurant/orders'] as $prefix) {
            $routes = array_merge($routes, [
                ['GET', "{$prefix}/{order}"],
                ['POST', "{$prefix}/{order}/cancel", ['reason' => 'HIJACKED']],
                ['POST', "{$prefix}/{order}/complete"],
                ['POST', "{$prefix}/{order}/confirm"],
                ['POST', "{$prefix}/{order}/mark-ready"],
                ['GET', "{$prefix}/{order}/receipt"],
                ['POST', "{$prefix}/{order}/reject-payment", ['rejection_reason' => 'HIJACKED reason']],
                ['POST', "{$prefix}/{order}/settle-cash"],
                ['POST', "{$prefix}/{order}/start-preparing"],
                ['PATCH', "{$prefix}/{order}/status", ['status' => 'confirmed']],
                ['POST', "{$prefix}/{order}/unconfirm"],
                ['POST', "{$prefix}/{order}/verify-payment"],
            ]);
        }

        return $routes;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->a = $this->makeTenant('ZZA');
        $this->b = $this->makeTenant('ZZB');
    }

    // ---- 1. every route that takes an id --------------------------------------------------------------------------

    public function test_every_tenant_route_with_an_id_is_either_attacked_or_skipped(): void
    {
        $covered = [];
        foreach ($this->idRoutes() as $route) {
            $covered[$route[0].' api/v1/'.preg_replace('/\{[^}]+\}/', '{}', explode('?', $route[1])[0])] = true;
        }

        $missing = [];
        foreach ($this->tenantRoutes() as $key => $route) {
            if (str_contains($route->uri(), '{') && ! isset($covered[$key]) && ! isset(self::SKIPPED[$key])) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, 'Tenant routes with an id that this audit neither attacks nor explicitly skips.');
        $this->assertGreaterThan(80, count($covered), 'The attack matrix should cover well over 80 route and method pairs.');
    }

    public function test_user_of_a_cannot_read_update_or_delete_any_record_of_b_through_any_id_route(): void
    {
        $before = $this->fingerprintOfTenant($this->b['business']->id);
        $failures = [];

        foreach ($this->idRoutes() as $route) {
            [$method, $uri] = $route;
            $payload = $this->fillTokens($route[2] ?? [], $this->b['ids']);
            $response = $this->send($this->a, $method, '/api/v1/'.$this->fillTokens($uri, $this->b['ids']), $payload);

            $status = $response->getStatusCode();
            if (! in_array($status, [403, 404], true)) {
                $failures[] = "{$method} {$uri} answered {$status}";
            }
            $failures = array_merge($failures, $this->leaksOf($this->b, $response->baseResponse->getContent(), "{$method} {$uri}"));
        }

        $this->assertSame([], $failures, "Cross-tenant access (P0):\n".implode("\n", $failures));
        $this->assertSame($before, $this->fingerprintOfTenant($this->b['business']->id), 'Business B changed because of requests made by a user of business A.');
    }

    /** The same requests with A's own ids are not refused as "not found": proves the matrix hits real, working routes. */
    public function test_control_the_same_get_requests_with_own_ids_work_for_a(): void
    {
        $notFoundForOwn = [];
        foreach ($this->idRoutes() as $route) {
            [$method, $uri] = $route;
            if ($method !== 'GET' || str_contains($uri, '/proof') || str_contains($uri, '/pdf') || str_contains($uri, '/media') || str_contains($uri, '/receipt') || str_contains($uri, 'profile-picture') || str_contains($uri, 'presence')) {
                continue;
            }
            $response = $this->asMember($this->a['owner'], $this->a['business'])->getJson('/api/v1/'.$this->fillTokens($uri, $this->a['ids']));
            if ($response->getStatusCode() !== 200) {
                $notFoundForOwn[] = "GET {$uri} answered {$response->getStatusCode()} for A's own record";
            }
        }

        $this->assertSame([], $notFoundForOwn);
    }

    // ---- 2. lists and singletons -----------------------------------------------------------------------------------

    public function test_every_tenant_get_route_without_an_id_returns_none_of_bs_data_to_a(): void
    {
        $excluded = ['whatsapp/connection/qr', 'whatsapp/meta-config']; // call the external gateway / Meta
        $failures = [];
        $called = 0;

        foreach ($this->tenantRoutes() as $key => $route) {
            if (! str_starts_with($key, 'GET ') || str_contains($route->uri(), '{')) {
                continue;
            }
            $path = substr($route->uri(), strlen('api/v1/'));
            if (in_array($path, $excluded, true)) {
                continue;
            }
            $response = $this->asMember($this->a['owner'], $this->a['business'])->getJson('/api/v1/'.$path);
            $called++;
            if ($response->getStatusCode() >= 500) {
                $failures[] = "GET {$path} answered {$response->getStatusCode()}";
            }
            $failures = array_merge($failures, $this->leaksOf($this->b, $response->baseResponse->getContent(), "GET {$path}"));
        }

        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertGreaterThan(30, $called);
    }

    public function test_lists_contain_the_callers_own_rows_and_only_those(): void
    {
        $lists = [
            'customers' => 'ZZA Customer', 'conversations' => 'ZZA', 'orders' => 'ZZA-1001', 'restaurant/orders' => 'ZZA-1001',
            'restaurant/menu' => 'ZZA Burger', 'restaurant/menu/items' => 'ZZA Burger', 'restaurant/menu/categories' => 'ZZA Mains',
            'restaurant/menu/deals' => 'ZZA Deal', 'restaurant/menu-flyers' => '','knowledge/faqs' => 'ZZA question?',
            'knowledge/sources' => 'ZZA Guide', 'kitchen-stations' => 'ZZA Kitchen', 'billing/wallet/topups' => 'ZZAREFP', 'billing/payments' => 'ZZA-PAYREF',
            'billing/statements' => 'STMT-ZZA', 'billing/orders' => 'ZZA-BILLED', 'ai/statements' => 'STMT-AI-ZZA',
            'restaurant/order-change-requests' => 'ZZA change note', 'workspace' => 'ZZA Restaurant',
        ];

        $failures = [];
        foreach ($lists as $path => $mustContain) {
            $response = $this->asMember($this->a['owner'], $this->a['business'])->getJson('/api/v1/'.$path);
            $body = (string) $response->baseResponse->getContent();
            if ($response->getStatusCode() !== 200) {
                $failures[] = "GET {$path} answered {$response->getStatusCode()}";

                continue;
            }
            if ($mustContain !== '' && ! str_contains($body, $mustContain)) {
                $failures[] = "GET {$path} does not contain the caller's own '{$mustContain}' (test would prove nothing)";
            }
            $failures = array_merge($failures, $this->leaksOf($this->b, $body, "GET {$path}"));
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function test_wallet_overview_and_transactions_show_only_the_callers_wallet(): void
    {
        $overview = $this->asMember($this->a['owner'], $this->a['business'])->getJson('/api/v1/billing/wallet')->assertOk();
        $transactions = $this->asMember($this->a['owner'], $this->a['business'])->getJson('/api/v1/billing/wallet/transactions')->assertOk();

        $this->assertSame([], $this->leaksOf($this->b, $overview->baseResponse->getContent(), 'wallet overview'));
        $this->assertSame([], $this->leaksOf($this->b, $transactions->baseResponse->getContent(), 'wallet transactions'));
        $this->assertStringNotContainsString($this->b['ids']['walletTransaction'], (string) $transactions->baseResponse->getContent());
        $this->assertStringContainsString($this->a['ids']['walletTransaction'], (string) $transactions->baseResponse->getContent());
    }

    // ---- 3. ids in the BODY of write routes ------------------------------------------------------------------------

    public function test_bulk_and_attach_writes_with_bs_ids_in_the_body_change_nothing_in_b(): void
    {
        $before = $this->fingerprintOfTenant($this->b['business']->id);
        $ids = $this->b['ids'];

        $attempts = [
            ['POST', 'restaurant/menu/items/bulk-delete', ['ids' => [$ids['item'], $ids['addon']]]],
            ['POST', 'restaurant/menu/categories/bulk-delete', ['ids' => [$ids['category']]]],
            ['POST', 'restaurant/menu/deals/bulk-delete', ['ids' => [$ids['deal']]]],
            ['POST', 'restaurant/menu/add-ons/attach', ['addon_item_id' => $ids['addon'], 'parent_item_ids' => [$ids['item']]]],
            ['POST', 'restaurant/menu/add-ons/detach', ['addon_item_id' => $ids['addon'], 'parent_item_ids' => [$ids['item']]]],
            ['POST', 'restaurant/menu/add-ons/delete-by-name', ['name' => 'ZZB Fries']],
            ['POST', 'restaurant/menu/deals/groups/delete', ['group_name' => 'ZZB Group', 'name' => 'ZZB Group']],
            ['POST', 'restaurant/menu/deals/groups/rename', ['group_name' => 'ZZB Group', 'name' => 'ZZB Group', 'new_name' => 'HIJACKED', 'new_group_name' => 'HIJACKED']],
            ['POST', 'conversations/'.$ids['conversation'].'/messages/bulk-delete', ['ids' => [$ids['message']]]],
        ];
        foreach ($attempts as [$method, $uri, $payload]) {
            $this->asMember($this->a['owner'], $this->a['business'])->json($method, '/api/v1/'.$uri, $payload);
        }

        $this->assertSame($before, $this->fingerprintOfTenant($this->b['business']->id), 'A body-id write from business A changed business B.');
    }

    public function test_a_manual_order_cannot_be_built_from_bs_customer_or_menu_items(): void
    {
        $before = $this->fingerprintOfTenant($this->b['business']->id);
        $ordersOfA = RestaurantOrder::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->count();

        $response = $this->asMember($this->a['owner'], $this->a['business'])->postJson('/api/v1/restaurant/orders', [
            'customer_id' => $this->b['ids']['customer'], 'fulfillment_type' => 'pickup', 'payment_method' => 'cod',
            'items' => [['menu_item_id' => $this->b['ids']['item'], 'name' => 'ZZB Burger', 'price' => 500, 'quantity' => 1]],
        ]);

        $this->assertSame($before, $this->fingerprintOfTenant($this->b['business']->id));
        $this->assertSame([], $this->leaksOf($this->b, $response->baseResponse->getContent(), 'manual order'));
        $created = RestaurantOrder::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->count() - $ordersOfA;
        if ($created > 0) {
            // An order may be created when the request is otherwise valid, but it must not be attached to B's customer.
            $this->assertSame(0, RestaurantOrder::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->where('customer_id', $this->b['ids']['customer'])->count(), "An order of A points at B's customer.");
        }
        $this->assertContains($response->getStatusCode(), [200, 201, 400, 403, 404, 422], 'unexpected status '.$response->getStatusCode());
    }

    // ---- 4. the tenant cannot be chosen by the caller --------------------------------------------------------------

    public function test_a_user_who_only_belongs_to_a_cannot_select_b_by_header_or_query(): void
    {
        $before = $this->fingerprintOfTenant($this->b['business']->id);
        $failures = [];

        $attempts = [
            'X-Business-Id header' => fn () => $this->actingAs($this->a['owner'])->withHeaders(['X-Business-Id' => (string) $this->b['business']->id, 'Accept' => 'application/json'])->getJson('/api/v1/customers'),
            'X-Workspace-Id header' => fn () => $this->actingAs($this->a['owner'])->withHeaders(['X-Workspace-Id' => (string) $this->b['business']->id, 'Accept' => 'application/json'])->getJson('/api/v1/customers'),
            'business_id query without header' => fn () => $this->actingAs($this->a['owner'])->withHeaders(['Accept' => 'application/json'])->getJson('/api/v1/customers?business_id='.$this->b['business']->id),
            'business_id query on a write' => fn () => $this->actingAs($this->a['owner'])->withHeaders(['Accept' => 'application/json'])->postJson('/api/v1/customers?business_id='.$this->b['business']->id, ['name' => 'Sneaky', 'phone' => '+923009990000']),
            'wallet via header' => fn () => $this->actingAs($this->a['owner'])->withHeaders(['X-Business-Id' => (string) $this->b['business']->id, 'Accept' => 'application/json'])->getJson('/api/v1/billing/wallet'),
            'orders via header' => fn () => $this->actingAs($this->a['owner'])->withHeaders(['X-Business-Id' => (string) $this->b['business']->id, 'Accept' => 'application/json'])->getJson('/api/v1/restaurant/orders'),
        ];
        foreach ($attempts as $name => $call) {
            $response = $call();
            if ($response->getStatusCode() !== 403 || $response->json('error.code') !== 'FORBIDDEN_WORKSPACE') {
                $failures[] = "{$name}: answered {$response->getStatusCode()} ".json_encode($response->json('error.code'));
            }
            $failures = array_merge($failures, $this->leaksOf($this->b, $response->baseResponse->getContent(), $name));
        }

        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertSame($before, $this->fingerprintOfTenant($this->b['business']->id));
        $this->assertSame(0, Customer::withoutGlobalScopes()->where('name', 'Sneaky')->count());
    }

    public function test_when_header_and_query_disagree_the_verified_header_wins_and_no_b_data_is_returned(): void
    {
        // Header A (member) + query B (not a member): the header takes precedence, so the answer is A's data only.
        $response = $this->actingAs($this->a['owner'])
            ->withHeaders(['X-Business-Id' => (string) $this->a['business']->id, 'Accept' => 'application/json'])
            ->getJson('/api/v1/customers?business_id='.$this->b['business']->id);

        $response->assertOk();
        $this->assertSame([], $this->leaksOf($this->b, $response->baseResponse->getContent(), 'header A + query B'));
        $this->assertStringContainsString('ZZA Customer', (string) $response->baseResponse->getContent());
    }

    public function test_a_business_id_in_a_request_body_never_moves_a_new_record_into_b(): void
    {
        $post = fn (string $uri, array $payload) => $this->asMember($this->a['owner'], $this->a['business'])->postJson('/api/v1/'.$uri, $payload + ['business_id' => (string) $this->b['business']->id]);

        $post('customers', ['name' => 'Body Tenant Customer', 'phone' => '+923007770001']);
        $post('restaurant/menu/categories', ['name' => 'Body Tenant Category']);
        $post('knowledge/faqs', ['question' => 'Body tenant question?', 'answer' => 'Body tenant answer']);

        $this->assertSame(0, Customer::withoutGlobalScopes()->where('business_id', $this->b['business']->id)->where('name', 'Body Tenant Customer')->count());
        $this->assertSame(0, MenuCategory::withoutGlobalScopes()->where('business_id', $this->b['business']->id)->where('name', 'Body Tenant Category')->count());
        $this->assertSame(0, KnowledgeFaq::withoutGlobalScopes()->where('business_id', $this->b['business']->id)->where('question', 'Body tenant question?')->count());
        // They were created for A (the caller's real workspace), which proves the write routes were reachable.
        $this->assertSame(1, Customer::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->where('name', 'Body Tenant Customer')->count());
        $this->assertSame(1, MenuCategory::withoutGlobalScopes()->where('business_id', $this->a['business']->id)->where('name', 'Body Tenant Category')->count());
    }

    public function test_a_user_in_both_workspaces_sees_exactly_the_workspace_named_by_the_header(): void
    {
        $both = User::factory()->create();
        BusinessMember::create(['business_id' => $this->a['business']->id, 'user_id' => $both->id, 'role' => 'manager', 'is_active' => true]);
        BusinessMember::create(['business_id' => $this->b['business']->id, 'user_id' => $both->id, 'role' => 'manager', 'is_active' => true]);

        $asA = $this->asMember($both, $this->a['business'])->getJson('/api/v1/customers')->assertOk();
        $asB = $this->asMember($both, $this->b['business'])->getJson('/api/v1/customers')->assertOk();

        $this->assertSame([], $this->leaksOf($this->b, $asA->baseResponse->getContent(), 'both as A'));
        $this->assertSame([], $this->leaksOf($this->a, $asB->baseResponse->getContent(), 'both as B'));
        $this->assertStringContainsString('ZZA Customer', (string) $asA->baseResponse->getContent());
        $this->assertStringContainsString('ZZB Customer', (string) $asB->baseResponse->getContent());

        // A record id of B is not reachable while the header names A, even for a user who IS a member of B.
        $this->asMember($both, $this->a['business'])->getJson('/api/v1/customers/'.$this->b['ids']['customer'])->assertNotFound();
        $this->asMember($both, $this->a['business'])->getJson('/api/v1/restaurant/orders/'.$this->b['ids']['order'])->assertNotFound();
    }

    public function test_a_deactivated_member_of_b_loses_b_and_a_unknown_workspace_id_is_a_clean_error(): void
    {
        BusinessMember::where('business_id', $this->b['business']->id)->where('user_id', $this->b['manager']->id)->update(['is_active' => false]);

        $this->asMember($this->b['manager'], $this->b['business'])->getJson('/api/v1/customers')->assertStatus(403);

        $unknown = $this->actingAs($this->a['owner'])->withHeaders(['X-Business-Id' => '00000000-0000-4000-8000-000000000000', 'Accept' => 'application/json'])->getJson('/api/v1/customers');
        $this->assertContains($unknown->getStatusCode(), [400, 403, 404]);
        $this->assertSame([], $this->leaksOf($this->b, $unknown->baseResponse->getContent(), 'unknown workspace'));
    }

    /**
     * Malformed ids are a normal thing for an attacker to send; they must be refused cleanly (4xx), never crash (5xx).
     *
     * On PostgreSQL a non-uuid id used to reach the database as an invalid uuid and answer HTTP 500 instead of 404
     * (X-Business-Id: not-a-uuid in SetTenantContext, /customers/not-a-uuid and the same for orders, menu items and
     * conversations). Fixed: SetTenantContext checks the shape of the id, and a PostgreSQL "invalid uuid" error (SQLSTATE
     * 22P02) is answered as 404 (bootstrap/app.php).
     *
     * Each request runs inside its own savepoint. Tests run inside one outer transaction and PostgreSQL refuses every later
     * statement in a transaction after a failed one (SQLSTATE 25P02); a real request is not inside an outer transaction.
     */
    public function test_malformed_workspace_and_record_ids_are_refused_cleanly(): void
    {
        $alone = function (callable $request): int {
            DB::beginTransaction();
            try {
                return $request()->getStatusCode();
            } finally {
                DB::rollBack();
            }
        };

        $statuses = [];
        foreach (['not-a-uuid', "'; DROP TABLE businesses; --", '%00', str_repeat('9', 80)] as $bad) {
            $statuses["header {$bad}"] = $alone(fn () => $this->actingAs($this->a['owner'])->withHeaders(['X-Business-Id' => $bad, 'Accept' => 'application/json'])->getJson('/api/v1/customers'));
            $statuses["query {$bad}"] = $alone(fn () => $this->actingAs($this->a['owner'])->withHeaders(['Accept' => 'application/json'])->getJson('/api/v1/customers?business_id='.urlencode($bad)));
            foreach (['customers/', 'restaurant/orders/', 'restaurant/menu/', 'billing/wallet/topups/', 'conversations/'] as $prefix) {
                $statuses["{$prefix}{$bad}"] = $alone(fn () => $this->asMember($this->a['owner'], $this->a['business'])->getJson('/api/v1/'.$prefix.urlencode($bad)));
            }
        }

        // A malformed id must be a clean "not found" (or a refusal), never a success and never an error.
        $notClean = array_filter($statuses, fn ($status) => $status < 400 || $status >= 500);
        $this->assertSame([], $notClean, 'Malformed ids were not refused cleanly: '.json_encode($notClean));
        $this->assertSame(1, Business::withoutGlobalScopes()->where('id', $this->a['business']->id)->count());
    }

    public function test_requests_without_a_token_are_refused_on_every_tenant_route(): void
    {
        $failures = [];
        foreach ($this->tenantRoutes() as $key => $route) {
            [$method] = explode(' ', $key, 2);
            $uri = '/'.preg_replace('/\{[^}]+\}/', (string) $this->b['ids']['order'], $route->uri());
            $response = $this->withHeaders(['X-Business-Id' => (string) $this->b['business']->id, 'Accept' => 'application/json'])->json($method, $uri);
            if ($response->getStatusCode() !== 401) {
                $failures[] = "{$key} answered {$response->getStatusCode()} without a token";
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** @return array<string, \Illuminate\Routing\Route> keyed "METHOD uri-with-{}" */
    private function tenantRoutes(): array
    {
        $found = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            $isTenant = collect($middleware)->contains(fn ($m) => is_string($m) && ($m === 'tenant' || str_contains($m, 'SetTenantContext')));
            if (! $isTenant) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $found[$method.' '.preg_replace('/\{[^}]+\}/', '{}', $route->uri())] = $route;
            }
        }

        return $found;
    }

    /** Sends a request as the OWNER of the given tenant; a '__upload__' body value becomes a real uploaded file. */
    private function send(array $tenant, string $method, string $uri, array $payload = []): \Illuminate\Testing\TestResponse
    {
        $files = [];
        foreach ($payload as $key => $value) {
            if ($value === '__upload__') {
                // A real 1x1 PNG, so that content checks (which run before the record lookup in some routes) pass.
                $files[$key] = \Illuminate\Http\UploadedFile::fake()->createWithContent('upload.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
                unset($payload[$key]);
            }
        }
        $this->asMember($tenant['owner'], $tenant['business']);
        if ($files === []) {
            return $this->json($method, $uri, $payload);
        }

        return $this->call($method, $uri, $payload, [], $files, ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_BUSINESS_ID' => (string) $tenant['business']->id]);
    }

    private function asMember(User $user, Business $business): static
    {
        return $this->actingAs($user)->withHeaders(['X-Business-Id' => (string) $business->id, 'Accept' => 'application/json']);
    }

    /** @param string|array<int|string, mixed> $subject @param array<string, string> $ids */
    private function fillTokens(string|array $subject, array $ids): string|array
    {
        $replace = function (string $text) use ($ids): string {
            return preg_replace_callback('/\{(\w+)\}/', fn ($m) => $ids[$m[1]] ?? $m[0], $text);
        };

        return is_array($subject) ? array_map(fn ($v) => is_array($v) ? $this->fillTokens($v, $ids) : (is_string($v) ? $replace($v) : $v), $subject) : $replace($subject);
    }

    /**
     * What in a response body belongs to the tenant: its marker text and every id seeded for it.
     *
     * @param  array{business: Business, marker: string, ids: array<string, string>}  $tenant
     * @return array<int, string>
     */
    private function leaksOf(array $tenant, string|false $body, string $label): array
    {
        $body = (string) $body;
        $leaks = [];
        if (str_contains($body, $tenant['marker'])) {
            $leaks[] = "{$label}: response contains the marker '{$tenant['marker']}' of another tenant";
        }
        foreach (array_merge($tenant['ids'], ['business' => (string) $tenant['business']->id]) as $name => $id) {
            if ($id !== '' && str_contains($body, $id)) {
                $leaks[] = "{$label}: response contains the id of the other tenant's {$name}";
            }
        }

        return $leaks;
    }

    /** A fingerprint of every row of every table that carries a business_id column, for one tenant. */
    private function fingerprintOfTenant(string $businessId): string
    {
        $parts = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (! Schema::hasColumn($name, 'business_id')) {
                continue;
            }
            $rows = DB::table($name)->where('business_id', $businessId)->get()->map(fn ($r) => json_encode($r))->sort()->values()->all();
            $parts[$name] = md5(implode("\n", $rows)).':'.count($rows);
        }
        ksort($parts);
        $this->assertGreaterThan(20, count($parts), 'the fingerprint should span many tenant tables');

        return json_encode($parts);
    }
}
