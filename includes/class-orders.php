<?php
/**
 * Orders, ShipStation-compatible tracking, and order notes handler for Glint Ops.
 */

namespace Glint\Ops;

use DateTimeZone;
use WC_Order;
use WC_Order_Item_Product;
use WP_Error;

defined('ABSPATH') || exit;

class Orders {

    public static function get_available_statuses() {
        $statuses = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : [];
        $result   = [];
        foreach ($statuses as $key => $label) {
            $result[] = [
                'status' => str_replace('wc-', '', (string) $key),
                'label'  => (string) $label,
            ];
        }
        return $result;
    }

    public static function normalize_statuses($statuses) {
        $normalized = [];
        foreach ((array) $statuses as $status) {
            $slug = sanitize_key((string) $status);
            if ('' === $slug) {
                continue;
            }
            if (0 === strpos($slug, 'wc-')) {
                $slug = substr($slug, 3);
            }
            $normalized[] = $slug;
        }
        return array_values(array_unique($normalized));
    }

    public static function list_orders($page = 1, $per_page = 20, $statuses = [], $search = '') {
        $page     = max(1, absint($page));
        $per_page = max(1, min(100, absint($per_page)));
        $statuses = self::normalize_statuses($statuses);
        $search   = trim(sanitize_text_field((string) $search));

        $query_args = [
            'type'     => 'shop_order',
            'limit'    => $per_page,
            'page'     => $page,
            'orderby'  => 'date',
            'order'    => 'DESC',
            'paginate' => true,
        ];

        if (!empty($statuses) && !in_array('any', $statuses, true)) {
            $query_args['status'] = $statuses;
        }

        if ('' !== $search) {
            $clean_num = ltrim($search, '#');
            if (ctype_digit($clean_num)) {
                $single = wc_get_order((int) $clean_num);
                if ($single instanceof WC_Order) {
                    return [
                        'orders'             => [self::format_order($single)],
                        'page'               => 1,
                        'per_page'           => $per_page,
                        'total'              => 1,
                        'total_pages'        => 1,
                        'available_statuses' => self::get_available_statuses(),
                    ];
                }
            }
            $query_args['s'] = $search;
        }

        $query = wc_get_orders($query_args);
        if (is_wp_error($query)) {
            return $query;
        }

        $raw_orders  = is_object($query) && isset($query->orders) ? $query->orders : (is_array($query) ? $query : []);
        $total       = is_object($query) && isset($query->total) ? (int) $query->total : count($raw_orders);
        $total_pages = is_object($query) && isset($query->max_num_pages) ? (int) $query->max_num_pages : 1;

        $orders = [];
        foreach ($raw_orders as $order) {
            if ($order instanceof WC_Order) {
                $orders[] = self::format_order($order);
            }
        }

        return [
            'orders'             => $orders,
            'page'               => $page,
            'per_page'           => $per_page,
            'total'              => $total,
            'total_pages'        => max(1, $total_pages),
            'available_statuses' => self::get_available_statuses(),
        ];
    }

    public static function get_order($order_id) {
        $order = wc_get_order(absint($order_id));
        if (!$order instanceof WC_Order) {
            return new WP_Error('glint_ops_order_not_found', __('Order not found.', 'glint-ops'), ['status' => 404]);
        }

        $data                       = self::format_order($order);
        $data['available_statuses'] = self::get_available_statuses();
        return $data;
    }

    public static function update_status($order_id, $status) {
        $order = wc_get_order(absint($order_id));
        if (!$order instanceof WC_Order) {
            return new WP_Error('glint_ops_order_not_found', __('Order not found.', 'glint-ops'), ['status' => 404]);
        }

        $slug = sanitize_key((string) $status);
        if (0 === strpos($slug, 'wc-')) {
            $slug = substr($slug, 3);
        }

        $allowed = array_map(
            function ($k) {
                return str_replace('wc-', '', (string) $k);
            },
            array_keys(wc_get_order_statuses())
        );

        if ('' === $slug || !in_array($slug, $allowed, true)) {
            return new WP_Error('glint_ops_invalid_status', __('Invalid order status.', 'glint-ops'), ['status' => 400]);
        }

        if ($slug !== $order->get_status()) {
            $order->update_status($slug, __('Status updated via Glint Ops.', 'glint-ops'));
            $order->save();
        }

        $data                       = self::format_order($order);
        $data['available_statuses'] = self::get_available_statuses();
        return $data;
    }

    public static function assign_tracking($order_id, $tracking_number, $carrier = 'canada_post') {
        $order = wc_get_order(absint($order_id));
        if (!$order instanceof WC_Order) {
            return new WP_Error('glint_ops_order_not_found', __('Order not found.', 'glint-ops'), ['status' => 404]);
        }

        $tracking_number = self::sanitize_tracking_number($tracking_number);
        if ('' === $tracking_number) {
            return new WP_Error('glint_ops_invalid_tracking', __('Tracking number is required.', 'glint-ops'), ['status' => 400]);
        }

        $carrier = sanitize_key((string) $carrier);
        if ('' === $carrier) {
            $carrier = 'canada_post';
        }

        $order->update_meta_data('_tracking_number', $tracking_number);
        $order->update_meta_data('_tracking_carrier', $carrier);
        $order->update_meta_data('_tracking_date', current_time('mysql'));

        $order->add_order_note(
            sprintf(
                /* translators: 1: Shipment tracking number, 2: carrier identifier. */
                __('Tracking %1$s (%2$s) added via Glint Ops.', 'glint-ops'),
                $tracking_number,
                $carrier
            ),
            false,
            true
        );

        // Let tracking integrations record the parcel before a status change sends email.
        do_action('glint_ops_tracking_assigned', $order, $tracking_number, $carrier);

        $auto_status = (string) get_option('glint_ops_tracking_order_status', 'none');
        if ('' !== $auto_status && 'none' !== $auto_status && $auto_status !== $order->get_status()) {
            $allowed = array_map(
                function ($k) {
                    return str_replace('wc-', '', (string) $k);
                },
                array_keys(wc_get_order_statuses())
            );
            if (in_array($auto_status, $allowed, true)) {
                $order->update_status($auto_status, __('Status updated automatically after tracking assignment.', 'glint-ops'));
            }
        }

        $order->save();

        $data                       = self::format_order($order);
        $data['available_statuses'] = self::get_available_statuses();
        return $data;
    }

