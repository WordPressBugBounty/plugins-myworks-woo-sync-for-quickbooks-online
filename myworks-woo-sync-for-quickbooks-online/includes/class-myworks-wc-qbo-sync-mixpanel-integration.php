<?php
/**
 * Mixpanel Integration for MyWorks QuickBooks Online Plugin
 *
 * Tracks user behavior and sync activity analytics using Mixpanel PHP SDK
 *
 * @link       https://myworks.software
 * @since      3.0.4
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

// Load Mixpanel PHP SDK
require_once dirname( __FILE__ ) . '/lib/mixpanel-lib/vendor/autoload.php';

/**
 * Mixpanel Integration Class
 *
 * Handles tracking events and user identification in Mixpanel using PHP SDK
 */
class MyWorks_WC_QBO_Sync_Mixpanel_Integration {

	/**
	 * Mixpanel project token
	 * Loaded from license API and decrypted
	 */
	private static $mixpanel_token = '';

	/**
	 * Mixpanel instance
	 *
	 * @var Mixpanel
	 */
	private static $mixpanel = null;

	/**
	 * Cached geolocation data for the current request
	 *
	 * @var array|null
	 */
	private static $geolocation = null;

	/**
	 * Initialize the Mixpanel integration
	 */
	public static function init() {
		global $MWQS_OF;

		// Load and decrypt Mixpanel token from license API
		$encrypted_token = get_option( 'mw_wc_qbo_sync_mixpanel_token', '' );
		if ( isset( $MWQS_OF ) && is_object( $MWQS_OF ) && method_exists( $MWQS_OF, 'decrypt_secret' ) ) {
			self::$mixpanel_token = $MWQS_OF->decrypt_secret( $encrypted_token );
		} else {
			// Fallback to plaintext if decryption not available
			self::$mixpanel_token = $encrypted_token;
		}

		// Initialize Mixpanel PHP SDK
		if ( ! empty( self::$mixpanel_token ) ) {
			self::$mixpanel = Mixpanel::getInstance( self::$mixpanel_token, array(
				'events_endpoint' => '/track?ip=0', // disable geolocation parsing for events
			) );
		}

		// Set up daily sync activity cron
		add_filter( 'cron_schedules', array( __CLASS__, 'add_daily_cron_schedule' ) );
		add_action( 'mwqs_mxp_daily', array( __CLASS__, 'send_daily_sync_activity' ) );

		// Schedule cron if not already scheduled
		if ( ! wp_next_scheduled( 'mwqs_mxp_daily' ) ) {
			$tomorrow_utc      = gmdate( 'Y-m-d', strtotime( '+1 day' ) );
			$next_midnight_utc = strtotime( $tomorrow_utc . ' 00:00:00 UTC' );
			wp_schedule_event( $next_midnight_utc, 'daily', 'mwqs_mxp_daily' );
		}

	}

	/**
	 * Add daily cron schedule
	 *
	 * @param array $schedules Existing schedules
	 * @return array Modified schedules
	 */
	public static function add_daily_cron_schedule( $schedules ) {
		if ( ! isset( $schedules['daily'] ) ) {
			$schedules['daily'] = array(
				'interval' => 86400,
				'display'  => __( 'Once Daily', 'quickbooks-sync-for-woocommerce' ),
			);
		}
		return $schedules;
	}

