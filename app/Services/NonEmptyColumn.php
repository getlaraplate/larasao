<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Keeps the rows whose column holds a non-empty string, on every engine.
 *
 * Oracle stores an empty string as NULL, so there `<> ''` compares with NULL and keeps no row at all. The null
 * check alone is the filter there; the other engines keep '' apart from NULL and need both.
 */
final class NonEmptyColumn
{
    /**
     * Adds the filter to the query and returns it.
     *
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function filter(EloquentBuilder|QueryBuilder $query, string $column): EloquentBuilder|QueryBuilder
    {
        $query->whereNotNull($column);
        $connection = $query->getConnection();

        if (! $connection instanceof Connection || $connection->getDriverName() !== 'oracle') {
            $query->where($column, '!=', '');
        }

        return $query;
    }
}
