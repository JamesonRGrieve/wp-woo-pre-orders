<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders;

/** Values whose type nobody promises (stored options and meta, requests, filters), read with a type: one of another type counts as absent. */
final class Read
{
    public static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** A whole number, from a number or its text; 0 for anything else. */
    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @return array<array-key, mixed> the array, or an empty one */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return array<array-key, int> the integers among an array's values, under their own keys */
    public static function ints(mixed $value): array
    {
        return array_filter(self::array($value), static fn(mixed $item): bool => is_int($item));
    }

    /** @return array<array-key, array<array-key, mixed>> the arrays among an array's values, under their own keys */
    public static function rows(mixed $value): array
    {
        return array_filter(self::array($value), static fn(mixed $item): bool => is_array($item));
    }
}
