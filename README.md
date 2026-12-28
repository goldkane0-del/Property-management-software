# Property Management System

A multi-tenant property management SaaS. **Current stage: 5B, ready for review** (see
[summary](docs/stage-5b-summary.md)). Companies can manage their team, properties, documents,
owners, tenants, applications and leases; there is a ledger and billing, including foreign currencies and Stripe and Paystack payment links (not yet tested against
the real services, and the accounting not yet accountant-reviewed).

## Quick start

Needs Docker with Compose v2, `make` and `openssl`. On Windows, use WSL.

```sh
cp .env.example .env
make setup
```

| Address | What it is |
| --- | --- |
| http://localhost:5173 | Web app: register or sign in |
| http://localhost:5173/status | System status |
| http://localhost:5173/gallery | Component gallery (development builds only) |
| http://localhost:8000/api/v1/health | Health check |
| http://localhost:8025 | Captured email |

The queue worker and scheduler report in once a minute, so both can show "Failed" for up to a minute
or two after the first start.

## Documentation

- [Setup](docs/setup.md)
- [Testing](docs/testing.md)
- [Decisions](docs/decisions/)
- [Stage 0 summary and known limits](docs/stage-0-summary.md)
- [Stage 1 summary](docs/stage-1-summary.md)
- [Stage 2 summary](docs/stage-2-progress.md)
- [Stage 3 summary](docs/stage-3-summary.md)
- [Stage 4 summary](docs/stage-4-summary.md)
- [Stage 5A summary](docs/stage-5a-summary.md)
- [Stage 5B summary](docs/stage-5b-summary.md)
- [Contributing](CONTRIBUTING.md)
