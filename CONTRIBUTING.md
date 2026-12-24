# Contribution rules

- Work on a branch and merge through a pull request with every check passing.
- No fake functionality: no hardcoded statistics, placeholder data or buttons that do nothing.
- A feature is complete only when it has a working interface, API and database, validation,
  permissions, tests, responsive layouts, error handling and documentation.
- Tenant tables are created with `App\Support\Database\TenantSchema`. A table without row level
  security must be listed in `config/tenancy.php`, with the reason given in the pull request.
- Money is `Money` (integer minor units and a currency), never a float.
- A moment is `Instant` (UTC). A calendar date is `PlainDate`.
- Visible web text goes through `t()` and `src/locales`.
- Never commit secrets. Only `local-only-...` development values belong in the repository.
