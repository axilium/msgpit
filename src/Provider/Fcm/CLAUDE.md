# FCM provider

Emulates **Firebase Cloud Messaging HTTP v1** (`fcm.googleapis.com/v1`), and the Google OAuth
token endpoint that every SDK calls before it. The legacy HTTP and XMPP APIs are gone at Google
and are not emulated; neither is the batch endpoint (`/batch`), which Google shut down as well.

- Route prefix: `fcm`, so our base URL is `http://msgpit:8080/fcm` (stands in for
  `https://fcm.googleapis.com`).
- Token URL: `http://msgpit:8080/fcm/token` (stands in for `https://oauth2.googleapis.com/token`).
  Advertised as `tokenUrl` in `GET /api/providers` through `AdvertisesEndpoints`.
- Channel: `push`.
- Capabilities: `SupportsErrorScenarios`, `AdvertisesEndpoints`. No delivery reports: FCM has no
  callback for them.

## SDK notes (kreait/firebase-php 7.x)

- `RequestFactory` hardcodes `https://fcm.googleapis.com/v1/projects/{projectId}/messages:send`.
  There is no base URL option, so the application has to route that host to msgpit itself.
- `validate_only` is only put in the body when true (`Messaging::validate()`).
- `sendMulticast()` and `sendAll()` send one `messages:send` per message through a Guzzle pool.
  Nothing calls `/batch` any more.
- It asks for HTTP/2 when curl supports it. Over plain http curl falls back to HTTP/1.1, which is
  what the PHP built-in server speaks.
- Credentials come from google/auth: a form-encoded POST of `grant_type` and `assertion` (a JWT
  signed with the service account key). The response is read for `access_token` and `expires_in`
  only; `token_type` is never read.

## Authentication

`Authorization: Bearer <access token>`, checked for shape only. Missing or not Bearer gives the
401 that Google's front end sends, which has **no** `FcmError` detail: it never reaches FCM.

## Implemented endpoints

| Method | Path | Status | Notes |
|---|---|---|---|
| POST | `/v1/projects/{projectId}/messages:send` | 200 | `{"name": "projects/{projectId}/messages/0:<µs>%<hex>"}` |
| POST | `/token` | 200 | `{"access_token", "expires_in": 3599, "token_type": "Bearer"}` |

`validate_only: true` answers `projects/{projectId}/messages/fake_message_id`, which is the literal
id the real API returns for a dry run, and stores nothing.

The token endpoint returns `Capture(..., scenarios: false)`: it mirrors Google's OAuth server, not
FCM, and must not spend the one-shot toggle meant for the send that follows it. Its errors are
OAuth shaped: `{"error": "invalid_request" | "unsupported_grant_type", "error_description"}`.

## Send request

```json
{
  "message": {
    "token": "...",
    "notification": {"title": "...", "body": "...", "image": "https://..."},
    "data": {"key": "string values only"},
    "android": {"priority": "HIGH", "collapse_key": "...", "ttl": "3600s"},
    "apns": {"headers": {"apns-priority": "10"}, "payload": {"aps": {...}}, "fcm_options": {"image": "..."}}
  },
  "validate_only": false
}
```

- Exactly one target: `token`, `topic`, `condition`, or `fid` (the newer Firebase Installation id).
  None is `Recipient of the message is not set.`; two is the oneof error naming the second.
- `topic` is without the `/topics/` prefix. Older clients still send it; we strip it.
- `data` (and `android.data`, `webpush.data`) is a map of string to string. A number is a 400
  naming the index, which is the mistake this catches most often; a list is the proto parser's
  "not repeating" error. Keys in `message.data` may not be `from`, `notification`, `message_type` or
  start with `google.` or `gcm.`; that one carries an FcmError plus a BadRequest violation naming
  the key. Google documents the rule but not the wording, so the message is ours.
- **Unknown fields are refused**, as Google's JSON parser does before FCM sees the body:
  `Invalid JSON payload received. Unknown name "sound" at 'message.notification': Cannot find field.`
  with a `google.rpc.BadRequest` detail and no FcmError. This is what catches a legacy payload
  (`notification.sound`, `click_action`, top-level `priority` or `to`). Checked against the v1
  schema for the request, `message`, `notification`, `android` with its notification, light
  settings and fcm_options, and the `fcm_options` of `webpush`, `apns` and the message. Free-form
  objects (`apns.payload`, `webpush.notification`, the headers maps) are not checked. Names are
  accepted in snake_case and lowerCamelCase, as proto JSON allows.

## Stored message

One message per request. `to` is the token or fid, `topic:<name>` or `condition:<expr>`; `from` is
the project id. The meta is resolved for an iPhone (`Push\Notification`): `apns.payload.aps.alert`
overrides `notification.title/body` key by key, a string alert replaces the body only,
`apns.fcm_options.image` overrides `notification.image`, and the `apns-*` headers in `apns.headers`
win over their Android counterparts (`priority`, `collapse_key`). Without a top-level
`notification` with text, `android.notification` and then `webpush.notification` are what is
shown: a phone does show those, so storing it as silent would be wrong. `android.ttl` is kept as
`meta.ttl`, a duration, and never as `expiration`, which is the APNs epoch timestamp.

`payloadSize` is what APNs hands the iPhone: the `data` keys at the top, `notification` as
`aps.alert`, and `apns.payload` laid over both. The `android` and `webpush` blocks never reach it.

## Errors

The `google.rpc.Status` envelope:

```json
{"error": {"code": 404, "message": "Requested entity was not found.", "status": "NOT_FOUND",
  "details": [{"@type": "type.googleapis.com/google.firebase.fcm.v1.FcmError", "errorCode": "UNREGISTERED"}]}}
```

| Scenario | Status | `status` | `errorCode` |
|---|---|---|---|
| InvalidNumber | 404 | `NOT_FOUND` | `UNREGISTERED` (the token is no longer valid) |
| Unauthorized | 401 | `UNAUTHENTICATED` | none |
| RateLimited | 429 | `RESOURCE_EXHAUSTED` | `QUOTA_EXCEEDED`, with `Retry-After: 60` |
| ServerError | 500 | `INTERNAL` | `INTERNAL` |

A magic number works as a token: FCM tokens are opaque strings, so `+31600000001` is accepted as
one and triggers the scenario.

## References

- https://firebase.google.com/docs/reference/fcm/rest/v1/projects.messages
- https://firebase.google.com/docs/reference/fcm/rest/v1/projects.messages/send
- https://firebase.google.com/docs/reference/fcm/rest/v1/ErrorCode
- https://github.com/kreait/firebase-php/blob/7.x/src/Firebase/Messaging/RequestFactory.php
- https://github.com/googleapis/google-auth-library-php/blob/main/src/OAuth2.php
