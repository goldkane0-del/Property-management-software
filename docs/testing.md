# Testing

| Suite | Location | Runs against |
| --- | --- | --- |
| Unit (Pest) | `apps/api/tests/Unit` | PHP only |
| Feature (Pest) | `apps/api/tests/Feature` | real Redis and object storage |
| Database (Pest) | `apps/api/tests/Database` | PostgreSQL 18 through PgBouncer |
| Web (Vitest) | `apps/web/src` | jsdom |
| Browser (Playwright) | `apps/web/tests/e2e` | the running stack at 360, 768 and 1280 px |

`make test` runs the three API suites. With the stack running, browser tests run with
`pnpm --filter @pms/web exec playwright install chromium` and then `pnpm --filter @pms/web e2e`.

Skipped or incomplete PHP tests fail the run.

CI (`.github/workflows/ci.yml`) also checks formatting, static analysis, generated API types, the
production build, migration rollback, behaviour when a service stops and recovers, dependency
advisories and secrets in the full history.