	/**
	 * Get user data for Mixpanel identification
	 *
	 * @return array User data including ID, email, name, etc.
	 */
	public static function get_user_data() {
		// License account data from API
		$license_key       = get_option( 'mw_wc_qbo_sync_license', '' );
		$user_id           = get_option( 'mw_wc_qbo_sync_user_id', '' );
		$domain            = get_option( 'mw_wc_qbo_sync_domain', '' );
		$registration_date = get_option( 'mw_wc_qbo_sync_registration_date', '' );
		$email             = get_option( 'mw_wc_qbo_sync_user_email', '' );
		$company_name      = get_option( 'mw_wc_qbo_sync_company_name', '' );
		$plan              = get_option( 'mw_wc_qbo_sync_plan', '' );
		$billing_cycle     = get_option( 'mw_wc_qbo_sync_billing_cycle', '' );

		// Get full name from license API and split into first/last name
		$full_name   = get_option( 'mw_wc_qbo_sync_user_name', '' );
		$name_parts  = explode( ' ', $full_name, 2 );
		$first_name  = isset( $name_parts[0] ) ? $name_parts[0] : '';
		$last_name   = isset( $name_parts[1] ) ? $name_parts[1] : '';

		// Get currently logged-in WordPress user
		$current_user      = wp_get_current_user();
		$wp_user_email     = $current_user->user_email;
		$wp_user_first     = $current_user->user_firstname;
		$wp_user_last      = $current_user->user_lastname;
		$wp_user_display   = $current_user->display_name;

		$domain = ! empty( $domain ) ? $domain : get_site_url();
		$domain = preg_replace( '#^https?://#', '', $domain );
		$domain = preg_replace( '#^www\.#', '', $domain );

		return array(
			// License account data (for group tracking)
			'accountId'         => $user_id,
			'accountEmail'      => $email,
			'accountFirstName'  => $first_name,
			'accountLastName'   => $last_name,
			'companyName'       => $company_name,
			'Domain'            => $domain,
			'license_key'       => $license_key,
			'registration_date' => $registration_date,
			'plan'              => $plan,
			'billingcycle'      => $billing_cycle,

			// WordPress user data (for individual tracking)
			'wpUserEmail'       => $wp_user_email,
			'wpUserFirstName'   => $wp_user_first,
			'wpUserLastName'    => $wp_user_last,
			'wpUserDisplayName' => $wp_user_display,
		);
	}

	/**
	 * Get geolocation data for the current request, cached for the lifetime of the request.
	 * Falls back to WooCommerce store base location if IP geolocation returns empty values.
	 *
	 * @return array Associative array with keys: country, state, city, ip
	 */
	private static function get_geolocation() {
		if ( null === self::$geolocation ) {
			$geo = WC_Geolocation::geolocate_ip( '', true, false );
			self::$geolocation = array(
				'country' => ! empty( $geo['country'] ) ? $geo['country'] : WC()->countries->get_base_country(),
				'state'   => ! empty( $geo['state'] ) ? $geo['state'] : WC()->countries->get_base_state(),
				'city'    => ! empty( $geo['city'] ) ? $geo['city'] : WC()->countries->get_base_city(),
				'ip'      => WC_Geolocation::get_ip_address(),
			);
		}
		return self::$geolocation;
	}

