<?php
/**
 * Scoped CORS handling for the Glint Ops companion REST endpoints.
 */

namespace Glint\Ops;

use WP_REST_Request;

defined('ABSPATH') || exit;

class CORS {

    public static function init() {
        add_filter('rest_pre_serve_request', [__CLASS__, 'send_cors_headers'], 15, 4);
    }

    public static function send_cors_headers($served, $result, $request, $server) {
        $route = $request instanceof WP_REST_Request ? $request->get_route() : '';
        if (!REST_Controller::is_companion_route($route)) {
            return $served;
        }

        $origin     = isset($_SERVER['HTTP_ORIGIN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        $normalized = self::normalize_origin($origin);

        header('Vary: Origin', false);
        if ('' !== $normalized && self::is_origin_allowed($normalized)) {
            header('Access-Control-Allow-Origin: ' . $normalized);
            header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Glint-Ops-Authorization');
            header('Access-Control-Expose-Headers: X-WP-Total, X-WP-TotalPages');
            header('Access-Control-Max-Age: 3600');
        } else {
            // WordPress sends its default CORS headers before this filter runs.
            header_remove('Access-Control-Allow-Origin');
            header_remove('Access-Control-Allow-Credentials');
            header_remove('Access-Control-Allow-Methods');
        }

        return $served;
    }

    public static function normalize_origin($origin) {
        $origin = trim((string) $origin);
        if ('' === $origin || 'null' === strtolower($origin)) {
            return '';
        }

        $parts = wp_parse_url($origin);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';

        return $scheme . '://' . $host . $port;
    }

    public static function get_allowed_origins() {
        $raw   = (string) get_option('glint_ops_allowed_origins', '');
        $parts = preg_split('/[\r\n,]+/', $raw);
        $list  = [];

        if (is_array($parts)) {
            foreach ($parts as $entry) {
                $entry = trim($entry);
                if ('*' === $entry) {
                    $list[] = '*';
                    continue;
                }
                $norm = self::normalize_origin($entry);
                if ('' !== $norm) {
                    $list[] = $norm;
                }
            }
        }

        foreach ([home_url(), site_url()] as $site_origin) {
            $norm = self::normalize_origin($site_origin);
            if ('' !== $norm) {
                $list[] = $norm;
                if (0 === strpos($norm, 'http://')) {
                    $list[] = 'https://' . substr($norm, 7);
                }
            }
        }

        return array_values(array_unique($list));
    }

    public static function is_origin_allowed($normalized_origin, $allowed_override = null) {
        if ('' === $normalized_origin) {
            return false;
        }
        $allowed = null !== $allowed_override ? $allowed_override : self::get_allowed_origins();
        if (in_array('*', $allowed, true)) {
            return true;
        }
        return in_array($normalized_origin, $allowed, true);
    }
}
