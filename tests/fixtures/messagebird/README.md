# MessageBird fixtures

The legacy MessageBird REST API (`rest.messagebird.com`), taken from the official documentation
and the official PHP SDK:

- https://developers.messagebird.com/api/sms-messaging/ - message object, send parameters, send
  response, status report parameters, rate limits
- https://developers.messagebird.com/api/balance/ - balance object
- https://developers.messagebird.com/api/ - error object, error codes, HTTP status codes, the
  `body is required` example and the `Request not allowed (incorrect access_key)` example
- https://github.com/messagebird/php-rest-api/tree/v1.10.0/src/MessageBird - what the SDK puts on
  the wire (`Objects/Message.php`, `Common/HttpClient.php`) and how it reads errors
  (`Common/ResponseError.php`, `Resources/Base.php`)

Each case holds `request.json` (method, path, headers, body), `expected-response.json` (status and
body) and, when the request stores anything, `expected-messages.json`. A string body goes out
verbatim, which is how the form-encoded cases are written. Generated ids and timestamps are
asserted by shape only.
