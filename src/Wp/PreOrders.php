<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use DateTimeImmutable;
use InvalidArgumentException;
use WC_Product;
use WC_Product_Variation;
use WooPreOrders\MetaKeys;
use WooPreOrders\PreOrder;

/**
 * The plugin's PHP API: read and write the pre-order settings of a product or variation. Writes are idempotent:
 * applying the settings a product already has changes nothing and saves nothing.
 *
 * ```php
 * use WooPreOrders\Payment;
 * use WooPreOrders\PreOrder;
 * use WooPreOrders\Wp\PreOrders;
 *
 * PreOrders::set($productId, new PreOrder(new DateTimeImmutable('2027-03-01T00:00:00Z'), 'Ships {date}', 50, Payment::Upfront));
 * PreOrders::set($productId, null); // no longer a pre-order: its waiting orders are released
 * ```
 */
final class PreOrders
{
    /** The settings stored on this product or variation itself; null when it isn't a pre-order. */
    public static function get(WC_Product $product): ?PreOrder
    {
        return PreOrder::fromMeta(static fn(string $key): mixed => $product->get_meta($key, true, 'edit'));
    }

    /**
     * The settings the store enforces now: the variation's own, else its product's, and only while active.
     *
     * @return array{0: PreOrder, 1: WC_Product}|null the settings and the product they are on (for its count)
     */
    public static function active(WC_Product $product, ?DateTimeImmutable $now = null): ?array
    {
        $now ??= new DateTimeImmutable('now');
        $own = self::get($product);
        if ($own !== null) {
            return $own->activeAt($now) ? [$own, $product] : null;
        }
        if (!$product instanceof WC_Product_Variation) {
            return null;
        }
        $parent = wc_get_product($product->get_parent_id());
        $inherited = $parent instanceof WC_Product ? self::get($parent) : null;

        return $parent instanceof WC_Product && $inherited !== null && $inherited->activeAt($now) ? [$inherited, $parent] : null;
    }

    /** Units already on pre-orders of this product (the one carrying the settings). */
    public static function ordered(WC_Product $product): int
    {
        $count = $product->get_meta(MetaKeys::ORDERED, true, 'edit');

        return is_numeric($count) ? max(0, (int) $count) : 0;
    }

    /**
     * Puts the settings on the product object without saving it; null removes them. The count of units already
     * pre-ordered is kept. Saving the product (re)schedules its release.
     *
     * @return bool whether anything changed
     */
    public static function apply(WC_Product $product, ?PreOrder $preOrder): bool
    {
        $current = self::get($product);
        if ($current === null ? $preOrder === null : ($preOrder !== null && $current->equals($preOrder))) {
            return false;
        }
        $values = $preOrder?->toMeta() ?? array_fill_keys(MetaKeys::SETTINGS, null);
        foreach ($values as $key => $value) {
            if ($value === null) {
                $product->delete_meta_data($key);
            } else {
                $product->update_meta_data($key, $value);
            }
        }

        return true;
    }

    /**
     * Sets the settings of a product or variation by id and saves it, only when they differ.
     *
     * @api
     *
     * @return bool whether it was saved
     * @throws InvalidArgumentException for an id that isn't a product or variation
     */
    public static function set(int $productId, ?PreOrder $preOrder): bool
    {
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product) {
            throw new InvalidArgumentException("No product or variation {$productId}.");
        }
        if (!self::apply($product, $preOrder)) {
            return false;
        }
        $product->save();

        return true;
    }
}
