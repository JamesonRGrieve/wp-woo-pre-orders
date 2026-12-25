<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use WC_Cache_Helper;
use WooPreOrders\MetaKeys;

/**
 * The count of units on pre-orders of a product, kept on the product. It changes in the database under a lock per
 * product, so two checkouts at once can neither lose a unit nor both take the last one.
 */
final class Counter
{
    private const LOCK_SECONDS = 10;

    /**
     * Adds units, or with a negative number gives them back. With a limit nothing is added past it.
     *
     * @return bool whether they were added
     */
    public static function change(int $productId, int $units, ?int $limit = null): bool
    {
        global $wpdb;
        if ($units === 0) {
            return true;
        }
        if (!$wpdb instanceof \wpdb) {
            return false;
        }
        $lock = "{$wpdb->prefix}wcpo_{$productId}";
        // MySQL answers 0 when somebody else still has it, and NULL for an error.
        if (in_array($wpdb->get_var((string) $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_SECONDS)), [null, '0'], true)) {
            return false;
        }
        try {
            add_post_meta($productId, MetaKeys::ORDERED, '0', true);
            $changed = $wpdb->query((string) $wpdb->prepare(
                'UPDATE %i SET meta_value = GREATEST(0, CAST(meta_value AS SIGNED) + %d)
                    WHERE post_id = %d AND meta_key = %s AND CAST(meta_value AS SIGNED) + %d <= %d',
                $wpdb->postmeta,
                $units,
                $productId,
                MetaKeys::ORDERED,
                $units,
                $limit ?? PHP_INT_MAX,
            ));
        } finally {
            $wpdb->query((string) $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        wp_cache_delete($productId, 'post_meta');
        WC_Cache_Helper::invalidate_cache_group("object_{$productId}"); // WooCommerce's own copy of the meta
        clean_post_cache($productId);
        wc_delete_product_transients($productId);

        return is_int($changed) && $changed > 0;
    }
}
