<?php
if ( ! defined( 'ABSPATH' ) )
exit;

global $MWQS_OF;
global $MSQS_QL;
global $wpdb;

$page_url   = 'admin.php?page=myworks-wc-qbo-map&tab=rules';
$rules_tbl  = $wpdb->prefix . 'mw_wc_qbo_sync_line_item_rules_map';

$is_ies_company       = $MSQS_QL->is_ies_company();
$track_departments    = (bool) $MSQS_QL->get_qbo_company_setting('TrackDepartments');
// Per Peter (2026-04-24): IES does not have Classes — hide the Class column on IES and
// surface the Custom Dimensions column instead (parallel to Map → Product/Variation).
$show_class_col       = !$is_ies_company;
$show_loc_col         = $track_departments;
$show_dim_col         = $is_ies_company;

if ($is_ies_company && empty(get_option('mw_wc_qbo_sync_app_data_ies_dimensions'))) {
	update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched', '', false);
}

if($show_class_col && $MSQS_QL->use_new_qbo_local_data('class') && $MSQS_QL->get_option('mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched') != 'true'){
	$MSQS_QL->save_all_classes();
	update_option('mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched','true',false);
}

if ($show_dim_col) {
	if ($MSQS_QL->use_new_qbo_local_data('dimension') && get_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched') != 'true') {
		$MSQS_QL->save_all_dimensions();
		update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched', 'true', false);
	}
}

if ($track_departments) {
	if ($MSQS_QL->use_new_qbo_local_data('department') && get_option('mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched') != 'true') {
		$MSQS_QL->save_all_departments();
		update_option('mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched', 'true', false);
	}
}

$match_field_options = array(
	'line_item' => __('Line Item', 'mw_wc_qbo_sync'),
	'discount'  => __('Discount/Coupon', 'mw_wc_qbo_sync'),
	'shipping'  => __('Shipping', 'mw_wc_qbo_sync'),
	'fee'       => __('Fee Line Item', 'mw_wc_qbo_sync'),
);
$allowed_match_fields = array_keys($match_field_options);

