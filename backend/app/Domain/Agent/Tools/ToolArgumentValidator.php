<?php

namespace App\Domain\Agent\Tools;

/**
 * Validates untrusted model-supplied tool arguments against the tool's declared
 * schema: objects accept declared properties only, required properties must be
 * present, and scalars, arrays, enums, lengths and bounds are checked at every
 * nesting level.
 */
class ToolArgumentValidator
{
    private const MAX_DEPTH = 4;

    /**
     * @param  array<string, mixed>  $schema
     * @return array<int, string> Validation errors; empty when valid
     */
    public function validate(mixed $arguments, array $schema): array
    {
        if (! $this->isObject($arguments)) {
            return ['arguments must be an object'];
        }

        return $this->validateObject('', (array) $arguments, $schema, 0);
    }

    /** @return array<int, string> */
    private function validateObject(string $path, array $value, array $schema, int $depth): array
    {
        $properties = (array) ($schema['properties'] ?? []);
        $errors = [];

        foreach (array_keys($value) as $key) {
            if (! array_key_exists($key, $properties)) {
                $errors[] = "unknown argument '{$this->join($path, (string) $key)}'";
            }
        }

        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $value) || $value[$required] === null || $value[$required] === '') {
                $errors[] = "missing required argument '{$this->join($path, $required)}'";
            }
        }

        foreach ($value as $key => $item) {
            if (! isset($properties[$key]) || $item === null) {
                continue;
            }
            $errors = array_merge($errors, $this->validateValue($this->join($path, (string) $key), $item, (array) $properties[$key], $depth));
        }

        return $errors;
    }

    /** @return array<int, string> */
    private function validateValue(string $key, mixed $value, array $rule, int $depth): array
    {
        $type = strtolower((string) ($rule['type'] ?? 'string'));

        $typeOk = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => $this->isObject($value),
            default => false,
        };
        if (! $typeOk) {
            return ["argument '{$key}' must be of type {$type}"];
        }

        if (in_array($type, ['array', 'object'], true) && $depth >= self::MAX_DEPTH) {
            return ["argument '{$key}' is nested too deeply"];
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
        if ($type === 'array') {
            if (isset($rule['minItems']) && count($value) < (int) $rule['minItems']) {
                $errors[] = "argument '{$key}' needs at least {$rule['minItems']} item(s)";
            }
            if (isset($rule['maxItems']) && count($value) > (int) $rule['maxItems']) {
                $errors[] = "argument '{$key}' allows at most {$rule['maxItems']} item(s)";
            }
            foreach ($value as $index => $item) {
                $errors = array_merge($errors, $this->validateValue("{$key}[{$index}]", $item, (array) ($rule['items'] ?? []), $depth + 1));
            }
        }
        if ($type === 'object') {
            $errors = array_merge($errors, $this->validateObject($key, (array) $value, $rule, $depth + 1));
        }

        return $errors;
    }

    private function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function join(string $path, string $key): string
    {
        return $path === '' ? $key : "{$path}.{$key}";
    }
}
