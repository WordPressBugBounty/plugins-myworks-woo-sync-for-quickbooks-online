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

$page_url = 'admin.php?page=myworks-wc-qbo-map&tab=product';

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
	$MSQS_QL->save_all_dimensions();
	update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched','true',false);
}

# Departments (Plus/Advanced Locations)
if ($track_departments && $MSQS_QL->use_new_qbo_local_data('department') && get_option('mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched') != 'true') {
	$MSQS_QL->save_all_departments();
	update_option('mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched', 'true', false);
}

if ( ! empty( $_POST ) && check_admin_referer( 'myworks_wc_qbo_sync_map_wc_qbo_product', 'map_wc_qbo_product' ) ) {
	# A nonce proves intent, not authorization, and every page of this plugin is
	# registered with the 'read' capability - so any logged-in user can reach this
	# form. Require the WooCommerce capability before mutating anything. Refs #414
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to change these mappings.', 'mw_wc_qbo_sync' ), '', array( 'response' => 403 ) );
	}

	$item_ids = array();
	foreach ($_POST as $key=>$value){
		if ($MSQS_QL->start_with($key, "map_product_")){
			$id = (int) str_replace("map_product_", "", $key);
			if($id){ //&& (int) $value
				$item_ids[$id] = (int) $value;
			}
		}
	}
	
	$table = $wpdb->prefix.'mw_wc_qbo_sync_product_pairs';
	validate_table_name($table, $wpdb);
	
	if(count($item_ids)){
		foreach ($item_ids as $key=>$value){
			$save_data = array();
			$save_data['quickbook_product_id'] = $value;
			# Only write the columns this screen actually rendered. The Class and Dimension
			# controls are conditional, and a hidden page that posts nothing used to store an
			# empty string here, wiping an existing mapping. The render side emits the markers
			# below so the save knows which columns were on the form; a rendered-but-cleared
			# control still writes '' as intended. Refs #419
			if(isset($_POST['mw_map_has_class_col'])){
				$save_data['class_id'] = (isset($_POST['class_map_product_'.$key]))?sanitize_text_field( wp_unslash( $_POST['class_map_product_'.$key] ) ):'';
			}

			// Dimension is a multi-select - one def_id:val_id per dimension definition,
			// posted as an array and persisted as a comma-separated string in dimension_ids.
			if(isset($_POST['mw_map_has_dimension_col'])){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
				$dim_vals = isset($_POST['dimension_map_product_'.$key]) ? (array) wp_unslash( $_POST['dimension_map_product_'.$key] ) : array();
				$dim_vals = array_filter(array_map('sanitize_text_field', $dim_vals));
				$save_data['dimension_ids'] = implode(',', $dim_vals);
			}

			if($MSQS_QL->get_field_by_val($table,'id','wc_product_id',$key)){
				$wpdb->update($table,$save_data,array('wc_product_id'=>$key),'',array('%d'));
			}else{
				$save_data['wc_product_id'] = $key;
				# class_id is NOT NULL with no default, so a new row must supply it even when the
				# Class column was not on the form - omitting it fails under STRICT_TRANS_TABLES.
				# Only new rows need this; an update still leaves un-rendered columns untouched.
				if(!isset($save_data['class_id'])){
					$save_data['class_id'] = '';
				}
				$wpdb->insert($table, $save_data);
			}
		}
		// Track Mixpanel event
		if ( class_exists( 'MyWorks_WC_QBO_Sync_Mixpanel_Integration' ) ) {
			MyWorks_WC_QBO_Sync_Mixpanel_Integration::track_event( 'Map: Saved', array( 'map_type' => 'product' ) );
		}
		$MSQS_QL->set_session_val('map_page_update_message',__('Products mapped successfully.','mw_wc_qbo_sync'));
	}
	//
	// Use esc_sql for table name to prevent SQL injection
	$table_name = esc_sql($table);
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped with esc_sql()
	// Only purge rows where every mapping field is empty — keep rows that only carry a Class or Dimension mapping.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
	$wpdb->query($wpdb->prepare("DELETE FROM `{$table_name}` WHERE `quickbook_product_id` = %d AND (`class_id` IS NULL OR `class_id` = %s) AND (`dimension_ids` IS NULL OR `dimension_ids` = %s)", 0, '', ''));
	$MSQS_QL->redirect($page_url);
}

