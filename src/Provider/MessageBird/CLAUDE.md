# MessageBird provider

Emulates the **legacy MessageBird REST API** at `https://rest.messagebird.com`: the one the
official PHP SDK (`messagebird/php-rest-api` 1.x) talks to. Not the newer Bird platform API, which
has different hosts, paths and envelopes. Sources are listed in `tests/fixtures/messagebird/README.md`.

- Route prefix: `messagebird`, so our base URL is `http://msgpit:8080/messagebird`.
- Channel: `sms` only.
- Capabilities: `SupportsDeliveryReports`, `SupportsErrorScenarios`.

## Base URL and the PHP SDK

The real API has no version in the path: `POST https://rest.messagebird.com/messages`.

The PHP SDK hardcodes `Client::ENDPOINT = 'https://rest.messagebird.com'` and offers no setter for
it. Its constructor does take a second argument, a `Common\HttpClient`, and that class takes the
endpoint in its own constructor and builds urls as `endpoint . '/' . resource`. So a base with a
path works and plain http works:

```php
$client = new \MessageBird\Client($key, new \MessageBird\Common\HttpClient('http://msgpit:8080/messagebird'));
```

The same `HttpClient` is then also used for the chat and voice APIs, which we do not emulate.
Clients that post a form to a configured url need nothing special: they point at
`http://msgpit:8080/messagebird/messages`.

## Authentication

`Authorization: AccessKey <key>`. We check the shape (scheme `AccessKey` plus a non-empty value)
and never the value. A missing header, or a `Bearer` token, gets the real 401. The docs also name
an `access_key` parameter in their error example; we do not accept a key outside the header.

## Implemented endpoints

| Method | Path | Status | Notes |
|---|---|---|---|
| POST | `/messages` | **201** | Send. One message object per request. |
| GET | `/balance` | 200 | `{"payment":"prepaid","type":"euros","amount":103}`, the docs example. |

The real API has listing, viewing and deleting messages, HLR, verify, lookup, contacts and more.
We only add what our apps call.

## Send request

JSON (what the SDK sends) or `application/x-www-form-urlencoded` (what every docs example uses).
The body type is decided by the `Content-Type`, or by a body starting with `{`.

- Required: `originator`, `body`, `recipients`. Checked in that order, as listed in the docs.
- `recipients` may be an array, a single number or a comma separated string, and numbers may be
  JSON integers (the docs' own payload example sends `"recipients": 31612345678`). Form clients
  send `recipients[0]=...`. Each is stored as given, with or without plus.
- Optional, kept in `meta` when present: `reference`, `reportUrl`, `datacoding`
  (`plain`|`unicode`|`auto`), `type` (`sms`|`binary`|`flash`), `mclass`, `validity`, `gateway`,
  `scheduledDatetime`, `typeDetails`.
- The SDK always sends `direction: "mt"`, `type: "sms"`, `datacoding: "plain"`, `mclass: 1`,
  `typeDetails: []` and `validity`/`gateway`/`scheduledDatetime` as null. Accept all of it.
- Segments and encoding are computed by core from the body, whatever `datacoding` claims. A body
  with an emoji sent as `plain` is exactly the edge case worth seeing.
- Not enforced: the 50 recipients per request limit, `groupIds` instead of recipients, the
  11-character limit on an alphanumeric originator.

## Send response

```json
{
  "id": "e8077d803532c0b5937c639b60216938",
  "href": "https://rest.messagebird.com/messages/e8077d803532c0b5937c639b60216938",
  "direction": "mt", "type": "sms", "originator": "Acme", "body": "...",
  "reference": null, "validity": null, "gateway": null, "typeDetails": {},
  "datacoding": "plain", "mclass": 1, "scheduledDatetime": null,
  "createdDatetime": "2016-05-03T14:26:57+00:00",
  "recipients": {"totalCount": 1, "totalSentCount": 1, "totalDeliveredCount": 0,
                 "totalDeliveryFailedCount": 0,
                 "items": [{"recipient": 31612345678, "status": "sent",
                            "statusDatetime": "2016-05-03T14:26:57+00:00", "messagePartCount": 1}]}
}
```

- `id` is 32 lowercase hex characters, no dashes. **One id per request**, not per recipient: every
  stored message of the request shares it as `providerRef`, and our own uuid is the `batchId`.
- `href` points at the real host, as the real API does. We do not implement `GET /messages/{id}`.
- `recipient` is an **integer**, without plus.
- `typeDetails` is an object, never `[]`.
- `datacoding: "auto"` comes back resolved to `plain` or `unicode`.
- Item status is `sent`, or `scheduled` when a `scheduledDatetime` was given. Apps treat
  `scheduled`, `buffered`, `sent` and `delivered` as success.
- Timestamps are RFC 3339 with an offset (`+00:00`), not `Z`.

## Errors

```json
{"errors": [{"code": 2, "description": "Request not allowed (incorrect access_key)", "parameter": "access_key"}]}
```

| Case | Status | Code | Description | Source |
|---|---|---|---|---|
| Auth missing | 401 | 2 | `Request not allowed (incorrect access_key)` | docs example |
| Field missing | 422 | 9 | `<field> is required`, `parameter` the field | docs example (`body is required`) |
| Invalid recipient | 422 | 10 | `no (correct) recipients found` | not in the docs |
| Rate limited | 429 | 21 | `Rate Limited. Reduce the number of requests` | status in docs, body invented |
| Server error | 500 | 99 | `Internal error` | code table in docs |

The code table in the docs: 2 request not allowed, 9 missing params, 10 invalid params, 20 not
found, 21 bad request, 25 not enough balance, 98 API not found, 99 internal error, 100 service
unavailable. The SDK turns any `errors` envelope into an exception: code 2 becomes an
`AuthenticateException`, 25 a `BalanceException`, anything else a `RequestException`. A body that
is not JSON becomes a `ServerException`, so every error we return keeps the envelope. There is no
scenario for code 25: core has no "out of balance" scenario.

## Delivery reports

A status report is a **GET** with everything in the query string, to the message's `reportUrl`,
or else the account-wide url, which is `MSGPIT_MESSAGEBIRD_DLR_URL` here. An existing query string
on that url is kept.

**MessageBird only sends one when the message had a `reference`.** We mirror that: without a
reference the UI still flips the status but nothing is sent. This is the edge case that makes a
production integration silently receive no reports at all.

```
GET /sms-status.php?id=e8077d...&reference=booking-4821&recipient=31612345678&status=delivered
    &statusReason=successfully%20delivered&statusDatetime=2017-09-01T10:00:05+00:00
    &datacoding=plain&mccmnc=20408&messageLength=19&messagePartCount=1&ported=0
    &price[amount]=0.075&price[currency]=EUR
```

- `status`: `delivered` or `delivery_failed` (the API also knows `scheduled`, `sent`, `buffered`,
  `expired`). `statusReason`: `successfully delivered` or `generic delivery failure`.
- `recipient` without plus. `datacoding` is what core detected. `mccmnc` and `price` are fixed
  placeholder values.
- Spaces encode as `%20`, as in the docs example.
- The app must answer 200; MessageBird retries up to 10 times otherwise. We send once.
- `MSGPIT_MESSAGEBIRD_DLR_HEADER` and `MSGPIT_MESSAGEBIRD_DLR_SECRET` add a header, both or
  neither, like every provider. The real API signs status reports instead; that is not emulated.
