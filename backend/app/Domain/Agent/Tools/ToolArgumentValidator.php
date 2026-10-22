<?php

namespace App\Domain\Agent\Tools;

/**
 * Validates untrusted model-supplied tool arguments against the tool's declared
 * schema: object only, declared properties only, required present, scalar types,
 * enums, string length and numeric bounds.
 */
class ToolArgumentValidator
{
    /**
     * @param  array<string, mixed>  $schema
     * @return array<int, string> Validation errors; empty when valid
     */
    public function validate(mixed $arguments, array $schema): array
    {
        if (! is_array($arguments) || (array_is_list($arguments) && $arguments !== [])) {
            return ['arguments must be an object'];
        }

        $properties = (array) ($schema['properties'] ?? []);
        $errors = [];

        foreach (array_keys($arguments) as $key) {
            if (! array_key_exists($key, $properties)) {
                $errors[] = "unknown argument '{$key}'";
            }
        }

        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $arguments) || $arguments[$required] === null || $arguments[$required] === '') {
                $errors[] = "missing required argument '{$required}'";
            }
        }

        foreach ($arguments as $key => $value) {
            if (! isset($properties[$key]) || $value === null) {
                continue;
            }
            $errors = array_merge($errors, $this->validateValue((string) $key, $value, (array) $properties[$key]));
        }

        return $errors;
    }

    /** @return array<int, string> */
    private function validateValue(string $key, mixed $value, array $rule): array
    {
        $type = strtolower((string) ($rule['type'] ?? 'string'));

        $typeOk = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            default => false,
        };
        if (! $typeOk) {
            return ["argument '{$key}' must be of type {$type}"];
        }

        $errors = [];
        if (isset($rule['enum']) && ! in_array($value, (array) $rule['enum'], true)) {
            $errors[] = "argument '{$key}' must be one of: ".implode(', ', (array) $rule['enum']);
        }
        if ($type === 'string') {
            if (isset($rule['maxLength']) && mb_strlen($value) > (int) $rule['maxLength']) {
                $errors[] = "argument '{$key}' exceeds {$rule['maxLength']} characters";
            }
            if (isset($rule['minLength']) && mb_strlen(trim($value)) < (int) $rule['minLength']) {
                $errors[] = "argument '{$key}' must be at least {$rule['minLength']} characters";
            }
        }
        if (in_array($type, ['integer', 'number'], true)) {
            if (isset($rule['minimum']) && $value < $rule['minimum']) {
                $errors[] = "argument '{$key}' must be >= {$rule['minimum']}";
            }
            if (isset($rule['maximum']) && $value > $rule['maximum']) {
                $errors[] = "argument '{$key}' must be <= {$rule['maximum']}";
            }
        }

        return $errors;
    }
}
