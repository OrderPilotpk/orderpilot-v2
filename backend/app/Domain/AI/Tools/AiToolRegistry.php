<?php

namespace App\Domain\AI\Tools;

class AiToolRegistry
{
    /**
     * @var array<string, AiToolInterface>
     */
    private array $tools = [];

    public function register(AiToolInterface $tool): self
    {
        $this->tools[$tool->getName()] = $tool;
        return $this;
    }

    public function get(string $name): ?AiToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return array<string, AiToolInterface>
     */
    public function all(): array
    {
        return $this->tools;
    }

    /**
     * Returns function declarations for Gemini function calling.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getGeminiDeclarations(): array
    {
        $declarations = [];
        foreach ($this->tools as $tool) {
            $decl = [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
            ];
            $params = $tool->getParameters();
            if (!empty($params)) {
                $decl['parameters'] = $params;
            }
            $declarations[] = $decl;
        }

        if (empty($declarations)) {
            return [];
        }

        return [
            [
                'functionDeclarations' => $declarations,
            ],
        ];
    }

    /**
     * Execute a tool by name with arguments and context.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(string $name, array $args, array $context): array
    {
        $tool = $this->get($name);
        if (!$tool) {
            return [
                'error' => "Unknown tool '{$name}'",
            ];
        }

        return $tool->execute($args, $context);
    }
}
