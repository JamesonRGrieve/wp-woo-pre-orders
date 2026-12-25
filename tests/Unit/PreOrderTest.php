<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooPreOrders\MetaKeys;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;

final class PreOrderTest extends TestCase
{
    public function testTheReleaseDateIsKeptInUtc(): void
    {
        $preOrder = new PreOrder(new DateTimeImmutable('2027-03-01T09:00:00-07:00'));

        self::assertSame('2027-03-01T16:00:00Z', $preOrder->toMeta()[MetaKeys::RELEASE_DATE]);
    }

    public function testAnEndingPreOrderStopsAtItsReleaseDate(): void
    {
        $preOrder = new PreOrder(new DateTimeImmutable('2027-03-01T00:00:00Z'));

        self::assertTrue($preOrder->activeAt(new DateTimeImmutable('2027-02-28T23:59:59Z')));
        self::assertFalse($preOrder->activeAt(new DateTimeImmutable('2027-03-01T00:00:00Z')));
        self::assertTrue((new PreOrder(new DateTimeImmutable('2027-03-01T00:00:00Z'), endsOnRelease: false))->activeAt(new DateTimeImmutable('2028-01-01')));
        self::assertTrue((new PreOrder())->activeAt(new DateTimeImmutable('2099-01-01')), 'no date: until turned off');
    }

    public function testTheLimitCountsWhatIsAlreadyOrdered(): void
    {
        self::assertSame(3, (new PreOrder(limit: 10))->remaining(7));
        self::assertSame(0, (new PreOrder(limit: 10))->remaining(12));
        self::assertNull((new PreOrder())->remaining(500));
    }

    public function testALimitBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PreOrder(limit: 0);
    }

    public function testPaymentOnReleaseNeedsADate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PreOrder(payment: Payment::OnRelease);
    }

    public function testTheMessageGetsItsDate(): void
    {
        $preOrder = new PreOrder(new DateTimeImmutable('2027-03-01T00:00:00Z'), ' Ships {date}. ');

        self::assertSame('Ships 2027-03-01.', $preOrder->messageText(static fn(DateTimeImmutable $date): string => $date->format('Y-m-d')));
        self::assertSame('Ships .', (new PreOrder(message: 'Ships {date}.'))->messageText(static fn(DateTimeImmutable $date): string => 'x'));
        self::assertNull((new PreOrder(message: '  '))->messageText(static fn(DateTimeImmutable $date): string => 'x'));
    }

    public function testMetaRoundTrips(): void
    {
        $preOrder = new PreOrder(new DateTimeImmutable('2027-03-01T16:00:00Z'), 'Ships {date}', 50, Payment::OnRelease, false);
        $meta = $preOrder->toMeta();
        $read = PreOrder::fromMeta(static fn(string $key): mixed => $meta[$key] ?? '');

        self::assertNotNull($read);
        self::assertTrue($read->equals($preOrder));
    }

    public function testADateAsSqliteKeepsIt(): void
    {
        $meta = [MetaKeys::ENABLED => 'yes', MetaKeys::RELEASE_DATE => '2027-03-01 16:00:00', MetaKeys::PAYMENT => 'on_release'];
        $read = PreOrder::fromMeta(static fn(string $key): mixed => $meta[$key] ?? '');

        self::assertEquals(new DateTimeImmutable('2027-03-01T16:00:00Z'), $read?->releaseDate);
        self::assertSame(Payment::OnRelease, $read?->payment);
    }

    public function testNotAPreOrderWithoutTheFlag(): void
    {
        self::assertNull(PreOrder::fromMeta(static fn(string $key): mixed => ''));
    }

    public function testUnreadableMetaFallsBackToDefaults(): void
    {
        $meta = [MetaKeys::ENABLED => 'yes', MetaKeys::RELEASE_DATE => 'soon', MetaKeys::LIMIT => '-3', MetaKeys::PAYMENT => 'on_release'];
        $read = PreOrder::fromMeta(static fn(string $key): mixed => $meta[$key] ?? '');

        self::assertNotNull($read);
        self::assertNull($read->releaseDate);
        self::assertNull($read->limit);
        self::assertSame(Payment::Upfront, $read->payment, 'on release without a date can only be paid upfront');
        self::assertTrue($read->endsOnRelease);
    }
}
