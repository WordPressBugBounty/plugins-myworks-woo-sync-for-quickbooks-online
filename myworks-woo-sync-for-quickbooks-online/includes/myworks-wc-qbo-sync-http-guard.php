<?php
/**
 * Transport guards for outbound QuickBooks Online / MyWorks Dash calls.
 *
 * Intuit and the MyWorks dashboard both go down from time to time. With no
 * bounds, a stalled endpoint holds the PHP worker for the whole request, and
 * because the global $MSQS_QL is built on every wp-admin request (and on
 * front-end requests that touch a sync hook) the outage takes the store's front
 * and back end down with it. Refs #425.
 *
 * Two guards live here:
 *
 *  - Request-aware cURL timeouts. A page render must never wait as long as a
 *    background export legitimately may, so the two get different budgets.
 *  - A short-lived circuit breaker. Without it an outage costs one slow request
 *    per page view; with it, it costs one slow request per cooldown window.
 *
 * Both are plain functions, guarded by function_exists() at every call site, so
 * the bundled QuickBooks library keeps working on paths that never load this
 * file.
 *
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seconds an interactive page render may spend on one outbound call.
 *
 * Deliberately short. A human is watching a blank screen for the whole of it.
 */
if ( ! defined( 'MW_QBO_SYNC_HTTP_INTERACTIVE_CONNECTTIMEOUT' ) ) {
	define( 'MW_QBO_SYNC_HTTP_INTERACTIVE_CONNECTTIMEOUT', 5 );
}
if ( ! defined( 'MW_QBO_SYNC_HTTP_INTERACTIVE_TIMEOUT' ) ) {
	define( 'MW_QBO_SYNC_HTTP_INTERACTIVE_TIMEOUT', 20 );
}

/**
 * Seconds a background request may spend on one outbound call.
 *
 * Kept at the pre-existing values: a bulk invoice or product push can
 * legitimately run long, and cutting it short would strand a transaction in
 * QBO with no local record (the #360 failure mode).
 */
if ( ! defined( 'MW_QBO_SYNC_HTTP_BACKGROUND_CONNECTTIMEOUT' ) ) {
	define( 'MW_QBO_SYNC_HTTP_BACKGROUND_CONNECTTIMEOUT', 15 );
}
if ( ! defined( 'MW_QBO_SYNC_HTTP_BACKGROUND_TIMEOUT' ) ) {
	define( 'MW_QBO_SYNC_HTTP_BACKGROUND_TIMEOUT', 120 );
}

/** How long the breaker stays open after a transport failure, in seconds. */
if ( ! defined( 'MW_QBO_SYNC_API_DOWN_TTL' ) ) {
	define( 'MW_QBO_SYNC_API_DOWN_TTL', 5 * MINUTE_IN_SECONDS );
}

