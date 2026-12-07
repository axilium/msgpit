# Providers

The push services msgpit emulates. Like the SMS providers, each lives under its own route prefix
and mirrors the real API, so only the host part of the base url changes. What the captured pushes
look like is on the Push page.

## Firebase Cloud Messaging (FCM)

We emulate the **HTTP v1 API**, the only one Google still runs. The legacy API and the batch
endpoint are gone at Google and are not emulated.

**Base URL**

```
http://msgpit:8080/fcm
```

That replaces `https://fcm.googleapis.com`, so the send endpoint is
`http://msgpit:8080/fcm/v1/projects/{projectId}/messages:send`.

**Token URL**

```
http://msgpit:8080/fcm/token
```

That replaces `https://oauth2.googleapis.com/token`, where a service account trades its signed JWT
for an access token before the first send. msgpit answers with a made-up token valid for an hour.
It checks that a `grant_type` of `urn:ietf:params:oauth:grant-type:jwt-bearer` and an `assertion`
are there, never the signature, so any service account file will do. `GET /api/providers` lists it
as `tokenUrl`.

**Reaching it.** The Firebase SDKs have the googleapis hosts written into them and offer no base
URL setting, so production code cannot simply be pointed elsewhere. Getting those two requests to
msgpit is up to your application's environment; msgpit only needs them to arrive at the paths
above.

**Authentication** is `Authorization: Bearer <access token>`. A missing token gets the same 401
Google sends.

**Implemented endpoints**

| Method | Path | Status |
|---|---|---|
| POST | `/v1/projects/{projectId}/messages:send` | 200 |
| POST | `/token` | 200 |

**What gets stored.** One message per send, with the device token as recipient, or `topic:<name>`
and `condition:<expression>` for the other two targets. The sender is the project id. A message
names exactly one target; none or two gets FCM's own 400.

The title and body shown are what an iPhone would display: anything under
`apns.payload.aps.alert` overrides `notification`, and `apns.fcm_options.image` overrides the
image. Without a top-level `notification`, the one under `android` or `webpush` is shown instead.
A message with no text, badge or sound is marked silent, like a data-only message. Values in
`data` must be strings; a number gets the 400 FCM sends, which is worth catching before production
does.

**`validate_only: true`** answers like the real dry run (`.../messages/fake_message_id`) and stores
nothing.

**Errors** use Google's envelope: `{"error": {"code", "message", "status", "details"}}`, with an
`FcmError` detail carrying the code your SDK reads. A failure scenario that rejects the recipient
comes back as `404 NOT_FOUND` with `UNREGISTERED`, which is how FCM says a token is no longer
valid. FCM tokens are free text, so a magic number can be sent as the token itself.

The token request never triggers a failure scenario: it goes to Google's login server, not to FCM,
and an armed toggle is left for the send that follows it.

## Apple Push Notification service (APNs)

We emulate the **provider API** with token-based authentication.

**Base URL**

```
http://msgpit:8080/apns
```

That replaces `https://api.push.apple.com` (and the sandbox host), so a push goes to
`http://msgpit:8080/apns/3/device/{deviceToken}`.

**HTTP/2.** The real APNs only speaks HTTP/2 over TLS; msgpit speaks HTTP/1.1 over plain http. A
client that falls back to HTTP/1.1 works. A client that insists on HTTP/2 from the first byte
("prior knowledge", which several APNs libraries use) will not connect at all.

**Authentication** is `authorization: bearer <jwt>` with `apns-topic` set to your bundle id. msgpit
checks that the token looks like a JWT and never verifies it. Certificate authentication happens
in the TLS handshake, so it cannot be emulated here.

**Implemented endpoints**

| Method | Path | Status |
|---|---|---|
| POST | `/3/device/{deviceToken}` | 200 |

Success is an empty body with the `apns-id` header: yours echoed, or a fresh one.

**What gets stored.** One message per push. The sender is the bundle id; the suffix a push type
adds to the topic (`.voip`, `.complication`, ...) is dropped so every push of one app sits
together. Keys outside `aps` show as data, and the payload size is counted against Apple's limit
of 4096 bytes (5120 for VoIP). Over the limit is a `413 PayloadTooLarge`, as in production.

**Errors** are `{"reason": "..."}` with Apple's status codes: `403 MissingProviderToken`,
`400 MissingTopic`, `400 BadDeviceToken`, `400 PayloadEmpty` and the others Apple documents for
the headers above. A failure scenario that rejects the recipient comes back as `410 Unregistered`
with a `timestamp`. Device tokens are hexadecimal, so send a magic number as its digits only:
`/3/device/31600000001`.

## Push apps

A push says which app it is for only as a bundle id or a Firebase project id. msgpit derives a
readable name from that (`com.solvidi.app` becomes Solvidi, `solvidi-prod-1a2b` too), and the
name and an icon can be set per app in the UI or through `/api/push/apps`.
