# 0001: Tenant isolation in the database

**Decision.** Every tenant table has `organisation_id`, forced row level security and composite
foreign keys that include `organisation_id`. The organisation is set with a transaction-local
setting (`TenantContext`). The application connects as a role that owns nothing and cannot bypass
row level security.

**Why.** A missing filter in application code must not expose another company's data. A
transaction-local setting cannot survive on a pooled connection.

**Consequences.** Tenant work runs inside a transaction. External services must not be called inside
it. A catalogue check fails the build if a table is unprotected.
