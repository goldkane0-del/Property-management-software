# Stage 2 progress (not complete)

Stage 2 is built on `stage-2`, which starts from `stage-1`. Stage 1 is still awaiting review.

## Done, with screens

- Properties: add, edit, search, archive, restore; delete only when empty. Ten categories,
  address, description, branch, legal entity, currency.
- Buildings and units, with unit history. A single-family home gets its one unit automatically.
- Portfolios: add, rename, delete, choose properties, occupied units
- Assignments: property staff see only their assigned properties or portfolios
- Property, unit and vacancy totals on the overview
- Documents: upload, categories, expiry dates, search, versions, preview of PDFs and images,
  download, archive. Company documents, and property documents that follow assignments.

CI: 122 API tests (434 assertions), 15 web tests, 12 browser runs.

## Not done yet

- Malware scanning of uploads. Type, content and size are checked; files are not scanned.
- Attaching a document to a unit from the screens (the API accepts it)
- Expiry reminders (with notifications, Stage 7)
- Property and unit photographs
- Amenities and facilities, valuations
- Property status beyond active and archived
- Role dashboards for Property Manager and Portfolio Manager (only shared totals so far)
- Component tests for the new screens

## Known limits

- Unit occupancy is set by hand until leases exist (Stage 4).
- Ownership, financial summaries and inspection history arrive with Stages 3, 5 and 6.
- The portfolio property picker and assignment pickers list every property at once.
- Files pass through the API instead of the signed storage links in the architecture, so
  that storage stays private and every download is permission-checked and logged.
- After pulling this change, rebuild the API image (`docker compose build api`) for the
  10 MB upload limit.
- Screens have not been reviewed by eye.