	/**
	 * Get Mixpanel instance and ensure user is identified
	 *
	 * @return Mixpanel|null Mixpanel instance or null if not initialized
	 */
	private static function get_mixpanel_instance() {
		global $MSQS_QL;

		if ( empty( self::$mixpanel ) ) {
			return null;
		}

		$user_data = self::get_user_data();

		if ( empty( $user_data['accountId'] ) || empty( $user_data['license_key'] ) ) {
			return null;
		}

		$geolocation = self::get_geolocation();

		// Identify the WordPress user
		if ( ! empty( $user_data['wpUserEmail'] ) ) {
			self::remember_identity_email( $user_data['wpUserEmail'], $user_data['accountId'] );
			try {
				self::$mixpanel->identify( $user_data['wpUserEmail'] );

				$user_props = array(
					'$email'        => $user_data['wpUserEmail'],
					'$name'         => $user_data['wpUserDisplayName'],
					'$ip'           => $geolocation['ip'],
					'$country_code' => $geolocation['country'],
					'$region'       => $geolocation['state'],
					'$city'         => $geolocation['city'],
				);

				if ( ! empty( $user_data['registration_date'] ) ) {
					$timestamp              = is_numeric( $user_data['registration_date'] ) ? $user_data['registration_date'] : strtotime( $user_data['registration_date'] );
					$user_props['signup_date'] = gmdate( 'c', $timestamp );
				}

				self::$mixpanel->people->set( $user_data['wpUserEmail'], $user_props, 0 );
			} catch ( Exception $e ) {
				// Identify error silently
			}
		}

		// Register super properties (sent with every event)
		try {
			self::$mixpanel->registerAll( array(
				'store_url'             => $user_data['Domain'],
				'userid'                => $user_data['accountId'],
				'account_id'            => $user_data['accountId'],
				'store_id'              => $user_data['license_key'],
				'quickbooks_connection' => gmdate( 'c' ),
				'accounting_platform'   => 'QuickBooks Online',
				'ecommerce_platform'    => 'WooCommerce',
				'plan'                  => $user_data['plan'],
				'billingcycle'          => $user_data['billingcycle'],
				# Registered as a super property so every event carries it, which also covers the
				# "as soon after install as possible" case: the first event a new store sends
				# already has it. Single source is the Pulse integration so all three products
				# report the same number.
				'orders_30d_avg'        => class_exists( 'MyWorks_WC_QBO_Sync_Pulse_Integration' ) ? MyWorks_WC_QBO_Sync_Pulse_Integration::get_orders_30d_avg() : 0,
			) );
		} catch ( Exception $e ) {
			// registerAll error silently
		}

		// Set account-level group profile (requires Mixpanel Group Analytics add-on)
		if ( ! empty( $user_data['accountId'] ) ) {
			try {
				$account_props = array(
					'$name'         => $user_data['companyName'],
					'account_email' => $user_data['accountEmail'],
					// 'Company Name' stays Title-Case: explicit exception in the cross-product
					// conventions doc (Segment sends 'company' as an object - never merge/rename)
					'Company Name'  => $user_data['companyName'],
				);

				if ( ! empty( $user_data['registration_date'] ) ) {
					$timestamp = is_numeric( $user_data['registration_date'] ) ? $user_data['registration_date'] : strtotime( $user_data['registration_date'] );
					$account_props['signup_date'] = gmdate( 'c', $timestamp );
				}

				self::$mixpanel->group->set( 'account_id', $user_data['accountId'], $account_props );
			} catch ( Exception $e ) {
				// Account group error silently
			}
		}

		// Set store-level group profile (requires Mixpanel Group Analytics add-on)
		if ( ! empty( $user_data['license_key'] ) ) {
			try {
				$store_props = array(
					'$name'               => $user_data['Domain'],
					'plan'                => $user_data['plan'],
					'accounting_platform' => 'QuickBooks Online',
					'ecommerce_platform'  => 'WooCommerce',
					'store_url'           => $user_data['Domain'],
				);

				if ( ! empty( $user_data['registration_date'] ) ) {
					$timestamp = is_numeric( $user_data['registration_date'] ) ? $user_data['registration_date'] : strtotime( $user_data['registration_date'] );
					$store_props['signup_date'] = gmdate( 'c', $timestamp );
				}

				self::$mixpanel->group->set( 'store_id', $user_data['license_key'], $store_props );
			} catch ( Exception $e ) {
				// Store group error silently
			}
		}

		return self::$mixpanel;
	}

	/**
	 * Track a Mixpanel event using PHP SDK (server-side)
	 *
	 * @param string $event_name The event name
	 * @param array  $properties Additional event properties
	 */
	public static function track_event( $event_name, $properties = array() ) {
		global $MSQS_QL;

		$mixpanel = self::get_mixpanel_instance();
		if ( empty( $mixpanel ) ) {
			return;
		}

		$geolocation        = self::get_geolocation();
		$default_properties = array(
			'accounting_platform' => 'QuickBooks Online',
			'ecommerce_platform'  => 'WooCommerce',
			'ip'                  => $geolocation['ip'],
			'mp_country_code'     => $geolocation['country'],
			'$region'             => $geolocation['state'],
			'$city'               => $geolocation['city'],
		);

		// Add connection_date for all events except 'Daily Sync Activity'
		if ( 'Daily Sync Activity' !== $event_name ) {
			$default_properties['connection_date'] = gmdate( 'c' );
		}

		$properties = array_merge( $default_properties, $properties );

		// Stamp the settings snapshot on Settings: Saved for change-over-time reporting
		if ( 'Settings: Saved' === $event_name ) {
			$properties = array_merge( $properties, self::get_settings_snapshot() );
		}

		try {
			$mixpanel->track( $event_name, $properties );
		} catch ( Exception $e ) {
			// Track error silently
		}

		// Refresh the profile settings snapshot whenever settings are saved
		if ( 'Settings: Saved' === $event_name ) {
			self::send_settings_snapshot();
		}
	}

