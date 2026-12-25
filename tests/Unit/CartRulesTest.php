<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use WooPreOrders\CartRules;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;

final class CartRulesTest extends TestCase
{
    public function testOrdinaryItemsAlwaysFit(): void
    {
        self::assertSame(CartRules::OK, CartRules::canAdd(null, 5, 0, 0, [null, Payment::Upfront]));
    }

    public function testTheLimitCountsTheCartAndPastOrders(): void
    {
        $limited = new PreOrder(limit: 10);

        self::assertSame(CartRules::OK, CartRules::canAdd($limited, 2, 1, 7, []));
        self::assertSame(CartRules::OVER_LIMIT, CartRules::canAdd($limited, 3, 1, 7, []));
    }

    public function testOnReleasePaymentStaysAlone(): void
    {
        $onRelease = new PreOrder(new DateTimeImmutable('2027-03-01T00:00:00Z'), payment: Payment::OnRelease);

        self::assertSame(CartRules::MIXED_PAYMENT, CartRules::canAdd($onRelease, 1, 0, 0, [null]));
        self::assertSame(CartRules::MIXED_PAYMENT, CartRules::canAdd($onRelease, 1, 0, 0, [Payment::Upfront]));
        self::assertSame(CartRules::MIXED_PAYMENT, CartRules::canAdd(null, 1, 0, 0, [Payment::OnRelease]));
        self::assertSame(CartRules::OK, CartRules::canAdd($onRelease, 1, 0, 0, [Payment::OnRelease]));
        self::assertSame(CartRules::OK, CartRules::canAdd(new PreOrder(), 1, 0, 0, [null]), 'an upfront pre-order joins any cart');
    }

    public function testAWholeCartIsPaidNowOrOnReleaseNotBoth(): void
    {
        self::assertTrue(CartRules::mixesPayment([Payment::OnRelease, null]));
        self::assertTrue(CartRules::mixesPayment([Payment::Upfront, Payment::OnRelease]));
        self::assertFalse(CartRules::mixesPayment([Payment::OnRelease, Payment::OnRelease]));
        self::assertFalse(CartRules::mixesPayment([Payment::Upfront, null]));
        self::assertFalse(CartRules::mixesPayment([]));
    }

    public function testCheckoutTakesNoPaymentOnlyWhenEveryLineIsPaidOnRelease(): void
    {
        self::assertFalse(CartRules::needsPaymentNow([Payment::OnRelease, Payment::OnRelease]));
        self::assertTrue(CartRules::needsPaymentNow([Payment::OnRelease, null]));
        self::assertTrue(CartRules::needsPaymentNow([Payment::Upfront]));
        self::assertTrue(CartRules::needsPaymentNow([]));
    }
}
