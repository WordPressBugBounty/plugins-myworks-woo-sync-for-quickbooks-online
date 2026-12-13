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
 //
 global $MWQS_OF;
 global $MSQS_QL;
 global $wpdb;
 
 $page_url = 'admin.php?page=myworks-wc-qbo-sync-log';
 
 //
 $MSQS_QL->set_per_page_from_url();
 $items_per_page = $MSQS_QL->get_item_per_page();
 
 $MSQS_QL->set_and_get('log_search');
 $log_search = $MSQS_QL->get_session_val('log_search');
 
 $log_search = $MSQS_QL->sanitize($log_search);
 $whr = '';
 if($log_search!=''){
	//$whr.=" AND (`details` LIKE '%$log_search%' OR `log_type` LIKE '%$log_search%' OR `log_title` LIKE '%$log_search%' ) ";
	$escaped_search = '%' . $wpdb->esc_like($log_search) . '%';
	$whr.=$wpdb->prepare(" AND (`details` LIKE %s OR `log_type` LIKE %s OR `log_title` LIKE %s ) ",$escaped_search,$escaped_search,$escaped_search);
 }
 $table_name = $wpdb->prefix . 'mw_wc_qbo_sync_log';
 // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $whr safely constructed with $wpdb->prepare()
 $total_records = $wpdb->get_var("SELECT COUNT(*) FROM `" . esc_sql($table_name) . "` WHERE `id` >0 $whr ");
 
 $page = $MSQS_QL->get_page_var();
 
 $offset = ( $page * $items_per_page ) - $items_per_page;
 $pagination_links = $MSQS_QL->get_paginate_links($total_records,$items_per_page);
 
 $log_q = "SELECT * FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE `id` >0 $whr ORDER BY `id` DESC LIMIT $offset , $items_per_page";
 $log_data = $MSQS_QL->get_data($log_q);

 // Issue #362: Intercom "ask for help" icon only when the messenger is actually configured.
 $intercom_enabled = (bool) $MSQS_QL->get_option('mw_wc_qbo_sync_intercom_app_id');
 // Sync-window popup URL, reused by the per-row Retry action.
 $sync_window_url = $MSQS_QL->get_sync_window_url();
 
 /**/
 global $oqbc_nc;	
 if(isset($oqbc_nc) && $oqbc_nc){
	 echo '<style type="text/css">.mw-qbo-sync-welcome{display:none;}</style>';
 }
 ?>
 </br></br>
 <div class="container log-outr-sec mq_lp_cont">
 <div class="page_title"><h4><?php esc_html_e( 'Sync Log', 'mw_wc_qbo_sync' );?></h4></div>
 <div class="mw_wc_filter"> 
  <input placeholder="Search Log" type="text" id="log_search" value="<?php echo esc_attr($log_search);?>">
  &nbsp;		
  <button onclick="javascript:search_item();" class="btn btn-info">Filter</button>
  &nbsp;
  <button onclick="javascript:reset_item();" class="btn btn-info btn-reset">Reset</button>
  &nbsp;
  <span class="filter-right-sec">
	  <span class="entries">Show</span>
	  &nbsp;	
	  <select class="mq_lp_sel" onchange="javascript:window.location='<?php echo esc_url_raw($page_url);?>&<?php echo esc_js($MSQS_QL->per_page_keyword);?>='+this.value;">
		<?php echo wp_kses($MSQS_QL->only_option($items_per_page,$MSQS_QL->show_per_page) ?: '', array('option' => array('value' => array(), 'selected' => array())));?>
	 </select>
	 &nbsp;
	 <span>entries</span>
 </span>
 </div>
 <br />
 
 <div class="mq_lp_cdt"><?php esc_html_e( 'Current Datetime', 'mw_wc_qbo_sync' );?>: <?php echo esc_html($MSQS_QL->now('Y-m-d '));?> <b><?php echo esc_html($MSQS_QL->now('h:i:s A'));?></b></div>
 <br />
 <div class="myworks-wc-qbo-sync-table-responsive">
 <table class="wp-list-table widefat fixed striped posts  menu-blue-bg">
 	<thead>
	<tr>
		<th width="34%">&nbsp;</th>
		<th width="38%">Message</th>
		<th width="12%">Date</th>
		<th style="text-align:center;" width="16%">Action</th>
	</tr>
	</thead>
	<tbody id="mwqs-log-list">	
	<?php if(count($log_data)): $i=1;?>	
	<?php foreach($log_data as $data):?>
	<?php		
		$qb_view_link = $MSQS_QL->get_log_qbo_view_link($data);
		$lm_dt = $MSQS_QL->log_page_msg_col_output($data);
		$act = $MSQS_QL->get_log_action_data($data);
	?>
	<tr>
		<td>
		<h4 class="mq_lp_lth"><?php echo esc_html($data['log_type'] ?? '')?></h4>
		<div class="mq_lp_tbd <?php if( !$data['success']):?>cl_err<?php elseif( !empty($data['log_title']) && stripos($data['log_title'], 'Warning') !== false ):?>cl_warn<?php endif;?>">
			<?php echo !empty($data['log_title']) ? nl2br(stripslashes($data['log_title'])) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</div>
		</td>
		
		<td <?php if( !$data['success']):?>style="color:red;"<?php endif;?>>
			<?php //echo nl2br(stripslashes($data['details']));?>
			<?php echo !empty($lm_dt['details']) ? $lm_dt['details'] : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</td>
		
		<td>
		<span class="mq_lp_ltime"><?php echo esc_html(date('h:i:s A',strtotime($data['added_date'])));?></span>
		<span class="mq_lp_ldate"><?php echo esc_html(date('Y-m-d',strtotime($data['added_date'])));?></span>
		</td>
		<td style="text-align:center;" class="mqls-action-cell">
		<div class="mqls-actions">
		<?php if(!empty($act['wc_view_url'])):?>
		<a class="lg_qb_view mqls-wc mqls-logo" target="_blank" href="<?php echo esc_url($act['wc_view_url']);?>" title="<?php echo esc_attr('View ' . $act['wc_view_label']);?>"><img src="<?php echo esc_url( plugins_url('myworks-woo-sync-for-quickbooks-online/admin/image/woocommerce-logo.svg') );?>" alt="<?php echo esc_attr('View ' . $act['wc_view_label']);?>" /></a>
		<?php endif;?>

		<?php echo !empty($qb_view_link) ? $qb_view_link : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

		<?php if($act['is_error'] && !empty($act['retry_item_type']) && !empty($act['retry_id'])):?>
		<a class="lg_qb_view mqls-retry" href="javascript:void(0);" title="<?php echo esc_attr__('Retry sync','mw_wc_qbo_sync');?>" onclick="mqlsRetry('<?php echo esc_js($act['retry_item_type']);?>',<?php echo (int) $act['retry_id'];?>);"><span class="dashicons dashicons-update"></span></a>
		<?php endif;?>

		<?php if($act['is_error'] && $intercom_enabled):?>
		<a class="lg_qb_view mqls-help" href="javascript:void(0);" title="<?php echo esc_attr__('Ask MyWorks about this error','mw_wc_qbo_sync');?>" onclick="mqlsHelp('<?php echo esc_js($data['log_type'] ?? '');?>',<?php echo esc_attr( wp_json_encode( mb_substr( wp_strip_all_tags( stripslashes( $data['details'] ?? '' ) ), 0, 300 ) ) );?>,<?php echo esc_attr( wp_json_encode( wp_strip_all_tags( stripslashes( $data['log_title'] ?? '' ) ) ) ); ?>);"><span class="dashicons dashicons-editor-help"></span></a>
		<?php endif;?>
		</div>
		</td>
	</tr>
	<?php $i++;endforeach;?>
	<?php endif;?>
	</tbody>
 </table>