	/**
	 * Send daily sync activity to Mixpanel
	 *
	 * This runs via WP-Cron once daily at midnight UTC
	 */
	public static function send_daily_sync_activity() {
		global $wpdb;

		// Daily settings-snapshot refresh must run before the no-syncs early return
		// so the whole active base stays current, not just merchants who synced.
		self::send_settings_snapshot();

		$log_table = $wpdb->prefix . 'mw_wc_qbo_sync_log';
		$yesterday = gmdate( 'Y-m-d', strtotime( '-1 day' ) );

		// Half-open range against the bare column so the `added_date` index is usable.
		// DATE(added_date) = %s wraps the column in a function and forces a full scan.
		$range_start = $yesterday . ' 00:00:00';
		$range_end   = gmdate( 'Y-m-d', strtotime( $yesterday . ' +1 day' ) ) . ' 00:00:00';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sync_counts = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					log_type,
					SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as success_count
				FROM ' . esc_sql( $log_table ) . '
				WHERE added_date >= %s AND added_date < %s
				GROUP BY log_type',
				$range_start,
				$range_end
			),
			ARRAY_A
		);

		if ( empty( $sync_counts ) ) {
			return;
		}

		// Initialize counters
		$orders_synced           = 0;
		$customers_synced        = 0;
		$payments_synced         = 0;
		$products_synced         = 0;
		$inventory_levels_synced = 0;
		$total_items_synced      = 0;

		foreach ( $sync_counts as $row ) {
			$count               = (int) $row['success_count'];
			$total_items_synced += $count;

			switch ( strtolower( $row['log_type'] ) ) {
				case 'order':
				case 'invoice':
				case 'salesreceipt':
					$orders_synced += $count;
					break;
				case 'customer':
				case 'contact':
					$customers_synced += $count;
					break;
				case 'payment':
					$payments_synced += $count;
					break;
				case 'product':
				case 'item':
					$products_synced += $count;
					break;
				case 'inventory':
					$inventory_levels_synced += $count;
					break;
			}
		}

		self::track_event(
			'Daily Sync Activity',
			array(
				'orders_synced'           => $orders_synced,
				'customers_synced'        => $customers_synced,
				'payments_synced'         => $payments_synced,
				'products_synced'         => $products_synced,
				'inventory_levels_synced' => $inventory_levels_synced,
				'total_items_synced'      => $total_items_synced,
				'sync_date'               => $yesterday,
			)
		);

		// Update user properties for Daily Sync Activity
		$mixpanel = self::get_mixpanel_instance();
		if ( ! empty( $mixpanel ) ) {
			$user_email = self::get_identity_email();

			if ( ! empty( $user_email ) ) {
				try {
					$mixpanel->people->set( $user_email, array(
						'last_sync_date' => $yesterday,
					) );

					if ( $orders_synced > 0 ) {
						$mixpanel->people->increment( $user_email, 'lifetime_orders_synced', $orders_synced );
					}
				} catch ( Exception $e ) {
					// People properties error silently
				}
			}
		}
	}

	/**
	 * Track first successful sync for a given type
	 *
	 * Only tracks once per sync type, ever.
	 *
	 * @param string $sync_type The sync type: 'customer', 'order', 'product', or 'inventory'
	 * @return bool True if event was tracked (first time), false if already tracked
	 */
	public static function track_first_sync( $sync_type ) {
		$valid_types = array( 'customer', 'order', 'product', 'inventory' );
		if ( ! in_array( $sync_type, $valid_types, true ) ) {
			return false;
		}

		$option_name     = 'mw_wc_qbo_sync_first_sync_' . $sync_type;
		$already_tracked = get_option( $option_name, false );

		if ( $already_tracked ) {
			return false;
		}

		$event_names = array(
			'customer'  => 'First Sync: Customer',
			'order'     => 'First Sync: Order',
			'product'   => 'First Sync: Product',
			'inventory' => 'First Sync: Inventory Level',
		);

		self::track_event(
			$event_names[ $sync_type ],
			array(
				'first_sync_date' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		update_option( $option_name, true );

		return true;
	}

	/**
	 * Check if a first sync has already been tracked
	 *
	 * @param string $sync_type The sync type: 'customer', 'order', 'product', or 'inventory'
	 * @return bool True if already tracked, false otherwise
	 */
	public static function has_first_sync_been_tracked( $sync_type ) {
		$valid_types = array( 'customer', 'order', 'product', 'inventory' );
		if ( ! in_array( $sync_type, $valid_types, true ) ) {
			return false;
		}

		return (bool) get_option( 'mw_wc_qbo_sync_first_sync_' . $sync_type, false );
	}

	/**
	 * Reset first sync tracking (for testing purposes)
	 *
	 * @param string $sync_type Optional. Specific sync type to reset, or empty to reset all
	 */
	public static function reset_first_sync_tracking( $sync_type = '' ) {
		$valid_types = array( 'customer', 'order', 'product', 'inventory' );

		if ( ! empty( $sync_type ) ) {
			if ( in_array( $sync_type, $valid_types, true ) ) {
				delete_option( 'mw_wc_qbo_sync_first_sync_' . $sync_type );
			}
		} else {
			foreach ( $valid_types as $type ) {
				delete_option( 'mw_wc_qbo_sync_first_sync_' . $type );
			}
		}
	}

	/**
	 * Persist the last known WP identity email so anonymous WP-Cron runs
	 * can write to the same Mixpanel profile as interactive requests.
	 * Scoped to the license account so a re-licensed/handed-over site never
	 * routes cron writes to the previous owner's profile.
	 *
	 * The stored value carries a real admin email address. Anything that collects
	 * mw_wc_qbo_sync_% options in bulk must therefore exclude
	 * mw_wc_qbo_sync_mxp_last_identity, or it ships that address off-site: the Pulse
	 * daily snapshot did exactly that until the option was added to $excluded_settings
	 * in class-myworks-wc-qbo-sync-pulse-integration.php. Keep that exclusion, and add
	 * one to any new bulk collector. Refs #419
	 *
	 * @param string $email      Logged-in WP user email
	 * @param string $account_id Current license account id
	 */
	private static function remember_identity_email( $email, $account_id ) {
		if ( empty( $email ) ) {
			return;
		}
		$stored = get_option( 'mw_wc_qbo_sync_mxp_last_identity', array() );
		if ( ! is_array( $stored ) || ! isset( $stored['email'] ) || $stored['email'] !== $email || ! isset( $stored['account_id'] ) || $stored['account_id'] !== $account_id ) {
			update_option( 'mw_wc_qbo_sync_mxp_last_identity', array( 'account_id' => $account_id, 'email' => $email ), false );
		}
	}

	/**
	 * Identity email for Mixpanel profile writes: the logged-in user's email,
	 * falling back to the last persisted one in user-less contexts (WP-Cron),
	 * so cron writes land on the SAME profile as interactive events.
	 *
	 * @return string Email, or '' when no identity has been seen yet or the
	 *                persisted one belongs to a different license account
	 */
	private static function get_identity_email() {
		$user_data = self::get_user_data();
		if ( ! empty( $user_data['wpUserEmail'] ) ) {
			return $user_data['wpUserEmail'];
		}
		$stored = get_option( 'mw_wc_qbo_sync_mxp_last_identity', array() );
		if ( is_array( $stored ) && isset( $stored['email'], $stored['account_id'] ) && $stored['account_id'] === $user_data['accountId'] ) {
			return (string) $stored['email'];
		}
		return '';
	}

	/**
	 * Normalize a stored option value ('true'/'false' strings, '1', 1, etc.) to a real boolean
	 *
	 * @param mixed $value Stored option value
	 * @return bool
	 */
	private static function opt_bool( $value ) {
		return filter_var( (string) $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Check whether a comma-separated option list contains an item (case-insensitive)
	 *
	 * @param string $csv  Comma-separated stored value
	 * @param string $item Token to look for
	 * @return bool
	 */
	private static function csv_has( $csv, $item ) {
		$parts = array_map( 'trim', explode( ',', (string) $csv ) );
		foreach ( $parts as $part ) {
			if ( 0 === strcasecmp( $part, $item ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build the sync-config snapshot (setting_* keys shared across MyWorks products).
	 * Keys must match the cross-product Mixpanel schema exactly - never rename them.
	 * Booleans/enums only - no PII or secrets.
	 *
	 * @return array
	 */
	private static function get_settings_snapshot() {
		// Order sync type - Invoice default; Estimate overrides SalesReceipt,
		// matching get_order_sync_to_qbo_as(); Per Role mode reported as such.
		$order_sync_as = 'Invoice';
		if ( self::opt_bool( get_option( 'mw_wc_qbo_sync_order_as_sales_receipt', '' ) ) ) {
			$order_sync_as = 'SalesReceipt';
		}
		if ( self::opt_bool( get_option( 'mw_wc_qbo_sync_order_as_estimate', '' ) ) ) {
			$order_sync_as = 'Estimate';
		}
		if ( 'Per Role' === get_option( 'mw_wc_qbo_sync_order_qbo_sync_as', '' ) ) {
			$order_sync_as = 'Per Role';
		}

		$push_enabled = self::opt_bool( get_option( 'mw_wc_qbo_sync_rt_push_enable', '' ) );
		$push_items   = get_option( 'mw_wc_qbo_sync_rt_push_items', '' );

		$pull_master = self::opt_bool( get_option( 'mw_wc_qbo_sync_pull_enable', '' ) );
		$pull_items  = get_option( 'mw_wc_qbo_sync_webhook_items', '' );

		$pull_inventory = $pull_master && self::csv_has( $pull_items, 'Inventory' );
		$pull_pricing   = $pull_master && self::csv_has( $pull_items, 'Pricing' );
		$pull_payments  = $pull_master && self::csv_has( $pull_items, 'Payment' );
		$pull_cost      = $pull_master && self::opt_bool( get_option( 'mw_wc_qbo_sync_os_cost_fp_update', '' ) );

		return array(
			'setting_order_sync_as'           => $order_sync_as,
			// 'Invoice' is the stored token for the Order entity in rt_push_items
			'setting_autosync_push_orders'    => $push_enabled && self::csv_has( $push_items, 'Invoice' ),
			'setting_autosync_push_products'  => $push_enabled && self::csv_has( $push_items, 'Product' ),
			'setting_autosync_push_customers' => $push_enabled && self::csv_has( $push_items, 'Customer' ),
			// Inventory pushes in real time unconditionally (check_if_real_time_push_enable_for_item)
			'setting_autosync_push_inventory' => true,
			'setting_autosync_push_interval'  => (string) get_option( 'mw_wc_qbo_sync_queue_cron_interval_time', '' ),
			'setting_autosync_pull_inventory' => $pull_inventory,
			'setting_autosync_pull_pricing'   => $pull_pricing,
			'setting_autosync_pull_cost'      => $pull_cost,
			'setting_autosync_pull_payments'  => $pull_payments,
			'setting_autosync_pull_interval'  => (string) get_option( 'mw_wc_qbo_sync_auto_pull_interval', '' ),
			'setting_autosync_pull_enabled'   => ( $pull_inventory || $pull_pricing || $pull_cost || $pull_payments ),
		);
	}

	/**
	 * Send the settings snapshot to the user's Mixpanel profile.
	 * Runs on Settings: Saved and on the daily cron so the active base stays current.
	 */
	public static function send_settings_snapshot() {
		$mixpanel = self::get_mixpanel_instance();
		if ( empty( $mixpanel ) ) {
			return;
		}

		$user_email = self::get_identity_email();
		if ( empty( $user_email ) ) {
			return;
		}

		try {
			$mixpanel->people->set( $user_email, self::get_settings_snapshot(), 0 );
		} catch ( Exception $e ) {
			// Profile snapshot error silently
		}
	}

	/**
	 * Clean up on plugin deactivation
	 */
	public static function deactivate() {
		self::track_event( 'Plugin: Deactivated', array() );
		wp_clear_scheduled_hook( 'mwqs_mxp_daily' );
		delete_option( 'mw_wc_qbo_sync_mxp_last_identity' );
	}
}
