<?php
/**
 * Customers handler for Glint Ops.
 */

namespace Glint\Ops;

use Exception;
use WC_Customer;
use WP_Error;
use WP_User;
use WP_User_Query;

defined('ABSPATH') || exit;

class Customers {

    private const CUSTOMER_ROLES = ['customer', 'subscriber'];

    public static function list_customers($page = 1, $per_page = 20, $search = '') {
        $page     = max(1, absint($page));
        $per_page = max(1, min(100, absint($per_page)));
        $search   = trim(sanitize_text_field((string) $search));

        $args = [
            'role__in' => self::CUSTOMER_ROLES,
            'paged'    => $page,
            'number'   => $per_page,
            'orderby'  => 'registered',
            'order'    => 'DESC',
        ];

        if ('' !== $search) {
            $args['search']         = '*' . $search . '*';
            $args['search_columns'] = ['user_login', 'user_email', 'user_nicename', 'display_name'];
        }

        $query     = new WP_User_Query($args);
        $users     = $query->get_results();
        $total     = (int) $query->get_total();
        $customers = [];

        foreach ($users as $user) {
            if ($user instanceof WP_User) {
                $customers[] = self::format_summary($user);
            }
        }

        return [
            'customers'   => $customers,
            'page'        => $page,
            'per_page'    => $per_page,
            'total'       => $total,
            'total_pages' => max(1, (int) ceil($total / $per_page)),
        ];
    }

    public static function get_customer($customer_id) {
        $user = get_user_by('id', absint($customer_id));
        if (!$user instanceof WP_User || !array_intersect(self::CUSTOMER_ROLES, $user->roles)
            || (is_multisite() && !is_user_member_of_blog($user->ID))) {
            return new WP_Error('glint_ops_customer_not_found', __('Customer not found.', 'glint-ops'), ['status' => 404]);
        }

        $detail             = self::format_summary($user);
        $detail['billing']  = self::address_block($user, 'billing');
        $detail['shipping'] = self::address_block($user, 'shipping');

        if (class_exists('WC_Customer')) {
            try {
                $wc_customer            = new WC_Customer($user->ID);
                $detail['orders_count'] = (int) $wc_customer->get_order_count();
                $detail['total_spent']  = (string) wc_format_decimal($wc_customer->get_total_spent(), 2);
            } catch (Exception $e) {
                $detail['orders_count'] = 0;
                $detail['total_spent']  = '0.00';
            }
        }

        return $detail;
    }

    private static function format_summary($user) {
        $first = trim((string) get_user_meta($user->ID, 'billing_first_name', true));
        $last  = trim((string) get_user_meta($user->ID, 'billing_last_name', true));
        if ('' === $first && '' === $last) {
            $first = trim((string) $user->first_name);
            $last  = trim((string) $user->last_name);
        }
        $name = trim($first . ' ' . $last);
        if ('' === $name) {
            $name = $user->display_name ?: $user->user_email;
        }

        return [
            'id'           => (int) $user->ID,
            'name'         => $name,
            'first_name'   => $first,
            'last_name'    => $last,
            'email'        => (string) $user->user_email,
            'username'     => (string) $user->user_login,
            'date_created' => (string) $user->user_registered,
        ];
    }

    private static function address_block($user, $prefix) {
        $fields = ['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email'];
        $data   = [];
        foreach ($fields as $field) {
            $val = (string) get_user_meta($user->ID, $prefix . '_' . $field, true);
            if ('' === $val && 'email' === $field && 'billing' === $prefix) {
                $val = (string) $user->user_email;
            }
            $data[$field] = $val;
        }
        return $data;
    }
}
