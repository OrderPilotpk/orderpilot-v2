<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Filters in a URL arrive as text. Laravel's "boolean" rule accepts true, false, 1, 0, "1" and "0" but not the
 * texts "true" and "false", which is what browsers and API clients naturally send in a query string.
 * Call this before validating so both spellings work.
 */
final class BooleanQuery
{
    /** @param list<string> $keys */
    public static function normalise(Request $request, array $keys): void
    {
        $changes = [];
        foreach ($keys as $key) {
            $value = $request->input($key);
            if (! is_string($value)) {
                continue;
            }
            $text = strtolower(trim($value));
            if ($text === 'true') {
                $changes[$key] = '1';
            } elseif ($text === 'false') {
                $changes[$key] = '0';
            }
        }
        if ($changes === []) {
            return;
        }

        $request->merge($changes);
        foreach ($changes as $key => $value) {
            if ($request->query->has($key)) {
                $request->query->set($key, $value);
            }
        }
    }
}
