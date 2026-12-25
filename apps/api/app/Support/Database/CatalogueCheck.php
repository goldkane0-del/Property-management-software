<?php

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;

/** Fails closed: every table must be tenant-protected or explicitly listed as global. */
final class CatalogueCheck
{
    /**
     * @param  list<string>  $globalTables
     * @param  array<string, string>  $readPolicies  Table name to the one extra read-only policy it may have.
     * @return list<string> Problems found; empty means the schema passes.
     */
    public function run(ConnectionInterface $db, array $globalTables, string $appRole, array $readPolicies = []): array
    {
        $problems = [];
        $tables = $db->select(<<<'SQL'
            select c.relname as name, c.relrowsecurity as enabled, c.relforcerowsecurity as forced,
              exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'organisation_id'
                      and a.attnotnull and not a.attisdropped) as has_org
            from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and c.relkind in ('r', 'p')
            order by c.relname
            SQL);

        foreach ($tables as $t) {
            if (in_array($t->name, $globalTables, true)) {
                continue;
            }
            // The organisations table is the tenant itself, so its own ID is the boundary.
            $column = $t->name === 'organisations' ? 'id' : 'organisation_id';
            if ($column === 'organisation_id' && ! $t->has_org) {
                $problems[] = "{$t->name}: no required organisation_id column and not listed as global";
            }
            if (! $t->enabled || ! $t->forced) {
                $problems[] = "{$t->name}: row level security is not enabled and forced";
            }
            if (! $this->hasOnlyExpectedPolicies($db, $t->name, $column, $readPolicies[$t->name] ?? null)) {
                $problems[] = "{$t->name}: must have exactly the tenant isolation policy";
            }
        }

        foreach ($db->select(<<<'SQL'
            select c.relname as name, f.relname as target from pg_constraint k
            join pg_class c on c.oid = k.conrelid join pg_class f on f.oid = k.confrelid
            join pg_namespace n on n.oid = c.relnamespace
            where k.contype = 'f' and n.nspname = 'public'
              and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'organisation_id')
              and exists (select 1 from pg_attribute a where a.attrelid = f.oid and a.attname = 'organisation_id')
              and not exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'organisation_id'
                              and a.attnum = any (k.conkey))
            SQL) as $fk) {
            $problems[] = "{$fk->name}: foreign key to {$fk->target} does not include organisation_id";
        }

        foreach ($db->select(<<<'SQL'
            select c.relname as name from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and c.relkind in ('v', 'm')
              and not coalesce('security_invoker=true' = any (c.reloptions), false)
            SQL) as $view) {
            $problems[] = "{$view->name}: view does not use security_invoker";
        }

        $role = $db->selectOne(<<<'SQL'
            select rolsuper, rolbypassrls,
              (select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace
               where c.relowner = r.oid and n.nspname = 'public') as owned
            from pg_roles r where rolname = ?
            SQL, [$appRole]);

        if ($role === null) {
            $problems[] = "{$appRole}: role does not exist";
        } elseif ($role->rolsuper || $role->rolbypassrls || (int) $role->owned > 0) {
            $problems[] = "{$appRole}: must not be a superuser, bypass row security or own objects";
        }

        return $problems;
    }

    private function hasOnlyExpectedPolicies(ConnectionInterface $db, string $table, string $column, ?string $readPolicy): bool
    {
        $policies = $db->select(<<<'SQL'
            select polname as name, polcmd as command, pg_get_expr(polqual, polrelid) as reads,
              pg_get_expr(polwithcheck, polrelid) as writes
            from pg_policy where polrelid = to_regclass(?)
            SQL, ["public.{$table}"]);

        $expected = "({$column} = current_org())";
        $tenant = false;

        foreach ($policies as $policy) {
            if ($policy->name === 'tenant_isolation' && $policy->command === '*'
                && $policy->reads === $expected && $policy->writes === $expected) {
                $tenant = true;
            } elseif ($policy->name !== $readPolicy || $policy->command !== 'r') {
                // Any other permissive policy would widen access.
                return false;
            }
        }

        return $tenant;
    }
}
