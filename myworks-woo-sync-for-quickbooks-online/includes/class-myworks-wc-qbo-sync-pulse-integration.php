<?php
/**
 * Pulse Integration for MyWorks QuickBooks Online Plugin
 *
 * Centralized sync activity logging system
 *
 * @link       https://myworks.software
 * @since      1.3.2
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

/**
 * Pulse Integration Class
 *
 * Handles sending sync logs to the centralized Pulse API
 */
class MyWorks_WC_QBO_Sync_Pulse_Integration {

	/**
	 * Pulse API endpoint
	 */
	const PULSE_API_ENDPOINT = 'https://pulse.myworks.software/';

	# Cache window for the order average. The value only feeds telemetry, so an hours-old
	# number is fine, and this keeps the three integrations from each running the COUNT in
	# the same request. Refs orders_30d_avg
	const ORDERS_AVG_CACHE_KEY = 'mw_wc_qbo_sync_orders_30d_avg';
	const ORDERS_AVG_CACHE_TTL = 21600; // 6 hours

	/**
	 * Average number of WooCommerce orders per month.
	 *
	 * Counted as the last 90 days of orders divided by 3, per the agreed definition. The
	 * field is named orders_30d_avg because that is the agreed field name; the 90/3 window
	 * smooths out a single quiet or busy month, which a straight 30-day count would not.
	 *
	 * Storage-mode aware: HPOS keeps orders in {prefix}wc_orders with a prefixed status and
	 * date_created_gmt, legacy keeps them in wp_posts with post_date_gmt. The status
	 * exclusions follow the convention already used for HPOS order queries in
	 * class-myworks-wc-qbo-sync-qbo-lib.php - auto-draft, trash and draft are not orders -
	 * plus checkout-draft, which is an abandoned block checkout rather than a placed order
	 * and would otherwise inflate the average.
	 *
	 * @since 3.1.0
	 * @param bool $force Skip the cache and recount.
	 * @return float Orders per month, to two decimals. 0 when nothing can be counted.
	 */
	public static function get_orders_30d_avg( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::ORDERS_AVG_CACHE_KEY );
			if ( false !== $cached ) {
				return (float) $cached;
			}
		}

		$avg = 0.0;

		if ( function_exists( 'wc_get_order' ) ) {
			global $wpdb;

			# 90 days back from now, in UTC, to match the *_gmt columns being compared.
			$since = gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) );
			# Upper bound too: an order dated in the future - a hand-edited date, an import, or
			# a skewed server clock - is not an order placed in the last 90 days.
			$now = gmdate( 'Y-m-d H:i:s' );

			# Same idiom as MyWorks_WC_QBO_Sync_QBO_Lib::is_hpos_enabled().
			$hpos = class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

			# Failed and cancelled orders are left out: a failed payment never became an
			# order, and a cancelled one did not stand. Both statuses are listed with and
			# without the wc- prefix so the same list works for HPOS and legacy storage.
			if ( $hpos ) {
				$orders_table = $wpdb->prefix . 'wc_orders';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; value is prepared
				$count = $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM `" . esc_sql( $orders_table ) . "`"
					. " WHERE `type` = 'shop_order'"
					. " AND `status` NOT IN ('auto-draft','trash','draft','wc-checkout-draft','checkout-draft','wc-failed','failed','wc-cancelled','cancelled')"
					. " AND `date_created_gmt` >= %s AND `date_created_gmt` <= %s",
					$since,
					$now
				) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counting orders for a telemetry metric
				$count = $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM `{$wpdb->posts}`"
					. " WHERE `post_type` = 'shop_order'"
					. " AND `post_status` NOT IN ('auto-draft','trash','draft','wc-checkout-draft','checkout-draft','wc-failed','failed','wc-cancelled','cancelled')"
					. " AND `post_date_gmt` >= %s AND `post_date_gmt` <= %s",
					$since,
					$now
				) );
			}

			# get_var() returns null only when the query itself failed - an empty store still
			# returns "0". Returning before set_transient() means a failure is retried on the
			# next call, rather than pinning every integration to 0 orders for six hours.
			if ( null === $count ) {
				return 0.0;
			}

			$avg = round( ( (int) $count ) / 3, 2 );

			# Cache only a real count. Outside this block WooCommerce is not loaded - deactivated,
			# or mid-update - and the 0.0 below is 'cannot measure', not 'no orders'. Caching that
			# would outlive the outage by up to six hours. Same reasoning as the null-count return.
			set_transient( self::ORDERS_AVG_CACHE_KEY, $avg, self::ORDERS_AVG_CACHE_TTL );
		}

		return (float) $avg;
	}

	/**
	 * Strip protocol and www from URL
	 *
	 * @param string $url The URL to clean
	 * @return string Clean domain without protocol or www
	 */
	private static function clean_domain( $url ) {
		// Parse the URL
		$parsed = wp_parse_url( $url );

		// Get the host
		$domain = isset( $parsed['host'] ) ? $parsed['host'] : $url;

		// Remove 'www.' prefix if present
		$domain = preg_replace( '/^www\./i', '', $domain );

		return $domain;
	}

	/**
	 * Initialize the Pulse integration
	 */
	public static function init() {
		// Run one-time migrations
		self::db_migration();

		// Set up WP-Cron
		add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedule' ) );
		add_action( 'mw_qbo_pulse', array( __CLASS__, 'send_sync_logs_to_api' ) );
		add_action( 'mw_qbo_pulse_daily', array( __CLASS__, 'send_pulse_snapshot' ) );

		// Schedule cron if not already scheduled
		if ( ! wp_next_scheduled( 'mw_qbo_pulse' ) ) {
			wp_schedule_event( time(), 'every_10_minutes', 'mw_qbo_pulse' );
		}

		// Schedule daily snapshot if not already scheduled
		if ( ! wp_next_scheduled( 'mw_qbo_pulse_daily' ) ) {
			self::schedule_snapshot_cron();
		}

	}

	/**
	 * Add custom cron schedule - every 10 minutes
	 *
	 * @param array $schedules Existing schedules
	 * @return array Modified schedules
	 */
	public static function add_cron_schedule( $schedules ) {
		$schedules['every_10_minutes'] = array(
			'interval' => 600,
			'display'  => __( 'Every 10 minutes', 'myworks-woo-sync-for-quickbooks-online' ),
		);
		return $schedules;
	}

	/**
	 * Get the per-site Pulse signing key.
	 *
	 * Reads the server-derived per-site token (pulse_site_token) delivered in the
	 * licensing response and stored encrypted. The plugin no longer holds a master
	 * secret. Returns '' unless a well-formed 64-char hex token is stored, so callers
	 * skip sending when Pulse is unavailable.
	 *
	 * @return string The signing key (64 character hex string), or '' if unavailable
	 */
	private static function get_signing_key() {
		global $MWQS_OF;
		if ( ! isset( $MWQS_OF ) || ! is_object( $MWQS_OF ) || ! method_exists( $MWQS_OF, 'decrypt_secret' ) ) {
			return '';
		}
		$signing_key = $MWQS_OF->decrypt_secret( get_option( 'mw_wc_qbo_sync_pulse_site_token', '' ) );
		return ( is_string( $signing_key ) && preg_match( '/\A[a-f0-9]{64}\z/i', $signing_key ) ) ? $signing_key : '';
	}

	/**
	 * Get the license key from plugin options
	 *
	 * @return string License key
	 */
	private static function get_license_key() {
		return get_option( 'mw_wc_qbo_sync_license', '' );
	}

	/**
	 * Get the user ID from plugin options
	 *
	 * @return int User ID
	 */
	private static function get_user_id() {
		return (int) get_option( 'mw_wc_qbo_sync_user_id', 0 );
	}

	/**
	 * Get logs that haven't been sent yet
	 *
	 * @return array Array of log entries
	 */
	public static function get_pending_logs() {
		global $wpdb;
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_' . 'log';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for custom log table
		$logs = $wpdb->get_results(
			"SELECT
				id,
				added_date as timestamp,
				log_type,
				log_title as title,
				details as message,
				success
			FROM " . esc_sql( $table ) . "
			WHERE sent_to_pulse = 0
			ORDER BY added_date ASC
			LIMIT 1000",
			ARRAY_A
		);

		if ( ! $logs ) {
			return array();
		}

		// Transform logs to match Pulse API format
		$transformed_logs = array();
		$license_key = self::get_license_key();
		$user_id = self::get_user_id();
		$store_url = self::clean_domain( get_site_url() );

		foreach ( $logs as $log ) {
			// Map success column: 0 = error, 1 = success
			$type = ( (int) $log['success'] === 1 ) ? 'success' : 'error';

			// Determine log_activity from title
			$log_activity = '';
			$title = $log['title'];
			if ( stripos( $title, 'create' ) !== false ) {
				$log_activity = 'Create';
			} elseif ( stripos( $title, 'update' ) !== false ) {
				$log_activity = 'Update';
			} elseif ( stripos( $title, 'delete' ) !== false ) {
				$log_activity = 'Delete';
			} elseif ( stripos( $title, 'import' ) !== false ) {
				$log_activity = 'Import';
			} elseif ( stripos( $title, 'sync' ) !== false ) {
				$log_activity = 'Sync';
			}

			$transformed_logs[] = array(
				'id'           => $log['id'],
				'timestamp'    => gmdate( 'c', strtotime( $log['timestamp'] ) ), // ISO 8601 format
				'user_id'      => $user_id,
				'license_key'  => $license_key,
				'store_url'    => $store_url,
				'product'      => 'WOOQBO',
				'log_type'     => $log['log_type'],
				'log_activity' => $log_activity,
				'type'         => $type,
				'title'        => $title,
				'message'      => $log['message'],
				'realm'    	   => '',
			);
		}

		return $transformed_logs;
	}

	/**
	 * Mark logs as sent to Pulse API
	 *
	 * @param array $logs Array of log entries that were sent
	 */
	public static function mark_logs_as_sent( $logs ) {
		global $wpdb;
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_' . 'log';

		$ids = array_column( $logs, 'id' );
		if ( empty( $ids ) ) {
			return;
		}

		$ids_array    = array_map( 'intval', $ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids_array ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Batch update for custom log table
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE " . esc_sql( $table ) . " SET sent_to_pulse = 1, sent_to_pulse_at = NOW() WHERE id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation run through esc_sql, not user input; values go through prepare()
				$ids_array
			)
		);
	}

	/**
	 * Read the current plugin version from the main plugin file header.
	 *
	 * Loads wp-admin/includes/plugin.php first because this runs on WP-Cron,
	 * where get_plugin_data() is not available by default.
	 *
	 * @return string
	 */
	private static function get_plugin_version() {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugin_file = WP_PLUGIN_DIR . '/myworks-woo-sync-for-quickbooks-online/myworks-woo-sync-for-quickbooks-online.php';
		$plugin_data = get_plugin_data( $plugin_file, false, false );
		return isset( $plugin_data['Version'] ) ? $plugin_data['Version'] : '';
	}

	/**
	 * Send batched logs to central API with jitter
	 *
	 * This function is called by WP-Cron every 10 minutes.
	 * The jitter ensures requests are spread evenly across the time window.
	 */
	public static function send_sync_logs_to_api() {
		global $MSQS_QL;

		$user_id = self::get_user_id();
		if ( empty( $user_id ) ) {
			return;
		}

		// Collect logs from local database
		$logs = self::get_pending_logs();

		if ( empty( $logs ) ) {
			return;
		}

		// Prepare payload
		$payload = wp_json_encode( array( 'logs' => $logs ) );
		if ( ! $payload ) {
			return;
		}

		$license_key = self::get_license_key();
		if ( empty( $license_key ) ) {
			return;
		}

		$timestamp = gmdate( 'c' );

		// Sign with the per-site Pulse token; skip if unavailable.
		$signing_key = self::get_signing_key();
		if ( empty( $signing_key ) ) {
			return;
		}
		$string_to_sign = $license_key . $timestamp . $payload;
		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		// Try to compress if available
		$body = $payload;
		$headers = array(
			'Content-Type'      => 'application/json',
			'X-License-Key'     => $license_key,
			'X-Signature'       => $signature,
			'X-Timestamp'       => $timestamp,
			'X-Plugin-Version'  => self::get_plugin_version(),
		);

		if ( function_exists( 'gzencode' ) ) {
			$compressed = gzencode( $payload, 6 );
			if ( $compressed !== false ) {
				$body = $compressed;
				$headers['Content-Encoding'] = 'gzip';
			}
		}

		// Send request
		$response = wp_remote_post(
			self::PULSE_API_ENDPOINT,
			array(
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			// Log error, will retry next cycle
			return;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( $status_code === 200 ) {
			// Mark logs as sent
			self::mark_logs_as_sent( $logs );
		} else {
			$response_body = wp_remote_retrieve_body( $response );
		}
	}

	/**
	 * Database migration: Add columns for tracking sent status
	 *
	 * Run this during plugin update to add the necessary columns.
	 */
	public static function db_migration() {
		global $wpdb;
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_' . 'log';

		// Check if column exists
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column existence check for migration
		$column_exists = $wpdb->get_var(
			"SELECT COUNT(*)
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = '" . esc_sql( $table ) . "'
			AND COLUMN_NAME = 'sent_to_pulse'"
		);

		if ( ! $column_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ALTER TABLE for migration
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name is a $wpdb->prefix concatenation, not user input
				"ALTER TABLE " . esc_sql( $table ) . "
				ADD COLUMN sent_to_pulse TINYINT(1) NOT NULL DEFAULT 0,
				ADD COLUMN sent_to_pulse_at DATETIME NULL,
				ADD INDEX idx_sent_to_pulse (sent_to_pulse)"
			);
		}
	}

	/**
	 * Get all plugin settings for snapshot
	 *
	 * @return array All settings as key-value pairs
	 */
	private static function get_all_settings() {
		global $wpdb;
		$settings = array();

		// Dynamically fetch ALL plugin options from database
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value
				FROM {$wpdb->options}
				WHERE option_name LIKE %s
				ORDER BY option_name",
				'mw_wc_qbo_sync_%'
			),
			ARRAY_A
		);

		if ( empty( $results ) ) {
			return $settings;
		}

		// Define settings to EXCLUDE from snapshot (sensitive/PII/large data)
		$excluded_settings = array(
			// Secrets/Keys/Tokens
			'mw_wc_qbo_sync_license',
			'mw_wc_qbo_sync_localkey',
			'mw_wc_qbo_sync_conn_cred_local_key',
			'mw_wc_qbo_sync_f_xc_key',
			'mw_wc_qbo_sync_access_token',
			'mw_wc_qbo_sync_plugin_licensing_secret_key',
			// PII (Personally Identifiable Information)
			'mw_wc_qbo_sync_user_email',
			'mw_wc_qbo_sync_user_name',
			'mw_wc_qbo_sync_company_name',
			'mw_wc_qbo_sync_admin_email',
			# Holds array('account_id'=>..,'email'=>..) for the Mixpanel identity, so without
			# this exclusion the daily snapshot shipped a logged-in admin's email address.
			# Refs #419
			'mw_wc_qbo_sync_mxp_last_identity',
			// Third-party secrets
			'mw_wc_qbo_sync_intercom_app_id',
			'mw_wc_qbo_sync_intercom_secret',
			'mw_wc_qbo_sync_mixpanel_token',
			'mw_wc_qbo_sync_pulse_site_token',
			// Large reference data arrays (cached QBO entity lists)
			'mw_wc_qbo_sync_imp_oslcd_dca',
			'mw_wc_qbo_sync_oauth2_qbc_cn_d',
			'mw_wc_qbo_sync_app_data_new_qbo_companyinfo_object',
			'mw_wc_qbo_sync_app_data_new_qbo_preferences_object',
			'mw_wc_qbo_sync_app_data_new_qbo_accounts',
			'mw_wc_qbo_sync_app_data_new_qbo_vendors',
			'mw_wc_qbo_sync_app_data_new_qbo_classes',
			'mw_wc_qbo_sync_app_data_new_qbo_departments',
			'mw_wc_qbo_sync_app_data_new_qbo_categories',
			'mw_wc_qbo_sync_app_data_new_qbo_taxcodes',
			'mw_wc_qbo_sync_app_data_new_qbo_paymentmethods',
			'mw_wc_qbo_sync_app_data_new_qbo_terms',
			'mw_wc_qbo_sync_app_data_new_qbo_customertypes',
			// QBO data-fetched flags
			'mw_wc_qbo_sync_app_setting_qbo_accounts_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_vendors_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_classes_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_departments_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_categories_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_taxcodes_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_paymentmethods_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_terms_data_fetched',
			'mw_wc_qbo_sync_app_setting_qbo_customertypes_data_fetched',
			// Intercom JS event queue
			'mw_wc_qbo_sync_intercom_queued_events',
		);

		// Define patterns to exclude (e.g., any setting ending with specific suffixes)
		$excluded_patterns = array(
			'/_hash$/',      // Any setting ending with _hash
			'/_qbxml$/',     // Any setting ending with _qbxml (if any exist)
		);

		foreach ( $results as $row ) {
			$option_name = $row['option_name'];
			$option_value = $row['option_value'];

			// Skip excluded settings
			if ( in_array( $option_name, $excluded_settings, true ) ) {
				continue;
			}

			// Skip settings matching exclusion patterns
			$skip = false;
			foreach ( $excluded_patterns as $pattern ) {
				if ( preg_match( $pattern, $option_name ) ) {
					$skip = true;
					break;
				}
			}
			if ( $skip ) {
				continue;
			}

			// Maybe unserialize if needed
			$maybe_unserialized = maybe_unserialize( $option_value );
			$settings[ $option_name ] = $maybe_unserialized;
		}

		// Replace QuickBooks account IDs with names (uses local cache — no API call needed)
		$account_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_accounts' );
		$account_settings = array(
			'mw_wc_qbo_sync_default_qbo_asset_account',
			'mw_wc_qbo_sync_default_qbo_expense_account',
			'mw_wc_qbo_sync_default_qbo_product_account',
			'mw_wc_qbo_sync_default_qbo_discount_account',
			'mw_wc_qbo_sync_compt_yithwgcp_gcp_qb_acc',
		);
		foreach ( $account_settings as $setting_key ) {
			if ( isset( $settings[ $setting_key ] ) && ! empty( $settings[ $setting_key ] ) ) {
				$id = $settings[ $setting_key ];
				if ( isset( $account_names[ $id ] ) ) {
					$settings[ $setting_key ] = $account_names[ $id ];
				}
			}
		}

		// Replace QuickBooks product/item IDs with names (from local qbo_items table)
		$product_names = self::build_qbo_items_name_map();
		$product_settings = array(
			'mw_wc_qbo_sync_default_qbo_item',
			'mw_wc_qbo_sync_default_shipping_product',
			'mw_wc_qbo_sync_default_quickBooks_discount_line_item',
			'mw_wc_qbo_sync_compt_dntp_qbo_item',
			'mw_wc_qbo_sync_compt_gf_qbo_item',
			'mw_wc_qbo_sync_compt_pwwgc_gpc_qbo_item',
			'mw_wc_qbo_sync_compt_wpbs_ap_item',
			'mw_wc_qbo_sync_compt_wsc_dis_qbo_item',
			'mw_wc_qbo_sync_onli_qbo_product',
			'mw_wc_qbo_sync_otli_qbo_product',
			'mw_wc_qbo_sync_txn_fee_li_qbo_item',
			'mw_wc_qbo_sync_wc_avatax_map_qbo_product',
			'mw_wc_qbo_sync_wc_taxify_map_qbo_product',
		);
		foreach ( $product_settings as $setting_key ) {
			if ( isset( $settings[ $setting_key ] ) && ! empty( $settings[ $setting_key ] ) ) {
				$product_id = $settings[ $setting_key ];
				if ( isset( $product_names[ $product_id ] ) && ! empty( $product_names[ $product_id ] ) ) {
					$settings[ $setting_key ] = $product_names[ $product_id ];
				}
			}
		}

		// Replace QuickBooks vendor IDs with names
		$vendor_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_vendors' );
		$vendor_settings = array(
			'mw_wc_qbo_sync_po_sync_after_ord_qb_vendor',
		);
		foreach ( $vendor_settings as $setting_key ) {
			if ( isset( $settings[ $setting_key ] ) && ! empty( $settings[ $setting_key ] ) ) {
				$id = $settings[ $setting_key ];
				if ( isset( $vendor_names[ $id ] ) ) {
					$settings[ $setting_key ] = $vendor_names[ $id ];
				}
			}
		}

		// Replace QuickBooks class IDs with names (single-value settings)
		$class_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_classes' );
		$class_settings = array(
			'mw_wc_qbo_sync_inv_sr_txn_qb_class',
			'mw_wc_qbo_sync_zero_ord_spl_qb_class',
			'mw_wc_qbo_sync_compt_np_oli_fee_qb_class',
		);
		foreach ( $class_settings as $setting_key ) {
			if ( isset( $settings[ $setting_key ] ) && ! empty( $settings[ $setting_key ] ) ) {
				$id = $settings[ $setting_key ];
				if ( isset( $class_names[ $id ] ) ) {
					$settings[ $setting_key ] = $class_names[ $id ];
				}
			}
		}

		// Replace class IDs in role-to-class map (values are class IDs)
		if ( isset( $settings['mw_wc_qbo_sync_wurqbcls_wur_qbcls_map'] ) && is_array( $settings['mw_wc_qbo_sync_wurqbcls_wur_qbcls_map'] ) ) {
			foreach ( $settings['mw_wc_qbo_sync_wurqbcls_wur_qbcls_map'] as $role => $class_id ) {
				if ( ! empty( $class_id ) && isset( $class_names[ $class_id ] ) ) {
					$settings['mw_wc_qbo_sync_wurqbcls_wur_qbcls_map'][ $role ] = $class_names[ $class_id ];
				}
			}
		}

		// Replace QuickBooks department IDs with names (single-value settings)
		$department_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_departments' );
		$department_settings = array(
			'mw_wc_qbo_sync_inv_sr_txn_qb_department',
		);
		foreach ( $department_settings as $setting_key ) {
			if ( isset( $settings[ $setting_key ] ) && ! empty( $settings[ $setting_key ] ) ) {
				$id = $settings[ $setting_key ];
				if ( isset( $department_names[ $id ] ) ) {
					$settings[ $setting_key ] = $department_names[ $id ];
				}
			}
		}

		// Replace department IDs in role-to-department/location map (values are department IDs)
		if ( isset( $settings['mw_wc_qbo_sync_wurqbld_wur_qbld_map'] ) && is_array( $settings['mw_wc_qbo_sync_wurqbld_wur_qbld_map'] ) ) {
			foreach ( $settings['mw_wc_qbo_sync_wurqbld_wur_qbld_map'] as $role => $dept_id ) {
				if ( ! empty( $dept_id ) && isset( $department_names[ $dept_id ] ) ) {
					$settings['mw_wc_qbo_sync_wurqbld_wur_qbld_map'][ $role ] = $department_names[ $dept_id ];
				}
			}
		}

		// Replace QuickBooks customer type IDs with names
		$customertype_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_customertypes' );
		$customertype_settings = array(
			'mw_wc_qbo_sync_qb_customer_type_fnc',
		);
		foreach ( $customertype_settings as $setting_key ) {
			if ( isset( $settings[ $setting_key ] ) && ! empty( $settings[ $setting_key ] ) ) {
				$id = $settings[ $setting_key ];
				if ( isset( $customertype_names[ $id ] ) ) {
					$settings[ $setting_key ] = $customertype_names[ $id ];
				}
			}
		}

		// Replace QuickBooks customer IDs with display names (from local qbo_customers table)
		$customer_names = self::build_qbo_customers_name_map();

		// Single-value customer settings
		if ( isset( $settings['mw_wc_qbo_sync_orders_to_specific_cust'] ) && ! empty( $settings['mw_wc_qbo_sync_orders_to_specific_cust'] ) ) {
			$id = $settings['mw_wc_qbo_sync_orders_to_specific_cust'];
			if ( isset( $customer_names[ $id ] ) ) {
				$settings['mw_wc_qbo_sync_orders_to_specific_cust'] = $customer_names[ $id ];
			}
		}

		// Role-to-customer map (values are QBO customer IDs or string labels like "Individual")
		if ( isset( $settings['mw_wc_qbo_sync_aotc_rcm_data'] ) && is_array( $settings['mw_wc_qbo_sync_aotc_rcm_data'] ) ) {
			foreach ( $settings['mw_wc_qbo_sync_aotc_rcm_data'] as $role => $customer_id ) {
				if ( is_numeric( $customer_id ) && isset( $customer_names[ $customer_id ] ) ) {
					$settings['mw_wc_qbo_sync_aotc_rcm_data'][ $role ] = $customer_names[ $customer_id ];
				}
			}
		}

		return $settings;
	}

	/**
	 * Build an ID-to-name map from a locally cached QBO entity array.
	 * The cached arrays store items as [ ['id' => ..., 'name' => ...], ... ].
	 *
	 * @param string $option_name WordPress option name holding the serialized array.
	 * @return array Associative array of entity ID => name.
	 */
	private static function build_local_name_map( $option_name ) {
		$raw = get_option( $option_name, '' );
		if ( empty( $raw ) ) {
			return array();
		}

		$data = is_string( $raw ) ? unserialize( $raw ) : $raw; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		if ( ! is_array( $data ) ) {
			return array();
		}

		$map = array();
		foreach ( $data as $item ) {
			if ( isset( $item['id'] ) && isset( $item['name'] ) ) {
				$map[ $item['id'] ] = $item['name'];
			}
		}

		return $map;
	}

	/**
	 * Build a QBO customer ID-to-display-name map from the local qbo_customers table.
	 *
	 * @return array Associative array of QBO customer ID => display name.
	 */
	private static function build_qbo_customers_name_map() {
		global $wpdb;

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_qbo_customers';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT qbo_customerid, dname FROM {$table}", ARRAY_A );

		if ( empty( $rows ) ) {
			return array();
		}

		$map = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['qbo_customerid'] ) && ! empty( $row['dname'] ) ) {
				$map[ $row['qbo_customerid'] ] = $row['dname'];
			}
		}

		return $map;
	}

	/**
	 * Build an item ID-to-name map from the local qbo_items database table.
	 * The table stores all synced QBO items with their itemid and name,
	 * so no live API connection is needed.
	 *
	 * @return array Associative array of QBO item ID => name.
	 */
	private static function build_qbo_items_name_map() {
		global $wpdb;

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_qbo_items';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT itemid, name FROM {$table}", ARRAY_A );

		if ( empty( $rows ) ) {
			return array();
		}

		$map = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['itemid'] ) && ! empty( $row['name'] ) ) {
				$map[ $row['itemid'] ] = $row['name'];
			}
		}

		return $map;
	}

	/**
	 * Get product and variation mapping counts
	 *
	 * @return array Counts of products, variations, and total
	 */
	private static function get_product_mapping_counts() {
		global $wpdb;
		$product_table = $wpdb->prefix . 'mw_wc_qbo_sync_product_pairs';
		$variation_table = $wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Count query for custom table
		$product_count = $wpdb->get_var( "SHOW TABLES LIKE '{$product_table}'" ) === $product_table
			? (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . esc_sql( $product_table ) )
			: 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Count query for custom table
		$variation_count = $wpdb->get_var( "SHOW TABLES LIKE '{$variation_table}'" ) === $variation_table
			? (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . esc_sql( $variation_table ) )
			: 0;

		return array(
			'products'   => $product_count,
			'variations' => $variation_count,
			'total'      => $product_count + $variation_count,
		);
	}

	/**
	 * Get all payment method mappings
	 *
	 * @return array Payment method mappings
	 */
	private static function get_payment_mappings() {
		global $wpdb;
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_paymentmethod_map';

		if ( $wpdb->get_var( "SHOW TABLES LIKE '" . esc_sql( $wpdb->esc_like( $table ) ) . "'" ) !== $table ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query for custom table
		$results = $wpdb->get_results(
			"SELECT wc_paymentmethod, currency, enable_payment, qbo_account_id, enable_transaction, txn_expense_acc_id, inv_due_date_days, ps_order_status, enable_refund
			FROM " . esc_sql( $table ) . "
			ORDER BY wc_paymentmethod",
			ARRAY_A
		);

		if ( empty( $results ) ) {
			return array();
		}

		$account_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_accounts' );

		$mappings = array();
		foreach ( $results as $row ) {
			$qbo_account_id = $row['qbo_account_id'];
			$qbo_account_value = ( ! empty( $qbo_account_id ) && isset( $account_names[ $qbo_account_id ] ) )
				? $account_names[ $qbo_account_id ]
				: $qbo_account_id;

			$txn_expense_id = $row['txn_expense_acc_id'];
			$txn_expense_value = ( ! empty( $txn_expense_id ) && isset( $account_names[ $txn_expense_id ] ) )
				? $account_names[ $txn_expense_id ]
				: $txn_expense_id;

			$mappings[] = array(
				'wc_method'       => $row['wc_paymentmethod'],
				'currency'        => $row['currency'],
				'enable_payment'  => (int) $row['enable_payment'],
				'qbo_account_id'  => $qbo_account_value,
				'enable_txn_fee'  => (int) $row['enable_transaction'],
				'txn_fee_product' => $txn_expense_value,
				'invoice_ddd'     => (int) $row['inv_due_date_days'],
				'aps_status'      => $row['ps_order_status'],
				'enable_refund'   => (int) $row['enable_refund'],
			);
		}

		return $mappings;
	}

	/**
	 * Get all tax rate mappings
	 *
	 * @return array Tax rate mappings
	 */
	private static function get_tax_mappings() {
		global $wpdb;
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_tax_map';

		if ( $wpdb->get_var( "SHOW TABLES LIKE '" . esc_sql( $wpdb->esc_like( $table ) ) . "'" ) !== $table ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Query for custom table
		$results = $wpdb->get_results(
			"SELECT wc_tax_id, qbo_tax_code
			FROM " . esc_sql( $table ) . "
			ORDER BY wc_tax_id",
			ARRAY_A
		);

		if ( empty( $results ) ) {
			return array();
		}

		$tax_names = self::build_local_name_map( 'mw_wc_qbo_sync_app_data_new_qbo_taxcodes' );

		$mappings = array();
		foreach ( $results as $row ) {
			$qbo_tax_id = $row['qbo_tax_code'];
			$qbo_tax_value = ( ! empty( $qbo_tax_id ) && isset( $tax_names[ $qbo_tax_id ] ) )
				? $tax_names[ $qbo_tax_id ]
				: $qbo_tax_id;

			$mappings[] = array(
				'wc_tax'   => $row['wc_tax_id'],
				'qbo_tax' => $qbo_tax_value,
			);
		}

		return $mappings;
	}

	/**
	 * Get monthly sync counts for the current month.
	 * Orders: sourced from mw_wc_qbo_sync_imp_oslcd_dca (tracks only new OrderAdd operations, not updates).
	 * Products/Inventory: sourced from the sync log table.
	 */
	private static function get_monthly_sync_counts() {
		global $wpdb;
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_log';

		$current_year  = (int) gmdate( 'Y' );
		$current_month = (int) gmdate( 'n' );
		$current_month_name = gmdate( 'F' );

		// Get order count from dedicated option (OrderAdd only — excludes updated orders)
		$oslcd       = get_option( 'mw_wc_qbo_sync_imp_oslcd_dca', array() );
		$order_count = 0;
		if ( isset( $oslcd[ $current_year ][ $current_month_name ]['OrderAdd'] ) ) {
			$order_count = (int) $oslcd[ $current_year ][ $current_month_name ]['OrderAdd'];
		}

		// Get product/inventory counts from the sync log table for current month
		$non_order_types = array(
			'product'   => array( 'Product', 'Variation' ),
			'inventory' => array( 'Inventory' ),
		);

		$all_log_types = array_merge( ...array_values( $non_order_types ) );
		$placeholders  = implode( ',', array_fill( 0, count( $all_log_types ), '%s' ) );

		$safe_table = esc_sql( $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom log table, intentionally uncached counts
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list is built by array_fill, not from input; values go through prepare()
				"SELECT log_type, COUNT(*) as count FROM `{$safe_table}` WHERE log_type IN ({$placeholders}) AND success = 1 AND YEAR(added_date) = %d AND MONTH(added_date) = %d GROUP BY log_type", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation run through esc_sql, not user input; values go through prepare()
				array_merge( $all_log_types, array( $current_year, $current_month ) )
			),
			ARRAY_A
		);

		$row_by_type = array();
		foreach ( (array) $rows as $row ) {
			$row_by_type[ $row['log_type'] ] = (int) $row['count'];
		}

		$counts = array();

		// Orders — from dedicated option
		$counts[] = array(
			'year'      => $current_year,
			'month'     => $current_month,
			'item_type' => 'order',
			'count'     => $order_count,
		);

		// Products and inventory — from log table
		foreach ( $non_order_types as $item_type => $log_types ) {
			$count = 0;
			foreach ( $log_types as $log_type ) {
				$count += isset( $row_by_type[ $log_type ] ) ? $row_by_type[ $log_type ] : 0;
			}
			$counts[] = array(
				'year'      => $current_year,
				'month'     => $current_month,
				'item_type' => $item_type,
				'count'     => $count,
			);
		}

		return $counts;
	}

	/**
	 * Collect and send daily store snapshot to Pulse
	 *
	 * @return bool Success status
	 */
	public static function send_pulse_snapshot() {
		global $MSQS_QL;

		$user_id = self::get_user_id();
		if ( empty( $user_id ) ) {
			return false;
		}

		$license_key = self::get_license_key();
		if ( empty( $license_key ) ) {
			return false;
		}

		// Skip early when Pulse has no per-site token - avoids the mapping/settings work below. Refs #122.
		$signing_key = self::get_signing_key();
		if ( empty( $signing_key ) ) {
			return false;
		}

		$store_url = self::clean_domain( get_site_url() );

		// Collect snapshot data
		$snapshot = array(
			'settings' => self::get_all_settings(),
			'mappings' => array(
				'products'        => self::get_product_mapping_counts(),
				'payment_methods' => self::get_payment_mappings(),
				'tax_rates'       => self::get_tax_mappings(),
			),
			'sync_counts'  => self::get_monthly_sync_counts(),
			'orders_30d_avg' => self::get_orders_30d_avg(),
			'collected_at' => gmdate( 'c' ),
		);

		// Build payload
		$payload = array(
			'license_key' => $license_key,
			'store_url'   => $store_url,
			'product'     => 'WOOQBO',
			'snapshot'    => $snapshot,
		);

		$json_payload = wp_json_encode( $payload );
		if ( ! $json_payload ) {
			return false;
		}

		$timestamp = gmdate( 'c' );

		// Signing key already validated at the top of this method.
		$string_to_sign = $license_key . $timestamp . $json_payload;
		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		// Compress
		$body = $json_payload;
		$headers = array(
			'Content-Type'     => 'application/json',
			'X-License-Key'    => $license_key,
			'X-Timestamp'      => $timestamp,
			'X-Signature'      => $signature,
			'X-Plugin-Version' => self::get_plugin_version(),
		);

		if ( function_exists( 'gzencode' ) ) {
			$compressed = gzencode( $json_payload, 9 );
			if ( $compressed !== false ) {
				$body = $compressed;
				$headers['Content-Encoding'] = 'gzip';
			}
		}

		// Send request
		$response = wp_remote_post(
			self::PULSE_API_ENDPOINT . 'snapshot',
			array(
				'timeout' => 30,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code !== 200 ) {
			$response_body = wp_remote_retrieve_body( $response );
			return false;
		}

		return true;
	}

	/**
	 * Schedule daily snapshot cron job
	 */
	private static function schedule_snapshot_cron() {
		// Random offset 0-6 hours to spread load across stores
		$random_offset = rand( 0, 21600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_rand

		// Schedule for midnight UTC (0:00 UTC) with random offset
		$tomorrow_utc = gmdate( 'Y-m-d', strtotime( '+1 day' ) );
		$next_midnight_utc = strtotime( $tomorrow_utc . ' 00:00:00 UTC' );
		$first_run = $next_midnight_utc + $random_offset;

		wp_schedule_event( $first_run, 'daily', 'mw_qbo_pulse_daily' );
	}

	/**
	 * Clean up on plugin deactivation
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'mw_qbo_pulse' );
		wp_clear_scheduled_hook( 'mw_qbo_pulse_daily' );
	}
}
