<?php
if ( ! defined( 'ABSPATH' ) )
     exit;

/**
 * Provide a admin area view for the plugin
 *
 * This file is used to markup the admin-facing aspects of the plugin.
 *
 * @link       http://myworks.design/software/wordpress/woocommerce/myworks-wc-qbo-sync
 * @since      1.0.0
 *
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/admin/partials
 */
 
 MyWorks_WC_QBO_Sync_Admin::is_trial_version_check();
 global $MWQS_OF;
 global $MSQS_QL;
 
 global $MSQS_AD;
 
 if($MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
	 $MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);
 }
 
 if(isset($_GET['debug'])){
	/*
	if($MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection') && isset($_GET['qbo_connection'])){
		$MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);
	}
	*/
	
	$MSQS_QL->debug();
	
	//
	if(isset($_GET['id']) && isset($_GET['d_key']) && (int) $_GET['id'] > 0 && $_GET['d_key'] == 'myworks' ){
		$d_oid = (int) $_GET['id'];
		
		// Use HPOS-compatible order retrieval
		if ($MSQS_QL->is_hpos_enabled()) {
			$order = wc_get_order($d_oid);
		} else {
			$order = get_post($d_oid);
		}
		
		if($order) {
			echo '<h2>Order Debug Data for Order #' . esc_html($d_oid) . '</h2>';
			$MSQS_QL->_p($MSQS_QL->get_wc_order_details_from_order($d_oid, $order));
		} else {
			echo '<h2>Order Not Found</h2>';
			echo '<p>Order #' . esc_html($d_oid) . ' could not be found.</p>';
		}
	}
	
	/*Other Debug*/
	//$MSQS_AD->mw_wc_qbo_sync_woocommerce_order_refunded(1847);
	
	if(isset($_GET['lkd'])){
		if(isset($_GET['l_key']) && !empty($_GET['l_key'])){
			$l_key = sanitize_text_field(wp_unslash($_GET['l_key']));
		}else{
			$l_key = $MSQS_QL->get_option('mw_wc_qbo_sync_license');
		}
		
		if(!empty($l_key)){
			$llk = '';$orc = false;
			$u_llk = isset($_GET['u_llk'])?1:0;
			if($u_llk){
				$llk = get_option('mw_wc_qbo_sync_localkey','');
			}else{
				$orc = true;
			}
			
			$lcr = $MWQS_OF->lcf_debug_f($l_key,$llk,true,$orc);
			echo 'License Key: ' . esc_html($l_key);
			$MSQS_QL->_p($lcr);
		}		
		
	}
	
 }

if(isset($_GET['run_queue_sync'])){	
	$MSQS_AD->mw_qbo_sync_queue_cron_function_execute();
}
 
 $dashboard_graph_period = $MSQS_QL->get_session_val('dashboard_graph_period','month');
 $db_graph = $MSQS_QL->get_log_chart_output($dashboard_graph_period); 
 
 $plugin_version = MyWorks_WC_QBO_Sync_Admin::return_plugin_version();
 ?>
 <div class="qcpp_cnt">
	 <img width="300"  alt="mw-qbo-sync" src="<?php echo esc_url( plugins_url( 'myworks-woo-sync-for-quickbooks-online/admin/image/mwd-logo.png' ) ) ?>" class="mw-qbo-sync-logo">
 </div>
 
 
<script type="text/javascript" src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/2.4.0/Chart.js"></script>
 <!--Graph-->
