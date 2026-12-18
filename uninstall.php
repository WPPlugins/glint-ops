<?php
/**
 * Remove settings and web sessions when Glint Ops is deleted.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'glint_ops_allowed_origins' );
delete_option( 'glint_ops_session_timeout' );
delete_option( 'glint_ops_tracking_order_status' );
delete_option( 'glint_ops_sessions' );
