<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Why the staging Meta token kept dying ("Error validating access token: The user has not authorized application ..."):
 *  - Disconnect revoked whatever token the connection held, and a connection that ran on the platform's shared system
 *    user token held a copy of it, so one Disconnect killed the token for everyone.
 *  - The shared token was copied into each restaurant's connection, so rotating the secret never reached it.
 * These tests pin the fixed behaviour.
 */
class MetaTokenStabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.meta.app_id' => 'APP_STAGING',
            'services.meta.app_secret' => 'SECRET',
            'services.meta.system_user_token' => 'PLATFORM_TOKEN_1',
            'services.meta.embedded_signup_config_id' => null,
        ]);
        $this->user = User::factory()->create();
        $this->business = Business::create(['name' => 'White Meat', 'slug' => 'white-meat', 'email' => 'w@test.com', 'phone' => '+923001111111', 'is_active' => true]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->user->id, 'role' => 'owner', 'is_active' => true]);
    }

    private function api()
    {
        return $this->actingAs($this->user)->withHeaders(['X-Business-Id' => $this->business->id]);
    }

    private function fakeMeta(array $overrides = []): void
    {
        Http::fake($overrides + [
            '*/oauth/access_token*' => Http::response(['error' => ['message' => 'Error validating verification code.']], 400),
            '*/PHONE_1/subscribed_apps*' => Http::response(['success' => true], 200),
            '*/WABA_1/subscribed_apps*' => Http::response(['success' => true], 200),
            '*/PHONE_1/deregister*' => Http::response(['success' => true], 200),
            '*/messages*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200),
            '*/me/permissions*' => Http::response(['success' => true], 200),
            '*' => Http::response(['display_phone_number' => '+92 328 3717401', 'verified_name' => 'White Meat'], 200),
        ]);
    }

    private function connection(?string $ownToken): WhatsAppConnection
    {
        return WhatsAppConnection::withoutGlobalScopes()->updateOrCreate(
            ['business_id' => $this->business->id],
            [
                'session_id' => $this->business->id, 'transport' => 'meta_cloud', 'status' => 'connected',
                'meta_waba_id' => 'WABA_1', 'meta_phone_number_id' => 'PHONE_1', 'phone_number_id' => 'PHONE_1',
                'meta_access_token' => $ownToken, 'display_phone_number' => '+92 328 3717401',
            ]
        );
    }

    private function bearerOf(Request $request): string
    {
        return (string) $request->header('Authorization')[0];
    }

    // ---- disconnect never revokes ----

    public function test_disconnecting_never_revokes_the_token_with_meta(): void
    {
        $this->fakeMeta();
        $this->connection('RESTAURANT_OWN_TOKEN');

        $this->api()->deleteJson('/api/v1/whatsapp/connection')->assertOk();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/permissions'));
        // it still tidies up this restaurant's account
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/WABA_1/subscribed_apps'));
        $this->assertNull(WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->business->id)->first()->meta_access_token);
    }

    public function test_disconnecting_a_connection_that_runs_on_the_platform_token_leaves_that_token_alone(): void
    {
        $this->fakeMeta();
        $this->connection(null);

        $this->api()->deleteJson('/api/v1/whatsapp/connection')->assertOk();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/permissions'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
            && str_contains($r->url(), '/WABA_1/subscribed_apps')
            && $this->bearerOf($r) === 'Bearer PLATFORM_TOKEN_1');
    }

    public function test_even_an_old_connection_that_holds_a_copy_of_the_platform_token_is_not_revoked_on_disconnect(): void
    {
        // Connections saved before this fix hold a copy of the shared token.
        $this->fakeMeta();
        $this->connection('PLATFORM_TOKEN_1');

        $this->api()->deleteJson('/api/v1/whatsapp/connection')->assertOk();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/permissions'));
    }

    // ---- connecting never saves the shared token ----

    public function test_when_the_sign_in_code_cannot_be_used_the_platform_token_is_used_but_never_saved_on_the_restaurant(): void
    {
        $this->fakeMeta();

        $this->api()->postJson('/api/v1/whatsapp/meta-connect', ['code' => 'CODE_X', 'waba_id' => 'WABA_1', 'phone_number_id' => 'PHONE_1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'connected');

        $connection = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->business->id)->first();
        $this->assertNull($connection->meta_access_token, 'The shared platform token must not be copied onto a restaurant.');
        $this->assertSame('PHONE_1', $connection->meta_phone_number_id);
        $this->assertDatabaseMissing('whatsapp_connections', ['meta_access_token' => 'PLATFORM_TOKEN_1']);
    }

    public function test_a_restaurants_own_token_from_the_sign_in_code_is_saved_and_used(): void
    {
        $this->fakeMeta([
            '*/oauth/access_token*' => Http::response(['access_token' => 'RESTAURANT_TOKEN'], 200),
        ]);

        $this->api()->postJson('/api/v1/whatsapp/meta-connect', ['code' => 'CODE_OK', 'waba_id' => 'WABA_1', 'phone_number_id' => 'PHONE_1'])->assertOk();

        $connection = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->business->id)->first();
        $this->assertSame('RESTAURANT_TOKEN', $connection->meta_access_token);
        $this->assertSame('RESTAURANT_TOKEN', app(MetaCloudGateway::class)->tokenFor($connection));
    }

    public function test_a_token_entered_by_hand_belongs_to_the_restaurant_and_is_saved(): void
    {
        $this->fakeMeta();

        $this->api()->postJson('/api/v1/whatsapp/meta-connect', ['access_token' => 'PASTED_PERMANENT_TOKEN', 'waba_id' => 'WABA_1', 'phone_number_id' => 'PHONE_1'])->assertOk();

        $connection = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->business->id)->first();
        $this->assertSame('PASTED_PERMANENT_TOKEN', $connection->meta_access_token);
    }

    // ---- rotating the secret needs no reconnecting ----

    public function test_after_the_platform_token_is_rotated_messages_use_the_new_one_without_anyone_reconnecting(): void
    {
        $this->fakeMeta();
        $this->api()->postJson('/api/v1/whatsapp/meta-connect', ['code' => 'CODE_X', 'waba_id' => 'WABA_1', 'phone_number_id' => 'PHONE_1'])->assertOk();
        $connection = WhatsAppConnection::withoutGlobalScopes()->where('business_id', $this->business->id)->first();
        $gateway = app(MetaCloudGateway::class);

        $gateway->sendMessage($connection, '923001234567', 'hello');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $this->bearerOf($r) === 'Bearer PLATFORM_TOKEN_1');

        // The token is replaced in the secret and the services restarted (a fresh config).
        config(['services.meta.system_user_token' => 'PLATFORM_TOKEN_2']);
        $gateway->sendMessage($connection->fresh(), '923001234567', 'hello again');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $this->bearerOf($r) === 'Bearer PLATFORM_TOKEN_2');
    }

    public function test_a_restaurants_own_token_wins_over_the_platform_token(): void
    {
        $this->fakeMeta();
        $connection = $this->connection('RESTAURANT_OWN_TOKEN');

        app(MetaCloudGateway::class)->sendMessage($connection, '923001234567', 'hello');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $this->bearerOf($r) === 'Bearer RESTAURANT_OWN_TOKEN');
    }

    public function test_the_connection_check_works_for_a_connection_on_the_platform_token(): void
    {
        $this->fakeMeta();
        $connection = $this->connection(null);
        $connection->update(['status' => 'reconnecting']);

        $result = app(MetaCloudGateway::class)->connect($connection->fresh());

        $this->assertSame('connected', $result['status']);
    }

    public function test_without_any_token_at_all_the_connection_check_says_credentials_are_missing(): void
    {
        config(['services.meta.system_user_token' => null]);
        $this->fakeMeta();
        $connection = $this->connection(null);

        $this->assertSame('disconnected', app(MetaCloudGateway::class)->connect($connection)['status']);
    }

    // ---- the dashboard and the server always use the same Meta app ----

    public function test_the_dashboard_is_told_the_app_and_configuration_to_use(): void
    {
        config(['services.meta.app_id' => 'APP_STAGING', 'services.meta.embedded_signup_config_id' => 'CONFIG_STAGING']);

        $this->api()->getJson('/api/v1/whatsapp/meta-config')
            ->assertOk()
            ->assertJsonPath('data.app_id', 'APP_STAGING')
            ->assertJsonPath('data.config_id', 'CONFIG_STAGING');
    }

    public function test_the_original_app_keeps_working_without_new_settings(): void
    {
        config(['services.meta.app_id' => '1290604882561765', 'services.meta.embedded_signup_config_id' => null]);

        $this->api()->getJson('/api/v1/whatsapp/meta-config')
            ->assertOk()
            ->assertJsonPath('data.app_id', '1290604882561765')
            ->assertJsonPath('data.config_id', '1513176547271129');
    }

    public function test_another_app_never_inherits_the_original_apps_configuration(): void
    {
        config(['services.meta.app_id' => 'APP_STAGING', 'services.meta.embedded_signup_config_id' => null]);

        $this->api()->getJson('/api/v1/whatsapp/meta-config')
            ->assertOk()
            ->assertJsonPath('data.app_id', 'APP_STAGING')
            ->assertJsonPath('data.config_id', null);
    }

    public function test_an_unconfigured_server_reports_nothing_instead_of_guessing(): void
    {
        config(['services.meta.app_id' => null, 'services.meta.embedded_signup_config_id' => null]);

        $this->api()->getJson('/api/v1/whatsapp/meta-config')
            ->assertOk()
            ->assertJsonPath('data.app_id', null)
            ->assertJsonPath('data.config_id', null);
    }

    public function test_the_sign_in_code_is_exchanged_with_the_servers_own_app_not_a_built_in_one(): void
    {
        $this->fakeMeta([
            '*/oauth/access_token*' => Http::response(['access_token' => 'RESTAURANT_TOKEN'], 200),
        ]);

        $this->api()->postJson('/api/v1/whatsapp/meta-connect', ['code' => 'CODE_OK', 'waba_id' => 'WABA_1', 'phone_number_id' => 'PHONE_1'])->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/oauth/access_token') && ($r['client_id'] ?? null) === 'APP_STAGING');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '1290604882561765'));
    }

    public function test_the_meta_config_needs_a_login(): void
    {
        $this->getJson('/api/v1/whatsapp/meta-config')->assertUnauthorized();
    }
}
