<?php
/**
 * Products and variations handler for Glint Ops.
 */

namespace Glint\Ops;

use Exception;
use RuntimeException;
use Throwable;
use WC_Cache_Helper;
use WC_Product;
use WC_Product_Variation;
use WP_Error;

defined('ABSPATH') || exit;

class Products {

    public static function list_products($page = 1, $per_page = 20, $search = '', $type = '', $statuses = ['publish']) {
        if (!function_exists('wc_get_products')) {
            return new WP_Error('glint_ops_no_woo', __('WooCommerce is unavailable.', 'glint-ops'), ['status' => 500]);
        }

        $page     = max(1, absint($page));
        $per_page = max(1, min(100, absint($per_page)));
        $search   = trim(sanitize_text_field((string) $search));
        $type     = sanitize_key((string) $type);

        $args = [
            'page'     => $page,
            'limit'    => $per_page,
            'paginate' => true,
            'status'   => $statuses,
            'return'   => 'objects',
            'orderby'  => 'date',
            'order'    => 'DESC',
        ];

        if ('' !== $search) {
            $args['s'] = $search;
        }
        if ('' !== $type) {
            $args['type'] = $type;
        }

        $results     = wc_get_products($args);
        $raw_items   = is_object($results) && isset($results->products) ? $results->products : (is_array($results) ? $results : []);
        $total       = is_object($results) && isset($results->total) ? (int) $results->total : count($raw_items);
        $total_pages = is_object($results) && isset($results->max_num_pages) ? (int) $results->max_num_pages : 1;

        $items = [];
        foreach ($raw_items as $product) {
            if ($product instanceof WC_Product) {
                $items[] = self::format_summary($product);
            }
        }

        return [
            'products'    => $items,
            'page'        => $page,
            'per_page'    => $per_page,
            'total'       => $total,
            'total_pages' => max(1, $total_pages),
        ];
    }

    public static function get_product($product_id) {
        $product = wc_get_product(absint($product_id));
        if (!$product instanceof WC_Product) {
            return new WP_Error('glint_ops_product_not_found', __('Product not found.', 'glint-ops'), ['status' => 404]);
        }
        return self::format_detail($product);
    }

    public static function update_product($product_id, $data) {
        global $wpdb;

        $product_id = absint($product_id);
        $product    = wc_get_product($product_id);
        if (!$product instanceof WC_Product) {
            return new WP_Error('glint_ops_product_not_found', __('Product not found.', 'glint-ops'), ['status' => 404]);
        }

        $variations = [];
        $variation_inputs = $data['variations'] ?? [];
        if (!is_array($variation_inputs) || ($variation_inputs && !$product->is_type('variable'))) {
            return self::invalid_variation();
        }

        try {
            self::prepare_changes($product, $data);

            foreach ($variation_inputs as $input) {
                $id = is_array($input) ? absint($input['id'] ?? 0) : 0;
                $variation = $id ? wc_get_product($id) : false;
                if (!$variation instanceof WC_Product_Variation || (int) $variation->get_parent_id() !== $product_id || isset($variations[$id])) {
                    return self::invalid_variation();
                }

                // The variation's cached parent data does not reflect changes staged in this request.
                $manages_stock = $input['manage_stock'] ?? $variation->get_manage_stock('edit');
                if (!$manages_stock && $product->get_manage_stock('edit') && self::has_stock_quantity($input)) {
                    // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Reuse the WordPress REST invalid-parameter translation.
                    $message = __('Invalid parameter.', 'default');
                    return new WP_Error('glint_ops_inherited_stock', $message, ['status' => 400, 'param' => 'stock_quantity']);
                }

                unset($input['name'], $input['description'], $input['short_description']);
                self::prepare_changes($variation, $input);
                $variations[$id] = $variation;
            }
        } catch (Exception $e) {
            return new WP_Error('glint_ops_product_save_failed', sanitize_text_field($e->getMessage()), ['status' => 400]);
        }

        $items = array_filter(array_merge([$product], array_values($variations)), static function ($item) {
            return !empty($item->get_changes());
        });
        if ($items) {
            $batch = count($items) > 1;
            $in_transaction = false;
            // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Reuse the WordPress post update error translation.
            $database_error = __('Could not update post in the database.', 'default');
            try {
                if ($batch) {
                    wc_transaction_query('start', true);
                    if ($wpdb->last_error) {
                        throw new RuntimeException($database_error);
                    }
                    $in_transaction = true;
                }
                foreach ($items as $item) {
                    if (!$item->save()) {
                        throw new RuntimeException($database_error);
                    }
                }
                if ($batch) {
                    wc_transaction_query('commit', true);
                    if ($wpdb->last_error) {
                        throw new RuntimeException($database_error);
                    }
                }
            } catch (Throwable $e) {
                if ($in_transaction) {
                    wc_transaction_query('rollback', true);
                    foreach (array_merge([$product], array_values($variations)) as $item) {
                        clean_post_cache($item->get_id());
                        WC_Cache_Helper::invalidate_cache_group('product_' . $item->get_id());
                    }
                }
                return new WP_Error('glint_ops_product_save_failed', sanitize_text_field($e->getMessage()), ['status' => 400]);
            }
        }

        $refreshed = wc_get_product($product_id);
        return self::format_detail($refreshed instanceof WC_Product ? $refreshed : $product);
    }

