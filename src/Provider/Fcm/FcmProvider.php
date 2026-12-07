<?php

declare(strict_types=1);

namespace Msgpit\Provider\Fcm;

use Msgpit\Core\AdvertisesEndpoints;
use Msgpit\Core\Capture;
use Msgpit\Core\Channel;
use Msgpit\Core\Message;
use Msgpit\Core\Provider;
use Msgpit\Core\Route;
use Msgpit\Core\Scenario;
use Msgpit\Core\SupportsErrorScenarios;
use Msgpit\Core\Uuid;
use Msgpit\Http\Request;
use Msgpit\Http\Response;
use Msgpit\Push\Alert;
use Msgpit\Push\Notification;

/**
 * Firebase Cloud Messaging HTTP v1, plus the Google OAuth token endpoint an SDK calls before it.
 * Errors use the google.rpc.Status envelope, with an FcmError detail carrying the FCM error code.
 */
final class FcmProvider implements Provider, SupportsErrorScenarios, AdvertisesEndpoints
{
    private const TARGETS = ['token', 'topic', 'condition', 'fid'];

    private const JWT_BEARER = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    /** The v1 schema per object, so a field from the legacy API is refused as Google refuses it. */
    private const FIELDS = [
        '' => ['message', 'validate_only'],
        'message' => [
            'name', 'data', 'notification', 'android', 'webpush', 'apns', 'fcm_options', 'android_v2',
            'token', 'topic', 'condition', 'fid',
        ],
        'message.notification' => ['title', 'body', 'image'],
        'message.android' => [
            'collapse_key', 'priority', 'ttl', 'restricted_package_name', 'data', 'notification', 'fcm_options',
            'direct_boot_ok', 'bandwidth_constrained_ok', 'restricted_satellite_ok',
        ],
        'message.android.notification' => [
            'title', 'body', 'icon', 'color', 'sound', 'tag', 'click_action', 'body_loc_key', 'body_loc_args',
            'title_loc_key', 'title_loc_args', 'channel_id', 'ticker', 'sticky', 'event_time', 'local_only',
            'notification_priority', 'default_sound', 'default_vibrate_timings', 'default_light_settings',
            'vibrate_timings', 'visibility', 'notification_count', 'light_settings', 'image', 'proxy',
        ],
        'message.android.notification.light_settings' => ['color', 'light_on_duration', 'light_off_duration'],
        'message.android.notification.light_settings.color' => ['red', 'green', 'blue', 'alpha'],
        'message.android.fcm_options' => ['analytics_label'],
        'message.webpush' => ['headers', 'data', 'notification', 'fcm_options'],
        'message.webpush.fcm_options' => ['link', 'analytics_label'],
        'message.apns' => ['headers', 'payload', 'fcm_options', 'live_activity_token'],
        'message.apns.fcm_options' => ['analytics_label', 'image'],
        'message.fcm_options' => ['analytics_label'],
    ];

    /** Keys FCM uses itself; a data key may not be one of them or start with a reserved prefix. */
    private const RESERVED_KEYS = ['from', 'notification', 'message_type'];

    private const RESERVED_PREFIXES = ['google.', 'gcm.'];

    public function id(): string
    {
        return 'fcm';
    }

    public function channels(): array
    {
        return [Channel::Push];
    }

    public function routes(): array
    {
        return [
            new Route('POST', '/v1/projects/{projectId}/messages:send', $this->send(...)),
            new Route('POST', '/token', $this->token(...)),
        ];
    }

    public function endpoints(): array
    {
        return ['tokenUrl' => '/token'];
    }

