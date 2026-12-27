# Stage 5B, part 1: billing

**Stage 5B is not complete.** Online payments and foreign-currency billing are still to build.

**The posting rules have not been reviewed by a property trust accountant.** Do not use this for
real money until they have.

## Built

- Billing runs: rent and lease charges per period, the deposit, and late fees, each billed once
- One-off charges with an optional tax code; tax is copied onto the invoice line
- Payments recorded by staff (cash, bank transfer, cheque), applied to the oldest invoices first;
  the rest stays as tenant credit and is used by later invoices
- Numbered invoices, receipts and credit notes
- Payment reversal (bounced or mistaken), refunds of unused money, deposit returns
- Ledger postings for all of the above, in the same transaction; database rules stop an invoice
  being over-settled or a payment being spent twice, and money records cannot be edited
- A billing page, an account section on each lease, and permissions scoped to assigned properties

## Accounting choices to check with the accountant

- A property counts as managed for an owner if an owner or management agreement is recorded on the
  date, and as the company's own if there is none or there is a head lease.
- Recorded payments go straight to the trust bank (managed) or operating bank (company-owned).
- Tax on a managed property's invoice belongs to the owner; on the company's own it goes to tax payable.

## Not built yet

- Stripe and Paystack, webhooks and provider reconciliation (part 2; needs your test keys)
- Billing in a currency other than the books' base currency, and realised exchange differences
- Choosing which invoice a payment settles; deductions from deposits
- Printable or emailed invoices and receipts; scheduled (automatic) billing runs
- Withholding and reverse-charge tax on invoices
- Management fees, owner distributions and bank reconciliation (5C)

## Access

| Role | Invoices and payments |
| --- | --- |
| Company Owner, Administrator, Accountant, Property Manager | View and manage |
| Portfolio Manager, Leasing Agent | View |
| Maintenance Staff | None |

## Tests

`apps/api/tests/Database/BillingTest.php`, plus the browser journey. Results are on the pull
request's CI run.