if ( ! empty($_POST) && check_admin_referer('myworks_wc_qbo_sync_map_wc_qbo_rules', 'map_wc_qbo_rules') ) {
	# A nonce proves intent, not authorization, and every page of this plugin is
	# registered with the 'read' capability - so any logged-in user can reach this
	# form. Require the WooCommerce capability before mutating anything. Refs #414
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to change these rules.', 'mw_wc_qbo_sync' ), '', array( 'response' => 403 ) );
	}


	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_ids          = isset($_POST['rule_id'])         ? (array) wp_unslash( $_POST['rule_id'] )         : array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_match_fields = isset($_POST['rule_match_field'])? (array) wp_unslash( $_POST['rule_match_field'] ): array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_match_values = isset($_POST['rule_match_value'])? (array) wp_unslash( $_POST['rule_match_value'] ): array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_products     = isset($_POST['rule_product'])    ? (array) wp_unslash( $_POST['rule_product'] )    : array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_classes      = isset($_POST['rule_class'])      ? (array) wp_unslash( $_POST['rule_class'] )      : array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_locations    = isset($_POST['rule_location'])   ? (array) wp_unslash( $_POST['rule_location'] )   : array();
	// Dimension is a multi-select per row, submitted via a parallel-array hidden input
	// that JS keeps in sync with the visible Select2 (comma-joined def_id:val_id pairs).
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_dimensions   = isset($_POST['rule_dimension'])  ? (array) wp_unslash( $_POST['rule_dimension'] )  : array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
	$posted_enabled      = isset($_POST['rule_enabled'])    ? (array) wp_unslash( $_POST['rule_enabled'] )    : array();

	$rows = array();
	$row_count = max(
		count($posted_match_fields),
		count($posted_match_values),
		count($posted_products),
		count($posted_classes),
		count($posted_locations),
		count($posted_dimensions)
	);

	# Stored mappings for rules that already exist. A hidden column posts nothing, so
	# without these a rule whose only mapping lives in a hidden column would look empty,
	# fail the $has_mapping test, never reach $incoming_ids and be deleted. Refs #419
	$stored_rule_map = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name
	$stored_rule_rows = $wpdb->get_results("SELECT `id`, `class_id`, `location_id`, `dimension_ids` FROM `{$rules_tbl}`", ARRAY_A);
	if (is_array($stored_rule_rows)) {
		foreach ($stored_rule_rows as $stored_rule_row) {
			$stored_rule_map[(int) $stored_rule_row['id']] = $stored_rule_row;
		}
	}

	for ($i = 0; $i < $row_count; $i++) {
		$match_field = isset($posted_match_fields[$i]) ? sanitize_text_field($posted_match_fields[$i]) : '';
		$match_value = isset($posted_match_values[$i]) ? sanitize_text_field($posted_match_values[$i]) : '';
		$qbo_product = isset($posted_products[$i])     ? (int) $posted_products[$i]                  : 0;
		$class_id    = isset($posted_classes[$i])      ? sanitize_text_field($posted_classes[$i])    : '';
		$location_id = isset($posted_locations[$i])    ? sanitize_text_field($posted_locations[$i])  : '';
		$dim_raw      = isset($posted_dimensions[$i]) ? (string) $posted_dimensions[$i] : '';
		$dim_vals     = array_filter(array_map('trim', array_map('sanitize_text_field', explode(',', $dim_raw))));
		$dimension_ids = implode(',', $dim_vals);
		$id          = isset($posted_ids[$i])          ? (int) $posted_ids[$i]                       : 0;
		$enabled     = isset($posted_enabled[$i]) && $posted_enabled[$i] === '1' ? 1 : 0;

		if ( ! in_array($match_field, $allowed_match_fields, true) ) {
			continue;
		}

		# For a column this screen did not render, fall back to what is already stored:
		# the rule still maps something, it just was not on the form. Refs #419
		$stored_rule  = ($id > 0 && isset($stored_rule_map[$id])) ? $stored_rule_map[$id] : array();
		$eff_class    = $show_class_col ? $class_id      : (isset($stored_rule['class_id'])      ? (string) $stored_rule['class_id']      : '');
		$eff_location = $show_loc_col   ? $location_id   : (isset($stored_rule['location_id'])   ? (string) $stored_rule['location_id']   : '');
		$eff_dimension= $show_dim_col   ? $dimension_ids : (isset($stored_rule['dimension_ids']) ? (string) $stored_rule['dimension_ids'] : '');

		$has_mapping = ($qbo_product > 0) || ($eff_class !== '') || ($eff_location !== '') || ($eff_dimension !== '');
		if ( $match_value === '' || ! $has_mapping ) {
			continue;
		}

		$rows[] = array(
			'id'             => $id,
			'match_field'    => $match_field,
			'match_value'    => $match_value,
			'qbo_product_id' => $qbo_product,
			'class_id'       => $class_id,
			'location_id'    => $location_id,
			'dimension_ids'  => $dimension_ids,
			'enabled'        => $enabled,
		);
	}

	$group_order = array('line_item' => 0, 'discount' => 1, 'shipping' => 2, 'fee' => 3);
	usort($rows, function ($a, $b) use ($group_order) {
		$ga = isset($group_order[$a['match_field']]) ? $group_order[$a['match_field']] : 99;
		$gb = isset($group_order[$b['match_field']]) ? $group_order[$b['match_field']] : 99;
		return ($ga === $gb) ? 0 : ($ga < $gb ? -1 : 1);
	});

	$incoming_ids = array();
	foreach ($rows as $r) {
		if ($r['id'] > 0) {
			$incoming_ids[] = (int) $r['id'];
		}
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
	$existing_ids = $wpdb->get_col("SELECT `id` FROM `{$rules_tbl}`");
	$existing_ids = is_array($existing_ids) ? array_map('intval', $existing_ids) : array();
	$ids_to_delete = array_diff($existing_ids, $incoming_ids);

	if ( ! empty($ids_to_delete) ) {
		$ids_to_delete = array_map('intval', $ids_to_delete);
		$placeholders = implode(',', array_fill(0, count($ids_to_delete), '%d'));
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholder list is built by array_fill, not from input; values go through prepare()
		$wpdb->query( $wpdb->prepare("DELETE FROM `{$rules_tbl}` WHERE `id` IN ($placeholders)", $ids_to_delete) );
	}

	$now = current_time('mysql');
	$sort_order_per_group = array();
	foreach ($rows as $r) {
		$mf = $r['match_field'];
		$sort_order_per_group[$mf] = isset($sort_order_per_group[$mf]) ? $sort_order_per_group[$mf] + 1 : 1;

		# Only write the columns this screen actually rendered. Class, Location and
		# Dimension are conditional, and writing them unconditionally overwrote a stored
		# mapping with '' whenever the column was hidden. $formats is built alongside $data
		# so the two stay positionally aligned. Refs #419
		$data = array(
			'match_field'    => $r['match_field'],
			'match_value'    => $r['match_value'],
			'qbo_product_id' => $r['qbo_product_id'],
		);
		$formats = array('%s','%s','%d');

		if ($show_class_col) {
			$data['class_id'] = $r['class_id'];
			$formats[] = '%s';
		}
		if ($show_loc_col) {
			$data['location_id'] = $r['location_id'];
			$formats[] = '%s';
		}
		if ($show_dim_col) {
			$data['dimension_ids'] = $r['dimension_ids'];
			$formats[] = '%s';
		}

		$data['sort_order'] = $sort_order_per_group[$mf];
		$formats[] = '%d';
		$data['enabled']    = $r['enabled'];
		$formats[] = '%d';
		$data['updated_at'] = $now;
		$formats[] = '%s';

		if ($r['id'] > 0) {
			$wpdb->update($rules_tbl, $data, array('id' => $r['id']), $formats, array('%d'));
		} else {
			$data['created_at'] = $now;
			$formats[] = '%s';
			$wpdb->insert($rules_tbl, $data, $formats);
		}
	}

	if ( class_exists('MyWorks_WC_QBO_Sync_Mixpanel_Integration') ) {
		MyWorks_WC_QBO_Sync_Mixpanel_Integration::track_event('Map: Saved', array('map_type' => 'rules'));
	}

	$MSQS_QL->set_session_val('map_page_update_message', __('Rules saved successfully.', 'mw_wc_qbo_sync'));
	$MSQS_QL->redirect($page_url);
}

