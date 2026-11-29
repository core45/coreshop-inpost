<?php

declare(strict_types=1);

namespace Core45\InPost\ShipX;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A ShipX call that failed: HTTP status, InPost's error code (e.g. 'validation_failed') and
 * its details. Built from the response body only, never from the request, so the token and
 * the receiver's data never reach a message or a log.
 */
final class ShipXException extends RuntimeException
{
    /**
     * @param  array<array-key, mixed>  $details
     */
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?string $errorCode = null,
        public readonly array $details = [],
        public readonly ?string $apiMessage = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $code = is_string($body['error'] ?? null) ? $body['error'] : null;
        $message = is_string($body['message'] ?? null) ? mb_substr($body['message'], 0, 500) : null;
        $details = is_array($body['details'] ?? null) ? $body['details'] : [];

        $text = 'ShipX answered HTTP '.$response->status()
            .($code !== null ? " ({$code})" : '')
            .($message !== null ? ': '.$message : '');

        $flat = self::flatten($details);

        if ($flat !== '') {
            $text .= ' ['.$flat.']';
        }

        return new self($text, $response->status(), $code, $details, $message);
    }

    /**
     * Connection failure or timeout. The outcome of a write is unknown: the caller must not
     * treat it as a rejection.
     */
    public static function unreachable(ConnectionException $exception): self
    {
        return new self('ShipX could not be reached ('.class_basename($exception).').');
    }

    public static function notConfigured(): self
    {
        return new self('ShipX is not configured: set INPOST_SHIPX_TOKEN and INPOST_SHIPX_ORGANIZATION_ID.');
    }

    public static function invalidBody(string $what): self
    {
        return new self("ShipX sent an unexpected body: {$what}.");
    }

    /**
     * Whether InPost answered and refused (4xx), as opposed to a transport or server error
     * whose outcome is unknown.
     */
    public function isRejection(): bool
    {
        return $this->httpStatus >= 400 && $this->httpStatus < 500;
    }

    /**
     * Admin-readable text: InPost's own message, error code and field details.
     */
    public function adminMessage(): string
    {
        if ($this->httpStatus === 0) {
            return __('inpost::shipx.errors.unreachable');
        }

        return __('inpost::shipx.errors.api', [
            'status' => $this->httpStatus,
            'code' => $this->errorCode ?? '-',
            'message' => $this->apiMessage ?? '-',
            'details' => self::flatten($this->details) ?: '-',
        ]);
    }

    /**
     * "receiver.phone: invalid; parcels.template: required", at most 500 characters.
     *
     * @param  array<array-key, mixed>  $details
     */
    public static function flatten(array $details, string $prefix = ''): string
    {
        $parts = [];

        foreach ($details as $key => $value) {
            $path = is_int($key) ? $prefix : ($prefix === '' ? (string) $key : $prefix.'.'.$key);

            if (is_array($value)) {
                $nested = self::flatten($value, $path);

                if ($nested !== '') {
                    $parts[] = $nested;
                }

                continue;
            }

            if (is_scalar($value)) {
                $parts[] = ($path === '' ? '' : $path.': ').$value;
            }
        }

        return mb_substr(implode('; ', $parts), 0, 500);
    }
}
