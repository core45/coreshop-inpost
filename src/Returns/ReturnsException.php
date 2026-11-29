<?php

declare(strict_types=1);

namespace Core45\InPost\Returns;

use Core45\InPost\ShipX\ShipXException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * An InPost Returns API call that failed. Built from the response body only, never from the
 * request, so the client secret, the access token and the customer's data never reach a
 * message or a log.
 *
 * $beforeRequest marks a failure while getting the access token: the return request itself was
 * never sent, so nothing can exist at InPost.
 */
final class ReturnsException extends RuntimeException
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
        public readonly bool $beforeRequest = false,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response, bool $beforeRequest = false): self
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        // OAuth errors use error/error_description, the Returns API error/message/details.
        $code = is_string($body['error'] ?? null) ? mb_substr($body['error'], 0, 100) : null;
        $message = is_string($body['message'] ?? null) ? $body['message'] : ($body['error_description'] ?? null);
        $message = is_string($message) ? mb_substr($message, 0, 500) : null;
        $details = is_array($body['details'] ?? null) ? $body['details'] : [];

        $text = 'InPost Returns answered HTTP '.$response->status()
            .($code !== null ? " ({$code})" : '')
            .($message !== null ? ': '.$message : '');

        $flat = ShipXException::flatten($details);

        if ($flat !== '') {
            $text .= ' ['.$flat.']';
        }

        return new self($text, $response->status(), $code, $details, $message, $beforeRequest);
    }

    /**
     * Connection failure or timeout. For the create call the outcome is unknown.
     */
    public static function unreachable(ConnectionException $exception, bool $beforeRequest = false): self
    {
        return new self('InPost Returns could not be reached ('.class_basename($exception).').', beforeRequest: $beforeRequest);
    }

    public static function notConfigured(): self
    {
        return new self('InPost Returns is not configured: set INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET and INPOST_RETURNS_ORGANIZATION_ID.', beforeRequest: true);
    }

    public static function invalidBody(string $what, bool $beforeRequest = false): self
    {
        return new self("InPost Returns sent an unexpected body: {$what}.", beforeRequest: $beforeRequest);
    }

    /**
     * Whether InPost answered and refused (4xx), as opposed to a transport or server error.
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
        if ($this->beforeRequest) {
            return __('inpost::returns.errors.token', ['reason' => $this->httpStatus === 0 ? $this->getMessage() : 'HTTP '.$this->httpStatus.' ('.($this->errorCode ?? '-').')']);
        }

        if ($this->httpStatus === 0) {
            return __('inpost::returns.errors.unreachable');
        }

        return __('inpost::returns.errors.api', [
            'status' => $this->httpStatus,
            'code' => $this->errorCode ?? '-',
            'message' => $this->apiMessage ?? '-',
            'details' => ShipXException::flatten($this->details) ?: '-',
        ]);
    }
}