$existing_rules = $wpdb->get_results(
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation, not user input; values are prepared
	"SELECT * FROM `{$rules_tbl}`
	 ORDER BY FIELD(`match_field`, 'line_item','discount','shipping','fee'), `sort_order` ASC, `id` ASC",
	ARRAY_A
);
if ( ! is_array($existing_rules) ) {
	$existing_rules = array();
}

$qbo_product_options = '<option value=""></option>' . $MSQS_QL->get_product_dropdown_list();
$qbo_class_options   = $show_class_col ? ('<option value=""></option>' . $MSQS_QL->get_class_dropdown_list()) : '';
$qbo_loc_options     = $show_loc_col   ? ('<option value=""></option>' . (string) $MSQS_QL->get_department_dropdown_list()) : '';
$qbo_dim_options     = $show_dim_col   ? (string) $MSQS_QL->get_ies_dimension_dropdown_options() : '';

$_extra_cols = (int) $show_class_col + (int) $show_loc_col + (int) $show_dim_col;
if ($_extra_cols === 2) {
	$qb_col_w = '18%';
} elseif ($_extra_cols === 1) {
	$qb_col_w = '28%';
} elseif ($_extra_cols === 0) {
	$qb_col_w = '56%';
} else { // 3 extra cols (e.g. IES with TrackDepartments → Class hidden, Dim + Loc shown)
	$qb_col_w = '14%';
}

wp_enqueue_script('jquery-ui-sortable');

require_once plugin_dir_path( __FILE__ ) . 'myworks-wc-qbo-sync-admin-map-nav.php';
?>

