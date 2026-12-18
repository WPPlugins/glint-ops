<?php
/**
 * REST route registration for Glint Ops.
 */

namespace Glint\Ops;

use WC_Order;
use WC_Product;
use WC_Product_Variation;
use WP_Error;
use WP_REST_Response;

defined('ABSPATH') || exit;

class REST_Controller {

    const REST_NAMESPACE = 'glint-ops/v1';
    private const NAMESPACES = [self::REST_NAMESPACE, 'glint/v1'];

    public static function is_companion_route($route) {
        foreach (self::NAMESPACES as $namespace) {
            if (is_string($route) && str_starts_with($route, '/' . $namespace . '/')) {
                return true;
            }
        }
        return false;
    }

    public static function register_routes() {
        foreach (self::NAMESPACES as $namespace) {
            self::register_namespace($namespace);
        }
    }

    private static function register_namespace($namespace) {
        register_rest_route($namespace, '/auth/session', [
            'methods'             => ['POST', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_create_session'],
            'permission_callback' => [__CLASS__, 'check_session_create_permissions'],
        ]);

        register_rest_route($namespace, '/auth/logout', [
            'methods'             => ['POST', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_logout'],
            'permission_callback' => function ($request) {
                return Auth::check_permission($request, 'edit_shop_orders', 'read');
            },
        ]);

        register_rest_route($namespace, '/capabilities', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_capabilities'],
            'permission_callback' => function ($request) {
                return Auth::check_permission($request, 'edit_shop_orders', 'read');
            },
        ]);

        register_rest_route($namespace, '/dashboard', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_dashboard'],
            'permission_callback' => function ($request) {
                $permission = self::check_order_collection_permissions($request);
                if (true !== $permission || 'OPTIONS' === $request->get_method()) {
                    return $permission;
                }
                return current_user_can('edit_products') ? true : self::forbidden();
            },
            'args'                => [
                'after'  => ['type' => 'string', 'required' => false],
                'before' => ['type' => 'string', 'required' => false],
            ],
        ]);

        register_rest_route($namespace, '/orders', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_list_orders'],
            'permission_callback' => function ($request) {
                return self::check_order_collection_permissions($request);
            },
            'args'                => [
                'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                'per_page' => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100],
                'status'   => ['type' => 'string', 'default' => 'any'],
                'search'   => ['type' => 'string', 'default' => ''],
            ],
        ]);

