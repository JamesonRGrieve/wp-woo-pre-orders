<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use WooPreOrders\MetaKeys;

/**
 * The count of units on pre-orders of a product, kept on the product and changed with one atomic SQL update, so
 * two checkouts at once can't lose a unit (a read-modify-write through the product object could).
 */
final class Counter
{
    public static function add(int $productId, int $units): void
    {
        global $wpdb;
        if ($units === 0 || !$wpdb instanceof \wpdb) {
            return;
        }
        add_post_meta($productId, MetaKeys::ORDERED, '0', true);
        $query = $wpdb->prepare(
            'UPDATE %i SET meta_value = GREATEST(0, CAST(meta_value AS SIGNED) + %d) WHERE post_id = %d AND meta_key = %s',
            $wpdb->postmeta,
            $units,
            $productId,
            MetaKeys::ORDERED,
        );
        if ($query !== null) {
            $wpdb->query($query);
        }
        wp_cache_delete($productId, 'post_meta');
        clean_post_cache($productId);
        if (function_exists('wc_delete_product_transients')) {
            wc_delete_product_transients($productId);
        }
    }
}
