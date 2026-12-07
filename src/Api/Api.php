<?php

declare(strict_types=1);

namespace Msgpit\Api;

use Msgpit\Core\AdvertisesEndpoints;
use Msgpit\Core\Channel;
use Msgpit\Core\DeliveryStatus;
use Msgpit\Core\Docs;
use Msgpit\Core\Dns;
use Msgpit\Core\Resolver;
use Msgpit\Core\DlrDispatcher;
use Msgpit\Core\LinkChecker;
use Msgpit\Core\MailCapture;
use Msgpit\Core\Message;
use Msgpit\Core\Provider;
use Msgpit\Core\ProviderRegistry;
use Msgpit\Core\RawRequest;
use Msgpit\Core\SpamAssassin;
use Msgpit\Core\SpamReport;
use Msgpit\Core\Scenario;
use Msgpit\Core\Storage;
use Msgpit\Core\SupportsDeliveryReports;
use Msgpit\Core\SupportsErrorScenarios;
use Msgpit\Hook\Curl;
use Msgpit\Hook\Receiver;
use Msgpit\Hook\Settings;
use Msgpit\Http\Request;
use Msgpit\Mail\Report\Context as ReportContext;
use Msgpit\Mail\Report\Report;
use Msgpit\Mime\HtmlCheck;
use Msgpit\Mime\Links;
use Msgpit\Mime\Parser;
use Msgpit\Push\App as PushApp;
use Msgpit\Http\Response;

