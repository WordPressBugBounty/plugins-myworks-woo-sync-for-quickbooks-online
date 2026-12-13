<?php
if ( ! defined( 'ABSPATH' ) )
exit;

global $MWQS_OF;
global $MSQS_QL;
global $wpdb;

/*
if($MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
	$MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);	
}
*/

$page_url = 'admin.php?page=myworks-wc-qbo-map&tab=coupons';

$is_ies_company = $MSQS_QL->is_ies_company();
// Per Peter (2026-04-24): IES does not have Classes — hide the Class column on IES
// and surface the Custom Dimensions multi-select instead.
$show_class_col = !$is_ies_company;
$show_dim_col   = $is_ies_company;

if($show_class_col && $MSQS_QL->use_new_qbo_local_data('class') && $MSQS_QL->get_option('mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched') != 'true'){
	$MSQS_QL->save_all_classes();
	update_option('mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched','true',false);
}

if ($show_dim_col) {
	if ($is_ies_company && empty(get_option('mw_wc_qbo_sync_app_data_ies_dimensions'))) {
		update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched', '', false);
	}
	if ($MSQS_QL->use_new_qbo_local_data('dimension') && get_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched') != 'true') {
		$MSQS_QL->save_all_dimensions();
		update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched', 'true', false);
	}
}

if (! empty( $_POST ) && check_admin_referer( 'myworks_wc_qbo_sync_map_wc_qbo_coupon_code', 'map_wc_qbo_coupon_code' ) ) {
	# A nonce proves intent, not authorization, and every page of this plugin is
	# registered with the 'read' capability - so any logged-in user can reach this
	# form. Require the WooCommerce capability before mutating anything. Refs #414
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to change these mappings.', 'mw_wc_qbo_sync' ), '', array( 'response' => 403 ) );
	}

	$item_ids = array();
	foreach ($_POST as $key=>$value){
		if ($MSQS_QL->start_with($key, "map_coupon_code_")){
			$id = (int) str_replace("map_coupon_code_", "", $key);
			if($id){
				$item_ids[$id] = (int) $value;
			}
		}
	}
	if(count($item_ids)){
		$table = $wpdb->prefix.'mw_wc_qbo_sync_promo_code_product_map';
		foreach ($item_ids as $key=>$value){
			$save_data = array();
			$save_data['qbo_product_id'] = $value;
			$save_data['class_id'] = (isset($_POST['class_map_coupon_code_'.$key]))?sanitize_text_field( wp_unslash( $_POST['class_map_coupon_code_'.$key] ) ):'';
			// Dimension is a multi-select for IES — comma-joined def_id:val_id combos in dimension_ids.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
			$dim_vals = isset($_POST['dimension_map_coupon_code_'.$key]) ? (array) wp_unslash( $_POST['dimension_map_coupon_code_'.$key] ) : array();
			$dim_vals = array_filter(array_map('sanitize_text_field', $dim_vals));
			$save_data['dimension_ids'] = implode(',', $dim_vals);

			if($MSQS_QL->get_field_by_val($table,'id','promo_id',$key)){
				$wpdb->update($table,$save_data,array('promo_id'=>$key),'',array('%d'));
			}else{
				$save_data['promo_id'] = $key;
				$wpdb->insert($table, $save_data);
			}
		}
		if ( class_exists( 'MyWorks_WC_QBO_Sync_Mixpanel_Integration' ) ) {
			MyWorks_WC_QBO_Sync_Mixpanel_Integration::track_event( 'Map: Saved', array( 'map_type' => 'coupons' ) );
		}
		$MSQS_QL->set_session_val('map_page_update_message',__('Coupons mapped successfully.','mw_wc_qbo_sync'));
	}
	$MSQS_QL->redirect($page_url);
}

$MSQS_QL->set_per_page_from_url();
$items_per_page = $MSQS_QL->get_item_per_page();

$MSQS_QL->set_and_get('coupon_map_search');
$coupon_map_search = $MSQS_QL->get_session_val('coupon_map_search');

$wc_coupon_arr = $MSQS_QL->get_custom_post_list('shop_coupon',$items_per_page,$coupon_map_search);

