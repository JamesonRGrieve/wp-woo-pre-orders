<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use DateTimeImmutable;
use WC_Order;
use WC_Product;
use WooPreOrders\MetaKeys;
use WooPreOrders\Payment;

/**
 * Releasing pre-orders. When a product stops being a pre-order (its release date passes, or someone turns it
 * off), each of its waiting orders whose pre-ordered products are all released moves on: a paid one to
 * processing (or completed, if nothing needs shipping), one paid on release to pending payment, with WooCommerce's
 * invoice email asking the customer to pay. Releases run in Action Scheduler: one at each release date, one when a
 * product with waiting orders is saved, and an hourly sweep for anything missed.
 */
final class Release
{
    public const GROUP = 'wp-woo-pre-orders';
    public const ACTION = 'wcpo_release_product';
    public const SWEEP = 'wcpo_release_sweep';
    private const SWEEP_SECONDS = 3600;
    private const BATCH = 50;

    public static function register(): void
    {
        add_action(self::ACTION, self::product(...));
        add_action(self::SWEEP, self::sweep(...));
        add_action('woocommerce_after_product_object_save', self::schedule(...));
        add_action('init', self::scheduleSweep(...));
    }

    public static function scheduleSweep(): void
    {
        if (function_exists('as_has_scheduled_action') && !as_has_scheduled_action(self::SWEEP, [], self::GROUP)) {
            as_schedule_recurring_action(time() + self::SWEEP_SECONDS, self::SWEEP_SECONDS, self::SWEEP, [], self::GROUP);
        }
    }

    /** After a product is saved: a release at its release date, or now if it has waiting orders and isn't a pre-order any more. */
    public static function schedule(mixed $product): void
    {
        if (!$product instanceof WC_Product || !function_exists('as_schedule_single_action')) {
            return;
        }
        $args = [$product->get_id()];
        as_unschedule_all_actions(self::ACTION, $args, self::GROUP);
        $preOrder = PreOrders::get($product);
        if ($preOrder !== null && $preOrder->endsOnRelease && $preOrder->releaseDate !== null && $preOrder->activeAt(new DateTimeImmutable('now'))) {
            as_schedule_single_action($preOrder->releaseDate->getTimestamp(), self::ACTION, $args, self::GROUP);
        } elseif (($preOrder === null || !$preOrder->activeAt(new DateTimeImmutable('now'))) && PreOrders::ordered($product) > 0) {
            as_enqueue_async_action(self::ACTION, $args, self::GROUP);
        }
    }

    /** Moves on every waiting order of a product that has nothing else to wait for. */
    public static function product(mixed $productId): void
    {
        if (!is_numeric($productId)) {
            return;
        }
        foreach (self::waitingOrders([Orders::PRODUCT_META => (string) (int) $productId]) as $order) {
            self::order($order);
        }
    }

    public static function sweep(): void
    {
        foreach (self::waitingOrders([]) as $order) {
            self::order($order);
        }
    }

    /** Whether any pre-ordered product of the order is still a pre-order. */
    public static function waiting(WC_Order $order): bool
    {
        $now = new DateTimeImmutable('now');
        $rows = $order->get_meta(Orders::PRODUCT_META, false);
        foreach (is_array($rows) ? $rows : [] as $meta) {
            $id = is_object($meta) && isset($meta->value) && is_numeric($meta->value) ? (int) $meta->value : 0;
            $product = $id > 0 ? wc_get_product($id) : null;
            $preOrder = $product instanceof WC_Product ? PreOrders::get($product) : null;
            if ($preOrder !== null && $preOrder->activeAt($now)) {
                return true;
            }
        }

        return false;
    }

    public static function order(WC_Order $order): void
    {
        if (!$order->has_status(Orders::STATUS) || self::waiting($order)) {
            return;
        }
        if ($order->get_meta(MetaKeys::ORDER_PAYMENT) === Payment::OnRelease->value) {
            $order->update_status('pending', __('Pre-order released: waiting for payment.', 'wp-woo-pre-orders'));
            $emails = WC()->mailer()->get_emails();
            $invoice = $emails['WC_Email_Customer_Invoice'] ?? null;
            if (is_object($invoice) && method_exists($invoice, 'trigger')) {
                $invoice->trigger($order->get_id(), $order);
            }

            return;
        }
        $order->update_status($order->needs_processing() ? 'processing' : 'completed', __('Pre-order released.', 'wp-woo-pre-orders'));
    }

    /**
     * The order ids of a wc_get_orders() result asked for with `return => ids`.
     *
     * @return list<int>
     */
    private static function ids(mixed $result): array
    {
        return is_array($result) ? array_values(array_filter($result, is_int(...))) : [];
    }

    /**
     * Every order waiting as "Pre-ordered" (with the given meta), read as ids first so that releasing some
     * doesn't shift the pages still to read.
     *
     * @param array<string, string> $meta
     * @return list<WC_Order>
     */
    private static function waitingOrders(array $meta): array
    {
        $query = ['status' => [Orders::STATUS], 'limit' => self::BATCH, 'type' => 'shop_order', 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC'];
        foreach ($meta as $key => $value) {
            $query['meta_query'] = [['key' => $key, 'value' => $value, 'compare' => '=']];
        }
        $ids = [];
        for ($page = 1; ; ++$page) {
            $batch = self::ids(wc_get_orders([...$query, 'paged' => $page]));
            $ids = [...$ids, ...$batch];
            if (count($batch) < self::BATCH) {
                break;
            }
        }
        $orders = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if ($order instanceof WC_Order) {
                $orders[] = $order;
            }
        }

        return $orders;
    }
}