/** The /api routes: the UI talks to these, and so do integration tests in consuming projects. */
final readonly class Api
{
    /** A mail client can export a message with a video attached; there has to be a ceiling. */
    private const MAX_IMPORT = 30 * 1024 * 1024;

    public function __construct(
        private Storage $storage,
        private ProviderRegistry $registry,
        private DlrDispatcher $dispatcher,
        private Docs $docs,
        private string $version = 'dev',
        private LinkChecker $linkChecker = new LinkChecker(),
        private ?MailCapture $capture = null,
        private ?Receiver $receiver = null,
    ) {}

    public function handle(Request $request): ?Response
    {
        $path = rtrim(substr($request->path, strlen('/api')), '/');

        return match (true) {
            $request->method === 'GET' && $path === '/messages' => $this->list($request),
            $request->method === 'DELETE' && $path === '/messages' => $this->clear($request),
            $request->method === 'POST' && $path === '/messages/read' => $this->markAllRead($request),
            $request->method === 'POST' && $path === '/messages/import' => $this->import($request),
            $request->method === 'GET' && $path === '/providers' => $this->providers(),
            $request->method === 'POST' && $path === '/scenario' => $this->scenario($request),
            $request->method === 'GET' && $path === '/scenarios' => $this->scenarios(),
            $request->method === 'GET' && $path === '/hooks' => $this->hooks(),
            $request->method === 'GET' && $path === '/push/apps' => $this->pushApps(),
            $request->method === 'GET' && $path === '/docs' => Response::json(['pages' => $this->docs->index()]),
            default => $this->messageRoutes($request, $path),
        };
    }

    /**
     * Takes in a .eml dropped on the UI. The body is the file as it came off disk, because a
     * mail client exports the message verbatim and re-encoding it would change what we are asked
     * to judge.
     */
    private function import(Request $request): Response
    {
        if (trim($request->body) === '') {
            return Response::json(['error' => 'An empty file is not a message.'], 400);
        }

        if (strlen($request->body) > self::MAX_IMPORT) {
            return Response::json(['error' => 'That file is larger than msgpit accepts.'], 413);
        }

        // Percent encoded by the UI: a header carries latin-1, and mail files are named in Dutch.
        $filename = rawurldecode($request->headers['x-msgpit-filename'] ?? '');
        $capture = $this->capture ?? new MailCapture($this->storage, SpamAssassin::fromEnvironment());

        $stored = $capture->import($request->body, $filename !== '' ? $filename : null);

        return Response::json(['imported' => $stored], 201);
    }

    private function messageRoutes(Request $request, string $path): ?Response
    {
        if (preg_match('#^/docs/([a-z0-9-]+/[a-z0-9-]+)$#', $path, $matches) === 1 && $request->method === 'GET') {
            $markdown = $this->docs->page($matches[1]);

            return $markdown === null
                ? Response::json(['error' => 'Page not found.'], 404)
                : Response::json(['slug' => $matches[1], 'markdown' => $markdown]);
        }

        if (preg_match('#^/hooks/(' . Receiver::NAME_PATTERN . ')$#', $path, $matches) === 1) {
            return match ($request->method) {
                'GET' => $this->hook($matches[1]),
                'PUT' => $this->saveHook($matches[1], $request),
                'DELETE' => $this->resetHook($matches[1]),
                default => null,
            };
        }

        if (preg_match('#^/push/apps/(' . PushApp::ID_PATTERN . ')$#', $path, $matches) === 1) {
            return match ($request->method) {
                'PUT' => $this->savePushApp($matches[1], $request),
                'DELETE' => $this->resetPushApp($matches[1]),
                default => null,
            };
        }

        if (preg_match('#^/messages/([^/]+)/forward$#', $path, $matches) === 1 && $request->method === 'POST') {
            return $this->forward($matches[1]);
        }

        if (preg_match('#^/messages/([^/]+)$#', $path, $matches) === 1 && $request->method === 'GET') {
            return $this->detail($matches[1]);
        }

        if (preg_match('#^/messages/([^/]+)/body$#', $path, $matches) === 1 && $request->method === 'GET') {
            return $this->requestBody($matches[1]);
        }

        if (preg_match('#^/messages/([^/]+)/dlr$#', $path, $matches) === 1 && $request->method === 'POST') {
            return $this->sendDeliveryReport($matches[1], $request);
        }

        if (preg_match('#^/messages/([^/]+)/authentication$#', $path, $matches) === 1 && $request->method === 'POST') {
            return $this->checkAuthentication($matches[1]);
        }

        if (preg_match('#^/messages/([^/]+)/links$#', $path, $matches) === 1 && $request->method === 'POST') {
            return $this->checkLinks($matches[1]);
        }

        if (preg_match('#^/messages/([^/]+)/parts/([^/]+)$#', $path, $matches) === 1 && $request->method === 'GET') {
            return $this->part($matches[1], $matches[2], $request);
        }

        if (preg_match('#^/messages/([^/]+)/read$#', $path, $matches) === 1 && $request->method === 'POST') {
            $this->storage->markRead($matches[1]);

            return Response::json(['unread' => $this->storage->unreadCount()]);
        }

        return null;
    }

    private function list(Request $request): Response
    {
        /** @var array{provider?: string, channel?: string, to?: string, q?: string, since?: string} $filters */
        $filters = array_intersect_key($request->query, array_flip(['provider', 'channel', 'to', 'q', 'since']));

        $messages = array_map(static fn (Message $message): array => $message->toArray(), $this->storage->all($filters));

        return Response::json(['messages' => $messages, 'unread' => $this->storage->unreadCount()]);
    }

    private function detail(string $id): Response
    {
        $message = $this->storage->find($id);

        if ($message === null) {
            return Response::json(['error' => 'Message not found.'], 404);
        }

        $detail = $message->toArray() + [
            'rawRequest' => $this->storage->rawRequest($id),
            'deliveryReports' => $this->storage->deliveryReports($id),
        ];

        // Mail carries its MIME parts along: the bodies to render, the images the html points at,
        // and the attachments to offer. Everything else has none.
        $parts = $this->storage->parts($id);

        if ($message->channel === Channel::Webhook) {
            $webhook = $this->webhook($message);

            // A binary body only survives JSON as substitution characters, at three times its size.
            // It is downloaded from /body instead.
            if ($webhook['binary'] === true) {
                $detail['rawRequest'] = explode("\n\n", $this->storage->rawRequest($id) ?? '', 2)[0] . "\n\n";
            }

            return Response::json($detail + ['parts' => $parts, 'webhook' => $webhook]);
        }

        if ($parts !== []) {
            $detail['parts'] = $parts;

            // Every header the sender wrote, not the handful we keep in metadata. Read back from
            // the stored message so nothing has to be duplicated at capture time, and so a
            // message stored before we cared about a header still shows it.
            $raw = $this->storage->rawRequest($id) ?? '';
            $detail['headers'] = Parser::headers(
                explode("\n\n", RawRequest::messageFrom(str_replace("\r\n", "\n", $raw)), 2)[0],
            );
            $detail['html'] = $this->body($id, $parts, 'text/html');
            $detail['text'] = $this->body($id, $parts, 'text/plain');

            // Worked out per request rather than stored: the compatibility data is updated now and
            // then, and a score from six months ago would be quietly wrong.
            if ($detail['html'] !== null) {
                $detail['htmlCheck'] = HtmlCheck::analyse($detail['html'])?->toArray();
            }

            // Listed here, but never fetched: see the link check endpoint.
            $detail['links'] = Links::find($detail['html'], $detail['text']);

            // Worked out per request as well, and for the same reason: it leans on the spam score
            // and the compatibility data, and both move underneath it.
            $detail['report'] = $this->report($message, $detail['html'], $detail['text'])->toArray();
        }

        return Response::json($detail);
    }

    /** @return array<string, mixed> */
    private function webhook(Message $message): array
    {
        $raw = RawRequest::fromText($this->storage->rawRequest($message->id) ?? '');
        $settings = $this->storage->hookSettings($message->to);
        $binary = !mb_check_encoding($raw->body, 'UTF-8');

        return [
            'headers' => $raw->headers,
            // Masked when stored, so a replay or a copied curl goes without them.
            'maskedHeaders' => array_values(array_filter(array_keys($raw->headers), RawRequest::isSecret(...))),
            'body' => $binary ? null : $raw->body,
            'binary' => $binary,
            'signature' => $settings->signature?->verify($raw->headers, $raw->body),
            'curl' => Curl::fromRaw($raw),
            'forwardUrl' => $settings->forwardUrl ?? $this->receiver()->forwardUrlFromEnvironment($message->to),
        ];
    }

    /** The body of a captured webhook byte for byte, as a download: the detail leaves a binary one out. */
    private function requestBody(string $id): Response
    {
        $message = $this->storage->find($id);

        if ($message === null || $message->channel !== Channel::Webhook) {
            return Response::json(['error' => 'Webhook not found.'], 404);
        }

        $body = RawRequest::fromText($this->storage->rawRequest($id) ?? '')->body;
        $filename = $message->to . '-' . substr($id, 0, 8) . '.bin';

        return new Response(200, $body, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) strlen($body),
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function receiver(): Receiver
    {
        return $this->receiver ?? new Receiver($this->storage);
    }

    private function hooks(): Response
    {
        $hooks = [];

        foreach ($this->storage->hooks() as $name => $requests) {
            $hooks[] = $this->hookSummary($name) + ['requests' => $requests];
        }

        return Response::json(['hooks' => $hooks]);
    }

    private function hook(string $name): Response
    {
        return Response::json($this->hookSummary($name));
    }

    /** @return array<string, mixed> */
    private function hookSummary(string $name): array
    {
        return [
            'name' => $name,
            'url' => self::baseUrl() . Receiver::PREFIX . '/' . $name,
            'settings' => $this->storage->hookSettings($name)->toArray(),
            // Shown beside the form, so a forward set in the environment is not a mystery.
            'environmentForwardUrl' => $this->receiver()->forwardUrlFromEnvironment($name),
        ];
    }

    private function saveHook(string $name, Request $request): Response
    {
        $settings = Settings::fromInput($request->json(), $this->storage->hookSettings($name));

        if (is_string($settings)) {
            return Response::json(['error' => $settings], 400);
        }

        $this->storage->saveHookSettings($name, $settings);

        return Response::json($this->hookSummary($name));
    }

    private function resetHook(string $name): Response
    {
        $this->storage->saveHookSettings($name, null);

        return Response::json($this->hookSummary($name));
    }

    private function pushApps(): Response
    {
        $apps = [];

        foreach ($this->storage->pushApps() as $id => $messages) {
            $apps[] = $this->storage->pushApp((string) $id)->toArray($messages);
        }

        return Response::json(['apps' => $apps]);
    }

    private function pushAppSummary(string $id): Response
    {
        return Response::json($this->storage->pushApp($id)->toArray($this->storage->pushApps()[$id] ?? 0));
    }

    private function savePushApp(string $id, Request $request): Response
    {
        $app = $this->storage->pushApp($id)->withInput($request->json());

        if (is_string($app)) {
            return Response::json(['error' => $app], 400);
        }

        $this->storage->savePushApp($app);

        return $this->pushAppSummary($id);
    }

    private function resetPushApp(string $id): Response
    {
        $this->storage->savePushApp(new PushApp($id));

        return $this->pushAppSummary($id);
    }

    /**
     * Sends a captured webhook to the app again. Only what was stored can go: masked headers are
     * left out rather than sent as asterisks, and the response says which.
     */
    private function forward(string $id): Response
    {
        $message = $this->storage->find($id);

        if ($message === null || $message->channel !== Channel::Webhook) {
            return Response::json(['error' => 'Webhook not found.'], 404);
        }

        $raw = RawRequest::fromText($this->storage->rawRequest($id) ?? '');
        $headers = array_filter($raw->headers, static fn (string $name): bool => !RawRequest::isSecret($name), ARRAY_FILTER_USE_KEY);
        $path = is_string($message->meta['path'] ?? null) ? $message->meta['path'] : '/';
        $query = is_string($message->meta['query'] ?? null) ? $message->meta['query'] : '';

        // A stored chain already names the sender, so `from` is only added when there was none.
        $outgoing = $this->receiver()->forward(
            $message->to, $this->storage->hookSettings($message->to), $raw->method, $path, $query, $headers, $raw->body,
            isset($headers['x-forwarded-for']) ? null : $message->from,
        );

        if ($outgoing === null) {
            return Response::json(['error' => "Hook '{$message->to}' has no forward url."], 409);
        }

        $this->dispatcher->relay($id, $outgoing);

        return Response::json([
            'omittedHeaders' => array_values(array_diff(array_keys($raw->headers), array_keys($headers))),
            'deliveryReports' => $this->storage->deliveryReports($id),
        ]);
    }

    private static function baseUrl(): string
    {
        return 'http://' . (gethostname() ?: 'msgpit') . ':8080';
    }

    private function report(Message $message, ?string $html, ?string $text, ?Resolver $dns = null): Report
    {
        /** @var array<string, mixed> $spamMeta */
        $spamMeta = is_array($message->meta['spam'] ?? null) ? $message->meta['spam'] : [];
        $raw = $this->storage->rawRequest($message->id) ?? '';

        $context = new ReportContext(
            mail: Parser::parse(RawRequest::messageFrom(str_replace("\r\n", "\n", $raw))),
            html: $html,
            text: $text,
            spam: $spamMeta === [] ? null : SpamReport::fromArray($spamMeta),
            imported: ($message->meta['imported'] ?? false) === true,
            dns: $dns,
        );

        return Report::build($context, $dns === null ? null : Report::withNetwork());
    }

    /**
     * The checks that ask DNS, on request only. Opening a message must not wait on a resolver, and
     * this is a second way out of the development network next to callbacks and the link check.
     */
    private function checkAuthentication(string $id): Response
    {
        $message = $this->storage->find($id);
        $parts = $message === null ? [] : $this->storage->parts($id);

        if ($message === null || $parts === []) {
            return Response::json(['error' => 'Message not found.'], 404);
        }

        $dns = Dns::fromEnvironment($this->storage);

        if (!$dns->enabled()) {
            return Response::json(['error' => 'DNS lookups are switched off with MSGPIT_DNS.'], 409);
        }

        $report = $this->report($message, $this->body($id, $parts, 'text/html'), $this->body($id, $parts, 'text/plain'), $dns);

        return Response::json(['report' => $report->toArray(), 'lookups' => $dns->lookups()]);
    }

    /**
     * Reaches outside the development network, so it happens only when asked. Links in mail carry
     * one-shot tokens: fetching a reset or unsubscribe link can spend it.
     */
    private function checkLinks(string $id): Response
    {
        $message = $this->storage->find($id);

        if ($message === null) {
            return Response::json(['error' => 'Message not found.'], 404);
        }

        $parts = $this->storage->parts($id);
        $links = Links::find($this->body($id, $parts, 'text/html'), $this->body($id, $parts, 'text/plain'));

        return Response::json(['links' => $this->linkChecker->check($links)]);
    }

    /**
     * @param list<array{id: string, contentType: string, contentId: ?string, filename: ?string, disposition: string, size: int}> $parts
     */
    private function body(string $messageId, array $parts, string $contentType): ?string
    {
        foreach ($parts as $part) {
            if ($part['contentType'] === $contentType && $part['disposition'] === 'body') {
                $content = $this->storage->part($messageId, $part['id']);

                return $content === null ? null : $content['content'];
            }
        }

        return null;
    }

    /**
     * Serves one MIME part: an image the html refers to, or an attachment to save. The content
     * type comes from the message, so it is never trusted blindly for rendering; the UI shows
     * images and offers everything else as a download.
     */
    private function part(string $messageId, string $partId, Request $request): Response
    {
        $part = $this->storage->part($messageId, $partId);

        if ($part === null) {
            return Response::json(['error' => 'Part not found.'], 404);
        }

        $headers = [
            'Content-Type' => self::safeContentType($part['contentType']),
            'Content-Length' => (string) strlen($part['content']),
            // Captured mail is throwaway, and a stale image after a re-send is confusing.
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (($request->query['download'] ?? '') !== '' || $part['filename'] !== null) {
            $disposition = ($request->query['download'] ?? '') !== '' ? 'attachment' : 'inline';
            $filename = $part['filename'] ?? 'part';
            $headers['Content-Disposition'] = $disposition . '; filename="' . self::quoteFilename($filename) . '"'
                . "; filename*=UTF-8''" . rawurlencode($filename);
        }

        return new Response(200, $part['content'], $headers);
    }

    /**
     * A part claims its own content type, and the sender chose it. Anything we would rather the
     * browser did not execute in our own origin is served as a download instead.
     */
    private static function safeContentType(string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        $safe = str_starts_with($type, 'image/')
            || str_starts_with($type, 'audio/')
            || str_starts_with($type, 'video/')
            || in_array($type, ['application/pdf', 'text/plain'], true);

        return $safe ? $type : 'application/octet-stream';
    }

    private static function quoteFilename(string $filename): string
    {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $filename);

        return str_replace('"', '', $ascii === false ? 'part' : $ascii);
    }

    /** Everything, or only the ids given: the UI sends the ones a folder or search shows. */
    private function markAllRead(Request $request): Response
    {
        $input = $request->json();
        $ids = $input['ids'] ?? null;

        if ($ids !== null && (!is_array($ids) || !array_is_list($ids) || array_filter($ids, is_string(...)) !== $ids)) {
            return Response::json(['error' => 'ids must be a list of message ids'], 422);
        }

        $marked = $this->storage->markAllRead($ids);

        return Response::json(['marked' => $marked, 'unread' => $this->storage->unreadCount()]);
    }

    /** Everything, or only the ids given: the UI sends the ones a folder or search shows. */
    private function clear(Request $request): Response
    {
        $input = $request->json();

        if (!array_key_exists('ids', $input)) {
            $this->storage->clear();

            return Response::noContent();
        }

        $ids = $input['ids'];

        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, is_string(...)) !== $ids) {
            return Response::json(['error' => 'ids must be a list of message ids'], 422);
        }

        return Response::json(['deleted' => $this->storage->delete($ids)]);
    }

    private function providers(): Response
    {
        $host = gethostname() ?: 'msgpit';
        $providers = array_map(static fn (Provider $provider): array => [
            'id' => $provider->id(),
            'channels' => array_map(static fn ($channel): string => $channel->value, $provider->channels()),
            'deliveryReports' => $provider instanceof SupportsDeliveryReports,
            'errorScenarios' => $provider instanceof SupportsErrorScenarios,
            // What an application should use as its base url, so the UI never has to hardcode it.
            'baseUrl' => "http://{$host}:8080" . ProviderRegistry::baseUrl($provider),
            'deliveryReportUrl' => self::environment(strtoupper($provider->id()) . '_DLR_URL'),
            // The header name only: the secret stays in the environment.
            'deliveryReportHeader' => self::environment(strtoupper($provider->id()) . '_DLR_HEADER'),
        ] + self::endpoints($provider, $host), $this->registry->all());

        $smtp = getenv('MSGPIT_SMTP') === '0'
            ? null
            : ['host' => $host, 'port' => (int) (getenv('MSGPIT_SMTP_PORT') ?: 1025)];

        return Response::json([
            'providers' => $providers,
            'smtp' => $smtp,
            'hook' => ['baseUrl' => self::baseUrl() . Receiver::PREFIX . '/'],
            'version' => $this->version,
            'config' => $this->configuration(),
        ]);
    }

    /**
     * Endpoints a provider names beyond its base url, as full urls. Core keys win a collision.
     *
     * @return array<string, string>
     */
    private static function endpoints(Provider $provider, string $host): array
    {
        if (!$provider instanceof AdvertisesEndpoints) {
            return [];
        }

        return array_map(
            static fn (string $path): string => "http://{$host}:8080/" . $provider->id() . $path,
            $provider->endpoints(),
        );
    }

    /**
     * What the environment switched on, for the settings page to show read-only: a variable that
     * silently does nothing is the hardest kind of misconfiguration to spot.
     *
     * @return array<string, mixed>
     */
    private function configuration(): array
    {
        $forwards = [];

        foreach (getenv() as $name => $value) {
            if (preg_match('/^MSGPIT_HOOK_(.+)_FORWARD$/', $name) === 1 && $value !== '') {
                $forwards[] = ['variable' => $name, 'url' => $value];
            }
        }

        return [
            'database' => self::environment('DB') ?? '/data/msgpit.sqlite',
            'maxMessages' => (int) (self::environment('MAX_MESSAGES') ?? 1000),
            'providers' => self::environment('PROVIDERS'),
            'dns' => Dns::fromEnvironment($this->storage)->enabled(),
            'spamAssassin' => self::environment('SPAMASSASSIN'),
            'hookForwards' => $forwards,
            'scenario' => $this->storage->scenario()?->value,
        ];
    }

    private static function environment(string $name): ?string
    {
        $value = getenv('MSGPIT_' . $name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** The catalogue the reference docs render, so the magic numbers are never copied by hand. */
    private function scenarios(): Response
    {
        $scenarios = array_map(static fn (Scenario $scenario): array => [
            'scenario' => $scenario->value,
            'recipient' => $scenario->recipient(),
            'description' => $scenario->description(),
        ], Scenario::cases());

        return Response::json(['scenarios' => $scenarios]);
    }

    private function scenario(Request $request): Response
    {
        $value = $request->json()['scenario'] ?? null;
        $scenario = is_string($value) ? Scenario::tryFrom($value) : null;

        if (is_string($value) && $value !== '' && $scenario === null) {
            return Response::json(['error' => 'Unknown scenario.'], 400);
        }

        $this->storage->setScenario($scenario);

        return Response::json(['scenario' => $scenario?->value]);
    }

    private function sendDeliveryReport(string $id, Request $request): Response
    {
        $message = $this->storage->find($id);

        if ($message === null) {
            return Response::json(['error' => 'Message not found.'], 404);
        }

        $value = $request->json()['status'] ?? null;
        $status = is_string($value) ? DeliveryStatus::tryFrom($value) : null;

        if ($status === null) {
            return Response::json(['error' => "Status must be 'delivered' or 'failed'."], 400);
        }

        $provider = $this->registry->get($message->provider);
        $callback = $provider instanceof SupportsDeliveryReports
            ? $provider->deliveryReport($message, $status)
            : null;

        $this->dispatcher->dispatch($id, $status, $callback);

        return Response::json([
            'status' => $status->value,
            'callbackSent' => $callback !== null,
            'deliveryReports' => $this->storage->deliveryReports($id),
        ]);
    }
}
