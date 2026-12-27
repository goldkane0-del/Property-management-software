# Stage 4 summary (ready for review)

Stage 4 is built on `stage-4`, which starts from `stage-3`. Earlier stages are still awaiting review.

## Done, with screens

- Leases for a unit: four lease types, start and optional end date, rent and how often it is due,
  deposit and who holds it, late fee terms, other charges, one primary tenant and co-tenants.
- Lifecycle: draft, activate, amend (rent or end date, from a chosen day), renew, terminate.
  Amendments are kept as history. Every step is logged.
- Two activated leases cannot cover the same day of a unit.
- Rent schedule. Periods are counted from the start date; a part period is charged by the day.
- A leased unit counts as occupied, following the calendar, in unit lists, totals and portfolios.
- Lease documents; an approved application can start a lease.
- Electronic signature interface with a test driver labelled "Test only" that sends nothing.
  It is refused in production.
- Dashboard count of leases ending within 60 days.

CI: 145 API tests (591 assertions), 19 web tests, 12 browser runs.

## Deferred

- A real signature provider (needs your choice of provider)
- Lease expiry reminders by email or message (Stage 7)
- Invoices, payments, charging late fees and tracking deposits (Stage 5)

## Known limits

- No agreement document is generated and there is no field for clauses. Upload the agreement as
  a lease document.
- A lease can be activated without any signature.
- Amendments change rent and end date only, not tenants or other charges. A new rent applies
  from the next rent period.
- After changing an end date or terminating, check any renewal already drafted: it is not adjusted.
- A unit can still be marked occupied by hand, for lettings not recorded as leases.
- The tenant and property pickers on the lease form show only the first 25.
- Screens have not been reviewed by eye. Uploads are still not scanned for malware.
