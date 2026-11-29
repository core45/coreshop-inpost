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

    private const int LISTING_PER_PAGE = 100;

    private const int LISTING_MAX_PAGES = 10;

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
     * Shipments of the organization with this reference, all pages (at most LISTING_MAX_PAGES).
     *
     * The listing is the only proof that a create whose answer was lost did not happen, so it
     * is validated strictly: 'items' must be a list and every entry an array with a scalar
     * non-empty 'id', a string 'status' and a string 'reference'. A malformed body, or a listing
     * that announces more entries ('count') than were returned within the page limit, throws
     * ShipXException::invalidBody (httpStatus 0, not a rejection), so the caller treats the
     * outcome as unknown and never POSTs a second parcel.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ShipXException
     */
    public function shipmentsByReference(string $reference): array
    {
        $all = [];

        for ($page = 1; $page <= self::LISTING_MAX_PAGES; $page++) {
            $body = $this->json($this->send('get', $this->organizationPath('shipments'), [
                'reference' => $reference,
                'page' => $page,
                'per_page' => self::LISTING_PER_PAGE,
            ]));
            $items = $body['items'] ?? null;

            if (!is_array($items) || !array_is_list($items)) {
                throw ShipXException::invalidBody('the shipment listing has no list of items');
            }

            foreach ($items as $item) {
                if (!is_array($item)
                    || !is_scalar($item['id'] ?? null) || (string) $item['id'] === ''
                    || !is_string($item['status'] ?? null)
                    || !is_string($item['reference'] ?? null)) {
                    throw ShipXException::invalidBody('a shipment in the listing has no id, status or reference');
                }

                /** @var array<string, mixed> $item */
                $all[] = $item;
            }

            $count = $body['count'] ?? null;
            $hasMore = is_numeric($count)
                ? count($all) < (int) $count
                : count($items) >= self::LISTING_PER_PAGE;

            if (!$hasMore) {
                return $all;
            }

            if ($items === []) {
                break;
            }
        }

        throw ShipXException::invalidBody('the shipment listing is incomplete');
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