$wc_coupon_codes = $wc_coupon_arr['post_array'];
$pagination_links = $wc_coupon_arr['pagination_links'];

//$MSQS_QL->_p($wc_coupon_codes);

$qbo_product_options = '<option value=""></option>';
$qbo_product_options.= $MSQS_QL->get_product_dropdown_list();

$qbo_class_options = '';
if ($show_class_col) {
	$qbo_class_options = '<option value=""></option>' . $MSQS_QL->get_class_dropdown_list();
}

$qbo_dim_options = '';
if ($show_dim_col) {
	$qbo_dim_options = (string) $MSQS_QL->get_ies_dimension_dropdown_options();
}

$selected_options_script = '';
$cpm_map_data = $MSQS_QL->get_tbl($wpdb->prefix.'mw_wc_qbo_sync_promo_code_product_map');
$cpm_saved_dims = array();
if(is_array($cpm_map_data) && count($cpm_map_data)){
	foreach($cpm_map_data as $cpm_k=>$cpm_val){
		$selected_options_script.='jQuery(\'#map_coupon_code_'.$cpm_val['promo_id'].'\').val(\''.$cpm_val['qbo_product_id'].'\');';
		if ($show_class_col) {
			$selected_options_script.='jQuery(\'#class_map_coupon_code_'.$cpm_val['promo_id'].'\').val(\''.$cpm_val['class_id'].'\');';
		}
		if ($show_dim_col && isset($cpm_val['dimension_ids']) && $cpm_val['dimension_ids'] !== '') {
			$cpm_saved_dims[(int) $cpm_val['promo_id']] = (string) $cpm_val['dimension_ids'];
		}
	}
}
?>
<?php require_once plugin_dir_path( __FILE__ ) . 'myworks-wc-qbo-sync-admin-map-nav.php' ?>

