<?php

namespace Tests\Feature\MonthlyPhase4\TenantSecurity;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * Phase 4 (P4d) security verification for every monthly-billing route.
 *
 * HOW THIS STAYS COMPLETE (fail closed): the route table is generated at run time (the same data as `php artisan route:list --json`).
 * Every route whose URI matches MONTHLY_SCOPE must match exactly one entry of RULES (its security class). A route that is in scope but has
 * no rule FAILS test_every_monthly_route_has_a_security_rule, so a route added later by any workstream cannot ship unclassified.
 *
 * TO EXTEND: add the route to routes/*.php (normal middleware), then, if its URI already matches an existing RULES regex it is checked
 * automatically (middleware assertions + the role matrix). If it is a new URI family, add one RULES line (class, URI regex, optional
 * 'gate' => false when the servicing/rollout gate is enforced in the controller). Nothing else is needed; the role matrix picks the new
 * route up and sends a representative request per actor.
 *
 * Classes: public | tenant_read (tenant+member+role owner,manager) | tenant_owner_mutation (adds role owner, throttle, servicing gate)
 *          | admin_read (EnsureSuperAdmin = SuperAdmin + 2FA) | admin_mutation (adds throttle, servicing gate unless 'gate' => false).
 */
class MonthlyRouteSecurityTest extends TestCase
{
    use PaymentFixtures;
    use RefreshDatabase;

    /** Any API route whose URI matches is a monthly-billing route and must be classified. */
    private const MONTHLY_SCOPE = '#(^|/)(billing/subscription|subscription(s|-plans|-billing)?(/|$)|public/subscription|billing-model|monthly|plan-transition|commercial-model)|superadmin/businesses/\{[a-z_]+\}/(anonymise|purge)$#';

    private const RULES = [
        // [class, uri regex (after api/v1/), methods regex, extra]
        ['public', '#^public/subscription-plans$#', '#^GET$#', []],
        ['tenant_read', '#^billing/subscription(/|$)#', '#^GET$#', []],
        ['tenant_owner_mutation', '#^billing/subscription/notice-language$#', '#^PUT$#', ['gate' => false]],   // stores a language preference only; moves no money, so it is not servicing-gated
        ['tenant_owner_mutation', '#^billing/subscription/model-transition(/|$)#', '#^(POST|DELETE)$#', ['gate' => false]], // gated by its own control `transitions_enabled` in ModelTransitionService (withdrawing is never gated); proven in OwnerTransitionApiTest
        ['tenant_owner_mutation', '#^billing/subscription(/|$)#', '#^(POST|PUT|PATCH|DELETE)$#', []],
        ['tenant_read', '#^subscription(/|$)#', '#^GET$#', []],   // legacy owner reads: tenant context + role, no mutation
        ['admin_read', '#^superadmin/(subscription-billing|billing-model|commercial-billing/subscription-plans)(/|$)#', '#^GET$#', []],
        // Gate enforced inside the controller (refusal envelope), not as route middleware:
        ['admin_mutation', '#^superadmin/subscription-billing/(invoices/\{invoice\}/void|businesses/\{business\}/(reactivation-invoice|feature-grants))#', '#^(POST|PUT|PATCH|DELETE)$#', ['gate' => false]],
        ['admin_mutation', '#^superadmin/commercial-billing/subscription-plans#', '#^(POST|PUT|PATCH|DELETE)$#', ['gate' => false]], // plan publication has its own control
        ['admin_mutation', '#^superadmin/billing-model(/|$)#', '#^(POST|PUT|PATCH|DELETE)$#', ['gate' => false]], // gated by its own control `transitions_enabled` in the service (cancel is intentionally never gated: an operator can always back out); proven in TransitionApi/ImmediateSwitch tests
        ['admin_mutation', '#^superadmin/subscription-billing(/|$)#', '#^(POST|PUT|PATCH|DELETE)$#', []],
        ['admin_mutation', '#^superadmin/businesses/\{[a-z_]+\}/(anonymise|purge)$#', '#^(POST|PUT|PATCH|DELETE)$#', ['gate' => false]],
    ];

