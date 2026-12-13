<?php
if ( ! defined( 'ABSPATH' ) )
exit;

global $MWQS_OF;
global $MSQS_QL;
global $wpdb;

$page_url_product = 'admin.php?page=myworks-wc-qbo-map&tab=product';
$page_url = 'admin.php?page=myworks-wc-qbo-map&tab=product&variation=1';

// Validate table names for security
function validate_table_name($table_name, $wpdb) {
	if (!str_starts_with($table_name, $wpdb->prefix)) {
		die('Invalid table name');
	}
}

$is_ies_company    = $MSQS_QL->is_ies_company();
$track_departments = (bool) $MSQS_QL->get_qbo_company_setting('TrackDepartments');
if($is_ies_company && empty(get_option('mw_wc_qbo_sync_app_data_ies_dimensions'))){
	update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched', '', false);
}

# New
if($MSQS_QL->use_new_qbo_local_data('class') && $MSQS_QL->get_option('mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched') != 'true'){
	# Fetch and save new QBO classes into DB
	$MSQS_QL->save_all_classes();
	update_option('mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched','true',false);
}

# New - Dimensions
if($MSQS_QL->use_new_qbo_local_data('dimension') && get_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched') != 'true'){
	# Fetch and save new QBO dimensions into DB
	$MSQS_QL->save_all_dimensions();
	update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched','true',false);
}

# Departments (Plus/Advanced Locations)
if ($track_departments && $MSQS_QL->use_new_qbo_local_data('department') && get_option('mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched') != 'true') {
	$MSQS_QL->save_all_departments();
	update_option('mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched', 'true', false);
}

if ( ! empty( $_POST ) && check_admin_referer( 'myworks_wc_qbo_sync_map_wc_qbo_variation', 'map_wc_qbo_variation' ) ) {
	# A nonce proves intent, not authorization, and every page of this plugin is
	# registered with the 'read' capability - so any logged-in user can reach this
	# form. Require the WooCommerce capability before mutating anything. Refs #414
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to change these mappings.', 'mw_wc_qbo_sync' ), '', array( 'response' => 403 ) );
	}

	$item_ids = array();
	foreach ($_POST as $key=>$value){
		if ($MSQS_QL->start_with($key, "map_variation_")){
			$id = (int) str_replace("map_variation_", "", $key);
			if($id){ //&& (int) $value
				$item_ids[$id] = (int) $value;
			}
		}
	}
	
	$table = $wpdb->prefix.'mw_wc_qbo_sync_variation_pairs';
	validate_table_name($table, $wpdb);
	
	if(count($item_ids)){
		foreach ($item_ids as $key=>$value){
			$save_data = array();
			$save_data['quickbook_product_id'] = $value;
			# Only write the columns this screen actually rendered - a hidden control posts
			# nothing and used to overwrite the stored mapping with ''. Refs #419
			if(isset($_POST['mw_map_has_class_col'])){
				$save_data['class_id'] = (isset($_POST['class_map_variation_'.$key])) ? sanitize_text_field( wp_unslash( $_POST['class_map_variation_'.$key] ) ) : '';
			}

			if(isset($_POST['mw_map_has_dimension_col'])){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
				$dim_vals = isset($_POST['dimension_map_variation_'.$key]) ? (array) wp_unslash( $_POST['dimension_map_variation_'.$key] ) : array();
				$dim_vals = array_filter(array_map('sanitize_text_field', $dim_vals));
				$save_data['dimension_ids'] = implode(',', $dim_vals);
			}

			if($MSQS_QL->get_field_by_val($table,'id','wc_variation_id',$key)){
				$wpdb->update($table,$save_data,array('wc_variation_id'=>$key),'',array('%d'));
			}else{
				$save_data['wc_variation_id'] = $key;
				# class_id is NOT NULL with no default; a new row must supply it. Refs #419
				if(!isset($save_data['class_id'])){ $save_data['class_id'] = ''; }
				$wpdb->insert($table, $save_data);
			}
		}
		// Track Mixpanel event
		if ( class_exists( 'MyWorks_WC_QBO_Sync_Mixpanel_Integration' ) ) {
			MyWorks_WC_QBO_Sync_Mixpanel_Integration::track_event( 'Map: Saved', array( 'map_type' => 'variation' ) );
		}
		$MSQS_QL->set_session_val('map_page_update_message',__('Variations mapped successfully.','mw_wc_qbo_sync'));
	}
	//
	// Static DELETE query - use hardcoded table name to prevent SQL injection
	$table_name = $wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from wpdb prefix
	// Only purge rows where every mapping field is empty — keep rows that only carry a Class or Dimension mapping.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
	$wpdb->query($wpdb->prepare("DELETE FROM `{$table_name}` WHERE `quickbook_product_id` = %d AND (`class_id` IS NULL OR `class_id` = %s) AND (`dimension_ids` IS NULL OR `dimension_ids` = %s)", 0, '', ''));
	$MSQS_QL->redirect($page_url);
}

