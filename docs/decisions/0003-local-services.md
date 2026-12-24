# 0003: Local services

**Decision.** PgBouncer in transaction mode runs locally, so pooling problems appear during
development. SeaweedFS provides the S3 API because the MinIO community repository is archived.
TypeScript stays on 6.0 until the lint tooling supports 7.
