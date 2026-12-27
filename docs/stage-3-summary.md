# Stage 3 summary (ready for review)

Stage 3 is built on `stage-3`, which starts from `stage-2`. Earlier stages are still awaiting review.

## Done, with screens

- Owners and tenants: add, edit, search. People, companies, trusts, partnerships, associations.
- Emergency contacts for tenants.
- Ownership per property: dated shares, management agreements with fee terms, reserve and
  approval limit, and head leases. Records can be given an end date or removed, and every
  change is logged.
- Share rules: shares never exceed 100% on any day; one owner holds one share at a time; no
  overlapping agreements or head leases; an agreement needs that owner's share.
- Applications for a unit: submitted, under review, approved, declined, withdrawn.
- Screening interface with a test driver that is labelled "Test only" and checks nobody.
  It needs recorded consent and is refused in production.
- Documents for owners and tenants, following the same permissions as the person.
- Open applications on the dashboard.

CI: 137 API tests (547 assertions), 18 web tests, 12 browser runs.

## Deferred

- A real screening provider (needs a country and a provider agreement)
- Owner and tenant sign-in and portals, and communication history (Stage 7)
- Occupancy records and leases (Stage 4). Approving an application does not create a lease
  or change the unit's status.
- Owner statements and payments, tenant payment history (Stage 5)

## Known limits

- Maintenance staff cannot see tenants yet; the roadmap gives them that once tenants are tied to
  units by leases (Stage 4).
- No identity numbers or bank details are stored. Those need encrypted fields when added.
- Records of people cannot be deleted yet; data erasure and retention rules are still to come.
- Consent to screening is a tick by staff; no signed consent is captured.
- The owner and tenant pickers show only the first 25 names (tenants can be searched).
- Screens have not been reviewed by eye.
- Uploads are still not scanned for malware.
