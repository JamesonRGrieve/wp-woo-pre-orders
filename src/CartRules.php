<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders;

/**
 * What a cart may hold (pure, WordPress-free). A pre-order paid on release is placed without payment, so it
 * can't share a cart with anything that must be paid now; and a pre-order with a limit can't take more units
 * than are left.
 */
final class CartRules
{
    public const OK = 'ok';
    public const OVER_LIMIT = 'over_limit';
    public const MIXED_PAYMENT = 'mixed_payment';

    /**
     * Whether a quantity may be added to the cart.
     *
     * @param ?PreOrder $adding the item's active pre-order, null for an ordinary item
     * @param int $inCart units of the same pre-order product already in the cart
     * @param int $ordered units already on pre-orders of it
     * @param list<?Payment> $cart how each line already in the cart is paid (null: an ordinary item)
     * @return self::OK|self::OVER_LIMIT|self::MIXED_PAYMENT
     */
    public static function canAdd(?PreOrder $adding, int $quantity, int $inCart, int $ordered, array $cart): string
    {
        $remaining = $adding?->remaining($ordered);
        if ($remaining !== null && $inCart + $quantity > $remaining) {
            return self::OVER_LIMIT;
        }
        $paying = $adding?->payment;
        foreach ($cart as $line) {
            if (($line === Payment::OnRelease) !== ($paying === Payment::OnRelease)) {
                return self::MIXED_PAYMENT;
            }
        }

        return self::OK;
    }

    /**
     * Whether a cart holds pre-orders paid on release beside anything paid now.
     *
     * @param list<?Payment> $cart
     */
    public static function mixesPayment(array $cart): bool
    {
        return in_array(Payment::OnRelease, $cart, true) && self::needsPaymentNow($cart);
    }

    /**
     * Whether checkout takes payment now: not when every line is a pre-order paid on release.
     *
     * @param list<?Payment> $cart
     */
    public static function needsPaymentNow(array $cart): bool
    {
        return $cart === [] || array_filter($cart, static fn(?Payment $line): bool => $line !== Payment::OnRelease) !== [];
    }
}
