# Providers

The SMS providers msgpit emulates. Push has its own providers page under Push.

Each provider lives under its own route prefix, and the paths after that prefix mirror the real
API exactly. So the only thing your application changes is the host part of the base URL.

Which providers are enabled in your instance, and what each supports, is visible at
`GET /api/providers` and in the sidebar.

## Spryng

We emulate **API v2**. Not v1: it used a different envelope and wanted numbers *without* a leading
plus, so pointing a v1 client at this will not work.

**Base URL**

```
http://msgpit:8080/spryng/v2
```

The official PHP SDK accepts a base URL with a path and does not validate the host or scheme, so
this is a drop-in with no patching.

**Authentication** is `X-Api-Key`, not a bearer token. Some pages of the Spryng documentation
write the header as `Api-Key` without the prefix; msgpit accepts both. Most GET endpoints also
carry an `AccountReference` header, while the send endpoint takes the account in the body as
`accountReference` instead.

**Implemented endpoints**

| Method | Path | Status |
|---|---|---|
| POST | `/v2/messages` | 202 |
| GET | `/v2/balance` | 200 |
| GET | `/v2/webhooks/events` | 200 |
| GET | `/v2/webhooks/subscriptions` | 200 |
| POST | `/v2/webhooks/subscriptions` | 201 |
| PUT | `/v2/webhooks/authentication-methods` | 200 |
| DELETE | `/v2/webhooks/events/{event}` | 204 |

The send endpoint answers 202 rather than 200, because acceptance is not delivery.

The webhook endpoints exist so an application's own settings screen keeps working locally. msgpit
keeps no subscription state: it accepts a registration and answers realistically, but the callback
URL it actually uses is the one in `MSGPIT_SPRYNG_DLR_URL`.

The event names come from the live endpoint, not from Spryng's documentation. The docs list four
names prefixed with `sms-`; the API returns six without that prefix (`message-delivered`,
`message-failed`, `message-received`, `inbound-opted-out`, `message-updated`,
`schedule-updated`).

Balance is the one place where msgpit knowingly contradicts Spryng's documentation. The portal
says 201 with an unwrapped body; both the official SDK and a real consuming application expect 200
with a `data` wrapper, so that is what msgpit returns.

**Recipients** are objects with an `msisdn` in E.164 *with* a plus. One request can carry up to
50,000 of them and returns one `requestId` plus one message id per recipient. msgpit stores one
message per recipient, sharing the request id as `batchId`.

**Variables** in the body text are written between square brackets (`[name]`) and substituted per
recipient. msgpit does the substitution, so the stored body is what that recipient would actually
receive, and the segment count reflects it.

**Errors** use `{"errors":[{"errorCode":..., "errorMessage":...}]}`. There is no 422: validation
failures are 400.

**Delivery reports** have no callback URL in the send request, because Spryng configures webhooks
account-wide. Set `MSGPIT_SPRYNG_DLR_URL` to the endpoint in your application. The payload msgpit
sends is PascalCase (`RequestId`, `Messages[].MessageId`, `MessageParts`, `MessageCoding`), unlike
the rest of the API, and drops the leading plus from the number, because that is what Spryng does.

Two details decide whether your endpoint accepts the report:

- The `metaData` you sent per recipient comes back as `Metadata`, with a lowercase d. Most
  applications use it to find their own record, so without it the report is silently ignored.
- If your endpoint requires a shared secret, set `MSGPIT_SPRYNG_DLR_HEADER` and
  `MSGPIT_SPRYNG_DLR_SECRET`. msgpit then sends that header the way the real Spryng does once you
  register an authentication method. Set both or neither.

Full API notes, including the casing inconsistencies worth knowing about, are in
`src/Provider/Spryng/CLAUDE.md` in the repository.

## MessageBird

We emulate the **legacy REST API** at `rest.messagebird.com`, the one the official PHP SDK
(`messagebird/php-rest-api`) talks to. Not the newer Bird platform API.

**Base URL**

```
http://msgpit:8080/messagebird
```

A client that posts to a configured url sends to `http://msgpit:8080/messagebird/messages`.

The official PHP SDK hardcodes `https://rest.messagebird.com` and has no setting for it. Its
constructor does accept an `HttpClient` as second argument, and that one takes the endpoint, so
pass your own:

```php
$client = new \MessageBird\Client($accessKey, new \MessageBird\Common\HttpClient('http://msgpit:8080/messagebird'));
```

A base URL with a path and plain http both work that way.

**Authentication** is `Authorization: AccessKey <key>`. msgpit checks that the header has that
shape and never looks at the key.

**Implemented endpoints**

| Method | Path | Status |
|---|---|---|
| POST | `/messages` | 201 |
| GET | `/balance` | 200 |

**Sending** accepts JSON, as the SDK sends it, and a form post, as the MessageBird examples do.
`originator`, `body` and `recipients` are required. Recipients may be an array, one number or a
comma separated list, with or without a plus. One request returns one message object with one
`id`, and a `recipients.items` entry per number; msgpit stores one message per recipient, all
sharing that id. `datacoding` (`plain`, `unicode`, `auto`) is kept with the message, but the
encoding and segments shown are worked out from the body itself, so a body that needs unicode
while the request says `plain` shows up as what it is.

**Errors** use `{"errors":[{"code":..., "description":..., "parameter":...}]}`: a missing access
key is 401 with code 2, a missing field 422 with code 9 and the field as `parameter`. The SDK turns
every one of these into an exception.

**Delivery reports** are GET requests with everything in the query string: `id`, `reference`,
`recipient` (without plus), `status` (`delivered` or `delivery_failed`), `statusReason`,
`statusDatetime`, `datacoding`, `mccmnc`, `messageLength`, `messagePartCount`, `ported` and
`price[amount]`/`price[currency]`. msgpit sends them to the `reportUrl` of the message, or else to
`MSGPIT_MESSAGEBIRD_DLR_URL`.

As at MessageBird, **a message without a `reference` gets no delivery report**, whatever URL is
set. If your endpoint never hears anything, that is the first thing to check. Your endpoint should
answer 200.

Full API notes are in `src/Provider/MessageBird/CLAUDE.md` in the repository.

## Adding one

A provider is a class implementing `Provider`, plus optional capability interfaces for delivery
reports and error scenarios. It parses the request, validates the required fields and the shape of
the authentication, maps to `Message` objects and builds the provider-shaped response. It never
touches storage and never makes an HTTP call.

The core has no knowledge of any concrete provider, so adding one is a new directory and a line in
`providers.php`. The contract test picks it up automatically from its fixtures. Steps are in the
repository README.
