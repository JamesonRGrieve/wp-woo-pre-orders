<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders;

/** When a pre-order is paid for. Persisted: never rename a value. */
enum Payment: string
{
    /** Paid at checkout like any order; the order waits, paid, until release. */
    case Upfront = 'upfront';
    /** Placed without payment; on release the order asks the customer to pay (WooCommerce's order-pay page). */
    case OnRelease = 'on_release';
}
