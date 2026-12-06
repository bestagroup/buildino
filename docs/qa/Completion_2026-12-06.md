# Focused completion — 2026-12-06

## Implemented

- New guest visits require a future expiry. Existing timed visits cannot have their expiry removed. Legacy untimed visits retain their existing behavior pending a product decision.
- Guest service revalidates the effective entry/exit pair against the locked row. ISO timestamps are normalized to the application's storage timezone. Exact deadline equality blocks entry and persists expiration.
- Expired facility reservations fail before approval, rejection, cancellation (including forced cancellation), and wallet payment side effects.
- Announcements support a building scope. Lists and individual read/update/delete operations enforce the matching permission scope; building and author cannot be reassigned. Creator is recorded server-side.
- Fixed announcement route-model binding. Management navigation and form now support building-specific announcements. Existing global announcements remain restricted to global permissions.

## Deployment

Run the normal deployment workflow including `php artisan migrate --force` and configuration/view cache refresh. The new migration adds nullable `announcements.building_id`, preserving existing records. No production migration or live data mutation was performed here.

## Validation

Focused PHPUnit runs: guest flow/page (12 tests, 63 assertions), announcement navigation/CRUD isolation (3 tests, 30 assertions), facility schedule/expiry (12 tests, 69 assertions). Guest JavaScript syntax checked. The browser fixture was updated for required expiry; real browser validation is pending because this environment lacks a usable Chromium binary. No full-project test run.

## Requires external information or an explicit product decision

- Real payment gateway adapter and utility inquiry/payment integration: provider contracts, endpoint/authentication and verification semantics are required. No guessed production adapter or external payment was added.
- SMS delivery reconciliation: accepted sends are not delivery receipts; provider status-query/webhook contract is needed.
- Legacy untimed guest expiry: no arbitrary deadline or bulk expiration applied.
- Decorative services menu remains decorative, as previously requested.
- Resident announcement delivery/read receipts are not included in this management CRUD completion.
- Production queue/scheduler/deployment and actual external financial/SMS verification are not certified by these local tests.
