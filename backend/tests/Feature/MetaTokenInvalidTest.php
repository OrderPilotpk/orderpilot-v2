<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * When Meta stops accepting a connection's token (code 190), every reply fails. The connection is marked, so the
 * dashboard can tell the owner to reconnect, instead of only showing a failed icon on each message. The mark goes
 * away on the first send Meta accepts, and the customer's phone number is never written to the log in full.
 */
class MetaTokenInvalidTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppConnection $connection;

    private User $owner;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $this->business = Business::create(['name' => 'Token Test', 'slug' => 'token-test-'.uniqid(), 'type' => 'restaurant']);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id, 'session_id' => $this->business->id, 'transport' => 'meta_cloud', 'status' => 'connected',
            'meta_waba_id' => 'waba_tok', 'meta_phone_number_id' => 'pn_tok', 'phone_number_id' => 'pn_tok', 'meta_access_token' => 'token_tok',
            'display_phone_number' => '+920000000000',
        ]);
    }

    /** @var array{0: int, 1: array} */
    private array $metaAnswer = [200, ['messages' => [['id' => 'wamid.ok']]]];

    /** One fake whose answer is switched per call (a second Http::fake() would not replace the first). */
    private function fakeMeta(int $status, array $body): void
    {
        $this->metaAnswer = [$status, $body];
        Http::fake(['graph.facebook.com/*' => fn () => Http::response($this->metaAnswer[1], $this->metaAnswer[0])]);
    }

    private function send(): array
    {
        return app(MetaCloudGateway::class)->sendMessage($this->connection->fresh(), '923111960100', 'hello');
    }

    private const EXPIRED_SESSION = ['error' => [
        'message' => 'Error validating access token: The session has been invalidated because the user changed their password or Facebook has changed the session for security reasons.',
        'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 460, 'fbtrace_id' => 'abc',
    ]];

    public function test_an_invalid_token_marks_the_connection_with_a_reason_the_owner_can_act_on(): void
    {
        $this->fakeMeta(401, self::EXPIRED_SESSION);

        $result = $this->send();

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $error = $this->connection->fresh()->last_error;
        $this->assertStringStartsWith('META_TOKEN_INVALID', $error);
        $this->assertStringContainsString('session has been invalidated', $error);
        $this->assertSame('connected', $this->connection->fresh()->status, 'inbound messages keep arriving, so the status is not changed');
    }

    public function test_code_190_is_enough_even_when_the_http_status_is_not_401(): void
    {
        $this->fakeMeta(400, ['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]]);

        $this->send();

        $this->assertStringStartsWith('META_TOKEN_INVALID', $this->connection->fresh()->last_error);
    }

    public function test_other_meta_errors_do_not_mark_the_connection(): void
    {
        $this->fakeMeta(400, ['error' => ['message' => 'Re-engagement message', 'code' => 131047]]);
        $this->send();
        $this->fakeMeta(429, ['error' => ['message' => 'Too many messages', 'code' => 130429]]);
        $this->send();
        $this->fakeMeta(503, ['error' => ['message' => 'Service unavailable', 'code' => 2]]);
        $this->send();

        $this->assertNull($this->connection->fresh()->last_error);
    }

    public function test_the_mark_goes_away_when_a_send_is_accepted_again(): void
    {
        $this->fakeMeta(401, self::EXPIRED_SESSION);
        $this->send();
        $this->assertNotNull($this->connection->fresh()->last_error);

        $this->fakeMeta(200, ['messages' => [['id' => 'wamid.ok']]]);
        $this->assertTrue($this->send()['success']);

        $this->assertNull($this->connection->fresh()->last_error);
    }

    public function test_an_unrelated_last_error_is_not_cleared_by_a_successful_send(): void
    {
        $this->connection->update(['last_error' => 'Something else happened']);
        $this->fakeMeta(200, ['messages' => [['id' => 'wamid.ok']]]);

        $this->send();

        $this->assertSame('Something else happened', $this->connection->fresh()->last_error);
    }

    public function test_the_connection_api_tells_the_dashboard(): void
    {
        $this->fakeMeta(401, self::EXPIRED_SESSION);
        $this->send();
        $token = $this->owner->createToken('t')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/whatsapp/connection')->assertOk();

        $this->assertStringStartsWith('META_TOKEN_INVALID', $response->json('data.last_error'));
    }

    public function test_the_failure_is_logged_without_the_customers_full_phone_number(): void
    {
        $this->fakeMeta(401, self::EXPIRED_SESSION);
        Log::spy();

        $this->send();

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            $json = json_encode($context);

            return $message === 'Meta Cloud API sendMessage failed'
                && ($context['to'] ?? null) === '9231******00'
                && ($context['meta_error_code'] ?? null) === 190
                && ! str_contains($json, '923111960100');
        })->once();
    }
}
