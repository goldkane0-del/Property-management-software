# Stage 5B: billing and online payments

**Online payments have not been tested against Stripe or Paystack.** The tests simulate both.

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

## Online payments (part 2)

| Integration | Status |
| --- | --- |
| Paystack | Built, tested with simulated responses only; needs your test keys |
| Stripe Connect | Built, tested with simulated responses only; needs your platform test keys |

- Each legal entity connects its own account. Paystack uses the company's own keys, stored
  encrypted and never shown again. Stripe accounts are created by the platform, so the money goes
  to the company and nobody can type in someone else's account.
- Staff create a payment link on a lease and send it to the tenant (there is no tenant portal yet).
- A notification is believed only if its signature checks out, and the payment is then confirmed
  with the provider before anything is recorded. Repeats record nothing new. A wrong amount or
  currency is held for review. "Check with provider" covers a notification that never arrived.
- Money received online sits in gateway clearing until payouts are recorded (not built).
- `gateway_routes` is a global table (it says which company a notification belongs to). It holds
  identifiers only.

To try it: set `STRIPE_SECRET_KEY` and `STRIPE_CONNECT_WEBHOOK_SECRET` (test values) for Stripe,
and enter Paystack keys under Accounting, Online payments. The server needs a public address for
notifications: `/api/v1/webhooks/stripe` (a Connect endpoint) and the address shown for Paystack.

## Foreign currencies (part 2)

- A property can be billed in another currency once a spot rate exists. Each record keeps the rate
  and value of its day.
- Paying at a different rate posts the difference to exchange gains or losses. For money held for
  owners and for deposits, the difference passes through exchange clearing.
- Deposit returns leave at the value they were received at.
- Payments must be in the lease's currency. Period-end revaluation is 5C.

## Not built yet

- Refunds of online payments (refund with the provider, then reverse the payment here)
- Provider payouts and fees, and scheduled comparison of provider transactions with the books (5C)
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

`apps/api/tests/Database/BillingTest.php` and `GatewayTest.php`, plus the browser journey. Results are on the pull
request's CI run.
