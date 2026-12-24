# Stage 0 summary

Stage 0 is the foundation only. Stage 1 has not been started.

## Test results

All results come from GitHub Actions on Linux (PostgreSQL 18.7, PgBouncer 1.24.1, PHP 8.4,
Node 26, SeaweedFS 4.59). The stack has not been run on a developer's own computer. The checks on
the pull request show the latest run.

| Check | Result |
| --- | --- |
| API tests (unit, feature, database) | 65 passed, 111 assertions |
| Web tests | 10 passed |
| Browser tests (4 scenarios at 3 widths) | 12 passed |
| Formatting, lint, static analysis (level 6), types, build | passed |
| Migration rollback and re-run; tenancy catalogue check | passed |
| Dependency advisories and secret scan | none found |

## Acceptance criteria

| # | Criterion | Evidence | Status |
| --- | --- | --- | --- |
| 1 | Fresh clone starts in three commands or fewer | CI runs `make setup` on a clean checkout | Met on Linux |
| 2 | Migrations run from empty and roll back | CI step | Met |
| 3 | Status page shows live health; stopped services fail | CI stops Redis, storage and PgBouncer and checks recovery; queue and scheduler staleness is tested with a moved clock | Met |
| 4 | Application role has no superuser, ownership or bypass | database tests, catalogue check | Met |
| 5 | Catalogue check fails on an unprotected table | database test | Met |
| 6 | Isolation and ledger design checks automated | database tests | Met |
| 7 | Money covers 0/2/3 decimals; allocation loses nothing | unit tests | Met |
| 8 | Bad configuration stops the API; standard errors | CI step, tests | Met |
| 9 | Status page and gallery at three widths with keyboard | browser tests | Met by automated tests; not yet reviewed by eye |
| 10 | Pest, Vitest and Playwright pass; none skipped | CI | Met |
| 11 | No mock data or dead buttons in production build | only status and not-found routes ship; CI checks the gallery is excluded | Met |
| 12 | Documentation lists limitations | this page | Met |

## Known limits

- Local development only. The API uses PHP's development server, containers run as root, and there
  is no production deployment.
- On Linux, some files Laravel writes under `apps/api` may be owned by root.
- Redis has no password locally. All published ports listen on localhost only.
- macOS and Windows (WSL) are untested.
- The ledger triggers and lease overlap rule are design prototypes on temporary test tables. The
  real tables arrive with their modules.
- Sanctum is installed, but there is no login, user table or permission system (Stage 1).
- Money and exchange-rate types exist; no exchange rates are stored or fetched yet.
- English only.
- Rate limits are per IP address. Behind the local web proxy all browsers share one.
- After a failure, the queue and scheduler can take up to 150 seconds to show as failed.
- PostgreSQL, Redis, Mailpit, Composer and the secret scanner images follow moving version tags.
- `openapi-typescript` 7.13 declares support for TypeScript 5 only; type generation works with 6.0.
- No automated accessibility scan or screen reader test yet.
- Screenshots of each width are attached to each CI run (artifact `screenshots`) for visual review.
- The GitHub repository is public and `main` has no branch protection.
