<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use DateTimeImmutable;
use WC_Product;
use WooPreOrders\CartRules;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WooPreOrders\Read;

/**
 * A pre-order on the storefront: it can be bought while out of stock (up to its limit), shows its message and
 * a "Pre-order" button, can't share a cart with items paid differently, and needs no payment at checkout when
 * every line is paid on release.
 */
final class Storefront
{
    private const DOMAIN = 'wp-woo-pre-orders';

    public static function register(): void
    {
        add_filter('woocommerce_product_is_in_stock', self::inStock(...), 100, 2);
        add_filter('woocommerce_product_backorders_allowed', self::backorders(...), 100, 3);
        add_filter('woocommerce_get_availability_text', self::availability(...), 100, 2);
        add_filter('woocommerce_product_single_add_to_cart_text', self::buttonText(...), 100, 2);
        add_filter('woocommerce_product_add_to_cart_text', self::buttonText(...), 100, 2);
        add_filter('woocommerce_add_to_cart_validation', self::addToCart(...), 100, 4);
        add_action('woocommerce_check_cart_items', self::check(...), 10, 0);
        add_filter('woocommerce_cart_needs_payment', self::needsPayment(...), 100, 1);
    }

    public static function inStock(mixed $inStock, mixed $product): mixed
    {
        if ($inStock === true || !$product instanceof WC_Product) {
            return $inStock;
        }
        $active = PreOrders::active($product);

        return $active === null ? $inStock : self::left($active[0], $active[1]) !== 0;
    }

    public static function backorders(mixed $allowed, mixed $productId, mixed $product = null): mixed
    {
        return $allowed === true || !$product instanceof WC_Product ? $allowed : PreOrders::active($product) !== null;
    }

    public static function availability(mixed $text, mixed $product): mixed
    {
        if (!$product instanceof WC_Product) {
            return $text;
        }
        $active = PreOrders::active($product);
        if ($active === null) {
            return $text;
        }
        [$preOrder, $owner] = $active;
        if (self::left($preOrder, $owner) === 0) {
            return __('Pre-orders are full', self::DOMAIN);
        }

        return $preOrder->messageText(self::formatDate(...)) ?? ($preOrder->releaseDate === null
            ? __('Available for pre-order', self::DOMAIN)
            : sprintf(
                /* translators: %s: release date */
                __('Available for pre-order. Ships %s.', self::DOMAIN),
                self::formatDate($preOrder->releaseDate),
            ));
    }

    public static function buttonText(mixed $text, mixed $product = null): mixed
    {
        return $product instanceof WC_Product && PreOrders::active($product) !== null ? __('Pre-order', self::DOMAIN) : $text;
    }

    public static function addToCart(mixed $passed, mixed $productId, mixed $quantity, mixed $variationId = 0): mixed
    {
        if ($passed !== true || !is_numeric($quantity)) {
            return $passed;
        }
        $id = is_numeric($variationId) && (int) $variationId > 0 ? (int) $variationId : (is_numeric($productId) ? (int) $productId : 0);
        $product = wc_get_product($id);
        if (!$product instanceof WC_Product) {
            return $passed;
        }
        $active = PreOrders::active($product);
        $inCart = 0;
        $cart = [];
        foreach (self::cartLines() as [$line, $lineQuantity]) {
            $lineActive = PreOrders::active($line);
            $cart[] = $lineActive === null ? null : $lineActive[0]->payment;
            if ($active !== null && $lineActive !== null && $lineActive[1]->get_id() === $active[1]->get_id()) {
                $inCart += $lineQuantity;
            }
        }
        $verdict = CartRules::canAdd($active === null ? null : $active[0], (int) $quantity, $inCart, $active === null ? 0 : PreOrders::ordered($active[1]) - (Orders::held()[$active[1]->get_id()] ?? 0), $cart);
        if ($verdict === CartRules::OK) {
            return true;
        }
        wc_add_notice($verdict === CartRules::OVER_LIMIT
            ? __('There are not enough pre-orders left for that quantity.', self::DOMAIN)
            : self::alone(), 'error');

        return false;
    }

    /**
     * The whole cart again, in the cart and at both checkouts: a quantity can be raised, and a limit or a payment changed,
     * after a product was added.
     */
    public static function check(): void
    {
        $payments = [];
        $wanted = [];
        foreach (self::cartLines() as [$product, $quantity]) {
            $active = PreOrders::active($product);
            $payments[] = $active === null ? null : $active[0]->payment;
            if ($active !== null) {
                $id = $active[1]->get_id();
                $wanted[$id] = [...$active, ($wanted[$id][2] ?? 0) + $quantity];
            }
        }
        foreach ($wanted as [$preOrder, $owner, $quantity]) {
            $left = self::left($preOrder, $owner);
            if ($left !== null && $quantity > $left) {
                wc_add_notice(esc_html(Orders::full($owner, $left)), 'error');
            }
        }
        if (CartRules::mixesPayment($payments)) {
            wc_add_notice(self::alone(), 'error');
        }
    }

    /** How many this visitor can still pre-order; null without a limit. Those of the order they are still paying for are theirs. */
    private static function left(PreOrder $preOrder, WC_Product $owner): ?int
    {
        return $preOrder->remaining(PreOrders::ordered($owner) - (Orders::held()[$owner->get_id()] ?? 0));
    }

    public static function needsPayment(mixed $needs): mixed
    {
        if ($needs !== true) {
            return $needs;
        }

        return CartRules::needsPaymentNow(array_map(
            static fn(array $line): ?Payment => self::payment($line[0]),
            self::cartLines(),
        ));
    }

    /** @return list<array{0: WC_Product, 1: int}> each cart line's product (the variation, if any) and quantity */
    public static function cartLines(): array
    {
        $cart = function_exists('WC') ? WC()->cart : null;
        $lines = [];
        $product = static fn(mixed $value): ?WC_Product => $value instanceof WC_Product ? $value : null;
        foreach (Read::rows($cart?->get_cart()) as $item) {
            $sold = $product($item['data'] ?? null);
            if ($sold !== null && is_numeric($item['quantity'] ?? 0)) {
                $lines[] = [$sold, Read::int($item['quantity'] ?? 0)];
            }
        }

        return $lines;
    }

    private static function alone(): string
    {
        return __('A pre-order paid on release has to be ordered on its own. Check out your cart first, or remove it.', self::DOMAIN);
    }

    public static function formatDate(DateTimeImmutable $date): string
    {
        $format = Read::string(get_option('date_format')) ?? '';
        $written = wp_date($format !== '' ? $format : 'F j, Y', $date->getTimestamp());

        return $written === false || $written === '' ? $date->format('Y-m-d') : $written;
    }

    /** How a product in the cart is paid: null for an ordinary item. */
    public static function payment(WC_Product $product): ?Payment
    {
        $active = PreOrders::active($product);

        return $active === null ? null : $active[0]->payment;
    }
}
