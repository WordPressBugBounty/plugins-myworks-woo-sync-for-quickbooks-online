<?php

/**
 * Fired during plugin activation
 *
 * @link       http://myworks.design/software/wordpress/woocommerce/myworks-wc-qbo-sync
 * @since      1.0.0
 *
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 */

/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @since      1.0.0
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 * @author     My Works <support@myworks.design>
 */

class MyWorks_WC_QBO_Sync_Activator {

	/**
	 * Short Description. (use period)
	 *
	 * Long Description.
	 *
	 * @since    1.0.0
	 */
	public static function activate() {
		global $wpdb;
		/*
		if (!extension_loaded('mcrypt'))
		wp_die(esc_html__('This plugin requires PHP Mcrypt Extension loaded into your server to be active!', 'mw_wc_qbo_sync'));
		*/
	    
		include_once( ABSPATH . 'wp-admin/includes/plugin.php' );
		
		/*
		if(MyWorks_WC_QBO_Sync_Activator::activation_invalid_chars_in_db_conn_info()){

			$error_message = __('MyWorks QuickBooks Online Sync for WooCommerce does not support these special characters in your database password in your wp-config.php file:  (+ / # % \' ?)  Please update your database password to not include these characters.', 'mw_wc_qbo_sync');
			wp_die(esc_html($error_message));
		}
		*/
		
		$chk_if_woo_is_active = false;
		if (is_multisite()) {
			$chk_if_woo_is_active = MyWorks_WC_QBO_Sync_Activator::check_if_woocommerce_active_in_network();
			//$chk_if_woo_is_active = true;
		}else{
			$chk_if_woo_is_active = MyWorks_WC_QBO_Sync_Activator::check_if_woocommerce_active();
		}
		
		if ($chk_if_woo_is_active) {
		    
		    $current_blog = $wpdb->blogid;

		    $is_plugin_activate = true;
			$is_pos_plugin_active = false;
			if (class_exists( 'MW_QBO_Desktop_Sync_Qwc_Server_Lib' ) && in_array('myworks-quickbooks-desktop-sync/myworks-quickbooks-desktop-sync.php',apply_filters( 'active_plugins', get_option( 'active_plugins' ) ))) {
				$is_plugin_activate = false;
			}
			if (class_exists( 'MW_QBO_Desktop_Sync_Qwc_Server_Lib' ) && in_array('myworks-quickbooks-pos-sync/myworks-quickbooks-pos-sync.php',apply_filters( 'active_plugins', get_option( 'active_plugins' ) ))) {
				$is_pos_plugin_active = true;
				$is_plugin_activate = false;
			}
			if (!$is_plugin_activate) {
				if (!$is_pos_plugin_active) {
					$error_message = __('Plugin conflict - QuickBooks Desktop plugin is already activate', 'mw_wc_qbo_sync');
				} else {
					$error_message = __('Plugin conflict - QuickBooks POS plugin is already activate', 'mw_wc_qbo_sync');
				}
				wp_die(esc_html($error_message));
				
			}
		    
		    if(!empty( $current_blog )) {
		        switch_to_blog($current_blog);
		    }
		    
		    
			MyWorks_WC_QBO_Sync_Activator::create_databases();
			MyWorks_WC_QBO_Sync_Activator::do_after_activate();
			//
			MyWorks_WC_QBO_Sync_Activator::activation_pointer_add();

			return $is_plugin_activate;
		} else {
			$error_message = __('This plugin requires WooCommerce plugin to be active!', 'mw_wc_qbo_sync');
			wp_die(esc_html($error_message));
		}
	}
	
	protected static function activation_pointer_add(){
		$admin_pointer_content = '<h3>' . __( 'MyWorks Sync', 'mw_wc_qbo_sync' ) . '</h3>';
		$admin_pointer_content .= '<p>' . __( 'Automatically sync your WooCommerce store with QuickBooks Online! Get started with setup here, and check out our documentation, setup videos or a setup call (for paid plans) to get up and running right away!', 'mw_wc_qbo_sync' ) . '</p>';
		update_option('mw_wc_qbo_sync_admin_pointers', $admin_pointer_content);
		delete_option( 'mw_wc_qbo_sync_deactivation_popup' );
	}
	
