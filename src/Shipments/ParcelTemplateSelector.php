<?php

declare(strict_types=1);

namespace Core45\InPost\Shipments;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipping;
use Core45\InPost\Enums\ParcelTemplate;

/**
 * Picks the smallest locker size that fits an order's products, from the product dimensions
 * (width_mm, height_mm, depth_mm) and weight (unit_weight_g).
 *
 * Only for an order that travels as one parcel (exactly one shipping line): the selector does
 * not read order_items.shipment_line_key (orders placed before shipping-core wrote it have
 * none), so the products of a separately shipped line are not told apart from the bulk ones. Anything unknown (a product without dimensions or weight, several shipping lines)
 * answers null and the shop's default size applies.
 */
final class ParcelTemplateSelector
{
    public function forOrder(Order $order): ?ParcelTemplate
    {
        $items = $this->physicalItems($order);

        if ($items === null) {
            return null;
        }

        $volume = 0;
        $boxes = [];

        foreach ($items as [$product, $quantity]) {
            $dimensions = [(int) $product->width_mm, (int) $product->height_mm, (int) $product->depth_mm];

            if (min($dimensions) <= 0) {
                return null;
            }

            sort($dimensions);
            [$smallest, $middle, $largest] = $dimensions;
            $boxes[] = [$smallest, $middle, $largest];
            $volume += $smallest * $middle * $largest * $quantity;
        }

        $weight = $this->weightGrams($order);

        if ($weight !== null && $weight > ParcelTemplate::MAX_WEIGHT_GRAMS) {
            return null;
        }

        foreach (ParcelTemplate::cases() as $template) {
            if ($volume <= $template->volume() && $this->everyBoxFits($boxes, $template->dimensions())) {
                return $template;
            }
        }

        return null;
    }

    /**
     * Total weight in grams of an order shipped as one parcel; null when any product has no
     * weight or the order has several shipping lines.
     */
    public function weightGrams(Order $order): ?int
    {
        $items = $this->physicalItems($order);

        if ($items === null) {
            return null;
        }

        $grams = 0;

        foreach ($items as [$product, $quantity]) {
            $unit = (int) $product->unit_weight_g;

            if ($unit <= 0) {
                return null;
            }

            $grams += $unit * $quantity;
        }

        return $grams;
    }

    /**
     * @return list<array{Product, int}>|null null when the order is not a single parcel or has no products
     */
    private function physicalItems(Order $order): ?array
    {
        $items = OrderItem::query()->where('order_id', $order->getKey())->get();

        if ($items->where('itemable_type', Shipping::class)->count() !== 1) {
            return null;
        }

        $products = $items->filter(static fn (OrderItem $item): bool => $item->itemable_type === Product::class && !$item->is_virtual);

        if ($products->isEmpty()) {
            return null;
        }

        $models = Product::query()->whereIn('id', $products->pluck('itemable_id')->filter()->unique()->all())->get()->keyBy('id');
        $result = [];

        foreach ($products as $item) {
            $product = $models->get($item->itemable_id);

            if (!$product instanceof Product) {
                return null;
            }

            $result[] = [$product, max(1, (int) $item->quantity)];
        }

        return $result;
    }

    /**
     * @param  list<array{int, int, int}>  $boxes  each sorted ascending
     * @param  array{int, int, int}  $template  sorted ascending
     */
    private function everyBoxFits(array $boxes, array $template): bool
    {
        return array_all($boxes, fn ($box) => !($box[0] > $template[0] || $box[1] > $template[1] || $box[2] > $template[2]));
    }
}
