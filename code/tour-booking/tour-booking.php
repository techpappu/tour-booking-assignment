<?php
/**
 * Plugin Name: Tour Booking
 * Description: Custom tour booking plugin with search, Gutenberg block, WooCommerce checkout, and supplier sync.
 * Version: 0.1.0
 * Author: Candidate
 * Requires PHP: 8.1
 * Text Domain: tour-booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TB_VERSION', '0.2.0' );
define( 'TB_PLUGIN_FILE', __FILE__ );
define( 'TB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'TB_CANCELLATION_WINDOW_HOURS' ) ) {
	define( 'TB_CANCELLATION_WINDOW_HOURS', 24 );
}

require_once TB_PLUGIN_DIR . 'includes/class-database.php';
require_once TB_PLUGIN_DIR . 'includes/class-post-types.php';
require_once TB_PLUGIN_DIR . 'includes/class-templates.php';
require_once TB_PLUGIN_DIR . 'includes/class-supplier-sync.php';
require_once TB_PLUGIN_DIR . 'includes/class-booking-service.php';
require_once TB_PLUGIN_DIR . 'includes/class-search-service.php';
require_once TB_PLUGIN_DIR . 'includes/class-woocommerce.php';
require_once TB_PLUGIN_DIR . 'includes/class-admin.php';
require_once TB_PLUGIN_DIR . 'includes/class-rest-api.php';
require_once TB_PLUGIN_DIR . 'includes/class-frontend.php';
require_once TB_PLUGIN_DIR . 'includes/class-blocks.php';

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TB_PLUGIN_FILE, true );
		}
	}
);

/**
 * Plugin activation hook: create tables, register CPT/taxonomy, and flush rewrite rules.
 */
function tb_activate_plugin(): void {
	TB_Database::activate();
	TB_Post_Types::register();
	if ( class_exists( 'TB_WooCommerce' ) ) {
		TB_WooCommerce::add_my_account_endpoint();
	}
	flush_rewrite_rules();
}
register_activation_hook( TB_PLUGIN_FILE, 'tb_activate_plugin' );

/**
 * Plugin deactivation hook: flush rewrite rules cleanly.
 */
function tb_deactivate_plugin(): void {
	if ( function_exists( 'as_unschedule_all_actions' ) && class_exists( 'ActionScheduler' ) && ActionScheduler::is_initialized() ) {
		as_unschedule_all_actions( TB_WooCommerce::CRON_EXPIRE_HOLDS_HOOK, array(), 'tour-booking' );
		as_unschedule_all_actions( TB_Supplier_Sync::CRON_RECONCILE_HOOK, array(), 'tour-booking' );
	}
	wp_clear_scheduled_hook( TB_WooCommerce::CRON_EXPIRE_HOLDS_HOOK );
	wp_clear_scheduled_hook( TB_Supplier_Sync::CRON_RECONCILE_HOOK );
	flush_rewrite_rules();
}
register_deactivation_hook( TB_PLUGIN_FILE, 'tb_deactivate_plugin' );

// Bootstrap modular plugin services.
TB_Database::init();
TB_Post_Types::init();
TB_Supplier_Sync::init();
TB_WooCommerce::init();
TB_Admin::init();
TB_REST_API::init();
TB_Frontend::init();
TB_Blocks::init();
