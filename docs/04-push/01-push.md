# Push

msgpit catches push notifications sent through Firebase Cloud Messaging and through Apple's push
service. Each one is stored like any other message and shown the way the recipient would see it:
on a phone's lock screen.

## Pointing your application at it

Point the push base url at msgpit, the same as for an SMS provider: `http://msgpit:8080/fcm` for
FCM and `http://msgpit:8080/apns` for APNs. The endpoints, the token request FCM makes first and
the limits of the emulation are on [Providers](#docs/push/providers).

The Firebase SDKs have Google's hosts written into them and offer no base url setting, so for FCM
the application's environment has to send those requests to msgpit. How it does that is up to
your project; msgpit only needs them to arrive.

## The Push folder

Every push lands in the **Push** folder of the sidebar, grouped by the app that sent it. A push
names its app only by id: the bundle id for APNs, the Firebase project id for FCM. msgpit turns
that into a readable name:

| App id | Shown as |
|---|---|
| `com.example.shop` | Shop |
| `com.example.shop.ios` | Shop |
| `demo-shop-prod-1a2b` | Demo Shop |

Words that describe the build rather than the app (`ios`, `prod`, `staging`, ...) are skipped, and
so is the random suffix Firebase adds to a project id. When two apps end up with the same name,
such as a production and a test project, the sidebar shows their ids instead.

## The lock screen

**Preview** shows the push on an iPhone lock screen: the app's icon and name, the title, subtitle,
body and image, and the badge on the icon. It is always an iPhone, for FCM too. A message sent
through FCM is shown as the iPhone would get it, so anything under `apns` in the payload wins over
the generic `notification`.

Not every push shows a banner, and the preview says why when it does not:

- **Data-only.** No text, no badge, no sound: the app receives it in the background and nothing
  appears on screen.
- **Badge or sound only.** No banner, but iOS sets or clears the badge, or plays the sound. The
  message list says the same, so these do not look empty.
- **Localised text.** A title or body given as a localisation key is looked up on the device, in
  the app's own strings. msgpit does not have them, so the preview shows the key.

## The facts beside it

Next to the phone is what decides how the push is delivered, as far as the payload says:

- the device token, or the topic or condition it went to
- platform, app id, push type and priority
- collapse key, expiration and time to live
- interruption level, mutable content and content available
- sound, badge, category and thread id

Only what the push actually set is listed.

**Payload size** is counted the way the phone receives it and measured against Apple's limit of
4096 bytes (5120 for a VoIP push). The meter warns when a payload gets close to the limit and says so when it is over: the real
provider rejects it. One
more data field is often what tips a payload over, so it is worth a look before it happens in
production.

The other tabs hold the rest: **Data** lists the custom keys the app receives, with JSON inside a
value laid out readably, **Payload** shows the body as sent, and **Raw** the full request.

## Naming an app

On the **Settings** page under **Push**, every app that sent a push can get a display name and an
icon. Both show in the sidebar, the message list and on the lock screen. The icon is a PNG, JPEG,
WebP or SVG image of at most 256 KB; square works best. Leave the name empty to go back to the
derived one, and **Reset** clears both. The same settings are available through
[`/api/push/apps`](#docs/general/api).

## Failure scenarios

A push can fail on demand like an SMS: send to a magic number as the device token, or arm the
one-shot toggle. Each provider answers with its own error, such as an unregistered token. See
[Failure scenarios](#docs/general/scenarios) for the numbers and how to write them as a token.

## From a test

```bash
curl -s 'http://msgpit:8080/api/messages?channel=push&to=<device token>' | jq '.messages[0].meta'
```

`to` is the device token, or `topic:<name>` for a push to a topic. `meta` holds what the preview
shows: `app`, `title`, `body`, `silent`, `data`, the payload size and limit, and every delivery
fact the push set. The full request is in `GET /api/messages/{id}`.
