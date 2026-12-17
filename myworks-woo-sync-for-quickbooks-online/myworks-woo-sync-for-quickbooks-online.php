<?php
/**
 *
 * @link              https://myworks.software/integrations/sync-woocommerce-quickbooks-online
 * @since             1.0.0
 * @package           MyWorks_WC_QBO_Sync
 *
 * @wordpress-plugin
 * Plugin Name:       MyWorks Sync for WooCommerce & QuickBooks Online
 * Plugin URI:        https://myworks.software/integrations/sync-woocommerce-quickbooks-online
 * Description:       Automatically sync your WooCommerce store with QuickBooks Online - in real-time! Easily sync customers, orders, payments, products, inventory and more between your WooCommerce store and QuickBooks Online. Your complete solution to streamline your accounting workflow.
 * Version:           3.1.3
 * Author:            MyWorks
 * Author URI:        https://myworks.software/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Developer: 		  MyWorks
 * Developer URI:     https://myworks.software/
 * Text Domain:       quickbooks-sync-for-woocommerce
 * Domain Path:       /languages
 * Requires at least: 5.3
 * Requires PHP: 7.3
 * Requires Plugins: woocommerce
 * WC requires at least: 3.0
 * WC tested up to: 11.4.0
 *
 * Copyright: © 2011-2025 MyWorks.
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'MW_QBO_SYNC_EXT_DOMAIN' ) ) {
	define('MW_QBO_SYNC_EXT_DOMAIN','mw_wc_qbo_sync');
}

if ( ! defined( 'MW_QBO_SYNC_LOG_DIR' ) ) {
	define('MW_QBO_SYNC_LOG_DIR', plugin_dir_path(__FILE__) . 'log/');
}

// Define QB_ADMIN_SETUP_PLUGIN_FILE.
if ( ! defined( 'QB_ADMIN_SETUP_PLUGIN_FILE' ) ) {
	define( 'QB_ADMIN_SETUP_PLUGIN_FILE', __FILE__ );
}

// Define QuickBooks Request Logging - Set to true to enable logging, false to disable
if ( ! defined( 'MW_QBO_SYNC_DEBUG_LOGGING' ) ) {
	define( 'MW_QBO_SYNC_DEBUG_LOGGING', false ); // Change to false to disable QB request logging
}

/**/
require_once trailingslashit(dirname(__FILE__)).'includes/class-myworks-wc-qbo-sync-admin-pointers.php';
require_once trailingslashit(dirname(__FILE__)).'includes/class-myworks-wc-qbo-sync-admin-deactivation-popup.php';

/*HPOS compatibility declare*/
add_action( 'before_woocommerce_init', function() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-plugin-name-activator.php
 */
function myworks_woo_sync_for_quickbooks_online_activate() {
	/**/
	$active_plugins = apply_filters( 'active_plugins', get_option( 'active_plugins' ) );
	if(is_array($active_plugins) && in_array('myworks-wc-qbo-sync/myworks-wc-qbo-sync.php',$active_plugins)){
		$op_k = array_search ('myworks-wc-qbo-sync/myworks-wc-qbo-sync.php', $active_plugins);
		if(isset($active_plugins[$op_k])){
			unset($active_plugins[$op_k]);
			if(!empty($active_plugins)){
				$active_plugins = array_values($active_plugins);
				update_option('active_plugins',$active_plugins);
			}
		}
	}
	
	/**/
	global $wp_filesystem;
	$old_plugin = 'myworks-wc-qbo-sync/myworks-wc-qbo-sync.php';
	$old_plugin_path = WP_PLUGIN_DIR.'/'.$old_plugin;
	if ( file_exists( $old_plugin_path ) ) {
		// $wp_filesystem is not initialised during activation; calling ->delete() on null was a fatal.
		// WP_Filesystem() can return false yet leave an unconnected object (e.g. FTP without
		// credentials), and an object set earlier in the request may be one of those, so always
		// (re)initialise and only delete when this call reported success.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() && ! empty( $wp_filesystem ) ) {
			$wp_filesystem->delete( $old_plugin_path, true );
		}
	}	
	
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-myworks-wc-qbo-sync-activator.php';
	MyWorks_WC_QBO_Sync_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-plugin-name-deactivator.php
 */
function myworks_woo_sync_for_quickbooks_online_deactivate() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-myworks-wc-qbo-sync-deactivator.php';
	MyWorks_WC_QBO_Sync_Deactivator::deactivate();
}

register_activation_hook( __FILE__, 'myworks_woo_sync_for_quickbooks_online_activate' );
register_deactivation_hook( __FILE__, 'myworks_woo_sync_for_quickbooks_online_deactivate' );

/**
* Admin action links
*/

function myworks_woo_sync_for_quickbooks_online_action_links($links) {
		/**/
		if(get_option('mw_wc_qbo_sync_is_valid_license') == 'true'){
			$links[] = '<a href="' . admin_url( 'admin.php?page=myworks-wc-qbo-sync-settings' ) . '">Settings</a>';
		}else{
			$links[] = '<a href="' . admin_url( 'admin.php?page=myworks-wc-qbo-sync-connection' ) . '">Connection</a>';
		}
		
		$adminlinks = array(			
			'<a target="_blank" href="https://support.myworks.software/en_US/360003544674-WooCommerce-Sync-for-QuickBooks-Online">Help Center</a>',
			'<a target="_blank" href="https://app.myworks.software/changelogs/myworks-woo-sync-for-quickbooks-online/changelog.txt">Changelog</a>',
		 );
		$adminlinks[] = '';
		return array_merge( $links, $adminlinks );
}

add_filter( 'plugin_action_links_' . plugin_basename(__FILE__), 'myworks_woo_sync_for_quickbooks_online_action_links' );

/**
 * QuickBooks online plugin setup
 */
 
//require plugin_dir_path( __FILE__ ) . 'includes/class-myworks-wc-qbo-admin-setup.php';

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require plugin_dir_path( __FILE__ ) . 'includes/class-myworks-wc-qbo-sync.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    1.0.0
 */
function myworks_woo_sync_for_quickbooks_online_run() {
	$myworks_wc_qbo_sync = new MyWorks_WC_QBO_Sync();	
	$myworks_wc_qbo_sync->run();
}


myworks_woo_sync_for_quickbooks_online_run();



