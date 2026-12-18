<?php
/**
 * Plugin Name: Glint Ops for WooCommerce
 * Description: Secure REST API companion plugin for Glint Ops web, PWA, and iOS clients (dashboard, orders, ShipStation tracking, notes, products, customers, and pairing).
 * Plugin URI: https://glintwp.com/plugins/ops/
 * Version: 1.0.3
 * Author: Tsuga Digital
 * Author URI: https://tsuga.digital/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * Text Domain: glint-ops
 */

namespace Glint\Ops;

defined('ABSPATH') || exit;

define('GLINT_OPS_VERSION', '1.0.3');
define('GLINT_OPS_FILE', __FILE__);
define('GLINT_OPS_DIR', plugin_dir_path(__FILE__));
define('GLINT_OPS_URL', plugin_dir_url(__FILE__));

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
});

require_once GLINT_OPS_DIR . 'includes/class-auth.php';
require_once GLINT_OPS_DIR . 'includes/class-cors.php';
require_once GLINT_OPS_DIR . 'includes/class-orders.php';
require_once GLINT_OPS_DIR . 'includes/class-products.php';
require_once GLINT_OPS_DIR . 'includes/class-customers.php';
require_once GLINT_OPS_DIR . 'includes/class-dashboard.php';
require_once GLINT_OPS_DIR . 'includes/class-rest-controller.php';
require_once GLINT_OPS_DIR . 'includes/class-admin.php';

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>';
            esc_html_e('Glint Ops requires WooCommerce to be installed and active.', 'glint-ops');
            echo '</p></div>';
        });
        return;
    }

    CORS::init();
    add_action('rest_api_init', [REST_Controller::class, 'register_routes']);
    add_filter('rest_authentication_errors', [Auth::class, 'clear_companion_auth_error'], 200, 1);

    if (is_admin()) {
        new Admin();
    }
});

register_activation_hook(GLINT_OPS_FILE, function () {
    // Set defaults without overwriting existing Glint Ops settings.
    add_option('glint_ops_session_timeout', 24);
    add_option('glint_ops_tracking_order_status', 'none');
    add_option('glint_ops_allowed_origins', "http://localhost:8080\nhttp://127.0.0.1:8080");

    // Never revive bearer tokens invalidated by deactivating a previous build.
    add_option(Auth::SESSIONS_OPTION, [], '', false);
});

register_deactivation_hook(GLINT_OPS_FILE, function () {
    delete_option(Auth::SESSIONS_OPTION);
});