    /** @param array<string, string> $params */
    private function send(Request $request, array $params): Capture
    {
        if (!self::hasBearer($request)) {
            return new Capture([], self::error(
                401,
                'UNAUTHENTICATED',
                'Request is missing required authentication credential. Expected OAuth 2 access token, login cookie or other valid authentication credential. See https://developers.google.com/identity/sign-in/web/devconsole-project.',
            ));
        }

        $payload = $request->json();
        $unknown = self::unknownField($payload, '');

        if ($unknown !== null) {
            return new Capture([], $unknown);
        }

        $message = $payload['message'] ?? null;

        if (!is_array($message)) {
            return new Capture([], self::invalidArgument('Request contains an invalid argument.'));
        }

        /** @var array<string, mixed> $message */
        $error = self::validate($message);

        if ($error !== null) {
            return new Capture([], $error);
        }

        $projectId = $params['projectId'];

        // A dry run answers with this literal id and delivers nothing, so nothing is stored either.
        if (($payload['validate_only'] ?? false) === true) {
            return new Capture([], Response::json(['name' => "projects/{$projectId}/messages/fake_message_id"]));
        }

        $name = "projects/{$projectId}/messages/" . self::messageId();
        $notification = self::notification($projectId, $message);

        $stored = Message::create(
            batchId: Uuid::v4(),
            provider: $this->id(),
            channel: Channel::Push,
            to: self::target($message),
            body: $notification->body(),
            from: $projectId,
            providerRef: $name,
            meta: $notification->meta(),
        );

        return new Capture([$stored], Response::json(['name' => $name]));
    }

    /**
     * oauth2.googleapis.com/token, as the Google auth library calls it for a service account. The
     * assertion is a JWT signed with the account's private key; we check it is there, not that it
     * is signed, in the same spirit as the bearer check on the send.
     *
     * @param array<string, string> $params
     */
    private function token(Request $request, array $params): Capture
    {
        parse_str($request->body, $form);
        $fields = $form !== [] && !str_starts_with(ltrim($request->body), '{') ? $form : $request->json();
        $grantType = $fields['grant_type'] ?? null;

        if (!is_string($grantType) || $grantType === '') {
            return self::tokenError('invalid_request', 'Missing required parameter: grant_type');
        }

        if ($grantType !== self::JWT_BEARER) {
            return self::tokenError('unsupported_grant_type', "Invalid grant_type: {$grantType}");
        }

        if (!is_string($fields['assertion'] ?? null) || $fields['assertion'] === '') {
            return self::tokenError('invalid_request', 'Missing required parameter: assertion');
        }

        return new Capture([], Response::json([
            'access_token' => 'ya29.msgpit-' . bin2hex(random_bytes(24)),
            'expires_in' => 3599,
            'token_type' => 'Bearer',
        ]), scenarios: false);
    }

    private static function tokenError(string $error, string $description): Capture
    {
        return new Capture([], Response::json(['error' => $error, 'error_description' => $description], 400), scenarios: false);
    }

    private static function hasBearer(Request $request): bool
    {
        return preg_match('/^Bearer\s+\S+/i', $request->header('Authorization') ?? '') === 1;
    }

    /** @param array<string, mixed> $message */
    private static function validate(array $message): ?Response
    {
        $targets = array_values(array_filter(self::TARGETS, static fn (string $key): bool => isset($message[$key])));

        if ($targets === []) {
            return self::invalidArgument('Recipient of the message is not set.');
        }

        // The API names the second field it read, after the one it already took.
        if (count($targets) > 1) {
            return self::invalidArgument(
                "Invalid value at 'message' (oneof), oneof field 'target' is already set. Cannot set '{$targets[1]}'",
            );
        }

        if (!is_string($message[$targets[0]]) || trim($message[$targets[0]]) === '') {
            return self::invalidArgument("Invalid value at 'message.{$targets[0]}' (TYPE_STRING)");
        }

        $maps = [
            'message.data' => $message['data'] ?? null,
            'message.android.data' => self::map($message['android'] ?? null)['data'] ?? null,
            'message.webpush.data' => self::map($message['webpush'] ?? null)['data'] ?? null,
        ];

        foreach ($maps as $field => $data) {
            $error = self::dataError($field, $data);

            if ($error !== null) {
                return $error;
            }
        }

        foreach (array_keys(self::map($message['data'] ?? null)) as $index => $key) {
            $key = (string) $key;
            $prefixed = array_filter(self::RESERVED_PREFIXES, static fn (string $prefix): bool => str_starts_with($key, $prefix));

            if (in_array($key, self::RESERVED_KEYS, true) || $prefixed !== []) {
                return self::invalidArgument('Request contains an invalid argument.', "message.data[{$index}].key", "Invalid data key: {$key}");
            }
        }

        return null;
    }

