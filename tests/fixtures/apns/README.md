# APNs fixtures

Cases are taken from Apple's documentation:

- https://developer.apple.com/documentation/usernotifications/sending-notification-requests-to-apns - path, headers, push types, payload limits
- https://developer.apple.com/documentation/usernotifications/handling-notification-responses-from-apns - status codes and reason strings
- https://developer.apple.com/documentation/usernotifications/generating-a-remote-notification - the `aps` dictionary

Generated `apns-id` values are matched with `@uuid`; response headers are asserted under `headers`
in `expected-response.json`. Bodies given as a string are sent byte for byte, which is what the
payload size cases need.
