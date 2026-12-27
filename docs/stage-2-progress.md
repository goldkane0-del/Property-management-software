# Stage 2 summary (ready for review)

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

- Photos of properties and units, amenities and facilities, valuations in the property's
  currency, property status, and documents attached to units
- Property and Portfolio Manager dashboards: vacancies, portfolio occupancy, expiring documents

CI: 131 API tests (491 assertions), 17 web tests, 12 browser runs.

## Deferred

- Malware scanning of uploads. Type, content and size are checked; files are not scanned. The
  architecture requires a scan before real users upload files.
- Expiry reminders (with notifications, Stage 7)
- Ownership, financial summaries and inspection history (Stages 3, 5 and 6)

## Known limits

- Photos are stored as uploaded: no thumbnails, and location data inside them is not removed.
- Unit occupancy is set by hand until leases exist (Stage 4).
- Ownership, financial summaries and inspection history arrive with Stages 3, 5 and 6.
- The portfolio property picker and assignment pickers list every property at once.
- Files pass through the API instead of the signed storage links in the architecture, so
  that storage stays private and every download is permission-checked and logged.
- After pulling this change, rebuild the API image (`docker compose build api`) for the
  10 MB upload limit.
- The signed-in request limit is now 300 a minute (was 120).
- Screens have not been reviewed by eye.
