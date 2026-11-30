<?php

declare(strict_types=1);

namespace Core45\InPost\Shipments;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Core45\InPost\Enums\ParcelTemplate;
use Core45\InPost\Enums\SendingMethod;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\ShipX\ShipXClient;
use Core45\InPost\ShipX\ShipXException;
use Core45\InPost\ShipX\ShipXStatusMap;
use Core45\InPost\Support\PhoneNumber;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;
use Core45\Shipping\Shipments\Data\TrackingEvent;
use Core45\Shipping\Shipments\Data\TrackingResult;
use Core45\Shipping\Shipments\ShipmentService;
use Throwable;

/**
 * The ShipX side of InPostLockerHandler's shipment capabilities: builds the create payload,
 * reads shipments and tracking back, fetches labels and cancels.
 *
 * Error contract with shipping-core: InPost's refusal (HTTP 4xx) becomes
 * ShipmentOperationFailed::carrier() with InPost's message; a transport or server error on
 * create is rethrown as is, because the parcel may exist (shipping-core then keeps the row
 * active with "outcome unknown", and Retry looks the parcel up by reference first).
 */
final readonly class ShipXShipments
{
    public const string SERVICE = 'inpost_locker_standard';

    /** Pseudo carrier status recorded when every ShipX offer is unavailable (the async rejection). */
    public const string OFFERS_UNAVAILABLE = 'offers_unavailable';

    /** Longest reference ShipX takes; the same cut value is sent, looked up and compared. */
    public const int MAX_REFERENCE_LENGTH = 100;

    public function __construct(
        private ShipXClient $client,
        private InPostSettings $settings,
        private ParcelTemplateSelector $parcels,
    ) {}

    /**
     * POST /v1/organizations/{org}/shipments, idempotent per reference: a live ShipX shipment
     * with this reference (an earlier call whose answer was lost) is returned instead of a new one,
     * provided its target point, parcel size, cash on delivery and insurance are the ones this
     * request would send; otherwise the admin gets an error naming it and nothing is created.
     * Cancelled ones, ones whose offers are all unavailable, and the rejected shipment a Failed
     * row is retried from are skipped.
     *
     * @throws ShipmentOperationFailed when the shop data is incomplete or InPost refuses
     * @throws ShipXException when ShipX cannot be reached or fails (outcome unknown)
     */
    public function create(ShipmentRequest $request): ShipmentResult
    {
        if (!ShipXClient::isConfigured()) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.not_configured'));
        }

        $payload = $this->payload($request);
        $reference = self::shipXReference($request->reference);
        $existing = $this->existingShipment($reference, $this->deadShipmentIds($request, $reference));

        if ($existing !== null) {
            $this->assertSameParcel($existing, $payload);

            return $this->result($existing, $payload, fromLookup: true);
        }

        try {
            $body = $this->client->createShipment($payload);
        } catch (ShipXException $exception) {
            if ($exception->isRejection()) {
                throw ShipmentOperationFailed::carrier($exception->adminMessage());
            }

            throw $exception;
        }

        if (!is_scalar($body['id'] ?? null) || (string) $body['id'] === '') {
            throw ShipXException::invalidBody('the created shipment has no id');
        }

        return $this->result($body, $payload);
    }

    /**
     * GET /v1/shipments/{id} for the Adopt action: ShipX shipment $externalId, found by this
     * row's reference and refused as different, becomes the row's parcel as ShipX has it now
     * (point, size, amounts, sending method), provided it still carries the row's reference,
     * is not cancelled and not rejected (every offer unavailable).
     *
     * @throws ShipmentOperationFailed
     */
    public function adopt(Shipment $shipment, string $externalId): ShipmentResult
    {
        try {
            $body = $this->client->shipment($externalId);
        } catch (ShipXException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage(), transient: !$exception->isRejection());
        }

        if (!is_scalar($body['id'] ?? null) || (string) $body['id'] !== $externalId
            || ($body['reference'] ?? null) !== self::shipXReference((string) $shipment->reference)) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.adopt_other_reference', ['id' => $externalId]));
        }

        if (($body['status'] ?? null) === 'canceled') {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.adopt_cancelled', ['id' => $externalId]));
        }

        $failure = $this->failureReason($body);

        if ($failure !== null) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.adopt_rejected', ['id' => $externalId, 'reason' => $failure]));
        }

        $found = $this->result($body, [], fromLookup: true);
        $attributes = is_array($body['custom_attributes'] ?? null) ? $body['custom_attributes'] : [];
        $cod = self::minorAmount($body['cod'] ?? null);
        $insurance = self::minorAmount($body['insurance'] ?? null);
        $currencies = array_values(array_unique(array_filter([
            $cod > 0 ? self::moneyCurrency($body['cod'] ?? null) : null,
            $insurance > 0 ? self::moneyCurrency($body['insurance'] ?? null) : null,
        ])));

        // shipping-core compares the one currency the amounts are in with the row's; two
        // different ones cannot be the row's either.
        if (count($currencies) > 1) {
            throw ShipmentOperationFailed::cashOnDeliveryCurrencyMismatch(strtoupper((string) $shipment->currency));
        }

        return new ShipmentResult(
            externalId: $found->externalId,
            status: $found->status,
            carrierStatus: $found->carrierStatus,
            trackingNumber: $found->trackingNumber,
            raw: $found->raw,
            targetPointCode: is_string($attributes['target_point'] ?? null) && $attributes['target_point'] !== '' ? $attributes['target_point'] : null,
            parcelTemplate: self::parcelTemplate($body),
            codAmount: $cod > 0 ? $cod : null,
            insuranceAmount: $insurance > 0 ? $insurance : null,
            currency: $currencies[0] ?? null,
        );
    }

    /**
     * The ShipX request body for one locker parcel.
     *
     * @return array<string, mixed>
     *
     * @throws ShipmentOperationFailed
     */
    public function payload(ShipmentRequest $request): array
    {
        $order = $request->order;
        $target = $request->targetPointCode ?? throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.missing_target_point'));
        $method = SendingMethod::tryFrom((string) $request->sendingMethod) ?? $this->settings->sendingMethod();
        $template = ParcelTemplate::tryFrom((string) $request->parcelTemplate) ?? $this->settings->parcelTemplate();

        // Known only while the order travels as one parcel (one shipping line), whichever line
        // that is; with several lines the products of each cannot be told apart.
        $weight = $this->parcels->weightGrams($order);

        if ($weight !== null && $weight > ParcelTemplate::MAX_WEIGHT_GRAMS) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.too_heavy', [
                'weight' => number_format($weight / 1000, 2, ',', ' '),
                'max' => number_format(ParcelTemplate::MAX_WEIGHT_GRAMS / 1000, 0, ',', ' '),
            ]));
        }

        $customAttributes = ['target_point' => $target, 'sending_method' => $method->value];
        $dropoff = $this->settings->dropoffPoint();

        if ($method->usesDropoffPoint() && $dropoff !== null) {
            $customAttributes['dropoff_point'] = $dropoff;
        }

        if ($method === SendingMethod::Pop && $dropoff === null) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.missing_dropoff_point'));
        }

        $payload = [
            'receiver' => $this->receiver($order),
            'parcels' => ['template' => $template->value],
            'custom_attributes' => $customAttributes,
            'service' => self::SERVICE,
            'reference' => self::shipXReference($request->reference),
        ];

        $sender = $this->sender();

        if ($sender !== null) {
            $payload['sender'] = $sender;
        }

        $cod = $this->cashOnDelivery($request);
        $insurance = max($request->insuranceAmount ?? 0, $cod ?? 0);

        if ($cod !== null) {
            $payload['cod'] = ['amount' => self::majorUnits($cod), 'currency' => InPostLockerHandler::CASH_ON_DELIVERY_CURRENCY];
        }

        if ($insurance > 0) {
            // InPost insures in PLN only; the amounts are minor units of the order currency.
            if (strtoupper($request->currency) !== InPostLockerHandler::CASH_ON_DELIVERY_CURRENCY) {
                throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.insurance_currency'));
            }

            $payload['insurance'] = ['amount' => self::majorUnits($insurance), 'currency' => InPostLockerHandler::CASH_ON_DELIVERY_CURRENCY];
        }

        return $payload;
    }

    /**
     * What ShipX says about the shipment now. Before a tracking number exists (or while it is
     * still being created) that is GET /v1/shipments/{id}, recorded as one event only when the
     * status changed, stamped with ShipX's updated_at, so a repeated call adds nothing. Later
     * it is the tracking history (GET /v1/tracking/{number}) with InPost's own timestamps. A
     * tracking 404 falls back to the shipment endpoint only for a Confirmed parcel with no
     * tracking history yet; for any other it means "nothing new".
     *
     * @throws ShipmentOperationFailed
     */
    public function track(Shipment $shipment): TrackingResult
    {
        $externalId = $shipment->external_id ?? throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.no_external_id'));
        $trackingNumber = $shipment->tracking_number;

        if ($trackingNumber !== null && $trackingNumber !== '' && $shipment->status !== ShipmentStatus::Created) {
            try {
                return $this->trackingHistory($this->client->tracking($trackingNumber));
            } catch (ShipXException $exception) {
                if ($exception->httpStatus !== 404) {
                    throw ShipmentOperationFailed::carrier($exception->adminMessage(), transient: !$exception->isRejection());
                }

                if ($shipment->status !== ShipmentStatus::Confirmed || $this->hasTrackingHistory($shipment)) {
                    return new TrackingResult([]);
                }
            }
        }

        try {
            $body = $this->client->shipment($externalId);
        } catch (ShipXException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage(), transient: !$exception->isRejection());
        }

        return $this->shipmentState($shipment, $externalId, $body);
    }

    /**
     * An InPost return (registered through the Returns API, so unknown to the ShipX shipment
     * endpoints) is tracked by its tracking number only. A 404 means InPost has no scan yet.
     *
     * @throws ShipmentOperationFailed
     */
    public function trackReturn(Shipment $return): TrackingResult
    {
        $trackingNumber = $return->tracking_number;

        if ($trackingNumber === null || $trackingNumber === '') {
            return new TrackingResult([]);
        }

        try {
            return $this->trackingHistory($this->client->tracking($trackingNumber));
        } catch (ShipXException $exception) {
            if ($exception->httpStatus === 404) {
                return new TrackingResult([]);
            }

            throw ShipmentOperationFailed::carrier($exception->adminMessage(), transient: !$exception->isRejection());
        }
    }

    /**
     * Why ShipX could not take the parcel (every offer unavailable), or null.
     *
     * @param  array<string, mixed>  $body
     */
    public function failureReason(array $body): ?string
    {
        if (!in_array($body['status'] ?? null, ['created', 'offers_prepared'], true)) {
            return null;
        }

        $offers = $body['offers'] ?? null;

        if (!is_array($offers) || $offers === []) {
            return null;
        }

        $reasons = [];

        foreach ($offers as $offer) {
            if (!is_array($offer) || ($offer['status'] ?? null) !== 'unavailable') {
                return null;
            }

            $reasons[] = ShipXException::flatten(is_array($offer['unavailability_reasons'] ?? null) ? $offer['unavailability_reasons'] : []);
        }

        $reasons = array_values(array_unique(array_filter($reasons)));

        return __('inpost::shipx.errors.offers_unavailable', ['reasons' => $reasons === [] ? '-' : implode('; ', $reasons)]);
    }

    /**
     * @throws ShipmentOperationFailed
     */
    public function label(Shipment $shipment): ShipmentLabel
    {
        $format = $this->settings->labelFormat();

        try {
            $file = $this->client->label((string) $shipment->external_id, $format->value, $this->settings->labelType()->value);
        } catch (ShipXException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage());
        }

        $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($shipment->tracking_number ?? $shipment->external_id)) ?: (string) $shipment->id;

        return new ShipmentLabel($file->content, $file->contentType ?? $format->mimeType(), 'inpost-'.$name.'.'.$format->extension());
    }

    /**
     * @param  non-empty-list<Shipment>  $shipments
     *
     * @throws ShipmentOperationFailed
     */
    public function labels(array $shipments): ShipmentLabel
    {
        $format = $this->settings->labelFormat();
        $ids = array_map(static fn (Shipment $shipment): string => (string) $shipment->external_id, $shipments);

        try {
            $file = $this->client->labels($ids, $format->value, $this->settings->labelType()->value);
        } catch (ShipXException $exception) {
            throw ShipmentOperationFailed::carrier($exception->adminMessage());
        }

        $type = $file->contentType ?? $format->mimeType();
        $extension = str_contains($type, 'zip') ? 'zip' : $format->extension();

        return new ShipmentLabel($file->content, $type, 'inpost-labels-'.CarbonImmutable::now()->format('Ymd-His').'.'.$extension);
    }

    /**
     * ShipX deletes a cancelled shipment, so a 404 can mean an earlier cancel whose answer was
     * lost, or one made in the InPost Manager. It can also be a transient routing error, so it
     * is confirmed with GET /v1/shipments/{id}: only a second 404 (or a shipment ShipX shows as
     * 'canceled') counts as cancelled; a live shipment or a failed GET refuses with an error and
     * changes nothing.
     *
     * @return bool false when ShipX refuses (no longer cancellable)
     *
     * @throws ShipmentOperationFailed
     */
    public function cancel(Shipment $shipment): bool
    {
        $externalId = (string) $shipment->external_id;

        try {
            $this->client->cancelShipment($externalId);
        } catch (ShipXException $exception) {
            if ($exception->httpStatus === 404) {
                return $this->confirmGone($externalId);
            }

            if (in_array($exception->httpStatus, [400, 409, 422], true)) {
                return false;
            }

            throw ShipmentOperationFailed::carrier($exception->adminMessage());
        }

        return true;
    }

    /**
     * The GET behind a DELETE answered 404: true when ShipX does not know the shipment either,
     * or shows it canceled.
     *
     * @throws ShipmentOperationFailed when the shipment still exists or its state is unknown
     */
    private function confirmGone(string $externalId): bool
    {
        try {
            $body = $this->client->shipment($externalId);
        } catch (ShipXException $exception) {
            if ($exception->httpStatus === 404) {
                return true;
            }

            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.cancel_unconfirmed', ['id' => $externalId, 'error' => $exception->adminMessage()]));
        }

        $status = is_string($body['status'] ?? null) ? $body['status'] : '-';

        if ($status === 'canceled') {
            return true;
        }

        throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.cancel_still_exists', ['id' => $externalId, 'status' => $status]));
    }

    /**
     * @param  string  $externalId  The ShipX id $body was read for: a rejection is recorded only
     *                              while the row still points at it (not after a Retry).
     * @param  array<string, mixed>  $body
     */
    private function shipmentState(Shipment $shipment, string $externalId, array $body): TrackingResult
    {
        $status = is_string($body['status'] ?? null) ? $body['status'] : null;
        $trackingNumber = is_scalar($body['tracking_number'] ?? null) && (string) $body['tracking_number'] !== '' ? (string) $body['tracking_number'] : null;
        $occurredAt = self::time($body['updated_at'] ?? null) ?? self::time($body['created_at'] ?? null) ?? CarbonImmutable::now();
        $failure = $this->failureReason($body);

        if ($failure !== null) {
            // The rejection arrives after the create call: shipping-core records it (Failed, with
            // the reason); the event below only adds it to the history.
            app(ShipmentService::class)->markFailed($shipment, $failure, $externalId);

            return new TrackingResult([new TrackingEvent(self::OFFERS_UNAVAILABLE, $occurredAt, ShipmentStatus::Failed, ['source' => 'shipment'])], $trackingNumber);
        }

        if ($status === null || $status === $shipment->carrier_status) {
            return new TrackingResult([], $trackingNumber);
        }

        return new TrackingResult([new TrackingEvent($status, $occurredAt, ShipXStatusMap::toShipmentStatus($status), ['source' => 'shipment'])], $trackingNumber);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function trackingHistory(array $body): TrackingResult
    {
        $events = [];
        $details = is_array($body['tracking_details'] ?? null) ? $body['tracking_details'] : [];

        foreach ($details as $detail) {
            if (!is_array($detail) || !is_string($detail['status'] ?? null) || $detail['status'] === '') {
                continue;
            }

            $at = self::time($detail['datetime'] ?? null);

            if ($at === null) {
                continue;
            }

            $events[] = new TrackingEvent($detail['status'], $at, ShipXStatusMap::toShipmentStatus($detail['status']), array_filter([
                'source' => 'tracking',
                'origin_status' => is_scalar($detail['origin_status'] ?? null) ? (string) $detail['origin_status'] : null,
                'agency' => is_scalar($detail['agency'] ?? null) ? (string) $detail['agency'] : null,
            ], static fn (?string $value): bool => $value !== null));
        }

        return new TrackingResult($events);
    }

    /**
     * @param  list<string>  $deadIds  ShipX ids this shop already gave up on
     * @return array<string, mixed>|null
     *
     * @throws ShipXException when the lookup fails (outcome unknown)
     */
    private function existingShipment(string $reference, array $deadIds): ?array
    {
        // Any failure of the lookup (even a 4xx such as 429) proves nothing, so it propagates:
        // shipping-core then keeps the row claimed with "outcome unknown" instead of risking a
        // second parcel.
        $items = $this->client->shipmentsByReference($reference);

        foreach ($items as $item) {
            if (($item['reference'] ?? null) === $reference
                && ($item['status'] ?? null) !== 'canceled'
                && is_scalar($item['id'] ?? null)
                && !in_array((string) $item['id'], $deadIds, true)
                && $this->failureReason($item) === null) {
                /** @var array<string, mixed> $item */
                return $item;
            }
        }

        return null;
    }

    /**
     * ShipX ids already recorded on this order's rows that send the same (cut) reference: the
     * rejected ShipX shipments of a retried Failed row (meta previous_external_ids) and earlier
     * failed or cancelled rows of the same line. None of them may be picked up again by the
     * reference lookup.
     *
     * @return list<string>
     */
    private function deadShipmentIds(ShipmentRequest $request, string $reference): array
    {
        $ids = [];
        $rows = Shipment::query()
            ->where('order_id', $request->shipment->order_id)
            ->whereNotNull('reference')
            ->get(['reference', 'external_id', 'meta']);

        foreach ($rows as $row) {
            if (self::shipXReference((string) $row->reference) !== $reference) {
                continue;
            }

            $previous = $row->meta[ShipmentService::PREVIOUS_EXTERNAL_IDS] ?? [];

            foreach ([$row->external_id, ...(is_array($previous) ? $previous : [])] as $id) {
                if (is_scalar($id) && (string) $id !== '') {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Refuses a shipment found by reference that is not the parcel this request describes (an
     * order edited after the lost call, another line with the same reference): adopting it
     * would ship to the wrong locker or collect the wrong amount, and a new POST would make a
     * second parcel. A field ShipX did not return counts as different.
     *
     * @param  array<string, mixed>  $found
     * @param  array<string, mixed>  $payload
     *
     * @throws ShipmentOperationFailed
     */
    private function assertSameParcel(array $found, array $payload): void
    {
        $sent = is_array($payload['custom_attributes'] ?? null) ? $payload['custom_attributes'] : [];
        $foundAttributes = is_array($found['custom_attributes'] ?? null) ? $found['custom_attributes'] : [];
        $sentParcel = is_array($payload['parcels'] ?? null) ? $payload['parcels'] : [];
        $differences = [];

        if (($foundAttributes['target_point'] ?? null) !== ($sent['target_point'] ?? null)) {
            $differences[] = 'target_point';
        }

        if (self::parcelTemplate($found) !== ($sentParcel['template'] ?? null)) {
            $differences[] = 'parcel_template';
        }

        foreach (['cod', 'insurance'] as $field) {
            if (self::minorAmount($found[$field] ?? null) !== self::minorAmount($payload[$field] ?? null)) {
                $differences[] = $field;
            }
        }

        if ($differences !== []) {
            $id = is_scalar($found['id'] ?? null) ? (string) $found['id'] : '-';

            throw ShipmentOperationFailed::conflict(__('inpost::shipx.errors.reference_mismatch', [
                'id' => $id,
                'fields' => implode(', ', $differences),
                'adopt' => __('coreshop-shipping::shipments.actions.adopt_existing', ['carrier' => InPostLockerHandler::CARRIER_NAME, 'id' => $id]),
                'ignore' => __('coreshop-shipping::shipments.actions.ignore_existing', ['id' => $id]),
            ]), $id);
        }
    }

    /**
     * Whether InPost's public tracking has already reported on this shipment.
     */
    private function hasTrackingHistory(Shipment $shipment): bool
    {
        return ShipmentEvent::query()
            ->where('shipment_id', $shipment->getKey())
            ->where('is_local', false)
            ->where('payload->source', 'tracking')
            ->exists();
    }

    /**
     * The size of a ShipX shipment's only parcel: 'parcels' is a list in ShipX answers and an
     * object in the create request, so both are read. Null for none, several or no template.
     *
     * @param  array<string, mixed>  $shipment
     */
    private static function parcelTemplate(array $shipment): ?string
    {
        $parcels = $shipment['parcels'] ?? null;

        if (!is_array($parcels)) {
            return null;
        }

        if (array_is_list($parcels)) {
            $parcels = count($parcels) === 1 ? $parcels[0] : null;
        }

        return is_array($parcels) && is_string($parcels['template'] ?? null) ? $parcels['template'] : null;
    }

    /**
     * A ShipX money object ({amount, currency}, amount a number or a string) in minor units;
     * 0 for none.
     */
    private static function minorAmount(mixed $money): int
    {
        $amount = is_array($money) ? ($money['amount'] ?? null) : null;

        return is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
    }

    /**
     * The upper-case currency of a ShipX money object ({amount, currency}); null when it has none.
     */
    private static function moneyCurrency(mixed $money): ?string
    {
        $currency = is_array($money) ? ($money['currency'] ?? null) : null;

        return is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : null;
    }

    private static function shipXReference(string $reference): string
    {
        return mb_substr($reference, 0, self::MAX_REFERENCE_LENGTH);
    }

    /**
     * Only what the shop needs later goes into shipments.meta: the response echoes the
     * receiver's personal data, which is not kept. A shipment found by reference ($fromLookup)
     * is described by what ShipX has (its sending method may differ from today's default);
     * a new one by what was sent.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $payload
     */
    private function result(array $body, array $payload, bool $fromLookup = false): ShipmentResult
    {
        $status = is_string($body['status'] ?? null) ? $body['status'] : 'created';
        $trackingNumber = is_scalar($body['tracking_number'] ?? null) && (string) $body['tracking_number'] !== '' ? (string) $body['tracking_number'] : null;
        $source = $fromLookup ? $body : $payload;
        $attributes = is_array($source['custom_attributes'] ?? null) ? $source['custom_attributes'] : [];

        return new ShipmentResult(
            externalId: (string) $body['id'],
            status: ShipXStatusMap::toShipmentStatus($status) ?? ShipmentStatus::Created,
            carrierStatus: $status,
            trackingNumber: $trackingNumber,
            raw: array_filter([
                'id' => (string) $body['id'],
                'status' => $status,
                'service' => self::SERVICE,
                'reference' => $source['reference'] ?? null,
                'sending_method' => $attributes['sending_method'] ?? null,
                'target_point' => $attributes['target_point'] ?? null,
                'dropoff_point' => $attributes['dropoff_point'] ?? null,
                'parcel_template' => self::parcelTemplate($source),
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ShipmentOperationFailed
     */
    private function receiver(Order $order): array
    {
        $email = is_string($order->contact_email) && trim($order->contact_email) !== '' ? trim($order->contact_email) : null;
        $email ??= $order->user instanceof User ? $order->user->email : null;

        if ($email === null) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.receiver_email'));
        }

        $phone = self::phone($order->phone) ?? throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.receiver_phone'));

        $receiver = [
            'first_name' => trim((string) $order->first_name),
            'last_name' => trim((string) $order->family_name),
            'email' => $email,
            'phone' => $phone,
        ];

        if ($order->is_company && is_string($order->company_name) && trim($order->company_name) !== '') {
            $receiver['company_name'] = trim($order->company_name);
        }

        return $receiver;
    }

    /**
     * The settings page's sender, or null while it is incomplete (ShipX then uses the
     * organization's own data; shipping:doctor warns until it is complete).
     *
     * @return array<string, mixed>|null
     */
    private function sender(): ?array
    {
        if (!$this->settings->senderIsComplete()) {
            return null;
        }

        $sender = $this->settings->sender();
        $name = (string) $sender['name'];
        $lastSpace = mb_strrpos($name, ' ');

        return array_filter([
            'name' => $sender['company'] ?? $name,
            'company_name' => $sender['company'],
            'first_name' => $lastSpace === false ? ($name !== '' ? $name : null) : mb_substr($name, 0, $lastSpace),
            'last_name' => $lastSpace === false ? null : mb_substr($name, $lastSpace + 1),
            'email' => $sender['email'],
            'phone' => self::phone($sender['phone']),
            'address' => [
                'street' => $sender['street'],
                'building_number' => $sender['building_number'],
                'city' => $sender['city'],
                'post_code' => $sender['postcode'],
                'country_code' => 'PL',
            ],
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * Cash to collect, grosze, or null. Only for an unpaid order paid with the on-delivery
     * method of this handler (coreshop-shipping.payment_rules.on_delivery_by_handler
     * ['inpost_locker'], "pay at the locker"; never courier cash on delivery), in PLN, within
     * the COD limit. The same rule as ShipmentService::collectsOnDelivery(); shipping-core already
     * capped the amount so all parcels of the order together collect at most its total.
     *
     * @throws ShipmentOperationFailed
     */
    private function cashOnDelivery(ShipmentRequest $request): ?int
    {
        $amount = $request->codAmount;

        if ($amount === null || $amount <= 0) {
            return null;
        }

        $byHandler = config('coreshop-shipping.payment_rules.on_delivery_by_handler');
        $lockerPaymentId = is_array($byHandler) && is_numeric($byHandler[InPostLockerHandler::KEY] ?? null) ? (int) $byHandler[InPostLockerHandler::KEY] : null;
        $order = $request->order;

        if ($order->paid || $lockerPaymentId === null || (int) $order->payment_method_id !== $lockerPaymentId) {
            throw ShipmentOperationFailed::carrier(__('inpost::shipx.errors.cod_not_on_delivery'));
        }

        if (strtoupper($request->currency) !== InPostLockerHandler::CASH_ON_DELIVERY_CURRENCY
            || !$this->settings->codEnabled()
            || $amount > InPostLockerHandler::codLimit($this->settings)) {
            throw ShipmentOperationFailed::cashOnDeliveryNotAllowed();
        }

        return $amount;
    }

    /**
     * A Polish phone number as ShipX wants it: 9 digits, no prefix (a "(0)" trunk prefix is
     * dropped first). Null when it is not one.
     */
    public static function phone(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', PhoneNumber::withoutTrunkZero($value)) ?? '';

        if (strlen($digits) === 11 && str_starts_with($digits, '48')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 13 && str_starts_with($digits, '0048')) {
            $digits = substr($digits, 4);
        }

        return strlen($digits) === 9 ? $digits : null;
    }

    private static function majorUnits(int $minor): float
    {
        return round($minor / 100, 2);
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