        register_rest_route($namespace, '/orders/(?P<id>\d+)', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_get_order'],
            'permission_callback' => function ($request) {
                return self::check_order_permissions($request, 'read');
            },
        ]);

        register_rest_route($namespace, '/orders/(?P<id>\d+)/status', [
            'methods'             => ['PUT', 'POST', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_update_order_status'],
            'permission_callback' => function ($request) {
                return self::check_order_permissions($request, 'write');
            },
            'args'                => [
                'status' => ['type' => 'string', 'required' => true],
            ],
        ]);

        register_rest_route($namespace, '/orders/(?P<id>\d+)/tracking', [
            'methods'             => ['POST', 'PUT', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_assign_tracking'],
            'permission_callback' => function ($request) {
                return self::check_order_permissions($request, 'write');
            },
            'args'                => [
                'tracking_number' => ['type' => 'string', 'required' => true],
                'carrier'         => ['type' => 'string', 'default' => 'canada_post'],
            ],
        ]);

        register_rest_route($namespace, '/orders/(?P<id>\d+)/notes', [
            [
                'methods'             => ['GET', 'OPTIONS'],
                'callback'            => [__CLASS__, 'handle_get_order_notes'],
                'permission_callback' => function ($request) {
                    return self::check_order_permissions($request, 'read');
                },
            ],
            [
                'methods'             => ['POST'],
                'callback'            => [__CLASS__, 'handle_add_order_note'],
                'permission_callback' => function ($request) {
                    return self::check_order_permissions($request, 'write');
                },
                'args'                => [
                    'note'          => ['type' => 'string', 'required' => true],
                    'customer_note' => ['type' => 'boolean', 'default' => false],
                ],
            ],
        ]);

        register_rest_route($namespace, '/products', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_list_products'],
            'permission_callback' => function ($request) {
                return Auth::check_permission($request, 'edit_products', 'read');
            },
            'args'                => [
                'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                'per_page' => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100],
                'search'   => ['type' => 'string', 'default' => ''],
                'type'     => ['type' => 'string', 'default' => ''],
            ],
        ]);

        register_rest_route($namespace, '/products/(?P<id>\d+)', [
            [
                'methods'             => ['GET', 'OPTIONS'],
                'callback'            => [__CLASS__, 'handle_get_product'],
                'permission_callback' => function ($request) {
                    return self::check_product_permissions($request, 'read');
                },
            ],
            [
                'methods'             => ['PUT', 'POST'],
                'callback'            => [__CLASS__, 'handle_update_product'],
                'permission_callback' => function ($request) {
                    return self::check_product_permissions($request, 'write');
                },
            ],
        ]);

        register_rest_route($namespace, '/customers', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_list_customers'],
            'permission_callback' => function ($request) {
                return Auth::check_permission($request, 'list_users', 'read');
            },
            'args'                => [
                'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                'per_page' => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100],
                'search'   => ['type' => 'string', 'default' => ''],
            ],
        ]);

        register_rest_route($namespace, '/customers/(?P<id>\d+)', [
            'methods'             => ['GET', 'OPTIONS'],
            'callback'            => [__CLASS__, 'handle_get_customer'],
            'permission_callback' => function ($request) {
                return Auth::check_permission($request, 'list_users', 'read');
            },
        ]);
    }

    private static function check_order_collection_permissions($request) {
        $permission = Auth::check_permission($request, 'edit_shop_orders', 'read');
        if (true !== $permission || 'OPTIONS' === $request->get_method()) {
            return $permission;
        }

        return current_user_can('edit_others_shop_orders') && current_user_can('read_private_shop_orders')
            ? true
            : self::forbidden();
    }

    private static function check_order_permissions($request, $access) {
        $permission = Auth::check_permission($request, 'edit_shop_orders', $access);
        if (true !== $permission || 'OPTIONS' === $request->get_method()) {
            return $permission;
        }

        $order_id = self::route_id($request);
        if ('yes' !== get_option('woocommerce_custom_orders_table_enabled')) {
            $post = $order_id ? get_post($order_id) : null;
            if ($post && 'shop_order' === $post->post_type) {
                if ((int) $post->post_author !== get_current_user_id() && !current_user_can('edit_others_shop_orders')) {
                    return self::forbidden();
                }
                $capability = 'write' === $access ? 'edit_shop_order' : 'read_shop_order';
                return current_user_can($capability, $order_id) ? true : self::forbidden();
            }
        } else {
            // HPOS orders can have no order post. A customer ID does not represent a staff owner.
            if (!current_user_can('edit_others_shop_orders') ||
                ('read' === $access && !current_user_can('read_private_shop_orders'))) {
                return self::forbidden();
            }
            $order = $order_id ? wc_get_order($order_id) : false;
            if ($order instanceof WC_Order && 'shop_order' === $order->get_type()) {
                $status = $order->get_status();
                $status = get_post_status_object($status) ?: get_post_status_object('wc-' . $status);
                if ('write' === $access && $status) {
                    $published = $status->public || 'future' === $status->name;
                    if (($status->private && !current_user_can('edit_private_shop_orders')) ||
                        ($published && !current_user_can('edit_published_shop_orders'))) {
                        return self::forbidden();
                    }
                }
                return true;
            }
        }

        return new WP_Error('glint_ops_order_not_found', __('Order not found.', 'glint-ops'), ['status' => 404]);
    }

    private static function check_product_permissions($request, $access) {
        $permission = Auth::check_permission($request, 'edit_products', $access);
        if (true !== $permission || 'OPTIONS' === $request->get_method()) {
            return $permission;
        }

        $product_id = self::route_id($request);
        $product = $product_id ? wc_get_product($product_id) : false;
        if (!$product instanceof WC_Product) {
            return new WP_Error('glint_ops_product_not_found', __('Product not found.', 'glint-ops'), ['status' => 404]);
        }

        // Variations are managed within their parent product's permissions.
        $product_id = $product instanceof WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
        $capability = 'write' === $access ? 'edit_product' : 'read_product';
        return $product_id && current_user_can($capability, $product_id) ? true : self::forbidden();
    }

    private static function route_id($request) {
        $params = $request->get_url_params();
        return (int) $params['id'];
    }

    private static function forbidden() {
        return new WP_Error(
            'glint_ops_forbidden',
            __('Your WordPress account lacks permission for this action.', 'glint-ops'),
            ['status' => 403]
        );
    }

    public static function check_session_create_permissions($request) {
        if ('OPTIONS' === $request->get_method()) {
            return true;
        }
        $rate = Auth::rate_limit($request, 'auth_session', 10, MINUTE_IN_SECONDS);
        if (is_wp_error($rate)) {
            return $rate;
        }
        $is_local = function_exists('wp_get_environment_type') && 'local' === wp_get_environment_type();
        if (!is_ssl() && !$is_local) {
            return new WP_Error('glint_ops_https_required', __('HTTPS is required to create a session.', 'glint-ops'), ['status' => 403]);
        }
        return true;
    }

    public static function handle_create_session($request) {
        $auth = Auth::authenticate_request($request, false);

        if (is_wp_error($auth)) {
            $body = $request->get_json_params();
            if (is_array($body)) {
                if (!empty($body['consumer_key']) && !empty($body['consumer_secret'])) {
                    $auth = Auth::verify_credentials($body['consumer_key'], $body['consumer_secret']);
                } elseif (!empty($body['username']) && !empty($body['application_password'])) {
                    $auth = Auth::verify_credentials($body['username'], $body['application_password']);
                }
            }
        }

        if (is_wp_error($auth)) {
            return $auth;
        }

        $user = $auth['user'];
        if (!user_can($user, 'edit_shop_orders') && !user_can($user, 'manage_woocommerce')) {
            return new WP_Error(
                'glint_ops_forbidden',
                __('Account does not have WooCommerce management permissions.', 'glint-ops'),
                ['status' => 403]
            );
        }

        $remember = (bool) $request->get_param('remember');
        $session  = Auth::create_session(
            $user,
            $auth['permissions'],
            $remember,
            Auth::get_client_ip()
        );

        return rest_ensure_response([
            'token'       => $session['token'],
            'expires_at'  => $session['expires_at'],
            'permissions' => $auth['permissions'],
            'user'        => [
                'id'           => (int) $user->ID,
                'display_name' => (string) $user->display_name,
            ],
            'store'       => self::store_profile(),
        ]);
    }

    public static function handle_logout($request) {
        $auth = $request->get_param('_glint_ops_auth');
        if (is_array($auth) && !empty($auth['token_hash'])) {
            Auth::revoke_session($auth['token_hash']);
        }
        return rest_ensure_response(['success' => true]);
    }

    public static function handle_capabilities($request) {
        $auth = $request->get_param('_glint_ops_auth');
        return rest_ensure_response([
            'version'            => GLINT_OPS_VERSION,
            'features'           => [
                'sessions',
                'dashboard',
                'orders',
                'tracking',
                'notes',
                'products',
                'variations',
                'customers',
            ],
            'permissions'        => is_array($auth) ? ($auth['permissions'] ?? 'read') : 'read',
            'store'              => self::store_profile(),
            'available_statuses' => Orders::get_available_statuses(),
        ]);
    }

    public static function handle_dashboard($request) {
        $result = Dashboard::get_summary(
            (string) $request->get_param('after'),
            (string) $request->get_param('before')
        );
        return rest_ensure_response($result);
    }

    public static function handle_list_orders($request) {
        $raw_status = (string) $request->get_param('status');
        $statuses   = array_filter(array_map('trim', explode(',', $raw_status)));
        $result     = Orders::list_orders(
            (int) $request->get_param('page'),
            (int) $request->get_param('per_page'),
            $statuses,
            (string) $request->get_param('search')
        );
        return self::paginated_response($result);
    }

    public static function handle_get_order($request) {
        return rest_ensure_response(Orders::get_order(self::route_id($request)));
    }

    public static function handle_update_order_status($request) {
        return rest_ensure_response(
            Orders::update_status(self::route_id($request), (string) $request->get_param('status'))
        );
    }

    public static function handle_assign_tracking($request) {
        return rest_ensure_response(
            Orders::assign_tracking(
                self::route_id($request),
                (string) $request->get_param('tracking_number'),
                (string) $request->get_param('carrier')
            )
        );
    }

    public static function handle_get_order_notes($request) {
        $private_only = filter_var($request->get_param('private_only'), FILTER_VALIDATE_BOOLEAN);
        return rest_ensure_response(Orders::get_notes(self::route_id($request), $private_only));
    }

    public static function handle_add_order_note($request) {
        return rest_ensure_response(
            Orders::add_note(
                self::route_id($request),
                (string) $request->get_param('note'),
                (bool) $request->get_param('customer_note')
            )
        );
    }

    public static function handle_list_products($request) {
        $statuses = ['publish'];
        if (current_user_can('edit_others_products')) {
            $statuses[] = 'draft';
        }
        if (current_user_can('read_private_products')) {
            $statuses[] = 'private';
        }

        $result = Products::list_products(
            (int) $request->get_param('page'),
            (int) $request->get_param('per_page'),
            (string) $request->get_param('search'),
            (string) $request->get_param('type'),
            $statuses
        );
        return self::paginated_response($result);
    }

    public static function handle_get_product($request) {
        return rest_ensure_response(Products::get_product(self::route_id($request)));
    }

    public static function handle_update_product($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_params();
        }
        return rest_ensure_response(Products::update_product(self::route_id($request), $body));
    }

    public static function handle_list_customers($request) {
        $result = Customers::list_customers(
            (int) $request->get_param('page'),
            (int) $request->get_param('per_page'),
            (string) $request->get_param('search')
        );
        return self::paginated_response($result);
    }

    public static function handle_get_customer($request) {
        return rest_ensure_response(Customers::get_customer((int) $request['id']));
    }

    private static function paginated_response($result) {
        if (is_wp_error($result)) {
            return $result;
        }
        $response = rest_ensure_response($result);
        if ($response instanceof WP_REST_Response) {
            if (isset($result['total'])) {
                $response->header('X-WP-Total', (string) (int) $result['total']);
            }
            if (isset($result['total_pages'])) {
                $response->header('X-WP-TotalPages', (string) (int) $result['total_pages']);
            }
        }
        return $response;
    }

    private static function store_profile() {
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD';
        $symbol   = function_exists('get_woocommerce_currency_symbol')
            ? html_entity_decode(get_woocommerce_currency_symbol($currency), ENT_QUOTES, 'UTF-8')
            : '$';
        $url = home_url();
        if (0 === strpos($url, 'http://') && is_ssl()) {
            $url = 'https://' . substr($url, 7);
        }

        return [
            'name'            => html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
            'url'             => $url,
            'currency'        => (string) $currency,
            'currency_symbol' => (string) $symbol,
            'timezone'        => function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC',
        ];
    }
}