    public static function get_notes($order_id, $private_only = false) {
        $order = wc_get_order(absint($order_id));
        if (!$order instanceof WC_Order) {
            return new WP_Error('glint_ops_order_not_found', __('Order not found.', 'glint-ops'), ['status' => 404]);
        }

        $args = [
            'order_id' => $order->get_id(),
            'orderby'  => 'date_created',
            'order'    => 'DESC',
        ];
        if ($private_only) {
            $args['type'] = 'internal';
        }

        $notes  = wc_get_order_notes($args);
        $result = [];
        foreach ($notes as $note) {
            $result[] = [
                'id'               => (int) $note->id,
                'author'           => (string) $note->added_by,
                'note'             => (string) $note->content,
                'customer_note'    => (bool) $note->customer_note,
                'date_created_gmt' => $note->date_created ? $note->date_created->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : null,
            ];
        }

        return [
            'order_id'     => $order->get_id(),
            'order_number' => (string) $order->get_order_number(),
            'notes'        => $result,
        ];
    }

    public static function add_note($order_id, $note, $customer_note = false) {
        $order = wc_get_order(absint($order_id));
        if (!$order instanceof WC_Order) {
            return new WP_Error('glint_ops_order_not_found', __('Order not found.', 'glint-ops'), ['status' => 404]);
        }

        $note = trim(sanitize_textarea_field((string) $note));
        if ('' === $note) {
            return new WP_Error('glint_ops_empty_note', __('Note content cannot be empty.', 'glint-ops'), ['status' => 400]);
        }

        $note_id = $order->add_order_note($note, (bool) $customer_note, true);
        if (!$note_id) {
            return new WP_Error('glint_ops_note_failed', __('Could not save order note.', 'glint-ops'), ['status' => 500]);
        }

        $user = wp_get_current_user();

        return [
            'id'               => (int) $note_id,
            'author'           => ($user && $user->exists()) ? (string) $user->display_name : 'system',
            'note'             => $note,
            'customer_note'    => (bool) $customer_note,
            'date_created_gmt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    public static function sanitize_tracking_number($raw) {
        $cleaned = preg_replace('/[^A-Za-z0-9\-]/', '', trim((string) $raw));
        return substr((string) $cleaned, 0, 64);
    }

    public static function format_order($order) {
        $created  = $order->get_date_created();
        $modified = $order->get_date_modified();

        $first         = trim((string) $order->get_billing_first_name());
        $last          = trim((string) $order->get_billing_last_name());
        $customer_name = trim($first . ' ' . $last);
        if ('' === $customer_name) {
            $customer_name = 'Guest';
        }

        $line_items = [];
        foreach ($order->get_items() as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product      = $item->get_product();
            $qty          = max(1, (int) $item->get_quantity());
            $total        = (string) wc_format_decimal($item->get_total(), 2);
            $line_items[] = [
                'id'           => (int) $item_id,
                'name'         => (string) $item->get_name(),
                'product_id'   => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
                'quantity'     => $qty,
                'subtotal'     => (string) wc_format_decimal($item->get_subtotal(), 2),
                'total'        => $total,
                'sku'          => $product ? (string) $product->get_sku() : '',
                'price'        => (string) wc_format_decimal(((float) $item->get_total()) / $qty, 2),
            ];
        }

        $tracking_number  = (string) $order->get_meta('_tracking_number');
        $tracking_carrier = (string) $order->get_meta('_tracking_carrier');
        $tracking_date    = (string) $order->get_meta('_tracking_date');

        return [
            'id'                   => $order->get_id(),
            'number'               => (string) $order->get_order_number(),
            'status'               => (string) $order->get_status(),
            'status_label'         => wc_get_order_status_name($order->get_status()),
            'currency'             => (string) $order->get_currency(),
            'total'                => (string) wc_format_decimal($order->get_total(), 2),
            'total_tax'            => (string) wc_format_decimal($order->get_total_tax(), 2),
            'shipping_total'       => (string) wc_format_decimal($order->get_shipping_total(), 2),
            'discount_total'       => (string) wc_format_decimal($order->get_discount_total(), 2),
            'date_created'         => $created ? $created->format('Y-m-d\TH:i:s') : null,
            'date_created_gmt'     => $created ? $created->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : null,
            'date_modified_gmt'    => $modified ? $modified->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : null,
            'customer_id'          => (int) $order->get_customer_id(),
            'customer_name'        => $customer_name,
            'item_count'           => (int) $order->get_item_count(),
            'payment_method'       => (string) $order->get_payment_method(),
            'payment_method_title' => (string) $order->get_payment_method_title(),
            'customer_note'        => (string) $order->get_customer_note(),
            'billing'              => $order->get_address('billing'),
            'shipping'             => $order->get_address('shipping'),
            'line_items'           => $line_items,
            'tracking_number'      => '' !== $tracking_number ? $tracking_number : null,
            'tracking_carrier'     => '' !== $tracking_carrier ? $tracking_carrier : null,
            'tracking_date'        => '' !== $tracking_date ? $tracking_date : null,
        ];
    }
}