$MSQS_QL->set_per_page_from_url();
$items_per_page = $MSQS_QL->get_item_per_page();

$MSQS_QL->set_and_get('variation_map_search');
$variation_map_search = $MSQS_QL->get_session_val('variation_map_search');

$MSQS_QL->set_and_get('variation_um_srch');
$variation_um_srch = $MSQS_QL->get_session_val('variation_um_srch');

$total_records = $MSQS_QL->count_woocommerce_variation_list($variation_map_search,false,'',$variation_um_srch);

$offset = $MSQS_QL->get_offset($MSQS_QL->get_page_var(),$items_per_page);
$pagination_links = $MSQS_QL->get_paginate_links($total_records,$items_per_page);

$wc_variation_list = $MSQS_QL->get_woocommerce_variation_list($variation_map_search,false," $offset , $items_per_page",'',$variation_um_srch);

$qbo_product_options = '';
if(!$MSQS_QL->option_checked('mw_wc_qbo_sync_select2_ajax')){
	$qbo_product_options.= $MSQS_QL->get_product_dropdown_list('',false,true);
}


$qbo_class_options_value = (!$is_ies_company) ? $MSQS_QL->get_class_dropdown_list() : '';
$qbo_class_options = '<option value=""></option>';
$qbo_class_options.= $qbo_class_options_value;

$qbo_dimension_options_value = $is_ies_company ? (string) $MSQS_QL->get_dimension_dropdown_list() : '';
if ($qbo_dimension_options_value === '' && $track_departments) {
	$qbo_dimension_options_value = (string) $MSQS_QL->get_department_dropdown_list();
}
$qbo_dimension_options = '<option value=""></option>';
$qbo_dimension_options.= $qbo_dimension_options_value;

$selected_options_script = '';

$wc_currency_symbol = get_woocommerce_currency_symbol();
?>
<?php require_once plugin_dir_path( __FILE__ ) . 'myworks-wc-qbo-sync-admin-map-nav.php' ?>

