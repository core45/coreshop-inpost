<?php

declare(strict_types=1);

namespace Core45\InPost\Returns;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Shipments\ShipXShipments;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * The InPost Returns side of InPostLockerHandler's CreatesReturns capability (D9): optional,
 * on only while INPOST_RETURNS_CLIENT_ID, _CLIENT_SECRET and _ORGANIZATION_ID are set.
 *
 * Error contract with shipping-core: a refusal (HTTP 4xx), missing customer data or a failed
 * token request (nothing was sent) become ShipmentOperationFailed, so the return row is
 * Failed; a timeout or server error on the create call is rethrown as is, because the return
 * may exist (shipping-core keeps the row open with "outcome unknown"). The API has no lookup,
 * so a Retry after an unknown outcome may register a second return at InPost.
 *
 * InPost's labelUrl is never stored or mailed: the customer gets a temporary signed link to
 * this package's label route, which fetches the label by tracking number.
 */
final readonly class InPostReturns
{
    public const int MIN_EXPIRATION_DAYS = 7;

    public const int DEFAULT_EXPIRATION_DAYS = 14;

    /** Added to expirationDate so "at least 7 days from the request" still holds when InPost receives it. */
    public const int EXPIRATION_MARGIN_MINUTES = 10;

    /** Longest life of a signed label link, whatever the return's expiry. */
    public const int MAX_LABEL_LINK_DAYS = 60;

    public const string LABEL_ROUTE = 'inpost.returns.label';

    /** Delivery stages after which the customer has the parcel and may send it back. */
    private const array RETURNABLE_STATUSES = [ShipmentStatus::Delivered, ShipmentStatus::ReadyForPickup];

    public function __construct(
        private ReturnsClient $client,
    ) {}

    /**
     * A return is offered for a delivered (or waiting-at-the-locker) outbound InPost shipment
     * without an open return, and only while Returns is configured.
     */
    public function canCreate(Shipment $original): bool
    {
        return ReturnsClient::isConfigured()
            && !$original->is_return
            && $original->handler === InPostLockerHandler::KEY
            && $original->external_id !== null
            && in_array($original->status, self::RETURNABLE_STATUSES, true)
            && !app(ShipmentService::class)->hasOpenReturn($original);
    }

    /**
     * @throws ShipmentOperationFailed when Returns is off, the order has no email or phone, the
     *                                 token request fails or InPost refuses
     * @throws ReturnsException when InPost cannot be reached or fails (outcome unknown)
     */
    public function create(Shipment $original): ReturnResult
    {
        if (!ReturnsClient::isConfigured()) {
            throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.not_configured'));
        }

        $existing = $this->registeredReturn($original);

        if ($existing instanceof Shipment) {
            return self::resultFromRow($existing);
        }

        $order = Order::withTrashed()->find($original->order_id);

        if (!$order instanceof Order) {
            throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.no_order'));
        }

        $payload = $this->payload($original, $order, $this->claimedReturn($original));

        try {
            $body = $this->client->createShipment($payload);
        } catch (ReturnsException $exception) {
            if ($exception->beforeRequest || $exception->isRejection()) {
                throw ShipmentOperationFailed::carrier($exception->adminMessage());
            }

            throw $exception;
        }

        return self::result($body);
    }

    /**
     * The create request body.
     *
     * @return array{sender: array<string, string>, references: array{clientId: string, orderNumber: string}, enableDropOffCode: bool, expirationDate: string}
     *
     * @throws ShipmentOperationFailed when the order has no email or no usable phone number
     */
    public function payload(Shipment $original, Order $order, ?Shipment $claimed = null): array
    {
        $email = is_string($order->contact_email) && trim($order->contact_email) !== '' ? trim($order->contact_email) : null;
        $email ??= $order->user instanceof User && $order->user->email !== '' ? $order->user->email : null;

        if ($email === null) {
            throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.sender_email'));
        }

        $phone = self::phone($order->phone) ?? throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.sender_phone'));

        $sender = array_filter([
            'firstName' => trim((string) $order->first_name),
            'lastName' => trim((string) $order->family_name),
            'companyName' => $order->is_company && is_string($order->company_name) ? trim($order->company_name) : '',
            'email' => $email,
            'phone' => $phone,
        ], static fn (string $value): bool => $value !== '');

        $orderNumber = (string) $order->uuid;

        return [
            'sender' => $sender,
            'references' => [
                'clientId' => (string) ($claimed->id ?? $original->id),
                'orderNumber' => $orderNumber !== '' ? $orderNumber : (string) $original->reference,
            ],
            'enableDropOffCode' => self::usesDropOffCode(),
            'expirationDate' => CarbonImmutable::now('UTC')
                ->addDays(self::expirationDays())
                ->addMinutes(self::EXPIRATION_MARGIN_MINUTES)
                ->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * The admin may download the label of a label return (no drop-off code) once it has a
     * tracking number.
     */
    public function hasLabel(Shipment $return): bool
    {
        return $return->is_return
            && ReturnsClient::isConfigured()
            && is_string($return->tracking_number) && $return->tracking_number !== ''
            && self::returnCode($return) === null;
    }

    /**
     * @throws ShipmentOperationFailed
     */
    public function label(Shipment $return): ShipmentLabel
    {
        $trackingNumber = (string) $return->tracking_number;

        if (!$return->is_return || $trackingNumber === '') {
            throw ShipmentOperationFailed::labels('unavailable');
        }

        try {
            $file = $this->client->label($trackingNumber);
        } catch (ReturnsException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage());
        }

        $name = preg_replace('/[^A-Za-z0-9_-]/', '', $trackingNumber) ?: (string) $return->id;

        return new ShipmentLabel($file->content, $file->contentType ?? 'application/pdf', 'inpost-return-'.$name.'.pdf');
    }

    /**
     * The customer's label link: a temporary signed URL to the label route, valid until the
     * return expires (at most MAX_LABEL_LINK_DAYS).
     */
    public static function labelLink(Shipment $return): string
    {
        $expiresAt = self::expiresAt($return);
        $until = $expiresAt instanceof CarbonImmutable && $expiresAt->isFuture() ? $expiresAt : CarbonImmutable::now()->addDays(self::expirationDays());
        $until = $until->min(CarbonImmutable::now()->addDays(self::MAX_LABEL_LINK_DAYS));

        return URL::temporarySignedRoute(self::LABEL_ROUTE, $until, ['shipment' => $return->id]);
    }

    /**
     * A phone number in E.164 for the Returns API: a "+" number as given (spaces and dashes
     * dropped), "00" turned into "+", and a Polish 9-digit number (with or without 48/0048)
     * prefixed with +48. Null when it is none of these.
     */
    public static function phone(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $compact = preg_replace('/[\s\-().\/]/', '', trim($value)) ?? '';

        if (preg_match('/^\+[1-9]\d{7,14}\z/', $compact) === 1) {
            return $compact;
        }

        if (preg_match('/^00([1-9]\d{7,14})\z/', $compact, $matches) === 1) {
            return '+'.$matches[1];
        }

        $polish = ShipXShipments::phone($value);

        return $polish !== null ? '+48'.$polish : null;
    }

    /**
     * Days until the return expires: config('inpost.returns.expiration_days'), at least 7 (the
     * API minimum), else DEFAULT_EXPIRATION_DAYS.
     */
    public static function expirationDays(): int
    {
        $configured = config('inpost.returns.expiration_days');

        if (!is_numeric($configured)) {
            return self::DEFAULT_EXPIRATION_DAYS;
        }

        return max(self::MIN_EXPIRATION_DAYS, (int) $configured);
    }

    /**
     * Whether the configured expiration_days is used as is (numeric and at least 7).
     */
    public static function expirationDaysIsValid(): bool
    {
        $configured = config('inpost.returns.expiration_days');

        return is_numeric($configured) && (int) $configured >= self::MIN_EXPIRATION_DAYS;
    }

    public static function usesDropOffCode(): bool
    {
        return (bool) config('inpost.returns.drop_off_code', true);
    }

    public static function returnCode(Shipment $return): ?string
    {
        $code = $return->meta['return_code'] ?? null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    public static function expiresAt(Shipment $return): ?CarbonImmutable
    {
        return self::time($return->meta[ShipmentService::RETURN_EXPIRES_AT] ?? null);
    }

    /**
     * Maps the 201 body. Without an id the return may exist but cannot be identified: that
     * is an unknown outcome, not a refusal.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws ReturnsException
     */
    public static function result(array $body): ReturnResult
    {
        if (!is_scalar($body['id'] ?? null) || (string) $body['id'] === '') {
            throw ReturnsException::invalidBody('the created return has no id');
        }

        $parcels = is_array($body['parcels'] ?? null) ? array_values(array_filter($body['parcels'], is_array(...))) : [];
        $parcel = $parcels[0] ?? [];

        // The labelUrl may carry a token: never stored, never mailed.
        $raw = $body;
        $raw['parcels'] = array_map(static function (array $item): array {
            unset($item['labelUrl']);

            return $item;
        }, $parcels);

        return new ReturnResult(
            externalId: (string) $body['id'],
            returnCode: self::nonEmpty($parcel['dropOffCode'] ?? null),
            trackingNumber: self::nonEmpty($parcel['trackingNumber'] ?? null),
            raw: $raw,
            expiresAt: self::time($body['expirationDate'] ?? null),
        );
    }

    /**
     * A return row of this shipment that InPost already registered (not Failed or Cancelled).
     */
    private function registeredReturn(Shipment $original): ?Shipment
    {
        return $this->returnsOf($original)->whereNotNull('external_id')->latest('id')->first();
    }

    /**
     * The open return row shipping-core claimed for this call, if any.
     */
    private function claimedReturn(Shipment $original): ?Shipment
    {
        return $this->returnsOf($original)->whereNull('external_id')->latest('id')->first();
    }

    /**
     * @return Builder<Shipment>
     */
    private function returnsOf(Shipment $original): Builder
    {
        return Shipment::query()
            ->where('order_id', $original->order_id)
            ->where('is_return', true)
            ->where('meta->return_of', $original->id)
            ->whereNotIn('status', [ShipmentStatus::Failed->value, ShipmentStatus::Cancelled->value]);
    }

    private static function resultFromRow(Shipment $return): ReturnResult
    {
        return new ReturnResult(
            externalId: $return->external_id,
            returnCode: self::returnCode($return),
            trackingNumber: $return->tracking_number,
            expiresAt: self::expiresAt($return),
        );
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
