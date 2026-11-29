<?php

declare(strict_types=1);

namespace Core45\InPost\Http\Controllers;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Returns\InPostReturns;
use Core45\InPost\Returns\ReturnsClient;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /inpost/returns/{shipment}/label: the customer's InPost return label, behind a temporary
 * signed URL (the 'signed' middleware answers 403 to an unsigned, altered or expired link).
 * The label is fetched from InPost by tracking number and streamed, never stored or cached,
 * always as application/pdf. A validly signed link that cannot be served (not an InPost
 * return, no tracking number yet, cancelled or failed, Returns switched off) answers 410
 * Gone, never 404, so the signed URL never reaches the 404 log.
 */
final class ReturnLabelController
{
    public function __invoke(string $shipment, InPostReturns $returns): Response
    {
        $return = Shipment::query()->find((int) $shipment);

        if (!$return instanceof Shipment
            || !$return->is_return
            || $return->handler !== InPostLockerHandler::KEY
            || !is_string($return->tracking_number) || $return->tracking_number === ''
            || in_array($return->status, [ShipmentStatus::Cancelled, ShipmentStatus::Failed], true)
            || !ReturnsClient::isConfigured()) {
            abort(Response::HTTP_GONE);
        }

        try {
            $label = $returns->label($return);
        } catch (ShipmentOperationFailed $exception) {
            Log::warning('inpost: return label could not be fetched', ['shipment_id' => $return->id, 'message' => mb_substr($exception->getMessage(), 0, 300)]);

            return new Response(__('inpost::returns.label.unavailable'), Response::HTTP_SERVICE_UNAVAILABLE, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
                'Retry-After' => '300',
            ]);
        }

        $filename = basename(str_replace('\\', '/', $label->filename));

        return new Response($label->content, Response::HTTP_OK, [
            'Content-Type' => InPostReturns::LABEL_MIME_TYPE,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, 'return-label.pdf'),
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
