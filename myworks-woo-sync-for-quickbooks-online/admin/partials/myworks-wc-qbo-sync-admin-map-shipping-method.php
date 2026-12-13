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

$page_url = 'admin.php?page=myworks-wc-qbo-map&tab=shipping-method';

$wc_sh_methods = WC()->shipping->load_shipping_methods();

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

if (! empty( $_POST ) && check_admin_referer( 'myworks_wc_qbo_sync_map_wc_qbo_shipping_method', 'map_wc_qbo_shipping_method' ) ) {
	# A nonce proves intent, not authorization, and every page of this plugin is
	# registered with the 'read' capability - so any logged-in user can reach this
	# form. Require the WooCommerce capability before mutating anything. Refs #414
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to change these mappings.', 'mw_wc_qbo_sync' ), '', array( 'response' => 403 ) );
	}

	$item_ids = array();
	foreach ($_POST as $key=>$value){
		if ($MSQS_QL->start_with($key, "map_shipping_method_")){
			$id = str_replace("map_shipping_method_", "", $key);
			$id = trim($id);
			if($id!='' && is_array($wc_sh_methods) && isset($wc_sh_methods[$id])){
				$item_ids[$id] = (int) $value;
			}
		}
	}
	if(count($item_ids)){
		foreach ($item_ids as $key=>$value){
			$save_data = array();
			$save_data['qbo_product_id'] = $value;
			# Only write the columns this screen actually rendered - a hidden control posts
			# nothing and used to overwrite the stored mapping with ''. Refs #419
			if($show_class_col){
				$save_data['class_id'] = (isset($_POST['class_map_shipping_method_'.$key])) ? sanitize_text_field( wp_unslash( $_POST['class_map_shipping_method_'.$key] ) ) : '';
			}

			if($show_dim_col){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
				$dim_vals = isset($_POST['dimension_map_shipping_method_'.$key]) ? (array) wp_unslash( $_POST['dimension_map_shipping_method_'.$key] ) : array();
				$dim_vals = array_filter(array_map('sanitize_text_field', $dim_vals));
				$save_data['dimension_ids'] = implode(',', $dim_vals);
			}
			$table = $wpdb->prefix.'mw_wc_qbo_sync_shipping_product_map';
			if($MSQS_QL->get_field_by_val($table,'id','wc_shippingmethod',$key)){
				$wpdb->update($table,$save_data,array('wc_shippingmethod'=>$key),'',array('%s'));
			}else{
				$save_data['wc_shippingmethod'] = $key;
				# class_id is NOT NULL with no default; a new row must supply it. Refs #419
				if(!isset($save_data['class_id'])){ $save_data['class_id'] = ''; }
				$wpdb->insert($table, $save_data);
			}
		}
		if ( class_exists( 'MyWorks_WC_QBO_Sync_Mixpanel_Integration' ) ) {
			MyWorks_WC_QBO_Sync_Mixpanel_Integration::track_event( 'Map: Saved', array( 'map_type' => 'shipping-method' ) );
		}
		$MSQS_QL->set_session_val('map_page_update_message',__('Shipping methods mapped successfully.','mw_wc_qbo_sync'));
	}
	$MSQS_QL->redirect($page_url);
}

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
$sm_map_data = $MSQS_QL->get_tbl($wpdb->prefix.'mw_wc_qbo_sync_shipping_product_map');
$sm_saved_dims = array();
if(is_array($sm_map_data) && count($sm_map_data)){
	foreach($sm_map_data as $sm_k=>$sm_val){
		$selected_options_script.='jQuery(\'#map_shipping_method_'.$sm_val['wc_shippingmethod'].'\').val(\''.$sm_val['qbo_product_id'].'\');';
		if ($show_class_col) {
			$selected_options_script.='jQuery(\'#class_map_shipping_method_'.$sm_val['wc_shippingmethod'].'\').val(\''.$sm_val['class_id'].'\');';
		}
		if ($show_dim_col && isset($sm_val['dimension_ids']) && $sm_val['dimension_ids'] !== '') {
			$sm_saved_dims[$sm_val['wc_shippingmethod']] = (string) $sm_val['dimension_ids'];
		}
	}
}
?>
<?php require_once plugin_dir_path( __FILE__ ) . 'myworks-wc-qbo-sync-admin-map-nav.php' ?>