    private static function invalid_variation() {
        return new WP_Error('glint_ops_invalid_variation', __('Invalid variation ID.', 'glint-ops'), ['status' => 400]);
    }

    private static function has_stock_quantity($input) {
        return isset($input['stock_quantity']) && '' !== $input['stock_quantity'];
    }

    private static function prepare_changes($product, $data) {
        if (isset($data['name'])) {
            $product->set_name(wp_strip_all_tags((string) $data['name']));
        }
        if (isset($data['sku'])) {
            $product->set_sku(sanitize_text_field((string) $data['sku']));
        }
        if (isset($data['description'])) {
            $product->set_description(wp_kses_post((string) $data['description']));
        }
        if (isset($data['short_description'])) {
            $product->set_short_description(wp_kses_post((string) $data['short_description']));
        }
        if (array_key_exists('regular_price', $data)) {
            $product->set_regular_price(self::sanitize_price($data['regular_price']));
        }
        if (array_key_exists('sale_price', $data)) {
            $product->set_sale_price(self::sanitize_price($data['sale_price']));
        }
        if (isset($data['manage_stock'])) {
            $product->set_manage_stock((bool) $data['manage_stock']);
        }
        if ($product->get_manage_stock('edit') && self::has_stock_quantity($data)) {
            $product->set_stock_quantity(max(0, (int) $data['stock_quantity']));
        }
        if (isset($data['stock_status'])) {
            $status = sanitize_key((string) $data['stock_status']);
            if (in_array($status, ['instock', 'outofstock', 'onbackorder'], true)) {
                $product->set_stock_status($status);
            }
        }
    }

    public static function sanitize_price($price) {
        if (null === $price || '' === trim((string) $price)) {
            return '';
        }
        $cleaned = preg_replace('/[^0-9.\-]/', '', (string) $price);
        if ('' === $cleaned || !is_numeric($cleaned)) {
            return '';
        }
        $value = max(0.0, (float) $cleaned);
        $decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
        return number_format($value, $decimals, '.', '');
    }

    private static function format_summary($product) {
        $image_id  = $product->get_image_id();
        $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'woocommerce_thumbnail') : '';

        return [
            'id'             => $product->get_id(),
            'name'           => (string) $product->get_name(),
            'slug'           => (string) $product->get_slug(),
            'type'           => (string) $product->get_type(),
            'status'         => (string) $product->get_status(),
            'sku'            => (string) $product->get_sku(),
            'price'          => (string) $product->get_price(),
            'regular_price'  => (string) $product->get_regular_price(),
            'sale_price'     => (string) $product->get_sale_price(),
            'manage_stock'   => (bool) $product->get_manage_stock(),
            'stock_quantity' => $product->get_manage_stock() ? $product->get_stock_quantity() : null,
            'stock_status'   => (string) $product->get_stock_status(),
            'has_variations' => $product->is_type('variable'),
            'image_url'      => $image_url ? (string) $image_url : null,
        ];
    }

    private static function format_detail($product) {
        $data                      = self::format_summary($product);
        $data['description']       = (string) $product->get_description();
        $data['short_description'] = (string) $product->get_short_description();
        $data['variations']        = [];

        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $child_id) {
                $variation = wc_get_product($child_id);
                if (!$variation instanceof WC_Product_Variation) {
                    continue;
                }
                $data['variations'][] = [
                    'id'             => $variation->get_id(),
                    'sku'            => (string) $variation->get_sku(),
                    'attributes'     => $variation->get_attributes(),
                    'price'          => (string) $variation->get_price(),
                    'regular_price'  => (string) $variation->get_regular_price(),
                    'sale_price'     => (string) $variation->get_sale_price(),
                    'manage_stock'   => (bool) $variation->get_manage_stock(),
                    'stock_managed_by_parent' => 'parent' === $variation->get_manage_stock(),
                    'stock_quantity' => $variation->get_manage_stock() ? $variation->get_stock_quantity() : null,
                    'stock_status'   => (string) $variation->get_stock_status(),
                ];
            }
        }

        return $data;
    }
}
