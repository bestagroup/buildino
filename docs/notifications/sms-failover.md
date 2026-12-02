# SMS routing: Melipayamak primary, Ghasedak fallback

Use `SMS_PROVIDER=failover`. Existing `ghasedak`, `http`, and `log` drivers remain supported; `melipayamak` selects the new service without fallback. Do not change the live driver until credentials are configured.

## Production configuration

```dotenv
SMS_PROVIDER=failover
MELIPAYAMAK_USERNAME=
MELIPAYAMAK_PASSWORD=
MELIPAYAMAK_BODY_ID_AUTH_OTP=604158
MELIPAYAMAK_BODY_ID_UNIT_INVITATION=604154
MELIPAYAMAK_BODY_ID_CHARGE_NOTICE=604116
GHASEDAK_API_KEY=
SMS_TEMPLATE_AUTH_OTP=buildinoverify
SMS_TEMPLATE_UNIT_INVITATION=BuildinoInvitation
SMS_TEMPLATE_CHARGE_NOTICE=buildinodebit
SMS_PRIMARY_PER_MINUTE=60
SMS_FALLBACK_PER_MINUTE=60
SMS_CIRCUIT_COOLDOWN_SECONDS=60
SMS_FAILOVER_ON_AMBIGUOUS=false
QUEUE_CONNECTION=database
CACHE_STORE=database
NOTIFICATION_QUEUE=notifications
```

`MELIPAYAMAK_PASSWORD` is the web-service password/API credential required by the panel. Store secrets only on the server. Verify provider-approved body IDs and parameter order before enabling. The configured limits are conservative application limits, not claims about provider quotas; adjust to the actual contracts. Workers must share the database/Redis cache and rate limiter store. Never use per-process array caches in production.

| Purpose | bodyId | Ordered parameters |
| --- | --- | --- |
| auth.otp | 604158 | OTP |
| unit.invitation | 604154 | Invitation code; full name; building and unit |
| charge.notice | 604116 | Full name; Persian month/year; comma-separated amount + ریال |

REST contract: https://github.com/Melipayamak/melipayamak-php/blob/master/src/SmsRest.php (`sendByBaseNumber`). Uses Laravel HTTP Client, TLS verification, form encoding, no automatic POST retries or redirects. Parameters containing the provider delimiter `;` are rejected rather than silently changing the template. An HTTP 200 alone does not count as acceptance; a success status and message ID are required. Provider acceptance is not handset delivery.

## Queue and retries

Charge messages use `SendChargeSmsJob`, one durable `charge_sms_notices` record per recipient and period, dispatched after commit. A database compare-and-set claim prevents duplicate workers. Job payload contains only the notice ID. Queued work older than 24 hours expires; completed work cannot send again. Definite pre-send throttling can retry with backoff; uncertain outcomes remain `unknown`. A worker crash after claiming leaves `processing` for operator review rather than automatically resending. If the broker was unavailable during dispatch, review queued records and enqueue their IDs; the database claim still guards duplicate job delivery.

Existing user notification jobs use the same router. Unknown SMS results are terminal for automatic retries. OTP and invitation calls remain synchronous to preserve their current issuance/error semantics; they use the same failover and volume controls. This change does not convert an invitation into “sent” merely because it was enqueued.

Run a supervised worker (or the existing managed worker):

```sh
php artisan config:cache
php artisan queue:restart
php artisan queue:work --queue=notifications --timeout=60 --tries=5
```

Ensure queue `retry_after` is greater than 60 seconds; current database configuration defaults to 360. Keep Ghasedak timeout at or below 30 seconds so both attempts fit within the worker timeout. Restart existing workers instead of starting unmanaged duplicates. No schema migration is required.

## Switching policy

Successful primary responses never call backup. Explicit rejection, DNS/connection refusal, an open circuit, or exhausted primary admission quota routes to Ghasedak. Backup has its own admission quota. Primary failure opens the circuit for the configured interval; after expiry requests can attempt primary again. Rate counters are admitted under short shared cache locks; HTTP requests run outside those locks.

Read timeouts, malformed responses, and HTTP 5xx can mean the provider accepted the request but its response was lost. By default the current message is not resent, while subsequent messages use backup during cooldown. `SMS_FAILOVER_ON_AMBIGUOUS=true` permits immediate backup at the cost of possible duplicate SMS. Neither provider offers a cross-provider exactly-once contract. Review unknown results in provider panels before any manual resend. Logs do not include recipients, OTPs, credentials, or raw provider response text.

Validation is via HTTP fakes, queue/state tests, and existing OTP/invitation/charge regressions. Real provider delivery requires production credentials and an explicitly selected test recipient.