<div class="container map-rules-outer">
	<div class="page_title"><h4><?php esc_html_e('Rules', 'mw_wc_qbo_sync'); ?></h4></div>

	<div class="card">
		<div class="card-content">
			<p class="mw-rules-desc">
				<?php esc_html_e('Map WooCommerce order lines to QuickBooks items using case-insensitive "contains" rules. Rules are checked after Product/Variation and Coupon/Shipping mappings, in the order shown below. First match wins per match-field group.', 'mw_wc_qbo_sync'); ?>
			</p>

			<form method="POST" action="<?php echo esc_url($page_url); ?>">
				<?php wp_nonce_field('myworks_wc_qbo_sync_map_wc_qbo_rules', 'map_wc_qbo_rules'); ?>

				<div class="myworks-wc-qbo-sync-table-responsive">
					<table class="mw-qbo-sync-settings-table menu-blue-bg mw-rules-table" width="100%">
						<thead>
							<tr>
								<th width="3%">&nbsp;</th>
								<th width="4%">&nbsp;</th>
								<th width="14%"><?php esc_html_e('WooCommerce Order Line', 'mw_wc_qbo_sync'); ?></th>
								<th width="16%"><?php esc_html_e('If it contains', 'mw_wc_qbo_sync'); ?></th>
								<th width="<?php echo esc_attr($qb_col_w); ?>"><?php esc_html_e('QuickBooks Product', 'mw_wc_qbo_sync'); ?></th>
								<?php if ($show_class_col): ?>
								<th width="<?php echo esc_attr($qb_col_w); ?>"><?php esc_html_e('QuickBooks Class', 'mw_wc_qbo_sync'); ?></th>
								<?php endif; ?>
								<?php if ($show_dim_col): ?>
								<th width="<?php echo esc_attr($qb_col_w); ?>"><?php esc_html_e('QuickBooks Dimension', 'mw_wc_qbo_sync'); ?></th>
								<?php endif; ?>
								<?php if ($show_loc_col): ?>
								<th width="<?php echo esc_attr($qb_col_w); ?>"><?php esc_html_e('QuickBooks Location', 'mw_wc_qbo_sync'); ?></th>
								<?php endif; ?>
								<th width="4%">&nbsp;</th>
							</tr>
						</thead>
						<tbody id="mw-rules-tbody">
							<?php if ( ! empty($existing_rules) ): ?>
								<?php foreach ($existing_rules as $rule):
									$rid = (int) $rule['id'];
									$mf  = (string) $rule['match_field'];
									$mv  = (string) $rule['match_value'];
									$pid = (int) $rule['qbo_product_id'];
									$cid = (string) $rule['class_id'];
									$lid = isset($rule['location_id']) ? (string) $rule['location_id'] : '';
									$did = isset($rule['dimension_ids']) ? (string) $rule['dimension_ids'] : '';
									$en  = (int) $rule['enabled'] === 1;
								?>
								<tr class="mw-rule-row">
									<td class="mw-rules-handle" title="<?php esc_attr_e('Drag to reorder', 'mw_wc_qbo_sync'); ?>">&#9776;</td>
									<td>
										<input type="hidden" name="rule_id[]" value="<?php echo esc_attr($rid); ?>" />
										<input type="hidden" name="rule_enabled[]" value="<?php echo $en ? '1' : '0'; ?>" class="mw-rule-enabled-input" />
										<input type="checkbox" class="mw-rule-enabled-toggle" <?php checked($en); ?> />
									</td>
									<td>
										<select name="rule_match_field[]" class="mw-rule-match-field">
											<?php foreach ($match_field_options as $val => $label): ?>
												<option value="<?php echo esc_attr($val); ?>" <?php selected($mf, $val); ?>><?php echo esc_html($label); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
									<td>
										<input type="text" name="rule_match_value[]" value="<?php echo esc_attr($mv); ?>" placeholder="<?php esc_attr_e('Contains&hellip;', 'mw_wc_qbo_sync'); ?>" />
									</td>
									<td>
										<select name="rule_product[]" class="mw_wc_qbo_sync_select2 mw-rule-product" data-selected="<?php echo esc_attr($pid); ?>">
											<?php echo wp_kses($qbo_product_options, array('option' => array('value' => array(), 'selected' => array()))); ?>
										</select>
									</td>
									<?php if ($show_class_col): ?>
									<td>
										<select name="rule_class[]" class="mw_wc_qbo_sync_select2 mw-rule-class" data-selected="<?php echo esc_attr($cid); ?>">
											<?php echo wp_kses($qbo_class_options, array('option' => array('value' => array(), 'selected' => array()))); ?>
										</select>
									</td>
									<?php endif; ?>
									<?php if ($show_dim_col): ?>
									<td>
										<select multiple="multiple" class="mw_wc_qbo_sync_select2 mw-rule-dimension" data-selected="<?php echo esc_attr($did); ?>">
											<?php
											if (!empty($qbo_dim_options)) {
												echo wp_kses($MSQS_QL->get_ies_dimension_dropdown_options($did), array('option' => array('value' => array(), 'selected' => array()), 'optgroup' => array('label' => array())));
											}
											?>
										</select>
										<input type="hidden" name="rule_dimension[]" class="mw-rule-dimension-input" value="<?php echo esc_attr($did); ?>" />
									</td>
									<?php endif; ?>
									<?php if ($show_loc_col): ?>
									<td>
										<select name="rule_location[]" class="mw_wc_qbo_sync_select2 mw-rule-location" data-selected="<?php echo esc_attr($lid); ?>">
											<?php echo wp_kses($qbo_loc_options, array('option' => array('value' => array(), 'selected' => array()))); ?>
										</select>
									</td>
									<?php endif; ?>
									<td>
										<a href="javascript:void(0)" class="mw-rule-delete" title="<?php esc_attr_e('Remove rule', 'mw_wc_qbo_sync'); ?>" style="color:#d33;font-weight:bold;text-decoration:none;">&times;</a>
									</td>
								</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>

				<div class="row" style="margin-top:10px;">
					<div class="col s12 m12 l12" style="text-align:center;">
						<button type="button" id="mw-rule-add" class="waves-effect waves-light btn save-btn" style="background-color:#03A9F3;"><?php esc_html_e('Add Rule', 'mw_wc_qbo_sync'); ?></button>
					</div>
				</div>

				<div class="row">
					<div class="input-field col s12 m6 l4">
						<button type="submit" class="waves-effect waves-light btn save-btn mw-qbo-sync-green"><?php esc_html_e('Save', 'mw_wc_qbo_sync'); ?></button>
					</div>
				</div>
			</form>
		</div>
	</div>
