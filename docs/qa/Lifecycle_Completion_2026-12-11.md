# Reservation, guest, departure and announcement lifecycle completion

## Behavior

- Paid reservations expired before approval receive one full refund document under the reservation lock. The original source wallet remains the beneficiary. Insufficient building funds leave a pending refund assigned operationally to building management; the existing retry command now runs every five minutes. Historical expired reservations with payment but no cancellation document are repaired by the expiration command.
- Payment-pending reservations receive a deadline controlled by FACILITY_PAYMENT_TIMEOUT_MINUTES (default 15; bounded 1–1440), capped at slot start. Availability and booking quotas ignore elapsed holds immediately, even before Scheduler. Payment rejects an elapsed hold. Successful payment clears the hold deadline. The detail dialog shows a live countdown.
- Guest permit validity remains separate from physical presence. An entered guest can exit after permit expiry; the exit log notes the delay. The guest list warns of missing exit. Ten days after the actual entry log, an unclosed visit expires automatically with auto_expired_at; no fictitious exit is recorded. Legacy entered rows without entry logs are not assigned an invented arrival time.
- Guest registration creates an in-app notice for authorized building managers/security operators. No external SMS is sent by this change.
- Departure checks show current-period issued outstanding debt, or clearly marked provisional calculated amounts, before the manager confirms ending occupancy. Unit debt and financial records are not transferred or cleared by departure. This is not daily proration.
- Announcements can be published to all building units or one selected block. Active current owners/residents are snapshotted per unit. Publication is idempotent and scope checked. The unit report uses the associated notification's read timestamp; a unit is read when any recipient marks it read. Units without an active recipient or delivery remain visible. Published content and delivery history cannot be rewritten/deleted. Existing detailed draft editing remains linked from the new workspace.

## Deployment

Run migrations, refresh config/view caches, and keep Laravel Scheduler running. New migrations add guest auto-expiration metadata and announcement delivery snapshots. Set FACILITY_PAYMENT_TIMEOUT_MINUTES if a value other than 15 is needed. No production migration or live wallet operation was performed during development.

## Verification

Focused guest, reservation/schedule, wallet and scope/report tests: 40 tests / 234 assertions passed. JavaScript syntax checked for the changed scripts. No full-project test run, real browser test or MySQL concurrency stress test was performed.
