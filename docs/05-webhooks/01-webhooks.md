# Webhooks

msgpit takes in webhooks as well: any request to `/hook/<name>` is stored and shown like a
message, whatever the method, the path after the name or the body. Use it for the webhooks your
application sends out (to a customer, to Slack, to Zapier), and for the ones a service sends in
(Mollie, Stripe, GitHub) when they reach your machine through a tunnel.

## Pointing something at it

There is nothing to create first. Pick a name and use it:

```
http://msgpit:8080/hook/slack
http://msgpit:8080/hook/mollie/payments/updated?source=test
```

The name is letters, digits, `-` and `_`, and groups the requests in the sidebar. Everything after
it is kept as the path, and the query string is kept as written.

Every request is stored with its method, path, query, headers, body and the address it came from:
the first address in `X-Forwarded-For` when a proxy put one there, as the Docksal proxy does.
Form posts are split into their fields, and files in a multipart upload can be downloaded again.
A binary body is not shown; the request offers it as a download instead, and so does
`GET /api/messages/{id}/body`.
Secrets are masked in what is stored, the same as for providers: `Authorization`, `Cookie` and the
usual API key headers.

## What msgpit answers

By default `200` with `{}` as `application/json`. Each hook has its own settings, on the
**Settings** page under **Webhooks**. **+ New hook** sets one up before anything has arrived, and
the detail of a request links straight to the settings of its hook:

| Setting | |
|---|---|
| Status | Any code from 100 to 599 |
| Content type and body | What the sender receives |
| Delay | Up to 30 seconds before answering, to see how a sender handles a slow endpoint |
| CORS | Adds the headers a browser needs and answers preflight requests without storing them |

A test can ask for a failure without touching the settings, through the query:

```
http://msgpit:8080/hook/slack?msgpit-status=503&msgpit-delay=5
```

Both parameters are left out of what is stored and forwarded, so the request, the curl command and
**Send again** show what your application receives.

## Forwarding to your application

A hook with a forward url sends every request on to your application: same method, headers and
body, with the path after the hook name added to the url's path, before any query it has: a hook
forwarding to `http://web/index.php?q=hooks` sends `/hook/name/paid?id=1` on to
`http://web/index.php/paid?q=hooks&id=1`. msgpit adds the address it received the request from to
`X-Forwarded-For`, after any addresses already there, and sets `X-Forwarded-Host`. Set the url in the hook's settings, or in the
environment:

```
MSGPIT_HOOK_MOLLIE_FORWARD=http://web/webhooks/mollie
```

The name is uppercased and `-` becomes `_`. A url in the settings wins over the environment.
That makes hook names that differ only in case, or in `-` against `_`, share one variable:
`Slack` and `slack` both read `MSGPIT_HOOK_SLACK_FORWARD`, and `a-b` and `a_b` both read
`MSGPIT_HOOK_A_B_FORWARD`. Their settings and requests stay separate.
In Docksal the variable has to be listed under the msgpit service's `environment` to reach the
container; the **Webhooks** tab of the Settings page shows whether it did.

The sender always gets msgpit's answer, not your application's, and gets it before the forward
starts. That keeps a slow application from making the sender time out, and lets you make a sender
retry by setting a failure status while your application keeps answering normally.

The result is kept with the request: the url, the status your application answered and its body.
A `2xx` marks the request delivered, anything else or no answer at all marks it failed. Redirects
are reported, not followed.

**Send again** forwards a stored request once more. It can only send what was stored, so masked
headers are left out, and msgpit says which. A request that only works with its `Authorization`
header needs that header added by hand, for instance through **Copy as curl**.

## Through a tunnel

For a service on the internet to reach msgpit, something has to carry its requests into your
development network, such as `cloudflared` or `ngrok` pointed at msgpit's port 8080. Give the
service the tunnel's address with the hook path, and set the hook to forward to your application.
msgpit then shows every attempt the service makes, retries included, and what your application
made of it.

## Signature check

Most services sign their webhooks with an HMAC over the body. Give a hook the header, the
algorithm, the encoding and the secret, and every request shows whether its signature matches:

| Service | Header | Algorithm | Encoding | Prefix |
|---|---|---|---|---|
| GitHub | `X-Hub-Signature-256` | sha256 | hex | `sha256=` |
| Shopify | `X-Shopify-Hmac-Sha256` | sha256 | base64 | none |

The check runs when a request is opened, with the settings as they are then. A secret entered
after the request arrived still checks it, and the expected value is shown next to the received
one when they differ.

Schemes that sign more than the body, such as Stripe's timestamped signature, are not supported.

## Searching

The search field finds text anywhere in a request: the path, a header, the body. Through the API
that is `GET /api/messages?q=ORD-778`.

## From a test

```bash
curl -s 'http://msgpit:8080/api/messages?channel=webhook&to=slack' | jq '.messages[0].meta'
```

`to` is the hook name, and `meta` holds the method, path, query, content type, size and the status
msgpit answered with. The full request is in `GET /api/messages/{id}`.