$MSQS_QL->set_per_page_from_url();
$items_per_page = $MSQS_QL->get_item_per_page();

$MSQS_QL->set_and_get('product_map_search');
$product_map_search = $MSQS_QL->get_session_val('product_map_search');

$MSQS_QL->set_and_get('product_type_srch');
$product_type_srch = $MSQS_QL->get_session_val('product_type_srch');

$MSQS_QL->set_and_get('product_um_srch');
$product_um_srch = $MSQS_QL->get_session_val('product_um_srch');

$total_records = $MSQS_QL->count_woocommerce_product_list($product_map_search,false,$product_type_srch,$product_um_srch);

$offset = $MSQS_QL->get_offset($MSQS_QL->get_page_var(),$items_per_page);
$pagination_links = $MSQS_QL->get_paginate_links($total_records,$items_per_page);

$wc_product_list = $MSQS_QL->get_woocommerce_product_list($product_map_search,"$offset,$items_per_page",false,$product_type_srch,$product_um_srch);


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

$wc_p_types = wc_get_product_types();
?>
<?php require_once plugin_dir_path( __FILE__ ) . 'myworks-wc-qbo-sync-admin-map-nav.php' ?>

<style>
.map-product-responsive .myworks-wc-qbo-sync-table-responsive{overflow-x:auto!important;overflow-y:visible!important;}
.map-product-responsive .myworks-wc-qbo-sync-table-responsive .select2-container{width:100%!important;float:none!important;display:block!important;}
.map-product-responsive .myworks-wc-qbo-sync-table-responsive select{width:100%!important;float:none!important;}
.select2-container--open{min-width:230px!important;}
.select2-container--open .select2-dropdown{min-width:230px!important;}
</style>
<div class="container map-product-responsive">
	<div class="page_title"><h4><?php esc_html_e( 'Product Mappings', 'mw_wc_qbo_sync' );?></h4></div>
	<div class="mw_wc_filter">
	 <span class="search_text">Search</span>
	  &nbsp;
	  <input type="text" id="product_map_search" placeholder="NAME / SKU / ID" value="<?php echo esc_attr($product_map_search);?>">
	  &nbsp;
									  
	  <span class="search_text">Product Type</span>
	  &nbsp;
	  <select id="product_type_srch" style="width:200px !important;">
		<option value="">All but parent variable products</option>
		<option value="all"<?php if($product_type_srch == 'all'){echo ' selected';}?>>All</option>
		<?php echo $MSQS_QL->only_option($product_type_srch,$wc_p_types); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	  </select>
	  &nbsp;
		
	 <span>
		 <select title="Mapped/UnMapped" style="width:80px;" name="product_um_srch" id="product_um_srch">
			<?php if(empty($product_um_srch)):?>
			<option value="">All</option>
			<?php endif;?>
			<?php echo $MSQS_QL->only_option($product_um_srch,array('only_um'=>'Only Unmapped','only_m'=>'Only Mapped')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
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
				<?php if(is_array($wc_product_list) && count($wc_product_list)):?>
				<form method="POST" class="col s12 m12 l12" action="<?php echo esc_url($page_url);?>">
					<div class="row">
						<div class="col s12 m12 l12">
							<div class="myworks-wc-qbo-sync-table-responsive" style="overflow-x:auto;overflow-y:visible;">
								<table class="mw-qbo-sync-settings-table menu-blue-bg menu-bg-a new-table" width="100%" style="table-layout:fixed;min-width:700px;">
									<thead>
										<tr>
											<th width="4%">&nbsp; ID</th>
											<th width="26%">
												WooCommerce Product
											</th>
											<th width="8%">
												SKU
											</th>
											<th width="7%">Type</th>
											<th width="<?php
												if(!empty($qbo_class_options_value)){
													echo '20%';
												} else {
													echo '30%';
												}
											?>">
												QuickBooks Product
											</th>
											<?php if(!empty($qbo_class_options_value)){ ?>
											<th width="18%">
												QuickBooks Class
											</th>
											<?php } ?>
											<?php if(!empty($qbo_dimension_options_value)){ ?>
											<th width="<?php echo !empty($qbo_class_options_value)?'17%':'25%' ?>">
												QuickBooks Dimension
											</th>
											<?php } ?>
											</tr>
										</tr>
									</thead>
									<?php foreach($wc_product_list as $p_val):?>
									<tr>
										<td><?php echo esc_html($p_val['ID'] ?? '')?></td>
										<td style="max-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
										<b><a href="<?php echo esc_url(admin_url('post.php?action=edit&post=').$p_val['ID']) ?>" target="_blank" title="<?php echo esc_attr($p_val['name']); ?>"><?php esc_html_e( $p_val['name'], 'mw_wc_qbo_sync' );?></b>
										</a>
										</td>
										<td style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo esc_html($p_val['sku'] ?? '')?></td>
										<td style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?php echo esc_html($p_val['wc_product_type'] ?? '');?></td>
										<td style="overflow:visible;">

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
													$selected_options_script.='jQuery(\'#map_product_'.$p_val['ID'].'\').val(\''.(int) $p_val['quickbook_product_id'].'\');';												
												}
											}																		
											?>
											
											<select class="mw_wc_qbo_sync_select2 <?php echo esc_attr($dd_ext_class);?>" name="map_product_<?php echo esc_attr($p_val['ID'])?>" id="map_product_<?php echo esc_attr($p_val['ID'])?>" style="width:100%;float:none;">
												<?php echo wp_kses($dd_options, array('option' => array('value' => array(), 'selected' => array()))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</select>
											
										</td>
										<?php if(!empty($qbo_class_options_value)){ ?>
										<td>
											<select class="mw_wc_qbo_sync_select2" name="class_map_product_<?php echo esc_attr($p_val['ID'])?>" id="class_map_product_<?php echo esc_attr($p_val['ID'])?>" style="width:100%;float:none;">
												<?php echo wp_kses($qbo_class_options, array('option' => array('value' => array(), 'selected' => array()), 'optgroup' => array('label' => array()))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</select>
											<?php 
											if(!empty($p_val['class_id'])){
												$selected_options_script.='jQuery(\'#class_map_product_'.$p_val['ID'].'\').val(\''.$p_val['class_id'].'\');';
											}
											?>	
										</td>
										<?php } ?>
										<?php if(!empty($qbo_dimension_options_value)){ ?>
										<td>
											<select multiple="multiple" class="mw_wc_qbo_sync_select2" name="dimension_map_product_<?php echo esc_attr($p_val['ID'])?>[]" id="dimension_map_product_<?php echo esc_attr($p_val['ID'])?>" style="width:100%;float:none;">
												<?php echo wp_kses($qbo_dimension_options, array('option' => array('value' => array(), 'selected' => array()), 'optgroup' => array('label' => array()))); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</select>
											<?php
											if(!empty($p_val['dimension_id'])){
												$_dim_vals_json = wp_json_encode(array_values(array_filter(array_map('trim', explode(',', $p_val['dimension_id'])))));
												$selected_options_script.='jQuery(\'#dimension_map_product_'.$p_val['ID'].'\').val('.$_dim_vals_json.').trigger(\'change\');';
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
						<?php wp_nonce_field( 'myworks_wc_qbo_sync_map_wc_qbo_product', 'map_wc_qbo_product' ); ?>
						<?php // Tell the save handler which conditional columns were on this form. Refs #419 ?>
						<?php if(!empty($qbo_class_options_value)){ ?><input type="hidden" name="mw_map_has_class_col" value="1" /><?php } ?>
						<?php if(!empty($qbo_dimension_options_value)){ ?><input type="hidden" name="mw_map_has_dimension_col" value="1" /><?php } ?>
						<div class="input-field col s12 m6 l4">
							<button class="waves-effect waves-light btn save-btn mw-qbo-sync-green">Save</button>
						</div>
					</div>
				</form>
				
				<br />
				<div class="col col-m" style="display: none;">
				<h5><?php esc_html_e( 'Clear All Products Mappings', 'mw_wc_qbo_sync' );?></h5>
				<?php wp_nonce_field( 'myworks_wc_qbo_sync_clear_all_mappings_products', 'clear_all_mappings_products' ); ?>
				<button id="mwqs_capm_btn"><?php esc_html_e( 'Clear Mappings', 'mw_wc_qbo_sync' );?></button>
				&nbsp;
				<span id="mwqs_capm_msg"></span>
				</div>
				
				<?php else:?>
				
				<h4 class="mw_mlp_ndf">
					<?php esc_html_e( 'No available products to display.', 'mw_wc_qbo_sync' );?>
				</h4>
				<?php endif;?>
			</div>
		</div>
	</div>
</div>

<script type="text/javascript">
	function search_item(){		
		var product_map_search = jQuery('#product_map_search').val();
		product_map_search = jQuery.trim(product_map_search);
		
		var product_type_srch = jQuery('#product_type_srch').val();
		product_type_srch = jQuery.trim(product_type_srch);
		
		var product_um_srch = jQuery('#product_um_srch').val();
		product_um_srch = jQuery.trim(product_um_srch);
		
		if(product_map_search!='' || product_type_srch!='' || product_um_srch!=''){			
			window.location = '<?php echo esc_url_raw($page_url);?>&product_map_search='+product_map_search+'&product_type_srch='+product_type_srch+'&product_um_srch='+product_um_srch;
		}else{
			alert('<?php echo esc_js($MWQS_OF->get_mpp_bs_msg(esc_url($page_url)));?>');
		}
	}
	
	function reset_item(){		
		window.location = '<?php echo esc_url_raw($page_url);?>&product_map_search=&product_type_srch=&product_um_srch=';
	}
	<?php if($selected_options_script!=''):?>
	jQuery(document).ready(function(){
		<?php echo $selected_options_script; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	});
	<?php endif;?>
	
	jQuery(document).ready(function($){
		$('#mwqs_automap_products_wf_qf').click(function(){
			var pam_wf = $('#pam_wf').val().trim();
			var pam_qf = $('#pam_qf').val().trim();
			
			var mo_um = '';
			if($('#pam_moum_chk').is(':checked')){
				mo_um = 'true';
			}
			
			if(pam_wf!='' && pam_qf!=''){
				$('#pam_wqf_e_msg').html('');
				if(confirm('<?php echo esc_html__('This will override any previous product mappings, scan your WooCommerce and QuickBooks Online products by selected fields to automatically match them for you.', 'mw_wc_qbo_sync')?>')){
					var data = {
						"action": 'mw_wc_qbo_sync_automap_products_wf_qf',
						"automap_products_wf_qf": jQuery('#automap_products_wf_qf').val(),
						"pam_wf": pam_wf,
						"pam_qf": pam_qf,
						"mo_um": mo_um,
					};
					
					var loading_msg = 'Loading...';
					jQuery('#mwqs_automap_products_msg').html(loading_msg);
					
					jQuery.ajax({
					   type: "POST",
					   url: ajaxurl,
					   data: data,
					   cache:  false ,
					   //datatype: "json",
					   success: function(result){
						   if(result!=0 && result!=''){							
							jQuery('#mwqs_automap_products_msg').html(result);							
							window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
						   }else{
							 jQuery('#mwqs_automap_products_msg').html('Automap was timed out and could not fully complete. Please try again');					
						   }				  
					   },
					   error: function(result) {							
							jQuery('#mwqs_automap_products_msg').html('Automap was timed out and could not fully complete. Please try again');
					   }
					});
					
				}
			}else{				
				$('#pam_wqf_e_msg').html('Please select automap fields.');
			}
		});
		
		<?php // Intentionally hidden. Was `if($js_section=false)` - an assignment, not a comparison, so it
		// always evaluated false and PHPCS flagged Generic.CodeAnalysis.AssignmentInCondition.
		// Kept as an explicit `false` so the markup stays available to re-enable rather than
		// being deleted. Refs #419 ?>
		<?php if(false):?>
		$('#mwqs_automap_products').click(function(){
			if(confirm('<?php echo esc_html__('This will override any previous product mappings, scan your WooCommerce and QuickBooks Online products by SKU to automatically match them for you.', 'mw_wc_qbo_sync')?>')){
				jQuery('#mwqs_automap_products_msg').html('');
				jQuery('#mwqs_automap_products_msg_by_name').html('');
				var data = {
					"action": 'mw_wc_qbo_sync_automap_products',
					"automap_products": jQuery('#automap_products').val(),
				};
				var loading_msg = 'Loading...';
				jQuery('#mwqs_automap_products_msg').html(loading_msg);
				jQuery.ajax({
				   type: "POST",
				   url: ajaxurl,
				   data: data,
				   cache:  false ,
				   //datatype: "json",
				   success: function(result){
					   if(result!=0 && result!=''){
						//alert(result);
						//jQuery('#mwqs_automap_products_msg').html('Success');
						jQuery('#mwqs_automap_products_msg').html(result);
						//alert('Success!');
						//location.reload();
						window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
					   }else{
						 jQuery('#mwqs_automap_products_msg').html('Error!');
						 //alert('Error!');			 
					   }				  
				   },
				   error: function(result) {  
						//alert('Error!');
						jQuery('#mwqs_automap_products_msg').html('Error!');
				   }
				});
			}
		});
		
		$('#mwqs_automap_products_by_name').click(function(){
			if(confirm('<?php echo esc_html__('This will override any previous product mappings, scan your WooCommerce and QuickBooks Online products by name to automatically match them for you.', 'mw_wc_qbo_sync')?>')){
				jQuery('#mwqs_automap_products_msg_by_name').html('');
				jQuery('#mwqs_automap_products_msg').html('');
				var data = {
					"action": 'mw_wc_qbo_sync_automap_products_by_name',
					"automap_products_by_name": jQuery('#automap_products_by_name').val(),
				};
				var loading_msg = 'Loading...';
				jQuery('#mwqs_automap_products_msg_by_name').html(loading_msg);
				jQuery.ajax({
				   type: "POST",
				   url: ajaxurl,
				   data: data,
				   cache:  false ,
				   //datatype: "json",
				   success: function(result){
					   if(result!=0 && result!=''){
						//alert(result);
						//jQuery('#mwqs_automap_products_msg_by_name').html('Success');
						jQuery('#mwqs_automap_products_msg_by_name').html(result);
						//alert('Success!');
						//location.reload();
						window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
					   }else{
						 jQuery('#mwqs_automap_products_msg_by_name').html('Error!');
						 //alert('Error!');			 
					   }				  
				   },
				   error: function(result) {  
						//alert('Error!');
						jQuery('#mwqs_automap_products_msg_by_name').html('Error!');
				   }
				});
			}
		});
		
		<?php endif;?>
		
		$('#mwqs_capm_btn').click(function(){
			if(confirm('<?php echo esc_html__('Are you sure, you want to clear all product mappings?','mw_wc_qbo_sync')?>')){
				var loading_msg = 'Loading...';
				jQuery('#mwqs_capm_msg').html(loading_msg);
				var data = {
					"action": 'mw_wc_qbo_sync_clear_all_mappings_products',
					"clear_all_mappings_products": jQuery('#clear_all_mappings_products').val(),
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
						 jQuery('#mwqs_capm_msg').html('Success!');
						 window.location='<?php echo esc_url_raw(admin_url($page_url))?>';
					   }else{
						 //alert('Error!');
						jQuery('#mwqs_capm_msg').html('Error!');
					   }				  
				   },
				   error: function(result) {  
						//alert('Error!');
						jQuery('#mwqs_capm_msg').html('Error!');
				   }
				});
			}
		});
		
	});
 </script>
 <?php echo $MWQS_OF->get_select2_js('.mw_wc_qbo_sync_select2','qbo_product'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already sanitized in get_select2_js function ?>