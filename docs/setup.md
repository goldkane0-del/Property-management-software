# Setup

## Commands

| Command | What it does |
| --- | --- |
| `make setup` | Creates `.env` and an application key if missing, builds, migrates and starts everything |
| `make test` | Migrates the test database and runs the API tests |
| `make check` | Verifies row level security across the schema |
| `make logs` | Follows the API, worker and scheduler logs |
| `make down` | Stops the services, keeping data |
| `make reset` | Stops the services and **deletes all local data** |

Web checks run on the host with Node 26 and pnpm 10:

```sh
pnpm install
pnpm --filter @pms/web lint
pnpm --filter @pms/web typecheck
pnpm --filter @pms/web test
```

After editing `apps/api/openapi.yaml`, run `pnpm --filter @pms/api-types generate` and commit the result.

## Services

`postgres` (18), `pgbouncer` (transaction mode), `redis`, `storage` (SeaweedFS, S3 API), `mail`
(Mailpit), `setup` (one-off: dependencies, migrations, bucket), `api`, `worker`, `scheduler`, `web`,
and `tools` (one-off administration and tests).

## Database roles

| Role | Used by | Row level security |
| --- | --- | --- |
| `pms_migrator` | migrations and checks; owns the schema | applies (forced) |
| `pms_app` | API, worker, scheduler, through PgBouncer | applies; owns nothing |
| `pms_platform` | reserved for audited platform administration | bypassed |

Only the `setup` and `tools` containers receive the migrator and platform passwords.

The roles are created when the database volume is first initialised. After changing their passwords
in `.env`, run `make reset`.