<div id="mw_wc_qbo_sync_grph_div" style="background:white;">
<div class="page_title">
	<!-- <h3 title="<?php echo esc_attr($plugin_version);?>"><?php esc_html_e( 'Dashboard', 'mw_wc_qbo_sync' );?></h3> -->
	<div class="dashboard_main_buttons">
		<input type="hidden" id="mwqs_db_rescan_nonce" value="<?php echo esc_attr( wp_create_nonce( 'mw_wc_qbo_sync_rescan_data' ) ); ?>">
		<div class="aoutomated-outer g-d-o-btn" id="mwqs_db_rescan_dropdown_wrap" style="display:inline-block; vertical-align:middle;">
			<div class="col col-m auto-map-btn">
				<span class="dropbtn col-m-btn" id="mwqs_db_rescan_btn"><?php esc_html_e( 'Rescan QuickBooks Data', 'mw_wc_qbo_sync' ); ?> <i class="fa fa-angle-down"></i></span>
				<div class="dropdown-content">
					<ul class="guide-accordion">
						<li><a href="javascript:void(0);" class="mwqs-db-rescan-item" data-type="qbo_products"><?php esc_html_e( 'Rescan Products', 'mw_wc_qbo_sync' ); ?></a></li>
						<li><a href="javascript:void(0);" class="mwqs-db-rescan-item" data-type="qbo_customers"><?php esc_html_e( 'Rescan Customers', 'mw_wc_qbo_sync' ); ?></a></li>
						<li><a href="javascript:void(0);" class="mwqs-db-rescan-item" data-type="qbo_data"><?php esc_html_e( 'Rescan Other Lists', 'mw_wc_qbo_sync' ); ?></a></li>
					</ul>
				</div>
			</div>
		</div>
	<div id="mwqs_dashboard_ajax_loader"></div>
	</div>
</div>

<!-- Rescan Data Result Modal (Dashboard) -->
<div id="mwqs_db_rescan_modal_overlay" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:999999;">
	<div id="mwqs_db_rescan_modal" style="position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); background:#fff; border-radius:6px; padding:30px 35px; min-width:280px; text-align:center; box-shadow:0 4px 20px rgba(0,0,0,0.3);">
		<div id="mwqs_db_rescan_modal_icon" style="font-size:42px; color:#2196F3; margin-bottom:10px;">&#10003;</div>
		<h3 style="margin:0 0 15px; color:#333; font-size:18px;" id="mwqs_db_rescan_modal_title"><?php esc_html_e( 'Rescan Complete!', 'mw_wc_qbo_sync' ); ?></h3>
		<div id="mwqs_db_rescan_modal_body" style="font-size:15px; color:#555; line-height:1.8;"></div>
		<button id="mwqs_db_rescan_modal_close" style="margin-top:20px; background:#017cb7; color:#fff; border:none; padding:10px 28px; border-radius:4px; font-size:14px; cursor:pointer;"><?php esc_html_e( 'OK', 'mw_wc_qbo_sync' ); ?></button>
	</div>
</div>

<input type="hidden" id="mwqs_db_refresh_log_chart_nonce" value="<?php echo esc_attr( wp_create_nonce( 'mw_wc_qbo_sync_refresh_log_chart' ) ); ?>">
<div id="mw_wc_qbo_sync_grph_div_new">
<?php 
// Allow script tags for chart functionality - this is trusted content from our own plugin
$allowed_html = wp_kses_allowed_html('post');
$allowed_html['script'] = array();
$allowed_html['canvas'] = array(
    'id' => array(),
    'height' => array(),
    'width' => array()
);
echo wp_kses($db_graph, $allowed_html);
?>
</div>

</div>

<?php 
	$dashboard_status_data = $MSQS_QL->get_dashboard_status_items();
	//$MSQS_QL->_p($dashboard_status_data);
