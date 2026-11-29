<?php

declare(strict_types=1);

namespace Core45\InPost\Returns;

use Core45\InPost\ShipX\ShipXFile;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The InPost Returns API v1 (https://developers.inpost-group.com/returns, OpenAPI
 * returns-v1.json), on Laravel's Http client, with an OAuth2 client_credentials token.
 *
 * The token is cached (encrypted) until shortly before expires_in; a 401 drops it and the
 * call is repeated once with a new one. Every call carries its own X-Request-ID; nothing here
 * logs a request, a header or a body. Credentials come from config('inpost.returns'), i.e.
 * from .env, never from system_settings.
 */
final class ReturnsClient
{
    public const string PRODUCTION_URL = 'https://api.inpost-group.com';

    public const string STAGE_URL = 'https://stage-api.inpost-group.com';

    public const string TOKEN_PATH = '/oauth2/token';

    public const string SCOPES = 'api:returns:read api:returns:write';

    /** The only label format the API serves today. */
    public const string LABEL_ACCEPT = 'application/pdf;format=A4';

    private const string TOKEN_CACHE_PREFIX = 'inpost-returns-token:';

    /** Seconds before expires_in at which a cached token is no longer used. */
    private const int TOKEN_EXPIRY_MARGIN = 60;

    /** expires_in assumed when the token answer has none. */
    private const int DEFAULT_TOKEN_LIFETIME = 300;

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * Whether Returns is switched on for this shop (D9): all three credentials are set.
     */
    public static function isConfigured(): bool
    {
        return self::missingCredentials() === [];
    }

    /**
     * The .env names of the credentials that are not set.
     *
     * @return list<string>
     */
    public static function missingCredentials(): array
    {
        return array_keys(array_filter([
            'INPOST_RETURNS_CLIENT_ID' => self::clientId() === null,
            'INPOST_RETURNS_CLIENT_SECRET' => self::clientSecret() === null,
            'INPOST_RETURNS_ORGANIZATION_ID' => self::organizationId() === null,
        ]));
    }

    public static function clientId(): ?string
    {
        return self::configured('client_id');
    }

    public static function clientSecret(): ?string
    {
        return self::configured('client_secret');
    }

    public static function organizationId(): ?string
    {
        return self::configured('organization_id');
    }

    /**
     * The API wants a UUID; a numeric ShipX organization id pasted here is the common mistake.
     */
    public static function organizationIdIsValid(): bool
    {
        $id = self::organizationId();

        return $id !== null && preg_match(self::UUID_PATTERN, $id) === 1;
    }

    public static function baseUrl(): string
    {
        return config('inpost.returns.sandbox') ? self::STAGE_URL : self::PRODUCTION_URL;
    }

    /**
     * POST /returns/v1/organizations/{organizationId}/shipments.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ReturnsException
     */
    public function createShipment(array $payload): array
    {
        return $this->json($this->send('post', $this->organizationPath('shipments'), $payload));
    }

    /**
     * GET /returns/v1/organizations/{organizationId}/shipments/{shipmentId}: one return by the
     * id InPost gave it (the 201's id). The API has no lookup by reference (clientId).
     *
     * @return array<string, mixed>
     *
     * @throws ReturnsException
     */
    public function shipment(string $shipmentId): array
    {
        return $this->json($this->send('get', $this->organizationPath('shipments/'.rawurlencode($shipmentId))));
    }

    /**
     * GET /returns/v1/organizations/{organizationId}/shipments/{trackingNumber}/label (PDF, A4).
     *
     * @throws ReturnsException
     */
    public function label(string $trackingNumber): ShipXFile
    {
        $response = $this->send('get', $this->organizationPath('shipments/'.rawurlencode($trackingNumber).'/label'), accept: self::LABEL_ACCEPT);
        $type = $response->header('Content-Type');

        return new ShipXFile($response->body(), $type !== '' ? $type : null);
    }

