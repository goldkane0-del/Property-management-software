# Stage 7A: tenant and owner portals

Stage 7 is delivered in two parts. 7B covers notifications and messaging.

## Built

- **Access:** staff invite a tenant or owner by email, and can suspend access. A portal account
  is separate from staff membership and grants nothing on staff screens.
- **Tenant portal:** profile, leases, balance and deposit, invoices, receipts (printable), online
  payment (when the company has connected a provider), report and track problems, shared documents.
- **Owner portal:** properties, occupancy, statement with money in, money out and payments
  (printable), maintenance, shared documents. Tenant names and approving work only when staff
  allow it for that person.
- **Documents:** nothing appears in a portal until staff press "Share to portal".

## Not built

- Notifications and messaging with the property manager (7B).
- Photographs on a tenant's report.
- Browser end-to-end tests for these screens. The screens have not been visually reviewed.
- Online payment has only been tested against simulated providers.

## Tests

`apps/api/tests/Database/PortalTest.php`: a tenant sees only their own lease, suspension, document
sharing, and owner approval rights.
