<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\AiResponseQualityGuard;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\AI\Tools\AiToolRegistry;
use Tests\TestCase;

class AiOutputQualityGateTest extends TestCase
{
    private CustomerLanguageResolver $languageResolver;
    private AiResponseQualityGuard $qualityGuard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->languageResolver = new CustomerLanguageResolver();
        $this->qualityGuard = new AiResponseQualityGuard();
    }

    /** A. English target input -> Roman Urdu reply rejected -> 1 same-provider repair returns English */
    public function test_english_target_rejects_roman_urdu_and_repairs_to_english(): void
    {
        $input = "Do you deliver to Qasimabad?";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals(CustomerLanguageResolver::LANG_ENGLISH, $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        // First call returns Roman Urdu (invalid for English target)
        // Second call (repair) returns clean English
        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('Yes, we deliver to Qasimabad.', $result['reply']);
        $this->assertEquals('english', $result['target_language']);
        $this->assertTrue($result['quality_repair_attempted']);
        $this->assertTrue($result['quality_repair_succeeded']);
        $this->assertNull($result['quality_failure_reason']);
        $this->assertEquals('bedrock', $result['provider']);
    }

    /** B. Roman Urdu input -> valid Roman Urdu output passes without repair */
    public function test_roman_urdu_input_passes_without_repair(): void
    {
        $input = "Kya aap Qasimabad mein delivery karte hain?";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals(CustomerLanguageResolver::LANG_ROMAN_URDU, $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('Ji bilkul, hum Qasimabad mein delivery karte hain.', $result['reply']);
        $this->assertEquals('roman_urdu', $result['target_language']);
        $this->assertFalse($result['quality_repair_attempted']);
        $this->assertFalse($result['quality_repair_succeeded']);
        $this->assertFalse($result['question_echo_removed']);
    }

    /** C. Urdu input -> Urdu output passes without repair */
    public function test_urdu_input_passes_without_repair(): void
    {
        $input = "کیا آپ قاسم آباد میں ڈیلیوری کرتے ہیں؟";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals(CustomerLanguageResolver::LANG_URDU, $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse('جی بالکل، ہم قاسم آباد میں ڈیلیوری کرتے ہیں۔', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('جی بالکل، ہم قاسم آباد میں ڈیلیوری کرتے ہیں۔', $result['reply']);
        $this->assertEquals('urdu', $result['target_language']);
        $this->assertFalse($result['quality_repair_attempted']);
    }

    /** D. Sindhi echo -> customer question stripped exactly once, answer preserved */
    public function test_sindhi_question_echo_is_removed_deterministically(): void
    {
        $input = "ڇا توهان قاسم آباد ۾ ڊليوري ڪندا آهيو؟";
        $resolvedLang = $this->languageResolver->resolve($input);
        $this->assertEquals(CustomerLanguageResolver::LANG_SINDHI, $resolvedLang);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $candidate = "ڇا توهان قاسم آباد ۾ ڊليوري ڪندا آهيو؟ جي بلڪل، اسان قاسم آباد ۾ ڊليوري ڪندا آهيون.";

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse($candidate, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertEquals('جي بلڪل، اسان قاسم آباد ۾ ڊليوري ڪندا آهيون.', $result['reply']);
        $this->assertEquals('sindhi', $result['target_language']);
        $this->assertTrue($result['question_echo_removed']);
        $this->assertFalse($result['quality_repair_attempted']);
    }

    /** E. Echo false-positive protection: middle/partial query occurrences NOT stripped */
    public function test_echo_false_positive_protection_does_not_strip_middle_matches(): void
    {
        $input = "Do you deliver to Qasimabad?";
        $reply = "We deliver to Qasimabad between 12 PM and 11 PM.";

        $res = $this->qualityGuard->removeQuestionEcho($reply, $input);

        $this->assertFalse($res['echo_removed']);
        $this->assertEquals($reply, $res['clean_text']);
        $this->assertFalse($res['is_empty']);
    }

    /** F. Full-answer-only echo -> returns invalid/fail-safe, not empty customer reply */
    public function test_full_answer_only_echo_triggers_fail_safe_fallback(): void
    {
        $input = "ڇا توهان قاسم آباد ۾ ڊليوري ڪندا آهيو؟";
        $resolvedLang = $this->languageResolver->resolve($input);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        // First call returns only the question echo.
        // Repair call also returns only the question echo or empty string.
        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse($input, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse($input, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertNotEmpty($result['reply']);
        $this->assertStringContainsString('مهرباني', $result['reply']);
        $this->assertTrue($result['handoff_required']);
        $this->assertTrue($result['quality_repair_attempted']);
        $this->assertFalse($result['quality_repair_succeeded']);
        $this->assertEquals('empty_after_echo_removal', $result['quality_failure_reason']);
    }

    /** G. Reasoning sanitizer <thinking> remains passing */
    public function test_thinking_reasoning_sanitizer_remains_active(): void
    {
        $input = "What time do you open?";
        $resolvedLang = $this->languageResolver->resolve($input);

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $rawOutput = "<thinking>Analyzing store hours... We open at 11 AM.</thinking> We open at 11:00 AM daily.";

        $client->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse($rawOutput, [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200));

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => $resolvedLang],
            [],
            null
        );

        $this->assertStringNotContainsString('<thinking>', $result['reply']);
        $this->assertStringNotContainsString('Analyzing store hours', $result['reply']);
        $this->assertEquals('We open at 11:00 AM daily.', $result['reply']);
    }

    /** H. Bedrock managed repair remains Bedrock-only */
    public function test_bedrock_repair_remains_bedrock_only(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        // Validate that all generateContent calls return bedrock provider
        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('bedrock', $result['provider']);
        $this->assertEquals('apac.amazon.nova-lite-v1:0', $result['model']);
    }

    /** I. BYOK Gemini repair remains Gemini-only */
    public function test_gemini_repair_remains_gemini_only(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('gemini-2.5-flash');

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'gemini', 'gemini-2.5-flash', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'gemini', 'gemini-2.5-flash', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('gemini', $result['provider']);
        $this->assertEquals('gemini-2.5-flash', $result['model']);
    }

    /** J. No cross-provider fallback during repair */
    public function test_no_cross_provider_fallback_during_repair(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $callCount = 0;
        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnCallback(function ($messages, $tools, $instruction, $context) use (&$callCount) {
                $callCount++;
                if ($callCount === 2) {
                    $this->assertStringContainsString('ENGLISH', $instruction);
                    return new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200);
                }
                return new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200);
            });

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            null
        );

        $this->assertEquals('bedrock', $result['provider']);
        $this->assertTrue($result['quality_repair_succeeded']);
    }

    /** K. Provider metering: original & repair provider calls finalized with HTTP 200 */
    public function test_provider_metering_finalized_for_original_and_repair_turns(): void
    {
        $input = "Do you deliver to Qasimabad?";

        $client = $this->createMock(AiLlmClient::class);
        $client->method('getModel')->willReturn('apac.amazon.nova-lite-v1:0');

        $meteringContext = $this->createMock(AiProviderCallContext::class);
        $meteringContext->expects($this->exactly(2))
            ->method('forTurn')
            ->willReturnOnConsecutiveCalls($meteringContext, $meteringContext);

        $client->expects($this->exactly(2))
            ->method('generateContent')
            ->willReturnOnConsecutiveCalls(
                new AiLlmResponse('Ji bilkul, hum Qasimabad mein delivery karte hain.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200),
                new AiLlmResponse('Yes, we deliver to Qasimabad.', [], null, 'bedrock', 'apac.amazon.nova-lite-v1:0', null, 200)
            );

        $toolRegistry = $this->createMock(AiToolRegistry::class);
        $toolRegistry->method('getDefinitions')->willReturn([]);

        $runtime = new AgentRuntime($client, $toolRegistry, $this->qualityGuard);

        $result = $runtime->run(
            'System Instruction',
            [],
            $input,
            ['target_language' => 'english'],
            [],
            $meteringContext
        );

        $this->assertEquals(200, $result['http_status']);
        $this->assertTrue($result['quality_repair_succeeded']);
    }
}
