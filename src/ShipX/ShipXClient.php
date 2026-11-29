<?php

declare(strict_types=1);

namespace Core45\InPost\ShipX;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The ShipX REST API (https://dokumentacja-inpost.atlassian.net/wiki/spaces/PL), on Laravel's
 * Http client. Every call carries the bearer token (Http::withToken) and its own X-Request-ID;
 * nothing here logs a request, a header or a body. A non-2xx answer or a transport failure
 * throws ShipXException.
 *
 * Token and organization id come from config('inpost.shipx'), i.e. from .env, never from
 * system_settings.
 */
final class ShipXClient
{
    public const string PRODUCTION_URL = 'https://api-shipx-pl.easypack24.net';

    public const string SANDBOX_URL = 'https://sandbox-api-shipx-pl.easypack24.net';

    public static function isConfigured(): bool
    {
        return self::token() !== null && self::organizationId() !== null;
    }

    public static function token(): ?string
    {
        $token = config('inpost.shipx.token');

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }

    public static function organizationId(): ?string
    {
        $id = config('inpost.shipx.organization_id');

        return is_scalar($id) && trim((string) $id) !== '' ? trim((string) $id) : null;
    }

    public static function baseUrl(): string
    {
        return config('inpost.shipx.sandbox') ? self::SANDBOX_URL : self::PRODUCTION_URL;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    public function createShipment(array $payload): array
    {
        return $this->json($this->send('post', $this->organizationPath('shipments'), $payload));
    }

    /**
     * Shipments of the organization with this reference.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ShipXException
     */
    public function shipmentsByReference(string $reference): array
    {
        $body = $this->json($this->send('get', $this->organizationPath('shipments'), ['reference' => $reference]));
        $items = $body['items'] ?? [];

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    public function shipment(string $id): array
    {
        return $this->json($this->send('get', '/v1/shipments/'.rawurlencode($id)));
    }

    /**
     * @throws ShipXException
     */
    public function cancelShipment(string $id): void
    {
        $this->send('delete', '/v1/shipments/'.rawurlencode($id));
    }

    /**
     * @throws ShipXException
     */
    public function label(string $id, string $format, string $type): ShipXFile
    {
        return $this->file($this->send('get', '/v1/shipments/'.rawurlencode($id).'/label', ['format' => $format, 'type' => $type], '*/*'));
    }

    /**
     * One file with the labels of up to 100 shipments.
     *
     * @param  list<string>  $ids
     *
     * @throws ShipXException
     */
    public function labels(array $ids, string $format, string $type): ShipXFile
    {
        return $this->file($this->send('post', $this->organizationPath('shipments/labels'), [
            'format' => $format,
            'type' => $type,
            'shipment_ids' => $ids,
        ], '*/*'));
    }

    /**
     * Public tracking history (kept by InPost for 45 days). Needs no token, so InPost returns
     * are tracked even in a shop without ShipX credentials; the token is sent when set.
     *
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    public function tracking(string $trackingNumber): array
    {
        return $this->json($this->send('get', '/v1/tracking/'.rawurlencode($trackingNumber), requiresToken: false));
    }

    /**
     * @param  int|null  $timeoutSeconds  Overrides inpost.shipx.timeout (shipping:doctor waits less).
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    public function organization(?int $timeoutSeconds = null): array
    {
        return $this->json($this->send('get', $this->organizationPath(''), timeoutSeconds: $timeoutSeconds));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    public function createDispatchOrder(array $payload): array
    {
        return $this->json($this->send('post', $this->organizationPath('dispatch_orders'), $payload));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    public function dispatchOrder(string $id): array
    {
        return $this->json($this->send('get', '/v1/dispatch_orders/'.rawurlencode($id)));
    }

    /**
     * @throws ShipXException
     */
    private function organizationPath(string $suffix): string
    {
        $organizationId = self::organizationId() ?? throw ShipXException::notConfigured();

        return rtrim('/v1/organizations/'.rawurlencode($organizationId).'/'.$suffix, '/');
    }

    /**
     * @param  array<string, mixed>  $data  Query for GET and DELETE, JSON body otherwise.
     * @param  string  $accept  Accept header: JSON, or anything for label files.
     * @param  int|null  $timeoutSeconds  null: inpost.shipx.timeout
     * @param  bool  $requiresToken  false only for the public tracking endpoint
     *
     * @throws ShipXException
     */
    private function send(string $method, string $path, array $data = [], string $accept = 'application/json', ?int $timeoutSeconds = null, bool $requiresToken = true): Response
    {
        $token = self::token();

        if ($token === null && $requiresToken) {
            throw ShipXException::notConfigured();
        }

        try {
            $response = $this->request($token, $accept, $timeoutSeconds)->send(strtoupper($method), $path, in_array($method, ['get', 'delete'], true)
                ? ['query' => $data]
                : ['json' => $data]);
        } catch (ConnectionException $exception) {
            throw ShipXException::unreachable($exception);
        }

        if (!$response->successful()) {
            throw ShipXException::fromResponse($response);
        }

        return $response;
    }

    private function request(?string $token, string $accept, ?int $timeoutSeconds): PendingRequest
    {
        return Http::baseUrl(self::baseUrl())
            ->when($token !== null, static fn (PendingRequest $request): PendingRequest => $request->withToken((string) $token))
            ->accept($accept)
            ->withHeaders(['X-Request-ID' => (string) Str::uuid()])
            ->timeout(max(1, $timeoutSeconds ?? (int) config('inpost.shipx.timeout', 20)))
            ->connectTimeout(max(1, (int) config('inpost.shipx.connect_timeout', 5)));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ShipXException
     */
    private function json(Response $response): array
    {
        $body = $response->json();

        if (!is_array($body)) {
            throw ShipXException::invalidBody('not a JSON object');
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    private function file(Response $response): ShipXFile
    {
        $type = $response->header('Content-Type');

        return new ShipXFile($response->body(), $type !== '' ? $type : null);
    }
}