    /**
     * Google parses the body against the schema before FCM sees it, so an unknown name is refused with
     * a BadRequest violation and no FcmError. Fields may be sent snake_case or lowerCamelCase.
     */
    private static function unknownField(mixed $node, string $path): ?Response
    {
        if (!is_array($node) || !isset(self::FIELDS[$path])) {
            return null;
        }

        foreach ($node as $key => $value) {
            $field = strtolower((string) preg_replace('/[A-Z]/', '_$0', (string) $key));

            if (!in_array($field, self::FIELDS[$path], true)) {
                $at = $path === '' ? '' : " at '{$path}'";

                return self::badPayload($path, "Invalid JSON payload received. Unknown name \"{$key}\"{$at}: Cannot find field.");
            }

            $error = self::unknownField($value, ltrim("{$path}.{$field}", '.'));

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /** A data map is string to string; the classic mistake is a number or a nested object in it. */
    private static function dataError(string $field, mixed $data): ?Response
    {
        if ($data === null) {
            return null;
        }

        if (!is_array($data)) {
            return self::badPayload($field, "Invalid value at '{$field}' (type.googleapis.com/google.firebase.fcm.v1.Message.DataEntry)");
        }

        if ($data !== [] && array_is_list($data)) {
            $parent = substr($field, 0, (int) strrpos($field, '.'));

            return self::badPayload($parent, "Invalid JSON payload received. Unknown name \"data\" at '{$parent}': Proto field is not repeating, cannot start list.");
        }

        $index = 0;

        foreach ($data as $value) {
            if (!is_string($value)) {
                $shown = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';

                return self::badPayload("{$field}[{$index}].value", "Invalid value at '{$field}[{$index}].value' (TYPE_STRING), {$shown}");
            }

            $index++;
        }

        return null;
    }

    /** @param array<string, mixed> $message */
    private static function target(array $message): string
    {
        foreach (['token', 'fid'] as $key) {
            if (is_string($message[$key] ?? null)) {
                return $message[$key];
            }
        }

        if (is_string($message['topic'] ?? null)) {
            // Older clients still send the /topics/ prefix the legacy API wanted.
            return 'topic:' . preg_replace('#^/topics/#', '', $message['topic']);
        }

        return 'condition:' . (is_string($message['condition'] ?? null) ? $message['condition'] : '');
    }

    /**
     * Resolved for an iPhone: what the apns block says wins over the cross-platform notification,
     * because that is the payload FCM hands to APNs.
     *
     * @param array<string, mixed> $message
     */
    private static function notification(string $projectId, array $message): Notification
    {
        $common = self::map($message['notification'] ?? null);
        $apns = self::map($message['apns'] ?? null);
        $apnsHeaders = self::map($apns['headers'] ?? null);
        $apnsPayload = self::map($apns['payload'] ?? null);
        $aps = self::map($apnsPayload['aps'] ?? null);
        $android = self::map($message['android'] ?? null);
        $fcmOptions = self::map($apns['fcm_options'] ?? $apns['fcmOptions'] ?? null);
        $data = self::map($message['data'] ?? null);

        // Without a shared notification a platform block is what the phone shows; prefer the native one.
        $visible = $common;

        $platforms = [
            self::map($android['notification'] ?? null),
            self::map(self::map($message['webpush'] ?? null)['notification'] ?? null),
        ];

        foreach ($platforms as $candidate) {
            if (self::hasText($visible) || !self::hasText($candidate)) {
                continue;
            }

            $visible = $candidate;
        }

        $alert = (new Alert(self::string($visible['title'] ?? null), null, self::string($visible['body'] ?? null)))
            ->override($aps['alert'] ?? null);

        return new Notification(
            app: $projectId,
            alert: $alert,
            aps: $aps,
            data: $data,
            payloadSize: self::deliveredSize($common, $data, $apnsPayload),
            image: self::string($fcmOptions['image'] ?? null) ?? self::string($visible['image'] ?? null),
            priority: self::string($apnsHeaders['apns-priority'] ?? null) ?? self::string($android['priority'] ?? null),
            pushType: self::string($apnsHeaders['apns-push-type'] ?? null),
            collapseKey: self::string($apnsHeaders['apns-collapse-id'] ?? null) ?? self::string($android['collapse_key'] ?? $android['collapseKey'] ?? null),
            expiration: self::string($apnsHeaders['apns-expiration'] ?? null),
            ttl: self::string($android['ttl'] ?? null),
        );
    }

    /** @param array<string, mixed> $notification */
    private static function hasText(array $notification): bool
    {
        return self::string($notification['title'] ?? null) !== null || self::string($notification['body'] ?? null) !== null;
    }

    /**
     * The payload APNs hands the iPhone: data keys at the top, the shared notification as aps.alert,
     * and the apns payload laid over both. Android and webpush blocks never reach it.
     *
     * @param array<string, mixed> $common
     * @param array<string, mixed> $data
     * @param array<string, mixed> $apnsPayload
     */
    private static function deliveredSize(array $common, array $data, array $apnsPayload): int
    {
        $alert = array_filter([
            'title' => self::string($common['title'] ?? null),
            'body' => self::string($common['body'] ?? null),
        ], static fn (?string $value): bool => $value !== null);
        $delivered = array_replace_recursive($alert === [] ? [] : ['aps' => ['alert' => $alert]], $data, $apnsPayload);

        return strlen(json_encode($delivered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function string(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Shaped like the real ones: 0:<microseconds>%<16 hex>. */
    private static function messageId(): string
    {
        return sprintf('0:%d%%%s', (int) (microtime(true) * 1000000), bin2hex(random_bytes(8)));
    }

    public function errorResponse(Scenario $scenario): Response
    {
        return match ($scenario) {
            Scenario::InvalidNumber => self::error(404, 'NOT_FOUND', 'Requested entity was not found.', 'UNREGISTERED'),
            Scenario::Unauthorized => self::error(
                401,
                'UNAUTHENTICATED',
                'Request had invalid authentication credentials. Expected OAuth 2 access token, login cookie or other valid authentication credential. See https://developers.google.com/identity/sign-in/web/devconsole-project.',
            ),
            Scenario::RateLimited => self::error(
                429,
                'RESOURCE_EXHAUSTED',
                'Sending limit exceeded for the message target.',
                'QUOTA_EXCEEDED',
                ['Retry-After' => '60'],
            ),
            Scenario::ServerError => self::error(500, 'INTERNAL', 'Internal error encountered.', 'INTERNAL'),
        };
    }

    private static function invalidArgument(string $message, ?string $field = null, ?string $violation = null): Response
    {
        $violations = $field === null ? [] : [['field' => $field, 'description' => $violation ?? $message]];

        return self::error(400, 'INVALID_ARGUMENT', $message, 'INVALID_ARGUMENT', violations: $violations);
    }

    /** Refused while parsing, before FCM: a BadRequest violation and no FcmError. */
    private static function badPayload(string $field, string $description): Response
    {
        $violation = $field === '' ? ['description' => $description] : ['field' => $field, 'description' => $description];

        return self::error(400, 'INVALID_ARGUMENT', $description, violations: [$violation]);
    }

    /**
     * The google.rpc.Status envelope. Authentication failures come from Google's front door rather
     * than from FCM, so they carry no FcmError detail.
     *
     * @param array<string, string> $headers
     * @param list<array<string, string>> $violations
     */
    private static function error(int $code, string $status, string $message, ?string $errorCode = null, array $headers = [], array $violations = []): Response
    {
        $error = ['code' => $code, 'message' => $message, 'status' => $status];
        $details = [];

        if ($errorCode !== null) {
            $details[] = ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $errorCode];
        }

        if ($violations !== []) {
            $details[] = ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => $violations];
        }

        if ($details !== []) {
            $error['details'] = $details;
        }

        $response = Response::json(['error' => $error], $code);

        return new Response($response->status, $response->body, $response->headers + $headers);
    }
}