    /**
     * A valid access token: the cached one, or a new one from /oauth2/token.
     *
     * @param  bool  $fresh  Ignore the cached token (after a 401, and in shipping:doctor).
     * @param  int|null  $timeoutSeconds  Overrides inpost.returns.timeout.
     *
     * @throws ReturnsException with $beforeRequest set
     */
    public function accessToken(bool $fresh = false, ?int $timeoutSeconds = null): string
    {
        $clientId = self::clientId();
        $secret = self::clientSecret();

        if ($clientId === null || $secret === null) {
            throw ReturnsException::notConfigured();
        }

        if (!$fresh && ($cached = $this->cachedToken()) !== null) {
            return $cached;
        }

        try {
            $response = $this->baseRequest('application/json', $timeoutSeconds)
                ->asForm()
                ->withBasicAuth($clientId, $secret)
                ->post(self::TOKEN_PATH, ['grant_type' => 'client_credentials', 'scope' => self::SCOPES]);
        } catch (ConnectionException $exception) {
            throw ReturnsException::unreachable($exception, beforeRequest: true);
        }

        if (!$response->successful()) {
            throw ReturnsException::fromResponse($response, beforeRequest: true);
        }

        $token = $response->json('access_token');

        if (!is_string($token) || $token === '') {
            throw ReturnsException::invalidBody('the token answer has no access_token', beforeRequest: true);
        }

        $lifetime = $response->json('expires_in');
        $lifetime = is_numeric($lifetime) && (int) $lifetime > 0 ? (int) $lifetime : self::DEFAULT_TOKEN_LIFETIME;
        $ttl = $lifetime > 2 * self::TOKEN_EXPIRY_MARGIN ? $lifetime - self::TOKEN_EXPIRY_MARGIN : max(1, intdiv($lifetime, 2));

        Cache::put(self::tokenCacheKey(), Crypt::encryptString($token), $ttl);

        return $token;
    }

    public function forgetToken(): void
    {
        Cache::forget(self::tokenCacheKey());
    }

    /**
     * Per environment and client id; never derived from the secret.
     */
    public static function tokenCacheKey(): string
    {
        return self::TOKEN_CACHE_PREFIX.hash('sha256', self::baseUrl().'|'.(self::clientId() ?? ''));
    }

    private function cachedToken(): ?string
    {
        $stored = Cache::get(self::tokenCacheKey());

        if (!is_string($stored)) {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @throws ReturnsException
     */
    private function organizationPath(string $suffix): string
    {
        $organizationId = self::organizationId() ?? throw ReturnsException::notConfigured();

        return '/returns/v1/organizations/'.rawurlencode($organizationId).'/'.$suffix;
    }

    /**
     * Sends with the cached token; on a 401 gets a new token and sends once more.
     *
     * @param  array<string, mixed>  $data  JSON body for POST, query for GET.
     *
     * @throws ReturnsException
     */
    private function send(string $method, string $path, array $data = [], string $accept = 'application/json'): Response
    {
        $response = $this->attempt($method, $path, $data, $accept, $this->accessToken());

        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $this->attempt($method, $path, $data, $accept, $this->accessToken(fresh: true));
        }

        if (!$response->successful()) {
            throw ReturnsException::fromResponse($response);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ReturnsException
     */
    private function attempt(string $method, string $path, array $data, string $accept, string $token): Response
    {
        try {
            return $this->baseRequest($accept)
                ->withToken($token)
                ->send(strtoupper($method), $path, $method === 'get' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $exception) {
            throw ReturnsException::unreachable($exception);
        }
    }

    private function baseRequest(string $accept, ?int $timeoutSeconds = null): PendingRequest
    {
        return Http::baseUrl(self::baseUrl())
            ->accept($accept)
            ->withHeaders(['X-Request-ID' => (string) Str::uuid()])
            ->timeout(max(1, $timeoutSeconds ?? (int) config('inpost.returns.timeout', 20)))
            ->connectTimeout(max(1, min($timeoutSeconds ?? PHP_INT_MAX, (int) config('inpost.returns.connect_timeout', 5))));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ReturnsException
     */
    private function json(Response $response): array
    {
        $body = $response->json();

        if (!is_array($body)) {
            throw ReturnsException::invalidBody('not a JSON object');
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    private static function configured(string $key): ?string
    {
        $value = config('inpost.returns.'.$key);

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
