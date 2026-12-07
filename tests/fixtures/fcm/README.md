# FCM fixtures

Cases are taken from the official documentation:

- https://firebase.google.com/docs/reference/fcm/rest/v1/projects.messages - the `Message` object, targets, `ApnsConfig`, `AndroidConfig`, every field name used for the unknown-field cases, and the reserved data keys
- https://firebase.google.com/docs/reference/fcm/rest/v1/projects.messages/send - request and response of `messages:send`, `validate_only`
- https://firebase.google.com/docs/reference/fcm/rest/v1/ErrorCode - error codes and their HTTP status
- https://developers.google.com/identity/protocols/oauth2/service-account#httprest - the token request a service account makes

and from the SDK that sends them:

- https://github.com/kreait/firebase-php/blob/7.x/src/Firebase/Messaging/RequestFactory.php
- https://github.com/googleapis/google-auth-library-php/blob/main/src/OAuth2.php

Message names differ per run, so they are matched with `@match:` and a regular expression.