?>
<div class="dash-bottm mwqs_db_status_cont">
     <div class="col-sm3 mapping-stat module-stat">
         <!-- <h3>Sync Status</h3>
         <ul>
         	<li>
				<a <?php if(!$MSQS_QL->get_array_isset($dashboard_status_data,'quickbooks_connection',false)){echo ' class="dbst_err"';}?>>
					QuickBooks Connection
				</a>
			</li>
			
			<li>
				<a <?php if(!$MSQS_QL->get_array_isset($dashboard_status_data,'initial_quickbooks_data_loaded',false)){echo ' class="dbst_err"';}?>>
					Initial QuickBooks Data Loaded
				</a>
			</li>
			
			<li>
				<a <?php if(!$MSQS_QL->get_array_isset($dashboard_status_data,'default_setting_saved',false)){echo ' class="dbst_err"';}?>>
					Default Settings Saved
				</a>
			</li>
			
			<li>
				<a <?php if(!$MSQS_QL->get_array_isset($dashboard_status_data,'mapping_active',false)){echo ' class="dbst_err"';}?>>
					Mapping Active
				</a>
			</li>
         </ul> -->
		 <h3>QuickBooks Status</h3>
		 <ul>
         	<li>
				<a <?php if(!$MSQS_QL->get_array_isset($dashboard_status_data,'quickbooks_connection',false)){echo ' class="dbst_err"';}?>>
					QuickBooks Connection
				</a>
			</li>
         	<li>
				<a>
					<b>QuickBooks Customers</b>
					<span class="right-btnn" id="mwqs_qbo_customer_count"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'customer_synced',0));?></span>
				</a>
			</li>
         	<li>
				<a>
					<b>QuickBooks Products</b>
					<span class="right-btnn" id="mwqs_qbo_product_count"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'product_synced',0));?></span>
				</a>
			</li>
		 </ul>
     </div>
     <div class="col-sm3 mapping-stat map-sta-a">
     	<h3>Mapping Status</h3>
         <ul>
         	<li>
				<a>
					<b>Customers Mapped</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'customer_mapped',0));?></span>
				</a>
			</li>
			
			<li>
				<a>
					<b>Products Mapped</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'product_mapped',0));?></span>
				</a>
			</li>
			
			<li>
				<a>
					<b>Variations Mapped</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'variation_mapped',0));?></span>
				</a>
			</li>
			
			<li>
				<a>
					<b>Gateways Mapped</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'gateway_mapped',0))?></span>
				</a>
			</li>
			
         </ul>  
     </div>
     <div class="col-sm3 mapping-stat sync-a">
     	<h3>WooCommerce Status</h3>
         <ul>         	
			<li>
				<a>
					<b>Customers</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'wc_total_customer',0))?></span>
				</a>
			</li>
			
			<li>
				<a>
					<b>Products</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'wc_total_product',0))?></span>
				</a>
			</li>
			
			<li>
				<a>
					<b>Variations</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'wc_total_variation',0))?></span>
				</a>
			</li>
			
			<li>
				<a>
					<b>Active Gateways</b>
					<span class="right-btnn"><?php echo esc_html($MSQS_QL->get_array_isset($dashboard_status_data,'wc_total_gateway',0))?></span>
				</a>
			</li>
         </ul>  
     </div>
</div> 

<?php
//07-04-2017
$logfile_path = MW_QBO_SYNC_LOG_DIR."mw-qbo-sync-log.log";
if($MSQS_QL->option_checked('mw_wc_qbo_sync_err_add_item_obj_into_log_file') && file_exists($logfile_path) && isset($_GET['debug'])):
$logfile = @fopen($logfile_path, "r") or die("Unable to open plugin error log file!");

$log_content = '';
$file_size = filesize($logfile_path);
if($file_size > 0){
	$log_content = @fread($logfile,$file_size);
}
?>
<div style="margin:20px 20px 0px 0px;">
<h5>Debug Add/Update Error Log File</h5>
<textarea readonly="true" style="height:600px;background:white;"><?php echo esc_textarea($log_content);?></textarea>
</div>
<?php
 fclose($logfile);
 endif;
 ?>
 
 <?php
//27-04-2017
$logfile_path = MW_QBO_SYNC_LOG_DIR."mw-qbo-sync-req-res-log.log";
if($MSQS_QL->option_checked('mw_wc_qbo_sync_success_add_item_obj_into_log_file') && file_exists($logfile_path) && isset($_GET['debug'])):
$logfile = @fopen($logfile_path, "r") or die("Unable to open plugin success log file!");

