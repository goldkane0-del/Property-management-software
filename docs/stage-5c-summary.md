# Stage 5C: payables, banking and trust

**The posting rules have not been reviewed by a property trust accountant.** Do not use this for
real money until they have. No money is moved by the system: payments to vendors and owners are
made at the bank and recorded here.

## Built

- Bills, part and full payments, voiding of unpaid bills. Owner bills come out of the owner's
  money; company bills go to an expense account
- Management fees by month, on rent collected or invoiced, flat or per unit, with tax; reversal;
  recording the move of fees out of trust
- Owner payments: what is available after the reserve, split by ownership share, prepared then
  approved, with optional two-person approval
- Provider payouts and fees, keeping client money and company money apart
- Bank statements pasted as text, automatic and manual matching, reconciliation
- Trust check: money held against what is owed, per currency, also shown on the accountant's overview
- Owner statement by property and period
- Revaluation at closing rates, reversed the next day

## Accounting choices to check

- Bills for managed property are paid at the rate they were recorded at (client money makes no
  company gain or loss). Company bills post a realised difference.
- A bill for an owner cannot be paid while that property's owner funds would be below zero,
  unless the books allow it (API setting only).
- A company-borne fee on a client money payout is topped up from the operating bank.

## Not built yet

- Vendor records (stage 6), bill attachments, recurring bills, head-lease rent bills
- Statement file upload (CSV text is pasted), bank feeds, PDF or CSV export (stage 8)
- Scheduled comparison of provider transactions with the books; payouts are entered by hand
- Portfolio managers do not yet see owner payments (the plan gives them view access)
- Refunds of online payments

## Access

Company Owner and Accountant: view and manage. Company Administrator: view. Others: none.

## Tests

`apps/api/tests/Database/BankingTest.php`. Results are on the pull request's CI run. There are no
browser tests for the new screens yet.
