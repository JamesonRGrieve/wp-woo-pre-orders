<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WooPreOrders\Read;

final class ReadTest extends TestCase
{
    public function testOnlyTextIsAString(): void
    {
        self::assertSame('a', Read::string('a'));
        self::assertNull(Read::string(7));
    }

    public function testANumberOrItsTextIsReadWhole(): void
    {
        self::assertSame(7, Read::int('7'));
        self::assertSame(7, Read::int(7.9));
        self::assertSame(0, Read::int('a'));
        self::assertSame(0, Read::int(null));
    }

    public function testAnythingButAnArrayIsEmpty(): void
    {
        self::assertSame(['a' => 1], Read::array(['a' => 1]));
        self::assertSame([], Read::array('a'));
    }

    public function testOnlyIntegersAreKept(): void
    {
        self::assertSame(['a' => 1, 3 => 0], Read::ints(['a' => 1, 'b' => '2', 3 => 0]));
        self::assertSame([], Read::ints('a'));
    }

    public function testOnlyRowsAreKept(): void
    {
        self::assertSame(['a' => ['b' => 1], 3 => []], Read::rows(['a' => ['b' => 1], 'c' => 'd', 3 => []]));
        self::assertSame([], Read::rows('a'));
    }
}
