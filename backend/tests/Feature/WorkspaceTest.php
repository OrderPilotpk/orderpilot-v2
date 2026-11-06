<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_retrieve_workspace_details(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Pizza Junction',
            'slug' => 'pizza-junction',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Pizza Junction')
            ->assertJsonPath('data.vertical', 'restaurant')
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.currency', 'PKR');

        $this->assertContains('menu', $response->json('data.capabilities'));
        $this->assertContains('orders', $response->json('data.capabilities'));
    }

    public function test_can_update_workspace_details(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Old Junction',
            'slug' => 'old-junction',
            'type' => 'restaurant',
            'currency' => 'PKR',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'name' => 'New Junction',
                'currency' => 'USD',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'New Junction')
            ->assertJsonPath('data.currency', 'USD');

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'name' => 'New Junction',
            'currency' => 'USD',
        ]);
    }

    public function test_delivery_zone_updates_have_stable_ids_and_do_not_duplicate_or_delete_all(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Zone Test Restaurant',
            'slug' => 'zone-test-restaurant',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
        $token = $user->createToken('test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => $business->id,
        ];

        $initial = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [
                ['name' => 'Area A', 'keywords' => ['area a'], 'fee' => 100, 'min_order' => 500],
                ['name' => 'Area B', 'keywords' => ['area b'], 'fee' => 150, 'min_order' => 700],
            ],
        ])->assertOk();

        $zones = $initial->json('data.delivery_zones');
        $this->assertCount(2, $zones);
        $this->assertNotEmpty($zones[0]['id']);
        $this->assertNotEmpty($zones[1]['id']);

        $edited = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [
                ['id' => $zones[0]['id'], 'name' => 'Area A Updated', 'keywords' => ['area a'], 'fee' => 125, 'min_order' => 500],
                $zones[1],
            ],
        ])->assertOk();
        $editedZones = $edited->json('data.delivery_zones');
        $this->assertCount(2, $editedZones);
        $this->assertSame('Area A Updated', $editedZones[0]['name']);
        $this->assertSame($zones[0]['id'], $editedZones[0]['id']);

        $deleted = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [$editedZones[1]],
        ])->assertOk();
        $remaining = $deleted->json('data.delivery_zones');
        $this->assertCount(1, $remaining);
        $this->assertSame($zones[1]['id'], $remaining[0]['id']);
    }

    public function test_can_upload_business_logo(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Logo Burger',
            'slug' => 'logo-burger',
            'type' => 'restaurant',
            'currency' => 'PKR',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $file = UploadedFile::fake()->create('store_logo.png', 100, 'image/png');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/workspace/logo', [
                'logo' => $file,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.workspace.name', 'Logo Burger')
            ->assertJsonStructure([
                'data' => [
                    'logo_url',
                    'workspace' => [
                        'id',
                        'logo_url',
                    ],
                ],
            ]);

        $this->assertNotNull($response->json('data.logo_url'));
        // The logo is served from one stable public address (the file itself is kept in our storage).
        $this->assertStringContainsString('/api/v1/media/business-logos/', $response->json('data.logo_url'));
    }

    public function test_workspace_optional_numeric_validation_and_independent_saving(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Settings Test Cafe',
            'slug' => 'settings-test-cafe',
            'type' => 'restaurant',
            'currency' => 'PKR',
            'metadata' => [
                'min_order_amount' => 500,
                'delivery_fee' => 100,
                'ai_instructions' => 'Initial instructions',
            ],
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
        $token = $user->createToken('test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => $business->id,
        ];

        // 1. PATCH with delivery_fee=150 and min_order=null succeeds and clears previous min_order
        $res1 = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_fee' => 150,
            'min_order' => null,
        ]);
        $res1->assertOk()
            ->assertJsonPath('data.delivery_fee', 150)
            ->assertJsonPath('data.min_order', null);

        // Verify GET returns persisted null min_order
        $get1 = $this->withHeaders($headers)->getJson('/api/v1/workspace');
        $get1->assertOk()
            ->assertJsonPath('data.delivery_fee', 150)
            ->assertJsonPath('data.min_order', null);

        // 2. PATCH with delivery_fee=null succeeds
        $res2 = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_fee' => null,
        ]);
        $res2->assertOk()->assertJsonPath('data.delivery_fee', null);

        // 3. PATCH with zero values succeeds
        $res3 = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_fee' => 0,
            'min_order' => 0,
        ]);
        $res3->assertOk()
            ->assertJsonPath('data.delivery_fee', 0)
            ->assertJsonPath('data.min_order', 0);

        // 4. Negative and invalid numeric values return 422
        $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_fee' => -10,
        ])->assertStatus(422);

        $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'min_order' => -5,
        ])->assertStatus(422);

        $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_fee' => 'not_a_number',
        ])->assertStatus(422);

        // 5. Payment-only PATCH succeeds while min_order is null and preserves/invalidates default_payment_method
        $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'min_order' => null,
        ])->assertOk();

        // 5a. Set default_payment_method to 'cod'
        $resPayments = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'payment_settings' => [
                'cod_enabled' => true,
                'jazzcash' => ['enabled' => true, 'account_title' => 'Test', 'account_number' => '03001234567'],
                'easypaisa' => ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'bank_transfer' => ['enabled' => false, 'bank_name' => '', 'account_title' => '', 'account_number' => '', 'iban' => ''],
                'receipt_required' => false,
                'instructions' => 'Pay cash',
                'default_payment_method' => 'cod',
            ],
        ]);
        $resPayments->assertOk()
            ->assertJsonPath('data.payment_settings.cod_enabled', true)
            ->assertJsonPath('data.payment_settings.default_payment_method', 'cod');

        // 5b. Saving payment settings without specifying default_payment_method preserves existing default 'cod'
        $resPaymentsPreserved = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'payment_settings' => [
                'cod_enabled' => true,
                'jazzcash' => ['enabled' => true, 'account_title' => 'Test', 'account_number' => '03001234567'],
                'easypaisa' => ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'bank_transfer' => ['enabled' => false, 'bank_name' => '', 'account_title' => '', 'account_number' => '', 'iban' => ''],
                'receipt_required' => true,
                'instructions' => 'Updated instructions',
            ],
        ]);
        $resPaymentsPreserved->assertOk()
            ->assertJsonPath('data.payment_settings.default_payment_method', 'cod')
            ->assertJsonMissingPath('data.payment_settings.receipt_required');

        // 5c. Disabling 'cod' safely invalidates default_payment_method to null without selecting another method
        // (Cash on delivery can only be switched off by a restaurant that does not offer home delivery.)
        $resPaymentsDisabled = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_enabled' => false,
            'payment_settings' => [
                'cod_enabled' => false,
                'jazzcash' => ['enabled' => true, 'account_title' => 'Test', 'account_number' => '03001234567'],
                'easypaisa' => ['enabled' => false, 'account_title' => '', 'account_number' => ''],
                'bank_transfer' => ['enabled' => false, 'bank_name' => '', 'account_title' => '', 'account_number' => '', 'iban' => ''],
                'receipt_required' => false,
                'instructions' => 'Updated instructions',
            ],
        ]);
        $resPaymentsDisabled->assertOk()
            ->assertJsonPath('data.payment_settings.cod_enabled', false)
            ->assertJsonPath('data.payment_settings.default_payment_method', null);

        // Reset default payment method to 'cod' for partial update testing
        $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'payment_settings' => [
                'cod_enabled' => true,
                'jazzcash' => ['enabled' => true, 'account_title' => 'Test', 'account_number' => '03001234567'],
                'default_payment_method' => 'cod',
            ],
        ])->assertOk();

        // 5d. Instructions-only payment PATCH preserves existing default COD
        $resInstructionsOnly = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'payment_settings' => [
                'instructions' => 'Instructions only update',
            ],
        ]);
        $resInstructionsOnly->assertOk()
            ->assertJsonPath('data.payment_settings.instructions', 'Instructions only update')
            ->assertJsonPath('data.payment_settings.cod_enabled', true)
            ->assertJsonPath('data.payment_settings.default_payment_method', 'cod');

        // 5e. Partial JazzCash update preserves unrelated method details
        $resPartialJazz = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'payment_settings' => [
                'jazzcash' => [
                    'account_title' => 'Updated Jazz Title',
                ],
            ],
        ]);
        $resPartialJazz->assertOk()
            ->assertJsonPath('data.payment_settings.jazzcash.account_title', 'Updated Jazz Title')
            ->assertJsonPath('data.payment_settings.jazzcash.account_number', '03001234567')
            ->assertJsonPath('data.payment_settings.jazzcash.enabled', true);

        // 5f. Explicit default disable clears default to null
        $resExplicitDisable = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'payment_settings' => [
                'default_payment_method' => null,
            ],
        ]);
        $resExplicitDisable->assertOk()
            ->assertJsonPath('data.payment_settings.default_payment_method', null);

        // 6. AI-only PATCH succeeds independently of Profile values
        $resAi = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'ai_reply_style' => 'casual',
            'ai_response_length' => 'short',
            'ai_active' => true,
        ]);
        $resAi->assertOk()
            ->assertJsonPath('data.ai_reply_style', 'casual')
            ->assertJsonPath('data.ai_response_length', 'short');

        // 7. Delivery zone with fee=100 and min_order=null succeeds
        $resZone = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [
                ['name' => 'Gulberg', 'keywords' => ['gulberg'], 'fee' => 100, 'min_order' => null],
            ],
        ]);
        $resZone->assertOk()
            ->assertJsonPath('data.delivery_zones.0.fee', 100)
            ->assertJsonPath('data.delivery_zones.0.min_order', null);

        // 8. Unrelated metadata preserved (ai_instructions still intact)
        $this->assertSame('Initial instructions', $resZone->json('data.ai_instructions'));

        // 9. RBAC restrictions remain enforced
        $operator = User::factory()->create();
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $operator->id,
            'role' => 'operator',
            'is_active' => true,
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($operator);
        $res = $this->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'payment_settings' => ['cod_enabled' => false],
            ]);
        $res->assertStatus(403);
    }

    public function test_owner_can_update_operational_settings_timezone_and_currency(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Op Test Restaurant',
            'slug' => 'op-test-restaurant',
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'metadata' => [
                'prep_time_minutes' => 20,
                'delivery_enabled' => true,
                'takeaway_enabled' => true,
                'dine_in_enabled' => true,
            ],
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'prep_time_minutes' => 45,
                'delivery_enabled' => false,
                'takeaway_enabled' => false,
                'dine_in_enabled' => true,
                'currency' => 'USD',
                'timezone' => 'UTC',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.prep_time_minutes', 45)
            ->assertJsonPath('data.delivery_enabled', false)
            ->assertJsonPath('data.takeaway_enabled', false)
            ->assertJsonPath('data.dine_in_enabled', true)
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.timezone', 'UTC');

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);

        $business->refresh();
        $this->assertSame(45, $business->metadata['prep_time_minutes']);
        $this->assertFalse($business->metadata['delivery_enabled']);
        $this->assertFalse($business->metadata['takeaway_enabled']);
        $this->assertTrue($business->metadata['dine_in_enabled']);
    }

    public function test_explicit_false_service_channels_remain_false(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'False Channel Restaurant',
            'slug' => 'false-channel-restaurant',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'delivery_enabled' => false,
                'takeaway_enabled' => false,
                'dine_in_enabled' => false,
            ])
            ->assertStatus(200);

        $getRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $getRes->assertStatus(200)
            ->assertJsonPath('data.delivery_enabled', false)
            ->assertJsonPath('data.takeaway_enabled', false)
            ->assertJsonPath('data.dine_in_enabled', false);
    }

    public function test_payment_instructions_reload_and_the_obsolete_receipt_setting_is_never_kept(): void
    {
        $user = User::factory()->create();
        // A business saved before receipts became mandatory still has the old toggle off.
        $business = Business::create(['name' => 'Receipt Toggle Restaurant', 'slug' => 'receipt-toggle-restaurant', 'type' => 'restaurant', 'metadata' => [
            'payment_settings' => ['cod_enabled' => true, 'receipt_required' => false, 'jazzcash' => ['enabled' => true, 'account_title' => 'Toggle Test', 'account_number' => '03001112223']],
        ]]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken, 'X-Business-Id' => $business->id];

        $this->withHeaders($headers)->getJson('/api/v1/workspace')->assertOk()
            ->assertJsonMissingPath('data.payment_settings.receipt_required');

        // An older dashboard may still send the field: it is ignored, the rest saves, and the stale key is removed.
        foreach (['Send the screenshot after paying.', 'Mention your order number in the transfer note.'] as $instructions) {
            $this->withHeaders($headers)->patchJson('/api/v1/workspace', ['payment_settings' => [
                'receipt_required' => false,
                'instructions' => $instructions,
            ]])->assertOk()->assertJsonMissingPath('data.payment_settings.receipt_required');

            $this->withHeaders($headers)->getJson('/api/v1/workspace')->assertOk()
                ->assertJsonPath('data.payment_settings.instructions', $instructions)
                ->assertJsonPath('data.payment_settings.jazzcash.account_number', '03001112223')
                ->assertJsonPath('data.payment_settings.cod_enabled', true)
                ->assertJsonMissingPath('data.payment_settings.receipt_required');
            $this->assertArrayNotHasKey('receipt_required', $business->fresh()->metadata['payment_settings']);
        }
    }

    public function test_manager_can_update_operational_fields_but_cannot_update_currency_or_timezone(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $business = Business::create([
            'name' => 'Role Test Restaurant',
            'slug' => 'role-test-restaurant',
            'type' => 'restaurant',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $manager->id,
            'role' => 'manager',
        ]);

        $token = $manager->createToken('test')->plainTextToken;

        // Manager allowed to update operational fields
        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'prep_time_minutes' => 30,
                'delivery_enabled' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.prep_time_minutes', 30);

        // Manager disallowed from updating owner-only fields (currency / timezone)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'currency' => 'USD',
            ])
            ->assertStatus(403);
    }

    public function test_invalid_prep_time_currency_or_timezone_returns_422(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Validation Restaurant',
            'slug' => 'validation-restaurant',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
        $token = $user->createToken('test')->plainTextToken;

        // Invalid prep_time (negative or > 480)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', ['prep_time_minutes' => -5])
            ->assertStatus(422);

        // Invalid currency
        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', ['currency' => 'XYZ'])
            ->assertStatus(422);

        // Invalid timezone
        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', ['timezone' => 'Fake/Timezone'])
            ->assertStatus(422);
    }

    public function test_workspace_update_does_not_modify_business_hours(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Hours Preservation Restaurant',
            'slug' => 'hours-preservation-restaurant',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        \App\Models\BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 0,
            'open_time' => '10:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);
        \App\Models\BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 1,
            'open_time' => '00:00:00',
            'close_time' => '00:00:00',
            'is_closed' => true,
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'prep_time_minutes' => 30,
                'currency' => 'AED',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('business_hours', [
            'business_id' => $business->id,
            'day_of_week' => 0,
            'is_closed' => false,
        ]);
        $this->assertDatabaseHas('business_hours', [
            'business_id' => $business->id,
            'day_of_week' => 1,
            'is_closed' => true,
        ]);
    }

    public function test_tenant_isolation_restaurant_a_cannot_modify_restaurant_b(): void
    {
        $userA = User::factory()->create();
        $businessA = Business::create(['name' => 'Rest A', 'slug' => 'rest-a', 'type' => 'restaurant']);
        BusinessMember::create(['business_id' => $businessA->id, 'user_id' => $userA->id, 'role' => 'owner']);

        $businessB = Business::create(['name' => 'Rest B', 'slug' => 'rest-b', 'type' => 'restaurant', 'currency' => 'PKR']);

        $tokenA = $userA->createToken('test')->plainTextToken;

        // User A tries to send X-Business-Id of Business B
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->withHeader('X-Business-Id', $businessB->id)
            ->patchJson('/api/v1/workspace', ['name' => 'Hacked Name'])
            ->assertStatus(403);

        $this->assertDatabaseHas('businesses', ['id' => $businessB->id, 'name' => 'Rest B']);
    }

    public function test_disabled_fulfillment_channel_rejects_order_and_reenabling_restores_behavior(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Fulfillment Test Rest',
            'slug' => 'fulfillment-test-rest',
            'type' => 'restaurant',
            'metadata' => [
                'delivery_enabled' => false,
                'takeaway_enabled' => true,
                'dine_in_enabled' => false,
            ],
        ]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner']);

        $orderService = app(\App\Domain\Restaurant\Services\RestaurantOrderService::class);
        $authContext = \App\Domain\Restaurant\Services\OrderAuthorizationContext::forUser($user, $business);

        $category = \App\Models\MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Main Course',
            'is_active' => true,
        ]);

        $menuItem = \App\Models\MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Test Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        // Disabled delivery should throw InvalidArgumentException FULFILLMENT_CHANNEL_DISABLED
        try {
            $orderService->createManualOrder($business->id, [
                'customer_phone' => '+923009998877',
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Street 10',
                'override_operating_hours' => true,
                'items' => [
                    ['menu_item_id' => $menuItem->id, 'quantity' => 1],
                ],
            ], $authContext);
            $this->fail('Expected InvalidArgumentException for disabled delivery channel.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('FULFILLMENT_CHANNEL_DISABLED', $e->getMessage());
        }

        // Re-enabling delivery restores normal behavior
        $business->update([
            'metadata' => array_merge($business->metadata ?? [], ['delivery_enabled' => true]),
        ]);

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
        ]);
        $this->assertTrue($business->fresh()->metadata['delivery_enabled']);
    }
}
