# msgpit

A local catcher for outgoing SMS and push messages. Mailpit, but for message provider APIs.

Your app keeps calling the provider SDK exactly as it does in production. Only the base URL
differs per environment: point it at msgpit and nothing is ever delivered. The request is stored,
a realistic provider response comes back, and everything shows up in a web UI.

![The msgpit UI](docs/screenshot.png)

## What it gives you

- Every captured message with its raw request, headers masked.
- Segment and encoding analysis per SMS: GSM-7 or UCS-2, how many segments, and which character
  forced UCS-2. That last one is usually the reason a message costs four times what you expected.
- Delivery reports on demand. Mark a message delivered or failed and msgpit calls your webhook
  the way the provider would, then shows the response.
- Forced failures, either through a magic recipient number or a one-shot toggle in the UI.
- **Email too.** msgpit speaks SMTP on 1025, so a project has one inbox for everything it sends
  rather than a mail catcher beside a message catcher. Html is previewed as the recipient sees it,
  inline images and all, with attachments to download.
- Html is checked against what email clients actually support, links are checked on request, and
  mail is scored with SpamAssassin when you point msgpit at one.
- **Push too.** FCM and APNs requests are caught and shown on an iPhone lock screen, the way the
  recipient would see them, with the payload size against the 4 KB limit.
- **Webhooks too.** Anything sent to `/hook/<name>` is stored and shown, with a configurable answer,
  forwarding to your app, a signature check and a curl command to send it again. Like
  webhook.site, but local.
- New messages appear instantly over SSE, no refresh. The unread count is in the tab title, and
  over https a desktop notification can announce one while you are working elsewhere.

## Running it

As a Docksal service, add to `.docksal/docksal.yml`:

```yaml
services:
  msgpit:
    hostname: msgpit
    image: ${MSGPIT_IMAGE:-ghcr.io/axilium/msgpit:1}
    volumes:
      - msgpit_data:/data
    labels:
      - io.docksal.virtual-host=msgpit.${VIRTUAL_HOST},msgpit.${VIRTUAL_HOST}.*
      - io.docksal.virtual-port=8080
      - io.docksal.cert-name=${VIRTUAL_HOST_CERT_NAME:-none}
    environment:
      - MSGPIT_SPRYNG_DLR_URL=http://web/sms-status.php
    healthcheck:
      interval: ${DOCKSAL_CONTAINER_HEALTHCHECK_INTERVAL:-10s}

volumes:
  msgpit_data:
```

Or plain Docker:

```bash
docker run -p 8080:8080 -v msgpit_data:/data ghcr.io/axilium/msgpit:1
```

The UI is on port 8080. Other containers reach the API at `http://msgpit:8080`.

Pin the major tag (`:1`). Breaking changes to routes or the `/api` contract get a major bump. To
try a development build in one project, set `MSGPIT_IMAGE=ghcr.io/axilium/msgpit:dev` in
`.docksal/docksal-local.env`.

## Documentation

The reference documentation lives in [`docs/`](docs/) and is served inside the application under
**Reference** in the top bar, so it is there while you are testing. One directory per channel:

- General: [Why msgpit exists](docs/01-general/01-why.md), [Getting started](docs/01-general/02-getting-started.md),
  [Connecting your app](docs/01-general/03-connecting.md),
  [Failure scenarios](docs/01-general/04-scenarios.md), [HTTP API](docs/01-general/05-api.md)
- SMS: [Providers](docs/02-sms/01-providers.md), [Encoding and segments](docs/02-sms/02-segments.md)
- Email: [Email](docs/03-email/01-email.md), [Mail deliverability](docs/03-email/02-deliverability.md)
- Push: [Push](docs/04-push/01-push.md), [Providers](docs/04-push/02-providers.md)
- Webhooks: [Webhooks](docs/05-webhooks/01-webhooks.md)

## Providers

| Provider | Channel | Base URL |
|---|---|---|
| Spryng (API v2) | SMS | `http://msgpit:8080/spryng/v2` |
| MessageBird (REST API) | SMS | `http://msgpit:8080/messagebird` |
| Firebase Cloud Messaging (HTTP v1) | Push | `http://msgpit:8080/fcm` |
| Apple Push Notification service | Push | `http://msgpit:8080/apns` |

What each one emulates, and what its SDK needs to accept a different base URL, is in
[SMS providers](docs/02-sms/01-providers.md) and [Push providers](docs/04-push/02-providers.md).

## HTTP API

The `/api` routes drive the UI and are meant for integration tests in consuming projects: assert
a message was sent, then clear.

