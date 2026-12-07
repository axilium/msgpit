# APNs provider

Emulates the **Apple Push Notification service provider API** with token-based authentication.

- Route prefix: `apns`, so our base URL is `http://msgpit:8080/apns` (stands in for
  `https://api.push.apple.com` and `https://api.sandbox.push.apple.com`).
- Channel: `push`.
- Capabilities: `SupportsErrorScenarios`. No delivery reports: APNs has none.

## HTTP/2 and TLS

Real APNs is HTTP/2 over TLS only. msgpit runs on the PHP built-in server, which speaks HTTP/1.1
over plain http. A client that falls back (curl with `CURL_HTTP_VERSION_2_0` over http does) works;
a client that forces HTTP/2 with prior knowledge (`CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE`, many
dedicated APNs libraries) will not connect at all. That is a limit of the server, not something a
provider can fix.

**Certificate-based authentication cannot be emulated**: it happens in the TLS handshake, and
there is no TLS here. Only token-based (`authorization: bearer <jwt>`) is supported.

## Authentication

`authorization: bearer <jwt>`, checked for shape only: three base64url parts. Missing is
`403 MissingProviderToken`; anything else that is not a bearer JWT is `403 InvalidProviderToken`.

## Implemented endpoint

| Method | Path | Status |
|---|---|---|
| POST | `/3/device/{deviceToken}` | 200, empty body, `apns-id` header |

The `apns-id` header echoes the request's (lowercased) or is a fresh UUID; it becomes `providerRef`.

Request headers: `apns-topic` (required with token auth), `apns-push-type`, `apns-priority`
(`1`, `5`, `10`), `apns-expiration` (epoch seconds), `apns-collapse-id` (max 64 bytes), `apns-id`.

Checked in this order, each with Apple's own reason: `MissingProviderToken`,
`InvalidProviderToken`, `BadMessageId`, `MissingTopic`, `BadDeviceToken` (not hex),
`InvalidPushType`, `BadPriority`, `BadExpirationDate`, `BadCollapseId`, `PayloadEmpty`, then
`413 PayloadTooLarge` over 4096 bytes (5120 for `voip`), then `PayloadEmpty` again for a body that
is not a JSON dictionary. Apple's table has no reason for malformed JSON; `PayloadEmpty` is the one
that fits (no dictionary means no payload), and a 400 is better than a 200 that stores a push the
phone would never show.

Not checked: whether the push type matches the payload, and priority 10 on a background push.

A push with no alert text but a `badge` or `sound` is not silent: iOS sets the badge or plays the
sound without a banner, and the preview says so.

A success is a 200 with an empty body and **no** `Content-Type`; `Response::send()` suppresses
PHP's default `text/html` for any empty body without a type.

## Stored message

One per request. `to` is the device token; `from` and `meta.app` are the bundle id, which is the
`apns-topic` without the suffix a push type adds (`.voip`, `.complication`,
`.push-type.liveactivity`, ...), so a VoIP push lands with its app. The topic as sent is kept in
`meta.topic` when it differs. `meta.data` holds every key outside `aps`; `payloadSize` is the body
as sent, in bytes.

## Errors

`{"reason": "..."}` with `Content-Type: application/json`, and always an `apns-id` header: the
request's when it carried one, otherwise a fresh one, as APNs does. That includes scenario answers,
which never see the request and so always get a fresh id. A 410 adds `timestamp` in milliseconds
since the epoch.

| Scenario | Status | Reason |
|---|---|---|
| InvalidNumber | 410 | `Unregistered` (+ `timestamp`) |
| Unauthorized | 403 | `InvalidProviderToken` |
| RateLimited | 429 | `TooManyRequests` |
| ServerError | 500 | `InternalServerError` |

Device tokens are hex, so a magic number is sent as its digits: `/3/device/31600000001`.

## References

- https://developer.apple.com/documentation/usernotifications/sending-notification-requests-to-apns
- https://developer.apple.com/documentation/usernotifications/handling-notification-responses-from-apns
- https://developer.apple.com/documentation/usernotifications/generating-a-remote-notification