</div>

<template id="mw-rule-row-template">
	<tr class="mw-rule-row">
		<td class="mw-rules-handle" title="<?php esc_attr_e('Drag to reorder', 'mw_wc_qbo_sync'); ?>">&#9776;</td>
		<td>
			<input type="hidden" name="rule_id[]" value="0" />
			<input type="hidden" name="rule_enabled[]" value="1" class="mw-rule-enabled-input" />
			<input type="checkbox" class="mw-rule-enabled-toggle" checked />
		</td>
		<td>
			<select name="rule_match_field[]" class="mw-rule-match-field">
				<?php foreach ($match_field_options as $val => $label): ?>
					<option value="<?php echo esc_attr($val); ?>"><?php echo esc_html($label); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
		<td>
			<input type="text" name="rule_match_value[]" value="" placeholder="<?php esc_attr_e('Contains&hellip;', 'mw_wc_qbo_sync'); ?>" />
		</td>
		<td>
			<select name="rule_product[]" class="mw_wc_qbo_sync_select2_template mw-rule-product">
				<?php echo wp_kses($qbo_product_options, array('option' => array('value' => array(), 'selected' => array()))); ?>
			</select>
		</td>
		<?php if ($show_class_col): ?>
		<td>
			<select name="rule_class[]" class="mw_wc_qbo_sync_select2_template mw-rule-class">
				<?php echo wp_kses($qbo_class_options, array('option' => array('value' => array(), 'selected' => array()))); ?>
			</select>
		</td>
		<?php endif; ?>
		<?php if ($show_dim_col): ?>
		<td>
			<select multiple="multiple" class="mw_wc_qbo_sync_select2_template mw-rule-dimension">
				<?php
				if (!empty($qbo_dim_options)) {
					echo wp_kses($qbo_dim_options, array('option' => array('value' => array(), 'selected' => array()), 'optgroup' => array('label' => array())));
				}
				?>
			</select>
			<input type="hidden" name="rule_dimension[]" class="mw-rule-dimension-input" value="" />
		</td>
		<?php endif; ?>
		<?php if ($show_loc_col): ?>
		<td>
			<select name="rule_location[]" class="mw_wc_qbo_sync_select2_template mw-rule-location">
				<?php echo wp_kses($qbo_loc_options, array('option' => array('value' => array(), 'selected' => array()))); ?>
			</select>
		</td>
		<?php endif; ?>
		<td>
			<a href="javascript:void(0)" class="mw-rule-delete" title="<?php esc_attr_e('Remove rule', 'mw_wc_qbo_sync'); ?>" style="color:#d33;font-weight:bold;text-decoration:none;">&times;</a>
		</td>
	</tr>