<style>
.map-variation-responsive .myworks-wc-qbo-sync-table-responsive{overflow-x:auto!important;overflow-y:visible!important;}
.map-variation-responsive .myworks-wc-qbo-sync-table-responsive .select2-container{width:100%!important;float:none!important;display:block!important;}
.map-variation-responsive .myworks-wc-qbo-sync-table-responsive select{width:100%!important;float:none!important;}
.select2-container--open{min-width:230px!important;}
.select2-container--open .select2-dropdown{min-width:230px!important;}
</style>
<div class="container map-variation-responsive">
	<?php //$MSQS_QL->_p($wc_variation_list);?>
	<div class="page_title"><h4><?php esc_html_e( 'Variation Mappings', 'mw_wc_qbo_sync' );?></h4></div>
	<div class="mw_wc_filter">
	 <span class="search_text">Search</span>
	  &nbsp;
	  <input type="text" id="variation_map_search" placeholder="NAME / SKU / ID" value="<?php echo esc_attr($variation_map_search);?>">
	  &nbsp;
	
	  <span>
		  <select title="Mapped/UnMapped" style="width:80px;" name="variation_um_srch" id="variation_um_srch">
			<?php if(empty($variation_um_srch)):?>
			<option value="">All</option>
			<?php endif;?>
			<?php echo $MSQS_QL->only_option($variation_um_srch,array('only_um'=>'Only Unmapped','only_m'=>'Only Mapped')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		  </select>
	  </span>
	 
	  &nbsp;		
	  <button onclick="javascript:search_item();" class="btn btn-info">Filter</button>
	  &nbsp;
	  <button onclick="javascript:reset_item();" class="btn btn-info">Reset</button>
	  &nbsp;
	  <span class="filter-right-sec">
		  <span class="entries">Show entries</span>
		  &nbsp;
		  <select style="width:50px;" onchange="javascript:window.location='<?php echo esc_url_raw($page_url);?>&<?php echo esc_attr($MSQS_QL->per_page_keyword);?>='+this.value;">
			<?php echo $MSQS_QL->only_option($items_per_page,$MSQS_QL->show_per_page); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		 </select>
	 </span>
	 </div>
	 <br />
	<div class="card">
		<div class="card-content">
			<div class="row">
				<?php if(is_array($wc_variation_list) && count($wc_variation_list)):?>
				<form method="POST" class="col s12 m12 l12" action="<?php echo esc_url($page_url);?>">
					<div class="row">
						<div class="col s12 m12 l12">
							<div class="myworks-wc-qbo-sync-table-responsive" style="overflow-x:auto;overflow-y:visible;">
								<table class="mw-qbo-sync-settings-table menu-blue-bg menu-bg-a new-table" width="100%" style="table-layout:fixed;min-width:750px;">
									<thead>
										<tr>
											<th width="4%">&nbsp; ID</th>
											<th width="21%">
												WooCommerce Variation
											</th>
											<th width="11%">
												Variation SKU
											</th>
											<th width="11%">
												Parent Product
											</th>
											<th width="<?php
												if(!empty($qbo_class_options_value)){
													echo '25%';
												} else {
													echo '33%';
												}
											?>">
												QuickBooks Product
											</th>
											<?php if(!empty($qbo_class_options_value)){ ?>
											<th width="14%">
												QuickBooks Class
											</th>
											<?php } ?>
											<?php if(!empty($qbo_dimension_options_value)){ ?>
											<th width="<?php echo !empty($qbo_class_options_value)?'14%':'20%' ?>">
												QuickBooks Dimension
											</th>
											<?php } ?>
										</tr>
									</thead>
									<?php foreach($wc_variation_list as $p_val):?>
									<tr>
										<td><?php echo esc_html($p_val['ID'] ?? '')?></td>
										<td title="<?php echo esc_attr($p_val['post_name'])?>" style="max-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
										<a href="<?php echo esc_url(admin_url('post.php?action=edit&post=').wp_get_post_parent_id( $p_val['ID'] )) ?>" target="_blank"><b><?php esc_html_e( $p_val['name'], 'mw_wc_qbo_sync' );?></b>
										
										<p>
										Price: <?php echo esc_html($wc_currency_symbol.$p_val['price']);?>
										<?php 
											if($p_val['attribute_names']!='' && $p_val['attribute_values']!=''){
												$attr_key_arr = explode(',',$p_val['attribute_names']);
												$attr_val_arr = explode(',',$p_val['attribute_values']);
												
												$a_k_a = (is_array($attr_key_arr) && !empty($attr_key_arr))?$attr_key_arr:array();
												$a_v_a = (is_array($attr_val_arr) && !empty($attr_val_arr))?$attr_val_arr:array();

												$is_a_k_v_c = false;
												if(!empty($a_k_a) && !empty($a_v_a) && count($a_k_a) === count($a_v_a)){
													$is_a_k_v_c = true;
												}
												
												if($is_a_k_v_c){
													$attr_arr = @array_combine($attr_key_arr,$attr_val_arr);
													if(is_array($attr_arr) && count($attr_arr)){
														echo '<br />';
														foreach($attr_arr as $key=>$val){
															echo esc_html($key).': '.esc_html($val).'<br />';
														}
													}
												}
											}
										?>
										</p></a>
										</td>
										
										<td style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo esc_html($p_val['sku'] ?? '')?></td>
										
										
										<td>
											<a title="<?php echo esc_attr($p_val['parent_name'])?>" target="_blank" href="<?php echo esc_url('post.php?post='.$p_val['parent_id'].'&action=edit')?>">
												<?php echo esc_html($p_val['parent_id'] ?? '')?>
											</a>
										</td>
										<td>
											<?php
											$dd_options = '<option value=""></option>';
											$dd_ext_class = '';
											if($MSQS_QL->option_checked('mw_wc_qbo_sync_select2_ajax')){
												$dd_ext_class = 'mwqs_dynamic_select';
												if((int) $p_val['quickbook_product_id']){												
													$dd_options = '<option value="'.esc_attr($p_val['quickbook_product_id']).'">'.esc_html(stripslashes($p_val['qp_name'])).'</option>';
												}
											}else{
												$dd_options.=$qbo_product_options;
												if((int) $p_val['quickbook_product_id']){
													$selected_options_script.='jQuery(\'#map_variation_'.$p_val['ID'].'\').val(\''.(int) $p_val['quickbook_product_id'].'\');';												
												}
											}																	
											?>
											
											<select class="mw_wc_qbo_sync_select2 <?php echo esc_attr($dd_ext_class);?>" name="map_variation_<?php echo esc_attr($p_val['ID'])?>" id="map_variation_<?php echo esc_attr($p_val['ID'])?>" style="width:100%;float:none;">
												<?php echo $dd_options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</select>
										</td>
										<?php if(!empty($qbo_class_options_value)){ ?>
										<td>
											<select class="mw_wc_qbo_sync_select2" name="class_map_variation_<?php echo esc_attr($p_val['ID'])?>" id="class_map_variation_<?php echo esc_attr($p_val['ID'])?>" style="width:100%;float:none;">
												<?php echo $qbo_class_options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</select>
											<?php 
											if(!empty($p_val['class_id'])){
												$selected_options_script.='jQuery(\'#class_map_variation_'.$p_val['ID'].'\').val(\''. $p_val['class_id'].'\');';
											}
											?>	
										</td>
										<?php } ?>
										<?php if(!empty($qbo_dimension_options_value)){ ?>
										<td>
											<select multiple="multiple" class="mw_wc_qbo_sync_select2" name="dimension_map_variation_<?php echo esc_attr($p_val['ID'])?>[]" id="dimension_map_variation_<?php echo esc_attr($p_val['ID'])?>" style="width:100%;float:none;">
												<?php echo $qbo_dimension_options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</select>
											<?php
											if(!empty($p_val['dimension_id'])){
												$_dim_vals_json = wp_json_encode(array_values(array_filter(array_map('trim', explode(',', $p_val['dimension_id'])))));
												$selected_options_script.='jQuery(\'#dimension_map_variation_'.$p_val['ID'].'\').val('.$_dim_vals_json.').trigger(\'change\');';
											}
											?>
										</td>
										<?php } ?>
									</tr>
									<?php endforeach;?>
								</table>
								<?php echo !empty($pagination_links) ? $pagination_links : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
						</div>
					</div>
					<div class="row">
						<?php wp_nonce_field( 'myworks_wc_qbo_sync_map_wc_qbo_variation', 'map_wc_qbo_variation' ); ?>
						<?php // Which conditional columns were on this form. Refs #419 ?>
						<?php if(!empty($qbo_class_options_value)){ ?><input type="hidden" name="mw_map_has_class_col" value="1" /><?php } ?>
						<?php if(!empty($qbo_dimension_options_value)){ ?><input type="hidden" name="mw_map_has_dimension_col" value="1" /><?php } ?>
						<div class="input-field col s12 m6 l4">
							<button class="waves-effect waves-light btn save-btn mw-qbo-sync-green">Save</button>
						</div>
					</div>
				</form>
				
				<br />
				<div class="col col-m" style="display: none;">
				<h5><?php esc_html_e( 'Clear All Variations Mappings', 'mw_wc_qbo_sync' );?></h5>
				<?php wp_nonce_field( 'myworks_wc_qbo_sync_clear_all_mappings_variations', 'clear_all_mappings_variations' ); ?>
				<button id="mwqs_cavm_btn"><?php esc_html_e( 'Clear Mappings', 'mw_wc_qbo_sync' );?></button>
				&nbsp;
				<span id="mwqs_cavm_msg"></span>
				</div>
				
				<?php else:?>
				
				<h4 class="mw_mlp_ndf">
					<?php esc_html_e( 'No available variations to display.', 'mw_wc_qbo_sync' );?>
				</h4>
				<?php endif;?>
			</div>
		</div>
	</div>
</div>

<script type="text/javascript">
	function search_item(){		
		var variation_map_search = jQuery('#variation_map_search').val();
		variation_map_search = jQuery.trim(variation_map_search);
		
		var variation_um_srch = jQuery('#variation_um_srch').val();
		variation_um_srch = jQuery.trim(variation_um_srch);
		
		if(variation_map_search!='' || variation_um_srch!=''){
			window.location = '<?php echo esc_url_raw($page_url);?>&variation_map_search='+variation_map_search+'&variation_um_srch='+variation_um_srch;
		}else{
			alert('<?php echo esc_js(__('Please enter search keyword or select mapped/unmapped.','mw_wc_qbo_sync')); ?>');
		}
	}
	
	function reset_item(){		
		window.location = '<?php echo esc_url_raw($page_url);?>&variation_map_search=&variation_um_srch=';
	}
	<?php if($selected_options_script!=''):?>
	jQuery(document).ready(function(){
		<?php echo $selected_options_script; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	});
	<?php endif;?>
	
	jQuery(document).ready(function($){
		
		$('#mwqs_automap_variations_wf_qf').click(function(){
			var vam_wf = $('#vam_wf').val().trim();
			var vam_qf = $('#vam_qf').val().trim();
			
			var mo_um = '';
			if($('#vam_moum_chk').is(':checked')){
				mo_um = 'true';				
			}			
			
			if(vam_wf!='' && vam_qf!=''){
				$('#vam_wqf_e_msg').html('');
				if(confirm('<?php echo esc_html__('This will override any previous variation mappings, and scan your WooCommerce & QuickBooks Online variations by selected fields to automatically match them for you.', 'mw_wc_qbo_sync')?>')){
					jQuery('#mwqs_automap_variations_msg').html('');
					var data = {
						"action": 'mw_wc_qbo_sync_automap_variations_wf_qf',
						"automap_variations_wf_qf": jQuery('#automap_variations_wf_qf').val(),
						"vam_wf": vam_wf,
						"vam_qf": vam_qf,
						"mo_um": mo_um,
					};
					var loading_msg = 'Loading...';
					jQuery('#mwqs_automap_variations_msg').html(loading_msg);
					jQuery.ajax({
					   type: "POST",
					   url: ajaxurl,
					   data: data,
					   cache:  false ,
					   //datatype: "json",
					   success: function(result){
						   if(result!=0 && result!=''){						
							jQuery('#mwqs_automap_variations_msg').html(result);						
							window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
						   }else{
							jQuery('#mwqs_automap_variations_msg').html('Automap was timed out and could not fully complete. Please try again');						 
						   }				  
					   },
					   error: function(result) {						
							jQuery('#mwqs_automap_variations_msg').html('Automap was timed out and could not fully complete. Please try again');
					   }
					});
				}
			}else{
				$('#vam_wqf_e_msg').html('Please select automap fields.');
			}			
		});
		
		<?php // Intentionally hidden. Was `if($js_section=false)` - an assignment, not a comparison, so it
		// always evaluated false and PHPCS flagged Generic.CodeAnalysis.AssignmentInCondition.
		// Kept as an explicit `false` so the markup stays available to re-enable rather than
		// being deleted. Refs #419 ?>
		<?php if(false):?>
		$('#mwqs_automap_variations').click(function(){
			if(confirm('<?php echo esc_html__('Are you sure, you want to automap all variations?', 'mw_wc_qbo_sync')?>')){
				jQuery('#mwqs_automap_variations_msg').html('');
				var data = {
					"action": 'mw_wc_qbo_sync_automap_variations',
					"automap_variations": jQuery('#automap_variations').val(),
				};
				var loading_msg = 'Loading...';
				jQuery('#mwqs_automap_variations_msg').html(loading_msg);
				jQuery.ajax({
				   type: "POST",
				   url: ajaxurl,
				   data: data,
				   cache:  false ,
				   //datatype: "json",
				   success: function(result){
					   if(result!=0 && result!=''){
						//alert(result);
						//jQuery('#mwqs_automap_variations_msg').html('Success');
						jQuery('#mwqs_automap_variations_msg').html(result);
						//alert('Success!');
						//location.reload();
						window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
					   }else{
						 jQuery('#mwqs_automap_variations_msg').html('Error!');
						 //alert('Error!');			 
					   }				  
				   },
				   error: function(result) {  
						//alert('Error!');
						jQuery('#mwqs_automap_variations_msg').html('Error!');
				   }
				});
			}
		});
		
		<?php endif;?>
		
		$('#mwqs_cavm_btn').click(function(){
			if(confirm('<?php echo esc_html__('Are you sure, you want to clear all variation mappings?','mw_wc_qbo_sync')?>')){
				var loading_msg = 'Loading...';
				jQuery('#mwqs_cavm_msg').html(loading_msg);
				var data = {
					"action": 'mw_wc_qbo_sync_clear_all_mappings_variations',
					"clear_all_mappings_variations": jQuery('#clear_all_mappings_variations').val(),
				};
				jQuery.ajax({
				   type: "POST",
				   url: ajaxurl,
				   data: data,
				   cache:  false ,
				   //datatype: "json",
				   success: function(result){
					   if(result!=0 && result!=''){
						 //alert('Success');
						 jQuery('#mwqs_cavm_msg').html('Success!');
						 window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
					   }else{
						 //alert('Error!');
						jQuery('#mwqs_cavm_msg').html('Error!');
					   }				  
				   },
				   error: function(result) {  
						//alert('Error!');
						jQuery('#mwqs_cavm_msg').html('Error!');
				   }
				});
			}
		});
		
	});
 </script>
 <?php echo $MWQS_OF->get_select2_js('.mw_wc_qbo_sync_select2','qbo_product'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already sanitized in get_select2_js function ?>