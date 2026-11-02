<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * "Column contains this text, ignoring case" for every database. A plain LIKE is case-insensitive on SQLite
 * but case-sensitive on PostgreSQL (production), where it also fails on JSON columns, so "biryani" would
 * miss "Chicken Biryani". Lower-casing both sides and casting the column to text behaves the same everywhere.
 */
final class CaseInsensitiveLike
{
    /** @param Builder|QueryBuilder|EloquentBuilderContract $query */
    public static function where($query, string $column, string $term, string $boolean = 'and'): void
    {
        $base = $query instanceof Builder ? $query->getQuery() : $query;
        $wrapped = $base->getGrammar()->wrap($column);

        $query->whereRaw('LOWER(CAST('.$wrapped.' AS TEXT)) LIKE ?', ['%'.mb_strtolower($term).'%'], $boolean);
    }
}