if ( ! function_exists( 'mw_wc_qbo_sync_is_interactive_request' ) ) {
	/**
	 * Is a human waiting on this request to paint?
	 *
	 * Interactive means a page render: a front-end view or a wp-admin screen.
	 * Everything else - cron, AJAX, REST, WP-CLI, and our own webhook and
	 * deposit-cron endpoints - is background work that is allowed to be slow.
	 *
	 * @return bool
	 */
	function mw_wc_qbo_sync_is_interactive_request() {
		if ( defined( 'MW_QBO_SYNC_BACKGROUND_REQUEST' ) && MW_QBO_SYNC_BACKGROUND_REQUEST ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return false;
		}
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return false;
		}
		// Kept as a backstop, but it cannot be relied on alone: WordPress defines
		// REST_REQUEST inside rest_api_loaded(), hooked to parse_request, which
		// fires long after plugins load. By the time the constant exists the admin
		// class has already built $MSQS_QL and any call made during that window has
		// already picked a timeout budget - so a REST request used to read as
		// interactive for its whole early phase. Detected by route below instead.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}

		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			return ! mw_wc_qbo_sync_uri_is_background_route( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		}

		return true;
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_uri_is_background_route' ) ) {
	/**
	 * Does this request URI name a route that is background work?
	 *
	 * Split out from mw_wc_qbo_sync_is_interactive_request() so the route matching
	 * is testable on its own, and matched against the right URI component:
	 * matching loosely over the whole URI misclassifies ordinary admin requests
	 * that merely carry a REST-looking value in the query string, and any admin
	 * page treated as background would take the 120s budget and ignore an open
	 * breaker - the opposite of what the split is for.
	 *
	 * @param string $uri Raw request URI, path and query.
	 * @return bool True when the request should be treated as background.
	 */
	function mw_wc_qbo_sync_uri_is_background_route( $uri ) {
		$parts = explode( '?', (string) $uri, 2 );
		$path  = $parts[0];
		$query = isset( $parts[1] ) ? $parts[1] : '';

		$args = array();
		if ( '' !== $query ) {
			// Parse rather than pattern-match, so an encoded key (rest%5Froute) and
			// a repeated key resolve exactly the way PHP and WordPress will resolve
			// them when they read the query var.
			wp_parse_str( $query, $args );
		}

		// Our public endpoints are reachable both as a rewritten .php filename and
		// as an index.php query var. Compare the filename against the last path
		// segment, so a suffixed path cannot pass for the endpoint.
		$endpoint_files = array(
			'myworks-wc-qbo-sync-public-qbo-webhooks.php',
			'myworks-wc-qbo-sync-public-deposit-cron.php',
		);

		if ( in_array( basename( $path ), $endpoint_files, true ) ) {
			return true;
		}

		if ( isset( $args['mw_qbo_sync_public_qbo_webhooks'] ) || isset( $args['mw_qbo_sync_public_deposit_cron'] ) ) {
			return true;
		}

		// A REST route, recognised without waiting for REST_REQUEST. Plain
		// permalinks pass ?rest_route=.
		//
		// Deliberately plain empty(), matching rest_api_loaded() exactly - it gates
		// on empty( $wp->query_vars['rest_route'] ) and nothing else. Do not add
		// trimming or normalising here: "/" and "///" are REST requests to
		// WordPress, and "0" is not, so anything cleverer than empty() diverges.
		if ( ! empty( $args['rest_route'] ) ) {
			return true;
		}

		// Pretty permalinks use the /wp-json/ prefix. Matched against the path
		// only: a redirect_to or _wp_http_referer value carrying a REST URL is
		// still an ordinary admin request.
		//
		// rest_get_url_prefix() is available this early (wp-settings.php loads
		// rest-api.php at line 317, plugins at 582), though a filter registered by
		// a later plugin would not be seen yet - hence the REST_REQUEST backstop.
		$rest_prefix = function_exists( 'rest_get_url_prefix' ) ? (string) rest_get_url_prefix() : 'wp-json';
		$rest_prefix = trim( $rest_prefix, '/' );

		if ( '' !== $rest_prefix && preg_match( '#/' . preg_quote( $rest_prefix, '#' ) . '(/|$)#', $path ) ) {
			return true;
		}

		return false;
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_http_connecttimeout' ) ) {
	/**
	 * Connect timeout for this request, in seconds.
	 *
	 * An explicit MW_QBO_SYNC_HTTP_CONNECTTIMEOUT in wp-config always wins, so a
	 * site that already tuned this keeps its value.
	 *
	 * @return int
	 */
	function mw_wc_qbo_sync_http_connecttimeout() {
		if ( defined( 'MW_QBO_SYNC_HTTP_CONNECTTIMEOUT' ) ) {
			return (int) MW_QBO_SYNC_HTTP_CONNECTTIMEOUT;
		}

		return mw_wc_qbo_sync_is_interactive_request()
			? (int) MW_QBO_SYNC_HTTP_INTERACTIVE_CONNECTTIMEOUT
			: (int) MW_QBO_SYNC_HTTP_BACKGROUND_CONNECTTIMEOUT;
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_http_timeout' ) ) {
	/**
	 * Total timeout for this request, in seconds.
	 *
	 * @return int
	 */
	function mw_wc_qbo_sync_http_timeout() {
		if ( defined( 'MW_QBO_SYNC_HTTP_TIMEOUT' ) ) {
			return (int) MW_QBO_SYNC_HTTP_TIMEOUT;
		}

		return mw_wc_qbo_sync_is_interactive_request()
			? (int) MW_QBO_SYNC_HTTP_INTERACTIVE_TIMEOUT
			: (int) MW_QBO_SYNC_HTTP_BACKGROUND_TIMEOUT;
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_curl_errno_is_transport_failure' ) ) {
	/**
	 * Does this cURL error number mean we never got an answer at all?
	 *
	 * Only these trip the breaker. An HTTP 401 or 403 is a real authorisation
	 * problem that must keep surfacing to the user on every request - suppressing
	 * it behind a "temporarily unavailable" notice would hide a broken connection.
	 *
	 * A failed TLS handshake counts: certificate verification failing means we
	 * never got an authenticated answer, same category as CURLE_SSL_CONNECT_ERROR.
	 * That is the Windows/IIS no-CA-bundle case, which would otherwise retry on
	 * every page load.
	 *
	 * @param int $errno cURL error number.
	 * @return bool
	 */
	function mw_wc_qbo_sync_curl_errno_is_transport_failure( $errno ) {
		$transport_errors = array(
			5,  // CURLE_COULDNT_RESOLVE_PROXY.
			6,  // CURLE_COULDNT_RESOLVE_HOST.
			7,  // CURLE_COULDNT_CONNECT.
			28, // CURLE_OPERATION_TIMEDOUT.
			35, // CURLE_SSL_CONNECT_ERROR.
			51, // CURLE_SSL_PEER_CERTIFICATE - libcurl < 7.62.
			52, // CURLE_GOT_NOTHING.
			55, // CURLE_SEND_ERROR.
			56, // CURLE_RECV_ERROR.
			60, // CURLE_PEER_FAILED_VERIFICATION.
		);

		return in_array( (int) $errno, $transport_errors, true );
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_api_down_transient_key' ) ) {
	/**
	 * Transient key for one service's breaker.
	 *
	 * @param string $service 'qbo' or 'dash'.
	 * @return string
	 */
	function mw_wc_qbo_sync_api_down_transient_key( $service ) {
		return 'mw_wc_qbo_sync_api_down_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $service ) );
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_api_trip' ) ) {
	/**
	 * Open the breaker for a service after a transport failure.
	 *
	 * @param string $service 'qbo' or 'dash'.
	 * @return void
	 */
	function mw_wc_qbo_sync_api_trip( $service ) {
		set_transient( mw_wc_qbo_sync_api_down_transient_key( $service ), 1, MW_QBO_SYNC_API_DOWN_TTL );
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_api_clear' ) ) {
	/**
	 * Close the breaker - the service answered us.
	 *
	 * @param string $service 'qbo' or 'dash'.
	 * @return void
	 */
	function mw_wc_qbo_sync_api_clear( $service ) {
		delete_transient( mw_wc_qbo_sync_api_down_transient_key( $service ) );
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_api_is_down' ) ) {
	/**
	 * Should this request skip calling the service entirely?
	 *
	 * Only interactive requests honour the breaker. Background work always
	 * attempts the call: it is allowed to be slow, and it is what discovers that
	 * the service has recovered and clears the breaker for everyone else.
	 *
	 * @param string $service 'qbo' or 'dash'.
	 * @return bool
	 */
	function mw_wc_qbo_sync_api_is_down( $service ) {
		if ( ! mw_wc_qbo_sync_is_interactive_request() ) {
			return false;
		}

		return ( false !== get_transient( mw_wc_qbo_sync_api_down_transient_key( $service ) ) );
	}
}

if ( ! function_exists( 'mw_wc_qbo_sync_note_curl_result' ) ) {
	/**
	 * Record the outcome of one cURL call against a service's breaker.
	 *
	 * Call this after every curl_exec() against QBO or the dashboard.
	 *
	 * @param string $service 'qbo' or 'dash'.
	 * @param int    $errno   curl_errno() result.
	 * @return void
	 */
	function mw_wc_qbo_sync_note_curl_result( $service, $errno ) {
		if ( mw_wc_qbo_sync_curl_errno_is_transport_failure( $errno ) ) {
			mw_wc_qbo_sync_api_trip( $service );
			return;
		}

		// Any HTTP response at all - including 4xx and 5xx - means the endpoint is
		// reachable, so the breaker has no business staying open.
		if ( ! $errno ) {
			mw_wc_qbo_sync_api_clear( $service );
		}
	}
}