</template>

<style>
.mw-rules-table { table-layout: fixed; }
.mw-rules-table th, .mw-rules-table td { word-break: break-word; vertical-align: middle; }
.mw-rules-table .mw-rules-handle { cursor: move; text-align: center; user-select: none; color: #888; }
.mw-rules-table tr.ui-sortable-helper { background: #f5faff; }
.mw-rules-table tr.ui-sortable-placeholder { visibility: visible !important; background: #fff8c5; height: 60px; }
.mw-rules-table input[type="text"] { width: 100%; box-sizing: border-box; }
/* Override global .mw-qbo-sync-settings-table select { width:300px !important; float:right !important; } */
.mw-rules-table select { width: 100% !important; float: none !important; }
.mw-rules-table .select2-container { width: 100% !important; max-width: 100% !important; }
.mw-rule-delete { font-size: 18px; cursor: pointer; }
</style>

<script type="text/javascript">
jQuery(document).ready(function($){
	var $tbody = $('#mw-rules-tbody');

	$tbody.find('select.mw-rule-product').each(function(){
		var $s = $(this);
		var sel = $s.attr('data-selected');
		if (sel) { $s.val(sel); }
	});
	$tbody.find('select.mw-rule-class').each(function(){
		var $s = $(this);
		var sel = $s.attr('data-selected');
		if (sel) { $s.val(sel); }
	});
	$tbody.find('select.mw-rule-location').each(function(){
		var $s = $(this);
		var sel = $s.attr('data-selected');
		if (sel) { $s.val(sel); }
	});

	// Dimension is a multi-select backed by a parallel-array hidden input. Pre-select from data-selected
	// (comma-joined combos) and mirror the multi-select's value into the hidden input on every change.
	function syncDimHiddenInput($select){
		var vals = $select.val() || [];
		$select.closest('td').find('input.mw-rule-dimension-input').val(vals.join(','));
	}
	$tbody.find('select.mw-rule-dimension').each(function(){
		var $s = $(this);
		var sel = $s.attr('data-selected');
		if (sel) {
			$s.val(sel.split(',').map(function(v){ return v.trim(); }).filter(Boolean)).trigger('change');
		}
	});
	$tbody.on('change', 'select.mw-rule-dimension', function(){
		syncDimHiddenInput($(this));
	});

	$tbody.sortable({
		handle: '.mw-rules-handle',
		axis: 'y',
		placeholder: 'ui-sortable-placeholder',
		forcePlaceholderSize: true,
		helper: function(e, tr){
			var $orig = $(tr);
			var $helper = tr.clone();
			$helper.children().each(function(i){
				$(this).width($orig.children().eq(i).width());
			});
			return $helper;
		}
	}).disableSelection();

	$tbody.on('change', '.mw-rule-enabled-toggle', function(){
		var $cb = $(this);
		$cb.closest('tr').find('.mw-rule-enabled-input').val($cb.is(':checked') ? '1' : '0');
	});

	$tbody.on('click', '.mw-rule-delete', function(){
		$(this).closest('tr').remove();
	});

	$('#mw-rule-add').on('click', function(){
		var tpl = document.getElementById('mw-rule-row-template');
		if (!tpl || !('content' in tpl)) { return; }
		var $clone = $(tpl.content.cloneNode(true));
		$clone.find('select.mw_wc_qbo_sync_select2_template')
			.removeClass('mw_wc_qbo_sync_select2_template')
			.addClass('mw_wc_qbo_sync_select2');
		$tbody.append($clone);
		var $newRow = $tbody.find('tr.mw-rule-row').last();
		if (typeof $.fn.select2 === 'function') {
			$newRow.find('select.mw_wc_qbo_sync_select2').select2({width: '100%'});
		}
	});
});
</script>
<?php echo $MWQS_OF->get_select2_js('.mw_wc_qbo_sync_select2'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
