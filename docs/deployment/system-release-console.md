# System release console

URL: `/management/system-releases`. Sidebar visibility and every GET/POST require an active, unblocked user with BOTH `hosseindbk@gmail.com` and `09128119938`, plus an active global `superadmin` assignment. CSRF protection and route throttling apply. No shell command, arguments, or paths are accepted from the browser.

## First deployment

Deploy the source, take a database backup, and run once from the project directory:

```sh
php artisan migrate --force
php artisan optimize:clear
```

This bootstraps `system_releases` and clears any old route cache. Subsequent releases can use the page. The page does not pull Git, run Composer/NPM, deploy assets, restart PHP-FPM, or invalidate OPcache. Deploy those through the existing server workflow first.

Enter a unique version (`1.2.3`, optional `v` prefix or prerelease suffix) and the manager-facing changelog. Save, then apply. The UI sends one authenticated request per fixed Artisan command and displays persisted status/exit code summary. `queue:restart` runs last. `optimize` overlaps the explicit cache commands intentionally to match the requested checklist. Nonzero nested Artisan command exits are also treated as failure.

HTTP/PHP timeouts must accommodate the longest single command, especially migrations. Successful steps are never automatically repeated. Database migrations that succeeded before a later failure remain applied; this workflow is not a schema rollback mechanism. Raw console output is not exposed or persisted, since it can include SQL or secrets.

An active database unique key prevents a second release even while `optimize:clear` clears caches. Step claims are persisted before execution and repeated requests cannot execute a claimed command again. Close/reopen the page to continue pending steps; do not retry a `running` step blindly. If a request/worker crashes after its claim, the active release deliberately remains locked. A server operator must verify that the process is no longer running, inspect schema/cache/log state, and mark the interrupted release failed (clear its `active_key`) before submitting a corrected version. No browser button bypasses this interlock.

Only after all steps succeed, version publication and database notifications to active building managers commit together. Multiple building roles produce one notification per user; a unique idempotency key prevents duplicates. No SMS/email is sent. The shared admin sidebar shows the latest successful version. The first-deployment migration must exist before using the release form.

Tests mock Artisan commands so tests cannot clear real configuration caches, restart real workers, or execute production migrations. Migration schema is exercised by the isolated test database. Real production execution and browser timeout behavior require deployment verification.
