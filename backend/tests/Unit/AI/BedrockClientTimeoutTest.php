<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;
use Throwable;

/**
 * A stuck Bedrock connection must not hold a queue worker (and the conversation lock) until the
 * worker is killed, so the SDK client is built with explicit HTTP limits.
 */
class BedrockClientTimeoutTest extends TestCase
{
    public function test_the_sdk_client_has_connect_and_total_timeouts_by_default(): void
    {
        $options = BedrockLlmClient::sdkClientOptions('ap-south-1');

        $this->assertSame(5.0, (float) $options['http']['connect_timeout']);
        $this->assertSame(60.0, (float) $options['http']['timeout']);
        $this->assertSame(0, $options['retries'], 'SDK retries stay off: the client owns the bounded retry policy.');
    }

    public function test_the_limits_come_from_configuration(): void
    {
        Config::set('ai.bedrock.connect_timeout', 3);
        Config::set('ai.bedrock.timeout', 30);

        $options = BedrockLlmClient::sdkClientOptions('ap-south-1');

        $this->assertSame(3.0, (float) $options['http']['connect_timeout']);
        $this->assertSame(30.0, (float) $options['http']['timeout']);
    }

    public function test_a_zero_or_negative_setting_cannot_switch_the_limits_off(): void
    {
        Config::set('ai.bedrock.connect_timeout', 0);
        Config::set('ai.bedrock.timeout', -1);

        $options = BedrockLlmClient::sdkClientOptions('ap-south-1');

        $this->assertGreaterThan(0, (float) $options['http']['connect_timeout']);
        $this->assertGreaterThanOrEqual(5.0, (float) $options['http']['timeout']);
    }

    /** The real SDK, pointed at a server that accepts the connection and never answers. */
    public function test_a_server_that_never_answers_makes_the_call_fail_instead_of_hanging(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, "Could not open a local socket: {$errstr}");
        $address = (string) stream_socket_get_name($server, false);
        $port = (int) substr($address, strrpos($address, ':') + 1);

        Config::set('ai.bedrock.timeout', 5); // the smallest value the client allows
        $options = BedrockLlmClient::sdkClientOptions('ap-south-1');
        $options['endpoint'] = "http://127.0.0.1:{$port}";
        $options['credentials'] = ['key' => 'test', 'secret' => 'test'];
        $client = new BedrockRuntimeClient($options);

        $started = microtime(true);
        try {
            $client->converse(['modelId' => 'x', 'messages' => [['role' => 'user', 'content' => [['text' => 'hi']]]]]);
            $this->fail('The call should not succeed.');
        } catch (Throwable $e) {
            $elapsed = microtime(true) - $started;
            $this->assertGreaterThanOrEqual(4.0, $elapsed, 'It waited for the configured limit.');
            $this->assertLessThan(15.0, $elapsed, 'It did not hang past the limit.');
        } finally {
            fclose($server);
        }
    }
}
