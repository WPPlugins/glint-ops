<?php
/**
 * Authentication, authorization, session tokens, and rate limiting for Glint Ops.
 */

namespace Glint\Ops;

use WP_Error;
use WP_REST_Request;
use WP_User;

defined('ABSPATH') || exit;

class Auth {

    const SESSIONS_OPTION = 'glint_ops_sessions';
    const MAX_SESSIONS    = 100;

    /**
     * Extract Authorization header even on hosts that relocate it.
     *
     * @param WP_REST_Request $request
     * @return string
     */
    public static function get_authorization_header($request) {
        foreach (['authorization', 'x-glint-ops-authorization'] as $name) {
            $header = (string) $request->get_header($name);
            if ('' !== $header) {
                return trim($header);
            }
        }

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key])) {
                return sanitize_text_field(wp_unslash($_SERVER[$key]));
            }
        }

        return '';
    }

    /**
     * Authenticate a request using Bearer session token, WooCommerce REST API key, or WP Application Password.
     *
     * @param WP_REST_Request $request
     * @return array|WP_Error
     */
    public static function authenticate_request($request, $allow_bearer = true) {
        $header = self::get_authorization_header($request);

        if ('' === $header) {
            return new WP_Error(
                'glint_ops_unauthorized',
                __('Authentication required.', 'glint-ops'),
                ['status' => 401]
            );
        }

        if ($allow_bearer && 0 === stripos($header, 'Bearer ')) {
            $token = trim(substr($header, 7));
            return self::verify_bearer_token($token);
        }

        if (0 === stripos($header, 'Basic ')) {
            $decoded = base64_decode(trim(substr($header, 6)), true);
            if (false === $decoded || false === strpos($decoded, ':')) {
                return new WP_Error('glint_ops_unauthorized', __('Invalid authentication header.', 'glint-ops'), ['status' => 401]);
            }
            list($username, $secret) = explode(':', $decoded, 2);
            return self::verify_credentials($username, $secret);
        }

        return new WP_Error('glint_ops_unauthorized', __('Unsupported authentication scheme.', 'glint-ops'), ['status' => 401]);
    }

    /**
     * Verify either a WooCommerce consumer key/secret or a WordPress Application Password.
     *
     * @param string $identifier
     * @param string $secret
     * @return array|WP_Error
     */
    public static function verify_credentials($identifier, $secret) {
        $identifier = trim((string) $identifier);
        $secret     = trim((string) $secret);

        if ('' === $identifier || '' === $secret) {
            return new WP_Error('glint_ops_unauthorized', __('Invalid credentials.', 'glint-ops'), ['status' => 401]);
        }

        if (0 === strpos($identifier, 'ck_')) {
            return self::verify_woocommerce_key($identifier, $secret);
        }

        return self::verify_application_password($identifier, $secret);
    }

    private static function verify_woocommerce_key($consumer_key, $consumer_secret) {
        global $wpdb;

        if (!function_exists('wc_api_hash')) {
            return new WP_Error('glint_ops_unavailable', __('WooCommerce API hashing is unavailable.', 'glint-ops'), ['status' => 500]);
        }

        $key_hash = wc_api_hash(sanitize_text_field($consumer_key));
        $table    = $wpdb->prefix . 'woocommerce_api_keys';

        // Read the live key record so a WooCommerce revocation takes effect immediately.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT key_id, user_id, permissions, consumer_secret FROM %i WHERE consumer_key = %s LIMIT 1',
                $table,
                $key_hash
            )
        );

        if (!$row || empty($row->consumer_secret) || !hash_equals((string) $row->consumer_secret, $consumer_secret)) {
            return new WP_Error('glint_ops_unauthorized', __('Invalid credentials.', 'glint-ops'), ['status' => 401]);
        }

        $user = get_user_by('id', (int) $row->user_id);
        if (!$user) {
            return new WP_Error('glint_ops_unauthorized', __('API key user no longer exists.', 'glint-ops'), ['status' => 401]);
        }

        $permissions = in_array($row->permissions, ['read', 'write', 'read_write'], true)
            ? $row->permissions
            : 'read';

        $wpdb->update(
            $table,
            ['last_access' => current_time('mysql')],
            ['key_id' => (int) $row->key_id],
            ['%s'],
            ['%d']
        );

        return [
            'user'        => $user,
            'permissions' => $permissions,
            'auth_type'   => 'wc_key',
        ];
    }

    private static function verify_application_password($username, $app_password) {
        if (!function_exists('wp_authenticate_application_password')) {
            return new WP_Error('glint_ops_unauthorized', __('Application passwords are not available.', 'glint-ops'), ['status' => 401]);
        }

        $user = wp_authenticate_application_password(null, $username, $app_password);
        if (is_wp_error($user) || !($user instanceof WP_User)) {
            return new WP_Error('glint_ops_unauthorized', __('Invalid credentials.', 'glint-ops'), ['status' => 401]);
        }

        return [
            'user'        => $user,
            'permissions' => 'read_write',
            'auth_type'   => 'application_password',
        ];
    }

    public static function verify_bearer_token($token) {
        if ('' === $token || strlen($token) < 32 || strlen($token) > 128) {
            return new WP_Error('glint_ops_unauthorized', __('Invalid or expired session.', 'glint-ops'), ['status' => 401]);
        }

        $token_hash = self::hash_token($token);
        $sessions   = self::get_sessions();
        $pruned     = self::prune_sessions($sessions);

        if (count($pruned) !== count($sessions)) {
            update_option(self::SESSIONS_OPTION, $pruned, false);
            $sessions = $pruned;
        }

        if (!isset($sessions[$token_hash]) || !is_array($sessions[$token_hash])) {
            return new WP_Error('glint_ops_unauthorized', __('Invalid or expired session.', 'glint-ops'), ['status' => 401]);
        }

        $session = $sessions[$token_hash];
        if (empty($session['expires_at']) || (int) $session['expires_at'] <= time()) {
            unset($sessions[$token_hash]);
            update_option(self::SESSIONS_OPTION, $sessions, false);
            return new WP_Error('glint_ops_unauthorized', __('Session expired. Please sign in again.', 'glint-ops'), ['status' => 401]);
        }

        $user = get_user_by('id', (int) ($session['user_id'] ?? 0));
        if (!$user) {
            unset($sessions[$token_hash]);
            update_option(self::SESSIONS_OPTION, $sessions, false);
            return new WP_Error('glint_ops_unauthorized', __('Session user no longer exists.', 'glint-ops'), ['status' => 401]);
        }

        return [
            'user'        => $user,
            'permissions' => in_array($session['permissions'] ?? '', ['read', 'write', 'read_write'], true)
                ? $session['permissions']
                : 'read',
            'auth_type'   => 'bearer',
            'token_hash'  => $token_hash,
        ];
    }

    public static function create_session($user, $permissions, $remember = false, $ip = '') {
        $hours = (int) get_option('glint_ops_session_timeout', 24);
        if ($hours < 1) {
            $hours = 24;
        }
        $seconds = $remember ? max($hours, 168) * HOUR_IN_SECONDS : $hours * HOUR_IN_SECONDS;
        $seconds = min($seconds, 30 * DAY_IN_SECONDS);

        $token      = 'ow_' . bin2hex(random_bytes(32));
        $token_hash = self::hash_token($token);
        $expires_at = time() + $seconds;

        $sessions = self::prune_sessions(self::get_sessions());
        $sessions = self::enforce_session_limit($sessions, self::MAX_SESSIONS);

        $sessions[$token_hash] = [
            'user_id'     => (int) $user->ID,
            'permissions' => $permissions,
            'created_at'  => time(),
            'expires_at'  => $expires_at,
            'ip'          => sanitize_text_field($ip),
        ];

        update_option(self::SESSIONS_OPTION, $sessions, false);

        return [
            'token'      => $token,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires_at),
        ];
    }

    public static function revoke_session($token_hash) {
        if ('' === $token_hash) {
            return false;
        }
        $sessions = self::get_sessions();
        if (isset($sessions[$token_hash])) {
            unset($sessions[$token_hash]);
            update_option(self::SESSIONS_OPTION, $sessions, false);
            return true;
        }
        return false;
    }

    public static function revoke_all_sessions() {
        update_option(self::SESSIONS_OPTION, [], false);
    }

    public static function count_active_sessions() {
        return count(self::prune_sessions(self::get_sessions()));
    }

    /**
     * Whether the current REST request targets the Glint Ops namespace.
     *
     * @return bool
     */
    public static function is_companion_request() {
        $route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
        return REST_Controller::is_companion_route($route);
    }

    /**
     * Ignore the core application-password result on Glint Ops routes only.
     *
     * WooCommerce only performs its own REST credential lookup for its own
     * endpoints, and WordPress resolves application passwords through the
     * `determine_current_user` filter. On Glint Ops routes that leaves the
     * application-password resolver running with an OAuth consumer key in the
     * user-login slot, which surfaces as a misleading `invalid_username` error
     * before the Glint Ops handler gets a chance to validate its own credentials.
     *
     * @param WP_Error|null|bool $error REST authentication error, if any.
     * @return WP_Error|null|bool
     */
    public static function clear_companion_auth_error($error) {
        $application_password_error = $GLOBALS['wp_rest_application_password_status'] ?? null;
        if (is_wp_error($error) && $error === $application_password_error && self::is_companion_request()) {
            // The Glint Ops controller validates the supplied credentials itself.
            return null;
        }

        return $error;
    }

    public static function check_permission($request, $capability = 'manage_woocommerce', $access = 'read') {
        if ('OPTIONS' === $request->get_method()) {
            return true;
        }

        $rate = self::rate_limit($request, 'api', 120, MINUTE_IN_SECONDS);
        if (is_wp_error($rate)) {
            return $rate;
        }

        $auth = self::authenticate_request($request);
        if (is_wp_error($auth)) {
            return $auth;
        }

        $user        = $auth['user'];
        $permissions = $auth['permissions'];

        if (!self::permission_allows($permissions, $access)) {
            return new WP_Error(
                'glint_ops_forbidden',
                'write' === $access
                    ? __('This credential does not have write permission.', 'glint-ops')
                    : __('This credential does not have read permission.', 'glint-ops'),
                ['status' => 403]
            );
        }

        if (!user_can($user, $capability) && !user_can($user, 'manage_woocommerce')) {
            return new WP_Error(
                'glint_ops_forbidden',
                __('Your WordPress account lacks permission for this action.', 'glint-ops'),
                ['status' => 403]
            );
        }

        wp_set_current_user($user->ID);
        $request->set_param('_glint_ops_auth', $auth);

        return true;
    }

    public static function permission_allows($permissions, $access) {
        if ('read_write' === $permissions) {
            return true;
        }
        if ('read' === $access) {
            return 'read' === $permissions;
        }
        if ('write' === $access) {
            return 'write' === $permissions;
        }
        return false;
    }

    public static function hash_token($token) {
        return hash('sha256', (string) $token);
    }

    public static function rate_limit($request, $bucket, $limit, $window_seconds) {
        $ip  = self::get_client_ip();
        $key = 'glint_ops_rl_' . md5($bucket . '|' . $ip);
        $now = time();

        $state = get_transient($key);
        if (!is_array($state) || !isset($state['count'], $state['reset']) || $state['reset'] <= $now) {
            $state = [
                'count' => 1,
                'reset' => $now + $window_seconds,
            ];
            set_transient($key, $state, $window_seconds);
            return true;
        }

        if ((int) $state['count'] >= $limit) {
            $retry_after = max(1, (int) $state['reset'] - $now);
            return new WP_Error(
                'glint_ops_rate_limited',
                __('Too many requests. Please wait before retrying.', 'glint-ops'),
                [
                    'status'      => 429,
                    'retry_after' => $retry_after,
                ]
            );
        }

        $state['count'] = (int) $state['count'] + 1;
        set_transient($key, $state, max(1, (int) $state['reset'] - $now));
        return true;
    }

    public static function get_client_ip() {
        return !empty($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR']))
            : '0.0.0.0';
    }

    private static function get_sessions() {
        $sessions = get_option(self::SESSIONS_OPTION, []);
        return is_array($sessions) ? $sessions : [];
    }

    public static function prune_sessions($sessions) {
        $now    = time();
        $active = [];
        foreach ($sessions as $hash => $entry) {
            if (is_array($entry) && !empty($entry['expires_at']) && (int) $entry['expires_at'] > $now) {
                $active[$hash] = $entry;
            }
        }
        return $active;
    }

    public static function enforce_session_limit($sessions, $max = self::MAX_SESSIONS) {
        if (count($sessions) < $max) {
            return $sessions;
        }
        uasort($sessions, function ($a, $b) {
            return ((int) ($a['created_at'] ?? 0)) <=> ((int) ($b['created_at'] ?? 0));
        });
        while (count($sessions) >= $max) {
            array_shift($sessions);
        }
        return $sessions;
    }
}
