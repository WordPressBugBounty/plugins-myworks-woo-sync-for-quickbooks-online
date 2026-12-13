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

//$req_headers = apache_request_headers();
//echo '<pre>';print_r($req_headers);echo '</pre>';
global $MWQS_OF;
global $MSQS_QL;
$is_valid_user = false;
if(is_user_logged_in()){
	$is_valid_user = true;
}
$data_type = '';
if(isset($_GET['data_type']) && $_GET['data_type']!='customer' && $_GET['data_type']!='product'){
	$is_valid_user = false;
	if($_GET['data_type']=='vendor' && $MSQS_QL->is_wq_vendor_pm_enable()){
		$is_valid_user = true;
	}
}

$go_back_txt = '<a href="'.admin_url('admin.php?page=myworks-wc-qbo-sync').'">Return to Dashboard</a>';
if(!$is_valid_user){	
	die(wp_kses_post($MWQS_OF->get_html_msg(esc_html__('Not Authorized','mw_wc_qbo_sync'),'<h1>'.esc_html__('Not Authorized','mw_wc_qbo_sync').'</h1>')));
}

global $wpdb;

if($MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
	$MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);
}

if($MSQS_QL->is_connected()){
	$data_type = (isset($_GET['data_type'])) ? sanitize_text_field($_GET['data_type']) : '';
	
	$count_msg = '';
	
	$customer_count = 0;
	$product_count = 0;
	$red_url = '';
	if($data_type==''){
		$customer_count = (int) $MSQS_QL->quick_refresh_qbo_customers();
		$product_count = (int) $MSQS_QL->quick_refresh_qbo_products();
		
		$count_msg.=sprintf( __('<p>Total Customers Recognized: %s</p>','mw_wc_qbo_sync'), $customer_count );
		$count_msg.=sprintf( __('<p>Total Products Recognized: %s</p>','mw_wc_qbo_sync'), $product_count );
		
		if($MSQS_QL->is_wq_vendor_pm_enable()){
			$vendor_count = (int) $MSQS_QL->quick_refresh_qbo_vendors();
			$count_msg.=sprintf( __('<p>Total Vendors Recognized: %s</p>','mw_wc_qbo_sync'), $vendor_count );
		}
	}
	
	if($data_type=='customer'){
		$customer_count = (int) $MSQS_QL->quick_refresh_qbo_customers();
		$count_msg.=sprintf( __('<p>Total Customers Recognized: %s</p>','mw_wc_qbo_sync'), $customer_count );
		if($MSQS_QL->is_plugin_active('customer-custom-post-type-map-for-myworks-qbo-sync')){
			$red_url = admin_url('admin.php?page=myworks-wc-qbo-sync-custom-customer-map&rf_data_count='.$customer_count);
		}else{
			$red_url = admin_url('admin.php?page=myworks-wc-qbo-map&tab=customer&rf_data_count='.$customer_count);
		}		
	}
	
	if($data_type=='vendor' && $MSQS_QL->is_wq_vendor_pm_enable()){
		$vendor_count = (int) $MSQS_QL->quick_refresh_qbo_vendors();
		$count_msg.=sprintf( __('<p>Total Vendors Recognized: %s</p>','mw_wc_qbo_sync'), $vendor_count );
		$red_url = admin_url('admin.php?page=myworks-wc-qbo-map&tab=vendor&rf_data_count='.$vendor_count);
	}
	
	if($data_type=='product'){
		$product_count = (int) $MSQS_QL->quick_refresh_qbo_products();
		$count_msg.=sprintf( __('<p>Total Products Recognized: %s</p>','mw_wc_qbo_sync'), $product_count );
		$red_url = admin_url('admin.php?page=myworks-wc-qbo-map&tab=product&rf_data_count='.$product_count);
		if(isset($_GET['variation']) && $_GET['variation']==1){
			$red_url.='&variation=1';
		}
	}

	// A refresh that could not read its whole list left the cached list and the mappings as
	// they were. Show that instead of a count, and stay put rather than redirecting to a map
	// screen that would look as though it had just been rebuilt. Refs #466
	$refresh_error = $MSQS_QL->get_last_refresh_error();
	$qr_heading = esc_html__('QuickBooks Online Data Successfully Recognized','mw_wc_qbo_sync');
	if($refresh_error!=''){
		// The detail can carry QuickBooks or database error text, and this page can be reached by
		// any logged-in user (and, for vendors, without logging in). Only store managers see it. Refs #466
		if(!current_user_can('manage_woocommerce')){
			$refresh_error = __('The QuickBooks refresh could not be completed, and your mappings were left as they were. Please try again.','mw_wc_qbo_sync');
		}
		$count_msg = '<p>'.esc_html($refresh_error).'</p>';
		$red_url = '';
		$qr_heading = esc_html__('QuickBooks Online Data Could Not Be Refreshed','mw_wc_qbo_sync');
	}

	if($red_url!=''){
		wp_safe_redirect($red_url);
		exit();
	}
	
	echo wp_kses_post($MWQS_OF->get_html_msg(esc_html__('Myworks QuickBooks Sync Quick Refresh','mw_wc_qbo_sync'),'<h2>'.$qr_heading.'</h2>'.$count_msg));
}else{
	echo wp_kses_post($MWQS_OF->get_html_msg(esc_html__('Myworks QuickBooks Sync Quick Refresh','mw_wc_qbo_sync'),'<h2>'.esc_html__('QuickBooks Not Connected','mw_wc_qbo_sync').'</h2>'));
}
echo wp_kses_post($go_back_txt);