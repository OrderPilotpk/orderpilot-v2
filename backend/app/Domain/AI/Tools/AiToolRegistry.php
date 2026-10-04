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
     * Returns provider-neutral tool definitions.
     *
     * @param array<int, string>|null $allowedTools
     * @return array<int, \App\Domain\AI\DTOs\AiToolDefinition>
     */
    public function getDefinitions(?array $allowedTools = null): array
    {
        $definitions = [];
        foreach ($this->tools as $tool) {
            if ($allowedTools !== null && !in_array($tool->getName(), $allowedTools, true)) {
                continue;
            }

            $definitions[] = new \App\Domain\AI\DTOs\AiToolDefinition(
                name: $tool->getName(),
                description: $tool->getDescription(),
                inputSchema: $tool->getParameters(),
            );
        }

        return $definitions;
    }

    /**
     * Returns function declarations for Gemini function calling.
     *
     * @param array<int, string>|null $allowedTools
     * @return array<int, array<string, mixed>>
     */
    public function getGeminiDeclarations(?array $allowedTools = null): array
    {
        $definitions = $this->getDefinitions($allowedTools);
        if (empty($definitions)) {
            return [];
        }

        $declarations = [];
        foreach ($definitions as $def) {
            $decl = [
                'name' => $def->name,
                'description' => $def->description,
            ];
            if (!empty($def->inputSchema)) {
                $decl['parameters'] = $def->inputSchema;
            }
            $declarations[] = $decl;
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
     * @param array<int, string>|null $allowedTools
     * @return array<string, mixed>
     */
    public function execute(string $name, array $args, array $context, ?array $allowedTools = null): array
    {
        if ($allowedTools !== null && !in_array($name, $allowedTools, true)) {
            return [
                'error' => "Tool '{$name}' is not permitted for this profile",
            ];
        }

        $tool = $this->get($name);
        if (!$tool) {
            return [
                'error' => "Unknown tool '{$name}'",
            ];
        }

        return $tool->execute($args, $context);
    }
}
