# Building cash fund / online wallet separation

- Gateway top-ups credit the user/unit wallet only after provider verification. Offline and manual top-up confirmation are rejected. Automatic collection defaults to false (explicit consent remains supported).
- Resident monthly statements offer direct gateway payment. Full selected monthly debt is reserved server-side; repeat initiation resumes the existing payment. Verified invoice payments credit the building wallet exactly once in the same transaction as invoice settlement.
- External receipts/disbursements use fund_cash_documents, a separate non-spendable cash ledger attached to the building bank account. A manager selects an invoice or period for unit receipts. Partial receipts are allocated within that selection, never across other periods. Overpayments, foreign building/unit/account selections, pending online payments and changed replay payloads are rejected.
- Existing wallet_cash_documents and manual top-ups remain readable. Their historical balances are NOT reclassified automatically. Reusing an old receipt reference in the new cash ledger is rejected.
- One system cash fund is provisioned for every existing/new building. Files remain private and scanned. Rollback refuses to erase populated cash documents.

## Deployment
Run `php artisan migrate --force`, `php artisan optimize:clear`, then rebuild deployment configuration caches as usual. No asset compilation is required for the new public JavaScript file. Configure a real enabled gateway and register the building bank account before use.

## Validation
46 relevant PHPUnit tests / 272 assertions passed on PHP 8.4 with SQLite, including gateway replay, wrong provider amount, scope authorization, selected-period settlement, rollback on rejected receipt, offline top-up rejection, and separation of fund/wallet balances. New JavaScript syntax checked. Production MySQL concurrency, real PSP payment and browser visual interaction have not been tested. Existing financial records require a separate reconciliation before any historic reclassification.
