<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders\Wp;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WC_Product;
use WC_Product_Variation;
use WooPreOrders\MetaKeys;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WP_Post;

/**
 * The pre-order settings in the product editor: on the Inventory tab for a product, and in each variation's
 * panel. The release date is entered in the site's time zone. WooCommerce checks the editor's nonce and the
 * user's capability before either save hook runs. An entry that can't be saved (on-release payment with no
 * release date) is refused with a notice and the old settings are kept.
 */
final class AdminFields
{
    private const DOMAIN = 'wp-woo-pre-orders';
    private const INPUT_DATE = 'Y-m-d\TH:i';

    public static function register(): void
    {
        add_action('woocommerce_product_options_stock_status', self::productFields(...));
        add_action('woocommerce_admin_process_product_object', self::saveProduct(...));
        add_action('woocommerce_product_after_variable_attributes', self::variationFields(...), 10, 3);
        add_action('woocommerce_admin_process_variation_object', self::saveVariation(...), 10, 2);
    }

    public static function productFields(): void
    {
        global $product_object;
        if ($product_object instanceof WC_Product) {
            echo '<div class="options_group wcpo-settings">';
            self::fields($product_object, '', '', false);
            echo '</div>';
        }
    }

    public static function saveProduct(mixed $product): void
    {
        if ($product instanceof WC_Product) {
            self::save($product, null);
        }
    }

    public static function variationFields(mixed $loop, mixed $variationData, mixed $post): void
    {
        $variation = $post instanceof WP_Post ? wc_get_product($post->ID) : null;
        if (is_int($loop) && $variation instanceof WC_Product_Variation) {
            echo '<div class="wcpo-settings">';
            self::fields($variation, "[{$loop}]", "_{$loop}", true);
            echo '</div>';
        }
    }

    public static function saveVariation(mixed $variation, mixed $loop): void
    {
        if ($variation instanceof WC_Product_Variation && is_int($loop)) {
            self::save($variation, $loop);
        }
    }

    private static function fields(WC_Product $product, string $nameSuffix, string $idSuffix, bool $variation): void
    {
        $preOrder = PreOrders::get($product);
        $wrapper = $variation ? 'form-row form-row-full' : '';
        $field = static fn(string $key): array => ['id' => $key . $idSuffix, 'name' => $key . $nameSuffix, 'wrapper_class' => $wrapper];
        woocommerce_wp_checkbox([...$field(MetaKeys::ENABLED),
            'label' => __('Pre-order', self::DOMAIN),
            'description' => $variation ? __('This variation is sold as a pre-order (otherwise it follows its product).', self::DOMAIN) : __('Sell as a pre-order, also while out of stock.', self::DOMAIN),
            'value' => $preOrder === null ? '' : MetaKeys::YES,
            'cbvalue' => MetaKeys::YES,
        ]);
        woocommerce_wp_text_input([...$field(MetaKeys::RELEASE_DATE),
            'label' => __('Release date', self::DOMAIN),
            'type' => 'datetime-local',
            'value' => $preOrder?->releaseDate?->setTimezone(wp_timezone())->format(self::INPUT_DATE) ?? '',
        ]);
        woocommerce_wp_text_input([...$field(MetaKeys::MESSAGE),
            'label' => __('Message', self::DOMAIN),
            'description' => sprintf(
                /* translators: %s: the placeholder for the release date */
                __('Shown instead of the stock text; %s is replaced by the release date.', self::DOMAIN),
                PreOrder::DATE_PLACEHOLDER,
            ),
            'value' => $preOrder === null ? '' : ($preOrder->message ?? ''),
        ]);
        woocommerce_wp_text_input([...$field(MetaKeys::LIMIT),
            'label' => __('Pre-order limit', self::DOMAIN),
            'description' => sprintf(
                /* translators: %d: units already pre-ordered */
                __('Units that can be pre-ordered in all; empty for no limit. Already pre-ordered: %d.', self::DOMAIN),
                PreOrders::ordered($product),
            ),
            'type' => 'number',
            'custom_attributes' => ['min' => '1', 'step' => '1'],
            'value' => $preOrder === null || $preOrder->limit === null ? '' : (string) $preOrder->limit,
        ]);
        woocommerce_wp_select([...$field(MetaKeys::PAYMENT),
            'label' => __('Payment', self::DOMAIN),
            'options' => [
                Payment::Upfront->value => __('At checkout', self::DOMAIN),
                Payment::OnRelease->value => __('On release (the customer is sent an invoice)', self::DOMAIN),
            ],
            'value' => ($preOrder === null ? Payment::Upfront : $preOrder->payment)->value,
        ]);
        woocommerce_wp_checkbox([...$field(MetaKeys::ENDS_ON_RELEASE),
            'label' => __('End on the release date', self::DOMAIN),
            'description' => __('On the release date it sells normally and its waiting orders are released. Otherwise it stays a pre-order until you turn it off.', self::DOMAIN),
            'value' => $preOrder === null || $preOrder->endsOnRelease ? MetaKeys::YES : '',
            'cbvalue' => MetaKeys::YES,
        ]);
    }

    private static function save(WC_Product $product, ?int $loop): void
    {
        $value = static function (string $key) use ($loop): string {
            // WooCommerce has verified the editor nonce before this hook runs.
            $raw = $_POST[$key] ?? null;
            if ($loop !== null) {
                $raw = is_array($raw) ? ($raw[$loop] ?? null) : null;
            }

            return is_string($raw) ? sanitize_text_field(wp_unslash($raw)) : '';
        };
        if ($value(MetaKeys::ENABLED) !== MetaKeys::YES) {
            PreOrders::apply($product, null);

            return;
        }
        try {
            $date = $value(MetaKeys::RELEASE_DATE);
            $release = $date === '' ? null : (DateTimeImmutable::createFromFormat(self::INPUT_DATE, $date, wp_timezone()) ?: null);
            $limit = $value(MetaKeys::LIMIT);
            PreOrders::apply($product, new PreOrder(
                $release?->setTimezone(new DateTimeZone('UTC')),
                $value(MetaKeys::MESSAGE),
                ctype_digit($limit) && (int) $limit > 0 ? (int) $limit : null,
                Payment::tryFrom($value(MetaKeys::PAYMENT)) ?? Payment::Upfront,
                $value(MetaKeys::ENDS_ON_RELEASE) === MetaKeys::YES,
            ));
        } catch (Exception $e) {
            if (class_exists('WC_Admin_Meta_Boxes')) {
                \WC_Admin_Meta_Boxes::add_error(esc_html(sprintf(
                    /* translators: %s: why the settings were refused */
                    __('Pre-order settings not saved: %s', self::DOMAIN),
                    $e->getMessage(),
                )));
            }
        }
    }
}
