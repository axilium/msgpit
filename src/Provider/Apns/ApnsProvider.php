<?php

declare(strict_types=1);

namespace Msgpit\Provider\Apns;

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
 * Apple Push Notification service, provider API with token-based authentication. Success is a 200
 * with an empty body and the apns-id header; every error is {"reason": ...}.
 */
final class ApnsProvider implements Provider, SupportsErrorScenarios
{
    private const PUSH_TYPES = [
        'accessory', 'alert', 'background', 'complication', 'controls', 'fileprovider', 'liveactivity',
        'location', 'mdm', 'pushtotalk', 'voip', 'widgets',
    ];

    /** Push types other than alert and background address the app through a suffixed topic. */
    private const TOPIC_SUFFIXES = [
        '.voip-ptt', '.voip', '.complication', '.pushkit.fileprovider', '.location-query',
        '.push-type.liveactivity', '.push-type.widgets', '.push-type.controls', '.push-type.accessory',
    ];

    private const VOIP_LIMIT = 5120;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function id(): string
    {
        return 'apns';
    }

    public function channels(): array
    {
        return [Channel::Push];
    }

    public function routes(): array
    {
        return [
            new Route('POST', '/3/device/{deviceToken}', $this->send(...)),
        ];
    }

    /** @param array<string, string> $params */
    private function send(Request $request, array $params): Capture
    {
        $apnsId = $request->header('apns-id') ?? '';
        $error = $this->validate($request, $params['deviceToken'], $apnsId);

        if ($error !== null) {
            return new Capture([], $error);
        }

        $apnsId = $apnsId !== '' ? strtolower($apnsId) : Uuid::v4();
        $topic = (string) $request->header('apns-topic');
        $pushType = $request->header('apns-push-type');
        $limit = $pushType === 'voip' ? self::VOIP_LIMIT : Notification::PAYLOAD_LIMIT;

        if (strlen($request->body) > $limit) {
            return new Capture([], self::reason(413, 'PayloadTooLarge', $apnsId));
        }

        $payload = json_decode($request->body, true);

        // APNs needs a JSON dictionary to find aps in; anything else counts as no payload at all.
        if (!is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            return new Capture([], self::reason(400, 'PayloadEmpty', $apnsId));
        }

        /** @var array<string, mixed> $payload */
        /** @var array<string, mixed> $aps */
        $aps = is_array($payload['aps'] ?? null) ? $payload['aps'] : [];
        $app = self::bundleId($topic);

        $notification = new Notification(
            app: $app,
            alert: (new Alert())->override($aps['alert'] ?? null),
            aps: $aps,
            data: array_diff_key($payload, ['aps' => true]),
            payloadSize: strlen($request->body),
            payloadLimit: $limit,
            priority: $request->header('apns-priority'),
            pushType: $pushType,
            collapseKey: $request->header('apns-collapse-id'),
            expiration: $request->header('apns-expiration'),
            topic: $topic,
        );

        $message = Message::create(
            batchId: Uuid::v4(),
            provider: $this->id(),
            channel: Channel::Push,
            to: $params['deviceToken'],
            body: $notification->body(),
            from: $app,
            providerRef: $apnsId,
            meta: $notification->meta(),
        );

        return new Capture([$message], new Response(200, '', ['apns-id' => $apnsId]));
    }

    /** In the order APNs checks: who you are, then where it goes, then what it says. */
    private function validate(Request $request, string $deviceToken, string $apnsId): ?Response
    {
        $authorization = $request->header('Authorization') ?? '';
        $echo = $apnsId === '' ? null : $apnsId;

        if (trim($authorization) === '') {
            return self::reason(403, 'MissingProviderToken', $echo);
        }

        // A provider token is an ES256 JWT: three base64url parts. We never check the signature.
        if (preg_match('/^bearer\s+[\w-]+\.[\w-]+\.[\w-]+$/i', trim($authorization)) !== 1) {
            return self::reason(403, 'InvalidProviderToken', $echo);
        }

        if ($apnsId !== '' && preg_match(self::UUID, $apnsId) !== 1) {
            return self::reason(400, 'BadMessageId');
        }

        if (($request->header('apns-topic') ?? '') === '') {
            return self::reason(400, 'MissingTopic', $echo);
        }

        if (preg_match('/^[0-9a-f]+$/i', $deviceToken) !== 1) {
            return self::reason(400, 'BadDeviceToken', $echo);
        }

        $pushType = $request->header('apns-push-type');

        if ($pushType !== null && !in_array($pushType, self::PUSH_TYPES, true)) {
            return self::reason(400, 'InvalidPushType', $echo);
        }

        $priority = $request->header('apns-priority');

        if ($priority !== null && !in_array($priority, ['1', '5', '10'], true)) {
            return self::reason(400, 'BadPriority', $echo);
        }

        $expiration = $request->header('apns-expiration');

        if ($expiration !== null && preg_match('/^\d+$/', $expiration) !== 1) {
            return self::reason(400, 'BadExpirationDate', $echo);
        }

        if (strlen($request->header('apns-collapse-id') ?? '') > 64) {
            return self::reason(400, 'BadCollapseId', $echo);
        }

        if (trim($request->body) === '') {
            return self::reason(400, 'PayloadEmpty', $echo);
        }

        return null;
    }

    /** The bundle id without the suffix a push type adds, so a voip push lands with its app. */
    private static function bundleId(string $topic): string
    {
        foreach (self::TOPIC_SUFFIXES as $suffix) {
            if (str_ends_with($topic, $suffix) && strlen($topic) > strlen($suffix)) {
                return substr($topic, 0, -strlen($suffix));
            }
        }

        return $topic;
    }

    public function errorResponse(Scenario $scenario): Response
    {
        return match ($scenario) {
            Scenario::InvalidNumber => self::reason(410, 'Unregistered', null, (int) (microtime(true) * 1000)),
            Scenario::Unauthorized => self::reason(403, 'InvalidProviderToken'),
            Scenario::RateLimited => self::reason(429, 'TooManyRequests'),
            Scenario::ServerError => self::reason(500, 'InternalServerError'),
        };
    }

    /**
     * APNs answers every request with an apns-id: the one it was sent, or a fresh one.
     *
     * @param int|null $timestamp Milliseconds since the epoch; APNs sends it with a 410 only.
     */
    private static function reason(int $status, string $reason, ?string $apnsId = null, ?int $timestamp = null): Response
    {
        $body = ['reason' => $reason];

        if ($timestamp !== null) {
            $body['timestamp'] = $timestamp;
        }

        $headers = ['Content-Type' => 'application/json', 'apns-id' => $apnsId ?? Uuid::v4()];

        return new Response($status, json_encode($body, JSON_THROW_ON_ERROR), $headers);
    }
}