<div class="container map-shipping-method-outer">
	<div class="page_title"><h4><?php esc_html_e( 'Shipping Method Mappings', 'mw_wc_qbo_sync' );?></h4></div>
	<div class="card">
		<div class="card-content">
			<div class="row">
			<?php if(is_array($wc_sh_methods) && count($wc_sh_methods)):?>
				<form method="POST" class="col s12 m12 l12" action="<?php echo esc_url($page_url);?>">
					<div class="row">
						<div class="col s12 m12 l12">
							<div class="myworks-wc-qbo-sync-table-responsive">
								<table class="mw-qbo-sync-map-table menu-blue-bg" width="100%">
	                            	<thead>
	                                    <tr>
	                                        <th width="<?php echo ($show_class_col || $show_dim_col) ? '50%' : '60%'; ?>" class="title-description">
	                                            Woocommerce Shipping Method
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
									<?php foreach($wc_sh_methods as $sm_key => $sm_val):
										$_saved_dim = isset($sm_saved_dims[$sm_key]) ? $sm_saved_dims[$sm_key] : '';
									?>
									<tr>
										<td>
										<b><?php echo esc_html($sm_val->method_title);?></b> (<?php echo esc_html($sm_key);?>)
										<p><?php echo esc_html(stripslashes(strip_tags($sm_val->method_description)));?></p>
										</td>
										<td>
											<select name="map_shipping_method_<?php echo esc_attr($sm_key)?>" id="map_shipping_method_<?php echo esc_attr($sm_key)?>" style="width:100%;float:none;">
												<?php echo wp_kses($qbo_product_options, array('option' => array('value' => array(), 'selected' => array())));?>
											</select>
										</td>
										<?php if ($show_class_col): ?>
										<td>
											<select name="class_map_shipping_method_<?php echo esc_attr($sm_key)?>" id="class_map_shipping_method_<?php echo esc_attr($sm_key)?>" style="width:100%;float:none;">
												<?php echo wp_kses($qbo_class_options, array('option' => array('value' => array(), 'selected' => array())));?>
											</select>
										</td>
										<?php endif; ?>
										<?php if ($show_dim_col): ?>
										<td>
											<select multiple="multiple" name="dimension_map_shipping_method_<?php echo esc_attr($sm_key)?>[]" id="dimension_map_shipping_method_<?php echo esc_attr($sm_key)?>" class="mw-shipping-dim" data-selected="<?php echo esc_attr($_saved_dim); ?>" style="width:100%;float:none;">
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
							</div>
						</div>
					</div>
					
					<div class="row">
						<?php wp_nonce_field( 'myworks_wc_qbo_sync_map_wc_qbo_shipping_method', 'map_wc_qbo_shipping_method' ); ?>
						<div class="input-field col s12 m6 l4">
							<button class="waves-effect waves-light btn save-btn mw-qbo-sync-green">Save</button>
						</div>
					</div>
					
				</form>
			<?php else:?>
				
				<h4 class="mw_mlp_ndf">
					<?php esc_html_e( 'No available shipping methods to display.', 'mw_wc_qbo_sync' );?>
				</h4>
			<?php endif;?>
			</div>
		</div>
	</div>
</div>
<?php if($selected_options_script!=''):?>
<script type="text/javascript">
jQuery(document).ready(function(){
	<?php echo wp_kses($selected_options_script, array('script' => array()));?>
});
</script>
<?php endif;?>
<?php echo $MWQS_OF->get_select2_js(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already sanitized in get_select2_js function?>