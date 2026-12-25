<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** The only supported way for a migration to create a tenant-owned table. */
final class TenantSchema
{
    /** @param Closure(Blueprint): void $columns */
    public static function create(string $table, Closure $columns): void
    {
        self::assertIdentifier($table);
        $schema = Schema::getFacadeRoot();

        $schema->create($table, function (Blueprint $blueprint) use ($columns, $table) {
            $blueprint->uuid('id')->primary();
            $blueprint->uuid('organisation_id');
            $blueprint->unique(['organisation_id', 'id'], "{$table}_organisation_id_id_unique");
            $columns($blueprint);
            $blueprint->timestampsTz();
        });

        self::protect($table);
    }

    /** A foreign key that cannot point into another organisation. */
    public static function foreign(Blueprint $blueprint, string $column, string $references): void
    {
        $blueprint->foreign(['organisation_id', $column])
            ->references(['organisation_id', 'id'])->on($references)->restrictOnDelete();
        $blueprint->index(['organisation_id', $column]);
    }

    public static function protect(string $table, string $column = 'organisation_id'): void
    {
        self::assertIdentifier($table);
        self::assertIdentifier($column);
        $db = Schema::getConnection();
        $db->statement("alter table {$table} enable row level security");
        $db->statement("alter table {$table} force row level security");
        $db->statement("create policy tenant_isolation on {$table} "
            .'using ({$column} = current_org()) with check ({$column} = current_org())');
    }

    private static function assertIdentifier(string $name): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,50}$/D', $name) !== 1) {
            throw new InvalidArgumentException("Unsafe table name: {$name}");
        }
    }
}
