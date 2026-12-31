# Stage 6: maintenance, work orders, vendors and inspections

## Built

- **Requests:** staff record a reported problem against a property or unit, with category and priority.
- **Work orders:** raised from a request, a repeating schedule, an inspection defect or directly.
  Estimate, assignment to staff or a vendor, start, complete (note required), cancel, history.
- **Approval:** an estimate above the management agreement's approval limit waits for approval.
  A bill above that limit that was not approved is refused.
- **Billing:** recording the vendor's invoice posts it to the ledger through the same path as other
  bills (managed property: charged to the owner; own property: expense).
- **Vendors:** services, contacts, documents, work history, ratings, bills (ledger permission only).
- **Repeating maintenance:** a button raises work orders due in the next seven days, once per date.
- **Inspections:** reusable checklists, scheduling, condition and defect per item, photos, a
  completed report that cannot be edited, printing from the browser, repair from a defect.
- **Files:** before, after, photo and document uploads, visible only to those who can see the record.
- **Dashboard:** counts read from the database on the overview page.

## Permissions

`maintenance.view`, `maintenance.manage`, `maintenance.work`, `inspections.view`,
`inspections.manage`. Maintenance staff see all records only within their property scope, and
otherwise the work assigned to them.

## Not built

- Tenants reporting problems themselves, and owners approving in their portal (stage 7).
- Notifications other than the assignment email (stage 7).
- Raising scheduled work automatically without the button.
- PDF export of inspection reports (stage 8); the browser can print or save as PDF.
- Browser end-to-end tests for these screens. The screens have not been visually reviewed.
- Lists of vendors and schedules are not paginated; property pickers show the first page only.

## Tests

`apps/api/tests/Database/MaintenanceTest.php` covers the approval-to-ledger flow, assignment
visibility, schedule runs, inspection immutability and file access. One web test covers the
dashboard counts.