| Route | Purpose |
|---|---|
| `GET /api/messages?provider=&channel=&to=&q=&since=` | List messages, newest first; `q` searches headers and bodies |
| `GET /api/messages/{id}` | One message with its raw request and delivery reports |
| `DELETE /api/messages` | Clear all, or `{"ids":[...]}` only those |
| `POST /api/messages/read` | Mark all read, or `{"ids":[...]}` only those |
| `POST /api/messages/import` | Import a raw `.eml` (body is the file) |
| `POST /api/messages/{id}/authentication` | Rebuild the report with the SPF, DKIM, DMARC, rDNS and blocklist checks |
| `POST /api/messages/{id}/dlr` | `{"status":"delivered"}` sends a delivery report |
| `POST /api/messages/{id}/forward` | Forward a captured webhook to its hook's forward url again |
| `GET /api/messages/{id}/body` | Download the body of a captured webhook as it arrived |
| `GET /api/hooks`, `GET/PUT/DELETE /api/hooks/{name}` | Webhook settings: answer, forwarding, signature |
| `POST /api/scenario` | `{"scenario":"ServerError"}` fails the next provider request |
| `GET /api/providers` | Enabled providers and their capabilities |
| `GET /api/stream` | SSE stream of new messages and status changes |
| `GET /healthz` | Health check |

Example, asserting from a test:

```bash
curl -s http://msgpit:8080/api/messages?to=%2B31612345678 | jq '.messages[0].body'
curl -s -X DELETE http://msgpit:8080/api/messages
```

## Forcing failures

Two ways, both provider-agnostic.

**Magic recipients.** Send to `+31600000001` and up and the provider's own error response comes
back instead. The current list is in the app under Reference, and at `GET /api/scenarios`.

**One-shot toggle.** Pick a scenario on the Settings page, or `POST /api/scenario`. The next provider
request fails and the toggle clears itself.

Nothing is stored when a scenario fires: as far as your app is concerned the request never landed.
See [Failure scenarios](docs/01-general/04-scenarios.md).

## Configuration

| Variable | Default | |
|---|---|---|
| `MSGPIT_DB` | `/data/msgpit.sqlite` | SQLite path |
| `MSGPIT_PROVIDERS` | all | Comma-separated provider ids to enable |
| `MSGPIT_MAX_MESSAGES` | `1000` | Older messages are pruned beyond this |
| `MSGPIT_<PROVIDER>_DLR_URL` | - | Delivery-report callback, e.g. `http://web/sms-status.php` |
| `MSGPIT_<PROVIDER>_DLR_HEADER` | - | Header name to authenticate that callback |
| `MSGPIT_<PROVIDER>_DLR_SECRET` | - | Its value. Set both or neither |
| `MSGPIT_HOOK_<NAME>_FORWARD` | - | Forward url for a webhook, e.g. `http://web/webhooks/mollie` |

Data lives in SQLite at `MSGPIT_DB`. Losing it on a container reset is fine and expected.

## Development

This repo is itself a Docksal project. There is no web container: msgpit serves itself on 8080
and carries the vhost label.

```bash
fin up                  # UI at http://msgpit.docksal.site
fin exec composer install
fin exec composer test  # PHPUnit, the Markdown renderer, and the release versioning
fin exec composer stan  # PHPStan, level max
```

## Releasing

Every push to `main` publishes a release. The version comes from the conventional commits since
the last tag: a breaking change bumps major, a `feat:` bumps minor, anything else bumps patch. The
workflow tags the commit, creates the GitHub release and pushes `X.Y.Z`, `X.Y`, `X` and `latest`
to `ghcr.io/axilium/msgpit` for amd64 and arm64.

Pushes to `dev` publish `:dev` and `:dev-<sha>` without tagging or releasing anything, so a
project can try a build before it lands.

There is nothing to bump by hand. `.github/next-version.sh` decides the number and is covered by
`tests/Shell/next-version.test.sh`.

The source is mounted over `/app`, so changes are live without rebuilding. Composer is dev
tooling only: the runtime registers its own autoloader and needs no `vendor/`.

Send something by hand:

```bash
curl -X POST http://msgpit.docksal.site/spryng/v2/messages \
  -H 'X-Api-Key: anything' -H 'Content-Type: application/json' \
  -d '{"accountReference":"SPNL0000000","channel":"SMS","from":"Acme",
       "body":{"text":"Hello 👋"},"recipients":[{"msisdn":"+31612345678"}]}'
```

## Adding a provider

1. `src/Provider/<Name>/<Name>Provider.php` implementing `Provider`, plus a `CLAUDE.md` next to it
   documenting the API.
2. Implement only the endpoints your apps call. Mirror the real path, status codes and body shapes.
3. Add fixtures in `tests/fixtures/<id>/<case>/`.
4. Register the class in `providers.php`.
5. Run `fin exec composer test`. The contract test picks the provider up automatically.

Core never references a concrete provider, so adding one needs no core changes.
