# HTTP API

The `/api` routes drive the UI, and they are meant just as much for integration tests in the
projects that use msgpit: send a message, assert it arrived and contained the right thing, then
clear.

Everything is JSON. There is no authentication, because msgpit is a local development tool with
no real data in it.

## Messages

### `GET /api/messages`

Newest first. Optional filters, all combinable:

| Parameter | |
|---|---|
| `provider` | Provider id, e.g. `spryng` |
| `channel` | `sms`, `push`, ... |
| `to` | Substring match on the recipient |
| `q` | Text anywhere: recipient, sender, body, headers and the raw request |
| `since` | ISO 8601 timestamp; only messages after it |

```json
{
  "messages": [
    {
      "id": "2138d8c6-f999-41b0-bee4-978336817387",
      "batchId": "80997ed3-aefb-4815-b0cb-37b2e2367845",
      "provider": "spryng",
      "channel": "sms",
      "from": "Acme",
      "to": "+31612345678",
      "body": "Your code is 123456",
      "meta": {"accountReference": "SPNL0000000", "characterSet": "Auto"},
      "providerRef": "6e5676b3-892c-4704-896d-fd3e4f18c095",
      "status": "accepted",
      "encoding": "GSM-7",
      "segments": 1,
      "characters": 19,
      "units": 19,
      "ucs2Offsets": [],
      "createdAt": "2026-09-11T14:27:40Z",
      "readAt": null,
      "read": false
    }
  ],
  "unread": 1
}
```

`providerRef` is the id msgpit handed back to your application, so it is the field to match on if
your code stored one. `batchId` groups the recipients of a single request. `ucs2Offsets` lists the
character positions that forced UCS-2.

A message is unread until someone opens it in the UI, the same way an inbox works. The read state
lives on the server, so it is the same in every tab, and it survives a status change.

### `GET /api/messages/{id}`

The same object plus `rawRequest` (the request as received, rendered as HTTP, secrets masked) and
`deliveryReports`. For a webhook, `deliveryReports` are the forwards to your application, and a
`webhook` object adds the parsed headers, the body, the signature result and a curl command.

### `POST /api/messages/{id}/read`

Marks one message read and answers the remaining `unread` count. The UI calls this when you open a
message; calling it twice is harmless and notifies nothing the second time.

### `POST /api/messages/read`

Marks everything read, and answers `{"marked": 3, "unread": 0}`.

With a body of `{"ids": [...]}` only those messages are marked. This is what **Mark read** does in
the UI while a folder or a search is active.

### `DELETE /api/messages`

Clears everything. Answers `204`. Worth calling between test cases.

With a body of `{"ids": [...]}` only those messages go, and the answer is `{"deleted": 2}`. This
is what **Delete** does in the UI while a folder or a search is active.

### `POST /api/messages/{id}/dlr`

Sends a delivery report for one message.

```bash
curl -X POST http://msgpit:8080/api/messages/$ID/dlr \
  -H 'Content-Type: application/json' -d '{"status":"delivered"}'
```

`status` is `delivered` or `failed`. The response says whether a callback was actually sent
(`callbackSent` is false when no `MSGPIT_<PROVIDER>_DLR_URL` is configured) and includes the
delivery reports so far, with what your application answered.

### `POST /api/messages/{id}/forward`

Sends a captured webhook to its hook's forward url again. Masked headers are left out and listed in
`omittedHeaders`. Answers `409` when the hook has no forward url.

### `GET /api/messages/{id}/body`

The body of a captured webhook exactly as it arrived, as a download. A binary body is left out of
`GET /api/messages/{id}`, where `webhook.binary` is `true` and `meta.size` gives its size; this is
where to get it.

## Webhooks

### `GET /api/hooks`

Every hook that received a request or has settings, with its url, settings and number of requests.

### `GET`, `PUT` and `DELETE /api/hooks/{name}`

Read, replace or reset one hook's settings. The signature secret is never returned; leave `secret`
out of a `PUT` to keep the stored one.

```bash
curl -X PUT http://msgpit:8080/api/hooks/slack -H 'Content-Type: application/json' \
  -d '{"status":503,"contentType":"text/plain","body":"down","delay":0,"cors":false,"forwardUrl":null}'
```

See [Webhooks](#docs/webhooks/webhooks) for what each setting does.

## Push apps

### `GET /api/push/apps`

Every app that sent a push or has settings. `id` is the bundle id or Firebase project id, `name`
the name shown (yours, or the derived one), `derivedName` what msgpit makes of the id, and
`messages` how many pushes it holds.

```json
{"apps": [
  {"id": "com.solvidi.app", "name": "Solvidi", "derivedName": "Solvidi", "icon": null, "messages": 3}
]}
```

### `PUT /api/push/apps/{id}`

Sets the name, the icon or both. A key left out keeps its value; `null` or an empty string resets
it. The icon is a `data:` url of a png, jpeg, webp or svg image, at most 256 KB. Answers the app,
or `400` with an `error`.

```bash
curl -X PUT http://msgpit:8080/api/push/apps/com.solvidi.app -H 'Content-Type: application/json' \
  -d '{"name":"Solvidi Coach"}'
```

### `DELETE /api/push/apps/{id}`

Resets the name and icon. Answers the app as it now is.

## Scenarios

### `POST /api/scenario`

Arms a one-shot failure for the next provider request. `{"scenario":null}` disarms.

### `GET /api/scenarios`

The catalogue: every scenario, its magic recipient number and a description. Read from the code,
so it cannot drift.

## Providers

### `GET /api/providers`

```json
{"providers": [
  {"id": "spryng", "channels": ["sms"], "deliveryReports": true, "errorScenarios": true,
   "baseUrl": "http://msgpit:8080/spryng/v2"},
  {"id": "fcm", "channels": ["push"], "deliveryReports": false, "errorScenarios": true,
   "baseUrl": "http://msgpit:8080/fcm", "tokenUrl": "http://msgpit:8080/fcm/token"}
]}
```

A provider that needs more than a base url lists the extra endpoints next to it, like FCM's
`tokenUrl`.

## Live updates

### `GET /api/stream`

Server-Sent Events. Each event is a new message or a status change:

```
id: 12
data: {"type":"message","seq":12,"message":{...}}
```

`type` is `message`, `status`, `read`, `cleared` or `scenario` (armed, disarmed or used up).

A new connection starts at the present: it sends the current `id` and then only what happens after
it. To resume, send the last id you saw as a `Last-Event-ID` header, which `EventSource` does by
itself on reconnect, or pass `?seq=N`. Only the most recent 1000 events are kept.

## Docs

### `GET /api/docs` and `GET /api/docs/{slug}`

The pages you are reading, as Markdown. They live in `docs/` in the repository.

## Health

### `GET /healthz`

`{"status":"ok"}`. Useful as a container healthcheck or to wait on in CI before running tests.

## Using it in a test

```php
// Ask the application to do something that sends an SMS.
$this->post('/password/forgot', ['phone' => '+31612345678']);

$messages = json_decode(file_get_contents('http://msgpit:8080/api/messages?to=%2B31612345678'), true);

self::assertCount(1, $messages['messages']);
self::assertStringContainsString('reset', $messages['messages'][0]['body']);
self::assertSame(1, $messages['messages'][0]['segments']);

// Leave a clean slate for the next test.
file_get_contents('http://msgpit:8080/api/messages', false, stream_context_create([
    'http' => ['method' => 'DELETE'],
]));
```

Asserting on `segments` is worth doing for anything template-driven: it catches the day someone
adds a character that doubles the cost of every message you send.