$log_content = '';
$file_size = filesize($logfile_path);
if($file_size > 0){
	$log_content = @fread($logfile,$file_size);
}
?>
<div style="margin:20px 20px 0px 0px;">
<h5>Debug Add/Update Success Log File</h5>
<textarea readonly="true" style="height:600px;background:white;"><?php echo esc_textarea($log_content);?></textarea>
</div>
<?php
 fclose($logfile);
 endif;
 ?>

 <script>
function mw_wc_qbo_sync_refresh_log_chart(period){	
	var data = {
		"action": 'mw_wc_qbo_sync_refresh_log_chart',
		"period": period,
		"refresh_log_chart_nonce": jQuery('#mwqs_db_refresh_log_chart_nonce').val(),
	};
	
	jQuery('#mw_wc_qbo_sync_grph_div_new').css('opacity',0.6);
	jQuery.ajax({
	   type: "POST",
	   url: ajaxurl,
	   data: data,
	   cache:  false ,
	   //datatype: "json",
	   success: function(result){
		   if(result!=0 && result!=''){
			jQuery('#mw_wc_qbo_sync_grph_div_new').html(result);
		   }else{
			 alert('Error!');			 
		   }
		   jQuery('#mw_wc_qbo_sync_grph_div_new').css('opacity',1);
	   },
	   error: function(result) {  
			alert('Error!');
			jQuery('#mw_wc_qbo_sync_grph_div_new').css('opacity',1);
	   }
	});
}

