<?php
/**
 * Dashboard KPI summary handler for Glint Ops.
 */

namespace Glint\Ops;

use WC_Order;
use WC_Product;
use WP_Error;

defined('ABSPATH') || exit;

class Dashboard {

    public static function get_summary($after_raw = '', $before_raw = '') {
        $has_after  = '' !== trim((string) $after_raw);
        $has_before = '' !== trim((string) $before_raw);
        $after      = null;
        $before     = null;

        $query_args = [
            'type'    => 'shop_order',
            'limit'   => 100,
            'paginate' => true,
            'orderby' => 'date ID',
            'order'   => 'DESC',
        ];

        if ($has_after || $has_before) {
            $now    = time();
            $before = $has_before ? strtotime((string) $before_raw) : $now + 1;
            $after  = $has_after ? strtotime((string) $after_raw) : ($now - (30 * DAY_IN_SECONDS));

            if (false === $after || false === $before || $after >= $before) {
                return new WP_Error('glint_ops_invalid_period', __('Invalid after/before date range.', 'glint-ops'), ['status' => 400]);
            }

            if (($before - $after) > (366 * DAY_IN_SECONDS)) {
                return new WP_Error('glint_ops_period_too_large', __('Date range cannot exceed 366 days.', 'glint-ops'), ['status' => 400]);
            }

            $query_args['date_created'] = $after . '...' . ($before - 1);
        }

        $gross_sales         = 0.0;
        $orders_count        = 0;
        $tracked_count       = 0;
        $pending_fulfillment = 0;
        $status_counts       = [];
        $recent_orders       = [];

        $excluded_revenue_statuses = ['cancelled', 'failed', 'refunded', 'trash'];

        for ($page = 1; ; $page++) {
            $results = wc_get_orders($query_args + ['page' => $page]);
            foreach ($results->orders as $order) {
                if (!$order instanceof WC_Order) {
                    continue;
                }
                $orders_count++;
                $status                 = (string) $order->get_status();
                $status_counts[$status] = ($status_counts[$status] ?? 0) + 1;

                if (!in_array($status, $excluded_revenue_statuses, true)) {
                    $gross_sales += (float) $order->get_total();
                }
                if (in_array($status, ['processing', 'on-hold'], true)) {
                    $pending_fulfillment++;
                }
                if ('' !== (string) $order->get_meta('_tracking_number')) {
                    $tracked_count++;
                }
                if (count($recent_orders) < 5) {
                    $recent_orders[] = Orders::format_order($order);
                }
            }
            if ($page >= (int) $results->max_num_pages || empty($results->orders)) {
                break;
            }
        }

        $low_stock_threshold = (int) get_option('woocommerce_notify_low_stock_amount', 2);
        $low_stock_count     = 0;
        for ($page = 1; ; $page++) {
            $results = wc_get_products([
                'limit'    => 100,
                'page'     => $page,
                'paginate' => true,
                'status'   => ['publish'],
                'return'   => 'objects',
                'orderby'  => 'ID',
                'order'    => 'ASC',
            ]);
            foreach ($results->products as $product) {
                if (!$product instanceof WC_Product) {
                    continue;
                }
                if ('outofstock' === $product->get_stock_status()) {
                    $low_stock_count++;
                } elseif ($product->get_manage_stock() && null !== $product->get_stock_quantity() && $product->get_stock_quantity() <= $low_stock_threshold) {
                    $low_stock_count++;
                }
            }
            if ($page >= (int) $results->max_num_pages || empty($results->products)) {
                break;
            }
        }

        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD';
        $symbol   = function_exists('get_woocommerce_currency_symbol')
            ? html_entity_decode(get_woocommerce_currency_symbol($currency), ENT_QUOTES, 'UTF-8')
            : '$';

        return [
            'currency'                  => (string) $currency,
            'currency_symbol'           => (string) $symbol,
            'orders_count'              => $orders_count,
            'gross_sales'               => (string) wc_format_decimal($gross_sales, wc_get_price_decimals()),
            'pending_fulfillment_count' => $pending_fulfillment,
            'tracked_count'             => $tracked_count,
            'low_stock_count'           => $low_stock_count,
            'low_stock_threshold'       => $low_stock_threshold,
            'status_counts'             => (object) $status_counts,
            'recent_orders'             => $recent_orders,
            'period'                    => [
                'after'  => null !== $after ? gmdate('Y-m-d\TH:i:s\Z', $after) : null,
                'before' => null !== $before ? gmdate('Y-m-d\TH:i:s\Z', $before) : null,
            ],
        ];
    }
}
