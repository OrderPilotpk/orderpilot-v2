<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Safe "column contains this text" for search boxes. The text a person types is data, not a pattern, so
 * "%" and "_" must match themselves instead of acting as wildcards (searching "%" used to return every row).
 *
 * "!" is the escape character on purpose: a backslash escape is mis-read by PDO's pgsql placeholder parser.
 * This keeps the database's own LIKE case rules (case-insensitive on SQLite, case-sensitive on PostgreSQL),
 * so existing search behaviour stays the same apart from the wildcard fix.
 */
final class LikeSearch
{
    /** Escape the three LIKE special characters so they match literally. */
    public static function escape(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /** The "%term%" pattern with the term escaped. */
    public static function contains(string $term): string
    {
        return '%'.self::escape($term).'%';
    }

    /**
     * Adds "column LIKE %term% ESCAPE '!'" (joined with AND, or OR when $boolean is 'or').
     *
     * @param  Builder|QueryBuilder|EloquentBuilderContract  $query
     */
    public static function where($query, string $column, string $term, string $boolean = 'and'): void
    {
        $base = $query instanceof Builder ? $query->getQuery() : $query;
        $wrapped = $base->getGrammar()->wrap($column);

        $query->whereRaw($wrapped." LIKE ? ESCAPE '!'", [self::contains($term)], $boolean);
    }
}