	protected function activation_invalid_chars_in_db_conn_info(){

		$invalid_chars = array('+','/','#','%','\'','?');
		foreach($invalid_chars as $char){
			if( strpos( DB_USER, $char ) !== false || strpos( DB_PASSWORD, $char ) !== false || strpos( DB_HOST, $char ) !== false || strpos( DB_NAME, $char ) !== false) {
				return true;
			}
		}
		return false;
	}
	
	protected static function check_if_woocommerce_active_in_network() {
		if(class_exists( 'WooCommerce' )) {
			return true;
		}
		
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once( ABSPATH . '/wp-admin/includes/plugin.php' );
		}
		
		if ( is_plugin_active_for_network( 'woocommerce/woocommerce.php' ) ) {
			return true;
		}
		
		return false;
	}
	
	protected static function check_if_woocommerce_active() {
		if(class_exists( 'WooCommerce' ) && in_array('woocommerce/woocommerce.php',apply_filters( 'active_plugins', get_option( 'active_plugins' ) ))){
			return true;
		}
		return false;
	}
	
	protected static function create_databases(){

		global $wpdb;
		$sql = array();

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_real_time_sync_queue` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`item_type` varchar(255) NOT NULL,
		`item_action` varchar(255) NOT NULL,
		`woocommerce_hook` varchar(255) NOT NULL,
		`item_id` int(11) NOT NULL,
		`run` int(1) NOT NULL,
		`success` int(1) NOT NULL,
		`added_date` datetime NOT NULL,
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_real_time_sync_history` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`item_type` varchar(255) NOT NULL,
		`item_action` varchar(255) NOT NULL,
		`woocommerce_hook` varchar(255) NOT NULL,
		`item_id` int(11) NOT NULL,
		`run` int(1) NOT NULL,
		`success` int(1) NOT NULL,
		`added_date` datetime NOT NULL,
		`dt_str` varchar(255) NOT NULL,
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_customer_pairs` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_customerid` int(11) NOT NULL,
		`qbo_customerid` int(11) NOT NULL,
		PRIMARY KEY (`id`)
		)";
		
		/*
		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_vendor_pairs` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_customerid` int(11) NOT NULL,
		`qbo_vendorid` int(11) NOT NULL,
		PRIMARY KEY (`id`)
		)";
		*/
		
		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_payment_id_map` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_payment_id` int(11) NOT NULL,
		`qbo_payment_id` int(11) NOT NULL,
		/*Peter added below on 08/04/17 */
		`is_wc_order` INT(1) NOT NULL DEFAULT '0',
		PRIMARY KEY (`id`)
		)";
		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_promo_code_product_map` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`promo_id` int(11) NOT NULL,
		`qbo_product_id` int(11) NOT NULL,
		`class_id` VARCHAR( 255 ) NOT NULL,
		`dimension_ids` VARCHAR( 255 ) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_shipping_product_map` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_shippingmethod` varchar(255) NOT NULL,
		`qbo_product_id` int(11) NOT NULL,
		`class_id` VARCHAR( 255 ) NOT NULL,
		`dimension_ids` VARCHAR( 255 ) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_paymentmethod_map` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_paymentmethod` varchar(255) NOT NULL,
		`qbo_account_id` int(11) NOT NULL,
		`currency` varchar(255) NOT NULL,
		`enable_transaction` int(11) NOT NULL,
		`txn_expense_acc_id` int(11) NOT NULL,
		`enable_payment` int(1) NOT NULL,
		`txn_refund` int(1) NOT NULL,
		`enable_refund` int(1) NOT NULL,
		`enable_batch` int(1) NOT NULL,
		`udf_account_id` int(11) NOT NULL,
		`vendor_id` int(11) NOT NULL,
		`qb_p_method_id` int(11) NOT NULL,
		`lump_weekend_batches` int(1) NOT NULL,
		`term_id` int(11) NOT NULL,
		`ps_order_status` varchar(255) NOT NULL,
		`individual_batch_support` int(1) NOT NULL,
		`deposit_cron_utc` varchar(255) NOT NULL,
		`deposit_cron_sch` varchar(255) NOT NULL,
		`inv_due_date_days` int(3) NOT NULL,
		`order_sync_as` varchar(255) NOT NULL,
		`deposit_date_field` varchar(255) NOT NULL,
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_tax_map` (
		`id` int(11) NOT NULL AUTO_INCREMENT,              
		`wc_tax_id` int(11) NOT NULL,
		`qbo_tax_code` varchar(255) NOT NULL,
		`wc_tax_id_2` int(11) NOT NULL,
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_log` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`log_title` varchar(255) NOT NULL,
		`details` text NOT NULL,
		`success` int(11) NOT NULL,
		`log_type` varchar(255) NOT NULL,
		`added_date` datetime NOT NULL,
		PRIMARY KEY (`id`),
		KEY `added_date` (`added_date`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_qbo_customers` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`qbo_customerid` int(11) NOT NULL,
		`first` varchar(255) NOT NULL,
		`middle` varchar(255) NOT NULL,
		`last` varchar(255) NOT NULL,
		`company` varchar(255) NOT NULL,
		`dname` varchar(255) NOT NULL,
		`email` varchar(255) NOT NULL,
		PRIMARY KEY (`id`)
		)";
		
		/*
		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_qbo_vendors` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`qbo_vendorid` int(11) NOT NULL,
		`first` varchar(255) NOT NULL,
		`middle` varchar(255) NOT NULL,
		`last` varchar(255) NOT NULL,
		`company` varchar(255) NOT NULL,
		`dname` varchar(255) NOT NULL,
		`pocname` varchar(255) NOT NULL,
		`email` varchar(255) NOT NULL,
		PRIMARY KEY (`id`)
		)";
		*/

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_product_pairs` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_product_id` int(11) NOT NULL,
		`quickbook_product_id` int(11) NOT NULL,
		`class_id` VARCHAR( 255 ) NOT NULL,
		`dimension_ids` VARCHAR( 255 ) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_qbo_items` (
		`ID` int(11) NOT NULL AUTO_INCREMENT,
		`itemid` int(11) NOT NULL,
		`name` varchar(255) NOT NULL,
		`sku` varchar(255) NOT NULL,
		`mpn` varchar(255) NOT NULL DEFAULT '',
		`product_type` varchar(255) NOT NULL,
		`parent_id` int(11) NOT NULL,
		PRIMARY KEY (`ID`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_variation_pairs` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`wc_variation_id` int(11) NOT NULL,
		`quickbook_product_id` int(11) NOT NULL,
		`class_id` varchar(255) NOT NULL,
		`dimension_ids` VARCHAR( 255 ) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`)
		)";

		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_line_item_rules_map` (
		`id` int(11) NOT NULL AUTO_INCREMENT,
		`match_field` varchar(32) NOT NULL DEFAULT '',
		`match_value` varchar(255) NOT NULL DEFAULT '',
		`qbo_product_id` int(11) NOT NULL DEFAULT 0,
		`class_id` varchar(255) NOT NULL DEFAULT '',
		`location_id` varchar(255) NOT NULL DEFAULT '',
		`dimension_ids` varchar(255) NOT NULL DEFAULT '',
		`sort_order` int(11) NOT NULL DEFAULT 0,
		`enabled` tinyint(1) NOT NULL DEFAULT 1,
		`created_at` datetime NULL DEFAULT NULL,
		`updated_at` datetime NULL DEFAULT NULL,
		PRIMARY KEY (`id`),
		KEY `match_field_enabled` (`match_field`, `enabled`)
		)";
		
		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_wq_cf_map` (
		  `id` int(11) NOT NULL AUTO_INCREMENT,								  
		  `wc_field` TEXT NOT NULL,
		  `qb_field` varchar(255) NOT NULL,
		  `ext_data` TEXT NOT NULL,
		  PRIMARY KEY (`id`)
		)";
		
		#New
		$sql[] = "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}mw_wc_qbo_sync_sessions` (
		  `session_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		  `session_key` char(32) NOT NULL,
		  `session_value` longtext NOT NULL,
		  `session_expiry` BIGINT UNSIGNED NOT NULL,
		  PRIMARY KEY (`session_id`),
		  UNIQUE KEY `session_key` (`session_key`)
		)";
		
		if($sql){
			foreach($sql as $query){
				// Execute schema creation queries - these are predefined CREATE TABLE statements
				$wpdb->query($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// Add dimension_id columns to existing tables if they don't exist
		self::add_dimension_columns_if_missing();

		#New - Empty Check - Add Default Value
		$pa_op_ecav_arr = array(
			'mw_wc_qbo_sync_save_log_for' => 30,
			'mw_wc_qbo_sync_tax_format' => 'TaxExclusive',
			'mw_wc_qbo_sync_connection_number' => 1,
			'mw_wc_qbo_sync_rt_push_enable' => 'true',
			#'mw_wc_qbo_sync_select2_ajax' => 'true',
			'mw_wc_qbo_sync_rt_push_items' => 'Invoice,Payment,Refund',
			'mw_wc_qbo_sync_store_currency' => get_option('woocommerce_currency'),
			'mw_wc_qbo_sync_specific_order_status' => 'wc-processing,wc-completed',
			'mw_wc_qbo_sync_fresh_install' => 'true',
			'mw_wc_qbo_sync_invnt_pull_set_prd_stock_sts' => 'true',
			#'mw_wc_qbo_sync_order_as_sales_receipt' => 'true',
			'mw_wc_qbo_sync_order_qbo_sync_as' => 'SalesReceipt',
			'mw_wc_qbo_sync_pause_up_qbo_conection' => 'true',
			'mw_wc_qbo_sync_hide_vpp_fmp_pages' => 'true',
			'mw_wc_qbo_sync_wc_cust_role' => 'administrator,subscriber',
			'mw_wc_qbo_sync_customer_match_by_name' => 'true',
			'mw_wc_qbo_sync_ca_ruso_dqs' => 'true',
			'mw_wc_qbo_sync_product_pull_desc_field' => 'none',
			'mw_wc_qbo_sync_qb_pmnt_ref_num_vf' => 'O_ID_NUM',
			'mw_wc_qbo_sync_queue_cron_interval_time' => 'MWQBO_5min',
			'mw_wc_qbo_sync_ivnt_pull_interval_time' => 'MWQBO_5min',
			'mw_wc_qbo_sync_ignore_cdc_for_invnt_import' => 'true',
			'mw_wc_qbo_sync_compt_np_oli_fee_sync' => 'true',
			'mw_wc_qbo_sync_won_qbf_sync' => 'CustomerMemo',
			'mw_wc_qbo_sync_sync_product_images_pp' => 'true',
		);
		
		foreach($pa_op_ecav_arr as $k => $v){
			if($k == 'mw_wc_qbo_sync_rt_push_items' || $k == 'mw_wc_qbo_sync_specific_order_status'){
				if(!empty(get_option('mw_wc_qbo_sync_queue_cron_interval_time'))){
					continue;
				}
			}
			
			$eov = get_option($k);
			if(empty($eov) || $eov == 'false'){
				update_option($k,$v,false);
			}
		}
		
		//01-08-2017
		if(isset($_SESSION['mw_wc_qbo_sync_qbo_con_creds'])){
			unset($_SESSION['mw_wc_qbo_sync_qbo_con_creds']);
		}
		
		if(isset($_SESSION['mw_wc_qbo_sync_qbo_is_connected_rts'])){
			unset($_SESSION['mw_wc_qbo_sync_qbo_is_connected_rts']);
		}
		
		if(isset($_SESSION['mw_wc_qbo_sync_rts_license_data'])){
			unset($_SESSION['mw_wc_qbo_sync_rts_license_data']);
		}
		
		if(isset($_SESSION['mw_wc_qbo_sync_mwqs_session_msg'])){
			unset($_SESSION['mw_wc_qbo_sync_mwqs_session_msg']);
		}
		

	}
	
	protected static function do_after_activate(){
		
		#New
		global $wpdb;
		$table = $wpdb->prefix.'mw_wc_qbo_sync_log';

		$ld = '';
		$current_user = wp_get_current_user();
		if(is_object($current_user) && !empty($current_user)){
			$cu_name = isset($current_user->display_name) ? $current_user->display_name : '';
			$ld = $cu_name;

			if(isset($current_user->roles) && is_array($current_user->roles) && !empty($current_user->roles)){
				$cu_role = $current_user->roles[0];
				$ld .= ' ('.$cu_role.')';
			}
			
		}	

		$log_data = array();
		$log_data['log_title'] = 'Plugin Activated';
		$log_data['details'] = 'Wordpress User: '.$ld;
		$log_data['log_type'] = 'Plugin';
		$log_data['success'] = 3;
		$log_data['added_date'] = date('Y-m-d H:i:s');
		
		$wpdb->insert($table, $log_data);
	}

	/**
	 * Add the dimension column to mapping tables if it doesn't exist.
	 * Product/variation pair tables use `dimension_ids` (plural — multi-select multi-value);
	 * shipping/coupon maps still use the single-value `dimension_id`.
	 * Can be called at runtime to ensure columns exist.
	 *
	 * @since    1.0.0
	 */
	public static function add_dimension_columns_if_missing() {
		global $wpdb;

		self::create_line_item_rules_map_table_if_missing();

		$tables = array(
			$wpdb->prefix . 'mw_wc_qbo_sync_product_pairs'         => 'dimension_ids',
			$wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs'       => 'dimension_ids',
			$wpdb->prefix . 'mw_wc_qbo_sync_shipping_product_map'  => 'dimension_ids',
			$wpdb->prefix . 'mw_wc_qbo_sync_promo_code_product_map'=> 'dimension_ids',
		);

		foreach ($tables as $table => $column) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
			$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
			if (!$table_exists) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
			$column_exists = $wpdb->get_var($wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
				"SHOW COLUMNS FROM `{$table}` LIKE %s",
				$column
			));
			if ($column_exists) {
				continue;
			}

			// Skip if the legacy `dimension_id` column already exists on a pair table
			// — the rename helper handles that case.
			if ($column === 'dimension_ids') {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static check
				$legacy_exists = $wpdb->get_var($wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
					"SHOW COLUMNS FROM `{$table}` LIKE %s",
					'dimension_id'
				));
				if ($legacy_exists) {
					continue;
				}
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static column def, safe table name
			$wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` VARCHAR(255) NOT NULL DEFAULT ''");
		}
	}

	/**
	 * Rename legacy `dimension_id` → `dimension_ids` on product_pairs, variation_pairs,
	 * shipping_product_map, and promo_code_product_map. Idempotent; runs once via a
	 * transient gate from class-myworks-wc-qbo-sync.php. Existing single-value rows
	 * survive untouched — a single combo with no comma is still a valid one-element
	 * list under the new multi-value semantics.
	 */
	public static function rename_dimension_id_to_dimension_ids_if_needed() {
		global $wpdb;

		$tables = array(
			$wpdb->prefix . 'mw_wc_qbo_sync_product_pairs',
			$wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs',
			$wpdb->prefix . 'mw_wc_qbo_sync_shipping_product_map',
			$wpdb->prefix . 'mw_wc_qbo_sync_promo_code_product_map',
		);

		foreach ($tables as $table) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
			$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
			if (!$table_exists) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
			$has_new = $wpdb->get_var($wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
				"SHOW COLUMNS FROM `{$table}` LIKE %s",
				'dimension_ids'
			));
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
			$has_old = $wpdb->get_var($wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
				"SHOW COLUMNS FROM `{$table}` LIKE %s",
				'dimension_id'
			));

			if ($has_old && !$has_new) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static column def, safe table name
				$wpdb->query("ALTER TABLE `{$table}` CHANGE COLUMN `dimension_id` `dimension_ids` VARCHAR(255) NOT NULL DEFAULT ''");
			}
		}
	}

	public static function create_line_item_rules_map_table_if_missing() {
		global $wpdb;

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_line_item_rules_map';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed
		$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
		if ($table_exists) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema is static, table name safely constructed
		$wpdb->query("CREATE TABLE IF NOT EXISTS `{$table}` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`match_field` varchar(32) NOT NULL DEFAULT '',
			`match_value` varchar(255) NOT NULL DEFAULT '',
			`qbo_product_id` int(11) NOT NULL DEFAULT 0,
			`class_id` varchar(255) NOT NULL DEFAULT '',
			`location_id` varchar(255) NOT NULL DEFAULT '',
			`dimension_ids` varchar(255) NOT NULL DEFAULT '',
			`sort_order` int(11) NOT NULL DEFAULT 0,
			`enabled` tinyint(1) NOT NULL DEFAULT 1,
			`created_at` datetime NULL DEFAULT NULL,
			`updated_at` datetime NULL DEFAULT NULL,
			PRIMARY KEY (`id`),
			KEY `match_field_enabled` (`match_field`, `enabled`)
		)");
	}

	/**
	 * Rename the rules table's legacy `dimension_id` column to `dimension_ids` for
	 * consistency with the pair tables (multi-value, comma-joined def_id:val_id pairs).
	 * The column was vestigial after the location_id split; now we reuse it for the
	 * Rules → Dimension multi-select feature. Idempotent.
	 */
	public static function rename_rules_dimension_id_to_dimension_ids_if_needed() {
		global $wpdb;

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_line_item_rules_map';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
		if (!$table_exists) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$has_new = $wpdb->get_var($wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
			"SHOW COLUMNS FROM `{$table}` LIKE %s",
			'dimension_ids'
		));
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$has_old = $wpdb->get_var($wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
			"SHOW COLUMNS FROM `{$table}` LIKE %s",
			'dimension_id'
		));

		if ($has_old && !$has_new) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static column def, safe table name
			$wpdb->query("ALTER TABLE `{$table}` CHANGE COLUMN `dimension_id` `dimension_ids` VARCHAR(255) NOT NULL DEFAULT ''");
		} elseif (!$has_old && !$has_new) {
			// Fresh-ish install missing both: add the new column.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static column def, safe table name
			$wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `dimension_ids` VARCHAR(255) NOT NULL DEFAULT '' AFTER `location_id`");
		}
	}

	/**
	 * Add the rules table's location_id column on existing installs and move
	 * legacy Department values out of dimension_id (where they had been
	 * conflated). Custom-Dimension combos (def_id:val_id) are left in
	 * dimension_id as vestigial data — the Rules UI no longer surfaces them.
	 */
	public static function add_rules_location_column_if_missing() {
		global $wpdb;

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_line_item_rules_map';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
		if (!$table_exists) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$column_exists = $wpdb->get_var($wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
			"SHOW COLUMNS FROM `{$table}` LIKE %s",
			'location_id'
		));
		if ($column_exists) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static column def, safe table name
		$wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `location_id` VARCHAR(255) NOT NULL DEFAULT '' AFTER `class_id`");

		// Backfill: plain integer dimension_id values were Department IDs (conflated). Move them.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static SQL, safe table name
		$wpdb->query("UPDATE `{$table}` SET `location_id` = `dimension_id`, `dimension_id` = '' WHERE `dimension_id` <> '' AND `dimension_id` NOT LIKE '%:%'");
	}

	/**
	 * Add an index on the log table's `added_date` for installs created before it
	 * was part of the schema.
	 *
	 * Every save_log() call prunes old rows with `DELETE ... WHERE added_date < %s`,
	 * and the daily Mixpanel summary filters on a date range — both scanned the whole
	 * table without this index.
	 *
	 * @return bool True when the index is present (already there, or just created).
	 *              False if the table is missing or the ALTER failed, so the caller
	 *              can retry sooner instead of caching the failure for a week.
	 */
	public static function add_log_added_date_index_if_missing() {
		global $wpdb;

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_log';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
		if (!$table_exists) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$index_exists = $wpdb->get_var($wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
			"SHOW INDEX FROM `{$table}` WHERE Key_name = %s",
			'added_date'
		));
		if ($index_exists) {
			return true;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static index def, safe table name
		return false !== $wpdb->query("ALTER TABLE `{$table}` ADD INDEX `added_date` (`added_date`)");
	}

}
