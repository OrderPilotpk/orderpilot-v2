<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Meta's embedded signup must finish from the sign-in code alone: if the browser never got Meta's "finished"
 * message (slow or interrupted connection), the server finds the WhatsApp account itself.
 */
class MetaEmbeddedSignupConnectTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.meta.app_id' => 'APP_1',
            'services.meta.app_secret' => 'SECRET_1',
            'services.meta.system_user_token' => null,
        ]);

        $this->user = User::factory()->create();
        $this->business = Business::create(['name' => 'White Meat', 'slug' => 'white-meat', 'email' => 'w@test.com', 'phone' => '+923001111111', 'is_active' => true]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->user->id, 'role' => 'owner', 'is_active' => true]);
    }

    private function connect(array $payload)
    {
        return $this->actingAs($this->user)
            ->withHeaders(['X-Business-Id' => $this->business->id])
            ->postJson('/api/v1/whatsapp/meta-connect', $payload);
    }

    /** Meta answers the code exchange, debug_token, the phone list and the phone lookup. */
    private function fakeMeta(array $debugData = null, int $codeStatus = 200): void
    {
        $debugData ??= ['granular_scopes' => [
            ['scope' => 'whatsapp_business_management', 'target_ids' => ['WABA_FOUND']],
            ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['WABA_FOUND']],
        ]];

        Http::fake([
            '*/oauth/access_token*' => $codeStatus === 200
                ? Http::response(['access_token' => 'TOKEN_FROM_CODE'], 200)
                : Http::response(['error' => ['message' => 'This authorization code has expired.', 'code' => 100]], $codeStatus),
            '*/debug_token*' => Http::response(['data' => $debugData], 200),
            '*/WABA_FOUND/phone_numbers*' => Http::response(['data' => [['id' => 'PHONE_FOUND', 'display_phone_number' => '+92 328 3717401']]], 200),
            '*/WABA_FOUND/subscribed_apps*' => Http::response(['success' => true], 200),
            '*' => Http::response(['display_phone_number' => '+92 328 3717401', 'verified_name' => 'White Meat'], 200),
        ]);
    }

    public function test_the_code_alone_is_enough_the_account_is_found_from_the_token(): void
    {
        $this->fakeMeta();

        $this->connect(['code' => 'CODE_1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.meta_waba_id', 'WABA_FOUND')
            ->assertJsonPath('data.meta_phone_number_id', 'PHONE_FOUND');

        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $this->business->id,
            'meta_waba_id' => 'WABA_FOUND',
            'meta_phone_number_id' => 'PHONE_FOUND',
            'status' => 'connected',
        ]);
        // it asked Meta about the signed-in person's token, with the app's own credentials
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/debug_token')
            && $r['input_token'] === 'TOKEN_FROM_CODE'
            && $r['access_token'] === 'APP_1|SECRET_1');
    }

    public function test_when_the_browser_did_send_the_ids_nothing_extra_is_asked_of_meta(): void
    {
        $this->fakeMeta();

        $this->connect(['code' => 'CODE_2', 'waba_id' => 'WABA_FOUND', 'phone_number_id' => 'PHONE_FOUND'])->assertOk();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/debug_token'));
    }

    public function test_an_expired_or_used_code_gets_a_clear_message_to_try_again(): void
    {
        $this->fakeMeta(null, 400);

        $this->connect(['code' => 'CODE_OLD', 'waba_id' => 'WABA_FOUND'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'META_CODE_UNUSABLE');
    }

    public function test_a_sign_in_without_any_whatsapp_account_says_so(): void
    {
        $this->fakeMeta(['granular_scopes' => [['scope' => 'business_management', 'target_ids' => ['B1']]]]);

        $this->connect(['code' => 'CODE_3'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'WABA_NOT_FOUND');

        $this->assertDatabaseMissing('whatsapp_connections', ['business_id' => $this->business->id, 'status' => 'connected']);
    }

    public function test_the_platform_token_is_never_used_to_guess_a_customers_account(): void
    {
        config(['services.meta.system_user_token' => 'PLATFORM_TOKEN']);
        $this->fakeMeta();

        // no code, no token, no ids: only the platform fallback token exists, so nothing may be guessed from it
        $this->connect([])->assertStatus(422)->assertJsonPath('error.code', 'WABA_NOT_FOUND');

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/debug_token'));
    }

    public function test_a_token_entered_by_hand_still_works_with_the_ids(): void
    {
        $this->fakeMeta();

        $this->connect(['access_token' => 'HAND_TOKEN', 'waba_id' => 'WABA_FOUND', 'phone_number_id' => 'PHONE_FOUND'])
            ->assertOk()
            ->assertJsonPath('data.meta_waba_id', 'WABA_FOUND');
    }
}
