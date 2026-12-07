# Providers

The SMS providers msgpit emulates. Push has its own providers page under Push.

Each provider lives under its own route prefix, and the paths after that prefix mirror the real
API exactly. So the only thing your application changes is the host part of the base URL.

Which providers are enabled in your instance, and what each supports, is visible at
`GET /api/providers` and in the sidebar.

## Spryng

We emulate **API v2**. Not v1: it used a different envelope and wanted numbers *without* a leading
plus, so pointing a v1 client at this will not work.

### Connecting your application

Set the base URL in your development environment only, usually as `SPRYNG_BASE_URL`:

```dotenv
SPRYNG_BASE_URL=http://msgpit:8080/spryng/v2
SPRYNG_API_KEY=anything
```

The key can be anything. msgpit checks that an `X-Api-Key` header is present and not empty, never
what is in it. How to read these from your config is under
[Pointing your application at it](#docs/general/getting-started).

**With the PHP client** `axilium/spryng-v2-api`, the constructor falls back to `SPRYNG_BASE_URL`
when you pass no `baseUrl`, so setting the variable is enough. To set it in code instead:

```php
$client = new SpryngClient(
    apiKey: $apiKey,
    accountReference: 'SPNL0000000',
    baseUrl: getenv('SPRYNG_BASE_URL') ?: SpryngClient::BASE_URL,
);
```

The client appends paths to the base URL as given, so the `/v2` path and plain http both work.

**With a plain HTTP client**, post JSON to `${SPRYNG_BASE_URL}/messages`:

```php
$response = $httpClient->request('POST', $_ENV['SPRYNG_BASE_URL'] . '/messages', [
    'headers' => ['X-Api-Key' => $_ENV['SPRYNG_API_KEY']],
    'json' => [
        'accountReference' => 'SPNL0000000',
        'channel' => 'SMS',
        'from' => 'Acme',
        'body' => ['text' => 'Your code is 123456'],
        'recipients' => [['msisdn' => '+31612345678']],
    ],
]);
```

**Delivery reports** go to the url in `MSGPIT_SPRYNG_DLR_URL`, set on the msgpit service, for
example `http://web/sms-status.php`. Open a message in the UI, go to the **Delivery** tab and press
**Mark delivered** or **Mark failed**. The response of your endpoint is shown below the buttons.

**Verify** from any container in the project:

```bash
curl -X POST http://msgpit:8080/spryng/v2/messages -H 'X-Api-Key: anything' -H 'Content-Type: application/json' -d '{"accountReference":"SPNL0000000","channel":"SMS","from":"Acme","body":{"text":"Hello"},"recipients":[{"msisdn":"+31612345678"}]}'
```

You should get a `202` with a `requestId` and one id in `messageIds`, and the message appears in
the UI under SMS, Acme.

### API details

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

### Connecting your application

The base URL is `http://msgpit:8080/messagebird`, with no version in the path. A client that posts
to a configured url sends to the messages endpoint, so that is what goes in your development
environment:

```dotenv
SMS_GATEWAY=http://msgpit:8080/messagebird/messages
MESSAGEBIRD_ACCESS_KEY=anything
```

The key can be anything. msgpit checks that the header is `Authorization: AccessKey <key>` with a
non-empty key, never what the key is. A `Bearer` token gets the real 401.

**With a plain HTTP client**, post form data to the url from the environment. With Symfony
HttpClient:

```php
$response = $httpClient->request('POST', $_ENV['SMS_GATEWAY'], [
    'headers' => ['Authorization' => 'AccessKey ' . $_ENV['MESSAGEBIRD_ACCESS_KEY']],
    'body' => [
        'originator' => 'Acme',
        'body' => 'Your code is 123456',
        'recipients' => '31612345678',
        'reference' => 'booking-4821',
    ],
]);
```

**With the PHP SDK** `messagebird/php-rest-api` 1.x, there is no base URL setting:
`Client::ENDPOINT` is hardcoded to `https://rest.messagebird.com`. The constructor takes a
`Common\HttpClient` as second argument, and that one takes the endpoint. Pass it only when a
variable is set, so production keeps the default:

```php
use MessageBird\Client;
use MessageBird\Common\HttpClient;

$endpoint = getenv('MESSAGEBIRD_ENDPOINT') ?: null;
$client = new Client($accessKey, $endpoint !== null ? new HttpClient($endpoint) : null);
```

```dotenv
MESSAGEBIRD_ENDPOINT=http://msgpit:8080/messagebird
```

The SDK then uses that client for its chat and voice APIs too, which msgpit does not emulate.

**Delivery reports** go to the `reportUrl` you send with the message, or else to
`MSGPIT_MESSAGEBIRD_DLR_URL` on the msgpit service. Only a message with a `reference` gets one, as
at MessageBird. Open the message in the UI, go to the **Delivery** tab and press **Mark delivered**
or **Mark failed**; the response of your endpoint is shown there.

**Verify** from any container in the project:

```bash
curl http://msgpit:8080/messagebird/messages -H 'Authorization: AccessKey anything' -d originator=Acme -d body=Hello -d recipients=31612345678
```

You should get a `201` with a message object whose `recipients.items` has one entry with status
`sent`, and the message appears in the UI under SMS, Acme.

### API details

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