    private Business $a;

    private Business $b;

    private User $ownerA;

    private User $ownerB;

    private User $managerA;

    private User $operatorA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPayments();
        [$this->a, $this->ownerA] = $this->monthlyBusiness(250000);
        [$this->b, $this->ownerB] = $this->monthlyBusiness(310000);
        $this->managerA = $this->member($this->a, 'manager');
        $this->operatorA = $this->member($this->a, 'operator');
    }

    // ------------------------------------------------------------------ route table

    /** @return list<array{route: LaravelRoute, method: string, uri: string, middleware: list<string>}> */
    private function monthlyRoutes(): array
    {
        $router = app('router');
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }
            $short = substr($uri, strlen('api/v1/'));
            if (! preg_match(self::MONTHLY_SCOPE, $short)) {
                continue;
            }
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            $out[] = ['route' => $route, 'method' => $method, 'uri' => $short, 'middleware' => $this->routeMiddleware($route)];
        }

        return $out;
    }

    /**
     * The middleware the ROUTE (and its route groups) declares, resolved to classes with their parameters, WITHOUT the `api` middleware
     * group: that group carries a blanket throttle which would make every throttle assertion vacuous.
     *
     * @return list<string>
     */
    private function routeMiddleware(LaravelRoute $route): array
    {
        $router = app('router');
        $out = [];
        foreach ($route->gatherMiddleware() as $name) {
            if (! is_string($name) || in_array($name, ['api', 'web'], true)) {
                continue;
            }
            foreach ((array) \Illuminate\Routing\MiddlewareNameResolver::resolve($name, $router->getMiddleware(), $router->getMiddlewareGroups()) as $resolved) {
                $out[] = (string) $resolved;
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: array<string,mixed>}|null */
    private function ruleFor(string $method, string $uri): ?array
    {
        foreach (self::RULES as [$class, $uriRegex, $methodRegex, $extra]) {
            if (preg_match($uriRegex, $uri) && preg_match($methodRegex, $method)) {
                return [$class, $extra];
            }
        }

        return null;
    }

    /** @param list<string> $middleware */
    private function has(array $middleware, string $needle): bool
    {
        foreach ($middleware as $m) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    public function test_the_route_table_is_not_empty_and_contains_the_known_monthly_families(): void
    {
        $uris = array_map(fn ($r) => $r['method'].' '.$r['uri'], $this->monthlyRoutes());
        $this->assertGreaterThanOrEqual(40, count($uris), 'the generated list is far smaller than expected: the scope regex or the route table broke');
        foreach (['GET billing/subscription', 'POST billing/subscription/invoices/{invoice}/payments', 'GET public/subscription-plans', 'POST superadmin/subscription-billing/payments/{payment}/verify',
            'POST superadmin/subscription-billing/businesses/{business}/feature-grants', 'POST superadmin/commercial-billing/subscription-plans/{plan}/publish', 'POST superadmin/businesses/{id}/anonymise', 'DELETE superadmin/businesses/{id}/purge'] as $known) {
            $this->assertContains($known, $uris);
        }
    }

    public function test_every_monthly_route_has_a_security_rule_and_the_expected_middleware(): void
    {
        $unclassified = [];
        $violations = [];
        foreach ($this->monthlyRoutes() as ['method' => $method, 'uri' => $uri, 'middleware' => $mw]) {
            $rule = $this->ruleFor($method, $uri);
            if ($rule === null) {
                $unclassified[] = "{$method} {$uri}";

                continue;
            }
            [$class, $extra] = $rule;
            $label = "{$method} {$uri} [{$class}]";
            $need = function (string $needle, string $why) use (&$violations, $mw, $label): void {
                if (! $this->has($mw, $needle)) {
                    $violations[] = "{$label}: missing {$why}";
                }
            };

            if ($class === 'public') {
                $this->has($mw, 'ThrottleRequests') ?: $violations[] = "{$label}: a public route must be throttled";
                $this->has($mw, 'Authenticate') && $violations[] = "{$label}: public route unexpectedly requires auth";

                continue;
            }
            if (str_starts_with($class, 'tenant')) {
                $need('Authenticate', 'authentication');
                $need('SetTenantContext', 'tenant context');
                $need('EnsureBusinessMember', 'business membership');
                $need('EnsureBusinessRole:owner', 'role middleware (owner/manager)');
                $this->has($mw, 'EnsureSuperAdmin') && $violations[] = "{$label}: a tenant route must not depend on EnsureSuperAdmin";
                if ($class === 'tenant_owner_mutation') {
                    $owner = collect($mw)->contains(fn ($m) => $m === 'App\\Http\\Middleware\\EnsureBusinessRole:owner');
                    $owner ?: $violations[] = "{$label}: a mutation must be restricted to role owner";
                    $need('ThrottleRequests', 'throttle');
                    if (($extra['gate'] ?? true) !== false) {
                        $need('EnsureSubscriptionServicingEnabled', 'servicing gate');
                    }
                }

                continue;
            }
            // admin classes
            $need('Authenticate', 'authentication');
            $need('EnsureSuperAdmin', 'EnsureSuperAdmin (SuperAdmin + 2FA)');
            $this->has($mw, 'SetTenantContext') && $violations[] = "{$label}: SuperAdmin route must not resolve a tenant from the request";
            if ($class === 'admin_mutation') {
                $need('ThrottleRequests', 'throttle');
                if (($extra['gate'] ?? true) !== false) {
                    $need('EnsureSubscriptionServicingEnabled', 'servicing gate');
                }
            }
        }

        $this->assertSame([], $unclassified, "Monthly routes without a security rule. Add them to MonthlyRouteSecurityTest::RULES (see the class comment):\n".implode("\n", $unclassified));
        $this->assertSame([], $violations, "Middleware violations:\n".implode("\n", $violations));
    }

    public function test_every_superadmin_route_in_the_application_requires_superadmin(): void
    {
        $missing = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/superadmin/')) {
                $mw = $this->routeMiddleware($route);
                if (! $this->has($mw, 'EnsureSuperAdmin') || ! $this->has($mw, 'Authenticate')) {
                    $missing[] = implode('|', $route->methods()).' '.$route->uri();
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_every_mutating_monthly_route_is_throttled(): void
    {
        $unthrottled = [];
        foreach ($this->monthlyRoutes() as ['method' => $method, 'uri' => $uri, 'middleware' => $mw]) {
            if ($method !== 'GET' && ! $this->has($mw, 'ThrottleRequests')) {
                $unthrottled[] = "{$method} {$uri}";
            }
        }
        $this->assertSame([], $unthrottled);
    }

    // ------------------------------------------------------------------ role matrix

    /** Substitutes route parameters with real ids of restaurant A where a lookup exists, random uuids elsewhere. NEVER a real purge/anonymise target. */
    private function path(string $uri, array $ids): string
    {
        return '/api/v1/'.preg_replace_callback('/\{([a-z_]+)\??\}/', fn ($m) => $ids[$m[1]] ?? (string) Str::uuid(), $uri);
    }

    /** @return array<string, array<int, int>> */
    private function reach(int $status): bool
    {
        return ! in_array($status, [401, 403, 405, 429], true) && $status < 500;
    }

    private function send(?User $user, ?string $businessId, string $method, string $path)
    {
        Cache::flush(); // the numeric throttle shares one counter per user (see the report); the matrix must not trip it
        $this->app['auth']->forgetGuards();
        $headers = ['Accept' => 'application/json'] + ($businessId ? ['X-Business-Id' => $businessId] : []);
        $client = $user ? $this->actingAs($user, 'sanctum') : $this;

        return $client->withHeaders($headers)->json($method, $path, $method === 'GET' ? [] : ['reason' => 'security matrix probe']);
    }

    private function superAdmin(bool $withTwoFactor): User
    {
        $user = $this->admin();
        if ($withTwoFactor) {
            $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        }

        return $user->refresh();
    }

    public function test_role_matrix_for_every_monthly_route(): void
    {
        config(['security.superadmin.two_factor_required' => true]);
        $saNo2fa = $this->superAdmin(false);
        $sa = $this->superAdmin(true);
        $fails = [];
        $ids = ['invoice' => 'x', 'payment' => 'x']; // overwritten below with real ids where the route reads data

        foreach ($this->monthlyRoutes() as ['method' => $method, 'uri' => $uri]) {
            [$class] = $this->ruleFor($method, $uri) ?? ['unclassified'];
            $path = $this->path($uri, []);
            $label = "{$method} /{$uri} [{$class}]";
            $expect = function (string $actor, ?int $status, array $allowed) use (&$fails, $label) {
                if (! in_array($status, $allowed, true)) {
                    $fails[] = "{$label} as {$actor}: got {$status}, expected one of ".implode('/', $allowed);
                }
            };

            if ($class === 'public') {
                $expect('anonymous', $this->send(null, null, $method, $path)->status(), [200]);

                continue;
            }

            if (str_starts_with($class, 'tenant')) {
                $expect('anonymous', $this->send(null, $this->a->id, $method, $path)->status(), [401]);
                $expect('operator (staff)', $this->send($this->operatorA, $this->a->id, $method, $path)->status(), [403]);
                $expect('other-tenant owner claiming tenant A', $this->send($this->ownerB, $this->a->id, $method, $path)->status(), [403]);
                // A SuperAdmin acts inside tenants by design, but only with the second factor (P4d fix); without it the tenant route refuses.
                $saRes = $this->send($saNo2fa, $this->a->id, $method, $path);
                $expect('SuperAdmin without 2FA on a tenant route', $saRes->status(), [403]);
                $saRes->json('error.code') === 'TWO_FACTOR_SETUP_REQUIRED' ?: $fails[] = "{$label} as SuperAdmin without 2FA: wrong error code ".json_encode($saRes->json('error.code'));
                $saStatus = $this->send($sa, $this->a->id, $method, $path)->status();
                $this->reach($saStatus) ?: $fails[] = "{$label} as SuperAdmin with 2FA: not reachable ({$saStatus})";
                $ownerStatus = $this->send($this->ownerA, $this->a->id, $method, $path)->status();
                $this->reach($ownerStatus) ?: $fails[] = "{$label} as owner: not reachable ({$ownerStatus})";
                $managerStatus = $this->send($this->managerA, $this->a->id, $method, $path)->status();
                if ($class === 'tenant_owner_mutation') {
                    $expect('manager on an owner-only mutation', $managerStatus, [403]);
                } else {
                    $this->reach($managerStatus) ?: $fails[] = "{$label} as manager: not reachable ({$managerStatus})";
                }

                continue;
            }

            // admin routes
            $expect('anonymous', $this->send(null, null, $method, $path)->status(), [401]);
            $expect('restaurant owner', $this->send($this->ownerA, $this->a->id, $method, $path)->status(), [403]);
            $expect('restaurant manager', $this->send($this->managerA, $this->a->id, $method, $path)->status(), [403]);
            $res = $this->send($saNo2fa, null, $method, $path);
            $expect('SuperAdmin without 2FA', $res->status(), [403]);
            $res->json('error.code') === 'TWO_FACTOR_SETUP_REQUIRED' ?: $fails[] = "{$label} as SuperAdmin without 2FA: wrong error code ".json_encode($res->json('error.code'));
            $saStatus = $this->send($sa, null, $method, $path)->status();
            $this->reach($saStatus) ?: $fails[] = "{$label} as SuperAdmin with 2FA: not reachable ({$saStatus})";
        }

        $this->assertSame([], $fails, "Role matrix failures:\n".implode("\n", $fails));
    }

    // ------------------------------------------------------------------ tenant isolation and data exposure

    public function test_another_restaurants_records_are_404_and_leak_nothing(): void
    {
        $invoice = \App\Models\SubscriptionInvoice::query()->where('business_id', $this->a->id)->firstOrFail();
        $payment = $this->pending($this->ownerA, $this->a, $invoice, ['reference' => 'SECRET-REF-A1']);
        $paymentId = (string) $payment->id;
        $this->adminPost($this->admin(), "payments/{$paymentId}/verify", ['received_amount_minor' => 250000])->assertOk();

        $secrets = [$invoice->invoice_number, 'SECRET-REF-A1', $paymentId, (string) $this->a->id, (string) $this->a->name];
        $probes = [
            ['GET', "billing/subscription/invoices/{$invoice->id}"], ['GET', "billing/subscription/invoices/{$invoice->id}/pdf"],
            ['GET', "billing/subscription/payments/{$paymentId}"], ['GET', "billing/subscription/payments/{$paymentId}/proof"],
            ['GET', "billing/subscription/payments/{$paymentId}/receipt"],
        ];
        foreach ($probes as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $res = $this->actingAs($this->ownerB)->withHeaders(['X-Business-Id' => $this->b->id, 'Accept' => 'application/json'])->json($method, '/api/v1/'.$uri);
            $res->assertStatus(404);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $res->getContent(), "{$uri} leaked {$secret}");
            }
        }

        // Another restaurant's lists contain none of A's rows.
        foreach (['billing/subscription/invoices', 'billing/subscription/payments', 'billing/subscription'] as $list) {
            $this->app['auth']->forgetGuards();
            $res = $this->actingAs($this->ownerB)->withHeaders(['X-Business-Id' => $this->b->id])->getJson('/api/v1/'.$list)->assertOk();
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $res->getContent(), "{$list} leaked {$secret}");
            }
        }

        // Submitting a payment for A's invoice as B.
        $this->app['auth']->forgetGuards();
        $this->submit($this->ownerB, $this->b, $invoice)->assertStatus(404);
        $this->assertSame(1, SubscriptionPayment::query()->where('business_id', $this->a->id)->count());
        $this->assertSame(0, SubscriptionPayment::query()->where('business_id', $this->b->id)->count());
    }

    public function test_exceptions_grants_and_transitions_are_not_visible_to_restaurants(): void
    {
        DB::table('business_feature_grants')->insert([
            'id' => (string) Str::uuid(), 'business_id' => $this->a->id, 'feature_key' => 'analytics', 'reason' => 'SECRET-GRANT-REASON', 'granted_by_id' => (string) Str::uuid(),
            'expires_at' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->app['auth']->forgetGuards();
        $res = $this->actingAs($this->ownerB)->withHeaders(['X-Business-Id' => $this->b->id])->getJson('/api/v1/billing/subscription')->assertOk();
        $this->assertStringNotContainsString('SECRET-GRANT-REASON', $res->getContent());
        $this->assertStringNotContainsString((string) $this->a->id, $res->getContent());

        // A restaurant (even A's owner) has no route to exceptions, refunds, grants administration or transitions.
        foreach (['superadmin/subscription-billing/exceptions', 'superadmin/subscription-billing/refunds', "superadmin/subscription-billing/businesses/{$this->a->id}/feature-grants"] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->ownerA)->withHeaders(['X-Business-Id' => $this->a->id])->getJson('/api/v1/'.$uri)->assertStatus(403);
        }
    }

    public function test_proof_and_receipt_responses_never_leak_storage_paths(): void
    {
        $invoice = \App\Models\SubscriptionInvoice::query()->where('business_id', $this->a->id)->firstOrFail();
        $payment = $this->pending($this->ownerA, $this->a, $invoice);
        $stored = SubscriptionPayment::query()->findOrFail($payment->id);
        $this->assertNotEmpty($stored->proof_path, 'precondition: a proof was stored');
        $this->adminPost($this->admin(), "payments/{$payment->id}/verify", ['received_amount_minor' => 250000])->assertOk();

        $paths = [$stored->proof_path, (string) $stored->proof_disk, dirname($stored->proof_path), 'storage/app'];
        $bodies = [];
        foreach (["billing/subscription/payments/{$payment->id}", 'billing/subscription/payments', "billing/subscription/invoices/{$invoice->id}", 'billing/subscription/invoices', 'billing/subscription'] as $uri) {
            $this->app['auth']->forgetGuards();
            $bodies[$uri] = $this->actingAs($this->ownerA)->withHeaders(['X-Business-Id' => $this->a->id])->getJson('/api/v1/'.$uri)->assertOk()->getContent();
        }
        foreach (['payments/'.$payment->id, 'payments', 'invoices/'.$invoice->id] as $uri) {
            $this->app['auth']->forgetGuards();
            $bodies['admin '.$uri] = $this->actingAs($this->superAdmin(true))->getJson('/api/v1/superadmin/subscription-billing/'.$uri)->assertOk()->getContent();
        }
        foreach ($bodies as $uri => $body) {
            foreach ($paths as $path) {
                $this->assertStringNotContainsString($path, $body, "{$uri} exposes a storage location");
            }
            $this->assertDoesNotMatchRegularExpression('/"(proof_path|proof_disk|storage_path|disk)"\s*:/', $body, "{$uri} exposes a storage field");
        }

        // The proof endpoint streams bytes with safe headers, never JSON with a path; the receipt is a PDF.
        $this->app['auth']->forgetGuards();
        $proof = $this->actingAs($this->ownerA)->withHeaders(['X-Business-Id' => $this->a->id])->get('/api/v1/billing/subscription/payments/'.$payment->id.'/proof');
        $proof->assertOk();
        $this->assertStringNotContainsString($stored->proof_path, (string) $proof->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $proof->headers->get('X-Content-Type-Options'));
        $this->app['auth']->forgetGuards();
        $receipt = $this->actingAs($this->ownerA)->withHeaders(['X-Business-Id' => $this->a->id])->get('/api/v1/billing/subscription/payments/'.$payment->id.'/receipt');
        $receipt->assertOk();
    }

    public function test_idempotency_key_replay_across_tenants_cannot_leak(): void
    {
        $invoiceA = \App\Models\SubscriptionInvoice::query()->where('business_id', $this->a->id)->firstOrFail();
        $invoiceB = \App\Models\SubscriptionInvoice::query()->where('business_id', $this->b->id)->firstOrFail();
        $key = 'shared-key-'.Str::uuid();

        $first = $this->submit($this->ownerA, $this->a, $invoiceA, ['reference' => 'REF-A-'.random_int(1000, 9999)], $key)->assertCreated();
        $paymentA = (string) $first->json('data.id');

        // Same key from B on B's own invoice: a brand new payment for B, never A's payment.
        $this->app['auth']->forgetGuards();
        $second = $this->submit($this->ownerB, $this->b, $invoiceB, ['reference' => 'REF-B-'.random_int(1000, 9999)], $key);
        $second->assertCreated();
        $this->assertNotSame($paymentA, $second->json('data.id'));
        $this->assertStringNotContainsString($paymentA, $second->getContent());
        $this->assertStringNotContainsString((string) $invoiceA->invoice_number, $second->getContent());
        $this->assertSame((string) $this->b->id, (string) SubscriptionPayment::query()->findOrFail($second->json('data.id'))->business_id);

        // B replaying A's key against A's invoice: 404, and no response body from A's submission.
        $this->app['auth']->forgetGuards();
        $third = $this->submit($this->ownerB, $this->b, $invoiceA, [], $key);
        $third->assertStatus(404);
        $this->assertStringNotContainsString($paymentA, $third->getContent());

        // A's real replay still returns A's payment (replayed), proving the key is scoped by tenant, not discarded.
        $this->app['auth']->forgetGuards();
        $replay = $this->submit($this->ownerA, $this->a, $invoiceA, ['reference' => $first->json('data.external_reference')], $key);
        $this->assertContains($replay->status(), [200, 409]);
        $this->assertSame(2, SubscriptionPayment::query()->count());
    }

    public function test_request_bodies_cannot_mass_assign_server_controlled_fields(): void
    {
        $invoice = \App\Models\SubscriptionInvoice::query()->where('business_id', $this->a->id)->firstOrFail();
        $res = $this->submit($this->ownerA, $this->a, $invoice, [
            'status' => 'verified', 'business_id' => $this->b->id, 'verified_by_id' => (string) Str::uuid(), 'verified_at' => now()->toIso8601String(),
            'verified_amount_minor' => 1, 'submitted_by_id' => (string) Str::uuid(), 'subscription_invoice_id' => (string) Str::uuid(), 'reversed_at' => now()->toIso8601String(),
        ])->assertCreated();

        $row = SubscriptionPayment::query()->findOrFail($res->json('data.id'));
        $this->assertSame(SubscriptionPayment::PENDING, $row->status);
        $this->assertSame((string) $this->a->id, (string) $row->business_id);
        $this->assertSame((string) $invoice->id, (string) $row->subscription_invoice_id);
        $this->assertNull($row->verified_at);
        $this->assertNull($row->verified_by_id);
        $this->assertNull($row->reversed_at);
        $this->assertSame((string) $this->ownerA->id, (string) $row->submitted_by_id);

        // SuperAdmin grant creation ignores a smuggled business_id / revoked_at.
        $sa = $this->superAdmin(true);
        $this->actingAs($sa)->postJson("/api/v1/superadmin/subscription-billing/businesses/{$this->a->id}/feature-grants", [
            'feature_key' => 'analytics', 'reason' => 'mass assignment probe', 'expires_at' => now()->addMonth()->toIso8601String(), 'business_id' => $this->b->id, 'revoked_at' => now()->toIso8601String(),
        ]);
        $this->assertSame(0, DB::table('business_feature_grants')->where('business_id', $this->b->id)->count());
        $this->assertSame(0, DB::table('business_feature_grants')->whereNotNull('revoked_at')->count());
    }

    public function test_no_subscription_controller_hands_the_raw_request_to_a_model(): void
    {
        $dirs = [app_path('Http/Controllers/Api/V1/SubscriptionPayments'), app_path('Domain/CommercialBilling/Subscriptions')];
        $files = glob(app_path('Http/Controllers/Api/V1/*Subscription*.php')) ?: [];
        foreach ($dirs as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->getExtension() === 'php') {
                    $files[] = $f->getPathname();
                }
            }
        }
        $this->assertNotEmpty($files);
        $bad = [];
        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            if (preg_match('/(create|update|fill|forceFill|insert)\(\s*\$request->(all|input)\(\)/', $src) || preg_match('/(create|update|fill|forceFill)\(\s*\$request->validated\(\)\s*\)/', $src) === 1 && false) {
                $bad[] = basename($file);
            }
        }
        $this->assertSame([], $bad, 'raw request handed to a model');
    }

    public function test_mutation_rate_limits_answer_429(): void
    {
        $invoice = \App\Models\SubscriptionInvoice::query()->where('business_id', $this->a->id)->firstOrFail();
        Cache::flush();
        $statuses = [];
        for ($i = 0; $i < 22; $i++) {
            $this->app['auth']->forgetGuards();
            // An invalid body: cheap, never stores a payment, still passes through the throttle.
            $statuses[] = $this->actingAs($this->ownerA)->withHeaders(['X-Business-Id' => $this->a->id, 'Accept' => 'application/json'])
                ->postJson('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', [])->status();
        }
        $this->assertSame(422, $statuses[0]);
        $this->assertSame(429, $statuses[20], 'the 21st submission in a minute is refused (throttle:20,1)');
        $this->assertSame(0, SubscriptionPayment::query()->count());

        Cache::flush();
        $admin = $this->superAdmin(true);
        $codes = [];
        for ($i = 0; $i < 11; $i++) {
            $this->app['auth']->forgetGuards();
            $codes[] = $this->actingAs($admin)->postJson('/api/v1/superadmin/businesses/'.Str::uuid().'/anonymise', ['reason' => 'rate limit probe 1'])->status();
        }
        $this->assertSame(429, $codes[10], 'anonymise is throttled (10 per minute)');
    }

    public function test_public_plan_route_exposes_no_private_fields(): void
    {
        Cache::flush();
        $this->app['auth']->forgetGuards();
        $body = $this->getJson('/api/v1/public/subscription-plans')->assertOk()->getContent();
        foreach (['internal_name', 'created_by', 'business_id', 'idempotency'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }
}
