# Connecting your app

Everything a project needs to send its messages to msgpit, per channel, in one place. **Copy page**
at the top copies it as Markdown, to hand to whoever sets up the next project. The details are on
each channel's own pages.

Production stays untouched everywhere: only the development environment points elsewhere.

## 1. Add the service

In `.docksal/docksal.yml`. The aliases make msgpit the mail catcher as well:

```yaml
services:
  msgpit:
    hostname: msgpit
    image: ${MSGPIT_IMAGE:-ghcr.io/axilium/msgpit:1}
    volumes:
      - msgpit_data:/data
    networks:
      default:
        aliases:
          - mail
          - mailpit
    labels:
      - io.docksal.virtual-host=msgpit.${VIRTUAL_HOST},msgpit.${VIRTUAL_HOST}.*
      - io.docksal.virtual-port=8080
    environment:
      - MSGPIT_SPRYNG_DLR_URL=http://web/sms-status.php
      - MSGPIT_MESSAGEBIRD_DLR_URL=http://web/sms-status.php
      - MSGPIT_HOOK_MOLLIE_FORWARD=http://web/webhooks/mollie

volumes:
  msgpit_data:
```

The `environment` lines say where delivery reports and forwarded webhooks go; leave out what you
do not use. `fin up`. The UI is at `http://msgpit.<project>.docksal.site`, the API at `http://msgpit:8080`
from every container. Remove the old mail catcher service if the project had one.

## 2. SMS

Spryng, in `.env.local` or wherever the development environment lives:

```dotenv
SPRYNG_BASE_URL=http://msgpit:8080/spryng/v2
SPRYNG_API_KEY=anything
```

MessageBird, for a client that posts to a url from the environment:

```dotenv
SMS_GATEWAY=http://msgpit:8080/messagebird/messages
MESSAGEBIRD_ACCESS_KEY=anything
```

The MessageBird PHP SDK has its url in the code; give it a `Common\HttpClient` with
`http://msgpit:8080/messagebird` instead. Keys can be anything: msgpit checks the header, never the
value. Code for each client: [SMS providers](#docs/sms/providers).

## 3. Email

Nothing to change. Docksal's `cli` sends to `mail:1025`, and Symfony Mailer with `smtp://mail:1025`
or Laravel with `MAIL_HOST=mailpit` arrive as well. More: [Email](#docs/email/email).

## 4. Push

For FCM through kreait/firebase-php, add the Guzzle handler from [Push](#docs/push/push) where the
Firebase `Factory` is built, and set:

```dotenv
MSGPIT_URL=http://msgpit:8080
```

Use a service account file with a key you generated yourself; msgpit never checks the signature.
Without `MSGPIT_URL` the handler is not installed and production behaves as before.

## 5. Webhooks

Webhooks your application sends: point the url at a hook, any name, no setup:

```dotenv
SLACK_WEBHOOK_URL=http://msgpit:8080/hook/slack
```

Webhooks a service sends to you reach msgpit through a tunnel to port 8080; set the hook to forward
to your application with `MSGPIT_HOOK_<NAME>_FORWARD` (see step 1) or on the Settings page. More:
[Webhooks](#docs/webhooks/webhooks).

## 6. Check it

```bash
fin exec curl -s http://msgpit:8080/healthz
```

Then send one message per channel from the application and watch it appear in the UI. The
Configuration tab in Settings shows which `MSGPIT_` variables reached the container.
