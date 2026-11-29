<?php

declare(strict_types=1);

namespace Core45\InPost\Returns;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Shipments\ShipXShipments;
use Core45\InPost\Support\PhoneNumber;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * The InPost Returns side of InPostLockerHandler's CreatesReturns capability (D9): optional,
 * on only while INPOST_RETURNS_CLIENT_ID, _CLIENT_SECRET and _ORGANIZATION_ID are set.
 *
 * Error contract with shipping-core: a refusal (HTTP 4xx), missing customer data or a failed
 * token request (nothing was sent) become ShipmentOperationFailed, so the return row is
 * Failed; a timeout or server error on the create call is rethrown as is, because the return
 * may exist (shipping-core keeps the row open with "outcome unknown"). The API looks a return
 * up by its id only, never by reference, so a Retry after an unknown outcome may register a
 * second return: Retry first asks the admin to check the InPost Returns panel
 * (ReconcilesReturns), and a return found there is linked by id (adoptExisting()).
 *
 * A 201 without the drop-off code or tracking number is completed by one lookup by id; while
 * neither exists the customer mail waits (MailReturnInstructions) and inpost:refresh-shipments
 * asks again (completeDetails()).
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

    /** The label route serves this type whatever InPost sends, so nothing else renders on the shop's domain. */
    public const string LABEL_MIME_TYPE = 'application/pdf';

    /** Longest per-shop prefix of references.clientId. */
    public const int CLIENT_PREFIX_MAX_LENGTH = 40;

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

        return $this->completed(self::result($body));
    }

    /**
     * Reads the InPost return $externalId for a return row of unknown outcome, after the admin
     * found it in the InPost Returns panel (ReconcilesReturns). Nothing is created. A return
     * whose references name another row or order is refused.
     *
     * @throws ShipmentOperationFailed
     */
    public function adoptExisting(Shipment $return, string $externalId): ReturnResult
    {
        if (!ReturnsClient::isConfigured()) {
            throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.not_configured'));
        }

        try {
            $body = $this->client->shipment($externalId);
        } catch (ReturnsException $exception) {
            if ($exception->httpStatus === 404) {
                throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.lookup_not_found', ['id' => mb_substr($externalId, 0, 100)]));
            }

            throw ShipmentOperationFailed::carrier($exception->adminMessage(), transient: !$exception->isRejection());
        }

        try {
            $result = self::result($body);
        } catch (ReturnsException $exception) {
            throw ShipmentOperationFailed::carrier($exception->getMessage());
        }

        $references = is_array($body['references'] ?? null) ? $body['references'] : [];
        $clientId = self::nonEmpty($references['clientId'] ?? null);
        $orderNumber = self::nonEmpty($references['orderNumber'] ?? null);

        if ($result->externalId !== $externalId
            || ($clientId !== null && $clientId !== self::clientReference($return))
            || ($orderNumber !== null && $orderNumber !== self::orderNumber($return))) {
            throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.lookup_mismatch', [
                'id' => mb_substr($externalId, 0, 100),
                'client_id' => self::clientReference($return),
                'order' => self::orderNumber($return),
            ]));
        }

        return $result;
    }

    /**
     * What the admin looks for in the InPost Returns panel: the references this row's return
     * was sent with.
     */
    public static function reconciliationHint(Shipment $return): string
    {
        return __('inpost::returns.reconcile_hint', ['client_id' => self::clientReference($return), 'order' => self::orderNumber($return)]);
    }

    /**
     * Fills a registered return's missing tracking number and (in drop-off code mode) code
     * with one lookup by id, under a row lock and only while the row still points at that
     * return. Returns whether anything was stored; a row with nothing missing is not looked up.
     *
     * @throws ReturnsException when InPost cannot be reached or refuses the lookup
     */
    public function completeDetails(Shipment $return): bool
    {
        $externalId = $return->external_id;

        if (!$return->is_return || $externalId === null || !self::isMissingDetails($return)) {
            return false;
        }

        $found = self::result($this->client->shipment($externalId));

        if ($found->externalId !== $externalId) {
            return false;
        }

        $updated = DB::transaction(static function () use ($return, $externalId, $found): ?Shipment {
            $locked = Shipment::query()->whereKey($return->getKey())->lockForUpdate()->first();

            if (!$locked instanceof Shipment || $locked->external_id !== $externalId) {
                return null;
            }

            $meta = $locked->meta ?? [];
            $changed = false;

            if (($locked->tracking_number === null || $locked->tracking_number === '') && $found->trackingNumber !== null) {
                $locked->tracking_number = $found->trackingNumber;
                $changed = true;
            }

            if (self::returnCode($locked) === null && $found->returnCode !== null) {
                $meta['return_code'] = $found->returnCode;
                $changed = true;
            }

            if (self::expiresAt($locked) === null && $found->expiresAt instanceof CarbonImmutable) {
                $meta[ShipmentService::RETURN_EXPIRES_AT] = $found->expiresAt->toIso8601String();
                $changed = true;
            }

            if (!$changed) {
                return null;
            }

            $locked->forceFill(['meta' => $meta])->save();

            return $locked;
        });

        if (!$updated instanceof Shipment) {
            return false;
        }

        $return->setRawAttributes($updated->getAttributes(), true);

        return true;
    }

    /**
     * Whether the customer can be told how to send the return: a drop-off code, or a tracking
     * number (the label is fetched by it).
     */
    public static function hasCustomerInstructions(Shipment $return): bool
    {
        return self::returnCode($return) !== null
            || (is_string($return->tracking_number) && $return->tracking_number !== '');
    }

    /**
     * Whether a registered return still lacks its tracking number or, in drop-off code mode,
     * its code.
     */
    public static function isMissingDetails(Shipment $return): bool
    {
        return !is_string($return->tracking_number) || $return->tracking_number === ''
            || (self::usesDropOffCode() && self::returnCode($return) === null);
    }

    /**
     * references.clientId: the shop's prefix (config('inpost.returns.client_prefix'), else
     * the slug of app.name) and the return row id, so returns of several shops on one InPost
     * account never share a reference.
     */
    public static function clientReference(Shipment $row): string
    {
        return self::clientPrefix().'-'.$row->id;
    }

    public static function clientPrefix(): string
    {
        $configured = config('inpost.returns.client_prefix');
        $source = is_string($configured) && trim($configured) !== '' ? $configured : (string) config('app.name');
        $prefix = substr(Str::slug($source), 0, self::CLIENT_PREFIX_MAX_LENGTH);
        $prefix = trim($prefix, '-');

        return $prefix !== '' ? $prefix : 'shop';
    }

    /**
     * A 201 without the drop-off code (when one is asked for) or the tracking number is
     * completed by one lookup by id. The return exists already, so a failed lookup only logs:
     * the row keeps what the 201 had and inpost:refresh-shipments asks again.
     */
    private function completed(ReturnResult $result): ReturnResult
    {
        $missingCode = self::usesDropOffCode() && $result->returnCode === null;

        if ((!$missingCode && $result->trackingNumber !== null) || $result->externalId === null) {
            return $result;
        }

        try {
            $found = self::result($this->client->shipment($result->externalId));
        } catch (Throwable $exception) {
            Log::warning('inpost: the new return could not be looked up', ['exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);

            return $result;
        }

        if ($found->externalId !== $result->externalId) {
            return $result;
        }

        return new ReturnResult(
            externalId: $result->externalId,
            returnCode: $result->returnCode ?? $found->returnCode,
            trackingNumber: $result->trackingNumber ?? $found->trackingNumber,
            raw: $result->raw,
            expiresAt: $result->expiresAt ?? $found->expiresAt,
        );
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

        $phone = self::phone($order->phone, self::isPolishOrder($order)) ?? throw ShipmentOperationFailed::carrier(__('inpost::returns.errors.sender_phone'));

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
                'clientId' => self::clientReference($claimed ?? $original),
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

        // The API serves PDF only; whatever Content-Type comes back, it is served as a PDF.
        return new ShipmentLabel($file->content, self::LABEL_MIME_TYPE, 'inpost-return-'.$name.'.pdf');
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
     * A phone number in E.164 for the Returns API: a "+" number as given (a "(0)" trunk
     * prefix, spaces and dashes dropped), "00" turned into "+", and, for a Polish order only
     * ($polishFallback), a Polish 9-digit number (with or without 48/0048) prefixed with +48.
     * Null when it is none of these.
     */
    public static function phone(mixed $value, bool $polishFallback = true): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $compact = preg_replace('/[\s\-().\/]/', '', PhoneNumber::withoutTrunkZero($value)) ?? '';

        if (preg_match('/^\+[1-9]\d{7,14}\z/', $compact) === 1) {
            return $compact;
        }

        if (preg_match('/^00([1-9]\d{7,14})\z/', $compact, $matches) === 1) {
            return '+'.$matches[1];
        }

        if (!$polishFallback) {
            return null;
        }

        $polish = ShipXShipments::phone($value);

        return $polish !== null ? '+48'.$polish : null;
    }

    /**
     * Whether the order's country (else its shipping country) is Poland, the only country the
     * bare 9-digit phone fallback is meant for. An order without either is not.
     */
    public static function isPolishOrder(Order $order): bool
    {
        $code = $order->customersCountry()->value('short_code') ?? $order->shippingCountry()->value('short_code');

        return is_string($code) && strtoupper($code) === 'PL';
    }

    /**
     * Days until the return expires: config('inpost.returns.expiration_days'), from 7 (the
     * API minimum) to MAX_LABEL_LINK_DAYS (so the mailed label link lives as long as the
     * return), else DEFAULT_EXPIRATION_DAYS.
     */
    public static function expirationDays(): int
    {
        $configured = config('inpost.returns.expiration_days');

        if (!is_numeric($configured)) {
            return self::DEFAULT_EXPIRATION_DAYS;
        }

        return min(self::MAX_LABEL_LINK_DAYS, max(self::MIN_EXPIRATION_DAYS, (int) $configured));
    }

    /**
     * Whether the configured expiration_days is used as is (numeric, 7 to 60).
     */
    public static function expirationDaysIsValid(): bool
    {
        $configured = config('inpost.returns.expiration_days');

        return is_numeric($configured)
            && (int) $configured >= self::MIN_EXPIRATION_DAYS
            && (int) $configured <= self::MAX_LABEL_LINK_DAYS;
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
     * A return row of this shipment that InPost already registered (not Failed or Cancelled,
     * and not expired unused: a new return replaces that one).
     */
    private function registeredReturn(Shipment $original): ?Shipment
    {
        $service = app(ShipmentService::class);

        return $this->returnsOf($original)
            ->whereNotNull('external_id')
            ->latest('id')
            ->get()
            ->first(static fn (Shipment $return): bool => !$service->isExpiredUnusedReturn($return));
    }

    private static function orderNumber(Shipment $row): string
    {
        $number = (string) Order::withTrashed()->whereKey($row->order_id)->value('uuid');

        return $number !== '' ? $number : (string) $row->reference;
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