<div class="container map-coupon-code-outer">
	<div class="page_title"><h4><?php esc_html_e( 'Coupon Mappings', 'mw_wc_qbo_sync' );?></h4></div>
	<div class="mw_wc_filter">
	 <span class="search_text">Search</span>
	  &nbsp;
	  <input type="text" id="coupon_map_search" value="<?php echo esc_attr($coupon_map_search);?>">
	  &nbsp;		
	  <button onclick="javascript:search_item();" class="btn btn-info">Filter</button>
	  &nbsp;
	  <button onclick="javascript:reset_item();" class="btn btn-info">Reset</button>
	  &nbsp;
	  <span class="filter-right-sec">
		  <span class="entries">Show entries</span>
		  &nbsp;
		  <select style="width:50px;" onchange="javascript:window.location='<?php echo esc_url_raw($page_url);?>&<?php echo esc_js($MSQS_QL->per_page_keyword);?>='+this.value;">
			<?php echo wp_kses($MSQS_QL->only_option($items_per_page,$MSQS_QL->show_per_page), array('option' => array('value' => array(), 'selected' => array())));?>
		 </select>
	 </span>
	 </div>
	 <br />
	<div class="card">
		<div class="card-content">
			<div class="row">
			<?php if(is_array($wc_coupon_codes) && count($wc_coupon_codes)):?>
				<form method="POST" class="col s12 m12 l12" action="<?php echo esc_url($page_url);?>">
					<div class="row">
						<div class="col s12 m12 l12">
							<div class="myworks-wc-qbo-sync-table-responsive">
								<table class="mw-qbo-sync-settings-table menu-blue-bg" width="100%">
	                            	<thead>
	                                	<tr>
	                                    	<th width="<?php echo ($show_class_col || $show_dim_col) ? '50%' : '60%'; ?>" class="title-description">
											Woocommerce Coupon Code
	                                        </th>
	                                        <th width="25%" class="title-description">
	                                            QuickBooks Product
	                                        </th>
	                                        <?php if ($show_class_col): ?>
	                                        <th width="25%" class="title-description">
	                                            QuickBooks Class
	                                        </th>
	                                        <?php endif; ?>
	                                        <?php if ($show_dim_col): ?>
	                                        <th width="25%" class="title-description">
	                                            QuickBooks Dimension
	                                        </th>
	                                        <?php endif; ?>
	                                	</tr>
	                                </thead>

									<?php foreach($wc_coupon_codes as $cp_val):
										$_saved_dim = isset($cpm_saved_dims[(int) $cp_val->ID]) ? $cpm_saved_dims[(int) $cp_val->ID] : '';
									?>
									<tr>
										<td>
										<b><?php echo esc_html($cp_val->post_title);?></b>
										<p><?php echo esc_html(wp_strip_all_tags($cp_val->post_excerpt));?></p>
										</td>
										<td>
											<select class="mw_wc_qbo_sync_select2" name="map_coupon_code_<?php echo esc_attr($cp_val->ID)?>" id="map_coupon_code_<?php echo esc_attr($cp_val->ID)?>" style="width:100%;float:none;">
												<?php echo wp_kses($qbo_product_options, array('option' => array('value' => array(), 'selected' => array())));?>
											</select>
										</td>
										<?php if ($show_class_col): ?>
										<td>
											<select class="mw_wc_qbo_sync_select2" name="class_map_coupon_code_<?php echo esc_attr($cp_val->ID)?>" id="class_map_coupon_code_<?php echo esc_attr($cp_val->ID)?>" style="width:100%;float:none;">
												<?php echo wp_kses($qbo_class_options, array('option' => array('value' => array(), 'selected' => array())));?>
											</select>
										</td>
										<?php endif; ?>
										<?php if ($show_dim_col): ?>
										<td>
											<select multiple="multiple" class="mw_wc_qbo_sync_select2 mw-coupon-dim" name="dimension_map_coupon_code_<?php echo esc_attr($cp_val->ID)?>[]" id="dimension_map_coupon_code_<?php echo esc_attr($cp_val->ID)?>" data-selected="<?php echo esc_attr($_saved_dim); ?>" style="width:100%;float:none;">
												<?php
												if (!empty($qbo_dim_options)) {
													echo wp_kses($MSQS_QL->get_ies_dimension_dropdown_options($_saved_dim), array('option' => array('value' => array(), 'selected' => array()), 'optgroup' => array('label' => array())));
												}
												?>
											</select>
										</td>
										<?php endif; ?>
									</tr>
									<?php endforeach;?>
								</table>
								<?php echo $pagination_links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
						</div>
					</div>
					
					<div class="row">
						<?php wp_nonce_field( 'myworks_wc_qbo_sync_map_wc_qbo_coupon_code', 'map_wc_qbo_coupon_code' ); ?>
						<div class="input-field col s12 m6 l4">
							<button class="waves-effect waves-light btn save-btn mw-qbo-sync-green">Save</button>
						</div>
					</div>
					
				</form>
				<?php else:?>
				
				<h4 class="mw_mlp_ndf">
					<?php esc_html_e( 'No available coupon codes to display.', 'mw_wc_qbo_sync' );?>
				</h4>
				<?php endif;?>
			</div>
		</div>
	</div>
</div>

<script type="text/javascript">
	function search_item(){		
		var coupon_map_search = jQuery('#coupon_map_search').val();
		coupon_map_search = jQuery.trim(coupon_map_search);
		if(coupon_map_search!=''){
			window.location = '<?php echo esc_url_raw($page_url);?>&coupon_map_search='+coupon_map_search;
		}else{
			alert('<?php echo esc_js(__('Please enter search keyword.','mw_wc_qbo_sync')); ?>');
		}
	}

	function reset_item(){		
		window.location = '<?php echo esc_url_raw($page_url);?>&coupon_map_search=';
	}
	<?php if($selected_options_script!=''):?>
	jQuery(document).ready(function(){
		<?php echo wp_kses($selected_options_script, array('script' => array()));?>
	});
	<?php endif;?>
	
	<?php if($selected_options_script!=''):?>	
	jQuery(document).ready(function(){
		<?php echo wp_kses($selected_options_script, array('script' => array()));?>
	});	
	<?php endif;?>
 </script>
 <?php echo $MWQS_OF->get_select2_js('.mw_wc_qbo_sync_select2'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already sanitized in get_select2_js function ?>