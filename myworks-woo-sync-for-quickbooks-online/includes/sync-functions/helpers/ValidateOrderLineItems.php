<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SyncErrorCodes.php';

/**
 * Helper for order line-item validation, error messages, and sync-error analytics.
 *
 * Two root causes account for most "mapped items not found" tickets:
 *   A. A mapped QBO item was deleted/merged inside QuickBooks (stale ID).
 *   B. A WC product was never mapped and no Default for Unmatched Products is set.
 *
 * The stale-refresh logic (Case A) lives in qbo-lib's attempt_stale_item_refresh().
 * This class owns the descriptive error string and the analytics events.
 */
class MyWorks_WC_QBO_Sync_Validate_Order_Line_Items {

	/**
	 * Build the user-facing error message shown in the sync log.
	 *
	 * @param int|string $order_id    WC order ID or order number.
	 * @param array      $failed_items Each entry: [ 'name' => string, 'sku' => string, 'reason' => string ]
	 * @return string
	 */
	public static function build_error_message( $order_id, $failed_items = array() ) {
		$reason_code    = self::get_reason_code( $failed_items );
		$reason_message = MyWorks_WC_QBO_Sync_Error_Codes::get( $reason_code, 'message' );
		$fix_text       = MyWorks_WC_QBO_Sync_Error_Codes::get( $reason_code, 'fix' );
		$help_url       = MyWorks_WC_QBO_Sync_Error_Codes::get( $reason_code, 'help_url' );

		$msg = sprintf( "Order #%s couldn't sync. %s", esc_html( $order_id ), $reason_message );

		if ( ! empty( $failed_items ) ) {
			$labels = array();
			foreach ( $failed_items as $item ) {
				$label = ! empty( $item['name'] ) ? wp_strip_all_tags( $item['name'] ) : 'Unknown product';
				if ( ! empty( $item['sku'] ) ) {
					$label .= ' (SKU: ' . esc_html( $item['sku'] ) . ')';
				}
				$labels[] = $label;
			}
			$msg .= '<br><br>Items not mapped: ' . implode( ', ', $labels ) . '.';
		}

		$msg .= '<br><br>' . $fix_text;

		if ( ! empty( $help_url ) ) {
			$msg .= ' <a href="' . esc_url( $help_url ) . '" target="_blank">Learn more</a>.';
		}

		return $msg;
	}

	/**
	 * Return a reason code that summarises why all items failed (for analytics bucketing).
	 *
	 * @param array $failed_items
	 * @return string  'stale_deleted_no_default' | 'unmapped_no_default' | 'mixed' | 'unknown'
	 */
	public static function get_reason_code( $failed_items ) {
		if ( empty( $failed_items ) ) {
			return 'unknown';
		}

		$reasons = array_unique( array_column( $failed_items, 'reason' ) );

		if ( count( $reasons ) === 1 ) {
			return $reasons[0];
		}

		return 'mixed';
	}

	/**
	 * Emit a structured sync-error event to Mixpanel and Intercom.
	 *
	 * @param int|string $order_id
	 * @param array      $failed_items
	 * @param string     $reason_code
	 */
	public static function emit_error_event( $order_id, $failed_items = array(), $reason_code = 'unknown' ) {
		// snake_case keys per the cross-product Mixpanel convention; this same
		// array also feeds the Intercom event below, so its metadata keys change too.
		$properties = array(
			'order_id'          => $order_id,
			'reason_code'       => $reason_code,
			'failed_item_count' => count( $failed_items ),
			'failed_item_names' => implode( ', ', array_column( $failed_items, 'name' ) ),
		);

		if ( class_exists( 'MyWorks_WC_QBO_Sync_Mixpanel_Integration' ) ) {
			MyWorks_WC_QBO_Sync_Mixpanel_Integration::track_event( 'Sync: Order Line Item Error', $properties );
		}

		if ( class_exists( 'MyWorks_WC_QBO_Sync_Intercom_Integration' ) ) {
			MyWorks_WC_QBO_Sync_Intercom_Integration::track_event( 'Sync: Order Line Item Error', $properties );
		}
	}
}
