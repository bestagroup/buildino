# Guest invitation date-only validity

Supersedes earlier three-day and ten-day guest validity rules.

Only expected_entry_at (visit date) is collected. The service normalizes it to the start of the selected date in the building timezone and stores the derived next-midnight deadline. Client expected_exit_at is ignored. The effective deadline is derived from the visit date even for existing records; missing historical dates fall back to creation date. Stored historical exit timestamps do not extend validity.

Entry before the visit date and operations after next midnight are rejected. Scheduler marks active expired invitations with auto_expired_at, without fabricating a physical exit log. Exact deadline enforcement does not depend on Scheduler timing. Existing access logs remain intact.

Focused guest flow/page tests: 11 tests / 60 assertions passed. JavaScript syntax checked. Production and visual browser tests not performed. No migration needed; deploy source and refresh config/view caches.
