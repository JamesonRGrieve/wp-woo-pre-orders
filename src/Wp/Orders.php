<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WooPreOrders\MetaKeys;
use WooPreOrders\Payment;

/**
 * Orders holding pre-ordered items: they carry the "Pre-ordered" status until every pre-ordered product is
 * released, which counts the units against each product's limit. Each pre-ordered product's id is kept on the
 * order (one `_wcpo_product` meta row each) so its waiting orders can be found at release.
 */
final class Orders
{
    public const STATUS = 'pre-ordered';
    public const PRODUCT_META = '_wcpo_product';
    private const UNCOUNTED = '_wcpo_uncounted';
    private const DOMAIN = 'wp-woo-pre-orders';

    public static function register(): void
    {
        add_action('init', self::registerStatus(...));
        add_filter('wc_order_statuses', self::statuses(...));
        add_action('woocommerce_checkout_create_order_line_item', self::markLine(...), 10, 4);
        add_action('woocommerce_checkout_order_created', self::markOrder(...));
        add_action('woocommerce_store_api_checkout_order_processed', self::markOrder(...));
        add_filter('woocommerce_payment_complete_order_status', self::paidStatus(...), 100, 3);
        foreach (['cancelled', 'refunded', 'failed'] as $status) {
            add_action("woocommerce_order_status_{$status}", self::uncount(...), 10, 2);
        }
    }

    public static function registerStatus(): void
    {
        register_post_status('wc-' . self::STATUS, [
            'label' => __('Pre-ordered', self::DOMAIN),
            'public' => false,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            /* translators: %s: number of orders */
            'label_count' => _n_noop('Pre-ordered <span class="count">(%s)</span>', 'Pre-ordered <span class="count">(%s)</span>', self::DOMAIN),
        ]);
    }

    /**
     * @param mixed $statuses
     * @return mixed
     */
    public static function statuses(mixed $statuses): mixed
    {
        if (is_array($statuses)) {
            $statuses['wc-' . self::STATUS] = __('Pre-ordered', self::DOMAIN);
        }

        return $statuses;
    }

    public static function markLine(mixed $item, mixed $cartItemKey, mixed $values, mixed $order): void
    {
        if (!$item instanceof WC_Order_Item_Product) {
            return;
        }
        $product = $item->get_product();
        $active = $product instanceof WC_Product ? PreOrders::active($product) : null;
        if ($active !== null) {
            $item->add_meta_data(MetaKeys::ITEM_RELEASE_DATE, $active[0]->releaseDate?->format('Y-m-d') ?? '', true);
            $item->add_meta_data(self::PRODUCT_META, (string) $active[1]->get_id(), true);
        }
    }

    /** Marks a new order as a pre-order and counts its units against each product's limit (once per order). */
    public static function markOrder(mixed $order): void
    {
        if (!$order instanceof WC_Order || $order->get_meta(MetaKeys::ORDER_PREORDER) === MetaKeys::YES) {
            return;
        }
        $units = [];
        $payment = Payment::Upfront;
        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $owner = $item->get_meta(self::PRODUCT_META);
            $product = $item->get_product();
            if (!is_string($owner) || $owner === '' || !$product instanceof WC_Product) {
                continue;
            }
            $units[$owner] = ($units[$owner] ?? 0) + $item->get_quantity();
            $active = PreOrders::active($product);
            if ($active !== null && $active[0]->payment === Payment::OnRelease) {
                $payment = Payment::OnRelease;
            }
        }
        if ($units === []) {
            return;
        }
        $order->update_meta_data(MetaKeys::ORDER_PREORDER, MetaKeys::YES);
        $order->update_meta_data(MetaKeys::ORDER_PAYMENT, $payment->value);
        foreach (array_keys($units) as $productId) {
            $order->add_meta_data(self::PRODUCT_META, (string) $productId);
        }
        $order->save();
        foreach ($units as $productId => $quantity) {
            Counter::add((int) $productId, (int) $quantity);
        }
    }

    /** A cancelled, refunded or failed pre-order gives its units back to each product's limit (once). */
    public static function uncount(mixed $orderId, mixed $order = null): void
    {
        $order = $order instanceof WC_Order ? $order : (is_numeric($orderId) ? wc_get_order((int) $orderId) : null);
        if (!$order instanceof WC_Order || $order->get_meta(MetaKeys::ORDER_PREORDER) !== MetaKeys::YES
            || $order->get_meta(self::UNCOUNTED) === MetaKeys::YES) {
            return;
        }
        $units = [];
        foreach ($order->get_items() as $item) {
            $owner = $item instanceof WC_Order_Item_Product ? $item->get_meta(self::PRODUCT_META) : '';
            if ($item instanceof WC_Order_Item_Product && is_string($owner) && $owner !== '') {
                $units[$owner] = ($units[$owner] ?? 0) + $item->get_quantity();
            }
        }
        $order->update_meta_data(self::UNCOUNTED, MetaKeys::YES);
        $order->save_meta_data();
        foreach ($units as $productId => $quantity) {
            Counter::add((int) $productId, -$quantity);
        }
    }

    /** A pre-order that is paid (or needs no payment yet) waits as "Pre-ordered" instead of processing. */
    public static function paidStatus(mixed $status, mixed $orderId, mixed $order = null): mixed
    {
        $order = $order instanceof WC_Order ? $order : (is_numeric($orderId) ? wc_get_order((int) $orderId) : null);
        if (!$order instanceof WC_Order || $order->get_meta(MetaKeys::ORDER_PREORDER) !== MetaKeys::YES) {
            return $status;
        }

        return Release::waiting($order) ? self::STATUS : $status;
    }
}
