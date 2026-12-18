<?php
/**
 * WordPress Admin Settings & Local Pairing Payload Generator for Glint Ops.
 */

namespace Glint\Ops;

use WP_Error;

defined('ABSPATH') || exit;

class Admin {

    private $generated_payload = null;

    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu_page']);
    }

    public function add_menu_page() {
        $page = add_submenu_page(
            'woocommerce',
            __('Glint Ops for WooCommerce', 'glint-ops'),
            __('Glint', 'glint-ops'),
            'manage_woocommerce',
            'glint-ops',
            [$this, 'render_page']
        );
        if ($page) {
            add_action('load-' . $page, [$this, 'prepare_page']);
        }
    }

    public function prepare_page() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        nocache_headers();
        wp_enqueue_style('glint-ops-admin', GLINT_OPS_URL . 'assets/admin.css', [], GLINT_OPS_VERSION);

        $this->handle_actions($this->generated_payload);
        if (is_array($this->generated_payload)) {
            wp_enqueue_script('glint-ops-qrcode', GLINT_OPS_URL . 'assets/vendor/qrcode.js', [], '2.0.4', true);
            wp_enqueue_script('glint-ops-pairing', GLINT_OPS_URL . 'assets/pairing.js', ['glint-ops-qrcode'], GLINT_OPS_VERSION, true);
        }
    }

    public function render_page() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'glint-ops'));
        }

        $allowed_origins = (string) get_option('glint_ops_allowed_origins', '');
        $session_timeout = (int) get_option('glint_ops_session_timeout', 24);
        $tracking_status = (string) get_option('glint_ops_tracking_order_status', 'none');
        $active_sessions = Auth::count_active_sessions();
        $statuses        = Orders::get_available_statuses();
        ?>
        <div class="wrap glint-ops">
            <div class="glint-ops-signature">
                <img src="<?php echo esc_url(GLINT_OPS_URL . 'assets/Glint-primary.svg'); ?>" width="168" height="44" alt="Glint">
                <span dir="ltr">v<?php echo esc_html(GLINT_OPS_VERSION); ?></span>
            </div>

            <h1><?php esc_html_e('Glint Ops for WooCommerce', 'glint-ops'); ?></h1>
            <p><?php
                /* translators: %s: Glint Ops REST API path. */
                printf(esc_html__('Connect Glint Ops clients through %s with WooCommerce REST API keys or WordPress Application Passwords.', 'glint-ops'), '<code dir="ltr">/wp-json/' . esc_html(REST_Controller::REST_NAMESPACE) . '/</code>');
            ?></p>

            <?php settings_errors('glint_ops_settings'); ?>

            <section class="glint-ops-pair">
                <h2><?php esc_html_e('Pair a phone or web app', 'glint-ops'); ?></h2>
                <p><?php
                    /* translators: %s: WordPress account login. */
                    printf(esc_html__('Create a WooCommerce REST API key for your WordPress account (%s). The consumer secret is shown only once.', 'glint-ops'), '<bdi><code>' . esc_html(wp_get_current_user()->user_login) . '</code></bdi>');
                ?> <a href="<?php echo esc_url(admin_url('admin.php?page=wc-settings&tab=advanced&section=keys')); ?>"><?php esc_html_e('Manage WooCommerce API keys', 'glint-ops'); ?></a></p>

                <form method="post" class="glint-ops-controls">
                    <?php wp_nonce_field('glint_ops_generate_key', 'glint_ops_generate_key_nonce'); ?>
                    <label for="glint_ops_key_permissions"><strong><?php esc_html_e('Permissions:', 'glint-ops'); ?></strong></label>
                    <select id="glint_ops_key_permissions" name="glint_ops_key_permissions">
                        <option value="read_write"><?php esc_html_e('Read/Write (Orders, Tracking, Products, Customers)', 'glint-ops'); ?></option>
                        <option value="read"><?php esc_html_e('Read Only', 'glint-ops'); ?></option>
                    </select>
                    <?php submit_button(__('Generate pairing QR', 'glint-ops'), 'primary', 'glint_ops_generate_key', false); ?>
                </form>

                <?php if (is_array($this->generated_payload)) : ?>
                    <div id="glint-ops-pairing" class="glint-ops-result">
                        <p><strong><?php esc_html_e('Open Glint Ops and choose Scan QR Code.', 'glint-ops'); ?></strong></p>
                        <canvas id="glint-ops-pairing-qr" role="img" aria-label="<?php esc_attr_e('Glint Ops store pairing QR code', 'glint-ops'); ?>" hidden></canvas>
                        <p><?php esc_html_e('This payload grants the same access as your API key and will only be shown once.', 'glint-ops'); ?></p>
                        <details id="glint-ops-pairing-fallback">
                            <summary><?php esc_html_e('Copy pairing JSON', 'glint-ops'); ?></summary>
                            <p><textarea id="glint-ops-pairing-json" rows="3" class="large-text code" aria-label="<?php esc_attr_e('Copy pairing JSON', 'glint-ops'); ?>" dir="ltr" readonly><?php echo esc_textarea(wp_json_encode($this->generated_payload, JSON_UNESCAPED_SLASHES)); ?></textarea></p>
                            <p>
                                <button id="glint-ops-copy-pairing" type="button" class="button" hidden><?php esc_html_e('Copy JSON', 'glint-ops'); ?></button>
                                <span id="glint-ops-copy-status" role="status" hidden><?php esc_html_e('Pairing JSON copied.', 'glint-ops'); ?></span>
                            </p>
                        </details>
                    </div>
                <?php endif; ?>
            </section>

            <section class="glint-ops-settings">
                <h2><?php esc_html_e('Security & Workflow Settings', 'glint-ops'); ?></h2>
                <form method="post">
                    <?php wp_nonce_field('glint_ops_save_settings', 'glint_ops_settings_nonce'); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="glint_ops_allowed_origins"><?php esc_html_e('Allowed Webapp Origins (CORS)', 'glint-ops'); ?></label></th>
                            <td>
                                <textarea id="glint_ops_allowed_origins" name="glint_ops_allowed_origins" rows="4" class="large-text code" dir="ltr" placeholder="https://app.example.com&#10;http://localhost:8080"><?php echo esc_textarea($allowed_origins); ?></textarea>
                                <p class="description"><?php
                                    printf(
                                        /* translators: 1: HTTPS origin example, 2: local origin example, 3: wildcard. */
                                        esc_html__('Enter one origin per line, such as %1$s or %2$s. Avoid %3$s in production.', 'glint-ops'),
                                        '<code dir="ltr">https://scanner.example.com</code>',
                                        '<code dir="ltr">http://localhost:8080</code>',
                                        '<code>*</code>'
                                    );
                                ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="glint_ops_session_timeout"><?php esc_html_e('Webapp Session Timeout', 'glint-ops'); ?></label></th>
                            <td>
                                <select id="glint_ops_session_timeout" name="glint_ops_session_timeout">
                                    <?php
                                    // Reuse the duration translations from WordPress core.
                                    $durations = get_translations_for_domain('default');
                                    foreach ([1, 8, 24, 168, 720] as $hours) {
                                        $days = intdiv($hours, 24);
                                        $label = $hours <= 24
                                            ? sprintf($durations->translate_plural('%s hour', '%s hours', $hours), number_format_i18n($hours))
                                            : sprintf($durations->translate_plural('%s day', '%s days', $days), number_format_i18n($days));
                                        printf(
                                            '<option value="%s"%s>%s</option>',
                                            esc_attr((string) $hours),
                                            selected($session_timeout, $hours, false),
                                            esc_html($label)
                                        );
                                    }
                                    ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="glint_ops_tracking_order_status"><?php esc_html_e('Order Status After Tracking Scan', 'glint-ops'); ?></label></th>
                            <td>
                                <select id="glint_ops_tracking_order_status" name="glint_ops_tracking_order_status">
                                    <option value="none"<?php selected($tracking_status, 'none'); ?>><?php esc_html_e('Do not change automatically', 'glint-ops'); ?></option>
                                    <?php foreach ($statuses as $st) : ?>
                                        <option value="<?php echo esc_attr($st['status']); ?>"<?php selected($tracking_status, $st['status']); ?>>
                                            <?php echo esc_html($st['label']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Active Webapp Sessions', 'glint-ops'); ?></th>
                            <td>
                                <code><?php echo esc_html(number_format_i18n($active_sessions)); ?></code>
                            </td>
                        </tr>
                    </table>

                    <div class="glint-ops-controls">
                        <?php submit_button(__('Save Settings', 'glint-ops'), 'primary', 'glint_ops_save_settings', false); ?>
                        <?php submit_button(
                            __('Revoke All Sessions', 'glint-ops'),
                            'secondary',
                            'glint_ops_revoke_sessions',
                            false,
                            [
                                'onclick' => 'return confirm(' . wp_json_encode(__('Sign out all active Glint Ops webapp sessions?', 'glint-ops'), JSON_HEX_APOS | JSON_HEX_QUOT) . ');',
                            ]
                        ); ?>
                    </div>
                </form>
            </section>

            <a href="https://tsuga.digital/"><?php esc_html_e('Tsuga Digital', 'glint-ops'); ?></a>
        </div>
        <?php
    }

    private function handle_actions(&$generated_payload) {
        if (isset($_POST['glint_ops_generate_key'])) {
            if (!isset($_POST['glint_ops_generate_key_nonce']) ||
                !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['glint_ops_generate_key_nonce'])), 'glint_ops_generate_key')) {
                return;
            }
            $perms = isset($_POST['glint_ops_key_permissions']) ? sanitize_key(wp_unslash($_POST['glint_ops_key_permissions'])) : 'read_write';
            if (!in_array($perms, ['read', 'write', 'read_write'], true)) {
                $perms = 'read_write';
            }
            $created = self::create_woocommerce_key(get_current_user_id(), $perms);
            if (is_wp_error($created)) {
                add_settings_error('glint_ops_settings', 'key_error', $created->get_error_message(), 'error');
            } else {
                $generated_payload = $created;
                add_settings_error('glint_ops_settings', 'key_created', __('New WooCommerce REST API key generated.', 'glint-ops'), 'updated');
            }
            return;
        }

        if (!isset($_POST['glint_ops_settings_nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['glint_ops_settings_nonce'])), 'glint_ops_save_settings')) {
            return;
        }

        if (isset($_POST['glint_ops_revoke_sessions'])) {
            Auth::revoke_all_sessions();
            add_settings_error('glint_ops_settings', 'sessions_revoked', __('All Glint Ops sessions have been revoked.', 'glint-ops'), 'updated');
            return;
        }

        if (isset($_POST['glint_ops_save_settings'])) {
            $origins = isset($_POST['glint_ops_allowed_origins'])
                ? sanitize_textarea_field(wp_unslash($_POST['glint_ops_allowed_origins']))
                : '';
            update_option('glint_ops_allowed_origins', $origins);

            $timeout = isset($_POST['glint_ops_session_timeout']) ? absint($_POST['glint_ops_session_timeout']) : 24;
            if (!in_array($timeout, [1, 8, 24, 168, 720], true)) {
                $timeout = 24;
            }
            update_option('glint_ops_session_timeout', $timeout);

            $status = isset($_POST['glint_ops_tracking_order_status'])
                ? sanitize_key(wp_unslash($_POST['glint_ops_tracking_order_status']))
                : 'none';
            update_option('glint_ops_tracking_order_status', '' !== $status ? $status : 'none');

            add_settings_error('glint_ops_settings', 'settings_saved', __('Settings saved.', 'glint-ops'), 'updated');
        }
    }

    public static function create_woocommerce_key($user_id, $permissions = 'read_write') {
        global $wpdb;

        if (!function_exists('wc_rand_hash') || !function_exists('wc_api_hash')) {
            return new WP_Error('glint_ops_no_woo', __('WooCommerce key helpers unavailable.', 'glint-ops'));
        }

        $consumer_key    = 'ck_' . wc_rand_hash();
        $consumer_secret = 'cs_' . wc_rand_hash();

        $inserted = $wpdb->insert(
            $wpdb->prefix . 'woocommerce_api_keys',
            [
                'user_id'         => absint($user_id),
                'description'     => 'Glint Ops (' . gmdate('Y-m-d H:i') . ' UTC)',
                'permissions'     => $permissions,
                'consumer_key'    => wc_api_hash($consumer_key),
                'consumer_secret' => $consumer_secret,
                'truncated_key'   => substr($consumer_key, -7),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s']
        );

        if (false === $inserted) {
            return new WP_Error('glint_ops_db_error', __('Failed to create WooCommerce API key.', 'glint-ops'));
        }

        $url = home_url();
        if (0 === strpos($url, 'http://')) {
            $url = 'https://' . substr($url, 7);
        }

        return [
            'url'  => $url,
            'ck'   => $consumer_key,
            'cs'   => $consumer_secret,
            'name' => html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
        ];
    }
}
