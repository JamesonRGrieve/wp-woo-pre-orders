<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders;

/** Product, variation and order meta keys. Persisted: never rename one. */
final class MetaKeys
{
    public const YES = 'yes';
    public const NO = 'no';

    public const ENABLED = '_wcpo_enabled';
    public const RELEASE_DATE = '_wcpo_release_date';
    public const MESSAGE = '_wcpo_message';
    public const LIMIT = '_wcpo_limit';
    public const PAYMENT = '_wcpo_payment';
    public const ENDS_ON_RELEASE = '_wcpo_ends_on_release';
    /** Units on pre-orders so far (counted against the limit). */
    public const ORDERED = '_wcpo_ordered';

    /** On an order: it holds pre-ordered items, and how it is paid. */
    public const ORDER_PREORDER = '_wcpo_preorder';
    public const ORDER_PAYMENT = '_wcpo_payment';
    /** On an order: the units it holds of each product's limit, as JSON (product id => units). */
    public const ORDER_COUNTED = '_wcpo_counted';
    /** On an order line: the product's release date when it was ordered. */
    public const ITEM_RELEASE_DATE = '_wcpo_release_date';

    /** @var list<string> */
    public const SETTINGS = [self::ENABLED, self::RELEASE_DATE, self::MESSAGE, self::LIMIT, self::PAYMENT, self::ENDS_ON_RELEASE];
}