jQuery(document).ready(function($){
	// Rescan Data dropdown (Dashboard) - opens on CSS hover
	$('.mwqs-db-rescan-item').on('click', function(){
		var type = $(this).data('type');

		if ( type === 'wc_products' ) {
			window.location.href = '<?php echo esc_url_raw( admin_url( 'admin.php?page=myworks-wc-qbo-map&tab=product' ) ); ?>';
			return;
		}
		if ( type === 'wc_customers' ) {
			window.location.href = '<?php echo esc_url_raw( admin_url( 'admin.php?page=myworks-wc-qbo-map&tab=customer' ) ); ?>';
			return;
		}

		var $btn = $('#mwqs_db_rescan_btn');
		var originalHtml = $btn.html();
		$btn.html('<?php echo esc_js( __( 'Rescanning...', 'mw_wc_qbo_sync' ) ); ?> <span class="spinner is-active" style="float:none;margin:0 0 0 4px;vertical-align:middle;"></span>').prop('disabled', true);

		jQuery.ajax({
			type: 'POST',
			url: ajaxurl,
			data: {
				action: 'mw_wc_qbo_sync_rescan_data',
				rescan_nonce: $('#mwqs_db_rescan_nonce').val(),
				rescan_type: type
			},
			success: function(response){
				$btn.html(originalHtml).prop('disabled', false);
				if ( response && response.success ) {
					var data = response.data;
					if ( data.redirect ) {
						window.location.href = data.redirect;
						return;
					}
					var msg = data.message || '';
					// Update dashboard counts if available
					if ( type === 'qbo_customers' ) {
						var m = msg.match(/(\d+)/);
						if ( m ) $('#mwqs_qbo_customer_count').text(m[1]);
					}
					if ( type === 'qbo_products' ) {
						var m = msg.match(/(\d+)/);
						if ( m ) $('#mwqs_qbo_product_count').text(m[1]);
					}
					$('#mwqs_db_rescan_modal_icon').html('&#10003;').css('color','#2196F3');
					$('#mwqs_db_rescan_modal_title').text('<?php echo esc_js( __( 'Rescan Complete!', 'mw_wc_qbo_sync' ) ); ?>');
					$('#mwqs_db_rescan_modal_body').html(msg);
					$('#mwqs_db_rescan_modal_overlay').fadeIn(200);
					if ( data.reload ) {
						setTimeout(function(){ location.reload(); }, 1500);
					}
				} else {
					var errMsg = (response && response.data && response.data.message) ? response.data.message : '<?php echo esc_js( __( 'An error occurred. Please try again.', 'mw_wc_qbo_sync' ) ); ?>';
					$('#mwqs_db_rescan_modal_icon').html('&#10007;').css('color','#e53935');
					$('#mwqs_db_rescan_modal_title').text('<?php echo esc_js( __( 'Rescan Failed', 'mw_wc_qbo_sync' ) ); ?>');
					$('#mwqs_db_rescan_modal_body').html(errMsg);
					$('#mwqs_db_rescan_modal_overlay').fadeIn(200);
				}
			},
			error: function(){
				$btn.html(originalHtml).prop('disabled', false);
				$('#mwqs_db_rescan_modal_icon').html('&#10007;').css('color','#e53935');
				$('#mwqs_db_rescan_modal_title').text('<?php echo esc_js( __( 'Rescan Failed', 'mw_wc_qbo_sync' ) ); ?>');
				$('#mwqs_db_rescan_modal_body').html('<?php echo esc_js( __( 'An error occurred. Please try again.', 'mw_wc_qbo_sync' ) ); ?>');
				$('#mwqs_db_rescan_modal_overlay').fadeIn(200);
			}
		});
	});
	$('#mwqs_db_rescan_modal_close, #mwqs_db_rescan_modal_overlay').on('click', function(e){
		if(e.target === this) $('#mwqs_db_rescan_modal_overlay').fadeOut(200);
	});
	
	jQuery('#qcpp_btn_id').click(function(){
		if(confirm('<?php echo esc_html__('Are you sure you want to change syncing status?','mw_wc_qbo_sync')?>')){
			var loading_msg = 'Loading...';
			//jQuery('#qcpp_msg_id').html(loading_msg);
			jQuery('#qcpp_btn_id').html(loading_msg);
			var data = {
				"action": 'mw_wc_qbo_sync_qcpp_on_off',
				"qcpp_on_off": jQuery('#qcpp_on_off').val(),
				"qcpp_val": jQuery('#qcpp_val').val(),
			};
			jQuery.ajax({
			   type: "POST",
			   url: ajaxurl,
			   data: data,
			   cache:  false ,
			   datatype: "json",
			   success: function(result){
				   if(result!=0 && result!=''){
					 result = JSON.parse(result);
					 if(result.status=='paused'){
						jQuery('#qcpp_btn_id').removeClass('active').addClass('paused');
						//jQuery('#qcpp_msg_id').removeClass('m_active').addClass('m_paused');
						jQuery('#qcpp_btn_id').text('Syncing Paused - Queue Sync Enabled');
						jQuery('#qcpp_btn_id').attr('title','Click to active all QuickBooks Online sync');
						jQuery('#qcpp_val').val(1);
					 }else{					
						jQuery('#qcpp_btn_id').removeClass('paused').addClass('active');
						//jQuery('#qcpp_msg_id').removeClass('m_paused').addClass('m_active');
						jQuery('#qcpp_btn_id').text('Syncing Active');
						jQuery('#qcpp_btn_id').attr('title','Click to pause all QuickBooks Online sync - enabled queue sync');
						jQuery('#qcpp_val').val(0);
					 }
					 //jQuery('#qcpp_msg_id').html(result.msg);
					 jQuery('#qcpp_btn_id').html(result.msg);
				   }else{				
					//jQuery('#qcpp_msg_id').html('Error!');
					jQuery('#qcpp_btn_id').html('Error!');
				   }				  
			   },
			   error: function(result) {  
					//alert('Error!');
					jQuery('#qcpp_msg_id').html('Error!');
			   }
			});
		}		
	});
	
});
</script>