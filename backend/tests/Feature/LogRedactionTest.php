<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\AuthService;
use App\Services\SensitiveDataRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Launch check: what customers and owners type or send (names, phone numbers, addresses, e-mail addresses, what Meta replies)
 * must not be written to the logs. Logs are kept by a third party (CloudWatch) and read by more people than the database is.
 */
class LogRedactionTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $entries = [];

    /** Collects everything that is written to the log during the test, one text per entry (message and context). */
    private function collectLogs(): void
    {
        $this->entries = [];
        Log::listen(function ($event) {
            $this->entries[] = (string) $event->message.' '.json_encode($event->context);
        });
    }

    private function logged(): array
    {
        return $this->entries;
    }

    public function test_what_a_customer_typed_into_a_bot_tool_is_not_logged_only_the_argument_names(): void
    {
        $this->collectLogs();
        $business = Business::create(['name' => 'Log Kitchen', 'slug' => 'log-kitchen', 'type' => 'restaurant', 'plan' => 'Pro', 'is_active' => true]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Rice']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Chicken Biryani', 'price' => 420, 'is_available' => true]);

        $registry = new AiToolRegistry;
        $registry->register(new SearchCatalogTool(app(CatalogSearchService::class)));

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('fake-local-model');
        $client->method('generateContent')->willReturnOnConsecutiveCalls(
            new AiLlmResponse(null, [new AiToolCallDTO('Search_Catalog', ['query' => 'biryani for Ayesha 03001234567 House 9 Block C'], 'search-1')], null, 'fake', 'fake-local-model'),
            new AiLlmResponse('Chicken Biryani is Rs 420.', [], null, 'fake', 'fake-local-model'),
        );

        (new AgentRuntime($client, $registry))->run(
            'Use only returned catalog facts.',
            [],
            'biryani chahiye',
            ['business_id' => (string) $business->id, 'target_language' => 'english'],
            ['Search_Catalog'],
        );

        $log = implode("\n", $this->logged());
        $this->assertStringContainsString('Native AI executing tool: Search_Catalog', $log, 'the tool call is still logged');
        $this->assertStringContainsString('"arg_names":["query"]', $log, 'the names of the arguments are still logged');
        $this->assertStringNotContainsString('Ayesha', $log);
        $this->assertStringNotContainsString('03001234567', $log);
        $this->assertStringNotContainsString('House 9', $log);
    }

    public function test_a_failed_password_reset_email_is_logged_without_the_email_address(): void
    {
        $this->collectLogs();
        $user = User::factory()->create(['email' => 'private.person@example.com']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP refused private.person@example.com'));

        $result = app(AuthService::class)->forgotPassword('private.person@example.com');

        $this->assertTrue($result['success'], 'the caller still gets the same neutral answer');
        $log = implode("\n", $this->logged());
        $this->assertStringContainsString('Failed to send password reset email', $log);
        $this->assertStringContainsString((string) $user->id, $log, 'the user can still be found by id');
        $this->assertStringNotContainsString('private.person@example.com', $log);
        $this->assertStringNotContainsString('SMTP refused', $log);
    }

    public function test_for_log_masks_secrets_phone_numbers_and_email_addresses(): void
    {
        $text = 'Failed for ayesha.khan@gmail.com phone 03001234567 and 923001234567@s.whatsapp.net ?access_token=abc123secret Bearer eyJhbGciOi.payload.sig';
        $safe = SensitiveDataRedactor::forLog($text);

        $this->assertStringNotContainsString('ayesha.khan@gmail.com', $safe);
        $this->assertStringNotContainsString('03001234567', $safe);
        $this->assertStringNotContainsString('923001234567', $safe);
        $this->assertStringNotContainsString('abc123secret', $safe);
        $this->assertStringNotContainsString('eyJhbGciOi', $safe);
        $this->assertStringContainsString('Failed for', $safe, 'the readable part stays so the log is still useful');
        $this->assertSame('', SensitiveDataRedactor::forLog(null));
    }

    public function test_a_meta_reply_is_reduced_to_error_numbers_a_trace_id_and_field_names(): void
    {
        $body = [
            'error' => ['message' => 'Phone 923001234567 not registered for user a@b.co', 'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 463, 'fbtrace_id' => 'AbC123'],
            'access_token' => 'EAAB-secret-token',
            'url' => 'https://lookaside.fbsbx.com/signed?sig=secret',
            'contacts' => [['wa_id' => '923001234567']],
        ];

        $safe = SensitiveDataRedactor::metaBody($body);
        $text = json_encode($safe);

        $this->assertSame(190, $safe['error_code']);
        $this->assertSame(463, $safe['error_subcode']);
        $this->assertSame('OAuthException', $safe['error_type']);
        $this->assertSame('AbC123', $safe['fbtrace_id']);
        $this->assertSame(['error', 'access_token', 'url', 'contacts'], $safe['fields'], 'only the names of the fields');
        foreach (['EAAB-secret-token', 'lookaside', 'sig=secret', '923001234567', 'a@b.co'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertSame([], SensitiveDataRedactor::metaBody(null));
        $this->assertSame([], SensitiveDataRedactor::metaBody('not json'));
    }

    public function test_the_meta_code_never_logs_a_whole_reply_again(): void
    {
        $files = [
            'app/Domain/WhatsApp/Services/MetaCloudGateway.php',
            'app/Http/Controllers/Api/V1/MetaConnectController.php',
        ];
        foreach ($files as $file) {
            $source = file_get_contents(base_path($file));
            // A whole reply as a log value. ('raw' is a value handed back to the caller, not logged.)
            preg_match_all("/'(response|body|json|error)' => \\\$\w+->json\(\)/", $source, $found);
            $this->assertSame([], $found[0], "{$file} logs a whole Meta reply: use SensitiveDataRedactor::metaBody().");
            $this->assertDoesNotMatchRegularExpression("/Log::\w+\([^;]*'error' => \\\$e->getMessage\(\)/s", $source, "{$file} logs a raw exception message: use SensitiveDataRedactor::forLog().");
        }
    }
}
