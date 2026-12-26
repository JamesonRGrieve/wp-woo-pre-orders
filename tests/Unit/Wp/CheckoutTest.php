<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Tests\Unit\Wp;

use DateTimeImmutable;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WooPreOrders\Wp\Counter;
use WooPreOrders\Wp\PreOrders;
use WooPreOrders\Wp\Storefront;

final class CheckoutTest extends ShopTestCase
{
    private static function lamp(?int $limit, Payment $payment = Payment::Upfront): int
    {
        $id = self::product('Lamp', '30', 0);
        PreOrders::set($id, new PreOrder(new DateTimeImmutable('2999-03-01T12:00:00Z'), 'Ships {date}', $limit, $payment));

        return $id;
    }

    public function testAnOrderTakesFromTheLimitAndGivesBackOnce(): void
    {
        $lamp = self::lamp(3);
        self::assertTrue(self::read($lamp)->is_in_stock(), 'before its release, without stock');
        self::assertTrue(self::add($lamp, 2));
        $order = self::placed();
        self::assertSame(2, PreOrders::ordered(self::read($lamp)));

        self::cart()->empty_cart();
        self::assertFalse(self::add($lamp, 2));
        self::assertStringContainsString('not enough pre-orders left', self::said());

        $order->update_status('cancelled');
        $order->update_status('failed');
        self::assertSame(0, PreOrders::ordered(self::read($lamp)));
    }

    public function testARaisedQuantityIsRefused(): void
    {
        $lamp = self::lamp(1);
        self::add($lamp);
        self::cart()->set_quantity((string) array_key_first(self::cart()->get_cart()), 2);

        self::assertStringContainsString('Only 1 of Lamp', (string) self::order());
    }

    public function testTheLastOneIsStillTheirsAfterADeclinedPayment(): void
    {
        $lamp = self::lamp(1);
        self::add($lamp);
        $order = self::placed();
        self::assertFalse(self::read($lamp)->is_in_stock(), 'for anybody else');
        self::assertSame('Pre-orders are full', self::read($lamp)->get_availability()['availability'] ?? '');

        self::session()->set('order_awaiting_payment', $order->get_id());
        self::assertTrue(self::read($lamp)->is_in_stock(), 'for who holds it');
        self::assertSame($order->get_id(), self::placed()->get_id());
        self::assertSame(1, PreOrders::ordered(self::read($lamp)));
    }

    public function testNothingIsDueUntilTheRelease(): void
    {
        $lamp = self::lamp(null, Payment::OnRelease);
        self::assertSame(Payment::OnRelease, PreOrders::get(self::read($lamp))?->payment);
        self::assertTrue(self::add($lamp), self::said());
        self::assertSame([Payment::OnRelease], array_map(static fn(array $line): ?Payment => Storefront::payment($line[0]), Storefront::cartLines()));
        self::assertFalse(self::cart()->needs_payment());
        $order = self::placed();
        self::assertFalse($order->needs_payment());
        $order->payment_complete();
        self::assertSame('pre-ordered', $order->get_status());

        self::assertFalse(self::add(self::product('Mug', '5')), 'paid at another time');
        self::assertNotSame('', self::said());
    }

    public function testAtTheSameMomentNoMoreAreTakenThanThereAre(): void
    {
        $lamp = self::lamp(3);
        $answers = Together::run(6, [Counter::class, 'change'], [$lamp, 1, 3]);

        self::assertCount(3, array_keys($answers, true, true));
        self::assertCount(3, array_keys($answers, false, true));
        clean_post_cache($lamp);
        self::assertSame(3, PreOrders::ordered(self::read($lamp)));
    }
}
