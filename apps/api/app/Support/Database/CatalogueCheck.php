<?php

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;

/** Fails closed: every table must be tenant-protected or explicitly listed as global. */
final class CatalogueCheck
{
    /**
     * @param  list<string>  $globalTables
     * @return list<string> Problems found; empty means the schema passes.
     */
    public function run(ConnectionInterface $db, array $globalTables, string $appRole): array
    {
        $problems = [];
        $tables = $db->select(<<<'SQL'
            select c.relname as name, c.relrowsecurity as enabled, c.relforcerowsecurity as forced,
              exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'organisation_id'
                      and a.attnotnull and not a.attisdropped) as has_org,
              (select count(*) from pg_policy p where p.polrelid = c.oid) as policies,
              (select count(*) from pg_policy p where p.polrelid = c.oid
                 and pg_get_expr(p.polqual, p.polrelid) = '(organisation_id = current_org())'
                 and pg_get_expr(p.polwithcheck, p.polrelid) = '(organisation_id = current_org())') as tenant_policies
            from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and c.relkind in ('r', 'p')
            order by c.relname
            SQL);

        foreach ($tables as $t) {
            if (in_array($t->name, $globalTables, true)) {
                continue;
            }
            if (! $t->has_org) {
                $problems[] = "{$t->name}: no required organisation_id column and not listed as global";
            }
            if (! $t->enabled || ! $t->forced) {
                $problems[] = "{$t->name}: row level security is not enabled and forced";
            }
            // Any extra permissive policy would widen access, so exactly one is allowed.
            if ((int) $t->policies !== 1 || (int) $t->tenant_policies !== 1) {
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
}
