# Bill inquiry setup

Server-only configuration; never put the key in frontend assets.

```dotenv
BILL_INQUIRY_ELECTRICITY_URL=
BILL_INQUIRY_WATER_URL=
BILL_INQUIRY_API_KEY=
BILL_INQUIRY_METHOD=GET
BILL_INQUIRY_AUTH_HEADER=Authorization
BILL_INQUIRY_AUTH_PREFIX=Bearer
BILL_INQUIRY_IDENTIFIER_FIELD=bill_identifier
```

Defaults are a provisional GET request with a Bearer header and bill_identifier query parameter. POST uses JSON. Confirm the provider's method, authentication header, request field, amount currency (currently IRR) and date format before enabling. HTTPS is required; redirects are disabled. Dates are displayed exactly as returned, without assuming Jalali or Gregorian format.

Expected response: result.amount (nonnegative integer, IRR), result.date, result.info.previousReadingDate, result.info.currentReadingDate, result.info.period. Missing fields are rejected, not replaced with zeros.

Inquiry does not lock or debit funds. The encrypted result expires in ten minutes, binds the actor/building/type/identifier, and supplies the authoritative amount on payment request creation. Existing request creation still locks funds; this feature does not implement external bill payment or provider settlement verification. Building IRT wallets receive an exact division by ten. Zero debt may be displayed but cannot create a payable request.
