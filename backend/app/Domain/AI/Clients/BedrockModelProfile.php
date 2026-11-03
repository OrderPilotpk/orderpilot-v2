<?php

namespace App\Domain\AI\Clients;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Model-family specific Converse request parameters.
 *
 * Amazon Nova and other models keep the existing temperature/maxTokens request.
 * Anthropic Claude models on Bedrock run adaptive thinking by default, which is
 * incompatible with temperature and counts thinking tokens against maxTokens,
 * so their thinking mode and output budget are set explicitly from config.
 */
final class BedrockModelProfile
{
    public const FAMILY_ANTHROPIC = 'anthropic';

    public const FAMILY_NOVA = 'nova';

    public const FAMILY_GENERIC = 'generic';

    private const THINKING_MODES = ['adaptive', 'disabled'];

    private const EFFORT_LEVELS = ['low', 'medium', 'high', 'xhigh', 'max'];

    // Documented cap for effort when thinking is disabled.
    private const EFFORT_LEVELS_WITHOUT_THINKING = ['low', 'medium', 'high'];

    /**
     * @param  array<string, mixed>  $additionalModelRequestFields
     */
    private function __construct(
        public readonly string $family,
        public readonly ?float $temperature,
        public readonly int $maxTokens,
        public readonly array $additionalModelRequestFields,
    ) {}

    public static function familyFor(string $modelId): string
    {
        $id = strtolower($modelId);

        return match (true) {
            str_contains($id, 'anthropic.claude') => self::FAMILY_ANTHROPIC,
            str_contains($id, 'amazon.nova') => self::FAMILY_NOVA,
            default => self::FAMILY_GENERIC,
        };
    }

    public static function resolve(string $modelId, float $defaultTemperature, int $defaultMaxTokens, ?int $maxTokensOverride = null): self
    {
        $family = self::familyFor($modelId);

        if ($family !== self::FAMILY_ANTHROPIC) {
            return new self($family, $defaultTemperature, $maxTokensOverride ?? $defaultMaxTokens, []);
        }

        $thinking = strtolower(trim((string) Config::get('ai.bedrock.anthropic.thinking', 'adaptive')));
        if (! in_array($thinking, self::THINKING_MODES, true)) {
            throw new InvalidArgumentException("Unsupported Bedrock Anthropic thinking mode '{$thinking}'. Use adaptive or disabled.");
        }

        $rawEffort = Config::get('ai.bedrock.anthropic.effort');
        $effort = $rawEffort === null || trim((string) $rawEffort) === '' ? null : strtolower(trim((string) $rawEffort));
        $allowedEfforts = $thinking === 'adaptive' ? self::EFFORT_LEVELS : self::EFFORT_LEVELS_WITHOUT_THINKING;
        if ($effort !== null && ! in_array($effort, $allowedEfforts, true)) {
            throw new InvalidArgumentException("Bedrock Anthropic effort '{$effort}' is not valid with thinking '{$thinking}'.");
        }

        $fields = ['thinking' => ['type' => $thinking]];
        if ($effort !== null) {
            $fields['output_config'] = ['effort' => $effort];
        }

        $maxTokens = $maxTokensOverride ?? (int) Config::get('ai.bedrock.anthropic.max_tokens', 8192);

        return new self(
            $family,
            $thinking === 'adaptive' ? null : $defaultTemperature,
            max(1, $maxTokens),
            $fields,
        );
    }

    /**
     * @return array{maxTokens: int, temperature?: float}
     */
    public function inferenceConfig(): array
    {
        $config = [];
        if ($this->temperature !== null) {
            $config['temperature'] = $this->temperature;
        }
        $config['maxTokens'] = $this->maxTokens;

        return $config;
    }
}
