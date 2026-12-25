<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Session;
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
    /** On an older order, whose units aren't written on it: they were given back. */
    private const UNCOUNTED = '_wcpo_uncounted';
    private const DOMAIN = 'wp-woo-pre-orders';

    public static function register(): void
    {
        add_action('init', self::registerStatus(...));
        add_filter('wc_order_statuses', self::statuses(...));
        add_action('woocommerce_checkout_create_order_line_item', self::markLine(...), 10, 4);
        add_action('woocommerce_checkout_order_created', self::markOrder(...));
        add_action('woocommerce_store_api_checkout_order_processed', self::markOrder(...));
        add_filter('woocommerce_order_needs_payment', self::needsPayment(...), 100, 2);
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

    /**
     * Marks a new order as a pre-order and takes its units from each product's limit, before anybody pays. When a payment
     * is tried again the same order comes back, perhaps with other quantities: only the difference is taken then.
     *
     * @throws RouteException when fewer are left than ordered; both checkouts show its text, and nothing is paid
     */
    public static function markOrder(mixed $order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        $units = self::units($order);
        if ($units === [] && $order->get_meta(MetaKeys::ORDER_PREORDER) !== MetaKeys::YES) {
            return;
        }
        self::take($order, $units);
        $order->update_meta_data(MetaKeys::ORDER_PREORDER, $units === [] ? MetaKeys::NO : MetaKeys::YES);
        $order->update_meta_data(MetaKeys::ORDER_PAYMENT, self::payment($order)->value);
        $order->delete_meta_data(self::PRODUCT_META);
        foreach (array_keys($units) as $productId) {
            $order->add_meta_data(self::PRODUCT_META, (string) $productId);
        }
        $order->save();
    }

    /** Until its release an order that is paid on release has nothing to pay, which the block checkout asks of the order itself. */
    public static function needsPayment(mixed $needs, mixed $order): mixed
    {
        return $needs === true && $order instanceof WC_Order ? self::payment($order) !== Payment::OnRelease : $needs;
    }

    /** A cancelled, refunded or failed pre-order gives its units back to each product's limit (once). */
    public static function uncount(mixed $orderId, mixed $order = null): void
    {
        $order = $order instanceof WC_Order ? $order : (is_numeric($orderId) ? wc_get_order((int) $orderId) : null);
        if ($order instanceof WC_Order && $order->get_meta(MetaKeys::ORDER_PREORDER) === MetaKeys::YES) {
            self::take($order, []);
        }
    }

    /**
     * The units held by the order this visitor is still paying for: they are theirs, not somebody else's.
     *
     * @return array<int, int> product id => units
     */
    public static function held(): array
    {
        /** @var WC_Session|null $session */
        $session = WC()->session;
        if ($session === null) {
            return [];
        }
        $held = [];
        foreach (['order_awaiting_payment', 'store_api_draft_order'] as $key) {
            $id = $session->get($key);
            $order = is_numeric($id) && (int) $id > 0 ? wc_get_order((int) $id) : null;
            if ($order instanceof WC_Order && $order->has_status(['pending', 'failed', 'checkout-draft'])) {
                $held[$order->get_id()] = self::counted($order);
            }
        }
        $units = [];
        foreach ($held as $counted) {
            foreach ($counted as $productId => $quantity) {
                $units[$productId] = ($units[$productId] ?? 0) + $quantity;
            }
        }

        return $units;
    }

    /** What a visitor is told who wants more than are left. */
    public static function full(WC_Product $product, int $left): string
    {
        return $left === 0
            /* translators: %s: product name */
            ? sprintf(__('%s can no longer be pre-ordered: all of them are taken.', self::DOMAIN), $product->get_name())
            /* translators: 1: number of units, 2: product name */
            : sprintf(__('Only %1$d of %2$s can still be pre-ordered.', self::DOMAIN), $left, $product->get_name());
    }

    /**
     * Makes the units an order holds these: takes what is new, all of it or none, and gives back the rest.
     *
     * @param array<int, int> $units product id => units
     * @throws RouteException when fewer are left
     */
    private static function take(WC_Order $order, array $units): void
    {
        $before = self::counted($order);
        $taken = [];
        foreach ($units as $productId => $quantity) {
            $more = $quantity - ($before[$productId] ?? 0);
            $product = $more > 0 ? wc_get_product($productId) : null;
            if (!$product instanceof WC_Product) {
                continue;
            }
            $limit = PreOrders::get($product)?->limit;
            if (Counter::change($productId, $more, $limit)) {
                $taken[$productId] = $more;
                continue;
            }
            foreach ($taken as $id => $back) {
                Counter::change($id, -$back);
            }
            throw new RouteException('wcpo_over_limit', esc_html(self::full($product, self::left($productId, $limit ?? 0))), 409);
        }
        foreach ($before as $productId => $quantity) {
            Counter::change($productId, min(0, ($units[$productId] ?? 0) - $quantity));
        }
        $order->update_meta_data(MetaKeys::ORDER_COUNTED, (string) wp_json_encode((object) $units));
        $order->save_meta_data();
    }

    /** How many are left at this moment: another order may have taken some since the product was read. */
    private static function left(int $productId, int $limit): int
    {
        $product = wc_get_product($productId);

        return $product instanceof WC_Product ? max(0, $limit - PreOrders::ordered($product)) : 0;
    }

    /**
     * The units an order holds now. An order made before they were written on it holds what its lines say.
     *
     * @return array<int, int> product id => units
     */
    private static function counted(WC_Order $order): array
    {
        $stored = $order->get_meta(MetaKeys::ORDER_COUNTED);
        if (!is_string($stored) || $stored === '') {
            $holds = $order->get_meta(MetaKeys::ORDER_PREORDER) === MetaKeys::YES && $order->get_meta(self::UNCOUNTED) !== MetaKeys::YES;

            return $holds ? self::units($order) : [];
        }
        $units = [];
        $decoded = json_decode($stored, true);
        foreach (is_array($decoded) ? $decoded : [] as $productId => $quantity) {
            if (is_int($productId) && is_int($quantity)) {
                $units[$productId] = $quantity;
            }
        }

        return $units;
    }

    /** @return array<int, int> the pre-ordered units on an order's lines, by the product that carries the settings */
    private static function units(WC_Order $order): array
    {
        $units = [];
        foreach ($order->get_items() as $item) {
            $owner = $item instanceof WC_Order_Item_Product ? $item->get_meta(self::PRODUCT_META) : '';
            if ($item instanceof WC_Order_Item_Product && is_numeric($owner)) {
                $units[(int) $owner] = ($units[(int) $owner] ?? 0) + (int) $item->get_quantity();
            }
        }

        return $units;
    }

    private static function payment(WC_Order $order): Payment
    {
        foreach ($order->get_items() as $item) {
            $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
            if ($product instanceof WC_Product && Storefront::payment($product) === Payment::OnRelease) {
                return Payment::OnRelease;
            }
        }

        return Payment::Upfront;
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
