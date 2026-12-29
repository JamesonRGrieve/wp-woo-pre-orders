<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Tests\Unit\Wp;

use DateTimeImmutable;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WooPreOrders\Wp\PreOrders;
use WooPreOrders\Wp\Release;
use WooPreOrders\Wp\Storefront;

final class ReleaseTest extends ShopTestCase
{
    /** @return array{int, \WC_Order} a pre-ordered lamp, and the order that waits for it */
    private static function waiting(Payment $payment): array
    {
        $lamp = self::product('Lamp', '30', 5);
        PreOrders::set($lamp, new PreOrder(new DateTimeImmutable('2999-03-01T12:00:00Z'), payment: $payment));
        self::assertTrue(self::add($lamp), self::said());
        $order = self::placed();
        $order->payment_complete();
        self::assertSame('pre-ordered', $order->get_status());

        return [$lamp, $order];
    }

    public function testAPaidOrderMovesOnOnceItsProductIsReleased(): void
    {
        [$lamp, $order] = self::waiting(Payment::Upfront);
        Release::product($lamp);
        self::assertSame('pre-ordered', self::reread($order->get_id())->get_status(), 'before the release');

        PreOrders::set($lamp, null);
        Release::product('no product');
        self::assertSame('pre-ordered', self::reread($order->get_id())->get_status());
        Release::product($lamp);
        self::assertSame('processing', self::reread($order->get_id())->get_status());
    }

    public function testAnOrderPaidOnReleaseIsAskedForItsPayment(): void
    {
        [$lamp, $order] = self::waiting(Payment::OnRelease);
        PreOrders::set($lamp, null);
        $asked = [];
        $listen = static function (mixed $sent, mixed $mail) use (&$asked): mixed {
            $asked[] = is_array($mail) ? $mail['to'] ?? null : null;

            return $sent;
        };
        add_filter('pre_wp_mail', $listen, 20, 2);
        Release::sweep();
        remove_filter('pre_wp_mail', $listen, 20);

        self::assertSame('pending', self::reread($order->get_id())->get_status());
        self::assertContains('alex@example.com', $asked);
    }

    public function testADateIsWrittenAsTheSiteDoes(): void
    {
        $date = new DateTimeImmutable('2999-03-01T12:00:00Z');
        update_option('date_format', 'd/m/Y');
        self::assertSame('01/03/2999', Storefront::formatDate($date));
        update_option('date_format', '');
        self::assertSame('March 1, 2999', Storefront::formatDate($date));
        update_option('date_format', 'F j, Y');
    }
}
