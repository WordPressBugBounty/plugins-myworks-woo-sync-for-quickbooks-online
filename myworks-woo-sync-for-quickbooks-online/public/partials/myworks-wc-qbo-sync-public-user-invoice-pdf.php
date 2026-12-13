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

if ( ! defined( 'WPINC' ) ) {
	die;
}

global $MWQS_OF;
global $MSQS_QL;

# Normalise before casting. A repeated parameter (?id[]=1&id[]=2) arrives as an array,
# and (int) on an array yields 1 with a warning - a bogus non-zero id rather than a
# rejected request. The authorization below would refuse it either way, but the input
# should not reach the cast unvalidated. Kept as (int) rather than absint(): absint would
# turn a negative id into a positive one, where (int) leaves it negative and the > 0
# checks below reject it, so scalar handling stays exactly as it was. Refs #419
$qbo_inv_id = ( isset( $_GET['id'] ) && is_scalar( $_GET['id'] ) ) ? (int) wp_unslash( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int, which is the sanitisation; see the note above
$order_id   = ( isset( $_GET['order_id'] ) && is_scalar( $_GET['order_id'] ) ) ? (int) wp_unslash( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int, which is the sanitisation; see the note above

$type = (isset($_GET['type']) && (wp_unslash($_GET['type']) == 'SalesReceipt' || wp_unslash($_GET['type']) == 'CreditMemo')) ? sanitize_text_field(trim(wp_unslash($_GET['type']))) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

if($qbo_inv_id > 0 && $order_id > 0){
	# This endpoint is public. $order_id used to be read and never used, and the
	# QuickBooks customer was taken from the requested document itself, so any visitor
	# could walk `id` and pull every invoice, sales receipt and credit memo in the
	# connected company file. Requests must now prove they are entitled to this order,
	# and the requested document must be the one that order actually synced to. Refs #419
	$order = wc_get_order($order_id);
	$authorized = false;

	if(!$order){
		status_header(404);
		echo 'Error: Invoice not found.';
		return;
	}

	if(current_user_can('manage_woocommerce')){
		# Store managers reach this from the order screen's PDF button.
		$authorized = true;
	}else{
		$order_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$customer_id = (int) $order->get_customer_id();

		if($order_key !== '' && hash_equals((string) $order->get_order_key(),$order_key)){
			# Guest orders: the order key is the shared secret, as it is for the
			# order-received page and WooCommerce's own emailed links.
			$authorized = true;
		}elseif(is_user_logged_in() && $customer_id > 0 && $customer_id === (int) get_current_user_id()){
			$authorized = true;
		}
	}

	# The global $MSQS_QL is constructed with $queue_conn = false, and the constructor skips
	# connecting altogether while "pause QuickBooks connection" is on. The binding check below
	# falls back to a QuickBooks lookup whenever the order carries no locally recorded id, and
	# that fallback refuses outright when handed a disconnected object - 403'ing a legitimate
	# order. Re-instantiate before the check rather than after it, as every other partial does.
	# Gated on $authorized so a request that already failed the key/ownership test above is
	# refused without opening a QuickBooks connection for it. Refs #433
	if($authorized && $MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
		$MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);
	}

	# The document must belong to the order on every path, managers included. This check
	# used to sit inside the else branch, which meant a manage_woocommerce request could
	# still pull any document by id - authorisation and correctness of the reference are
	# separate concerns, and only the first is about who is asking. Refs #419
	if($authorized && !$MSQS_QL->order_owns_qbo_document($order_id,$qbo_inv_id,$type)){
		$authorized = false;
	}

	if(!$authorized){
		status_header(403);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
		error_log('MyWorks PDF Error: Order ' . $order->get_order_number() . ' (id ' . $order_id . ') not authorized for document ' . $qbo_inv_id . ' (entity ' . ('' === $type ? 'Invoice' : $type) . ')');
		echo 'Error: You are not authorized to view this document.';
		return;
	}

	// Get the QB customer ID directly from the synced invoice in QuickBooks.
	$qb_customer_id = $MSQS_QL->get_customer_ref_from_invoice($qbo_inv_id, $type);
	if($qb_customer_id > 0){
		$MSQS_QL->get_qb_customer_invoice_pdf($qb_customer_id,$qbo_inv_id,$type);
	}else{
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
	error_log('MyWorks PDF Error: QB Customer ID not found in QBO for Invoice ID ' . $qbo_inv_id);
		echo 'Error: Invoice not found in QuickBooks.';
	}
}elseif($qbo_inv_id > 0 && is_user_logged_in()){
	// Customer account area — requires logged-in user with QB customer mapping.
	global $wpdb;
	$wc_user_id = (int) get_current_user_id();
	$qb_customer_id = (int) $MSQS_QL->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_customer_pairs','qbo_customerid','wc_customerid',$wc_user_id);
	if($qb_customer_id > 0){
		if($MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
			$MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);
		}
		$MSQS_QL->get_qb_customer_invoice_pdf($qb_customer_id,$qbo_inv_id,$type);
	}else{
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
		error_log('MyWorks PDF Error: QB Customer ID not found for WC User ID ' . $wc_user_id . ' and Invoice ID ' . $qbo_inv_id);
		echo 'Error: QuickBooks customer mapping not found.';
	}
}else{
	if($qbo_inv_id == 0){
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
		error_log('MyWorks PDF Error: Invalid or missing invoice ID');
		echo 'Error: Invalid or missing invoice ID.';
	}elseif(!is_user_logged_in()){
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
		error_log('MyWorks PDF Error: User not logged in');
		echo 'Error: You must be logged in to view this PDF.';
	}
}