# Stage 5A: ledger

**The posting rules have not been reviewed by a property trust accountant.** The approved design
asks for that review before this stage. Do not use these books for real money until it happens.

## Built

- Books per legal entity, with an accounting profile (fiscal year start, rounding, entry numbering)
- A generic chart of accounts that can be changed; account roles and posting rules that apply from a date
- Manual journals (an `Idempotency-Key` makes retries harmless), reversals with reason and author
- Database rules: entries balance per currency and in base currency; posted rows cannot be changed,
  removed or added to; an event posts once; closed periods refuse postings
- Monthly periods, spot, closing and average exchange rates, effective-dated tax codes and rates
- Tax calculation (inclusive, exclusive, compound, exempt, zero, withholding, reverse charge)
- Accounting screens and ledger balances on the accountant's and owner's overview

## Access

| Role | Ledger |
| --- | --- |
| Company Owner, Accountant | View and write |
| Company Administrator | View |
| Everyone else | None |

Because nobody can give a permission they do not hold, only the Company Owner can now invite an
accountant.

## Not built yet

- Nothing posts automatically. Invoices, receipts, payments, credit notes and refunds are 5B, which
  also copies tax onto invoice lines and posts realised currency differences.
- Bank accounts, reconciliation, payables, distributions and financial statements are 5C, with
  unrealised revaluation. The trust policy and account-per-bank settings arrive there.
- Portfolio Managers have no ledger view: books cover a whole legal entity, and they see only
  assigned properties.
- Only closing and reopening periods is offered; there is no year-end close.
- Rates are entered by hand. Only spot rates convert postings.
- IFRS 16 and ASC 842 are not included.

## Tests

`apps/api/tests/Database/LedgerTest.php` checks the ledger invariants, including direct database
attempts to break them. Results are on the pull request's CI run.