</div>
 <?php echo !empty($pagination_links) ? $pagination_links : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
 
 <?php if(count($log_data)):?>
 <br />
 <div> 
<?php wp_nonce_field( 'myworks_wc_qbo_sync_clear_all_logs', 'mwqs_clear_all_logs' ); ?>
<button id="mwqs_clear_all_logs_btn"><?php esc_html_e( 'Clear Entire Log', 'mw_wc_qbo_sync' );?></button>
&nbsp;
<?php wp_nonce_field( 'myworks_wc_qbo_sync_clear_all_log_errors', 'mwqs_clear_all_log_errors' ); ?>
<button id="mwqs_clear_all_log_errors_btn"><?php esc_html_e( 'Clear Error Logs', 'mw_wc_qbo_sync' );?></button>
<br/>
<br/>
<br/>
</div>
<?php endif;?>

</div> 
 <script type="text/javascript">
	// Issue #362: retry a failed sync by reusing the manual sync-window popup (scoped to one record).
	var mqlsSyncUrl = '<?php echo esc_js($sync_window_url);?>';
	function mqlsRetry(itemType, id){
		window.open(mqlsSyncUrl + '&sync_type=push&item_type=' + encodeURIComponent(itemType) + '&item_ids=' + parseInt(id, 10), 'mwqs_retry', 'width=650,height=350,scrollbars=yes,resizable=yes');
	}
	// Issue #362: open the Intercom messenger pre-filled with the error context.
	// Guarded so it never throws when the messenger is not loaded on the page.
	function mqlsHelp(logType, errMsg, logTitle){
		var msg = (logTitle ? logTitle + ': ' : '') + "I'm having trouble syncing a " + logType + " with the error: " + errMsg;
		if(typeof window.Intercom === 'function'){
			window.Intercom('showNewMessage', msg);
		}else{
			alert('<?php echo esc_js(__('Live chat is unavailable right now. Please contact MyWorks support.','mw_wc_qbo_sync')); ?>');
		}
	}

	function search_item(){
		var log_search = jQuery('#log_search').val();
		if(log_search!=''){
			window.location = '<?php echo esc_url_raw($page_url);?>&log_search='+log_search;
		}else{
			alert('<?php echo esc_js(__('Please enter search keyword.','mw_wc_qbo_sync')); ?>');
		}
	}

	function reset_item(){		
		window.location = '<?php echo esc_url_raw($page_url);?>&log_search=';
	}
	
	<?php if(count($log_data)):?>
	jQuery(document).ready(function($){		
		$('#mwqs_clear_all_logs_btn').click(function(){
			if(confirm('<?php echo esc_html__('This will clear all log entries. OK to proceed?','mw_wc_qbo_sync')?>')){
				var data = {
					"action": 'mw_wc_qbo_sync_clear_all_logs',
					"mwqs_clear_all_logs": jQuery('#mwqs_clear_all_logs').val(),
				};
				var btn_text = $(this).html();
				var loading_msg = 'Loading...';
				$(this).html(loading_msg);
				
				jQuery.ajax({
				   type: "POST",
				   url: ajaxurl,
				   data: data,
				   cache:  false ,
				   //datatype: "json",
				   success: function(result){
					   $('#mwqs_clear_all_logs_btn').html(btn_text);
					   if(result!=0 && result!=''){
						 //alert('Success');
						 window.location='<?php echo esc_url_raw($page_url);?>';
					   }else{
						 alert('Error!');			 
					   }					   	
				   },
				   error: function(result) {
						$('#mwqs_clear_all_logs_btn').html(btn_text);
						alert('Error!');					
				   }
				});
			}
		});
		
		$('#mwqs_clear_all_log_errors_btn').click(function(){			
			if(confirm('<?php echo esc_html__('This will clear all error log entries. OK to proceed?','mw_wc_qbo_sync')?>')){
				var data = {
					"action": 'mw_wc_qbo_sync_clear_all_log_errors',
					"mwqs_clear_all_log_errors": jQuery('#mwqs_clear_all_log_errors').val(),
				};
				
				var btn_text = $(this).html();				
				var loading_msg = 'Loading...';
				$(this).html(loading_msg);
				
				jQuery.ajax({
				   type: "POST",
				   url: ajaxurl,
				   data: data,
				   cache:  false ,
				   //datatype: "json",
				   success: function(result){
					    $('#mwqs_clear_all_log_errors_btn').html(btn_text);
					   if(result!=0 && result!=''){
						 //alert('Success');
						 window.location='<?php echo esc_url_raw($page_url);?>';
					   }else{
						 alert('Error!');			 
					   }				  
				   },
				   error: function(result) {
						$('#mwqs_clear_all_log_errors_btn').html(btn_text);
						alert('Error!');					
				   }
				});
			}
		});
	});
	<?php endif;?>
 </script>