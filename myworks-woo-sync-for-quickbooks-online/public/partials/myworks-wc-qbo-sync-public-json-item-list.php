<?php

/**
 * Provide a public-facing view for the plugin
 *
 * This file is used to markup the public-facing aspects of the plugin.
 *
 * @link       http://myworks.design/software/wordpress/woocommerce/myworks-wc-qbo-sync
 * @since      1.0.0
 *
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/public/partials
 */
?>
<?php
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}


global $MWQS_OF;
$is_valid_user = false;

/*
if(is_user_logged_in() && (current_user_can('editor') || current_user_can('administrator'))){	
	$is_valid_user = true;
}
*/

if(is_user_logged_in()){
	$is_valid_user = true;
}

$allow_without_conn = true;
if($is_valid_user){	
	global $MSQS_QL;
	global $wpdb;
	
	if($allow_without_conn || $MSQS_QL->is_connected()){
		$item = (isset($_GET['item'])) ? sanitize_text_field($_GET['item']) : '';
		
		$search = (isset($_GET['q'])) ? sanitize_text_field($_GET['q']) : '';		
		$search = $MSQS_QL->sanitize($search);
		
		$limit = ' LIMIT 0,50';
		
		if($item=='qbo_product'){
			
			$table_name = esc_sql($wpdb->prefix . 'mw_wc_qbo_sync_qbo_items');
			// Names/SKUs stored with addslashes(); search with both clean and escaped variants to match legacy data.
			$search_escaped = addslashes($search);
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped with esc_sql() above, limit is hardcoded string
			$query = $wpdb->prepare("SELECT `itemid` as `id`, `name` as `text` FROM `{$table_name}` WHERE `name` LIKE %s OR `name` LIKE %s OR `sku` LIKE %s OR `sku` LIKE %s ORDER BY `name` ASC {$limit}", '%' . $wpdb->esc_like($search) . '%', '%' . $wpdb->esc_like($search_escaped) . '%', '%' . $wpdb->esc_like($search) . '%', '%' . $wpdb->esc_like($search_escaped) . '%');
			header('Content-Type: application/json');
			$q_data = $MSQS_QL->get_data($query);
			$q_data = $MSQS_QL->stripslash_get_data($q_data,array('text'));
			echo json_encode($q_data);
		}
		
		if($item=='qbo_customer'){
			
			$table_name = esc_sql($wpdb->prefix . 'mw_wc_qbo_sync_qbo_customers');
			$search_term = '%' . $wpdb->esc_like($search) . '%';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped with esc_sql() above, limit is hardcoded string
			$query = $wpdb->prepare("SELECT `qbo_customerid` as `id`, `dname` as `text` FROM `{$table_name}` WHERE `dname` LIKE %s OR `email` LIKE %s OR `first` LIKE %s OR `last` LIKE %s OR `company` LIKE %s ORDER BY `dname` ASC {$limit}", $search_term, $search_term, $search_term, $search_term, $search_term);
			header('Content-Type: application/json');
			echo json_encode($MSQS_QL->get_data($query));
		}
		
		if($item=='qbo_vendor' && $MSQS_QL->is_wq_vendor_pm_enable()){
			
			$table_name = esc_sql($wpdb->prefix . 'mw_wc_qbo_sync_qbo_vendors');
			$search_term = '%' . $wpdb->esc_like($search) . '%';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped with esc_sql() above, limit is hardcoded string
			$query = $wpdb->prepare("SELECT `qbo_vendorid` as `id`, `dname` as `text` FROM `{$table_name}` WHERE `dname` LIKE %s OR `email` LIKE %s OR `first` LIKE %s OR `last` LIKE %s OR `company` LIKE %s ORDER BY `dname` ASC {$limit}", $search_term, $search_term, $search_term, $search_term, $search_term);
			header('Content-Type: application/json');
			echo json_encode($MSQS_QL->get_data($query));
		}
		
	}
}