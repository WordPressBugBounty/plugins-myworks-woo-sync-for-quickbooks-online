<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Fired during plugin activation
 *
 * @link       http://myworks.design/software/wordpress/woocommerce/myworks-wc-qbo-sync
 * @since      1.0.0
 *
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 */

/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @since      1.0.0
 * @package    MyWorks_WC_QBO_Sync
 * @subpackage MyWorks_WC_QBO_Sync/includes
 * @author     My Works <support@myworks.design>
 */

if( !defined( "QUICKBOOKS_BASEDIR" )){
	require_once plugin_dir_path( __FILE__ ) . 'lib/quickbooks-lib/QuickBooks.php';
}

require_once plugin_dir_path( __FILE__ ) . 'sync-functions/helpers/ValidateOrderLineItems.php';

class MyWorks_WC_QBO_Sync_QBO_Lib {
	/**
	 * True only while a pull is writing a product through the WooCommerce CRUD.
	 *
	 * Static because the product-save hooks run on the admin class, which holds its own
	 * instance of this one. See set_wc_product_mpn() and mw_qbo_wc_product_save(). Refs #464
	 *
	 * @var bool
	 */
	public static $mw_qbo_sync_pull_writing_product = false;

	/**
	 * Variable parents a pull has queued for WooCommerce's deferred sync.
	 *
	 * Saving a variation calls maybe_defer_product_sync(), which queues the parent, and
	 * WooCommerce syncs it on 'shutdown' - by which time the flag above is long cleared, so
	 * the parent's own save() would reach the push hooks. The ids stay suppressed for the
	 * rest of the request: a pull is not also an admin edit of the same product. Refs #464
	 *
	 * @var int[]
	 */
	public static $mw_qbo_sync_pull_deferred_parents = array();

	protected $Context;
	protected $realm;

	protected $IPP;

	protected $creds;
	protected $is_connected;

	protected $mw_wc_qbo_sync_plugin_options = [];

	/**
	 * #401 item 4: request-scoped cache of the options bundle, shared across QBO_Lib
	 * instances so repeated construction doesn't re-query wp_options. Flushed on any
	 * mw_wc_qbo_sync_* option write so reconstructing QBO_Lib still yields fresh values.
	 *
	 * @var array|null
	 */
	protected static $mw_wc_qbo_sync_options_cache = null;

	/**
	 * Whether the option-cache flush hooks have been registered this request.
	 *
	 * @var bool
	 */
	protected static $mw_wc_qbo_sync_options_cache_hooked = false;

	protected $qbo_company_preferences = false;
	protected $qbo_company_info = false;
	var $qbo_query_limit = 1000;

	// Why a refresh stopped during this request, for the screen that asked for it. Set only on
	// failure and never cleared, so a caller that refreshes customers and then products in one
	// request still sees the customer failure. Refs #466
	var $last_refresh_error = '';

	// Set by the save_all_* list readers: true when the last one could not read its whole
	// list. Reset at the start of each of them, so it describes that call only. Refs #466
	var $last_list_read_failed = false;

	protected $quickbooks_connection_dashboard_url='https://app.myworks.software';
	public $mwqbosession = null;

	/** Failures accumulated during the current get_wc_order_details_from_order() call. */
	public $line_item_failures = array();

	/** Per-instance cache for Map > Rules lookups (loaded once per order sync). */
	protected $_line_item_rules_cache = null;

	/**
	 * Per-order accumulator for the first non-empty dimension/location id encountered during
	 * line-item / shipping / coupon / fee resolution. Used at sync time to populate
	 * setDepartmentRef on the transaction header for non-IES (Plus/Advanced) companies with
	 * TrackDepartments enabled — QBO API only accepts Department at the transaction level for
	 * Invoice/SalesReceipt/Estimate/RefundReceipt. Reset per order in
	 * get_wc_order_details_from_order().
	 */
	protected $_first_txn_dimension_id = '';

	public function __construct($queue_conn=false,$oauth2_refresh=false,$lite_connection=true, $connection_page=false){
		/**/
		if($this->use_php_session()){
			if(!session_id() && $this->is_allow_php_session()) {
				session_start();
			}
		}else{
			#Wc Session initialize
			if($queue_conn){
				$this->initialize_session();
			}
			#
		}		
		
		if(!$this->mw_wc_qbo_sync_plugin_options || empty($this->mw_wc_qbo_sync_plugin_options)){
			$this->set_plugin_options();
			//
			if(!$this->option_checked('mw_wc_qbo_sync_customer_qbo_check')){
				update_option('mw_wc_qbo_sync_customer_qbo_check','true');
			}
			
			/**/
			if(!$this->option_checked('mw_wc_qbo_sync_ord_sa_new_pr_pg_fnct')){
				if(get_option('mw_wc_qbo_sync_order_as_sales_receipt') == 'true'){
					update_option('mw_wc_qbo_sync_order_qbo_sync_as','SalesReceipt');
				}				
				update_option('mw_wc_qbo_sync_ord_sa_new_pr_pg_fnct','true');
			}
		}
		#$this->_p($this->mw_wc_qbo_sync_plugin_options);
		# This constructor runs on every wp-admin request (see the admin class
		# constructor) and on front-end requests that touch a sync hook, so when QBO
		# or the dashboard is unreachable it is what takes the store down. While a
		# breaker is open we stay local for the calls that target that service.
		#
		# The two services are tracked separately on purpose: the dashboard going
		# down says nothing about Intuit, and credentials are cached locally for
		# seven days, so a dash outage must not suppress a healthy QBO connection.
		# Refs #425.
		$check_oauth2_refresh = false;
		if(($queue_conn || !$this->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')) && ($oauth2_refresh || ($this->Context=='' && $this->realm==''))){
			if(!$this->api_breaker_open('dash',$connection_page) && $this->check_oauth2_refresh()){
				$check_oauth2_refresh = true;
				$this->refresh_server_oauth2_connection();
			}
			$this->creds(false,$check_oauth2_refresh);
			# A lite connect is local-only: it loads stored creds and builds the IPP
			# context without a single HTTP call, so is_connected() keeps reporting
			# the last known good state instead of a misleading "Not Connected".
			$lite = $this->api_breaker_open('qbo',$connection_page)?true:$lite_connection;
			$this->connect($lite,$connection_page);
		}

		# Re-read the breaker rather than reusing a reading taken at the top of this
		# method: creds() and connect() above can trip it themselves, and on a cold
		# preferences/company-info cache a stale "closed" reading stacks two more
		# timeouts onto this same page render.
		if(!$this->api_breaker_open('qbo',$connection_page)){
			if($this->is_connected() && !$this->qbo_company_preferences){
				$this->get_qbo_company_preferences();
			}

			if($this->is_connected() && !$this->qbo_company_info){
				$this->set_qbo_company_info();
			}
		}

	}
	
	#Debug Function
	public function debug(){
		
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			/*
			$date_whr = " AND `{date}` >= now() - INTERVAL 30 DAY ";
			$wc_paymentmethod = "stripe";
			$payment_cur = "USD";
			$single_pmnt_id = 0;
			$deposit_date_field = 'post_date';
			var_dump($this->get_wc_deposit_payment_list($date_whr,$wc_paymentmethod,$payment_cur,$single_pmnt_id,$deposit_date_field));
			var_dump($this->get_wc_deposit_sr_order_list($date_whr,$wc_paymentmethod,$payment_cur,0,'post_date'));*/

			// Github issue 269 cron utc time triggering
			/*global $wpdb;

			$gateways = array('stripe');
			$currency = array('USD');
			$single_pmnt_id = 0;

			$p_map_whr = '';
			if(is_array($gateways) && !empty($gateways)){
				$pgm_str = '';
				foreach($gateways as $gt){
					if($gt!=''){
						$gt = esc_sql($gt);
						$pgm_str.="'{$gt}',";
					}
				}
				if($pgm_str!=''){
					$pgm_str = substr($pgm_str,0,-1);
					$p_map_whr = " AND `wc_paymentmethod` IN ($pgm_str)";
				}

			}
			$ibs_whr = ' AND `individual_batch_support` = 0 ';

			if(is_array($currency) && !empty($currency)){
				$pgm_str = '';
				foreach($currency as $gt){
					if($gt!=''){
						$gt = esc_sql($gt);
						$pgm_str.="'{$gt}',";
					}
				}
				if($pgm_str!=''){
					$pgm_str = substr($pgm_str,0,-1);
					$p_map_whr.= " AND `currency` IN ($pgm_str)";
				}
			}

			$table = $wpdb->prefix . 'mw_wc_qbo_sync_paymentmethod_map';
			if (strpos($table, $wpdb->prefix) === 0) {
				$p_maps_q = "SELECT * FROM `{$table}` WHERE `id` >0 AND `enable_payment` = 1 AND `qbo_account_id` > 0 AND `enable_batch` = 1 {$ibs_whr} AND `wc_paymentmethod` !='' {$p_map_whr}";
			} else {
				$p_maps_q = "";
			}

			$p_maps_data = $this->get_data($p_maps_q);

			$ospg = (!$single_pmnt_id && $this->get_option('mw_wc_qbo_sync_order_qbo_sync_as') == 'Per Gateway')?true:false;

			if(is_array($p_maps_data) && !empty($p_maps_data)){
				foreach($p_maps_data as $pmd){
					$total_deposit_amnt = 0;
					$total_pmnt_amnt = 0;
					$total_txn_fee = 0;

					$today = $this->now('Y-m-d');
					$day_name = strtolower($this->now('l'));

					$wc_paymentmethod = $pmd['wc_paymentmethod'];
					//
					$pg_osa = $pmd['order_sync_as'];
					$pg_npd = false;
					if($ospg && $pg_osa == 'Estimate'){
						$pg_npd = true;
						continue;
					}
					
					$is_dps_dt_applied = false;
					//New Changes
					$deposit_cron_sch = $pmd['deposit_cron_sch'];
					$is_d_daily = (empty($deposit_cron_sch) || $deposit_cron_sch == 'Daily')?true:false;
					//
					$deposit_cron_utc = $pmd['deposit_cron_utc'];
					$wp_timezone = $this->get_sys_timezone();
					
					//
					$cdi_hr = 24;
					$cdi_d = 1;
					if(!empty($deposit_cron_utc) && !empty($wp_timezone)){
						$utc_now = new DateTime();
						$utc_now->setTimezone(new DateTimeZone('UTC'));
						$utc_date = $utc_now->format('Y-m-d');
						$utc_date_time = $utc_date.' '.$deposit_cron_utc.':00';						
						
						$wp_date_time_c = $this->converToTz($utc_date_time,$wp_timezone,'UTC');
						//
						if(!$is_d_daily){
							//$dn_c = date('l',strtotime($wp_date_time_c));
							$dn_c = $this->now('l');
							if($deposit_cron_sch != $dn_c){
								continue;
							}
							
							$cdi_hr = 168;
						}
						
						$last_24_hour_dt = date('Y-m-d H:i:s', strtotime('-'.$cdi_hr.' hours', strtotime($wp_date_time_c)));
						if(!empty($last_24_hour_dt)){							
							$date_whr = " AND `{date}` >= '{$last_24_hour_dt}' AND `{date}` <= '{$wp_date_time_c}' ";
							$is_dps_dt_applied = true;
						}						
					}
					
					if(!$is_dps_dt_applied){
						$date_whr = " AND `{date}` >= now() - INTERVAL {$cdi_d} DAY ";
					}					
					
					$lump_weekend_batches = (int) $pmd['lump_weekend_batches'];
					//
					if(!$is_d_daily){
						$lump_weekend_batches = false;
					}
					
					if($lump_weekend_batches){
						if($day_name=='saturday'){
							continue;
						}
						if($day_name=='sunday'){
							continue;
						}
						
						if($day_name=='monday'){
							if(!$is_dps_dt_applied){
								$date_whr = " AND `{date}` >= now() - INTERVAL 3 DAY ";
							}else{
								$last_72_hour_dt = date('Y-m-d H:i:s', strtotime('-72 hours', strtotime($wp_date_time_c)));
								$date_whr = " AND `{date}` >= '{$last_72_hour_dt}' AND `{date}` <= '{$wp_date_time_c}' ";
							}
							
						}
					}
					
					$pmap_currency = $pmd['currency'];
					$payment_cur = $pmap_currency;
					$cur_rate = 1;

					$wc_inv_ids = array();
					$wc_pmnt_ids = array();

					$wc_inv_ids_int = array();
					$wc_pmnt_ids_int = array();
					
					$ps_order_status = trim($pmd['ps_order_status']);
					$deposit_date_field = trim($pmd['deposit_date_field']);

					var_dump($date_whr);

					$p_list_arr = array();
					if($ps_order_status!=''){
						continue;
						//$p_list_arr = $this->get_wc_deposit_os_payment_list($date_whr,$wc_paymentmethod,$payment_cur,$ps_order_status,$single_pmnt_id);
					}else{
						if($ospg && $pg_osa == 'SalesReceipt'){
							$pg_npd = true;
							$p_list_arr = $this->get_wc_deposit_sr_order_list($date_whr,$wc_paymentmethod,$payment_cur,0,$deposit_date_field);
						}else{
							$p_list_arr = $this->get_wc_deposit_payment_list($date_whr,$wc_paymentmethod,$payment_cur,$single_pmnt_id,$deposit_date_field);
						}					
					}

					var_dump($p_list_arr);
				}
			}*/
			
			//$this->_p($this->get_qbo_company_info('is_category_enabled'),true);
			
			/*
			$invoiceService = new QuickBooks_IPP_Service_Invoice();
			$invoices = $invoiceService->query($Context,$realm ,"SELECT * FROM Invoice WHERE DocNumber = '1091' ");			
			$this->_p($invoices,true);
			*/			
			
			/*
			$ItemService = new QuickBooks_IPP_Service_Item();
			$sql = "SELECT * FROM Item WHERE Type = 'Group' ";
			$items = $ItemService->query($Context, $realm, $sql);
			$this->_p($items);
			*/

			//$this->_p($this->is_plugin_active('woocommerce-measurement-price-calculator'),true);
			//$this->_p($this->qbo_company_preferences);
			//$this->_p($this->get_qbo_group_product_details(34));
			//$this->Cron_Deposit(array('stripe'),'0',array('USD'));
			//$this->Cron_Deposit_Sr(array('stripe'),0,array('USD'));
			//$this->_p($this->get_qbo_company_setting('ClassTrackingPerTxnLine'),true);
			//$prf = $this->qbo_company_preferences;
			//$this->_p($prf);

			//CDC Test

			/*
			$interval_mins = 30;
			$now = new DateTime('', new DateTimeZone('America/Los_Angeles'));
			$datetime = $now->format('Y-m-d H:i:s');
			$datetime = date('Y-m-d H:i:s',strtotime("-{$interval_mins} minutes",strtotime($datetime)));
			$timestamp = date('Y-m-d', strtotime($datetime)) . 'T' . date('H:i:s', strtotime($datetime));

			$cdc_objects = array('Item');

			$CDCService = new QuickBooks_IPP_Service_ChangeDataCapture();
			$cdc = $CDCService->cdc($Context, $realm, $cdc_objects,	$timestamp);

			$this->_p($cdc);
			$this->_p($CDCService->lastRequest());
			$this->_p($CDCService->lastResponse());
			*/
			//$this->_p($this->db_check_get_fields_details());

			/*
			$wc_inv_id = 23765;//642
			$order = get_post($wc_inv_id);
			$invoice_data = $this->get_wc_order_details_from_order($wc_inv_id,$order);
			//$this->_p($invoice_data);
			$this->AddInvoice($invoice_data);
			*/
			
			
			//$this->_p($this->is_wc_deposit_pmnt_order($invoice_data));
			
			
			//$df_txt = '';
			//echo $this->get_wc_fee_qbo_product($df_txt,'',$invoice_data);
			//$this->_p($_SESSION);
			//$this->_p($this->get_wc_order_details_from_order(1961,get_post(1961)));
			//$this->qbo_functionality_after_pugin_activation();
			
			/*
			$q_prf = new QuickBooks_IPP_Service_Preferences();
			$prf = $this->qbo_company_preferences;
			$prf->getSalesFormsPrefs()->setAllowDiscount('true');
			$prf->getSalesFormsPrefs()->setAllowShipping('true');
			
			if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countCustomField()){
				$prf->getSalesFormsPrefs()->unsetCustomField();
			}
			
			if($prf->countVendorAndPurchasesPrefs() && $prf->getVendorAndPurchasesPrefs()->countPOCustomField()){
				$prf->getVendorAndPurchasesPrefs()->unsetPOCustomField();
			}
			
			if($prf->countMetaData()){
				$prf->unsetMetaData();
			}
			
			//$this->_p($prf);
			if($resp = $q_prf->update($Context, $realm, $prf->getId(), $prf)){
			
			}else{
				$res_err = $q_prf->lastError($Context);				
				echo 'Error:<br>';
				echo esc_html($res_err);
				echo '<br>';
				echo 'Request:<br>';
				echo esc_html($this->get_IPP()->lastRequest());
				echo '<br>';
				echo 'Response:<br>';
				echo esc_html($this->get_IPP()->lastResponse());				
			}
			*/

			//$invoice_data = $this->get_wc_order_details_from_order(23580,get_post(23580));
			//$this->AddPurchaseOrder($invoice_data);
			//$this->AddInvoice($invoice_data);			
			//$this->_p($this->get_qb_category_option_arr());
			//$this->_p($this->qbo_get_customer_sales_term(5));
			#$this->Pull_Product_Image(31,1);
			
			/*
			echo 'Product Image Push Test';
			$wpid = 23663;
			$p_m_img_a = wp_get_attachment_image_src( get_post_thumbnail_id($wpid),'single-post-thumbnail');
			$p_m_img_url = (is_array($p_m_img_a) && !empty($p_m_img_a))?$p_m_img_a[0]:'';
			$this->PushProductImg(67,array('wc_product_id'=>$wpid,'p_m_img_url'=>$p_m_img_url));
			*/
			
			/*
			$Attachable = new QuickBooks_IPP_Object_Attachable();
			$AttachableRef = new QuickBooks_IPP_Object_AttachableRef();
			
			$AttachableRef->setEntityRef("{-50}");
			$AttachableRef->setEntityRef_type('Item');			
			$AttachableRef->setIncludeOnSend('false');
			
			$Attachable->addAttachableRef($AttachableRef);
			$Attachable->set('sparse','false');
			$Attachable->set('domain','QBO');
			#$this->_p($Attachable);
			#$xml = $Attachable->asXML();
			
			#echo '<textarea style="border:none; width:80%; height:200px;">';
			#echo $xml;
			#echo '</textarea>';
			*/			
			
			
			/*
			echo 'Testing...';
			echo '<br>';
			$qbp_id = 64;
			$AttachableService = new QuickBooks_IPP_Service_Attachable();
			#$AQ = "SELECT * FROM Attachable WHERE AttachableRef.EntityRef.Type = 'Item' and AttachableRef.EntityRef.value = '{$qbp_id}'";
			$AQ = "SELECT * FROM Attachable WHERE Id='5100000000000630327'";
			
			$Attachables = $AttachableService->query($Context,$realm,$AQ);
			echo $AQ;
			$this->_p($Attachables);
			*/
			
			#$r = $this->check_attachable_exists_by_entity(68,'Item',true);
			#$this->_p($r);
			#echo 'PushOrderDocument';
			
			/*
			$this->PushOrderDocument(
				289,
				'Invoice',
				array('ord_doc_sync_test_f'=>'https://qbonline.myworks.dev/wp-content/uploads/2022/10/pexels-katie-burandt-1212693-scaled.jpg'),
				$this->get_cf_map_data(),
				$this->get_cf_map_data(true)
			);
			*/

			/*
			$data = $this->get_wc_order_details_from_order(23747,get_post(23747 ));
			$data['qbo_customerid'] = 85;
			if($this->is_sync_estimate_payment($data)){
				$this->PushEstimatePayment($data);
			}
			*/
		}
		
		//$this->_p($this->get_wc_booking_dtls(576));
		//$this->_p($this->get_compt_plugin_license_addons_arr());
		//$this->_p($this->ext_opsl_crypt('Testing','e'));
		//$this->_p($this->ext_opsl_crypt('NXRoem9Hdm1Rc09ldGZOR2dPbDRvdz09','d'));
		//$this->_p($this->get_wc_order_details_from_order(1694,get_post(1694)));
		//$this->_p($this->get_wc_order_details_from_order(1712,get_post(1712)));
		//$this->_p($this->get_wc_order_details_from_order(9858,get_post(9858)));
		//$this->_p($this->get_wc_order_details_from_order(23155,get_post(23154 )));
		//$this->_p($this->get_wc_fee_plugin_check(),true);
		//$this->_p($this->get_qs_catch_all_order_ids());		
		//echo $this->get_cmt_pl_nm_by_pl_dr_fn('','');
		//echo $this->get_variation_name_from_id('XXX','',1808);
		//$this->_p($this->get_woo_ord_number_from_order(1920),true);
		//$this->_p($this->get_order_sync_to_qbo_as(1942));
		//$this->_p($this->get_qbo_customer_email_by_id_from_db(156));
		//$this->_p($this->get_option('mw_wc_qbo_sync_wc_cust_role'));
		
		//$this->_p($this->get_woo_refund_id_from_order_id(23263));
		//echo $this->get_frl_c_qb_tlt_val(array('_billing_country' => 'MQ'));
		//$this->_p($this->get_domain());
		
		$this->test_debug_function();		
	}
	
	/**
	 * HPOS Compatibility Helper Functions
	 * Added for WooCommerce HPOS (High-Performance Order Storage) support
	 */
	
	/**
	 * Check if HPOS is enabled
	 * @return bool
	 */
	private function is_hpos_enabled() {
		return class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil') && 
		       \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Get all legacy order meta data as an array (HPOS compatible).
	 *
	 * @param WC_Order $order WooCommerce order object.
	 * @return array
	 */
	protected function get_legacy_order_meta_array( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return array();
		}

		$legacy_meta = array(
			'_order_key'                    => $order->get_order_key(),
			'_customer_user'                => $order->get_customer_id(),
			'_payment_method'               => $order->get_payment_method(),
			'_payment_method_title'         => $order->get_payment_method_title(),
			'_transaction_id'               => $order->get_transaction_id(),
			'_customer_ip_address'          => $order->get_customer_ip_address(),
			'_customer_user_agent'          => $order->get_customer_user_agent(),
			'_created_via'                  => $order->get_created_via(),
			'_order_version'                => $order->get_version(),
			'_prices_include_tax'           => $order->get_prices_include_tax() ? 'yes' : 'no',
			'is_vat_exempt'                 => $order->get_meta('is_vat_exempt'),
			'_cart_hash'                    => $order->get_cart_hash(),
			'_cart_discount'                => $order->get_discount_total(),
			'_cart_discount_tax'            => $order->get_discount_tax(),
			'_download_permissions_granted' => wc_bool_to_string( (bool) $order->get_download_permissions_granted() ),
			'_recorded_sales'               => wc_bool_to_string( (bool) $order->get_meta('_recorded_sales') ),
			'_recorded_coupon_usage_counts' => wc_bool_to_string( (bool) $order->get_meta('_recorded_coupon_usage_counts') ),
			'_new_order_email_sent'         => $order->get_meta('_new_order_email_sent'),
			'_order_stock_reduced'          => wc_bool_to_string( (bool) $order->get_meta('_order_stock_reduced') ),
			'_edit_lock'                    => $order->get_meta('_edit_lock'),
			'_billing_address_index'        => implode( ' ', $order->get_address( 'billing' ) ),
			'_shipping_address_index'       => implode( ' ', $order->get_address( 'shipping' ) ),
		);

		// Legacy date handling for backward compatibility.
		$date_paid      = $order->get_date_paid();
		$date_completed = $order->get_date_completed();

		$legacy_meta['_paid_date']      = ! is_null( $date_paid ) ? $date_paid->date( 'Y-m-d H:i:s' ) : '';
		$legacy_meta['_completed_date'] = ! is_null( $date_completed ) ? $date_completed->date( 'Y-m-d H:i:s' ) : '';

		return $legacy_meta;
	}

	/**
	 * Generate a legacy meta-style associative array for a given HPOS order.
	 * Uses WooCommerce's internal mapping for long-term compatibility.
	 *
	 * @param WC_Order $order WooCommerce order object (HPOS or legacy).
	 * @return array Legacy-style meta key => value array.
	 */
	public function get_hpos_order_legacy_meta_array($order)
	{
		$legacy_meta = array();

		if (! $order) {
			return $legacy_meta;
		}

		if ($order instanceof WC_Order_Refund) {
			$refund = $order;
			$refund_meta_key_to_props = array(
				'_refund_amount'    => 'amount',
				'_refunded_by'      => 'refunded_by',
				'_refunded_payment' => 'refunded_payment',
				'_refund_reason'    => 'reason',
			);
			foreach ($refund_meta_key_to_props as $meta_key => $prop) {
				$value = $refund->{"get_$prop"}('edit');
				$legacy_meta[ $meta_key ] = $value;
			}

			// Extract financial totals from the refund itself before switching to the
			// parent order. Without this, _order_shipping and _order_shipping_tax would
			// return the parent order's full amounts instead of the partial refund amounts.
			$refund_financial_props = array(
				'_order_currency'     => 'currency',
				'_cart_discount'      => 'discount_total',
				'_cart_discount_tax'  => 'discount_tax',
				'_order_shipping'     => 'shipping_total',
				'_order_shipping_tax' => 'shipping_tax',
				'_order_tax'          => 'cart_tax',
				'_order_total'        => 'total',
				'_order_version'      => 'version',
				'_prices_include_tax' => 'prices_include_tax',
			);
			foreach ($refund_financial_props as $meta_key => $prop) {
				$value = $refund->{"get_$prop"}('edit');
				$value = is_string($value) ? wp_slash($value) : $value;
				if ('prices_include_tax' === $prop) {
					$value = $value ? 'yes' : 'no';
				}
				$legacy_meta[ $meta_key ] = $value;
			}

			$order_id = $order->get_parent_id();
			$order = wc_get_order($order_id);
		}

		// Native WooCommerce property mappings from WC_Order_Data_Store_CPT
		$meta_key_to_props = array(
			'_order_key'                    => 'order_key',
			'_customer_user'                => 'customer_id',
			'_payment_method'               => 'payment_method',
			'_payment_method_title'         => 'payment_method_title',
			'_transaction_id'               => 'transaction_id',
			'_customer_ip_address'          => 'customer_ip_address',
			'_customer_user_agent'          => 'customer_user_agent',
			'_created_via'                  => 'created_via',
			'_date_completed'               => 'date_completed',
			'_date_paid'                    => 'date_paid',
			'_cart_hash'                    => 'cart_hash',
			'_download_permissions_granted' => 'download_permissions_granted',
			'_recorded_sales'               => 'recorded_sales',
			'_recorded_coupon_usage_counts' => 'recorded_coupon_usage_counts',
			'_new_order_email_sent'         => 'new_order_email_sent',
			'_order_stock_reduced'          => 'order_stock_reduced',
		);

		$address_props = array(
			'billing'  => array(
				'_billing_first_name' => 'billing_first_name',
				'_billing_last_name'  => 'billing_last_name',
				'_billing_company'    => 'billing_company',
				'_billing_address_1'  => 'billing_address_1',
				'_billing_address_2'  => 'billing_address_2',
				'_billing_city'       => 'billing_city',
				'_billing_state'      => 'billing_state',
				'_billing_postcode'   => 'billing_postcode',
				'_billing_country'    => 'billing_country',
				'_billing_email'      => 'billing_email',
				'_billing_phone'      => 'billing_phone',
			),
			'shipping' => array(
				'_shipping_first_name' => 'shipping_first_name',
				'_shipping_last_name'  => 'shipping_last_name',
				'_shipping_company'    => 'shipping_company',
				'_shipping_address_1'  => 'shipping_address_1',
				'_shipping_address_2'  => 'shipping_address_2',
				'_shipping_city'       => 'shipping_city',
				'_shipping_state'      => 'shipping_state',
				'_shipping_postcode'   => 'shipping_postcode',
				'_shipping_country'    => 'shipping_country',
				'_shipping_phone'      => 'shipping_phone',
			),
		);

		$legacy_meta_key_to_props = array(
			'_order_currency'     => 'currency',
			'_cart_discount'      => 'discount_total',
			'_cart_discount_tax'  => 'discount_tax',
			'_order_shipping'     => 'shipping_total',
			'_order_shipping_tax' => 'shipping_tax',
			'_order_tax'          => 'cart_tax',
			'_order_total'        => 'total',
			'_order_version'      => 'version',
			'_prices_include_tax' => 'prices_include_tax',
		);

		// Convert core props.
		foreach ($meta_key_to_props as $meta_key => $prop) {
			$value = $order->{"get_$prop"}('edit');
			switch ($prop) {
				case 'date_paid':
				case 'date_completed':
					$value = ! is_null($value) ? $value->getTimestamp() : '';
					break;
				case 'download_permissions_granted':
				case 'recorded_sales':
				case 'recorded_coupon_usage_counts':
				case 'order_stock_reduced':
					$value = is_bool($value) ? wc_bool_to_string($value) : $value;
					break;
				case 'new_order_email_sent':
					if (! empty($value)) {
						$value = wc_bool_to_string((bool) $value);
						$value = 'yes' === $value ? 'true' : 'false';
					}
					break;
				default:
					$value = is_string($value) ? wp_unslash($value) : $value;
			}
			$legacy_meta[ $meta_key ] = $value;
		}

		// Add billing and shipping props.
		foreach ($address_props as $group => $props) {
			foreach ($props as $meta_key => $prop) {
				$value = $order->{"get_$prop"}('edit');
				$legacy_meta[ $meta_key ] = is_string($value) ? wp_unslash($value) : $value;
			}
		}

		foreach ($legacy_meta_key_to_props as $meta_key => $prop) {
			// Skip financial keys already set from a refund order above.
			if (array_key_exists($meta_key, $legacy_meta)) {
				continue;
			}
			$value = $order->{"get_$prop"}('edit');
			$value = is_string($value) ? wp_slash($value) : $value;

			if ('prices_include_tax' === $prop) {
				$value = $value ? 'yes' : 'no';
			}

			$legacy_meta[ $meta_key ] = $value;
		}

		$legacy_meta['_shipping_email'] = $order->get_billing_email();

		//Legacy compatibility fields
		$legacy_meta['_paid_date']      = $order->get_date_paid() ? $order->get_date_paid()->date('Y-m-d H:i:s') : null;
		$legacy_meta['_completed_date'] = $order->get_date_completed() ? $order->get_date_completed()->date('Y-m-d H:i:s') : null;

		return $legacy_meta;
	}

	/**
	 * Retrieve order meta (compatible with both HPOS and legacy tables).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $meta_key Meta key to retrieve.
	 * @param bool   $single   Whether to return a single value.
	 * @return mixed Meta value or array of values.
	 */
	private function get_order_meta_hpos($order_id, $meta_key, $single = true) {
		if ($this->is_hpos_enabled()) {
			$order = wc_get_order($order_id);
			if (! $order) {
				return $single ? '' : [];
			}

			// Get legacy-style associative array from HPOS order.
			$legacy_meta_array =  $this->get_hpos_order_legacy_meta_array($order);

			if (array_key_exists($meta_key, $legacy_meta_array)) {
				return $legacy_meta_array[$meta_key];
			}

			// Fallback: Try native meta (in case of custom meta not in legacy map).
			$fallback = $order->get_meta($meta_key, $single);
			return $fallback ?: ($single ? '' : []);
		}

		// Legacy (non-HPOS) fallback
		return get_post_meta($order_id, $meta_key, $single);
	}


	/**
	 * HPOS-compatible function to get all order meta
	 * @param int $order_id
	 * @return array
	 */
	private function get_all_order_meta_hpos($order_id) {
		if ($this->is_hpos_enabled()) {
			$order = wc_get_order($order_id);

			if (! $order) {
				return array();
			}

			$meta_data = $order->get_meta_data();
			$all_meta  = array();

			foreach ($meta_data as $meta) {
				$key   = $meta->key;
				$value = $meta->value;

				if (! isset($all_meta[ $key ])) {
					$all_meta[ $key ] = array();
				}

				$all_meta[ $key ][] = $value;
			}

			$legacy_meta = $this->get_hpos_order_legacy_meta_array($order);

			foreach ($legacy_meta as $key => $value) {
				if ($value === '' || $value === null) {
					continue;
				}
				if (! isset($all_meta[ $key ])) {
					$all_meta[ $key ] = array();
				}
				if (! in_array($value, $all_meta[ $key ], true)) {
					$all_meta[ $key ][] = $value;
				}
			}

			return $all_meta;
		}
		return get_post_meta($order_id);
	}
	
	/**
	 * HPOS-compatible order validation
	 * @param int $order_id
	 * @return bool
	 */
	private function is_valid_order_hpos($order_id) {
		if ($this->is_hpos_enabled()) {
			$order = wc_get_order($order_id);
			return $order && $order->get_type() === 'shop_order';
		}
		global $wpdb;
		return $this->get_field_by_val($wpdb->posts, 'post_type', 'ID', $order_id) === 'shop_order';
	}
	
	/**
	 * Get order date in HPOS-compatible way
	 * @param mixed $order Order object or post object
	 * @return string Formatted date string
	 */
	private function get_hpos_order_date($order) {

		if (method_exists($order, 'get_date_created')) {
			$date_created = $order->get_date_created();
			if ( !empty($date_created) ) {
				$order_date = $date_created->date('Y-m-d H:i:s');
				if ( !empty($order_date) ) {
					return $order_date;
				}
			}
		}

		if(property_exists( $order, 'post_date' ) && ! empty( $order->post_date )) {
			return $order->post_date;
		}

		// Final fallback to current time
		return current_time('mysql');
	}
	
	/**
	 * Get order status in HPOS-compatible way
	 * @param mixed $order Order object or post object
	 * @return string Order status
	 */
	private function get_hpos_order_status($order) {
		// Decided by the object we were handed rather than by the HPOS setting:
		// callers pass a WC_Order even with HPOS off, and reading ->post_status off
		// one goes through WooCommerce's legacy __get(), which raises a
		// wc_doing_it_wrong notice.
		//
		// Callers compare the result against the post_status form - 'wc-refunded'
		// at lines 11517, 11781 and 11842, 'wc-completed' at 8200 - so the prefix
		// has to be preserved. get_status() drops it, hence the conversion. Statuses
		// that are not order statuses ('trash', 'draft', 'auto-draft', checked at
		// 8196) carry no prefix in post_status either, so they pass through as-is.
		if (method_exists($order, 'get_status')) {
			$status = $order->get_status();

			return ( function_exists('wc_is_order_status') && wc_is_order_status('wc-'.$status) )
				? 'wc-'.$status
				: $status;
		}

		// For non-HPOS mode, $order is WP_Post object. property_exists rather than
		// isset so a WC_Order can never reach this branch via __isset().
		if (property_exists($order, 'post_status')) {
			return $order->post_status;
		}
		
		// Final fallback
		return '';
	}
	
	/**
	 * HPOS-compatible order search by number
	 * @param string $order_number
	 * @return int Order ID or 0 if not found
	 */
	private function get_order_by_number_hpos($order_number) {
		// Handle sequential order numbers plugin
		if($this->is_plugin_active('woocommerce-sequential-order-numbers-pro','') && $this->is_wc_custom_order_number_enabled()) {
			$onk_f = $this->get_woo_ord_number_key_field();
			$orders = wc_get_orders(array(
				'meta_query' => array(
					array(
						'key' => $onk_f,
						'value' => $order_number,
						'compare' => '='
					)
				),
				'limit' => 1,
				'return' => 'ids'
			));
			return !empty($orders) ? $orders[0] : 0;
		}
		
		// Handle custom order numbers plugin
		if($this->is_plugin_active('custom-order-numbers-for-woocommerce') && $this->is_wc_custom_order_number_enabled()) {
			$meta_keys = array('_alg_wc_full_custom_order_number', '_alg_wc_custom_order_number');
			foreach($meta_keys as $meta_key) {
				$orders = wc_get_orders(array(
					'meta_query' => array(
						array(
							'key' => $meta_key,
							'value' => $order_number,
							'compare' => '='
						)
					),
					'limit' => 1,
					'return' => 'ids'
				));
				if(!empty($orders)) {
					return $orders[0];
				}
			}
			return 0;
		}
		
		// Handle custom meta key
		if(!empty($this->get_option('mw_wc_qbo_sync_compt_p_wconmkn')) && $this->is_wc_custom_order_number_enabled()) {
			$wconmkn_key = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
			$orders = wc_get_orders(array(
				'meta_query' => array(
					array(
						'key' => $wconmkn_key,
						'value' => $order_number,
						'compare' => '='
					)
				),
				'limit' => 1,
				'return' => 'ids'
			));
			return !empty($orders) ? $orders[0] : 0;
		}
		
		// Handle numeric order ID
		$order_id = (int) $order_number;
		if($order_id > 0) {
			$order = wc_get_order($order_id);
			return ($order && $order->get_type() === 'shop_order') ? $order_id : 0;
		}
		
		return 0;
	}
	
	/**
	 * Legacy order search by number (for backward compatibility)
	 * @param string $order_number
	 * @return int Order ID or 0 if not found
	 */
	private function get_order_by_number_legacy($order_number) {
		// Check if HPOS is enabled
		if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
			return $this->get_order_by_number_hpos($order_number);
		}
		
		// Legacy implementation for traditional post-based orders
		global $wpdb;
		
		if($this->is_plugin_active('woocommerce-sequential-order-numbers-pro','') && $this->is_wc_custom_order_number_enabled()) {
			$onk_f = $this->get_woo_ord_number_key_field();
			$posts_table = esc_sql($wpdb->posts);
			$postmeta_table = esc_sql($wpdb->postmeta);
			$akd = $this->get_row($wpdb->prepare("SELECT p.ID FROM `{$posts_table}` p, `{$postmeta_table}` pm WHERE pm.meta_key = %s AND pm.meta_value = %s AND pm.post_id = p.ID AND p.post_type = 'shop_order'", $onk_f, $order_number)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
			return $this->get_order_id_from_sql_result($akd);
		}else{
			if($this->is_plugin_active('custom-order-numbers-for-woocommerce') && $this->is_wc_custom_order_number_enabled()){
				$posts_table = esc_sql($wpdb->posts);
				$postmeta_table = esc_sql($wpdb->postmeta);
				$akd = $this->get_row($wpdb->prepare("SELECT p.ID FROM `{$posts_table}` p, `{$postmeta_table}` pm WHERE pm.meta_key = '_alg_wc_full_custom_order_number' AND pm.meta_value = %s AND pm.post_id = p.ID AND p.post_type = 'shop_order'", $order_number)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
				
				if(empty($akd)){
					$posts_table = esc_sql($wpdb->posts);
					$postmeta_table = esc_sql($wpdb->postmeta);
					$akd = $this->get_row($wpdb->prepare("SELECT p.ID FROM `{$posts_table}` p, `{$postmeta_table}` pm WHERE pm.meta_key = '_alg_wc_custom_order_number' AND pm.meta_value = %s AND pm.post_id = p.ID AND p.post_type = 'shop_order'", $order_number)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
					return $this->get_order_id_from_sql_result($akd);
				}
				return $this->get_order_id_from_sql_result($akd);
			}elseif(!empty($this->get_option('mw_wc_qbo_sync_compt_p_wconmkn')) && $this->is_wc_custom_order_number_enabled()){
				$wconmkn_key = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
				$posts_table = esc_sql($wpdb->posts);
			$postmeta_table = esc_sql($wpdb->postmeta);
			$akd = $this->get_row($wpdb->prepare("SELECT p.ID FROM `{$posts_table}` p, `{$postmeta_table}` pm WHERE pm.meta_key = %s AND pm.meta_value = %s AND pm.post_id = p.ID AND p.post_type = 'shop_order'", $wconmkn_key, $order_number)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
				return $this->get_order_id_from_sql_result($akd);
			}else{
				$order_number = (int) $order_number;
				$posts_table = esc_sql($wpdb->posts);
				$akd = $this->get_row($wpdb->prepare("SELECT `ID` FROM `{$posts_table}` WHERE `ID` = %d AND `post_type` = 'shop_order'", $order_number)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped with esc_sql() above
				return $this->get_order_id_from_sql_result($akd);
			}
		}
		
		$sql = $wpdb->prepare($sql, $order_number); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $this->get_order_id_from_sql_result($sql);
	}
	
	/**
	 * Helper to extract order ID from SQL result
	 *
	 * @param string|array|null $sql SQL string, an already-fetched row, or null when nothing matched.
	 * @return int
	 */
	private function get_order_id_from_sql_result( $sql ) {
		// Every branch of get_order_by_number_legacy() passes the row it already fetched, not the
		// query. Feeding that back through get_row() re-ran the lookup on the row itself: on PHP 7
		// trim( array ) warned and yielded 0, so the legacy DocNumber lookup silently never
		// matched; on PHP 8 it is a fatal TypeError. It stayed hidden because the payment pull
		// only reached this path when the Invoice-Id lookup returned 0, which the dropped
		// meta_query meant it never did. Accept either an SQL string or a fetched row. Refs #428
		// A lookup that matched nothing passes null; get_row() would trim( null ), a deprecation on PHP 8.1+.
		if ( is_array( $sql ) ) {
			$wc_ord_data = $sql;
		} elseif ( is_string( $sql ) && '' !== $sql ) {
			$wc_ord_data = $this->get_row( $sql );
		} else {
			return 0;
		}
		return ( is_array( $wc_ord_data ) && ! empty( $wc_ord_data ) ) ? (int) $wc_ord_data['ID'] : 0;
	}
	
	private function test_debug_function(){
		$plugin_version = MyWorks_WC_QBO_Sync_Admin::return_plugin_version();
		// Add basic debug output to verify debug functionality is working
		echo '<h2>Debug Information</h2>';
		echo '<p><strong>Plugin Version:</strong> ' . esc_html($plugin_version) . '</p>';
		echo '<p><strong>Connected to QuickBooks:</strong> ' . ($this->is_connected() ? 'Yes' : 'No') . '</p>';
		echo '<p><strong>HPOS Enabled:</strong> ' . ($this->is_hpos_enabled() ? 'Yes' : 'No') . '</p>';
		echo '<p><strong>Current Time:</strong> ' . esc_html($this->now()) . '</p>';
		
		// Show active debug parameters
		if(!empty($_GET)) {
			echo '<h3>URL Parameters:</h3>';
			echo '<pre>' . esc_html(print_r(array_map('sanitize_text_field', $_GET), true)) . '</pre>';
		}
		
		/**/
		//$this->Qbo_Pull_Payment(array('qbo_payment_id'=>258));		
	}
	
	public function initialize_session(){
		# New
		if(!is_user_logged_in()){
			return false;
		}
		
		if(!$this->wc_session_includes()){
			return false;
		}
		$session_class = 'MyWorks_WC_QBO_Sync_QBO_Lib_Session_Handler';
		if ( is_null( $this->mwqbosession ) || ! $this->mwqbosession instanceof $session_class ) {
			$this->mwqbosession = new $session_class();
			$this->mwqbosession->init();
		}
	}
	
	public function wc_session_includes(){
		if ( ! class_exists( 'WC_Session' ) ) {
			// WC_ABSPATH is undefined when WooCommerce failed to load this request
			// (mid-upgrade file swap or broken WC install) - bail instead of fataling,
			// and skip the session handler too since it extends WC_Session.
			if ( ! defined( 'WC_ABSPATH' ) || ! file_exists( WC_ABSPATH . 'includes/abstracts/abstract-wc-session.php' ) ) {
				return false;
			}
			require_once WC_ABSPATH . 'includes/abstracts/abstract-wc-session.php';
		}

		require_once plugin_dir_path( __FILE__ ) . 'lib/session-handler.php';
		return true;
	}
	
	public function use_php_session(){
		return false;
	}
	
	public function is_allow_php_session(){
		/*
		if(is_admin()){
			return false;
		}
		*/
		
		if(isset($_SERVER['REQUEST_URI']) && strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), 'wp-json/wp') !== false){
			return false;
		}
		
		if(isset($_SERVER['REQUEST_URI']) && strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), 'site-health.php') !== false){			
			return false;
		}
		
		if(isset($_SERVER['REQUEST_URI']) && strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), 'theme-editor.php') !== false){
			return false;
		}
		
		if(isset($_SERVER['SCRIPT_FILENAME']) && strpos(sanitize_text_field(wp_unslash($_SERVER['SCRIPT_FILENAME'])), 'theme-editor.php') !== false){
			return false;
		}
		
		if((isset($_SERVER['REQUEST_URI']) && strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), 'admin-ajax.php') !== false) || (isset($_SERVER['SCRIPT_FILENAME']) && strpos(sanitize_text_field(wp_unslash($_SERVER['SCRIPT_FILENAME'])), 'admin-ajax.php') !== false)){
			//_wp_http_referer
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checking for WordPress core action, no sensitive operations
			if(isset($_POST['action']) && sanitize_text_field(wp_unslash($_POST['action'])) == 'edit-theme-plugin-file'){
				return false;
			}
			
			//
			if(isset($_POST['action']) && strpos(sanitize_text_field(wp_unslash($_POST['action'])), 'health-check-') !== false){				
				return false;
			}
			
			if(isset($_POST['action']) && strpos(sanitize_text_field(wp_unslash($_POST['action'])), 'heartbeat') !== false){
				return false;
			}
		}
		
		return true;
	}
	
	function remove_scheme_from_url($url) {
	   $disallowed = array('http://', 'https://');
	   foreach($disallowed as $d) {
		  if(strpos($url, $d) === 0) {
			 return str_replace($d, '//', $url);
		  }
	   }
	   return $url;
	}

	public function get_dashboard_domain(){
		$url = $this->quickbooks_connection_dashboard_url;
		$url = parse_url($url, PHP_URL_HOST);
		return $url;
	}

	public function get_quickbooks_connection_dashboard_url($remove_scheme=false){
		if($remove_scheme){
			return $this->remove_scheme_from_url($this->quickbooks_connection_dashboard_url);
		}
		return $this->quickbooks_connection_dashboard_url;
	}
	
	public function set_plugin_options(){
		// #401 item 4: serve the options bundle from a request-scoped static cache so repeated
		// QBO_Lib construction (admin ctor, mw_wc_qbo_init, queue execute, ...) does not re-query
		// wp_options each time. The cache is flushed on any mw_wc_qbo_sync_* option write, so the
		// existing "construct a fresh QBO_Lib to pick up an option change" behavior is preserved.
		self::mw_wc_qbo_sync_register_options_cache_flush();
		if ( self::$mw_wc_qbo_sync_options_cache === null ) {
			self::$mw_wc_qbo_sync_options_cache = $this->mw_wc_qbo_sync_query_plugin_options();
		}
		$this->mw_wc_qbo_sync_plugin_options = self::$mw_wc_qbo_sync_options_cache;
	}

	protected function mw_wc_qbo_sync_query_plugin_options(){
		global $wpdb;
		$option_arr = array();
		#New
		$ignore_opts = array(
			"'mw_wc_qbo_sync_imp_oslcd_dca'",
			#"'mw_wc_qbo_sync_localkey'",
			"'mw_wc_qbo_sync_app_data_new_qbo_preferences_object'",
			"'mw_wc_qbo_sync_app_data_new_qbo_companyinfo_object'",

			"'mw_wc_qbo_sync_app_data_new_qbo_classes'",
			"'mw_wc_qbo_sync_app_data_new_qbo_paymentmethods'",
			"'mw_wc_qbo_sync_app_data_new_qbo_terms'",
			"'mw_wc_qbo_sync_app_data_new_qbo_taxcodes'",
			"'mw_wc_qbo_sync_app_data_new_qbo_departments'",
			"'mw_wc_qbo_sync_app_data_new_qbo_customertypes'",
			"'mw_wc_qbo_sync_app_data_new_qbo_vendors'",
			"'mw_wc_qbo_sync_app_data_new_qbo_accounts'",
			"'mw_wc_qbo_sync_app_data_new_qbo_categories'",
		);

		$placeholders = implode(',', array_fill(0, count($ignore_opts), '%s'));
		$table = esc_sql($wpdb->options);
		$option_data = array();
		if (strpos($wpdb->options, $wpdb->prefix) === 0) {
			$like_value = $wpdb->esc_like('mw_wc_qbo_sync') . '%';
			$params = array_merge(array($like_value), array_map('trim', array_map(function($opt) { return trim($opt, "'"); }, $ignore_opts)));
			// Read directly via $wpdb (not $this->get_data) so this per-request options load
			// does not trigger the lazy big-select/sql_mode session tweak on plain front-end
			// requests — it needs neither, and gating it here preserves the #401 item 1 win.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders safely escaped/constructed above
			$option_data = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` WHERE `option_name` LIKE %s AND `option_name` NOT IN ({$placeholders})", $params), ARRAY_A);
		}
		if(is_array($option_data) && !empty($option_data)){
			foreach($option_data as $Option){
				$option_arr[$Option['option_name']] = $Option['option_value'];
			}
		}
		return $option_arr;
	}

	protected static function mw_wc_qbo_sync_register_options_cache_flush(){
		if ( self::$mw_wc_qbo_sync_options_cache_hooked ) {
			return;
		}
		self::$mw_wc_qbo_sync_options_cache_hooked = true;
		add_action( 'added_option',   array( __CLASS__, 'mw_wc_qbo_sync_flush_options_cache_on_write' ), 10, 1 );
		add_action( 'updated_option', array( __CLASS__, 'mw_wc_qbo_sync_flush_options_cache_on_write' ), 10, 1 );
		add_action( 'deleted_option', array( __CLASS__, 'mw_wc_qbo_sync_flush_options_cache_on_write' ), 10, 1 );
	}

	public static function mw_wc_qbo_sync_flush_options_cache_on_write( $option ) {
		if ( is_string( $option ) && strpos( $option, 'mw_wc_qbo_sync' ) === 0 ) {
			self::$mw_wc_qbo_sync_options_cache = null;
		}
	}

	public function qbo_clear_braces($resp){
		preg_match("/\d+/i", $resp, $match);
		return (isset($match[0]))?$match[0]:$resp;
	}
	
	public function qcb_s($s){
		if(!empty($s) && strpos($s, '{-') !== false && strpos($s, '}') !== false){			
			$s = str_replace(array('{-','}'),'',$s);
		}
		
		return $s;
	}
	
	//QuickBooks Dropdowns
	//Product Dropdown
	public function get_product_list_array($realtime=false){
		$options = array();
		if($this->is_connected() && $realtime){
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type IN ('Inventory','Service','NonInventory','Group') ");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$items = $ItemService->query($Context, $realm, "SELECT Id , Name FROM Item WHERE Type IN ('Inventory','Service','NonInventory','Group') ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($items && !empty($items)){
					foreach($items as $Item){
						$item_id = $this->qbo_clear_braces($Item->getId());
						$options[$item_id] = $this->escape($Item->getName());
					}
				}
			}
		}else{
			global $wpdb;
			$whr='';
			$product_list = $this->get_data("SELECT `itemid` , `name` FROM `".$wpdb->prefix.'mw_wc_qbo_sync_qbo_items'."` WHERE `ID` >0 ".$whr." ORDER BY `name` ASC"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if(is_array($product_list) && !empty($product_list)){
				foreach($product_list as $product){
					$options[$product['itemid']] = $this->escape($product['name']);
				}
			}
		}
		return $options;
	}

	public function get_product_dropdown_list($s_val='',$realtime=false,$sku=false){
		$options = '';
		if($this->is_connected() && $realtime){
			$up_check_disabled = true;
			
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type IN ('Inventory','Service','NonInventory','Group') ");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$items = $ItemService->query($Context, $realm, "SELECT Id , Name FROM Item WHERE Type IN ('Inventory','Service','NonInventory','Group') ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($items && !empty($items)){
					foreach($items as $Item){
						if($up_check_disabled || $Item->countUnitPrice()){
							$item_id = $this->qbo_clear_braces($Item->getId());
							$selected = '';
							if($s_val==$item_id){
								$selected = ' selected="selected" ';
							}
							$options.= '<option '.$selected.' value="'.esc_attr($item_id).'">'.$this->escape($Item->getName()).'</option>';
						}
					}
				}
			}
		}else{
			global $wpdb;
			if($sku){				
				$kv_arr = array();
				$op_fields = "itemid,name,sku";
				$op_data = $this->get_tbl($wpdb->prefix.'mw_wc_qbo_sync_qbo_items',$op_fields,'','name ASC');
				if(is_array($op_data) && !empty($op_data)){
					foreach ($op_data as $key => $value) {
						$ov_str = (!empty($value['name']))?$value['name']:$value['sku'];

						if(!empty($value['name']) && !empty($value['sku'])){
							$ov_str .= '- SKU: '.$value['sku'];
						}

						if(!empty($ov_str)){
							$ov_str = stripslashes($ov_str);
						}

						$kv_arr[$value['itemid']] = $ov_str;
					}

					$options.= $this->only_option($s_val,$kv_arr,'','',true);
				}

			}else{
				$options.= $this->option_html($s_val, $wpdb->prefix.'mw_wc_qbo_sync_qbo_items','itemid','name','','name ASC','',true);
			}			

		}
		return $options;
	}

	public function get_non_inventory_product_dropdown_list($s_val='',$realtime=false,$sku=false){
		$options = '';
		if($this->is_connected() && $realtime){
			$up_check_disabled = true;
			
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type IN ('NonInventory') ");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$items = $ItemService->query($Context, $realm, "SELECT Id , Name FROM Item WHERE Type IN ('NonInventory') ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($items && !empty($items)){
					foreach($items as $Item){
						if($up_check_disabled || $Item->countUnitPrice()){
							$item_id = $this->qbo_clear_braces($Item->getId());
							$selected = '';
							if($s_val==$item_id){
								$selected = ' selected="selected" ';
							}
							$options.= '<option '.$selected.' value="'.esc_attr($item_id).'">'.$this->escape($Item->getName()).'</option>';
						}
					}
				}
			}
		}else{
			global $wpdb;
			if($sku){				
				$kv_arr = array();
				$op_fields = "itemid,name,sku";
				$op_data = $this->get_tbl($wpdb->prefix.'mw_wc_qbo_sync_qbo_items',$op_fields,'','name ASC');
				if(is_array($op_data) && !empty($op_data)){
					foreach ($op_data as $key => $value) {

						if(!empty($value['product_type']) && ($value['product_type'] != 'NonInventory')) {
							continue;
						}

						$ov_str = (!empty($value['name']))?$value['name']:$value['sku'];

						if(!empty($value['name']) && !empty($value['sku'])){
							$ov_str .= '- SKU: '.$value['sku'];
						}

						if(!empty($ov_str)){
							$ov_str = stripslashes($ov_str);
						}

						$kv_arr[$value['itemid']] = $ov_str;
					}

					$options.= $this->only_option($s_val,$kv_arr,'','',true);
				}

			}else{
				$options.= $this->option_html($s_val, $wpdb->prefix.'mw_wc_qbo_sync_qbo_items','itemid','name',"product_type = 'NonInventory'",'name ASC','',true);
			}			

		}
		return $options;
	}

	public function save_all_terms(){
		if($this->is_connected()){
			$this->last_list_read_failed = false;
            $Context = $this->Context;
            $realm = $this->realm;

            $TermService = new \QuickBooks_IPP_Service_Term();
            $qboMaxLimit = $this->qbo_query_limit;

            $totalCount = $TermService->query($Context, $realm, "SELECT COUNT(*)  FROM Term WHERE Active = true ");

            $batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

            // A failed query returns false, and (1000 >= false) is true, so a count lost to a
            // timeout used to cap this read at a single page of 1000. Nothing is read at all
            // instead, which leaves the stored list alone. Refs #466
            if($totalCount === false){
                $this->last_list_read_failed = true;
                $batchCount = 0;
            }

            $allTerms = [];

            for ($i=0; $i<$batchCount; $i++) {
                $startPos = $i*$qboMaxLimit;
                $terms = $TermService->query($Context, $realm, "SELECT Id, Name FROM Term WHERE Active = true ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


                // false is a failed request; an empty array is a page that genuinely holds nothing.
                // Dropping what was read so far stops a short list being stored over the good one,
                // because the step that stores it is guarded on this being non-empty. Refs #466
                if($terms === false){
                    $this->last_list_read_failed = true;
                    $allTerms = array();
                    break;
                }

                if(!empty($terms)){
                    foreach($terms as $Term){
                        $allTerms[] = [
                            'id' => $this->qbo_clear_braces($Term->getId()),
                            'name' => $Term->getName(),
                        ];
                    }                    
                }
            }

            if(!empty($allTerms)){
                $saveData = serialize($allTerms);
                update_option('mw_wc_qbo_sync_app_data_new_qbo_terms',$saveData,false);
                return true;
            }elseif(!$this->last_list_read_failed){
                // Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
                // list before reading it, so without this, entries deleted or made inactive in
                // QuickBooks would stay in the dropdowns. Refs #466
                update_option('mw_wc_qbo_sync_app_data_new_qbo_terms','',false);
            }
        }

        return false;
	}

	//Term Dropdown
	public function get_term_dropdown_list($s_val='',$realtime=true){
		$options = '';
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('term') && !$realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_terms');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $term){
							$selected = '';
							if($s_val == $term['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($term['id']).'">'.$this->escape($term['name']).'</option>';
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$TermService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $TermService->query($Context, $realm, "SELECT COUNT(*)  FROM Term");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$terms = $TermService->query($Context, $realm, "SELECT Id , Name FROM Term STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($terms && !empty($terms)){
					foreach($terms as $Term){
						$t_id = $this->qbo_clear_braces($Term->getId());
						$selected = '';
						if($s_val==$t_id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($t_id).'">'.$this->escape($Term->getName()).'</option>';
					}
				}
			}
		}
		return $options;
	}
	
	//
	public function get_term_list_array($realtime=false){
		$options = array();
		if($this->is_connected()){
			if(!$realtime && $this->use_new_qbo_local_data('term')){
				if($this->get_option('mw_wc_qbo_sync_app_setting_qbo_terms_data_fetched') != 'true'){
					# Fetch and save new QBO terms into DB
					$this->save_all_terms();

					// Stamped only when the list was actually read. It used to be stamped either way,
					// so one failed read left this branch permanently skipped and the dropdown empty
					// for good. An empty list from a successful read still counts. Refs #466
					if(!$this->list_read_failed()){
						update_option('mw_wc_qbo_sync_app_setting_qbo_terms_data_fetched','true',false);
						$this->mw_wc_qbo_sync_plugin_options['mw_wc_qbo_sync_app_setting_qbo_terms_data_fetched'] = 'true';
					}
				}

				# New - QBO Local Data Support
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_terms');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $term){
							$options[$term['id']] = $term['name'];
						}
					}
				}			

				return $options;
			}			

			$Context = $this->Context;
			$realm = $this->realm;

			$TermService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $TermService->query($Context, $realm, "SELECT COUNT(*)  FROM Term");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$terms = $TermService->query($Context, $realm, "SELECT Id , Name FROM Term STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($terms && !empty($terms)){
					foreach($terms as $Term){
						$t_id = $this->qbo_clear_braces($Term->getId());
						$options[$t_id] = $this->escape($Term->getName());						
					}
				}
			}
		}
		return $options;
	}

	public function save_all_vendors(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$VendorService = new \QuickBooks_IPP_Service_Vendor();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $VendorService->query($Context, $realm, "SELECT COUNT(*)  FROM Vendor WHERE Active = true ");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allVendors = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$vendors = $VendorService->query($Context, $realm, "SELECT Id, DisplayName FROM Vendor WHERE Active = true ORDER BY DisplayName ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($vendors === false){
					$this->last_list_read_failed = true;
					$allVendors = array();
					break;
				}

				if(!empty($vendors)){
					foreach($vendors as $Vendor){
						$allVendors[] = [
							'id' => $this->qbo_clear_braces($Vendor->getId()),
							'name' => $Vendor->getDisplayName(),
						];
					}                    
				}
			}

			if(!empty($allVendors)){
				$saveData = serialize($allVendors);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_vendors',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_vendors','',false);
			}
		}

		return false;
	}
	
	//Vendor Dropdown
	public function get_vendor_dropdown_list($s_val='',$realtime=true,$local_realtime=false){
		$realtime=true;//
		$options = '';
		if($this->is_connected() && $realtime){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('vendor') && !$local_realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_vendors');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $vendor){
							$selected = '';
							if($s_val == $vendor['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($vendor['id']).'">'.$this->escape($vendor['name']).'</option>';
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$VendorService = new QuickBooks_IPP_Service_Vendor();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $VendorService->query($Context, $realm, "SELECT COUNT(*)  FROM Vendor");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$vendors = $VendorService->query($Context, $realm, "SELECT Id , DisplayName FROM Vendor STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				/*
				$return_obj_data=false
				if($return_obj_data){
					return $vendors;
				}
				*/
				if($vendors && !empty($vendors)){
					foreach($vendors as $Vendor){
						$v_id = $this->qbo_clear_braces($Vendor->getId());
						$selected = '';
						if($s_val==$v_id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($v_id).'">'.$this->escape($Vendor->getDisplayName()).'</option>';
					}
				}
			}
		}else{
			global $wpdb;
			$server_db = $this->db_check_get_fields_details();
			if(is_array($server_db) && isset($server_db[$wpdb->prefix.'mw_wc_qbo_sync_qbo_vendors'])){
				$options.= $this->option_html($s_val, $wpdb->prefix.'mw_wc_qbo_sync_qbo_vendors','qbo_vendorid','dname','','dname ASC','',true);
			}			
		}
		return $options;
	}

	public function save_all_taxcodes(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$TaxCodeService = new \QuickBooks_IPP_Service_TaxCode();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $TaxCodeService->query($Context, $realm, "SELECT COUNT(*)  FROM TaxCode WHERE Active = true ");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allTaxCodes = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$taxcodes = $TaxCodeService->query($Context, $realm, "SELECT Id, Name FROM TaxCode WHERE Active = true ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($taxcodes === false){
					$this->last_list_read_failed = true;
					$allTaxCodes = array();
					break;
				}

				if(!empty($taxcodes)){
					foreach($taxcodes as $TaxCode){
						$allTaxCodes[] = [
							'id' => $this->qbo_clear_braces($TaxCode->getId()),
							'name' => $TaxCode->getName(),
						];
					}                    
				}
			}

			if(!empty($allTaxCodes)){
				$saveData = serialize($allTaxCodes);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_taxcodes',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_taxcodes','',false);
			}
		}

		return false;
	}
	
	//Tax Code Dropdown
	public function get_tax_code_dropdown_list($s_val='',$realtime=false){
		$options = '';
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('taxcode') && !$realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_taxcodes');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $taxcode){
							$selected = '';
							if($s_val == $taxcode['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($taxcode['id']).'">'.$this->escape($taxcode['name']).'</option>';
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$TaxCodeService = new QuickBooks_IPP_Service_TaxCode();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $TaxCodeService->query($Context, $realm, "SELECT COUNT(*)  FROM TaxCode");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$taxcodes = $TaxCodeService->query($Context, $realm, "SELECT Id , Name FROM TaxCode STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($taxcodes && !empty($taxcodes)){
					foreach($taxcodes as $TaxCode){
						$tc_id = $this->qbo_clear_braces($TaxCode->getId());
						$selected = '';
						if($s_val==$tc_id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($tc_id).'">'.$this->escape($TaxCode->getName()).'</option>';
					}
				}
			}
		}
		return $options;
	}

	public function save_all_departments(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$DepartmentService = new \QuickBooks_IPP_Service_Department();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $DepartmentService->query($Context, $realm, "SELECT COUNT(*)  FROM Department WHERE Active = true ");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allDepartments = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$departments = $DepartmentService->query($Context, $realm, "SELECT Id, Name FROM Department WHERE Active = true ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($departments === false){
					$this->last_list_read_failed = true;
					$allDepartments = array();
					break;
				}

				if(!empty($departments)){
					foreach($departments as $Department){
						$allDepartments[] = [
							'id' => $this->qbo_clear_braces($Department->getId()),
							'name' => $Department->getName(),
						];
					}                    
				}
			}

			if(!empty($allDepartments)){
				$saveData = serialize($allDepartments);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_departments',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_departments','',false);
			}
		}

		return false;
	}

	//Department Dropdown
	public function get_department_dropdown_list($s_val='',$realtime=false){
		$options = '';
		if($this->is_connected() && $this->get_qbo_company_setting('TrackDepartments')){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('department') && !$realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_departments');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $department){
							$selected = '';
							if($s_val == $department['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($department['id']).'">'.$this->escape($department['name']).'</option>';
						}
					}
				}			

				return $options;
			}
			
			$Context = $this->Context;
			$realm = $this->realm;

			$DepartmentService = new QuickBooks_IPP_Service_Department();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $DepartmentService->query($Context, $realm, "SELECT COUNT(*)  FROM Department");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$Departments = $DepartmentService->query($Context, $realm, "SELECT Id , Name FROM Department STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($Departments && !empty($Departments)){
					foreach($Departments as $Department){
						$class_id = $this->qbo_clear_braces($Department->getId());
						$selected = '';
						if($s_val==$class_id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($class_id).'">'.$this->escape($Department->getName()).'</option>';
					}
				}
			}
		}
		return $options;
	}

	public function save_all_classes(){        
        if($this->is_connected()){
            $this->last_list_read_failed = false;
            $Context = $this->Context;
            $realm = $this->realm;

            $ClassService = new \QuickBooks_IPP_Service_Class();
            $qboMaxLimit = $this->qbo_query_limit;

            $totalCount = $ClassService->query($Context, $realm, "SELECT COUNT(*)  FROM Class WHERE Active = true ");

            $batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

            // A failed query returns false, and (1000 >= false) is true, so a count lost to a
            // timeout used to cap this read at a single page of 1000. Nothing is read at all
            // instead, which leaves the stored list alone. Refs #466
            if($totalCount === false){
                $this->last_list_read_failed = true;
                $batchCount = 0;
            }

            $allClasses = [];

            for ($i=0; $i<$batchCount; $i++) {
                $startPos = $i*$qboMaxLimit;
                $classes = $ClassService->query($Context, $realm, "SELECT Id, Name FROM Class WHERE Active = true ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


                // false is a failed request; an empty array is a page that genuinely holds nothing.
                // Dropping what was read so far stops a short list being stored over the good one,
                // because the step that stores it is guarded on this being non-empty. Refs #466
                if($classes === false){
                    $this->last_list_read_failed = true;
                    $allClasses = array();
                    break;
                }

                if(!empty($classes)){
                    foreach($classes as $Class){
                        $allClasses[] = [
                            'id' => $this->qbo_clear_braces($Class->getId()),
                            'name' => $Class->getName(),
                        ];
                    }                    
                }
            }

            if(!empty($allClasses)){
                $saveData = serialize($allClasses);
                update_option('mw_wc_qbo_sync_app_data_new_qbo_classes',$saveData,false);
                return true;
            }elseif(!$this->last_list_read_failed){
                // Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
                // list before reading it, so without this, entries deleted or made inactive in
                // QuickBooks would stay in the dropdowns. Refs #466
                update_option('mw_wc_qbo_sync_app_data_new_qbo_classes','',false);
            }
        }

        return false;
    }
	
	//Class Dropdown
	public function get_class_dropdown_list($s_val='',$txl_lavel=false,$realtime=false){
		$options = '';
		
		if($this->is_plg_lc_p_l()){
			return $options;
		}
		
		if(!$txl_lavel){
			/*
			if(!empty($this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class'))){
				return $options;
			}
			*/
			
			if(!$this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
				return false;
			}
		}
		
		//
		if(!$this->get_qbo_company_setting('ClassTrackingPerTxn') && !$this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
			return $options;
		}
		
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('class') && !$realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_classes');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $cls){
							$selected = '';
							if($s_val == $cls['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($cls['id']).'">'.$this->escape($cls['name']).'</option>';
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$ClassService = new QuickBooks_IPP_Service_Class();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ClassService->query($Context, $realm, "SELECT COUNT(*)  FROM Class");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$classes = $ClassService->query($Context, $realm, "SELECT Id , Name FROM Class STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($classes && !empty($classes)){
					foreach($classes as $Class){
						$class_id = $this->qbo_clear_braces($Class->getId());
						$selected = '';
						if($s_val==$class_id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($class_id).'">'.$this->escape($Class->getName()).'</option>';
					}
				}
			}
		}
		return $options;
	}

	public function save_all_dimensions(){
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			if($this->is_ies_company()){
				return $this->save_all_ies_dimensions();
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$DimensionService = new \QuickBooks_IPP_Service_Dimension();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $DimensionService->query($Context, $realm, "SELECT COUNT(*) FROM Dimension WHERE Active = true ");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allDimensions = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$dimensions = $DimensionService->query($Context, $realm, "SELECT Id, Name FROM Dimension WHERE Active = true ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($dimensions === false){
					$this->last_list_read_failed = true;
					$allDimensions = array();
					break;
				}

				if(!empty($dimensions)){
					foreach($dimensions as $Dimension){
						$allDimensions[] = [
							'id' => $this->qbo_clear_braces($Dimension->getId()),
							'name' => $Dimension->getName(),
						];
					}
				}
			}

			if(!empty($allDimensions)){
				$saveData = serialize($allDimensions);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_dimensions',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_dimensions','',false);
			}
		}

		return false;
	}

	//Dimension Dropdown
	public function get_dimension_dropdown_list($s_val='',$txl_lavel=false,$realtime=false){
		$options = '';

		if($this->is_plg_lc_p_l()){
			return $options;
		}

		if(!$txl_lavel){
			if(!$this->is_ies_company()){
				return false;
			}
		}

		//
		if(!$this->is_ies_company()){
			return $options;
		}

		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('dimension') && !$realtime){
				// IES: use GraphQL-based dimension data stored in ies_dimensions option
				$ies_options = $this->get_ies_dimension_dropdown_options($s_val);
				if(!empty($ies_options)){
					return $ies_options;
				}

				// Fallback: old flat dimension list (non-IES legacy path)
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_dimensions');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $dim){
							$selected = '';
							if($s_val == $dim['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($dim['id']).'">'.$this->escape($dim['name']).'</option>';
						}
					}
				}

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$DimensionService = new QuickBooks_IPP_Service_Dimension();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $DimensionService->query($Context, $realm, "SELECT COUNT(*) FROM Dimension");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$dimensions = $DimensionService->query($Context, $realm, "SELECT Id , Name FROM Dimension STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($dimensions && !empty($dimensions)){
					foreach($dimensions as $Dimension){
						$Name = $Dimension->getName();
						$Id = $this->qbo_clear_braces($Dimension->getId());

						$selected = '';
						if($s_val==$Id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($Id).'">'.$this->escape($Name).'</option>';
					}
				}
			}
		}

		return $options;
	}

	public function save_all_payment_methods(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$PaymentMethodService = new \QuickBooks_IPP_Service_PaymentMethod();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $PaymentMethodService->query($Context, $realm, "SELECT COUNT(*)  FROM PaymentMethod");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allPaymentMethods = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$pmethods = $PaymentMethodService->query($Context, $realm, "SELECT Id, Name FROM PaymentMethod ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($pmethods === false){
					$this->last_list_read_failed = true;
					$allPaymentMethods = array();
					break;
				}

				if(!empty($pmethods)){
					foreach($pmethods as $PaymentMethod){
						$allPaymentMethods[] = [
							'id' => $this->qbo_clear_braces($PaymentMethod->getId()),
							'name' => $PaymentMethod->getName(),
						];
					}                    
				}
			}

			if(!empty($allPaymentMethods)){
				$saveData = serialize($allPaymentMethods);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_paymentmethods',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_paymentmethods','',false);
			}
		}

		return false;
	}

	//Payment Method Dropdown
	public function get_payment_method_dropdown_list($s_val='',$reatime=false){
		$options = '';
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('paymentmethod') && !$reatime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_paymentmethods');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $pm){
							$selected = '';
							if($s_val == $pm['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($pm['id']).'">'.$this->escape($pm['name']).'</option>';
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$PaymentMethodService = new QuickBooks_IPP_Service_PaymentMethod();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $PaymentMethodService->query($Context, $realm, "SELECT COUNT(*)  FROM PaymentMethod");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$pmethods = $PaymentMethodService->query($Context, $realm, "SELECT Id , Name FROM PaymentMethod STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($pmethods && !empty($pmethods)){
					foreach($pmethods as $PaymentMethod){
						$pm_id = $this->qbo_clear_braces($PaymentMethod->getId());
						$selected = '';
						if($s_val==$pm_id){
							$selected = ' selected="selected" ';
						}
						$options.= '<option '.$selected.' value="'.esc_attr($pm_id).'">'.$this->escape($PaymentMethod->getName()).'</option>';
					}
				}
			}
		}
		return $options;
	}
	
	//Account Dropdown
	public function get_account_list_array($show_ac_type=false){
		$options = array();
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$AccountService = new QuickBooks_IPP_Service_Account();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $AccountService->query($Context, $realm, "SELECT COUNT(*)  FROM Account");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$accounts = $AccountService->query($Context, $realm, "SELECT * FROM Account STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($accounts && !empty($accounts)){
					foreach($accounts as $Account){
						$ac_type = $Account->getAccountType();
						$a_id = $this->qbo_clear_braces($Account->getId());

						if($show_ac_type){
							$options[$a_id] =  $this->escape($Account->getFullyQualifiedName()).' ('.$this->escape($ac_type).')';
						}else{
							$options[$a_id] = $this->escape($Account->getFullyQualifiedName());
						}

					}
				}
			}
		}

		return $options;
	}

	public function save_all_accounts(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$AccountService = new \QuickBooks_IPP_Service_Account();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $AccountService->query($Context, $realm, "SELECT COUNT(*)  FROM Account");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allAccounts = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$accounts = $AccountService->query($Context, $realm, "SELECT Id, FullyQualifiedName, AccountType FROM Account ORDER BY FullyQualifiedName ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($accounts === false){
					$this->last_list_read_failed = true;
					$allAccounts = array();
					break;
				}

				if(!empty($accounts)){
					foreach($accounts as $Account){
						$allAccounts[] = [
							'id' => $this->qbo_clear_braces($Account->getId()),
							'name' => $Account->getFullyQualifiedName(),
							'type' => $Account->getAccountType(),
						];
					}                    
				}
			}

			if(!empty($allAccounts)){
				$saveData = serialize($allAccounts);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_accounts',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_accounts','',false);
			}
		}

		return false;
	}

	public function get_account_dropdown_list($s_val='',$show_ac_type=false,$b_udf_l=false,$realtime=false){
		$options = '';
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('account') && !$realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_accounts');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $account){
							$ac_type = $account['type'];
							//
							if($b_udf_l){
								if($ac_type != 'Bank' && $ac_type != 'Other Current Asset' && $account['name'] != 'Undeposited Funds'){
									continue;
								}
							}

							$selected = '';
							if($s_val == $account['id']){
								$selected = ' selected="selected" ';
							}

							if($show_ac_type){
								$options.= '<option '.$selected.' value="'.esc_attr($account['id']).'">'.$this->escape($account['name']).' ('.$this->escape($ac_type).')'.'</option>';
							}else{
								$options.= '<option '.$selected.' value="'.esc_attr($account['id']).'">'.$this->escape($account['name']).'</option>';
							}
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$AccountService = new QuickBooks_IPP_Service_Account();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $AccountService->query($Context, $realm, "SELECT COUNT(*)  FROM Account");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$accounts = $AccountService->query($Context, $realm, "SELECT * FROM Account STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($accounts && !empty($accounts)){
					foreach($accounts as $Account){
						$ac_type = $Account->getAccountType();
						//
						if($b_udf_l){
							if($ac_type != 'Bank' && $ac_type != 'Other Current Asset' && $Account->getFullyQualifiedName() != 'Undeposited Funds'){
								continue;
							}
						}
						
						$a_id = (int) $this->qbo_clear_braces($Account->getId());
						$selected = '';
						if($s_val==$a_id){
							$selected = ' selected="selected" ';
						}
						if($show_ac_type){
							$options.= '<option '.$selected.' value="'.esc_attr($a_id).'">'.$this->escape($Account->getFullyQualifiedName()).' ('.$this->escape($ac_type).')'.'</option>';
						}else{
							$options.= '<option '.$selected.' value="'.esc_attr($a_id).'">'.$this->escape($Account->getFullyQualifiedName()).'</option>';
						}

					}
				}
			}
		}
		return $options;
	}
	
	public function get_qb_account_option_arr($blank_option=false,$realtime=false){
		$acc_arr = array();
		if($this->is_connected()){
			if(!$realtime && $this->use_new_qbo_local_data('account')){
				if($this->get_option('mw_wc_qbo_sync_app_setting_qbo_accounts_data_fetched') != 'true'){
					# Fetch and save new QBO accounts into DB
					$this->save_all_accounts();

					// Stamped only when the list was actually read. It used to be stamped either way,
					// so one failed read left this branch permanently skipped and the dropdown empty
					// for good. An empty list from a successful read still counts. Refs #466
					if(!$this->list_read_failed()){
						update_option('mw_wc_qbo_sync_app_setting_qbo_accounts_data_fetched','true',false);
						$this->mw_wc_qbo_sync_plugin_options['mw_wc_qbo_sync_app_setting_qbo_accounts_data_fetched'] = 'true';
					}
				}

				# New - QBO Local Data Support
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_accounts');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						if($blank_option){
							$acc_arr[''] = '';
						}
						foreach($dbData as $account){
							$ac_type = $account['type'];
							$a_id = $account['id'];
							
							$acc_arr[$a_id] = $this->escape($account['name']).' ('.$this->escape($ac_type).')';
						}
					}
				}			

				return $acc_arr;
			}
			
			$Context = $this->Context;
			$realm = $this->realm;

			$AccountService = new QuickBooks_IPP_Service_Account();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $AccountService->query($Context, $realm, "SELECT COUNT(*)  FROM Account");
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$accounts = $AccountService->query($Context, $realm, "SELECT * FROM Account STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($accounts && !empty($accounts)){
					if($blank_option){
						$acc_arr[''] = '';
					}
					foreach($accounts as $Account){
						$ac_type = $Account->getAccountType();
						$acc_name = $Account->getFullyQualifiedName();
						$a_id = $this->qbo_clear_braces($Account->getId());
						
						$acc_arr[$a_id] = $this->escape($acc_name).' ('.$this->escape($ac_type).')';
					}
				}
			}
		}
		
		return $acc_arr;
	}

	public function save_all_categories(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new \QuickBooks_IPP_Service_Item();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type = 'Category'");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allCategories = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$categories = $ItemService->query($Context, $realm, "SELECT Id, FullyQualifiedName FROM Item WHERE Type = 'Category' ORDER BY FullyQualifiedName ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($categories === false){
					$this->last_list_read_failed = true;
					$allCategories = array();
					break;
				}

				if(!empty($categories)){
					foreach($categories as $Category){
						$allCategories[] = [
							'id' => $this->qbo_clear_braces($Category->getId()),
							'name' => $Category->getFullyQualifiedName(),
						];
					}                    
				}
			}

			if(!empty($allCategories)){
				$saveData = serialize($allCategories);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_categories',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_categories','',false);
			}
		}

		return false;
	}

	#New
	public function get_qb_category_option_arr($blank_option=false,$realtime=false){
		$cat_arr = array();
		if($this->is_connected()){
			if(!$realtime && $this->use_new_qbo_local_data('category')){
				if($this->get_option('mw_wc_qbo_sync_app_setting_qbo_categories_data_fetched') != 'true'){
					# Fetch and save new QBO categories into DB
					$this->save_all_categories();

					// Stamped only when the list was actually read. It used to be stamped either way,
					// so one failed read left this branch permanently skipped and the dropdown empty
					// for good. An empty list from a successful read still counts. Refs #466
					if(!$this->list_read_failed()){
						update_option('mw_wc_qbo_sync_app_setting_qbo_categories_data_fetched','true',false);
						$this->mw_wc_qbo_sync_plugin_options['mw_wc_qbo_sync_app_setting_qbo_categories_data_fetched'] = 'true';
					}
				}

				# New - QBO Local Data Support
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_categories');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						if($blank_option){
							$cat_arr[''] = '';
						}
						foreach($dbData as $category){
							$c_id = $category['id'];
							
							$cat_arr[$c_id] = $this->escape($category['name']);
						}
					}
				}			

				return $cat_arr;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Item();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type = 'Category'");			
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$categories = $ItemService->query($Context, $realm, "SELECT * FROM Item WHERE Type = 'Category' STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				if($categories && !empty($categories)){
					if($blank_option){
						$cat_arr[''] = '';
					}
					foreach($categories as $Category){						
						$cat_name = $Category->getFullyQualifiedName();
						$c_id = $this->qbo_clear_braces($Category->getId());
						
						$cat_arr[$c_id] = $this->escape($cat_name);
					}
				}
			}
		}
		
		return $cat_arr;
	}

	public function save_all_customertypes(){        
		if($this->is_connected()){
			$this->last_list_read_failed = false;
			$Context = $this->Context;
			$realm = $this->realm;

			$CustomerTypeService = new \QuickBooks_IPP_Service_CustomerType();
			$qboMaxLimit = $this->qbo_query_limit;

			$totalCount = $CustomerTypeService->query($Context, $realm, "SELECT COUNT(*)  FROM CustomerType");

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap this read at a single page of 1000. Nothing is read at all
			// instead, which leaves the stored list alone. Refs #466
			if($totalCount === false){
				$this->last_list_read_failed = true;
				$batchCount = 0;
			}

			$allCustomerTypes = [];

			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$customer_types = $CustomerTypeService->query($Context, $realm, "SELECT Id, Name FROM CustomerType ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");


				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// Dropping what was read so far stops a short list being stored over the good one,
				// because the step that stores it is guarded on this being non-empty. Refs #466
				if($customer_types === false){
					$this->last_list_read_failed = true;
					$allCustomerTypes = array();
					break;
				}

				if(!empty($customer_types)){
					foreach($customer_types as $CustomerType){
						$allCustomerTypes[] = [
							'id' => $this->qbo_clear_braces($CustomerType->getId()),
							'name' => $CustomerType->getName(),
						];
					}                    
				}
			}

			if(!empty($allCustomerTypes)){
				$saveData = serialize($allCustomerTypes);
				update_option('mw_wc_qbo_sync_app_data_new_qbo_customertypes',$saveData,false);
				return true;
			}elseif(!$this->last_list_read_failed){
				// Read in full and genuinely empty. The Rescan and Refresh handlers no longer clear the
				// list before reading it, so without this, entries deleted or made inactive in
				// QuickBooks would stay in the dropdowns. Refs #466
				update_option('mw_wc_qbo_sync_app_data_new_qbo_customertypes','',false);
			}
		}

		return false;
	}
	
	//CustomerType Dropdown
	public function get_customer_type_dropdown_list($s_val='',$realtime=false){
		$options = '';
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('customertype') && !$realtime){
				$dbData = get_option('mw_wc_qbo_sync_app_data_new_qbo_customertypes');
				if(!empty($dbData)){
					$dbData = is_string($dbData) ? unserialize($dbData) : $dbData;
					if(is_array($dbData) && !empty($dbData)){
						foreach($dbData as $customertype){
							$selected = '';
							if($s_val == $customertype['id']){
								$selected = ' selected="selected" ';
							}

							$options.= '<option '.$selected.' value="'.esc_attr($customertype['id']).'">'.$this->escape($customertype['name']).'</option>';
						}
					}
				}			

				return $options;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$CustomerTypeService = new QuickBooks_IPP_Service_CustomerType();
			
			$customer_types = $CustomerTypeService->query($Context, $realm, "SELECT Id , Name FROM CustomerType");			
			if($customer_types && !empty($customer_types)){
				foreach($customer_types as $CustomerType){
					$tc_id = $this->qbo_clear_braces($CustomerType->getId());
					$selected = '';
					if($s_val==$tc_id){
						$selected = ' selected="selected" ';
					}
					$options.= '<option '.$selected.' value="'.esc_attr($tc_id).'">'.$this->escape($CustomerType->getName()).'</option>';
				}
			}
		}
		return $options;
	}
	
	public function htmlspecialchars_decode_c($str){
		return htmlspecialchars_decode($str,ENT_QUOTES);
	}
	
	public function html_entity_decode_c($str){
		return html_entity_decode($str,ENT_QUOTES);
	}
	
	public function get_array_isset($data,$keyword,$default='',$decode=true,$trim=0,$addslash=false,$replace_array=array(),$stripslash=true){
		$return = $default;
		if(is_array($data) && !empty($data)){
			if(isset($data[$keyword])){
				$return = $data[$keyword];
				$return = is_string($return) ? trim($return) : $return;
				if($decode){
					//
					$return = is_string($return) ? strip_tags($return) : $return;
					
					$return = is_string($return) ? htmlspecialchars_decode($return,ENT_QUOTES) : $return;
					//27-06-2017
					$return = is_string($return) ? html_entity_decode($return,ENT_QUOTES) : $return;
				}
				if($trim){
					if(strlen($return) > $trim){
						$return = substr($return,0,$trim);
					}
				}
				
				/**/
				if($stripslash){
					$return = is_string($return) ? stripslashes($return) : $return;
				}
				
				if($addslash){
					$return = is_string($return) ? addslashes($return) : $return;
				}
				if(is_array($replace_array) && !empty($replace_array)){
					$return = str_replace($replace_array,'',$return);
				}
			}
		}
		return $return;
	}

	/*Restrictions*/
	public function if_sync_customer($wc_cus_id){
		return true;
	}
	
	public function if_sync_vendor($wc_cus_id){
		return true;
	}

	//14-03-2017
	public function check_save_get_qbo_guest_id($customer_data){
		if($qbo_customerid = $this->if_qbo_guest_exists($customer_data,true)){
			return $qbo_customerid;
		}
		
		//
		if($this->option_checked('mw_wc_qbo_sync_block_new_cus_sync_qb')){
			return 0;
		}
		
		return $this->AddGuest($customer_data);
	}
	
	public function if_qbo_guest_exists($customer_data,$return_qbo_customer_id=false){
		if($this->is_connected()){
			# New
			if(isset($customer_data['ParentRef']) && !empty($customer_data['ParentRef'])){
				return $this->qb_check_sub_customer_guest($customer_data['ParentRef'],$customer_data,$return_qbo_customer_id);
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$name_replace_chars = array(':','\t','\n');
			$billing_email = $this->get_array_isset($customer_data,'billing_email','');
			$shipping_company = $this->get_array_isset($customer_data,'shipping_company','',true,100,true,$name_replace_chars);
			$billing_company = $this->get_array_isset($customer_data,'billing_company','',true,100,true,$name_replace_chars);
			
			$display_name = $this->get_array_isset($customer_data,'display_name','',true,100,true,$name_replace_chars);
			
			$firstname = $this->get_array_isset($customer_data,'billing_first_name','',true,25,true,$name_replace_chars);
			$lastname = $this->get_array_isset($customer_data,'billing_last_name','',true,25,true,$name_replace_chars);
			$fl_name = $firstname.' '.$lastname;
			
			if($billing_email!=''){
				$CustomerService = new QuickBooks_IPP_Service_Customer();
				if($shipping_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr')){
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$shipping_company}' ");
				}elseif($billing_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company')){				
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$billing_company}' ");
				}elseif(!empty($fl_name) && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name')){
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$fl_name}' ");
				}else{
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE PrimaryEmailAddr = '{$billing_email}' ");
					
					//
					if($this->option_checked('mw_wc_qbo_sync_customer_match_by_name') && !$customers && !empty($display_name)){
						$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$display_name}' ");
					}
				}

				if($customers && !empty($customers)){
					$customer = $customers[0];

					if($return_qbo_customer_id){
						return $this->qbo_clear_braces($customer->getId());
					}else{
						return $customer;
					}
				}
			}

		}
		return false;
	}

	public function if_sync_guest($email){
		return true;
	}

	public function UpdateGuest($customer_data,$qbo_customer_obj=false){
		$manual = $this->get_array_isset($customer_data,'manual',false);
		if($manual){
			$this->set_session_val('sync_window_push_manual_update',true);
		}

		if(!$this->is_connected()){
			return false;
		}

		if(is_array($customer_data) && !empty($customer_data)){
			$billing_email = $this->get_array_isset($customer_data,'billing_email','');
			if($billing_email==''){
				return false;
			}

			$wc_inv_id = $this->get_array_isset($customer_data,'wc_inv_id',0);

			if($this->if_sync_guest($billing_email)){
				if($qbo_customer_obj && !empty($qbo_customer_obj)){
					$customer = $qbo_customer_obj;
				}else{
					$customer = $this->if_qbo_guest_exists($customer_data);
				}

				if(!$customer){
					$this->save_log("Update Customer/Guest Error \n"."Email:{$billing_email}",'QuickBooks Customer Not Found.','Customer',0);
					return false;
				}

				$customerService = new QuickBooks_IPP_Service_Customer();
				$Context = $this->Context;
				$realm = $this->realm;

				$name_replace_chars = array(':','\t','\n');

				$firstname = $this->get_array_isset($customer_data,'billing_first_name','',true,25,false,$name_replace_chars);
				$lastname = $this->get_array_isset($customer_data,'billing_last_name','',true,25,false,$name_replace_chars);
				$company = $this->get_array_isset($customer_data,'billing_company','',true,50,false,$name_replace_chars);
				$display_name = $this->get_array_isset($customer_data,'display_name','',true,100,false,$name_replace_chars);

				if($wc_inv_id && $this->check_qbo_customer_by_display_name($display_name)){
					if(!$this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr') && !$this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company') && !$this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name')){
						$display_name.=' -'.$wc_inv_id;
					}
				}
				
				//
				$middlename = '';

				$phone = $this->get_array_isset($customer_data,'billing_phone','',true,21);
				$email = $this->get_array_isset($customer_data,'billing_email','',true);


				$currency = $this->get_array_isset($customer_data,'currency','',true);

				$note = $this->get_array_isset($customer_data,'note','',true);

				$customer->setGivenName($firstname);
				$customer->setFamilyName($lastname);

				$customer->setCompanyName($company);
				$customer->setDisplayName($display_name);

				/*
				$primaryEmailAddr = new QuickBooks_IPP_Object_PrimaryEmailAddr();
				$primaryEmailAddr->setAddress($email);
				$customer->setPrimaryEmailAddr($primaryEmailAddr);
				*/

				if($phone!=''){
					$PrimaryPhone = new QuickBooks_IPP_Object_PrimaryPhone();
					$PrimaryPhone->setFreeFormNumber($phone);
					$customer->setPrimaryPhone($PrimaryPhone);
				}
				if($note!=''){
					$customer->setNotes($note);
				}

				if($currency!='' && $this->get_qbo_company_setting('is_m_currency')){
					 $customer->setCurrencyRef("{-$currency}");
				}
				
				/**/
				$customer_type_ref = $this->get_option('mw_wc_qbo_sync_qb_customer_type_fnc');
				/**/
				if($this->option_checked('mw_wc_qbo_sync_compt_np_wurqbld_ed')){
					$wc_user_role = 'wc_guest_user';					
					if(!empty($wc_user_role)){
						$wurqbct_wur_qbct_map = get_option('mw_wc_qbo_sync_wurqbct_wur_qbct_map');
						if(is_array($wurqbct_wur_qbct_map) && !empty($wurqbct_wur_qbct_map) && isset($wurqbct_wur_qbct_map[$wc_user_role])){
							$mct_id = trim($wurqbct_wur_qbct_map[$wc_user_role]);
							if($mct_id!= ''){
								$customer_type_ref = $mct_id;									
							}
						}
					}					
				}
				
				if(!empty($customer_type_ref)){
					$customer->setCustomerTypeRef($customer_type_ref);
				}
				
				$address = $this->get_array_isset($customer_data,'billing_address_1','',true);
				if($address!=''){
					$BillAddr = new QuickBooks_IPP_Object_BillAddr();
					$BillAddr->setLine1($address);

					$BillAddr->setLine2($this->get_array_isset($customer_data,'billing_address_2','',true));

					$BillAddr->setCity($this->get_array_isset($customer_data,'billing_city','',true));

					$country = $this->get_array_isset($customer_data,'billing_country','',true);
					$country = $this->get_country_name_from_code($country);

					$BillAddr->setCountry($country);

					$BillAddr->setCountrySubDivisionCode($this->get_array_isset($customer_data,'billing_state','',true));

					$BillAddr->setPostalCode($this->get_array_isset($customer_data,'billing_postcode','',true));
					$customer->setBillAddr($BillAddr);
				}

				//
				$shipping_address = $this->get_array_isset($customer_data,'shipping_address_1','',true);
				if($shipping_address!=''){
					$ShipAddr = new QuickBooks_IPP_Object_ShipAddr();
					$ShipAddr->setLine1($shipping_address);

					$ShipAddr->setLine2($this->get_array_isset($customer_data,'shipping_address_2','',true));

					$ShipAddr->setCity($this->get_array_isset($customer_data,'shipping_city','',true));

					$country = $this->get_array_isset($customer_data,'shipping_country','',true);
					$country = $this->get_country_name_from_code($country);
					$ShipAddr->setCountry($country);

					$ShipAddr->setCountrySubDivisionCode($this->get_array_isset($customer_data,'shipping_state','',true));

					$ShipAddr->setPostalCode($this->get_array_isset($customer_data,'shipping_postcode','',true));
					$customer->setShipAddr($ShipAddr);
				}

				$log_title = "";
				$log_details = "";
				$log_status = 0;

				if ($resp = $customerService->update($Context, $realm, $customer->getId(), $customer)){
					$qbo_customerid = $this->qbo_clear_braces($customer->getId());
					$wc_customerid = $customer->getId();
					$log_title.="Update Customer/Guest\n";
					$log_title.="Email: {$billing_email}";
					$log_details.="Customer #$wc_customerid has been updated, QuickBooks Customer ID is #$qbo_customerid";
					$log_status = 1;
					$this->save_log($log_title,$log_details,'Customer',$log_status,true,'Update');
					$this->add_qbo_item_obj_into_log_file('Customer/Guest Update',$customer_data,$customer,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
					$this->save_qbo_customer_local($qbo_customerid,$firstname,$lastname,$middlename,$company,$display_name,$email);

					return $qbo_customerid;
				}else{
					$res_err = $customerService->lastError($Context);
					$log_title.="Update Customer/Guest Error\n";
					$log_title.="Email: {$billing_email}";
					$log_details.="Error:$res_err";
					$this->save_log($log_title,$log_details,'Customer',$log_status,true,'Update');
					$this->add_qbo_item_obj_into_log_file('Customer/Guest Update',$customer_data,$customer,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
					return false;
				}
			}
		}
	}
	
	public function AddGuest($customer_data){
		if(!$this->is_connected()){
			return false;
		}
		if(is_array($customer_data) && !empty($customer_data)){
			$billing_email = $this->get_array_isset($customer_data,'billing_email','');
			if($billing_email==''){
				return false;
			}
			$wc_inv_id = $this->get_array_isset($customer_data,'wc_inv_id',0);

			if($this->if_sync_guest($billing_email)){
				if(!$this->if_qbo_guest_exists($customer_data)){
					$name_replace_chars = array(':','\t','\n');

					$firstname = $this->get_array_isset($customer_data,'billing_first_name','',true,25,false,$name_replace_chars);
					$lastname = $this->get_array_isset($customer_data,'billing_last_name','',true,25,false,$name_replace_chars);
					$company = $this->get_array_isset($customer_data,'billing_company','',true,50,false,$name_replace_chars);

					$display_name = $this->get_array_isset($customer_data,'display_name','',true,100,false,$name_replace_chars);

					if(!isset($customer_data['ParentRef']) && $wc_inv_id && $this->check_qbo_customer_by_display_name($display_name)){
						if(!$this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr') && !$this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company') && !$this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name')){
							$display_name.=' -'.$wc_inv_id;
						}
					}
					
					//
					$middlename = '';

					$phone = $this->get_array_isset($customer_data,'billing_phone','',true,21);
					$email = $this->get_array_isset($customer_data,'billing_email','',true);


					$currency = $this->get_array_isset($customer_data,'currency','',true);

					$note = $this->get_array_isset($customer_data,'note','',true);

					$Context = $this->Context;
					$realm = $this->realm;

					$customerService = new QuickBooks_IPP_Service_Customer();
					$customer = new QuickBooks_IPP_Object_Customer();

					$customer->setGivenName($firstname);
					$customer->setFamilyName($lastname);

					$customer->setCompanyName($company);
					$customer->setDisplayName($display_name);

					# New
					if(isset($customer_data['ParentRef']) && !empty($customer_data['ParentRef'])){
						$customer->setParentRef($customer_data['ParentRef']);
						$customer->setJob(true);
					}
					
					$primaryEmailAddr = new QuickBooks_IPP_Object_PrimaryEmailAddr();
					$primaryEmailAddr->setAddress($email);
					$customer->setPrimaryEmailAddr($primaryEmailAddr);

					if($phone!=''){
						$PrimaryPhone = new QuickBooks_IPP_Object_PrimaryPhone();
						$PrimaryPhone->setFreeFormNumber($phone);
						$customer->setPrimaryPhone($PrimaryPhone);
					}
					if($note!=''){
						$customer->setNotes($note);
					}

					if($currency!='' && $this->get_qbo_company_setting('is_m_currency')){
						 $customer->setCurrencyRef("{-$currency}");
					}
					
					/**/
					$customer_type_ref = $this->get_option('mw_wc_qbo_sync_qb_customer_type_fnc');
					/**/
					if($this->option_checked('mw_wc_qbo_sync_compt_np_wurqbld_ed')){
						$wc_user_role = 'wc_guest_user';					
						if(!empty($wc_user_role)){
							$wurqbct_wur_qbct_map = get_option('mw_wc_qbo_sync_wurqbct_wur_qbct_map');
							if(is_array($wurqbct_wur_qbct_map) && !empty($wurqbct_wur_qbct_map) && isset($wurqbct_wur_qbct_map[$wc_user_role])){
								$mct_id = trim($wurqbct_wur_qbct_map[$wc_user_role]);
								if($mct_id!= ''){
									$customer_type_ref = $mct_id;									
								}
							}
						}					
					}
					
					if(!empty($customer_type_ref)){
						$customer->setCustomerTypeRef($customer_type_ref);
					}
					
					$address = $this->get_array_isset($customer_data,'billing_address_1','',true);
					if($address!=''){
						$BillAddr = new QuickBooks_IPP_Object_BillAddr();
						$BillAddr->setLine1($address);

						$BillAddr->setLine2($this->get_array_isset($customer_data,'billing_address_2','',true));

						$BillAddr->setCity($this->get_array_isset($customer_data,'billing_city','',true));

						$country = $this->get_array_isset($customer_data,'billing_country','',true);
						$country = $this->get_country_name_from_code($country);

						$BillAddr->setCountry($country);

						$BillAddr->setCountrySubDivisionCode($this->get_array_isset($customer_data,'billing_state','',true));

						$BillAddr->setPostalCode($this->get_array_isset($customer_data,'billing_postcode','',true));
						$customer->setBillAddr($BillAddr);
					}

					//
					$shipping_address = $this->get_array_isset($customer_data,'shipping_address_1','',true);
					if($shipping_address!=''){
						$ShipAddr = new QuickBooks_IPP_Object_ShipAddr();
						$ShipAddr->setLine1($shipping_address);

						$ShipAddr->setLine2($this->get_array_isset($customer_data,'shipping_address_2','',true));

						$ShipAddr->setCity($this->get_array_isset($customer_data,'shipping_city','',true));

						$country = $this->get_array_isset($customer_data,'shipping_country','',true);
						$country = $this->get_country_name_from_code($country);
						$ShipAddr->setCountry($country);

						$ShipAddr->setCountrySubDivisionCode($this->get_array_isset($customer_data,'shipping_state','',true));

						$ShipAddr->setPostalCode($this->get_array_isset($customer_data,'shipping_postcode','',true));
						$customer->setShipAddr($ShipAddr);
					}

					$log_title = "";
					$log_details = "";
					$log_status = 0;
					//$this->_p($customer);
					//return false;
					if ($resp = $customerService->add($Context, $realm, $customer)){
						$qbo_customerid = $this->qbo_clear_braces($resp);
						$log_title.="Export Customer/Guest\n";
						$log_title.="Email: {$billing_email}";
						$log_details.="Customer has been exported, QuickBooks Customer ID is #$qbo_customerid";
						$log_status = 1;
						$this->save_log($log_title,$log_details,'Customer',$log_status,true,'Add');
						$this->add_qbo_item_obj_into_log_file('Customer/Guest Add',$customer_data,$customer,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
						$this->save_qbo_customer_local($qbo_customerid,$firstname,$lastname,$middlename,$company,$display_name,$email);

						return $qbo_customerid;

					}else{
						$res_err = $customerService->lastError($Context);
						$log_title.="Export Customer/Guest Error\n";
						$log_title.="Email: {$billing_email}";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Customer',$log_status,true,'Add');
						$this->add_qbo_item_obj_into_log_file('Customer/Guest Add',$customer_data,$customer,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
						return false;
					}
				}
			}
		}
	}

	public function check_save_get_qbo_customer_id($customer_data){
		$wc_customerid = $this->get_array_isset($customer_data,'wc_customerid',0);
		if($qbo_customerid = $this->if_qbo_customer_exists($customer_data,true)){
			return $qbo_customerid;
		}
		
		//
		if($this->option_checked('mw_wc_qbo_sync_block_new_cus_sync_qb')){
			return 0;
		}
		
		return $this->AddCustomer($customer_data);
	}
	
	public function qbo_real_time_customer_check_get_object($qbo_customerid){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$customerService = new QuickBooks_IPP_Service_Customer();
			$customerData = $customerService->query($Context, $realm, "SELECT * FROM Customer WHERE Id = '".$qbo_customerid."' ");
			//$this->_p($customerData,true);
			if($customerData && !empty($customerData)){
				return $customerData[0];
			}
			return false;
		}
	}
	
	public function qbo_get_customer_sales_term($qbo_customerid){
		$qbo_customerid = (int) $qbo_customerid;
		if($this->is_connected() && $qbo_customerid > 0){
			$Context = $this->Context;
			$realm = $this->realm;
			$customerService = new QuickBooks_IPP_Service_Customer();
			$customerData = $customerService->query($Context, $realm, "SELECT * FROM Customer WHERE Id = '".$qbo_customerid."' ");
			
			//$this->_p($customerData);
			if($customerData && !empty($customerData)){
				$customerData = $customerData[0];
				if(!empty($customerData->getSalesTermRef())){
					return $this->qbo_clear_braces($customerData->getSalesTermRef());
				}
				return '';
			}
			return '';
		}
		
		return '';
	}
	
	//
	public function qbo_real_time_vendor_check_get_object($qbo_vendorid){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$vendorService = new QuickBooks_IPP_Service_Vendor();
			$vendorData = $vendorService->query($Context, $realm, "SELECT * FROM Vendor WHERE Id = '".$qbo_vendorid."' ");
			//$this->_p($vendorData,true);
			if($vendorData && !empty($vendorData)){
				return $vendorData[0];
			}
			return false;
		}
	}
	
	//
	public function if_qbo_vendor_exists($vendor_data,$return_qbo_vendor_id=false,$realtime_check_get_obj=false,$supplier_data=null){
		global $wpdb;
		$name_replace_chars = array(':','\t','\n');
		
		$wc_customerid = (int) $this->get_array_isset($vendor_data,'wc_customerid','',true);
		$display_name = $this->get_array_isset($vendor_data,'display_name','',true,100,false,$name_replace_chars);
		$email = $this->get_array_isset($vendor_data,'email','',true);
		
		//Map table
		$table = $wpdb->prefix.'mw_wc_qbo_sync_vendor_pairs';
		// Validate table name for security
		if (strpos($table, $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$query = $wpdb->prepare("SELECT `qbo_vendorid` FROM `{$table}` WHERE `wc_customerid` = %d AND `qbo_vendorid` >0 AND `wc_customerid` > 0 ",$wc_customerid); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		//Qbo vendor table
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query was prepared above using $wpdb->prepare()
		if(empty($this->get_data($query))){
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_vendors';
			// Validate table name for security
			if (strpos($table, $wpdb->prefix) === 0) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$query = $wpdb->prepare("SELECT `qbo_vendorid` FROM `{$table}` WHERE `email` = %s AND `email` !='' ",$email); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		
		$query_vendor = $this->get_row($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		//mw_wc_qbo_sync_vendor_qbo_check
		if(empty($query_vendor) && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check')){
			if($email!='' && $this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;

				$VendorService = new QuickBooks_IPP_Service_Vendor();
				$vendors = $VendorService->query($Context,$realm ,"SELECT * FROM Vendor WHERE PrimaryEmailAddr = '{$email}' ");				
				//$this->_p($vendors);die;
				
				if($vendors && !empty($vendors)){
					$vendor = $vendors[0];

					if($return_qbo_vendor_id){
						if($realtime_check_get_obj){
							return $vendor;
						}
						return $this->qbo_clear_braces($vendor->getId());
					}
					return true;
				}
			}
			return false;
		}
		
		if($return_qbo_vendor_id){
			if($realtime_check_get_obj){
				//$this->_p($query_vendor,true);
				if(is_array($query_vendor) && !empty($query_vendor)){
					return $this->qbo_real_time_vendor_check_get_object($query_vendor['qbo_vendorid']);
				}
				return false;
			}
			return (is_array($query_vendor) && !empty($query_vendor))?$query_vendor['qbo_vendorid']:0;
		}
		return (is_array($query_vendor) && !empty($query_vendor))?true:false;
	}

	# New 
	public function qb_check_sub_customer_guest($ParentRef,$customer_data,$return_qbo_customer_id=false,$realtime_check_get_obj=false){
		if($this->is_connected() && !empty($ParentRef) && is_array($customer_data) && !empty($customer_data)){
			$email = $this->get_array_isset($customer_data,'email','',true);
			$field_n = 'PrimaryEmailAddr';
			$field_v = $email;

			if(!empty($field_n) && !empty($field_v)){
				$Context = $this->Context;
				$realm = $this->realm;

				$CustomerService = new QuickBooks_IPP_Service_Customer();				
				$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE {$field_n} = '{$field_v}' AND  Job = true ");
				
				if($customers && !empty($customers)){
					foreach($customers as $customer){						
						$Q_ParentRef = $customer->getParentRef();
						$Q_ParentRef = $this->qbo_clear_braces($Q_ParentRef);
						if(!empty($Q_ParentRef) && $ParentRef == $Q_ParentRef){
							if($return_qbo_customer_id){
								if($realtime_check_get_obj){
									return $customer;
								}
								return $this->qbo_clear_braces($customer->getId());
							}

							return true;
						}
					}					
				}
			}			
		}

		return false;		
	}
	
	public function if_qbo_customer_exists($customer_data,$return_qbo_customer_id=false,$realtime_check_get_obj=false){
		# New
		if(isset($customer_data['ParentRef']) && !empty($customer_data['ParentRef'])){
			return $this->qb_check_sub_customer_guest($customer_data['ParentRef'],$customer_data,$return_qbo_customer_id,$realtime_check_get_obj);
		}

		global $wpdb;
		$name_replace_chars = array(':','\t','\n');

		$wc_customerid = (int) $this->get_array_isset($customer_data,'wc_customerid','',true);
		$display_name = $this->get_array_isset($customer_data,'display_name','',true,100,true,$name_replace_chars);
		$email = $this->get_array_isset($customer_data,'email','',true);

		$shipping_company = $this->get_array_isset($customer_data,'shipping_company','',true,100,true,$name_replace_chars);
		$billing_company = $this->get_array_isset($customer_data,'billing_company','',true,100,true,$name_replace_chars);
		
		/**/
		$firstname = $this->get_array_isset($customer_data,'firstname','',true,25,true,$name_replace_chars);
		$lastname = $this->get_array_isset($customer_data,'lastname','',true,25,true,$name_replace_chars);
		$fl_name = $firstname.' '.$lastname;
		
		$mfb_qbc_em_dn = true;

		# New
		if($this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr') && !isset($customer_data['values_from_order_meta']) && isset($customer_data['order_id'])){
			$o_shipping_company = $this->get_order_meta_hpos($customer_data['order_id'],'_shipping_company',true);
			if(!empty($o_shipping_company)){
				$o_shipping_company = $this->get_array_isset(array('o_shipping_company'=>$o_shipping_company),'o_shipping_company','',true,100,true,$name_replace_chars);
				$shipping_company = $o_shipping_company;
			}
		}
		
		if($this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company') && !isset($customer_data['values_from_order_meta']) && isset($customer_data['order_id'])){
			$o_billing_company = $this->get_order_meta_hpos($customer_data['order_id'],'_billing_company',true);
			if(!empty($o_billing_company)){
				$o_billing_company = $this->get_array_isset(array('o_billing_company'=>$o_billing_company),'o_billing_company','',true,100,true,$name_replace_chars);
				$billing_company = $o_billing_company;
			}
		}
		
		if($this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name') && isset($customer_data['order_id'])){
			if(isset($customer_data['values_from_order_meta'])){
				$obfn = $this->get_array_isset($customer_data,'billing_first_name','',true);
				$obln = $this->get_array_isset($customer_data,'billing_last_name','',true);
			}else{
				$obfn = $this->get_order_meta_hpos($customer_data['order_id'],'_billing_first_name',true);
				$obln = $this->get_order_meta_hpos($customer_data['order_id'],'_billing_last_name',true);
			}

			if(!empty($obfn) || !empty($obln)){
				if(!empty($obfn)){
					$obfn = $this->get_array_isset(array('obfn'=>$obfn),'obfn','',true,25,true,$name_replace_chars);
				}

				if(!empty($obln)){
					$obln = $this->get_array_isset(array('obln'=>$obln),'obln','',true,25,true,$name_replace_chars);
				}
				
				$fl_name = $obfn.' '.$obln;
			}
		}
		
		//31-05-2017
		if($shipping_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr')){
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_customers';
			// Validate table name for security
			if (strpos($table, $wpdb->prefix) === 0) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$query = $wpdb->prepare("SELECT `qbo_customerid` FROM `{$table}` WHERE `dname` = %s AND `dname` !='' ",$shipping_company); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}elseif($billing_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company')){
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_customers';
			// Validate table name for security
			if (strpos($table, $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$query = $wpdb->prepare("SELECT `qbo_customerid` FROM `{$table}` WHERE `dname` = %s AND `dname` !='' ",$billing_company); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}elseif(!empty($fl_name) && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name')){
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_customers';
			// Validate table name for security
			if (strpos($table, $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$query = $wpdb->prepare("SELECT `qbo_customerid` FROM `{$table}` WHERE `dname` = %s AND `dname` !='' ",$fl_name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$mfb_qbc_em_dn = false;
		}else{
			//Map table
			$table = $wpdb->prefix.'mw_wc_qbo_sync_customer_pairs';
			// Validate table name for security
			if (strpos($table, $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$query = $wpdb->prepare("SELECT `qbo_customerid` FROM `{$table}` WHERE `wc_customerid` = %d AND `qbo_customerid` >0 AND `wc_customerid` > 0 ",$wc_customerid); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}

			//Qbo customer table
			if($mfb_qbc_em_dn && empty($this->get_data($query))){ // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_customers';
				if(!empty($email)){
					$table = esc_sql($table);
					$query = $wpdb->prepare("SELECT `qbo_customerid` FROM `{$table}` WHERE `email` = %s AND `email` !='' ",$email); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
				
				if(empty($email) || empty($this->get_data($query))){ // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					if(!empty($display_name) && $this->option_checked('mw_wc_qbo_sync_customer_match_by_name')){ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$query = $wpdb->prepare("SELECT `qbo_customerid` FROM `{$table}` WHERE `dname` = %s AND `dname` !='' ",$display_name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}
				}
				
			}
		}
		
		$query_customer = $this->get_row($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		//$this->_p($query_customer,true);die;

		//31-03-2017
		if(empty($query_customer) && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check')){
			if(($email!='' || (!empty($display_name) && $this->option_checked('mw_wc_qbo_sync_customer_match_by_name'))) && $this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;

				$CustomerService = new QuickBooks_IPP_Service_Customer();

				if($shipping_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr')){
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$shipping_company}' ");
				}elseif($billing_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company')){
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$billing_company}' ");
				}elseif(!empty($fl_name) && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name')){
					$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$fl_name}' ");
				}else{
					if(!empty($email)){
						$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE PrimaryEmailAddr = '{$email}' ");
					}
					
					//
					if(empty($email) || !$customers){
						if(!empty($display_name) && $this->option_checked('mw_wc_qbo_sync_customer_match_by_name')){
							$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE DisplayName = '{$display_name}' ");
						}
					}					
				}

				//$this->_p($customers);die;
				if($customers && !empty($customers)){
					$customer = $customers[0];

					if($return_qbo_customer_id){
						if($realtime_check_get_obj){
							return $customer;
						}
						return $this->qbo_clear_braces($customer->getId());
					}
					return true;
				}
			}
			return false;
		}

		if($return_qbo_customer_id){
			if($realtime_check_get_obj){
				//$this->_p($query_customer,true);
				if(is_array($query_customer) && !empty($query_customer)){
					return $this->qbo_real_time_customer_check_get_object($query_customer['qbo_customerid']);
				}
				return false;
			}
			return (is_array($query_customer) && !empty($query_customer))?$query_customer['qbo_customerid']:0;
		}
		return (is_array($query_customer) && !empty($query_customer))?true:false;

	}
	
	/**/
	public function validate_get_currency_qb_cust_id($qbo_customerid,$_order_currency){
		if($qbo_customerid && !empty($_order_currency) && $this->is_connected()){
			if(!$this->get_qbo_company_setting('is_m_currency')){
				return $qbo_customerid;
			}
			
			$Context = $this->Context;
			$realm = $this->realm;
			
			$CustomerService = new QuickBooks_IPP_Service_Customer();
			$customers = $CustomerService->query($Context,$realm ,"SELECT * FROM Customer WHERE Id = '{$qbo_customerid}' ");
			if($customers && !empty($customers)){
				$customer = $customers[0];
				$CurrencyRef = $customer->getCurrencyRef();
				$CurrencyRef = $this->qcb_s($CurrencyRef);
				
				if($_order_currency == $CurrencyRef){
					return $qbo_customerid;
				}
				
				$DisplayName = $customer->getDisplayName();
				if(empty($DisplayName)){
					return $qbo_customerid;
				}
				
				$cdn = $DisplayName.' - '.$_order_currency;				
				$customers_cc = $CustomerService->query($Context,$realm ,"SELECT Id FROM Customer WHERE DisplayName = '{$cdn}' ");
				
				if($customers_cc && !empty($customers_cc)){
					$customer_cc = $customers_cc[0];					
					return $this->qbo_clear_braces($customer_cc->getId());
				}else{
					//$Id = $this->qbo_clear_braces($customer->getId());					
					$customer_n = $customer;
					$customer_n->unsetId();
					$customer_n->unsetsparse();
					$customer_n->unsetMetaData();
					$customer_n->unsetSyncToken();
					$customer_n->unsetdomain();
					$customer_n->unsetFullyQualifiedName();
					$customer_n->unsetLevel();
					$customer_n->unsetIsProject();
					//
					$customer_n->setDisplayName($cdn);					
					$customer_n->setCurrencyRef("{-$_order_currency}");
					
					$log_title = "";
					$log_details = "";
					$log_status = 0;
					//$this->_p($customer_n);
					
					if ($resp = $CustomerService->add($Context, $realm, $customer_n)){
						$qbo_customerid = $this->qbo_clear_braces($resp);
						/*
						$log_title.="Export Customer #$wc_customerid\n";
						$log_details.="Customer #$wc_customerid has been exported, QuickBooks Customer ID is #$qbo_customerid";
						$log_status = 1;
						$this->save_log($log_title,$log_details,'Customer',$log_status,true,'Add');
						$this->add_qbo_item_obj_into_log_file('Customer Add',$customer_data,$customer,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
						$this->save_qbo_customer_local($qbo_customerid,$firstname,$lastname,$middlename,$company,$display_name,$email);
						$this->save_customer_map($wc_customerid,$qbo_customerid);
						*/
						
						return $qbo_customerid;

					}else{
						/*
						$res_err = $CustomerService->lastError($Context);
						$log_title.="Export Customer Error #$wc_customerid\n";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Customer',$log_status,true,'Add');
						$this->add_qbo_item_obj_into_log_file('Customer Add',$customer_data,$customer,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
						return false;
						*/
					}
				}				
			}
			
		}
		return $qbo_customerid;
	}
	
	public function check_save_automap_vendor_data($w_cus,$all_qbo_vendors,$map_by='email'){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_vendor_pairs";
		$user_email = $w_cus['user_email'];
		$user_email = $this->sanitize($user_email);
		
		$display_name = $w_cus['display_name'];
		$display_name = $this->sanitize($display_name);

		foreach($all_qbo_vendors as $q_vend){
			$is_match_map_vendor = false;
			if($map_by=='email' && $user_email!='' && $user_email==$q_vend['email']){
				$is_match_map_vendor = true;
			}
			
			if($map_by=='name' && $display_name!='' && $display_name==$q_vend['d_name']){
				$is_match_map_vendor = true;
			}
			
			if($is_match_map_vendor){
				$save_data = array();
				$save_data['wc_customerid'] = $w_cus['ID'];
				$save_data['qbo_vendorid'] = $q_vend['qbo_vendorid'];
				$wpdb->insert($map_tbl,$save_data);
				return (int) $wpdb->insert_id;
				break;
			}
		}
	}
	
	public function check_save_automap_customer_data_wf_qf($w_cus,$all_qbo_customers,$cam_wf,$cam_qf,$mo_um=false){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_customer_pairs";
		
		//New for Only Unmapped
		if($mo_um){
			$ID = $w_cus['ID'];
			$map_tbl = esc_sql($map_tbl);
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			$e_mr = $this->get_row($wpdb->prepare("SELECT `id` FROM `{$map_tbl}` WHERE `wc_customerid` = %d ",$ID));
			if(!empty($e_mr)){
				return;
			}
		}
		
		if(!isset($w_cus[$cam_wf])){
			if($cam_wf=='first_name_last_name'){
				$w_cus[$cam_wf] = get_user_meta($w_cus['ID'],'first_name',true) . ' '. get_user_meta($w_cus['ID'],'last_name',true);
			}else{
				$w_cus[$cam_wf] = get_user_meta($w_cus['ID'],$cam_wf,true);
			}			
		}
		
		$wf_v = $this->get_array_isset($w_cus,$cam_wf,'',true);		
		
		if(!empty($cam_wf) && !empty($cam_qf)){
			foreach($all_qbo_customers as $q_cus){
				$is_match_map_customer = false;
				if(isset($q_cus[$cam_qf]) || $cam_qf == 'first_last'){
					if($cam_qf == 'first_last'){
						$qf_v = $this->get_array_isset($q_cus,'first','',true) . ' '. $this->get_array_isset($q_cus,'last','',true);
					}else{
						$qf_v = $this->get_array_isset($q_cus,$cam_qf,'',true);
					}
					
					if($wf_v!='' && strtoupper($wf_v) == strtoupper($qf_v)){
						$is_match_map_customer = true;
					}
					
					if($is_match_map_customer){
						$save_data = array();
						$save_data['wc_customerid'] = $w_cus['ID'];
						$save_data['qbo_customerid'] = $q_cus['qbo_customerid'];
						$wpdb->insert($map_tbl,$save_data);
						return (int) $wpdb->insert_id;
						break;
					}
				}
			}
		}
	}
	
	public function check_save_automap_customer_data($w_cus,$all_qbo_customers,$map_by='email'){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_customer_pairs";
		$user_email = $w_cus['user_email'];
		$user_email = $this->sanitize($user_email);
		
		$display_name = $w_cus['display_name'];
		$display_name = $this->sanitize($display_name);

		foreach($all_qbo_customers as $q_cus){
			$is_match_map_customer = false;
			if($map_by=='email' && $user_email!='' && $user_email==$q_cus['email']){
				$is_match_map_customer = true;
			}
			
			if($map_by=='name' && $display_name!='' && $display_name==$q_cus['d_name']){
				$is_match_map_customer = true;
			}
			
			if($is_match_map_customer){
				$save_data = array();
				$save_data['wc_customerid'] = $w_cus['ID'];
				$save_data['qbo_customerid'] = $q_cus['qbo_customerid'];
				$wpdb->insert($map_tbl,$save_data);
				return (int) $wpdb->insert_id;
				break;
			}
		}
	}
	
	public function AutoMapCustomerWfQf($cam_wf,$cam_qf,$mo_um=false){
		global $wpdb;
		$map_count = 0;
		
		if($this->is_plugin_active('customer-custom-post-type-map-for-myworks-qbo-sync')){
			return $map_count;
		}
		
		if(empty($cam_wf) || empty($cam_qf)){
			return $map_count;
		}
		
		if(!is_array($this->get_n_cam_wf_list()) || !is_array($this->get_n_cam_qf_list())){
			return $map_count;
		}
		$cam_wf_la = $this->get_n_cam_wf_list();
		$cam_qf_la = $this->get_n_cam_qf_list();
		if(!isset($cam_wf_la[$cam_wf]) || !isset($cam_qf_la[$cam_qf])){
			return $map_count;
		}
		
		$roles = 'customer'; // we can use multiple role comma separeted
		
		$ext_roles = $this->get_option('mw_wc_qbo_sync_wc_cust_role');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}

		if ( ! is_array( $roles ) ){			
			$roles = array_map('trim',explode( ",", $roles ));
		}
		
		$sql = '
			SELECT  ' . $wpdb->users . '.ID, ' . $wpdb->users . '.display_name, ' . $wpdb->users . '.user_email, ' . $wpdb->users . '.user_login
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
			if ( $i < count( $roles ) ) $sql .= ' OR ';
			$i++;
		}
		$sql .= ' ) ';
		
		if($cam_qf=='first_last'){
			$cam_qf_cl = "`first` , `last`";
		}else{
			$cam_qf_cl = "`$cam_qf`";
		}		
		
		$all_wc_customers = $this->get_data($sql);
		$table_qbo_customers = $wpdb->prefix."mw_wc_qbo_sync_qbo_customers";
		$cam_qf_cl_esc = ($cam_qf=='first_last') ? "`first` , `last`" : "`" . esc_sql($cam_qf) . "`";
		$all_qbo_customers = $this->get_data("SELECT `qbo_customerid`, {$cam_qf_cl_esc} FROM `{$table_qbo_customers}`");
		
		if(!$mo_um){
			$table = $wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs';
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
			}
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
			}
		}
		
		if(is_array($all_wc_customers) && !empty($all_wc_customers) && is_array($all_qbo_customers) && !empty($all_qbo_customers)){
			foreach($all_wc_customers as $w_cus){
				$insert_id = (int) $this->check_save_automap_customer_data_wf_qf($w_cus,$all_qbo_customers,$cam_wf,$cam_qf,$mo_um);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_customers);
		unset($all_qbo_customers);
		
		return $map_count;
	}
	
	public function AutoMapCustomer($map_by='email'){
		global $wpdb;
		$map_count = 0;
		
		if($this->is_plugin_active('customer-custom-post-type-map-for-myworks-qbo-sync')){
			return $map_count;
		}
		
		$roles = 'customer'; // we can use multiple role comma separeted

		$ext_roles = $this->get_option('mw_wc_qbo_sync_wc_cust_role');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}

		if ( ! is_array( $roles ) ){
			//$roles = array_walk( explode( ",", $roles ), 'trim' );
			$roles = array_map('trim',explode( ",", $roles ));
		}

		$sql = '
			SELECT  ' . $wpdb->users . '.ID, ' . $wpdb->users . '.display_name, ' . $wpdb->users . '.user_email
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
			if ( $i < count( $roles ) ) $sql .= ' OR ';
			$i++;
		}
		$sql .= ' ) ';

		//$sql = "SELECT `ID` , `user_email` , `display_name` FROM ".$wpdb->users."";

		$all_wc_customers = $this->get_data($sql);
		$table_qbo_customers = $wpdb->prefix."mw_wc_qbo_sync_qbo_customers";
		$all_qbo_customers = $this->get_data("SELECT `qbo_customerid`, `email` , `dname` FROM `{$table_qbo_customers}`");

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs';
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		if(is_array($all_wc_customers) && !empty($all_wc_customers) && is_array($all_qbo_customers) && !empty($all_qbo_customers)){
			foreach($all_wc_customers as $w_cus){
				$insert_id = (int) $this->check_save_automap_customer_data($w_cus,$all_qbo_customers,$map_by);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_customers);
		unset($all_qbo_customers);
		return $map_count;
	}
	
	//
	public function AutoMapVendor($map_by='email'){
		global $wpdb;
		$map_count = 0;
		$roles = ''; // we can use multiple role comma separeted
		
		$ext_roles = $this->get_option('mw_wc_qbo_sync_compt_np_wuqbovendor_wcur');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}
		
		if(empty($roles)){
			return $map_count;
		}

		if ( ! is_array( $roles ) ){
			//$roles = array_walk( explode( ",", $roles ), 'trim' );
			$roles = array_map('trim',explode( ",", $roles ));
		}

		$sql = '
			SELECT  ' . $wpdb->users . '.ID, ' . $wpdb->users . '.display_name, ' . $wpdb->users . '.user_email
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
			if ( $i < count( $roles ) ) $sql .= ' OR ';
			$i++;
		}
		$sql .= ' ) ';

		//$sql = "SELECT `ID` , `user_email` , `display_name` FROM ".$wpdb->users."";

		$all_wc_customers = $this->get_data($sql);
		$table_qbo_vendors = $wpdb->prefix."mw_wc_qbo_sync_qbo_vendors";
		$all_qbo_vendors = $this->get_data("SELECT `qbo_vendorid`, `email` , `dname` FROM `{$table_qbo_vendors}`");

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs';
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
		}
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
		}

		if(is_array($all_wc_customers) && !empty($all_wc_customers) && is_array($all_qbo_vendors) && !empty($all_qbo_vendors)){
			foreach($all_wc_customers as $w_cus){
				$insert_id = (int) $this->check_save_automap_vendor_data($w_cus,$all_qbo_vendors,$map_by);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_customers);
		unset($all_qbo_vendors);
		return $map_count;
	}
	
	public function AutoMapVendorByName(){
		return $this->AutoMapVendor('name');
	}
	
	//24-03-2017
	public function AutoMapCustomerNew(){
		global $wpdb;
		
		if($this->is_plugin_active('customer-custom-post-type-map-for-myworks-qbo-sync')){
			return 0;
		}
		
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs';
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
		}
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
		}

		$roles = 'customer'; // we can use multiple role comma separeted

		$ext_roles = $this->get_option('mw_wc_qbo_sync_wc_cust_role');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}

		if ( ! is_array( $roles ) ){
			//$roles = array_walk( explode( ",", $roles ), 'trim' );
			$roles = array_map('trim',explode( ",", $roles ));
		}

		$sql_count = '
			SELECT  COUNT(DISTINCT(' . $wpdb->users . '.ID))
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id,
			'.$wpdb->prefix.'mw_wc_qbo_sync_qbo_customers qc
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql_count .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
			if ( $i < count( $roles ) ) $sql_count .= ' OR ';
			$i++;
		}
		$sql_count .= ' ) ';

		$sql_count.=' AND '. $wpdb->users . '.user_email !=\'\' ';
		$sql_count.=' AND '. $wpdb->users . '.user_email = qc.email';

		$max_limit = 1000;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Complex query with WordPress core table names and validated role values
		$count = (int) $wpdb->get_var($sql_count);
		if(!$count){return false;}

		$batchCount =  ($max_limit >= $count) ? 1 : ceil($count / $max_limit);

		for ($i=0; $i<$batchCount; $i++) {
			$startPos = $i*$max_limit;
			$sql = '
				SELECT  DISTINCT(' . $wpdb->users . '.ID),qc.qbo_customerid
				FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
				ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id,
				'.$wpdb->prefix.'mw_wc_qbo_sync_qbo_customers qc
				WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
				AND     (
			';
			$j = 1;
			foreach ( $roles as $role ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
				$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
				if ( $j < count( $roles ) ) $sql .= ' OR ';
				$j++;
			}
			$sql .= ' ) ';

			$sql.=' AND '. $wpdb->users . '.user_email !=\'\' ';
			$sql.=' AND '. $wpdb->users . '.user_email = qc.email ';
			$sql.=' GROUP BY '. $wpdb->users . '.ID';
			$sql.=" LIMIT {$startPos},{$max_limit}";

			$match_data = $this->get_data($sql);
			//$this->_p($match_data);continue;
			$c_map_ivs = '';
			if(is_array($match_data) && !empty($match_data)){
				foreach($match_data as $md){
					$c_map_ivs.='('.(int) $md['ID'].','.(int) $md['qbo_customerid'].'),';
				}
			}
			if($c_map_ivs!=''){
				$c_map_ivs = substr($c_map_ivs,0,-1);
				$customer_pairs_table = $wpdb->prefix.'mw_wc_qbo_sync_customer_pairs';
				$c_map_insert_q = "INSERT INTO `{$customer_pairs_table}` (wc_customerid,qbo_customerid) VALUES {$c_map_ivs}";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with validated integer pairs
				$wpdb->query($c_map_insert_q);
			}
		}

		return $count;
	}
	
	public function AutoMapCustomerByName(){
		return $this->AutoMapCustomer('name');
	}
	
	public function AutoMapCustomerByNameNew(){
		global $wpdb;
		
		if($this->is_plugin_active('customer-custom-post-type-map-for-myworks-qbo-sync')){
			return 0;
		}

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs';
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_customer_pairs', $wpdb->prefix) === 0) {
			$table = esc_sql($table);
			$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}

		$roles = 'customer'; // we can use multiple role comma separeted

		$ext_roles = $this->get_option('mw_wc_qbo_sync_wc_cust_role');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}

		if ( ! is_array( $roles ) ){
			//$roles = array_walk( explode( ",", $roles ), 'trim' );
			$roles = array_map('trim',explode( ",", $roles ));
		}

		$roles_conditions = array();
		$roles_params = array();
		foreach ( $roles as $role ) {
			$roles_conditions[] = $wpdb->usermeta . '.meta_value LIKE %s';
			$roles_params[] = '%"' . $wpdb->esc_like($role) . '"%';
		}
		$roles_clause = implode(' OR ', $roles_conditions);
		
		$qbo_table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_customers';
		$qbo_table = esc_sql($qbo_table);
		$capabilities_key = esc_sql($wpdb->prefix . 'capabilities');
		
		$sql_count = $wpdb->prepare("SELECT COUNT(DISTINCT(" . $wpdb->users . ".ID)) FROM " . $wpdb->users . " INNER JOIN " . $wpdb->usermeta . " ON " . $wpdb->users . ".ID = " . $wpdb->usermeta . ".user_id, `{$qbo_table}` qc WHERE " . $wpdb->usermeta . ".meta_key = %s AND ({$roles_clause}) AND " . $wpdb->users . ".display_name != '' AND " . $wpdb->users . ".display_name = qc.dname AND qc.qbo_customerid > 0", array_merge(array($capabilities_key), $roles_params)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $roles_clause contains properly escaped LIKE %s placeholders with corresponding parameters

		$max_limit = 1000;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql_count was prepared above using $wpdb->prepare()
		$count = (int) $wpdb->get_var($sql_count);
		if(!$count){return false;}

		$batchCount =  ($max_limit >= $count) ? 1 : ceil($count / $max_limit);

		for ($i=0; $i<$batchCount; $i++) {
			$startPos = $i*$max_limit;
			$sql = '
				SELECT  DISTINCT(' . $wpdb->users . '.ID),qc.qbo_customerid
				FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
				ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id,
				'.$wpdb->prefix.'mw_wc_qbo_sync_qbo_customers qc
				WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
				AND     (
			';
			$j = 1;
			foreach ( $roles as $role ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
				$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
				if ( $j < count( $roles ) ) $sql .= ' OR ';
				$j++;
			}
			$sql .= ' ) ';

			$sql.=' AND '. $wpdb->users . '.display_name !=\'\' ';
			$sql.=' AND '. $wpdb->users . '.display_name = qc.dname ';
			$sql.=' AND qc.qbo_customerid > 0';
			$sql.=" LIMIT {$startPos},{$max_limit}";

			$match_data = $this->get_data($sql);
			//$this->_p($match_data);continue;
			$c_map_ivs = '';
			if(is_array($match_data) && !empty($match_data)){
				foreach($match_data as $md){
					$c_map_ivs.='('.(int) $md['ID'].','.(int) $md['qbo_customerid'].'),';
				}
			}
			if($c_map_ivs!=''){
				$c_map_ivs = substr($c_map_ivs,0,-1);
				$customer_pairs_table = $wpdb->prefix.'mw_wc_qbo_sync_customer_pairs';
				$c_map_insert_q = "INSERT INTO `{$customer_pairs_table}` (wc_customerid,qbo_customerid) VALUES {$c_map_ivs}";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with validated integer pairs
				$wpdb->query($c_map_insert_q);
			}
		}

		return $count;
	}
	
	//
	public function check_save_automap_product_data_wf_qf($w_pro,$all_qbo_products,$pam_wf,$pam_qf,$mo_um=false){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_product_pairs";
		
		//New for Only Unmapped
		if($mo_um){
			$ID = $w_pro['ID'];
			$map_tbl = esc_sql($map_tbl);
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			$e_mr = $this->get_row($wpdb->prepare("SELECT `id` FROM `{$map_tbl}` WHERE `wc_product_id` = %d ",$ID));
			if(!empty($e_mr)){
				return;
			}
		}
		
		$wf_v = $this->get_array_isset($w_pro,$pam_wf,'',true);
		// Only against the QuickBooks SKU, because that is the one field the push filled from
		// the MPN and cut at 100 characters. Matching MPN against the item Name is older
		// behaviour and is left exactly as it was - cutting the value there could bind an item
		// whose name happens to equal the shortened MPN, which it never matched before.
		//
		// The cut is applied to the raw value and decoded afterwards, in that order, because
		// get_array_isset() decodes entities first and that changes where 100 characters lands.
		// QuickBooks holds decode(cut(raw)); comparing cut(decode(raw)) would differ. Refs #464
		if($pam_wf=='mpn' && $pam_qf=='sku'){
			$wf_raw = isset($w_pro[$pam_wf])?$w_pro[$pam_wf]:'';
			$wf_v = $this->get_array_isset(array('v'=>$this->normalise_mpn_for_qbo($wf_raw)),'v','',true);
		}
		//$this->_p($wf_v);

		foreach($all_qbo_products as $q_pro){
			$is_match_map_product = false;
			if(isset($q_pro[$pam_qf])){
				//$this->_p($wf_v);
				$qf_v = stripslashes($this->get_array_isset($q_pro,$pam_qf,'',true));
				// MPN is compared strictly: loose == reads numeric strings as numbers, so MPN
				// "001" would bind to an unrelated QuickBooks SKU "1". Refs #464
				if($pam_wf=='mpn'){
					if((string) $wf_v!=='' && strtoupper((string) $wf_v) === strtoupper((string) $qf_v)){
						$is_match_map_product = true;
					}
				}elseif($wf_v!='' && strtoupper($wf_v) == strtoupper($qf_v)){
					$is_match_map_product = true;
				}
			}
			
			if($is_match_map_product){
				$save_data = array();
				$save_data['wc_product_id'] = $w_pro['ID'];
				$save_data['quickbook_product_id'] = $q_pro['itemid'];
				$wpdb->insert($map_tbl,$save_data);
				return (int) $wpdb->insert_id;
				break;
			}
		}
	}
	
	public function check_save_automap_product_data($w_pro,$all_qbo_products,$map_by='sku'){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_product_pairs";
		$sku = $this->sanitize($w_pro['sku']);
		$name = $this->sanitize($w_pro['name']);

		foreach($all_qbo_products as $q_pro){
			//15-03-2017
			$is_match_map_product = false;
			$q_sku = stripslashes($q_pro['sku']);
			$q_name = stripslashes($q_pro['name']);

			if($map_by=='sku' && $sku!=''){
				if($sku==$q_sku){
					$is_match_map_product = true;
				}
				if($q_sku=='' && $sku==$q_name){
					$is_match_map_product = true;
				}
			}

			if($map_by=='name' && $name!=''){
				if($name==$q_name){
					$is_match_map_product = true;
				}
			}

			if($is_match_map_product){
				$save_data = array();
				$save_data['wc_product_id'] = $w_pro['ID'];
				$save_data['quickbook_product_id'] = $q_pro['itemid'];
				$wpdb->insert($map_tbl,$save_data);
				return (int) $wpdb->insert_id;
				break;
			}
		}
	}
	
	//
	public function AutoMapProductWfQf($pam_wf,$pam_qf,$mo_um=false){
		global $wpdb;
		$map_count = 0;
		
		if(empty($pam_wf) || empty($pam_qf)){
			return $map_count;
		}
		
		if(!is_array($this->get_n_pam_wf_list()) || !is_array($this->get_n_pam_qf_list())){
			return $map_count;
		}
		$pam_wf_la = $this->get_n_pam_wf_list();
		$pam_qf_la = $this->get_n_pam_qf_list();
		if(!isset($pam_wf_la[$pam_wf]) || !isset($pam_qf_la[$pam_qf])){
			return $map_count;
		}
		
		$m_whr = '';
		$m_join = '';
		$m_slt = '';
		if($pam_wf=='sku'){
			$m_whr.=" AND pm1.meta_value!=''";
		}
		
		// MPN is a second postmeta column alongside SKU. The join is added only when MPN
		// is the chosen field, so every other automap runs the exact query it ran before.
		// WooCommerce 11.4 stores it under _mpn; earlier versions simply match nothing.
		// Refs #464
		if($pam_wf=='mpn'){
			$m_whr.=" AND pm2.meta_value!=''";
			$m_join.=" LEFT JOIN ".$wpdb->postmeta." pm2 ON ( pm2.post_id = p.ID AND pm2.meta_key = '_mpn' )";
			$m_slt.=" , pm2.meta_value AS mpn";
		}
		
		$sql = "
			SELECT DISTINCT(p.ID), p.post_title AS name, pm1.meta_value AS sku{$m_slt}
			FROM ".$wpdb->posts." p
			LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID
			AND pm1.meta_key =  '_sku' )
			{$m_join}
			WHERE p.post_type =  'product'
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			{$m_whr}
		";
		
		$all_wc_products = $this->get_data($sql);
		$table_qbo_items = $wpdb->prefix."mw_wc_qbo_sync_qbo_items";
		
		// Nothing beyond name and sku is read now that MPN is not a QuickBooks field. A store
		// that saved MPN before never reaches here - the list check above returns first, so the
		// run stops instead of matching on an empty column. Refs #464
		$q_slt = '';
		$all_qbo_products = $this->get_data("SELECT `itemid`, `sku` , `name`{$q_slt} FROM `{$table_qbo_items}`");
		
		if(!$mo_um){
			$table = $wpdb->prefix . 'mw_wc_qbo_sync_product_pairs';
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_product_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_product_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}
		
		if(is_array($all_wc_products) && !empty($all_wc_products) && is_array($all_qbo_products) && !empty($all_qbo_products)){
			foreach($all_wc_products as $w_pro){
				$insert_id = (int) $this->check_save_automap_product_data_wf_qf($w_pro,$all_qbo_products,$pam_wf,$pam_qf,$mo_um);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_products);
		unset($all_qbo_products);
		return $map_count;
	}
	
	public function AutoMapProduct($map_by='sku'){
		global $wpdb;
		$map_count = 0;
		$status = 'publish';

		$m_whr = '';
		if($map_by=='sku'){
			$m_whr.=" AND pm1.meta_value!=''";
		}
		
		$sql = "
			SELECT DISTINCT(p.ID), p.post_title AS name, pm1.meta_value AS sku
			FROM ".$wpdb->posts." p
			LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID
			AND pm1.meta_key =  '_sku' )
			WHERE p.post_type =  'product'
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			{$m_whr}
		";
		
		$all_wc_products = $this->get_data($sql);
		$all_qbo_products = $this->get_data("SELECT `itemid`, `sku` , `name` FROM ".$wpdb->prefix."mw_wc_qbo_sync_qbo_items");

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name and condition for bulk delete
	$wpdb->query("DELETE FROM `".$wpdb->prefix."mw_wc_qbo_sync_product_pairs` WHERE `id` > 0 ");
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name for bulk truncate
	$wpdb->query("TRUNCATE TABLE `".$wpdb->prefix."mw_wc_qbo_sync_product_pairs` ");

		if(is_array($all_wc_products) && !empty($all_wc_products) && is_array($all_qbo_products) && !empty($all_qbo_products)){
			foreach($all_wc_products as $w_pro){
				$insert_id = (int) $this->check_save_automap_product_data($w_pro,$all_qbo_products,$map_by);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_products);
		unset($all_qbo_products);
		return $map_count;
	}
	
	/**/
	public function AutoMapVariationWfQf_N($vam_wf,$vam_qf,$mo_um=false){
		global $wpdb;
		
		/**/
		$set_met = false;
		if($set_met){
			ini_set('max_execution_time', 0);
			set_time_limit(0);
		}
		
		$map_count = 0;
		
		if(empty($vam_wf) || empty($vam_qf)){
			return $map_count;
		}
		
		if(!is_array($this->get_n_vam_wf_list()) || !is_array($this->get_n_vam_qf_list())){
			return $map_count;
		}
		$vam_wf_la = $this->get_n_vam_wf_list();
		$vam_qf_la = $this->get_n_vam_qf_list();
		if(!isset($vam_wf_la[$vam_wf]) || !isset($vam_qf_la[$vam_qf])){
			return $map_count;
		}
		
		$m_whr = '';
		$m_join = '';
		$m_slt = '';
		
		// SKU and MPN are both postmeta-backed, so they join the same way and only the
		// meta key differs. WooCommerce 11.4 stores the MPN under _mpn; on earlier
		// versions the join simply matches nothing. Refs #464
		$m_meta_key = '';
		if($vam_wf=='sku'){
			$m_meta_key = '_sku';
		}elseif($vam_wf=='mpn'){
			$m_meta_key = '_mpn';
		}
		
		if($m_meta_key!=''){
			$m_whr.=" AND pm1.meta_value!=''";
			$m_join.=" INNER JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID
			AND pm1.meta_key =  '".esc_sql($m_meta_key)."' )";
			
			$m_slt.=" , pm1.meta_value AS ".(($vam_wf=='mpn')?'mpn':'sku');
		}
		
		// Safely construct the SQL query
		$posts_table = esc_sql($wpdb->posts);
		$postmeta_table = esc_sql($wpdb->postmeta);
		
		if($m_meta_key!=''){
			$sql_c = $wpdb->prepare("SELECT COUNT(*) FROM {$posts_table} p INNER JOIN {$postmeta_table} pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key = %s ) WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND pm1.meta_value != ''", $m_meta_key, 'product_variation'); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
		} else {
			$sql_c = $wpdb->prepare("SELECT COUNT(*) FROM {$posts_table} p WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit')", 'product_variation'); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped with esc_sql() above
		}
		
		$mml = 500;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql_c was prepared above using $wpdb->prepare()
		$amc = (int) $wpdb->get_var($sql_c);
		
		$mbc =  ($mml >= $amc) ? 1 : ceil($amc / $mml);
		
		/**/
		$li = 0;
		$amlcd_a = get_option('mw_wc_qbo_sync_automap_last_c_data');
		if(!is_array($amlcd_a)){$amlcd_a = array();}
		if(!empty($amlcd_a) && isset($amlcd_a['pv']) && is_array($amlcd_a['pv']) && !empty($amlcd_a['pv'])){
			$lcd_pv = $amlcd_a['pv'];
			if($lcd_pv['wk'] == $vam_wf && $lcd_pv['qk'] == $vam_qf){
				if($lcd_pv['li'] != $mbc){
					$li = $lcd_pv['li'];
				}
			}
		}
		
		$all_wc_variations = array();
		//$all_qbo_products = array();
		
		if(!$mo_um){
			$table = $wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs';
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}
		
		$table_qbo_items = $wpdb->prefix."mw_wc_qbo_sync_qbo_items";
		
		// See AutoMapProductWfQf(). Refs #464
		$q_slt = '';
		$all_qbo_products = $this->get_data("SELECT `itemid`, `sku` , `name`{$q_slt} FROM `{$table_qbo_items}`");
		
		for ($i=$li; $i<$mbc; $i++) {
			$mlo = $i*$mml;
			
			$sql_d = "
				SELECT DISTINCT(p.ID), p.post_title AS name {$m_slt}
				FROM ".$wpdb->posts." p	
				{$m_join}
				WHERE p.post_type =  'product_variation'
				AND p.post_status NOT IN('trash','auto-draft','inherit')
				{$m_whr}
				ORDER BY name ASC
				LIMIT {$mlo}, {$mml}
			";
			
			$all_wc_variations = $this->get_data($sql_d);
			
			if(is_array($all_wc_variations) && !empty($all_wc_variations) && is_array($all_qbo_products) && !empty($all_qbo_products)){
				foreach($all_wc_variations as $w_pro){
					$insert_id = (int) $this->check_save_automap_variation_data_wf_qf($w_pro,$all_qbo_products,$vam_wf,$vam_qf,$mo_um);
					if($insert_id>0){
						$map_count++;
					}
				}
			}
			
			//
			$amlcd_a['pv'] = array(
				'wk' => $vam_wf,
				'qk' => $vam_qf,
				'li' => $i+1,
			);
			update_option('mw_wc_qbo_sync_automap_last_c_data',$amlcd_a,'no');
		}
		
		unset($all_wc_variations);
		unset($all_qbo_products);

		# New
		if(is_array($amlcd_a) && isset($amlcd_a['pv'])){
			unset($amlcd_a['pv']);
			update_option('mw_wc_qbo_sync_automap_last_c_data',$amlcd_a,'no');
		}
		
		return $map_count;
	}
	
	public function AutoMapVariationWfQf($vam_wf,$vam_qf,$mo_um=false){
		//
		$foapn = true;
		if($foapn){
			return $this->AutoMapVariationWfQf_N($vam_wf,$vam_qf,$mo_um);
		}
		
		global $wpdb;
		
		/**/
		$set_met = false;
		if($set_met){
			ini_set('max_execution_time', 0);
			set_time_limit(0);
		}
		
		$map_count = 0;
		
		if(empty($vam_wf) || empty($vam_qf)){
			return $map_count;
		}
		
		if(!is_array($this->get_n_vam_wf_list()) || !is_array($this->get_n_vam_qf_list())){
			return $map_count;
		}
		$vam_wf_la = $this->get_n_vam_wf_list();
		$vam_qf_la = $this->get_n_vam_qf_list();
		if(!isset($vam_wf_la[$vam_wf]) || !isset($vam_qf_la[$vam_qf])){
			return $map_count;
		}
		
		$m_whr = '';
		if($vam_wf=='sku'){
			$m_whr.=" AND pm1.meta_value!=''";
		}
		
		$sql = "
			SELECT DISTINCT(p.ID), p.post_title AS name, pm1.meta_value AS sku
			FROM ".$wpdb->posts." p
			LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID
			AND pm1.meta_key =  '_sku' )
			WHERE p.post_type =  'product_variation'
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			{$m_whr}
		";
		$all_wc_variations = $this->get_data($sql);
		$table_qbo_items = $wpdb->prefix."mw_wc_qbo_sync_qbo_items";
		$all_qbo_products = $this->get_data("SELECT `itemid`, `sku` , `name` FROM `{$table_qbo_items}`");
		
		if(!$mo_um){
			$table = $wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs';
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs', $wpdb->prefix) === 0) {
				$wpdb->query("DELETE FROM `{$table}` WHERE `id` > 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
			if (strpos($wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs', $wpdb->prefix) === 0) {
				$table = esc_sql($table);
				$wpdb->query("TRUNCATE TABLE `{$table}` "); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			}
		}		
		
		if(is_array($all_wc_variations) && !empty($all_wc_variations) && is_array($all_qbo_products) && !empty($all_qbo_products)){
			foreach($all_wc_variations as $w_pro){
				$insert_id = (int) $this->check_save_automap_variation_data_wf_qf($w_pro,$all_qbo_products,$vam_wf,$vam_qf,$mo_um);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_variations);
		unset($all_qbo_products);
		return $map_count;
	}
	
	public function AutoMapVariation($map_by='sku'){
		global $wpdb;
		$map_count = 0;
		$status = 'publish';

		$m_whr = '';
		if($map_by=='sku'){
			$m_whr.=" AND pm1.meta_value!=''";
		}
		
		$sql = "
			SELECT DISTINCT(p.ID), p.post_title AS name, pm1.meta_value AS sku
			FROM ".$wpdb->posts." p
			LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID
			AND pm1.meta_key =  '_sku' )
			WHERE p.post_type =  'product_variation'
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			{$m_whr}
		";
		$all_wc_variations = $this->get_data($sql);
		$all_qbo_products = $this->get_data("SELECT `itemid`, `sku` , `name` FROM ".$wpdb->prefix."mw_wc_qbo_sync_qbo_items");
		
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name and condition for bulk delete
	$wpdb->query("DELETE FROM `".$wpdb->prefix."mw_wc_qbo_sync_variation_pairs` WHERE `id` > 0 ");
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name for bulk truncate
	$wpdb->query("TRUNCATE TABLE `".$wpdb->prefix."mw_wc_qbo_sync_variation_pairs` ");

		if(is_array($all_wc_variations) && !empty($all_wc_variations) && is_array($all_qbo_products) && !empty($all_qbo_products)){
			foreach($all_wc_variations as $w_pro){
				$insert_id = (int) $this->check_save_automap_variation_data($w_pro,$all_qbo_products,$map_by);
				if($insert_id>0){
					$map_count++;
				}
			}
		}
		unset($all_wc_variations);
		unset($all_qbo_products);
		return $map_count;
		
	}
	
	public function AutoMapVariationByName(){
		return $this->AutoMapVariation('name');
	}
	
	public function check_save_automap_variation_data_wf_qf($w_pro,$all_qbo_products,$vam_wf,$vam_qf,$mo_um=false){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_variation_pairs";
		
		//New for Only Unmapped
		if($mo_um){
			$ID = $w_pro['ID'];
			$map_tbl = esc_sql($map_tbl);
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			$e_mr = $this->get_row($wpdb->prepare("SELECT `id` FROM `{$map_tbl}` WHERE `wc_variation_id` = %d ",$ID));
			if(!empty($e_mr)){
				return;
			}
		}
		
		$wf_v = $this->get_array_isset($w_pro,$vam_wf,'',true);
		// See check_save_automap_product_data_wf_qf(). Refs #464
		if($vam_wf=='mpn' && $vam_qf=='sku'){
			$wf_raw = isset($w_pro[$vam_wf])?$w_pro[$vam_wf]:'';
			$wf_v = $this->get_array_isset(array('v'=>$this->normalise_mpn_for_qbo($wf_raw)),'v','',true);
		}

		foreach($all_qbo_products as $q_pro){
			$is_match_map_variation = false;
			if(isset($q_pro[$vam_qf])){
				//$this->_p($wf_v);
				$qf_v = stripslashes($this->get_array_isset($q_pro,$vam_qf,'',true));
				// See check_save_automap_product_data_wf_qf(). Refs #464
				if($vam_wf=='mpn'){
					if((string) $wf_v!=='' && strtoupper((string) $wf_v) === strtoupper((string) $qf_v)){
						$is_match_map_variation = true;
					}
				}elseif($wf_v!='' && strtoupper($wf_v) == strtoupper($qf_v)){
					$is_match_map_variation = true;
				}
			}
			
			if($is_match_map_variation){
				$save_data = array();
				$save_data['wc_variation_id'] = $w_pro['ID'];
				$save_data['quickbook_product_id'] = $q_pro['itemid'];
				$wpdb->insert($map_tbl,$save_data);
				return (int) $wpdb->insert_id;
				break;
			}
		}
	}
	
	public function check_save_automap_variation_data($w_pro,$all_qbo_products,$map_by='sku'){
		global $wpdb;
		$map_tbl = $wpdb->prefix."mw_wc_qbo_sync_variation_pairs";
		$sku = $this->sanitize($w_pro['sku']);
		$name = $this->sanitize($w_pro['name']);

		foreach($all_qbo_products as $q_pro){
			$is_match_map_variation = false;

			if($map_by=='sku' && $sku!=''){
				if($sku==$q_pro['sku']){
					$is_match_map_variation = true;
				}
				if(!$is_match_map_variation && $q_pro['sku']=='' && $sku==$q_pro['name']){ 
					$is_match_map_variation = true;
				}
			}
			
			if($map_by=='name' && $name!=''){
				if($name==$q_pro['name']){
					$is_match_map_variation = true;
				}
			}
			
			if($is_match_map_variation){
				$save_data = array();
				$save_data['wc_variation_id'] = $w_pro['ID'];
				$save_data['quickbook_product_id'] = $q_pro['itemid'];
				$wpdb->insert($map_tbl,$save_data);
				return (int) $wpdb->insert_id;
				break;
			}
		}
	}
	
	public function AutoMapVariationNew(){
		global $wpdb;

		$variation_pairs_table = $wpdb->prefix."mw_wc_qbo_sync_variation_pairs";
		$variation_pairs_table = esc_sql($variation_pairs_table);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
		$wpdb->query("DELETE FROM `{$variation_pairs_table}` WHERE `id` > 0 ");
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
		$wpdb->query("TRUNCATE TABLE `{$variation_pairs_table}` ");
		
		$status = 'publish';
		$qbo_items_table = $wpdb->prefix."mw_wc_qbo_sync_qbo_items";
		$qbo_items_table = esc_sql($qbo_items_table);
		$sql_count = $wpdb->prepare("SELECT COUNT(DISTINCT(p.ID)) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key = %s ), `{$qbo_items_table}` qp WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND pm1.meta_value != '' AND qp.itemid > 0 AND (qp.sku=pm1.meta_value OR (qp.sku='' AND pm1.meta_value=qp.name))", '_sku', 'product_variation'); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above

		$max_limit = 1000;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql_count was prepared above using $wpdb->prepare()
		$count = (int) $wpdb->get_var($sql_count);
		if(!$count){return false;}

		$batchCount =  ($max_limit >= $count) ? 1 : ceil($count / $max_limit);

		for ($i=0; $i<$batchCount; $i++) {
			$startPos = $i*$max_limit;

			$sql = $wpdb->prepare("SELECT DISTINCT(p.ID), qp.itemid FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key = %s ), `{$qbo_items_table}` qp WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND pm1.meta_value != '' AND qp.itemid > 0 AND (qp.sku=pm1.meta_value OR (qp.sku='' AND pm1.meta_value=qp.name)) GROUP BY p.ID LIMIT %d,%d", '_sku', 'product_variation', $startPos, $max_limit); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			
			$match_data = $this->get_data($sql);
			$p_map_ivs = '';
			if(is_array($match_data) && !empty($match_data)){
				foreach($match_data as $md){
					$p_map_ivs.='('.(int) $md['ID'].','.(int) $md['itemid'].'),';
				}
			}
			if($p_map_ivs!=''){
				$p_map_ivs = substr($p_map_ivs,0,-1);
				$p_map_insert_q = "INSERT INTO `{$variation_pairs_table}` (wc_variation_id,quickbook_product_id) VALUES {$p_map_ivs}";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with validated integer pairs
				$wpdb->query($p_map_insert_q);
			}
		}
		return $count;
	}

	//24-03-2017
	public function AutoMapProductNew(){
		global $wpdb;

		$product_pairs_table = $wpdb->prefix."mw_wc_qbo_sync_product_pairs";
		$product_pairs_table = esc_sql($product_pairs_table);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
		$wpdb->query("DELETE FROM `{$product_pairs_table}` WHERE `id` > 0 ");
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
		$wpdb->query("TRUNCATE TABLE `{$product_pairs_table}` ");

		$status = 'publish';
		$qbo_items_table = $wpdb->prefix."mw_wc_qbo_sync_qbo_items";
		$qbo_items_table = esc_sql($qbo_items_table);
		$sql_count = $wpdb->prepare("SELECT COUNT(DISTINCT(p.ID)) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key = %s ), `{$qbo_items_table}` qp WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND pm1.meta_value != '' AND qp.itemid > 0 AND (qp.sku=pm1.meta_value OR (qp.sku='' AND pm1.meta_value=qp.name))", '_sku', 'product'); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above

		$max_limit = 1000;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql_count was prepared above using $wpdb->prepare()
		$count = (int) $wpdb->get_var($sql_count);
		if(!$count){return false;}

		$batchCount =  ($max_limit >= $count) ? 1 : ceil($count / $max_limit);

		for ($i=0; $i<$batchCount; $i++) {
			$startPos = $i*$max_limit;

			$sql = $wpdb->prepare("SELECT DISTINCT(p.ID), qp.itemid FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key = %s ), `{$qbo_items_table}` qp WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND pm1.meta_value != '' AND qp.itemid > 0 AND (qp.sku=pm1.meta_value OR (qp.sku='' AND pm1.meta_value=qp.name)) GROUP BY p.ID LIMIT %d,%d", '_sku', 'product', $startPos, $max_limit); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			
			$match_data = $this->get_data($sql);
			$p_map_ivs = '';
			if(is_array($match_data) && !empty($match_data)){
				foreach($match_data as $md){
					$p_map_ivs.='('.(int) $md['ID'].','.(int) $md['itemid'].'),';
				}
			}
			if($p_map_ivs!=''){
				$p_map_ivs = substr($p_map_ivs,0,-1);
				$p_map_insert_q = "INSERT INTO `{$product_pairs_table}` (wc_product_id,quickbook_product_id) VALUES {$p_map_ivs}";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with validated integer pairs
				$wpdb->query($p_map_insert_q);
			}
		}
		return $count;
	}
	
	public function AutoMapProductByName(){
		return $this->AutoMapProduct('name');
	}
	
	public function AutoMapProductByNameNew(){
		global $wpdb;

		$product_pairs_table = $wpdb->prefix."mw_wc_qbo_sync_product_pairs";
		$product_pairs_table = esc_sql($product_pairs_table);
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
		$wpdb->query("DELETE FROM `{$product_pairs_table}` WHERE `id` > 0 ");
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
		$wpdb->query("TRUNCATE TABLE `{$product_pairs_table}` ");

		$status = 'publish';
		$qbo_items_table = $wpdb->prefix."mw_wc_qbo_sync_qbo_items";
		$qbo_items_table = esc_sql($qbo_items_table);
		$sql_count = $wpdb->prepare("SELECT COUNT(DISTINCT(p.ID)) FROM {$wpdb->posts} p, `{$qbo_items_table}` qp WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND p.post_title != '' AND qp.itemid > 0 AND qp.name=p.post_title", 'product'); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above

		$max_limit = 1000;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql_count was prepared above using $wpdb->prepare()
		$count = (int) $wpdb->get_var($sql_count);
		if(!$count){return false;}

		$batchCount =  ($max_limit >= $count) ? 1 : ceil($count / $max_limit);

		for ($i=0; $i<$batchCount; $i++) {
			$startPos = $i*$max_limit;
			$sql = $wpdb->prepare("SELECT DISTINCT(p.ID), qp.itemid FROM {$wpdb->posts} p, `{$qbo_items_table}` qp WHERE p.post_type = %s AND p.post_status NOT IN('trash','auto-draft','inherit') AND p.post_title != '' AND qp.itemid > 0 AND qp.name=p.post_title LIMIT %d,%d", 'product', $startPos, $max_limit); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above

			$match_data = $this->get_data($sql);
			$p_map_ivs = '';
			if(is_array($match_data) && !empty($match_data)){
				foreach($match_data as $md){
					$p_map_ivs.='('.(int) $md['ID'].','.(int) $md['itemid'].'),';
				}
			}
			if($p_map_ivs!=''){
				$p_map_ivs = substr($p_map_ivs,0,-1);
				$p_map_insert_q = "INSERT INTO `{$product_pairs_table}` (wc_product_id,quickbook_product_id) VALUES {$p_map_ivs}";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with validated integer pairs
				$wpdb->query($p_map_insert_q);
			}
		}
		return $count;
	}
	
	/**
	 * Update Vendor Into QuickBooks Online.
	 *
	 * @since    1.4.5 - 6
	 * Last Updated: 2018-05-04
	 */
	
	public function UpdateVendor($vendor_data){
		$manual = $this->get_array_isset($vendor_data,'manual',false);
		
		if($manual){
			$this->set_session_val('sync_window_push_manual_update',true);
		}
		
		if(!$this->is_connected()){
			return false;
		}
		
		if(is_array($vendor_data) && !empty($vendor_data)){
			$wc_customerid = $this->get_array_isset($vendor_data,'wc_customerid',0);
			if($this->if_sync_vendor($wc_customerid)){
				$supplier_data = $this->get_atum_supplier_dtls_from_wc_vendor_usr_id($wc_customerid,true);
				if(is_array($supplier_data) && !empty($supplier_data)){
					$vendor = $this->if_qbo_vendor_exists($vendor_data,true,true);					
					if(!$vendor){
						$this->save_log('Update Vendor Error #'.$wc_customerid,'QuickBooks Vendor Not Found.','Vendor',0);
						return false;
					}
					$name_replace_chars = array(':','\t','\n');
					
					/*
					$_default_settings_location = $this->get_array_isset($supplier_data,'_default_settings_location','',true);
					$sv_fln_d = $this->get_vendor_fln_from_sup_df_loc($_default_settings_location);
					$sv_fname = $this->get_array_isset($sv_fln_d,'sv_fname','',true);
					$sv_lname = $this->get_array_isset($sv_fln_d,'sv_lname','',true);
					
					if(empty($sv_fname) || empty($sv_lname)){
						return false;
					}
					*/
					
					$vendorService = new QuickBooks_IPP_Service_Vendor();
					$Context = $this->Context;
					$realm = $this->realm;					
					
					$fax = $this->get_array_isset($vendor_data,'fax','',true,21);
					$mobile_phone = $this->get_array_isset($vendor_data,'mobile_phone','',true,21);
					$work_phone = $this->get_array_isset($vendor_data,'work_phone','',true,21);
					$alternative_phone = $this->get_array_isset($vendor_data,'alternative_phone','',true,21);					
					$website = $this->get_array_isset($vendor_data,'website','',true);
					
					$billing_rate = $this->get_array_isset($vendor_data,'billing_rate','',true);
					$terms = $this->get_array_isset($vendor_data,'terms','',true);
					$account_number = $this->get_array_isset($vendor_data,'account_number','',true);
					$business_id_number = $this->get_array_isset($vendor_data,'business_id_number','',true);
					$track_payments = $this->get_array_isset($vendor_data,'track_payments','',true);
					$track_payments = ($track_payments==1)?true:false;					
					
					
					$firstname = $this->get_array_isset($vendor_data,'firstname','',true,25,false,$name_replace_chars);
					$lastname = $this->get_array_isset($vendor_data,'lastname','',true,25,false,$name_replace_chars);					
					
					/*
					$firstname = $sv_fname;
					$lastname = $sv_lname;
					*/
					
					$company = $this->get_array_isset($vendor_data,'company','',true,50,false,$name_replace_chars);
					$display_name = $this->get_array_isset($vendor_data,'display_name','',true,100,false,$name_replace_chars);
					
					$middlename = '';

					//$phone = $this->get_array_isset($vendor_data,'billing_phone','',true,21);
					$phone = $work_phone;
					
					$email = $this->get_array_isset($vendor_data,'email','',true);


					$currency = $this->get_array_isset($vendor_data,'currency','',true);

					$note = $this->get_array_isset($vendor_data,'note','',true);
					
					$vendor->setGivenName($firstname);
					$vendor->setFamilyName($lastname);
					
					$vendor->setCompanyName($company);
					$vendor->setDisplayName($display_name);
					
					/*
					$primaryEmailAddr = new QuickBooks_IPP_Object_PrimaryEmailAddr();
					$primaryEmailAddr->setAddress($email);
					$vendor->setPrimaryEmailAddr($primaryEmailAddr);
					*/					
					
					if($phone!=''){
						$PrimaryPhone = new QuickBooks_IPP_Object_PrimaryPhone();
						$PrimaryPhone->setFreeFormNumber($phone);
						$vendor->setPrimaryPhone($PrimaryPhone);
					}
					
					//
					if($fax!=''){
						$Fax = new QuickBooks_IPP_Object_Fax();
						$Fax->setFreeFormNumber($fax);
						$vendor->setFax($Fax);
					}
					
					if($mobile_phone!=''){
						$Mobile = new QuickBooks_IPP_Object_Mobile();
						$Mobile->setFreeFormNumber($mobile_phone);
						$vendor->setMobile($Mobile);
					}
					
					if($alternative_phone!=''){
						$AlternatePhone = new QuickBooks_IPP_Object_AlternatePhone();
						$AlternatePhone->setFreeFormNumber($alternative_phone);
						$vendor->setAlternatePhone($AlternatePhone);
					}
					
					if($website!=''){
						$WebAddr = new QuickBooks_IPP_Object_WebAddr();
						$WebAddr->setURI($website);
						$vendor->setWebAddr($WebAddr);
					}
					
					$vendor->setAcctNum($account_number);					
					$vendor->setTaxIdentifier($business_id_number);
					$vendor->setVendor1099($track_payments);
					
					if(!empty($terms)){
						$qbo_term_list = $this->get_term_list_array();
						if(is_array($qbo_term_list) && !empty($qbo_term_list)){
							$qbo_term_ref = array_search($terms,$qbo_term_list);
							if(!empty($qbo_term_ref)){
								$vendor->setTermRef($qbo_term_ref);
							}
						}
					}
					
					if($note!=''){
						//$vendor->setNotes($note);
					}

					if($currency!='' && $this->get_qbo_company_setting('is_m_currency')){
						 $vendor->setCurrencyRef("{-$currency}");
					}
					
					//AcctNum,Vendor1099,TermRef,TaxIdentifier

					$address = $this->get_array_isset($vendor_data,'billing_address_1','',true);
					if($address!=''){
						$BillAddr = new QuickBooks_IPP_Object_BillAddr();
						$BillAddr->setLine1($address);

						$BillAddr->setLine2($this->get_array_isset($vendor_data,'billing_address_2','',true));

						$BillAddr->setCity($this->get_array_isset($vendor_data,'billing_city','',true));

						$country = $this->get_array_isset($vendor_data,'billing_country','',true);
						$country = $this->get_country_name_from_code($country);

						$BillAddr->setCountry($country);

						$BillAddr->setCountrySubDivisionCode($this->get_array_isset($vendor_data,'billing_state','',true));

						$BillAddr->setPostalCode($this->get_array_isset($vendor_data,'billing_postcode','',true));
						$vendor->setBillAddr($BillAddr);
					}
					
					//
					$shipping_address = $this->get_array_isset($vendor_data,'shipping_address_1','',true);
					if($shipping_address!=''){
						$ShipAddr = new QuickBooks_IPP_Object_ShipAddr();
						$ShipAddr->setLine1($shipping_address);

						$ShipAddr->setLine2($this->get_array_isset($vendor_data,'shipping_address_2','',true));

						$ShipAddr->setCity($this->get_array_isset($vendor_data,'shipping_city','',true));

						$country = $this->get_array_isset($vendor_data,'shipping_country','',true);
						$country = $this->get_country_name_from_code($country);
						$ShipAddr->setCountry($country);

						$ShipAddr->setCountrySubDivisionCode($this->get_array_isset($vendor_data,'shipping_state','',true));

						$ShipAddr->setPostalCode($this->get_array_isset($vendor_data,'shipping_postcode','',true));
						$vendor->setShipAddr($ShipAddr);
					}

					$log_title = "";
					$log_details = "";
					$log_status = 0;
					
					/*
					$this->_p($vendor_data);
					$this->_p($vendor);
					return false;
					*/
					
					if ($resp = $vendorService->update($Context, $realm, $vendor->getId(), $vendor)){
						$qbo_vendorid = $this->qbo_clear_braces($vendor->getId());
						$log_title.="Update Vendor #$wc_customerid\n";
						$log_details.="Vendor #$wc_customerid has been updated, QuickBooks Vendor ID is #$qbo_vendorid";
						$log_status = 1;
						$this->save_log($log_title,$log_details,'Vendor',$log_status,true,'Update');
						$this->add_qbo_item_obj_into_log_file('Vendor Update',$vendor_data,$vendor,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
						$this->save_qbo_customer_local($qbo_vendorid,$firstname,$lastname,$middlename,$company,$display_name,$email);

						return $qbo_vendorid;
					}else{
						$res_err = $vendorService->lastError($Context);
						$log_title.="Update Vendor Error #$wc_customerid\n";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Vendor',$log_status,true,'Update');
						$this->add_qbo_item_obj_into_log_file('Vendor Update',$vendor_data,$vendor,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
						return false;
					}
					
				}
			}
		}
	}
	
	/**
	 * Update Customer Into QuickBooks Online.
	 *
	 * @since    1.0.1
	 * Last Updated: 2017-02-20
	 */

	public function UpdateCustomer($customer_data){
		//$this->include_sync_functions('UpdateCustomer');
		$fn_name = 'UpdateCustomer';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function get_admin_user_dropdown_list($selected=''){
		$user_list = get_users(array('role'=>'Administrator'));
		$u_arr = array();
		if(is_array($user_list) && !empty($user_list)){
			foreach($user_list as $ul){
				if(isset($ul->data->user_email) && $ul->data->user_email!=''){
					$u_arr[$ul->ID] = $ul->display_name.' ('.$ul->data->user_email.')';
				}
			}
			$this->only_option($selected,$u_arr);
		}
	}

	public function get_admin_email_by_id($id){
		$id = (int) $id;
		if(!$id){return '';}

		$user_list = get_users(array('role'=>'Administrator'));
		$u_arr = array();
		if(is_array($user_list) && !empty($user_list)){
			foreach($user_list as $ul){
				if(isset($ul->data->user_email) && $ul->data->user_email!=''){
					if($id && $ul->ID==$id){
						return $ul->data->user_email;
					}
				}
			}
		}
	}



	public function check_qbo_customer_by_display_name($display_name){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$customerService = new QuickBooks_IPP_Service_Customer();
			$customerCheck = $customerService->query($Context,$realm, "SELECT Id FROM Customer WHERE DisplayName = '{$display_name}' ");
			if($customerCheck && !empty($customerCheck)){
				return true;
			}
		}
		return false;
	}
	
	public function check_qbo_vendor_by_display_name($display_name){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$vendorService = new QuickBooks_IPP_Service_Vendor();
			$vendorCheck = $vendorService->query($Context,$realm, "SELECT Id FROM Vendor WHERE DisplayName = '{$display_name}' ");
			if($vendorCheck && !empty($vendorCheck)){
				return true;
			}
		}
		return false;
	}
	
	public function get_wc_customer_currency($wc_cus_id){
		$wc_cus_id = (int) $wc_cus_id;
		if($wc_cus_id){
			global $wpdb;
			$om = $this->get_row($wpdb->prepare("SELECT `post_id` FROM `{$wpdb->postmeta}` WHERE `meta_key` = '_customer_user' AND `meta_value` = %s LIMIT 0,1 ",$wc_cus_id));
			if(is_array($om) && !empty($om)){
				$order_id = (int) $om['post_id'];
				if($order_id){
					$om = $this->get_row($wpdb->prepare("SELECT `meta_value` FROM `{$wpdb->postmeta}` WHERE `meta_key` = '_order_currency' AND `post_id` = %d LIMIT 0,1 ",$order_id));
					if(is_array($om) && !empty($om)){
						return $om['meta_value'];
					}
				}
			}
		}
	}
	
	public function get_vendor_fln_from_sup_df_loc($loc,$sdl='_'){
		$f_name='';$l_name='';
		$loc = trim($loc);
		if($loc!='' &&  strpos($loc, $sdl) !== false){
			$loc_a = @explode($sdl,$loc);
			if(is_array($loc_a) && !empty($loc_a)){
				$f_name = $loc_a[0];
				unset($loc_a[0]);
				if(is_array($loc_a) && !empty($loc_a)){
					$l_name = implode(' ',$loc_a);
				}
			}
		}
		return array('sv_fname'=>$f_name,'sv_lname'=>$l_name);
	}
	
	/**
	 * Add Vendor Into QuickBooks Online.
	 *
	 * @since    1.4.5 - 6
	 * Last Updated: 2018-05-04
	 */
	
	public function AddVendor($vendor_data){
		//$this->include_sync_functions('AddVendor');
		$fn_name = 'AddVendor';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	/**/
	public function AddCustomer($customer_data){
		//$this->include_sync_functions('AddCustomer');
		$fn_name = 'AddCustomer';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function save_customer_map($wc_customerid,$qbo_customerid){
		$wc_customerid = intval($wc_customerid);
		$qbo_customerid = intval($qbo_customerid);
		if($wc_customerid && $qbo_customerid){
			global $wpdb;
			$save_data = array();
			$save_data['qbo_customerid'] = $qbo_customerid;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_customer_pairs';

			if($this->get_field_by_val($table,'id','wc_customerid',$wc_customerid)){
				$wpdb->update($table,$save_data,array('wc_customerid'=>$wc_customerid),'',array('%d'));
			}else{
				$save_data['wc_customerid'] = $wc_customerid;
				$wpdb->insert($table, $save_data);
			}
		}
	}
	
	public function save_vendor_map($wc_customerid,$qbo_vendorid){
		$wc_customerid = intval($wc_customerid);
		$qbo_vendorid = intval($qbo_vendorid);
		if($wc_customerid && $qbo_vendorid){
			global $wpdb;
			$save_data = array();
			$save_data['qbo_vendorid'] = $qbo_vendorid;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_vendor_pairs';

			if($this->get_field_by_val($table,'id','wc_customerid',$wc_customerid)){
				$wpdb->update($table,$save_data,array('wc_customerid'=>$wc_customerid),'',array('%d'));
			}else{
				$save_data['wc_customerid'] = $wc_customerid;
				$wpdb->insert($table, $save_data);
			}
		}
	}
	
	//
	public function save_item_map($wc_product_id,$quickbook_product_id,$pull=false,$is_variation=false){
		$wc_product_id = intval($wc_product_id);
		$quickbook_product_id = intval($quickbook_product_id);
		if($wc_product_id && $quickbook_product_id){
			global $wpdb;
			$save_data = array();
			$table = $wpdb->prefix.'mw_wc_qbo_sync_product_pairs';
			$w_p_f = 'wc_product_id';
			if($is_variation){
				$table = $wpdb->prefix.'mw_wc_qbo_sync_variation_pairs';
				$w_p_f = 'wc_variation_id';
			}

			if(!$pull){
				$save_data['quickbook_product_id'] = $quickbook_product_id;
				if($this->get_field_by_val($table,'id',$w_p_f,$wc_product_id)){
					$wpdb->update($table,$save_data,array($w_p_f=>$wc_product_id),'',array('%d'));
				}else{
					$save_data[$w_p_f] = $wc_product_id;
					$wpdb->insert($table, $save_data);
				}
			}else{
				// For pricing sync (pull=true), check if this specific WC product is already mapped
				// This prevents overwriting other WC products mapped to the same QB product
				$save_data[$w_p_f] = $wc_product_id;
				if($this->get_field_by_val($table,'id',$w_p_f,$wc_product_id)){
					// Update existing mapping for this specific WC product
					$save_data['quickbook_product_id'] = $quickbook_product_id;
					$wpdb->update($table,$save_data,array($w_p_f=>$wc_product_id),'',array('%d'));
				}else{
					// Insert new mapping only if this WC product isn't already mapped
					$save_data['quickbook_product_id'] = $quickbook_product_id;
					$wpdb->insert($table, $save_data);
				}
			}
		}
	}
	
	public function save_qbo_customer_local($qbo_customerid,$first,$last,$middle,$company,$dname,$email){
		$qbo_customerid = intval($qbo_customerid);
		if($qbo_customerid){
			global $wpdb;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_customers';
			$save_data = array();

			$save_data['first'] = $first;
			$save_data['last'] = $last;
			$save_data['middle'] = $middle;

			$save_data['company'] = $company;
			$save_data['dname'] = $dname;
			$save_data['email'] = $email;

			$save_data = array_map(array($this, 'trim_add_slash'), $save_data);

			if($this->get_field_by_val($table,'id','qbo_customerid',$qbo_customerid)){
				$wpdb->update($table,$save_data,array('qbo_customerid'=>$qbo_customerid),'',array('%d'));
				return $qbo_customerid;
			}else{
				$save_data['qbo_customerid'] = $qbo_customerid;
				$wpdb->insert($table, $save_data);
				$insert_id = $wpdb->insert_id;
				return $insert_id;
			}

		}
	}
	
	public function save_qbo_vendor_local($qbo_vendorid,$first,$last,$middle,$company,$dname,$email,$pocname=''){
		$qbo_customerid = intval($qbo_vendorid);
		if($qbo_customerid){
			global $wpdb;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_vendors';
			$save_data = array();

			$save_data['first'] = $first;
			$save_data['last'] = $last;
			$save_data['middle'] = $middle;

			$save_data['company'] = $company;
			$save_data['dname'] = $dname;
			$save_data['email'] = $email;
			
			if($pocname!=''){
				$save_data['pocname'] = $pocname;
			}			
			
			$save_data = array_map(array($this, 'trim_add_slash'), $save_data);

			if($this->get_field_by_val($table,'id','qbo_vendorid',$qbo_vendorid)){
				$wpdb->update($table,$save_data,array('qbo_vendorid'=>$qbo_vendorid),'',array('%d'));
				return $qbo_vendorid;
			}else{
				$save_data['qbo_vendorid'] = $qbo_vendorid;
				$wpdb->insert($table, $save_data);
				$insert_id = $wpdb->insert_id;
				return $insert_id;
			}

		}
	}

	/**
	 * Insert or update one item in the local QuickBooks item cache.
	 *
	 * @param int         $itemid       QuickBooks item ID.
	 * @param string      $name         Item name.
	 * @param string      $sku          Item SKU.
	 * @param string      $product_type Item type.
	 * @return int|void The item ID or new row ID; nothing when $itemid is empty.
	 */
	public function save_qbo_item_local( $itemid, $name, $sku, $product_type ) {
		$itemid = intval($itemid);
		if($itemid){
			global $wpdb;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_qbo_items';
			$save_data = array();

			$save_data['name'] = $name;
			$save_data['sku'] = $sku;
			$save_data['product_type'] = $product_type;

			$save_data = array_map(array($this, 'trim_add_slash'), $save_data);

			if($this->get_field_by_val($table,'ID','itemid',$itemid)){
				$wpdb->update($table,$save_data,array('itemid'=>$itemid),'',array('%d'));
				return $itemid;
			}else{
				$save_data['itemid'] = $itemid;
				$wpdb->insert($table, $save_data);
				$insert_id = $wpdb->insert_id;
				return $insert_id;
			}

		}
	}

	public function trim_add_slash($str){
		return addslashes(trim($str));
	}
	
	public function get_hd_ldys_lmt(){
		if($this->is_plg_lc_p_l()){
			return 7;
		}
		
		if($this->option_checked('mw_wc_qbo_sync_trial_license')){
			return 7;
		}
		
		return 30;
	}
	
	public function is_pl_res_tml(){
		/*
		//return true;
		if($this->option_checked('mw_wc_qbo_sync_trial_license')){
			return true;
		}
		
		if($this->option_checked('mw_wc_qbo_sync_monthly_license')){
			return true;
		}
		
		if($this->is_plg_lc_p_l()){
			return true;
		}
		*/
		
		return false;
	}
	
	public function get_slmt_hstry_msg(){
		$plan_upgrade_url = $this->get_quickbooks_connection_dashboard_url().'/clientarea.php?action=services';
		if($this->use_new_dash_connection_url()){
  			$plan_upgrade_url = $this->get_new_dash_user_dashboard_url();
  		}

		$mag = sprintf( __( '<h2>Need to sync more than %s days of history? <a href="%s">Upgrade</a> to an annual plan!</h2>', 'mw_wc_qbo_sync' ), $this->get_hd_ldys_lmt(), $plan_upgrade_url );
		if($this->is_plg_lc_p_l()){
			$mag = sprintf( __( '<h2>Need to sync more than %s days of history? <a href="%s">Upgrade</a> to a paid plan!</h2>', 'mw_wc_qbo_sync' ), $this->get_hd_ldys_lmt(), $plan_upgrade_url );
		}
		
		return $mag;
	}

	public function set_qbo_company_info_from_object($Info){
		if($this->is_connected()){
			$this->qbo_company_info = $Info;
		}
	}
	
	//27-04-2017
	public function set_qbo_company_info($realtime=false){
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('companyinfo') && !$realtime){
				$dbObj = get_option('mw_wc_qbo_sync_app_data_new_qbo_companyinfo_object');
				if(!empty($dbObj)){
					$dbObj = is_string($dbObj) ? unserialize($dbObj) : $dbObj;					
					if(is_object($dbObj) && $dbObj instanceof \QuickBooks_IPP_Object_CompanyInfo){						
						#$this->_p($dbObj);
						$this->qbo_company_info = $dbObj;
						return;
					}
				}
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$CompanyInfoService = new QuickBooks_IPP_Service_CompanyInfo();
			$Info = $CompanyInfoService->get($Context, $realm);

			$this->qbo_company_info = $Info;

			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('companyinfo')){
				if(!empty($Info)){
					$saveObj = serialize($Info);
					update_option('mw_wc_qbo_sync_app_data_new_qbo_companyinfo_object',$saveObj,false);
				}
			}
		}
	}
	public function get_qbo_company_info($key='country',$debug=false,$frc=true){
		$return = '';
		if($key!='' && $this->is_connected()){

			$Info = $this->qbo_company_info;
			//$this->_p($key);
			if($debug){
				//$this->_p($Info);
			}

			if(!$Info){return;}

			switch ($key) {
				case 'name':
					if($Info->countCompanyName()){
						$return = $Info->getCompanyName();
					}
					break;

				case 'type':
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="CompanyType"]/Value');
					break;

				case 'country':
					if($Info->countCountry()){
						$return = $Info->getCountry();
					}
					break;
				
				case 'is_sku_enabled':
					/*
					$OfferingSku = $Info->getXPath('//CompanyInfo/NameValue[Name="OfferingSku"]/Value');
					if($OfferingSku=='QuickBooks Online Plus'){
						$return = true;
					}else{
						$return = false;
					}
					
					if($frc){
						if($this->option_checked('mw_wc_qbo_sync_qb_ed_invt_s_frc')){
							$return = true;
						}
					}
					*/
					
					$return = $this->get_qbo_company_setting('QuantityOnHand');
					break;

				case 'is_category_enabled':
					$ItemCategoriesFeature = $Info->getXPath('//CompanyInfo/NameValue[Name="ItemCategoriesFeature"]/Value');
					if($ItemCategoriesFeature=='true'){
						$return = true;
					}else{
						$return = false;
					}
					break;

				case "OfferingSku":
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="OfferingSku"]/Value');
					break;

				case 'AssignedTime':
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="AssignedTime"]/Value');
					break;

				case 'SubscriptionStatus':
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="SubscriptionStatus"]/Value');
					break;

				case 'FirstTxnDate':
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="FirstTxnDate"]/Value');
					break;

				case 'PayrollFeature':
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="PayrollFeature"]/Value');
					break;

				case 'AccountantFeature':
					$return = $Info->getXPath('//CompanyInfo/NameValue[Name="AccountantFeature"]/Value');
					break;

				default:
					# code...
					break;
			}


		}
		return $return;
	}

	public function refresh_preferences_and_company_info(){
		if($this->is_connected()){
			# Clear Local Data
			update_option('mw_wc_qbo_sync_app_data_new_qbo_preferences_object','',false);
			update_option('mw_wc_qbo_sync_app_data_new_qbo_companyinfo_object','',false);
			delete_transient('mw_wc_qbo_cf_rest_v2_'  . substr(md5($this->realm), 0, 16));
			delete_transient('mw_wc_qbo_cf_graphql_'  . substr(md5($this->realm), 0, 16));
			delete_transient('mw_wc_qbo_ies_def_'     . substr(md5($this->realm), 0, 16));
			delete_transient('mw_wc_qbo_ies_probe_'   . substr(md5($this->realm), 0, 16));
			delete_transient('mw_wc_qbo_cf_rest_map_' . substr(md5($this->realm), 0, 16));
			update_option('mw_wc_qbo_sync_app_data_ies_dimensions', '', false);
			update_option('mw_wc_qbo_sync_app_setting_qbo_dimensions_data_fetched', '', false);

			$this->qbo_company_preferences = false;
			$this->qbo_company_info = false;

			$this->set_qbo_company_info(true);
			$this->get_qbo_company_preferences(true);
		}
	}

	public function clear_ies_transients(){
		if(!empty($this->realm)){
			$rk = substr(md5($this->realm), 0, 16);
			delete_transient('mw_wc_qbo_ies_probe_' . $rk);
			delete_transient('mw_wc_qbo_cf_rest_v2_'. $rk);
		}
	}

	public function get_qbo_company_preferences($realtime=false){
		if($this->is_connected()){
			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('preference') && !$realtime){
				$dbObj = get_option('mw_wc_qbo_sync_app_data_new_qbo_preferences_object');
				if(!empty($dbObj)){
					$dbObj = is_string($dbObj) ? unserialize($dbObj) : $dbObj;
					if(is_object($dbObj) && $dbObj instanceof \QuickBooks_IPP_Object_Preferences){
						#$this->_p($dbObj);
						$this->qbo_company_preferences = $dbObj;
					return;
					}
				}				
			}

			$Context = $this->Context;
			$realm = $this->realm;
			$q_prf = new QuickBooks_IPP_Service_Preferences();
			$prf = $q_prf->get($Context, $realm);
			$this->qbo_company_preferences = $prf;

			# New - QBO Local Data Support
			if($this->use_new_qbo_local_data('preference')){
				if(!empty($prf)){
					$saveObj = serialize($prf);
					update_option('mw_wc_qbo_sync_app_data_new_qbo_preferences_object',$saveObj,false);
				}
			}
		}
	}
	
	/*Avl QBO CF Map Fields*/
	public function get_qbo_avl_cf_map_fields($not_actual_field=false){
		$qbo_cf_arr = $this->get_qbo_company_setting('sf_str_type_custom_field_list');
		//$this->_p($qbo_cf_arr);
		$qbo_avl_cf_list = array();
		
		$if_cfm_active = false;
		if($this->is_only_plugin_active('myworks-qbo-sync-custom-field-mapping') && $this->check_sh_cfm_hash()){
			$if_cfm_active = true;
		}
		if(!$if_cfm_active){
			return $qbo_avl_cf_list;
		}
		
		if(!$not_actual_field){
			$qbo_avl_cf_list['ShipDate'] = 'ShipDate';
			$qbo_avl_cf_list['CustomerMemo'] = 'CustomerMemo (Message on Invoice)';		
			$qbo_avl_cf_list['ShipMethodRef'] = 'ShipMethodRef'; //ship_method
			$qbo_avl_cf_list['TrackingNum'] = 'TrackingNum';
			
			//
			$qbo_avl_cf_list['ShipFromAddr'] = 'ShipFrom Address';
			
			$qbo_avl_cf_list['PrivateNote'] = 'PrivateNote (Message on Statement)';
			$qbo_avl_cf_list['TxnDate'] = 'TxnDate';
			$qbo_avl_cf_list['DueDate'] = 'DueDate';
		}
		
		$qbo_avl_cf_list['bill_addr'] = 'BillAddr';
		$qbo_avl_cf_list['ship_addr'] = 'ShipAddr';
		$qbo_avl_cf_list['bill_addr,ship_addr'] = 'BillAddr and ShipAddr';
		
		//
		$qbo_avl_cf_list['E_B_L_D'] = 'Extra Line Description';
		
		if($this->is_only_plugin_active('order-delivery-date','order_delivery_date')){
			$qbo_avl_cf_list['ServiceDate'] = 'Line Item Service Date';
		}	
		
		#New
		$qbo_avl_cf_list['O_S_Attachments'] = 'Order Sync -> Attachments';
		
		if(!$not_actual_field && is_array($qbo_cf_arr) && !empty($qbo_cf_arr)){
			$qbo_avl_cf_list = array_merge($qbo_avl_cf_list,$qbo_cf_arr);
		}
		return $qbo_avl_cf_list;
	}

	public function get_qbo_custom_fields_rest(){
		if(empty($this->realm) || empty($this->creds['oauth_access_token'])){
			return array();
		}

		$transient_key = 'mw_wc_qbo_cf_rest_v2_' . substr(md5($this->realm), 0, 16);
		$cached = get_transient($transient_key);
		if($cached !== false){
			return is_array($cached) ? $cached : array();
		}

		$is_sandbox = isset($this->creds['sandbox']) ? (bool) $this->creds['sandbox'] : ($this->get_option('mw_wc_qbo_sync_sandbox_mode','') === 'yes');
		$base       = $is_sandbox
			? 'https://sandbox-quickbooks.api.intuit.com/v3/company/'
			: 'https://quickbooks.api.intuit.com/v3/company/';
		$url = $base . $this->realm . '/preferences?include=enhancedAllCustomFields&minorversion=70';

		$response = wp_remote_get($url, array(
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->creds['oauth_access_token'],
				'Accept'        => 'application/json',
			),
			'timeout' => 30,
		));

		$response_code = wp_remote_retrieve_response_code($response);
		$response_body = wp_remote_retrieve_body($response);

		if(is_wp_error($response) || $response_code !== 200){
			set_transient($transient_key, 'error', 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$body        = json_decode($response_body, true);
		$cf_sections = isset($body['Preferences']['SalesFormsPrefs']['CustomField'])
			? $body['Preferences']['SalesFormsPrefs']['CustomField']
			: array();

		if(empty($cf_sections)){
			return array();
		}

		$result = array();
		foreach($cf_sections as $section){
			$items = isset($section['CustomField']) ? $section['CustomField'] : array();
			foreach($items as $item){
				if(!isset($item['Type']) || $item['Type'] !== 'StringType'){
					continue;
				}
				if(empty($item['StringValue'])){
					continue;
				}
				$cf_name  = isset($item['Name']) ? $item['Name'] : '';
				$cf_id    = preg_replace('/\D/', '', $cf_name);
				if(empty($cf_id)){
					continue;
				}
				$cf_key          = $cf_id . ',' . $item['StringValue'];
				$result[$cf_key] = $item['StringValue'];
			}
		}

		if(!empty($result)){
			set_transient($transient_key, $result, HOUR_IN_SECONDS);
		}

		return $result;
	}

	/**
	 * Detects whether the connected company is IES (Intuit Enterprise Suite).
	 * Primary: TrackDimensions in Preferences (requires app-foundations.custom-dimensions.read scope).
	 * Fallback: probe the GraphQL dimensions endpoint — IES returns 200, standard QBO returns 403.
	 * Result is cached for 1 hour.
	 */
	public function is_ies_company(){
		if(empty($this->realm)){
			return false;
		}
		// Sticky once confirmed — avoid re-probing.
		if(get_option('mw_wc_qbo_sync_is_ies_company')){
			return true;
		}
		$transient_key = 'mw_wc_qbo_ies_probe_' . substr(md5($this->realm), 0, 16);
		$cached = get_transient($transient_key);
		if($cached === 'yes'){
			return true;
		}
		if($cached === 'no'){
			return false;
		}

		// Canonical signal: the AppFoundations custom-dimensions endpoint only resolves on IES.
		list($code, $raw) = $this->_graphql_request('query { appFoundationsActiveCustomDimensionDefinitions { edges { node { id } } } }');
		$body = json_decode($raw, true);
		$has_errors = !empty($body['errors']) && is_array($body['errors']);
		$is_ies = ($code === 200 && !$has_errors && isset($body['data']['appFoundationsActiveCustomDimensionDefinitions']['edges']));

		set_transient($transient_key, $is_ies ? 'yes' : 'no', HOUR_IN_SECONDS);
		if($is_ies){
			update_option('mw_wc_qbo_sync_is_ies_company', '1', false);
		}
		return $is_ies;
	}

	/**
	 * Sends a GraphQL query to Intuit's AppFoundations endpoint.
	 * Production: https://qb.api.intuit.com/graphql
	 * Sandbox:    https://qb-sandbox.api.intuit.com/graphql
	 * Endpoint is chosen from $this->creds['sandbox'] (set by the OAuth credentials
	 * decoder), falling back to the mw_wc_qbo_sync_sandbox_mode admin option.
	 * Returns [response_code, response_body].
	 */
	private function _graphql_request($query_string){
		$is_sandbox = isset($this->creds['sandbox']) ? (bool) $this->creds['sandbox'] : ($this->get_option('mw_wc_qbo_sync_sandbox_mode','') === 'yes');
		$endpoint   = $is_sandbox
			? 'https://qb-sandbox.api.intuit.com/graphql'
			: 'https://qb.api.intuit.com/graphql';

		$headers = array(
			'Authorization' => 'Bearer ' . $this->creds['oauth_access_token'],
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		);
		$body = wp_json_encode(array('query' => $query_string));

		$response = wp_remote_post($endpoint, array('headers' => $headers, 'body' => $body, 'timeout' => 30));
		if(is_wp_error($response)){
			return array(0, '');
		}
		$response_code = wp_remote_retrieve_response_code($response);
		$response_body = wp_remote_retrieve_body($response);
		return array((int) $response_code, (string) $response_body);
	}

	public function get_qbo_custom_fields_graphql(){
		if(empty($this->realm) || empty($this->creds['oauth_access_token'])){
			return array();
		}

		$transient_key = 'mw_wc_qbo_cf_graphql_v2_' . substr(md5($this->realm), 0, 16);
		$cached = get_transient($transient_key);
		if($cached !== false){
			return is_array($cached) ? $cached : array();
		}

		// Matches QBO_SANDBOX_GRAPHQL.postman_collection.json "Read Custom Fields"
		$graphql_query = 'query GetAllCustomFieldDefinitions { appFoundationsCustomFieldDefinitions { edges { node { id legacyIDV2 label dataType active colorCode entityVersion associations { associatedEntity active associationCondition allowedOperations validationOptions { __typename } } dropDownOptions { id value active order } } } } }';

		list($response_code, $response_body) = $this->_graphql_request($graphql_query);

		if($response_code !== 200){
			set_transient($transient_key, 'error', 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$body = json_decode($response_body, true);

		// Intuit returns HTTP 200 with errors[] on scope/auth failures (e.g. AUTHORIZATION_DENIED
		// from custom-extensions-service when the app-foundations.custom-field-definitions.read
		// scope isn't on the OAuth grant). Treat as failure so callers fall back to REST/Preferences.
		if(!empty($body['errors']) && is_array($body['errors'])){
			$first_error = $body['errors'][0];
			$err_code    = isset($first_error['extensions']['errorCode']['errorCode']) ? $first_error['extensions']['errorCode']['errorCode'] : '';
			$err_msg     = isset($first_error['message']) ? $first_error['message'] : '';
			// error_log('[MW QBO Sync] appFoundationsCustomFieldDefinitions GraphQL error code=' . $err_code . ' message=' . $err_msg);
			set_transient($transient_key, 'error', 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$edges = isset($body['data']['appFoundationsCustomFieldDefinitions']['edges'])
			? $body['data']['appFoundationsCustomFieldDefinitions']['edges']
			: array();

		if(empty($edges)){
			return array();
		}

		$result = array();
		foreach($edges as $edge){
			$field = isset($edge['node']) ? $edge['node'] : array();
			if(empty($field) || empty($field['label'])){
				continue;
			}
			if(isset($field['active']) && $field['active'] === false){
				continue;
			}
			// Only include fields with an active Transaction association — Contact-only fields
			// don't apply to invoice/sales receipt sync and would be no-ops if mapped here.
			$has_txn_assoc = false;
			if(!empty($field['associations']) && is_array($field['associations'])){
				foreach($field['associations'] as $assoc){
					if(isset($assoc['associatedEntity']) && $assoc['associatedEntity'] === '/transactions/Transaction'){
						if(!isset($assoc['active']) || $assoc['active'] !== false){
							$has_txn_assoc = true;
							break;
						}
					}
				}
			}
			if(!$has_txn_assoc){
				continue;
			}
			// legacyIDV2 is the integer DefinitionId used by the REST API — use it when present
			// so existing invoice/sales receipt sync continues to work unchanged.
			$cf_id           = !empty($field['legacyIDV2']) ? $field['legacyIDV2'] : $field['id'];
			$cf_key          = $cf_id . ',' . $field['label'];
			$result[$cf_key] = $field['label'];
		}

		if(!empty($result)){
			set_transient($transient_key, $result, HOUR_IN_SECONDS);
		}

		return $result;
	}

	public function get_ies_dimension_definitions_graphql(){
		if(empty($this->realm) || empty($this->creds['oauth_access_token'])){
			return array();
		}

		$transient_key = 'mw_wc_qbo_ies_def_' . substr(md5($this->realm), 0, 16);
		$cached = get_transient($transient_key);
		if($cached !== false){
			return is_array($cached) ? $cached : array();
		}

		$query = 'query { appFoundationsActiveCustomDimensionDefinitions { edges { node { id label active } } } }';

		list($response_code, $response_body) = $this->_graphql_request($query);

		if($response_code !== 200){
			set_transient($transient_key, 'error', 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$body = json_decode($response_body, true);

		if(!empty($body['errors']) && is_array($body['errors'])){
			set_transient($transient_key, 'error', 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$edges = isset($body['data']['appFoundationsActiveCustomDimensionDefinitions']['edges'])
			? $body['data']['appFoundationsActiveCustomDimensionDefinitions']['edges']
			: array();

		$result = array();
		foreach($edges as $edge){
			$def = isset($edge['node']) ? $edge['node'] : array();
			if(empty($def['id']) || empty($def['label'])) continue;
			if(isset($def['active']) && $def['active'] === false) continue;
			$result[] = array('id' => $def['id'], 'label' => $def['label']);
		}

		if(!empty($result)){
			set_transient($transient_key, $result, HOUR_IN_SECONDS);
		}

		return $result;
	}

	/**
	 * Fetches values for every dimension definition in a single GraphQL request
	 * using aliased subqueries (e.g. v0: …, v1: …). Returns [def_id => values[]].
	 */
	private function fetch_ies_dimension_values_batch(array $def_ids){
		if(empty($def_ids) || empty($this->realm) || empty($this->creds['oauth_access_token'])){
			return array();
		}

		$alias_to_def  = array();
		$value_queries = array();
		foreach(array_values($def_ids) as $idx => $def_id){
			if(empty($def_id)) continue;
			$alias = 'v' . $idx;
			$alias_to_def[$alias] = $def_id;
			$value_queries[] = $alias . ': appFoundationsActiveCustomDimensionValues(filters: { definitionId: "' . esc_js($def_id) . '" }, first: 100) { edges { node { id label active } } }';
		}

		if(empty($value_queries)){
			return array();
		}

		$query = 'query { ' . implode(' ', $value_queries) . ' }';
		list($response_code, $response_body) = $this->_graphql_request($query);

		if($response_code !== 200){
			return array();
		}

		$body = json_decode($response_body, true);
		if(!empty($body['errors']) && is_array($body['errors'])){
			return array();
		}

		$result = array();
		foreach($alias_to_def as $alias => $def_id){
			$edges  = isset($body['data'][$alias]['edges']) ? $body['data'][$alias]['edges'] : array();
			$values = array();
			foreach($edges as $edge){
				$val = isset($edge['node']) ? $edge['node'] : array();
				if(empty($val['id']) || empty($val['label'])) continue;
				if(isset($val['active']) && $val['active'] === false) continue;
				$values[] = array('id' => $val['id'], 'label' => $val['label']);
			}
			$result[$def_id] = $values;
		}

		return $result;
	}

	public function save_all_ies_dimensions(){
		$definitions = $this->get_ies_dimension_definitions_graphql();
		if(empty($definitions)){
			return false;
		}

		$values_by_def = $this->fetch_ies_dimension_values_batch(array_column($definitions, 'id'));

		$data = array();
		foreach($definitions as $def){
			$data[] = array(
				'id'     => $def['id'],
				'label'  => $def['label'],
				'values' => isset($values_by_def[$def['id']]) ? $values_by_def[$def['id']] : array(),
			);
		}

		if(!empty($data)){
			update_option('mw_wc_qbo_sync_app_data_ies_dimensions', serialize($data), false);
			return true;
		}

		return false;
	}

	public function get_ies_dimensions_data(){
		$raw = get_option('mw_wc_qbo_sync_app_data_ies_dimensions');
		if(empty($raw)){
			return array();
		}
		$data = is_string($raw) ? unserialize($raw) : $raw;
		return is_array($data) ? $data : array();
	}

	public function get_ies_dimension_dropdown_options($s_val = ''){
		$dims = $this->get_ies_dimensions_data();
		if(empty($dims)){
			return '';
		}
		// $s_val can be a single combo, a comma-separated list of combos, or an array of combos.
		// Multiple selections are supported when rendered inside a <select multiple>.
		if (is_array($s_val)) {
			$selected_set = array_filter(array_map('strval', $s_val));
		} else {
			$selected_set = array_filter(array_map('trim', explode(',', (string) $s_val)));
		}
		$selected_set = array_flip($selected_set);

		$options = '';
		foreach($dims as $def){
			if(empty($def['id']) || empty($def['label']) || empty($def['values'])){
				continue;
			}
			$options .= '<optgroup label="' . esc_attr($def['label']) . '">';
			foreach($def['values'] as $val){
				$combo    = $def['id'] . ':' . $val['id'];
				$selected = isset($selected_set[$combo]) ? ' selected="selected"' : '';
				$options .= '<option' . $selected . ' value="' . esc_attr($combo) . '">' . $this->escape($val['label']) . '</option>';
			}
			$options .= '</optgroup>';
		}
		return $options;
	}

	public function apply_ies_dimensions($line, $dim_value){
		if(empty($dim_value) || !is_string($dim_value)){
			return;
		}
		// Multi-dimension support: dim_value is one or more "def_id:val_id" combos comma-joined,
		// e.g. "1000000001:1000000002,1000000005:1000000006". One Dimension definition contributes
		// at most one value per line (QBO semantics).
		$combos = array_filter(array_map('trim', explode(',', $dim_value)));
		if(empty($combos)){
			return;
		}

		// Per https://developer.intuit.com/app/developer/ies/docs/workflows/manage-dimensions/dimensions-use-cases
		// the line carries a SINGLE <CustomExtensions> block. Multiple dimensions on the same line
		// go in as multiple <AssociatedValues> entries inside that one block (NOT as repeated
		// <CustomExtensions> blocks — QBO treats those as last-wins).
		// CustomExtensions is a peer of SalesItemLineDetail under <Line>.
		// AssociatedValues uses its own class so the IPP serializer renders <AssociatedValues>
		// rather than the generic <Object> name from QuickBooks_IPP_Object::resource().
		if (!class_exists('QuickBooks_IPP_Object_AssociatedValues')) {
			QuickBooks_Loader::load('/QuickBooks/IPP/Object/AssociatedValues.php');
		}

		$associated_values = array();
		foreach ($combos as $combo) {
			$parts = explode(':', $combo, 2);
			if (count($parts) !== 2 || empty($parts[0]) || empty($parts[1])) {
				continue;
			}
			$associated_values[] = new QuickBooks_IPP_Object_AssociatedValues(array(
				'Key'   => $parts[0],
				'Value' => $parts[1],
			));
		}
		if (empty($associated_values)) {
			return;
		}

		$ce = new QuickBooks_IPP_Object_CustomExtensions();
		$ce->set('AssociatedValues', $associated_values);
		$ce->set('ExtensionType', 'DIMENSION');
		$line->set('CustomExtensions', array($ce));
	}

	/*Avl WC CF Map Fields*/
	public function get_wc_static_billing_order_fields(){
		$wsbof = array();
		$wsbof[] = '_billing_first_name';
		$wsbof[] = '_billing_last_name';
		$wsbof[] = '_billing_company';
		$wsbof[] = '_billing_address_1';
		$wsbof[] = '_billing_address_2';
		$wsbof[] = '_billing_city';
		$wsbof[] = '_billing_state';
		$wsbof[] = '_billing_postcode';
		$wsbof[] = '_billing_country';
		$wsbof[] = '_billing_email';
		$wsbof[] = '_billing_phone';
		return $wsbof;
		
	}
	
	public function get_wc_static_shipping_order_fields(){
		$wscof = array();
		$wscof[] = '_shipping_first_name';
		$wscof[] = '_shipping_last_name';
		$wscof[] = '_shipping_company';
		$wscof[] = '_shipping_address_1';
		$wscof[] = '_shipping_address_2';
		$wscof[] = '_shipping_city';
		$wscof[] = '_shipping_state';
		$wscof[] = '_shipping_postcode';
		$wscof[] = '_shipping_country';
		
		//$wscof[] = '_shipping_phone';
		return $wscof;
		
	}
	
	public function get_wc_avl_cf_map_fields_by_group($not_actual_field=false){
		$wc_avl_cf_list = array();
		
		$if_cfm_active = false;
		if($this->is_only_plugin_active('myworks-qbo-sync-custom-field-mapping') && $this->check_sh_cfm_hash()){
			$if_cfm_active = true;
		}
		if(!$if_cfm_active){
			return $wc_avl_cf_list;
		}
		
		//WooCommerce Admin Custom Order Fields
		if($this->is_only_plugin_active('woocommerce-admin-custom-order-fields')){
			$wacof_fl = get_option('wc_admin_custom_order_fields');
			if(is_array($wacof_fl) && !empty($wacof_fl)){
				$tfa = array();$tfa_fl = array();
				$tfa['title'] = 'WooCommerce Admin Custom Order Fields';
				foreach($wacof_fl as $aof_k => $aof){
					$tfa_fl['_wc_acof_'.$aof_k] = $aof['label'].' ('.$aof['type'].')';
				}
				$tfa['fields'] = $tfa_fl;
				$wc_avl_cf_list[] = $tfa;
			}
		}
		
		$is_bdofa = false;$is_sdofa = false;
		//WooCommerce Checkout Field Editor Pro
		if($this->is_only_plugin_active('woocommerce-checkout-field-editor-pro')){
			$thwcfe_sections = get_option('thwcfe_sections');			
			if(is_array($thwcfe_sections) && !empty($thwcfe_sections)){
				$tfa = array();$tfa_fl = array();
				$tfa['title'] = 'WooCommerce Checkout Field Editor Pro';
				$tfa['fields'] = $tfa_fl;
				$wc_avl_cf_list[] = $tfa;
					
				//Billing
				if(isset($thwcfe_sections['billing']) && !empty($thwcfe_sections['billing']) && isset($thwcfe_sections['billing']->fields) && !empty($thwcfe_sections['billing']->fields)){
					$tfa = array();$tfa_fl = array();
					$tfa['title'] = 'Billing';
					$tfa['f_type'] = 'billing';
					$tfa['sub'] = true;
					$thwcfe_sections_add = $thwcfe_sections['billing']->fields;
					//$this->_p($thwcfe_sections_add);
					foreach($thwcfe_sections_add as $tsa_k => $tsa_v){
						if(in_array('_'.$tsa_k,$this->get_wc_static_billing_order_fields())){
							$tfa_fl['_'.$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
						}else{
							$tfa_fl[$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
						}						
					}					
					$tfa['fields'] = $tfa_fl;
					$wc_avl_cf_list[] = $tfa;
					$is_bdofa = true;
				}
				
				//Shipping
				if(isset($thwcfe_sections['shipping']) && !empty($thwcfe_sections['shipping']) && isset($thwcfe_sections['shipping']->fields) && !empty($thwcfe_sections['shipping']->fields)){
					$tfa = array();$tfa_fl = array();
					$tfa['title'] = 'Shipping';
					$tfa['f_type'] = 'shipping';
					$tfa['sub'] = true;
					$thwcfe_sections_add = $thwcfe_sections['shipping']->fields;
					//$this->_p($thwcfe_sections_add);
					foreach($thwcfe_sections_add as $tsa_k => $tsa_v){
						if(in_array('_'.$tsa_k,$this->get_wc_static_shipping_order_fields())){
							$tfa_fl['_'.$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
						}else{
							$tfa_fl[$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
						}						
					}
					$tfa['fields'] = $tfa_fl;
					$wc_avl_cf_list[] = $tfa;
					$is_sdofa = true;
				}
				
				//Additional
				if(isset($thwcfe_sections['additional']) && !empty($thwcfe_sections['additional']) && isset($thwcfe_sections['additional']->fields) && !empty($thwcfe_sections['additional']->fields)){
					$tfa = array();$tfa_fl = array();
					$tfa['title'] = 'Additional';
					$tfa['f_type'] = 'additional';
					$tfa['sub'] = true;
					$thwcfe_sections_add = $thwcfe_sections['additional']->fields;
					//$this->_p($thwcfe_sections_add);
					foreach($thwcfe_sections_add as $tsa_k => $tsa_v){
						$tfa_fl[$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
					}
					$tfa['fields'] = $tfa_fl;
					$wc_avl_cf_list[] = $tfa;
				}
				
			}
		}
		
		$is_bdofa_wcfe = false;
		//WooCommerce Checkout Field Editor
		if($this->is_plugin_active('woocommerce-checkout-field-editor')){
			$tfa = array();$tfa_fl = array();
			$tfa['title'] = 'WooCommerce Checkout Field Editor';
			$tfa['fields'] = $tfa_fl;
			$wc_avl_cf_list[] = $tfa;
			
			//Billing
			$wc_fields_billing = get_option('wc_fields_billing');
			if(empty($wc_fields_billing)){
				$wc_fields_billing = $this->get_wc_static_billing_order_fields();
			}
			//$this->_p($wc_fields_billing);
			if(is_array($wc_fields_billing) && !empty($wc_fields_billing)){
				$tfa = array();$tfa_fl = array();
				$tfa['title'] = 'Billing';
				$tfa['f_type'] = 'billing';
				$tfa['sub'] = true;
				$wcfe_bfa = false;
				foreach($wc_fields_billing as $wfb_k => $wfb_v){
					if(in_array('_'.$wfb_k,$this->get_wc_static_billing_order_fields())){
						if(!$is_bdofa){
							$is_bdofa_wcfe = true;
							$tfa_fl['_'.$wfb_k] = $wfb_k.'('.(is_array($wfb_v) && isset($wfb_v['type']) ? $wfb_v['type'] : 'text').')';
							$wcfe_bfa = true;
						}
					}else{
						$wcfe_bfa = true;
						$tfa_fl[$wfb_k] = $wfb_k.'('.(is_array($wfb_v) && isset($wfb_v['type']) ? $wfb_v['type'] : 'text').')';
					}
				}
				$tfa['fields'] = $tfa_fl;
				if($wcfe_bfa){
					$wc_avl_cf_list[] = $tfa;
				}				
			}
			
			//Shipping
			$wc_fields_shipping = get_option('wc_fields_shipping');
			if(empty($wc_fields_shipping)){
				//$wc_fields_shipping = $this->get_wc_static_shipping_order_fields();
			}
			//$this->_p($wc_fields_shipping);
			if(is_array($wc_fields_shipping) && !empty($wc_fields_shipping)){
				$tfa = array();$tfa_fl = array();
				$tfa['title'] = 'Shipping';
				$tfa['f_type'] = 'shipping';
				$tfa['sub'] = true;
				$wcfe_sfa = false;
				foreach($wc_fields_shipping as $wfs_k => $wfs_v){
					if(in_array('_'.$wfs_k,$this->get_wc_static_shipping_order_fields())){
						if(!$is_sdofa){
							$tfa_fl['_'.$wfs_k] = $wfs_k.'('.(is_array($wfs_v) && isset($wfs_v['type']) ? $wfs_v['type'] : '').')';
							$wcfe_sfa = true;
						}
					}else{
						$wcfe_sfa = true;
						$tfa_fl[$wfs_k] = $wfs_k.'('.(is_array($wfs_v) && isset($wfs_v['type']) ? $wfs_v['type'] : '').')';
					}
				}
				$tfa['fields'] = $tfa_fl;
				if($wcfe_sfa){
					$wc_avl_cf_list[] = $tfa;
				}				
			}
			
			//Additional
			$wc_fields_additional = get_option('wc_fields_additional');
			
			if(is_array($wc_fields_additional) && !empty($wc_fields_additional)){
				$tfa = array();$tfa_fl = array();
				$tfa['title'] = 'Additional';
				$tfa['f_type'] = 'additional';
				$tfa['sub'] = true;
				$wcfe_afa = false;
				foreach($wc_fields_additional as $wfa_k => $wfa_v){
					$tfa_fl[$wfa_k] = $wfa_k.'('.(is_array($wfa_v) && isset($wfa_v['type']) ? $wfa_v['type'] : '').')';
					$wcfe_afa = true;
				}
				$tfa['fields'] = $tfa_fl;
				if($wcfe_afa){
					$wc_avl_cf_list[] = $tfa;
				}				
			}
		}
		
		//Others
		$tfa = array();$tfa_fl = array();
		$tfa['title'] = 'Others';
		
		#New
		$tfa_fl['wc_inv_id'] = 'WooCommerce Order ID';
		$tfa_fl['wc_inv_num'] = 'WooCommerce Order Number';
		
		$tfa_fl['wc_order_shipping_details'] = 'Order Shipping Address Details';
		$tfa_fl['wc_order_shipping_method_name'] = 'Order Shipping Method Name';
		$tfa_fl['wc_order_phone_number'] = 'Order Phone Number';
		if(!$is_bdofa && !$is_bdofa_wcfe){
			//$tfa_fl['_billing_phone'] = 'billing_phone';
		}else{
			if(isset($tfa_fl['_billing_phone'])){
				unset($tfa_fl['_billing_phone']);
			}
		}
		
		$tfa_fl['wopn_for_ba_sa'] = 'Billing Phone In BillAddr, ShipAddr';
		if($this->is_only_plugin_active('order-delivery-date','order_delivery_date')){
			$tfa_fl['ordd_as_li_sd'] = 'Order Due Date In Line Item Service Date';
		}		
		
		/**/
		$tfa_fl['wc_customer_username_field_val'] = 'Customer Username Field Value';
		//$tfa_fl['wc_order_line_item_meta_1st'] = 'Order Line Item Meta (1st Line)';
		$tfa_fl['wc_order_b_f_l_name'] = 'Order First + Last Name';
		
		$tfa_fl['Order_Comments_Notes'] = 'Order Comments';
		$tfa_fl['Order_All_Coupons'] = 'Order Coupons';
		
		$tfa['fields'] = $tfa_fl;
		$wc_avl_cf_list[] = $tfa;
		
		return $wc_avl_cf_list;
	}
	
	public function get_wc_avl_cf_map_fields($not_actual_field=false){
		$wc_avl_cf_list = array();
		
		$if_cfm_active = false;
		if($this->is_only_plugin_active('myworks-qbo-sync-custom-field-mapping') && $this->check_sh_cfm_hash()){
			$if_cfm_active = true;
		}
		if(!$if_cfm_active){
			return $wc_avl_cf_list;
		}
		
		if(!$not_actual_field){
			//WooCommerce Admin Custom Order Fields
			if($this->is_only_plugin_active('woocommerce-admin-custom-order-fields')){
				$wacof_fl = get_option('wc_admin_custom_order_fields');
				if(is_array($wacof_fl) && !empty($wacof_fl)){
					foreach($wacof_fl as $aof_k => $aof){
						$wc_avl_cf_list['_wc_acof_'.$aof_k] = $aof['label'].' ('.$aof['type'].')';
					}
				}
			}
			
			$is_bdofa = false;$is_sdofa = false;
			//WooCommerce Checkout Field Editor Pro
			if($this->is_only_plugin_active('woocommerce-checkout-field-editor-pro')){
				$thwcfe_sections = get_option('thwcfe_sections');
				if(is_array($thwcfe_sections) && !empty($thwcfe_sections)){
					//Billing
					if(isset($thwcfe_sections['billing']) && !empty($thwcfe_sections['billing']) && isset($thwcfe_sections['billing']->fields) && !empty($thwcfe_sections['billing']->fields)){						
						$thwcfe_sections_add = $thwcfe_sections['billing']->fields;
						//$this->_p($thwcfe_sections_add);
						foreach($thwcfe_sections_add as $tsa_k => $tsa_v){
							if(in_array('_'.$tsa_k,$this->get_wc_static_billing_order_fields())){
								$wc_avl_cf_list['_'.$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
							}else{
								$wc_avl_cf_list[$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
							}					
						}
						$is_bdofa = true;
					}
					
					//Shipping
					if(isset($thwcfe_sections['shipping']) && !empty($thwcfe_sections['shipping']) && isset($thwcfe_sections['shipping']->fields) && !empty($thwcfe_sections['shipping']->fields)){						
						$thwcfe_sections_add = $thwcfe_sections['shipping']->fields;
						//$this->_p($thwcfe_sections_add);
						foreach($thwcfe_sections_add as $tsa_k => $tsa_v){
							if(in_array('_'.$tsa_k,$this->get_wc_static_shipping_order_fields())){
								$wc_avl_cf_list['_'.$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
							}else{
								$wc_avl_cf_list[$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
							}						
						}						
						$is_sdofa = true;
					}
					
					//Additional
					if(isset($thwcfe_sections['additional']) && !empty($thwcfe_sections['additional']) && isset($thwcfe_sections['additional']->fields) && !empty($thwcfe_sections['additional']->fields)){
						$thwcfe_sections_add = $thwcfe_sections['additional']->fields;
						//$this->_p($thwcfe_sections_add);
						foreach($thwcfe_sections_add as $tsa_k => $tsa_v){
							$wc_avl_cf_list[$tsa_k] =  $tsa_v->name.'('.$tsa_v->type.')';
						}
					}
					
				}
			}
			
			$is_bdofa_wcfe = false;
			//WooCommerce Checkout Field Editor
			if($this->is_plugin_active('woocommerce-checkout-field-editor')){
				//Billing
				$wc_fields_billing = get_option('wc_fields_billing');
				if(is_array($wc_fields_billing) && !empty($wc_fields_billing)){
					foreach($wc_fields_billing as $wfb_k => $wfb_v){
						if(in_array('_'.$wfb_k,$this->get_wc_static_billing_order_fields())){
							if(!$is_bdofa){
								$wc_avl_cf_list['_'.$wfb_k] = $wfb_k.'('.$wfb_v['type'].')';
								$is_bdofa_wcfe = true;
							}
						}else{
							$wcfe_bfa = true;
							$wc_avl_cf_list[$wfb_k] = $wfb_k.'('.$wfb_v['type'].')';
						}
					}					
				}
				
				//Shipping
				$wc_fields_shipping = get_option('wc_fields_shipping');
				if(is_array($wc_fields_shipping) && !empty($wc_fields_shipping)){					
					foreach($wc_fields_shipping as $wfs_k => $wfs_v){
						if(in_array('_'.$wfs_k,$this->get_wc_static_shipping_order_fields())){
							if(!$is_sdofa){
								$wc_avl_cf_list['_'.$wfs_k] = $wfs_k.'('.$wfs_v['type'].')';								
							}
						}else{							
							$wc_avl_cf_list[$wfs_k] = $wfs_k.'('.$wfs_v['type'].')';
						}
					}									
				}
				
				//Additional
				$wc_fields_additional = get_option('wc_fields_additional');
				if(is_array($wc_fields_additional) && !empty($wc_fields_additional)){					
					foreach($wc_fields_additional as $wfa_k => $wfa_v){
						$wc_avl_cf_list[$wfa_k] = $wfa_k.'('.$wfa_v['type'].')';						
					}					
				}
			}			
			
			//WooCommerce Custom Fields
			if($this->is_only_plugin_active('woocommerce-custom-fields')){
				//$wccf_fields = $this->get_compt_checkout_fields();
				//$this->_p($wccf_fields);
			}			
			
		}
		
		#New
		$wc_avl_cf_list['wc_inv_id'] = 'WooCommerce Order ID';
		$wc_avl_cf_list['wc_inv_num'] = 'WooCommerce Order Number';

		$wc_avl_cf_list['wc_order_shipping_details'] = 'Order Shipping Address Details';
		$wc_avl_cf_list['wc_order_shipping_method_name'] = 'Order Shipping Method Name';
		$wc_avl_cf_list['wc_order_phone_number'] = 'Order Phone Number';
		if(!$is_bdofa && !$is_bdofa_wcfe){
			//$wc_avl_cf_list['_billing_phone'] = 'billing_phone';
		}else{
			if(isset($wc_avl_cf_list['_billing_phone'])){
				unset($wc_avl_cf_list['_billing_phone']);
			}
		}

		$wc_avl_cf_list['wopn_for_ba_sa'] = 'Billing Phone In BillAddr, ShipAddr';
		if($this->is_only_plugin_active('order-delivery-date','order_delivery_date')){
			$wc_avl_cf_list['ordd_as_li_sd'] = 'Order Due Date In Line Item Service Date';
		}

		/**/
		$wc_avl_cf_list['wc_customer_username_field_val'] = 'Customer Username Field Value';
		//$wc_avl_cf_list['wc_order_line_item_meta_1st'] = 'Order Line Item Meta (1st Line)';
		$wc_avl_cf_list['wc_order_b_f_l_name'] = 'Order First + Last Name';

		$wc_avl_cf_list['Order_Comments_Notes'] = 'Order Comments';
		$wc_avl_cf_list['Order_All_Coupons'] = 'Order Coupons';
		
		return $wc_avl_cf_list;
	}
	
	/**/
	public function qbo_functionality_after_pugin_activation(){
		//return false;
		$force_run = false;
		if(!$this->option_checked('mw_wc_qbo_sync_qb_func_af_plg_act_run') || $force_run){
			if($this->is_connected()){
				# New - Realtime fetch
				$this->set_qbo_company_info(true);
				$this->get_qbo_company_preferences(true);

				$Context = $this->Context;
				$realm = $this->realm;
				
				$income_acc_ref = '';
				$asset_acc_ref = '';
				$cogs_acc_ref = '';
				
				$ia_acc_name = 'Inventory Asset';
				$cogs_acc_name = 'Cost of Goods Sold';
				
				if($this->get_qbo_company_info('country') == 'UK' || $this->get_qbo_company_info('country') == 'GB'){
					$ia_acc_name = 'Stock Asset';
					$cogs_acc_name = 'Cost of Sales';
				}
				
				$AccountService = new QuickBooks_IPP_Service_Account();				
				$accounts =	$AccountService->query($Context, $realm, "SELECT * FROM Account WHERE FullyQualifiedName IN('Sales Income','Sales of Product Income','{$ia_acc_name}','{$cogs_acc_name}') ");
				//$this->_p($accounts);
				if($accounts && is_array($accounts) && !empty($accounts)){
					foreach($accounts as $Account){
						if($Account->getFullyQualifiedName() == 'Sales Income' && $Account->getAccountType() == 'Income'){
							$income_acc_ref = $this->qbo_clear_braces($Account->getId());
						}
						
						if(empty($income_acc_ref) && $Account->getFullyQualifiedName() == 'Sales of Product Income' && $Account->getAccountType() == 'Income'){
							$income_acc_ref = $this->qbo_clear_braces($Account->getId());
						}
						
						if($Account->getFullyQualifiedName() == $ia_acc_name && $Account->getAccountType() == 'Other Current Asset'){
							$asset_acc_ref = $this->qbo_clear_braces($Account->getId());
						}
						
						if($Account->getFullyQualifiedName() == $cogs_acc_name && $Account->getAccountType() == 'Cost of Goods Sold'){
							$cogs_acc_ref = $this->qbo_clear_braces($Account->getId());
						}
					}					
				}
				
				if(!empty($income_acc_ref) && empty($this->get_option('mw_wc_qbo_sync_default_qbo_product_account'))){
					update_option('mw_wc_qbo_sync_default_qbo_product_account',$income_acc_ref);
				}
				
				if(!empty($asset_acc_ref) && empty($this->get_option('mw_wc_qbo_sync_default_qbo_asset_account'))){
					update_option('mw_wc_qbo_sync_default_qbo_asset_account',$asset_acc_ref);
				}
				
				if(!empty($cogs_acc_ref) && empty($this->get_option('mw_wc_qbo_sync_default_qbo_expense_account'))){
					update_option('mw_wc_qbo_sync_default_qbo_expense_account',$cogs_acc_ref);
				}
				
				# QuickBooks Non-taxable Rate
				$dbNonTaxableCode = (int) $this->get_option('mw_wc_qbo_sync_tax_rule');
				if($dbNonTaxableCode < 1 && !$this->get_qbo_company_setting('is_automated_sales_tax')){
					$TaxCodeService = new QuickBooks_IPP_Service_TaxCode();
					$taxcodes = $TaxCodeService->query($Context, $realm, "SELECT Id , Name FROM TaxCode");
					if($taxcodes && !empty($taxcodes)){
						$qbntc = 0;

						# 1st Condition: OUT_OF_SCOPE or Out of Scope
						foreach($taxcodes as $TaxCode){
							$tcn = $TaxCode->getName();
							$tc_id = (int) $this->qbo_clear_braces($TaxCode->getId());

							if($tcn == 'OUT_OF_SCOPE' || $tcn == 'Out of Scope'){
								$qbntc = $tc_id;
								break;
							}
						}

						# 2nd Condition: Exempt
						if(!$qbntc){
							foreach($taxcodes as $TaxCode){
								$tcn = $TaxCode->getName();
								$tc_id = (int) $this->qbo_clear_braces($TaxCode->getId());

								if($tcn == 'Exempt'){
									$qbntc = $tc_id;
									break;
								}
							}
						}

						# 3rd Condition: Zero-rated or ZeroTax 0.00
						if(!$qbntc){
							foreach($taxcodes as $TaxCode){
								$tcn = $TaxCode->getName();
								$tc_id = (int) $this->qbo_clear_braces($TaxCode->getId());

								if($tcn == 'Zero-rated' || $tcn == 'ZeroTax 0.00'){
									$qbntc = $tc_id;
									break;
								}
							}
						}

						if($qbntc > 0){
							update_option('mw_wc_qbo_sync_default_qbo_item', $qbntc);
							update_option('mw_wc_qbo_sync_tax_rule', $qbntc);
						}
					}
				}
				
				if(empty($this->get_option('mw_wc_qbo_sync_default_qbo_item')) && $income_acc_ref > 0){
					$ItemService = new QuickBooks_IPP_Service_Item();
					$df_itm = $ItemService->query($Context, $realm, "SELECT * FROM Item WHERE Name = 'Default for Unmatched Products' AND Type IN ('NonInventory') ");
					//$this->_p($df_itm);
					
					if(!$df_itm){
						$item = new QuickBooks_IPP_Object_Item();
						$name = 'Default for Unmatched Products';
						$sku = '';
						$type = 'NonInventory';
						
						$item->setName($name);
						$item->setDescription('Default for Unmatched Products (MyWorks Sync)');
						$item->setType($type);
						
						/*
						$item->setUnitPrice(0);
						$item->setTaxable(false);
						$item->setActive(true);
						
						*/
						
						$item->setIncomeAccountRef($income_acc_ref);							
						//$this->_p($item);							
						if ($resp = $ItemService->add($Context, $realm, $item)){
							$qbo_item_id = $this->qbo_clear_braces($resp);
							update_option('mw_wc_qbo_sync_default_qbo_item',$qbo_item_id);
							$this->save_qbo_item_local($qbo_item_id,$name,$sku,$type);
						}else{
							$res_err = $ItemService->lastError($Context);
							//$this->_p($res_err);
						}												
					}else{
						$qbo_item_id = (int) $this->qbo_clear_braces($df_itm[0]->getId());
						update_option('mw_wc_qbo_sync_default_qbo_item',$qbo_item_id);
					}
				}
				
				//
				$customer_count = (int) $this->quick_refresh_qbo_customers();
				$product_count = (int) $this->quick_refresh_qbo_products();
				
				$enable_qb_setting_change = true;
				if($enable_qb_setting_change && (!$this->get_qbo_company_setting('is_discount_allowed') || !$this->get_qbo_company_setting('is_shipping_allowed') || !$this->get_qbo_company_setting('is_deposit_allowed_real'))){
					$prf = $this->qbo_company_preferences;
					//$this->_p($prf);
					if($prf && !empty($prf)){
						$q_prf = new QuickBooks_IPP_Service_Preferences();
						
						$q_prf_new = new QuickBooks_IPP_Object_Preferences();
						$q_prf_new->setId($this->qbo_clear_braces($prf->getId()));
						$q_prf_new->setSyncToken($prf->getSyncToken());
						$q_prf_new->setsparse('true');
						
						$sfp = new QuickBooks_IPP_Object_SalesFormsPrefs();
						
						if(!$this->get_qbo_company_setting('is_discount_allowed')){
							$sfp->setAllowDiscount('true');
						}
						
						if(!$this->get_qbo_company_setting('is_shipping_allowed')){
							$sfp->setAllowShipping('true');
						}
						
						if(!$this->get_qbo_company_setting('is_deposit_allowed_real')){
							$sfp->setAllowDeposit('true');
						}
						
						$q_prf_new->setSalesFormsPrefs($sfp);
						
						//$this->_p($q_prf_new);
						//return false;
						
						if($resp = $q_prf->update($Context, $realm, $prf->getId(), $q_prf_new)){							
							//$this->_p($resp,true);
						}else{
							$res_err = $q_prf->lastError($Context);
							
							/*
							$this->add_qbo_item_obj_into_log_file('Preferences Update',array('Id'=>$prf->getId()),$q_prf_new,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
							*/
							
							/*
							echo 'Error:<br>';
							echo esc_html($res_err);
							echo '<br>';							
							
							echo 'Request:<br>';
							echo esc_html($this->get_IPP()->lastRequest());
							echo '<br>';
							echo 'Response:<br>';
							echo esc_html($this->get_IPP()->lastResponse());
							*/							
						}
					}
				}
				
				update_option('mw_wc_qbo_sync_qb_func_af_plg_act_run','true');
			}
		}		
	}
	
	public function get_qbo_company_setting($setting=''){
		$return = false;

		if($setting!='' && $this->is_connected()){

			// sf_str_type_custom_field_list uses its own REST/GraphQL calls — must bypass $prf guard
			if($setting === 'sf_str_type_custom_field_list'){
				// GraphQL appFoundationsCustomFieldDefinitions exposes all custom field definitions;
				// REST's enhancedAllCustomFields caps at the 3 legacy SalesForms StringType fields.
				// Try GraphQL first for every company, fall back to REST, then SDK Preferences.
				$graphql_fields = $this->get_qbo_custom_fields_graphql();
				if(!empty($graphql_fields)){
					return $graphql_fields;
				}
				$rest_fields = $this->get_qbo_custom_fields_rest();
				if(!empty($rest_fields)){
					return $rest_fields;
				}
				// Fallback to Preferences SDK (returns first 3 fields only)
				$prf_fb = $this->qbo_company_preferences;
				if($prf_fb && $prf_fb->countSalesFormsPrefs() && $prf_fb->getSalesFormsPrefs()->countCustomField()){
					$sf_str_cf_count = $prf_fb->getSalesFormsPrefs()->countCustomField();
					for($i=0;$i<$sf_str_cf_count;$i++){
						$cf_obj = $prf_fb->getSalesFormsPrefs()->getCustomField($i);
						if($cf_obj->countCustomField()){
							$cf_obj_count = $cf_obj->countCustomField();
							for($j=0;$j<$cf_obj_count;$j++){
								$cf_obj_f = $cf_obj->getCustomField($j);
								if($cf_obj_f->getType() == 'StringType'){
									$cf_nf = $cf_obj_f->getName();
									$cf_id = substr($cf_nf, -1);
									$cf_id = (int) $cf_id;
									if($cf_id>0 && $cf_obj_f->getStringValue()!=''){
										$cf_key = $cf_id.','.$cf_obj_f->getStringValue();
										$return[$cf_key] = $cf_obj_f->getStringValue();
									}
								}
							}
						}
					}
				}
				return $return;
			}

			/*
			$Context = $this->Context;
			$realm = $this->realm;

			$q_prf = new QuickBooks_IPP_Service_Preferences();
			$prf = $q_prf->get($Context, $realm);
			*/

			$prf = $this->qbo_company_preferences;
			//$this->_p($prf);

			if(!$prf){
				return $return;
			}

			switch ($setting) {
				case 'is_shipping_allowed':
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countAllowShipping()){
						$return = $prf->getSalesFormsPrefs()->getAllowShipping();
					}

					break;

				case 'is_discount_allowed':
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countAllowDiscount()){
						$return = $prf->getSalesFormsPrefs()->getAllowDiscount();
					}

					break;
				
				case 'default_discount_account':
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countDefaultDiscountAccount()){
						$return = $prf->getSalesFormsPrefs()->getDefaultDiscountAccount();
					}

					break;
				
				case 'is_deposit_allowed':
					/*
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countAllowDeposit()){
						$return = $prf->getSalesFormsPrefs()->getAllowDeposit();
					}
					*/
					$return = true;

					break;
				
				case 'is_deposit_allowed_real':					
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countAllowDeposit()){
						$return = $prf->getSalesFormsPrefs()->getAllowDeposit();
					}			

					break;

				case 'is_service_date_allowed':
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countAllowServiceDate()){
						$return = $prf->getSalesFormsPrefs()->getAllowServiceDate();
					}

					break;
				
				case 'is_estimate_allowed':
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countAllowEstimates()){
						$return = $prf->getSalesFormsPrefs()->getAllowEstimates();
					}

					break;

				case 'is_custom_txn_num_allowed':
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countCustomTxnNumbers()){
						$return = $prf->getSalesFormsPrefs()->getCustomTxnNumbers();
					}

					break;
					
				//
				case 'ETransactionPaymentEnabled':
					/*
					if($prf->countSalesFormsPrefs() && $prf->getSalesFormsPrefs()->countETransactionPaymentEnabled()){
						$return = $prf->getSalesFormsPrefs()->getETransactionPaymentEnabled();
					}
					*/
					$return = 'true';

					break;
				
				case 'is_m_currency':
					if($prf->countCurrencyPrefs()){ //!$this->is_plg_lc_p_l() && 
						$return = $prf->getCurrencyPrefs()->getMultiCurrencyEnabled();
					}
					
					break;
				
				case 'h_currency':
					if($prf->countCurrencyPrefs()){
						$return = $prf->getCurrencyPrefs()->getHomeCurrency();
					}

					break;

				case 'is_sales_tax':
					if($prf->countTaxPrefs()){
						$return = $prf->getTaxPrefs()->getUsingSalesTax();
					}
					break;
					
				//18-01-2018
				case 'is_automated_sales_tax':
					if($prf->countTaxPrefs()){
						if($prf->getTaxPrefs()->countPartnerTaxEnabled()){
							$return = $prf->getTaxPrefs()->getPartnerTaxEnabled();
						}						
					}
					break;
					
				case 'is_automated_sales_tax_only_enabled':
					if($prf->countTaxPrefs()){
						if($prf->getTaxPrefs()->countPartnerTaxEnabled()){
							$return = true;
						}else{
							$return = false;
						}						
					}
					break;

				case 'TrackDepartments':
					if($prf->countAccountingInfoPrefs()){
						$return = $prf->getAccountingInfoPrefs()->getTrackDepartments();
					}
					break;

				case 'DepartmentTerminology':
					if($prf->countAccountingInfoPrefs()){
						$return = $prf->getAccountingInfoPrefs()->getDepartmentTerminology();
					}
					break;

				case 'ClassTrackingPerTxn':
					if($prf->countAccountingInfoPrefs()){
						$return = $prf->getAccountingInfoPrefs()->getClassTrackingPerTxn();
					}
					break;

				case 'ClassTrackingPerTxnLine':
					if($prf->countAccountingInfoPrefs()){
						$return = $prf->getAccountingInfoPrefs()->getClassTrackingPerTxnLine();
					}
					break;

				case 'TrackDimensions':
					if($prf->countAccountingInfoPrefs()){
						$return = $prf->getAccountingInfoPrefs()->getTrackDimensions();
					}
					break;

				case 'QuantityOnHand':
					if($prf->countProductAndServicesPrefs()){
						$return = $prf->getProductAndServicesPrefs()->getQuantityOnHand();
					}
					break;
				
				default:
					# code...
					break;
			}
		}
		//21-04-2017
		if($return=='true'){
			$return = true;
		}elseif($return=='false'){
			$return = false;
		}

		return $return;
	}

	public function mod_qbo_get_tx_dtls($qbo_tax_code='',$is_po=false){
		$tx_dtls = array();
		if($qbo_tax_code!='' && $this->is_connected()){
			$qbo_tax_code_w = $this->qcb_s($qbo_tax_code);

			$Context = $this->Context;
			$realm = $this->realm;

			$TaxCodeService = new QuickBooks_IPP_Service_TaxCode();
			$taxcodes = $TaxCodeService->query($Context, $realm, "SELECT * FROM TaxCode WHERE Id = '$qbo_tax_code_w' ");
			#$this->_p($taxcodes);
			if($taxcodes && !empty($taxcodes)){
				$TaxCode = $taxcodes[0];
				$tx_dtls['Name'] = $TaxCode->getName();
				$tx_dtls['Active'] = $TaxCode->getActive();
				$tx_dtls['Taxable'] = $TaxCode->getTaxable();
				$tx_dtls['TaxGroup'] = $TaxCode->getTaxGroup();
				$tx_dtls['TaxRateDetail'] = array();

				#New - Changes for PO
				if(!$is_po){
					if($TaxCode->countSalesTaxRateList() && $TaxCode->getSalesTaxRateList()){
						if($TaxCode->getSalesTaxRateList()->countTaxRateDetail()){
							for($i=0;$i<$TaxCode->getSalesTaxRateList()->countTaxRateDetail();$i++){
								$TaxRateDetail = $TaxCode->getSalesTaxRateList()->getTaxRateDetail($i);
								$s_rate_details = array();
								$s_rate_details['TaxRateRef'] = $TaxRateDetail->getTaxRateRef();
								$s_rate_details['TaxRateRef_name'] = $TaxRateDetail->getTaxRateRef_name();
								$s_rate_details['TaxTypeApplicable'] = $TaxRateDetail->getTaxTypeApplicable();
								$s_rate_details['TaxOrder'] = $TaxRateDetail->getTaxOrder();
								$s_rate_details['TaxOnTaxOrder'] = $TaxRateDetail->getTaxOnTaxOrder();

								$tx_dtls['TaxRateDetail'][] = $s_rate_details;
							}
						}

					}
				}else{
					if($TaxCode->countPurchaseTaxRateList() && $TaxCode->getPurchaseTaxRateList()){
						if($TaxCode->getPurchaseTaxRateList()->countTaxRateDetail()){
							for($i=0;$i<$TaxCode->getPurchaseTaxRateList()->countTaxRateDetail();$i++){
								$TaxRateDetail = $TaxCode->getPurchaseTaxRateList()->getTaxRateDetail($i);
								$s_rate_details = array();
								$s_rate_details['TaxRateRef'] = $TaxRateDetail->getTaxRateRef();
								$s_rate_details['TaxRateRef_name'] = $TaxRateDetail->getTaxRateRef_name();
								$s_rate_details['TaxTypeApplicable'] = $TaxRateDetail->getTaxTypeApplicable();
								$s_rate_details['TaxOrder'] = $TaxRateDetail->getTaxOrder();
								$s_rate_details['TaxOnTaxOrder'] = $TaxRateDetail->getTaxOnTaxOrder();

								$tx_dtls['TaxRateDetail'][] = $s_rate_details;
							}
						}

					}
				}				

			}
		}

		return $tx_dtls;
	}

	public function get_qbo_tax_code_value_by_key($qbo_tax_code='{-TAX}',$key="TaxRateRef"){
		if(!$this->is_connected()){
			return;
		}
		$qbo_tax_code_w = $this->qcb_s($qbo_tax_code);

		$Context = $this->Context;
		$realm = $this->realm;

		$TaxCodeService = new QuickBooks_IPP_Service_TaxCode();
		//$taxcodes = $TaxCodeService->query($Context, $realm, "SELECT * FROM TaxCode");
		$taxcodes = $TaxCodeService->query($Context, $realm, "SELECT * FROM TaxCode WHERE Id = '$qbo_tax_code_w' ");
		$return = '';

		if(!empty($taxcodes)){
			foreach ($taxcodes as $TaxCode){
				if($TaxCode->getId()==$qbo_tax_code){

					if($TaxCode->countSalesTaxRateList() && $TaxCode->getSalesTaxRateList()){
					   if($TaxCode->getSalesTaxRateList()->countTaxRateDetail()){

						 if($key=='TaxRateRef'){$return = $TaxCode->getSalesTaxRateList()->getTaxRateDetail()->getTaxRateRef();}
						 if($key=='TaxTypeApplicable'){$return = $TaxCode->getSalesTaxRateList()->getTaxRateDetail()->getTaxTypeApplicable();}
						 if($key=='TaxOrder'){$return = $TaxCode->getSalesTaxRateList()->getTaxRateDetail()->getTaxOrder();}

					   }
					}

					//if need other data
					if($TaxCode->countActive()){
						if($key == 'Active'){$return = $TaxCode->getActive();}
					}

					if($TaxCode->countTaxable() && $key == 'Taxable'){$return = $TaxCode->getTaxable();}
					if($TaxCode->countName() && $key == 'Name'){$return = $TaxCode->getName();}
					if($TaxCode->countTaxGroup() && $key == 'TaxGroup'){$return = $TaxCode->getTaxGroup();}

					break;
				}
			}
		}

		return $return;
	}

	public function get_qbo_tax_rate_value_by_key($qbo_tax_rate_code='',$key="RateValue"){

		if(!$this->is_connected()){
			return;
		}

		$qbo_tax_rate_code_w = $this->qcb_s($qbo_tax_rate_code);

		$return =($key=="RateValue")?0:'';

		if($qbo_tax_rate_code!=''){

			$Context = $this->Context;
			$realm = $this->realm;

			$TaxRateService = new QuickBooks_IPP_Service_TaxRate();
			//$taxrates = $TaxRateService->query($Context, $realm, "SELECT * FROM TaxRate");
			$taxrates = $TaxRateService->query($Context, $realm, "SELECT * FROM TaxRate WHERE Id = '$qbo_tax_rate_code_w' ");
			foreach ($taxrates as $TaxRate){

				if($TaxRate->getId()==$qbo_tax_rate_code){

					if($TaxRate->countRateValue()){
						if($key=='RateValue'){
						   $return =  $TaxRate->getRateValue();

						}
					}
					//

					if($key=='Name'){
						$return =  $TaxRate->getName();
					}

					if($key=='Active'){
						$return =  $TaxRate->getActive();
					}

					break;

				}
			}

		}
		return $return;
	}

	public function get_option($key='',$default=''){
		/**/
		if($key == 'mw_qbo_sync_activation_redirect'){
			return 'true';
		}
		
		if($key == 'mw_wc_qbo_sync_access_token'){
			return 'ACCESS_TOKEN';
		}
		
		if($key == 'mw_wc_qbo_sync_compt_p_wconmkn'){
			if(!$this->is_wc_custom_order_number_enabled()){
				return '';
			}
			
			if($this->is_only_plugin_active('woocommerce-sequential-order-numbers')){
				return '_order_number';
			}
		}
		
		if($key == 'mw_wc_qbo_sync_session_cn_ls_chk'){return '';}
		
		if($key=='mw_wc_qbo_sync_order_as_sales_receipt'){
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as')=='SalesReceipt'){
				return 'true';
			}
			return '';
		}
		
		/**/
		if($key == 'mw_wc_qbo_sync_wc_cust_role'){
			$wra = array();
			if(!function_exists('get_editable_roles')){
				require_once(ABSPATH.'wp-admin/includes/user.php');
			}
			
			$wu_roles = get_editable_roles();
			if(is_array($wu_roles) && !empty($wu_roles)){
				foreach ($wu_roles as $role_name => $role_info){
					$wra[] = $role_name;
				}
			}
			return implode(',',$wra);
		}
		
		
		$option = $default;
		if($key!=''){
			//$this->_p($this->mw_wc_qbo_sync_plugin_options);
			if(is_array($this->mw_wc_qbo_sync_plugin_options) && !empty($this->mw_wc_qbo_sync_plugin_options) && isset($this->mw_wc_qbo_sync_plugin_options[$key])){
				$option = $this->mw_wc_qbo_sync_plugin_options[$key];
			}else{
				$option = get_option($key);
			}
		}
		$option = trim($option);
		/**/
		if($key == 'mw_wc_qbo_sync_order_qbo_sync_as' && ($option == 'Per Role' || $option == 'Per Gateway' || $option == 'Estimate') && $this->is_plg_lc_p_l()){
			$option = 'Invoice';
		}
		
		if($key == 'mw_wc_qbo_sync_product_pull_desc_field' || $key == 'mw_wc_qbo_sync_produc_push_purchase_desc_field'){
			if(empty($option)){
				$option = 'none';
			}
		}
		
		return $option;
	}
	
	public function get_all_options($keys=array()){
		$option_arr = array();
		if(isset($this->mw_wc_qbo_sync_plugin_options) && is_array($this->mw_wc_qbo_sync_plugin_options)){
			$option_arr =  $this->mw_wc_qbo_sync_plugin_options;
		}
		//
		if(is_array($keys) && !empty($keys)){
			foreach($keys as $val){
				if(!isset($option_arr[$val])){
					$option_arr[$val] = '';
				}
			}
		}
		return $option_arr;
	}
	
	/**/
	public function get_key_value_options_from_table($blank_option=false,$t_name='',$key_field='',$val_field='',$whr='',$orderby='',$limit=''){
		$kv_arr = array();
		if($t_name!='' && $key_field!='' && $val_field!=''){
			$op_fields = "$key_field,$val_field";
			$op_data = $this->get_tbl($t_name,$op_fields,$whr,$orderby,$limit);
			
			if($this->start_with($val_field,'CONCAT(') || $this->start_with($val_field,'CONCAT_WS(')){
				$vfa = preg_split('/\s+/', $val_field);
				$val_field = end($vfa);
			}
			
			if(is_array($op_data) && !empty($op_data)){
				if($blank_option){
					$kv_arr[''] = '';
				}
				foreach ($op_data as $key => $value) {
					$kv_arr[$value[$key_field]] = $value[$val_field];
				}
			}
		}
		return $kv_arr;
	}
	
	public function option_checked($option=''){
		# Forced Oauth 2
		if($option == 'mw_wc_qbo_sync_is_oauth2_qb_connection_fa'){
			return true;
		}


		if($option == 'mw_wc_qbo_sync_pause_up_qbo_conection'){return true;}
		
		if($option == 'mw_wc_qbo_sync_allow_cdc_for_invnt_import'){
			return false;
		}
		
		if($option == 'mw_wc_qbo_sync_allow_cdc_for_prc_import'){
			return false;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_qb_ed_invt_s_frc'){
			return false;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_rt_push_enable'){
			return true;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_webhook_enable'){
			return true;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_wam_mng_inv_ed' && ($this->is_plg_lc_p_l() || $this->is_plg_lc_p_r())){
			return false;
		}
		
		if($option == 'mw_wc_qbo_sync_po_sync_after_ord_ed' && $this->is_plg_lc_p_r()){
			return false;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_skip_os_lid'){
			if($this->get_option('mw_wc_qbo_sync_inv_sr_qb_lid_val') == 'no_desc'){
				if($this->get_option('mw_wc_qbo_sync_wolim_iqilid_desc') != 'true'){
					return true;
				}				
			}
			
			return false;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_os_price_fp_update'){
			return false;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_pull_enable'){
			return true;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_hide_vpp_fmp_pages'){
			return true;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_ignore_cdc_for_invnt_import'){
			return true;
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_invoice_notes'){return false;}
		if($option == 'mw_wc_qbo_sync_invoice_memo'){
			$won_qbf_v = $this->get_option('mw_wc_qbo_sync_won_qbf_sync');
			if(!empty($won_qbf_v)){
				if($won_qbf_v == 'PrivateNote'){
					return true;
				}else{
					return false;
				}
			}
		}
		
		/**/
		if($option == 'mw_wc_qbo_sync_qbo_push_invoice_date'){
			return true;
		}
		
		# This is the only gate on the negative-line-item fee path. Add/Update
		# Invoice|SalesReceipt|Estimate and AddRefund read this option alone - each has
		# `//$enable_transaction &&` commented out above the if, deliberately - so the
		# payment-method map flags never reach them. Refs #442
		if($option=='mw_wc_qbo_sync_sync_txn_fee_as_ng_li'){
			if($this->is_plg_lc_p_l()){
				return false;
			}
		}
		
		/**/
		if($option=='mw_wc_qbo_sync_order_as_sales_receipt'){
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as')=='SalesReceipt'){
				return true;
			}
			return false;
		}
		
		if($option=='mw_wc_qbo_sync_order_as_estimate'){
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as')=='Estimate'){
				return true;
			}
			return false;
		}
		
		/**/
		if($option=='mw_wc_qbo_sync_wc_qbo_product_desc'){
			if($this->get_option('mw_wc_qbo_sync_product_pull_desc_field')=='name'){
				return true;
			}
			return false;
		}
		
		if($option=='mw_wc_qbo_sync_order_as_per_role'){
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as')=='Per Role'){
				return true;
			}
			return false;
		}
		
		if($option=='mw_wc_qbo_sync_order_as_per_gateway'){
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as')=='Per Gateway'){
				return true;
			}
			return false;
		}
		
		//
		if($option == 'mw_wc_qbo_sync_use_qb_next_ord_num_iowon'){
			if($this->is_plg_lc_p_l()){
				return false;
			}
		}

		if($this->get_option($option)=='true'){
			return true;
		}
		return false;
	}
	
	public function get_qb_ivnt_p_til($onlp=false){
		$tia = array();
		$tia['MWQBO_5min'] = '5 minutes';
		$tia['MWQBO_15min'] = '15 minutes';
		$tia['MWQBO_30min'] = '30 minutes';
		
		if($onlp){
			return $tia;
		}
		
		if($this->is_plg_lc_p_r()){
			//$tia['MWQBO_45min'] = '45 minutes';
		}
		
		$tia['MWQBO_60min'] = '1 hour';
		$tia['MWQBO_360min'] = '6 hours';
		
		//if(!$this->is_plg_lc_p_l()){}
		
		return $tia;
	}
	
	public function get_qb_queue_p_til($onlp=false){
		$tia = array();
		$tia['MWQBO_5min'] = '5 minutes';
		$tia['MWQBO_10min'] = '10 minutes';
		$tia['MWQBO_15min'] = '15 minutes';
		
		$tia['MWQBO_30min'] = '30 minutes';
		
		if($onlp){
			return $tia;
		}
		
		if($this->is_plg_lc_p_r()){
			//$tia['MWQBO_45min'] = '45 minutes';
		}
		
		$tia['MWQBO_60min'] = '1 hour';
		
		//if(!$this->is_plg_lc_p_l()){}
		
		return $tia;
	}
	
	public function truncate_number( $number, $precision = 2) {
		$value = ( string )$number;
		preg_match( "/(-+)?\d+(\.\d{1,".$precision."})?/" , $value, $matches );
		return (float) $matches[0];
		//old code
		if($number>0){
		// Are we negative?
		$negative = $number / $this->_abs($number);
		// Cast the number to a positive to solve rounding
		$number = $this->_abs($number);
		// Calculate precision number for dividing / multiplying
		$precision = pow(10, $precision);
		// Run the math, re-applying the negative value to ensure returns correctly negative / positive
		return floor( $number * $precision ) / $precision * $negative;
		}else{
			return $number;
		}
	}

	/**
	 * Converts numbers (floats, strings, integers) to numeric values to be safely used in PHP functions like floor() which expect int or float.
	 *
	 * @param mixed $value The value to convert.
	 * @param mixed $fallback The value to return if the conversion fails.
	 * @return int|float|mixed Returns the numeric value or the fallback value if conversion fails.
	 */
	public function normalize( $value, $fallback = 0 ) {
		// Trim string values to handle whitespace consistently across PHP versions.
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}

		if ( is_numeric( $value ) ) {
			$numeric_value = is_string( $value ) ? floatval( $value ) : $value;

			// Round to precision to avoid floating-point precision issues.
			$rounding_precision = defined('WC_ROUNDING_PRECISION') ? WC_ROUNDING_PRECISION : 6;
			return is_int( $numeric_value ) ? $numeric_value : round( $numeric_value, $rounding_precision );
		}

		return $fallback;
	}

	/**
	 * Round a number using the built-in `round` function, but unless the value to round is numeric
	 * (a number or a string that can be parsed as a number), apply 'floatval' first to it
	 * (so it will convert it to 0 in most cases).
	 *
	 * This is needed because in PHP 7 applying `round` to a non-numeric value returns 0,
	 * but in PHP 8 it throws an error. Specifically, in WooCommerce we have a few places where
	 * round('') is often executed.
	 *
	 * @param mixed $val The value to round.
	 * @param int   $precision The optional number of decimal digits to round to.
	 * @param int   $mode A constant to specify the mode in which rounding occurs.
	 *
	 * @return float The value rounded to the given precision as a float.
	 */
	public function round( $val, int $precision = 0, int $mode = PHP_ROUND_HALF_UP ): float {
		return round( $this->normalize( $val ), $precision, $mode );
	}

	public function sp_round($num=''){
		$i_amnt = $num;
		if ($num!='' && $num>0 && strpos($num, '.') !== false) {
			list($before_dot, $after_dot) = explode('.', $num);
			if(strlen($after_dot)>2){
				$first_three_digit = substr($after_dot, 0, 3);
				$last_digit = substr($first_three_digit, -1);
				if($last_digit>5){
					$i_amnt = round($num,2,PHP_ROUND_HALF_DOWN);
				}else{
					$first_two_digit = substr($after_dot, 0, 2);
					$i_amnt = $before_dot.'.'.$first_two_digit;


				}
			}
		}

		$i_amnt = floatval($i_amnt);
		return $i_amnt;
	}

	/**
	 * Add info to WC-logs, limited to hooks from *this plugin* and include stack trace.
	 *
	 * @param mixed $data Debug data.
	 * @param bool  $debug_mode Debug mode flag.
	 * @param bool  $include_hooks Whether to include fired hook trace for this plugin only.
	 * @param bool  $include_stack Whether to include PHP stack trace.
	 */
	public function add_wc_debug_log( $data, $debug_mode = false, $include_hooks = false, $include_stack = false ) { // phpcs:ignore
		if ( function_exists( 'wc_get_logger' ) && $debug_mode ) {
			$log = wc_get_logger();

			// Normalize data
			if ( $data instanceof WP_Error ) {
				$data = $data->get_error_message();
			} elseif ( is_object( $data ) || is_array( $data ) ) {
				$data = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			}

			$output  = "=== DEBUG LOG ENTRY ===\n";
			$output .= "Message: " . $data . "\n";

			// 🔍 Hook trace (this plugin only)
			if ( $include_hooks ) {
				global $wp_actions, $wp_filter;

				$plugin_base = plugin_dir_path( __FILE__ ); // this plugin’s folder
				$fired_hooks = array_keys( $wp_actions );

				$output .= "Hook Trace (This Plugin Only):\n";
				$output .= str_repeat( '-', 50 ) . "\n";

				foreach ( $fired_hooks as $hook ) {
					if ( isset( $wp_filter[ $hook ] ) ) {
						foreach ( $wp_filter[ $hook ]->callbacks as $priority => $functions ) {
							foreach ( $functions as $function ) {
								$callback = $function['function'];
								$name     = 'Unknown';
								$file     = '';

								if ( is_string( $callback ) && function_exists( $callback ) ) {
									$ref  = new ReflectionFunction( $callback );
									$file = $ref->getFileName();
									$name = $callback;
								} elseif ( is_array( $callback ) ) {
									if ( method_exists( $callback[0], $callback[1] ) ) {
										$ref  = new ReflectionMethod( $callback[0], $callback[1] );
										$file = $ref->getFileName();
										$name = is_object( $callback[0] )
											? get_class( $callback[0] ) . '->' . $callback[1]
											: $callback[0] . '::' . $callback[1];
									}
								} elseif ( $callback instanceof Closure ) {
									$ref  = new ReflectionFunction( $callback );
									$file = $ref->getFileName();
									$name = 'Closure';
								}

								// Filter: only include callbacks from this plugin folder
								if ( $file && strpos( $file, $plugin_base ) === 0 ) {
									$output .= sprintf(
										"🔥 %s (hook: %s, priority %d)\n   ↳ %s\n",
										$name,
										$hook,
										$priority,
										$file
									);
								}
							}
						}
					}
				}

				$output .= str_repeat( '-', 50 ) . "\n";
			}

			// 🔍 Stack trace
			if ( $include_stack ) {
				$output .= "Stack Trace:\n";
				$output .= str_repeat( '-', 50 ) . "\n";

				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.debug_backtrace_debug_backtrace, QITStandard.PHP.DebugCode.DebugFunctionFound -- Used only for WooCommerce log output, not browser output
			$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 ); // limit depth
				foreach ( $trace as $i => $call ) {
					$func = isset( $call['function'] ) ? $call['function'] : '';
					$class = isset( $call['class'] ) ? $call['class'] . $call['type'] : '';
					$file = isset( $call['file'] ) ? $call['file'] : '[internal]';
					$line = isset( $call['line'] ) ? $call['line'] : '';
					$output .= "#{$i} {$class}{$func} called at [{$file}:{$line}]\n";
				}

				$output .= str_repeat( '-', 50 ) . "\n";
			}

			$log->debug( $output . PHP_EOL, array( 'source' => 'Myworks-Sync-For-Quickbooks-Online-Log' ) );
		}
	}

	/**
	 * Log QuickBooks _request function data to WooCommerce logs
	 *
	 * @param string $context Request context information  
	 * @param string $type Request type
	 * @param string $url Request URL
	 * @param string $action Action being performed
	 * @param mixed $data Request data being sent
	 * @param bool $post Whether this is a POST request
	 * @param array $uprd Upload-related data
	 * @param mixed $response Response received (optional)
	 * @param bool $debug_mode Whether debug logging is enabled
	 */
	public function log_quickbooks_request($context, $type, $url, $action, $data, $post = true, $uprd = array(), $response = null, $debug_mode = false) {
		if (!$debug_mode || !function_exists('wc_get_logger')) {
			return;
		}

		$log = wc_get_logger();
		
		// Prepare log entry data
		$log_data = array(
			'timestamp' => current_time('Y-m-d H:i:s'),
			'context' => $context,
			'type' => $type,
			'url' => $url,
			'action' => $action,
			'method' => $post ? 'POST' : 'GET',
			'upload_data' => !empty($uprd) ? $uprd : null,
		);
		
		// Handle sensitive data logging
		if ($data) {
			// Check if data contains sensitive information
			if (is_string($data) && (strpos($data, 'oauth') !== false || strpos($data, 'Bearer') !== false)) {
				$log_data['request_data'] = '[SENSITIVE DATA MASKED]';
			} else {
				// Truncate large data for readability
				if (is_string($data) && strlen($data) > 1000) {
					$log_data['request_data'] = substr($data, 0, 1000) . '... [TRUNCATED]';
				} else {
					$log_data['request_data'] = $data;
				}
			}
		}
		
		// Add response if provided
		if ($response !== null) {
			if (is_string($response) && strlen($response) > 1000) {
				$log_data['response_data'] = substr($response, 0, 1000) . '... [TRUNCATED]';
			} else {
				$log_data['response_data'] = $response;
			}
		}
		
		// Format the log message
		$output = "=== QUICKBOOKS REQUEST LOG ===\n";
		$output .= "Timestamp: " . $log_data['timestamp'] . "\n";
		$output .= "Context: " . print_r($log_data['context'], true) . "\n";
		$output .= "Type: " . $log_data['type'] . "\n";
		$output .= "URL: " . $log_data['url'] . "\n";
		$output .= "Action: " . $log_data['action'] . "\n";
		$output .= "Method: " . $log_data['method'] . "\n";
		
		if (isset($log_data['request_data'])) {
			$output .= "Request Data: " . (is_array($log_data['request_data']) || is_object($log_data['request_data']) 
				? print_r($log_data['request_data'], true) 
				: $log_data['request_data']) . "\n";
		}
		
		if (isset($log_data['upload_data']) && $log_data['upload_data']) {
			$output .= "Upload Data: " . print_r($log_data['upload_data'], true) . "\n";
		}
		
		if (isset($log_data['response_data'])) {
			$output .= "Response Data: " . (is_array($log_data['response_data']) || is_object($log_data['response_data']) 
				? print_r($log_data['response_data'], true) 
				: $log_data['response_data']) . "\n";
		}
		
		$output .= str_repeat('=', 50) . "\n";
		
		// Log to WooCommerce logs
		$log->info($output, array('source' => 'Myworks-QB-Request-Logger'));
	}

	# $flag sits between $success and $l_av because 66 call sites pass six arguments:
	# save_log($title,$msg,$type,$status,true|false,'Add'|'Update'|'Void'). Without it the
	# action value bound to $l_av was the boolean and the sixth argument was discarded
	# outright. Nothing reads $flag yet - it is declared so the action value lands in
	# $l_av as the call sites intend. Refs #417
	public function save_log($log_title='',$log_msg='',$type='',$success=0,$flag=true,$l_av='Other'){
		if($log_title!=''){
			global $wpdb;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_log';
			$table = esc_sql($table);
			
			//Existing param value when calling from some pages / functions
			if(!$l_av){
				$l_av = 'Other';
			}
			
			$max_log_save_day = intval($this->get_option('mw_wc_qbo_sync_save_log_for'));
			$max_log_save_day = ($max_log_save_day<30)?30:$max_log_save_day;

			$log_last_date = date('Y-m-d',strtotime("-$max_log_save_day days",strtotime($this->now())));
			$log_last_date = $log_last_date.' 23:59:59';

			$wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE `added_date` < %s", $log_last_date)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$log_data = array();
			$log_title = addslashes($log_title);
			$log_msg = addslashes($log_msg);

			$log_data['log_title'] = $log_title;
			$log_data['details'] = $log_msg;
			$log_data['log_type'] = $type;
			$log_data['success'] = intval($success);
			$log_data['added_date'] = $this->now();

			$wpdb->insert($table, $log_data);
			//$log_id = $wpdb->insert_id;

		}
	}

	public function get_qbo_salesreceipt_id($wc_inv_id,$wc_inv_num=''){
		 return $this->check_quickbooks_salesreceipt_get_obj($wc_inv_id,$wc_inv_num,true);
	}
	
	//
	public function get_qbo_estimate_id($wc_inv_id,$wc_inv_num=''){
		 return $this->check_quickbooks_estimate_get_obj($wc_inv_id,$wc_inv_num,true);
	}	
	
	public function get_qbo_invoice_id($wc_inv_id,$wc_inv_num=''){
		 return $this->check_quickbooks_invoice_get_obj($wc_inv_id,$wc_inv_num,true);
	}
	
	//25-04-2017
	public function if_sync_category($wc_category_id){
		if(!$this->get_qbo_company_info('is_category_enabled')){
			return false;
		}
		return true;
	}
	public function check_category_exists($cat_data, $return_id=false, $get_obj=false){
		//$name = $this->get_array_isset($cat_data,'name','',true);
		$name_replace_chars = array(':');
		$name = $this->get_array_isset($cat_data,'name','',true,100,false,$name_replace_chars);
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$ItemService = new QuickBooks_IPP_Service_Term();
			if($item_data = $ItemService->query($Context, $realm, "SELECT * FROM Item WHERE Type = 'Category' AND Name = '$name'")){
				$item_id = $this->qbo_clear_braces($item_data[0]->getId());
				if($get_obj){
					return $item_data[0];
				}
				return ($return_id)?$item_id:true;
			}
		}
		return false;
	}
	
	//08-05-2017
	public function UpdateCategory($cat_data){
		//$this->include_sync_functions('UpdateCategory');
		$fn_name = 'UpdateCategory';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function AddCategory($cat_data){
		//$this->include_sync_functions('AddCategory');
		$fn_name = 'AddCategory';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	/**/
	public function AddProduct($product_data){
		//$this->include_sync_functions('AddProduct');
		$fn_name = 'AddProduct';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	//01-06-2017
	public function UpdateProduct($product_data){
		//$this->include_sync_functions('UpdateProduct');
		$fn_name = 'UpdateProduct';
		//
		if($this->option_checked('mw_wc_qbo_sync_os_price_fp_update')){
			$fn_name = 'OnlyPrice_UpdateProduct';
		}
		
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function if_sync_product($wc_product_id){
		return true;
	}

	public function check_product_exists($product_data,$realtime=true,$return_id=false){
		global $wpdb;
		$is_exists = false;
		$wc_product_id = (int) $this->get_array_isset($product_data,'wc_product_id',0,true);

		$name_replace_chars = array(':');
		$name = $this->get_array_isset($product_data,'name','',true,100,false,$name_replace_chars);

		//$name = $this->get_array_isset($product_data,'name','',true);

		$sku = $this->get_array_isset($product_data,'_sku','',true);
		// The cached QuickBooks items hold whatever the push sends as the SKU, so a store that
		// fills it from the MPN has to be looked up on the MPN too. Comparing the WooCommerce
		// SKU instead would both suppress real exports, when some other item happens to carry
		// that SKU, and miss the item it should have found. Every caller of this is a push.
		// Refs #464
		$sku = $this->get_wc_product_push_sku($wc_product_id,$sku);
		//$type = $this->get_array_isset($product_data,'type','',true);

		$is_variation = $this->get_array_isset($product_data,'is_variation',false,false);
		$item_id = 0;
		if($name!=''){
			if($item_id = $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_qbo_items','ID','name',$name)){
				$is_exists = true;
			}
		}

		//10-04-2017
		if(!$is_exists){
			if($sku!=''){
				if($item_id = $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_qbo_items','ID','sku',$sku)){
					$is_exists = true;
				}
			}
		}

		//map table
		$map_exists = false;
		if(!$is_exists){
			$map_tbl = ($is_variation)?'mw_wc_qbo_sync_variation_pairs':'mw_wc_qbo_sync_product_pairs';
			$w_p_f = ($is_variation)?'wc_variation_id':'wc_product_id';
			if($item_id = $this->get_field_by_val($wpdb->prefix.$map_tbl,'quickbook_product_id',$w_p_f,$wc_product_id)){
				$is_exists = true;
				$map_exists = true;
			}
		}

		//11-07-2017
		if($is_exists && $map_exists){
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				$ItemService = new QuickBooks_IPP_Service_Term();
				if($item_data = $ItemService->query($Context, $realm, "SELECT * FROM Item WHERE Id = '$item_id' AND Type IN ('Inventory','Service','NonInventory','Group') ")){
					$item_id = $this->qbo_clear_braces($item_data[0]->getId());
				}else{
					$is_exists = false;
				}
			}
		}

		if(!$is_exists && $realtime){
			$item_id = (int) $this->check_product_realtime($product_data);
			if($item_id){
				$is_exists = true;
			}
		}

		return ($return_id)?$item_id:$is_exists;
	}

	public function check_product_realtime($product_data,$get_obj=false){
		$name = $this->get_array_isset($product_data,'name','',true);
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$ItemService = new QuickBooks_IPP_Service_Term();
			if($item_data = $ItemService->query($Context, $realm, "SELECT * FROM Item WHERE Name = '$name' AND Type IN ('Inventory','Service','NonInventory','Group') ")){
				$item_id = $this->qbo_clear_braces($item_data[0]->getId());
				return ($get_obj)?$item_data[0]:$item_id;
			}
		}
		return false;
	}
	
	/**/
	public function check_quickbooks_po_get_obj($wc_inv_id,$wc_inv_num='',$get_only_id=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$DocNumber = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;
			
			/**/
			if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
				$DocNumber = $this->get_order_meta_hpos($wc_inv_id,'_mw_qbo_sync_ord_doc_no',true);
				$DocNumber = trim($DocNumber);
				if(empty($DocNumber)){
					return false;
				}
			}
			
			$PurchaseOrderService = new QuickBooks_IPP_Service_PurchaseOrder();
			$po_data = $PurchaseOrderService->query($Context, $realm, "SELECT * FROM PurchaseOrder WHERE DocNumber = '$DocNumber'");
			//$this->_p($po_data,true);
			if($po_data && !empty($po_data)){
				$po_data = $po_data[0];
				if($get_only_id){
					return $this->qbo_clear_braces($po_data->getId());
				}
				return $po_data;
			}
			return false;
		}
	}
	
	/**
	 * Get the QBO transaction Id stored on an order for the given sync type (issue #360).
	 *
	 * Prefers the dedicated '_mw_qbo_sync_qbo_inv_id' key (written immediately after a
	 * successful invoice add, see #359), then falls back to the Id inside the serialized
	 * '_mw_qbo_sync_ord_details' meta, pinned to the matching SyncAs so a numerically-equal
	 * Id from another transaction type can't match.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $sync_as  'Invoice', 'SalesReceipt' or 'Estimate'.
	 * @return string QBO transaction Id, or '' if none stored.
	 */
	/**
	 * Is $qbo_doc_id the QuickBooks document that was synced from $order_id?
	 *
	 * Used to bind a public PDF request to the order it claims to belong to, so that
	 * holding one order's link does not grant access to every document in the company
	 * file. Reads the locally stored sync metadata only - no QuickBooks API call.
	 *
	 * @param int    $order_id   WooCommerce order ID.
	 * @param string $qbo_doc_id QuickBooks document Id being requested.
	 * @param string $type       '', 'SalesReceipt' or 'CreditMemo'.
	 * @return bool
	 */
	public function order_owns_qbo_document($order_id,$qbo_doc_id,$type=''){
		$order_id   = (int) $order_id;
		# Cast the result: preg_replace() returns null on a PCRE failure, and null reaching
		# hash_equals() below is a TypeError - a 500 on a public endpoint where a 403 is meant.
		# Refs #419
		$qbo_doc_id = (string) preg_replace('/[^0-9]/','',(string) $qbo_doc_id);
		if(!$order_id || $qbo_doc_id===''){
			return false;
		}

		# Credit memos carry their own DocNumber, unrelated to the order number, and nothing
		# records one against the order locally, so there is no binding to check. Rejecting
		# is the fail-closed answer for this order-bound path and costs nothing in practice:
		# no link the plugin builds sends order_id together with type=CreditMemo. The order
		# screen's PDF button only ever emits SalesReceipt or no type, and the credit-memo
		# shortcode omits order_id entirely, so it takes the customer-account branch below,
		# which binds by CustomerRef instead. An earlier note here claimed callers fall back
		# to a capability check for these - they do not, and did not. Refs #419
		if($type === 'CreditMemo'){
			return false;
		}

		# Check the id recorded for the one entity this request will actually be served from.
		# get_customer_ref_from_invoice() and get_qb_customer_invoice_pdf() dispatch strictly on
		# $type, with '' meaning Invoice, so validating against any other entity's id authorises
		# a document the request never returns: an order synced as Invoice with QBO id 100 used
		# to approve ?id=100&type=SalesReceipt, and the sales receipt carrying id 100 is an
		# unrelated document raised for whoever it belongs to. The remote fallback below already
		# dispatches this way - this makes the local branch agree with it. Estimate leaves the
		# set for the same reason: the endpoint accepts no type=Estimate, so an Estimate id
		# could only ever have authorised a lookup against a different entity. Refs #419
		$sync_as   = ($type === 'SalesReceipt') ? 'SalesReceipt' : 'Invoice';
		$candidate = (string) preg_replace('/[^0-9]/','',(string) $this->get_synced_qbo_txn_id_for_order($order_id,$sync_as));
		if($candidate!=='' && hash_equals($candidate,$qbo_doc_id)){
			return true;
		}

		# Only AddInvoice records an id locally, and _mw_qbo_sync_ord_details is written
		# solely when "Use Next QuickBooks Order #" is on, so a Sales-Receipt order on a
		# store without that setting has no local id at all and the checks above cannot
		# match. Falling through to false there rejected the order screen's own PDF button
		# with a 403. Resolve it the way the order screen itself does - by DocNumber against
		# QuickBooks - so the binding holds for those orders too. Refs #419
		return $this->order_owns_qbo_document_remote($order_id,$qbo_doc_id,$type);
	}

	/**
	 * Make a value usable as a quoted QuickBooks query value, or reject it.
	 *
	 * Single quote and backslash are the two characters that would terminate or escape the
	 * quoted value, and this refuses outright rather than removing them. Removing them looked
	 * safer but silently changes what is searched for: a prefix of X\ on order 42 would have
	 * been looked up as X42, which can miss the order's real document and, worse, can collide
	 * with a different document that genuinely is numbered X42 - turning a rewrite into a false
	 * match. The order screen interpolates these raw, so its own lookup is already unreliable
	 * for such a prefix and there is no valid document here to reject. Everything else a
	 * DocNumber can legitimately carry, including / and #, is left intact. Refs #419.
	 *
	 * @since 3.0.4
	 * @param string $value Raw order number or configured prefix.
	 * @return string Cleaned value, empty when unusable so the caller refuses.
	 */
	private function clean_qbo_doc_number($value){
		$value = (string) $value;
		if(strpos($value,"'")!==false || strpos($value,'\\')!==false){
			return '';
		}
		$value = (string) preg_replace('/[[:cntrl:]]/','',$value);
		return trim($value);
	}

	/**
	 * Quoted DocNumber candidates this order's document could be filed under.
	 *
	 * Mirrors the lookup the order screen builds at class-myworks-wc-qbo-sync-admin.php (the
	 * $lookup_ids block before its get_push_invoice_map_data() call), so both resolve an order
	 * to the same document. These two constructions must be changed together: if they drift,
	 * the order screen renders a PDF link that this check then refuses. Refs #419.
	 *
	 * @since 3.0.4
	 * @param int $order_id WooCommerce order id.
	 * @return array Quoted candidates, empty when the order number is unusable.
	 */
	private function get_order_qbo_doc_numbers($order_id){
		$order_id = (int) $order_id;
		if(!$order_id){
			return array();
		}

		$doc_no = '';
		$is_qb_next_ord_num = false;
		if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
			$is_qb_next_ord_num = true;
			$doc_no = trim((string) $this->get_order_meta_hpos($order_id,'_mw_qbo_sync_ord_doc_no',true));
		}

		if(!$is_qb_next_ord_num){
			$wc_inv_no = $this->get_woo_ord_number_from_order($order_id);
			$doc_no = (!empty($wc_inv_no)) ? trim((string) $wc_inv_no) : (string) $order_id;
		}

		# These are interpolated into a QuickBooks query string, so strip only what could break
		# out of the surrounding single quotes. An earlier version whitelisted alphanumerics
		# here, which also removed / and #, and real formatted order numbers carry them -
		# Sequential Order Numbers Pro's _order_number_formatted produces values like
		# INV/2026/0042. That mangled the lookup into a miss and 403'd the PDF, which is the
		# very failure this fallback exists to prevent. The order screen passes these through
		# raw, so anything that resolves there resolves here. Refs #419
		$doc_no = $this->clean_qbo_doc_number($doc_no);
		if($doc_no===''){
			return array();
		}

		$lookup = array("'{$doc_no}'","'S-{$doc_no}'","'OS-{$doc_no}'");
		if(!$is_qb_next_ord_num){
			$order_prefix = $this->clean_qbo_doc_number((string) $this->get_option('mw_wc_qbo_sync_order_doc_num_prefix'));
			if($order_prefix!==''){
				$lookup[] = "'{$order_prefix}{$doc_no}'";
				$lookup[] = "'{$order_prefix}S-{$doc_no}'";
				$lookup[] = "'{$order_prefix}OS-{$doc_no}'";
			}
		}

		return $lookup;
	}

	/**
	 * Resolve ownership against QuickBooks when no local id was recorded for the order.
	 *
	 * @since 3.0.4
	 * @param int    $order_id   WooCommerce order id.
	 * @param string $qbo_doc_id Requested QuickBooks document id, digits only.
	 * @param string $type       'SalesReceipt', 'CreditMemo', or '' for Invoice.
	 * @return bool True when the document is the one this order synced to.
	 */
	private function order_owns_qbo_document_remote($order_id,$qbo_doc_id,$type=''){
		if(!$this->is_connected()){
			return false;
		}

		$lookup = $this->get_order_qbo_doc_numbers($order_id);
		if(empty($lookup)){
			return false;
		}

		# Query the same entity the PDF will actually be fetched from. This deliberately does
		# not go through get_push_invoice_map_data(): that picks its entity from the
		# store-wide "order as sales receipt"/"as estimate" options, whereas
		# get_customer_ref_from_invoice() and get_qb_customer_invoice_pdf() dispatch strictly
		# on the requested $type. On a store with the store-wide sales-receipt option on, an
		# order that resolves to Invoice per gateway produces a link with no type - binding
		# would then have validated a SalesReceipt while the PDF returned the Invoice holding
		# the same numeric id, which is a different document. Refs #419
		foreach($this->get_qbo_doc_ids_by_doc_numbers($lookup,$type) as $candidate){
			$candidate = (string) preg_replace('/[^0-9]/','',(string) $candidate);
			if($candidate!=='' && hash_equals($candidate,$qbo_doc_id)){
				return true;
			}
		}

		return false;
	}

	# Ids of the documents carrying any of these DocNumbers, for the one entity that $type
	# names - mirroring the SalesReceipt / CreditMemo / else-Invoice dispatch the PDF helpers
	# use, so authorisation and retrieval can never read different entities. Refs #419
	/**
	 * Ids of the documents carrying any of these DocNumbers, for the entity $type names.
	 *
	 * @since 3.0.4
	 * @param array  $lookup Quoted DocNumber candidates.
	 * @param string $type   'SalesReceipt', 'CreditMemo', or '' for Invoice.
	 * @return array Document ids, empty when disconnected or nothing matched.
	 */
	private function get_qbo_doc_ids_by_doc_numbers($lookup,$type=''){
		if(!$this->is_connected() || empty($lookup)){
			return array();
		}

		$Context = $this->Context;
		$realm   = $this->realm;
		$in      = implode(',',$lookup);
		$rows    = false;

		if($type === 'SalesReceipt'){
			$Service = new QuickBooks_IPP_Service_SalesReceipt();
			$rows = $Service->query($Context,$realm,"SELECT Id,DocNumber FROM SalesReceipt WHERE DocNumber IN({$in}) ");
		}elseif($type === 'CreditMemo'){
			# Not reachable today - order_owns_qbo_document() refuses CreditMemo before this
			# point - but kept aligned so the two dispatches cannot drift apart later.
			$Service = new QuickBooks_IPP_Service_CreditMemo();
			$rows = $Service->query($Context,$realm,"SELECT Id,DocNumber FROM CreditMemo WHERE DocNumber IN({$in}) ");
		}else{
			$Service = new QuickBooks_IPP_Service_Invoice();
			$rows = $Service->query($Context,$realm,"SELECT Id,DocNumber FROM Invoice WHERE DocNumber IN({$in}) ");
		}

		$ids = array();
		if($rows && is_array($rows)){
			foreach($rows as $row){
				$ids[] = $this->qbo_clear_braces($row->getId());
			}
		}

		return $ids;
	}

	private function get_synced_qbo_txn_id_for_order($order_id,$sync_as='Invoice'){
		if($sync_as=='Invoice'){
			$qbo_txn_id = trim((string) $this->get_order_meta_hpos($order_id,'_mw_qbo_sync_qbo_inv_id',true));
			if($qbo_txn_id!=='' && $qbo_txn_id!=='0'){
				return $qbo_txn_id;
			}
		}
		$ord_details = $this->get_order_meta_hpos($order_id,'_mw_qbo_sync_ord_details',true);
		if(is_array($ord_details) && isset($ord_details['Id'],$ord_details['SyncAs']) && $ord_details['SyncAs']==$sync_as){
			$qbo_txn_id = trim((string) $ord_details['Id']);
			if($qbo_txn_id!=='' && $qbo_txn_id!=='0'){
				return $qbo_txn_id;
			}
		}
		return '';
	}

	public function check_quickbooks_invoice_get_obj($wc_inv_id,$wc_inv_num='',$get_only_id=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$DocNumber = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;

			/**/
			$qbo_query = '';
			$order_prefix = trim($this->get_option('mw_wc_qbo_sync_order_doc_num_prefix'));
			if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
				$DocNumber = $this->get_order_meta_hpos($wc_inv_id,'_mw_qbo_sync_ord_doc_no',true);
				$DocNumber = trim($DocNumber);
				if(empty($DocNumber)){
					// The DocNumber meta is only written once an export fully completes. If a previous
					// attempt died mid-request the invoice may still exist in QBO, so fall back to the
					// stored QBO Id before treating the order as never synced (issue #360).
					$qbo_txn_id = preg_replace('/[^0-9]/','',$this->get_synced_qbo_txn_id_for_order($wc_inv_id,'Invoice'));
					if($qbo_txn_id===''){
						return false;
					}
					$qbo_query = "SELECT * FROM Invoice WHERE Id = '$qbo_txn_id'";
				}
			} elseif(!empty($order_prefix)){
				$DocNumber = $order_prefix . $DocNumber;
			}

			if(empty($qbo_query)){
				$qbo_query = "SELECT * FROM Invoice WHERE DocNumber = '$DocNumber'";
			}
			$invoiceService = new QuickBooks_IPP_Service_Invoice();
			$invoices_data = $invoiceService->query($Context, $realm, $qbo_query);
			//$this->_p($invoices_data,true);
			if($invoices_data && !empty($invoices_data)){
				$invoices_data = $invoices_data[0];
				if($get_only_id){
					return $this->qbo_clear_braces($invoices_data->getId());
				}
				return $invoices_data;
			}
			return false;
		}
	}

	public function check_quickbooks_salesreceipt_get_obj($wc_inv_id,$wc_inv_num='',$get_only_id=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$DocNumber = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;

			/**/
			$qbo_query = '';
			$order_prefix = trim($this->get_option('mw_wc_qbo_sync_order_doc_num_prefix'));
			if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
				$DocNumber = $this->get_order_meta_hpos($wc_inv_id,'_mw_qbo_sync_ord_doc_no',true);
				$DocNumber = trim($DocNumber);
				if(empty($DocNumber)){
					// The DocNumber meta is only written once an export fully completes. If a previous
					// attempt died mid-request the sales receipt may still exist in QBO, so fall back to
					// the stored QBO Id before treating the order as never synced (issue #360).
					$qbo_txn_id = preg_replace('/[^0-9]/','',$this->get_synced_qbo_txn_id_for_order($wc_inv_id,'SalesReceipt'));
					if($qbo_txn_id===''){
						return false;
					}
					$qbo_query = "SELECT * FROM SalesReceipt WHERE Id = '$qbo_txn_id'";
				}
			} elseif(!empty($order_prefix)){
				$DocNumber = $order_prefix . $DocNumber;
			}

			if(empty($qbo_query)){
				$qbo_query = "SELECT * FROM SalesReceipt WHERE DocNumber = '$DocNumber'";
			}
			$SalesReceiptService = new QuickBooks_IPP_Service_SalesReceipt();
			$salesreceipt_data = $SalesReceiptService->query($Context, $realm, $qbo_query);
			//$this->_p($salesreceipt_data,true);
			if($salesreceipt_data && !empty($salesreceipt_data)){
				$salesreceipt_data = $salesreceipt_data[0];
				if($get_only_id){
					return $this->qbo_clear_braces($salesreceipt_data->getId());
				}
				return $salesreceipt_data;
			}
			return false;
		}
	}
	
	public function check_quickbooks_estimate_get_obj($wc_inv_id,$wc_inv_num='',$get_only_id=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$DocNumber = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;

			/**/
			$qbo_query = '';
			$order_prefix = trim($this->get_option('mw_wc_qbo_sync_order_doc_num_prefix'));
			if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
				$DocNumber = $this->get_order_meta_hpos($wc_inv_id,'_mw_qbo_sync_ord_doc_no',true);
				$DocNumber = trim($DocNumber);
				if(empty($DocNumber)){
					// The DocNumber meta is only written once an export fully completes. If a previous
					// attempt died mid-request the estimate may still exist in QBO, so fall back to the
					// stored QBO Id before treating the order as never synced (issue #360).
					$qbo_txn_id = preg_replace('/[^0-9]/','',$this->get_synced_qbo_txn_id_for_order($wc_inv_id,'Estimate'));
					if($qbo_txn_id===''){
						return false;
					}
					$qbo_query = "SELECT * FROM Estimate WHERE Id = '$qbo_txn_id'";
				}
			} elseif(!empty($order_prefix)){
				$DocNumber = $order_prefix . $DocNumber;
			}

			if(empty($qbo_query)){
				$qbo_query = "SELECT * FROM Estimate WHERE DocNumber = '$DocNumber'";
			}
			$EstimateService = new QuickBooks_IPP_Service_Estimate();
			$estimate_data = $EstimateService->query($Context, $realm, $qbo_query);
			//$this->_p($estimate_data,true);
			if($estimate_data && !empty($estimate_data)){
				$estimate_data = $estimate_data[0];
				if($get_only_id){
					return $this->qbo_clear_braces($estimate_data->getId());
				}
				return $estimate_data;
			}
			return false;
		}
	}
	
	/**/
	public function get_qbo_product_PurchaseCost($qbo_product_id){
		if($this->is_connected() && $qbo_product_id){
			$Context = $this->Context;
			$realm = $this->realm;
			
			$ItemService = new QuickBooks_IPP_Service_Term();
			$items = $ItemService->query($Context, $realm, "SELECT PurchaseCost FROM Item WHERE Id='{$qbo_product_id}' ");
			if($items && !empty($items)){
				//$this->_p($items);
				$item = $items[0];
				if($item->countPurchaseCost()){
					return $item->getPurchaseCost();
				}
			}
		}		
	}
	
	public function if_sync_po($wc_inv_id,$wc_cus_id,$wc_inv_num){
		if($this->option_checked('mw_wc_qbo_sync_po_sync_after_ord_ed') && !empty($this->get_option('mw_wc_qbo_sync_po_sync_after_ord_qb_vendor')) && !empty($this->get_option('mw_wc_qbo_sync_po_sync_after_ord_pa_acc'))){
			return true;
		}
		return false;
	}
	
	public function if_sync_invoice($wc_inv_id,$wc_cus_id=0,$wc_inv_no=''){
		$ord_id_num = ($wc_inv_no!='')?$wc_inv_no:$wc_inv_id;
		if($wc_inv_id < (int) $this->get_option('mw_wc_qbo_sync_invoice_min_id')){
			$this->save_log('Export Order #'.$ord_id_num,'Order sync not allowed for ID less than #'.(int) $this->get_option('mw_wc_qbo_sync_invoice_min_id'),'Invoice',2);
			return false;
		}
		return true;
	}
	
	//19-06-2017 - Updated for HPOS compatibility
	public function get_wc_order_id_from_qbo_inv_sr_doc_no($qbo_inv_sr_doc_no = 0) {
		$qbo_inv_sr_doc_no = $this->sanitize($qbo_inv_sr_doc_no);
		$wc_inv_id = 0;
		
		if ($qbo_inv_sr_doc_no !== '') {
			if ($this->is_hpos_enabled()) {
				// HPOS-compatible implementation
				$wc_inv_id = $this->get_order_by_number_hpos($qbo_inv_sr_doc_no);
			} else {
				// Legacy implementation for backward compatibility
				$wc_inv_id = $this->get_order_by_number_legacy($qbo_inv_sr_doc_no);
			}
		}

		return $wc_inv_id;
	}

	/**
	 * Reverse lookup: find the WooCommerce order ID synced to a given QBO Invoice Id (issue #359).
	 *
	 * Matches on the QBO Invoice Id stored at sync time instead of the DocNumber, which can differ
	 * from the WC order number when "Use Next QuickBooks Order #" or a DocNumber prefix is enabled.
	 * Prefers the indexable '_mw_qbo_sync_qbo_inv_id' key, then falls back to the serialized
	 * '_mw_qbo_sync_ord_details' meta for orders synced before that key existed.
	 *
	 * Only the HPOS data store honours a caller's 'meta_query'. WC_Data_Store_WP::get_wp_query_args()
	 * drops that key for the legacy CPT store, so wc_get_orders() there ignored the filter entirely
	 * and 'limit' => 1 returned the newest order on the site for every invoice - a payment then landed
	 * on an unrelated order, or (since #373) was rejected with the real order never looked at. The
	 * legacy branch therefore queries postmeta directly. Refs #428.
	 *
	 * @param string|int $qbo_inv_id QuickBooks Invoice Id.
	 * @return int WooCommerce order ID, or 0 if none found.
	 */
	public function get_wc_order_id_from_qbo_invoice_id($qbo_inv_id = 0) {
		$qbo_inv_id = trim((string) $qbo_inv_id);
		if ($qbo_inv_id === '' || $qbo_inv_id === '0') {
			return 0;
		}

		// Backward-compatible path below matches the Id inside the serialized '_mw_qbo_sync_ord_details'
		// meta. Pin SyncAs="Invoice" (which is serialized immediately after Id) so a numerically-equal
		// SalesReceipt/Estimate Id can't be matched if the store switched sync modes.
		$serialized_fragment = '"Id";s:' . strlen($qbo_inv_id) . ':"' . $qbo_inv_id . '";s:6:"SyncAs";s:7:"Invoice";';

		if (!$this->is_hpos_enabled()) {
			return $this->get_wc_order_id_from_qbo_invoice_id_legacy($qbo_inv_id, $serialized_fragment);
		}

		// Fast path: dedicated, indexable meta key (orders synced after #359).
		$orders = wc_get_orders(array(
			'meta_query' => array(
				array(
					'key' => '_mw_qbo_sync_qbo_inv_id',
					'value' => $qbo_inv_id,
					'compare' => '=',
				),
			),
			'limit' => 1,
			'return' => 'ids',
		));
		if (!empty($orders)) {
			return (int) $orders[0];
		}

		$orders = wc_get_orders(array(
			'meta_query' => array(
				array(
					'key' => '_mw_qbo_sync_ord_details',
					'value' => $serialized_fragment,
					'compare' => 'LIKE',
				),
			),
			'limit' => 1,
			'return' => 'ids',
		));
		if (!empty($orders)) {
			return (int) $orders[0];
		}

		return 0;
	}

	/**
	 * Legacy (non-HPOS) half of get_wc_order_id_from_qbo_invoice_id() - postmeta lookup.
	 *
	 * @param string $qbo_inv_id          QuickBooks Invoice Id.
	 * @param string $serialized_fragment '_mw_qbo_sync_ord_details' fragment pinned to SyncAs="Invoice".
	 * @return int WooCommerce order ID, or 0 if none found.
	 */
	private function get_wc_order_id_from_qbo_invoice_id_legacy($qbo_inv_id, $serialized_fragment) {
		global $wpdb;

		$posts_table    = esc_sql($wpdb->posts);
		$postmeta_table = esc_sql($wpdb->postmeta);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
		$sql = $wpdb->prepare("SELECT p.ID FROM `{$postmeta_table}` pm INNER JOIN `{$posts_table}` p ON p.ID = pm.post_id WHERE pm.meta_key = '_mw_qbo_sync_qbo_inv_id' AND pm.meta_value = %s AND p.post_type = 'shop_order' ORDER BY p.ID DESC LIMIT 1", $qbo_inv_id);
		$order_id = $this->get_order_id_from_sql_result($sql);
		if ($order_id) {
			return $order_id;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names safely escaped with esc_sql() above
		$sql = $wpdb->prepare("SELECT p.ID FROM `{$postmeta_table}` pm INNER JOIN `{$posts_table}` p ON p.ID = pm.post_id WHERE pm.meta_key = '_mw_qbo_sync_ord_details' AND pm.meta_value LIKE %s AND p.post_type = 'shop_order' ORDER BY p.ID DESC LIMIT 1", '%' . $wpdb->esc_like($serialized_fragment) . '%');
		return $this->get_order_id_from_sql_result($sql);
	}

	/**
	 * Find the WooCommerce order a pulled QuickBooks payment belongs to.
	 *
	 * Runs every lookup that could resolve the invoice and verifies each candidate in turn,
	 * instead of stopping at whatever the first lookup returned. Before this, the DocNumber
	 * lookup only ran when the Invoice-Id lookup returned 0, so one wrong hit from the Id
	 * lookup ended the search and the real order was never examined. Refs #428.
	 *
	 * @param string|int $qbo_inv_id        QuickBooks Invoice Id.
	 * @param string     $qbo_inv_doc_no    Invoice DocNumber.
	 * @param float      $qbo_inv_total_amt Invoice TotalAmt.
	 * @param array      $rejections        Filled with one readable line per rejected candidate.
	 * @return int WooCommerce order ID, or 0 when nothing could be confirmed.
	 */
	private function resolve_pull_payment_order($qbo_inv_id,$qbo_inv_doc_no,$qbo_inv_total_amt,&$rejections = array()){
		$rejections     = array();
		$qbo_inv_id     = trim((string) $qbo_inv_id);
		$qbo_inv_doc_no = trim((string) $qbo_inv_doc_no);
		if($qbo_inv_id===''){
			return 0;
		}

		$candidates = array();
		$candidates[] = array('order_id'=>$this->get_wc_order_id_from_qbo_invoice_id($qbo_inv_id),'lookup'=>'QuickBooks Invoice Id');

		if($qbo_inv_doc_no!==''){
			$candidates[] = array('order_id'=>$this->get_wc_order_id_from_qbo_inv_sr_doc_no($qbo_inv_doc_no),'lookup'=>"DocNumber #{$qbo_inv_doc_no}");

			// The prefix is added on the way out (AddInvoice) and was never removed on the way
			// back, so a prefixed DocNumber can only resolve to its order once stripped. It is
			// suppressed under "Use Next QuickBooks Order #", where QuickBooks picks the number -
			// same condition the push side uses, so the two stay in step.
			$order_prefix = '';
			if(!($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed'))){
				$order_prefix = trim((string) $this->get_option('mw_wc_qbo_sync_order_doc_num_prefix'));
			}
			if($order_prefix!=='' && strpos($qbo_inv_doc_no,$order_prefix)===0){
				$stripped_doc_no = substr($qbo_inv_doc_no,strlen($order_prefix));
				if($stripped_doc_no!==''){
					$candidates[] = array('order_id'=>$this->get_wc_order_id_from_qbo_inv_sr_doc_no($stripped_doc_no),'lookup'=>"DocNumber #{$stripped_doc_no} (prefix \"{$order_prefix}\" removed)");
				}
			}
		}

		$checked = array();
		foreach($candidates as $candidate){
			$order_id = (int) $candidate['order_id'];
			if(!$order_id || isset($checked[$order_id])){
				continue;
			}
			$checked[$order_id] = true;

			$reason = '';
			if($this->verify_pull_payment_order_link($order_id,$qbo_inv_id,$qbo_inv_doc_no,$qbo_inv_total_amt,$reason)){
				return $order_id;
			}
			$rejections[] = "- WooCommerce order id {$order_id}, found by {$candidate['lookup']}: {$reason}";
		}

		return 0;
	}

	/**
	 * Is this WooCommerce order the one the given QuickBooks invoice was created from?
	 *
	 * A stored link is authoritative whenever the order carries one. Orders exported by 3.0.3
	 * and earlier on a store that is not using "Use Next QuickBooks Order #" carry neither
	 * '_mw_qbo_sync_qbo_inv_id' (written since #359) nor '_mw_qbo_sync_ord_details', so the #373
	 * guard could never confirm them and every payment against them was rejected. Those are
	 * matched on evidence instead: the DocNumber this plugin would have sent for the order has
	 * to equal the invoice DocNumber AND the totals have to agree. Either alone is too weak -
	 * an order id can coincide with an unrelated DocNumber (#373), and equal totals are common.
	 * The Id is then written to the order, so the store self-heals onto the exact path. Refs #428.
	 *
	 * @param int        $wc_order_id       WooCommerce order ID to check.
	 * @param string|int $qbo_inv_id        QuickBooks Invoice Id.
	 * @param string     $qbo_inv_doc_no    Invoice DocNumber.
	 * @param float      $qbo_inv_total_amt Invoice TotalAmt.
	 * @param string     $reason            Filled with why the order was turned down.
	 * @return bool
	 */
	private function verify_pull_payment_order_link($wc_order_id,$qbo_inv_id,$qbo_inv_doc_no,$qbo_inv_total_amt,&$reason = ''){
		$reason         = '';
		$wc_order_id    = (int) $wc_order_id;
		$qbo_inv_id     = trim((string) $qbo_inv_id);
		$qbo_inv_doc_no = trim((string) $qbo_inv_doc_no);
		if(!$wc_order_id || $qbo_inv_id===''){
			$reason = 'no order to check';
			return false;
		}

		$stored_inv_id = trim((string) $this->get_order_meta_hpos($wc_order_id,'_mw_qbo_sync_qbo_inv_id',true));
		if($stored_inv_id!=='' && $stored_inv_id!=='0'){
			if($stored_inv_id===$qbo_inv_id){
				return true;
			}
			$reason = "already linked to QuickBooks Invoice Id #{$stored_inv_id}";
			return false;
		}

		$ord_details = $this->get_order_meta_hpos($wc_order_id,'_mw_qbo_sync_ord_details',true);
		if(is_array($ord_details) && isset($ord_details['Id'])){
			$stored_txn_id = trim((string) $ord_details['Id']);
			if($stored_txn_id!=='' && $stored_txn_id!=='0'){
				$stored_sync_as = (isset($ord_details['SyncAs']) && trim((string) $ord_details['SyncAs'])!=='')?trim((string) $ord_details['SyncAs']):'Invoice';
				if($stored_sync_as!=='Invoice'){
					$reason = "linked to QuickBooks {$stored_sync_as} Id #{$stored_txn_id}, not to an invoice";
					return false;
				}
				if($stored_txn_id===$qbo_inv_id){
					$this->store_pull_payment_qbo_invoice_id($wc_order_id,$qbo_inv_id);
					return true;
				}
				$reason = "already linked to QuickBooks Invoice Id #{$stored_txn_id}";
				return false;
			}
		}

		$expected_doc_no = $this->get_expected_qbo_doc_number_for_order($wc_order_id);
		if($qbo_inv_doc_no==='' || $expected_doc_no===''){
			$reason = 'no QuickBooks Invoice Id stored on the order, and no DocNumber to match it on';
			return false;
		}
		if($expected_doc_no!==$qbo_inv_doc_no){
			$reason = "no QuickBooks Invoice Id stored on the order, and it would have been sent as DocNumber #{$expected_doc_no}, not #{$qbo_inv_doc_no}";
			return false;
		}

		$order = wc_get_order($wc_order_id);
		if(!is_object($order)){
			$reason = 'order could not be loaded';
			return false;
		}

		// Compared in whole cents. abs($a - $b) > 0.01 does not hold at its own boundary: a
		// genuine one-cent gap evaluates to 0.010000000000005 in binary floating point, so the
		// documented "within 0.01" tolerance rejected the very case it was written to allow.
		// Refs #428
		$order_total   = (float) $order->get_total();
		$order_cents   = (int) round($order_total * 100);
		$invoice_cents = (int) round(((float) $qbo_inv_total_amt) * 100);
		if(abs($order_cents - $invoice_cents) > 1){
			$reason = "no QuickBooks Invoice Id stored on the order, and its total (".wc_format_decimal($order_total,2).") does not match the invoice total (".wc_format_decimal((float) $qbo_inv_total_amt,2).")";
			return false;
		}

		$this->store_pull_payment_qbo_invoice_id($wc_order_id,$qbo_inv_id);
		return true;
	}

	/**
	 * The DocNumber this plugin would send to QuickBooks for an order.
	 *
	 * Mirrors AddInvoice's construction - order number (or id) with the configured prefix, unless
	 * "Use Next QuickBooks Order #" is on and the company allows no custom transaction numbers,
	 * in which case QuickBooks chose the number and only the stored meta knows it. Refs #428.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return string DocNumber, or '' when it cannot be determined.
	 */
	private function get_expected_qbo_doc_number_for_order($order_id){
		$order_id = (int) $order_id;
		if(!$order_id){
			return '';
		}

		if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
			return trim((string) $this->get_order_meta_hpos($order_id,'_mw_qbo_sync_ord_doc_no',true));
		}

		$wc_inv_no = $this->get_woo_ord_number_from_order($order_id);
		$doc_no    = (!empty($wc_inv_no)) ? trim((string) $wc_inv_no) : (string) $order_id;
		if($doc_no===''){
			return '';
		}

		$order_prefix = trim((string) $this->get_option('mw_wc_qbo_sync_order_doc_num_prefix'));
		if($order_prefix!==''){
			$doc_no = $order_prefix . $doc_no;
		}

		return $doc_no;
	}

	/**
	 * Record the QBO Invoice Id on an order so the next payment pull matches it exactly.
	 *
	 * Backfills the key AddInvoice has written since #359 onto orders exported before it existed,
	 * so a store only pays the DocNumber-plus-total evidence check once per order. Refs #428.
	 *
	 * @param int        $wc_order_id WooCommerce order ID.
	 * @param string|int $qbo_inv_id  QuickBooks Invoice Id.
	 * @return void
	 */
	private function store_pull_payment_qbo_invoice_id($wc_order_id,$qbo_inv_id){
		$wc_order_id = (int) $wc_order_id;
		$qbo_inv_id  = trim((string) $qbo_inv_id);
		if(!$wc_order_id || $qbo_inv_id==='' || $qbo_inv_id==='0'){
			return;
		}

		if($this->is_hpos_enabled()){
			$order = wc_get_order($wc_order_id);
			if(is_object($order)){
				$order->update_meta_data('_mw_qbo_sync_qbo_inv_id',$qbo_inv_id);
				$order->save();
			}
			return;
		}

		update_post_meta($wc_order_id,'_mw_qbo_sync_qbo_inv_id',$qbo_inv_id);
	}

	public function Qbo_Pull_Payment($payment_info){
		if($this->option_checked('mw_wc_qbo_sync_order_as_sales_receipt')){
			return false;
		}
		$qbo_payment_id = (int) $this->get_array_isset($payment_info,'qbo_payment_id',0);
		$manual = $this->get_array_isset($payment_info,'manual',false);

		$webhook_log_txt = '';
		$webhook = $this->get_array_isset($payment_info,'webhook',false);
		if($webhook){
			$webhook_log_txt = 'Webhook ';
			//$manual = true;
		}

		global $wpdb;
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$PaymentService = new QuickBooks_IPP_Service_Payment();
			$sql = "SELECT * FROM Payment WHERE Id = '$qbo_payment_id' ";
			$items = $PaymentService->query($Context, $realm, $sql);
			//$this->_p($items);return;
			if(!$items || empty($items)){
				$this->save_log($webhook_log_txt.'Import Payment Error #'.$qbo_payment_id,'Invalid QuickBooks Payment.','Payment',0);
				return false;
			}

			$payment = $items[0];
			//$this->_p($payment);die;
			
			$CustomerRef = $payment->getCustomerRef();
			$TotalAmt = $payment->getTotalAmt();

			$TxnDate = $payment->getTxnDate();
			
			/*Changes for Multiple Support*/			
			$pmnt_line_count = $payment->countLine();
			//$this->_p($pmnt_line_count);
			if($pmnt_line_count){
				for($i=0;$i<$pmnt_line_count;$i++){
					$qbo_inv_id = 0;
					$wc_inv_id = 0;
					
					if($payment->getLine($i)->countLinkedTxn()){
						if($payment->getLine($i)->getLinkedTxn()->getTxnType()=='Invoice'){
							$qbo_inv_id = $this->qbo_clear_braces($payment->getLine($i)->getLinkedTxn()->getTxnId());
						}
					}
					
					$qbo_inv_doc_no = '';
					$qbo_inv_balance = 0;
					$qbo_inv_total_amt = 0;
					$_pp_rejections = array();
					//$this->_p($qbo_inv_id,true);
					
					if($qbo_inv_id){
						$invoiceService = new QuickBooks_IPP_Service_Invoice();
						$invoices_data = $invoiceService->query($Context, $realm, "SELECT * FROM Invoice WHERE Id = '$qbo_inv_id'");
						//$this->_p($invoices_data);
						if($invoices_data && !empty($invoices_data)){
							$qbo_inv_doc_no = $invoices_data[0]->getDocNumber();
							$qbo_inv_balance = $invoices_data[0]->getBalance();
							$qbo_inv_total_amt = $invoices_data[0]->getTotalAmt();
							//$this->_p($qbo_inv_doc_no);
							// Try every lookup that could resolve this invoice, in order of how much
							// the match is trusted, and verify each candidate before acting on it. The
							// verification (#373) stays, but a rejected candidate no longer ends the
							// search: it used to, because the DocNumber lookup only ran when the Id
							// lookup returned 0, so one wrong hit from the Id lookup hid the real
							// order. Refs #428.
							$wc_inv_id = $this->resolve_pull_payment_order($qbo_inv_id,$qbo_inv_doc_no,$qbo_inv_total_amt,$_pp_rejections);
						}
					}
					
					if($wc_inv_id){
						$order = $this->is_hpos_enabled() ? wc_get_order($wc_inv_id) : get_post($wc_inv_id);
						$invoice_data = $this->get_wc_order_details_from_order($wc_inv_id,$order);
						if(is_object($order) && !empty($order)){
							$order_status = $this->get_hpos_order_status($order);
							
							$op_invalid_status_static = array('auto-draft','draft','trash');
							$prevent_statues = $this->get_option('mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses');
							if($prevent_statues!=''){
								$prevent_statues = explode(',',$prevent_statues);
							}

							$is_valid_payment_pull = true;
							$payment_post_status = $this->get_option('mw_wc_qbo_sync_pmnt_pull_order_status');
							$payment_post_status = trim($payment_post_status);
							if($payment_post_status==''){
								$payment_post_status = 'wc-completed';
							}

							if(is_array($prevent_statues) && in_array($order_status,$prevent_statues)){
								$is_valid_payment_pull = false;
							}

							if(in_array($order_status,$op_invalid_status_static)){
								$is_valid_payment_pull = false;
							}

							if($order_status==$payment_post_status){
								$is_valid_payment_pull = false;
							}
							
							/**/
							$is_pp_change_order_status = false;
							
							/*
							$_order_total = $this->get_array_isset($invoice_data,'_order_total',0);
							if(floatval($_order_total) == floatval($TotalAmt)){
								$is_pp_change_order_status = true;
							}
							*/
							
							/*
							if(floatval($qbo_inv_total_amt) == floatval($TotalAmt)){
								$is_pp_change_order_status = true;
							}
							*/
							
							if($qbo_inv_balance == 0){
								$is_pp_change_order_status = true;
							}
							
							//$this->_p($payment);die;
							
							if($order_status!='' && $payment_post_status!='' && $is_valid_payment_pull && $is_pp_change_order_status){
								$post_data = array();
								$post_data['ID'] = $wc_inv_id;
								//
								if($is_pp_change_order_status){
									$post_data['post_status'] = $payment_post_status;
								}
								
								$post_data['wp_error'] = true;

								$post_meta_arr = array();

								$log_title = '';
								$log_details = '';
								$log_status = 0;

								$is_wp_error = false;
								$wp_err_txt = '';

								#$return = $this->save_wp_post('shop_order',$post_data,$post_meta_arr);
								
								/*
								if ( is_wp_error( $return ) ) {
									$is_wp_error = true;
									$wp_err_txt.= (string) $return->get_error_message();
									$wp_err_txt.= (string) $return->get_error_data();
								}
								*/
								
								# New Changes
								$wp_err_txt = 'Order Status Update Error';
								$return = 0;
								
								if($is_pp_change_order_status){
									$order = new WC_Order($wc_inv_id);
									$r = $order->update_status( $payment_post_status );

									if($r){
										$return = $wc_inv_id;
									}else{
										$is_wp_error = true;
									}
								}else{
									$is_wp_error = true;
								}								
								
								if(!$is_wp_error && (int) $return){
									$post_id = (int) $return;

									/*Order Note*/
									$order_statuses = wc_get_order_statuses();
									$old_status =(is_array($order_statuses) && isset($order_statuses[$order_status]))?$order_statuses[$order_status]:$order_status;
									$new_status =(is_array($order_statuses) && isset($order_statuses[$payment_post_status]))?$order_statuses[$payment_post_status]:$payment_post_status;
									$order = new WC_Order( $post_id );
									$order_note = sprintf( __('Order status changed from %s to %s','mw_wc_qbo_sync'), $old_status, $new_status );
									$order_note.=PHP_EOL;
									$order_note.='Payment Pull - MyWorks WooCommerce Sync for QuickBooks Online';

									$wc_order_num = $order->get_order_number();
									$log_title.=$webhook_log_txt."Import Payment #$qbo_payment_id\n";
									$log_details.="Payment #$qbo_payment_id has been imported, WooCommerce Order #{$wc_order_num}";

									$log_status = 1;
									$this->save_log($log_title,$log_details,'Payment',$log_status,true,'Add');
									$this->save_payment_id_map($post_id,$qbo_payment_id,1);

									$order->add_order_note($order_note);
									
									//return $post_id;
								}else{
									$log_title.=$webhook_log_txt."Import Payment Error #$qbo_payment_id\n";
									$log_details = "WooCommerce Order #{$qbo_inv_doc_no} [wc_id:{$wc_inv_id}]\n";
									if(isset($post_data['wp_error'])){
										$log_details.="Error:$wp_err_txt";
									}else{
										$log_details.="Error:Wordpress save post error";
									}
									$this->save_log($log_title,$log_details,'Payment',$log_status,true,'Add');
									//return false;
								}
							}
						}
					}elseif($qbo_inv_id){
						// No WC order matched this QBO invoice — log instead of failing silently (issue #359).
						// Name the orders that were found and why each was turned down, so "No matching
						// WooCommerce order" against an order that plainly exists is diagnosable from the
						// sync log alone rather than from a database session. Refs #428.
						$_pp_log_details = "No matching WooCommerce order for QuickBooks Invoice Id #{$qbo_inv_id}".($qbo_inv_doc_no!==''?" / DocNumber #{$qbo_inv_doc_no}":'');
						if(!empty($_pp_rejections)){
							$_pp_log_details.= PHP_EOL.'Checked:'.PHP_EOL.implode(PHP_EOL,$_pp_rejections);
						}
						$this->save_log($webhook_log_txt."Import Payment #$qbo_payment_id",$_pp_log_details,'Payment',0);
						unset($_pp_log_details);
					}
				}
			}

		}
	}

	//02-05-2017
	public function Qbo_Pull_Category($category_info){
		if(!$this->get_qbo_company_info('is_category_enabled')){
			return false;
		}

		$qbo_category_id = (int) $this->get_array_isset($category_info,'qbo_category_id',0);
		$manual = $this->get_array_isset($category_info,'manual',false);

		$webhook_log_txt = '';
		$webhook = $this->get_array_isset($category_info,'webhook',false);
		if($webhook){
			$webhook_log_txt = 'Webhook ';
			//$manual = true;
		}

		global $wpdb;
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Item();
			$sql = "SELECT * FROM Item WHERE Type = 'Category' AND Id = '$qbo_category_id' ";
			$items = $ItemService->query($Context, $realm, $sql);
			if(!$items || empty($items)){
				$this->save_log($webhook_log_txt.'Import Category Error','Invalid QuickBooks Category.','Category',0);
				return false;
			}

			$item = $items[0];
			$cat_name = $item->getName();
			//$cat_name = $this->sanitize($cat_name);

			//$name_replace_chars = array(':');
			//$cat_name = $this->get_array_isset(array('cat_name'=>$cat_name),'cat_name','',true,100,false,$name_replace_chars);

			$cat_name = esc_sql($cat_name);
			$cat_name = htmlspecialchars($cat_name);


			$wc_cat_check_sql = "SELECT t.term_id AS id, t.name FROM {$wpdb->terms} t LEFT JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_cat' AND (t.name = %s OR REPLACE(t.name,':','') = %s) LIMIT 0,1";
			$wc_cat_check_sql = $wpdb->prepare($wc_cat_check_sql,$cat_name,$cat_name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wc_cat_check_sql was prepared above using $wpdb->prepare()
			$wc_cat_check_data = $this->get_row($wc_cat_check_sql);


			//$wc_cat_check_data = term_exists( $cat_name, 'product_cat' );

			//08-05-2017
			$up_term_id = 0;

			if(is_array($wc_cat_check_data) && !empty($wc_cat_check_data)){
				$up_term_id = $wc_cat_check_data['id'];
				if($manual){
					//$this->save_log($webhook_log_txt.'Import Category Error','WooCommerce category already exists with same name.','Category',0);
				}
				//return false;
			}

			$up_term_id = (int) $up_term_id;

			//15-06-2017
			if($up_term_id && $manual){
				$this->set_session_val('sync_window_pull_manual_update',true);
			}

			$wc_parent_cat_id = 0;
			if($item->countSubItem() && $item->getSubItem()=='true'){
				$ParentRef = $item->getParentRef();
				$ParentRef = $this->qbo_clear_braces($ParentRef);

				/*
				$sql_p = "SELECT Name FROM Item WHERE Type = 'Category' AND Id = '$ParentRef' ";
				$items_p = $ItemService->query($Context, $realm, $sql_p);
				if($items_p && !empty($items_p)){
					$items_p = $items_p[0];
					$ParentRef_name = $items_p->getName();
				}
				*/

				$ParentRef_name = $item->getParentRef_name();
				if(strpos( $ParentRef_name, ':' ) !== false){
					$ParentRef_name_arr = explode(':',$ParentRef_name);
					if(is_array($ParentRef_name_arr) && !empty($ParentRef_name_arr)){
						$ParentRef_name = end($ParentRef_name_arr);
					}
				}

				//$ParentRef_name = $this->get_array_isset(array('ParentRef_name'=>$ParentRef_name),'ParentRef_name','',true,100,false,$name_replace_chars);
				$ParentRef_name = esc_sql($ParentRef_name);

				$Level = $item->getLevel();


				$wc_cat_check_sql = "SELECT t.term_id AS id, t.name FROM {$wpdb->terms} t LEFT JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_cat' AND (t.name = %s OR REPLACE(t.name,':','') = %s) LIMIT 0,1";
				$wc_cat_check_sql = $wpdb->prepare($wc_cat_check_sql,$ParentRef_name,$ParentRef_name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wc_cat_check_sql was prepared above using $wpdb->prepare()
				$wc_cat_check_data = $this->get_row($wc_cat_check_sql);

				//$wc_cat_check_data = term_exists( $ParentRef_name, 'product_cat' );
				if(is_array($wc_cat_check_data) && !empty($wc_cat_check_data)){
					$wc_parent_cat_id = $wc_cat_check_data['id'];
					//$wc_parent_cat_id = $wc_cat_check_data['term_id'];
				}else{
					if($up_term_id){
						$this->save_log($webhook_log_txt.'Import Update Category Error','Parent category '.$ParentRef_name.' (#'.$ParentRef.') not found in WooCommerce.','Category',0);
					}else{
						$this->save_log($webhook_log_txt.'Import Category Error','Parent category '.$ParentRef_name.' (#'.$ParentRef.') not found in WooCommerce.','Category',0);
					}

					return false;
				}
			}
			$wc_term_arg = array();
			$wc_term_arg['description'] = '';
			if($wc_parent_cat_id){
				$wc_term_arg['parent'] = (int) $wc_parent_cat_id;
			}

			//$this->_p($up_term_id);die;
			if($up_term_id){
				$term_insert_data = wp_update_term(
				  $up_term_id, // the term
				  'product_cat', // the taxonomy
				  $wc_term_arg
				);
			}else{
				$term_insert_data = wp_insert_term(
				  $cat_name, // the term
				  'product_cat', // the taxonomy
				  $wc_term_arg
				);
			}



			$log_title = '';
			$log_details = '';
			$log_status = 0;
			
			$l_av = 'Add';

			if(is_array($term_insert_data) && !empty($term_insert_data) && isset($term_insert_data['term_id']) && (int) $term_insert_data['term_id']){
				$wc_cat_id = $term_insert_data['term_id'];

				if($up_term_id){
					$log_title.=$webhook_log_txt."Import Update Category #$qbo_category_id\n";
					$log_details.="Category #$qbo_category_id has been updated, WooCommerce Product Category ID is #$wc_cat_id";
					$l_av = 'Update';
				}else{
					$log_title.=$webhook_log_txt."Import Category #$qbo_category_id\n";
					$log_details.="Category #$qbo_category_id has been imported, WooCommerce Product Category ID is #$wc_cat_id";
				}


				$log_status = 1;
				$this->save_log($log_title,$log_details,'Category',$log_status,true,$l_av);
				return $wc_cat_id;
			}else{
				if($up_term_id){
					$log_title.=$webhook_log_txt."Import Update Category Error #$qbo_category_id\n";
					$l_av = 'Update';
				}else{
					$log_title.=$webhook_log_txt."Import Category Error #$qbo_category_id\n";
				}

				$log_details.="Error:Wordpress save term error";
				$this->save_log($log_title,$log_details,'Category',$log_status,true,$l_av);
				return false;
			}
		}
	}

	private function updateProductPurchaseCost($product_info, $Item, $wc_product_id, $qbo_product_id, $is_variation, $name, $sku, $type) {
		$new_cost = $this->extractPurchaseCost($Item);
		$current_cogs = (float) get_post_meta($wc_product_id, '_cogs_total_value', true);
		
		if ($new_cost === $current_cogs) {
			return $wc_product_id;
		}

		$product_info = $this->getProductInfo($wc_product_id);
		$success = update_post_meta($wc_product_id, '_cogs_total_value', $new_cost);
		
		if (!$success) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
			error_log("Failed to update cost for product ID: {$wc_product_id}");
			return $wc_product_id;
		}

		$this->logCostUpdate($wc_product_id, $qbo_product_id, $current_cogs, $new_cost, $is_variation, $product_info);
		$this->saveProductMapping($wc_product_id, $qbo_product_id, $name, $sku, $type, $is_variation);
		
		return $wc_product_id;
	}

	private function extractPurchaseCost($Item) {
		if (!$Item || !$Item->countPurchaseCost()) {
			return 0.0;
		}
		
		$cost = $Item->getPurchaseCost();
		return is_numeric($cost) ? (float) $cost : 0.0;
	}

	private function getProductInfo($wc_product_id) {
		global $wpdb;
		
		$product_name = $this->get_field_by_val($wpdb->posts, 'post_title', 'ID', (int) $wc_product_id);
		$product_sku = get_post_meta($wc_product_id, '_sku', true);
		
		return [
			'name' => $product_name ?: '',
			'sku' => $product_sku ?: ''
		];
	}

	/**
	 * Read a WooCommerce product's manufacturer part number.
	 *
	 * WooCommerce 11.4 promoted _mpn to an internal product property reached through
	 * get_mpn()/set_mpn(). Reading it with get_meta() still returns the value there but
	 * raises a doing_it_wrong notice, so prefer the getter and fall back to the meta key
	 * only on older WooCommerce, which has no getter. Refs #464
	 *
	 * @param int $wc_product_id WooCommerce product or variation id.
	 * @return string The MPN, or '' when the product has none.
	 */
	public function get_wc_product_mpn($wc_product_id){
		$wc_product_id = (int) $wc_product_id;
		if($wc_product_id <= 0 || !function_exists('wc_get_product')){
			return '';
		}

		$product = wc_get_product($wc_product_id);
		if(!is_object($product)){
			return '';
		}

		if(method_exists($product,'get_mpn')){
			return (string) $product->get_mpn();
		}

		return (string) $product->get_meta('_mpn');
	}

	/**
	 * Write a WooCommerce product or variation MPN.
	 *
	 * Through the CRUD API, not update_post_meta(). WooCommerce 11.4 made _mpn an internal
	 * product property, and its own documentation says a direct meta write bypasses the
	 * product save logic and the lookup-table updates; reading or writing it with
	 * get_meta()/update_meta_data() on 11.4 also raises doing_it_wrong. Going through the
	 * setter leaves all of that to WooCommerce, and because CRUD persists only changed
	 * properties the save writes the MPN and nothing else.
	 *
	 * The caches are cleared first: the caller has just written this product's meta rows
	 * directly through save_wp_post(), so a product object built from a stale cache here
	 * would carry pre-write values and save() would put them back. Mirrors the
	 * method_exists() pattern in get_wc_product_mpn() for versions before 11.4. Refs #464
	 *
	 * @param int    $wc_product_id WooCommerce product or variation id.
	 * @param string $mpn           Value to store.
	 * @return bool True when the product was loaded and saved.
	 */
	public function set_wc_product_mpn($wc_product_id,$mpn){
		$wc_product_id = (int) $wc_product_id;
		if($wc_product_id <= 0 || !function_exists('wc_get_product')){
			return false;
		}

		clean_post_cache($wc_product_id);
		if(function_exists('wc_delete_product_transients')){
			wc_delete_product_transients($wc_product_id);
		}

		$product = wc_get_product($wc_product_id);
		if(!is_object($product)){
			return false;
		}

		// QuickBooks only ever holds the normalised form of an MPN - trimmed and cut to the
		// 100 characters it stores - so a WooCommerce value that the push would turn into what
		// QuickBooks sent back is not a change, it is the same part number seen through that
		// limit. Writing it back would shorten a longer MPN on every pull of a product nobody
		// had edited, and the merchant would never be told. Skipping also spares the save, the
		// hooks it fires and the deferred parent sync whenever a pull brings nothing new. A
		// genuine edit on the QuickBooks side is not equal to what the push would send and
		// still lands.
		//
		// The comparison normalises one side only. Normalising the incoming value too would
		// cut a 101-character MPN at a space and then trim that space away, so the two sides
		// would differ by one character and the full WooCommerce value would be overwritten by
		// the short one - the very loss this guard exists to prevent. What QuickBooks holds is
		// the thing to compare against, exactly as it holds it - trimmed only, never cut, so an
		// item pushed before the normaliser dropped a trailing space still compares equal.
		// Refs #464
		$mw_qbo_sync_current_mpn = method_exists($product,'get_mpn')?(string) $product->get_mpn():(string) $product->get_meta('_mpn');
		if($mw_qbo_sync_current_mpn !== '' && $this->normalise_mpn_for_qbo($mw_qbo_sync_current_mpn) === trim((string) $mpn)){
			return true;
		}

		if(method_exists($product,'set_mpn')){
			$product->set_mpn((string) $mpn);
		}else{
			$product->update_meta_data('_mpn',(string) $mpn);
		}

		// $product->save() fires woocommerce_update_product, which the plugin hooks to push the
		// product straight back to QuickBooks. That would re-export the item we are importing,
		// and save_item_map() has not run yet, so the push would find no mapping and could
		// create a duplicate QuickBooks item.
		//
		// A variation needs more than the flag. Its save queues the variable parent through
		// maybe_defer_product_sync(), and WooCommerce syncs that parent on 'shutdown', saving
		// it again once the flag has been cleared. The parent id is remembered so the hooks
		// can refuse it too.
		$mw_qbo_sync_parent_id = method_exists($product,'get_parent_id')?(int) $product->get_parent_id():0;
		if($mw_qbo_sync_parent_id && !in_array($mw_qbo_sync_parent_id,self::$mw_qbo_sync_pull_deferred_parents,true)){
			self::$mw_qbo_sync_pull_deferred_parents[] = $mw_qbo_sync_parent_id;
		}

		// The flag is cleared in finally, and a save that throws returns false rather than
		// unwinding the pull: the product and its other fields are already written, and
		// letting it escape would skip save_item_map() and leave an unmapped product that the
		// next pull would duplicate - or refuse to import at all, having matched the orphan.
		// Throwable, not Exception: a hook of someone else's running inside save() can raise
		// an Error just as easily as a WC_Data_Exception, and the orphan costs the same either
		// way. The failure is logged, so a fatal is reported rather than swallowed.
		self::$mw_qbo_sync_pull_writing_product = true;
		try{
			$product->save();
		}catch(Throwable $e){
			// esc_html() for the same reason as the ambiguity message below: the Log page prints
			// what it is given as HTML, and an exception raised deep in a save can be carrying
			// text that came from QuickBooks in the first place.
			$this->save_log('Import Product Error #'.$wc_product_id,'WooCommerce could not save the MPN: '.esc_html($e->getMessage()),'Product',0);

			return false;
		}finally{
			self::$mw_qbo_sync_pull_writing_product = false;
		}

		return true;
	}

	/**
	 * The WooCommerce value that belongs in the QuickBooks item's SKU field.
	 *
	 * QuickBooks Online has no manufacturer part number field of its own - it accepts
	 * ManPartNum and discards it - so a merchant who works in MPNs has to put the MPN
	 * in the QuickBooks SKU field instead. Settings > Product lets them choose which
	 * WooCommerce field feeds it. Anything other than an explicit '_mpn' means the SKU,
	 * so a store that has never saved the setting keeps the behaviour it already had.
	 *
	 * The chosen field is used as it stands. An empty MPN sends an empty SKU rather than
	 * falling back to the WooCommerce SKU, because a silent fallback would put two
	 * different kinds of value in one QuickBooks field and make matching unreliable -
	 * and that is already what an empty SKU does today. Refs #464
	 *
	 * @param int    $wc_product_id WooCommerce product or variation id.
	 * @param string $sku           The WooCommerce SKU already read by the caller.
	 * @return string Value for setSku(), capped at the 100 characters QuickBooks allows.
	 */
	public function get_wc_product_push_sku($wc_product_id,$sku){
		if(!$this->push_sku_source_is_mpn()){
			return $sku;
		}

		return $this->normalise_mpn_for_qbo($this->get_wc_product_mpn($wc_product_id));
	}

	/**
	 * An MPN as QuickBooks will hold it once pushed into the item's SKU field.
	 *
	 * Shared so that matching compares what was actually stored. Automap reading the full
	 * WooCommerce value while QuickBooks holds a cut one means a long part number can never
	 * re-match, and a replacement automap run clears pairs before rebuilding them - so it
	 * would drop a working pair and fail to recreate it.
	 *
	 * mb_substr, not substr: the QuickBooks limit is 100 characters, and cutting an accented
	 * part number at 100 bytes can split one in half. WordPress polyfills mb_substr in
	 * wp-includes/compat.php, so it is always available. Refs #464
	 *
	 * Trimmed again after the cut: a cut can end on a space, and QuickBooks does not hand that
	 * space back, so every comparison against what it returns would otherwise miss.
	 *
	 * @param string $mpn Raw WooCommerce MPN.
	 * @return string Trimmed and cut to 100 characters, or '' when there is none.
	 */
	public function normalise_mpn_for_qbo($mpn){
		$mpn = trim((string) $mpn);

		return ($mpn === '')?'':trim(mb_substr($mpn,0,100,'UTF-8'));
	}

	/**
	 * Upper-case an MPN for a case-insensitive comparison. mbstring is not required by the
	 * plugin and WordPress does not polyfill mb_strtoupper(), so without it only ASCII letters
	 * are folded. Refs #464
	 *
	 * @param string $mpn
	 * @return string
	 */
	private function mpn_upper($mpn){
		$mpn = (string) $mpn;
		return (function_exists('mb_strtoupper'))?mb_strtoupper($mpn,'UTF-8'):strtoupper($mpn);
	}

	/**
	 * Is the WooCommerce MPN, rather than the SKU, the counterpart of the QuickBooks item SKU?
	 *
	 * One setting answers this for both directions: the push fills the QuickBooks SKU from the
	 * chosen field, the pull writes the QuickBooks SKU back into it, and matching in either
	 * direction compares on it. Anything other than an explicit '_mpn' means the SKU, so a
	 * store that has never saved the setting keeps the behaviour it already had. Refs #464
	 *
	 * @return bool
	 */
	public function push_sku_source_is_mpn(){
		return ($this->get_option('mw_wc_qbo_sync_product_push_qsku_field') == '_mpn');
	}

	private function logCostUpdate($wc_product_id, $qbo_product_id, $old_cost, $new_cost, $is_variation, $product_info) {
		$product_type = $is_variation ? 'Variation' : 'Product';
		$log_title = "Import Product Cost #{$qbo_product_id}";
		$log_details = sprintf(
			"WooCommerce %s #%d cost updated from %s to %s\nName: %s\nSKU: %s",
			$product_type,
			$wc_product_id,
			$old_cost,
			$new_cost,
			$product_info['name'],
			$product_info['sku']
		);
		
		$this->save_log($log_title, $log_details, 'Product', 1, true, 'Update');
	}

	private function saveProductMapping($wc_product_id, $qbo_product_id, $name, $sku, $type, $is_variation) {
		$this->save_qbo_item_local($qbo_product_id, $name, $sku, $type);
		$this->save_item_map($wc_product_id, $qbo_product_id, true, $is_variation);
	}
	
	//
	private function U_W_P_O_P($product_info,$Item,$wc_product_id,$qbo_product_id,$is_variation,$name,$sku,$type){
		global $wpdb;
		$Price = ($Item->countUnitPrice())?$Item->getUnitPrice():'';
		if(empty($Price)){
			//return false;
			$Price = 0;
		}
		
		$is_up_sp = true;
		$_sale_price = get_post_meta($wc_product_id,'_sale_price',true);
		$_sale_price = floatval($_sale_price);
		
		if($_sale_price > 0){ //strlen($_sale_price) >0
			$is_up_sp = false;
			$_price = get_post_meta($wc_product_id,'_regular_price',true);
		}else{
			$_price = get_post_meta($wc_product_id,'_price',true);
		}
		
		$P_Name = $this->get_field_by_val($wpdb->posts,'post_title','ID',(int) $wc_product_id);
		$P_Sku = get_post_meta($wc_product_id,'_sku',true);
		$ext_log = "\n".'Name: '.$P_Name;
		$ext_log .= "\n".'SKU: '.$P_Sku;
		
		$ext_log_txt = '';
		
		if($Price!=$_price){
			$_price = number_format(floatval($_price),2);
			update_post_meta($wc_product_id,'_regular_price',$Price);
		
			if($is_up_sp){			
				update_post_meta($wc_product_id,'_price',$Price);
			}
			
			$log_title = '';
			$log_details = '';
			$log_status = 0;

			$is_wp_error = false;
			$wp_err_txt = '';
			
			$wpv_txt = ($is_variation)?'Variation':'Product';
			
			//$log_title.=$webhook_log_txt."Import Product (Only Price) Update #$qbo_product_id\n";
			//$log_title.=$webhook_log_txt."Import Product Price #$qbo_product_id\n";
			//$log_details.="Product #$qbo_product_id has been updated, WooCommerce {$wpv_txt} ID is #$wc_product_id";
			//$log_details.="Product price #$qbo_product_id has been updated, WooCommerce {$wpv_txt} ID is #$wc_product_id";
			
			$log_title = $ext_log_txt.'Import Product Price #'.$qbo_product_id;
			$log_details = "WooCommerce {$wpv_txt} #{$wc_product_id} price updated from {$_price} to {$Price} ".$ext_log;
			
			$l_av = 'Update';
			
			$log_status = 1;
			$this->save_log($log_title,$log_details,'Product',$log_status,true,$l_av);
			$this->save_qbo_item_local($qbo_product_id,$name,$sku,$type);
			$this->save_item_map($wc_product_id,$qbo_product_id,true,$is_variation);
			
			return $wc_product_id;
		}		
	}
	
	//23-02-2017

	public function Qbo_Pull_Product($product_info,$opu=false,$i_obj=null){
		if(!$this->is_connected()){return false;}
		
		global $wpdb;
		$qbo_product_id = (int) $this->get_array_isset($product_info,'qbo_product_id',0);
		$manual = $this->get_array_isset($product_info,'manual',false);

		$webhook_log_txt = '';
		$webhook = $this->get_array_isset($product_info,'webhook',false);
		if($webhook){
			$webhook_log_txt = 'Webhook ';
			//$manual = true;
		}
		
		if($Item = $this->check_is_valid_qbo_product_get_obj($qbo_product_id,false,$i_obj)){	
			//$this->_p($Item);
			$type = $Item->getType();
			//17-05-2017
			if($type=='Group'){
				if(!$opu){
					$this->save_log($webhook_log_txt.'Import Product Error #'.$qbo_product_id,'Bundle item not supported.'.$webhook_log_txt.'. ','Product',0);
				}				
				return false;
			}
			
			$name =  $Item->getName();
			$sku = ($Item->countSku())?$Item->getSku():'';
			
			/**/
			if($this->option_checked('mw_wc_qbo_sync_wc_qbo_product_desc')){				
				//$name = (string) $Item->getDescription();
			}
			
			$pull_wpn_field = $this->get_option('mw_wc_qbo_sync_product_pull_wpn_field');
			if($pull_wpn_field == 'Description' && !empty($Item->getDescription())){
				$name = (string) $Item->getDescription();
			}
			
			if($pull_wpn_field == 'SKU' && !empty($sku)){
				$name = $sku;
			}
			
			$name =  wp_strip_all_tags($name);
			
			if($name==''){
				return false;
			}
			//
			$is_variation = false;
			$is_update = false;
			$is_mapped_variation = false;
			if($wc_product_id = (int) $this->check_wc_product_exists($qbo_product_id,$name,$sku,true)){
				$item_id = (int) $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_product_pairs','wc_product_id','quickbook_product_id',$qbo_product_id);

				//18-05-2017
				if(!$item_id){
					$item_id = (int) $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_variation_pairs','wc_variation_id','quickbook_product_id',$qbo_product_id);
					$is_variation = true;
					$is_mapped_variation = true;
				}

				$p_map_log_txt = '';
				if($item_id){
					$is_update = true;
				}else{
					$p_map_log_txt = ' (Sku or name matched but not mapped)';
				}
				
				if($manual && !$item_id && !$opu){
					$this->save_log($webhook_log_txt.'Import Product Error #'.$qbo_product_id,'Product already exists'.$p_map_log_txt.'. ','Product',0);
				}
				
				//
				if($item_id && $is_variation){
					//$this->save_log($webhook_log_txt.'Import Update Variation Error #'.$qbo_product_id,'Not supported by plugin.','Product',0);
					//return false;
				}

				if(!$item_id){
					return false;
				}
				
				$wc_product_id = $item_id;
			}
			
			#New
			if($opu && !$is_update){
				return false;
			}
			
			/**/
			if($is_update && $is_mapped_variation){
				//return false;
			}
			
			//
			if($is_update && ($this->option_checked('mw_wc_qbo_sync_os_price_fp_update') || $opu)){
				return $this->U_W_P_O_P($product_info,$Item,$wc_product_id,$qbo_product_id,$is_variation,$name,$sku,$type);
			}

			if($is_update && ($this->option_checked('mw_wc_qbo_sync_os_cost_fp_update') || $opu)){
				return $this->updateProductPurchaseCost($product_info,$Item,$wc_product_id,$qbo_product_id,$is_variation,$name,$sku,$type);
			}
			
			$wp_manage_stock = '';
			$wc_product_data = array();
			//ID for update
			if($is_update){
				$wp_manage_stock = get_post_meta($wc_product_id,'_manage_stock',true);
				$wc_product_data['ID'] = $wc_product_id;
				if($manual){
					$this->set_session_val('sync_window_pull_manual_update',true);
				}
			}
			
			//23-06-2017
			$post_excerpt = '';
			$post_content = '';

			$mw_wc_qbo_sync_product_pull_desc_field = $this->get_option('mw_wc_qbo_sync_product_pull_desc_field');
			if($mw_wc_qbo_sync_product_pull_desc_field=='short_description'){
				$post_excerpt = (string) $Item->getDescription();
			}else{
				$post_content = (string) $Item->getDescription();
			}
			
			if($mw_wc_qbo_sync_product_pull_desc_field!='none'){
				if($mw_wc_qbo_sync_product_pull_desc_field=='short_description'){
					$wc_product_data['post_excerpt'] = $post_excerpt;
				}
				
				if($mw_wc_qbo_sync_product_pull_desc_field=='description'){
					$wc_product_data['post_content'] = $post_content;
				}

				if($mw_wc_qbo_sync_product_pull_desc_field == 'name' && !empty($Item->getDescription())){
					$name = (string) $Item->getDescription();
				}
			}			
			
			$wc_product_data['post_title'] = $name;

			$wc_product_data['wp_error'] = true;

			if(!$is_update){
				$post_status = $this->get_option('mw_wc_qbo_sync_product_pull_wc_status');
				$wc_product_data['post_status'] = $post_status;
			}

			$wc_product_meta = array();

			$_tax_status = ($Item->getTaxable())?'taxable':'';
			if(!$is_variation && !$is_update){
				$wc_product_meta['_tax_status'] = $_tax_status;
			}			
			
			// The QuickBooks SKU goes into whichever WooCommerce field the setting pairs with
			// it. In MPN mode the WooCommerce SKU is left alone, because the store has said
			// that QuickBooks field holds a part number and copying it into _sku would
			// overwrite a real SKU with one; nothing else fills _sku, so a product the pull
			// creates in MPN mode arrives without a SKU. The MPN is written after the post is
			// saved instead of here - WooCommerce 11.4 made _mpn a product property that a
			// direct meta write does not update properly. Refs #464
			if(!$this->push_sku_source_is_mpn()){
				$wc_product_meta['_sku'] = $sku;
			}
			
			$_price = ($Item->countUnitPrice())?$Item->getUnitPrice():'';			
			$wc_product_meta['_regular_price'] = $_price;
			
			$is_up_sp = true;
			if($is_update){
				$_sale_price = get_post_meta($wc_product_id,'_sale_price',true);
				/*
				if(!empty($_sale_price) && $_sale_price){
					$is_up_sp = false;
				}
				*/
				
				if(strlen($_sale_price) >0){
					$is_up_sp = false;
				}
			}
			
			if($is_up_sp){
				$wc_product_meta['_price'] = $_price;
			}
			
			// WooCommerce core Cost field support - sync from QB to WC
			if($this->option_checked('mw_wc_qbo_sync_os_cost_fp_update')){
				$_cost = ($Item->countPurchaseCost())?$Item->getPurchaseCost():'';
				if($_cost !== ''){
					$wc_product_meta['_cogs_total_value'] = $_cost;
				}
			}
			
			#New
			if($is_update){
				unset($wc_product_meta['_regular_price']);
				if($is_up_sp){
					unset($wc_product_meta['_price']);
				}
				// For cost updates, only sync if the setting is enabled
				if(!$this->option_checked('mw_wc_qbo_sync_os_cost_fp_update')){
					unset($wc_product_meta['_cogs_total_value']);
				}
			}
			
			#$_manage_stock = ($Item->getTrackQtyOnHand())?'yes':'no';
			$_manage_stock = ($type=='Inventory')?'yes':'no';
			
			if(!$is_update){
				$wc_product_meta['_manage_stock'] = $_manage_stock;
			}			
			
			if($_manage_stock=='yes'){
				$_stock = ($Item->countQtyOnHand())?$Item->getQtyOnHand():'';
				if(!$is_update){
					$wc_product_meta['_stock'] = $_stock;
					//21-03-2017
					if($_stock && $_stock>0){
						$wc_product_meta['_stock_status'] = 'instock';
					}else{
						$wc_product_meta['_stock_status'] = 'outofstock';
					}
				}
			}
			
			#New
			if($_manage_stock == 'no' || get_option('woocommerce_manage_stock')  != 'yes'){
				$wc_product_meta['_stock_status'] = 'instock';
			}
			
			//
			if(!$is_variation && !$is_update){
				$wc_product_meta['total_sales'] = '0';
				$wc_product_meta['_downloadable'] = 'no';
				$wc_product_meta['_visibility'] = 'visible';
				$wc_product_meta['_virtual'] = 'no';

				$wc_product_meta['_purchase_note'] = '';
			}
			
			//_regular_price,_sale_price,_featured,_weight,_length,_width,_height,_product_attributes,_sale_price_dates_from,_sale_price_dates_to
			//_sold_individually,_backorders


			$tax_input = array();
			
			if(!$is_variation && $this->get_qbo_company_info('is_category_enabled')){
				$wc_p_cat_id_arr = array();
				if($Item->countSubItem() && $Item->getSubItem()=='true'){
					$ParentRef = $Item->getParentRef();
					$ParentRef = $this->qbo_clear_braces($ParentRef);
					$Level = $Item->getLevel();

					$ParentRef_name = $Item->getParentRef_name();
					$ParentRef_name_arr = array();

					if(strpos( $ParentRef_name, ':' ) !== false){
						$ParentRef_name_arr = explode(':',$ParentRef_name);
					}else{
						$ParentRef_name_arr[] = $ParentRef_name;
					}

					if(is_array($ParentRef_name_arr) && !empty($ParentRef_name_arr)){
						foreach($ParentRef_name_arr as $ParentRef_name){
							$ParentRef_name = esc_sql($ParentRef_name);

							$wc_cat_check_sql = "SELECT t.term_id AS id, t.name FROM {$wpdb->terms} t LEFT JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_cat' AND (t.name = %s OR REPLACE(t.name,':','') = %s) LIMIT 0,1
							";
							$wc_cat_check_sql = $wpdb->prepare($wc_cat_check_sql,$ParentRef_name,$ParentRef_name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
							// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wc_cat_check_sql was prepared above using $wpdb->prepare()
							$wc_cat_check_data = $this->get_row($wc_cat_check_sql);

							if(is_array($wc_cat_check_data) && !empty($wc_cat_check_data)){
								$wc_p_cat_id = $wc_cat_check_data['id'];
								$wc_p_cat_id_arr[] = (int) $wc_p_cat_id;
							}
						}
					}
				}

				if(is_array($wc_p_cat_id_arr) && !empty($wc_p_cat_id_arr)){
					$wc_p_cat_id_arr = array_map('intval',$wc_p_cat_id_arr);
					$wc_p_cat_id_arr = array_unique( $wc_p_cat_id_arr );
					$tax_input = array('product_cat'=>$wc_p_cat_id_arr);
				}
			}

			//$this->_p($wc_product_data);
			//$this->_p($wc_product_meta);
			//return false;
			
			$log_title = '';
			$log_details = '';
			$log_status = 0;

			$is_wp_error = false;
			$wp_err_txt = '';
			
			if(!$is_variation){
				$return = $this->save_wp_post('product',$wc_product_data,$wc_product_meta,$tax_input);
			}else{
				if($is_update){
					$return = $this->save_wp_post('product_variation',$wc_product_data,$wc_product_meta,$tax_input);
				}else{
					return false;
				}				
			}
			
			$wpv_txt = ($is_variation)?'Variation':'Product';
			//$this->_p($return);

			if ( is_wp_error( $return ) ) {
				$is_wp_error = true;
				$wp_err_txt.= (string) $return->get_error_message();
				$wp_err_txt.= (string) $return->get_error_data();
			}
			//return false;
			$l_av = 'Add';
			if(!$is_wp_error && (int) $return){
				$post_id = (int) $return;

				// The other half of the pairing above. An empty QuickBooks SKU is not written
				// over an existing MPN on an update: a blank means QuickBooks holds nothing
				// here, not that WooCommerce should be cleared - the same distinction the push
				// side needs. Variations go through this branch too. Refs #464
				if($this->push_sku_source_is_mpn() && (string) $sku !== ''){
					if(!$this->set_wc_product_mpn($post_id,$sku)){
						// The rest of the import stands; only the MPN is missing. Said plainly
						// rather than left to look like a clean import, because the success log
						// below is written either way and nothing retries this on its own.
						$this->save_log($webhook_log_txt.'Import Product Error #'.$qbo_product_id,'The '.strtolower($wpv_txt).' was imported but its MPN could not be saved - WooCommerce could not load or would not save '.$wpv_txt.' #'.$post_id.'. Everything else on the product is up to date, and the next sync of this item will try the MPN again.','Product',0);
					}
				}

				if($is_update){
					$log_title.=$webhook_log_txt."Import Product Update #$qbo_product_id\n";
					$log_details.="Product #$qbo_product_id has been updated, WooCommerce {$wpv_txt} ID is #$post_id";
					$l_av = 'Update';
				}else{
					$log_title.=$webhook_log_txt."Import Product #$qbo_product_id\n";
					$log_details.="Product #$qbo_product_id has been imported, WooCommerce {$wpv_txt} ID is #$post_id";					
				}
				
				$log_status = 1;
				$this->save_log($log_title,$log_details,'Product',$log_status,true,$l_av);
				$this->save_qbo_item_local($qbo_product_id,$name,$sku,$type);
				$this->save_item_map($post_id,$qbo_product_id,true,$is_variation);
				
				#New
				if($this->option_checked('mw_wc_qbo_sync_sync_product_images_pp')){
					#For now only for no image products in woocommerce
					$old_img_dtls = $this->get_post_img_data_by_id($post_id);
					if(empty($old_img_dtls)){
						$this->Pull_Product_Image($qbo_product_id,$post_id,$is_variation,$is_update); #Sending $is_update,$is_variation for future use
					}
				}

				return $post_id;
			}else{
				if($is_update){
					$log_title.=$webhook_log_txt."Import Product Update Error #$qbo_product_id\n";
					$l_av = 'Update';
				}else{
					$log_title.=$webhook_log_txt."Import Product Error #$qbo_product_id\n";
				}

				if(isset($wc_product_data['wp_error'])){
					$log_details.="Error:$wp_err_txt";
				}else{
					$log_details.="Error:Wordpress save post error";
				}
				$this->save_log($log_title,$log_details,'Product',$log_status,true,$l_av);
				return false;
			}
		}
	}

	public function save_wp_post($post_type,$post_data,$post_meta_arr=array(),$tax_input=array()){
		if($post_type!='' && is_array($post_data) && !empty($post_data)){
			$wp_error = $this->get_array_isset($post_data,'wp_error',false);
			$post_data['post_type'] = $post_type;
			//03-05-2017
			if(is_array($tax_input) && !empty($tax_input)){
				//$post_data['tax_input'] = $tax_input;
			}
			
			if(isset($post_data['ID']) && (int) $post_data['ID']){
				$return = wp_update_post( $post_data ,$wp_error );
			}else{
				$return = wp_insert_post( $post_data ,$wp_error );
			}

			if((int) $return && is_array($post_meta_arr) && !empty($post_meta_arr)){
				$post_id = (int) $return;
				foreach($post_meta_arr as $key => $val){
					update_post_meta($post_id, $key, $val);
				}
				
				/**/
				if(is_array($tax_input) && isset($tax_input['product_cat']) && is_array($tax_input['product_cat']) && !empty($tax_input['product_cat'])){
					/*
					foreach($tax_input['product_cat'] as $cat_id){
						wp_set_object_terms($post_id, $cat_id, 'product_cat');
					}
					*/
					
					wp_set_object_terms($post_id, $tax_input['product_cat'], 'product_cat',true);
				}
			}
			return $return;
		}
	}

	public function check_wc_product_exists($qbo_product_id,$name,$sku='',$get_wc_product_id=false){
		global $wpdb;
		$is_exists = false;

		//15-06-2017
		$name = htmlspecialchars($name);

		//
		$wc_product_id = 0;

		//map table
		if(!$is_exists){
			if($item_id = $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_product_pairs','wc_product_id','quickbook_product_id',$qbo_product_id)){
				$is_exists = true;
				$wc_product_id = $item_id;
			}
		}

		//18-05-2017
		if(!$is_exists){
			if($item_id = $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_variation_pairs','wc_variation_id','quickbook_product_id',$qbo_product_id)){
				$is_exists = true;
				$wc_product_id = $item_id;
			}
		}

		$sku = (string) $sku;
		// $sku here is the QuickBooks item's SKU, so it is looked for in whichever WooCommerce
		// field the setting pairs with it. Matching a part number against _sku would pair the
		// item with an unrelated product that happens to carry it as a SKU, and that product
		// has no mapping, so Qbo_Pull_Product() would stop with "Sku or name matched but not
		// mapped" and the real item could never be imported. Mapping is tried above and name
		// matching still follows this. Refs #464
		if(!$is_exists && $sku!=''){
			$is_mpn_field = $this->push_sku_source_is_mpn();
			$sku_meta_key = ($is_mpn_field)?'_mpn':'_sku';
			$sku_field_label = ($is_mpn_field)?'MPN':'SKU';

			// MPN mode compares the normalised form on both sides. The push sends the MPN
			// trimmed and cut to the 100 characters QuickBooks stores, so a longer part number
			// sits there in cut form while WooCommerce still holds it whole, and a raw
			// comparison would never pair the two again. Unmatched and under a different name,
			// the item is then imported as a second product carrying a part number the first
			// one already has. SKU mode compares the column exactly as it always has.
			// Refs #464
			$sku_match_value = ($is_mpn_field)?$this->normalise_mpn_for_qbo($sku):$sku;

			// Two rows are read rather than one. WooCommerce rejects a duplicate SKU, so for
			// _sku the second row cannot exist and this behaves exactly as the single-row read
			// it replaces. It enforces nothing of the kind for MPN, so two products can share
			// a part number - and then there is no way to tell which one the QuickBooks item
			// belongs to. Binding it to whichever row the database happened to return first
			// would silently map the wrong product, so an ambiguous match is refused and
			// logged; the pull falls through to name matching and, failing that, imports the
			// item as a new product, which a merchant can see and correct. Refs #464
			// Joined to the posts table so a trashed product cannot take part. On its own a
			// trashed row would block the import outright - it is returned, it has no mapping,
			// and the pull stops - and it would also make a live product's value look
			// ambiguous. The name matcher below already excludes the same statuses.
			// Products are counted, not meta rows: a product carrying the same value twice (an
			// older extension can add a second _mpn row) is one product, not an ambiguous match.
			$check_products = array();
			if($sku_match_value !== '' && !$is_mpn_field){
				$check_products = $this->get_data($wpdb->prepare("SELECT DISTINCT pm.`post_id` FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.`ID` = pm.`post_id` WHERE pm.`meta_key` = %s AND pm.`meta_value` = %s AND pm.`meta_value` != '' AND p.`post_type` IN('product','product_variation') AND p.`post_status` NOT IN('auto-draft','trash') LIMIT 2 ",$sku_meta_key,$sku_match_value));
			}elseif($sku_match_value !== '' && $is_mpn_field){
				// The normalised value is the trimmed start of what WooCommerce holds, so it is a
				// substring of every candidate: SQL narrows to those and the final comparison runs
				// through normalise_mpn_for_qbo(), the exact rule the push applied. MySQL TRIM()
				// removes spaces only, so doing the trim in SQL missed an MPN saved with a stray
				// tab or newline, which the push had sent trimmed, and imported a duplicate.
				// Upper-casing both sides keeps the case-insensitive match the column collation
				// gave the old query.
				$mpn_rows = $this->get_data($wpdb->prepare("SELECT pm.`post_id` , pm.`meta_value` FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.`ID` = pm.`post_id` WHERE pm.`meta_key` = %s AND LOCATE(%s, pm.`meta_value`) > 0 AND p.`post_type` IN('product','product_variation') AND p.`post_status` NOT IN('auto-draft','trash') ",$sku_meta_key,$sku_match_value));
				$mpn_match_upper = $this->mpn_upper($sku_match_value);
				$mpn_post_ids = array();
				if(is_array($mpn_rows)){
					foreach($mpn_rows as $mpn_row){
						if($this->mpn_upper($this->normalise_mpn_for_qbo($mpn_row['meta_value'])) === $mpn_match_upper){
							$mpn_post_ids[(int) $mpn_row['post_id']] = true;
						}
					}
				}
				foreach(array_keys($mpn_post_ids) as $mpn_post_id){
					$check_products[] = array('post_id' => $mpn_post_id);
				}
			}

			if(is_array($check_products) && count($check_products) > 1){
				$this->save_log(
					'Import Product Error #'.$qbo_product_id,
					// esc_html() here, not at the echo: the Log page prints the formatted message
					// as HTML on purpose, because the formatter builds its own links into it, so
					// a QuickBooks SKU carrying markup has to be made safe as it goes in.
					'More than one WooCommerce product has the '.$sku_field_label.' "'.esc_html($sku).'", so it is not clear which one this QuickBooks item belongs to. It was not matched on '.$sku_field_label.'. Give the products different values, or map this item on Map > Product.',
					'Product',
					0
				);
			}elseif(is_array($check_products) && count($check_products) == 1){
				$is_exists = true;
				$wc_product_id = $check_products[0]['post_id'];
			}
		}

		$p_tbl_chk = false;
		if(!$is_exists){
			//$check_product = $this->get_row($wpdb->prepare("SELECT `ID` FROM {$wpdb->posts} WHERE `post_title` = %s ",$name));
			$check_product = $this->get_row($wpdb->prepare("SELECT `ID` FROM {$wpdb->posts} WHERE REPLACE(post_title,':','') = %s AND `post_type` = 'product' AND post_status NOT IN('auto-draft','trash') ",$name));

			$p_tbl_chk = true;
			if(is_array($check_product) && !empty($check_product)){
				$is_exists = true;
				$wc_product_id = $check_product['ID'];
			}
		}

		//New
		if(!$is_exists){
			$check_product = $this->get_row($wpdb->prepare("SELECT `ID` FROM {$wpdb->posts} WHERE REPLACE(post_title,':','') = %s AND `post_type` = 'product_variation' AND post_status NOT IN('auto-draft','trash') ",$name));

			$p_tbl_chk = true;
			if(is_array($check_product) && !empty($check_product)){
				$is_exists = true;
				$wc_product_id = $check_product['ID'];
			}
		}

		//23-06-2017
		if(!$is_exists && !$p_tbl_chk){
			$wc_product_id = (int) $wc_product_id;
			if($wc_product_id){
				$check_product = $this->get_row($wpdb->prepare("SELECT `ID` FROM {$wpdb->posts} WHERE ID = %d AND `post_type` IN('product','product_variation') AND post_status NOT IN('auto-draft','trash') ",$wc_product_id));
				if(!is_array($check_product) || empty($check_product)){
					$is_exists = false;
				}
			}
		}

		//16-03-2017
		if($get_wc_product_id){
			if($is_exists){
				return $wc_product_id;
			}else{
				return 0;
			}
		}
		return $is_exists;
	}

	//16-03-2017
	public function check_if_real_time_push_enable_for_item($item=''){
		if($item!=''){
			//
			if($item == 'Inventory'){return true;}
			$mw_wc_qbo_sync_rt_push_enable = $this->option_checked('mw_wc_qbo_sync_rt_push_enable');
			if(!$mw_wc_qbo_sync_rt_push_enable){
				return false;
			}
			$mw_wc_qbo_sync_rt_push_items = (string) $this->get_option('mw_wc_qbo_sync_rt_push_items');
			if($mw_wc_qbo_sync_rt_push_items!=''){
				$mw_wc_qbo_sync_rt_push_items = explode(',',$mw_wc_qbo_sync_rt_push_items);
				if(is_array($mw_wc_qbo_sync_rt_push_items) && !empty($mw_wc_qbo_sync_rt_push_items)){
					if(in_array($item,$mw_wc_qbo_sync_rt_push_items)){
						return true;
					}
				}
			}else{
				//return true;
			}
		}
		return false;
	}
	
	public function check_if_real_time_pull_enable_for_item($item=''){
		if($item!=''){
			$mw_wc_qbo_sync_webhook_enable = $this->option_checked('mw_wc_qbo_sync_webhook_enable');
			if(!$mw_wc_qbo_sync_webhook_enable){
				return false;
			}
			$mw_wc_qbo_sync_webhook_items = (string) $this->get_option('mw_wc_qbo_sync_webhook_items');
			if($mw_wc_qbo_sync_webhook_items!=''){
				$mw_wc_qbo_sync_webhook_items = explode(',',$mw_wc_qbo_sync_webhook_items);
				if(is_array($mw_wc_qbo_sync_webhook_items) && !empty($mw_wc_qbo_sync_webhook_items)){
					if(in_array($item,$mw_wc_qbo_sync_webhook_items)){
						return true;
					}
				}
			}else{
				//return true;
			}
		}
		return false;
	}
	
	public function Process_QuickBooks_WebHooks_Request($entities){
		//https://developer.intuit.com/docs/0100_quickbooks_online/0300_references/0000_programming_guide/0020_webhooks
		if(!$this->is_connected()){
			return false;
		}

		if(is_array($entities) && !empty($entities)){
			$is_sku_enabled = $this->get_qbo_company_info('is_sku_enabled');
			$is_category_enabled = $this->get_qbo_company_info('is_category_enabled');

			foreach($entities as $Entity){

				$name = $Entity->name;
				$id = (int) $Entity->id;
				$operation = $Entity->operation;
				$lastUpdated = $Entity->lastUpdated;

				$mw_wc_qbo_sync_webhook_items = $this->get_option('mw_wc_qbo_sync_webhook_items');
				if($mw_wc_qbo_sync_webhook_items!=''){
					$mw_wc_qbo_sync_webhook_items = explode(',',$mw_wc_qbo_sync_webhook_items);
				}

				if(is_array($mw_wc_qbo_sync_webhook_items) && !empty($mw_wc_qbo_sync_webhook_items)){
					$is_rt_item_import = false;
					
					if(in_array('Product',$mw_wc_qbo_sync_webhook_items) || in_array('Inventory',$mw_wc_qbo_sync_webhook_items) || in_array('Category',$mw_wc_qbo_sync_webhook_items) || in_array('Pricing',$mw_wc_qbo_sync_webhook_items)){
						$is_rt_item_import = true;
					}

					if($name == 'Item' && $is_rt_item_import){

						$Context = $this->Context;
						$realm = $this->realm;

						$ItemService = new QuickBooks_IPP_Service_Term();
						$sql = "SELECT * FROM Item WHERE Id = '$id' ";
						$items = $ItemService->query($Context, $realm, $sql);
						$items = ($items && !empty($items))?$items[0]:'';

						//Product Add/Update
						if(in_array('Product',$mw_wc_qbo_sync_webhook_items)){
							if(($operation == 'Create' || $operation=='Update') && $this->check_is_valid_qbo_product($id,$items)){
								$return_id = $this->Qbo_Pull_Product(array('qbo_product_id'=>$id,'webhook'=>true));
							}
						}
						
						//Inventory Update
						/*
						if(in_array('Inventory',$mw_wc_qbo_sync_webhook_items) && !$this->is_plg_lc_p_l() && $is_sku_enabled){
							if($operation == 'Update' && $name == 'Item' && $this->check_is_valid_qbo_inventory($id,$items)){
								$return_id = $this->UpdateWooCommerceInventory(array('qbo_inventory_id'=>$id,'webhook'=>true));
							}
						}
						*/
						
						//Category Add
						if(in_array('Category',$mw_wc_qbo_sync_webhook_items) && !$this->is_plg_lc_p_l() && $is_category_enabled){
							if(($operation == 'Create') && $this->check_is_valid_qbo_category($id,$items)){
								$return_id = $this->Qbo_Pull_Category(array('qbo_category_id'=>$id,'webhook'=>true));
							}
						}
						
						//Only Price Update
						if(in_array('Pricing',$mw_wc_qbo_sync_webhook_items)){
							if($operation=='Update' && $this->check_is_valid_qbo_product($id,$items)){
								$return_id = $this->Qbo_Pull_Product(array('qbo_product_id'=>$id,'webhook'=>true),true);
							}
						}
					}
					
					if($name == 'Customer' && in_array('Customer',$mw_wc_qbo_sync_webhook_items)){
						//
					}

					if($name == 'Invoice' && in_array('Invoice',$mw_wc_qbo_sync_webhook_items)){
						//
					}
					
					//Payment Add
					if($name == 'Payment' && in_array('Payment',$mw_wc_qbo_sync_webhook_items) && !$this->is_plg_lc_p_l() && !$this->is_plg_lc_p_r()){
						if(($operation == 'Create')){
							$return_id = $this->Qbo_Pull_Payment(array('qbo_payment_id'=>$id,'webhook'=>true));
						}
					}

				}
			}
		}
	}

	public function check_is_valid_qbo_product_get_obj($qbo_product_id,$get_only_id=false,$i_obj=null){
		if($this->is_connected()){
			#New
			if(is_object($i_obj) && !empty($i_obj)){
				if($get_only_id){
					return $this->qbo_clear_braces($i_obj->getId());
				}
				return $i_obj;
			}
			
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$sql = "SELECT * FROM Item WHERE Id = '$qbo_product_id' AND Type IN ('Inventory','Service','NonInventory','Group') ";
			$items = $ItemService->query($Context, $realm, $sql);
			if($items && !empty($items)){
				if($get_only_id){
					return $this->qbo_clear_braces($items[0]->getId());
				}
				return $items[0];
			}
		}
		return false;
	}

	public function check_is_valid_qbo_inventory($qbo_inventory_id,$item_obj=''){
		if($this->is_connected()){
			if(is_object($item_obj) && !empty($item_obj)){
				if($item_obj->countType() && $item_obj->getType()=='Inventory'){
					return true;
				}
				return false;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$sql = "SELECT * FROM Item WHERE Type = 'Inventory' AND Id = '$qbo_inventory_id' ";
			$items = $ItemService->query($Context, $realm, $sql);
			if($items && !empty($items)){
				return true;
			}
		}
		return false;
	}

	//03-05-2017
	public function check_is_valid_qbo_category($qbo_inventory_id,$item_obj=''){
		if($this->is_connected()){
			if(is_object($item_obj) && !empty($item_obj)){
				if($item_obj->countType() && $item_obj->getType()=='Category'){
					return true;
				}
				return false;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$sql = "SELECT * FROM Item WHERE Type = 'Category' AND Id = '$qbo_inventory_id' ";
			$items = $ItemService->query($Context, $realm, $sql);
			if($items && !empty($items)){
				return true;
			}
		}
		return false;
	}

	public function check_is_valid_qbo_product($qbo_product_id,$item_obj=''){
		if($this->is_connected()){
			if(is_object($item_obj) && !empty($item_obj)){
				//
				if($item_obj->countType() && ($item_obj->getType()=='NonInventory' || $item_obj->getType()=='Inventory' || $item_obj->getType()=='Service' || $item_obj->getType()=='Group')){
					return true;
				}
				return false;
			}

			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$sql = "SELECT * FROM Item WHERE Id = '$qbo_product_id' AND Type IN ('Inventory','Service','NonInventory','Group') ";
			$items = $ItemService->query($Context, $realm, $sql);
			if($items && !empty($items)){
				return true;
			}
		}
		return false;
	}

	//06-06-2017
	public function VariationUpdateQboInventory($inventory_data){
		if($this->is_connected()){
			global $wpdb;
			$wc_inventory_id = (int) $this->get_array_isset($inventory_data,'wc_inventory_id',0);
			$manual = $this->get_array_isset($inventory_data,'manual',false);
			
			// Every bail-out below logs on the automatic path too. They used to be silent unless the
			// push was manual, so a merchant saving a product saw no log row at all and had no way to
			// tell a skipped push from a working one (#437).
			if(!$this->get_qbo_company_info('is_sku_enabled')){
			// This reads false both when QuickBooks says the preference is off and when nothing could
			// be read at all. get_qbo_company_info() gives up on a missing company-info object as well
			// as on a lost connection, so both are tested here along with the preferences - otherwise an
			// unreadable company info is reported as a setting the merchant should go and change.
			// Refs #437
				$mw_qbo_sync_prf = $this->qbo_company_preferences;
				if(!$this->is_connected() || !$this->qbo_company_info || !$mw_qbo_sync_prf || !$mw_qbo_sync_prf->countProductAndServicesPrefs()){
					$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'Inventory was not sent because the QuickBooks company settings could not be read, so whether quantity tracking is on could not be established. This is usually temporary, but the push is not retried on its own: once QuickBooks is reachable, check the quantity in WooCommerce is still the one you want - a pull from QuickBooks may have overwritten it in the meantime - then send it from Push > Inventory Levels. Re-saving the product does not resend it, because the quantity has not changed since the last save.','Inventory',0);
				}else{
					$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'Inventory was not sent because "Track quantity on hand" is turned off in QuickBooks. Turn it on in QuickBooks under Settings > Account and settings > Sales > Products and services.','Inventory',0);
				}
				return false;
			}
			if($wc_inventory_id){
				$ext_log = '';
				$variation = get_post($wc_inventory_id);

				if(!is_object($variation) || empty($variation)){
					if($manual){
						$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'Woocommerce variation not found!','Inventory',0);
					}
					return false;
				}

				if($variation->post_type!='product_variation'){
					if($manual){
						$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'Woocommerce variation is not valid.','Inventory',0);
					}
					return false;
				}

				$variation_meta = get_post_meta($wc_inventory_id);

				if(!$variation_meta){
					if($manual){
						$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'WooCommerce variation information not found. '.$ext_log,'Inventory',0);
					}
					return false;
				}

				$_manage_stock = (isset($variation_meta['_manage_stock'][0]))?$variation_meta['_manage_stock'][0]:'no';
				$_backorders = (isset($variation_meta['_backorders'][0]))?$variation_meta['_backorders'][0]:'no';
				$_stock = (isset($variation_meta['_stock'][0]))?$variation_meta['_stock'][0]:0;

				if($_manage_stock!='yes'){
					$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'Inventory was not sent because Manage Stock is not enabled on this variation in WooCommerce.','Inventory',0);
					return false;
				}
				
				$table = $wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs';
				$table = esc_sql($table);
			if (strpos($table, $wpdb->prefix) === 0) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
				$map_data = $this->get_row($wpdb->prepare("SELECT `quickbook_product_id` FROM `{$table}` WHERE `wc_variation_id` = %d AND `quickbook_product_id` > 0 ",$wc_inventory_id));
			} else {
				$map_data = false;
			}
				$quickbook_product_id = 0;
				if(is_array($map_data) && !empty($map_data)){
					$quickbook_product_id = (int) $map_data['quickbook_product_id'];
				}
				if(!$quickbook_product_id){
					$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'This variation is not mapped to a QuickBooks product, so its inventory was not sent. Map it in MyWorks Sync > Map > Variation.','Inventory',0);
					return false;
				}

				$Context = $this->Context;
				$realm = $this->realm;

				$ItemService = new QuickBooks_IPP_Service_Item();
				$sql = "SELECT * FROM Item WHERE Type = 'Inventory' AND Id = '$quickbook_product_id' ";
				$items = $ItemService->query($Context, $realm, $sql);

				if(!$items || empty($items)){
				// The query asks for Type = 'Inventory', so an empty result means either the item is not
				// an inventory product or the call to QuickBooks failed. Only the first is something the
				// merchant can act on - report the QuickBooks error for the second rather than telling
				// them to change an item type that may be correct. Refs #437
					// lastError() always returns a formatted string, even with no error, so it cannot be
					// the test: the service's own error state is.
					if($items === false || $ItemService->hasErrors()){
						$mw_qbo_sync_item_err = trim($ItemService->errorCode().' '.$ItemService->errorText());
						$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'Inventory was not sent because QuickBooks could not be asked about the mapped product. QuickBooks said: '.$mw_qbo_sync_item_err,'Inventory',0);
					}else{
						$this->save_log('Export Variation Inventory Error #'.$wc_inventory_id,'The mapped QuickBooks product is not an inventory product, so its quantity could not be updated. A product has to be created in QuickBooks as an inventory product for its quantity to sync.','Inventory',0);
					}
					return false;
				}

				$Inventory = $items[0];
				$QtyOnHand = $Inventory->getQtyOnHand();

				if($QtyOnHand!=$_stock){
					$Inventory->setQtyOnHand($_stock);
					$t_date = $this->now('Y-m-d');
					$Inventory->setInvStartDate($t_date);
					
					/**/
					$Inventory->remove('TaxClassificationRef');
					$Inventory->remove('TaxClassificationRef_name');
					
					//$this->set_show_all_error();
					if ($resp = $ItemService->update($Context, $realm, $Inventory->getId(), $Inventory)){
						$qbo_inv_id = $this->qbo_clear_braces($Inventory->getId());
						$log_title ="Update Variation Inventory #$wc_inventory_id\n";
						//$log_details ="Variation Inventory #$wc_inventory_id has been updated, QuickBooks Inventory ID is #$qbo_inv_id";
						$log_details ="QuickBooks Inventory {#$qbo_inv_id} updated from {$QtyOnHand} to {$_stock}";
						$this->save_log($log_title,$log_details,'Inventory',1,true,'Update');
						$this->add_qbo_item_obj_into_log_file('Variation Inventory Update',$inventory_data,$Inventory,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
						return $qbo_inv_id;

					}else{
						$res_err = $ItemService->lastError($Context);
						$log_title ="Update Variation Inventory Error #$wc_inventory_id\n";
						$log_details ="Error:$res_err";
						$this->save_log($log_title,$log_details,'Inventory',0,true,'Update');
						$this->add_qbo_item_obj_into_log_file('Variation Inventory Update',$inventory_data,$Inventory,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
						return false;
					}
				}else{
					$log = "Stocks on both ends are same (".$QtyOnHand.").".$ext_log;
					$this->save_log('Export Variation Inventory #'.$wc_inventory_id,$log,'Inventory',1);
				}
			}
		}
	}
	
	//09-05-2017
	public function UpdateQboInventory($inventory_data){		
		if($this->is_connected()){
			global $wpdb;
			$wc_inventory_id = (int) $this->get_array_isset($inventory_data,'wc_inventory_id',0);
			$manual = $this->get_array_isset($inventory_data,'manual',false);
			
			// Log on the automatic path too, not just manual pushes — see VariationUpdateQboInventory (#437).
			if(!$this->get_qbo_company_info('is_sku_enabled')){
			// This reads false both when QuickBooks says the preference is off and when nothing could
			// be read at all. get_qbo_company_info() gives up on a missing company-info object as well
			// as on a lost connection, so both are tested here along with the preferences - otherwise an
			// unreadable company info is reported as a setting the merchant should go and change.
			// Refs #437
				$mw_qbo_sync_prf = $this->qbo_company_preferences;
				if(!$this->is_connected() || !$this->qbo_company_info || !$mw_qbo_sync_prf || !$mw_qbo_sync_prf->countProductAndServicesPrefs()){
					$this->save_log('Export Inventory Error #'.$wc_inventory_id,'Inventory was not sent because the QuickBooks company settings could not be read, so whether quantity tracking is on could not be established. This is usually temporary, but the push is not retried on its own: once QuickBooks is reachable, check the quantity in WooCommerce is still the one you want - a pull from QuickBooks may have overwritten it in the meantime - then send it from Push > Inventory Levels. Re-saving the product does not resend it, because the quantity has not changed since the last save.','Inventory',0);
				}else{
					$this->save_log('Export Inventory Error #'.$wc_inventory_id,'Inventory was not sent because "Track quantity on hand" is turned off in QuickBooks. Turn it on in QuickBooks under Settings > Account and settings > Sales > Products and services.','Inventory',0);
				}
				return false;
			}
			if($wc_inventory_id){
				$ext_log = '';
				$_product = wc_get_product( $wc_inventory_id );
				
				if(empty($_product)){
					$this->save_log('Export Inventory Error #'.$wc_inventory_id,'Woocommerce product not found. ','Inventory',0);
					return false;
				}

				$product_meta = get_post_meta($wc_inventory_id);
				
				if(!$product_meta){
					if($manual){
						$this->save_log('Export Inventory Error #'.$wc_inventory_id,'WooCommerce product information not found. '.$ext_log,'Inventory',0);
					}
					return false;
				}

				$_manage_stock = (isset($product_meta['_manage_stock'][0]))?$product_meta['_manage_stock'][0]:'no';
				$_backorders = (isset($product_meta['_backorders'][0]))?$product_meta['_backorders'][0]:'no';
				$_stock = (isset($product_meta['_stock'][0]))?$product_meta['_stock'][0]:0;

				if($_manage_stock!='yes'){
					$this->save_log('Export Inventory Error #'.$wc_inventory_id,'Inventory was not sent because Manage Stock is not enabled on this product in WooCommerce.','Inventory',0);
					return false;
				}

				$table = $wpdb->prefix . 'mw_wc_qbo_sync_product_pairs';
				$table = esc_sql($table);
			if (strpos($table, $wpdb->prefix) === 0) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
				$map_data = $this->get_row($wpdb->prepare("SELECT `quickbook_product_id` FROM `{$table}` WHERE `wc_product_id` = %d AND `quickbook_product_id` > 0 ",$wc_inventory_id));
			} else {
				$map_data = false;
			}
				$quickbook_product_id = 0;
				if(is_array($map_data) && !empty($map_data)){
					$quickbook_product_id = (int) $map_data['quickbook_product_id'];
				}
				
				if(!$quickbook_product_id){
					$this->save_log('Export Inventory Error #'.$wc_inventory_id,'This product is not mapped to a QuickBooks product, so its inventory was not sent. Map it in MyWorks Sync > Map > Products.','Inventory',0);
					return false;
				}

				$Context = $this->Context;
				$realm = $this->realm;

				$ItemService = new QuickBooks_IPP_Service_Item();
				$sql = "SELECT * FROM Item WHERE Type = 'Inventory' AND Id = '$quickbook_product_id' ";
				$items = $ItemService->query($Context, $realm, $sql);
				
				if(!$items || empty($items)){
				// The query asks for Type = 'Inventory', so an empty result means either the item is not
				// an inventory product or the call to QuickBooks failed. Only the first is something the
				// merchant can act on - report the QuickBooks error for the second rather than telling
				// them to change an item type that may be correct. Refs #437
					// lastError() always returns a formatted string, even with no error, so it cannot be
					// the test: the service's own error state is.
					if($items === false || $ItemService->hasErrors()){
						$mw_qbo_sync_item_err = trim($ItemService->errorCode().' '.$ItemService->errorText());
						$this->save_log('Export Inventory Error #'.$wc_inventory_id,'Inventory was not sent because QuickBooks could not be asked about the mapped product. QuickBooks said: '.$mw_qbo_sync_item_err,'Inventory',0);
					}else{
						$this->save_log('Export Inventory Error #'.$wc_inventory_id,'The mapped QuickBooks product is not an inventory product, so its quantity could not be updated. A product has to be created in QuickBooks as an inventory product for its quantity to sync.','Inventory',0);
					}
					return false;
				}

				$Inventory = $items[0];
				$QtyOnHand = $Inventory->getQtyOnHand();

				if($QtyOnHand!=$_stock){
					$Inventory->setQtyOnHand($_stock);
					$t_date = $this->now('Y-m-d');
					$Inventory->setInvStartDate($t_date);
					
					/**/
					$Inventory->remove('TaxClassificationRef');
					$Inventory->remove('TaxClassificationRef_name');
					
					//$this->set_show_all_error();
					if ($resp = $ItemService->update($Context, $realm, $Inventory->getId(), $Inventory)){
						$qbo_inv_id = $this->qbo_clear_braces($Inventory->getId());
						$log_title ="Update Inventory #$wc_inventory_id\n";
						//$log_details ="Inventory #$wc_inventory_id has been updated, QuickBooks Inventory ID is #$qbo_inv_id";
						$log_details ="QuickBooks Inventory #{$qbo_inv_id} updated from {$QtyOnHand} to {$_stock}";
						$this->save_log($log_title,$log_details,'Inventory',1,true,'Update');
						$this->add_qbo_item_obj_into_log_file('Inventory Update',$inventory_data,$Inventory,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
						return $qbo_inv_id;

					}else{
						$res_err = $ItemService->lastError($Context);
						$log_title ="Update Inventory Error #$wc_inventory_id\n";
						$log_details ="Error:$res_err";
						$this->save_log($log_title,$log_details,'Inventory',0,true,'Update');
						$this->add_qbo_item_obj_into_log_file('Inventory Update',$inventory_data,$Inventory,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
						return false;
					}
				}else{
					$log = "Stocks on both ends are same (".$QtyOnHand.").".$ext_log;
					$this->save_log('Export Inventory #'.$wc_inventory_id,$log,'Inventory',1);
				}

			}
		}
	}

	public function set_show_all_error(){
		// Error display settings are controlled by wp-config.php WP_DEBUG / WP_DEBUG_DISPLAY.
	}

	//21-02-2017
	public function UpdateWooCommerceInventory($inventory_data){
		if($this->is_connected()){
			/**/
			if($this->is_plg_lc_p_l()){
				//return false; #lpa
			}
			
			global $wpdb;
			$qbo_inventory_id = (int) $this->get_array_isset($inventory_data,'qbo_inventory_id',0);
			$manual = $this->get_array_isset($inventory_data,'manual',false);

			//
			$webhook_log_txt = '';
			$webhook = $this->get_array_isset($inventory_data,'webhook',false);
			if($webhook){
				$webhook_log_txt = 'Webhook ';
				//$manual = true;
			}

			$cron = $this->get_array_isset($inventory_data,'cron',false);
			if($cron){
				$webhook_log_txt = 'Cron ';
			}

			if($qbo_inventory_id){
				$Context = $this->Context;
				$realm = $this->realm;

				$ItemService = new QuickBooks_IPP_Service_Term();
				
				if(!isset($inventory_data['QtyOnHand'])){
					$sql = "SELECT Name, QtyOnHand FROM Item WHERE Type = 'Inventory' AND Id = '$qbo_inventory_id' ";
					$items = $ItemService->query($Context, $realm, $sql);

					if(!$items || empty($items)){
						if($manual){
							$this->save_log($webhook_log_txt.'Import Inventory Error #'.$qbo_inventory_id,'Invalid QuickBooks inventory. ','Inventory',0);
						}
						return false;
					}
					
					$Inventory = $items[0];
					$QtyOnHand = $Inventory->getQtyOnHand();					
					$qbo_product_name =  $Inventory->getName();
					
				}else{
					$QtyOnHand = $this->get_array_isset($inventory_data,'QtyOnHand',0);
					$qbo_product_name = $this->get_array_isset($inventory_data,'Name','');
				}				
				
				$ext_log = "\n".'Name: '.$qbo_product_name;
				
				//get_row
				$map_data = $this->get_data($wpdb->prepare("SELECT `wc_product_id` FROM `".$wpdb->prefix."mw_wc_qbo_sync_product_pairs` WHERE `quickbook_product_id` = %d AND `wc_product_id` > 0 ",$qbo_inventory_id));
				
				//variation
				$is_variation = false;
				if(empty($map_data)){
					//get_row
					$map_data = $this->get_data($wpdb->prepare("SELECT `wc_variation_id` FROM `".$wpdb->prefix."mw_wc_qbo_sync_variation_pairs` WHERE `quickbook_product_id` = %d AND `wc_variation_id` > 0 ",$qbo_inventory_id));
					$is_variation = true;
				}				
				
				
				if(empty($map_data)){
					if($manual){
						$this->save_log($webhook_log_txt.'Import Inventory Error #'.$qbo_inventory_id,'WooCommerce product not found. '.$ext_log,'Inventory',0);
					}
					return false;
				}				
				
				$wc_product_id = 0;
				
				//Multiple Support
				if(is_array($map_data)){
					$is_v_parent_stock_status_updated = false;					
					foreach($map_data as $map_data_c){
						$wc_product_id = 0;
						$is_variation_parent = false;
						$parent_id = 0;

						if($is_variation){
							$wc_variation_id = $map_data_c['wc_variation_id'];
							$variation_manage_stock = get_post_meta($wc_variation_id,'_manage_stock',true);
							
							$parent_id = (int) $this->get_field_by_val($wpdb->posts,'post_parent','ID',$wc_variation_id);
							
							if($variation_manage_stock=='yes'){
								$wc_product_id = $wc_variation_id;
							}else{								
								if($parent_id){
									$wc_product_id = $parent_id;
									$is_variation_parent = true;
								}

							}

						}else{
							$wc_product_id = $map_data_c['wc_product_id'];
						}
						
						$product_meta = get_post_meta($wc_product_id);
						if(!$product_meta){
							if($manual){
								$this->save_log($webhook_log_txt.'Import Inventory Error #'.$qbo_inventory_id,'WooCommerce product information not found. '.$ext_log,'Inventory',0);
							}
							return false;
						}

						$_manage_stock = (isset($product_meta['_manage_stock'][0]))?$product_meta['_manage_stock'][0]:'no';
						$_backorders = (isset($product_meta['_backorders'][0]))?$product_meta['_backorders'][0]:'no';
						$_stock = (isset($product_meta['_stock'][0]))?$product_meta['_stock'][0]:0;


						$is_valid_wc_inventory = false;

						if($_manage_stock=='yes'){
							$is_valid_wc_inventory = true;
						}

						if(!$is_valid_wc_inventory){
							if($manual){
								$this->save_log($webhook_log_txt.'Import Inventory Error #'.$qbo_inventory_id,'WooCommerce inventory not valid. '.$ext_log,'Inventory',0);
							}
							return false;
						}

						//Parent
						if($is_variation_parent){
							$parent_qbo_inventory_id = (int) $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_product_pairs','quickbook_product_id','wc_product_id',$wc_product_id);

							if(!$parent_qbo_inventory_id){
								if($manual){
									$this->save_log($webhook_log_txt.'Import Inventory Error #'.$qbo_inventory_id,'Invalid QuickBooks inventory. ','Inventory',0);
								}
								return false;
							}

							$sql = "SELECT QtyOnHand FROM Item WHERE Type = 'Inventory' AND Id = '$parent_qbo_inventory_id' ";
							$items = $ItemService->query($Context, $realm, $sql);

							if(!$items || empty($items)){
								if($manual){
									$this->save_log($webhook_log_txt.'Import Inventory Error #'.$qbo_inventory_id,'Invalid QuickBooks inventory. ','Inventory',0);
								}
								return false;
							}

							$Inventory = $items[0];
							$QtyOnHand = $Inventory->getQtyOnHand();
						}

					// WooCommerce does not support decimal inventory; treat as match if integer parts are equal
					// to prevent infinite re-sync when QBO has a decimal qty (e.g. QBO=19.8, WC=19)
					if($QtyOnHand!=$_stock && (int)$QtyOnHand !== (int)$_stock){
							$_stock = number_format(floatval($_stock),2);
							//$return = update_post_meta($wc_product_id, '_stock', $QtyOnHand);
							
							/*
							$always_ss_update = true;
							if($always_ss_update || $this->option_checked('mw_wc_qbo_sync_invnt_pull_set_prd_stock_sts')){
								if($QtyOnHand && $QtyOnHand>0){
									update_post_meta($wc_product_id, '_stock_status', 'instock');
									
									if($parent_id && !$is_v_parent_stock_status_updated){
										$is_v_parent_stock_status_updated = true;
										update_post_meta($parent_id, '_stock_status', 'instock');
									}
								}else{
									update_post_meta($wc_product_id, '_stock_status', 'outofstock');
									
									if($parent_id && !$is_v_parent_stock_status_updated){
										$is_v_parent_stock_status_updated = true;
										update_post_meta($parent_id, '_stock_status', 'outofstock');
									}
								}
							}
							*/
							
							wc_update_product_stock($wc_product_id,$QtyOnHand);
							
							//
							$this->set_session_val('prevent_rt_inventory_push_ot',1);
							
							$log = "WooCommerce Product #$wc_product_id stock updated from $_stock to $QtyOnHand ".$ext_log;
							$this->save_log($webhook_log_txt.'Import Inventory #'.$qbo_inventory_id,$log,'Inventory',1);
						}else{
							/*
							$log = "Stocks on both ends are same (".$QtyOnHand.").".$ext_log;
							$this->save_log($webhook_log_txt.'Import Inventory #'.$qbo_inventory_id,$log,'Inventory',1);
							*/
						}
					}
				}
				
				return $wc_product_id;

			}
		}
	}

	//12-06-2017
	public function get_mapped_acof_qbo_item_from_val($acof_txt=''){
		$qp_id = 0;
		$acof_txt = trim($acof_txt);
		if($acof_txt!=''){
			$acof_map = $this->get_option('mw_wc_qbo_sync_compt_acof_wf_qi_map');
			if($acof_map!=''){
				$acof_map_arr = is_string($acof_map) ? unserialize($acof_map) : $acof_map;
				if(is_array($acof_map_arr) && !empty($acof_map_arr)){
					foreach($acof_map_arr as $k =>$v){
						$k = base64_decode($k);
						if($acof_txt==$k){
							$qp_id = (int) $v;
							break;
						}
					}
				}

			}
		}
		return $qp_id;
	}
	
	/**/
	public function get_woo_v_name_trimmed($v_name){
		$v_name = trim($v_name);
		//50 24 25
		if(!empty($v_name) && strlen($v_name) > 100){
			$fs = substr($v_name, 0, 49);
			$ls = substr($v_name, -50);
			$v_name = $fs.' '.$ls;
		}
		return $v_name;
	}
	
	//04-01-2018
	public function get_variation_name_from_id($v_name,$p_name='',$v_id=0,$p_id=0){
		$v_name = trim($v_name);$p_name = trim($p_name);
		/*New*/
		//return $v_name;
		
		$v_id = intval($v_id);$p_id = intval($p_id);
		if($v_name!='' && $v_id>0){
			global $wpdb;
			if(!$p_id || empty($p_name)){
				$p_data = $this->get_row($wpdb->prepare("SELECT * FROM `{$wpdb->posts}` WHERE  `ID` = %d AND `post_type` = 'product_variation'  ",$v_id));
				if(is_array($p_data) && !empty($p_data)){
					$p_id = (int) $p_data['post_parent'];
					//$p_name = $p_data['post_title'];
					$p_name = $this->get_field_by_val($wpdb->posts,'post_title','ID',$p_id);
				}
			}
			
			if($p_id>0 && !empty($p_name)){
				$_product_attributes_a = get_post_meta($p_id,'_product_attributes',true);
				if(is_array($_product_attributes_a) && !empty($_product_attributes_a)){
					$pa_k_a = array();
					foreach($_product_attributes_a as $pak => $pav){
						$pa_k_a[] = $pak;
					}
					
					$v_meta = get_post_meta($v_id);					
					
					if(is_array($v_meta) && !empty($v_meta)){
						$v_av_pa = array();
						foreach($v_meta as $vmk => $vmv){								
							if (substr($vmk, 0, strlen('attribute_')) == 'attribute_') {
								$vmk = substr($vmk, strlen('attribute_'));
								if(in_array($vmk,$pa_k_a)){
									$vmv = ($vmv[0])?$vmv[0]:'';
									if(!is_numeric($vmv)){
										$vmv = ucfirst($vmv);
									}
									$p_name.=' - '.$vmv;
									/*
									if($this->start_with($vmk,'pa_')){
										$vmk = $this->sanitize(substr($vmk,3));
									}
									$v_av_pa[$vmk] = $vmv;
									*/
								}
							}								
						}
					}
					
					return $p_name;
				}
			}
		}
		return $v_name;
	}
	
	public function get_mapped_qbo_items_from_wc_items($wc_items=array(),$real_time_data=false,$acof_txt='',$tax_details=array(),$invoice_data=array()){
		//$this->_p($wc_items);return false;
		$qbo_items = array();
		if(is_array($wc_items) && !empty($wc_items)){
			global $wpdb;
			$wc_product_id = (int) $wc_items['product_id'];
			//07-03-2017
			$map_data = array();
			//12-06-2017
			$acof_map_product = false;
			if($acof_txt!=''){
				$acof_p_id = (int) $this->get_mapped_acof_qbo_item_from_val($acof_txt);
				if($acof_p_id){
					$map_data['itemid'] = $acof_p_id;
					$acof_map_product = true;
				}
			}
			$wc_variation_id = 0;
			if(empty($map_data)){
				$wc_variation_id = (isset($wc_items['variation_id']))?(int) $wc_items['variation_id']:0;
				if($wc_variation_id){
					$map_data = $this->get_row($wpdb->prepare("SELECT `quickbook_product_id` AS itemid , `class_id` , `dimension_ids` AS dimension_id FROM `".$wpdb->prefix."mw_wc_qbo_sync_variation_pairs` WHERE `wc_variation_id` = %d AND `quickbook_product_id` > 0 ",$wc_variation_id));
				}
			}

			if(empty($map_data)){
				$map_data = $this->get_row($wpdb->prepare("SELECT `quickbook_product_id` AS itemid , `class_id` , `dimension_ids` AS dimension_id FROM `".$wpdb->prefix."mw_wc_qbo_sync_product_pairs` WHERE `wc_product_id` = %d AND `quickbook_product_id` > 0 ",$wc_product_id));
			}
			
			// Track whether the product had an explicit mapping (used for error reason code).
			$had_mapping = ! empty( $map_data );

			//24-05-2017 — validate cached QBO item; attempt targeted refresh for stale IDs
			if ( ! empty( $map_data ) ) {
				$qbo_item_id = (int) $map_data['itemid'];
				$cached_item = $this->get_row( $wpdb->prepare(
					"SELECT `itemid`, `product_type` FROM `" . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items` WHERE `itemid` = %d",
					$qbo_item_id
				) );
				if ( ! empty( $cached_item ) ) {
					$map_data['product_type'] = $cached_item['product_type'];
				} else {
					// Case A: mapped QBO item not in local cache → attempt targeted refresh.
					$refreshed = $this->attempt_stale_item_refresh(
						$qbo_item_id,
						$wc_product_id,
						$wc_variation_id,
						isset( $wc_items['name'] ) ? $wc_items['name'] : ''
					);
					$map_data = $refreshed ? $refreshed : array();
				}
			}

			// Map > Rules: fill missing itemid / class_id / dimension_id from rules before defaulting.
			$_rule_haystack = isset($wc_items['name']) ? (string) $wc_items['name'] : '';
			if ($_rule_haystack !== '') {
				$_cur_item_id  = (is_array($map_data) && !empty($map_data['itemid']))      ? (int)    $map_data['itemid']       : 0;
				$_cur_class_id = (is_array($map_data) && !empty($map_data['class_id']))    ? (string) $map_data['class_id']     : '';
				$_cur_dim_id   = (is_array($map_data) && !empty($map_data['dimension_id'])) ? (string) $map_data['dimension_id'] : '';

				if ($_cur_item_id < 1 || $_cur_class_id === '' || $_cur_dim_id === '') {
					$_rule_result = $this->apply_rules_to_line_item($_rule_haystack, $_cur_item_id, $_cur_class_id, $_cur_dim_id);

					if ($_cur_item_id < 1 && (int) $_rule_result['itemid'] > 0) {
						$_rule_product = $this->get_row($wpdb->prepare(
							"SELECT `itemid`, `product_type` FROM `" . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items` WHERE `itemid` = %d",
							(int) $_rule_result['itemid']
						));
						if (!empty($_rule_product)) {
							$map_data = $_rule_product;
						}
					}
					if ($_cur_class_id === '' && $_rule_result['class_id'] !== '') {
						if (!is_array($map_data)) { $map_data = array(); }
						$map_data['class_id'] = $_rule_result['class_id'];
					}
					if ($_cur_dim_id === '' && $_rule_result['dimension_id'] !== '') {
						if (!is_array($map_data)) { $map_data = array(); }
						$map_data['dimension_id'] = $_rule_result['dimension_id'];
					}
				}
			}

			if ( empty( $map_data ) ) {
				$qbo_default_product_id = (int) $this->get_option( 'mw_wc_qbo_sync_default_qbo_item' );
				if ( $qbo_default_product_id > 0 ) {
					$map_data = $this->get_row( $wpdb->prepare(
						"SELECT `itemid`, `product_type` FROM `" . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items` WHERE `itemid` = %d",
						$qbo_default_product_id
					) );
						}
			}

			// Case B / A-final: no mapping and no default — record failure for descriptive error.
			if ( empty( $map_data ) ) {
				$_item_sku = '';
				if ( $wc_variation_id > 0 ) {
					$_item_sku = (string) get_post_meta( $wc_variation_id, '_sku', true );
				}
				if ( empty( $_item_sku ) && $wc_product_id > 0 ) {
					$_item_sku = (string) get_post_meta( $wc_product_id, '_sku', true );
				}
				$this->line_item_failures[] = array(
					'name'   => isset( $wc_items['name'] ) ? $wc_items['name'] : '',
					'sku'    => $_item_sku,
					'reason' => $had_mapping ? 'stale_deleted_no_default' : 'unmapped_no_default',
				);
			}
			
			//24-07-2017
			$Description = $this->get_array_isset($wc_items,'name','');
			$wc_variation_id = (isset($wc_items['variation_id']))?(int) $wc_items['variation_id']:0;
			
			/**/
			$inv_sr_qb_lid_val = $this->get_option('mw_wc_qbo_sync_inv_sr_qb_lid_val');
			
			if($inv_sr_qb_lid_val == 'woo_pv_sdc'){
				if($wc_variation_id > 0){
					$Description = $this->get_field_by_val($wpdb->posts,'post_excerpt','ID',$wc_variation_id);
					if(empty($Description)){
						$Description = $this->get_field_by_val($wpdb->posts,'post_excerpt','ID',$wc_product_id);
					}
				}else{
					$Description = $this->get_field_by_val($wpdb->posts,'post_excerpt','ID',$wc_product_id);
				}
				//post_content
			}
			
			#New
			if($inv_sr_qb_lid_val == 'woo_pbs'){
				$p_v_id = ($wc_variation_id > 0)?$wc_variation_id:$wc_product_id;
				$pbs = get_post_meta($p_v_id,'_backorders',true);
				if($pbs == 'yes'){
					//$Description = __('Allow','mw_wc_qbo_sync');
					$Description = 'Allow';
				}elseif($pbs == 'notify'){
					$Description = 'Allow, but notify customer';
				}else{
					$Description = 'Do not allow';
				}
			}
			
			#New
			if($inv_sr_qb_lid_val == 'mp_qbp_dc' && !empty($map_data)){
				$qbo_item_id = (int) $map_data['itemid'];
				$Description = $this->get_qb_prd_rt_field_v($qbo_item_id,'description');
			}
			
			#New
			if($inv_sr_qb_lid_val == 'no_desc'){
				$Description = '';
			}
			
			$o_li_meta_data = '';
			
			$enable_variation_attr_desc = false;
			if($wc_variation_id && $enable_variation_attr_desc){
				$att_keys = array();
				$att_keys_str = '';
				foreach($wc_items as $wk => $wv){
					if($this->start_with($wk,'pa_')){
						$wk_k = $this->sanitize(substr($wk,3));
						$att_keys_str.="'{$wk_k}',";
					}
				}
				if($att_keys_str!=''){
					$att_keys_str = substr($att_keys_str,0,-1);
					$table = $wpdb->prefix . 'woocommerce_attribute_taxonomies';
				if (strpos($table, $wpdb->prefix) === 0) {
					$atl_data = $this->get_data("SELECT attribute_name , attribute_label FROM `{$table}` WHERE attribute_id > 0 AND `attribute_name` IN ({$att_keys_str}) ");
				} else {
					$atl_data = array();
				}
					if(is_array($atl_data) && !empty($atl_data)){
						$atl_data_kv = array();
						foreach($atl_data as $ad){
							$atl_data_kv[$ad['attribute_name']] = $ad['attribute_label'];
						}
						$atr_v_txt = '';
						foreach($wc_items as $wk => $wv){
							if($this->start_with($wk,'pa_')){
								$wk_k = $this->sanitize(substr($wk,3));
								$atr_v_txt.=(isset($atl_data_kv[$wk_k]))?$atl_data_kv[$wk_k].': '.$wv.', ':'';
							}
						}
						if($atr_v_txt!=''){
							$atr_v_txt = trim($atr_v_txt);
							$atr_v_txt = substr($atr_v_txt,0,-1);
							$Description.=' - '.$atr_v_txt;
							//$o_li_meta_data.=PHP_EOL.$atr_v_txt;
						}
					}
				}
			}
			
			//Visual Products Configurator
			if($this->is_plugin_active('visual-product-configurator','vpc') && $this->option_checked('mw_wc_qbo_sync_enable_wc_vpc_epod')){
				$ext_options_str = '';
				if(isset($wc_items['vpc-cart-data']) && $wc_items['vpc-cart-data']!=''){
					$vpc_cart_data = is_string($wc_items['vpc-cart-data']) ? unserialize($wc_items['vpc-cart-data']) : $wc_items['vpc-cart-data'];
					if(is_array($vpc_cart_data) && !empty($vpc_cart_data)){
						foreach($vpc_cart_data as $vpc_k => $vpc_v){
							if(is_array($vpc_v)){
								$ext_options_str.=$vpc_k.': '.implode('',$vpc_v).PHP_EOL;
							}else{
								$ext_options_str.=$vpc_k.': '.$vpc_v.PHP_EOL;
							}
						}
					}
				}
				
				if($ext_options_str!=''){
					$Description.=PHP_EOL.$ext_options_str;
					$o_li_meta_data.=PHP_EOL.$ext_options_str;
				}
			}
			
			//WooCommerce TM Extra Product Options
			if($this->is_plugin_active('woocommerce-tm-extra-product-options','tm-woo-extra-product-options') && $this->option_checked('mw_wc_qbo_sync_compt_p_wtmepo')){
				$ext_options_str = '';
				if(isset($wc_items['tmcartepo_data']) && $wc_items['tmcartepo_data']!=''){
					$tmcartepo_data = is_string($wc_items['tmcartepo_data']) ? unserialize($wc_items['tmcartepo_data']) : $wc_items['tmcartepo_data'];
					if(is_array($tmcartepo_data) && !empty($tmcartepo_data)){
						foreach($tmcartepo_data as $ed){
							$ext_options_str.=$ed['name'].': '.$ed['value'].PHP_EOL;
						}
					}
				}
				if($ext_options_str!=''){
					$Description.=PHP_EOL.$ext_options_str;
					$o_li_meta_data.=PHP_EOL.$ext_options_str;
				}
			}
			
			//WooCommerce Product Add-ons
			$pv_adn_arr = array();
			if($this->is_plugin_active('woocommerce-product-addons') && $this->option_checked('mw_wc_qbo_sync_compt_p_wapao')){
				if($wc_product_id>0){					
					//Product Addons
					$_product_addons = get_post_meta($wc_product_id,'_product_addons',true);
					/*
					if(empty($_product_addons)){
						if($wc_variation_id>0){
							$_product_addons = get_post_meta($wc_variation_id,'_product_addons',true);
						}
					}
					*/
					if(is_array($_product_addons) && !empty($_product_addons)){
						foreach($_product_addons as $pa_d){
							if(is_array($pa_d) && isset($pa_d['name']) && $pa_d['name']!=''){
								$pv_adn_arr[] = $pa_d['name'];
							}
						}
					}
					
					//Global Addons
					$_p_a_eg = get_post_meta($wc_product_id,'_product_addons_exclude_global',true);
					if(!$_p_a_eg){
						$table = $wpdb->posts;
						$table = esc_sql($table);
					if (strpos($table, $wpdb->prefix) === 0 || $table === $wpdb->posts) {
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
						$ga_posts = $this->get_data($wpdb->prepare("SELECT ID FROM {$table} WHERE `post_type` = %s AND `post_status` NOT IN ('auto-draft','trash','draft')", 'global_product_addon'));
					} else {
						$ga_posts = array();
					}
						if(is_array($ga_posts) && !empty($ga_posts)){
							foreach($ga_posts as $gp){
								$gp_product_addons = get_post_meta($gp['ID'],'_product_addons',true);
								if(is_array($gp_product_addons) && !empty($gp_product_addons)){
									foreach($gp_product_addons as $g_pa_d){
										if(is_array($g_pa_d) && isset($g_pa_d['name']) && $g_pa_d['name']!=''){
											$pv_adn_arr[] = $g_pa_d['name'];
										}
									}
								}
							}
						}
					}					
					
					if(!empty($pv_adn_arr)){
						$pv_adn_arr = array_unique($pv_adn_arr);
					}
					
					if(!empty($pv_adn_arr)){
						$p_addon_str = '';
						foreach($wc_items as $wk => $wv){
							foreach($pv_adn_arr as $pa){
								if($this->start_with($wk,$pa)){
									$p_addon_str.=$wk.': '.$wv.PHP_EOL;
								}
							}
						}
						if($p_addon_str!=''){
							$Description.=PHP_EOL.$p_addon_str;
							$o_li_meta_data.=PHP_EOL.$p_addon_str;
						}
					}
					
					
					//_product_addons_exclude_global
				}
			}
			
			/**/
			if($this->option_checked('mw_wc_qbo_sync_wolim_iqilid_desc')){
				$solm_arr = array(
					'name', '_qty', 'qty',
					'unit_price', 'product_id', 'variation_id',
					'tax_class', 'line_subtotal', 'line_subtotal_tax',
					'line_total', 'line_tax', 'line_tax_data',
					'wc_avatax_rate', 'wc_avatax_code', 'wc_cog_item_cost',
					'wc_cog_item_total_cost', 'reduced_stock', 'type','order_item_id',
					'tmcartepo_data', 'vpc-cart-data', '_order_item_wh',
					
					'line_subtotal_base_currency', 'line_total_base_currency', 'line_tax_base_currency',
				);
				
				#New
				if(is_array($pv_adn_arr) && !empty($pv_adn_arr)){
					foreach($pv_adn_arr as $paa){
						$solm_arr[] = $paa;
					}
				}
				
				$oaslim_a = array();
				$oaslim = $this->get_option('mw_wc_qbo_sync_oaslim_iqbld');
				if(!empty($oaslim)){
					$oaslim_a = explode(',',$oaslim);
					if(is_array($oaslim_a) && !empty($oaslim_a)){
						$oaslim_a = array_map('trim',$oaslim_a);
					}
				}
				
				$ext_olim_d = '';
				foreach($wc_items as $wk => $wv){
					if(empty($wv)){continue;}
					
					$is_olim_lid_add = true;
					if(in_array($wk,$solm_arr)){
						$is_olim_lid_add = false;
					}
					
					//
					if(!empty($oaslim_a) && !in_array($wk,$oaslim_a)){
						$is_olim_lid_add = false;
					}
					
					$is_va_pa_olim = false;
					if($wc_variation_id && $this->start_with($wk,'pa_')){
						//$is_olim_lid_add = false;
						$is_va_pa_olim = true;
					}
					
					if($is_olim_lid_add && !$is_va_pa_olim){
						$olim_csd = @unserialize($wv);
						if ($wv === 'b:0;' || $olim_csd !== false) {
							$is_olim_lid_add = false;
							/**/
							$is_sv_a = false;
							if($wk == 'product_attributes'){
								$is_sv_a = true;
								
							}
							
							if($is_sv_a){
								if(is_array($olim_csd) && !empty($olim_csd)){									
									$iaa = false;
									if(array_keys($olim_csd) !== range(0, count($olim_csd) - 1)){
										$iaa = true;										
									}
									
									foreach($olim_csd as $sak => $sav){
										$sav = trim($sav);
										if($iaa){
											$sak = ucfirst(str_replace('_',' ',$sak));	
											$ext_olim_d.=$sak.': '.$sav.PHP_EOL;
										}else{
											$ext_olim_d.=$sav.PHP_EOL;
										}
									}
								}
							}							
						}
					}
					
					if($is_olim_lid_add){
						/*
						$eolm_k = ucfirst(str_replace('_',' ',$wk));
						$eolm_v = trim($wv);
						$ext_olim_d.=$eolm_k.': '.$eolm_v.PHP_EOL;
						*/
						if($is_va_pa_olim){
							$eolm_k = wc_attribute_label($wk);
						}else{
							$eolm_k = ucfirst(str_replace('_',' ',$wk));
						}
						
						$eolm_v = trim($wv);
						if($is_va_pa_olim){
							//$eolm_v = ucfirst($wv);
							$eolm_v = ucfirst(str_replace('-',' ',$wv));
						}
						
						$ext_olim_d.=$eolm_k.': '.$eolm_v.PHP_EOL;
						
					}
				}
				
				if($ext_olim_d!=''){
					$Description.=PHP_EOL.$ext_olim_d;
					$o_li_meta_data.=PHP_EOL.$ext_olim_d;
				}
				
				//
				$is_lim_sku_ad = true;
				if(!empty($oaslim_a) && !in_array('sku',$oaslim_a)){
					$is_lim_sku_ad = false;
				}
				
				$lim_sku = '';
				if($is_lim_sku_ad){
					if($wc_variation_id > 0){
						$lim_sku = $this->get_field_by_val($wpdb->prefix.'wc_product_meta_lookup','sku','product_id',$wc_variation_id);
					}
					
					if(empty($lim_sku) && $wc_product_id > 0){
						$lim_sku = $this->get_field_by_val($wpdb->prefix.'wc_product_meta_lookup','sku','product_id',$wc_product_id);
					}
				}
				
				if(!empty($lim_sku)){
					$Description.=PHP_EOL.'SKU: '.$lim_sku;
				}
			}

			# Event Tickets | Event Tickets Plus
			if($this->is_plugin_active('event-tickets') || $this->is_plugin_active('event-tickets-plus')){				
				if(isset($invoice_data['_tribe_has_tickets']) && $invoice_data['_tribe_has_tickets'] == 1){					
					if(isset($wc_items['tribe_wooticket_attendee_optout']) && $wc_items['tribe_wooticket_attendee_optout'] == 'yes'){
						$wc_inv_id = (int) $invoice_data['wc_inv_id'];
						if($wc_inv_id > 0){
							$q =  $wpdb->prepare("SELECT `post_id` FROM {$wpdb->postmeta} WHERE `meta_key` = '_tribe_wooticket_order' AND `meta_value` = %d",$wc_inv_id);
							$e_ids_data = $this->get_data($q);
							if(is_array($e_ids_data) && !empty($e_ids_data)){
								$e_key_data = array(
									'_unique_id' => 'Ticket ID',
									'_tribe_tickets_full_name' => 'Name',
									'_tribe_tickets_email' => 'Email',
									'_tribe_wooticket_security_code' => 'Security Code',									
								);

								$event_data = [];
								foreach($e_ids_data as $ids){
									$e_id = (int) $ids['post_id'];
									if($e_id > 0){
										$e_m_data = get_post_meta($e_id);
										if(is_array($e_m_data) && !empty($e_m_data)){
											$t_event_d = [];
											foreach($e_m_data as $emk => $emv){
												if(isset($e_key_data[$emk])){
													$t_event_d[$emk] = $emv[0];
												}
											}

											if(!empty($t_event_d)){
												$event_data[] = $t_event_d;
											}										
										}
									}
								}
								
								#$this->_p($event_data);
								if(is_array($event_data) && !empty($event_data)){
									$e_l_c = 0;
									foreach($event_data as $e_data_v){
										if($e_l_c > 0){
											$Description.=PHP_EOL.' ';
										}

										foreach($e_key_data as $ekk => $ekv){
											$Description.=PHP_EOL.$e_key_data[$ekk].': '.$e_data_v[$ekk];
										}

										$e_l_c++;
									}
								}

							}
						}
					}
				}
			}
			
			//
			$Description = str_replace(PHP_EOL . PHP_EOL,PHP_EOL,$Description);
			
			$Description = $this->get_array_isset(array('Description'=>$Description),'Description','',false);
			$o_li_meta_data = $this->get_array_isset(array('o_li_meta_data'=>$o_li_meta_data),'o_li_meta_data','');
			if(!empty($o_li_meta_data)){
				$o_li_meta_data = ltrim($o_li_meta_data);
			}
			
			if(is_array($map_data) && !empty($map_data)){
				$qbo_items_tmp = array();
				$qbo_items_tmp['Description'] = strip_tags($Description);
				$qbo_items_tmp['Qty'] = $wc_items['_qty'];
				
				if(isset($wc_items['qty'])){
					$qbo_items_tmp['Qty_Str'] = $wc_items['qty'];
					unset($wc_items['qty']);
				}
				
				$qbo_items_tmp['UnitPrice'] = $wc_items['unit_price'];
				
				//
				if($this->wacs_base_cur_enabled()){
					$qbo_items_tmp['UnitPrice_base_currency'] = $wc_items['unit_price_base_currency'];
				}
				
				$qbo_items_tmp['ItemRef'] = $map_data['itemid'];

				// Per-line-item QuickBooks Service Date source from order item meta; consumed in the sync files (issue #311).
				$qbo_items_tmp['qb_service_date'] = isset($wc_items['qb_service_date']) ? trim($wc_items['qb_service_date']) : '';

				$qbo_items_tmp['acof_map_product'] = $acof_map_product;
				//
				$qbo_items_tmp['qbo_product_type'] = $map_data['product_type'];

				$qbo_items_tmp['Taxed'] = ($wc_items['line_tax']>0)?1:0;
				if(is_array($tax_details) && !empty($tax_details) && !$this->get_qbo_company_setting('is_automated_sales_tax')){
					$qbo_items_tmp['Taxed'] = 1;
				}
				
				if($this->get_qbo_company_setting('ClassTrackingPerTxnLine')){					
					/**/
					$qbo_items_tmp['ClassRef'] = (isset($map_data['class_id']))?$map_data['class_id']:'';
					if(empty($qbo_items_tmp['ClassRef'])){
						$qbo_items_tmp['ClassRef'] = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');
					}
					
					/**/
					if($this->is_only_plugin_active('booking-resources-quickbooks-class-map-for-myworks-qbo-sync')){
						$c_ClassRef = $this->get_brqcm_class($wc_items);
						if(!empty($c_ClassRef)){
							$qbo_items_tmp['ClassRef'] = $c_ClassRef;
						}
					}
					
					if($this->is_plg_lc_p_l()){
						$qbo_items_tmp['ClassRef'] = '';
					}
					
				}else{
					$qbo_items_tmp['ClassRef'] = '';
				}

				// Dimension tracking
				if($this->is_ies_company()){
					$_dim_val = isset($map_data['dimension_id']) ? (string) $map_data['dimension_id'] : '';
					if ($_dim_val === '') {
						$_dim_val = (string) $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_dimension');
					}
					// IES Custom Dimension values use "def_id:val_id" format and apply per-line.
					// Plain Department IDs (no colon) — e.g. on IES-sandbox where Custom Dimensions
					// GraphQL is unavailable — roll up to setDepartmentRef on the txn header instead.
					if ($_dim_val !== '' && strpos($_dim_val, ':') !== false) {
						$qbo_items_tmp['DimensionRef'] = $_dim_val;
					} else {
						$qbo_items_tmp['DimensionRef'] = '';
						if ($_dim_val !== '') {
							$this->record_txn_dimension_id($_dim_val);
						}
					}

					if($this->is_plg_lc_p_l()){
						$qbo_items_tmp['DimensionRef'] = '';
					}

				}else{
					// Non-IES: don't set per-line DimensionRef (QBO API only accepts Department at
					// transaction header for invoice-style transactions). Instead, accumulate the first
					// non-empty dimension_id (Department id) so the sync site can apply it via
					// setDepartmentRef on the transaction header.
					$qbo_items_tmp['DimensionRef'] = '';
					if (!empty($map_data['dimension_id'])) {
						$this->record_txn_dimension_id((string) $map_data['dimension_id']);
					}
				}

				//Line Item date
				if($this->is_plugin_active('woocommerce-appointments') && $this->option_checked('mw_wc_qbo_sync_compt_wapnt_li_date')){
					if(isset($wc_items['Date']) && !empty($wc_items['Date'])){
						$li_date = trim($wc_items['Date']);
						$li_date = $this->view_date($li_date,'Y-m-d');
						$qbo_items_tmp['Date_QF'] = $li_date;
					}
				}
				
				$qbo_items = $qbo_items_tmp;
				foreach($wc_items as $k => $val){
					if($k!='name' && $k!='_qty' && $k!='unit_price'){
						$qbo_items[$k] = $val;
					}
				}
				
				$o_li_meta_data = '';
				$qbo_items['Line_Item_Meta'] = $o_li_meta_data;

			}
		}
		return $qbo_items;
	}
	
	/**/
	private function get_brqcm_class($wc_items){		
		$qbcr = '';
		if(is_array($wc_items) && !empty($wc_items) && isset($wc_items['order_item_id']) && (int) $wc_items['order_item_id'] > 0){			
			$order_item_id = (int) $wc_items['order_item_id'];
			global $wpdb;
			$bp_q = $wpdb->prepare("SELECT `post_id` FROM {$wpdb->postmeta} WHERE meta_key = '_booking_order_item_id' AND meta_value = %s",$order_item_id);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $bp_q was prepared above using $wpdb->prepare()
			$bp_id = (int) $wpdb->get_var($bp_q);
			if($bp_id > 0){
				$_booking_resource_id = (int) get_post_meta($bp_id,'_booking_resource_id',true);
				if($_booking_resource_id > 0){
					$brqcm_tbl = $wpdb->prefix.'mw_wc_qbo_sync_booking_resources_class_map';
					$qbcr = (string) $this->get_field_by_val($brqcm_tbl,'class_id','br_id',$_booking_resource_id);
				}
			}
		}
		return $qbcr;
	}
	
	public function get_line_item_rules_data(){
		if (is_array($this->_line_item_rules_cache)) {
			return $this->_line_item_rules_cache;
		}

		global $wpdb;
		$grouped = array(
			'line_item' => array(),
			'discount'  => array(),
			'shipping'  => array(),
			'fee'       => array(),
		);

		$table = $wpdb->prefix . 'mw_wc_qbo_sync_line_item_rules_map';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static table name
		$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
		if (!$table_exists) {
			$this->_line_item_rules_cache = $grouped;
			return $grouped;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- only the trusted $wpdb->prefix-derived table name is interpolated; this query has no value placeholders
		$rows = $wpdb->get_results(
			"SELECT `id`, `match_field`, `match_value`, `qbo_product_id`, `class_id`, `location_id`, `dimension_ids` AS dimension_id, `sort_order`, `enabled`
			 FROM `{$table}`
			 WHERE `enabled` = 1 AND `match_value` <> ''
			 ORDER BY `sort_order` ASC, `id` ASC",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		if (is_array($rows) && !empty($rows)) {
			foreach ($rows as $row) {
				$mf = isset($row['match_field']) ? $row['match_field'] : '';
				if (!isset($grouped[$mf])) {
					continue;
				}
				$grouped[$mf][] = $row;
			}
		}

		$this->_line_item_rules_cache = $grouped;
		return $grouped;
	}

	public function rule_qbo_product_is_valid($qbo_product_id){
		$qbo_product_id = (int) $qbo_product_id;
		if ($qbo_product_id < 1) {
			return false;
		}
		global $wpdb;
		$cached = $this->get_row($wpdb->prepare(
			"SELECT `itemid` FROM `" . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items` WHERE `itemid` = %d",
			$qbo_product_id
		));
		return !empty($cached);
	}

	private function rule_match_haystack($haystack, $needle){
		$haystack = (string) $haystack;
		$needle   = (string) $needle;
		if ($needle === '' || $haystack === '') {
			return false;
		}
		return stripos($haystack, $needle) !== false;
	}

	/**
	 * Capture the first non-empty dimension/location id encountered during order resolution.
	 * For non-IES companies with TrackDepartments, this value flows into setDepartmentRef on
	 * the transaction header (QBO API only accepts Department at txn level for invoice-style
	 * transactions). Called from line-item / shipping / coupon / fee resolvers when a rule
	 * matches OR when an existing product/shipping/coupon map has a dimension_id.
	 */
	public function record_txn_dimension_id($dim_id){
		if ($this->_first_txn_dimension_id !== '') {
			return;
		}
		$dim_id = (string) $dim_id;
		if ($dim_id === '') {
			return;
		}
		// IES Custom Dimension values use "def_id:val_id" format and apply per-line via
		// apply_ies_dimensions(). Only plain Department IDs (no colon) belong on the
		// transaction-header setDepartmentRef rollup.
		if (strpos($dim_id, ':') !== false) {
			return;
		}
		$this->_first_txn_dimension_id = $dim_id;
	}

	public function get_first_txn_dimension_id(){
		return (string) $this->_first_txn_dimension_id;
	}

	public function apply_rules_to_line_item($haystack, $current_item_id = 0, $current_class_id = '', $current_dimension_id = ''){
		// $current_dimension_id is one or more IES Custom Dimension combos from the product/variation
		// map (per-line, comma-joined). Rules contribute:
		//   - location_id → txn-header DepartmentRef via record_txn_dimension_id()
		//   - dimension_id (multi-value) → per-line CustomExtensions, fills when current is empty
		$out = array(
			'itemid'       => (int) $current_item_id,
			'class_id'     => (string) $current_class_id,
			'dimension_id' => (string) $current_dimension_id,
		);
		$rules = $this->get_line_item_rules_data();
		if (empty($rules['line_item'])) {
			return $out;
		}

		foreach ($rules['line_item'] as $rule) {
			if (!$this->rule_match_haystack($haystack, $rule['match_value'])) {
				continue;
			}

			if ($out['itemid'] < 1 && (int) $rule['qbo_product_id'] > 0 && $this->rule_qbo_product_is_valid($rule['qbo_product_id'])) {
				$out['itemid'] = (int) $rule['qbo_product_id'];
			}
			if ($out['class_id'] === '' && !empty($rule['class_id'])) {
				$out['class_id'] = (string) $rule['class_id'];
			}
			if ($out['dimension_id'] === '' && !empty($rule['dimension_id'])) {
				$out['dimension_id'] = (string) $rule['dimension_id'];
			}
			if (!empty($rule['location_id'])) {
				$this->record_txn_dimension_id((string) $rule['location_id']);
			}

			if ($out['itemid'] > 0 && $out['class_id'] !== '' && $out['dimension_id'] !== '') {
				break;
			}
		}

		return $out;
	}

	public function apply_rules_to_discount($haystack, $current_item_id = 0, $current_class_id = '', $current_dimension_id = ''){
		$out = array(
			'itemid'       => (int) $current_item_id,
			'class_id'     => (string) $current_class_id,
			'dimension_id' => (string) $current_dimension_id,
		);
		$rules = $this->get_line_item_rules_data();
		if (empty($rules['discount'])) {
			return $out;
		}

		foreach ($rules['discount'] as $rule) {
			if (!$this->rule_match_haystack($haystack, $rule['match_value'])) {
				continue;
			}

			if ($out['itemid'] < 1 && (int) $rule['qbo_product_id'] > 0 && $this->rule_qbo_product_is_valid($rule['qbo_product_id'])) {
				$out['itemid'] = (int) $rule['qbo_product_id'];
			}
			if ($out['class_id'] === '' && !empty($rule['class_id'])) {
				$out['class_id'] = (string) $rule['class_id'];
			}
			if ($out['dimension_id'] === '' && !empty($rule['dimension_id'])) {
				$out['dimension_id'] = (string) $rule['dimension_id'];
			}
			if (!empty($rule['location_id'])) {
				$this->record_txn_dimension_id((string) $rule['location_id']);
			}

			if ($out['itemid'] > 0 && $out['class_id'] !== '' && $out['dimension_id'] !== '') {
				break;
			}
		}

		return $out;
	}

	public function apply_rules_to_shipping($haystack, $current_item_id = 0, $current_class_id = '', $current_dimension_id = ''){
		$out = array(
			'itemid'       => (int) $current_item_id,
			'class_id'     => (string) $current_class_id,
			'dimension_id' => (string) $current_dimension_id,
		);
		$rules = $this->get_line_item_rules_data();
		if (empty($rules['shipping'])) {
			return $out;
		}

		foreach ($rules['shipping'] as $rule) {
			if (!$this->rule_match_haystack($haystack, $rule['match_value'])) {
				continue;
			}

			if ($out['itemid'] < 1 && (int) $rule['qbo_product_id'] > 0 && $this->rule_qbo_product_is_valid($rule['qbo_product_id'])) {
				$out['itemid'] = (int) $rule['qbo_product_id'];
			}
			if ($out['class_id'] === '' && !empty($rule['class_id'])) {
				$out['class_id'] = (string) $rule['class_id'];
			}
			if ($out['dimension_id'] === '' && !empty($rule['dimension_id'])) {
				$out['dimension_id'] = (string) $rule['dimension_id'];
			}
			if (!empty($rule['location_id'])) {
				$this->record_txn_dimension_id((string) $rule['location_id']);
			}

			if ($out['itemid'] > 0 && $out['class_id'] !== '' && $out['dimension_id'] !== '') {
				break;
			}
		}

		return $out;
	}

	public function apply_rules_to_fee($haystack, $current_item_id = 0, $current_class_id = '', $current_dimension_id = ''){
		// Rules contribute: class (per-line), location (txn header rollup), and dimension (per-line, multi-value).
		$out = array(
			'itemid'       => (int) $current_item_id,
			'class_id'     => (string) $current_class_id,
			'dimension_id' => (string) $current_dimension_id,
		);
		$rules = $this->get_line_item_rules_data();
		if (empty($rules['fee'])) {
			return $out;
		}

		foreach ($rules['fee'] as $rule) {
			if (!$this->rule_match_haystack($haystack, $rule['match_value'])) {
				continue;
			}

			if ($out['itemid'] < 1 && (int) $rule['qbo_product_id'] > 0 && $this->rule_qbo_product_is_valid($rule['qbo_product_id'])) {
				$out['itemid'] = (int) $rule['qbo_product_id'];
			}
			if ($out['class_id'] === '' && !empty($rule['class_id'])) {
				$out['class_id'] = (string) $rule['class_id'];
			}
			if ($out['dimension_id'] === '' && !empty($rule['dimension_id'])) {
				$out['dimension_id'] = (string) $rule['dimension_id'];
			}
			if (!empty($rule['location_id'])) {
				$this->record_txn_dimension_id((string) $rule['location_id']);
			}

			if ($out['itemid'] > 0 && $out['class_id'] !== '' && $out['dimension_id'] !== '') {
				break;
			}
		}

		return $out;
	}

	//08-02-2017
	public function get_mapped_shipping_product($wc_shippingmethod=''){
		global $wpdb;
		$qbo_shipping_product = array();
		$qbo_shipping_product['ItemRef'] = (int) $this->get_option('mw_wc_qbo_sync_default_shipping_product');
		//
		if($qbo_shipping_product['ItemRef'] < 1){
			$qbo_shipping_product['ItemRef'] = (int) $this->get_option('mw_wc_qbo_sync_default_qbo_item');
		}

		//29-05-2017
		if($wc_shippingmethod=='no_method_found'){
			return $qbo_shipping_product;
		}

		$wc_shippingmethod = $this->sanitize($wc_shippingmethod);
		if($wc_shippingmethod!=''){
			$map_data = $this->get_row($wpdb->prepare("SELECT `qbo_product_id` , `class_id` , `dimension_ids` AS dimension_id FROM `".$wpdb->prefix."mw_wc_qbo_sync_shipping_product_map` WHERE `wc_shippingmethod` = %s AND  `qbo_product_id` > 0 ",$wc_shippingmethod));
			$_has_map = (is_array($map_data) && !empty($map_data));

			// Priority per issue #356:
			//   1. Product/Variation map (n/a for shipping)
			//   2. shipping_product_map (this branch)
			//   3. Rules (apply_rules_to_shipping) — fills gaps from #2
			//   4. Settings → Order defaults — last resort
			// Lazy-load the rule result so we only query when the higher-priority sources leave a gap.
			$_rule_result      = null;
			$_get_rule_result = function() use (&$_rule_result, $wc_shippingmethod) {
				if ($_rule_result === null) {
					$_rule_result = $this->apply_rules_to_shipping($wc_shippingmethod, 0, '', '');
				}
				return $_rule_result;
			};

			$_itemid = $_has_map ? (int) $map_data['qbo_product_id'] : 0;
			if ($_itemid < 1) {
				$_r = $_get_rule_result();
				if ((int) $_r['itemid'] > 0) {
					$_itemid = (int) $_r['itemid'];
				}
			}
			if ($_itemid > 0) {
				$qbo_shipping_product['ItemRef'] = $_itemid;
			}

			// Class: shipping_map → rule → default
			if($this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
				$_class = $_has_map && !empty($map_data['class_id']) ? (string) $map_data['class_id'] : '';
				if ($_class === '') {
					$_r = $_get_rule_result();
					if (!empty($_r['class_id'])) {
						$_class = (string) $_r['class_id'];
					}
				}
				if ($_class === '') {
					$_class = (string) $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');
				}
				$qbo_shipping_product['ClassRef'] = $_class;

				if($this->is_plg_lc_p_l()){
					$qbo_shipping_product['ClassRef'] = '';
				}
			}else{
				$qbo_shipping_product['ClassRef'] = '';
			}

			// Dimension: shipping_map → rule → default
			if($this->is_ies_company()){
				$_dim_val = $_has_map && !empty($map_data['dimension_id']) ? (string) $map_data['dimension_id'] : '';
				if ($_dim_val === '') {
					$_r = $_get_rule_result();
					if (!empty($_r['dimension_id'])) {
						$_dim_val = (string) $_r['dimension_id'];
					}
				}
				if ($_dim_val === '') {
					$_dim_val = (string) $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_dimension');
				}
				if ($_dim_val !== '' && strpos($_dim_val, ':') !== false) {
					$qbo_shipping_product['DimensionRef'] = $_dim_val;
				} else {
					$qbo_shipping_product['DimensionRef'] = '';
					if ($_dim_val !== '') {
						$this->record_txn_dimension_id($_dim_val);
					}
				}

				if($this->is_plg_lc_p_l()){
					$qbo_shipping_product['DimensionRef'] = '';
				}
			}else{
				$qbo_shipping_product['DimensionRef'] = '';
				if ($_has_map && !empty($map_data['dimension_id'])) {
					$this->record_txn_dimension_id((string) $map_data['dimension_id']);
				}
			}
		}
		return $qbo_shipping_product;
	}
	
	public function get_mapped_payment_method_data($wc_paymentmethod='',$wc_currency=''){
		global $wpdb;
		$wc_paymentmethod = $this->sanitize($wc_paymentmethod);
		if($wc_paymentmethod!=''){
			$map_data = $this->get_row($wpdb->prepare("SELECT * FROM `".$wpdb->prefix."mw_wc_qbo_sync_paymentmethod_map` WHERE `wc_paymentmethod` = %s AND `currency` = %s ",$wc_paymentmethod,$wc_currency));
			
			# Transaction fee syncing is a paid-plan feature - not available on Launch. The mapping
			# rows survive a downgrade, so clear the flags here (the single read every sync path
			# goes through) rather than trusting the stored value. Refs #442
			if(is_array($map_data) && !empty($map_data) && $this->is_plg_lc_p_l()){
				$map_data['enable_transaction'] = 0;
				$map_data['txn_refund'] = 0;
			}
			
			return $map_data;
		}
		return array();
	}

	# Resolve the payment method mapping, falling back to the "Other" row when the order's
	# payment method is empty or has no mapping of its own. Fully opt-in: returns empty when
	# the "Other" row is not configured, so behavior is unchanged unless the user maps it. Refs Xero#78
	public function get_pm_map_data_with_other_fallback($wc_paymentmethod='',$wc_currency=''){
		if(!empty($wc_paymentmethod)){
			$map_data = $this->get_mapped_payment_method_data($wc_paymentmethod,$wc_currency);
			if(!empty($map_data)){
				return $map_data;
			}
		}
		return $this->get_mapped_payment_method_data('other',$wc_currency);
	}

	//10-02-2017
	public function get_mapped_coupon_product($wc_couponcode=''){
		global $wpdb;
		$promo_id = 0;
		$description = '';

		$qbo_coupon_product = array();
		$qbo_coupon_product['ItemRef'] = (int) $this->get_option('mw_wc_qbo_sync_default_coupon_code');
		$wc_couponcode = $this->sanitize($wc_couponcode);

		if($wc_couponcode!=''){
			$promo_data = $this->get_row($wpdb->prepare("SELECT `ID` , `post_excerpt` FROM `".$wpdb->posts."` WHERE `post_type` = 'shop_coupon' AND `post_title` = %s ",$wc_couponcode));
			if(is_array($promo_data) && !empty($promo_data)){
				$promo_id = (int) $promo_data['ID'];
				$description = $promo_data['post_excerpt'];
			}

			$map_data = $this->get_row($wpdb->prepare("SELECT `qbo_product_id` , `class_id` , `dimension_ids` AS dimension_id FROM `".$wpdb->prefix."mw_wc_qbo_sync_promo_code_product_map` WHERE `promo_id` = %s AND  `qbo_product_id` > 0 ",$promo_id));
			$_has_map = (is_array($map_data) && !empty($map_data));

			// Priority per issue #356:
			//   2. promo_code_product_map (this branch)
			//   3. Rules (apply_rules_to_discount) — fills gaps from #2
			//   4. Settings → Order defaults — last resort
			$_rule_result      = null;
			$_get_rule_result = function() use (&$_rule_result, $wc_couponcode) {
				if ($_rule_result === null) {
					$_rule_result = $this->apply_rules_to_discount($wc_couponcode, 0, '', '');
				}
				return $_rule_result;
			};

			$_itemid = $_has_map ? (int) $map_data['qbo_product_id'] : 0;
			if ($_itemid < 1) {
				$_r = $_get_rule_result();
				if ((int) $_r['itemid'] > 0) {
					$_itemid = (int) $_r['itemid'];
				}
			}
			if ($_itemid > 0) {
				$qbo_coupon_product['ItemRef'] = $_itemid;
			}

			// Class: coupon_map → rule → default
			if($this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
				$_class = $_has_map && !empty($map_data['class_id']) ? (string) $map_data['class_id'] : '';
				if ($_class === '') {
					$_r = $_get_rule_result();
					if (!empty($_r['class_id'])) {
						$_class = (string) $_r['class_id'];
					}
				}
				if ($_class === '') {
					$_class = (string) $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');
				}
				$qbo_coupon_product['ClassRef'] = $_class;

				if($this->is_plg_lc_p_l()){
					$qbo_coupon_product['ClassRef'] = '';
				}
			}else{
				$qbo_coupon_product['ClassRef'] = '';
			}

			// Dimension: coupon_map → rule → default
			if($this->is_ies_company()){
				$_dim_val = $_has_map && !empty($map_data['dimension_id']) ? (string) $map_data['dimension_id'] : '';
				if ($_dim_val === '') {
					$_r = $_get_rule_result();
					if (!empty($_r['dimension_id'])) {
						$_dim_val = (string) $_r['dimension_id'];
					}
				}
				if ($_dim_val === '') {
					$_dim_val = (string) $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_dimension');
				}
				if ($_dim_val !== '' && strpos($_dim_val, ':') !== false) {
					$qbo_coupon_product['DimensionRef'] = $_dim_val;
				} else {
					$qbo_coupon_product['DimensionRef'] = '';
					if ($_dim_val !== '') {
						$this->record_txn_dimension_id($_dim_val);
					}
				}

				if($this->is_plg_lc_p_l()){
					$qbo_coupon_product['DimensionRef'] = '';
				}
			}else{
				$qbo_coupon_product['DimensionRef'] = '';
				if ($_has_map && !empty($map_data['dimension_id'])) {
					$this->record_txn_dimension_id((string) $map_data['dimension_id']);
				}
			}
		}
		$qbo_coupon_product['Description'] = 'Coupon: '.$wc_couponcode;
		$qbo_coupon_product['Description'] = $this->get_array_isset($qbo_coupon_product,'Description');
		return $qbo_coupon_product;
	}
	
	public function has_specific_coupon_mapping($wc_couponcode=''){
		if(empty($wc_couponcode)){
			return false;
		}
		global $wpdb;
		$wc_couponcode = $this->sanitize($wc_couponcode);
		$promo_data = $this->get_row($wpdb->prepare("SELECT `ID` FROM `".$wpdb->posts."` WHERE `post_type` = 'shop_coupon' AND `post_title` = %s",$wc_couponcode));
		if(!is_array($promo_data) || empty($promo_data)){
			return false;
		}
		$promo_id = (int) $promo_data['ID'];
		$map_data = $this->get_row($wpdb->prepare("SELECT `qbo_product_id` FROM `".$wpdb->prefix."mw_wc_qbo_sync_promo_code_product_map` WHERE `promo_id` = %s AND `qbo_product_id` > 0",$promo_id));
		return (is_array($map_data) && !empty($map_data));
	}

	/**/
	public function get_woo_ord_number_from_order($order_id,$invoice_data=array()){
		$o_num = '';
		$order_id = (int) $order_id;
		
		$onk_f = '';
		if($order_id > 0){
			//
			global $wpdb;
			if (!$this->is_valid_order_hpos($order_id)) {
				return '';
			}
			
			# Enabled via the new Settings > Order toggle OR the legacy Compatibility toggle (backward compatible, no migration).
			if($this->is_wc_custom_order_number_enabled()){
				//woocommerce-sequential-order-numbers
				if($this->is_plugin_active('woocommerce-sequential-order-numbers-pro','',true)){
					$onk_f = '_order_number_formatted';
				}

				if($this->is_only_plugin_active('woocommerce-sequential-order-numbers')){
					$onk_f = '_order_number';
				}

				//Sequential Order Number for WooCommerce by WebToffee
				if(empty($onk_f) && ($this->is_plugin_active('wt-woocommerce-sequential-order-numbers') || $this->is_plugin_active('wt-advanced-order-number'))){
					$onk_f = '_order_number';
				}

				$ak = '';
				if($this->is_plugin_active('custom-order-numbers-for-woocommerce')){					
					$onk_f = '_alg_wc_custom_order_number';
					$ak = '_alg_wc_full_custom_order_number';
				}
				
				if(empty($onk_f) && !empty($this->get_option('mw_wc_qbo_sync_compt_p_wconmkn'))){
					$onk_f = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
				}
				
				if(!empty($onk_f)){
					$ton = '';
					if(is_array($invoice_data) && !empty($invoice_data) && isset($invoice_data[$onk_f])){						
						if(!empty($ak)){
							if(isset($invoice_data[$ak])){
								$ton = $invoice_data[$ak];
							}else{
								$ton = $this->get_order_meta_hpos($order_id,$ak,true);
							}							
						}

						$o_num = $invoice_data[$onk_f];
					}else{
						if(!empty($ak)){$ton = $this->get_order_meta_hpos($order_id,$ak,true);}
						$o_num = $this->get_order_meta_hpos($order_id,$onk_f,true);
					}
					
					if(!empty($ton)){
						$o_num = $ton;
					}
					
					if($o_num!=''){
						$o_num = trim($o_num);
					}					
				}

				if(empty($o_num)){
					$o_num = apply_filters( 'woocommerce_order_number', $order_id, wc_get_order($order_id) );
				}
			}
		}
		
		return $o_num;
	}

	//11-04-2017
	public function get_wc_order_details_from_order($order_id,$order){
		global $wpdb;
		$order_id = (int) $order_id;
		// Reset per-call failure tracking.
		$this->line_item_failures = array();
		$this->_first_txn_dimension_id = '';
		if($order_id && is_object($order) && !empty($order)){
			//$this->_p($order);
			$order_meta = $this->get_all_order_meta_hpos($order_id);
			//$this->_p($order_meta);
			$invoice_data = array();
			$invoice_data['wc_inv_id'] = $order_id;
			$invoice_data['wc_inv_num'] = '';
			
			/**/
			$invoice_data['wc_inv_num'] = $this->get_woo_ord_number_from_order($order_id);
			
			$invoice_data['order_type'] = '';

			$order_date = $this->get_hpos_order_date($order);

			//17-07-2017
			if($this->option_checked('mw_wc_qbo_sync_qbo_push_invoice_date')){
				//New - HPOS-compatible initial date retrieval
				$qodfv = $order_date;
				$qb_ord_df = $this->get_option('mw_wc_qbo_sync_qb_ord_df_val');
				
				if($qb_ord_df == 'd_o_s'){$qodfv = $this->now('Y-m-d');}
				
				if($qb_ord_df == 'o_p_d'){
					$qodfv = (is_array($order_meta) && isset($order_meta['_paid_date'][0]) && !empty($order_meta['_paid_date'][0]))?$order_meta['_paid_date'][0]:$qodfv;
				}
				
				if($qb_ord_df == 'o_c_d'){
					$qodfv = (is_array($order_meta) && isset($order_meta['_completed_date'][0]) && !empty($order_meta['_completed_date'][0]))?$order_meta['_completed_date'][0]:$qodfv;
				}
				
				$invoice_data['wc_inv_date'] = $qodfv;
				$invoice_data['wc_inv_due_date'] = $qodfv;
				
				$invoice_data['wc_inv_date_ori'] = $order_date;
				$invoice_data['wc_inv_due_date_ori'] = $order_date;
			}else{
				$invoice_data['wc_inv_date'] = $order_date;
				$invoice_data['wc_inv_due_date'] = $order_date;
			}
			
			//$invoice_data['customer_message'] = $order->post_excerpt;
			$invoice_data['customer_note'] = method_exists( $order, 'get_customer_note' ) ? $order->get_customer_note() : $order->post_excerpt;
			$invoice_data['order_status'] = $this->get_hpos_order_status($order);
			
			$wc_cus_id = isset($order_meta['_customer_user'][0])?(int) $order_meta['_customer_user'][0]:0;
			$invoice_data['wc_cus_id'] = $wc_cus_id;
			$invoice_data['wc_customerid'] = $wc_cus_id;


			if(is_array($order_meta) && !empty($order_meta)){
				foreach ($order_meta as $key => $value){
					$omv = ($value[0])?$value[0]:'';
					if($key == '_wcpay_intent_currency' && !empty($omv)){
						$omv = strtoupper($omv);
					}

					$invoice_data[$key] = $omv;
				}
			}

			$wc_oi_table = $wpdb->prefix.'woocommerce_order_items';
			$wc_oi_table = esc_sql($wc_oi_table);
			$wc_oi_meta_table = $wpdb->prefix.'woocommerce_order_itemmeta';
			$wc_oi_meta_table = esc_sql($wc_oi_meta_table);
			
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			$order_items = $this->get_data($wpdb->prepare("SELECT * FROM {$wc_oi_table} WHERE `order_id` = %d ORDER BY order_item_id ASC ",$order_id));
			//$this->_p($order_items);
			$line_items = $used_coupons = $tax_details = $shipping_details = array();
			$dc_gt_fees = array();
			//
			$pw_gift_card = array();
			$gift_card = array();
			if(is_array($order_items) && !empty($order_items)){
				foreach($order_items as $oi){
					$order_item_id = (int) $oi['order_item_id'];
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
					$oi_meta = $this->get_data($wpdb->prepare("SELECT * FROM {$wc_oi_meta_table} WHERE `order_item_id` = %d ",$order_item_id));
					//$this->_p($oi_meta);
					$om_arr = array();
					if(is_array($oi_meta) && !empty($oi_meta)){
						foreach($oi_meta as $om){
							$om_arr[$om['meta_key']] = $om['meta_value'];
						}
					}

					$om_arr['name'] = $oi['order_item_name'];
					$om_arr['type'] = $oi['order_item_type'];

					if($oi['order_item_type']=='line_item'){
						$om_arr['order_item_id'] = $order_item_id;
						$line_items[] = $om_arr;
					}

					if($oi['order_item_type']=='coupon'){
						$used_coupons[] = $om_arr;
					}

					if($oi['order_item_type']=='shipping'){
						if(isset($om_arr['name'])){
							$om_arr['name'] = $this->get_array_isset($om_arr,'name');
						}
						$shipping_details[] = $om_arr;
					}

					if($oi['order_item_type']=='tax'){
						if(isset($om_arr['label'])){
							$om_arr['label'] = $this->get_array_isset($om_arr,'label');
						}
						$tax_details[] = $om_arr;
					}
					
					if($oi['order_item_type'] == 'shipping_option'){
						if(isset($om_arr['name'])){
							$om_arr['name'] = $this->get_array_isset($om_arr,'name');
						}
						
						$om_arr['_line_total'] = $om_arr['cost'];
						$om_arr['_line_tax'] = $om_arr['tax_amount'];
						if($om_arr['total_tax']){
							$om_arr['_line_tax'] = $om_arr['total_tax'];
						}
						
						$dc_gt_fees[] = $om_arr;
					}

					if($this->option_checked('mw_wc_qbo_sync_compt_np_oli_fee_sync') && ($oi['order_item_type']=='fee')){
						if(isset($om_arr['name'])){
							$om_arr['name'] = $this->get_array_isset($om_arr,'name');
						}
						
						$dc_gt_fees[] = $om_arr;
					}
					
					/**/
					if($this->option_checked('mw_wc_qbo_sync_compt_pwwgc_gpc_ed')){
						if($oi['order_item_type']=='pw_gift_card'){
							if(isset($om_arr['name'])){
								$om_arr['name'] = $this->get_array_isset($om_arr,'name');
							}
							$pw_gift_card[] = $om_arr;
						}
					}
					
					/**/
					if($this->option_checked('mw_wc_qbo_sync_compt_wgcp_gpc_ed')){
						if($oi['order_item_type']=='gift_card'){
							if(isset($om_arr['name'])){
								$om_arr['name'] = $this->get_array_isset($om_arr,'name');
							}
							$gift_card[] = $om_arr;
						}
					}
				}
			}

			//12-06-2017
			$acof_txt='';
			if($this->is_plugin_active('woocommerce-admin-custom-order-fields') && $this->option_checked('mw_wc_qbo_sync_compt_p_wacof')){
				$mw_wc_qbo_sync_compt_p_wacof_m_field = (int) $this->get_option('mw_wc_qbo_sync_compt_p_wacof_m_field');
				$mw_wc_qbo_sync_compt_acof_wf_qi_map = $this->get_option('mw_wc_qbo_sync_compt_acof_wf_qi_map');
				if($mw_wc_qbo_sync_compt_acof_wf_qi_map!=''){
					$mw_wc_qbo_sync_compt_acof_wf_qi_map = is_string($mw_wc_qbo_sync_compt_acof_wf_qi_map) ? unserialize($mw_wc_qbo_sync_compt_acof_wf_qi_map) : $mw_wc_qbo_sync_compt_acof_wf_qi_map;
				}
				if($mw_wc_qbo_sync_compt_p_wacof_m_field && is_array($mw_wc_qbo_sync_compt_acof_wf_qi_map) && !empty($mw_wc_qbo_sync_compt_acof_wf_qi_map)){
					if(isset($invoice_data['_wc_acof_'.$mw_wc_qbo_sync_compt_p_wacof_m_field])){
						$acof_txt = $invoice_data['_wc_acof_'.$mw_wc_qbo_sync_compt_p_wacof_m_field];
						$acof_txt = trim($acof_txt);
					}
				}
			}

			$qbo_inv_items = array();
			$lis_arr = array();
			//$this->_p($line_items);
			if(is_array($line_items) && !empty($line_items)){
				foreach ( $line_items as $item ) {
					$product_data = array();
					foreach($item as $key=>$val){
						if($this->start_with($key,'_') && $key != '_qty'){
							$key = substr($key,1);
						}
						$product_data[$key] = $val;
					}
					
					/**/
					if(!$product_data['_qty']){$product_data['_qty'] = 1;}
					
					//$product_data['unit_price'] = ($product_data['line_subtotal']/$product_data['_qty']);
					
					$l_up = (floatval($product_data['line_subtotal'])/floatval($product_data['_qty']));
					
					#New
					$use_lt_if_ist_l_item = $this->option_checked('mw_wc_qbo_sync_use_lt_if_ist_l_item');
					$skip_ltgc = false;
					
					$_cart_discount = $this->get_array_isset($invoice_data,'_cart_discount',0);
					if($_cart_discount > 0){
						$use_lt_if_ist_l_item = false;
					}
					
					if($use_lt_if_ist_l_item){
						if($product_data['line_total'] > $product_data['line_subtotal'] || $skip_ltgc){
							$l_up = (floatval($product_data['line_total'])/floatval($product_data['_qty']));
						}						
					}
					
					//
					if($this->option_checked('mw_wc_qbo_sync_no_ad_discount_li')){
						if($product_data['line_total']<$product_data['line_subtotal']){
							$l_up = (floatval($product_data['line_total'])/floatval($product_data['_qty']));
						}
					}
					
					//$l_up = $this->qbo_limit_decimal_points($l_up);
					$l_up = $this->trim_after_decimal_place($l_up,7);
					$product_data['unit_price'] = $l_up;
					
					if($this->wacs_base_cur_enabled()){
						$product_data['unit_price_base_currency'] = $product_data['unit_price'];
						if(isset($product_data['line_subtotal_base_currency'])){
							$l_up_bc = (floatval($product_data['line_subtotal_base_currency'])/floatval($product_data['_qty']));
							#New
							if($use_lt_if_ist_l_item){
								if($product_data['line_total_base_currency'] > $product_data['line_subtotal_base_currency'] || $skip_ltgc){
									$l_up_bc = (floatval($product_data['line_total_base_currency'])/floatval($product_data['_qty']));
								}
							}
							
							//
							if($this->option_checked('mw_wc_qbo_sync_no_ad_discount_li')){
								if($product_data['line_total_base_currency']<$product_data['line_subtotal_base_currency']){
									$l_up_bc = (floatval($product_data['line_total_base_currency'])/floatval($product_data['_qty']));
								}
							}
							
							//$l_up_bc = $this->qbo_limit_decimal_points($l_up_bc);
							$l_up_bc = $this->trim_after_decimal_place($l_up_bc,7);
							$product_data['unit_price_base_currency'] = $l_up_bc;
						}
					}
					
					$mqi_fwi = $this->get_mapped_qbo_items_from_wc_items($product_data,false,$acof_txt,$tax_details,$invoice_data);
					if(is_array($mqi_fwi) && !empty($mqi_fwi)){
						$qbo_inv_items[] = $mqi_fwi;
						$lis_arr[] = $product_data['name'];
					}					
				}
			}

			$invoice_data['used_coupons'] = $used_coupons;

			$order_shipping_total = isset($order_meta['_order_shipping'][0])?$order_meta['_order_shipping'][0]:0;

			$invoice_data['shipping_details'] = $shipping_details;
			$invoice_data['order_shipping_total'] = $order_shipping_total;

			$invoice_data['tax_details'] = $tax_details;
			
			if($this->get_option('mw_wc_qbo_sync_qb_soli_sv') == 'atz_pn' && is_array($lis_arr) && !empty($lis_arr)){
				if(count($lis_arr) == count($qbo_inv_items)){
					asort($lis_arr);
					$tqii = array();
					foreach($lis_arr as $k => $v){
						$tqii[] = $qbo_inv_items[$k];
					}
					
					$qbo_inv_items = $tqii;
				}
			}			
			
			$invoice_data['qbo_inv_items']      = $qbo_inv_items;
			$invoice_data['failed_items']       = $this->line_item_failures;

			$invoice_data['dc_gt_fees'] = $dc_gt_fees;
			
			$invoice_data['pw_gift_card'] = $pw_gift_card;
			
			$invoice_data['gift_card'] = $gift_card;
			
			/**/
			
			/*
			$order_notes = '';
			
			$on_tbl = $wpdb->prefix . 'comments';
			$on_q = $wpdb->prepare("SELECT * FROM {$on_tbl} WHERE  `comment_post_ID` = %d AND  `comment_type` LIKE  'order_note'",$order_id);
			$o_notes = $this->get_data($on_q);
			if(is_array($o_notes) && !empty($o_notes)){
				foreach($o_notes as $note){
					$note_st = strip_tags($note['comment_content']) . '(' . $note['comment_date'] . ')';
					$note_st = $this->get_array_isset(array('note_st'=>$note_st),'note_st','');
					if(!empty($note_st)){
						$note_st = $note_st . PHP_EOL;
					}
					$order_notes .= $note_st;
				}
			}
			if(!empty($order_notes)){
				$order_notes = rtrim($order_notes);
			}
			*/
			
			//$order_notes = $order->post_excerpt;			
			$order_notes = $this->get_array_isset($invoice_data,'customer_note','');
			$invoice_data['Order_Comments_Notes'] = $order_notes;
			
			#New			
			$oac = '';
			if(is_array($invoice_data['used_coupons']) && !empty($invoice_data['used_coupons'])){				
				foreach($invoice_data['used_coupons'] as $uc_k => $uc_v){
					if($uc_v['type'] == 'coupon' && !empty($uc_v['name'])){
						$oac .= $uc_v['name'].',';
					}
				}
				
				if(!empty($oac)){
					$oac = substr($oac,0,-1);
				}
			}
			
			$invoice_data['Order_All_Coupons'] = $oac;
			
			//$this->_p($invoice_data);
			//$this->add_wc_debug_log( $invoice_data, true, true, true );
			return $invoice_data;
		}
	}

	//
	public function get_plugin_db_tbl_list(){
		global $wpdb;
		$tl_q = "SHOW TABLES LIKE '{$wpdb->prefix}mw_wc_qbo_sync\_%'";
		$tbl_list = $this->get_data($tl_q);

		$p_tbls = array();
		if(is_array($tbl_list) && !empty($tbl_list)){
			foreach($tbl_list as $tl){
				if(is_array($tl) && !empty($tl)){
					$tl_v = current($tl);$tl_v = (string) $tl_v;$tl_v = trim($tl_v);
					if($tl_v!=''){
						$p_tbls[] = $tl_v;
					}
				}
			}
		}
		return $p_tbls;
	}
	public function db_check_get_fields_details($s_tbf_list=array()){
		$tb_f_list = array();
		$tbls = $this->get_plugin_db_tbl_list();
		if(is_array($tbls) && !empty($tbls)){
			foreach($tbls as $tln){
				$tcq = "SHOW COLUMNS FROM {$tln}";
				$tc_list = $this->get_data($tcq);
				$tc_tmp_arr = array();
				if(is_array($tc_list) && !empty($tc_list)){
					foreach($tc_list as $tc_l){
						$tc_tmp_arr[$tc_l['Field']] = $tc_l;
					}
				}
				//$this->_p($tc_list);
				$tb_f_list[$tln] = $tc_tmp_arr;
			}
		}
		//$this->_p($tbls);
		//$this->_p($tb_f_list);
		return $tb_f_list;
	}
	
	public function get_wc_booking_dtls($order_id){
		global $wpdb;
		$order_id = (int) $order_id;
		$booking_order_id = 0;
		$booking_order_p = $this->get_row($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_parent=%d AND post_type='wc_booking' ",$order_id));
		
		if(is_array($booking_order_p) && !empty($booking_order_p)){
			$booking_order_id = $booking_order_p['ID'];
		}		
		if($booking_order_id){
			$order_id = $booking_order_id;
			$order = get_post($order_id);
			if(is_object($order) && !empty($order)){
				$order_meta = $this->get_all_order_meta_hpos($order_id);
				$invoice_data = array();
				$invoice_data['wc_inv_id'] = $order_id;
				$invoice_data['wc_inv_num'] = '';
				
				$invoice_data['order_type'] = '';

				// HPOS-compatible date retrieval for booking orders
				$order_date = $this->get_hpos_order_date($order);
				$invoice_data['wc_inv_date'] = $order_date;
				$invoice_data['wc_inv_due_date'] = $order_date;
	
				$invoice_data['customer_note'] = method_exists( $order, 'get_customer_note' ) ? $order->get_customer_note() : $order->post_excerpt;
				$invoice_data['order_status'] = $this->get_hpos_order_status($order);
	
				$wc_cus_id = isset($order_meta['_customer_user'][0])?(int) $order_meta['_customer_user'][0]:0;
				$invoice_data['wc_cus_id'] = $wc_cus_id;
	
				if(is_array($order_meta) && !empty($order_meta)){
					foreach ($order_meta as $key => $value){
						$invoice_data[$key] = ($value[0])?$value[0]:'';
					}
				}
				
				return $invoice_data;
			}			
		}
	}	
	
	/*Void Invoice*/
	public function VoidInvoice($qbo_inv_id,$invoice_data,$chk_get_inv_id_from_qb=false){
		if($this->is_connected()){
			if(!$this->option_checked('mw_wc_qbo_sync_invoice_cancelled')){
				return false;
			}
			
			$qbo_inv_id = (int) $qbo_inv_id;			
			$wc_inv_id = $this->get_array_isset($invoice_data,'wc_inv_id',0);
			$wc_inv_num = $this->get_array_isset($invoice_data,'wc_inv_num','');			
			
			if(!$qbo_inv_id && $chk_get_inv_id_from_qb && $wc_inv_id>0){
				$qbo_inv_id = $this->get_qbo_invoice_id($wc_inv_id,$wc_inv_num);
			}
			
			if($qbo_inv_id>0 && $wc_inv_id>0){
				/*Full Refunded Order With QB Refund*/
				
				/*
				$order_status = $this->get_array_isset($invoice_data,'order_status','');				
				if($order_status == 'wc-refunded'){
					$refund_id = $this->get_woo_refund_id_from_order_id($wc_inv_id);
					if($refund_id && $this->if_refund_exists(array('wc_inv_id'=>$wc_inv_id,'refund_id'=>$refund_id))){
						return false;
					}
				}
				*/
				
				$refund_id = $this->get_woo_refund_id_from_order_id($wc_inv_id);
				if($refund_id){
					return false;
				}
				
				$wc_cus_id = $this->get_array_isset($invoice_data,'wc_cus_id','');
				$ord_id_num = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;
				
				if($this->if_sync_invoice($wc_inv_id,$wc_cus_id,$wc_inv_num)){
					$Context = $this->Context;
					$realm = $this->realm;
					$invoiceService = new QuickBooks_IPP_Service_Invoice();
					
					$log_title = "";
					$log_details = "";
					$log_status = 0;
					
					if ($resp = $invoiceService->void($Context, $realm, $qbo_inv_id)){
						$log_title.="Void Invoice - Order #$ord_id_num\n";
						$log_details.="Order #$ord_id_num has been marked void in QBO, QuickBooks Invoice ID is #$qbo_inv_id";
						$log_status = 1;
						$this->save_log($log_title,$log_details,'Invoice',$log_status,true,'Void');
						return true;
					}else{
						$res_err = $invoiceService->lastError($Context);
						$log_title.="Void Invoice Error Order #$ord_id_num\n";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Invoice',$log_status,true,'Void');
						return false;
					}
				}
			}
		}
	}
	
	/*Update Invoice*/
	public function UpdateInvoice($invoice_data){
		//$this->include_sync_functions('UpdateInvoice');
		$fn_name = 'UpdateInvoice';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	/*Update Estimate*/
	public function UpdateEstimate($invoice_data){
		//$this->include_sync_functions('UpdateEstimate');
		$fn_name = 'UpdateEstimate';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	//
	public function get_wc_bundle_line_item_up_from_oli($qbo_inv_items,$qbo_item_c){
		$up=0;
		if(is_array($qbo_inv_items) && !empty($qbo_inv_items) && is_array($qbo_item_c) && !empty($qbo_item_c)){
			$bundled_items = array();
			if(isset($qbo_item_c['bundled_items']) && !empty($qbo_item_c['bundled_items']) && $qbo_item_c['qbo_product_type'] == 'Group'){
				if(isset($qbo_item_c['bundle_cart_key']) && !empty($qbo_item_c['bundle_cart_key'])){
					$bundled_items = is_string($qbo_item_c['bundled_items']) ? unserialize($qbo_item_c['bundled_items']) : $qbo_item_c['bundled_items'];
				}				
			}
			foreach($qbo_inv_items as $qbo_item){
				if($qbo_item['qbo_product_type']!='Group' && isset($qbo_item['bundled_item_id']) && $qbo_item['bundled_item_id']>0){
					if(isset($qbo_item['bundle_cart_key']) && !empty($qbo_item['bundle_cart_key'])){
						if(is_array($bundled_items) && in_array($qbo_item['bundle_cart_key'],$bundled_items)){
							$up += floatval($qbo_item['UnitPrice'])*floatval($qbo_item['Qty']);
						}
					}					
				}
			}
			
			$up = $up/$qbo_item_c['Qty'];
		}		
		return $up;
	}
	
	//27-06-2017
	public function wc_get_wst_data($_wc_shipment_tracking_items){
		$wsti_data = array();
		if($_wc_shipment_tracking_items!=''){
			$_wc_shipment_tracking_items = is_string($_wc_shipment_tracking_items) ? unserialize($_wc_shipment_tracking_items) : $_wc_shipment_tracking_items;
			if(is_array($_wc_shipment_tracking_items) && !empty($_wc_shipment_tracking_items)){
				$wsti = $_wc_shipment_tracking_items[0];
				$tracking_provider = ($wsti['tracking_provider']!='')?$wsti['tracking_provider']:$wsti['custom_tracking_provider'];
				$tracking_number = $wsti['tracking_number'];
				$date_shipped = $wsti['date_shipped'];
				if($date_shipped!=''){
					$date_shipped = date('Y-m-d',$date_shipped);
				}
				$wsti_data['tracking_provider'] = $tracking_provider;
				$wsti_data['tracking_number'] = $tracking_number;
				$wsti_data['date_shipped'] = $date_shipped;
			}
		}
		return $wsti_data;
	}
	
	public function wc_get_wst_data_pro($wf_wc_shipment_source,$wf_wc_shipment_result){
		$is_ph_wst_pro = $this->is_plugin_active('ph-woocommerce-shipment-tracking','woocommerce-shipment-tracking');
		$wsti_data = array();
		if($wf_wc_shipment_source!='' && $wf_wc_shipment_result!=''){
			// Under HPOS order meta arrives already unserialized; unserialize( array ) is a TypeError.
			$wf_wc_shipment_source = maybe_unserialize( $wf_wc_shipment_source );
			$wf_wc_shipment_result = maybe_unserialize( $wf_wc_shipment_result );
			
			if(is_array($wf_wc_shipment_source) && !empty($wf_wc_shipment_source)){
				$tracking_number = $wf_wc_shipment_source['shipment_id_cs'];
				
				if(is_array($wf_wc_shipment_result) && !empty($wf_wc_shipment_result) && isset($wf_wc_shipment_result['tracking_info']) && is_array($wf_wc_shipment_result['tracking_info']) && !empty($wf_wc_shipment_result['tracking_info'])){
					$wsti = $wf_wc_shipment_result['tracking_info'][0];
					$tracking_number = $wsti['tracking_id'];
					
				}
				
				$tracking_provider = $wf_wc_shipment_source['shipping_service'];
				$date_shipped = $wf_wc_shipment_source['order_date'];					
				if($date_shipped!=''){
					//$date_shipped = date('Y-m-d',$date_shipped);
					if($is_ph_wst_pro){
						$date_shipped = date('Y-m-d',strtotime($date_shipped));
					}					
				}
				
				if($is_ph_wst_pro && !empty($tracking_provider)){
					$tracking_provider = $this->get_ph_wst_pro_s_service_name($tracking_provider);
				}				
				
				$wsti_data['tracking_provider'] = $tracking_provider;
				$wsti_data['tracking_number'] = $tracking_number;
				$wsti_data['date_shipped'] = $date_shipped;
				
			}
		}
		return $wsti_data;
	}
	
	private function get_ph_wst_pro_s_service_name($shipping_service){
		$ph_wst_ss_arr = array(
			'2go'=>'2GO',
			'abf-com'=>'ABF.com',
			'apc-overnight'=>'APC Overnight',
			'aramex'=>'Aramex',
			'asendia-usa'=>'ASENDIA (USA)',
			'asm-es'=>'ASM (ES)',
			'australian-post'=>'Australian Post',
			'averitt-express'=>'Averitt Express',
			'blue-dart'=>'Blue Dart',
			'bpost-belgium'=>'Bpost Belgium',
			'canada-post'=>'Canada Post',
			'canpar-courier'=>'Canpar Courier',
			'ceva-logistics'=>'CEVA Logistics',
			'colis-prive-adrexo'=>'Colis Prive (Adrexo)',
			'colissimo'=>'Colissimo',
			'collect'=>'Collect+',
			'con-way-freight'=>'Con-Way Freight',
			'correios'=>'Correios',
			'correos-express'=>'Correos Express',
			'courierpost'=>'CourierPost',
			'ctt-expresso'=>'CTT Expresso',
			'db-schenker'=>'DB Schenker',
			'deutsche-post-dhl'=>'Deutsche Post (DHL)',
			'dhl-cz'=>'DHL (CZ)',
			'dhl-express'=>'DHL Express',
			'dhl-global'=>'DHL Global',
			'dhl-intraship-de'=>'DHL Intraship (DE)',
			'dhl-parcel-belgium'=>'DHL Parcel Belgium',
			'dhl-usa'=>'DHL USA',
			'dpd-cz'=>'DPD (CZ)',
			'dpd-de'=>'dpd (DE)',
			'dpd-nl'=>'DPD (NL)',
			'dsv'=>'DSV',
			'estes-express'=>'ESTES Express',
			'fastway-couriers'=>'Fastway Couriers',
			'fedex'=>'FedEx',
			'fedex-sameday'=>'FedEx SameDay',
			'freightquote'=>'FreightQuote',
			'giaohangnhanh'=>'Giaohangnhanh',
			'globegistics'=>'Globegistics',
			'gojavas'=>'Gojavas',
			'hermesworld'=>'Hermesworld',
			'i-parcel-ups'=>'i-parcel (UPS)',
			'icc-world'=>'ICC World',
			'india-post'=>'India Post',
			'interlink-express-1'=>'Interlink Express (1)',
			'interlink-express-2'=>'Interlink Express (2)',
			'japan-post'=>'Japan Post',
			'la-poste'=>'La Poste',
			'lasership'=>'LaserShip',
			'mrw-es'=>'MRW (ES)',
			'myhermes-uk'=>'myHermes (UK)',
			'new-zealand-post'=>'New Zealand Post',
			'old-dominion'=>'Old Dominion',
			'ontrac'=>'OnTrac',
			'parcel-force'=>'Parcel Force',
			'pbt-couriers'=>'PBT Couriers',
			'post-ag'=>'Post AG',
			'posta-cz'=>'Posta (CZ)',
			'posti'=>'Posti',
			'postnl'=>'PostNL',
			'postnl-02'=>'PostNL (02)',
			'postnord'=>'Postnord',
			'ppl-cz'=>'PPL (CZ)',
			'purolator'=>'Purolator',
			'rl-carriers'=>'RL Carriers',
			'roadrunner'=>'Roadrunner',
			'royal-mail'=>'Royal Mail',
			'saia'=>'SAIA',
			'skynet-worldwide-express'=>'SkyNet Worldwide Express',
			'stamps-com-usps'=>'Stamps.com (USPS)',
			'the-professional-couriers'=>'The Professional Couriers',
			'tnt-consignment'=>'TNT (Consignment)',
			'tnt-reference'=>'TNT (Reference)',
			'tourline-express-es'=>'Tourline express (ES)',
			'uk-mail'=>'UK Mail',
			'united-states-postal-service-usps'=>'United States Postal Service (USPS)',
			'ups'=>'UPS',
			'yodel-direct'=>'Yodel Direct',
			'yrc-freight'=>'YRC Freight',
			'yrc-regional'=>'YRC Regional',
		);
		
		if(!empty($shipping_service) && isset($ph_wst_ss_arr[$shipping_service])){
			return $ph_wst_ss_arr[$shipping_service];
		}
		
		return $shipping_service;
	}
	
	/*Void SalesReceipt*/
	public function VoidSalesReceipt($qbo_sr_id,$invoice_data,$chk_get_sr_id_from_qb=false){
		if($this->is_connected()){
			if(!$this->option_checked('mw_wc_qbo_sync_invoice_cancelled')){
				return false;
			}
			
			$qbo_sr_id = (int) $qbo_sr_id;			
			$wc_inv_id = $this->get_array_isset($invoice_data,'wc_inv_id',0);
			$wc_inv_num = $this->get_array_isset($invoice_data,'wc_inv_num','');
			
			if(!$qbo_sr_id && $chk_get_sr_id_from_qb && $wc_inv_id>0){
				$qbo_sr_id = $this->get_qbo_salesreceipt_id($wc_inv_id,$wc_inv_num);
			}
			if($qbo_sr_id>0 && $wc_inv_id>0){
				/*Full Refunded Order With QB Refund*/
				
				/*
				$order_status = $this->get_array_isset($invoice_data,'order_status','');				
				if($order_status == 'wc-refunded'){
					$refund_id = $this->get_woo_refund_id_from_order_id($wc_inv_id);
					if($refund_id && $this->if_refund_exists(array('wc_inv_id'=>$wc_inv_id,'refund_id'=>$refund_id))){
						return false;
					}
				}
				*/
				
				$refund_id = $this->get_woo_refund_id_from_order_id($wc_inv_id);
				if($refund_id){
					return false;
				}
				
				$wc_cus_id = $this->get_array_isset($invoice_data,'wc_cus_id','');
				$ord_id_num = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;
				
				if($this->if_sync_invoice($wc_inv_id,$wc_cus_id,$wc_inv_num)){
					$Context = $this->Context;
					$realm = $this->realm;
					$SalesReceiptService = new QuickBooks_IPP_Service_SalesReceipt();
					
					$log_title = "";
					$log_details = "";
					$log_status = 0;
					
					if ($resp = $SalesReceiptService->void($Context, $realm, $qbo_sr_id)){
						$log_title.="Void SalesReceipt - Order #$ord_id_num\n";
						$log_details.="Order #$ord_id_num has been marked void in QBO, QuickBooks SalesReceipt ID is #$qbo_sr_id";
						$log_status = 1;
						$this->save_log($log_title,$log_details,'Invoice',$log_status,true,'Void');
						return true;
					}else{
						$res_err = $SalesReceiptService->lastError($Context);
						$log_title.="Void SalesReceipt Error Order #$ord_id_num\n";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Invoice',$log_status,true,'Void');
						return false;
					}
				}
			}
		}
	}
	
	public function VoidEstimate($qbo_est_id,$invoice_data,$chk_get_sr_id_from_qb=false){
		if($this->is_connected()){
			if(!$this->option_checked('mw_wc_qbo_sync_invoice_cancelled')){
				return false;
			}
			
			$qbo_est_id = (int) $qbo_est_id;			
			$wc_inv_id = $this->get_array_isset($invoice_data,'wc_inv_id',0);
			$wc_inv_num = $this->get_array_isset($invoice_data,'wc_inv_num','');
			
			if(!$qbo_est_id && $chk_get_sr_id_from_qb && $wc_inv_id>0){
				$qbo_est_id = $this->get_qbo_estimate_id($wc_inv_id,$wc_inv_num);
			}
			if($qbo_est_id>0 && $wc_inv_id>0){
				/*Full Refunded Order With QB Refund*/
				
				/*
				$order_status = $this->get_array_isset($invoice_data,'order_status','');
				if($order_status == 'wc-refunded'){
					$refund_id = $this->get_woo_refund_id_from_order_id($wc_inv_id);
					if($refund_id && $this->if_refund_exists(array('wc_inv_id'=>$wc_inv_id,'refund_id'=>$refund_id))){
						return false;
					}
				}
				*/
				
				$refund_id = $this->get_woo_refund_id_from_order_id($wc_inv_id);
				if($refund_id){
					return false;
				}
				
				$wc_cus_id = $this->get_array_isset($invoice_data,'wc_cus_id','');
				$ord_id_num = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;
				
				if($this->if_sync_invoice($wc_inv_id,$wc_cus_id,$wc_inv_num)){
					$Context = $this->Context;
					$realm = $this->realm;
					$EstimateService = new QuickBooks_IPP_Service_Estimate();
					
					$log_title = "";
					$log_details = "";
					$log_status = 0;
					
					if ($resp = $EstimateService->void($Context, $realm, $qbo_est_id)){
						$log_title.="Void Estimate - Order #$ord_id_num\n";
						$log_details.="Order #$ord_id_num has been marked void in QBO, QuickBooks Estimate ID is #$qbo_est_id";
						$log_status = 1;
						$this->save_log($log_title,$log_details,'Invoice',$log_status,true,'Void');
						return true;
					}else{
						$res_err = $EstimateService->lastError($Context);
						$log_title.="Void Estimate Error Order #$ord_id_num\n";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Invoice',$log_status,true,'Void');
						return false;
					}
				}
			}
		}
	}
	
	/**/
	public function UpdateSalesReceipt($invoice_data){
		//$this->include_sync_functions('UpdateSalesReceipt');
		$fn_name = 'UpdateSalesReceipt';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	//27-04-2017
	public function wc_get_sm_data_from_method_id_str($method_id='',$key=''){
		$shipping_method = $method_id;
		if($method_id!=''){
			if(strpos( $method_id, ':' ) !== false){
				$shipping_method = substr($method_id, 0, strpos($method_id, ":"));
			}else{
				$sm_arr = explode('_',$method_id);
				if(is_array($sm_arr) && count($sm_arr)>2){
					$sm_count = count($sm_arr);

					$sm_id_index = (int) ($sm_count-2);
					$sm_id = 0;
					if(isset($sm_arr[$sm_id_index]) && is_numeric($sm_arr[$sm_id_index])){
						$sm_id = (int) $sm_arr[$sm_id_index];
						unset($sm_arr[$sm_id_index]);
					}


					$sm_reg_id_index = (int) ($sm_count-1);
					$sm_reg_id = 0;
					if(isset($sm_arr[$sm_reg_id_index]) && is_numeric($sm_arr[$sm_reg_id_index])){
						$sm_reg_id = (int) $sm_arr[$sm_reg_id_index];
						unset($sm_arr[$sm_reg_id_index]);
					}
					$shipping_method = implode('_',$sm_arr);
				}
			}
		}
		return $shipping_method;
	}
	
	public function get_cf_map_data($id_val=false){
		$rd = array();
		global $wpdb;
		$cmd = $this->get_tbl($wpdb->prefix.'mw_wc_qbo_sync_wq_cf_map');
		if(is_array($cmd) && !empty($cmd)){
			foreach($cmd as $row){
				if(!$id_val){
					$mk = $row['wc_field'].'____'.$row['id'];
					$rd[$mk] = $row['qb_field'];
					$rd[$mk.'_ext_data'] = $row['ext_data'];
				}else{
					$rd[$row['id']] = $row['wc_field'];
				}
			}
		}
		return $rd;
	}
	
	public function get_woo_field_fm_cmd($mkf,$id_f_m){
		if(is_array($id_f_m) && !empty($id_f_m) && !empty($mkf)){
			$mkf_a = explode('____',$mkf);
			if(is_array($mkf_a) && !empty($mkf_a)){
				$ac = count($mkf_a);
				if($ac > 1){
					$lv = $ac- 1;					
					if(strpos($mkf_a[$lv], '_ext_data')===false){
						$mkf_a_lv = str_replace('_','',$mkf_a[$lv]);
						$fm_id =  (int) $mkf_a_lv;
						if($fm_id > 0 && isset($id_f_m[$fm_id])){
							$mkf = str_replace('____'.$fm_id,'',$mkf);						
						}
					}
				}				
			}
		}
		return $mkf;
	}
	
	public function get_cf_cmd_concat_k($wk,$cfm_iv){
		if(!empty($wk) && is_array($cfm_iv) && !empty($cfm_iv)){
			$a_k = array_search($wk,$cfm_iv);
			if($a_k){
				return $wk.'____'.$a_k;
			}
		}
		return $wk;
	}
	
	public function get_shipping_details_from_order_data($invoice_data){
		$sd='';
		if($this->get_array_isset($invoice_data,'_shipping_first_name','',true)!=''){
			$_shipping_first_name = $this->get_array_isset($invoice_data,'_shipping_first_name','',true);
			$_shipping_last_name = $this->get_array_isset($invoice_data,'_shipping_last_name','',true);

			$_shipping_company = $this->get_array_isset($invoice_data,'_shipping_company','',true);

			$_shipping_address_1 = $this->get_array_isset($invoice_data,'_shipping_address_1','',true);
			$_shipping_address_2 = $this->get_array_isset($invoice_data,'_shipping_address_2','',true);

			$_shipping_city = $this->get_array_isset($invoice_data,'_shipping_city','',true);
			$_shipping_country = $this->get_array_isset($invoice_data,'_shipping_country','',true);
			$country = $this->get_country_name_from_code($_shipping_country);

			$_shipping_state = $this->get_array_isset($invoice_data,'_shipping_state','',true);
			$_shipping_postcode = $this->get_array_isset($invoice_data,'_shipping_postcode','',true);

			$sd = $_shipping_first_name.' '.$_shipping_last_name.PHP_EOL;
			$sd.=$_shipping_company.PHP_EOL;

			$sd.=$_shipping_address_1.PHP_EOL;
			$sd.=$_shipping_address_2.PHP_EOL;

			$sd.=$_shipping_city.', '.$_shipping_state.' '.$_shipping_postcode.PHP_EOL;
			if($_shipping_country!=$country){
				$sd.=$country.' ('.$_shipping_country.')';
			}else{
				$sd.=$country;
			}
		}
		return $sd;
	}
	
	/*Not in Use*/
	private function include_sync_functions($fn_name){
		/*
		$fn_name = trim($fn_name);
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
		*/
	}
	
	/*Add Invoice*/
	public function AddInvoice($invoice_data){		
		//$this->include_sync_functions('AddInvoice');
		$fn_name = 'AddInvoice';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){				
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	/*Add Estimate*/
	public function AddEstimate($invoice_data){
		//$this->include_sync_functions('AddEstimate');
		$fn_name = 'AddEstimate';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){				
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	/*Add AddPurchaseOrder*/
	public function AddPurchaseOrder($invoice_data){
		//$this->include_sync_functions('AddPurchaseOrder');
		$fn_name = 'AddPurchaseOrder';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){				
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function cfm_ft_ev_pv($wcf_val,$wcfm_ext_data){
		if(!empty($wcf_val) && !empty($wcfm_ext_data)){
			$wcfm_ext_data = is_string($wcfm_ext_data) ? unserialize($wcfm_ext_data) : $wcfm_ext_data;
			if(is_array($wcfm_ext_data) && !empty($wcfm_ext_data)){
				if(isset($wcfm_ext_data['field_type']) && isset($wcfm_ext_data['ext_val'])){
					if(!empty($wcfm_ext_data['field_type']) && !empty($wcfm_ext_data['ext_val'])){
						if($wcfm_ext_data['field_type'] == 'Date'){
							$df_val = '';
							$df = $wcfm_ext_data['ext_val'];
							/*
							if($df == 'yyyy-mm-dd' || $df == 'yyyy/mm/dd'){
								$ek = ($df == 'yyyy-mm-dd')?'-':'/';
								$wcf_val_a = explode($ek,$wcf_val);
								if(is_array($wcf_val_a) && count($wcf_val_a) == 3){
									$df_val = $wcf_val_a[0].'-'.$wcf_val_a[1].'-'.$wcf_val_a[2];
								}
							}
							
							if($df == 'dd-mm-yyyy' || $df == 'dd/mm/yyyy'){
								$ek = ($df == 'dd-mm-yyyy')?'-':'/';
								$wcf_val_a = explode($ek,$wcf_val);
								if(is_array($wcf_val_a) && count($wcf_val_a) == 3){
									$df_val = $wcf_val_a[2].'-'.$wcf_val_a[1].'-'.$wcf_val_a[0];
								}
							}
							
							if($df == 'mm-dd-yyyy' || $df == 'mm/dd/yyyy'){
								$ek = ($df == 'mm-dd-yyyy')?'-':'/';
								$wcf_val_a = explode($ek,$wcf_val);
								if(is_array($wcf_val_a) && count($wcf_val_a) == 3){
									$df_val = $wcf_val_a[2].'-'.$wcf_val_a[0].'-'.$wcf_val_a[1];
								}
							}
							*/
							
							$df = str_replace(array('dd','mm'),array('d','m'),$df);
							$yf = 'y';
							if (strpos($df, 'yyyy') !== false) {
								$yf = 'Y';
							}
							$df = str_replace(array('yyyy','yy'),$yf,$df);
							if (strpos($wcf_val, ':') !== false) {
								$df.= ' H:i';
							}
							
							$dto = DateTime::createFromFormat($df, $wcf_val);
							$df_val = ($dto)?$dto->format('Y-m-d'):'';
							
							if(!empty($df_val)){
								$wcf_val = $df_val;
							}
						}
					}
				}
			}
		}
		return $wcf_val;
	}

	public function add_txt_to_log_file($txt){
		if($txt!=''){
			$lof_file_path = MW_QBO_SYNC_LOG_DIR."mw-qbo-sync-log.log";
			if(file_exists($lof_file_path)){
				$f_ot = 'a';
				$log_file = fopen($lof_file_path, $f_ot);
				fwrite($log_file, "\n". $txt);
				fclose($log_file);
			}
		}
	}

	//20-03-2017
	public function add_qbo_item_obj_into_log_file($type,$wc_data,$item,$request='',$response='',$suc_log=false,$append=true){
		$is_log_allowed = false;
		if($this->option_checked('mw_wc_qbo_sync_err_add_item_obj_into_log_file') && !$suc_log){
			$is_log_allowed = true;
		}

		if($this->option_checked('mw_wc_qbo_sync_success_add_item_obj_into_log_file') && $suc_log){
			$is_log_allowed = true;
		}

		if($is_log_allowed && $type!='' && !empty($item) && !empty($wc_data)){
			$f_log_txt = '';
			$f_log_txt.=$type.' ('.$this->now('Y-m-d H:i:s').')'.PHP_EOL;

			$f_log_txt.="Woocommerce Data:".PHP_EOL;
			$f_log_txt.=print_r($wc_data,true).PHP_EOL;

			$f_log_txt.="QuickBooks Object:".PHP_EOL;
			$f_log_txt.=print_r($item,true).PHP_EOL;

			$f_log_txt.="Request:".PHP_EOL;
			$f_log_txt.=$request.PHP_EOL;

			$f_log_txt.="Response:".PHP_EOL;
			$f_log_txt.=$response.PHP_EOL;

			$f_ot = ($append)?'a':'w';

			$log_filename = ($suc_log)?'mw-qbo-sync-req-res-log.log':'mw-qbo-sync-log.log';
			//07-04-2017
			$log_file_path = MW_QBO_SYNC_LOG_DIR.$log_filename;
			if(file_exists($log_file_path) && (time()-filemtime($log_file_path)) > 86400){
				$f_ot = 'w';
			}

			$log_file = fopen(MW_QBO_SYNC_LOG_DIR.$log_filename, $f_ot);
			fwrite($log_file, "\n". $f_log_txt);
			fclose($log_file);
		}
	}

	//06-06-2017
	public function get_compt_map_dep_item_id($source){
		$mdp_id = 0;
		if($source!=''){
			$dpt_ma = $this->get_option('mw_wc_qbo_sync_compt_wchau_wf_qi_map');
			$wchau_options = get_option('wchau_options');
			if($dpt_ma && $wchau_options!=''){
				$dpt_ma = is_string($dpt_ma) ? unserialize($dpt_ma) : $dpt_ma;
				$wchau_options = explode(PHP_EOL,$wchau_options);
				if(is_array($dpt_ma) && !empty($dpt_ma) && is_array($wchau_options) && !empty($wchau_options)){
					$wchau_options = array_map('trim',$wchau_options);
					$dpt_ma = array_map('trim',$dpt_ma);

					if(in_array($source,$wchau_options)){
						foreach($dpt_ma as $k => $dp){
							$k = base64_decode($k);
							if($source==$k){
								$mdp_id = (int) $dp;
								break;
							}
						}
					}else{
						foreach($dpt_ma as $k => $dp){
							$k = base64_decode($k);
							if('Other'==$k || 'Others'==$k){
								$mdp_id = (int) $dp;
								break;
							}
						}
					}
				}
			}
		}
		return $mdp_id;
	}
	
	//22-02-2017	
	public function AddSalesReceipt($invoice_data){
		//$this->include_sync_functions('AddSalesReceipt');
		$fn_name = 'AddSalesReceipt';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function get_item_tax_rate($line_tax,$line_total,$item_id=0,$tax_class=''){
		$item_rate = round(ceil(($line_tax / $line_total)*100),2);
		//$item_rate = number_format(round((float)$item_rate,4),4);
		$item_rate = number_format((float)$item_rate, 4, '.', '');
		return $item_rate;
	}

	//16-05-2017
	public function get_qbo_tax_map_code_from_serl_line_tax_data($ltd,$l_type=''){
		$tr1_id = 0;
		$tr2_id = 0;
		if($ltd!=''){
			$ltd = is_string($ltd) ? unserialize($ltd) : $ltd;
			if(is_array($ltd) && !empty($ltd)){
				$ltd_arr = array();
				if($l_type=='shipping'){
					//22-05-2017
					if(isset($ltd['total']) && is_array($ltd['total']) && !empty($ltd['total'])){
						$ltd_arr = $ltd['total'];
					}else{
						$ltd_arr = $ltd;
					}
				}else{
					if(isset($ltd['total']) && is_array($ltd['total']) && !empty($ltd['total'])){
						$ltd_arr = $ltd['total'];
					}
					if(isset($ltd['subtotal']) && is_array($ltd['subtotal']) && !empty($ltd['subtotal'])){
						//$ltd_arr = $ltd['subtotal'];
					}
				}
				if(is_array($ltd_arr) && !empty($ltd_arr)){
					$i=1;
					foreach($ltd_arr as $k=>$v){
						if($i==1){
							$tr1_id = (int) $k;
						}
						if($i==2){
							$tr2_id = (int) $k;
						}
						$i++;
					}
				}
			}
		}
		if($tr1_id>0 || $tr2_id>0){
			return $this->get_qbo_mapped_tax_code($tr1_id,$tr2_id);
		}
		return '';
	}
	
	public function get_qbo_mapped_tax_code($tax_rate_id,$tax_rate_id_2=0,$tax_details=array(),$invoice_data=array()){

		$qbo_tax_code = '';
		//$woocommerce_tax_based_on = $this->get_option('woocommerce_tax_based_on');

		/*
		if($woocommerce_tax_based_on=='billing'){
			$state = $this->get_array_isset($invoice_data,'_billing_state','',true);
			$country = $this->get_array_isset($invoice_data,'_billing_country','',true);
		}elseif($woocommerce_tax_based_on=='shipping'){
			$state = $this->get_array_isset($invoice_data,'_shipping_state','',true);
			$country = $this->get_array_isset($invoice_data,'_shipping_country','',true);
		}else{
			$base_location = wc_get_base_location();
			$state = $this->get_array_isset($base_location,'state','',true);
			$country = $this->get_array_isset($base_location,'country','',true);
		}
		*/

		global $wpdb;
		$tax_map_table = $wpdb->prefix.'mw_wc_qbo_sync_tax_map';
		$tax_map_table = esc_sql($tax_map_table);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name safely escaped above
		$tax_map_data = $this->get_row($wpdb->prepare("SELECT `qbo_tax_code` FROM ".$tax_map_table." WHERE `wc_tax_id` = %d AND `wc_tax_id_2` = %d ",$tax_rate_id,$tax_rate_id_2));
		//$this->_p($tax_map_data);
		if(is_array($tax_map_data) && !empty($tax_map_data)){
			$qbo_tax_code = $tax_map_data['qbo_tax_code'];
		}
		return $qbo_tax_code;
	}	
	
	public function get_per_line_tax_code_id($qbo_tax_code,$qbo_item,$tax_details,$qi_k=null,$qbo_inv_items=array(),$new_logic=true){		
		if(is_array($qbo_item) && is_array($tax_details)){
			$rate_arr = array();
			$rate_id = 0;$rate_id_2 = 0;
			$allow_zero_tax = true;
			if(isset($qbo_item['line_tax']) && ($qbo_item['line_tax'] > 0 || $allow_zero_tax) && isset($qbo_item['line_tax_data']) && !empty($qbo_item['line_tax_data'])){
				$line_tax_data = @unserialize($qbo_item['line_tax_data']);
				if(is_array($line_tax_data) && !empty($line_tax_data)){
					/*
					if(isset($line_tax_data['total']) && is_array($line_tax_data['total']) && !empty($line_tax_data['total'])){
						foreach($line_tax_data['total'] as $k => $v){
							$rate_id = (int) $k;
							break;
						}
					}
					*/
					
					if(isset($line_tax_data['total']) && is_array($line_tax_data['total']) && !empty($line_tax_data['total'])){
						foreach($line_tax_data['total'] as $k => $v){
							if(strlen($v) > 0){
								//$rate_id = (int) $k;
								//break;
								$rate_arr[] = (int) $k;
							}							
						}
					}
				}
			}
			
			/*
			if($rate_id > 0){
				$qtc = $this->get_qbo_mapped_tax_code($rate_id,0);
				if(!empty($qtc)){
					$qbo_tax_code = $qtc;
				}
			}
			*/
			
			if(is_array($rate_arr) && !empty($rate_arr)){
				$rate_id = $rate_arr[0];
				if(count($rate_arr) > 1){
					$rate_id_2 = $rate_arr[1];
				}
				
				$qtc = $this->get_qbo_mapped_tax_code($rate_id,$rate_id_2);
				if(!empty($qtc)){
					$qbo_tax_code = $qtc;
				}
			}
			
		}
		//$this->_p($qbo_tax_code,true);
		return $qbo_tax_code;
	}
	
	public function get_per_line_tax_code_from_shipping_line($qbo_tax_code,$qbo_item){
		$rate_arr = array();
		if(is_array($qbo_item) && !empty($qbo_item) && isset($qbo_item['taxes']) && !empty($qbo_item['taxes'])){
			$taxes = @unserialize($qbo_item['taxes']);
			if(is_array($taxes) && !empty($taxes)){
				if(isset($taxes['total']) && is_array($taxes['total']) && !empty($taxes['total'])){
					foreach($taxes['total'] as $k => $v){
						if(is_string($v) && strlen($v) > 0){
							$rate_arr[] = (int) $k;
						}
					}
				}
			}
		}

		if(!empty($rate_arr)){
			$rate_id   = $rate_arr[0];
			$rate_id_2 = count($rate_arr) > 1 ? $rate_arr[1] : 0;
			$qtc = $this->get_qbo_mapped_tax_code($rate_id, $rate_id_2);
			if(!empty($qtc)){
				$qbo_tax_code = $qtc;
			}
		}

		//$this->_p($qbo_tax_code,true);
		return $qbo_tax_code;
	}
	
	protected function check_wc_is_diff_tax_per_line($tax_details){
		//For Now
		return true;
		/*
		if(is_array($tax_details) && count($tax_details) > 1){
			if($tax_details[1]['tax_amount'] > 0 && $tax_details[1]['shipping_tax_amount'] == 0){
				return true;
			}
		}
		return false;
		*/
	}
	
	public function get_discounted_item_price($discount,$subtotal,$amount){
		$item_amount = $amount-($discount/($subtotal)*$amount);
		$item_amount = number_format((float)$item_amount, 4, '.', '');
		return $item_amount;
	}

	public function get_qbo_zero_rated_tax_code($country=''){
		if($country==''){
			$country = $this->get_qbo_company_info('country');
		}
		$qbo_tax_code = '';
		if($this->is_connected()){
			if($country=='US'){
				$qbo_tax_code = 'NON';
			}else{
				$qbo_tax_code = $this->get_option('mw_wc_qbo_sync_tax_rule');
			}
		}
		return $qbo_tax_code;
	}

	/**
	 * Works around a QuickBooks Online tax-engine change that went live on 2026-11-13:
	 * on a non-US company, a sales document that puts shipping in the QuickBooks
	 * Shipping field (the SHIPPING_ITEM_ID line) is refused with Error 6000 "QuickBooks
	 * encountered an error while calculating tax" unless it also carries a discount
	 * line. A $0.00 discount line is enough: QuickBooks accepts the document with the
	 * same totals and tax, and drops the zero line instead of storing it. Reproduced on
	 * Intuit's CA and UK sandbox companies for Invoice, Sales Receipt, Estimate and
	 * Refund Receipt, with and without "apply tax after discount".
	 *
	 * Intuit is rolling the change out gradually, so this is applied to every non-US
	 * document with a Shipping-field line and no discount line of its own; on a company
	 * without the change the $0.00 line is equally harmless. US companies are left alone.
	 * Turn it off with the mw_wc_qbo_sync_shipping_field_zero_discount filter.
	 *
	 * Call it last, right before the document is sent, so no tax or total calculation
	 * reads the added line.
	 *
	 * @param QuickBooks_IPP_Object $document            Invoice, SalesReceipt, Estimate or RefundReceipt.
	 * @param string                $qbo_company_country QuickBooks company country code.
	 * @return bool True when a $0.00 discount line was added.
	 */
	public function add_zero_discount_for_shipping_field( $document, $qbo_company_country ) {
		if ( ! $document instanceof QuickBooks_IPP_Object ) {
			return false;
		}

		$qbo_company_country = strtoupper( trim( (string) $qbo_company_country ) );
		if ( '' === $qbo_company_country || 'US' === $qbo_company_country ) {
			return false;
		}

		if ( ! apply_filters( 'mw_wc_qbo_sync_shipping_field_zero_discount', true, $document ) ) {
			return false;
		}

		// Read the lines straight from storage: the update functions unset lines by
		// index before re-adding them, so getLine(0..countLine()-1) can miss some.
		$read_lines = Closure::bind(
			function () {
				return isset( $this->_data['Line'] ) ? $this->_data['Line'] : array();
			},
			$document,
			'QuickBooks_IPP_Object'
		);
		$lines      = $read_lines();
		$lines      = is_array( $lines ) ? $lines : array( $lines );

		$has_shipping_field = false;
		foreach ( $lines as $line ) {
			if ( ! $line instanceof QuickBooks_IPP_Object ) {
				continue;
			}

			if ( 'DiscountLineDetail' === (string) $line->getDetailType() ) {
				return false;
			}

			$detail = $line->getSalesItemLineDetail();
			if ( $detail instanceof QuickBooks_IPP_Object && 'SHIPPING_ITEM_ID' === (string) $detail->getItemRef() ) {
				$has_shipping_field = true;
			}
		}

		if ( ! $has_shipping_field ) {
			return false;
		}

		$line = new QuickBooks_IPP_Object_Line();
		$line->setDetailType( 'DiscountLineDetail' );
		$line->setAmount( 0 );

		$discount_line_detail = new QuickBooks_IPP_Object_DiscountLineDetail();
		$discount_line_detail->setPercentBased( 'false' );
		$line->addDiscountLineDetail( $discount_line_detail );

		$document->addLine( $line );

		return true;
	}

	public function get_tax_type($prices_include_tax='no'){
		if($prices_include_tax=='yes'){
			//return 'TaxInclusive';
		}
		//return $this->get_option('mw_wc_qbo_sync_tax_format');
		if($this->get_option('woocommerce_prices_include_tax') == 'yes'){
			return 'TaxInclusive';
		}
		//return 'TaxExclusive';
		return 'TaxExcluded';
	}
	public function is_tax_inclusive($tax_type=''){
		$tax_type = ($tax_type=='')?$this->get_tax_type():$tax_type;
		return ($tax_type=='TaxInclusive')?true:false;
	}

	/*Get qbo currency rate by date*/
	public function get_qbo_cur_rate($source_cur,$date='',$target_car=''){
		$rate = 1;
		if($this->is_connected()){
			if($date==''){
			$date = $this->now('Y-m-d');
			}

			if($source_cur!=''){
				$Context = $this->Context;
				$realm = $this->realm;

				$ExchangeRateService = new QuickBooks_IPP_Service_ExchangeRate();
				$exchangerates = $ExchangeRateService->query($Context, $realm, "SELECT * FROM ExchangeRate WHERE SourceCurrencyCode = '$source_cur' AND AsOfDate = '$date' ");
				if(!$exchangerates){
					$yesterday = date('Y-m-d',strtotime("-1 days",strtotime($this->now())));
					$exchangerates = $ExchangeRateService->query($Context, $realm, "SELECT * FROM ExchangeRate WHERE SourceCurrencyCode = '$source_cur' AND AsOfDate = '$yesterday' ");
				}
				if($exchangerates && !empty($exchangerates)){
					$ExchangeRate = $exchangerates[0];
					if($ExchangeRate->countRate()){
						$rate = $ExchangeRate->getRate();
					}
				}else{
					//get qbo home currency rate from woocommerce
					if($target_car!=''){

					}
				}
			}
		}
		return $rate;
	}

	//07-04-2017
	public function AddRefund($refund_data){
		//$this->include_sync_functions('AddRefund');
		$fn_name = 'AddRefund';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function if_refund_exists($refund_data){
		//if($refund_data['refund_id'] == '23385' || $refund_data['wc_inv_id'] == '23376'){return false;}
		if($this->is_connected()){
			$wc_inv_id = (int) $this->get_array_isset($refund_data,'wc_inv_id',0);
			$wc_rfnd_id = (int) $this->get_array_isset($refund_data,'refund_id',0);
			//
			$wc_inv_num = $this->get_array_isset($refund_data,'wc_inv_num','');
			$ord_id_num = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;
			
			/*
			if($this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed')){
				$DocNumber = $this->get_order_meta_hpos($wc_inv_id,'_mw_qbo_sync_ord_doc_no',true);
				$DocNumber = trim($DocNumber);
				if(empty($DocNumber)){
					return false;
				}
				
				$ord_id_num = $DocNumber;
			}
			*/
			
			$Context = $this->Context;
			$realm = $this->realm;

			$_rfnd_is_qb_next_num = $this->option_checked('mw_wc_qbo_sync_use_qb_next_ord_num_iowon') && !$this->get_qbo_company_setting('is_custom_txn_num_allowed');
			$_rfnd_order_prefix   = ! $_rfnd_is_qb_next_num ? trim( $this->get_option('mw_wc_qbo_sync_order_doc_num_prefix') ) : '';
			$_rfnd_doc_number     = ( ! empty( $_rfnd_order_prefix ) ? $_rfnd_order_prefix : '' ) . $ord_id_num . '-' . $wc_rfnd_id;

			$RefundReceiptService = new QuickBooks_IPP_Service_RefundReceipt();
			$refund_obj = $RefundReceiptService->query($Context, $realm, "SELECT Id FROM RefundReceipt WHERE DocNumber = '{$_rfnd_doc_number}' ");
			if($refund_obj && !empty($refund_obj)){
				return true;
			}
		}
		return false;
	}
	
	public function if_sync_refund($refund_data){
		# Refund syncing is a paid-plan feature - not available on Launch
		if($this->is_plg_lc_p_l()){
			return false;
		}

		$a_chk_w_qbc = true;
		if($this->is_connected() || $a_chk_w_qbc){
			$manual = $this->get_array_isset($refund_data,'manual',false);
			if($manual){
				return true;
			}
			
			//$this->add_txt_to_log_file(print_r($refund_data,true));
			$_payment_method = $this->get_array_isset($refund_data,'_payment_method','',true);
			$_order_currency = $this->get_array_isset($refund_data,'_order_currency','',true);
			# Empty/unmapped payment methods fall back to the "Other" mapping. Refs Xero#78
			$pm_map_data = $this->get_pm_map_data_with_other_fallback($_payment_method,$_order_currency);
			//$this->add_txt_to_log_file(print_r($pm_map_data,true));
			$enable_refund = (int) $this->get_array_isset($pm_map_data,'enable_refund',0);
			if($enable_refund){
				return true;
			}
		}
		return false;
	}
	
	/**/
	public function get_qs_catch_all_order_ids(){
		$ra = array();
		if($this->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
			$qc_it = $this->get_option('mw_wc_qbo_sync_queue_cron_interval_time');
			$qc_it_m = 0;
			
			//
			$ilp = $this->is_plg_lc_p_l();
			if(empty($qc_it)){$qc_it = 'MWQBO_5min';}
	
			$oa_qit = $this->get_qb_queue_p_til();
			if(!isset($oa_qit[$qc_it])){$qc_it = 'MWQBO_5min';}
			
			if($ilp && $qc_it != 'MWQBO_60min'){
				$qc_it = 'MWQBO_60min';
			}
			
			//if($qc_it == 'MWQBO_5min'){$qc_it_m = 5;}
			if($qc_it == 'MWQBO_10min'){$qc_it_m = 10;}
			if($qc_it == 'MWQBO_30min'){$qc_it_m = 30;}
			if($qc_it == 'MWQBO_60min'){$qc_it_m = 60;}
			
			if(!$qc_it_m){
				$qc_it_m = 10;
			}
			$qc_it_m += 30;
			//$qc_it_m = 60*24*15;
			$wp_date_time_c = $this->now();
			$last_q_int_dt = date('Y-m-d H:i:s', strtotime("-{$qc_it_m} minutes", strtotime($wp_date_time_c)));
			if(!empty($last_q_int_dt)){
				if ($this->is_hpos_enabled()) {
					// HPOS-compatible implementation using direct SQL queries
					global $wpdb;
					// date_updated_gmt is UTC, but $wp_date_time_c is the site's local time. Comparing
					// the two shifted the window by the site's UTC offset: hours late west of UTC, and
					// entirely in the future east of UTC, so orders set outside wp-admin were synced
					// hours late or never. Build the HPOS window in UTC. The legacy branch below
					// compares local post_modified with local time and is already consistent (Refs #475).
					$now_gmt           = gmdate( 'Y-m-d H:i:s' );
					$last_q_int_dt_gmt = gmdate( 'Y-m-d H:i:s', time() - ( $qc_it_m * MINUTE_IN_SECONDS ) );
					$date_whr          = $wpdb->prepare( ' AND o.`date_updated_gmt` >= %s AND o.`date_updated_gmt` <= %s ', $last_q_int_dt_gmt, $now_gmt );

					$sql = "
					SELECT DISTINCT(o.id), o.status, o.date_updated_gmt, o.transaction_id
					FROM
					{$wpdb->prefix}wc_orders as o
					WHERE
					o.type = 'shop_order'
					AND o.status NOT IN('auto-draft','trash','draft')
					{$date_whr}
					";
					
					$orderby = 'o.date_updated_gmt ASC';
					$sql .= ' ORDER BY  '.$orderby;
					
					$q_data =  $this->get_data($sql);
					
					if(is_array($q_data) && !empty($q_data)){
						foreach($q_data as $ord){
							$order_id = (int) $ord['id'];
							$payment_id = 0;
							$transaction_id = $ord['transaction_id'];
							if(!empty($transaction_id)) {
								// For HPOS, since _transaction_id is stored directly in wc_orders table, 
								// not in meta table, use order_id as payment_id for compatibility
								$payment_id = $order_id;
							}
							
							$ra[] = array(
								'order_id' => $order_id,
								'payment_id' => $payment_id
							);
						}
					}
				} else {
					// Legacy implementation for backward compatibility
					global $wpdb;
					$date_whr = " AND p.`post_modified` >= '{$last_q_int_dt}' AND p.`post_modified` <= '{$wp_date_time_c}' ";
					
					$ext_join = '';
					$ext_whr = '';
					
					$sql = "
					SELECT DISTINCT(p.ID), p.post_status, p.post_modified
					FROM
					{$wpdb->prefix}posts as p
					{$ext_join}
					WHERE
					p.post_type = 'shop_order'
					AND p.post_status NOT IN('auto-draft','trash','draft')
					{$date_whr}
					{$ext_whr}
					";
					
					$orderby = 'p.post_modified ASC';
					$sql .= ' ORDER BY  '.$orderby;
					
					$q_data =  $this->get_data($sql);
					
					if(is_array($q_data) && !empty($q_data)){
						foreach($q_data as $ord){
							$order_id = (int) $ord['ID'];
							$payment_id = 0;
							$opmd = $this->get_row($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_transaction_id' AND post_id = %d ",$order_id));
							if(is_array($opmd) && !empty($opmd)){
								$payment_id = (int) $opmd['meta_id'];
							}
							
							$ra[] = array(
								'order_id' => $order_id,
								'payment_id' => $payment_id
							);
						}
					}
				}
			}
		}
		return $ra;
	}
	
	/**
	 * Deposit-query gateway condition (Refs #269). Modern WooCommerce Stripe
	 * (new checkout experience) registers each payment method as its own gateway
	 * id (stripe_bancontact, stripe_ideal, ...) and orders store that id in
	 * payment_method, so an exact match on the mapped 'stripe' row skips them.
	 * For 'stripe', also match the sub-gateways - except any sub-gateway with
	 * its own batch-enabled mapping row (handled by its own deposit iteration).
	 */
	public function get_deposit_gateway_match_whr($gateway, $column){
		$gateway = esc_sql($gateway);
		if($gateway != 'stripe'){
			return " AND {$column} = '{$gateway}' ";
		}
		global $wpdb;
		$not_in = '';
		$table = $wpdb->prefix.'mw_wc_qbo_sync_paymentmethod_map';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- only the trusted $wpdb->prefix-derived table name is interpolated; this query has no value placeholders
		$mapped_subs = $wpdb->get_col("SELECT DISTINCT `wc_paymentmethod` FROM `{$table}` WHERE `enable_payment` = 1 AND `qbo_account_id` > 0 AND `enable_batch` = 1 AND `wc_paymentmethod` LIKE 'stripe\_%'");
		if(is_array($mapped_subs) && !empty($mapped_subs)){
			$mapped_subs = array_map('esc_sql', $mapped_subs);
			$not_in = " AND {$column} NOT IN ('".implode("','", $mapped_subs)."')";
		}
		return " AND ({$column} = 'stripe' OR ({$column} LIKE 'stripe\_%'{$not_in})) ";
	}

	//11-05-2017
	public function get_wc_deposit_payment_list($date_whr,$gateway,$currency,$single_pmnt_id=0,$deposit_date_field='post_date'){
		// Check if HPOS is enabled and use appropriate method
		if ($this->is_hpos_enabled()) {
			return $this->get_wc_deposit_payment_list_hpos($date_whr,$gateway,$currency,$single_pmnt_id,$deposit_date_field);
		}
		
		// Legacy implementation for traditional post-based orders
		if($deposit_date_field == '_paid_date'){
			$date_whr = str_replace('`{date}`','pm9.meta_value',$date_whr);
		}elseif($deposit_date_field == '_completed_date'){
			$date_whr = str_replace('`{date}`','pm14.meta_value',$date_whr);
		}else{
			$date_whr = str_replace('`{date}`','p.post_date',$date_whr);
		}
		
		$single_pmnt_id = (int) $single_pmnt_id;
		$single_whr = ($single_pmnt_id)?" AND pm8.meta_id = '{$single_pmnt_id}' ":'';

		if($single_pmnt_id){
			$date_whr = '';
		}
		$dwfjt = 'LEFT';
		global $wpdb;
		$sql = "
		SELECT DISTINCT(p.ID) as order_id, p.post_status as order_status, p.post_date as order_date, pm3.meta_value as order_total, pm5.meta_value as customer_user, pm6.meta_value as order_currency,
		pm8.meta_id as payment_id, pm8.meta_value as transaction_id, pm9.meta_value as paid_date, pm14.meta_value as completed_date, pm10.meta_value as payment_method, pim.qbo_payment_id, pm12.meta_value as stripe_txn_fee, pm13.meta_value as paypal_txn_fee, pm11.meta_value as order_number_formatted, pm_con.meta_value as _alg_wc_custom_order_number
		FROM
		{$wpdb->prefix}posts as p
		LEFT JOIN ".$wpdb->postmeta." pm3
		ON ( pm3.post_id = p.ID AND pm3.meta_key =  '_order_total' )

		LEFT JOIN ".$wpdb->postmeta." pm5
		ON ( pm5.post_id = p.ID AND pm5.meta_key =  '_customer_user' )
		LEFT JOIN ".$wpdb->postmeta." pm6
		ON ( pm6.post_id = p.ID AND pm6.meta_key =  '_order_currency' )

		INNER JOIN ".$wpdb->postmeta." pm8
		ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_transaction_id' )
		{$dwfjt} JOIN ".$wpdb->postmeta." pm9
		ON ( pm9.post_id = p.ID AND pm9.meta_key =  '_paid_date' )
		
		{$dwfjt} JOIN ".$wpdb->postmeta." pm14
		ON ( pm14.post_id = p.ID AND pm14.meta_key =  '_completed_date' )
		
		INNER JOIN ".$wpdb->postmeta." pm10
		ON ( pm10.post_id = p.ID AND pm10.meta_key =  '_payment_method' )

		LEFT JOIN ".$wpdb->postmeta." pm12
		ON ( pm12.post_id = p.ID AND (pm12.meta_key =  'Stripe Fee' OR pm12.meta_key =  '_stripe_fee') )

		LEFT JOIN ".$wpdb->postmeta." pm13
		ON ( pm13.post_id = p.ID AND pm13.meta_key =  'PayPal Transaction Fee' )
		
		LEFT JOIN ".$wpdb->postmeta." pm11
		ON ( pm11.post_id = p.ID AND pm11.meta_key =  '_order_number_formatted' )
		
		LEFT JOIN ".$wpdb->postmeta." pm_con
		ON ( pm_con.post_id = p.ID AND pm_con.meta_key =  '_alg_wc_custom_order_number' )

		LEFT JOIN {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map pim ON ( pm8.meta_id = pim.wc_payment_id AND pim.is_wc_order = 0)
		WHERE
		p.post_type = 'shop_order'
		{$single_whr}
		AND pm8.meta_id > 0
		
		AND pm10.meta_value!=''
		{$this->get_deposit_gateway_match_whr($gateway, 'pm10.meta_value')}
		AND pm6.meta_value!=''
		AND pm6.meta_value = '{$currency}'
		{$date_whr}
		";
		//AND pm9.meta_value!=''
		//AND pm8.meta_value!=''

		$sql .='GROUP BY pm8.meta_id';

		$orderby = '(pm9.meta_value IS NULL) DESC, p.ID DESC';
		$sql .= ' ORDER BY  '.$orderby;


		//echo $sql;
		return $this->get_data($sql);
	}
	
	public function get_wc_deposit_sr_order_list($date_whr,$gateway,$currency,$single_ord_id=0,$deposit_date_field='post_date'){
		// Check if HPOS is enabled and use appropriate method
		if ($this->is_hpos_enabled()) {
			return $this->get_wc_deposit_sr_order_list_hpos($date_whr, $gateway, $currency, $single_ord_id, $deposit_date_field);
		}
		
		// Legacy implementation for traditional wp_posts/wp_postmeta tables
		if($deposit_date_field == '_paid_date'){
			$date_whr = str_replace('`{date}`','pm9.meta_value',$date_whr);
		}elseif($deposit_date_field == '_completed_date'){
			$date_whr = str_replace('`{date}`','pm14.meta_value',$date_whr);
		}else{
			$date_whr = str_replace('`{date}`','p.post_date',$date_whr);
		}
		
		$single_ord_id = (int) $single_ord_id;
		$single_whr = ($single_ord_id)?" AND p.ID={$single_ord_id} ":'';
		
		if($single_ord_id){
			$date_whr = '';
		}
		$dwfjt = 'LEFT';
		global $wpdb;
		$sql = "
		SELECT DISTINCT(p.ID) as order_id, p.post_status as order_status, p.post_date as order_date, pm3.meta_value as order_total, pm5.meta_value as customer_user, pm6.meta_value as order_currency,
		pm8.meta_id as payment_id, pm8.meta_value as transaction_id, pm9.meta_value as paid_date, pm14.meta_value as completed_date, pm10.meta_value as payment_method, pim.qbo_payment_id, pm12.meta_value as stripe_txn_fee, pm13.meta_value as paypal_txn_fee, pm11.meta_value as order_number_formatted, pm_con.meta_value as _alg_wc_custom_order_number
		FROM
		{$wpdb->prefix}posts as p
		LEFT JOIN ".$wpdb->postmeta." pm3
		ON ( pm3.post_id = p.ID AND pm3.meta_key =  '_order_total' )
		
		LEFT JOIN ".$wpdb->postmeta." pm5
		ON ( pm5.post_id = p.ID AND pm5.meta_key =  '_customer_user' )
		LEFT JOIN ".$wpdb->postmeta." pm6
		ON ( pm6.post_id = p.ID AND pm6.meta_key =  '_order_currency' )
		
		INNER JOIN ".$wpdb->postmeta." pm8
		ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_transaction_id' )
		{$dwfjt} JOIN ".$wpdb->postmeta." pm9
		ON ( pm9.post_id = p.ID AND pm9.meta_key =  '_paid_date' )
		
		{$dwfjt} JOIN ".$wpdb->postmeta." pm14
		ON ( pm14.post_id = p.ID AND pm14.meta_key =  '_completed_date' )
		
		INNER JOIN ".$wpdb->postmeta." pm10
		ON ( pm10.post_id = p.ID AND pm10.meta_key =  '_payment_method' )
		
		LEFT JOIN ".$wpdb->postmeta." pm12
		ON ( pm12.post_id = p.ID AND (pm12.meta_key =  'Stripe Fee' OR pm12.meta_key =  '_stripe_fee') )

		LEFT JOIN ".$wpdb->postmeta." pm13
		ON ( pm13.post_id = p.ID AND pm13.meta_key =  'PayPal Transaction Fee' )

		LEFT JOIN ".$wpdb->postmeta." pm11
		ON ( pm11.post_id = p.ID AND pm11.meta_key =  '_order_number_formatted' )
		
		LEFT JOIN ".$wpdb->postmeta." pm_con
		ON ( pm_con.post_id = p.ID AND pm_con.meta_key =  '_alg_wc_custom_order_number' )
		
		LEFT JOIN {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map pim ON ( p.ID = pim.wc_payment_id AND pim.is_wc_order = 1)
		WHERE
		p.post_type = 'shop_order'
		{$single_whr}
		AND pm8.meta_id > 0
		
		AND pm10.meta_value!=''
		{$this->get_deposit_gateway_match_whr($gateway, 'pm10.meta_value')}
		AND pm6.meta_value!=''
		AND pm6.meta_value = '{$currency}'
		{$date_whr}
		";

		$sql .='GROUP BY p.ID';
		//$sql .='GROUP BY pm8.meta_id';

		$orderby = 'p.post_date DESC';
		//$orderby = '(pm9.meta_value IS NULL) DESC, p.ID DESC';
		$sql .= ' ORDER BY  '.$orderby;


		//echo $sql;
		return $this->get_data($sql);
		
	}
	
	/**
	 * HPOS compatible version of get_wc_deposit_sr_order_list
	 */
	public function get_wc_deposit_sr_order_list_hpos($date_whr, $gateway, $currency, $single_ord_id = 0, $deposit_date_field = 'post_date') {
		global $wpdb;
		
		// Handle date field mapping for HPOS - using correct table references
		if($deposit_date_field == '_paid_date'){
			$date_whr = str_replace('`{date}`','od.date_paid_gmt',$date_whr);
		}elseif($deposit_date_field == '_completed_date'){
			$date_whr = str_replace('`{date}`','od.date_completed_gmt',$date_whr);
		}else{
			$date_whr = str_replace('`{date}`','o.date_created_gmt',$date_whr);
		}
		
		$single_ord_id = (int) $single_ord_id;
		$single_whr = ($single_ord_id) ? " AND o.id={$single_ord_id} " : '';
		
		if($single_ord_id){
			$date_whr = '';
		}
		$dwfjt = 'LEFT';
		
		$sql = "
		SELECT DISTINCT(o.id) as order_id, o.status as order_status, o.date_created_gmt as order_date, o.total_amount as order_total, o.customer_id as customer_user, o.currency as order_currency,
		o.id as payment_id, o.transaction_id as transaction_id, od.date_paid_gmt as paid_date, od.date_completed_gmt as completed_date, o.payment_method as payment_method, pim.qbo_payment_id, om_stripe_fee.meta_value as stripe_txn_fee, om_paypal_fee.meta_value as paypal_txn_fee, om_number.meta_value as order_number_formatted, om_alg.meta_value as _alg_wc_custom_order_number
		FROM
		{$wpdb->prefix}wc_orders as o
		
		LEFT JOIN ".$wpdb->prefix."wc_order_operational_data od
		ON ( od.order_id = o.id )

		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_stripe_fee
		ON ( om_stripe_fee.order_id = o.id AND (om_stripe_fee.meta_key = 'Stripe Fee' OR om_stripe_fee.meta_key = '_stripe_fee') )

		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_paypal_fee
		ON ( om_paypal_fee.order_id = o.id AND om_paypal_fee.meta_key = 'PayPal Transaction Fee' )

		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_number
		ON ( om_number.order_id = o.id AND om_number.meta_key = '_order_number_formatted' )
		
		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_alg
		ON ( om_alg.order_id = o.id AND om_alg.meta_key = '_alg_wc_custom_order_number' )
		
		LEFT JOIN {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map pim ON ( o.id = pim.wc_payment_id AND pim.is_wc_order = 1)
		WHERE
		o.type = 'shop_order'
		{$single_whr}
		AND o.transaction_id IS NOT NULL
		AND o.transaction_id != ''
		
		AND o.payment_method != ''
		{$this->get_deposit_gateway_match_whr($gateway, 'o.payment_method')}
		AND o.currency != ''
		AND o.currency = '{$currency}'
		{$date_whr}
		";

		$sql .= ' GROUP BY o.id';
		$orderby = 'o.date_created_gmt DESC';
		$sql .= ' ORDER BY ' . $orderby;

		return $this->get_data($sql);
	}
	
	/**
	 * HPOS compatible version of get_wc_deposit_payment_list
	 */
	public function get_wc_deposit_payment_list_hpos($date_whr,$gateway,$currency,$single_pmnt_id=0,$deposit_date_field='post_date'){
		// Handle date field mapping for HPOS - using correct table references
		if($deposit_date_field == '_paid_date'){
			$date_whr = str_replace('`{date}`','od.date_paid_gmt',$date_whr);
		}elseif($deposit_date_field == '_completed_date'){
			$date_whr = str_replace('`{date}`','od.date_completed_gmt',$date_whr);
		}else{
			$date_whr = str_replace('`{date}`','o.date_created_gmt',$date_whr);
		}
		
		$single_pmnt_id = (int) $single_pmnt_id;
		$single_whr = ($single_pmnt_id) ? " AND o.id = '{$single_pmnt_id}' " : '';

		if($single_pmnt_id){
			$date_whr = '';
		}
		$dwfjt = 'LEFT';
		global $wpdb;
		$sql = "
		SELECT DISTINCT(o.id) as order_id, o.status as order_status, o.date_created_gmt as order_date, o.total_amount as order_total, o.customer_id as customer_user, o.currency as order_currency,
		o.id as payment_id, o.transaction_id as transaction_id, od.date_paid_gmt as paid_date, od.date_completed_gmt as completed_date, o.payment_method as payment_method, pim.qbo_payment_id, om_stripe_fee.meta_value as stripe_txn_fee, om_paypal_fee.meta_value as paypal_txn_fee, om_number.meta_value as order_number_formatted, om_alg.meta_value as _alg_wc_custom_order_number
		FROM
		{$wpdb->prefix}wc_orders as o

		LEFT JOIN ".$wpdb->prefix."wc_order_operational_data od
		ON ( od.order_id = o.id )


		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_stripe_fee
		ON ( om_stripe_fee.order_id = o.id AND (om_stripe_fee.meta_key = 'Stripe Fee' OR om_stripe_fee.meta_key = '_stripe_fee') )

		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_paypal_fee
		ON ( om_paypal_fee.order_id = o.id AND om_paypal_fee.meta_key = 'PayPal Transaction Fee' )
		
		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_number
		ON ( om_number.order_id = o.id AND om_number.meta_key = '_order_number_formatted' )
		
		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_alg
		ON ( om_alg.order_id = o.id AND om_alg.meta_key = '_alg_wc_custom_order_number' )

		LEFT JOIN {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map pim ON ( o.id = pim.wc_payment_id AND pim.is_wc_order = 0)
		WHERE
		o.type = 'shop_order'
		{$single_whr}
		AND o.transaction_id IS NOT NULL
		AND o.transaction_id != ''
		
		AND o.payment_method != ''
		{$this->get_deposit_gateway_match_whr($gateway, 'o.payment_method')}
		AND o.currency != ''
		AND o.currency = '{$currency}'
		{$date_whr}
		";

		$sql .= ' GROUP BY o.id';

		$orderby = '(od.date_paid_gmt IS NULL) DESC, o.id DESC';
		$sql .= ' ORDER BY ' . $orderby;

		return $this->get_data($sql);
	}
	
	public function get_wc_deposit_os_payment_list($date_whr,$gateway,$currency,$order_status,$single_ord_id=0){
		// Check if HPOS is enabled and use appropriate method
		if ($this->is_hpos_enabled()) {
			return $this->get_wc_deposit_os_payment_list_hpos($date_whr, $gateway, $currency, $order_status, $single_ord_id);
		}
		
		// Legacy implementation for traditional wp_posts/wp_postmeta tables
		$date_whr = str_replace('`{date}`','p.post_date',$date_whr);

		$single_ord_id = (int) $single_ord_id;
		$single_whr = ($single_ord_id)?" AND p.ID={$single_ord_id} ":'';

		if($single_ord_id){
			$date_whr = '';
		}

		global $wpdb;
		$sql = "
		SELECT DISTINCT(p.ID) as order_id, p.post_status as order_status, p.post_date as order_date, pm3.meta_value as order_total, pm5.meta_value as customer_user, pm6.meta_value as order_currency,
		pm10.meta_value as payment_method, pim.qbo_payment_id, pm11.meta_value as order_number_formatted, pm_con.meta_value as _alg_wc_custom_order_number
		FROM
		{$wpdb->prefix}posts as p
		LEFT JOIN ".$wpdb->postmeta." pm3
		ON ( pm3.post_id = p.ID AND pm3.meta_key =  '_order_total' )

		LEFT JOIN ".$wpdb->postmeta." pm5
		ON ( pm5.post_id = p.ID AND pm5.meta_key =  '_customer_user' )
		LEFT JOIN ".$wpdb->postmeta." pm6
		ON ( pm6.post_id = p.ID AND pm6.meta_key =  '_order_currency' )

		INNER JOIN ".$wpdb->postmeta." pm10
		ON ( pm10.post_id = p.ID AND pm10.meta_key =  '_payment_method' )

		LEFT JOIN ".$wpdb->postmeta." pm11
		ON ( pm11.post_id = p.ID AND pm11.meta_key =  '_order_number_formatted' )
		
		LEFT JOIN ".$wpdb->postmeta." pm_con
		ON ( pm_con.post_id = p.ID AND pm_con.meta_key =  '_alg_wc_custom_order_number' )

		LEFT JOIN {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map pim ON ( p.ID = pim.wc_payment_id AND pim.is_wc_order = 1)
		WHERE
		p.post_type = 'shop_order'
		{$single_whr}
		AND p.post_status = '{$order_status}'
		AND pm10.meta_value!=''
		{$this->get_deposit_gateway_match_whr($gateway, 'pm10.meta_value')}
		AND pm6.meta_value!=''
		AND pm6.meta_value = '{$currency}'
		{$date_whr}
		";

		$sql .='GROUP BY p.ID';

		$orderby = 'p.post_date DESC';
		$sql .= ' ORDER BY  '.$orderby;


		//echo $sql;
		return $this->get_data($sql);
	}
	
	/**
	 * HPOS compatible version of get_wc_deposit_os_payment_list
	 */
	public function get_wc_deposit_os_payment_list_hpos($date_whr, $gateway, $currency, $order_status, $single_ord_id = 0) {
		// Handle date field mapping for HPOS
		$date_whr = str_replace('`{date}`','o.date_created_gmt',$date_whr);

		$single_ord_id = (int) $single_ord_id;
		$single_whr = ($single_ord_id) ? " AND o.id={$single_ord_id} " : '';

		if($single_ord_id){
			$date_whr = '';
		}

		global $wpdb;
		$sql = "
		SELECT DISTINCT(o.id) as order_id, o.status as order_status, o.date_created_gmt as order_date, o.total_amount as order_total, o.customer_id as customer_user, o.currency as order_currency,
		o.payment_method as payment_method, pim.qbo_payment_id, om_number.meta_value as order_number_formatted, om_alg.meta_value as _alg_wc_custom_order_number
		FROM
		{$wpdb->prefix}wc_orders as o

		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_number
		ON ( om_number.order_id = o.id AND om_number.meta_key = '_order_number_formatted' )
		
		LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_alg
		ON ( om_alg.order_id = o.id AND om_alg.meta_key = '_alg_wc_custom_order_number' )

		LEFT JOIN {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map pim ON ( o.id = pim.wc_payment_id AND pim.is_wc_order = 1)
		WHERE
		o.type = 'shop_order'
		{$single_whr}
		AND o.status = '{$order_status}'
		AND o.payment_method != ''
		{$this->get_deposit_gateway_match_whr($gateway, 'o.payment_method')}
		AND o.currency != ''
		AND o.currency = '{$currency}'
		{$date_whr}
		";

		$sql .= ' GROUP BY o.id';

		$orderby = 'o.date_created_gmt DESC';
		$sql .= ' ORDER BY ' . $orderby;

		return $this->get_data($sql);
	}

	public function get_dps_utc_time_arr(){
		$utc_arr = array();
		for($hours=0; $hours<24; $hours++){
			for($mins=0; $mins<60; $mins+=30){
				$ts = str_pad($hours,2,'0',STR_PAD_LEFT).':'.str_pad($mins,2,'0',STR_PAD_LEFT);
				$utc_arr[$ts] = $ts;
			}
		}
		return $utc_arr;
	}
	
	public function get_dps_sch_arr(){
		return array(
			'Daily' => 'Daily',
			'Monday' => 'Weekly - Monday',
			'Tuesday' => 'Weekly - Tuesday',
			'Wednesday' => 'Weekly - Wednesday',
			'Thursday' => 'Weekly - Thursday',
			'Friday' => 'Weekly - Friday',			
		);
	}
	
	public function get_dps_cron_ser_str(){
		$dps = '';
		$allow_this = true;
		if($allow_this || $this->is_connected()){
			global $wpdb;
			$table = $wpdb->prefix . 'mw_wc_qbo_sync_paymentmethod_map';
			if (strpos($table, $wpdb->prefix) === 0) {
				$p_maps_q = "SELECT * FROM `{$table}` WHERE `id` >0 AND `enable_payment` = 1 AND `qbo_account_id` > 0 AND `enable_batch` = 1 AND `individual_batch_support` = 0 AND `wc_paymentmethod` !='' AND `deposit_cron_utc` !='' ";
			} else {
				$p_maps_q = "";
			}

			$p_maps_data = $this->get_data($p_maps_q);
			if(is_array($p_maps_data) && !empty($p_maps_data)){
				//$this->_p($p_maps_data);
				$dps_arr = array();
				$t_arr = array();
				foreach($p_maps_data as $pmd){
					$t_arr[$pmd['deposit_cron_utc']][$pmd['wc_paymentmethod']][] = $pmd['currency'];
				}
				$dps_arr['deposit_cron_url'] = base64_encode(site_url('index.php?mw_qbo_sync_public_deposit_cron=1'));
				$dps_arr['c_items'] = $t_arr;
				//$this->_p($dps_arr);
				$dps = serialize($dps_arr);
				$dps = base64_encode($dps);
			}
		}
		return $dps;
	}
	
	//06-11-2017
	public function Cron_Deposit_Sr($gateways=array(),$single_ord_id=0,$currency=array()){
		if($this->is_connected()){
			if(!$this->get_qbo_company_setting('is_deposit_allowed')){
				$this->save_log('Export Deposit Error','QuickBooks Deposit Not Allowed','Deposit',0);
				return false;
			}
			
			if($single_ord_id && !$this->is_order_sync_as_sales_receipt($single_ord_id)){
				return false;
			}
			
			if($this->is_plg_lc_p_l()){
				return false;
			}
			
			global $wpdb;
			$single_ord_id = (int) $single_ord_id;
			
			$p_map_whr = '';
			if(is_array($gateways) && !empty($gateways)){
				$pgm_str = '';
				foreach($gateways as $gt){
					if($gt!=''){
						$gt = esc_sql($gt);
						$pgm_str.="'{$gt}',";
					}
				}
				if($pgm_str!=''){
					$pgm_str = substr($pgm_str,0,-1);
					$p_map_whr = " AND `wc_paymentmethod` IN ($pgm_str)";
				}

			}
			$ibs_whr = ' AND `individual_batch_support` = 0 ';
			if($single_ord_id){
				$ibs_whr = " AND `individual_batch_support` = 1 ";
			}
			
			if(is_array($currency) && !empty($currency)){
				$pgm_str = '';
				foreach($currency as $gt){
					if($gt!=''){
						$gt = esc_sql($gt);
						$pgm_str.="'{$gt}',";
					}
				}
				if($pgm_str!=''){
					$pgm_str = substr($pgm_str,0,-1);
					$p_map_whr.= " AND `currency` IN ($pgm_str)";
				}
			}

			$table = $wpdb->prefix . 'mw_wc_qbo_sync_paymentmethod_map';
			if (strpos($table, $wpdb->prefix) === 0) {
				$p_maps_q = "SELECT * FROM `{$table}` WHERE `id` >0 AND `enable_payment` = 1 AND `qbo_account_id` > 0 AND `enable_batch` = 1 {$ibs_whr} AND `wc_paymentmethod` !='' {$p_map_whr}";
			} else {
				$p_maps_q = "";
			}

			$p_maps_data = $this->get_data($p_maps_q);
			
			if(is_array($p_maps_data) && !empty($p_maps_data)){
				foreach($p_maps_data as $pmd){
					$total_deposit_amnt = 0;
					$total_pmnt_amnt = 0;
					$total_txn_fee = 0;

					$today = $this->now('Y-m-d');
					$day_name = strtolower($this->now('l'));

					$wc_paymentmethod = $pmd['wc_paymentmethod'];
					
					$is_dps_dt_applied = false;
					//New Changes
					$deposit_cron_sch = $pmd['deposit_cron_sch'];
					$is_d_daily = (empty($deposit_cron_sch) || $deposit_cron_sch == 'Daily')?true:false;
					//
					$deposit_cron_utc = $pmd['deposit_cron_utc'];
					$wp_timezone = $this->get_sys_timezone();

					//
					$cdi_hr = 24;
					$cdi_d = 1;
					if(!empty($deposit_cron_utc) && !empty($wp_timezone)){
						$utc_now = new DateTime();
						$utc_now->setTimezone(new DateTimeZone('UTC'));
						$utc_date = $utc_now->format('Y-m-d');
						$utc_date_time = $utc_date.' '.$deposit_cron_utc.':00';

						$wp_date_time_c = $this->converToTz($utc_date_time,$wp_timezone,'UTC');
						//
						if(!$is_d_daily){
							//$dn_c = date('l',strtotime($wp_date_time_c));
							$dn_c = $this->now('l');
							if($deposit_cron_sch != $dn_c){
								continue;
							}

							$cdi_hr = 168;
						}

						// HPOS date columns (date_created_gmt, date_paid_gmt, etc.) store UTC,
						// so the query boundaries must also be UTC. Legacy post_date is stored
						// in the WordPress local timezone, so use the converted local time there.
						$dt_for_query = $this->is_hpos_enabled() ? $utc_date_time : $wp_date_time_c;
						$last_24_hour_dt = date('Y-m-d H:i:s', strtotime('-'.$cdi_hr.' hours', strtotime($dt_for_query)));
						if(!empty($last_24_hour_dt)){
							$date_whr = " AND `{date}` >= '{$last_24_hour_dt}' AND `{date}` <= '{$dt_for_query}' ";
							$is_dps_dt_applied = true;
						}
					}

					if(!$is_dps_dt_applied){
						$date_whr = " AND `{date}` >= now() - INTERVAL {$cdi_d} DAY ";
					}

					$lump_weekend_batches = (int) $pmd['lump_weekend_batches'];
					//
					if(!$is_d_daily){
						$lump_weekend_batches = false;
					}

					if($lump_weekend_batches){
						if($day_name=='saturday'){
							continue;
						}
						if($day_name=='sunday'){
							/*
							$yesterday = date('Y-m-d', strtotime('-1 day', strtotime($today)));
							$date_whr = " AND `{date}` >= now() - INTERVAL 2 DAY ";
							*/
							continue;
						}

						if($day_name=='monday'){
							if(!$is_dps_dt_applied){
								$date_whr = " AND `{date}` >= now() - INTERVAL 3 DAY ";
							}else{
								$last_72_hour_dt = date('Y-m-d H:i:s', strtotime('-72 hours', strtotime($dt_for_query)));
								$date_whr = " AND `{date}` >= '{$last_72_hour_dt}' AND `{date}` <= '{$dt_for_query}' ";
							}
						}
					}

					$pmap_currency = $pmd['currency'];
					$payment_cur = $pmap_currency;
					$cur_rate = 1;
					
					$wc_inv_ids = array();
					$wc_inv_ids_int = array();					
					
					$ps_order_status = trim($pmd['ps_order_status']);
					$deposit_date_field = trim($pmd['deposit_date_field']);
					$p_list_arr = array();
					if($ps_order_status!=''){
						continue;						
					}else{
						$p_list_arr = $this->get_wc_deposit_sr_order_list($date_whr,$wc_paymentmethod,$payment_cur,$single_ord_id,$deposit_date_field);
					}
					
					//$this->_p($p_list_arr);die;
					$wc_qb_sr_map_arr = array();
					if(is_array($p_list_arr) && !empty($p_list_arr)){
						foreach($p_list_arr as $p_list){
							$wc_order_id = (int) $p_list['order_id'];
							
							/**/
							$order_number_formatted = $this->get_woo_ord_number_from_order($wc_order_id,$p_list);
							
							$qbo_sr_id = (int) $this->get_qbo_salesreceipt_id($wc_order_id,$order_number_formatted);
							
							if($qbo_sr_id>0){
								$wc_qb_sr_map_arr[$wc_order_id] = $qbo_sr_id;
								$total_pmnt_amnt+=floatval($p_list['order_total']);
								/*
								$total_txn_fee+=(($p_list['payment_method']=='stripe' || $p_list['payment_method']=='paypal') && isset($p_list[$wc_paymentmethod.'_txn_fee']))?(float) $p_list[$wc_paymentmethod.'_txn_fee']:0;
								*/
							
								$tfli_data = $this->get_order_txn_fee_data_by_id($wc_order_id);
								if(is_array($tfli_data)){
									$total_txn_fee+=floatval($tfli_data['t_f_amnt']);
								}
								
								//$total_txn_fee = 0;
								
								if($order_number_formatted!=''){
									$wc_inv_ids[] = '#'.$order_number_formatted;
								}else{
									$wc_inv_ids[] = '#'.$p_list['order_id'];
								}
								
								$wc_inv_ids_int[] = $p_list['order_id'];								

							}
						}
					}
					
					//Deposit Debug
					$deposit_debug_log = true;
					if($deposit_debug_log){
						$dd_log_d = 'Datetime -> '.$this->now('Y-m-d H:i:s').PHP_EOL;
						$dd_log_d .= 'Query Date Where -> '.$date_whr.PHP_EOL;
						
						$dd_o_nums = (!empty($wc_inv_ids))?implode(',',$wc_inv_ids):'';						
						$dd_log_d .= 'Orders -> '.$dd_o_nums;
						
						$this->save_log('Deposit Debug',$dd_log_d,'Deposit',2,false);
					}
					
					if($pmd['enable_transaction'] && $pmd['txn_expense_acc_id']){
						$total_deposit_amnt = $total_pmnt_amnt-$total_txn_fee;						
					}else{
						$total_deposit_amnt = $total_pmnt_amnt;
					}
					
					
					$total_deposit_amnt = $total_pmnt_amnt;

					$batch_support_rf = true;
					$b_rf_arr  = array();
					$total_b_rf_amnt = 0;

					if($batch_support_rf && !empty($wc_inv_ids_int)){
						$total_deposit_amnt = $total_deposit_amnt-$total_b_rf_amnt;
					}

					if($total_deposit_amnt>0){
						$Context = $this->Context;
						$realm = $this->realm;

						$DepositService = new QuickBooks_IPP_Service_Deposit();
						$Deposit = new QuickBooks_IPP_Object_Deposit();

						$Deposit->setDepositToAccountRef($pmd['qbo_account_id']);
						$Deposit->setTotalAmt($total_deposit_amnt);
						$Deposit->setTxnDate($this->now('Y-m-d'));
						
						//Deposit Memo Add
						$Dps_Memo = 'Orders: ';
						if(is_array($wc_inv_ids) && !empty($wc_inv_ids)){
							$Dps_Memo.= implode(',',$wc_inv_ids);
						}
						$Deposit->setPrivateNote($Dps_Memo);
						
						$mw_wc_qbo_sync_inv_sr_txn_qb_class = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');
						
						$qbo_home_currency = $this->get_qbo_company_setting('h_currency');
						$_order_currency = $payment_cur;
						if($_order_currency!='' && $qbo_home_currency!='' && $_order_currency!=$qbo_home_currency){

							$currency_rate_date = $this->now('Y-m-d');
							$currency_rate = $this->get_qbo_cur_rate($_order_currency,$currency_rate_date,$qbo_home_currency);

							$Deposit->setCurrencyRef($_order_currency);
							$Deposit->setExchangeRate($currency_rate);
						}
						
						if(is_array($p_list_arr) && !empty($p_list_arr)){
							foreach($p_list_arr as $p_list){
								$qbo_sr_id = (isset($wc_qb_sr_map_arr[$p_list['order_id']]))?(int) $wc_qb_sr_map_arr[$p_list['order_id']]:0;
								$amount = $p_list['order_total'];
								if($qbo_sr_id>0){
									$Line = new QuickBooks_IPP_Object_Line();
									$Line->setAmount($amount);

									$LinkedTxn = new QuickBooks_IPP_Object_LinkedTxn();
									$LinkedTxn->setTxnId($qbo_sr_id);
									$LinkedTxn->setTxnType('SalesReceipt');
									$LinkedTxn->setTxnLineId(0);

									$Line->setLinkedTxn($LinkedTxn);

									$Deposit->addLine($Line);
								}
							}
						}
						
						
						if($pmd['enable_transaction'] && $pmd['txn_expense_acc_id']){
							$Line = new QuickBooks_IPP_Object_Line();
							$dp_amnt = -1 * $this->_abs($total_txn_fee);
							$Line->setAmount($dp_amnt);

							$dp_line_desc = "Transaction Fees for $wc_paymentmethod ".'('.$this->now('m/d').')';
							$Line->setDescription($dp_line_desc);

							$Line->setDetailType('DepositLineDetail');
							$DepositLineDetail = new QuickBooks_IPP_Object_DepositLineDetail();

							$dp_vendor_id = $pmd['vendor_id'];
							$qb_p_method_id = $pmd['qb_p_method_id'];

							if($dp_vendor_id>0){
								$DepositLineDetail->setEntity($dp_vendor_id);
							}

							$DepositLineDetail->setAccountRef($pmd['txn_expense_acc_id']);
							if($qb_p_method_id>0){
								$DepositLineDetail->setPaymentMethodRef($qb_p_method_id);
							}
							
							//
							if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_class) && $this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
								$DepositLineDetail->setClassRef($mw_wc_qbo_sync_inv_sr_txn_qb_class);
							}
							
							$Line->addDepositLineDetail($DepositLineDetail);
							$Deposit->addLine($Line);
						}
						
						
						if($total_b_rf_amnt>0){
							$Line = new QuickBooks_IPP_Object_Line();
							$rf_amnt = -1 * $this->_abs($total_b_rf_amnt);

							$Line->setAmount($rf_amnt);
							$dp_line_desc = "Refund for $wc_paymentmethod ".'('.$this->now('m/d').')';

							$Line->setDescription($dp_line_desc);
							$Line->setDetailType('DepositLineDetail');
							$DepositLineDetail = new QuickBooks_IPP_Object_DepositLineDetail();

							$dp_vendor_id = $pmd['vendor_id'];
							$qb_p_method_id = $pmd['qb_p_method_id'];

							if($dp_vendor_id>0){
								$DepositLineDetail->setEntity($dp_vendor_id);
							}

							$DepositLineDetail->setAccountRef($pmd['txn_expense_acc_id']);
							if($qb_p_method_id>0){
								$DepositLineDetail->setPaymentMethodRef($qb_p_method_id);
							}

							$Line->addDepositLineDetail($DepositLineDetail);
							//$Deposit->addLine($Line);
						}

						//$this->_p($Deposit);
						//return false;
						
						$log_title = "";
						$log_details = "";
						$log_status = 0;

						if ($resp = $DepositService->add($Context, $realm, $Deposit)){
							$qbo_dpst_id = $this->qbo_clear_braces($resp);
							$log_title.="Export Deposit\n";
							if(count($wc_inv_ids)>1){
								$log_details.="Created Deposit with ".count($wc_inv_ids)." Orders\n";
							}else{
								$log_details.="Created Deposit with ".count($wc_inv_ids)." Order\n";
							}
							$log_details.="Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}, QuickBooks Deposit ID #{$qbo_dpst_id}";
							
							//
							$log_details.="\nBank Deposit Total: {$total_deposit_amnt}";
							
							if(!empty($wc_inv_ids)){
								$log_details.="\nWooCommerce Orders Included: ".implode(', ',$wc_inv_ids)."\n";
							}							
							
							$log_status = 1;
							$this->save_log($log_title,$log_details,'Deposit',$log_status,true,'Add');
							$this->add_qbo_item_obj_into_log_file('Deposit Add',$gateways,$Deposit,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
							return $qbo_dpst_id;

						}else{
							$res_err = $DepositService->lastError($Context);
							$log_title.="Export Deposit Error\n";
							$log_details.="Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}\n";

							if(!empty($wc_inv_ids)){
								$log_details.="WooCommerce Orders Included: ".implode(', ',$wc_inv_ids)."\n";
							}							

							$log_details.="Error:{$res_err}";
							$this->save_log($log_title,$log_details,'Deposit',$log_status,true,'Add');
							$this->add_qbo_item_obj_into_log_file('Deposit Add',$gateways,$Deposit,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
							return false;
						}
					}else{
						if(!$single_ord_id){
							$this->save_log('Deposit cron run - no payments to process.',"Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}",'Deposit',2);
						}else{
							$idi = 'Order';
							$this->save_log('Export Deposit Error (Individual)',"Incorrect deposit amount\n{$idi} #{$single_ord_id} Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}",'Deposit',2);
						}
					}
				}
			}
			
		}
	}
	
	public function Cron_Deposit($gateways=array(),$single_pmnt_id=0,$currency=array()){
		if($this->is_connected()){
			if($this->is_plg_lc_p_l()){
				return false;
			}
			if(!$this->get_qbo_company_setting('is_deposit_allowed')){
				$this->save_log('Export Deposit Error','QuickBooks Deposit Not Allowed','Deposit',0);
				return false;
			}
			global $wpdb;

			$single_pmnt_id = (int) $single_pmnt_id;
			
			/*
			if($single_pmnt_id && $this->is_order_sync_as_estimate($single_ord_id)){
				return false;
			}
			*/
			
			if($single_pmnt_id && !$this->is_order_sync_as_invoice($single_pmnt_id)){
				return false;
			}
			
			//
			$ospg = (!$single_pmnt_id && $this->get_option('mw_wc_qbo_sync_order_qbo_sync_as') == 'Per Gateway')?true:false;
			
			$p_map_whr = '';
			if(is_array($gateways) && !empty($gateways)){
				$pgm_str = '';
				foreach($gateways as $gt){
					if($gt!=''){
						$gt = esc_sql($gt);
						$pgm_str.="'{$gt}',";
					}
				}
				if($pgm_str!=''){
					$pgm_str = substr($pgm_str,0,-1);
					$p_map_whr = " AND `wc_paymentmethod` IN ($pgm_str)";
				}

			}
			$ibs_whr = ' AND `individual_batch_support` = 0 ';
			if($single_pmnt_id){
				$ibs_whr = " AND `individual_batch_support` = 1 ";
			}

			if(is_array($currency) && !empty($currency)){
				$pgm_str = '';
				foreach($currency as $gt){
					if($gt!=''){
						$gt = esc_sql($gt);
						$pgm_str.="'{$gt}',";
					}
				}
				if($pgm_str!=''){
					$pgm_str = substr($pgm_str,0,-1);
					$p_map_whr.= " AND `currency` IN ($pgm_str)";
				}
			}

			$table = $wpdb->prefix . 'mw_wc_qbo_sync_paymentmethod_map';
			if (strpos($table, $wpdb->prefix) === 0) {
				$p_maps_q = "SELECT * FROM `{$table}` WHERE `id` >0 AND `enable_payment` = 1 AND `qbo_account_id` > 0 AND `enable_batch` = 1 {$ibs_whr} AND `wc_paymentmethod` !='' {$p_map_whr}";
			} else {
				$p_maps_q = "";
			}

			$p_maps_data = $this->get_data($p_maps_q);

			if(is_array($p_maps_data) && !empty($p_maps_data)){
				foreach($p_maps_data as $pmd){
					$total_deposit_amnt = 0;
					$total_pmnt_amnt = 0;
					$total_txn_fee = 0;

					$today = $this->now('Y-m-d');
					$day_name = strtolower($this->now('l'));

					$wc_paymentmethod = $pmd['wc_paymentmethod'];
					//
					$pg_osa = $pmd['order_sync_as'];
					$pg_npd = false;
					if($ospg && $pg_osa == 'Estimate'){
						$pg_npd = true;
						continue;
					}
					
					$is_dps_dt_applied = false;
					//New Changes
					$deposit_cron_sch = $pmd['deposit_cron_sch'];
					$is_d_daily = (empty($deposit_cron_sch) || $deposit_cron_sch == 'Daily')?true:false;
					//
					$deposit_cron_utc = $pmd['deposit_cron_utc'];
					$wp_timezone = $this->get_sys_timezone();

					//
					$cdi_hr = 24;
					$cdi_d = 1;
					if(!empty($deposit_cron_utc) && !empty($wp_timezone)){
						$utc_now = new DateTime();
						$utc_now->setTimezone(new DateTimeZone('UTC'));
						$utc_date = $utc_now->format('Y-m-d');
						$utc_date_time = $utc_date.' '.$deposit_cron_utc.':00';

						$wp_date_time_c = $this->converToTz($utc_date_time,$wp_timezone,'UTC');
						//
						if(!$is_d_daily){
							//$dn_c = date('l',strtotime($wp_date_time_c));
							$dn_c = $this->now('l');
							if($deposit_cron_sch != $dn_c){
								continue;
							}

							$cdi_hr = 168;
						}

						// HPOS date columns (date_created_gmt, date_paid_gmt, etc.) store UTC,
						// so the query boundaries must also be UTC. Legacy post_date is stored
						// in the WordPress local timezone, so use the converted local time there.
						$dt_for_query = $this->is_hpos_enabled() ? $utc_date_time : $wp_date_time_c;
						$last_24_hour_dt = date('Y-m-d H:i:s', strtotime('-'.$cdi_hr.' hours', strtotime($dt_for_query)));
						if(!empty($last_24_hour_dt)){
							$date_whr = " AND `{date}` >= '{$last_24_hour_dt}' AND `{date}` <= '{$dt_for_query}' ";
							$is_dps_dt_applied = true;
						}
					}

					if(!$is_dps_dt_applied){
						$date_whr = " AND `{date}` >= now() - INTERVAL {$cdi_d} DAY ";
					}

					$lump_weekend_batches = (int) $pmd['lump_weekend_batches'];
					//
					if(!$is_d_daily){
						$lump_weekend_batches = false;
					}

					if($lump_weekend_batches){
						if($day_name=='saturday'){
							continue;
						}
						if($day_name=='sunday'){
							/*
							$yesterday = date('Y-m-d', strtotime('-1 day', strtotime($today)));
							$date_whr = " AND `{date}` >= now() - INTERVAL 2 DAY ";
							*/
							continue;
						}

						if($day_name=='monday'){
							if(!$is_dps_dt_applied){
								$date_whr = " AND `{date}` >= now() - INTERVAL 3 DAY ";
							}else{
								$last_72_hour_dt = date('Y-m-d H:i:s', strtotime('-72 hours', strtotime($dt_for_query)));
								$date_whr = " AND `{date}` >= '{$last_72_hour_dt}' AND `{date}` <= '{$dt_for_query}' ";
							}

						}
					}
					
					$pmap_currency = $pmd['currency'];
					$payment_cur = $pmap_currency;
					$cur_rate = 1;

					$wc_inv_ids = array();
					$wc_pmnt_ids = array();

					$wc_inv_ids_int = array();
					$wc_pmnt_ids_int = array();
					
					$ps_order_status = trim($pmd['ps_order_status']);
					$deposit_date_field = trim($pmd['deposit_date_field']);
					$p_list_arr = array();
					if($ps_order_status!=''){
						continue;
						//$p_list_arr = $this->get_wc_deposit_os_payment_list($date_whr,$wc_paymentmethod,$payment_cur,$ps_order_status,$single_pmnt_id);
					}else{
						if($ospg && $pg_osa == 'SalesReceipt'){
							$pg_npd = true;
							$p_list_arr = $this->get_wc_deposit_sr_order_list($date_whr,$wc_paymentmethod,$payment_cur,0,$deposit_date_field);
						}else{
							$p_list_arr = $this->get_wc_deposit_payment_list($date_whr,$wc_paymentmethod,$payment_cur,$single_pmnt_id,$deposit_date_field);
						}						
					}
					
					//$this->_p($p_list_arr);die;
					if(!$pg_npd && is_array($p_list_arr) && !empty($p_list_arr)){
						foreach($p_list_arr as $p_list){
							$wc_payment_id = (int) $p_list['payment_id'];
							$qbo_payment_id = (int) $p_list['qbo_payment_id'];

							if($qbo_payment_id>0){
								$total_pmnt_amnt+=floatval($p_list['order_total']);
								/*
								$total_txn_fee+=(($p_list['payment_method']=='stripe' || $p_list['payment_method']=='paypal') && isset($p_list[$wc_paymentmethod.'_txn_fee']))?(float) $p_list[$wc_paymentmethod.'_txn_fee']:0;
								*/
								
								$tfli_data = $this->get_order_txn_fee_data_by_id($p_list['order_id']);
								if(is_array($tfli_data)){
									$total_txn_fee+=floatval($tfli_data['t_f_amnt']);
								}
								
								//$total_txn_fee = 0;
								
								/**/
								$order_number_formatted = $this->get_woo_ord_number_from_order($p_list['order_id'],$p_list);
								if(!empty($order_number_formatted)){
									$wc_inv_ids[] = '#'.$order_number_formatted;
								}else{
									$wc_inv_ids[] = '#'.$p_list['order_id'];
								}

								$wc_pmnt_ids[] = '#'.$p_list['payment_id'];

								$wc_inv_ids_int[] = $p_list['order_id'];
								$wc_pmnt_ids_int[] = $p_list['payment_id'];

							}
						}
					}
					
					/**/
					$wc_qb_sr_map_arr = array();
					if($pg_npd && is_array($p_list_arr) && !empty($p_list_arr)){
						foreach($p_list_arr as $p_list){
							$wc_order_id = (int) $p_list['order_id'];
							
							/**/
							$order_number_formatted = $this->get_woo_ord_number_from_order($wc_order_id,$p_list);
							
							$qbo_sr_id = (int) $this->get_qbo_salesreceipt_id($wc_order_id,$order_number_formatted);
							
							if($qbo_sr_id>0){
								$wc_qb_sr_map_arr[$wc_order_id] = $qbo_sr_id;
								$total_pmnt_amnt+=floatval($p_list['order_total']);
								/*
								$total_txn_fee+=(($p_list['payment_method']=='stripe' || $p_list['payment_method']=='paypal') && isset($p_list[$wc_paymentmethod.'_txn_fee']))?(float) $p_list[$wc_paymentmethod.'_txn_fee']:0;
								*/
							
								$tfli_data = $this->get_order_txn_fee_data_by_id($wc_order_id);
								if(is_array($tfli_data)){
									$total_txn_fee+=floatval($tfli_data['t_f_amnt']);
								}
								
								//$total_txn_fee = 0;
								
								if($order_number_formatted!=''){
									$wc_inv_ids[] = '#'.$order_number_formatted;
								}else{
									$wc_inv_ids[] = '#'.$p_list['order_id'];
								}
								
								$wc_inv_ids_int[] = $p_list['order_id'];								

							}
						}
					}
					
					//Deposit Debug
					$deposit_debug_log = true;
					if($deposit_debug_log){
						$dd_log_d = 'Datetime -> '.$this->now('Y-m-d H:i:s').PHP_EOL;
						$dd_log_d .= 'Query Date Where -> '.$date_whr.PHP_EOL;
						
						$dd_p_ids = (!empty($wc_pmnt_ids))?implode(',',$wc_pmnt_ids):'';
						$dd_o_nums = (!empty($wc_inv_ids))?implode(',',$wc_inv_ids):'';
						
						$dd_log_d .= 'Payments -> '.$dd_p_ids.PHP_EOL;
						$dd_log_d .= 'Orders -> '.$dd_o_nums;
						
						$this->save_log('Deposit Debug',$dd_log_d,'Deposit',2,false);
					}					
					
					if($pmd['enable_transaction'] && $pmd['txn_expense_acc_id']){
						$total_deposit_amnt = $total_pmnt_amnt-$total_txn_fee;
						//$total_deposit_amnt = $total_pmnt_amnt;
					}else{
						$total_deposit_amnt = $total_pmnt_amnt;
					}
					
					//
					if($pg_npd){
						$total_deposit_amnt = $total_pmnt_amnt;
					}
					
					$batch_support_rf = true;
					$b_rf_arr  = array();
					$total_b_rf_amnt = 0;

					if(!$pg_npd && $batch_support_rf && !empty($wc_pmnt_ids_int)){
						$total_deposit_amnt = $total_deposit_amnt-$total_b_rf_amnt;
					}
					
					//
					if($pg_npd && $batch_support_rf && !empty($wc_inv_ids_int)){
						$total_deposit_amnt = $total_deposit_amnt-$total_b_rf_amnt;
					}
					
					if($total_deposit_amnt>0){
						$Context = $this->Context;
						$realm = $this->realm;

						$DepositService = new QuickBooks_IPP_Service_Deposit();
						$Deposit = new QuickBooks_IPP_Object_Deposit();

						$Deposit->setDepositToAccountRef($pmd['qbo_account_id']);
						$Deposit->setTotalAmt($total_deposit_amnt);
						$Deposit->setTxnDate($this->now('Y-m-d'));
						
						//Deposit Memo Add
						$Dps_Memo = 'Orders: ';
						if(is_array($wc_inv_ids) && !empty($wc_inv_ids)){
							$Dps_Memo.= implode(',',$wc_inv_ids);
						}
						$Deposit->setPrivateNote($Dps_Memo);
						
						$mw_wc_qbo_sync_inv_sr_txn_qb_class = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');

						$qbo_home_currency = $this->get_qbo_company_setting('h_currency');
						$_order_currency = $payment_cur;
						if($_order_currency!='' && $qbo_home_currency!='' && $_order_currency!=$qbo_home_currency){

							$currency_rate_date = $this->now('Y-m-d');
							$currency_rate = $this->get_qbo_cur_rate($_order_currency,$currency_rate_date,$qbo_home_currency);

							$Deposit->setCurrencyRef($_order_currency);
							$Deposit->setExchangeRate($currency_rate);
						}

						if(!$pg_npd && is_array($p_list_arr) && !empty($p_list_arr)){
							foreach($p_list_arr as $p_list){
								$qbo_payment_id = (int) $p_list['qbo_payment_id'];
								$amount = $p_list['order_total'];
								if($qbo_payment_id>0){
									$Line = new QuickBooks_IPP_Object_Line();
									$Line->setAmount($amount);

									$LinkedTxn = new QuickBooks_IPP_Object_LinkedTxn();
									$LinkedTxn->setTxnId($qbo_payment_id);
									$LinkedTxn->setTxnType('Payment');
									$LinkedTxn->setTxnLineId(0);

									$Line->setLinkedTxn($LinkedTxn);

									$Deposit->addLine($Line);
								}
							}
						}
						
						//
						if($pg_npd && is_array($p_list_arr) && !empty($p_list_arr)){
							foreach($p_list_arr as $p_list){
								$qbo_sr_id = (isset($wc_qb_sr_map_arr[$p_list['order_id']]))?(int) $wc_qb_sr_map_arr[$p_list['order_id']]:0;
								$amount = $p_list['order_total'];
								if($qbo_sr_id>0){
									$Line = new QuickBooks_IPP_Object_Line();
									$Line->setAmount($amount);

									$LinkedTxn = new QuickBooks_IPP_Object_LinkedTxn();
									$LinkedTxn->setTxnId($qbo_sr_id);
									$LinkedTxn->setTxnType('SalesReceipt');
									$LinkedTxn->setTxnLineId(0);

									$Line->setLinkedTxn($LinkedTxn);

									$Deposit->addLine($Line);
								}
							}
						}
						
						if($pmd['enable_transaction'] && $pmd['txn_expense_acc_id']){
							$Line = new QuickBooks_IPP_Object_Line();
							$dp_amnt = -1 * $this->_abs($total_txn_fee);
							$Line->setAmount($dp_amnt);

							$dp_line_desc = "Transaction Fees for $wc_paymentmethod ".'('.$this->now('m/d').')';
							$Line->setDescription($dp_line_desc);

							$Line->setDetailType('DepositLineDetail');
							$DepositLineDetail = new QuickBooks_IPP_Object_DepositLineDetail();

							$dp_vendor_id = $pmd['vendor_id'];
							$qb_p_method_id = $pmd['qb_p_method_id'];

							if($dp_vendor_id>0){
								$DepositLineDetail->setEntity($dp_vendor_id);
							}

							$DepositLineDetail->setAccountRef($pmd['txn_expense_acc_id']);
							if($qb_p_method_id>0){
								$DepositLineDetail->setPaymentMethodRef($qb_p_method_id);
							}
							
							//
							if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_class) && $this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
								$DepositLineDetail->setClassRef($mw_wc_qbo_sync_inv_sr_txn_qb_class);
							}
							
							$Line->addDepositLineDetail($DepositLineDetail);
							$Deposit->addLine($Line);
						}

						if($total_b_rf_amnt>0){
							$Line = new QuickBooks_IPP_Object_Line();
							$rf_amnt = -1 * $this->_abs($total_b_rf_amnt);

							$Line->setAmount($rf_amnt);
							$dp_line_desc = "Refund for $wc_paymentmethod ".'('.$this->now('m/d').')';

							$Line->setDescription($dp_line_desc);
							$Line->setDetailType('DepositLineDetail');
							$DepositLineDetail = new QuickBooks_IPP_Object_DepositLineDetail();

							$dp_vendor_id = $pmd['vendor_id'];
							$qb_p_method_id = $pmd['qb_p_method_id'];

							if($dp_vendor_id>0){
								$DepositLineDetail->setEntity($dp_vendor_id);
							}

							$DepositLineDetail->setAccountRef($pmd['txn_expense_acc_id']);
							if($qb_p_method_id>0){
								$DepositLineDetail->setPaymentMethodRef($qb_p_method_id);
							}

							$Line->addDepositLineDetail($DepositLineDetail);
							//$Deposit->addLine($Line);
						}

						//$this->_p($Deposit);
						//return false;
						
						$log_title = "";
						$log_details = "";
						$log_status = 0;

						if ($resp = $DepositService->add($Context, $realm, $Deposit)){
							$qbo_dpst_id = $this->qbo_clear_braces($resp);
							$log_title.="Export Deposit\n";
							
							if(!$pg_npd){
								if(count($wc_pmnt_ids)>1){
									$log_details.="Created Deposit with ".count($wc_pmnt_ids)." Payments\n";
								}else{
									$log_details.="Created Deposit with ".count($wc_pmnt_ids)." Payment\n";
								}
							}else{
								if(count($wc_inv_ids)>1){
									$log_details.="Created Deposit with ".count($wc_inv_ids)." Orders\n";
								}else{
									$log_details.="Created Deposit with ".count($wc_inv_ids)." Order\n";
								}
							}
							
							$log_details.="Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}, QuickBooks Deposit ID #{$qbo_dpst_id}";
							
							//
							$log_details.="\nBank Deposit Total: {$total_deposit_amnt}";
							
							if(!empty($wc_inv_ids)){
								$log_details.="\nWooCommerce Orders Included: ".implode(', ',$wc_inv_ids)."\n";
							}
							if(!$pg_npd && !empty($wc_pmnt_ids)){
								$log_details.='WooCommerce Payments Included: '.implode(', ',$wc_pmnt_ids)."\n";
							}
							
							$log_status = 1;
							$this->save_log($log_title,$log_details,'Deposit',$log_status,true,'Add');
							$this->add_qbo_item_obj_into_log_file('Deposit Add',$gateways,$Deposit,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
							return $qbo_dpst_id;

						}else{
							$res_err = $DepositService->lastError($Context);
							$log_title.="Export Deposit Error\n";
							$log_details.="Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}\n";

							if(!empty($wc_inv_ids)){
								$log_details.="WooCommerce Orders Included: ".implode(', ',$wc_inv_ids)."\n";
							}
							if(!$pg_npd && !empty($wc_pmnt_ids)){
								$log_details.='WooCommerce Payments Included: '.implode(', ',$wc_pmnt_ids)."\n";
							}
							
							$log_details.="Error:{$res_err}";
							$this->save_log($log_title,$log_details,'Deposit',$log_status,true,'Add');
							$this->add_qbo_item_obj_into_log_file('Deposit Add',$gateways,$Deposit,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
							return false;
						}
					}else{
						if(!$single_pmnt_id){
							$this->save_log('Deposit cron run - no payments to process.',"Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}",'Deposit',2);
						}else{
							$idi = ($ps_order_status!='')?'Order':'Payment';
							$this->save_log('Export Deposit Error (Individual)',"Incorrect deposit amount\n{$idi} #{$single_pmnt_id} Gateway: {$wc_paymentmethod} , Currency: {$pmap_currency}",'Deposit',2);
						}
					}

				}
			}
		}
	}
	
	public function Sr_AddJournalEntry($je_data,$je_refund=false){
		if($this->is_connected()){
			$manual = $this->get_array_isset($je_data,'manual',false);
			$wc_inv_id = (int) $this->get_array_isset($je_data,'wc_inv_id',0);
			$qbo_sr_id = (int) $this->get_array_isset($je_data,'qbo_sr_id',0);			
			$qbo_customer_id = (int) $this->get_array_isset($je_data,'qbo_customer_id',0);
			
			$txn_fee_amount = $this->get_array_isset($je_data,'txn_fee_amount',0);
			
			$date = $this->get_array_isset($je_data,'date','');
			$date = $this->view_date($date);
			
			$qbo_account_id = (int) $this->get_array_isset($je_data,'qbo_account_id',0);
			$txn_expense_acc_id = (int) $this->get_array_isset($je_data,'txn_expense_acc_id',0);

			$_order_currency = $this->get_array_isset($je_data,'order_currency','',true);
			
			if(!$txn_expense_acc_id){
				$this->save_log('Export Transaction Fee Error #'.$qbo_sr_id,'QuickBooks Expense Account ID Not Found','Journal Entry',0);
				return false;
			}
			
			if($qbo_sr_id && $txn_fee_amount>0){
				$Context = $this->Context;
				$realm = $this->realm;
				
				$JournalEntryService = new QuickBooks_IPP_Service_JournalEntry();
				if($je_refund){
					$chk_Je = $JournalEntryService->query($Context, $realm, "SELECT * FROM JournalEntry WHERE DocNumber = 'R-{$qbo_sr_id}' ");
				}else{
					$chk_Je = $JournalEntryService->query($Context, $realm, "SELECT * FROM JournalEntry WHERE DocNumber = '{$qbo_sr_id}' ");
				}

				if($chk_Je && !empty($chk_Je)){
					return false;
				}
				
				$JournalEntry = new QuickBooks_IPP_Object_JournalEntry();
				if($je_refund){
					$JournalEntry->setDocNumber('R-'.$qbo_sr_id);
				}else{
					$JournalEntry->setDocNumber($qbo_sr_id);
				}
				
				$JournalEntry->setTxnDate($date);
				
				/**/
				$mw_wc_qbo_sync_inv_sr_txn_qb_department = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_department');
				$mw_wc_qbo_sync_inv_sr_txn_qb_class = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');

				// Debit line
				$Line1 = new QuickBooks_IPP_Object_Line();
				$Line1->setDescription('Transactions Fee Debit');
				$Line1->setAmount($txn_fee_amount);
				$Line1->setDetailType('JournalEntryLineDetail');

				$Detail1 = new QuickBooks_IPP_Object_JournalEntryLineDetail();
				$Detail1->setPostingType('Debit');

				if($je_refund){
					$Detail1->setAccountRef("{-$qbo_account_id}");
				}else{
					$Detail1->setAccountRef("{-$txn_expense_acc_id}");
				}

				//Customer
				$Entity = new QuickBooks_IPP_Object_Entity();
				$Entity->setType('Customer');
				$Entity->setEntityRef("{-$qbo_customer_id}");
				$Detail1->setLinkedTxn($Entity);
				
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_department)){
					$Detail1->setDepartmentRef($mw_wc_qbo_sync_inv_sr_txn_qb_department);
				}
				
				//
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_class) && $this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
					$Detail1->setClassRef($mw_wc_qbo_sync_inv_sr_txn_qb_class);
				}
				
				$Line1->addJournalEntryLineDetail($Detail1);

				//LinkedTxn
				$LinkedTxn = new QuickBooks_IPP_Object_LinkedTxn();
				$LinkedTxn->setTxnId("{-$qbo_sr_id}");
				$LinkedTxn->setTxnType('SalesReceipt');
				$Line1->setLinkedTxn($LinkedTxn);

				$JournalEntry->addLine($Line1);
				
				// Credit line
				$Line2 = new QuickBooks_IPP_Object_Line();
				$Line2->setDescription('Transactions Fee Credit');
				$Line2->setAmount($txn_fee_amount);
				$Line2->setDetailType('JournalEntryLineDetail');

				$Detail2 = new QuickBooks_IPP_Object_JournalEntryLineDetail();
				$Detail2->setPostingType('Credit');

				if($je_refund){
					$Detail2->setAccountRef("{-$txn_expense_acc_id}");
				}else{
					$Detail2->setAccountRef("{-$qbo_account_id}");
				}
				
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_department)){
					$Detail2->setDepartmentRef($mw_wc_qbo_sync_inv_sr_txn_qb_department);
				}
				
				//
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_class) && $this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
					$Detail2->setClassRef($mw_wc_qbo_sync_inv_sr_txn_qb_class);
				}
				
				$Line2->addJournalEntryLineDetail($Detail2);
				$JournalEntry->addLine($Line2);

				//JE Currency
				$qbo_home_currency = $this->get_qbo_company_setting('h_currency');
				if($_order_currency!='' && $qbo_home_currency!='' && $_order_currency!=$qbo_home_currency){

					$currency_rate_date = $date;
					$currency_rate = $this->get_qbo_cur_rate($_order_currency,$currency_rate_date,$qbo_home_currency);

					$JournalEntry->setCurrencyRef($_order_currency);
					$JournalEntry->setExchangeRate($currency_rate);
				}

				$log_title = "";
				$log_details = "";
				$log_status = 0;
				
				//$this->_p($je_data);
				//$this->_p($JournalEntry);
				//return false;
				if ($resp = $JournalEntryService->add($Context, $realm, $JournalEntry)){
					$qbo_je_id = $this->qbo_clear_braces($resp);
					$log_title.="Export Transaction Fee #$qbo_sr_id\n";
					$log_details.="QuickBooks Journal Entry ID is #$qbo_je_id\n";
					$log_details.="WooCommerce Order #{$wc_inv_id}";
					$log_status = 1;

					$this->save_log($log_title,$log_details,'Journal Entry',$log_status,true,'Add');
					$this->add_qbo_item_obj_into_log_file('Journal Entry Add',$je_data,$JournalEntry,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);

					return $qbo_je_id;
				}else{
					$res_err = $JournalEntryService->lastError($Context);
					$log_title.="Export Transaction Fee Error #$qbo_sr_id\n";
					$log_details.="WooCommerce Order #{$wc_inv_id}\n";
					$log_details.="Error:$res_err";
					$this->save_log($log_title,$log_details,'Journal Entry',$log_status,true,'Add');
					$this->add_qbo_item_obj_into_log_file('Journal Entry Add',$je_data,$JournalEntry,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
					return false;
				}
			}
		}
	}
	
	public function AddJournalEntry($je_data,$je_refund=false){
		if($this->is_connected()){
			$manual = $this->get_array_isset($je_data,'manual',false);

			$wc_payment_id = (int) $this->get_array_isset($je_data,'wc_payment_id',0);
			$qbo_payment_id = (int) $this->get_array_isset($je_data,'qbo_payment_id',0);

			$wc_inv_id = (int) $this->get_array_isset($je_data,'wc_inv_id',0);
			$qbo_invoice_id = (int) $this->get_array_isset($je_data,'qbo_invoice_id',0);

			$qbo_customer_id = (int) $this->get_array_isset($je_data,'qbo_customer_id',0);

			$txn_fee_amount = $this->get_array_isset($je_data,'txn_fee_amount',0);

			$date = $this->get_array_isset($je_data,'date','');
			$date = $this->view_date($date);

			$qbo_account_id = (int) $this->get_array_isset($je_data,'qbo_account_id',0);
			$txn_expense_acc_id = (int) $this->get_array_isset($je_data,'txn_expense_acc_id',0);

			$_order_currency = $this->get_array_isset($je_data,'order_currency','',true);

			if(!$txn_expense_acc_id){
				$this->save_log('Export Transaction Fee Error #'.$qbo_payment_id,'QuickBooks Expense Account ID Not Found','Journal Entry',0);
				return false;
			}

			if($qbo_payment_id && $txn_fee_amount>0){
				$Context = $this->Context;
				$realm = $this->realm;

				$JournalEntryService = new QuickBooks_IPP_Service_JournalEntry();
				if($je_refund){
					$chk_Je = $JournalEntryService->query($Context, $realm, "SELECT * FROM JournalEntry WHERE DocNumber = 'R-{$qbo_payment_id}' ");
				}else{
					$chk_Je = $JournalEntryService->query($Context, $realm, "SELECT * FROM JournalEntry WHERE DocNumber = '{$qbo_payment_id}' ");
				}

				if($chk_Je && !empty($chk_Je)){
					return false;
				}

				$JournalEntry = new QuickBooks_IPP_Object_JournalEntry();
				if($je_refund){
					$JournalEntry->setDocNumber('R-'.$qbo_payment_id);
				}else{
					$JournalEntry->setDocNumber($qbo_payment_id);
				}

				$JournalEntry->setTxnDate($date);
				
				/**/
				$mw_wc_qbo_sync_inv_sr_txn_qb_department = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_department');
				$mw_wc_qbo_sync_inv_sr_txn_qb_class = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');
				
				// Debit line
				$Line1 = new QuickBooks_IPP_Object_Line();
				$Line1->setDescription('Transactions Fee Debit');
				$Line1->setAmount($txn_fee_amount);
				$Line1->setDetailType('JournalEntryLineDetail');

				$Detail1 = new QuickBooks_IPP_Object_JournalEntryLineDetail();
				$Detail1->setPostingType('Debit');

				if($je_refund){
					$Detail1->setAccountRef("{-$qbo_account_id}");
				}else{
					$Detail1->setAccountRef("{-$txn_expense_acc_id}");
				}

				//Customer
				$Entity = new QuickBooks_IPP_Object_Entity();
				$Entity->setType('Customer');
				$Entity->setEntityRef("{-$qbo_customer_id}");
				$Detail1->setLinkedTxn($Entity);
				
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_department)){
					$Detail1->setDepartmentRef($mw_wc_qbo_sync_inv_sr_txn_qb_department);
				}
				
				//
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_class) && $this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
					$Detail1->setClassRef($mw_wc_qbo_sync_inv_sr_txn_qb_class);
				}

				$Line1->addJournalEntryLineDetail($Detail1);
				
				//LinkedTxn
				$LinkedTxn = new QuickBooks_IPP_Object_LinkedTxn();
				$LinkedTxn->setTxnId("{-$qbo_payment_id}");
				$LinkedTxn->setTxnType('ReceivePayment');
				$Line1->setLinkedTxn($LinkedTxn);

				$JournalEntry->addLine($Line1);

				// Credit line
				$Line2 = new QuickBooks_IPP_Object_Line();
				$Line2->setDescription('Transactions Fee Credit');
				$Line2->setAmount($txn_fee_amount);
				$Line2->setDetailType('JournalEntryLineDetail');

				$Detail2 = new QuickBooks_IPP_Object_JournalEntryLineDetail();
				$Detail2->setPostingType('Credit');

				if($je_refund){
					$Detail2->setAccountRef("{-$txn_expense_acc_id}");
				}else{
					$Detail2->setAccountRef("{-$qbo_account_id}");
				}
				
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_department)){
					$Detail2->setDepartmentRef($mw_wc_qbo_sync_inv_sr_txn_qb_department);
				}
				
				//
				if(!empty($mw_wc_qbo_sync_inv_sr_txn_qb_class) && $this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
					$Detail2->setClassRef($mw_wc_qbo_sync_inv_sr_txn_qb_class);
				}
				
				$Line2->addJournalEntryLineDetail($Detail2);
				$JournalEntry->addLine($Line2);

				//JE Currency
				$qbo_home_currency = $this->get_qbo_company_setting('h_currency');
				if($_order_currency!='' && $qbo_home_currency!='' && $_order_currency!=$qbo_home_currency){

					$currency_rate_date = $date;
					$currency_rate = $this->get_qbo_cur_rate($_order_currency,$currency_rate_date,$qbo_home_currency);

					$JournalEntry->setCurrencyRef($_order_currency);
					$JournalEntry->setExchangeRate($currency_rate);
				}

				$log_title = "";
				$log_details = "";
				$log_status = 0;

				//$this->_p($je_data);
				//$this->_p($JournalEntry);
				//return false;
				if ($resp = $JournalEntryService->add($Context, $realm, $JournalEntry)){
					$qbo_je_id = $this->qbo_clear_braces($resp);
					$log_title.="Export Transaction Fee #$qbo_payment_id\n";
					$log_details.="QuickBooks Journal Entry ID is #$qbo_je_id\n";
					$log_details.="WooCommerce Order #{$wc_inv_id}";
					$log_status = 1;

					$this->save_log($log_title,$log_details,'Journal Entry',$log_status,true,'Add');
					$this->add_qbo_item_obj_into_log_file('Journal Entry Add',$je_data,$JournalEntry,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);

					return $qbo_je_id;
				}else{
					$res_err = $JournalEntryService->lastError($Context);
					$log_title.="Export Transaction Fee Error #$qbo_payment_id\n";
					$log_details.="WooCommerce Order #{$wc_inv_id}\n";
					$log_details.="Error:$res_err";
					$this->save_log($log_title,$log_details,'Journal Entry',$log_status,true,'Add');
					$this->add_qbo_item_obj_into_log_file('Journal Entry Add',$je_data,$JournalEntry,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
					return false;
				}
			}
		}
	}

	public function get_je_data_from_pmnt_data($payment_data,$pm_map_data,$je_ed=array()){
		$return = array();
		if(is_array($payment_data) && !empty($payment_data) && is_array($pm_map_data) && !empty($pm_map_data) && is_array($je_ed) && !empty($je_ed)){
			$is_txn_fee_sync = false;

			// Check either fee column - not gated by payment method so any gateway's fee is picked up
			$_txn_fee_amount = (float) ($payment_data['stripe_txn_fee'] ?? 0) ?: (float) ($payment_data['paypal_txn_fee'] ?? 0);
			if($_txn_fee_amount > 0){
				$is_txn_fee_sync = true;
			}
			
			if($is_txn_fee_sync){
				//Currently only home currency fee sync enabled
				$wc_currency = get_woocommerce_currency();
				if($wc_currency!=$payment_data['order_currency']){
					$is_txn_fee_sync = false;
				}
			}

			if($is_txn_fee_sync){
				$return['wc_inv_id'] = $payment_data['order_id'];
				/*
				$return['wc_inv_no'] = $je_ed['wc_inv_no'];
				$return['qbo_invoice_id'] = $je_ed['qbo_invoice_id'];
				$return['qbo_customer_id'] = $je_ed['qbo_customer_id'];
				$return['qbo_payment_id'] = $je_ed['qbo_payment_id'];
				*/
				foreach($je_ed as $ed_k => $ed_v){
					if(!isset($return[$ed_k])){
						$return[$ed_k] = $ed_v;
					}
				}
				
				$return['wc_payment_id'] = $payment_data['payment_id'];

				$return['payment_method'] = $payment_data['payment_method'];
				
				$return['txn_fee_amount'] = $_txn_fee_amount;
				

				$return['qbo_account_id'] = $pm_map_data['qbo_account_id'];
				$return['txn_expense_acc_id'] = $pm_map_data['txn_expense_acc_id'];

				$return['date'] = $payment_data['paid_date'];
				$return['order_currency'] = $payment_data['order_currency'];
			}
		}
		return $return;
	}
	
	/**/
	public function AddPayment($payment_data,$customer_data=array(),$p_order_data=array()){
		//$this->include_sync_functions('AddPayment');
		$fn_name = 'AddPayment';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function save_payment_id_map($payment_id,$qbo_pmnt_id,$is_wc_order=0){
		$payment_id = intval($payment_id);
		$qbo_pmnt_id = intval($qbo_pmnt_id);

		$is_wc_order = intval($is_wc_order);

		if($qbo_pmnt_id && $qbo_pmnt_id){
			global $wpdb;
			$save_data = array();
			$save_data['qbo_payment_id'] = $qbo_pmnt_id;
			$table = $wpdb->prefix.'mw_wc_qbo_sync_payment_id_map';
			$table = esc_sql($table);

			//$this->get_field_by_val($table,'id','wc_payment_id',$payment_id)
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			$pim_row = $this->get_row($wpdb->prepare("SELECT `id` FROM {$table} WHERE `wc_payment_id` = %d AND `is_wc_order` = %d LIMIT 0,1 ",$payment_id,$is_wc_order));

			if(is_array($pim_row) && !empty($pim_row)){
				$pim_id = $pim_row['id'];
				$wpdb->update($table,$save_data,array('id'=>$pim_id),array('%d'),array('%d'));
			}else{
				$save_data['is_wc_order'] = $is_wc_order;
				$save_data['wc_payment_id'] = $payment_id;
				$wpdb->insert($table, $save_data);
			}
		}
	}

	public function check_payment_get_obj($payment_data,$qbo_invoice_id=0,$qbo_customer_id=0){
		if($this->is_connected()){
			$is_payment_exists = false;
			$payment_id = (int) $this->get_array_isset($payment_data,'payment_id',0);
			global $wpdb;
			$Context = $this->Context;
			$realm = $this->realm;

			if($payment_id){
				$payment_id_map_row = $this->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map WHERE `wc_payment_id` = %d AND `qbo_payment_id` > 0 AND `is_wc_order` = 0 ",$payment_id));
				if(is_array($payment_id_map_row) && !empty($payment_id_map_row)){
					$qbo_payment_id = (int) $payment_id_map_row['qbo_payment_id'];
					$PaymentService = new QuickBooks_IPP_Service_Payment();
					$Payment_Row = $PaymentService->query($Context, $realm, "SELECT * FROM Payment WHERE Id = '$qbo_payment_id' ");
					//$this->_p($Payment_Row,true);
					if($Payment_Row && !empty($Payment_Row)){
						$is_payment_exists = true;
					}
				}
			}
			return $is_payment_exists;
		}
	}

	//04-05-2017
	public function if_sync_os_payment($invoice_data){
		/**/
		if(is_array($invoice_data) && isset($invoice_data['mw_qbo_yithwgcp']) && isset($invoice_data['mw_qbo_yithwgcp'])){
			return true;
		}
		
		$_order_currency = $this->get_array_isset($invoice_data,'_order_currency','',true);
		$_payment_method = $this->get_array_isset($invoice_data,'_payment_method','',true);
		$order_status = $this->get_array_isset($invoice_data,'order_status','',true);

		# Empty/unmapped payment methods fall back to the "Other" mapping. Refs Xero#78
		$payment_method_map_data  = $this->get_pm_map_data_with_other_fallback($_payment_method,$_order_currency);
		$ps_order_status = $this->get_array_isset($payment_method_map_data,'ps_order_status','',true);
		if($order_status!='' && $order_status==$ps_order_status){
			return true;
		}
		return false;
	}
	
	public function check_os_payment_get_obj($payment_data,$qbo_invoice_id=0,$qbo_customer_id=0){
		if($this->is_connected()){
			$is_payment_exists = false;
			$payment_id = (int) $this->get_array_isset($payment_data,'wc_inv_id',0); // order_id
			global $wpdb;
			$Context = $this->Context;
			$realm = $this->realm;

			if($payment_id){
				$payment_id_map_row = $this->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map WHERE `wc_payment_id` = %d AND `qbo_payment_id` > 0 AND `is_wc_order` = 1 ",$payment_id));
				if(is_array($payment_id_map_row) && !empty($payment_id_map_row)){
					$qbo_payment_id = (int) $payment_id_map_row['qbo_payment_id'];
					$PaymentService = new QuickBooks_IPP_Service_Payment();
					$Payment_Row = $PaymentService->query($Context, $realm, "SELECT * FROM Payment WHERE Id = '$qbo_payment_id' ");
					//$this->_p($Payment_Row,true);
					if($Payment_Row && !empty($Payment_Row)){
						$is_payment_exists = true;
					}
				}
			}
			return $is_payment_exists;
		}
	}
	
	public function is_wc_deposit_pmnt_order($invoice_data,$is_dp_main_order=false){
		if($this->is_plugin_active('woocommerce-deposits','woocommmerce-deposits') && $this->option_checked('mw_wc_qbo_sync_enable_wc_deposit')){
			if(is_array($invoice_data) && !empty($invoice_data)){
				$qbo_inv_items = (isset($invoice_data['qbo_inv_items']))?$invoice_data['qbo_inv_items']:array();
				if(is_array($qbo_inv_items) && !empty($qbo_inv_items)){
					foreach($qbo_inv_items as $qii){
						if(isset($qii['original_order_id'])){
							return $qii['original_order_id'];							
						}
						if($is_dp_main_order && isset($qii['deposit_full_amount_ex_tax'])){
							return true;
						}
					}
				}
			}
		}
		return false;
	}
	
	/**/
	public function PushOsPayment($payment_data,$customer_data=array()){
		//$this->include_sync_functions('PushOsPayment');
		$fn_name = 'PushOsPayment';
		if(!empty($fn_name)){
			$fn_file_path = plugin_dir_path( __FILE__ ) . 'sync-functions'. DIRECTORY_SEPARATOR .$fn_name.'.php';
			if(file_exists($fn_file_path)){
				//return require_once($fn_file_path);
				return require($fn_file_path);
			}
		}
	}
	
	public function if_sync_payment($payment_data,$block_realtime_gateways=true){
		return true;
		$_payment_method = $this->get_array_isset($payment_data,'_payment_method','',true);
		$manual = $this->get_array_isset($payment_data,'manual',false);
		if($block_realtime_gateways && !$manual && ($_payment_method=='bacs' || $_payment_method=='cheque' || $_payment_method=='cod')){
			//return false;
		}
		return true;
	}
	
	public function get_domain(){
		$u_sn = false;
		if($u_sn && isset($_SERVER['SERVER_NAME']) && !empty($_SERVER['SERVER_NAME'])){
			return sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME']));
		}else{
			$siteurl = $this->get_option('siteurl'); //get_site_url
			if(!empty($siteurl)){
				$psurl = parse_url($siteurl);
				if(is_array($psurl) && isset($psurl['host'])){
					return $psurl['host'];
				}
			}			
		}
		return '';
	}
	
	public function get_plugin_ip(){
		$s_laddr = (isset($_SERVER['LOCAL_ADDR']))?sanitize_text_field(wp_unslash($_SERVER['LOCAL_ADDR'])):'';
		$usersip = isset($_SERVER['SERVER_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_ADDR'])) : $s_laddr;
		
		//
		$u_sn = false;
		$sname = ($u_sn && isset($_SERVER['SERVER_NAME']) && !empty($_SERVER['SERVER_NAME']))?sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME'])):$this->get_domain();
		if(empty($usersip) && !empty($sname)){
			$usersip = gethostbyname($sname);
		}
		return $usersip;
	}
	
	public function get_plugin_connection_dir(){
		$dirpath = dirname(__FILE__);
		return $dirpath;
	}

	//07-03-2017
	
	/**/
	public function get_remote_access_token_from_license_key(){
		$a_token = '';
		$l_key = $this->get_option('mw_wc_qbo_sync_license','');
		if(!empty($l_key)){
			$rat_url = $this->quickbooks_connection_dashboard_url.'/wc-qbo-return-access-token.php';
			
			$server_name = $this->get_domain();
			//$wc_qbo_plugin_dirpath = $this->get_plugin_connection_dir();
			//$wc_qbo_plugin_usersip = $this->get_plugin_ip();
			
			$requestHeader = array(
				'Accept' => 'application/json',
				'Licensekey' => $l_key,				
				'Servername' => $server_name,
				//'Dirpath' => $wc_qbo_plugin_dirpath,
				//'Userip' => $wc_qbo_plugin_usersip,
			);
			
			$params = array(
				//'timeout' => 10,
				'headers' => $requestHeader,
			);
			
			$response = $this->dash_remote_get($rat_url, $params);
			$is_res_ok = false;
			
			if (is_array( $response )){
				$response_code = wp_remote_retrieve_response_code( $response );
				if($response_code == 200){
					$is_res_ok = true;
				}
			}

			if($is_res_ok && $response['body']!=''){
				$atd = json_decode($response['body']);
				if(is_array($atd) && isset($atd['access_token']) && !empty($atd['access_token'])){
					$a_token = $atd['access_token'];
				}
			}
			
		}
		return $a_token;
	}
	
	/**
	 * Is the circuit breaker open for one service on this request?
	 *
	 * Always read fresh, never snapshotted: an earlier call in the same request can
	 * trip the breaker, and reusing a stale "closed" reading is exactly what lets
	 * several timeouts stack onto one page render. Repeated reads are cheap - WP
	 * caches a missing transient for the rest of the request. Refs #425.
	 *
	 * @param string $service         'qbo' or 'dash'.
	 * @param bool   $connection_page True while rendering the connection settings
	 *                                page, where the user is explicitly asking us
	 *                                to attempt the network, so the breaker is
	 *                                bypassed.
	 * @return bool
	 */
	private function api_breaker_open($service,$connection_page=false){
		if($connection_page){
			return false;
		}

		if(!function_exists('mw_wc_qbo_sync_api_is_down')){
			return false;
		}

		return mw_wc_qbo_sync_api_is_down($service);
	}

	/**
	 * GET the MyWorks dashboard with a bounded timeout, recording the outcome
	 * against the dashboard circuit breaker.
	 *
	 * These calls had no explicit timeout and so inherited WP's 5s default, which
	 * is survivable on its own but stacks up with the QBO calls in the same
	 * request. Bounding them explicitly - and remembering a failure - keeps a
	 * dashboard outage off the critical path of a page render. Refs #425.
	 *
	 * @param string $url    Dashboard endpoint.
	 * @param array  $params wp_remote_get() args.
	 * @return array|WP_Error
	 */
	private function dash_remote_get($url,$params=array()){
		if(!isset($params['timeout'])){
			$params['timeout'] = (function_exists('mw_wc_qbo_sync_is_interactive_request') && mw_wc_qbo_sync_is_interactive_request())?8:20;
		}

		$response = wp_remote_get($url,$params);

		if(function_exists('mw_wc_qbo_sync_api_trip')){
			if(is_wp_error($response)){
				# http_request_failed is WP's transport-level failure: DNS, connect,
				# or timeout. Anything else is an answer we can act on.
				if('http_request_failed' === $response->get_error_code()){
					mw_wc_qbo_sync_api_trip('dash');
				}
			}else{
				mw_wc_qbo_sync_api_clear('dash');
			}
		}

		return $response;
	}

	/**/
	public function creds($f_remote=false,$check_oauth2_refresh=false){
		if($this->option_checked('mw_wc_qbo_sync_is_oauth2_qb_connection_fa')){
			return $this->creds_v2_oauth2([],$f_remote,$check_oauth2_refresh);
		}
		
		$ses_cred_a = false;
		if($this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk') && $ses_cred_a){
			$qbo_con_creds = $this->get_session_val('qbo_con_creds',array());
			if(!$this->get_session_val('new_con_number_rts',0) && !$this->get_session_val('new_access_token_rts',0) && is_array($qbo_con_creds) && !empty($qbo_con_creds)){
				//$qbo_con_creds = array_map(array($this,'ext_aes_dec'),$qbo_con_creds);
				$this->creds = $qbo_con_creds;
				return false;
			}
		}
		
		$creds = array();
		
		//New Functionality		
		if(empty($this->get_option('mw_wc_qbo_sync_license','')) || empty($this->get_option('mw_wc_qbo_sync_access_token',''))){
			return $creds;
		}
		
		//
		if(empty($this->get_option('mw_wc_qbo_sync_localkey',''))){
			return $creds;
		}
		
		$localkey = $this->get_option('mw_wc_qbo_sync_conn_cred_local_key','');
		
		$conn_cred_secret_key = '5KQ4JEPBBPM1JPM';
		$localkeydays = 7;
		$allowcheckfaildays = 7;
		
		$checkdate = date("Ymd");		
		$localkeyvalid = false;
		$localkeyresults = array();
		
		if(!$f_remote){
			if($localkey) {
				$localkey = str_replace("\n", '', $localkey);
				$localdata = substr($localkey, 0, strlen($localkey) - 32);
				$md5hash = substr($localkey, strlen($localkey) - 32);
				if($md5hash == md5($localdata . $conn_cred_secret_key)) {
					$localdata = strrev($localdata);
					$md5hash = substr($localdata, 0, 32);
					$localdata = substr($localdata, 32);
					$localdata = base64_decode($localdata);
					$localkeyresults = is_string($localdata) ? unserialize($localdata) : $localdata;
					$originalcheckdate = $localkeyresults['checkdate'];
					
					if ($md5hash == md5($originalcheckdate . $conn_cred_secret_key)) {
						$localexpiry = date("Ymd", mktime(0, 0, 0, date("m"), date("d") - $localkeydays, date("Y")));
						if ($originalcheckdate > $localexpiry) {
							$localkeyvalid = true;
							$creds = $localkeyresults;							
						}
					}
				}
			}
		}
		
		if(!$localkeyvalid){
			$server_name = $this->get_domain();
			$wc_qbo_plugin_dirpath = $this->get_plugin_connection_dir();
			$wc_qbo_plugin_usersip = $this->get_plugin_ip();
			/*
			$requestHeader = array(
				'Accept: application/json',
				'Licensekey: '.$this->get_option('mw_wc_qbo_sync_license',''),
				'Accesstoken: '.$this->get_option('mw_wc_qbo_sync_access_token',''),
				'Servername: '.$server_name,
				'Connectionnumber: '.$this->get_option('mw_wc_qbo_sync_connection_number',1),
				'Sandboxmode: '.$this->get_option('mw_wc_qbo_sync_sandbox_mode','no'),
				'Dirpath: '.$wc_qbo_plugin_dirpath,
				'Userip: '.$wc_qbo_plugin_usersip,
			);
			*/
			
			$requestHeader = array(
				'Accept' => 'application/json',
				'Licensekey' => $this->get_option('mw_wc_qbo_sync_license',''),
				'Accesstoken' => $this->get_option('mw_wc_qbo_sync_access_token',''),
				'Servername' => $server_name,
				'Connectionnumber' => $this->get_option('mw_wc_qbo_sync_connection_number',1),
				'Sandboxmode' => $this->get_option('mw_wc_qbo_sync_sandbox_mode','no'),
				'Dirpath' => $wc_qbo_plugin_dirpath,
				'Userip' => $wc_qbo_plugin_usersip,
			);
			
			//$qc_creds_api_url = $this->quickbooks_connection_dashboard_url.'/wc-qbo-get-connection-creds.php';
			$qc_creds_api_url = $this->quickbooks_connection_dashboard_url.'/wc-qbo-get-connection-creds-v2.php';
			if($this->use_new_dash_connection_url()){
				$qc_creds_api_url = $this->get_new_dash_connection_url().'/api/qbo-connection-credentials';
			}			
			
			$params = array(
				//'timeout' => 10,
				'headers' => $requestHeader,
			);
			$response = $this->dash_remote_get($qc_creds_api_url, $params);
			
			//$this->_p($response);
			$is_res_ok = false;
			
			/*
			if($response['status']['statusCode']==200){
				$is_res_ok = true;
			}
			*/
			
			if (is_array( $response )){
				$response_code = wp_remote_retrieve_response_code( $response );
				if($response_code == 200){
					$is_res_ok = true;
				}
			}
			
			if($is_res_ok && $response['body']!=''){
				$creds = json_decode($response['body']);
				$creds = (array) $creds;
				
				if(isset($creds['is_oauth2_connection']) && $creds['is_oauth2_connection']){
					update_option('mw_wc_qbo_sync_is_oauth2_qb_connection_fa','true');
					return $this->creds_v2_oauth2($creds);
				}
				
				if(isset($creds['oauth_access_token']) && isset($creds['oauth_access_token_secret']) && isset($creds['encryption_key'])){
					$force_local_encrypt = false;
					if(!$force_local_encrypt && isset($creds['oauth_access_token_d']) && isset($creds['oauth_access_token_secret_d'])){
						$creds['oauth_access_token'] = $creds['oauth_access_token_d'];
						$creds['oauth_access_token_secret'] = $creds['oauth_access_token_secret_d'];
					}else{
						/**/
						$allow_aes_wc = false;
						if ($allow_aes_wc || function_exists('mcrypt_module_open')) {
							$AES = QuickBooks_Encryption_Factory::create('aes');
							$creds['oauth_access_token'] = $AES->decrypt($creds['encryption_key'], $creds['oauth_access_token']);
							$creds['oauth_access_token_secret'] = $AES->decrypt($creds['encryption_key'], $creds['oauth_access_token_secret']);	
						}else{
							unset($creds['oauth_access_token']);
							unset($creds['oauth_access_token_secret']);
						}
					}				
				}

			}else{
				$localexpiry = date("Ymd", mktime(0, 0, 0, date("m"), date("d") - ($localkeydays + $allowcheckfaildays), date("Y")));
				if(!empty($localkeyresults) && isset($originalcheckdate) && $originalcheckdate > $localexpiry) {
					$creds = $localkeyresults;
				}
			}
			
			if(is_array($creds) && !empty($creds) && isset($creds['oauth_access_token']) && isset($creds['oauth_access_token_secret'])){
				$creds['checkdate'] = $checkdate;
				
				$data_encoded = serialize($creds);
				$data_encoded = base64_encode($data_encoded);
				$data_encoded = md5($checkdate . $conn_cred_secret_key) . $data_encoded;
				$data_encoded = strrev($data_encoded);
				$data_encoded = $data_encoded . md5($data_encoded . $conn_cred_secret_key);
				$data_encoded = wordwrap($data_encoded, 80, "\n", true);
				$localkey = $data_encoded;
				
				if(!empty($localkey)){
					update_option('mw_wc_qbo_sync_conn_cred_local_key',$localkey);
				}
			}
		}

		//$this->_p($creds);
		$this->creds = $creds;

		if(is_array($creds) && !empty($creds)){
			//$creds = array_map(array($this,'ext_aes_enc'),$creds);
		}
		
		if($this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk') && $ses_cred_a){
			$this->set_session_val('qbo_con_creds',$creds);
		}
	}
	
	/**/
	public function creds_v2_oauth2($creds_e=array(),$f_remote=false,$check_oauth2_refresh=false){
		$creds = array();

		if(empty($this->get_option('mw_wc_qbo_sync_license',''))){
			$this->creds = $creds;
			return;
		}		
		
		if(empty($this->get_option('mw_wc_qbo_sync_localkey',''))){
			$this->creds = $creds;
			return;
		}
		
		if(is_array($creds_e) && !empty($creds_e)){
			$creds = $creds_e;
		}else{
			# New - Local Data Support
			$localkey = $this->get_option('mw_wc_qbo_sync_conn_cred_local_key','');
		
			$conn_cred_secret_key = base64_decode('SDg0SEdTa1BYTTgzRlNW');
			$localkeydays = 1;
			$allowcheckfaildays = 1;
			
			$checkdate = date("Ymd");		
			$localkeyvalid = false;
			$localkeyresults = array();
			if(!$f_remote && !$check_oauth2_refresh){
				if($localkey) {
					$localkey = str_replace("\n", '', $localkey);
					$localdata = substr($localkey, 0, strlen($localkey) - 32);
					$md5hash = substr($localkey, strlen($localkey) - 32);
					if($md5hash == md5($localdata . $conn_cred_secret_key)) {
						$localdata = strrev($localdata);
						$md5hash = substr($localdata, 0, 32);
						$localdata = substr($localdata, 32);
						$localdata = base64_decode($localdata);
						$localkeyresults = is_string($localdata) ? unserialize($localdata) : $localdata;
						$originalcheckdate = $localkeyresults['checkdate'];
						
						if ($md5hash == md5($originalcheckdate . $conn_cred_secret_key)) {
							$localexpiry = date("Ymd", mktime(0, 0, 0, date("m"), date("d") - $localkeydays, date("Y")));
							if ($originalcheckdate > $localexpiry) {
								$localkeyvalid = true;
								$creds = $localkeyresults;
								
								# Expire Check
								$s_time = $this->now('Y-m-d H:i:s',$creds['timezone']);
								if(strtotime($creds['oauth_access_expiry']) - 60 < strtotime($s_time)){
									$localkeyvalid = false;
									$creds = [];
								}
							}
						}
					}
				}
			}else{
				update_option('mw_wc_qbo_sync_conn_cred_local_key','',false);
			}

			if(!$localkeyvalid){
				$server_name = $this->get_domain();
				$wc_qbo_plugin_dirpath = $this->get_plugin_connection_dir();
				$wc_qbo_plugin_usersip = $this->get_plugin_ip();
				
				$requestHeader = array(
					'Accept' => 'application/json',
					'Licensekey' => $this->get_option('mw_wc_qbo_sync_license',''),
					'Accesstoken' => $this->get_option('mw_wc_qbo_sync_access_token',''),
					'Servername' => $server_name,
					'Connectionnumber' => $this->get_option('mw_wc_qbo_sync_connection_number',1),
					'Sandboxmode' => $this->get_option('mw_wc_qbo_sync_sandbox_mode','no'),
					'Dirpath' => $wc_qbo_plugin_dirpath,
					'Userip' => $wc_qbo_plugin_usersip,
					'is_oauth2_connection' => '1',
				);		
				
				$qc_creds_api_url = $this->quickbooks_connection_dashboard_url.'/wc-qbo-get-connection-creds-v2.php';
				if($this->use_new_dash_connection_url()){
					$qc_creds_api_url = $this->get_new_dash_connection_url().'/api/qbo-connection-credentials';
				}			

				$params = array(
					//'timeout' => 10,
					'headers' => $requestHeader,
				);
				
				$response = $this->dash_remote_get($qc_creds_api_url, $params);
				$is_res_ok = false;

				if (is_array( $response )){
					$response_code = wp_remote_retrieve_response_code( $response );
					if($response_code == 200){
						$is_res_ok = true;
					}
				}

				if($is_res_ok && $response['body']!=''){
					$creds = json_decode($response['body']);
					$creds = (array) $creds;
				}else{
					/*					
					$localexpiry = date("Ymd", mktime(0, 0, 0, date("m"), date("d") - ($localkeydays + $allowcheckfaildays), date("Y")));
					if(!empty($localkeyresults) && isset($originalcheckdate) && $originalcheckdate > $localexpiry) {
						$creds = $localkeyresults;
					}
					*/					
				}
			}			
		}

		if(!$localkeyvalid && is_array($creds) && !empty($creds)){
			if(isset($creds['oauth_access_token']) && isset($creds['oauth_refresh_token']) && isset($creds['encryption_key'])){
				$force_local_encrypt = false;
				if(!$force_local_encrypt && isset($creds['oauth_access_token_d']) && isset($creds['oauth_refresh_token_d'])){
					$creds['oauth_access_token'] = $creds['oauth_access_token_d'];
					$creds['oauth_refresh_token'] = $creds['oauth_refresh_token_d'];
				}else{
					/**/
					$allow_aes_wc = false;
					if ($allow_aes_wc || function_exists('mcrypt_module_open')) {
						$AES = QuickBooks_Encryption_Factory::create('aes');
						$creds['oauth_access_token'] = $AES->decrypt($creds['encryption_key'], $creds['oauth_access_token']);
						$creds['oauth_refresh_token'] = $AES->decrypt($creds['encryption_key'], $creds['oauth_refresh_token']);	
					}else{
						unset($creds['oauth_access_token']);
						unset($creds['oauth_refresh_token']);
					}
				}				
			}
			
			/**/
			if(isset($creds['oauth_access_token']) && isset($creds['oauth_refresh_token']) && !empty($creds['oauth_access_token'])){
				$qbc_cn_d = array(
					'oauth_access_expiry' => $creds['oauth_access_expiry'],
					'oauth_refresh_expiry' => $creds['oauth_refresh_expiry'],
					'last_refresh_datetime' => $creds['last_refresh_datetime'],
					'timezone' => $creds['timezone'],
					'c_time' => $creds['c_time']
				);
				
				update_option('mw_wc_qbo_sync_oauth2_qbc_cn_d',$qbc_cn_d,true);

				# Local Storage
				$creds['checkdate'] = $checkdate;
				
				$data_encoded = serialize($creds);
				$data_encoded = base64_encode($data_encoded);
				$data_encoded = md5($checkdate . $conn_cred_secret_key) . $data_encoded;
				$data_encoded = strrev($data_encoded);
				$data_encoded = $data_encoded . md5($data_encoded . $conn_cred_secret_key);
				$data_encoded = wordwrap($data_encoded, 80, "\n", true);
				$localkey = $data_encoded;
				
				if(!empty($localkey)){
					update_option('mw_wc_qbo_sync_conn_cred_local_key',$localkey,false);
				}
			}
		}

		//$this->_p($creds);
		$this->creds = $creds;
	}
	
	public function check_oauth2_refresh(){
		if($this->option_checked('mw_wc_qbo_sync_is_oauth2_qb_connection_fa')){
			$qbc_cn_d = get_option('mw_wc_qbo_sync_oauth2_qbc_cn_d');
			if(is_array($qbc_cn_d) && !empty($qbc_cn_d)){
				$s_time = $this->now('Y-m-d H:i:s',$qbc_cn_d['timezone']);
				if(strtotime($qbc_cn_d['oauth_access_expiry']) - 60 < strtotime($s_time)){
					return true;
				}
			}
		}		
		return false;
	}
	
	private function refresh_server_oauth2_connection(){
		$server_name = $this->get_domain();
		$wc_qbo_plugin_dirpath = $this->get_plugin_connection_dir();
		$wc_qbo_plugin_usersip = $this->get_plugin_ip();
		
		$requestHeader = array(
			'Accept' => 'application/json',
			'Licensekey' => $this->get_option('mw_wc_qbo_sync_license',''),
			'Accesstoken' => $this->get_option('mw_wc_qbo_sync_access_token',''),
			'Servername' => $server_name,
			'Connectionnumber' => $this->get_option('mw_wc_qbo_sync_connection_number',1),
			'Sandboxmode' => $this->get_option('mw_wc_qbo_sync_sandbox_mode','no'),
			'Dirpath' => $wc_qbo_plugin_dirpath,
			'Userip' => $wc_qbo_plugin_usersip,
			//'is_oauth2_connection' => '1',
		);	
		$qco2_cr_api_url = $this->quickbooks_connection_dashboard_url.'/wc-qbo-oauth2-connection-refresh.php';
		if($this->use_new_dash_connection_url()){
			$qco2_cr_api_url = $this->get_new_dash_connection_url().'/api/qbo-connection-refresh';
		}		

		$params = array(
			// #401 item 5: bound this OAuth-refresh call explicitly. It can run inline on a
			// front-end request that happens to hit the ~60s token-expiry window; an explicit
			// timeout keeps a slow/unreachable dashboard from stalling that page render.
			'timeout' => 15,
			'headers' => $requestHeader,
		);

		$response = $this->dash_remote_get($qco2_cr_api_url, $params);
		$is_res_ok = false;
		
		if (is_array( $response )){
			$response_code = wp_remote_retrieve_response_code( $response );
			if($response_code == 200){
				$is_res_ok = true;
			}
		}
		
		if($is_res_ok && $response['body']!=''){
			//
		}
	}
	
	private function ext_opsl_crypt($string, $action = 'e' ){
		$secret_key = 'GWT\WLK;^5[B2R+?S39D+RX2=y6@hy.rF)<[8^Q&"9_5wM+)';
		$secret_iv = 'M4>K]r^gLkb&=R"$';
	 
		$output = false;
		$encrypt_method = "AES-256-CBC";
		$key = hash( 'sha256', $secret_key );
		$iv = substr( hash( 'sha256', $secret_iv ), 0, 16 );
	 
		if( $action == 'e' ) {
			$output = base64_encode( openssl_encrypt( $string, $encrypt_method, $key, 0, $iv ) );
		}
		else if( $action == 'd' ){
			$output = openssl_decrypt( base64_decode( $string ), $encrypt_method, $key, 0, $iv );
		}
	 
		return $output;
	}
	
	//Disabled
	private function ext_aes_enc($v){
		return $this->ext_opsl_crypt($v,'e');
		/*
		$AES = QuickBooks_Encryption_Factory::create('aes');
		$e_key = '8?3k%cYtA3=G';
		$salt = '2e3wX(_$~`jT=CW$p%ALPh&4';
		return $AES->encrypt($e_key, $v, $salt);
		*/
	}
	
	//Disabled
	private function ext_aes_dec($v){
		return $this->ext_opsl_crypt($v,'d');
		/*
		$AES = QuickBooks_Encryption_Factory::create('aes');
		$e_key = '8?3k%cYtA3=G';
		return $AES->decrypt($e_key, $v);
		*/
	}
	
	public function check()
	{
		//die('Check');
		if ($arr = $this->load())
		{
			return true;
		}

		return false;
	}
	
	/**/
	public function load()
	{
		//die('#Load');
		$arr = $this->creds;		
		if(is_array($arr) && !empty($arr)){
			$is_oauth2_connection = $this->get_array_isset($arr,'is_oauth2_connection',false);
			if(!$is_oauth2_connection){
				if(isset($arr['oauth_access_token']) &&  isset($arr['oauth_access_token_secret']) && strlen($arr['oauth_access_token']) > 0 && strlen($arr['oauth_access_token_secret']) > 0){
					return $arr;
				}
			}else{
				if(isset($arr['oauth_access_token']) &&  isset($arr['oauth_refresh_token']) && strlen($arr['oauth_access_token']) > 0 && strlen($arr['oauth_refresh_token']) > 0 && isset($arr['oauth_consumer_key']) &&  isset($arr['oauth_consumer_secret']) && strlen($arr['oauth_consumer_key']) > 0 && strlen($arr['oauth_consumer_secret']) > 0){
					if(!isset($arr['qb_flavor'])){
						$arr['qb_flavor'] = QuickBooks_IPP_IDS::FLAVOR_ONLINE;
					}
					return $arr;
				}
			}
		}		
		
		return false;
	}
	
	/**/
	public function test($lite=false)
	{
		if ($creds = $this->load())
		{
			//$this->_p($creds);
			$is_oauth2_connection = $this->get_array_isset($creds,'is_oauth2_connection',false);
			$dsn = null;
			$IPP = new QuickBooks_IPP($dsn, $creds['encryption_key']);
			
			if(!$is_oauth2_connection){
				$authmode = QuickBooks_IPP::AUTHMODE_OAUTHV1;				
			}else{
				$authmode = QuickBooks_IPP::AUTHMODE_OAUTHV2;				
			}
			
			$IPP->authMode(
				$authmode,
				$creds
			);
			
			$sandbox = $this->get_array_isset($creds,'sandbox',false);
			if($sandbox){
				$IPP->sandbox(true);
			}
			
			if ($Context = $IPP->context())
			{
				// Set the IPP flavor
				$IPP->flavor($creds['qb_flavor']);

				# Lite Connection
				if($lite){
					$this->is_connected =true;
					update_option('mw_wc_qbo_sync_qbo_is_connected',1,true);
					$this->set_session_val('qbo_is_connected_rts',1);
					
					return true;
				}

				// Get the base URL if it's QBO
				if ($creds['qb_flavor'] == QuickBooks_IPP_IDS::FLAVOR_ONLINE)
				{
					$cur_version = $IPP->version();

					$IPP->version(QuickBooks_IPP_IDS::VERSION_3);		// Need v3 for this

					$TermService = new QuickBooks_IPP_Service_Term();
					$terms = $TermService->query($Context, $creds['qb_realm'], "SELECT Id FROM Term STARTPOSITION 0 MaxResults 1");

					$IPP->version($cur_version);		// Revert back to whatever they set
				}
				else
				{
					$companies = $IPP->getAvailableCompanies($Context);
				}

				// Check the last error code now...
				if ($IPP->errorCode() == 401 or 			// most calls return this
					$IPP->errorCode() == 3100 or            // OAuth token error
					$IPP->errorCode() == 3200)				// but for some stupid reason the getAvailableCompanies call returns this
				{
					$this->is_connected =false;
					update_option('mw_wc_qbo_sync_qbo_is_connected',0,true);
					$this->set_session_val('qbo_is_connected_rts',1);
					
					return false;
				}
				
				$this->is_connected =true;
				update_option('mw_wc_qbo_sync_qbo_is_connected',1,true);
				$this->set_session_val('qbo_is_connected_rts',1);
				
				return true;
			}
			
		}
		
		$this->is_connected =false;
		update_option('mw_wc_qbo_sync_qbo_is_connected',0,true);
		$this->set_session_val('qbo_is_connected_rts',1);
		
		return false;
	}
	
	public function check_invalid_chars_in_db_conn_info(){
		return false;
		/*
		//$invalid_chars = array('@',':','/','\\','\'','+','?','%','#');
		$invalid_chars = array('+','/','#','%','\'','?');
		foreach($invalid_chars as $char){
			if( strpos( DB_USER, $char ) !== false || strpos( DB_PASSWORD, $char ) !== false || strpos( DB_HOST, $char ) !== false || strpos( DB_NAME, $char ) !== false) {
				return true;
			}
		}
		return false;
		*/
	}

	protected function get_IPP(){
		return $this->IPP;
	}
	
	/**/
	public function connect($lite=false, $connection_page=false){
		$chk_oth_opt = false;
		if($this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk')){
			if(!$this->get_session_val('new_con_number_rts',0,true) && !$this->get_session_val('new_access_token_rts',0,true)){
				$chk_oth_opt = true;
			}
		}

		# New - Real Connection Check Interval Condition
		if(!$lite && !$connection_page && $this->use_connection_interval_restriction()){
			$cdt = $this->now();
			$last_conn_time = get_option('mw_wc_qbo_sync_app_setting_qb_last_connected','');
			if(!empty($last_conn_time)){
				$diff_in_minutes = $this->get_time_difference_in_minutes($last_conn_time,$this->now());
				if($diff_in_minutes <= 45){
					$lite = true;
				}
			}		
			
		}
		
		if (($chk_oth_opt && $this->get_session_val('qbo_is_connected_rts',0)) || ($this->check() && $this->test($lite))){			
			if($this->get_session_val('qbo_is_connected_rts',0)){
				$this->is_connected = ((int) $this->get_option('mw_wc_qbo_sync_qbo_is_connected')==1)?true:false;
			}

			if($this->check_invalid_chars_in_db_conn_info()){
				$this->is_connected =false;
				update_option('mw_wc_qbo_sync_qbo_is_connected',0,true);
				return false;
			}
			$creds = $this->creds;
			if(empty($creds)){
				$this->is_connected =false;
				return false;
			}
			
			//$sandbox = true;
			if(isset($creds['sandbox'])){
				$sandbox = ($creds['sandbox'])?true:false;
			}else{
				$mw_wc_qbo_sync_sandbox_mode = $this->get_option('mw_wc_qbo_sync_sandbox_mode','');
				$sandbox = ($mw_wc_qbo_sync_sandbox_mode=='yes')?true:false;
			}
			
			$is_oauth2_connection = $this->get_array_isset($creds,'is_oauth2_connection',false);
			
			//$dsn = 'mysqli://'.DB_USER.':'.DB_PASSWORD.'@'.DB_HOST.'/'.DB_NAME;
			$dsn = null;
			$IPP = new QuickBooks_IPP($dsn,$creds['encryption_key']);
			
			//$the_username = (isset($creds['app_username']))?$creds['app_username']:'';
			if(!$is_oauth2_connection){
				$authmode = QuickBooks_IPP::AUTHMODE_OAUTHV1;				
			}else{
				$authmode = QuickBooks_IPP::AUTHMODE_OAUTHV2;				
			}
			
			$IPP->authMode(
				$authmode,
				$creds
			);
			
			if ($sandbox)
			{
				// Turn on sandbox mode/URLs
				$IPP->sandbox(true);
			}

			$Context = $IPP->context();

			$realm = (isset($creds['qb_realm']))?$creds['qb_realm']:'';

			$this->Context = $Context;
			$this->realm = $realm;

			$this->IPP = $IPP;

			# New - Update last connected time
			if(!$lite){
				$cdt = $this->now();
				update_option('mw_wc_qbo_sync_app_setting_qb_last_connected',$cdt,true);
			}

		}else{
			update_option('mw_wc_qbo_sync_qbo_is_connected',0,true);
			$this->Context = '';
			$this->realm = '';
		}
	}
	
	public function is_connected(){
		return ($this->is_connected)?true:false;
	}
	public function getContext(){
		return $this->Context;
	}
	public function getRealm(){
		return $this->realm;
	}
	
	/***************************************************************Other Variables******************************************************/
	var $yes_no = array(
    	'no'=>'No',
    	'yes'=>'Yes',
    );

	var $no_yes = array(
    	'no'=>'No',
    	'yes'=>'Yes',
    );

	var $show_per_page = array(
		'10'=>'10',
		'20'=>'20',
		'50'=>'50',
		'100'=>'100',
		'200'=>'200',
		'500'=>'500',
	);

	var $log_save_days = array(
		'30'=>'30',
		'60'=>'60',
		'90'=>'90',
		'120'=>'120',
	);

	var $tax_format = array(
		'TaxExcluded'=>'Exclusive of Tax',
		//'TaxExclusive'=>'Exclusive of Tax',
		'TaxInclusive'=>'Inclusive of Tax'
	);

	var $product_pull_status = array(
		'Pending'=>'Pending Review',
		'publish'=>'Published',
		'draft'=>'Draft',
	);

	var $product_pull_desc_fields = array(
		'none'=>'None',
		'name'=>'WooCommerce Product Name',
		'description'=>'Description',
		'short_description'=>'Short Description',		
	);
	
	var $product_push_purchase_desc_fields = array(
		'none'=>'None',
		'name'=>'WooCommerce Product Name',
		'description'=>'Description',
		'short_description'=>'Short Description',		
	);
	
	var $qbo_webhook_items = array(
		//'Customer'=>'Customer',
		//'Invoice'=>'Order',
		'Product'=>'Product',
		'Inventory'=>'Inventory',
		'Pricing'=>'Pricing',
		//'Category'=>'Category',
		'Payment'=>'Payment',
	);
	
	public function qbo_webhook_items(){
		$qwi = $this->qbo_webhook_items;
		if($this->is_plg_lc_p_l()){
			//return array();
			$qwi = array();
			$qwi['Product'] = 'Product';
			#lpa
			$qwi['Inventory'] = 'Inventory';
			$qwi['Pricing'] = 'Pricing';
		}
		
		if($this->is_plg_lc_p_r()){
			unset($qwi['Payment']);
		}
		
		return $qwi;
	}
	
	var $qbo_rt_push_items = array(
		'Customer'=>'Customer',
		'Invoice'=>'Order',
		'Product'=>'Product',
		'Variation'=>'Variation',
		//'Inventory'=>'Inventory',
		//'Category'=>'Category',
		'Payment'=>'Payment',
		//'Refund'=>'Refund',
	);
	
	public function qbo_rt_push_items(){
		$qrpi = $this->qbo_rt_push_items;		
		if($this->is_plg_lc_p_l()){			
			if(isset($qrpi['Inventory'])){
				//unset($qrpi['Inventory']);#lpa
			}
		}
		return $qrpi;
	}
	
	var $client_dropdown_sort_order = array(
		'dname'=>'Display name',
		'first'=>'First name',
		'last'=>'Last name',
		'company'=>'Company name',
	);

	var $default_show_per_page;

	/***************************************************************Other Functions******************************************************/
	public function if_show_sync_status($it_pp,$ss_spe_limit=200,$i_type='',$s_type='push'){
		/**/
		if($i_type == 'order'){
			$osa = $this->get_option('mw_wc_qbo_sync_order_qbo_sync_as');
			if($osa == 'Per Role' || $osa == 'Per Gateway'){
				return false;
			}
		}		
		
		if($it_pp<=$ss_spe_limit){
			return true;
		}
		return false;
	}

	function is_in_array($array, $key, $key_value){
	  $within_array = false;
	  if(!is_array($array)){
		  return false;
	  }
	  foreach( $array as $k=>$v ){
		if( is_array($v) ){
			$within_array = $this->is_in_array($v, $key, $key_value);
			if( $within_array == true ){
				break;
			}
		} else {
			if( $v == $key_value && $k == $key ){
				$within_array = true;
				break;
			}
		}
	  }
	  return $within_array;
	}
	
	public function array_sanitize($data){		
		if (is_array($data) && !empty($data)) {
			foreach ($data as $key => $value) {
				$data[$key] = $this->array_sanitize($value);
			}
		} else {
			# For empty array - It will return array
			if(is_array($data)){
				return $data;
			}
			
			$data = $this->sanitize($data);
		}

		return $data;		  
	}
	
	public function sanitize($txt,$textarea=false){
		if($txt != ''){
			$txt = trim($txt);
		}
		
		if(empty($txt)){
			return $txt;
		}

		$txt = esc_sql( $txt );
		
		if($textarea){
			$txt = sanitize_textarea_field( $txt );
		}else{
			$txt = sanitize_text_field( $txt );
		}

		return $txt;
	}

	public function escape($str){
		if(!empty($str)){
			//$str = strip_tags( $str );

			$str = esc_html( $str );
			$str = esc_js( $str );			
		}

		return $str;
	}

	public function wc_connection_num(){
		return array_combine(range(1,5), range(1,5));
	}
	
	public function due_days_list_arr(){
		return array_combine(range(1,100), range(1,100));
	}

	public function _p($item='',$dump=false){
		echo '<pre style="background:white;">';
		if(is_object($item) || is_array($item)){
			if($dump){
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump, QITStandard.PHP.DebugCode.DebugFunctionFound -- Debug helper function
				var_dump($item);
			}else{
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r, QITStandard.PHP.DebugCode.DebugFunctionFound -- Debug helper function
				print_r($item);
			}
		}else{
			if($dump){
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump, QITStandard.PHP.DebugCode.DebugFunctionFound -- Debug helper function
				var_dump($item);
			}else{
				echo esc_html($item);
			}

		}
		echo '</pre>';
	}
	public function ipr_p($item='',$dump=false){
		if(isset($_SERVER['REMOTE_ADDR']) && sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) == ''){
			$this->_p($item,$dump);
		}
	}
	public function var_p($key=''){
		if($key!=''){
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Generic utility function, nonce verification handled by callers
			if(isset($_POST[$key])){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitization handled below
				if(!is_array($_POST[$key])){
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wp_unslash
					return sanitize_text_field(wp_unslash(trim($_POST[$key])));
				}
				else{
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wp_unslash
					return array_map('sanitize_text_field', wp_unslash($_POST[$key]));
				}
			}
		}
	}

	public function var_g($key=''){
		if($key!=''){
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Generic utility function, nonce verification handled by callers
			if(isset($_GET[$key])){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wp_unslash
				return sanitize_text_field(wp_unslash(trim($_GET[$key])));
			}
		}
	}
	public function is_post($key=''){
		$return = false;
		$key = trim($key);
		if($key!='' && isset($_POST[$key])){
			$return = true;
		}
		return $return;
	}
	public function get_file_extention($filename=''){
		if(trim($filename!='')){
			$ext = pathinfo($filename, PATHINFO_EXTENSION);
			$ext = strtolower($ext);
			return  $ext;
		}

	}
	
	public function get_sys_timezone(){
		/*New*/
		$ntz_m = true;
		if($ntz_m ){
			return wp_timezone_string();
		}	
		
		//Not in Use
		$tz = $this->get_option('timezone_string');
		if(empty($tz)){
			$offset = $this->get_option('gmt_offset');
			if(!empty($offset)){
				$hours   = (int) $offset;
				$minutes = $this->_abs( ( $offset - (int) $offset ) * 60 );
				$offset_utc  = sprintf( '%+03d:%02d', $hours, $minutes );
				//$offset_utc = 'UTC' . $offset_utc;
				
				$tz = $offset_utc;
				
				/*
				$min    = 60 * $offset;
				$sign   = $min < 0 ? "-" : "+";
				$absmin = $this->_abs($min);
				$tz     = sprintf("UTC%s%02d:%02d", $sign, $absmin/60, $absmin%60);
				*/
			}
		}
		return $tz;
	}
	
	public function converToTz($time="",$toTz='',$fromTz='',$format='Y-m-d H:i:s'){
        // timezone by php friendly values
        $date = new DateTime($time, new DateTimeZone($fromTz));
        $date->setTimezone(new DateTimeZone($toTz));
        $time= $date->format($format);
        return $time;
    }
	
	public function get_cdc_timezone(){
		return 'America/Los_Angeles';
	}
	
	public function now($format='Y-m-d H:i:s',$timezone=''){
		if(empty($timezone)){
			$timezone = $this->get_sys_timezone();
		}		
		if($timezone!=''){
			$now = new DateTime('', new DateTimeZone($timezone));
			$datetime = $now->format($format);
			return $datetime;
		}		
		return date($format);
	}


	public function set_session_msg($key='',$msg=''){
		if(!$this->use_php_session()){
			return $this->set_session_msg_wc($key,$msg);
		}
		
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		if(!isset($_SESSION[$this->session_prefix.'mwqs_session_msg'])){
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			$_SESSION[$this->session_prefix.'mwqs_session_msg'] = array();
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		$_SESSION[$this->session_prefix.'mwqs_session_msg'][$key] = $msg;
	}
	
	#New
	public function set_session_msg_wc($key='',$msg=''){
		$smv = array();
		$smk = 'mwqs_session_msg';
		if(!$this->isset_session($smk)){
			$this->set_session_val($smk,$smv);
		}else{
			$smv = $this->get_session_val($smk);
		}
		
		$smv[$key] = $msg;
		$this->set_session_val($smk,$smv);
	}
	
	public function show_session_msg($key='',$div_class="",$unset=true){
		if(!$this->use_php_session()){
			return $this->show_session_msg_wc($key,$div_class,$unset);
		}
		
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		if(isset($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key])){
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			if(!empty($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key])){
			echo '<div class="mwqs_session_msg_div ' . esc_attr($div_class) . '">';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			if(is_array($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key])){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
				echo wp_kses_post(implode('<br />', $_SESSION[$this->session_prefix.'mwqs_session_msg'][$key]));
			}
			else{
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
				echo wp_kses_post($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key]);
			}
			echo '</div>';
			}

			if($unset){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
				unset($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key]);
			}
		}
	}
	
	#New
	public function show_session_msg_wc($key='',$div_class="",$unset=true){
		$smv = array();
		$smk = 'mwqs_session_msg';
		
		if(!empty($key) && $this->isset_session($smk)){
			$smv = $this->get_session_val($smk);
			if(isset($smv[$key])){
				$msg = $smv[$key];
				if(!empty($msg)){
					echo '<div class="mwqs_session_msg_div ' . esc_attr($div_class) . '">';
					if(is_array($msg)){
						echo wp_kses_post(implode('<br />', $msg));
					}else{
						echo wp_kses_post($msg);
					}
					echo '</div>';
				}
				
				if($unset){
					unset($smv[$key]);
					$this->set_session_val($smk,$smv);
				}
			}
		}
	}

	public function get_session_msg($key='',$div_class="",$unset=true){
		if(!$this->use_php_session()){
			return $this->get_session_msg_wc($key,$div_class,$unset);
		}
		
		$return="";
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		if(isset($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key])){
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			if(!empty($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key])){
				$return.='<div class="mwqs_session_msg_div '.esc_attr($div_class).'">';
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
				if(is_array($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key])){
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
					$return.= wp_kses_post(implode('<br />', $_SESSION[$this->session_prefix.'mwqs_session_msg'][$key]));
				}
				else{
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
					$return.= wp_kses_post($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key]);
				}
				$return.= '</div>';
			}
			if($unset){
			   // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			   unset($_SESSION[$this->session_prefix.'mwqs_session_msg'][$key]);
			}
		}
		return $return;
	}
	
	public function get_session_msg_wc($key='',$div_class="",$unset=true){
		$return="";
		$smv = array();
		$smk = 'mwqs_session_msg';
		
		if(!empty($key) && $this->isset_session($smk)){
			$smv = $this->get_session_val($smk);
			if(isset($smv[$key])){
				$msg = $smv[$key];
				if(!empty($msg)){
					$return.='<div class="mwqs_session_msg_div '.esc_attr($div_class).'">';
					if(is_array($msg)){
						$return.= wp_kses_post(implode('<br />', array_map('esc_html', $msg)));
					}else{						
						$return.= wp_kses_post($msg);
					}
					$return.= '</div>';
				}
				
				if($unset){
					unset($smv[$key]);
					$this->set_session_val($smk,$smv);
				}
			}
		}
		
		return $return;
	}
	
	public function window_redirect($url='',$session_msg=false,$key='',$msg=''){
		if($url!=''){
		?>
		<script type="text/javascript">
			window.location='<?php echo esc_js($url);?>';
		</script>
		<?php
		}
	}

	public function redirect($url=''){
		if(trim($url)!=''){
			header("location:$url");
			exit(0);
		}
	}

	public function view_date($date,$format="Y-m-d"){
		if($date!='' && $date!=NULL && $date!='0000-00-00 00:00:00'){
			// If already in the right format, return as-is
			if(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $date)) {
				$timestamp = strtotime($date);
				if($timestamp !== false) {
					return date($format, $timestamp);
				}
			}
			// Try to parse as timestamp
			$timestamp = strtotime($date);
			if($timestamp !== false) {
				return date($format, $timestamp);
			}
		}
		// Return null only for completely invalid dates - do not fallback to current date
		return null;
	}

	public function view_date_time($date,$format="d-m-Y h:i A"){
		if($date!='' && $date!=NULL && $date!='0000-00-00 00:00:00'){
			$date = strtotime($date);
			return date($format,$date);
		}
	}


	public  function get_paginate_links($total_records=0,$items_per_page=20,$show_total=true,$page=''){
		if($page==''){
			$page = $this->get_page_var();
		}
		
		if($total_records>0){
			$pagination_data = '<div class="mwqs_paginate_div">';

			$i_text = ($total_records>1)?'items':'item';

			if($show_total){
				//$pagination_data.='<div class="tot_div">Total <span>'.$total_records.'</span> '.$i_text.'</div>';
				//
				$total_pages = ceil($total_records / $items_per_page);				
				$pgn_txt = $this->get_pagination_count_txt($page,$total_pages,$total_records,$items_per_page);

				$pagination_data.= '<div class="mwqspd_si_txt">'.$pgn_txt.'</div>';
			}

			if($total_records>$items_per_page){

			$pagination_data.='<div class="pagination">';

			$pagination_data.=paginate_links( array(
								'base' => add_query_arg( 'paged', '%#%' ),
								'format' => '',
								'prev_text' => __('&laquo;', 'mw_wc_qbo_sync'),
								'next_text' => __('&raquo;', 'mw_wc_qbo_sync'),
								'total' => ceil($total_records / $items_per_page),
								'current' => $page,
								'end_size' =>2,
								'mid_size' =>3

								));

			$pagination_data.='</div>';
			}

			$pagination_data.='</div>';

			return $pagination_data;

		}
	}
	
	public function get_pagination_count_txt($page,$total_pages,$count,$itemPerPage){
		$cur_page = ($page==0)?1:$page;
		if ($page != 0) $page--;

		$txt = '';
		if($cur_page<=$total_pages){
			$e_text = ($count>1)?'entries':'entry';
			$txt = 'Showing '.($page*$itemPerPage+1).' to '.(($total_pages==$cur_page || $itemPerPage>=$count)?$count:($page+1)*$itemPerPage).' of '.$count.' '.$e_text;
		}
		return $txt;
	}


	//18-01-2017
	public function get_log_chart_data(){
		global $wpdb;
		$today = $this->now("Y-m-d").' 00:00:00';
        $month = date("Y-m-d H:i:s", mktime(0, 0, 0, $this->now("m"), $this->now("d") - 30, $this->now("Y")));
        $year = date("Y-m-d H:i:s", mktime(0, 0, 0, $this->now("m") - 12, 1, $this->now("Y")));

		$invoiceData = array();
		$result_inv_today = $this->get_data("SELECT date_format(added_date, '%k') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$today' AND `log_type`='Invoice' AND `success`=1 AND `details` NOT LIKE '%Draft Invoice not allowed%' GROUP BY date_format(added_date, '%k')");
		if(!empty($result_inv_today)){
			foreach($result_inv_today as $data){
				$invoiceData['today'][$data['date']] = $data['count'];
			}
		}
		$table = $wpdb->prefix . 'mw_wc_qbo_sync_log';
		$table = esc_sql($table);
		if (strpos($table, $wpdb->prefix) === 0) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name safely escaped above
			$result_inv_month = $this->get_data($wpdb->prepare("SELECT date_format(added_date, '%%e %%M') AS date, COUNT(id) AS count FROM `{$table}` WHERE added_date > %s AND `log_type` = %s AND `success` = 1 AND `details` NOT LIKE %s GROUP BY date_format(added_date, '%%e')", $month, 'Invoice', '%Draft Invoice not allowed%'));
		} else {
			$result_inv_month = array();
		}
		if(!empty($result_inv_month)){
			foreach($result_inv_month as $data){
				$invoiceData['month'][$data['date']] = $data['count'];
			}
		}

		$result_inv_year = $this->get_data("SELECT date_format(added_date, '%M %Y') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$year' AND `log_type`='Invoice' AND `success`=1 AND `details` NOT LIKE '%Draft Invoice not allowed%' GROUP BY date_format(added_date, '%M')");
		if(!empty($result_inv_year)){
			foreach($result_inv_year as $data){
				$invoiceData['year'][$data['date']] = $data['count'];
			}
		}

		//
		$paymentData = array();
		$result_pmnt_today = $this->get_data("SELECT date_format(added_date, '%k') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$today' AND `log_type`='Payment' AND `success`=1 GROUP BY date_format(added_date, '%k')");
		if(!empty($result_pmnt_today)){
			foreach($result_pmnt_today as $data){
				$paymentData['today'][$data['date']] = $data['count'];
			}
		}
		$result_pmnt_month = $this->get_data("SELECT date_format(added_date, '%e %M') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$month' AND `log_type`='Payment' AND `success`=1 GROUP BY date_format(added_date, '%e')");
		if(!empty($result_pmnt_month)){
			foreach($result_pmnt_month as $data){
				$paymentData['month'][$data['date']] = $data['count'];
			}
		}

		$result_pmnt_year = $this->get_data("SELECT date_format(added_date, '%M %Y') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$year' AND `log_type`='Payment' AND `success`=1 GROUP BY date_format(added_date, '%M')");
		if(!empty($result_pmnt_year)){
			foreach($result_pmnt_year as $data){
				$paymentData['year'][$data['date']] = $data['count'];
			}
		}

		//
		$clientData = array();
		$result_cl_today = $this->get_data("SELECT date_format(added_date, '%k') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$today' AND `log_type`='Customer' AND `success`=1 GROUP BY date_format(added_date, '%k')");
		if(!empty($result_cl_today)){
			foreach($result_cl_today as $data){
				$clientData['today'][$data['date']] = $data['count'];
			}
		}
		$result_cl_month = $this->get_data("SELECT date_format(added_date, '%e %M') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$month' AND `log_type`='Customer' AND `success`=1 GROUP BY date_format(added_date, '%e')");
		if(!empty($result_cl_month)){
			foreach($result_cl_month as $data){
				$clientData['month'][$data['date']] = $data['count'];
			}
		}

		$result_cl_year = $this->get_data("SELECT date_format(added_date, '%M %Y') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$year' AND `log_type`='Customer' AND `success`=1 GROUP BY date_format(added_date, '%M')");
		if(!empty($result_cl_year)){
			foreach($result_cl_year as $data){
				$clientData['year'][$data['date']] = $data['count'];
			}
		}

		//
		$errorData = array();
		$result_er_today = $this->get_data("SELECT date_format(added_date, '%k') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$today' AND `success`=0 GROUP BY date_format(added_date, '%k')");
		if(!empty($result_er_today)){
			foreach($result_er_today as $data){
				$errorData['today'][$data['date']] = $data['count'];
			}
		}
		$result_er_month = $this->get_data("SELECT date_format(added_date, '%e %M') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$month' AND `success`=0 GROUP BY date_format(added_date, '%e')");
		if(!empty($result_er_month)){
			foreach($result_er_month as $data){
				$errorData['month'][$data['date']] = $data['count'];
			}
		}

		$result_er_year = $this->get_data("SELECT date_format(added_date, '%M %Y') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$year' AND `success`=0 GROUP BY date_format(added_date, '%M')");
		if(!empty($result_er_year)){
			foreach($result_er_year as $data){
				$errorData['year'][$data['date']] = $data['count'];
			}
		}

		//
		$depositData = array();
		$result_dp_today = $this->get_data("SELECT date_format(added_date, '%k') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$today' AND `log_type`='Deposit' AND `success`=1 GROUP BY date_format(added_date, '%k')");
		if(!empty($result_dp_today)){
			foreach($result_dp_today as $data){
				$depositData['today'][$data['date']] = $data['count'];
			}
		}

		$result_dp_month = $this->get_data("SELECT date_format(added_date, '%e %M') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$month' AND `log_type`='Deposit' AND `success`=1 GROUP BY date_format(added_date, '%e')");
		if(!empty($result_dp_month)){
			foreach($result_dp_month as $data){
				$depositData['month'][$data['date']] = $data['count'];
			}
		}

		$result_dp_year = $this->get_data("SELECT date_format(added_date, '%M %Y') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$year' AND `log_type`='Deposit' AND `success`=1 GROUP BY date_format(added_date, '%M')");
		if(!empty($result_dp_year)){
			foreach($result_dp_year as $data){
				$depositData['year'][$data['date']] = $data['count'];
			}
		}

		//
		$productData = array();
		$result_prd_today = $this->get_data("SELECT date_format(added_date, '%k') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$today' AND `log_type`='Product' AND `success`=1 GROUP BY date_format(added_date, '%k')");
		if(!empty($result_prd_today)){
			foreach($result_prd_today as $data){
				$productData['today'][$data['date']] = $data['count'];
			}
		}

		$result_prd_month = $this->get_data("SELECT date_format(added_date, '%e %M') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$month' AND `log_type`='Product' AND `success`=1 GROUP BY date_format(added_date, '%e')");
		if(!empty($result_prd_month)){
			foreach($result_prd_month as $data){
				$productData['month'][$data['date']] = $data['count'];
			}
		}

		$result_prd_year = $this->get_data("SELECT date_format(added_date, '%M %Y') AS date, COUNT(id) AS count FROM `".$wpdb->prefix."mw_wc_qbo_sync_log` WHERE added_date>'$year' AND `log_type`='Product' AND `success`=1 GROUP BY date_format(added_date, '%M')");
		if(!empty($result_prd_year)){
			foreach($result_prd_year as $data){
				$productData['year'][$data['date']] = $data['count'];
			}
		}

		//
		return array(
            'invoices' => array(
                'total' => $invoiceData,
            ),
            'clients' => array(
                'total' => $clientData,
            ),
			 'errors' => array(
                'total' => $errorData,
            ),
			'payments' => array(
                'total' => $paymentData,
            ),
			'deposits' => array(
                'total' => $depositData,
            ),
			'products' => array(
                'total' => $productData,
            ),

        );
	}

public function get_log_chart_output($viewPeriod=''){
	$data = $this->get_log_chart_data();
	if (!in_array($viewPeriod, array('today', 'month', 'year'))) {
		$viewPeriod = 'today';
	}

	$invoiceData = isset($data['invoices']['total'][$viewPeriod]) ? $data['invoices']['total'][$viewPeriod] : array();
	$clientData = isset($data['clients']['total'][$viewPeriod]) ? $data['clients']['total'][$viewPeriod] : array();
	$paymentData = isset($data['payments']['total'][$viewPeriod]) ? $data['payments']['total'][$viewPeriod] : array();
	$productData = isset($data['products']['total'][$viewPeriod]) ? $data['products']['total'][$viewPeriod] : array();
	$depositData = isset($data['deposits']['total'][$viewPeriod]) ? $data['deposits']['total'][$viewPeriod] : array();

	if ($viewPeriod == 'today') {
		$graphLabels = $graphDataInv = $graphDataCus = $graphDataPmnt = $graphDataPrdt = $graphDataDpst = array();
		for ($i = 0; $i <= $this->now("H"); $i++) {
			$graphLabels[] = date("ga", mktime($i, $this->now("i"), $this->now("s"), $this->now("m"), $this->now("d"), $this->now("Y")));
			$graphDataInv[] = isset($invoiceData[$i]) ? $invoiceData[$i] : 0;
			$graphDataCus[] = isset($clientData[$i]) ? $clientData[$i] : 0;
			$graphDataPmnt[] = isset($paymentData[$i]) ? $paymentData[$i] : 0;
			$graphDataPrdt[] = isset($productData[$i]) ? $productData[$i] : 0;
			$graphDataDpst[] = isset($depositData[$i]) ? $depositData[$i] : 0;
		}
	} elseif ($viewPeriod == 'month') {
		$graphLabels = $graphDataInv = $graphDataCus = $graphDataPmnt = $graphDataPrdt = $graphDataDpst = array();
		for ($i = 0; $i < 30; $i++) {
			$time = mktime(0, 0, 0, $this->now("m"), $this->now("d") - $i, $this->now("Y"));
			$label = date("j F", $time);
			$graphLabels[] = date("jS", $time);
			$graphDataInv[] = isset($invoiceData[$label]) ? $invoiceData[$label] : 0;
			$graphDataCus[] = isset($clientData[$label]) ? $clientData[$label] : 0;
			$graphDataPmnt[] = isset($paymentData[$label]) ? $paymentData[$label] : 0;
			$graphDataPrdt[] = isset($productData[$label]) ? $productData[$label] : 0;
			$graphDataDpst[] = isset($depositData[$label]) ? $depositData[$label] : 0;
		}
		$graphLabels = array_reverse($graphLabels);
		$graphDataInv = array_reverse($graphDataInv);
		$graphDataCus = array_reverse($graphDataCus);
		$graphDataPmnt = array_reverse($graphDataPmnt);
		$graphDataPrdt = array_reverse($graphDataPrdt);
		$graphDataDpst = array_reverse($graphDataDpst);
	} elseif ($viewPeriod == 'year') {
		$graphLabels = $graphDataInv = $graphDataCus = $graphDataPmnt = $graphDataPrdt = $graphDataDpst = array();
		for ($i = 0; $i < 12; $i++) {
			$time = mktime(0, 0, 0, $this->now("m") - $i, 1, $this->now("Y"));
			$label = date("F Y", $time);
			$graphLabels[] = date("F y", $time);
			$graphDataInv[] = isset($invoiceData[$label]) ? $invoiceData[$label] : 0;
			$graphDataCus[] = isset($clientData[$label]) ? $clientData[$label] : 0;
			$graphDataPmnt[] = isset($paymentData[$label]) ? $paymentData[$label] : 0;
			$graphDataPrdt[] = isset($productData[$label]) ? $productData[$label] : 0;
			$graphDataDpst[] = isset($depositData[$label]) ? $depositData[$label] : 0;
		}
		$graphLabels = array_reverse($graphLabels);
		$graphDataInv = array_reverse($graphDataInv);
		$graphDataCus = array_reverse($graphDataCus);
		$graphDataPmnt = array_reverse($graphDataPmnt);
		$graphDataPrdt = array_reverse($graphDataPrdt);
		$graphDataDpst = array_reverse($graphDataDpst);
	}

	$graphLabels = '"' . implode('","', $graphLabels) . '"';
	$graphDataInv = implode(',', $graphDataInv);
	$graphDataCus = implode(',', $graphDataCus);
	$graphDataPmnt = implode(',', $graphDataPmnt);
	$graphDataPrdt = implode(',', $graphDataPrdt);
	$graphDataDpst = implode(',', $graphDataDpst);

	$activeToday = ($viewPeriod == 'today') ? ' active' : '';
	$activeThisMonth = ($viewPeriod == 'month') ? ' active' : '';
	$activeThisYear = ($viewPeriod == 'year') ? ' active' : '';

	// colors
	$client_bg_color_rgb = '220,220,220,0.5';
	$client_border_color_rgb = '220,220,220,1';
	$client_point_bg_color_rgb = '220,220,220,1';
	$client_point_border_color = '#fff';

	$payment_bg_color_rgb = '66, 134, 244, 0.5';
	$payment_border_color_rgb = '66, 134, 244, 1';
	$payment_point_bg_color_rgb = '66, 134, 244, 1';
	$payment_point_border_color = '#fff';

	$deposit_bg_color_rgb = '66, 238, 244, 0.5';
	$deposit_border_color_rgb = '66, 238, 244, 1';
	$deposit_point_bg_color_rgb = '66, 238, 244, 1';
	$deposit_point_border_color = '#fff';

	$product_bg_color_rgb = '232, 163, 2, 0.5';
	$product_border_color_rgb = '232, 163, 2,1';
	$product_point_bg_color_rgb = '232, 163, 2, 1';
	$product_point_border_color = '#fff';

	$help_txt = __('Click on colors or labels for enable/disable','mw_wc_qbo_sync');

	$html = '<div style="padding:20px;">
	<div class="btn-group btn-group-sm btn-period-chooser" role="group" aria-label="...">
		<button type="button" class="btn btn-default'.$activeToday.'" data-period="today">Today</button>
		<button type="button" class="btn btn-default'.$activeThisMonth.'" data-period="month">This Month</button>
		<button type="button" class="btn btn-default'.$activeThisYear.'" data-period="year">This Year</button>
	</div>
	<p>'.$help_txt.'</p>
</div>

<div style="width:100%;height:450px;">
	<div id="ChartParent_MWQS">
		<canvas id="Chart_MWQS" height="400"></canvas>
	</div>
</div>

<script>
jQuery(document).ready(function($) {
	$(".btn-period-chooser button").click(function() {
		$(".btn-period-chooser button").removeClass("active");
		$(this).addClass("active");
		var period = $(this).data("period");
		mw_wc_qbo_sync_refresh_log_chart(period);
	});

	var lineData = {
		labels: ['.$graphLabels.'],
		datasets: [
			{
				label: "Customer",
				backgroundColor: "rgba('.$client_bg_color_rgb.')",
				borderColor: "rgba('.$client_border_color_rgb.')",
				pointBackgroundColor: "rgba('.$client_point_bg_color_rgb.')",
				pointBorderColor: "'.$client_point_border_color.'",
				data: ['.$graphDataCus.']
			},
			{
				label: "Invoice",
				backgroundColor: "rgba(93,197,96,0.5)",
				borderColor: "rgba(93,197,96,1)",
				pointBackgroundColor: "rgba(93,197,96,1)",
				pointBorderColor: "#fff",
				data: ['.$graphDataInv.']
			},
			{
				label: "Payment",
				backgroundColor: "rgba('.$payment_bg_color_rgb.')",
				borderColor: "rgba('.$payment_border_color_rgb.')",
				pointBackgroundColor: "rgba('.$payment_point_bg_color_rgb.')",
				pointBorderColor: "'.$payment_point_border_color.'",
				data: ['.$graphDataPmnt.']
			},
			{
				label: "Deposit",
				backgroundColor: "rgba('.$deposit_bg_color_rgb.')",
				borderColor: "rgba('.$deposit_border_color_rgb.')",
				pointBackgroundColor: "rgba('.$deposit_point_bg_color_rgb.')",
				pointBorderColor: "'.$deposit_point_border_color.'",
				data: ['.$graphDataDpst.']
			},
			{
				label: "Product",
				backgroundColor: "rgba('.$product_bg_color_rgb.')",
				borderColor: "rgba('.$product_border_color_rgb.')",
				pointBackgroundColor: "rgba('.$product_point_bg_color_rgb.')",
				pointBorderColor: "'.$product_point_border_color.'",
				data: ['.$graphDataPrdt.']
			}
		]
	};

	var canvas = document.getElementById("Chart_MWQS");
	var parent = document.getElementById("ChartParent_MWQS");

	canvas.width = parent.offsetWidth;
	canvas.height = parent.offsetHeight;

	var ctx = $("#Chart_MWQS");

	var options = {
		responsive: true,
		maintainAspectRatio: false,
		scales: {
			yAxes: [{
				ticks: {
					beginAtZero: true,
					userCallback: function(label, index, labels) {
						if (Math.floor(label) === label) {
							return label;
						}
					}
				}
			}]
		}
	};

	var Chart_MWQS = Chart.Line(ctx, {
		data: lineData,
		options: options
	});
});
</script>';

	return $html;
}

	/************************************************************---------------------------------******************************************************/

	/**
	 * Relax the DB session (allow big selects + drop ONLY_FULL_GROUP_BY) once per request,
	 * lazily, the first time the plugin runs one of its own read queries.
	 *
	 * Previously fired unconditionally on `init` for every request (front-end shoppers
	 * included); it now runs only when a plugin GROUP BY / big-join read actually executes,
	 * so plain page views no longer pay two SET SESSION round trips. See issue #401 item 1.
	 */
	public function mw_wc_qbo_sync_ensure_big_select_join() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		global $wpdb;
		// System session configuration, no user input; run once per request.
		$wpdb->query( 'SET SESSION SQL_BIG_SELECTS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "SET SESSION sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public function get_data($query){
		global $wpdb;
		$query = trim($query);
		if($query!=''){
			$this->mw_wc_qbo_sync_ensure_big_select_join();
			return $wpdb->get_results($query,ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	public function get_row($query){
		global $wpdb;
		$query = trim($query);
		if($query!=''){
			$this->mw_wc_qbo_sync_ensure_big_select_join();
			return $wpdb->get_row($query,ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	public function get_row_by_val($tbl,$field,$field_val){
        global $wpdb;
        if($tbl!='' && $field!='' && $field_val!=''){
            $tbl_q = "SELECT * FROM $tbl WHERE $field= '%s'";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $tbl_q is prepared in this line with $wpdb->prepare()
            $tbl_data = $this->get_row($wpdb->prepare($tbl_q,$field_val));
            return $tbl_data;
        }
        else{
            return array();
        }
    }

    public function get_field_by_val($tbl,$get_field,$field,$field_val,$stripslash=true){
        global $wpdb;
        if($tbl!='' && $get_field!='' && $field!='' && $field_val!=''){
            $tbl_q = "SELECT $get_field FROM $tbl WHERE $field= '%s'";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $tbl_q is prepared in this line with $wpdb->prepare()
            $tbl_data = $this->get_row($wpdb->prepare($tbl_q,$field_val));
			if($stripslash){
				return (isset($tbl_data[$get_field]))?stripslashes($tbl_data[$get_field]):'';
			}else{
				return (isset($tbl_data[$get_field]))?$tbl_data[$get_field]:'';
			}            
        }
        else{
            return '';
        }
    }
	
	/**/
	public function stripslash_get_data($q_data,$ss_fields){
		$qd_n = array();
		if(is_array($q_data) && !empty($q_data) && is_array($ss_fields) && !empty($ss_fields)){
			foreach($q_data as $k => $v){
				/*
				$tsa= array();
				if(is_array($v) && !empty($v)){
					foreach($v as $v_k => $v_v){
						if(in_array($v_k,$ss_fields)){
							$v_v = stripslashes($v_v);
						}
						$tsa[$v_k] = $v_v;
					}
				}
				if(empty($tsa)){
					$tsa = $v;
				}
				*/
				
				if(is_array($v) && !empty($v)){
					$v = array_map('stripslashes',$v);
				}
				
				$qd_n[$k] = $v;
			}
		}
		if(empty($qd_n)){
			$qd_n = $q_data;
		}
		return $qd_n;
	}


    public function get_tbl($tbl='',$fields='*',$whr='',$orderby='',$limit='',$group_by='',$having=''){
		if($tbl!=''){

			if(trim($fields)==''){$fields='*';}

			$tl_q = "SELECT $fields FROM $tbl ";

			if($whr!=''){
				$tl_q.="WHERE $whr ";
			}

			if($group_by!=''){
				$tl_q.="GROUP BY $group_by ";
			}

			if($having!=''){
				$tl_q.="HAVING $having ";
			}

			if($orderby!=''){
				$tl_q.="ORDER BY $orderby ";
			}

			if($limit!=''){
				$tl_q.="LIMIT $limit ";
			}


			return $this->get_data($tl_q);
		}
	}

	public function only_option($selected='',$opt_arr = array(),$s_key='',$s_val='',$return=false,$dsbl_arr=array()){
		$options='';
		if(is_array($opt_arr) && !empty($opt_arr)){
			foreach ($opt_arr as $key => $value) {
				$sel_text = '';

				if($s_key!='' && $s_val!=''){
                    //change for multi
                    if(is_array($selected) && !empty($selected)){
                        if(in_array($value[$s_key],$selected)){$sel_text = 'selected="selected"';}
                    }else{
                        if($value[$s_key] == $selected){$sel_text = 'selected="selected"';}
                    }
					
					
					$odsbl = '';
					/*
					if(is_array($dsbl_arr) && isset($dsbl_arr[$value[$s_key]])){
						$odsbl = ' disabled';
					}
					*/
					
					if($return){
						$options.='<option'.$odsbl.' value="'.esc_attr($value[$s_key]).'" '.$sel_text.'>'.esc_html(stripslashes($value[$s_val])).'</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}else{
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html() provides escaping
						echo '<option'.$odsbl.' value="'.esc_attr($value[$s_key]).'" '.$sel_text.'>'.esc_html(stripslashes($value[$s_val])).'</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}

				}else{
                    //change for multi
                    if(is_array($selected) && !empty($selected)){
                        if(in_array($key,$selected)){$sel_text = 'selected="selected"';}
                    }else{
                        if($key == $selected){$sel_text = 'selected="selected"';}
                    }

					/**/
					$odsbl = '';
					if(is_array($dsbl_arr) && isset($dsbl_arr[$key])){
						$odsbl = ' disabled';
					}

					if($return){
						$options.='<option'.$odsbl.' value="'.esc_attr($key).'" '.$sel_text.'>'.esc_html(stripslashes($value)).'</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}else{
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html() provides escaping
						echo '<option'.$odsbl.' value="'.esc_attr($key).'" '.$sel_text.'>'.esc_html(stripslashes($value)).'</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}

				}
			}
		}
		if($return){
			return $options;
		}
	}
	
	public function option_html($selected='',$t_name='',$key_field='',$val_field='',$whr='',$orderby='',$limit='',$return=false){
		if($t_name!='' && $key_field!='' && $val_field!=''){
			$op_fields = "$key_field,$val_field";
			$op_data = $this->get_tbl($t_name,$op_fields,$whr,$orderby,$limit);
			if($return){
				return $this->only_option($selected,$op_data,$key_field,$val_field,$return);
			}
			$this->only_option($selected,$op_data,$key_field,$val_field,$return);
		}
	}
	
	public function get_key_val_pair_from_tbl($t_name,$key_field,$val_field,$whr='',$orderby='',$limit=''){
		$kvd = array();
		if($t_name!='' && $key_field!='' && $val_field!=''){
			$op_fields = "$key_field,$val_field";
			$opt_arr = $this->get_tbl($t_name,$op_fields,$whr,$orderby,$limit);
			if(is_array($opt_arr) && !empty($opt_arr)){
				foreach ($opt_arr as $key => $value) {
					$kvd[$value[$key_field]] = $value[$val_field];
				}
			}
		}
		return $kvd;
	}
	
	/************************************************************************--*********************************************************************/
	var $per_page_keyword = 'mwqs_per_page';
	public function set_per_page_from_url($unique=''){
		if(isset($_GET[$this->per_page_keyword]) && (int) sanitize_text_field(wp_unslash($_GET[$this->per_page_keyword]))>0){
			$pp = (int) sanitize_text_field(wp_unslash($_GET[$this->per_page_keyword]));
			if(!$pp){$pp=$this->default_show_per_page;}
			#$_SESSION[$this->session_prefix.'item_per_page'.$unique] = $pp;
			$this->set_session_val('item_per_page'.$unique,$pp);
		}

	}
	
	public function get_item_per_page($unique='',$default=50){
		$default = (!(int) $default)?(int) $this->default_show_per_page:$default;
		
		/*
		$itemPerPage = (isset($_SESSION[$this->session_prefix.'item_per_page'.$unique]))?
		$_SESSION[$this->session_prefix.'item_per_page'.$unique]:$default;
		*/
		
		$itemPerPage = $this->get_session_val('item_per_page'.$unique,$default);
		return $itemPerPage;
	}
	
	public function get_url_var($name='page'){
		$strURL = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field($_SERVER['REQUEST_URI']) : '';
		$arrVals = explode("/",$strURL);
		$found = 0;
		if(is_array($arrVals) && !empty($arrVals)){
			foreach ($arrVals as $index => $value){
				if($value == $name){
					$found = $index;
				}
			}
			$place = $found + 1;
			return $arrVals[$place];
		}
		return '';		
	}
	
	public function get_page_var($ft=false,$ft_name='page'){
		if(!$ft){
			//$page = (get_query_var('paged')) ? (int) get_query_var('paged') : 1;
			$page = isset($_GET['paged']) ? (int) sanitize_text_field(wp_unslash($_GET['paged'])) : 1;
		}else{
			$page = (int) $this->get_url_var($ft_name);		
		}
		
		if(!$page){$page=1;}
		return $page;
	}
	var $session_prefix = 'mw_wc_qbo_sync_';
	public function set_and_get($keyword){
		if(isset($_GET[$keyword])){
		  #$_SESSION[$this->session_prefix.$keyword] = $_GET[$keyword];
		  $this->set_session_val($keyword, sanitize_text_field(wp_unslash($_GET[$keyword])));
		}
	}
	
	public function set_and_post($keyword){
		if(isset($_POST[$keyword])){
		  #$_SESSION[$this->session_prefix.$keyword] = $_POST[$keyword];
		   $sanitized_value = is_array($_POST[$keyword]) ? array_map('sanitize_text_field', wp_unslash($_POST[$keyword])) : sanitize_text_field(wp_unslash($_POST[$keyword]));
		   $this->set_session_val($keyword,$sanitized_value);
		}
	}
	
	public function set_session_val($keyword,$value){
		if(!$this->use_php_session()){
			return $this->set_session_val_wc($keyword,$value);
		}
		
		//Prevent Some Keys
		if(!$this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk')){
			if($keyword=='new_con_number_rts' || $keyword=='new_access_token_rts' || $keyword=='qbo_is_connected_rts'){
				return false;
			}
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		$_SESSION[$this->session_prefix.$keyword] = $value;
	}
	
	#New
	public function set_session_val_wc($keyword,$value){
		//Prevent Some Keys
		if(!$this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk')){
			if($keyword=='new_con_number_rts' || $keyword=='new_access_token_rts' || $keyword=='qbo_is_connected_rts'){
				return false;
			}
		}
		
		if(is_null($this->mwqbosession)){
			return false;
		}
		
		#WC()->session->set($this->session_prefix.$keyword, $value);
		$this->mwqbosession->set($this->session_prefix.$keyword, $value);
	}
	
	public function get_session_val($keyword,$default='',$reset=false){
		if(!$this->use_php_session()){
			return $this->get_session_val_wc($keyword,$default,$reset);
		}
		
		//Prevent Some Keys
		if(!$this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk')){
			if($keyword=='new_con_number_rts' || $keyword=='new_access_token_rts' || $keyword=='qbo_is_connected_rts'){
				return $default;
			}
		}
		
		$val = $default;
		if(isset($_SESSION[$this->session_prefix.$keyword])){
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			$val = $_SESSION[$this->session_prefix.$keyword];
			/*
			if(!is_array($_SESSION[$this->session_prefix.$keyword])){
				$val = sanitize_text_field(esc_sql($_SESSION[$this->session_prefix.$keyword]));
			}
			*/
			if($reset){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
				unset($_SESSION[$this->session_prefix.$keyword]);
			}
		}

		return $val;
	}
	
	#New
	public function get_session_val_wc($keyword,$default='',$reset=false){
		//Prevent Some Keys
		if(!$this->option_checked('mw_wc_qbo_sync_session_cn_ls_chk')){
			if($keyword=='new_con_number_rts' || $keyword=='new_access_token_rts' || $keyword=='qbo_is_connected_rts'){
				return $default;
			}
		}
		
		if(is_null($this->mwqbosession)){
			return $default;
		}
		
		#return $val = $this->mwqbosession->get($this->session_prefix.$keyword,$default); #Debugging
		$val = $default;
		if(!empty($keyword) && $this->mwqbosession->__isset($this->session_prefix.$keyword)){
			$val = $this->mwqbosession->get($this->session_prefix.$keyword,$default);
			if($reset){
				$this->mwqbosession->__unset($this->session_prefix.$keyword);
			}
		}
		return $val;
	}
	
	public function isset_session($keyword){
		if(!$this->use_php_session()){
			return $this->isset_session_wc($keyword);
		}
		
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		if(isset($_SESSION[$this->session_prefix.$keyword])){
			return true;
		}
		return false;
	}
	
	public function isset_session_wc($keyword){
		if(is_null($this->mwqbosession)){return false;}
		if(!empty($keyword) && $this->mwqbosession->__isset($this->session_prefix.$keyword)){
			return true;
		}
		return false;
	}
	
	public function unset_session($keyword){
		if(!$this->use_php_session()){
			return $this->unset_session_wc($keyword);
		}
		
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
		if(isset($_SESSION[$this->session_prefix.$keyword])){
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Plugin-controlled session data, not user input
			unset($_SESSION[$this->session_prefix.$keyword]);
		}
	}
	
	public function unset_session_wc($keyword){
		if(is_null($this->mwqbosession)){return false;}
		if(!empty($keyword) && $this->mwqbosession->__isset($this->session_prefix.$keyword)){
			$this->mwqbosession->__unset($this->session_prefix.$keyword);
		}
	}
	
	//29-03-2017
	public function get_push_all_wc_customer_count(){
		$roles = 'customer';
		global $wpdb;
		if ( ! is_array( $roles ) )
			$roles = array_map('trim',explode( ",", $roles ));
		$sql = '
			SELECT  COUNT(DISTINCT(' . $wpdb->users . '.ID))
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%"' . $role . '"%\' ';
			if ( $i < count( $roles ) ) $sql .= ' OR ';
			$i++;
		}
		$sql .= ' ) ';
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL constructed above with role validation and escaping
		return $wpdb->get_var($sql);
	}

	public function get_push_all_wc_customer_ids($count){
		$count = (int) $count;
		if($count>0){
			global $wpdb;
			//$gc_length = 1024;
			$gc_length = $count*10;

			//SET GLOBAL
			$wpdb->query($wpdb->prepare("SET group_concat_max_len = %d", $gc_length));

			$roles = 'customer';
			if ( ! is_array( $roles ) )
				$roles = array_map('trim',explode( ",", $roles ));
			$sql = '
				SELECT  GROUP_CONCAT(DISTINCT(' . $wpdb->users . '.ID)) AS  `ids`
				FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
				ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
				WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
				AND     (
			';
			$i = 1;
			foreach ( $roles as $role ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
				$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%"' . $role . '"%\' ';
				if ( $i < count( $roles ) ) $sql .= ' OR ';
				$i++;
			}
			$sql .= ' ) ';
			//echo $sql;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL constructed above with role validation and escaping
			return (string) $wpdb->get_var($sql);
		}
	}
	
	public function count_vendors($search_txt='',$list_page=false){
		$roles = '';
		$v_roles = $this->get_option('mw_wc_qbo_sync_compt_np_wuqbovendor_wcur');
		if(empty($v_roles)){
			return 0;
		}
		
		if($v_roles!=''){
			$roles.=','.$v_roles;
		}
		
		global $wpdb;
		if ( ! is_array( $roles ) )
			$roles = array_map('trim',explode( ",", $roles ));
		$sql = '
			SELECT  COUNT(DISTINCT(' . $wpdb->users . '.ID))
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			LEFT JOIN ' . $wpdb->usermeta . ' um1 ON ( um1.user_id = ' . $wpdb->users . '.ID
			AND um1.meta_key =  \'first_name\' )
			LEFT JOIN ' . $wpdb->usermeta . ' um2 ON ( um2.user_id = ' . $wpdb->users . '.ID
			AND um2.meta_key =  \'last_name\' )
			LEFT JOIN ' . $wpdb->usermeta . ' um3 ON ( um3.user_id = ' . $wpdb->users . '.ID
			AND um3.meta_key =  \'billing_company\' )
			LEFT JOIN ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs
			ON          ' . $wpdb->users . '.ID             =       ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs.wc_customerid
			LEFT JOIN ' . $wpdb->prefix . 'mw_wc_qbo_sync_qbo_vendors qv ON ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs.qbo_vendorid = qv.qbo_vendorid
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%"' . $role . '"%\' ';
			if ( $i < count( $roles ) ) $sql .= ' OR ';
			$i++;
		}
		$sql .= ' ) ';

		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$sql .=" AND (".$wpdb->users.".display_name LIKE '%%%s%%' OR ".$wpdb->users.".user_email LIKE '%%%s%%' OR um3.meta_value LIKE '%%%s%%' ) "; // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
		}
		
		if($search_txt!=''){
			$sql = $wpdb->prepare($sql,$search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above when search text is provided
		return $wpdb->get_var($sql);
	}
	
	/**/
	public function count_customers($search_txt='',$list_page=false) {
		global $wpdb;
		
		$roles = 'customer';		
		
		$ext_roles = $this->get_option('mw_wc_qbo_sync_wc_cust_role');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}
		
		/**/
		if($this->option_checked('mw_wc_qbo_sync_orders_to_specific_cust_opt')){
			//$roles = '';
			$sc_roles_as_cus = $this->get_option('mw_wc_qbo_sync_wc_cust_role_sync_as_cus');
			if(!empty($sc_roles_as_cus)){
				$roles = $sc_roles_as_cus;
			}
		}
		
		if(!is_array( $roles )){
			$roles = array_map('trim',explode( ",", $roles ));
		}
		
		$ext_join = '';
		$ext_whr = '';
		
		$ext_whr .= ' AND     (';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$ext_whr .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%"' . $role . '"%\' ';
			if ( $i < count( $roles ) ) $ext_whr .= ' OR ';
			$i++;
		}
		$ext_whr .= ' ) ';
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			/*
			$ext_join .= ' LEFT JOIN ' . $wpdb->usermeta . ' um3 ON ( um3.user_id = ' . $wpdb->users . '.ID
			AND um3.meta_key =  \'billing_company\' ) ';
			
			$ext_join .= ' LEFT JOIN ' . $wpdb->usermeta . ' um1 ON ( um1.user_id = ' . $wpdb->users . '.ID
			AND um1.meta_key =  \'first_name\' ) ';
			
			$ext_join .= ' LEFT JOIN ' . $wpdb->usermeta . ' um2 ON ( um2.user_id = ' . $wpdb->users . '.ID
			AND um2.meta_key =  \'last_name\' ) ';
			
			$ext_whr .= $wpdb->prepare(" AND (".$wpdb->users.".display_name LIKE '%%%s%%' OR ".$wpdb->users.".user_email LIKE '%%%s%%' OR um3.meta_value LIKE '%%%s%%' OR ".$wpdb->users.".ID = %s OR um1.meta_value LIKE '%%%s%%' OR um2.meta_value LIKE '%%%s%%' OR CONCAT(um1.meta_value,' ', um2.meta_value) LIKE '%%%s%%' ) ", $search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt);
			*/
			
			/**/			
			$search_like = '%' . $wpdb->esc_like($search_txt) . '%';
			$mv_w = $wpdb->prepare("meta_value LIKE %s",$search_like);
			$cs_gcq = "SELECT GROUP_CONCAT(DISTINCT(user_id)) AS c_ids FROM {$wpdb->usermeta} WHERE {$mv_w} AND meta_key IN('billing_company','first_name','last_name')";
			
			$st_a = explode(' ',$search_txt);
			if(is_array($st_a) && count($st_a) > 1){
				$cs_gcq = $wpdb->prepare("SELECT GROUP_CONCAT(DISTINCT(um.user_id)) as c_ids FROM {$wpdb->usermeta} um INNER JOIN {$wpdb->usermeta} um_f ON (um.user_id = um_f.user_id AND um_f.meta_key = 'first_name') INNER JOIN {$wpdb->usermeta} um_l ON (um.user_id = um_l.user_id AND um_l.meta_key = 'last_name') WHERE (um.meta_value LIKE %s AND um.meta_key = 'billing_company') OR um_f.meta_value LIKE %s OR um_l.meta_value LIKE %s OR CONCAT(um_f.meta_value,' ', um_l.meta_value) LIKE %s", $search_like, $search_like, $search_like, $search_like);
			}
			
			$s_c_ids = $wpdb->get_var($cs_gcq); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$c_id_w = (!empty($s_c_ids))?" OR ".$wpdb->users.".ID IN ({$s_c_ids})":'';
			
			$ext_whr .= $wpdb->prepare(" AND (".$wpdb->users.".display_name LIKE '%%%s%%' OR ".$wpdb->users.".user_email LIKE '%%%s%%' OR ".$wpdb->users.".ID = %s {$c_id_w} ) ", $search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			
		}		
		
		$sql = '
			SELECT  COUNT(DISTINCT(' . $wpdb->users . '.ID))
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			'.$ext_join.'
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'				
		';
		
		$sql .= $ext_whr;
		
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above when search text is provided
		return $wpdb->get_var($sql);
	}
	
	public function get_vendors($search_txt='',$limit='',$list_page=false){
		$roles = '';
		$v_roles = $this->get_option('mw_wc_qbo_sync_compt_np_wuqbovendor_wcur');
		if(empty($v_roles)){
			return array();
		}
		
		if($v_roles!=''){
			$roles.=','.$v_roles;
		}
		
		global $wpdb;
		if ( ! is_array( $roles ) )			
			$roles = array_map('trim',explode( ",", $roles ));			
		$sql = '
			SELECT  DISTINCT(' . $wpdb->users . '.ID), ' . $wpdb->users . '.display_name, ' . $wpdb->users . '.user_email, ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs.qbo_vendorid, um1.meta_value AS first_name, um2.meta_value AS last_name, um3.meta_value AS billing_company, qv.dname as `qbo_dname`, qv.email as `qbo_email`
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			LEFT JOIN ' . $wpdb->usermeta . ' um1 ON ( um1.user_id = ' . $wpdb->users . '.ID
			AND um1.meta_key =  \'first_name\' )
			LEFT JOIN ' . $wpdb->usermeta . ' um2 ON ( um2.user_id = ' . $wpdb->users . '.ID
			AND um2.meta_key =  \'last_name\' )
			LEFT JOIN ' . $wpdb->usermeta . ' um3 ON ( um3.user_id = ' . $wpdb->users . '.ID
			AND um3.meta_key =  \'billing_company\' )
			LEFT JOIN ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs
			ON          ' . $wpdb->users . '.ID             =       ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs.wc_customerid
			LEFT JOIN ' . $wpdb->prefix . 'mw_wc_qbo_sync_qbo_vendors qv ON ' . $wpdb->prefix . 'mw_wc_qbo_sync_vendor_pairs.qbo_vendorid = qv.qbo_vendorid
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'
			AND     (
		';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$sql .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%%"' . $role . '"%%\' ';
			if ( $i < count( $roles ) ) $sql .= ' OR ';
			$i++;
		}
		$sql .= ' ) ';

		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){			
			$sql .=" AND (".$wpdb->users.".display_name LIKE '%%%s%%' OR ".$wpdb->users.".user_email LIKE '%%%s%%' OR um3.meta_value LIKE '%%%s%%' ) "; // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
		}
		
		$sql.=' GROUP BY '. $wpdb->users . '.ID';

		$orderby = $wpdb->users.'.display_name ASC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}

		if($search_txt!=''){
			$sql = $wpdb->prepare($sql,$search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		//echo $sql;

		return $this->get_data($sql);
	}
	
	/**/
	public function get_customers($search_txt='',$limit='',$list_page=false) {
		global $wpdb;
		
		$roles = 'customer';
		
		$ext_roles = $this->get_option('mw_wc_qbo_sync_wc_cust_role');
		if($ext_roles!=''){
			$roles.=','.$ext_roles;
		}
		
		/**/
		if($this->option_checked('mw_wc_qbo_sync_orders_to_specific_cust_opt')){
			//$roles = '';
			$sc_roles_as_cus = $this->get_option('mw_wc_qbo_sync_wc_cust_role_sync_as_cus');
			if(!empty($sc_roles_as_cus)){
				$roles = $sc_roles_as_cus;
			}
		}
		
		if(!is_array( $roles )){
			$roles = array_map('trim',explode( ",", $roles ));
		}
		
		$ext_join = '';
		$ext_whr = '';
		
		$ext_whr .= ' AND     (';
		$i = 1;
		foreach ( $roles as $role ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-specific role validation with predefined WordPress user role values
			$ext_whr .= ' ' . $wpdb->usermeta . '.meta_value    LIKE    \'%"' . $role . '"%\' ';
			if ( $i < count( $roles ) ) $ext_whr .= ' OR ';
			$i++;
		}
		$ext_whr .= ' ) ';
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			/*
			$ext_join .= ' LEFT JOIN ' . $wpdb->usermeta . ' um3 ON ( um3.user_id = ' . $wpdb->users . '.ID
			AND um3.meta_key =  \'billing_company\' ) ';
			
			$ext_join .= ' LEFT JOIN ' . $wpdb->usermeta . ' um1 ON ( um1.user_id = ' . $wpdb->users . '.ID
			AND um1.meta_key =  \'first_name\' ) ';
			
			$ext_join .= ' LEFT JOIN ' . $wpdb->usermeta . ' um2 ON ( um2.user_id = ' . $wpdb->users . '.ID
			AND um2.meta_key =  \'last_name\' ) ';
			
			$ext_whr .= $wpdb->prepare(" AND (".$wpdb->users.".display_name LIKE '%%%s%%' OR ".$wpdb->users.".user_email LIKE '%%%s%%' OR um3.meta_value LIKE '%%%s%%' OR ".$wpdb->users.".ID = %s OR um1.meta_value LIKE '%%%s%%' OR um2.meta_value LIKE '%%%s%%' OR CONCAT(um1.meta_value,' ', um2.meta_value) LIKE '%%%s%%' ) ", $search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt);
			*/
			
			/**/			
			$search_like = '%' . $wpdb->esc_like($search_txt) . '%';
			$mv_w = $wpdb->prepare("meta_value LIKE %s",$search_like);
			$cs_gcq = "SELECT GROUP_CONCAT(DISTINCT(user_id)) AS c_ids FROM {$wpdb->usermeta} WHERE {$mv_w} AND meta_key IN('billing_company','first_name','last_name')";
			
			$st_a = explode(' ',$search_txt);
			if(is_array($st_a) && count($st_a) > 1){
				$cs_gcq = $wpdb->prepare("SELECT GROUP_CONCAT(DISTINCT(um.user_id)) as c_ids FROM {$wpdb->usermeta} um INNER JOIN {$wpdb->usermeta} um_f ON (um.user_id = um_f.user_id AND um_f.meta_key = 'first_name') INNER JOIN {$wpdb->usermeta} um_l ON (um.user_id = um_l.user_id AND um_l.meta_key = 'last_name') WHERE (um.meta_value LIKE %s AND um.meta_key = 'billing_company') OR um_f.meta_value LIKE %s OR um_l.meta_value LIKE %s OR CONCAT(um_f.meta_value,' ', um_l.meta_value) LIKE %s", $search_like, $search_like, $search_like, $search_like);
			}
			
			$s_c_ids = $wpdb->get_var($cs_gcq); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$c_id_w = (!empty($s_c_ids))?" OR ".$wpdb->users.".ID IN ({$s_c_ids})":'';
			
			$ext_whr .= $wpdb->prepare(" AND (".$wpdb->users.".display_name LIKE '%%%s%%' OR ".$wpdb->users.".user_email LIKE '%%%s%%' OR ".$wpdb->users.".ID = %s {$c_id_w} ) ", $search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
		}
		
		$sql = '
			SELECT  DISTINCT(' . $wpdb->users . '.ID) , ' . $wpdb->users . '.display_name, ' . $wpdb->users . '.user_email
			FROM        ' . $wpdb->users . ' INNER JOIN ' . $wpdb->usermeta . '
			ON          ' . $wpdb->users . '.ID = ' . $wpdb->usermeta . '.user_id
			'.$ext_join.'
			WHERE       ' . $wpdb->usermeta . '.meta_key        =       \'' . $wpdb->prefix . 'capabilities\'				
		';
		
		$sql .= $ext_whr;
		
		$orderby = $wpdb->users.'.display_name ASC';
		$sql .= ' ORDER BY  '.$orderby;
		
		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}
		
		//echo $sql;
		$r_data = array();
		$q_data =  $this->get_data($sql);
		//$this->_p($q_data);
		
		if(is_array($q_data) && !empty($q_data)){
			foreach($q_data as $rd){
				$cu_tmp_arr = array();
				$cu_tmp_arr['ID'] = $rd['ID'];
				$cu_tmp_arr['display_name'] = $rd['display_name'];
				$cu_tmp_arr['user_email'] = $rd['user_email'];
				
				$c_meta = get_user_meta($rd['ID']);		
				$cu_tmp_arr['first_name'] = (is_array($c_meta) && isset($c_meta['first_name'][0]))?$c_meta['first_name'][0]:'';
				$cu_tmp_arr['last_name'] = (is_array($c_meta) && isset($c_meta['last_name'][0]))?$c_meta['last_name'][0]:'';
				
				$cu_tmp_arr['billing_company'] = (is_array($c_meta) && isset($c_meta['billing_company'][0]))?$c_meta['billing_company'][0]:'';
				
				$ext_cq = "
				SELECT cmap.qbo_customerid, qc.dname as `qbo_dname`, qc.email as `qbo_email`
				FROM " . $wpdb->prefix . "mw_wc_qbo_sync_customer_pairs cmap				
				LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_qbo_customers qc ON cmap.qbo_customerid = qc.qbo_customerid
				WHERE cmap.wc_customerid = ".$rd['ID']."
				AND cmap.qbo_customerid > 0
				LIMIT 0,1
				";
				
				$ext_data =  $this->get_row($ext_cq);
				$cu_tmp_arr['qbo_customerid'] = (is_array($ext_data) && isset($ext_data['qbo_customerid']))?$ext_data['qbo_customerid']:'';
				$cu_tmp_arr['qbo_dname'] = (is_array($ext_data) && isset($ext_data['qbo_dname']))?$ext_data['qbo_dname']:'';
				$cu_tmp_arr['qbo_email'] = (is_array($ext_data) && isset($ext_data['qbo_email']))?$ext_data['qbo_email']:'';
				
				$r_data[] = $cu_tmp_arr;
			}
		}
		
		unset($q_data);
		//$this->_p($r_data);
		return $r_data;		
	}
	
	public function start_with($haystack, $needle){
		return $needle === "" || strrpos($haystack, $needle, -strlen($haystack)) !== FALSE;
	}

	/*28-01-2017*/
	public function show_sync_window_message($id, $message, $progress=0, $tot=0) {
		$d = array('message' => $message , 'progress' => $progress,'total' => $tot,'cur' => $id);
		echo json_encode($d);
		ob_flush();
		flush();
		die();
	}

	public function real_time_hooks_add_queue($item_type,$item_id,$item_action='',$wc_hook=''){
		global $wpdb;
		$f_enable = true;
		if($this->option_checked('mw_wc_qbo_sync_disable_realtime_sync') || $f_enable){
			/**/
			if(($item_action == 'OrderPush' || $item_action == 'CustomerPush') && !is_admin()){
				$s_key = 'current_rt_order_id_';
				if($item_action == 'CustomerPush'){
					$s_key = 'current_rt_customer_id_';
				}
				
				if((int) $this->get_session_val($s_key.$item_id,0)==$item_id){
					return false;
				}
				$this->set_session_val($s_key.$item_id,$item_id);
			}

			if($item_action == 'OrderPush' && !$this->is_queue_add($item_action,array('order_id'=>$item_id))){
				return false;
			}
			
			if($item_action == 'PaymentPush' && !$this->is_queue_add($item_action,array('order_id'=>$item_id))){
				return false;
			}
			
			if($item_action == 'RefundPush' && !$this->is_queue_add($item_action,array('order_id'=>$item_id))){
				return false;
			}
			
			$queue_table = $wpdb->prefix.'mw_wc_qbo_sync_real_time_sync_queue';
			$check_queue_query = $wpdb->prepare("SELECT * FROM `" . esc_sql($queue_table) . "` WHERE `item_type` = %s AND `item_action` = %s AND `item_id` = %d ",$item_type,$item_action,$item_id);
			if(empty($this->get_row($check_queue_query))){
				$save_queue_data = array();
				$save_queue_data['item_type'] = $item_type;
				$save_queue_data['item_action'] = $item_action;
				$save_queue_data['item_id'] = $item_id;
				$save_queue_data['woocommerce_hook'] = $wc_hook;
				$save_queue_data['run'] = 0;
				$save_queue_data['success'] = 0;
				
				if($item_type=='Invoice' && $item_action == 'OrderPush'){
					$ord_id = (int) $item_id;
					$pmnt_chk = $this->get_row($wpdb->prepare("SELECT * FROM `" . esc_sql($queue_table) . "` WHERE `item_type` = 'Payment' AND `item_action` = 'PaymentPush' AND `item_id` = %d ",$ord_id));
					if(is_array($pmnt_chk) && !empty($pmnt_chk) && !empty($pmnt_chk['added_date']) && $pmnt_chk['added_date']!='0000-00-00 00:00:00'){
						$save_queue_data['added_date'] = date('Y-m-d H:i:s',strtotime('-1 second',strtotime($pmnt_chk['added_date'])));
					}else{
						$save_queue_data['added_date'] = $this->now();
					}
					
				}elseif($item_type=='Payment' && $item_action == 'PaymentPush'){
					//$save_queue_data['added_date'] = date('Y-m-d H:i:s',strtotime('+10 second',strtotime($this->now())));
					$save_queue_data['added_date'] = $this->now();
				}else{
					$save_queue_data['added_date'] = $this->now();
				}
				$wpdb->insert($queue_table, $save_queue_data);
			}
			return true;
		}
		return false;
	}
	
	public function get_offset($page, $items_per_page,$qb=false){
		//return ( $page * $items_per_page ) - $items_per_page;
		$offset = ( $page * $items_per_page ) - $items_per_page;
		if($qb){
			$offset++;
		}
		return $offset;
	}

	//29-03-2017
	public function get_push_all_wc_product_count(){
		global $wpdb;
		$sql = "
		SELECT COUNT(DISTINCT(p.ID))
		FROM ".$wpdb->posts." p
		WHERE p.post_type =  'product'
		AND p.post_status NOT IN('trash','auto-draft','inherit')
		";

		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL query with hardcoded values
		return (int) $wpdb->get_var($sql);
	}

	public function get_push_all_wc_product_ids($count){
		$count = (int) $count;
		if($count>0){
			global $wpdb;

			$gc_length = $count*10;
			$wpdb->query($wpdb->prepare("SET group_concat_max_len = %d", $gc_length));

			$sql = "
			SELECT GROUP_CONCAT(DISTINCT(p.ID)) AS `ids`
			FROM ".$wpdb->posts." p
			WHERE p.post_type =  'product'
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			";

			//echo $sql;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL constructed above with group_concat_max_len preparation
			return (string) $wpdb->get_var($sql);
		}
	}

	//30-03-2017
	public function get_pull_inventory_map_data($item_arr){
		if(is_array($item_arr) && !empty($item_arr)){
			$item_arr = array_map('intval',$item_arr);
			$item_ids = implode(',',$item_arr);
			global $wpdb;
			$sql = "
			SELECT DISTINCT(p.ID) AS wc_product_id, pm5.meta_value AS stock, pmap.quickbook_product_id
			FROM ".$wpdb->posts." p
			LEFT JOIN ".$wpdb->postmeta." pm5 ON ( pm5.post_id = p.ID
			AND pm5.meta_key =  '_stock' )
			INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_product_pairs pmap ON p.ID = pmap.wc_product_id
			INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items qp ON pmap.quickbook_product_id = qp.itemid
			WHERE p.post_type =  'product'
			AND qp.itemid IN ({$item_ids})
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			";

			//echo $sql;
			return $this->get_data($sql);
		}
	}

	//19-05-2017
	public function get_pull_inventory_map_data_variation($item_arr){
		if(is_array($item_arr) && !empty($item_arr)){
			$item_arr = array_map('intval',$item_arr);
			$item_ids = implode(',',$item_arr);
			global $wpdb;
			$sql = "
			SELECT DISTINCT(p.ID) AS wc_variation_id, pm5.meta_value AS stock, pmap.quickbook_product_id
			FROM ".$wpdb->posts." p
			LEFT JOIN ".$wpdb->postmeta." pm5 ON ( pm5.post_id = p.ID
			AND pm5.meta_key =  '_stock' )
			INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_variation_pairs pmap ON p.ID = pmap.wc_variation_id
			INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items qp ON pmap.quickbook_product_id = qp.itemid
			WHERE p.post_type =  'product_variation'
			AND qp.itemid IN ({$item_ids})
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			";

			//echo $sql;
			return $this->get_data($sql);
		}
	}

	//02-05-2017
	public function get_pull_category_map_data($item_arr){
		if(is_array($item_arr) && !empty($item_arr)){
			//$item_arr = array_map(array($this,'sanitize'),$item_arr);			
			$item_names = implode(',',$item_arr);
			if($this->is_connected() && $item_names!=''){
				global $wpdb;
				$cat_map_sql = "
				SELECT t.term_id AS id, t.name
				FROM   {$wpdb->terms} t
				LEFT JOIN {$wpdb->term_taxonomy} tt
				ON t.term_id = tt.term_id
				WHERE  tt.taxonomy = 'product_cat'
				AND (t.name IN ({$item_names}) OR REPLACE(t.name,':','') IN ({$item_names}))
				";
				//echo $cat_map_sql;
				$categories = $this->get_data($cat_map_sql);
				//$this->_p($categories);
				$cat_map_arr = array();
				if($categories && !empty($categories)){
					foreach($categories as $category){
						$tmp_cat_arr = array();
						$tmp_cat_arr['Id'] = $this->qbo_clear_braces($category['id']);

						$name_replace_chars = array(':');
						$cat_name = $this->get_array_isset(array('cat_name'=>$category['name']),'cat_name','',true,100,false,$name_replace_chars);
						//echo $cat_name.'<br />';
						$tmp_cat_arr['Name'] = md5(base64_encode($cat_name));
						$cat_map_arr[] = $tmp_cat_arr;
					}
				}
				return $cat_map_arr;
			}
		}
	}

	//25-04-2017
	public function get_push_category_map_data($item_arr){
		if(is_array($item_arr) && !empty($item_arr)){
			$item_names = implode(',',$item_arr);
			if($this->is_connected() && $item_names!=''){
				$Context = $this->Context;
				$realm = $this->realm;

				$ItemService = new QuickBooks_IPP_Service_Term();
				$categories = $ItemService->query($Context, $realm, "SELECT Id,Name  FROM Item WHERE Type = 'Category' AND Name IN({$item_names}) ");

				//$this->_p($categories);
				$cat_map_arr = array();
				if($categories && !empty($categories)){
					foreach($categories as $category){
						$tmp_cat_arr = array();
						$tmp_cat_arr['Id'] = $this->qbo_clear_braces($category->getId());
						$tmp_cat_arr['Name'] = md5(base64_encode($category->getName()));
						$cat_map_arr[] = $tmp_cat_arr;
					}
				}
				return $cat_map_arr;
			}
		}
	}

	//09-05-2017
	public function get_push_inventory_map_data($item_arr){
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected() && $item_ids!=''){
				$Context = $this->Context;
				$realm = $this->realm;

				$ItemService = new QuickBooks_IPP_Service_Term();
				$items = $ItemService->query($Context, $realm, "SELECT Id,QtyOnHand  FROM Item WHERE Type = 'Inventory' AND Id IN({$item_ids}) ");

				//$this->_p($items);
				$invnt_map_arr = array();
				if($items && !empty($items)){
					foreach($items as $item){
						$tmp_invnt_arr = array();
						$tmp_invnt_arr['quickbook_product_id'] = $this->qbo_clear_braces($item->getId());
						$tmp_invnt_arr['QtyOnHand'] = $item->getQtyOnHand();
						$invnt_map_arr[] = $tmp_invnt_arr;
					}
				}
				return $invnt_map_arr;
			}
		}
	}

	//21-06-2017
	public function get_push_payment_map_data($item_arr){
		$pmnt_map_arr = array();
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				$PaymentService = new QuickBooks_IPP_Service_Payment();
				$payments = $PaymentService->query($Context,$realm ,"SELECT Id FROM Payment WHERE Id IN({$item_ids}) ");
				if($payments && !empty($payments)){
					foreach($payments as $payment){
						$pmnt_map_arr[] = $this->qbo_clear_braces($payment->getId());
					}
				}
			}
		}
		return $pmnt_map_arr;
	}

	//11-07-2017
	public function get_push_product_map_data($item_arr){
		$prdt_map_arr = array();
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				$ItemService = new QuickBooks_IPP_Service_Term();
				$items = $ItemService->query($Context,$realm ,"SELECT Id FROM Item WHERE Id IN({$item_ids}) ");
				if($items && !empty($items)){
					foreach($items as $item){
						$prdt_map_arr[] = $this->qbo_clear_braces($item->getId());
					}
				}
			}
		}
		return $prdt_map_arr;
	}

	public function get_push_customer_map_data($item_arr){
		$cust_map_arr = array();
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				$CustomerService = new QuickBooks_IPP_Service_Term();
				$items = $CustomerService->query($Context,$realm ,"SELECT Id FROM Customer WHERE Id IN({$item_ids}) ");
				if($items && !empty($items)){
					foreach($items as $item){
						$cust_map_arr[] = $this->qbo_clear_braces($item->getId());
					}
				}
			}
		}
		return $cust_map_arr;
	}
	
	//
	public function get_push_vendor_map_data($item_arr){
		$vend_map_arr = array();
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				$VendorService = new QuickBooks_IPP_Service_Term();
				$items = $VendorService->query($Context,$realm ,"SELECT Id FROM Vendor WHERE Id IN({$item_ids}) ");
				if($items && !empty($items)){
					foreach($items as $item){
						$vend_map_arr[] = $this->qbo_clear_braces($item->getId());
					}
				}
			}
		}
		return $vend_map_arr;
	}
	
	//31-03-2017
	public function get_push_invoice_map_data($item_arr,$is_qbosa_sr=false,$is_qbosa_est=false,$is_dn_md5=false,$qb_href=false){
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				$osa = 'Invoice';
				if($this->option_checked('mw_wc_qbo_sync_order_as_sales_receipt') || $is_qbosa_sr){
					$osa = 'SalesReceipt';
					$SalesReceiptService = new QuickBooks_IPP_Service_SalesReceipt();
					$invoices = $SalesReceiptService->query($Context,$realm ,"SELECT Id,DocNumber FROM SalesReceipt WHERE DocNumber IN({$item_ids}) ");
				}elseif($this->option_checked('mw_wc_qbo_sync_order_as_estimate') || $is_qbosa_est){
					$osa = 'Estimate';
					$EstimateService = new QuickBooks_IPP_Service_Estimate();
					$invoices = $EstimateService->query($Context,$realm ,"SELECT Id,DocNumber FROM Estimate WHERE DocNumber IN({$item_ids}) ");
				}
				else{
					$osa = 'Invoice';
					$invoiceService = new QuickBooks_IPP_Service_Invoice();
					$invoices = $invoiceService->query($Context,$realm ,"SELECT Id,DocNumber FROM Invoice WHERE DocNumber IN({$item_ids}) ");
				}
				
				//$this->_p($invoices);
				$inv_map_arr = array();
				if($invoices && !empty($invoices)){
					foreach($invoices as $invoice){
						$tmp_inv_arr = array();
						$tmp_inv_arr['Id'] = $this->qbo_clear_braces($invoice->getId());
						$tmp_inv_arr['DocNumber'] = $invoice->getDocNumber();
						if($is_dn_md5){
							$tmp_inv_arr['DocNumber_Md5'] = md5($tmp_inv_arr['DocNumber']);
						}
						
						if($qb_href){
							$tmp_inv_arr['qb_href'] = $this->get_push_qbo_view_href($osa,$tmp_inv_arr['Id']);
						}
						
						$inv_map_arr[] = $tmp_inv_arr;
					}
				}
				return $inv_map_arr;
			}
		}
	}
	
	/**/
	public function get_push_refund_map_data($item_arr){
		if(is_array($item_arr) && !empty($item_arr)){
			$item_ids = implode(',',$item_arr);
			if($this->is_connected()){
				$Context = $this->Context;
				$realm = $this->realm;
				
				$RefundReceiptService = new QuickBooks_IPP_Service_RefundReceipt();
				$refunds = $RefundReceiptService->query($Context,$realm ,"SELECT Id,DocNumber FROM RefundReceipt WHERE DocNumber IN({$item_ids}) ");
				
				//$this->_p($refunds);
				$rfnd_map_arr = array();
				if($refunds && !empty($refunds)){
					foreach($refunds as $refund){
						$tmp_rfnd_arr = array();
						$tmp_rfnd_arr['Id'] = $this->qbo_clear_braces($refund->getId());
						$tmp_rfnd_arr['DocNumber'] = $refund->getDocNumber();
						$rfnd_map_arr[] = $tmp_rfnd_arr;
					}
				}
				return $rfnd_map_arr;
			}
		}
	}
	
	//24-04-2017
	public function count_woocommerce_category_list($search_txt='') {
		global $wpdb;
		$sql = "
		SELECT COUNT(DISTINCT(t.term_id))
		FROM   {$wpdb->terms} t
		LEFT JOIN {$wpdb->term_taxonomy} tt
		ON t.term_id = tt.term_id
		LEFT JOIN ".$wpdb->termmeta." tm1 ON ( tm1.term_id = t.term_id
		AND tm1.meta_key =  'product_count_product_cat' )
		WHERE  tt.taxonomy = 'product_cat'
		";

		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$sql .=" AND ( t.name LIKE %s OR tt.description LIKE %s ) ";
			$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
			$sql = $wpdb->prepare($sql, $search_term, $search_term); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// No preparation needed when there are no placeholders
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above with $wpdb->prepare()
		return $wpdb->get_var($sql);
	}
	
	public function get_woocommerce_category_list($search_txt='',$limit='') {
		global $wpdb;
		$sql = "
		SELECT t.term_id AS id, t.name, t.slug, tm1.meta_value AS product_count,tt.description,tt.parent
		FROM   {$wpdb->terms} t
		LEFT JOIN {$wpdb->term_taxonomy} tt
		ON t.term_id = tt.term_id
		LEFT JOIN ".$wpdb->termmeta." tm1 ON ( tm1.term_id = t.term_id
		AND tm1.meta_key =  'product_count_product_cat' )
		WHERE  tt.taxonomy = 'product_cat'
		";

		//tt.count

		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$sql .=" AND ( t.name LIKE %s OR tt.description LIKE %s ) ";
		}

		$sql.=" ORDER  BY t.name ASC ";

		if($limit!=''){
			$sql .= ' LIMIT  '.esc_sql($limit);
		}

		if($search_txt!=''){
			$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
			$sql = $wpdb->prepare($sql, $search_term, $search_term); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// No preparation needed when there are no placeholders
		//echo $sql;
		return $this->get_data($sql);
	}
	
	//
	public function count_woocommerce_product_list($search_txt='',$is_inventory=false,$p_type='',$product_um_srch='') {
		$status = 'publish';
		global $wpdb;
		$search_txt = $this->sanitize($search_txt);

		$ext_join = '';
		if($search_txt!=''){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_sku' )";
		}

		if($is_inventory){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm8 ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_manage_stock')";
		}		

		$ext_sql = ($is_inventory)?" AND pm8.meta_value='yes' ":'';
		
		$p_type = $this->sanitize($p_type);
		if($p_type!='' && $p_type != 'all'){
			//$pt_jt = ($p_type=='simple')?'LEFT':'INNER';
			$pt_jt = 'INNER';
			$ext_join.= "
				{$pt_jt} JOIN {$wpdb->term_relationships} AS term_relationships ON p.ID = term_relationships.object_id
				{$pt_jt} JOIN {$wpdb->term_taxonomy} AS term_taxonomy ON term_relationships.term_taxonomy_id = term_taxonomy.term_taxonomy_id
				{$pt_jt} JOIN {$wpdb->terms} AS terms ON term_taxonomy.term_id = terms.term_id
			";
			if($p_type=='simple'){
				$ext_sql.= " AND term_taxonomy.taxonomy = 'product_type' AND (terms.slug = '{$p_type}' OR terms.slug = '' OR terms.slug IS NULL)";
				//$ext_sql.= " AND term_taxonomy.taxonomy = 'product_type' AND terms.slug NOT IN('grouped','external','variable','bundle')";
			}else{
				$ext_sql.= " AND term_taxonomy.taxonomy = 'product_type' AND terms.slug = '{$p_type}'";
			}			
		}
		
		/**/		
		$product_um_srch = $this->sanitize($product_um_srch);
		if($product_um_srch == 'only_m'){
			$ext_join.= " INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_product_pairs pmap ON p.ID = pmap.wc_product_id";
		}
		
		if($product_um_srch == 'only_um'){
			$ext_join.= " LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_product_pairs pmap ON p.ID = pmap.wc_product_id";
			$ext_sql.= " AND (pmap.quickbook_product_id IS NULL OR pmap.quickbook_product_id = '')";
		}
		
		//
		if($this->option_checked('mw_wc_qbo_sync_hide_vpp_fmp_pages') && empty($p_type)){
			$ext_sql.= " AND p.ID NOT IN(SELECT post_parent FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent>0) ";
		}
		
		$sql = "
		SELECT COUNT(DISTINCT(p.ID))
		FROM ".$wpdb->posts." p
		{$ext_join}
		WHERE p.post_type =  'product'
		AND p.post_status NOT IN('trash','auto-draft','inherit')
		
		{$ext_sql}
		";
		
		//

		if($search_txt!=''){
			$sql .=" AND ( p.post_title LIKE %s OR pm1.meta_value LIKE %s OR p.ID = %s ) ";
		}
		
		if($search_txt!=''){
			$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
			$sql = $wpdb->prepare($sql, $search_term, $search_term, $search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// No preparation needed when there are no placeholders
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above with $wpdb->prepare()
		return $wpdb->get_var($sql);
	}
	
	//New
	public function get_product_type_by_id($product_id){
		$pt = '';
		$product_id = (int) $product_id;
		if($product_id>0){
			//return (string) get_product_type($product_id);
			
			global $wpdb;
			$pt_q = "
			SELECT DISTINCT(p.ID), terms.name as wc_pt
			FROM ".$wpdb->posts." p			
			INNER JOIN {$wpdb->term_relationships} AS term_relationships ON p.ID = term_relationships.object_id
			INNER JOIN {$wpdb->term_taxonomy} AS term_taxonomy ON term_relationships.term_taxonomy_id = term_taxonomy.term_taxonomy_id
			INNER JOIN {$wpdb->terms} AS terms ON term_taxonomy.term_id = terms.term_id
			WHERE p.post_type =  'product'
			AND p.ID = %d
			AND term_taxonomy.taxonomy = 'product_type'
			";
			$pt_q = $wpdb->prepare($pt_q,$product_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$pt_row = $this->get_row($pt_q);
			if(is_array($pt_row) && !empty($pt_row)){
				$pt = $pt_row['wc_pt'];
			}
			
			if(empty($pt)){
				$_product = wc_get_product( $product_id );
				if(is_object($_product) && !empty($_product)){
					if($_product->is_type( 'simple' )){
						$pt = 'simple';
					}elseif($_product->is_type( 'grouped' )){
						$pt = 'grouped';
					}elseif($_product->is_type( 'external' )){
						$pt = 'external';
					}elseif($_product->is_type( 'variable' )){
						$pt = 'variable';
					}elseif($_product->is_type( 'bundle' )){
						$pt = 'bundle';
					}
				}
			}
		}
		return $pt;
	}
	
	public function get_woocommerce_product_list($search_txt='',$limit='',$is_inventory=false,$p_type='',$product_um_srch='') {
		$status = 'publish';
		global $wpdb;
		$search_txt = $this->sanitize($search_txt);

		$ext_join = '';
		if($search_txt!=''){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_sku' )";
		}

		if($is_inventory){
			$ext_join.= "LEFT  JOIN ".$wpdb->postmeta." pm8 ON ( pm8.post_id = p.ID	AND pm8.meta_key =  '_manage_stock')";
		}

		$ext_sql = ($is_inventory)?" AND pm8.meta_value='yes' ":'';
		
		$p_type = $this->sanitize($p_type);
		if($p_type!='' && $p_type != 'all'){
			//$pt_jt = ($p_type=='simple')?'LEFT':'INNER';
			$pt_jt = 'INNER';
			$ext_join.= "
				{$pt_jt} JOIN {$wpdb->term_relationships} AS term_relationships ON p.ID = term_relationships.object_id
				{$pt_jt} JOIN {$wpdb->term_taxonomy} AS term_taxonomy ON term_relationships.term_taxonomy_id = term_taxonomy.term_taxonomy_id
				{$pt_jt} JOIN {$wpdb->terms} AS terms ON term_taxonomy.term_id = terms.term_id
			";
			if($p_type=='simple'){
				$ext_sql.= " AND term_taxonomy.taxonomy = 'product_type' AND (terms.slug = '{$p_type}' OR terms.slug = '' OR terms.slug IS NULL)";
				//$ext_sql.= " AND term_taxonomy.taxonomy = 'product_type' AND terms.slug NOT IN('grouped','external','variable','bundle')";
			}else{
				$ext_sql.= " AND term_taxonomy.taxonomy = 'product_type' AND terms.slug = '{$p_type}'";
			}
		}
		
		/**/		
		$product_um_srch = $this->sanitize($product_um_srch);
		if($product_um_srch == 'only_m'){
			$ext_join.= " INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_product_pairs pmap ON p.ID = pmap.wc_product_id";
		}
		
		if($product_um_srch == 'only_um'){
			$ext_join.= " LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_product_pairs pmap ON p.ID = pmap.wc_product_id";
			$ext_sql.= " AND (pmap.quickbook_product_id IS NULL OR pmap.quickbook_product_id = '')";
		}
		
		if($this->option_checked('mw_wc_qbo_sync_hide_vpp_fmp_pages') && empty($p_type)){
			$ext_sql.= " AND p.ID NOT IN(SELECT post_parent FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent>0) ";
		}
		
		$sql = "
		SELECT DISTINCT(p.ID), p.post_title AS name
		FROM ".$wpdb->posts." p
		{$ext_join}
		WHERE p.post_type =  'product'
		AND p.post_status NOT IN('trash','auto-draft','inherit')
		
		{$ext_sql}
		";
		
		//
		
		if($search_txt!=''){
			$sql .=" AND ( p.post_title LIKE %s OR pm1.meta_value LIKE %s OR p.ID = %s ) ";
		}

		$orderby = 'p.post_title ASC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.esc_sql($limit);
		}

		if($search_txt!=''){
			$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
			$sql = $wpdb->prepare($sql, $search_term, $search_term, $search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// No preparation needed when there are no placeholders

		//echo $sql;
		$r_data = array();
		$q_data =  $this->get_data($sql);
		//$this->_p($q_data);

		if(is_array($q_data) && !empty($q_data)){
			foreach($q_data as $rd){
				$pd_tmp_arr = array();
				$pd_tmp_arr['ID'] = $rd['ID'];
				$pd_tmp_arr['name'] = $rd['name'];
				
				$p_meta = get_post_meta($rd['ID']);
				$pd_tmp_arr['sku'] = (is_array($p_meta) && isset($p_meta['_sku'][0]))?$p_meta['_sku'][0]:'';
				$pd_tmp_arr['regular_price'] = (is_array($p_meta) && isset($p_meta['_regular_price'][0]))?$p_meta['_regular_price'][0]:'';
				$pd_tmp_arr['sale_price'] = (is_array($p_meta) && isset($p_meta['_sale_price'][0]))?$p_meta['_sale_price'][0]:'';
				$pd_tmp_arr['price'] = (is_array($p_meta) && isset($p_meta['_price'][0]))?$p_meta['_price'][0]:'';
				$pd_tmp_arr['stock'] = (is_array($p_meta) && isset($p_meta['_stock'][0]))?$p_meta['_stock'][0]:'';
				$pd_tmp_arr['backorders'] = (is_array($p_meta) && isset($p_meta['_backorders'][0]))?$p_meta['_backorders'][0]:'';
				$pd_tmp_arr['stock_status'] = (is_array($p_meta) && isset($p_meta['_stock_status'][0]))?$p_meta['_stock_status'][0]:'';
				$pd_tmp_arr['manage_stock'] = (is_array($p_meta) && isset($p_meta['_manage_stock'][0]))?$p_meta['_manage_stock'][0]:'';
				$pd_tmp_arr['total_sales'] = (is_array($p_meta) && isset($p_meta['total_sales'][0]))?$p_meta['total_sales'][0]:'';				
						
				$pd_tmp_arr['wc_product_type'] = $this->get_product_type_by_id($rd['ID']);

				$ext_cq = "
				SELECT pmap.quickbook_product_id, pmap.class_id, pmap.dimension_ids AS dimension_id, qp.name as qp_name, qp.sku as qp_sku, qp.product_type as qp_product_type
				FROM ".$wpdb->posts." p
				LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_product_pairs pmap ON p.ID = pmap.wc_product_id
				LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items qp ON pmap.quickbook_product_id = qp.itemid
				WHERE p.ID = ".$rd['ID']."
				LIMIT 0,1
				";
				$ext_data =  $this->get_row($ext_cq);
				$pd_tmp_arr['quickbook_product_id'] = (!empty($ext_data) && isset($ext_data['quickbook_product_id']))?$ext_data['quickbook_product_id']:'';
				$pd_tmp_arr['class_id'] = (!empty($ext_data) && isset($ext_data['class_id']))?$ext_data['class_id']:'';
				$pd_tmp_arr['dimension_id'] = (!empty($ext_data) && isset($ext_data['dimension_id']))?$ext_data['dimension_id']:'';

				$pd_tmp_arr['qp_name'] = (!empty($ext_data) && isset($ext_data['qp_name']))?$ext_data['qp_name']:'';
				$pd_tmp_arr['qp_sku'] = (!empty($ext_data) && isset($ext_data['qp_sku']))?$ext_data['qp_sku']:'';
				$pd_tmp_arr['qp_product_type'] = (!empty($ext_data) && isset($ext_data['qp_product_type']))?$ext_data['qp_product_type']:'';
				$r_data[] = $pd_tmp_arr;
			}
		}

		unset($q_data);
		//$this->_p($r_data);
		return $r_data;
	}
	
	//07-03-2017
	public function count_woocommerce_variation_list($search_txt='',$is_inventory=false,$stock_status='',$product_um_srch='') {
		global $wpdb;

		$search_txt = $this->sanitize($search_txt);
		$ext_join = '';
		
		if($search_txt!=''){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID	AND pm1.meta_key =  '_sku' )";
			$ext_join.= " LEFT JOIN " . $wpdb->posts . " p1 ON p.post_parent = p1.ID";
		}
		
		$stock_status = $this->sanitize($stock_status);
		if($stock_status!=''){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm7 ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_stock_status' ) ";
			
		}
		
		if($is_inventory){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm8 ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_manage_stock')";
		}
		
		$ext_sql = '';
		
		/**/		
		$product_um_srch = $this->sanitize($product_um_srch);
		if($product_um_srch == 'only_m'){
			$ext_join.= " INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_variation_pairs pmap ON p.ID = pmap.wc_variation_id";
		}
		
		if($product_um_srch == 'only_um'){
			$ext_join.= " LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_variation_pairs pmap ON p.ID = pmap.wc_variation_id";
			$ext_sql.= " AND (pmap.quickbook_product_id IS NULL OR pmap.quickbook_product_id = '')";
		}
		
		$sql = "
		SELECT COUNT(DISTINCT(p.ID))
		FROM ".$wpdb->posts." p
		{$ext_join}
		
		WHERE p.post_type =  'product_variation'		
		AND p.post_status NOT IN('trash','auto-draft','inherit')
		{$ext_sql}
		";
		
		if($is_inventory){
			$sql .=" AND pm8.meta_value='yes' ";
		}

		if($search_txt!=''){
			$sql .=" AND ( p.post_title LIKE %s OR p1.post_title LIKE %s OR pm1.meta_value LIKE %s OR p.ID = %s ) ";
		}
		
		if($stock_status!=''){
			$sql .= " AND pm7.meta_value = %s ";
		}

		if($search_txt!=''){
			$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
			$params = array($search_term, $search_term, $search_term, $search_txt);
			if($stock_status!=''){
				$params[] = $stock_status;
			}
			$sql = $wpdb->prepare($sql, ...$params); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else if($stock_status!=''){
			$sql = $wpdb->prepare($sql, $stock_status); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// No preparation needed when there are no placeholders
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above with $wpdb->prepare()
		return $wpdb->get_var($sql);
	}
	
	public function get_woocommerce_variation_list($search_txt='',$is_inventory=false,$limit='',$stock_status='',$product_um_srch='') {
		global $wpdb;
		
		$search_txt = $this->sanitize($search_txt);
		$ext_join = '';
		if($search_txt!=''){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm1 ON ( pm1.post_id = p.ID	AND pm1.meta_key =  '_sku' )";
			$ext_join.= " LEFT JOIN " . $wpdb->posts . " p1 ON p.post_parent = p1.ID";
		}
		
		$stock_status = $this->sanitize($stock_status);
		if($stock_status!=''){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm7 ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_stock_status' ) ";
			
		}
		
		if($is_inventory){
			$ext_join.= " LEFT JOIN ".$wpdb->postmeta." pm8 ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_manage_stock')";
		}
		
		$ext_sql = '';
		
		/**/		
		$product_um_srch = $this->sanitize($product_um_srch);
		if($product_um_srch == 'only_m'){
			$ext_join.= " INNER JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_variation_pairs pmap ON p.ID = pmap.wc_variation_id";
		}
		
		if($product_um_srch == 'only_um'){
			$ext_join.= " LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_variation_pairs pmap ON p.ID = pmap.wc_variation_id";
			$ext_sql.= " AND (pmap.quickbook_product_id IS NULL OR pmap.quickbook_product_id = '')";
		}
		
		$sql = "
		SELECT DISTINCT(p.ID), p.post_title AS name, p.post_parent as parent_id, p.post_name
		FROM ".$wpdb->posts." p
		{$ext_join}
		WHERE p.post_type =  'product_variation'
		AND p.post_status NOT IN('trash','auto-draft','inherit')		
		{$ext_sql}
		";
		
		if($is_inventory){
			$sql .=" AND pm8.meta_value='yes' ";
		}

		if($search_txt!=''){
			$sql .=" AND ( p.post_title LIKE %s OR p1.post_title LIKE %s OR pm1.meta_value LIKE %s OR p.ID = %s ) ";
		}
		
		if($stock_status!=''){
			$sql .= " AND pm7.meta_value = %s ";
		}
		
		if($search_txt!=''){
			$orderby = 'p.ID DESC, p1.post_parent ASC';
		}else{
			$orderby = 'p.ID DESC';
		}

		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.esc_sql($limit);
		}

		if($search_txt!=''){
			$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
			$params = array($search_term, $search_term, $search_term, $search_txt);
			if($stock_status!=''){
				$params[] = $stock_status;
			}
			$sql = $wpdb->prepare($sql, ...$params); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else if($stock_status!=''){
			$sql = $wpdb->prepare($sql, $stock_status); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// No preparation needed when there are no placeholders
		
		$r_data = array();
		$q_data =  $this->get_data($sql);
		
		if(is_array($q_data) && !empty($q_data)){
			foreach($q_data as $rd){
				$pd_tmp_arr = array();
				$pd_tmp_arr['ID'] = $rd['ID'];
				$pd_tmp_arr['name'] = $rd['name'];
				$pd_tmp_arr['post_name'] = $rd['post_name'];
				$pd_tmp_arr['parent_id'] = $rd['parent_id'];
				
				$p_meta = get_post_meta($rd['ID']);
				$pd_tmp_arr['sku'] = (is_array($p_meta) && isset($p_meta['_sku'][0]))?$p_meta['_sku'][0]:'';
				$pd_tmp_arr['regular_price'] = (is_array($p_meta) && isset($p_meta['_regular_price'][0]))?$p_meta['_regular_price'][0]:'';
				$pd_tmp_arr['sale_price'] = (is_array($p_meta) && isset($p_meta['_sale_price'][0]))?$p_meta['_sale_price'][0]:'';
				$pd_tmp_arr['price'] = (is_array($p_meta) && isset($p_meta['_price'][0]))?$p_meta['_price'][0]:'';
				$pd_tmp_arr['stock'] = (is_array($p_meta) && isset($p_meta['_stock'][0]))?$p_meta['_stock'][0]:'';
				$pd_tmp_arr['backorders'] = (is_array($p_meta) && isset($p_meta['_backorders'][0]))?$p_meta['_backorders'][0]:'';
				$pd_tmp_arr['stock_status'] = (is_array($p_meta) && isset($p_meta['_stock_status'][0]))?$p_meta['_stock_status'][0]:'';
				$pd_tmp_arr['manage_stock'] = (is_array($p_meta) && isset($p_meta['_manage_stock'][0]))?$p_meta['_manage_stock'][0]:'';
				$pd_tmp_arr['total_sales'] = (is_array($p_meta) && isset($p_meta['total_sales'][0]))?$p_meta['total_sales'][0]:'';
				
				$attribute_names = '';
				$attribute_names_arr = array();
				
				$attribute_values = '';
				$attribute_values_arr = array();
				
				if(is_array($p_meta) && !empty($p_meta)){
					foreach($p_meta as $pm_k => $pm_v){
						if($this->start_with($pm_k,'attribute_')){
							$attribute_names_arr[] = $pm_k;
							$attribute_values_arr[] = (isset($pm_v[0]))?$pm_v[0]:'';
						}
					}
				}
				
				if(!empty($attribute_names_arr) && !empty($attribute_values_arr)){
					$attribute_names = implode(',',$attribute_names_arr);
					$attribute_values = implode(',',$attribute_values_arr);
				}
				
				$pd_tmp_arr['attribute_names'] = $attribute_names;
				$pd_tmp_arr['attribute_values'] = $attribute_values;
				
				$parent_name = '';
				if($rd['parent_id']>0){
					$parent_id = (int) $rd['parent_id'];
					$parent_name = $this->get_field_by_val($wpdb->posts,'post_title','ID',$parent_id);
				}				
				$pd_tmp_arr['parent_name'] = $parent_name;
				
				$ext_cq = "
				SELECT pmap.quickbook_product_id, pmap.class_id, pmap.dimension_ids AS dimension_id, qp.name as qp_name, qp.sku as qp_sku, qp.product_type as qp_product_type
				FROM ".$wpdb->posts." p
				LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_variation_pairs pmap ON p.ID = pmap.wc_variation_id
				LEFT JOIN " . $wpdb->prefix . "mw_wc_qbo_sync_qbo_items qp ON pmap.quickbook_product_id = qp.itemid
				WHERE p.ID = ".$rd['ID']."
				LIMIT 0,1
				";

				$ext_data =  $this->get_row($ext_cq);
				$pd_tmp_arr['quickbook_product_id'] = (!empty($ext_data) && isset($ext_data['quickbook_product_id']))?$ext_data['quickbook_product_id']:'';
				$pd_tmp_arr['class_id'] = (!empty($ext_data) && isset($ext_data['class_id']))?$ext_data['class_id']:'';
				$pd_tmp_arr['dimension_id'] = (!empty($ext_data) && isset($ext_data['dimension_id']))?$ext_data['dimension_id']:'';

				$pd_tmp_arr['qp_name'] = (!empty($ext_data) && isset($ext_data['qp_name']))?$ext_data['qp_name']:'';
				$pd_tmp_arr['qp_sku'] = (!empty($ext_data) && isset($ext_data['qp_sku']))?$ext_data['qp_sku']:'';
				$pd_tmp_arr['qp_product_type'] = (!empty($ext_data) && isset($ext_data['qp_product_type']))?$ext_data['qp_product_type']:'';
				
				$r_data[] = $pd_tmp_arr;
			}
		}
		
		unset($q_data);
		//$this->_p($r_data);
		return $r_data;
	}
	
	//29-03-2017 - Updated for HPOS compatibility
	public function get_push_all_wc_order_count(){
		if ($this->is_hpos_enabled()) {
			// HPOS-compatible implementation
			$orders = wc_get_orders(array(
				'status' => 'any',
				'limit' => -1,
				'return' => 'ids'
			));
			return count($orders);
		} else {
			// Legacy implementation
			global $wpdb;
			$sql = "
			SELECT COUNT(DISTINCT(p.ID))
			FROM
			{$wpdb->prefix}posts as p
			WHERE
			p.post_type = 'shop_order'
			";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL query with hardcoded values
			return (int) $wpdb->get_var($sql);
		}
	}
	
	public function get_push_all_wc_order_ids($count){
		$count = (int) $count;
		if($count>0){
			if ($this->is_hpos_enabled()) {
				// HPOS-compatible implementation
				$orders = wc_get_orders(array(
					'status' => 'any',
					'limit' => $count,
					'return' => 'ids'
				));
				return implode(',', $orders);
			} else {
				// Legacy implementation
				global $wpdb;

				$gc_length = $count*10;
				$wpdb->query($wpdb->prepare("SET group_concat_max_len = %d", $gc_length));

				$sql = "
				SELECT GROUP_CONCAT(DISTINCT(p.ID)) AS `ids`
				FROM
				{$wpdb->prefix}posts as p
				WHERE
				p.post_type = 'shop_order'
				";

				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL constructed above with group_concat_max_len preparation
				return (string) $wpdb->get_var($sql);
			}
		}
		return '';
	}
	
	public function count_order_list($search_txt='',$date_from='',$date_to='',$status=''){
		// Check if HPOS is enabled
		if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
			return $this->count_order_list_hpos($search_txt,$date_from,$date_to,$status);
		}
		
		// Legacy implementation for traditional post-based orders
		global $wpdb;
		
		$ext_whr = '';
		$ext_join = '';
		
		$onc_mf = $this->get_woo_ord_number_key_field();
		
		if($this->is_pl_res_tml()){
			//$ext_whr = " AND p.post_date BETWEEN NOW() - INTERVAL 30 DAY AND NOW() ";
			
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = $wpdb->prepare(" AND p.post_date BETWEEN %s AND %s ", $last_30_days_dt, $wp_date_time_c);
		}		
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$ext_join .="
			LEFT JOIN ".$wpdb->postmeta." pm1
			ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_billing_first_name' )
			LEFT JOIN ".$wpdb->postmeta." pm2
			ON ( pm2.post_id = p.ID AND pm2.meta_key =  '_billing_last_name' )
			LEFT JOIN ".$wpdb->postmeta." pm7
			ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_billing_company' )
			";
			
			if(!empty($onc_mf)){
				$ext_join .="
				LEFT JOIN ".$wpdb->postmeta." pm10
				ON ( pm10.post_id = p.ID AND pm10.meta_key =  '" . esc_sql($onc_mf) . "' )
				";
			}
			
			if(!empty($onc_mf)){
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s  OR p.ID = %s OR pm10.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt);
			}else{
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s OR p.ID = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt);
			}
		}
		
		$status = $this->sanitize($status);
		if($status!=''){
			$ext_whr .=$wpdb->prepare(" AND p.post_status = %s",$status);
		}
		
		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$ext_whr .= $wpdb->prepare(" AND p.post_date>=%s", $date_from . " 00:00:00");
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$ext_whr .=" AND p.post_date<='".$date_to." 23:59:59'";
		}
		
		$sql = "
		SELECT COUNT(DISTINCT(p.ID))
		FROM
		{$wpdb->prefix}posts as p
		{$ext_join}
		WHERE
		p.post_type = 'shop_order'
		{$ext_whr}
		";
		
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL with sanitized date values and hardcoded structure
		return $wpdb->get_var($sql);	
	}
	
	public function get_order_list($search_txt='',$limit='',$date_from='',$date_to='',$status=''){
		// Check if HPOS is enabled
		if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
			return $this->get_order_list_hpos($search_txt,$limit,$date_from,$date_to,$status);
		}
		
		// Legacy implementation for traditional post-based orders
		global $wpdb;
		
		$ext_whr = '';
		$ext_join = '';
		
		$onc_mf = $this->get_woo_ord_number_key_field();
		
		if($this->is_pl_res_tml()){
			//$ext_whr = " AND p.post_date BETWEEN NOW() - INTERVAL 30 DAY AND NOW() ";
			
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND p.post_date BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$ext_join .="
			LEFT JOIN ".$wpdb->postmeta." pm1
			ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_billing_first_name' )
			LEFT JOIN ".$wpdb->postmeta." pm2
			ON ( pm2.post_id = p.ID AND pm2.meta_key =  '_billing_last_name' )
			LEFT JOIN ".$wpdb->postmeta." pm7
			ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_billing_company' )
			";
			
			if(!empty($onc_mf)){
				$ext_join .="
				LEFT JOIN ".$wpdb->postmeta." pm10
				ON ( pm10.post_id = p.ID AND pm10.meta_key =  '{$onc_mf}' )
				";
			}
			
			if(!empty($onc_mf)){
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s  OR p.ID = %s OR pm10.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt);
			}else{
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s OR p.ID = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt);
			}
			
		}
		
		$status = $this->sanitize($status);
		if($status!=''){
			$ext_whr .=$wpdb->prepare(" AND p.post_status = %s",$status);
		}
		
		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$ext_whr .=" AND p.post_date>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$ext_whr .=" AND p.post_date<='".$date_to." 23:59:59'";
		}
		
		$sql = "
		SELECT DISTINCT(p.ID), p.post_status, p.post_date
		FROM
		{$wpdb->prefix}posts as p
		{$ext_join}
		WHERE
		p.post_type = 'shop_order'
		{$ext_whr}
		";
		
		$orderby = 'p.post_date DESC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}
		
		//echo $sql;
		$r_data = array();
		$q_data =  $this->get_data($sql);
		//$this->_p($q_data);
		
		if(is_array($q_data) && !empty($q_data)){
			// Prime meta cache for all orders in one query instead of one query per order
			update_meta_cache('post', array_column($q_data, 'ID'));
			foreach($q_data as $rd){
				$od_tmp_arr = array();
				$od_tmp_arr['ID'] = $rd['ID'];
				$od_tmp_arr['post_status'] = $rd['post_status'];
				$od_tmp_arr['post_date'] = $rd['post_date'];

				$o_meta = get_post_meta($rd['ID']);
				$od_tmp_arr['billing_first_name'] = (is_array($o_meta) && isset($o_meta['_billing_first_name'][0]))?$o_meta['_billing_first_name'][0]:'';
				$od_tmp_arr['billing_last_name'] = (is_array($o_meta) && isset($o_meta['_billing_last_name'][0]))?$o_meta['_billing_last_name'][0]:'';
				
				$od_tmp_arr['order_total'] = (is_array($o_meta) && isset($o_meta['_order_total'][0]))?$o_meta['_order_total'][0]:'';
				$od_tmp_arr['order_key'] = (is_array($o_meta) && isset($o_meta['_order_key'][0]))?$o_meta['_order_key'][0]:'';
				$od_tmp_arr['customer_user'] = (is_array($o_meta) && isset($o_meta['_customer_user'][0]))?$o_meta['_customer_user'][0]:'';
				$od_tmp_arr['order_currency'] = (is_array($o_meta) && isset($o_meta['_order_currency'][0]))?$o_meta['_order_currency'][0]:'';				
				$od_tmp_arr['payment_method'] = (is_array($o_meta) && isset($o_meta['_payment_method'][0]))?$o_meta['_payment_method'][0]:'';
				$od_tmp_arr['payment_method_title'] = (is_array($o_meta) && isset($o_meta['_payment_method_title'][0]))?$o_meta['_payment_method_title'][0]:'';
				$od_tmp_arr['order_number_formatted'] = (is_array($o_meta) && isset($o_meta['_order_number_formatted'][0]))?$o_meta['_order_number_formatted'][0]:'';
				
				/**/
				$od_tmp_arr['_alg_wc_custom_order_number'] = (is_array($o_meta) && isset($o_meta['_alg_wc_custom_order_number'][0]))?$o_meta['_alg_wc_custom_order_number'][0]:'';
				
				/**/
				if(!empty($this->get_option('mw_wc_qbo_sync_compt_p_wconmkn'))){
					$wconmkn_key = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
					$od_tmp_arr[$wconmkn_key] = (is_array($o_meta) && isset($o_meta[$wconmkn_key][0]))?$o_meta[$wconmkn_key][0]:'';
				}
				
				$od_tmp_arr['billing_company'] = (is_array($o_meta) && isset($o_meta['_billing_company'][0]))?$o_meta['_billing_company'][0]:'';
				
				$od_tmp_arr['_mw_qbo_sync_ord_doc_no'] = (is_array($o_meta) && isset($o_meta['_mw_qbo_sync_ord_doc_no'][0]))?$o_meta['_mw_qbo_sync_ord_doc_no'][0]:'';
				
				$r_data[] = $od_tmp_arr;
			}
		}
		
		unset($q_data);
		//$this->_p($r_data);
		return $r_data;		
	}
	
	/**
	 * HPOS compatible version of count_order_list — uses SELECT COUNT to avoid loading all rows
	 */
	public function count_order_list_hpos($search_txt='',$date_from='',$date_to='',$status=''){
		global $wpdb;
		$ext_whr = '';
		$ext_join = " LEFT JOIN {$wpdb->prefix}wc_order_addresses addr_bill ON ( addr_bill.order_id = o.id AND addr_bill.address_type = 'billing' ) ";

		$onc_mf = $this->get_woo_ord_number_key_field();

		if($this->is_pl_res_tml()){
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND o.date_created_gmt BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}

		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			if(!empty($onc_mf)){
				$ext_join .=" LEFT JOIN {$wpdb->prefix}wc_orders_meta om_custom_number ON ( om_custom_number.order_id = o.id AND om_custom_number.meta_key = '{$onc_mf}' ) ";
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE %s OR addr_bill.last_name LIKE %s OR addr_bill.company LIKE %s OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE %s OR o.id = %s OR om_custom_number.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt);
			}else{
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE %s OR addr_bill.last_name LIKE %s OR addr_bill.company LIKE %s OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE %s OR o.id = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt);
			}
		}

		$status = $this->sanitize($status);
		if($status!=''){
			$ext_whr .=$wpdb->prepare(" AND o.status = %s",$status);
		}

		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$ext_whr .=" AND o.date_created_gmt>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$ext_whr .=" AND o.date_created_gmt<='".$date_to." 23:59:59'";
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL; table name uses $wpdb->prefix, $ext_join and $ext_whr are built from sanitized/prepared fragments
		$sql = "SELECT COUNT(DISTINCT o.id) FROM `" . esc_sql( $wpdb->prefix . 'wc_orders' ) . "` as o {$ext_join} WHERE o.type = 'shop_order' {$ext_whr}";
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * HPOS compatible version of get_order_list using direct SQL queries
	 */
	public function get_order_list_hpos($search_txt='',$limit='',$date_from='',$date_to='',$status=''){
		// HPOS compatible version using direct database queries - memory optimized
		global $wpdb;
		
		// Use HPOS tables
		$ext_whr = '';
		$ext_join = '';
		
		$onc_mf = $this->get_woo_ord_number_key_field();
		$wconmkn_key = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
		
		// Pre-build all necessary joins to get data in single query
		// Using actual HPOS schema: core fields (total_amount, currency, payment_method, etc.) are in wc_orders table
		$ext_join .= "
			LEFT JOIN ".$wpdb->prefix."wc_order_addresses addr_bill 
			ON ( addr_bill.order_id = o.id AND addr_bill.address_type = 'billing' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_key 
			ON ( om_key.order_id = o.id AND om_key.meta_key = '_order_key' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_order_number_formatted 
			ON ( om_order_number_formatted.order_id = o.id AND om_order_number_formatted.meta_key = '_order_number_formatted' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_alg_custom_number 
			ON ( om_alg_custom_number.order_id = o.id AND om_alg_custom_number.meta_key = '_alg_wc_custom_order_number' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_mw_qbo_doc_no 
			ON ( om_mw_qbo_doc_no.order_id = o.id AND om_mw_qbo_doc_no.meta_key = '_mw_qbo_sync_ord_doc_no' )
		";
		
		// Add custom order number field join if exists
		if(!empty($onc_mf)){
			$ext_join .="
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_custom_number
			ON ( om_custom_number.order_id = o.id AND om_custom_number.meta_key = '{$onc_mf}' )
			";
		}
		
		// Add wconmkn key join if configured
		if(!empty($wconmkn_key)){
			$ext_join .="
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_wconmkn
			ON ( om_wconmkn.order_id = o.id AND om_wconmkn.meta_key = '{$wconmkn_key}' )
			";
		}
		
		if($this->is_pl_res_tml()){
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND o.date_created_gmt BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			if(!empty($onc_mf)){
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE %s OR addr_bill.last_name LIKE %s OR addr_bill.company LIKE %s OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE %s  OR o.id = %s OR om_custom_number.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt);
			}else{
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE %s OR addr_bill.last_name LIKE %s OR addr_bill.company LIKE %s OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE %s OR o.id = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt);
			}
		}
		
		$status = $this->sanitize($status);
		if($status!=''){
			$ext_whr .=$wpdb->prepare(" AND o.status = %s",$status);
		}
		
		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$ext_whr .=" AND o.date_created_gmt>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$ext_whr .=" AND o.date_created_gmt<='".$date_to." 23:59:59'";
		}
		
		// Single optimized query to get all needed data
		// Using correct HPOS schema: total_amount, currency, payment_method, payment_method_title are in main wc_orders table
		$sql = "
		SELECT DISTINCT
			o.id as ID, 
			o.status as post_status, 
			o.date_created_gmt as post_date,
			o.customer_id,
			o.total_amount as order_total,
			o.currency as order_currency,
			o.payment_method,
			o.payment_method_title,
			addr_bill.first_name as billing_first_name,
			addr_bill.last_name as billing_last_name,
			addr_bill.company as billing_company,
			om_key.meta_value as order_key,
			om_order_number_formatted.meta_value as order_number_formatted,
			om_alg_custom_number.meta_value as _alg_wc_custom_order_number,
			om_mw_qbo_doc_no.meta_value as _mw_qbo_sync_ord_doc_no" .
			(!empty($onc_mf) ? ", om_custom_number.meta_value as custom_order_number" : "") .
			(!empty($wconmkn_key) ? ", om_wconmkn.meta_value as wconmkn_value" : "") . "
		FROM
		{$wpdb->prefix}wc_orders as o
		{$ext_join}
		WHERE
		o.type = 'shop_order'
		{$ext_whr}
		";
		
		$orderby = 'o.date_created_gmt DESC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}
		
		$r_data = array();
		$q_data =  $this->get_data($sql);

		$available_gateways = WC()->payment_gateways->get_available_payment_gateways();
		// Create key-value array of gateway ID => Title
		$gateway_titles = array();
		foreach($available_gateways as $gateway_id => $gateway) {
			$gateway_titles[$gateway_id] = $gateway->get_title();
		}
		
		if(is_array($q_data) && !empty($q_data)){
			foreach($q_data as $rd){
				$od_tmp_arr = array();
				$od_tmp_arr['ID'] = $rd['ID'];
				$od_tmp_arr['post_status'] = $rd['post_status'];
				$od_tmp_arr['post_date'] = $rd['post_date'];
				$od_tmp_arr['billing_first_name'] = $rd['billing_first_name'] ?? '';
				$od_tmp_arr['billing_last_name'] = $rd['billing_last_name'] ?? '';
				$od_tmp_arr['billing_company'] = $rd['billing_company'] ?? '';
				$od_tmp_arr['order_total'] = $rd['order_total'] ? number_format((float)$rd['order_total'], 2, '.', '') : '';
				$od_tmp_arr['order_key'] = $rd['order_key'] ?? '';
				$od_tmp_arr['customer_user'] = $rd['customer_id'] ?? '';
				$od_tmp_arr['order_currency'] = $rd['order_currency'] ?? '';
				$od_tmp_arr['payment_method'] = $rd['payment_method'] ?? '';
				$payment_method_title = '';
				// Use gateway array for better title lookup
				if(empty($payment_method_title) && !empty($rd['payment_method']) && isset($gateway_titles[$rd['payment_method']])) {
					$payment_method_title = $gateway_titles[$rd['payment_method']];
				}
				$od_tmp_arr['payment_method_title'] = $payment_method_title;
				$od_tmp_arr['order_number_formatted'] = $rd['order_number_formatted'] ?? '';
				$od_tmp_arr['_alg_wc_custom_order_number'] = $rd['_alg_wc_custom_order_number'] ?? '';
				$od_tmp_arr['_mw_qbo_sync_ord_doc_no'] = $rd['_mw_qbo_sync_ord_doc_no'] ?? '';
				
				// Handle custom order number field
				if(!empty($onc_mf) && isset($rd['custom_order_number'])){
					$od_tmp_arr[$onc_mf] = $rd['custom_order_number'] ?? '';
				}
				
				// Handle wconmkn field
				if(!empty($wconmkn_key) && isset($rd['wconmkn_value'])){
					$od_tmp_arr[$wconmkn_key] = $rd['wconmkn_value'] ?? '';
				}
				
				$r_data[] = $od_tmp_arr;
			}
		}
		
		unset($q_data);
		return $r_data;
	}

	/**
	 * HPOS compatible version of count_wc_payment_list — uses SELECT COUNT to avoid loading all rows
	 */
	public function count_wc_payment_list_hpos($search_txt='',$limit='',$date_from='',$date_to=''){
		global $wpdb;
		$ext_whr = '';
		$ext_join = '';
		$onc_mf = $this->get_woo_ord_number_key_field();

		if($this->is_pl_res_tml()){
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND o.date_created_gmt BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}

		if($search_txt!='' || $date_from!='' || $date_to!=''){
			$ext_join .= " LEFT JOIN {$wpdb->prefix}wc_order_addresses addr_bill ON ( addr_bill.order_id = o.id AND addr_bill.address_type = 'billing' ) ";
		}

		if($date_from!='' || $date_to!=''){
			$ext_join .= " LEFT JOIN {$wpdb->prefix}wc_order_operational_data op_data ON ( op_data.order_id = o.id ) ";
		}

		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			if(!empty($onc_mf)){
				$ext_join .=" LEFT JOIN {$wpdb->prefix}wc_orders_meta om_custom_number ON ( om_custom_number.order_id = o.id AND om_custom_number.meta_key = '{$onc_mf}' ) ";
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE '%%%s%%' OR addr_bill.last_name LIKE '%%%s%%' OR addr_bill.company LIKE '%%%s%%' OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE '%%%s%%' OR o.id = %s OR om_custom_number.meta_value = %s OR o.transaction_id = %s ) ",$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			}else{
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE '%%%s%%' OR addr_bill.last_name LIKE '%%%s%%' OR addr_bill.company LIKE '%%%s%%' OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE '%%%s%%' OR o.id = %s OR o.transaction_id = %s ) ",$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			}
		}

		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$ext_whr .=" AND op_data.date_paid_gmt>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$ext_whr .=" AND op_data.date_paid_gmt<='".$date_to." 23:59:59'";
		}

		$sql = "SELECT COUNT(DISTINCT o.id) FROM {$wpdb->prefix}wc_orders as o {$ext_join}
		WHERE o.type = 'shop_order' AND o.transaction_id IS NOT NULL AND o.transaction_id != ''
		AND o.payment_method IS NOT NULL AND o.payment_method != '' {$ext_whr}";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL with sanitized values
		return (int) $wpdb->get_var($sql);
	}
	
	public function count_wc_payment_list($search_txt='',$date_from='',$date_to=''){

		if($this->is_hpos_enabled()){
			return $this->count_wc_payment_list_hpos($search_txt, '', $date_from, $date_to);
		}

		global $wpdb;
		
		$ext_whr = '';
		$ext_join = '';
		
		$onc_mf = $this->get_woo_ord_number_key_field();
		
		if($this->is_pl_res_tml()){
			//$ext_whr = " AND p.post_date BETWEEN NOW() - INTERVAL 30 DAY AND NOW() ";
			
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND p.post_date BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$ext_join .="
			LEFT JOIN ".$wpdb->postmeta." pm1
			ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_billing_first_name' )
			LEFT JOIN ".$wpdb->postmeta." pm2
			ON ( pm2.post_id = p.ID AND pm2.meta_key =  '_billing_last_name' )
			LEFT JOIN ".$wpdb->postmeta." pm7
			ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_billing_company' )
			";
			
			if(!empty($onc_mf)){
				$ext_join .="
				LEFT JOIN ".$wpdb->postmeta." pm11
				ON ( pm11.post_id = p.ID AND pm11.meta_key =  '{$onc_mf}' )
				";
			}			
			
			if(!empty($onc_mf)){
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s  OR p.ID = %s OR pm11.meta_value = %s OR pm8.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt,$search_txt);
			}else{
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s OR p.ID = %s OR pm8.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt);
			}
		}
		
		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			//$ext_whr .=" AND p.post_date>='".$date_from." 00:00:00'";
			$ext_whr .=" AND pm9.meta_value>='".$date_from." 00:00:00'";
			//$ext_whr .=" AND (pm9.meta_value>='".$date_from." 00:00:00' OR p.post_date>='".$date_from." 00:00:00')";
		}
		
		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			//$ext_whr .=" AND p.post_date<='".$date_to." 23:59:59'";
			$ext_whr .=" AND pm9.meta_value<='".$date_to." 23:59:59'";
			//$ext_whr .=" AND (pm9.meta_value<='".$date_to." 23:59:59' OR p.post_date<='".$date_to." 23:59:59')";
		}
		
		if($date_from!='' || $date_to!=''){
			$ext_join .="
			LEFT JOIN ".$wpdb->postmeta." pm9
			ON ( pm9.post_id = p.ID AND pm9.meta_key =  '_paid_date' )
			";			
		}
		
		$sql = "
		SELECT COUNT(DISTINCT(p.ID))
		FROM
		{$wpdb->prefix}posts as p
		LEFT JOIN ".$wpdb->postmeta." pm8
		ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_transaction_id' )
		LEFT JOIN ".$wpdb->postmeta." pm10
		ON ( pm10.post_id = p.ID AND pm10.meta_key =  '_payment_method' )
		{$ext_join}
		WHERE
		p.post_type = 'shop_order'
		AND pm8.meta_id > 0		
		AND pm10.meta_value!=''
		{$ext_whr}
		";
		
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL with sanitized date values and hardcoded structure
		return $wpdb->get_var($sql);
	}
	
	public function get_wc_payment_list($search_txt='',$limit='',$date_from='',$date_to=''){
		// Check if HPOS is enabled
		if($this->is_hpos_enabled()){
			return $this->get_wc_payment_list_hpos($search_txt, $limit, $date_from, $date_to);
		}
		
		global $wpdb;
		
		$ext_whr = '';
		$ext_join = '';
		
		$onc_mf = $this->get_woo_ord_number_key_field();
		
		if($this->is_pl_res_tml()){
			//$ext_whr = " AND p.post_date BETWEEN NOW() - INTERVAL 30 DAY AND NOW() ";
			
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND p.post_date BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$ext_join .="
			LEFT JOIN ".$wpdb->postmeta." pm1
			ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_billing_first_name' )
			LEFT JOIN ".$wpdb->postmeta." pm2
			ON ( pm2.post_id = p.ID AND pm2.meta_key =  '_billing_last_name' )
			LEFT JOIN ".$wpdb->postmeta." pm7
			ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_billing_company' )
			";
			
			if(!empty($onc_mf)){
				$ext_join .="
				LEFT JOIN ".$wpdb->postmeta." pm11
				ON ( pm11.post_id = p.ID AND pm11.meta_key =  '{$onc_mf}' )
				";
			}			
			
			if(!empty($onc_mf)){
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s  OR p.ID = %s OR pm11.meta_value = %s OR pm8.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt,$search_txt);
			}else{
				$search_term = '%' . $wpdb->esc_like($search_txt) . '%';
				$ext_whr .=$wpdb->prepare(" AND ( pm1.meta_value LIKE %s OR pm2.meta_value LIKE %s OR pm7.meta_value LIKE %s OR CONCAT(pm1.meta_value,' ', pm2.meta_value) LIKE %s OR p.ID = %s OR pm8.meta_value = %s ) ",$search_term,$search_term,$search_term,$search_term,$search_txt,$search_txt);
			}
			
		}
		
		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			//$ext_whr .=" AND p.post_date>='".$date_from." 00:00:00'";
			$ext_whr .=" AND pm9.meta_value>='".$date_from." 00:00:00'";
			//$ext_whr .=" AND (pm9.meta_value>='".$date_from." 00:00:00' OR p.post_date>='".$date_from." 00:00:00')";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			//$ext_whr .=" AND p.post_date<='".$date_to." 23:59:59'";
			$ext_whr .=" AND pm9.meta_value<='".$date_to." 23:59:59'";
			//$ext_whr .=" AND (pm9.meta_value<='".$date_to." 23:59:59' OR p.post_date<='".$date_to." 23:59:59')";
		}
		
		if($date_from!='' || $date_to!=''){
			$ext_join .="
			LEFT JOIN ".$wpdb->postmeta." pm9
			ON ( pm9.post_id = p.ID AND pm9.meta_key =  '_paid_date' )
			";			
		}
		
		$sql = "
		SELECT DISTINCT(p.ID), p.post_status, p.post_date, pm8.meta_id as payment_id
		FROM
		{$wpdb->prefix}posts as p
		LEFT JOIN ".$wpdb->postmeta." pm8
		ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_transaction_id' )
		LEFT JOIN ".$wpdb->postmeta." pm10
		ON ( pm10.post_id = p.ID AND pm10.meta_key =  '_payment_method' )
		{$ext_join}
		WHERE
		p.post_type = 'shop_order'
		AND pm8.meta_id > 0		
		AND pm10.meta_value!=''
		{$ext_whr}
		";
		
		$orderby = 'p.post_date DESC';
		//$orderby = '(pm9.meta_value IS NULL) DESC, p.ID DESC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}
		
		//echo $sql;
		$r_data = array();
		$q_data =  $this->get_data($sql);
		//$this->_p($q_data);
		
		if(is_array($q_data) && !empty($q_data)){
			// Prime meta cache for all orders in one query instead of one query per order
			update_meta_cache('post', array_column($q_data, 'ID'));
			foreach($q_data as $rd){
				$pmd_tmp_arr = array();
				$pmd_tmp_arr['order_id'] = $rd['ID'];
				$pmd_tmp_arr['order_status'] = $rd['post_status'];
				$pmd_tmp_arr['order_date'] = $rd['post_date'];

				$payment_id = (int) $rd['payment_id'];
				$pmd_tmp_arr['payment_id'] = $payment_id;

				$pm_meta = get_post_meta($rd['ID']);
				$pmd_tmp_arr['billing_first_name'] = (is_array($pm_meta) && isset($pm_meta['_billing_first_name'][0]))?$pm_meta['_billing_first_name'][0]:'';
				$pmd_tmp_arr['billing_last_name'] = (is_array($pm_meta) && isset($pm_meta['_billing_last_name'][0]))?$pm_meta['_billing_last_name'][0]:'';
				
				$pmd_tmp_arr['order_total'] = (is_array($pm_meta) && isset($pm_meta['_order_total'][0]))?$pm_meta['_order_total'][0]:'';
				$pmd_tmp_arr['order_key'] = (is_array($pm_meta) && isset($pm_meta['_order_key'][0]))?$pm_meta['_order_key'][0]:'';
				$pmd_tmp_arr['customer_user'] = (is_array($pm_meta) && isset($pm_meta['_customer_user'][0]))?$pm_meta['_customer_user'][0]:'';
				$pmd_tmp_arr['order_currency'] = (is_array($pm_meta) && isset($pm_meta['_order_currency'][0]))?$pm_meta['_order_currency'][0]:'';
				
				$pmd_tmp_arr['transaction_id'] = (is_array($pm_meta) && isset($pm_meta['_transaction_id'][0]))?$pm_meta['_transaction_id'][0]:'';
				$pmd_tmp_arr['paid_date'] = (is_array($pm_meta) && isset($pm_meta['_paid_date'][0]))?$pm_meta['_paid_date'][0]:'';
				
				$pmd_tmp_arr['payment_method'] = (is_array($pm_meta) && isset($pm_meta['_payment_method'][0]))?$pm_meta['_payment_method'][0]:'';
				$pmd_tmp_arr['payment_method_title'] = (is_array($pm_meta) && isset($pm_meta['_payment_method_title'][0]))?$pm_meta['_payment_method_title'][0]:'';
				
				$pmd_tmp_arr['billing_company'] = (is_array($pm_meta) && isset($pm_meta['_billing_company'][0]))?$pm_meta['_billing_company'][0]:'';
				
				$pmd_tmp_arr['stripe_txn_fee'] = (is_array($pm_meta) && isset($pm_meta['Stripe Fee'][0]))?$pm_meta['Stripe Fee'][0]:'';
				if(empty($pmd_tmp_arr['stripe_txn_fee'])){
					$pmd_tmp_arr['stripe_txn_fee'] = (is_array($pm_meta) && isset($pm_meta['_stripe_fee'][0]))?$pm_meta['_stripe_fee'][0]:'';
				}
				
				$pmd_tmp_arr['paypal_txn_fee'] = (is_array($pm_meta) && isset($pm_meta['PayPal Transaction Fee'][0]))?$pm_meta['PayPal Transaction Fee'][0]:'';
				if(empty($pmd_tmp_arr['paypal_txn_fee'])){
					$pmd_tmp_arr['paypal_txn_fee'] = (is_array($pm_meta) && isset($pm_meta['_paypal_transaction_fee'][0]))?$pm_meta['_paypal_transaction_fee'][0]:'';
				}
				if(empty($pmd_tmp_arr['paypal_txn_fee'])){
					$pmd_tmp_arr['paypal_txn_fee'] = (is_array($pm_meta) && isset($pm_meta['_paypal_fee'][0]))?$pm_meta['_paypal_fee'][0]:'';
				}
				
				$pmd_tmp_arr['order_number_formatted'] = (is_array($pm_meta) && isset($pm_meta['_order_number_formatted'][0]))?$pm_meta['_order_number_formatted'][0]:'';
				
				$pmd_tmp_arr['_alg_wc_custom_order_number'] = (is_array($pm_meta) && isset($pm_meta['_alg_wc_custom_order_number'][0]))?$pm_meta['_alg_wc_custom_order_number'][0]:'';
				
				/**/
				if(!empty($this->get_option('mw_wc_qbo_sync_compt_p_wconmkn'))){
					$wconmkn_key = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
					$pmd_tmp_arr[$wconmkn_key] = (is_array($pm_meta) && isset($pm_meta[$wconmkn_key][0]))?$pm_meta[$wconmkn_key][0]:'';
				}
				
				$qbo_payment_id = '';
				
				$pm_id_map_data = $this->get_row($wpdb->prepare("SELECT `qbo_payment_id` FROM {$wpdb->prefix}mw_wc_qbo_sync_payment_id_map WHERE `wc_payment_id` = %d AND `is_wc_order` = 0 ",$payment_id));
				
				if(is_array($pm_id_map_data) && isset($pm_id_map_data['qbo_payment_id'])){
					$qbo_payment_id = $pm_id_map_data['qbo_payment_id'];
				}
				
				$pmd_tmp_arr['qbo_payment_id'] = $qbo_payment_id;
				
				$r_data[] = $pmd_tmp_arr;
			}
		}
		
		unset($q_data);
		//$this->_p($r_data);
		return $r_data;
	}
	
	/**
	 * HPOS compatible version of get_wc_payment_list
	 */
	public function get_wc_payment_list_hpos($search_txt='',$limit='',$date_from='',$date_to=''){
		// HPOS compatible version using correct HPOS schema
		global $wpdb;
		
		// Use HPOS tables
		$ext_whr = '';
		$ext_join = '';
		
		$onc_mf = $this->get_woo_ord_number_key_field();
		
		if($this->is_pl_res_tml()){
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND o.date_created_gmt BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		// Pre-build all necessary joins using correct HPOS schema
		$ext_join .= "
			LEFT JOIN ".$wpdb->prefix."wc_order_addresses addr_bill 
			ON ( addr_bill.order_id = o.id AND addr_bill.address_type = 'billing' )
			LEFT JOIN ".$wpdb->prefix."wc_order_operational_data op_data 
			ON ( op_data.order_id = o.id )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_order_number_formatted 
			ON ( om_order_number_formatted.order_id = o.id AND om_order_number_formatted.meta_key = '_order_number_formatted' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_alg_custom_number 
			ON ( om_alg_custom_number.order_id = o.id AND om_alg_custom_number.meta_key = '_alg_wc_custom_order_number' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_stripe_fee 
			ON ( om_stripe_fee.order_id = o.id AND om_stripe_fee.meta_key = 'Stripe Fee' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_stripe_fee2 
			ON ( om_stripe_fee2.order_id = o.id AND om_stripe_fee2.meta_key = '_stripe_fee' )
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_paypal_fee 
			ON ( om_paypal_fee.order_id = o.id AND om_paypal_fee.meta_key = 'PayPal Transaction Fee' )
		";
		
		// Add custom order number field join if exists
		if(!empty($onc_mf)){
			$ext_join .="
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_custom_number
			ON ( om_custom_number.order_id = o.id AND om_custom_number.meta_key = '{$onc_mf}' )
			";
		}
		
		// Add wconmkn key join if configured
		$wconmkn_key = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
		if(!empty($wconmkn_key)){
			$ext_join .="
			LEFT JOIN ".$wpdb->prefix."wc_orders_meta om_wconmkn
			ON ( om_wconmkn.order_id = o.id AND om_wconmkn.meta_key = '{$wconmkn_key}' )
			";
		}
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			if(!empty($onc_mf)){
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE '%%%s%%' OR addr_bill.last_name LIKE '%%%s%%' OR addr_bill.company LIKE '%%%s%%' OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE '%%%s%%'  OR o.id = %s OR om_custom_number.meta_value = %s OR o.transaction_id = %s ) ",$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			}else{
				$ext_whr .=$wpdb->prepare(" AND ( addr_bill.first_name LIKE '%%%s%%' OR addr_bill.last_name LIKE '%%%s%%' OR addr_bill.company LIKE '%%%s%%' OR CONCAT(addr_bill.first_name,' ', addr_bill.last_name) LIKE '%%%s%%' OR o.id = %s OR o.transaction_id = %s ) ",$search_txt,$search_txt,$search_txt,$search_txt,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQueryWithPlaceholder
			}
		}
		
		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$ext_whr .=" AND op_data.date_paid_gmt>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$ext_whr .=" AND op_data.date_paid_gmt<='".$date_to." 23:59:59'";
		}
		
		// Single optimized query using correct HPOS schema
		// transaction_id is directly in wc_orders table
		// date_paid_gmt and order_key are in wc_order_operational_data table
		$sql = "
		SELECT DISTINCT
			o.id as ID, 
			o.status as post_status, 
			o.date_created_gmt as post_date,
			o.customer_id,
			o.total_amount as order_total,
			o.currency as order_currency,
			o.payment_method,
			o.payment_method_title,
			o.transaction_id,
			addr_bill.first_name as billing_first_name,
			addr_bill.last_name as billing_last_name,
			addr_bill.company as billing_company,
			op_data.order_key,
			op_data.date_paid_gmt as paid_date,
			om_order_number_formatted.meta_value as order_number_formatted,
			om_alg_custom_number.meta_value as _alg_wc_custom_order_number,
			om_stripe_fee.meta_value as stripe_fee,
			om_stripe_fee2.meta_value as stripe_fee2,
			om_paypal_fee.meta_value as paypal_fee" .
			(!empty($onc_mf) ? ", om_custom_number.meta_value as custom_order_number" : "") .
			(!empty($wconmkn_key) ? ", om_wconmkn.meta_value as wconmkn_value" : "") . "
		FROM
		{$wpdb->prefix}wc_orders as o
		{$ext_join}
		WHERE
		o.type = 'shop_order'
		AND o.transaction_id IS NOT NULL
		AND o.transaction_id != ''		
		AND o.payment_method IS NOT NULL
		AND o.payment_method != ''
		{$ext_whr}
		";
		
		$orderby = 'o.date_created_gmt DESC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}
		
		$r_data = array();
		$q_data =  $this->get_data($sql);

		//var_dump($q_data);die();
		
		if(is_array($q_data) && !empty($q_data)){
			// --- Batch lookups to eliminate N+1 queries ---

			// 1. Batch-fetch qbo_payment_id for all order IDs at once
			$all_order_ids        = array_column($q_data, 'ID');
			$id_placeholders      = implode(',', array_fill(0, count($all_order_ids), '%d'));
			$payment_map_tbl      = esc_sql( $wpdb->prefix . 'mw_wc_qbo_sync_payment_id_map' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built programmatically from array_fill
			$map_rows_by_order = $wpdb->get_results(
				$wpdb->prepare( "SELECT `wc_payment_id`, `qbo_payment_id` FROM `{$payment_map_tbl}` WHERE `wc_payment_id` IN ($id_placeholders) AND `is_wc_order` = 0", ...$all_order_ids ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation run through esc_sql, not user input; values go through prepare()
				ARRAY_A
			);
			$payment_map_by_order_id = array();
			foreach((array)$map_rows_by_order as $mr){ $payment_map_by_order_id[(int)$mr['wc_payment_id']] = $mr['qbo_payment_id']; }

			// 2. Batch-fetch postmeta meta_id for all transaction IDs (for legacy payment map fallback)
			$all_txn_ids = array_filter(array_column($q_data, 'transaction_id'));
			$txn_meta_id_lookup       = array(); // transaction_id => meta_id
			$payment_map_by_meta_id   = array(); // meta_id       => qbo_payment_id
			if(!empty($all_txn_ids)){
				$txn_placeholders = implode(',', array_fill(0, count($all_txn_ids), '%s'));
				$postmeta_tbl     = esc_sql( $wpdb->postmeta );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built programmatically from array_fill
				$meta_rows = $wpdb->get_results(
					$wpdb->prepare("SELECT meta_id, meta_value FROM `{$postmeta_tbl}` WHERE meta_key = '_transaction_id' AND meta_value IN ($txn_placeholders)", ...$all_txn_ids), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name comes from $wpdb->postmeta, not user input; values go through prepare()
					ARRAY_A
				);
				foreach((array)$meta_rows as $mr){ $txn_meta_id_lookup[$mr['meta_value']] = (int)$mr['meta_id']; }

				// 3. Batch-fetch qbo_payment_id for all meta_ids
				$all_meta_ids = array_values($txn_meta_id_lookup);
				if(!empty($all_meta_ids)){
					$meta_id_placeholders = implode(',', array_fill(0, count($all_meta_ids), '%d'));
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built programmatically from array_fill
					$map_rows_by_meta = $wpdb->get_results(
						$wpdb->prepare("SELECT `wc_payment_id`, `qbo_payment_id` FROM `{$payment_map_tbl}` WHERE `wc_payment_id` IN ($meta_id_placeholders) AND `is_wc_order` = 0", ...$all_meta_ids), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is a $wpdb->prefix concatenation run through esc_sql, not user input; values go through prepare()
						ARRAY_A
					);
					foreach((array)$map_rows_by_meta as $mr){ $payment_map_by_meta_id[(int)$mr['wc_payment_id']] = $mr['qbo_payment_id']; }
				}
			}
			// --- End batch lookups ---

			foreach($q_data as $rd){
				$pmd_tmp_arr = array();
				$pmd_tmp_arr['order_id'] = $rd['ID'];
				$pmd_tmp_arr['order_status'] = $rd['post_status'];
				$pmd_tmp_arr['order_date'] = $rd['post_date'];

				// For HPOS, use order ID directly as payment_id
				// Also get the meta_id from postmeta table for transaction_id for compatibility
				$transaction_id = $rd['transaction_id'] ?? '';

				$pmd_tmp_arr['payment_id'] = $rd['ID'];

				$pmd_tmp_arr['billing_first_name'] = $rd['billing_first_name'] ?? '';
				$pmd_tmp_arr['billing_last_name'] = $rd['billing_last_name'] ?? '';
				$pmd_tmp_arr['billing_company'] = $rd['billing_company'] ?? '';

				$pmd_tmp_arr['order_total'] = $rd['order_total'] ? number_format((float)$rd['order_total'], 2, '.', '') : '';
				$pmd_tmp_arr['order_key'] = $rd['order_key'] ?? '';
				$pmd_tmp_arr['customer_user'] = $rd['customer_id'] ?? '';
				$pmd_tmp_arr['order_currency'] = $rd['order_currency'] ?? '';

				$pmd_tmp_arr['transaction_id'] = $transaction_id;
				$pmd_tmp_arr['paid_date'] = $rd['paid_date'] ?? '';

				$pmd_tmp_arr['payment_method'] = $rd['payment_method'] ?? '';
				$pmd_tmp_arr['payment_method_title'] = $rd['payment_method_title'] ?? '';

				$pmd_tmp_arr['stripe_txn_fee'] = $rd['stripe_fee'] ?? '';
				if(empty($pmd_tmp_arr['stripe_txn_fee'])){
					$pmd_tmp_arr['stripe_txn_fee'] = $rd['stripe_fee2'] ?? '';
				}

				$pmd_tmp_arr['paypal_txn_fee'] = $rd['paypal_fee'] ?? '';

				$pmd_tmp_arr['order_number_formatted'] = $rd['order_number_formatted'] ?? '';
				$pmd_tmp_arr['_alg_wc_custom_order_number'] = $rd['_alg_wc_custom_order_number'] ?? '';

				// Handle custom order number field
				if(!empty($onc_mf) && isset($rd['custom_order_number'])){
					$pmd_tmp_arr[$onc_mf] = $rd['custom_order_number'] ?? '';
				}

				// Handle wconmkn field
				if(!empty($wconmkn_key) && isset($rd['wconmkn_value'])){
					$pmd_tmp_arr[$wconmkn_key] = $rd['wconmkn_value'] ?? '';
				}

				// Resolve qbo_payment_id from batch-fetched maps (no per-row DB queries)
				// payment_id always stays as order_id in HPOS mode so mw_qbo_wc_order_payment()
				// can call wc_get_order() with the correct ID.
				$qbo_payment_id = '';
				$order_id_int = (int)$rd['ID'];
				if(isset($payment_map_by_order_id[$order_id_int])){
					$qbo_payment_id = $payment_map_by_order_id[$order_id_int];
				} elseif(!empty($transaction_id) && isset($txn_meta_id_lookup[$transaction_id])){
					$meta_id = $txn_meta_id_lookup[$transaction_id];
					// Do NOT override payment_id with meta_id -- keep it as order_id for HPOS push compatibility.
					// Only use meta_id locally to resolve legacy qbo_payment_id from the map table.
					if(isset($payment_map_by_meta_id[$meta_id])){
						$qbo_payment_id = $payment_map_by_meta_id[$meta_id];
					}
				}

				$pmd_tmp_arr['qbo_payment_id'] = $qbo_payment_id;

				$r_data[] = $pmd_tmp_arr;
			}
		}
		
		unset($q_data);
		return $r_data;
	}
	
	/**/
	public function count_refund_list($search_txt='',$date_from='',$date_to='',$status=''){
		global $wpdb;

		// Same filters as get_refund_list()'s HPOS branch, so the count matches the rows listed.
		// Without it the Push > Refunds total was always 0 under HPOS with compatibility sync off.
		if ( $this->is_hpos_enabled() ) {
			$orders_table = esc_sql( $wpdb->prefix . 'wc_orders' );
			$where        = array( 'o.type = %s', 'o.parent_order_id > 0' );
			$args         = array( 'shop_order_refund' );

			if ( $this->is_pl_res_tml() ) {
				$wp_date_time_c  = $this->now();
				$last_30_days_dt = date( 'Y-m-d H:i:s', strtotime( '-' . $this->get_hd_ldys_lmt() . ' days', strtotime( $wp_date_time_c ) ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- same window as get_refund_list().
				$where[]         = 'o.date_created_gmt BETWEEN %s AND %s';
				$args[]          = $last_30_days_dt;
				$args[]          = $wp_date_time_c;
			}

			$search_txt = $this->sanitize( $search_txt );
			if ( '' !== $search_txt ) {
				$where[] = '( o.id = %d OR o.parent_order_id = %d )';
				$args[]  = $search_txt;
				$args[]  = $search_txt;
			}

			$status = $this->sanitize( $status );
			if ( '' !== $status ) {
				$where[] = 'o.status = %s';
				$args[]  = $status;
			}

			$date_from = $this->sanitize( $date_from );
			if ( '' !== $date_from ) {
				$where[] = 'o.date_created_gmt >= %s';
				$args[]  = $date_from . ' 00:00:00';
			}

			$date_to = $this->sanitize( $date_to );
			if ( '' !== $date_to ) {
				$where[] = 'o.date_created_gmt <= %s';
				$args[]  = $date_to . ' 23:59:59';
			}

			// Table name escaped with esc_sql() above; every value is bound below.
			$sql = "SELECT COUNT(DISTINCT o.id) FROM `{$orders_table}` o WHERE " . implode( ' AND ', $where );
			$sql = $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; table name escaped above.
			return $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- prepared above.
		}

		$ext_whr = '';
		if($this->is_pl_res_tml()){
			//$ext_whr = " AND p.post_date BETWEEN NOW() - INTERVAL 30 DAY AND NOW() ";
			
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND p.post_date BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		global $wpdb;
		$sql = "
		SELECT COUNT(DISTINCT(p.ID))
		FROM
		{$wpdb->prefix}posts as p
		
		WHERE
		p.post_type = 'shop_order_refund'
		{$ext_whr}
		";
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$sql .=" AND ( p.ID = %d OR p.post_parent = %d ) ";
		}
		
		//
		$status = $this->sanitize($status);
		if($status!=''){
			$sql .=$wpdb->prepare(" AND p.post_status = %s",$status);
		}

		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$sql .=" AND p.post_date>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$sql .=" AND p.post_date<='".$date_to." 23:59:59'";
		}

		//$sql .='GROUP BY p.ID';

		if($search_txt!=''){
			$sql = $wpdb->prepare($sql,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		//echo $sql;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above when search text is provided
		return $wpdb->get_var($sql);
		
	}
	
	public function get_refund_list($search_txt='',$limit='',$date_from='',$date_to='',$status=''){
		global $wpdb;

		// Check if HPOS is enabled
		if($this->is_hpos_enabled()){
			// Use HPOS tables
			$ext_whr = '';
			if($this->is_pl_res_tml()){
				$wp_date_time_c = $this->now();
				$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
				$ext_whr = " AND o.date_created_gmt BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
			}
			
			$sql = "
			SELECT DISTINCT(o.id) as ID, o.status as post_status, o.date_created_gmt as refund_date, o.parent_order_id as order_id
			FROM
			{$wpdb->prefix}wc_orders as o
			WHERE
			o.type = 'shop_order_refund'
			AND o.parent_order_id > 0
			{$ext_whr}
			";
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$sql .=" AND ( o.id = %d OR o.parent_order_id = %d ) ";
			}
			
			$status = $this->sanitize($status);
			if($status!=''){
				$sql .=$wpdb->prepare(" AND o.status = %s",$status);
			}

			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$sql .=" AND o.date_created_gmt>='".$date_from." 00:00:00'";
			}

			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$sql .=" AND o.date_created_gmt<='".$date_to." 23:59:59'";
			}
			
			$orderby = 'o.date_created_gmt DESC';
			$sql .= ' ORDER BY  '.$orderby;

			if($limit!=''){
				$sql .= ' LIMIT  '.$limit;
			}

			if($search_txt!=''){
				$sql = $wpdb->prepare($sql,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			
			return $this->get_data($sql);
			
		}

		// Use traditional wp_posts table (fallback for non-HPOS or when HPOS tables don't exist)

		$ext_whr = '';
		if($this->is_pl_res_tml()){
			//$ext_whr = " AND p.post_date BETWEEN NOW() - INTERVAL 30 DAY AND NOW() ";
			
			$wp_date_time_c = $this->now();
			$last_30_days_dt = date('Y-m-d H:i:s', strtotime('-'.$this->get_hd_ldys_lmt().' days', strtotime($wp_date_time_c)));
			$ext_whr = " AND p.post_date BETWEEN '{$last_30_days_dt}' AND '{$wp_date_time_c}' ";
		}
		
		$sql = "
		SELECT DISTINCT(p.ID), p.post_status, p.post_date as refund_date,p.post_parent as order_id
		FROM
		{$wpdb->prefix}posts as p
		
		WHERE
		p.post_type = 'shop_order_refund'
		AND p.post_parent > 0
		{$ext_whr}
		";
		
		$search_txt = $this->sanitize($search_txt);
		if($search_txt!=''){
			$sql .=" AND ( p.ID = %d OR p.post_parent = %d ) ";
		}
		
		//
		$status = $this->sanitize($status);
		if($status!=''){
			$sql .=$wpdb->prepare(" AND p.post_status = %s",$status);
		}

		$date_from = $this->sanitize($date_from);
		if($date_from!=''){
			$sql .=" AND p.post_date>='".$date_from." 00:00:00'";
		}

		$date_to = $this->sanitize($date_to);
		if($date_to!=''){
			$sql .=" AND p.post_date<='".$date_to." 23:59:59'";
		}

		//$sql .='GROUP BY p.ID';
		
		$orderby = 'p.post_date DESC';
		$sql .= ' ORDER BY  '.$orderby;

		if($limit!=''){
			$sql .= ' LIMIT  '.$limit;
		}

		if($search_txt!=''){
			$sql = $wpdb->prepare($sql,$search_txt,$search_txt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		//echo $sql;
		return $this->get_data($sql);
		
	}
	
	/*Manage Invoice*/
	public function count_qbo_invoice_list($search_txt='',$date_from='',$date_to='',$qb_customer_id=0){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			if($qb_customer_id < 1){return 0;}
			
			$Context = $this->Context;
			$realm = $this->realm;
			$InvoiceService = new QuickBooks_IPP_Service_Invoice();

			$whr = '';
			if($qb_customer_id > 0){
				$whr.=" AND CustomerRef =  '$qb_customer_id' ";
			}
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND DocNumber LIKE '%$search_txt%' ";
			}			
			
			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				$whr .=" AND MetaData.CreateTime >='".$date_from."'";
			}
			
			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				$whr .=" AND MetaData.CreateTime <='".$date_to."'";
			}
			
			$sql = "SELECT COUNT(*)  FROM Invoice WHERE Id > '0' $whr ";
			//echo $sql;			
			$totalCount = $InvoiceService->query($Context, $realm, $sql);			
			return $totalCount;
		}
		return 0;
	}
	
	public function get_qbo_invoice_list($search_txt='',$limit='',$date_from='',$date_to='',$qb_customer_id=0){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			if($qb_customer_id < 1){return array();}
			
			$Context = $this->Context;
			$realm = $this->realm;

			$InvoiceService = new QuickBooks_IPP_Service_Invoice();

			$whr = '';
			if($qb_customer_id > 0){
				$whr.=" AND CustomerRef = '$qb_customer_id' ";
			}
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND DocNumber LIKE '%$search_txt%' ";
				//OR Not Supported
			}

			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				$whr .=" AND MetaData.CreateTime >='".$date_from."'";				
			}

			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				$whr .=" AND MetaData.CreateTime <='".$date_to."'";				
			}
			
			$sql = "SELECT * FROM Invoice WHERE Id > '0' $whr ORDER BY TxnDate DESC $limit ";
			//echo $sql;
			
			$items = $InvoiceService->query($Context, $realm, $sql);			
			return $items;
		}		
	}
	
	public function count_qbo_salesreceipt_list($search_txt='',$date_from='',$date_to='',$qb_customer_id=0){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			if($qb_customer_id < 1){return 0;}
			
			$Context = $this->Context;
			$realm = $this->realm;
			$SalesReceiptService = new QuickBooks_IPP_Service_SalesReceipt();

			$whr = '';
			if($qb_customer_id > 0){
				$whr.=" AND CustomerRef =  '$qb_customer_id' ";
			}
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND DocNumber LIKE '%$search_txt%' ";
			}			
			
			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				$whr .=" AND MetaData.CreateTime >='".$date_from."'";
			}
			
			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				$whr .=" AND MetaData.CreateTime <='".$date_to."'";
			}
			
			$sql = "SELECT COUNT(*)  FROM SalesReceipt WHERE Id > '0' $whr ";
			//echo $sql;			
			$totalCount = $SalesReceiptService->query($Context, $realm, $sql);			
			return $totalCount;
		}
		return 0;
	}
	
	public function get_qbo_salesreceipt_list($search_txt='',$limit='',$date_from='',$date_to='',$qb_customer_id=0){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			if($qb_customer_id < 1){return array();}
			
			$Context = $this->Context;
			$realm = $this->realm;

			$SalesReceiptService = new QuickBooks_IPP_Service_SalesReceipt();

			$whr = '';
			if($qb_customer_id > 0){
				$whr.=" AND CustomerRef = '$qb_customer_id' ";
			}
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND DocNumber LIKE '%$search_txt%' ";
				//OR Not Supported
			}

			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				$whr .=" AND MetaData.CreateTime >='".$date_from."'";				
			}

			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				$whr .=" AND MetaData.CreateTime <='".$date_to."'";				
			}
			
			$sql = "SELECT * FROM SalesReceipt WHERE Id > '0' $whr ORDER BY TxnDate DESC $limit ";
			//echo $sql;
			
			$items = $SalesReceiptService->query($Context, $realm, $sql);			
			return $items;
		}		
	}
	
	public function count_qbo_creditmemo_list($search_txt='',$date_from='',$date_to='',$qb_customer_id=0){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			if($qb_customer_id < 1){return 0;}
			
			$Context = $this->Context;
			$realm = $this->realm;
			$CreditMemoService = new QuickBooks_IPP_Service_CreditMemo();

			$whr = '';
			if($qb_customer_id > 0){
				$whr.=" AND CustomerRef =  '$qb_customer_id' ";
			}
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND DocNumber LIKE '%$search_txt%' ";
			}			
			
			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				$whr .=" AND MetaData.CreateTime >='".$date_from."'";
			}
			
			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				$whr .=" AND MetaData.CreateTime <='".$date_to."'";
			}
			
			$sql = "SELECT COUNT(*)  FROM CreditMemo WHERE Id > '0' $whr ";
			//echo $sql;			
			$totalCount = $CreditMemoService->query($Context, $realm, $sql);			
			return $totalCount;
		}
		return 0;
	}
	
	public function get_qbo_creditmemo_list($search_txt='',$limit='',$date_from='',$date_to='',$qb_customer_id=0){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			if($qb_customer_id < 1){return array();}
			
			$Context = $this->Context;
			$realm = $this->realm;

			$CreditMemoService = new QuickBooks_IPP_Service_CreditMemo();

			$whr = '';
			if($qb_customer_id > 0){
				$whr.=" AND CustomerRef = '$qb_customer_id' ";
			}
			
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND DocNumber LIKE '%$search_txt%' ";
				//OR Not Supported
			}

			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				$whr .=" AND MetaData.CreateTime >='".$date_from."'";				
			}

			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				$whr .=" AND MetaData.CreateTime <='".$date_to."'";				
			}
			
			$sql = "SELECT * FROM CreditMemo WHERE Id > '0' $whr ORDER BY TxnDate DESC $limit ";
			//echo $sql;
			
			$items = $CreditMemoService->query($Context, $realm, $sql);			
			return $items;
		}		
	}
	
	public function get_customer_ref_from_invoice($qbo_inv_id, $type=''){
		if(!$this->is_connected()){
			return 0;
		}
		$qbo_inv_id = (int) $qbo_inv_id;
		$Context = $this->Context;
		$realm = $this->realm;
		if($type == 'SalesReceipt'){
			$Service = new QuickBooks_IPP_Service_SalesReceipt();
			$items = $Service->query($Context, $realm, "SELECT CustomerRef FROM SalesReceipt WHERE Id = '" . esc_sql($qbo_inv_id) . "' ");
		}elseif($type == 'CreditMemo'){
			$Service = new QuickBooks_IPP_Service_CreditMemo();
			$items = $Service->query($Context, $realm, "SELECT CustomerRef FROM CreditMemo WHERE Id = '" . esc_sql($qbo_inv_id) . "' ");
		}else{
			$Service = new QuickBooks_IPP_Service_Invoice();
			$items = $Service->query($Context, $realm, "SELECT CustomerRef FROM Invoice WHERE Id = '" . esc_sql($qbo_inv_id) . "' ");
		}
		if($items && is_array($items) && !empty($items)){
			return (int) $this->qbo_clear_braces($items[0]->getCustomerRef());
		}
		return 0;
	}

	public function get_qb_customer_invoice_pdf($qb_customer_id,$qbo_inv_id,$type=''){
		if($this->is_connected() && !$this->is_plg_lc_p_l()){
			$qb_customer_id = (int) $qb_customer_id;
			$qbo_inv_id = (int) $qbo_inv_id;

			if($qb_customer_id > 0 && $qbo_inv_id > 0){
				$Context = $this->Context;
				$realm = $this->realm;

				# The CustomerRef restriction below is the ownership check on the customer-account
				# path, and it used to be dropped whenever a 'pdf_referer' session flag was set.
				# That flag was set from $_SERVER['HTTP_REFERER'] - a client-supplied header - so a
				# logged-in customer could spoof it once, have it persist for the whole session, and
				# then read every invoice, sales receipt and credit memo in the company file by id.
				# The restriction is now unconditional. The admin path is unaffected: it passes the
				# CustomerRef read off the requested document, so the clause matches by construction.
				# Refs #419

				if($type == 'SalesReceipt'){
					$SalesReceiptService = new QuickBooks_IPP_Service_SalesReceipt();
					$sql = "SELECT * FROM SalesReceipt WHERE Id = '" . esc_sql($qbo_inv_id) . "' AND CustomerRef = '" . esc_sql($qb_customer_id) . "' ";

					$items = $SalesReceiptService->query($Context, $realm, $sql);
				}elseif($type == 'CreditMemo'){
					$CreditMemoService = new QuickBooks_IPP_Service_CreditMemo();
					$sql = "SELECT * FROM CreditMemo WHERE Id = '" . esc_sql($qbo_inv_id) . "' AND CustomerRef = '" . esc_sql($qb_customer_id) . "' ";

					$items = $CreditMemoService->query($Context, $realm, $sql);
				}else{
					$InvoiceService = new QuickBooks_IPP_Service_Invoice();
					$sql = "SELECT * FROM Invoice WHERE Id = '" . esc_sql($qbo_inv_id) . "' AND CustomerRef = '" . esc_sql($qb_customer_id) . "' ";

					$items = $InvoiceService->query($Context, $realm, $sql);
				}


				if($items && is_array($items) && !empty($items)){
					if($type == 'SalesReceipt'){
						$inv_file_name = 'quickbooks_salesreceipt_'.$qbo_inv_id.'.pdf';
					}elseif($type == 'CreditMemo'){
						$inv_file_name = 'quickbooks_creditmemo_'.$qbo_inv_id.'.pdf';
					}else{
						$inv_file_name = 'quickbooks_invoice_'.$qbo_inv_id.'.pdf';
					}

					/*
					header("Content-type: application/x-pdf");
					header("Content-Disposition: attachment; filename=$inv_file_name");
					*/

					header('Content-type: application/pdf');
					header("Content-Disposition: inline; filename=$inv_file_name");
					header('Content-Transfer-Encoding: binary');
					header('Accept-Ranges: bytes');

					if($type == 'SalesReceipt'){
						print $SalesReceiptService->pdf($Context, $realm, $qbo_inv_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}elseif($type == 'CreditMemo'){
						print $CreditMemoService->pdf($Context, $realm, $qbo_inv_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}else{
						print $InvoiceService->pdf($Context, $realm, $qbo_inv_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}

					exit(0);
				}else{
					$doc_type = !empty($type) ? $type : 'Invoice';
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
					error_log("MyWorks PDF Error: {$doc_type} ID {$qbo_inv_id} not found in QuickBooks or no access for Customer ID {$qb_customer_id}");
					echo esc_html( "Error: {$doc_type} not found in QuickBooks or you don't have permission to view it." );
				}
			}else{
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
				error_log('MyWorks PDF Error: Invalid IDs - QB Customer ID: ' . $qb_customer_id . ', Invoice ID: ' . $qbo_inv_id);
				echo 'Error: Invalid customer or invoice ID.';
			}
		}else{
			if(!$this->is_connected()){
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
				error_log('MyWorks PDF Error: Not connected to QuickBooks');
				echo 'Error: Not connected to QuickBooks. Please check your connection settings.';
			}elseif($this->is_plg_lc_p_l()){
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- Legitimate error logging
				error_log('MyWorks PDF Error: Plugin license issue');
				echo 'Error: Plugin license issue. Please contact support.';
			}
		}
	}
	
	//Pull QuickBooks Inventory
	public function count_qbo_inventory_list($search_txt='',$date_from='',$date_to='',$show_all_product=false,$lut_df=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			$ItemService = new QuickBooks_IPP_Service_Term();

			$whr = '';
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND Name LIKE '%$search_txt%' ";
			}

			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				if($lut_df){
					$whr .=" AND MetaData.LastUpdatedTime >='".$date_from."'";
				}else{
					$whr .=" AND MetaData.CreateTime >='".$date_from."'";
				}
			}
			
			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				if($lut_df){
					$whr .=" AND MetaData.LastUpdatedTime <='".$date_to."'";
				}else{
					$whr .=" AND MetaData.CreateTime <='".$date_to."'";
				}
			}

			$type_whr = '';
			if(!$show_all_product){
				$type_whr.=" AND Type = 'Inventory' ";
			}else{
				if((string) $show_all_product=='category'){
					$type_whr.=" AND Type = 'Category' ";
				}else{
					$type_whr.=" AND Type IN ('Inventory','Service','NonInventory','Group') ";
				}
			}

			$sql = "SELECT COUNT(*)  FROM Item WHERE Id > '0' $type_whr $whr ";
			//echo $sql;
			$totalCount = $ItemService->query($Context, $realm, $sql);
			return $totalCount;
		}
	}

	public function get_qbo_inventory_list($search_txt='',$limit='',$date_from='',$date_to='',$show_all_product=false,$lut_df=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();

			$whr = '';
			$search_txt = $this->sanitize($search_txt);
			if($search_txt!=''){
				$whr.=" AND Name LIKE '%$search_txt%' ";
				//OR Not Supported
			}

			$date_from = $this->sanitize($date_from);
			if($date_from!=''){
				$date_from = date('c',strtotime($date_from.' 00:00:00'));
				if($lut_df){
					$whr .=" AND MetaData.LastUpdatedTime >='".$date_from."'";
				}else{
					$whr .=" AND MetaData.CreateTime >='".$date_from."'";
				}				
			}

			$date_to = $this->sanitize($date_to);
			if($date_to!=''){
				$date_to = date('c',strtotime($date_to.' 23:59:59'));
				if($lut_df){
					$whr .=" AND MetaData.LastUpdatedTime <='".$date_to."'";
				}else{
					$whr .=" AND MetaData.CreateTime <='".$date_to."'";
				}				
			}

			$type_whr = '';
			if(!$show_all_product){
				$type_whr.=" AND Type = 'Inventory' ";
			}else{
				if((string) $show_all_product == 'category'){
					$type_whr.=" AND Type = 'Category' ";
				}else{
					$type_whr.=" AND Type IN ('Inventory','Service','NonInventory','Group') ";
				}
			}

			$sql = "SELECT * FROM Item WHERE Id > '0' $type_whr $whr ORDER BY Id DESC $limit ";
			//echo $sql;

			$items = $ItemService->query($Context, $realm, $sql);
			return $items;
		}
	}

	public function wc_get_payment_details_by_txn_id($transaction_id='',$order_id=0){
		$order_id = (int) $order_id;
		$payment_row = array();
		$transaction_id = $this->sanitize($transaction_id);
		
		// HPOS compatible version
		if(function_exists('wc_get_orders') && $this->is_hpos_enabled()){
			if(empty($order_id)) {
				global $wpdb;
				$table_name = $wpdb->prefix . 'wc_orders';

				$order_id = $wpdb->get_var($wpdb->prepare("SELECT id FROM " . esc_sql($table_name) . " WHERE transaction_id = %s LIMIT 1", $transaction_id));
			}

			if (!empty($order_id)) {
				$order = wc_get_order($order_id);
				
				// Get transaction fee using comprehensive detection across all payment gateways
				$stripe_fee = '';
				$paypal_fee = '';
				$payment_method = $order->get_payment_method();
				$_txn_fee_data = $this->get_order_txn_fee_data_by_id($order->get_id());
				if(!empty($_txn_fee_data['t_f_amnt'])){
					$stripe_fee = $_txn_fee_data['t_f_amnt']; // stored in stripe_fee slot; both slots are checked downstream
				}
				
				$payment_row = array(
					'order_id' => $order->get_id(),
					'order_status' => $order->get_status(),
					'order_date' => $order->get_date_created() ? $order->get_date_created()->format('Y-m-d H:i:s') : '',
					'billing_first_name' => $order->get_billing_first_name(),
					'billing_last_name' => $order->get_billing_last_name(),
					'order_total' => $order->get_total(),
					'order_key' => $order->get_order_key(),
					'customer_user' => $order->get_customer_id(),
					'order_currency' => $order->get_currency(),
					'payment_id' => $order->get_id(),
					'transaction_id' => $order->get_transaction_id(),
					'paid_date' => $order->get_date_paid() ? $order->get_date_paid()->format('Y-m-d H:i:s') : $order->get_meta('_paid_date'),
					'payment_method' => $payment_method,
					'payment_method_title' => $order->get_payment_method_title(),
					'stripe_txn_fee' => $stripe_fee,
					'paypal_txn_fee' => $paypal_fee
				);
				
				return $payment_row;
			}
		}
		
		// Fallback to legacy method
		global $wpdb;
		$whr = '';
		
		if($transaction_id!=''){
			$whr.=" AND pm8.meta_value='{$transaction_id}' ";
		}
		
		if($order_id){
			$whr.=$wpdb->prepare(" AND p.ID = %d ",$order_id);
		}
		
		$sql = "
		SELECT DISTINCT(p.ID) as order_id, p.post_status as order_status, p.post_date as order_date, pm1.meta_value as billing_first_name, pm2.meta_value as billing_last_name, pm3.meta_value as order_total, pm4.meta_value as order_key, pm5.meta_value as customer_user, pm6.meta_value as order_currency,
		pm8.meta_id as payment_id, pm8.meta_value as transaction_id, pm9.meta_value as paid_date, pm10.meta_value as payment_method, pm11.meta_value as payment_method_title, pm12.meta_value as stripe_txn_fee, pm13.meta_value as paypal_txn_fee
		FROM
		{$wpdb->prefix}posts as p
		LEFT JOIN ".$wpdb->postmeta." pm1
		ON ( pm1.post_id = p.ID AND pm1.meta_key =  '_billing_first_name' )
		LEFT JOIN ".$wpdb->postmeta." pm2
		ON ( pm2.post_id = p.ID AND pm2.meta_key =  '_billing_last_name' )
		LEFT JOIN ".$wpdb->postmeta." pm3
		ON ( pm3.post_id = p.ID AND pm3.meta_key =  '_order_total' )
		LEFT JOIN ".$wpdb->postmeta." pm4
		ON ( pm4.post_id = p.ID AND pm4.meta_key =  '_order_key' )
		LEFT JOIN ".$wpdb->postmeta." pm5
		ON ( pm5.post_id = p.ID AND pm5.meta_key =  '_customer_user' )
		LEFT JOIN ".$wpdb->postmeta." pm6
		ON ( pm6.post_id = p.ID AND pm6.meta_key =  '_order_currency' )
		LEFT JOIN ".$wpdb->postmeta." pm7
		ON ( pm7.post_id = p.ID AND pm7.meta_key =  '_billing_company' )
		INNER JOIN ".$wpdb->postmeta." pm8
		ON ( pm8.post_id = p.ID AND pm8.meta_key =  '_transaction_id' )
		INNER JOIN ".$wpdb->postmeta." pm9
		ON ( pm9.post_id = p.ID AND pm9.meta_key =  '_paid_date' )
		INNER JOIN ".$wpdb->postmeta." pm10
		ON ( pm10.post_id = p.ID AND pm10.meta_key =  '_payment_method' )
		LEFT JOIN ".$wpdb->postmeta." pm11
		ON ( pm11.post_id = p.ID AND pm11.meta_key =  '_payment_method_title' )
		
		LEFT JOIN ".$wpdb->postmeta." pm12
		ON ( pm12.post_id = p.ID AND (pm12.meta_key =  'Stripe Fee' OR pm12.meta_key =  '_stripe_fee') )

		LEFT JOIN ".$wpdb->postmeta." pm13
		ON ( pm13.post_id = p.ID AND pm13.meta_key =  'PayPal Transaction Fee' )

		WHERE
		p.post_type = 'shop_order'
		
		AND pm10.meta_value!=''
		AND pm8.meta_id > 0
		
		$whr
		";
		//AND pm9.meta_value!=''
		//AND pm8.meta_value!=''

		$payment_row = $this->get_row($sql);
		return $payment_row;
	}
	
	public function get_custom_post_list($post_type='post',$items_per_page=50,$search_txt='',$orderby='post_date',$order='desc',$post_status='publish',$meta_query=array()){

		$offset = $this->get_offset($this->get_page_var(),$items_per_page);

		$args = array(
			'posts_per_page'   => $items_per_page,
			'orderby'          => $orderby,
			'order'            => $order,
			'post_type'        => $post_type,
			'post_status'      => $post_status,
			'offset'          => $offset,
		);

		$search_txt = trim($search_txt);
		if($search_txt!=''){
			$args['s'] = $search_txt;
		}

		if(is_array($meta_query) && !empty($meta_query)){
			$args['meta_query'] = $meta_query;
		}

		$post_query_obj = new WP_Query( $args );
		$post_array = $post_query_obj->posts;

		$total_records = $post_query_obj->found_posts;
		wp_reset_postdata();
		//$this->_p($post_query_obj);
		$pagination_links = $this->get_paginate_links($total_records,$items_per_page);
		return array('post_array'=>$post_array, 'pagination_links'=>$pagination_links);
	}
	
	//
	/**
	 * Why the last quick refresh stopped part way, or '' when it completed. Refs #466
	 *
	 * @return string
	 */
	public function get_last_refresh_error(){
		return $this->last_refresh_error;
	}

	/**
	 * Whether the last save_all_* call gave up without reading its whole list. A read that
	 * succeeded and found nothing is NOT a failure. Refs #466
	 *
	 * @return bool
	 */
	public function list_read_failed(){
		return $this->last_list_read_failed;
	}

	/**
	 * Record a QuickBooks read that failed part way through a refresh, and leave a message the
	 * caller can show. The cached list and the mappings are left exactly as they were: a short
	 * list used to be written over them and every mapping missing from it deleted. Refs #466
	 *
	 * @param string $what     What was being read, in the words a merchant sees ('products').
	 * @param object $Service  The IPP service whose query returned false.
	 * @return bool            Always false, so a caller can return this directly.
	 */
	private function set_refresh_failure($what,$Service){
		$err_detail = '';
		if(is_object($Service) && method_exists($Service,'errorCode')){
			$err_detail = trim($Service->errorCode().' '.$Service->errorText());
		}
		if($err_detail==''){
			$err_detail = __('no error detail was returned','mw_wc_qbo_sync');
		}

		$this->last_refresh_error = sprintf(
			/* translators: 1: what was being read, such as products. 2: the QuickBooks error. */
			__('The QuickBooks %1$s list could not be read in full, so nothing was changed. Please try again. (%2$s)','mw_wc_qbo_sync'),
			$what,
			$err_detail
		);

		$this->save_log('Quick Refresh Failed',$this->last_refresh_error,'Refresh',0);

		return false;
	}

	/**
	 * Record a refresh whose QuickBooks read succeeded but whose rows the database refused, part or
	 * all. The cached list may now be short, so the mapping cleaners must not run against it: they
	 * delete every mapping whose item is missing. Refs #466
	 *
	 * @param string $what     What was being saved, in the words a merchant sees ('products').
	 * @param string $db_error The first error the database gave, captured when it happened.
	 * @return bool            Always false, so a caller can return this directly.
	 */
	private function set_refresh_save_failure($what,$db_error){
		if('' === $db_error){
			$db_error = __('no error detail was returned','mw_wc_qbo_sync');
		}else{
			// MySQL quotes the offending value ("Duplicate entry 'jane@example.com' for key ..."), and
			// this text reaches the log and the daily log email. Blank the value; the error type and
			// the column or key name are what diagnose it. Refs #466
			$db_error = preg_replace("/\b(entry|value:?)\s+'.*?'(?=\s+for\s)/i","$1 '…'",$db_error);
		}

		$this->last_refresh_error = sprintf(
			/* translators: 1: what was being saved, such as products. 2: the database error. */
			__('The QuickBooks %1$s list was read, but part of it could not be saved, so your mappings were left as they were. Please try again. (%2$s)','mw_wc_qbo_sync'),
			$what,
			$db_error
		);

		$this->save_log('Quick Refresh Failed',$this->last_refresh_error,'Refresh',0);

		return false;
	}

	public function quick_refresh_qbo_vendors(){
		if($this->is_connected()){
			global $wpdb;

			$Context = $this->Context;
			$realm = $this->realm;

			$VendorService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $VendorService->query($Context, $realm, "SELECT COUNT(*)  FROM Vendor");

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap the rebuild at a single page of 1000. Refs #466
			if($totalCount === false){
				return $this->set_refresh_failure('vendors',$VendorService);
			}

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// esc_sql() because the name is interpolated into the DELETE, TRUNCATE and INSERT
			// below; it is $wpdb->prefix plus a literal, so this is belt and braces. Refs #466
			$table = esc_sql( $wpdb->prefix . 'mw_wc_qbo_sync_qbo_vendors' );

			
			// Every page is read before the table is touched. This routine empties the table and
			// clear_vendor_invalid_mappings() then deletes every mapping whose row is missing
			// from it, so a page lost to a timeout used to take the mappings with it. Refs #466
			$qrv_val_rows = array();
			$qrv_columns = array();
			$qrv_insert_failed = false;
			$qrv_insert_error = '';
			$total_vendor_added = 0;
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$vendors = $VendorService->query($Context, $realm, "SELECT * FROM Vendor STARTPOSITION $startPos MaxResults $qboMaxLimit ");

				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// The old truthiness test treated the two the same. Refs #466
				if($vendors === false){
					return $this->set_refresh_failure('vendors',$VendorService);
				}

				if(!empty($vendors)){
					foreach($vendors as $Vendor){
						//$this->_p($Vendor);
						$vendor_id = $this->qbo_clear_braces($Vendor->getId());
						
						$save_data = array();

						$save_data['first'] = (string) $Vendor->getGivenName();
						$save_data['middle'] = (string) $Vendor->getMiddleName();
						$save_data['last'] = (string) $Vendor->getFamilyName();
						$save_data['company'] = (string) $Vendor->getCompanyName();
						$save_data['dname'] = (string) $Vendor->getDisplayName();
						
						$save_data['qbo_vendorid'] = $vendor_id;

						$email = ($Vendor->countPrimaryEmailAddr())?$Vendor->getPrimaryEmailAddr()->getAddress():'';
						
						$save_data['email'] = $email;
						$save_data['pocname'] = (string) $Vendor->getPrintOnCheckName();
						$save_data = array_map('trim', $save_data);
						//$save_data = array_map('addslashes', $save_data);
						$save_data = array_map(array($this, 'sanitize'), $save_data);
						
						//
						$save_data = array_map(array($this, 'htmlspecialchars_decode_c'), $save_data);
						$save_data = array_map(array($this, 'html_entity_decode_c'), $save_data);

						$qrv_val_rows[] = $wpdb->prepare("(%s,%s,%s,%s,%s,%d,%s,%s)",$save_data['first'],$save_data['middle'],$save_data['last'],$save_data['company'],$save_data['dname'],$save_data['qbo_vendorid'],$save_data['email'],$save_data['pocname']);
						if(empty($qrv_columns)){
							$qrv_columns = array_keys($save_data);
						}
						
						$total_vendor_added++;

					}
				}
			}

			// Safe to swap the contents in now: every page came back.
			//if not truncate permission
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name and condition for bulk delete
			$wpdb->query("DELETE FROM `".$table."` WHERE `id` > 0 ");
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name for bulk truncate
			$wpdb->query("TRUNCATE TABLE `".$table."` ");

			if(!empty($qrv_val_rows)){
				// Chunked so a large company cannot outgrow max_allowed_packet in one statement.
				foreach(array_chunk($qrv_val_rows,500) as $qrv_chunk){
					$qrv_insert_q = "INSERT INTO {$table} (".implode(", ", $qrv_columns).") VALUES ".implode(",", $qrv_chunk)." ";
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with sanitized QB data
					$insert_result = $wpdb->query($qrv_insert_q);
					// A chunk the database refuses (a 4-byte character in a utf8 table, a lock timeout)
					// leaves the list short. Every chunk is still tried so the list is as full as it can
					// be, but the mapping cleaners below must not run against it. Refs #466
					if(false === $insert_result){
						// Kept now: the next chunk's query clears $wpdb->last_error. Refs #466
						if(!$qrv_insert_failed){
							$qrv_insert_error = $wpdb->last_error;
						}
						$qrv_insert_failed = true;
					}
				}
			}

			if($qrv_insert_failed){
				return $this->set_refresh_save_failure('vendors',$qrv_insert_error);
			}
			
			if($total_vendor_added>0){
				$this->clear_vendor_invalid_mappings();
			}
			
			return $total_vendor_added;
		}
	}

	public function quick_refresh_qbo_customers(){
		if($this->is_connected()){
			global $wpdb;

			$Context = $this->Context;
			$realm = $this->realm;

			$CustomerService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $CustomerService->query($Context, $realm, "SELECT COUNT(*)  FROM Customer");

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap the rebuild at a single page of 1000. Refs #466
			if($totalCount === false){
				return $this->set_refresh_failure('customers',$CustomerService);
			}

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// esc_sql() because the name is interpolated into the DELETE, TRUNCATE and INSERT
			// below; it is $wpdb->prefix plus a literal, so this is belt and braces. Refs #466
			$table = esc_sql( $wpdb->prefix . 'mw_wc_qbo_sync_qbo_customers' );


			// Every page is read before the table is touched. This routine empties the table and
			// clear_customer_invalid_mappings() then deletes every mapping whose row is missing
			// from it, so a page lost to a timeout used to take the mappings with it. Refs #466
			$qrc_val_rows = array();
			$qrc_columns = array();
			$qrc_insert_failed = false;
			$qrc_insert_error = '';
			$total_customer_added = 0;
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$customers = $CustomerService->query($Context, $realm, "SELECT * FROM Customer STARTPOSITION $startPos MaxResults $qboMaxLimit ");

				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// The old truthiness test treated the two the same. Refs #466
				if($customers === false){
					return $this->set_refresh_failure('customers',$CustomerService);
				}

				if(!empty($customers)){
					foreach($customers as $Customer){
						//$this->_p($Customer);
						$customer_id = $this->qbo_clear_braces($Customer->getId());

						$save_data = array();

						$save_data['first'] = (string) $Customer->getGivenName();
						$save_data['middle'] = (string) $Customer->getMiddleName();
						$save_data['last'] = (string) $Customer->getFamilyName();
						$save_data['company'] = (string) $Customer->getCompanyName();
						$save_data['dname'] = (string) $Customer->getDisplayName();

						$save_data['qbo_customerid'] = $customer_id;

						$email = ($Customer->countPrimaryEmailAddr())?$Customer->getPrimaryEmailAddr()->getAddress():'';

						/*
						if($email==''){
							continue;
						}
						*/

						//
						$save_data['email'] = $email;

						/*
						if($this->get_field_by_val($table,'id','email',$email)){
							$wpdb->update($table,$save_data,array('email'=>$email),'',array('%s'));
						}else{
							//
							$save_data['email'] = $email;
							$wpdb->insert($table, $save_data);
						}
						*/
						$save_data = array_map('trim', $save_data);
						$save_data = array_map('addslashes', $save_data);
						$save_data = array_map(array($this, 'sanitize'), $save_data);
						
						//$save_data = array_map(array($this, 'htmlspecialchars_decode_c'), $save_data);
						//$save_data = array_map(array($this, 'html_entity_decode_c'), $save_data);

						//$qrc_val_str.="('".$save_data['first']."','".$save_data['middle']."','".$save_data['last']."','".$save_data['company']."','".$save_data['dname']."',".$save_data['qbo_customerid'].",'".$save_data['email']."'),";

						$qrc_val_rows[] = $wpdb->prepare("(%s,%s,%s,%s,%s,%d,%s)",$save_data['first'],$save_data['middle'],$save_data['last'],$save_data['company'],$save_data['dname'],$save_data['qbo_customerid'],$save_data['email']);
						if(empty($qrc_columns)){
							$qrc_columns = array_keys($save_data);
						}

						//$wpdb->insert($table, $save_data);
						$total_customer_added++;

					}
				}
			}

			// Safe to swap the contents in now: every page came back.
			//if not truncate permission
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name and condition for bulk delete
			$wpdb->query("DELETE FROM `".$table."` WHERE `id` > 0 ");
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name for bulk truncate
			$wpdb->query("TRUNCATE TABLE `".$table."` ");

			if(!empty($qrc_val_rows)){
				// Chunked so a large company cannot outgrow max_allowed_packet in one statement.
				foreach(array_chunk($qrc_val_rows,500) as $qrc_chunk){
					$qrc_insert_q = "INSERT INTO {$table} (".implode(", ", $qrc_columns).") VALUES ".implode(",", $qrc_chunk)." ";
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with sanitized QB data
					$insert_result = $wpdb->query($qrc_insert_q);
					// A chunk the database refuses (a 4-byte character in a utf8 table, a lock timeout)
					// leaves the list short. Every chunk is still tried so the list is as full as it can
					// be, but the mapping cleaners below must not run against it. Refs #466
					if(false === $insert_result){
						// Kept now: the next chunk's query clears $wpdb->last_error. Refs #466
						if(!$qrc_insert_failed){
							$qrc_insert_error = $wpdb->last_error;
						}
						$qrc_insert_failed = true;
					}
				}
			}

			if($qrc_insert_failed){
				return $this->set_refresh_save_failure('customers',$qrc_insert_error);
			}
			
			if($total_customer_added>0){
				$this->clear_customer_invalid_mappings();
			}

			if($total_customer_added > 2000 && $this->get_option('mw_wc_qbo_sync_select2_ajax') !== 'true'){
				update_option('mw_wc_qbo_sync_select2_ajax', 'true');
			}

			return $total_customer_added;
		}
	}

	public function quick_refresh_qbo_products(){
		if($this->is_connected()){
			global $wpdb;
			
			$up_check_disabled = false; //true if 'where' in query
			
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Term();
			$qboMaxLimit = $this->qbo_query_limit;
			/*
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*) FROM Item WHERE Type IN ('Inventory','Service','NonInventory','Group') ");
			*/
			
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*) FROM Item");
			

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a
			// timeout used to cap the rebuild at a single page of 1000. Refs #466
			if($totalCount === false){
				return $this->set_refresh_failure('products',$ItemService);
			}

			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);

			// esc_sql() because the name is interpolated into the DELETE, TRUNCATE and INSERT
			// below; it is $wpdb->prefix plus a literal, so this is belt and braces. Refs #466
			$table = esc_sql( $wpdb->prefix . 'mw_wc_qbo_sync_qbo_items' );
			
			// Every page is read before the table is touched. This routine empties the table and
			// clear_product_invalid_mappings() then deletes every mapping whose row is missing
			// from it, so a page lost to a timeout used to take the mappings with it. Refs #466
			$qrp_val_rows = array();
			$qrp_columns = array();
			$qrp_insert_failed = false;
			$qrp_insert_error = '';
			$total_product_added = 0;
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				/*
				$items = $ItemService->query($Context, $realm, "SELECT * FROM Item WHERE Type IN ('Inventory','Service','NonInventory','Group') ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				*/
				
				$items = $ItemService->query($Context, $realm, "SELECT * FROM Item ORDER BY Name ASC STARTPOSITION $startPos MaxResults $qboMaxLimit ");
				

				// false is a failed request; an empty array is a page that genuinely holds nothing.
				// The old truthiness test treated the two the same. Refs #466
				if($items === false){
					return $this->set_refresh_failure('products',$ItemService);
				}

				if(!empty($items)){
					foreach($items as $Item){
						if($up_check_disabled || $Item->countUnitPrice()){
							//$this->_p($Item);
							$item_id = $this->qbo_clear_braces($Item->getId());
							$item_name = $Item->getName();
							$sku = ($Item->countSku())?$Item->getSku():'';

							$product_type = $Item->getType();

							$save_data = array();
							$save_data['name'] = $item_name;
							$save_data['sku'] = $sku;
							$save_data['product_type'] = $product_type;
							//
							$save_data['itemid'] = $item_id;

							$save_data = array_map('trim', $save_data);
							$save_data = array_map('addslashes', $save_data);
							$save_data = array_map(array($this, 'sanitize'), $save_data);
							
							//$save_data = array_map(array($this, 'htmlspecialchars_decode_c'), $save_data);
							//$save_data = array_map(array($this, 'html_entity_decode_c'), $save_data);

							/*
							if($this->get_field_by_val($table,'id','itemid',$item_id)){
								$wpdb->update($table,$save_data,array('itemid'=>$item_id),'',array('%d'));
							}else{
								$save_data['itemid'] = $item_id;
								$wpdb->insert($table, $save_data);
							}
							*/
							//$qrp_val_str.="('".$save_data['name']."','".$save_data['sku']."','".$save_data['product_type']."',".$save_data['itemid']."),";

							$qrp_val_rows[] = $wpdb->prepare("(%s,%s,%s,%d)",$save_data['name'],$save_data['sku'],$save_data['product_type'],$save_data['itemid']);

							// The column list comes from the first row built, so it always matches the
							// values above. The mpn column is left out and keeps its empty default. Refs #466
							if(empty($qrp_columns)){
								$qrp_columns = array_keys($save_data);
							}
							//$wpdb->insert($table, $save_data);
							$total_product_added++;
						}
					}
				}
			}

			// Safe to swap the contents in now: every page came back.
			//if not truncate permission
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name and condition for bulk delete
			$wpdb->query("DELETE FROM `".$table."` WHERE `id` > 0 ");
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Hardcoded table name for bulk truncate
			$wpdb->query("TRUNCATE TABLE `".$table."` ");

			if(!empty($qrp_val_rows)){
				// Chunked so a large company cannot outgrow max_allowed_packet in one statement.
				foreach(array_chunk($qrp_val_rows,500) as $qrp_chunk){
					$qrp_insert_q = "INSERT INTO {$table} (".implode(", ", $qrp_columns).") VALUES ".implode(",", $qrp_chunk)." ";
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bulk insert with sanitized QB data
					$insert_result = $wpdb->query($qrp_insert_q);
					// A chunk the database refuses (a 4-byte character in a utf8 table, a lock timeout)
					// leaves the list short. Every chunk is still tried so the list is as full as it can
					// be, but the mapping cleaners below must not run against it. Refs #466
					if(false === $insert_result){
						// Kept now: the next chunk's query clears $wpdb->last_error. Refs #466
						if(!$qrp_insert_failed){
							$qrp_insert_error = $wpdb->last_error;
						}
						$qrp_insert_failed = true;
					}
				}
			}

			if($qrp_insert_failed){
				return $this->set_refresh_save_failure('products',$qrp_insert_error);
			}
			
			if($total_product_added>0){
				$this->clear_product_invalid_mappings();
				$this->clear_variation_invalid_mappings();
			}

			if($total_product_added > 2000 && $this->get_option('mw_wc_qbo_sync_select2_ajax') !== 'true'){
				update_option('mw_wc_qbo_sync_select2_ajax', 'true');
			}

			return $total_product_added;
		}
	}

	//
	public function get_wc_tax_rate_dropdown($wc_tax_rates,$selected='',$skip_rate_id='',$skip_rate_class='None'){
		$options='<option value=""></option>';
		if(is_array($wc_tax_rates) && !empty($wc_tax_rates)){
			foreach($wc_tax_rates as $rates){
				if($skip_rate_id!=$rates['tax_rate_id'] && $skip_rate_class!=$rates['tax_rate_class']){
					//
					$options.='<option  data-tax_rate_country="'.$rates['tax_rate_country'].'"  data-tax_rate_state="'.$rates['tax_rate_state'].'"  data-tax_rate="'.$rates['tax_rate'].'"  data-tax_rate_name="'.$rates['tax_rate_name'].'"  data-tax_rate_priority="'.$rates['tax_rate_priority'].'"  data-tax_rate_compound="'.$rates['tax_rate_compound'].'"  data-tax_rate_shipping="'.$rates['tax_rate_shipping'].'" data-tax_rate_order="'.$rates['tax_rate_order'].'" data-tax_rate_class="'.$rates['tax_rate_class'].'" value="'.$rates['tax_rate_id'].'">'.$rates['tax_rate_name'].'</option>';
				}
			}
		}
		return $options;
	}

	public function get_wc_tax_rate_id_array($wc_tax_rates){
		$tx_rate_arr = array();
		if(is_array($wc_tax_rates) && !empty($wc_tax_rates)){
			foreach($wc_tax_rates as $rates){
				$tx_rate_arr[$rates['tax_rate_id']] = $rates;
			}
		}
		return $tx_rate_arr;
	}
	
	public function get_wc_tax_rates_a_lc_add($wc_tax_rates_a){
		$tx_rate_arr = array();
		if(is_array($wc_tax_rates_a) && !empty($wc_tax_rates_a)){
			global $wpdb;
			$wtr_lt = $wpdb->prefix.'woocommerce_tax_rate_locations';
			foreach($wc_tax_rates_a as $k => $rates){
				$tax_rate_id  = (int) $rates['tax_rate_id'];
				$lc_a = $this->get_row(" SELECT `location_code` FROM {$wtr_lt} WHERE `tax_rate_id` = {$tax_rate_id} AND location_type = 'city' LIMIT 0,1");
				$location_code = '';
				if(is_array($lc_a) && !empty($lc_a)){
					$location_code = $lc_a['location_code'];
				}
				
				$rates['location_code'] = $location_code;
				$tx_rate_arr[$k] = $rates;
			}
		}
		return $tx_rate_arr;
	}
	
	//28-03-2017
	public function wc_get_formated_qbo_display_name($firstname,$lastname,$company,$email,$wc_customerid=0,$d_name='',$billing_phone='',$username=''){
		$format = trim($this->get_option('mw_wc_qbo_sync_display_name_pattern'));
		if($format!=''){
			$format = str_replace('{phone_number}','{billing_phone}',$format);
			$s_arr = array('{firstname}','{lastname}','{companyname}','{email}');
			$r_arr = array($firstname,$lastname,$company,$email);
			$wc_customerid = (int) $wc_customerid;

			if($wc_customerid){
				$s_arr[] = '{id}';
				$r_arr[] = $wc_customerid;
			}
			
			//
			if(!empty($d_name)){
				$s_arr[] = '{display_name}';
				$r_arr[] = $d_name;
			}
			
			//
			if(!empty($billing_phone)){
				$s_arr[] = '{billing_phone}';
				$r_arr[] = $billing_phone;
			}

			if(!empty($username)){
				$s_arr[] = '{username}';
				$r_arr[] = $username;
			}
			
			$display_name = str_replace($s_arr,$r_arr,$format);
		}else{
			$display_name = $firstname." ".$lastname;
		}
		return $display_name;
	}

	//07-02-2017
	public function wc_get_display_name($customer_data,$guest=false){
		$display_name = '';
		$wc_customerid = 0;

		if($guest){
			$firstname = $this->get_array_isset($customer_data,'billing_first_name','',true);
			$lastname = $this->get_array_isset($customer_data,'billing_last_name','',true);
			$company = $this->get_array_isset($customer_data,'billing_company','',true);
			$email = $this->get_array_isset($customer_data,'billing_email','',true);
		}else{
			$firstname = $this->get_array_isset($customer_data,'firstname','',true);
			$lastname = $this->get_array_isset($customer_data,'lastname','',true);
			$company = $this->get_array_isset($customer_data,'company','',true);
			$email = $this->get_array_isset($customer_data,'email','',true);

			$wc_customerid = $this->get_array_isset($customer_data,'wc_customerid',0);
		}
		
		$d_name = $this->get_array_isset($customer_data,'display_name','',true);
		
		$shipping_company = $this->get_array_isset($customer_data,'shipping_company','',true);
		$billing_company = $this->get_array_isset($customer_data,'billing_company','',true);
		
		$billing_phone = $this->get_array_isset($customer_data,'billing_phone','',true);

		$username = '';
		if(!$guest && $wc_customerid > 0){
			if(isset($customer_data['username'])){
				$username = $this->get_array_isset($customer_data,'username','',true);
			}else{
				global $wpdb;
				$username = $this->get_field_by_val($wpdb->users,'user_login','ID',$wc_customerid);
			}
		}
		
		$fl_name = $firstname.' '.$lastname;

		# New
		if(!$guest && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr') && !isset($customer_data['values_from_order_meta']) && isset($customer_data['order_id'])){
			$o_shipping_company = $this->get_order_meta_hpos($customer_data['order_id'],'_shipping_company',true);
			if(!empty($o_shipping_company)){
				$shipping_company = $o_shipping_company;
			}
		}

		if(!$guest && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company') && !isset($customer_data['values_from_order_meta']) && isset($customer_data['order_id'])){
			$o_billing_company = $this->get_order_meta_hpos($customer_data['order_id'],'_billing_company',true);
			if(!empty($o_billing_company)){
				$billing_company = $o_billing_company;
			}
		}

		if(!$guest && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name') && isset($customer_data['order_id'])){
			if(isset($customer_data['values_from_order_meta'])){
				$obfn = $this->get_array_isset($customer_data,'billing_first_name','',true);
				$obln = $this->get_array_isset($customer_data,'billing_last_name','',true);
			}else{
				$obfn = $this->get_order_meta_hpos($customer_data['order_id'],'_billing_first_name',true);
				$obln = $this->get_order_meta_hpos($customer_data['order_id'],'_billing_last_name',true);
			}

			if(!empty($obfn) || !empty($obln)){
				$fl_name = $obfn.' '.$obln;
			}
		}
		
		//$display_name = $firstname." ".$lastname;
		if($shipping_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_ship_addr')){
			$display_name = $shipping_company;
		}elseif($billing_company!='' && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_company')){
			$display_name = $billing_company;
		}elseif(!empty($fl_name) && $this->option_checked('mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name')){
			$display_name = $fl_name;
		}else{
			$display_name = $this->wc_get_formated_qbo_display_name($firstname,$lastname,$company,$email,$wc_customerid,$d_name,$billing_phone,$username);
		}
		
		//		
		if(trim($display_name)==''){
			$display_name = $firstname." ".$lastname;
		}
		
		if(trim($display_name)==''){
			$display_name = $this->get_array_isset($customer_data,'display_name','',true);
		}
		if(trim($display_name)==''){
			$display_name = $email;
		}
		return $display_name;
	}
	
	//
	public function check_sh_cfm_hash(){
		if($this->is_plg_lc_p_l() || $this->is_plg_lc_p_r()){
			return false;
		}
		return true;
		/*
		$sh_cfm_h = $this->get_option('mw_wc_qbo_sync_sh_cfm_hash');
		$ch_hash = sha1('w9%Ctq' . 'v=*]p?f+UK,#L4]9');
		if($sh_cfm_h==$ch_hash){
			return true;
		}
		return false;
		*/
	}

	public function get_country_name_from_code($code=''){
		if($code!=''){
			 $countries_obj   = new WC_Countries();
			 $countries   = $countries_obj->__get('countries');
			 if(is_array($countries) && isset($countries[$code])){
				 //
				 if($countries[$code] == 'United States (US)'){
					return 'United States';
				 }
				 return $countries[$code];
			 }
		}
		return $code;
	}

	//07-03-2017
	public function get_dashboard_status_items(){
		$items = array();
		global $wpdb;

		$quickbooks_connection = ($this->get_option('mw_wc_qbo_sync_qbo_is_connected'))?true:false;
		$initial_quickbooks_data_loaded = $this->option_checked('mw_wc_qbo_sync_qbo_is_refreshed');
		$default_setting_saved = $this->option_checked('mw_wc_qbo_sync_qbo_is_default_settings');
		$mapping_active = $this->option_checked('mw_wc_qbo_sync_qbo_is_data_mapped');

		$items['quickbooks_connection'] = $quickbooks_connection;
		$items['initial_quickbooks_data_loaded'] = $initial_quickbooks_data_loaded;
		$items['default_setting_saved'] = $default_setting_saved;
		$items['mapping_active'] = $mapping_active;

		$customer_mapped = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_customer_pairs WHERE `qbo_customerid` > 0 ");
		$items['customer_mapped'] = $customer_mapped;

		$product_mapped = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_product_pairs WHERE `quickbook_product_id` > 0 ");
		$items['product_mapped'] = $product_mapped;
		
		$variation_mapped = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_variation_pairs WHERE `quickbook_product_id` > 0 ");
		$items['variation_mapped'] = $variation_mapped;

		$gateway_mapped = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_paymentmethod_map WHERE `qbo_account_id` > 0 ");
		$items['gateway_mapped'] = $gateway_mapped;

		$tax_mapped = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_tax_map WHERE `qbo_tax_code` !='' ");
		$items['tax_mapped'] = $tax_mapped;

		// Count recognized QBO records from lookup tables (populated by quick refresh)
		$customer_synced = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_qbo_customers"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items['customer_synced'] = $customer_synced;

		$order_synced = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_log WHERE `log_type` = 'Invoice' AND `success` = 1 "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items['order_synced'] = $order_synced;

		$product_synced = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_qbo_items"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items['product_synced'] = $product_synced;

		$error = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_log WHERE `success` = 0 "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items['error'] = $error;
		
		//woocommerce stats
		$wc_total_customer = (int) $this->count_customers();
		$wc_total_product = (int) $this->count_woocommerce_product_list();
		$wc_total_variation = (int) $this->count_woocommerce_variation_list();
		
		$wc_p_methods = array();
		$available_gateways = WC()->payment_gateways()->payment_gateways;
		if(is_array($available_gateways) && !empty($available_gateways)){
			foreach($available_gateways as $key=>$value){
				if($value->enabled=='yes'){
					$wc_p_methods[$value->id] = $value->title;
				}		
			}
		}
		
		$wc_total_gateway = count($wc_p_methods);
		
		$items['wc_total_customer'] = $wc_total_customer;
		$items['wc_total_product'] = $wc_total_product;
		$items['wc_total_variation'] = $wc_total_variation;
		$items['wc_total_gateway'] = $wc_total_gateway;
		

		return $items;
	}

	//28-03-2017
	public function send_daily_email_log(){
		if(!$this->option_checked('mw_wc_qbo_sync_email_log')){
			return false;
		}
		global $wpdb;
		$to = '';

		# The setting holds a WordPress user ID now, but installs that predate that change
		# still hold an email address. Casting straight to int turned those into 0, so the
		# daily log email silently stopped sending for them. Accept both. Refs #419
		$w_admin_opt = $this->get_option('mw_wc_qbo_sync_admin_email');
		if(is_numeric($w_admin_opt) && (int) $w_admin_opt > 0){
			$to = (string) $this->get_admin_email_by_id((int) $w_admin_opt);
		}elseif(is_string($w_admin_opt) && is_email($w_admin_opt)){
			$to = sanitize_email($w_admin_opt);
		}

		if($to==''){return false;}

		$l_date_whr = " `added_date` > DATE_SUB(CURDATE(), INTERVAL 1 DAY) ";
		$log_q = "SELECT * FROM `{$wpdb->prefix}mw_wc_qbo_sync_log` WHERE {$l_date_whr} ";
		$log_data = $this->get_data($log_q);
		$log_email_html = '';

		if(is_array($log_data) && !empty($log_data)){
			//06-07-2017
			$success_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_log WHERE `success` = 1 AND {$l_date_whr} "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$error_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_log WHERE `success` = 0 AND {$l_date_whr} "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$other_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mw_wc_qbo_sync_log WHERE `success` > 1 AND {$l_date_whr} "); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$total_summary = '<b>Success Total: </b>'.$success_count.'<br />';
			$total_summary.= '<b>Errors Total: </b>'.$error_count.'<br />';
			$total_summary.= '<b>Others Total: </b>'.$other_count.'<br /><br />';

			$border_color = 'lightgrey';
			$log_email_html = '
			<h1>MyWorks WooCommerce Sync for QuickBooks Online</h1>
			<p>Last 24 hours log list ('.$this->now().')</p>
			'.$total_summary.'
			<table style="width:100%;border-top:1px solid '.$border_color.';border-right:1px solid '.$border_color.';font-size:14px;" cellpadding="0" cellspacing="0">
			<tr>
				<td width="5%" align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">#</td>
				<td width="10%" align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">Type</td>
				<td width="25%" align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">Title</td>
				<td width="44%" align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">Message</td>
				<td width="16%" align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">Date</td>
			</tr>
			';
			foreach($log_data as $ld){
				$log_color = ($ld['success']==0)?'color:red;':'';
				$log_email_html.='
				<tr>
					<td align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">'.$ld['id'].'</td>
					<td align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">'.$ld['log_type'].'</td>
					<td align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;'.$log_color.'">'.$ld['log_title'].'</td>
					<td align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;'.$log_color.'">'.$ld['details'].'</td>
					<td align="left" style="border-bottom:1px solid '.$border_color.';border-left:1px solid '.$border_color.';padding:2px;">'.$ld['added_date'].'</td>
				</tr>
				';
			}
			$log_email_html.='</table>';

			$headers = array(
				'MIME-Version: 1.0',
				'Content-type:text/html;charset=UTF-8',
			);
			//echo $log_email_html;return;
			wp_mail($to, 'Daily Email Log', $log_email_html, $headers);
		}
	}

	//31-03-2017
	public function get_current_request_protocol(){
		if(!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])){
			 return sanitize_text_field($_SERVER['HTTP_X_FORWARDED_PROTO']);
		}
		// IIS sets HTTPS='off' (lowercase) on plain HTTP, so compare case-insensitively.
		return (isset($_SERVER['HTTPS']) && !empty($_SERVER['HTTPS']) && strtolower(sanitize_text_field($_SERVER['HTTPS']))!='off') ? "https" : "http";
	}

	public function get_sync_window_url(){
		//$this->_p($_SERVER);
		$request_protocol = $this->get_current_request_protocol();

		$current_url = $request_protocol.'://'.sanitize_text_field($_SERVER['HTTP_HOST']).sanitize_text_field($_SERVER['SCRIPT_NAME']);
		$sync_window_url = site_url('index.php?mw_qbo_sync_public_sync_window=1');

		if(strpos($current_url, 's://')===false){
			$sync_window_url = str_replace('s://','://',$sync_window_url);
		}else{
			if(strpos($sync_window_url, 's://')===false){
				$sync_window_url = str_replace('://','s://',$sync_window_url);
			}
		}

		if(strpos($current_url, '://www.')===false){
			$sync_window_url = str_replace('://www.','://',$sync_window_url);
		}else{
			if(strpos($sync_window_url, '://www.')===false){
				$sync_window_url = str_replace('://','://www.',$sync_window_url);
			}
		}

		return $sync_window_url;
	}

	//10-04-2017
	public function get_order_currency_list(){
		global $wpdb;

		$gc_length = 2048;
		$wpdb->query($wpdb->prepare("SET group_concat_max_len = %d", $gc_length));

		$cur_list = $wpdb->get_var("SELECT GROUP_CONCAT(DISTINCT(`meta_value`)) AS currency_list FROM {$wpdb->postmeta} WHERE `meta_key` = '_order_currency' AND `meta_key` != '' ");
		if($cur_list==''){
			$cur_list = get_woocommerce_currency();
		}

		if(is_array($cur_list)){
			return $cur_list;
		}

		if($cur_list!=''){
			return explode(',',$cur_list);
		}
	}

	public function get_world_currency_list($symbol=false){
		if($symbol){			
			$symbols = get_woocommerce_currency_symbols();
			return $symbols;
		}		

		$cur_arr = get_woocommerce_currencies();
		if($symbol=='name'){
			return $cur_arr;
		}
		return array_combine(array_keys($cur_arr),array_keys($cur_arr));
	}
	
	//18-05-2017
	public function get_compt_checkout_fields($s_f_name = ''){
		global $wpdb;
		$s_whr = '';
		if($s_f_name!=''){
			$s_whr = " AND pm1.meta_value = %s ";
		}

		$sql="
		SELECT p.ID, pm1.meta_value as cf_label, pm2.meta_value as cf_key
		FROM `{$wpdb->posts}` p
		LEFT JOIN `{$wpdb->postmeta}` pm1
		ON(p.ID = pm1.post_id AND pm1.meta_key='label')

		LEFT JOIN `{$wpdb->postmeta}` pm2
		ON(p.ID = pm2.post_id AND pm2.meta_key='key')

		WHERE p.`post_type` = 'wccf_checkout_field'
		{$s_whr}
		AND p.post_status NOT IN('trash','auto-draft','inherit')
		";

		if($s_f_name!=''){
			$sql.=' LIMIT 0,1 ';
			$sql = $wpdb->prepare($sql,$s_f_name); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		//echo $sql;
		if($s_f_name!=''){
			return $this->get_row($sql);
		}
		return $this->get_data($sql);
	}
	
	/**/
	public function get_wc_fee_product_class_ref($qbo_product_id, $dfn = ''){
		$fp_cr = '';
		if(!empty($qbo_product_id)){
			if($this->get_qbo_company_setting('ClassTrackingPerTxnLine')){
				if(!empty($this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class'))){
					$fp_cr = $this->get_option('mw_wc_qbo_sync_inv_sr_txn_qb_class');
				}

				##
				if($this->option_checked('mw_wc_qbo_sync_compt_np_oli_fee_sync')){
					if(!empty($this->get_option('mw_wc_qbo_sync_compt_np_oli_fee_qb_class'))){
						$fp_cr = $this->get_option('mw_wc_qbo_sync_compt_np_oli_fee_qb_class');
					}
				}

				// Map > Rules: prefer fee-rule class when no default is set.
				if (empty($fp_cr) && !empty($dfn)) {
					$_rule_result = $this->apply_rules_to_fee((string) $dfn);
					if (!empty($_rule_result['class_id'])) {
						$fp_cr = (string) $_rule_result['class_id'];
					}
				}
			}
		}
		return $fp_cr;
	}
	
	public function get_wc_fee_qbo_product($dfn='',$efd='',$invoice_data=array()){
		$fee_qp = 0;
		
		/*
		$isdf = false;
		if($this->is_plugin_active('woocommerce-gateways-discounts-and-fees') && $this->option_checked('mw_wc_qbo_sync_compt_gf_qbo_is')){
			$isdf = true;
		}

		if($this->is_plugin_active('woocommerce-additional-fees','woocommerce_additional_fees_plugin') && $this->option_checked('mw_wc_qbo_sync_compt_gf_qbo_is_gbf')){
			$isdf = true;
		}		
		
		if($this->is_plugin_active('rp-woo-donation','index') && $this->option_checked('mw_wc_qbo_sync_compt_wdotocac_fee_li_ed')){
			$isdf = true;
		}
		
		if($this->is_plugin_active('woocommerce-conditional-product-fees-for-checkout') && $this->option_checked('mw_wc_qbo_sync_compt_wcpffcp_fee_li_ed')){
			$isdf = true;
		}
		
		if($this->is_plugin_active('woo-add-custom-fee','woo-add-custom-fee.php') && $this->option_checked('mw_wc_qbo_sync_compt_woacfp_fee_li_ed')){
			$isdf = true;
		}
		*/
		
		//
		#$isdf = true;
		$isdf = $this->option_checked('mw_wc_qbo_sync_compt_np_oli_fee_sync');
		
		if($isdf){
			$fee_qp = (int) $this->get_option('mw_wc_qbo_sync_compt_gf_qbo_item');
		}
		
		if($this->is_plugin_active('woocommerce-custom-fields') && $this->option_checked('mw_wc_qbo_sync_compt_wccf_fee')){
			$fee_qp = 0;
			if($dfn!=''){
				$ccf_data = $this->get_compt_checkout_fields($dfn);
				if(is_array($ccf_data) && !empty($ccf_data)){
					$ccf_id = (int) $ccf_data['ID'];
					if($ccf_id){
						$mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map = $this->get_option('mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map');
						if($mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map!=''){
							$ccf_map_arr = is_string($mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map) ? unserialize($mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map) : $mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map;
							if(is_array($ccf_map_arr) && !empty($ccf_map_arr)){
								if(isset($ccf_map_arr[$ccf_id]) && (int) $ccf_map_arr[$ccf_id]){
									$fee_qp = (int) $ccf_map_arr[$ccf_id];
								}
							}
						}
					}
				}
			}

		}

		//04-07-2017
		if($this->is_plugin_active('woocommerce-checkout-field-editor-pro') && $this->option_checked('mw_wc_qbo_sync_wcfep_add_fld')){
			$fee_qp = 0;
			if($dfn!=''){
				$thwcfe_sections = get_option('thwcfe_sections');
				if(is_array($thwcfe_sections) && !empty($thwcfe_sections) && isset($thwcfe_sections['additional']) && !empty($thwcfe_sections['additional']) && isset($thwcfe_sections['additional']->fields) && !empty($thwcfe_sections['additional']->fields)){
					$thwcfe_sections_add = $thwcfe_sections['additional']->fields;
					$mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map = $this->get_option('mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map');
					if($mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map!=''){
						$wcfep_map_arr = is_string($mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map) ? unserialize($mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map) : $mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map;
						if(is_array($wcfep_map_arr) && !empty($wcfep_map_arr)){
							$wcfep_add_f_name = '';
							foreach($thwcfe_sections_add as $thwcfe_add){
								if($thwcfe_add->price_field==1){
									if($this->start_with($dfn,$thwcfe_add->title)){
										if(is_array($invoice_data) && isset($invoice_data[$thwcfe_add->id])){
											$wcfep_add_f_name = $thwcfe_add->id;
											break;
										}
									}
								}
							}

							if($wcfep_add_f_name!=''){
								if(isset($wcfep_map_arr[$wcfep_add_f_name]) && (int) $wcfep_map_arr[$wcfep_add_f_name]){
									$fee_qp = (int) $wcfep_map_arr[$wcfep_add_f_name];
								}
							}
						}
					}
				}
			}
		}
		
		//
		if(!$fee_qp && $isdf){
			$fee_qp = (int) $this->get_option('mw_wc_qbo_sync_compt_gf_qbo_item');
		}

		// Map > Rules: fee match by display name (only when no specific compatibility-plugin mapping hit and no compt default).
		if (!$fee_qp && !empty($dfn)) {
			$_rule_result = $this->apply_rules_to_fee((string) $dfn);
			if ((int) $_rule_result['itemid'] > 0) {
				$fee_qp = (int) $_rule_result['itemid'];
			}
		}

		if(!$fee_qp){
			$fee_qp = (int) $this->get_option('mw_wc_qbo_sync_default_qbo_item');
		}
		return $fee_qp;
	}
	
	public function get_wc_fee_plugin_check(){

		if($this->option_checked('mw_wc_qbo_sync_compt_np_oli_fee_sync')){
			return true;
		}
		
		return false;
		
		/*
		$enabled = false;
		if($this->is_plugin_active('woocommerce-gateways-discounts-and-fees') && $this->option_checked('mw_wc_qbo_sync_compt_gf_qbo_is')){
			$enabled = true;
		}

		if($this->is_plugin_active('woocommerce-additional-fees','woocommerce_additional_fees_plugin') && $this->option_checked('mw_wc_qbo_sync_compt_gf_qbo_is_gbf')){
			$enabled = true;
		}

		if($this->is_plugin_active('woocommerce-custom-fields') && $this->option_checked('mw_wc_qbo_sync_compt_wccf_fee')){
			$enabled = true;
		}
		
		if($this->is_plugin_active('woocommerce-checkout-field-editor-pro') && $this->option_checked('mw_wc_qbo_sync_wcfep_add_fld')){
			$enabled = true;
		}		
		
		if($this->is_plugin_active('rp-woo-donation','index') && $this->option_checked('mw_wc_qbo_sync_compt_wdotocac_fee_li_ed')){
			$enabled = true;
		}
		
		if($this->is_plugin_active('woocommerce-conditional-product-fees-for-checkout') && $this->option_checked('mw_wc_qbo_sync_compt_wcpffcp_fee_li_ed')){
			$enabled = true;
		}		
		
		if($this->is_plugin_active('woo-add-custom-fee','woo-add-custom-fee.php') && $this->option_checked('mw_wc_qbo_sync_compt_woacfp_fee_li_ed')){
			$enabled = true;
		}
		
		return $enabled;
		*/
	}
	
	private function get_local_key_results(){
		$localkeyresults = array();
		$localkey = $this->get_option('mw_wc_qbo_sync_localkey');
		if(!empty($localkey)){
			$localkey = str_replace("\n", '', $localkey);
			$localdata = substr($localkey, 0, strlen($localkey) - 32);
			$localdata = strrev($localdata);
			$localdata = substr($localdata, 32);
			$localdata = @base64_decode($localdata);
			$localkeyresults = @unserialize($localdata);
		}
		return $localkeyresults;
	}
	
	private function get_plg_lc_plan(){
		$pln = '';
		$lkr = $this->get_local_key_results();
		if(is_array($lkr) && !empty($lkr) && isset($lkr[base64_decode('cHJvZHVjdG5hbWU=')]) && !empty($lkr[base64_decode('cHJvZHVjdG5hbWU=')])){
			if(strpos($lkr[base64_decode('cHJvZHVjdG5hbWU=')],base64_decode('TGF1bmNo'))!==false){
				$pln = base64_decode('TGF1bmNo');
			}
			
			if(strpos($lkr[base64_decode('cHJvZHVjdG5hbWU=')],base64_decode('UmlzZQ=='))!==false){
				$pln = base64_decode('UmlzZQ==');
			}
			
			if(strpos($lkr[base64_decode('cHJvZHVjdG5hbWU=')],base64_decode('R3Jvdw=='))!==false){
				$pln = base64_decode('R3Jvdw==');
			}
			
			if(strpos($lkr[base64_decode('cHJvZHVjdG5hbWU=')],base64_decode('U2NhbGU='))!==false){
				$pln = base64_decode('U2NhbGU=');
			}

			if(strpos($lkr[base64_decode('cHJvZHVjdG5hbWU=')],base64_decode('U29hcg=='))!==false){
				$pln = base64_decode('U29hcg==');
			}
		}
		return $pln;
	}
	
	public function is_plg_lc_p_l($fs=null){				
		if(!is_null($fs)){return $fs;}
		//return false;
		//return true;
		if($this->get_plg_lc_plan() == base64_decode('TGF1bmNo')){
			return true;
		}
		return false;
	}
	
	public function is_plg_lc_p_r(){
		if($this->get_plg_lc_plan() == base64_decode('UmlzZQ==')){
			return true;
		}
		return false;
	}
	
	public function is_plg_lc_p_g(){
		if($this->get_plg_lc_plan() == base64_decode('R3Jvdw==')){
			return true;
		}
		return false;
	}
	
	public function is_plg_lc_p_s(){
		if($this->get_plg_lc_plan() == base64_decode('U2NhbGU=')){
			return true;
		}
		return false;
	}

	public function is_plg_lc_p_sr(){
		if($this->get_plg_lc_plan() == base64_decode('U29hcg==')){
			return true;
		}
		return false;
	}
	
	private function get_addons_frm_local_key(){
		$addons = '';
		$localkeyresults = $this->get_local_key_results();
		if(is_array($localkeyresults) && !empty($localkeyresults)){
			$addons = (isset($localkeyresults['addons']))?$localkeyresults['addons']:'';
		}
		return $addons;
	}
	
	public function get_compt_plugin_license_addons_arr(){
		$addons = $this->get_addons_frm_local_key();
		$ar_data = array();
		if($addons!=''){
			$addon_arr = explode('|',$addons);
			foreach($addon_arr as $ar){
				$ar_r = str_replace(';','&',$ar);
				$ar_r_a = array();
				parse_str($ar_r,$ar_r_a);
				if(is_array($ar_r_a) && !empty($ar_r_a)){
					$ar_data[] = $ar_r_a;
				}
			}
		}
		
		//$this->_p($ar_data);
		return $ar_data;
	}
	
	public function get_cmt_pl_nm_by_pl_dr_fn($p_dir,$p_fn){
		$pl_name = '';
		if(!empty($p_dir) && !empty($p_fn)){
			$s_pl_n_arr = array();
			$s_pl_n_arr['np_custom_order_number'] = 'Custom Order Number';
			
			//Static WC Plugin Compatibility Addon Name Map
			//$s_pl_n_arr['woocommerce-measurement-price-calculator'] = 'Measurement Price Calculator';
			//$s_pl_n_arr['woocommerce-deposits'] = 'WooCommerce Deposits';
			//$s_pl_n_arr['woocommerce-product-bundles'] = 'Product Bundles';
			//$s_pl_n_arr['woocommerce-gateways-discounts-and-fees'] = '';
			//$s_pl_n_arr['woocommerce-additional-fees'] = 'Payment Gateway Based Fees';
			//$s_pl_n_arr['woocommerce-order-delivery'] = 'WooCommerce Order Delivery';
			//$s_pl_n_arr['woocommerce-sequential-order-numbers-pro'] = 'Sequential Order Numbers Pro';
			//$s_pl_n_arr['woocommerce-custom-fields'] = 'WooCommerce Custom Fields';
			$s_pl_n_arr['woocommerce-checkout-field-editor'] = 'Checkout Field Editor';
			$s_pl_n_arr['woocommerce-checkout-field-editor-pro'] = 'Checkout Field Editor Pro';
			//$s_pl_n_arr['woocommerce-hear-about-us'] = 'Hear About Us';
			//$s_pl_n_arr['woocommerce-admin-custom-order-fields'] = 'Admin Custom Order Fields';
			//$s_pl_n_arr['woocommerce-shipment-tracking'] = 'Shipment Tracking';
			$s_pl_n_arr['woocommerce-cost-of-goods'] = 'Cost of Goods Sold';
			$s_pl_n_arr['woocommerce-avatax'] = 'Avalara Avatax';
			//$s_pl_n_arr['taxify-for-woocommerce'] = 'Taxify for WooCommerce';
			//$s_pl_n_arr['woocommerce-tm-extra-product-options'] = 'TM Extra Product Options';
			//$s_pl_n_arr['woocommerce-product-addons'] = 'WooCommerce Product Add-ons';
			//$s_pl_n_arr['woocommerce-appointments'] = 'WooCommerce Appointments';
			
			//$s_pl_n_arr['woocommerce-subscriptions'] = 'WooCommerce Subscriptions';
			
			if(isset($s_pl_n_arr[$p_dir]) && !empty($s_pl_n_arr[$p_dir])){
				$pl_name = $s_pl_n_arr[$p_dir];
			}else{
				if($this->is_only_plugin_active($p_dir,$p_fn)){
					$pl_fpath = WP_PLUGIN_DIR . '/'.$p_dir.'/'.$p_fn.'.php';
					if( !function_exists('get_plugin_data') ){
						require_once( ABSPATH . 'wp-admin/includes/plugin.php' );
					}
					
					$plugin_data = get_plugin_data( $pl_fpath, false, false );					
					//$this->_p($pl_fpath);
					//$this->_p($plugin_data);
					if(is_array($plugin_data)){
						if(isset($plugin_data['Name'])){
							$pl_name = $plugin_data['Name'];
						}
					}
				}				
			}
		}
		return $pl_name;
	}
	
	public function chk_compt_addons_active($p_dir,$p_fn){
		if(!empty($p_dir) && !empty($p_fn)){
			$pl_name = $this->get_cmt_pl_nm_by_pl_dr_fn($p_dir,$p_fn);
			//$this->_p($pl_name);			
			if(!empty($pl_name)){
				$addons_arr = $this->get_compt_plugin_license_addons_arr();
				//$this->_p($addons_arr);
				if(is_array($addons_arr) && !empty($addons_arr)){
					foreach($addons_arr as $aa_d){
						if(isset($aa_d['name']) && !empty($aa_d['name'])){
							$t_date = $this->now('Y-m-d');
							$addon_name = $this->get_array_isset($aa_d,'name','',true);
							$addon_nextduedate = $this->get_array_isset($aa_d,'nextduedate','',true);
							$addon_status = $this->get_array_isset($aa_d,'status','',true);
							$c_addon_name = $pl_name.' (QBO)';
							if($c_addon_name == $addon_name || strpos($c_addon_name,$addon_name)!==false){
								if($addon_status == 'Active'){
									return true;
								}
							}
						}						
					}					
				}
			}			
		}		
		return false;
	}
	
	//
	public function is_only_plugin_active($plugin='',$diff_filename=''){
		if($plugin == 'myworks-qbo-sync-custom-field-mapping'){
			if($this->is_plg_lc_p_l() || $this->is_plg_lc_p_r()){
				return false;
			}
			return true;
		}
		
		if($plugin == 'woocommerce-deposits'){$diff_filename = '';}
		
		$active = false;
		$plugin = trim($plugin);
		$diff_filename = trim($diff_filename);
		$plugin_file = ($diff_filename!='')?$diff_filename:$plugin;
		
		if($plugin!=''){
			if(function_exists('is_plugin_active')){
				if( is_plugin_active( $plugin.'/'.$plugin_file.'.php' ) ) {
					$active = true;
				}				
			}else{
				$active = in_array( $plugin.'/'.$plugin_file.'.php', (array) get_option( 'active_plugins', array() ) );				
			}
		}
		
		return $active;
	}
	
	public function is_plugin_active($plugin='',$diff_filename='',$fc=false){
		/**/
		if($plugin == 'myworks-qbo-sync-custom-field-mapping'){
			if($this->is_plg_lc_p_l() || $this->is_plg_lc_p_r()){
				return false;
			}
			return true;
		}

		if($plugin == 'myworks-qbo-sync-compatibility' && !$fc){
			return true;
		}
		
		if($plugin == 'woocommerce-deposits'){$diff_filename = '';}
		
		$active = false;
		$plugin = trim($plugin);
		$diff_filename = trim($diff_filename);
		$plugin_file = ($diff_filename!='')?$diff_filename:$plugin;		
		
		$compt_addon_active = false;
		if($plugin!=''){
			//require_once(ABSPATH.'wp-admin/includes/plugin.php');
			if(function_exists('is_plugin_active')){				
				if( is_plugin_active( $plugin.'/'.$plugin_file.'.php' ) ) {
					$active = true;
				}
				/**/
				if(!$active && $plugin == 'woocommerce-sequential-order-numbers-pro' && $diff_filename == 'woocommerce-sequential-order-numbers'){
					if( is_plugin_active( $plugin_file.'/'.$plugin_file.'.php' ) ) {
						$active = true;
					}
				}
				
				/**/
				if(!$active && $plugin == 'visual-product-configurator'){
					$plugin = 'visual-products-configurator';
					if( is_plugin_active( $plugin.'/'.$plugin_file.'.php' ) ) {
						$active = true;
					}
					
					if(!$active){
						$plugin = 'Visual-products-configurator';
						if( is_plugin_active( $plugin.'/'.$plugin_file.'.php' ) ) {
							$active = true;
						}
					}
				}
				
				/**/
				if(!$active && $plugin == 'pw-woocommerce-gift-cards' && $diff_filename == 'pw-gift-cards'){
					if( is_plugin_active( $diff_filename.'/'.$diff_filename.'.php' ) ) {
						$active = true;
					}
				}
				
				/*
				if( is_plugin_active( 'myworks-qbo-sync-compatibility/myworks-qbo-sync-compatibility.php' ) ) {
					$compt_addon_active = true;
				}
				*/
			}else{				
				$active = in_array( $plugin.'/'.$plugin_file.'.php', (array) get_option( 'active_plugins', array() ) );
				/**/
				if(!$active && $plugin == 'woocommerce-sequential-order-numbers-pro' && $diff_filename == 'woocommerce-sequential-order-numbers'){
					$active = in_array( $plugin_file.'/'.$plugin_file.'.php', (array) get_option( 'active_plugins', array() ) );
				}
				
				/**/
				if(!$active && $plugin == 'visual-product-configurator'){
					$plugin = 'visual-products-configurator';
					$active = in_array( $plugin.'/'.$plugin_file.'.php', (array) get_option( 'active_plugins', array() ) );
					
					if(!$active){
						$plugin = 'Visual-products-configurator';
						$active = in_array( $plugin.'/'.$plugin_file.'.php', (array) get_option( 'active_plugins', array() ) );
					}
				}
				
				/**/
				if(!$active && $plugin == 'pw-woocommerce-gift-cards' && $diff_filename == 'pw-gift-cards'){				
					$active = in_array( $diff_filename.'/'.$diff_filename.'.php', (array) get_option( 'active_plugins', array() ) );
				}
				
				/*
				$compt_addon_active = in_array( 'myworks-qbo-sync-compatibility/myworks-qbo-sync-compatibility.php', (array) get_option( 'active_plugins', array() ) );
				*/
			}
		}
		
		if($plugin=='woocommerce-measurement-price-calculator' && !class_exists('WC_Measurement_Price_Calculator')){
			$active = false;
		}
		
		//13-06-2017
		$compt_p_arr = array();
		$compt_p_arr[] = 'woocommerce-measurement-price-calculator';
		$compt_p_arr[] = 'woocommerce-deposits';
		
		$compt_p_arr[] = 'visual-product-configurator';
		$compt_p_arr[] = 'woocommerce-eu-vat-number';
		
		$compt_p_arr[] = 'woocommerce-product-bundles';
		$compt_p_arr[] = 'woocommerce-gateways-discounts-and-fees';
		$compt_p_arr[] = 'woocommerce-additional-fees';
		
		$compt_p_arr[] = 'rp-woo-donation';
		$compt_p_arr[] = 'woo-add-custom-fee';
		$compt_p_arr[] = 'woocommerce-conditional-product-fees-for-checkout';
		
		$compt_p_arr[] = 'woocommerce-order-delivery';
		//$compt_p_arr[] = 'woocommerce-sequential-order-numbers-pro';
		$compt_p_arr[] = 'woocommerce-custom-fields';//
		$compt_p_arr[] = 'woocommerce-checkout-field-editor-pro';//
		$compt_p_arr[] = 'woocommerce-checkout-field-editor';
		
		$compt_p_arr[] = 'woocommerce-hear-about-us';
		$compt_p_arr[] = 'woocommerce-admin-custom-order-fields';//
		$compt_p_arr[] = 'woocommerce-shipment-tracking';
		
		$compt_p_arr[] = 'ph-woocommerce-shipment-tracking';
		
		//$compt_p_arr[] = 'woocommerce-cost-of-goods';
		$compt_p_arr[] = 'woocommerce-avatax';
		$compt_p_arr[] = 'taxify-for-woocommerce';
		$compt_p_arr[] = 'woocommerce-tm-extra-product-options';		
		$compt_p_arr[] = 'woocommerce-product-addons';
		$compt_p_arr[] = 'woocommerce-appointments';
		
		$compt_p_arr[] = 'atum-stock-manager-for-woocommerce';
		
		//if($fc){}
		$compt_p_arr[] = 'woocommerce-aelia-currencyswitcher';
		
		$compt_p_arr[] = 'woocommerce-aelia-currencyswitcher';
		$compt_p_arr[] = 'woocommerce-wholesale-prices';
		
		$compt_p_arr[] = 'yith-woocommerce-gift-cards-premium';
		$compt_p_arr[] = 'ebaylink';
		
		//$compt_p_arr[] = 'woocommerce-subscriptions';
		
		//
		//$compt_p_arr[] = 'custom-order-numbers-for-woocommerce';		
		
		$compt_p_arr[] = 'pw-woocommerce-gift-cards';
		$compt_p_arr[] = 'pw-gift-cards';
		$compt_p_arr[] = 'woocommerce-gift-cards';
		
		/*
		if(in_array($plugin,$compt_p_arr) && !$compt_addon_active){
			$active = false;
		}
		*/
		
		if(!$fc){
			if($plugin=='woocommerce-sequential-order-numbers-pro' && !$active){
				if($this->option_checked('mw_wc_qbo_sync_compt_p_wsnop')){
					$active = true;
					/*
					if($this->chk_compt_addons_active('np_custom_order_number','np_custom_order_number')){
						$active = true;
					}
					*/
				}
			}
		}
		
		//
		/*
		if(in_array($plugin,$compt_p_arr) && $active){
			$is_addon_active = $this->chk_compt_addons_active($plugin,$plugin_file);
			$active = $is_addon_active;
		}
		*/
		
		if(in_array($plugin,$compt_p_arr) && $active){
			if($this->is_plg_lc_p_l()){
				//$active = false;#lpa
			}
		}
		
		return $active;
	}

	#New
	public function get_qb_prd_rt_field_v($p_id,$pf='description'){
		$p_id = (int) $p_id;
		if($p_id > 0 && $this->is_connected() && !empty($pf)){
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Item();
			$sql = "SELECT * FROM Item WHERE Id = '{$p_id}' ";
			$items = $ItemService->query($Context, $realm, $sql);
			if($items && !empty($items)){
				$item = $items[0];
				if($pf == 'description'){
					return $item->getDescription();
				}
			}
		}

		return '';
	}

	/**
	 * Attempt a targeted QBO API refresh for a stale item ID.
	 *
	 * 1. Query QBO by the original (stale) ID. If still present, update local cache and return.
	 * 2. If not found by ID, search by product name — catches the "merged item" case where
	 *    the QBO item was merged into a new ID. If found, update cache + re-map product pairs.
	 *
	 * Returns array( 'itemid' => int, 'product_type' => string ) on success, null on failure.
	 *
	 * @param int    $stale_qbo_id
	 * @param int    $wc_product_id
	 * @param int    $wc_variation_id
	 * @param string $item_name
	 * @return array|null
	 */
	private function attempt_stale_item_refresh( $stale_qbo_id, $wc_product_id, $wc_variation_id, $item_name ) {
		if ( $stale_qbo_id <= 0 || ! $this->is_connected() ) {
			return null;
		}

		$Context     = $this->Context;
		$realm       = $this->realm;
		$ItemService = new QuickBooks_IPP_Service_Item();

		// Step 1: look up by original ID (covers local-cache-eviction case).
		$items = $ItemService->query( $Context, $realm, "SELECT Id, Name, Sku, Type FROM Item WHERE Id = '{$stale_qbo_id}'" );
		if ( $items && ! empty( $items ) ) {
			$item   = $items[0];
			$new_id = (int) $this->qbo_clear_braces( $item->getId() );
			if ( $new_id > 0 ) {
				$this->save_qbo_item_local( $new_id, (string) $item->getName(), (string) $item->getSku(), (string) $item->getType() );
				return array( 'itemid' => $new_id, 'product_type' => (string) $item->getType() );
			}
		}

		// Step 2: not found by ID — search by name to locate a merged replacement.
		if ( ! empty( $item_name ) ) {
			global $wpdb;
			$escaped       = str_replace( "'", "\\'", $item_name );
			$items_by_name = $ItemService->query( $Context, $realm, "SELECT Id, Name, Sku, Type FROM Item WHERE Name = '{$escaped}' AND Active = true" );
			if ( $items_by_name && ! empty( $items_by_name ) ) {
				$item   = $items_by_name[0];
				$new_id = (int) $this->qbo_clear_braces( $item->getId() );
				if ( $new_id > 0 ) {
					$this->save_qbo_item_local( $new_id, (string) $item->getName(), (string) $item->getSku(), (string) $item->getType() );
					// Re-map the WC product/variation to the new QBO ID.
					if ( $wc_variation_id > 0 ) {
						$wpdb->update(
							$wpdb->prefix . 'mw_wc_qbo_sync_variation_pairs',
							array( 'quickbook_product_id' => $new_id ),
							array( 'wc_variation_id'      => $wc_variation_id ),
							array( '%d' ),
							array( '%d' )
						);
					} elseif ( $wc_product_id > 0 ) {
						$wpdb->update(
							$wpdb->prefix . 'mw_wc_qbo_sync_product_pairs',
							array( 'quickbook_product_id' => $new_id ),
							array( 'wc_product_id'        => $wc_product_id ),
							array( '%d' ),
							array( '%d' )
						);
					}
					return array( 'itemid' => $new_id, 'product_type' => (string) $item->getType() );
				}
			}
		}

		return null; // Genuinely deleted — caller will fall through to default product.
	}

	//26-05-2017
	public function get_qbo_group_product_details($p_id){
		$return = array();
		$p_id = (int) $p_id;
		if($p_id && $this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;

			$ItemService = new QuickBooks_IPP_Service_Item();
			$sql = "SELECT * FROM Item WHERE Id = '{$p_id}' AND Type = 'Group' ";
			$items = $ItemService->query($Context, $realm, $sql);
			if($items && !empty($items)){
				$item = $items[0];
				//$this->_p($item);
				$return['Id'] = $this->qbo_clear_braces($item->getId());
				$return['Name'] = $item->getName();
				$return['Sku'] = $item->getSku();

				#New
				$return['Description'] = $item->getDescription();

				$buldle_items = array();
				$b_tp = 0;
				
				if($item->countItemGroupDetail() && is_object($item->getItemGroupDetail()) && !empty($item->getItemGroupDetail())){
					$line_count = $item->getItemGroupDetail()->countItemGroupLine();
					//$this->_p($line_count);
					$gi_id_arr = array();
					$gi_tp_arr = array();

					for($i=0;$i<$line_count;$i++){
						$GI = $item->getItemGroupDetail()->getItemGroupLine($i);
						$gi_id = (int) $this->qbo_clear_braces($GI->getItemRef());
						if($gi_id){
							$gi_id_arr[] = $gi_id;
							$gi_tp_arr[] = $GI->getItemRef_type();
						}
					}

					$gi_price_arr = array();
					if(!empty($gi_id_arr) && !empty($gi_tp_arr)){
						$gi_tp_arr = array_unique($gi_tp_arr);
						$gi_tp_str = implode("','", $gi_tp_arr);
						$gi_tp_str = "'".$gi_tp_str."'";

						$gi_id_str = implode("','", $gi_id_arr);
						$gi_id_str = "'".$gi_id_str."'";

						$sql = "SELECT Id,UnitPrice,Type  FROM Item WHERE Id IN({$gi_id_str}) AND Type IN({$gi_tp_str}) ";
						$g_items = $ItemService->query($Context, $realm, $sql);
						//$this->_p($g_items);
						if($g_items && !empty($g_items)){
							foreach($g_items as $gi){
								if($gi->countUnitPrice()){
									$gi_price_arr[(int) $this->qbo_clear_braces($gi->getId())] = $gi->getUnitPrice();
								}
							}
						}
					}

					//$this->_p($gi_price_arr);

					for($i=0;$i<$line_count;$i++){
						$GI = $item->getItemGroupDetail()->getItemGroupLine($i);
						$gi_id = (int) $this->qbo_clear_braces($GI->getItemRef());
						if($gi_id){
							$tbi = array();
							$tbi['ItemRef'] = $gi_id;

							$up = (isset($gi_price_arr[$gi_id]))?$gi_price_arr[$gi_id]:0;
							$tbi['UnitPrice'] = $up;
							$b_tp+=($up*$GI->getQty());

							$tbi['Qty'] = $GI->getQty();
							$tbi['ItemRef_name'] = $GI->getItemRef_name();
							$tbi['ItemRef_type'] = $GI->getItemRef_type();
							$buldle_items[] = $tbi;
						}
					}

				}

				$return['buldle_items'] = $buldle_items;
				$return['b_tp'] = $b_tp;
			}
		}
		return $return;
	}
	
	/**/
	protected function get_woo_child_bundle_line_item_parent_line($qbo_inv_items,$c_bundled_by){
		$p_arr = array();
		if(is_array($qbo_inv_items) && !empty($qbo_inv_items) && !empty($c_bundled_by)){
			foreach($qbo_inv_items as $qi_k => $qbo_item){
				if(isset($qbo_item['bundled_items']) && isset($qbo_item['bundle_cart_key']) && $qbo_item['bundle_cart_key'] == $c_bundled_by){
					return $qbo_item;
				}
			}
		}
		return $p_arr;
	}
	
	public function get_woo_version_number(){
		// If get_plugins() isn't available, require it
		if ( ! function_exists( 'get_plugins' ) )
			require_once( ABSPATH . 'wp-admin/includes/plugin.php' );

			// Create the plugins folder and file variables
		$plugin_folder = get_plugins( '/' . 'woocommerce' );
		$plugin_file = 'woocommerce.php';

		// If the plugin version number is set, return it
		if ( isset( $plugin_folder[$plugin_file]['Version'] ) ) {
			return $plugin_folder[$plugin_file]['Version'];

		} else {
		// Otherwise return null
			return NULL;
		}
	}
	
	public function ord_pmnt_is_mt_ls_check_by_ord_id($order_id){
		$order_id = (int) $order_id;
		if($order_id>0){
			if(!$this->is_pl_res_tml()){return true;}
			
			if ($this->is_hpos_enabled()) {
				// HPOS-compatible implementation
				$order = wc_get_order($order_id);
				if ($order && $order->get_type() === 'shop_order') {
					$pd = $order->get_date_created();
					if (!$pd) { return false; }
					$pd_timestamp = $pd->getTimestamp();
					if ($pd_timestamp < strtotime('-'.$this->get_hd_ldys_lmt().' days')){
						return false;
					} else {
						return true;
					}
				}
			} else {
				// Legacy implementation
				global $wpdb;
				$pa = $this->get_row($wpdb->prepare("SELECT `post_date` FROM {$wpdb->posts} WHERE `post_type` = 'shop_order' AND `ID` = %d ",$order_id));
				if(is_array($pa) && !empty($pa)){
					$pd = $pa['post_date'];
					if(empty($pd)){return false;}
					$pd = strtotime($pd);
					if ($pd < strtotime('-'.$this->get_hd_ldys_lmt().' days')){
						return false;
					}else{
						return true;
					}
				}
			}
		}
		return false;
	}
	
	private function clear_invalid_mappings($type,$loop=false){
		$list_table = '';$it_id_field = '';$it_qb_id_field = '';
		$map_table = '';$mt_id_field = '';$mt_qb_id_field = '';
		
		switch ($type) {
			case "product":
				$list_table = 'mw_wc_qbo_sync_qbo_items';
				$map_table = 'mw_wc_qbo_sync_product_pairs';
				
				$it_qb_id_field = 'itemid';
				$mt_qb_id_field = 'quickbook_product_id';
				
				$it_id_field = 'ID';
				
				break;
			case "variation":
				$list_table = 'mw_wc_qbo_sync_qbo_items';
				$map_table = 'mw_wc_qbo_sync_variation_pairs';
				
				$it_qb_id_field = 'itemid';
				$mt_qb_id_field = 'quickbook_product_id';
				
				$it_id_field = 'ID';
				
				break;
			case "customer":
				$list_table = 'mw_wc_qbo_sync_qbo_customers';
				$map_table = 'mw_wc_qbo_sync_customer_pairs';
				
				$it_qb_id_field = 'qbo_customerid';
				$mt_qb_id_field = 'qbo_customerid';
				
				break;
			case "vendor":
				$list_table = 'mw_wc_qbo_sync_qbo_vendors';
				$map_table = 'mw_wc_qbo_sync_vendor_pairs';
				
				$it_qb_id_field = 'qbo_vendorid';
				$mt_qb_id_field = 'qbo_vendorid';
				
				break;
			case "paymentmethod":
				
				break;
			default:
				
		}
		
		if($list_table!='' && $map_table!='' && $it_qb_id_field!='' && $mt_qb_id_field!=''){
			global $wpdb;
			$list_table = $wpdb->prefix.$list_table;
			$map_table = $wpdb->prefix.$map_table;
			
			if(empty($it_id_field)){
				$it_id_field = 'id';
			}
			
			if(empty($mt_id_field)){
				$mt_id_field = 'id';
			}
			
			if($loop){
				return $this->clear_invalid_mappings_by_loop($list_table,$map_table,$it_id_field,$mt_id_field,$it_qb_id_field,$mt_qb_id_field);
			}
			
			/*
			$sq = " SELECT `{$it_qb_id_field}` FROM {$list_table} ";
			$q = " DELETE FROM {$map_table} WHERE `{$mt_qb_id_field}` NOT IN ({$sq}) ";
			*/
			
			$sq = "SELECT `{$it_qb_id_field}` FROM {$list_table} WHERE {$list_table}.{$it_qb_id_field} = {$map_table}.{$mt_qb_id_field}";
			$q = "DELETE FROM {$map_table} WHERE NOT EXISTS ({$sq}); ";
			$wpdb->query($q); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return true;
		}
	}	
	
	private function clear_invalid_mappings_by_loop($list_table,$map_table,$it_id_field,$mt_id_field,$it_qb_id_field,$mt_qb_id_field){
		global $wpdb;
		$map_data = $this->get_data("SELECT `" . esc_sql($mt_id_field) . "` , `" . esc_sql($mt_qb_id_field) . "` FROM " . esc_sql($map_table));
		$tot_deleted = 0;
		if(is_array($map_data) && !empty($map_data)){
			foreach($map_data as $md){
				$mt_id_val = (int) $md[$mt_id_field];
				$mt_qb_val = $md[$mt_qb_id_field];
				$ld = $this->get_row($wpdb->prepare("SELECT `" . esc_sql($it_id_field) . "` FROM " . esc_sql($list_table) . " WHERE `" . esc_sql($it_qb_id_field) . "` !='' AND `" . esc_sql($it_qb_id_field) . "` = %s ",$mt_qb_val));
				if(empty($ld)){
					$wpdb->query($wpdb->prepare("DELETE FROM `" . esc_sql($map_table) . "` WHERE `" . esc_sql($mt_id_field) . "` = %d AND `" . esc_sql($mt_qb_id_field) . "` = %s ",$mt_id_val,$mt_qb_val));
					$tot_deleted++;
				}
			}
		}
		return $tot_deleted;
	}
	
	public function clear_customer_invalid_mappings(){
		return $this->clear_invalid_mappings('customer');
	}
	
	public function clear_vendor_invalid_mappings(){
		return $this->clear_invalid_mappings('vendor');
	}
	
	public function clear_product_invalid_mappings(){
		return $this->clear_invalid_mappings('product');
	}
	
	public function clear_variation_invalid_mappings(){
		return $this->clear_invalid_mappings('variation');
	}

	public function get_log_qbo_view_link($data){
		$qb_view_link = '';
		if(is_array($data) && !empty($data)){
			$qb_view_items = array();
			$qb_view_items[] = 'Customer';
			$qb_view_items[] = 'Invoice';
			$qb_view_items[] = 'Payment';

			$qb_view_items[] = 'Journal Entry';
			$qb_view_items[] = 'Deposit';
			$qb_view_items[] = 'Refund';

			$qb_view_items[] = 'Product';
			$qb_view_items[] = 'Category';

			$is_sandbox_con = ($this->get_option('mw_wc_qbo_sync_sandbox_mode')=='yes')?true:false;
			$qbo_url = ($is_sandbox_con)?'https://sandbox.qbo.intuit.com/app/':'https://qbo.intuit.com/app/';

			$is_import_row = strpos($data['log_title'],'Webhook')!==false || strpos($data['log_title'],'Import')!==false;

			if(in_array($data['log_type'],$qb_view_items) && $data['success']==1){
				$chk_extra_options = !$is_import_row;

				if(strpos($data['details'],'ID is #')!==false && $chk_extra_options){
					$qbo_id_arr = explode('ID is #', $data['details']);
					$qbo_id = (int) end($qbo_id_arr);
					if($qbo_id>0){
						switch ($data['log_type']) {
							case "Customer":
								$qb_view_link = $qbo_url.'customerdetail?nameId='.$qbo_id;
								break;
							case "Invoice":
								if(strpos($data['details'],'SalesReceipt')!==false){
									$qb_view_link = $qbo_url.'salesreceipt?txnId='.$qbo_id;
								}else{
									$qb_view_link = $qbo_url.'invoice?txnId='.$qbo_id;
								}
								break;
							case "Payment":
								$qb_view_link = $qbo_url.'recvpayment?txnId='.$qbo_id;
								break;

							case "Journal Entry":
								$qb_view_link = $qbo_url.'journal?txnId='.$qbo_id;
								break;

							case "Refund":
								$qb_view_link = $qbo_url.'refundreceipt?txnId='.$qbo_id;
								break;

							case "Deposit":
								$qb_view_link = $qbo_url.'deposit?txnId='.$qbo_id;
								break;

							case "Product":
								$qb_view_link = $qbo_url.'items';
								break;

							case "Category":
								$qb_view_link = $qbo_url.'categories';
								break;

							default:

						}
					}
				}
			}

			// For Invoice/Payment error rows, look up the QB transaction ID from order meta so
			// the user can navigate to the QB object that caused the error (e.g. an update failure).
			if($qb_view_link==='' && $data['success']==0 && !$is_import_row
				&& in_array($data['log_type'], array('Invoice','Payment'), true)){
				$wc_id = 0;
				if(preg_match('/#(\d+)/', (string) $data['log_title'], $m)){
					$wc_id = (int) $m[1];
				}
				if($wc_id > 0){
					$qbo_txn_id = (int) trim((string) $this->get_order_meta_hpos($wc_id,'_mw_qbo_sync_qbo_inv_id',true));
					if($qbo_txn_id > 0){
						if($data['log_type']==='Invoice'){
							// Determine if this order was synced as a SalesReceipt or Invoice.
							$ord_details = $this->get_order_meta_hpos($wc_id,'_mw_qbo_sync_ord_details',true);
							$ord_details = is_array($ord_details) ? $ord_details : maybe_unserialize($ord_details);
							$sync_as = is_array($ord_details) ? ($ord_details['sync_as'] ?? '') : '';
							if($sync_as==='SalesReceipt'){
								$qb_view_link = $qbo_url.'salesreceipt?txnId='.$qbo_txn_id;
							}else{
								$qb_view_link = $qbo_url.'invoice?txnId='.$qbo_txn_id;
							}
						} else {
							$qb_view_link = $qbo_url.'recvpayment?txnId='.$qbo_txn_id;
						}
					}
				}
			}

			if($qb_view_link!=''){
				$qb_view_link = '<a target="_blank" class="lg_qb_view mqls-qb mqls-logo" href="'.$qb_view_link.'" title="View in QuickBooks Online"><img src="'.esc_url( plugins_url('myworks-woo-sync-for-quickbooks-online/admin/image/quickbooks-logo.svg') ).'" alt="View in QuickBooks Online" /></a>';
			}
		}
		return $qb_view_link;
	}

	/**
	 * Resolve the WooCommerce view target + retry info for a log row (issue #362).
	 *
	 * Parses the WooCommerce id from the log text, then VALIDATES it against a real
	 * object before exposing any action, so an icon is never wrong-targeted or broken.
	 * WooCommerce links are built with core methods, so they work in BOTH HPOS and
	 * legacy (non-HPOS) modes. Import/webhook/pull rows are skipped (their first "#id"
	 * is the QuickBooks id, not WooCommerce).
	 *
	 * @param array $data A single mw_wc_qbo_sync_log row.
	 * @return array { is_error, wc_view_url, wc_view_label, retry_item_type, retry_id }
	 */
	public function get_log_action_data($data){
		$out = array(
			'is_error'        => false,
			'wc_view_url'     => '',
			'wc_view_label'   => '',
			'retry_item_type' => '',
			'retry_id'        => 0,
		);
		if(!is_array($data) || empty($data)){
			return $out;
		}

		$log_type = isset($data['log_type'])  ? (string) $data['log_type']  : '';
		$title    = isset($data['log_title']) ? (string) $data['log_title'] : '';
		$details  = isset($data['details'])   ? (string) $data['details']   : '';
		$out['is_error'] = (isset($data['success']) && (int) $data['success'] === 0);

		// Only push/export rows expose the WooCommerce id first. Skip import/webhook/pull
		// rows, where the leading "#id" is the QuickBooks id.
		$is_import = $this->start_with($title,'Import')
			|| stripos($title,'Webhook') !== false
			|| stripos($details,'has been imported') !== false;
		if($is_import){
			// Import Payment Error where the status update failed after a WC order was already matched:
			// the WC order DB id is embedded in details as [wc_id:NNNN] at log-write time.
			if($out['is_error'] && $log_type === 'Payment'
				&& preg_match('/\[wc_id:(\d+)\]/', $details, $dm)){
				$wc_id = (int) $dm[1];
				$order = wc_get_order($wc_id);
				if($order && is_a($order,'WC_Order')){
					$out['wc_view_url']   = $order->get_edit_order_url();
					$out['wc_view_label'] = 'WooCommerce Order';
				}
			}
			return $out;
		}

		// Parse the WooCommerce id from the TITLE only (first "#<digits>"). Every push log title
		// carries the WooCommerce id first (e.g. "Export Order #123", "Export Product #45",
		// "Export Refund #7 Order #123"). The details field's trailing "#id" is the QuickBooks id,
		// so we never read from it. Titles without a numeric id (e.g. "Export Customer/Guest", or a
		// non-numeric custom order number like #ORD-7) yield no id and the row simply gets no action.
		$wc_id = 0;
		if(preg_match('/#(\d+)/', $title, $m)){
			$wc_id = (int) $m[1];
		}
		if(!$wc_id){
			return $out;
		}

		switch($log_type){
			case 'Customer':
				if(get_user_by('id',$wc_id)){
					$out['wc_view_url']     = get_edit_user_link($wc_id);
					$out['wc_view_label']   = 'WooCommerce Customer';
					$out['retry_item_type'] = 'customer';
					$out['retry_id']        = $wc_id;
				}
				break;

			case 'Product':
				$p = get_post($wc_id);
				if($p && in_array($p->post_type, array('product','product_variation'), true)){
					$out['wc_view_url']     = get_edit_post_link($wc_id, '');
					$out['wc_view_label']   = 'WooCommerce Product';
					$out['retry_item_type'] = ($p->post_type === 'product_variation') ? 'variation' : 'product';
					$out['retry_id']        = $wc_id;
				}
				break;

			case 'Invoice': // WooCommerce order
				$order = wc_get_order($wc_id);
				if($order && is_a($order,'WC_Order')){
					$out['wc_view_url']     = $order->get_edit_order_url(); // HPOS + legacy safe
					$out['wc_view_label']   = 'WooCommerce Order';
					$out['retry_item_type'] = 'invoice';
					$out['retry_id']        = $wc_id;
				}
				break;

			case 'Refund':
				$refund = wc_get_order($wc_id);
				if($refund){
					$parent = $refund->get_parent_id() ? wc_get_order($refund->get_parent_id()) : false;
					if($parent && is_a($parent,'WC_Order')){
						$out['wc_view_url']   = $parent->get_edit_order_url();
						$out['wc_view_label'] = 'WooCommerce Order';
					}
				}
				break; // no retry: refund retry path is not safely reusable here

			case 'Payment':
				// Note #4: payment logs reference the order; view the order. No retry
				// (sync-window payment branch keys off the payment meta id, not the order id).
				$order = wc_get_order($wc_id);
				if($order && is_a($order,'WC_Order')){
					$out['wc_view_url']   = $order->get_edit_order_url();
					$out['wc_view_label'] = 'WooCommerce Order';
				}
				break;
		}

		return $out;
	}

	public function get_push_qbo_view_href($type,$qbo_id){
		$qb_view_link = 'javascript:void(0);';
		$type = (string) $type;
		$qbo_id = (int) $qbo_id;
		$is_sandbox_con = ($this->get_option('mw_wc_qbo_sync_sandbox_mode')=='yes')?true:false;
		$qbo_url = ($is_sandbox_con)?'https://sandbox.qbo.intuit.com/app/':'https://qbo.intuit.com/app/';
		$qb_view_items = array();
		switch ($type) {
			case "Customer":
				$qb_view_link = $qbo_url.'customerdetail?nameId='.$qbo_id;
				break;

			case "Invoice":
				$qb_view_link = $qbo_url.'invoice?txnId='.$qbo_id;
				break;

			case "SalesReceipt":
				$qb_view_link = $qbo_url.'salesreceipt?txnId='.$qbo_id;
				break;

			case "Payment":
				$qb_view_link = $qbo_url.'recvpayment?txnId='.$qbo_id;
				break;
				
			case "Refund":
				$qb_view_link = $qbo_url.'refundreceipt?txnId='.$qbo_id;
				break;
			
			default:
		}
		return $qb_view_link;
	}
	public function get_menu_queue_count(){
		global $wpdb;
		$cq = "SELECT COUNT(*) FROM `{$wpdb->prefix}mw_wc_qbo_sync_real_time_sync_queue` WHERE `id` >0 AND `run` = 0 "; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_var($cq); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
	
	public function get_qsmd_msg(){
		return __('Plesae resume realtime sync from the plugin dashboard page to enable settings changes','mw_wc_qbo_sync');
	}
	
	public function is_shop_manager() {
		$user = wp_get_current_user();
		if ( is_array($user) && isset( $user['roles'][0] ) && $user['roles'][0] == 'shop_manager' ) {
			return true;
		} else {
			return false;
		}
	}
	
	public function is_wq_vendor_pm_enable(){
		if($this->is_plugin_active('atum-stock-manager-for-woocommerce') && $this->option_checked('mw_wc_qbo_sync_compt_np_wuqbovendor_ms') && !empty($this->get_option('mw_wc_qbo_sync_compt_np_wuqbovendor_wcur'))){
			return true;
		}
		return false;
	}
	
	public function get_atum_supplier_dtls_from_wc_vendor_usr_id($id=0,$ext_d=false){
		$id = intval($id);
		if($id>0){
			global $wpdb;
			$smd = $this->get_row($wpdb->prepare("SELECT `post_id` FROM {$wpdb->postmeta} WHERE `meta_key` = '_default_settings_assigned_to' AND `meta_value` = %s ",$id));
			$supplier_id = 0;
			if(is_array($smd) && !empty($smd)){
				$supplier_id = $smd['post_id'];
			}
			
			if($supplier_id>0){
				$sd = $this->get_row($wpdb->prepare("SELECT ID,post_title FROM {$wpdb->posts} WHERE ID = %d AND `post_type` = 'atum_supplier' ",$supplier_id));
				if($ext_d && is_array($sd) && !empty($sd)){
					$sd_m = get_post_meta($supplier_id);
					if(is_array($sd_m) && !empty($sd_m)){
						$sd['_default_settings_location'] = (isset($sd_m['_default_settings_location'][0]))?$sd_m['_default_settings_location'][0]:'';
					}
				}
				return $sd;
			}
		}	
	}
	
	public function get_n_cam_wf_list(){
		return array(
			'user_email' => 'Email',
			'user_login' => 'Username',
			'display_name' => 'Display Name',
			'first_name_last_name' => 'First Name + Last Name',
			//'first_name' => 'First Name',
			'last_name' => 'Last Name',
			'billing_company' => 'Company Name',
		);
	}
	
	public function get_n_cam_qf_list(){
		return array(
			'email' => 'Email',
			'dname' => 'Display Name',
			'first_last' => 'First Name + Last Name',
			//'first' => 'First Name',
			'last' => 'Last Name',
			'company' => 'Company Name',
		);
	}
	
	public function get_n_pam_wf_list(){
		return array(
			'name' => 'Name',
			'sku' => 'SKU',
			'mpn' => 'MPN',
		);
	}
	
	// No MPN here. QuickBooks Online has no manufacturer part number field, so the cached
	// mpn column is always empty and matching on it could only ever find nothing. A merchant
	// who keeps part numbers in QuickBooks puts them in the SKU field, which is already an
	// option, and Settings > Product decides which WooCommerce field feeds it. Refs #464
	public function get_n_pam_qf_list(){
		return array(
			'name' => 'Name',
			'sku' => 'SKU',
		);
	}
	
	public function get_n_vam_wf_list(){
		return array(
			'name' => 'Name',
			'sku' => 'SKU',
			'mpn' => 'MPN',
		);
	}
	
	// No MPN, for the reason given on get_n_pam_qf_list(). Refs #464
	public function get_n_vam_qf_list(){
		return array(
			'name' => 'Name',
			'sku' => 'SKU',
		);
	}
	
	public function get_string_between($string, $start, $end){
		$string = ' ' . $string;
		$ini = strpos($string, $start);
		if ($ini == 0) return '';
		$ini += strlen($start);
		$len = strpos($string, $end, $ini) - $ini;
		return substr($string, $ini, $len);
	}
	
	public function get_string_after($string, $start){
		$arr = explode($start, $string);
		if(is_array($arr) && isset($arr[1])){
			return $arr[1];
		}
		return '';
	}
	
	/**/
	public function get_osl_sm_val($prm=array()){
		$stk = base64_decode('T3JkZXJBZGQ=');
		$sl_okv = base64_decode('bXdfd2NfcWJvX3N5bmNfaW1wX29zbGNkX2RjYQ==');		
		$oslcd = get_option($sl_okv);
		
		$cy = $this->now('Y');
		$cm = $this->now('F');
		
		if(is_array($oslcd) && !empty($oslcd)){
			if(isset($oslcd[$cy]) && is_array($oslcd)){
				if(isset($oslcd[$cy][$cm]) && is_array($oslcd[$cy][$cm])){
					if(isset($oslcd[$cy][$cm][$stk]) && (int) $oslcd[$cy][$cm][$stk] > 0){
						$e_scv = (int) $oslcd[$cy][$cm][$stk];
						return $e_scv;
					}
				}
			}
		}
		return 0;
	}
	
	public function get_osl_lp_count($prm=array()){
		$osl_pm_v = 20;
		if($this->is_plg_lc_p_r()){
			$osl_pm_v = 60;
		}
		
		if($this->is_plg_lc_p_g()){
			$osl_pm_v = 300;
		}

		if($this->is_plg_lc_p_s()){
			$osl_pm_v = 1000;
		}

		return $osl_pm_v;
	}
	
	public function lp_chk_osl_allwd($prm=array()){
		if(!$this->is_plg_lc_p_sr()){
			$e_scv = (int) $this->get_osl_sm_val();
			$osl_pm_v = $this->get_osl_lp_count();							
			if($e_scv >= $osl_pm_v){
				return false;
			}
		}
		return true;
	}
	
	private function set_imp_sync_data($prm=array()){
		/*
		if(is_array($prm) && isset($prm['stk']) && !empty($prm['stk'])){
			$stk = base64_decode($prm['stk']);
		}else{
			$stk = base64_decode('T3JkZXJBZGQ=');
		}
		*/
		
		$E_ID = 0;
		if(is_array($prm) && isset($prm['ID']) && (int) $prm['ID'] > 0){
			$E_ID = (int) $prm['ID'];
		}
		
		$stk = base64_decode('T3JkZXJBZGQ=');
		
		$sl_okv = base64_decode('bXdfd2NfcWJvX3N5bmNfaW1wX29zbGNkX2RjYQ==');		
		$oslcd = get_option($sl_okv);
		
		$cy = $this->now('Y');
		$cm = $this->now('F');		
		//
		
		$keep_p_ym_d = false;
		
		if(is_array($oslcd) && !empty($oslcd)){
			#New
			if(!$keep_p_ym_d){
				foreach($oslcd as $y => $d){
					if($y != $cy){
						unset($oslcd[$y]);
					}else{
						if(isset($oslcd[$y]) && !empty($oslcd[$y])){
							foreach($oslcd[$y] as $m => $d){
								if($m != $cm){
									unset($oslcd[$cy][$m]);
								}
							}
						}
					}
				}
			}
			
			$e_scv_inc = false;
			if(isset($oslcd[$cy]) && is_array($oslcd)){
				if(isset($oslcd[$cy][$cm]) && is_array($oslcd[$cy][$cm])){
					if(isset($oslcd[$cy][$cm][$stk]) && (int) $oslcd[$cy][$cm][$stk] > 0){
						$ii_cv = true;						
						if($E_ID > 0 && isset($oslcd[$cy][$cm][$stk.'_IDs'])){
							$stk_id_arr = $oslcd[$cy][$cm][$stk.'_IDs'];
							if(is_array($stk_id_arr) && in_array($E_ID,$stk_id_arr)){
								$ii_cv = false;
							}else{
								$stk_id_arr[] = $E_ID;
								$oslcd[$cy][$cm][$stk.'_IDs'] = $stk_id_arr;
							}
						}
						
						if($ii_cv){
							$e_scv = (int) $oslcd[$cy][$cm][$stk];
							$e_scv++;
							$oslcd[$cy][$cm][$stk] = $e_scv;
						}
						
						$e_scv_inc = true;
					}
				}
			}
			
			if(!$e_scv_inc){
				$oslcd[$cy][$cm][$stk] = 1;				
			}
			
			if($E_ID > 0 && !isset($oslcd[$cy][$cm][$stk.'_IDs'])){
				$oslcd[$cy][$cm][$stk.'_IDs'] = array($E_ID);
			}
		}else{
			$oslcd = array();
			$oslcd[$cy] = array(
				$cm => array(
					$stk => 1,
				),
			);
			
			if($E_ID > 0 ){
				$oslcd[$cy][$cm][$stk.'_IDs'] = array($E_ID);
			}			
		}
		
		update_option($sl_okv,$oslcd,false);
	}
	
	public function log_page_msg_col_output($l_row){
		$l_msg = '';
		$oth_arr = array();
		if(is_array($l_row) && isset($l_row['details'])){
			$is_error = (!$l_row['success'])?true:false;
			
			$l_type = $l_row['log_type'];
			$l_title  = $l_row['log_title'];
			
			if(!empty($l_row['details'])){
				$lm_tmp = trim($l_row['details']);
				//$lm_arr = preg_split('/\s+/', $lm_tmp);
				$lm_arr = explode(' ',$lm_tmp);
				
				/*
				if(isset($_GET['debug'])){echo '<tr><td colspan="5">';$this->_p($lm_arr);echo '</td></tr>';}
				*/
				
				$lm_arr_m = array();
				if(is_array($lm_arr) && !empty($lm_arr)){
					$lm_arr_count = count($lm_arr);
					//
					$ni_push = ['Invoice','Payment','Customer','Vendor','Product'];
					$ni_pull = ['Product','Inventory'];
					
					foreach($lm_arr as $lm_ak => $lm_av){						
						if(!$is_error && !empty($l_type)){							
							if(in_array($l_type,$ni_push) && !$this->start_with($l_title,'Import')){
								$is_update = $this->start_with($l_title,'Update');
								if($lm_ak == 1){									
									if($this->start_with($lm_av,'#')){										
										$lm_av = '<span class="lm_wid">'.$lm_av.'</span>';
									}
								}
								
								if($lm_ak == $lm_arr_count-1){
									if($this->start_with($lm_av,'#')){
										$lm_av = '<span class="lm_qid">'.$lm_av.'</span>';
									}
								}
							}							
							
							if(in_array($l_type,$ni_pull) && !$this->start_with($l_title,'Import')){
								if($lm_ak == 1 || ($l_type == 'Inventory' && $lm_ak == 2)){									
									if($this->start_with($lm_av,'#')){										
										$lm_av = '<span class="lm_qid">'.$lm_av.'</span>';
									}
								}
								
								if($lm_ak == $lm_arr_count-1){
									if($this->start_with($lm_av,'#')){
										$lm_av = '<span class="lm_wid">'.$lm_av.'</span>';
									}
								}
							}
							
							/**/
							if($l_type == 'Deposit' && $this->start_with($lm_tmp,'Created Deposit with')){
								if($this->start_with($lm_av,'#') && isset($lm_arr[$lm_ak-1]) && $lm_arr[$lm_ak-1] == 'ID' && isset($lm_arr[$lm_ak-2]) && $lm_arr[$lm_ak-2] == 'Deposit' && isset($lm_arr[$lm_ak-3]) && $lm_arr[$lm_ak-3] == 'QuickBooks'){
									$lm_av_nl_av = $lm_av;
									$lm_av_nl_arr = explode(PHP_EOL,$lm_av);									
									if(is_array($lm_av_nl_arr) && count($lm_av_nl_arr) == 2 && $lm_av_nl_arr[1] == 'WooCommerce'){
										$lm_av = '<span class="lm_qid">'.$lm_av_nl_arr[0].'</span>'. PHP_EOL . $lm_av_nl_arr[1];
									}									
								}
							}
							
							/**/
							if($l_type == 'Cron' && $l_title == 'Quick Refresh Sync' && $this->start_with($lm_tmp,'Quick Refresh Sync Started')){
								$lm_av_nl_av = $lm_av;
								$lm_av_nl_arr = explode(PHP_EOL,$lm_av);
								if(is_array($lm_av_nl_arr) && count($lm_av_nl_arr) == 2 && ($lm_av_nl_arr[1] == 'Total' || $lm_av_nl_arr[1] == 'Quick')){
									if(is_numeric($lm_av_nl_arr[0])){
										$lm_av = '<b class="noi">'.$lm_av_nl_arr[0].'</b>'. PHP_EOL . $lm_av_nl_arr[1];
									}
								}								
							}
							
						}
						
						if($is_error && !empty($l_type)){							
							$error_code = '';
							$lm_av_nl_av = $lm_av;
							
							$lm_av_nl_arr = explode(PHP_EOL,$lm_av);							
							if($l_type == 'Deposit' && is_array($lm_av_nl_arr) && count($lm_av_nl_arr) == 2){
								$lm_av_nl_av = $lm_av_nl_arr[1];
							}
							
							if($this->start_with($lm_av_nl_av,'Error:') && substr($lm_av_nl_av, -1) == ':'){
								$lm_av_nxt = (isset($lm_arr[$lm_ak+1]))?$lm_arr[$lm_ak+1]:'';								
								if(!empty($lm_av_nxt) && $this->start_with($lm_av_nxt,'[')){
									$ec_arr = explode(':',$lm_av);
									//$this->_p($ec_arr);
									if(is_array($ec_arr) && count($ec_arr) == 3 && !empty($ec_arr[1]) && is_numeric($ec_arr[1])){
										$error_code = $ec_arr[1];
										$oth_arr['error_code'] = $error_code;
										$oth_arr['error_code_url'] = 'https://developer.intuit.com/docs/00_quickbooks_online/2_build/20_explore_the_quickbooks_online_api/error_codes';
									}
								}
							}
						}
						//https://developer.intuit.com/docs/00_quickbooks_online/2_build/20_explore_the_quickbooks_online_api/error_codes
						$lm_arr_m[$lm_ak] = $lm_av;
					}
				}
				
				/*
				if(isset($_GET['debug'])){echo '<tr><td colspan="5">';$this->_p($oth_arr);echo '</td></tr>';}
				if(isset($_GET['debug'])){echo '<tr><td colspan="5">';$this->_p($lm_arr_m);echo '</td></tr>';}
				*/
				
				$l_msg = implode(' ',$lm_arr_m);
				
				/**/
				if(!$is_error){
					if($l_type == 'Deposit' && $this->start_with($lm_tmp,'Created Deposit with')){
						$woi = $this->get_string_between($l_msg,'WooCommerce Orders Included: ','WooCommerce Payments Included: ');
						$wpi = $this->get_string_after($l_msg,'WooCommerce Payments Included: ');						
						
						$woi_n = '';
						$wpi_n = '';
						
						if(!empty($woi)){
							$woi_a = explode(', ',$woi);
							if(is_array($woi_a) && !empty($woi_a)){
								$woi_a = array_map(
								function ($oi) {
									if($this->start_with($oi,'#')){
										return '<span class="lm_wid ord">'.$oi.'</span>';
									}
								}
								, $woi_a
								);
								
								$woi_n = implode(', ',$woi_a);
								$l_msg = str_replace($woi,$woi_n,$l_msg);
							}							
						}
						
						if(!empty($wpi)){
							$wpi_a = explode(', ',$wpi);
							if(is_array($wpi_a) && !empty($wpi_a)){
								$wpi_a = array_map(
								function ($pi) {
									if($this->start_with($pi,'#')){
										return '<span class="lm_wid pmnt">'.$pi.'</span>';
									}
								}
								, $wpi_a
								);
								
								$wpi_n = implode(', ',$wpi_a);
								$l_msg = str_replace($wpi,$wpi_n,$l_msg);
							}							
						}
					}
				}
			}
			
			//$l_msg = $l_row['details'];
			$l_msg = nl2br(stripslashes($l_msg));
		}
		
		return array('details'=>$l_msg,'oth'=>$oth_arr);
	}
	
	public function get_order_base_currency_total_from_order_id($order_id){
		$o_tot = 0;
		$order_id = (int) $order_id;
		$order = $this->is_hpos_enabled() ? wc_get_order($order_id) : get_post($order_id);
		if($order && $order_id>0){
			$od = $this->get_wc_order_details_from_order($order_id,$order);
			if(is_array($od) && !empty($od)){
				if(isset($od['qbo_inv_items']) && is_array($od['qbo_inv_items']) && !empty($od['qbo_inv_items'])){
					foreach($od['qbo_inv_items'] as $oi){
						$o_tot+= floatval($oi['line_subtotal_base_currency']);
						//$o_tot+= $oi['line_total_base_currency'];						
					}
				}
				
				if(isset($od['tax_details']) && is_array($od['tax_details']) && !empty($od['tax_details'])){
					foreach($od['tax_details'] as $oi){
						$o_tot+= floatval($oi['tax_amount_base_currency']);
						$o_tot+= floatval($oi['shipping_tax_amount_base_currency']);
					}
				}
				
				if(isset($od['used_coupons']) && is_array($od['used_coupons']) && !empty($od['used_coupons'])){
					foreach($od['used_coupons'] as $uc){
						if(isset($uc['discount_amount_base_currency'])){
							$o_tot-= floatval($uc['discount_amount_base_currency']);
						}
						
						if(isset($uc['[discount_amount_tax_base_currency'])){
							$o_tot-= floatval($uc['[discount_amount_tax_base_currency']);
						}
					}
				}
				
				$o_tot+= floatval($od['_order_shipping_base_currency']);
				
				//$o_tot-= $od['_order_shipping_tax_base_currency'];
				
				//$o_tot-= $od['_cart_discount_base_currency'];
				
				$o_tot = $this->qbo_limit_decimal_points($o_tot);
			}
		}
		return $o_tot;
	}
	
	public function Fix_All_WooCommerce_Variations_Names(){
		/*Disabled*/
		return 0;
		
		global $wpdb;
		$sql = "
			SELECT p.ID, p.post_title AS name, p.post_parent as parent_id, p1.post_title AS parent_name
			FROM ".$wpdb->posts." p
			LEFT JOIN " . $wpdb->posts . " p1 ON p.post_parent = p1.ID			
			WHERE p.post_type =  'product_variation'
			AND p1.post_title != ''
			AND (p.post_title = '' OR p.post_title = p1.post_title)
			AND p.post_status NOT IN('trash','auto-draft','inherit')
			ORDER BY p.ID ASC
		";
		//echo $sql;
		$v_list = $this->get_data($sql);
		//$this->_p($v_list);
		$total_v_name_changed = 0;
		if(is_array($v_list) && !empty($v_list)){
			foreach($v_list as $vl_d){
				$v_name_suffix = '';
				$ID = intval($vl_d['ID']);
				$p_id = (int) $vl_d['parent_id'];
				$_product_attributes_a = get_post_meta($p_id,'_product_attributes',true);
				//$this->_p($_product_attributes_a);
				if(is_array($_product_attributes_a) && !empty($_product_attributes_a)){
					$vm_sql = "
						SELECT `meta_key` , `meta_value` FROM {$wpdb->postmeta} 
						WHERE `post_id` = {$ID}
						AND meta_key LIKE 'attribute_%%'
					";
					$vm_list = $this->get_data($vm_sql);
					//$this->_p($vm_list);
					if(is_array($vm_list) && !empty($vm_list)){
						foreach($vm_list as $vmk => $vmv){
							if (substr($vmv['meta_key'], 0, strlen('attribute_')) == 'attribute_') {
								$att_key = substr($vmv['meta_key'], strlen('attribute_'));
								$att_val = $vmv['meta_value'];
								if(!empty($att_key) && isset($_product_attributes_a[$att_key])){
									if($vmk == 0){
										$v_name_suffix.= ' - '.$att_val;
									}else{
										$v_name_suffix.= ', '.$att_val;
									}
								}
							}							
						}
					}
				}
				
				//$this->_p($v_name_suffix);
				if(!empty($v_name_suffix)){
					$new_variation_name = $vl_d['parent_name'] . $v_name_suffix;
					//$this->_p($new_variation_name);
					//wp_update_post
					$vnu_sql = $wpdb->prepare("UPDATE {$wpdb->posts} SET `post_title` = %s WHERE `ID` = %d AND `post_type` = 'product_variation' ",$new_variation_name,$ID); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					//echo $vnu_sql;
					$wpdb->query($vnu_sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$total_v_name_changed++;
				}
			}
		}
		
		if($total_v_name_changed>0){			
			$this->save_log('Variations Name Update','Number of variations name updated: '.$total_v_name_changed,'Variation_NU',1,true,'Update');
		}
		
		return $total_v_name_changed;
	}
	
	public function qbo_limit_decimal_points($amount,$dp=2){
		$amount = trim($amount);
		$dp = (int) $dp;
		if ($amount!='' && $d_pos = strpos($amount, '.') !== false && $dp>0) {
			$a_dp = substr($amount, $d_pos+1);
			if(strlen($a_dp) > $dp){
				$amount = number_format((float)$amount, 2, '.', '');
			}
		}
		return $amount;
	}
	
	public function bcdiv_m($_ro, $_lo, $_scale=0) {
		return round($_ro/$_lo, $_scale);
	}	
	
	public function trim_after_decimal_place($amount,$dp=2){
		$amount = trim($amount);
		$dp = (int) $dp;		
		if ($amount!='' && $d_pos = strpos($amount, '.') !== false && $dp>0) {
			$a_dp = strlen(substr(strrchr($amount, "."), 1));
			if($a_dp > $dp){
				$amount = floatval($amount);
				/*
				if(!function_exists(bcdiv)){
					$amount = $this->bcdiv_m($amount, 1, $dp);
				}else{
					$amount = bcdiv($amount, 1, $dp);
				}
				*/
				
				$amount = $this->bcdiv_m($amount, 1, $dp);			
			}
		}		
		return $amount;
	}
	
	public function wacs_base_cur_enabled(){
		if($this->is_plugin_active('woocommerce-aelia-currencyswitcher')){
			if($this->option_checked('mw_wc_qbo_sync_wacs_base_cur_support')){
				return true;
			}			
		}
		return false;
	}
	
	public function get_qbo_bundle_sub_item_desc_from_woo($bsi_id,$bsi_desc){
		$w_bsi_desc = '';
		$bsi_id = intval($bsi_id);
		if($bsi_id > 0){
			global $wpdb;
			
			$map_data = $this->get_row($wpdb->prepare("SELECT `wc_product_id` FROM `".$wpdb->prefix."mw_wc_qbo_sync_product_pairs` WHERE `quickbook_product_id` = %d AND `wc_product_id` > 0 ",$bsi_id));			
			
			$is_variation = false;
			if(empty($map_data)){				
				$map_data = $this->get_row($wpdb->prepare("SELECT `wc_variation_id` FROM `".$wpdb->prefix."mw_wc_qbo_sync_variation_pairs` WHERE `quickbook_product_id` = %d AND `wc_variation_id` > 0 ",$bsi_id));
				$is_variation = true;
			}
			
			//
			$inv_sr_qb_lid_val = $this->get_option('mw_wc_qbo_sync_inv_sr_qb_lid_val');
			
			$wc_product_id = 0;
			$wc_variation_id = 0;
			
			if(empty($map_data)){
				if($inv_sr_qb_lid_val == 'no_desc'){
					return '';
				}
				return $bsi_desc;
			}
			
			if($is_variation){
				$wc_variation_id = $map_data['wc_variation_id'];
			}else{
				$wc_product_id = $map_data['wc_product_id'];
			}
			
			/**/
			if($inv_sr_qb_lid_val == 'woo_pv_sdc'){
				if($wc_variation_id > 0){
					$w_bsi_desc = $this->get_field_by_val($wpdb->posts,'post_excerpt','ID',$wc_variation_id);					
				}else{
					$w_bsi_desc = $this->get_field_by_val($wpdb->posts,'post_excerpt','ID',$wc_product_id);
				}				
			}else{
				if($wc_variation_id > 0){
					$w_bsi_desc = $this->get_field_by_val($wpdb->posts,'post_title','ID',$wc_variation_id);					
				}else{
					$w_bsi_desc = $this->get_field_by_val($wpdb->posts,'post_title','ID',$wc_product_id);
				}
			}
			
			$w_bsi_desc = $this->get_array_isset(array('w_bsi_desc'=>$w_bsi_desc),'w_bsi_desc','');
		}
		
		if(empty($w_bsi_desc)){
			$w_bsi_desc = $bsi_desc;
		}
		
		#New
		if($inv_sr_qb_lid_val == 'woo_pbs'){
			$p_v_id = ($wc_variation_id > 0)?$wc_variation_id:$wc_product_id;
			$pbs = get_post_meta($p_v_id,'_backorders',true);
			if($pbs == 'yes'){
				//$w_bsi_desc = __('Allow','mw_wc_qbo_sync');
				$w_bsi_desc = 'Allow';
			}elseif($pbs == 'notify'){
				$w_bsi_desc = 'Allow, but notify customer';
			}else{
				$w_bsi_desc = 'Do not allow';
			}
		}

		#New
		if($inv_sr_qb_lid_val == 'mp_qbp_dc'){
			$Description = $this->get_qb_prd_rt_field_v($bsi_id,'description');
		}
		
		#New
		if($inv_sr_qb_lid_val == 'no_desc'){
			$w_bsi_desc = '';
		}
		
		return $w_bsi_desc;
	}
	
	//
	public function get_wes_eo_qb_loc($invoice_data){
		$qbl = '';
		if(is_array($invoice_data) && !empty($invoice_data)){
			if($this->option_checked('mw_wc_qbo_sync_wc_ebay_sync_qb_loc_s_ed')){
				if($this->is_plugin_active('woocommerce-ebay-sync')){
					$_affinity_ebayorder = $this->get_array_isset($invoice_data,'_affinity_ebayorder',0);
					if($_affinity_ebayorder == 1){
						 $qbl = $this->get_option('mw_wc_qbo_sync_compt_wes_ebay_ord_qb_loc');
					}else{
						 $qbl = $this->get_option('mw_wc_qbo_sync_compt_wes_oth_ord_qb_loc');
					}
				}
				
				if($this->is_plugin_active('ebaylink')){
					$customer_note = $this->get_array_isset($invoice_data,'customer_note','',true);
					if(!empty($customer_note) && $this->start_with($customer_note,'eBay')){
						$qbl = $this->get_option('mw_wc_qbo_sync_compt_wes_ebay_ord_qb_loc');
					}else{
						$qbl = $this->get_option('mw_wc_qbo_sync_compt_wes_oth_ord_qb_loc');
					}
				}
				
			}
		}
		return $qbl;
	}
	
	/**
	 * Check if an item should be added to sync queue
	 * HPOS compatible version
	 */
	public function is_queue_add($action='',$data=null){
		if(!empty($action) && is_array($data) && !empty($data)){
			if($action=='OrderPush' && isset($data['order_id']) && (int) $data['order_id'] > 0){
				$order_id = $data['order_id'];
				
				// HPOS compatible order handling
				if ($this->is_hpos_enabled()) {
					$order = wc_get_order($order_id);
					
					if ($order && $order instanceof WC_Order) {
						$order_status = $order->get_status();

						// Skip auto-draft and trash orders
						if ($order_status != 'auto-draft' && $order_status != 'trash') {
							$only_sync_status = $this->get_option('mw_wc_qbo_sync_specific_order_status');
							if (!empty($only_sync_status)) {
								$only_sync_status = explode(',', $only_sync_status);

								$matches = array_map(function($status) {
									return str_replace('wc-', '', $status);
								}, $only_sync_status);

								if ( in_array( $order_status, $matches, true ) ) {
									return true;
								}
								return false;
							}
							return true;
						}
					}
				} else {
					// Legacy post-based handling
					$order = get_post($order_id);
					
					if (is_object($order) && !empty($order)) {
						if ($order->post_type == 'shop_order') {
							if ($order->post_status != 'auto-draft' && $order->post_status != 'trash') {
								$only_sync_status = $this->get_option('mw_wc_qbo_sync_specific_order_status');
								if (!empty($only_sync_status)) {
									$only_sync_status = explode(',', $only_sync_status);
									if (is_array($only_sync_status) && in_array($order->post_status, $only_sync_status)) {
										return true;
									}
									return false;
								}
								return true;
							}
						}
					}
				}
				
				return false;
			}
			
			//
			if($action=='PaymentPush' && isset($data['order_id']) && (int) $data['order_id'] > 0){
				global $wpdb;
				
				$order_id = $data['order_id'];				
				$queue_table = $wpdb->prefix.'mw_wc_qbo_sync_real_time_sync_queue';
				$check_queue_query = $wpdb->prepare("SELECT * FROM `" . esc_sql($queue_table) . "` WHERE `item_type` = %s AND `item_action` = %s AND `item_id` = %d ",'Invoice','OrderPush',$order_id);
				if(!empty($this->get_row($check_queue_query))){
					return true;
				}
				return false;
			}
			
			//
			if($action=='RefundPush' && isset($data['order_id']) && (int) $data['order_id'] > 0){
				$order_id = (int) $data['order_id'];
				$_payment_method = $this->get_order_meta_hpos($order_id, '_payment_method', true);
				$_order_currency = $this->get_order_meta_hpos($order_id, '_order_currency', true);
				if(!$this->if_sync_refund(array('_payment_method'=>$_payment_method,'_order_currency'=>$_order_currency))){
					return false;
				}
			}
			
		}
		return true;
	}
	
	public function get_wc_refund_id_from_order_id($order_id){
		$refund_id = 0;
		global $wpdb;
		$ID = (int) $order_id;
		$rf_data = $wpdb->get_row($wpdb->prepare("SELECT ID FROM `{$wpdb->posts}` WHERE `post_type` = 'shop_order_refund' AND `post_parent` = %d ORDER BY ID DESC LIMIT 0,1 ",$ID));
		if(is_object($rf_data) && !empty($rf_data)){
			$refund_id = $rf_data->ID;
		}
		
		return $refund_id;
	}
	
	public function get_wc_ord_smart_coupon_discount_amount($invoice_data){
		$_cart_discount = 0;
		if(is_array($invoice_data) && isset($invoice_data['_recorded_coupon_usage_counts']) && $invoice_data['_recorded_coupon_usage_counts'] == 'yes'){
			$used_coupons  = (isset($invoice_data['used_coupons']))?$invoice_data['used_coupons']:array();
			if(!empty($used_coupons)){
				foreach($used_coupons as $coupon){
					if(strpos($coupon['coupon_data'], 'smart_coupon') !== false){
						$coupon_discount_amount = (float) $coupon['discount_amount'];
						//$coupon_discount_amount_tax = (float) $coupon['discount_amount_tax'];
						$_cart_discount += $coupon_discount_amount;
					}					
				}
			}
		}
		return $_cart_discount;
	}
	
	public function get_wc_ord_get_discount_amount_from_coupons($invoice_data,$d_tax=false){
		$_cart_discount = 0;
		if(is_array($invoice_data)){
			$used_coupons  = (isset($invoice_data['used_coupons']))?$invoice_data['used_coupons']:array();
			if(!empty($used_coupons)){
				foreach($used_coupons as $coupon){
					$coupon_discount_amount = (float) $coupon['discount_amount'];					
					$_cart_discount += $coupon_discount_amount;
					
					if($d_tax){
						$coupon_discount_amount_tax = (float) $coupon['discount_amount_tax'];
						$_cart_discount += $coupon_discount_amount_tax;
					}					
				}
			}
		}
		return $_cart_discount;
	}
	
	# Custom WooCommerce order number is enabled via the new Settings > Order toggle
	# OR the legacy Compatibility toggle (backward compatible, no migration). Refs #83
	public function is_wc_custom_order_number_enabled(){
		return ($this->option_checked('mw_wc_qbo_sync_use_wc_custom_order_number') || $this->option_checked('mw_wc_qbo_sync_compt_p_wsnop'));
	}

	/**/
	public function get_woo_ord_number_key_field(){
		$onk_f = '';
		if($this->is_wc_custom_order_number_enabled()){
			//woocommerce-sequential-order-numbers
			if($this->is_plugin_active('woocommerce-sequential-order-numbers-pro','',true)){
				$onk_f = '_order_number_formatted';
			}

			if($this->is_only_plugin_active('woocommerce-sequential-order-numbers')){
				$onk_f = '_order_number';
			}

			//Sequential Order Number for WooCommerce by WebToffee
			if(empty($onk_f) && ($this->is_plugin_active('wt-woocommerce-sequential-order-numbers') || $this->is_plugin_active('wt-advanced-order-number'))){
				$onk_f = '_order_number';
			}

			if($this->is_plugin_active('custom-order-numbers-for-woocommerce')){
				$onk_f = '_alg_wc_custom_order_number';
			}

			if(empty($onk_f) && !empty($this->get_option('mw_wc_qbo_sync_compt_p_wconmkn'))){
				$onk_f = $this->get_option('mw_wc_qbo_sync_compt_p_wconmkn');
			}
		}

		return $onk_f;
	}
	
	/**/
	public function get_qbo_cus_tax_exem_rsn_id_list(){
		return array(
			'1' => 'Federal government',
			'2' => 'State government',
			'3' => 'Local government',
			'4' => 'Tribal government',
			'5' => 'Charitable organization',
			'6' => 'Religious organization',
			'7' => 'Educational organization',
			'8' => 'Hospital',
			'9' => 'Resale',
			'10' => 'Direct pay permit',
			'11' => 'Multiple points of use',
			'12' => 'Direct mail',
			'13' => 'Agricultural production',
			'14' => 'Industrial production / manufacturing',
			'15' => 'Foreign diplomat',			
		);
	}
	
	public function get_order_sync_to_qbo_as($order_id){
		$q_osa = 'Invoice';
		if($this->option_checked('mw_wc_qbo_sync_order_as_sales_receipt')){
			$q_osa = 'SalesReceipt';
		}
		
		if($this->option_checked('mw_wc_qbo_sync_order_as_estimate')){
			$q_osa = 'Estimate';
		}
		
		$order_id = (int) $order_id;
		if($order_id > 0){
			$qost_arr = array(
				'Invoice' => 'Invoice',
				'SalesReceipt' => 'SalesReceipt',
				'Estimate' => 'Estimate',
			);
			
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as') == 'Per Role'){
				$wc_user_role = '';
				$wc_cus_id = (int) $this->get_order_meta_hpos($order_id,'_customer_user',true);
				if($wc_cus_id > 0){
					$user_info = get_userdata($wc_cus_id);
					if(isset($user_info->roles) && is_array($user_info->roles)){
						$wc_user_role = $user_info->roles[0];
					}
				}else{
					$wc_user_role = 'wc_guest_user';
				}
				//$this->_p($wc_user_role);
				if(!empty($wc_user_role)){
					$mw_wc_qbo_sync_oqsa_pr_data = get_option('mw_wc_qbo_sync_oqsa_pr_data');
					if(is_array($mw_wc_qbo_sync_oqsa_pr_data) && !empty($mw_wc_qbo_sync_oqsa_pr_data)){
						if(isset($mw_wc_qbo_sync_oqsa_pr_data[$wc_user_role]) && !empty($mw_wc_qbo_sync_oqsa_pr_data[$wc_user_role])){
							if(isset($qost_arr[$mw_wc_qbo_sync_oqsa_pr_data[$wc_user_role]])){
								$q_osa = $mw_wc_qbo_sync_oqsa_pr_data[$wc_user_role];
							}								
						}
					}
				}
			}
			
			if($this->get_option('mw_wc_qbo_sync_order_qbo_sync_as') == 'Per Gateway'){
				$_payment_method = $this->get_order_meta_hpos($order_id,'_payment_method',true);
				$_order_currency = $this->get_order_meta_hpos($order_id,'_order_currency',true);

				# The payment method may legitimately be empty (POS/manual orders) - the "Other" row
				# decides what those sync as, so only the currency is required here. Refs Xero#78
				if(!empty($_order_currency)){
					$pm_map_data = $this->get_pm_map_data_with_other_fallback($_payment_method,$_order_currency);
					$order_sync_as = $this->get_array_isset($pm_map_data,'order_sync_as','',true);
					if(!empty($order_sync_as) && isset($qost_arr[$order_sync_as])){
						$q_osa = $order_sync_as;
					}
				}
			}
		}
		
		if($q_osa!= 'Invoice' && $q_osa!= 'SalesReceipt' && $q_osa!= 'Estimate'){
			$q_osa = 'Invoice';
		}
		//echo $q_osa;
		return $q_osa;
	}
	
	public function is_order_sync_as_sales_receipt($order_id=0){
		if($this->get_order_sync_to_qbo_as($order_id) == 'SalesReceipt'){
			return true;
		}
		return false;
	}
	
	//
	public function is_order_sync_as_estimate($order_id=0){
		if($this->get_order_sync_to_qbo_as($order_id) == 'Estimate'){
			return true;
		}
		return false;
	}
	
	//
	public function is_order_sync_as_invoice($order_id=0){
		if($this->get_order_sync_to_qbo_as($order_id) == 'Invoice'){
			return true;
		}
		return false;
	}
	
	public function get_qbo_customer_email_by_id_from_db($qbo_customerid){
		global $wpdb;
		$qbo_customerid = (int) $qbo_customerid;
		if($qbo_customerid > 0){
			return $this->get_field_by_val($wpdb->prefix.'mw_wc_qbo_sync_qbo_customers','email','qbo_customerid',$qbo_customerid);
		}
		return '';
	}
	
	/**/
	public function week_day_int_to_str_w($wd){
		$wd = (int) $wd;
		if($wd > 0 && $wd <8){
			$wdis_a = array(
				'1' => 'Sunday','2' => 'Monday','3' => 'Tuesday','4' => 'Wednesday',
				'5' => 'Thursday','6' => 'Friday','7' => 'Saturday'
			);
			if(isset($wdis_a[$wd])){
				return $wdis_a[$wd];
			}
		}
		return '';
	}
	
	public function mbl_lwb_remove_weekend_orders($oi,$odt,$od,$ods_s,$wp_date_time_c){
		//$this->_p($oi);$this->_p($odt);$this->_p($od);$this->_p($ods_s);
		if(is_array($oi) && is_array($odt) && is_array($od)){
			if(count($oi) == count($oi)){
				$u_keys = array();
				
				$d_time = (int) date('Gi',strtotime($wp_date_time_c));
				foreach($od as $k => $v){
					$irwo = false;					
					$o_time = (int) date('Gi',strtotime($odt[$k]));					
					
					if($v == '6' ){	
						if($o_time > $d_time){
							$irwo = true;
						}
					}
					
					if($v == '2'){
						//echo '**'.$o_time.'->'.$d_time.'<br>';
						if($o_time < $d_time){							
							$irwo = true;
						}
					}
					
					if($v == '7' || $v == '1'){
						$irwo = true;
					}
					
					if($irwo){
						$u_keys[] = $k;
					}
				}
				
				if(!empty($u_keys)){
					foreach($u_keys as $ukv){
						unset($oi[$ukv]);
						unset($odt[$ukv]);
						unset($od[$ukv]);
						unset($ods_s[$ukv]);
					}
				}
			}
		}		
		//$this->_p($oi);$this->_p($odt);$this->_p($od);$this->_p($ods_s);
		return array(
			'order_ids' => $oi,
			'order_datetimes' => $odt,
			'order_days' => $od,
			'order_days_s' => $ods_s,
		);
	}
	
	/**/
	public function Import_All_QB_Inventory(){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			
			$ItemService = new QuickBooks_IPP_Service_Item();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type = 'Inventory' ");

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a timeout
			// used to scan only the first 1000 items and leave the rest untouched, silently. Refs #466
			if($totalCount === false){
				$this->save_log('Inventory Pull Failed','QuickBooks did not answer when asked how many inventory items there are, so no stock levels were read this run. The next run will try again.','Inventory',0);
				return false;
			}
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$items = $ItemService->query($Context, $realm, "SELECT Id, Name, QtyOnHand FROM Item WHERE Type = 'Inventory' STARTPOSITION $startPos MaxResults $qboMaxLimit ");

				// false is a failed request; an empty page is a real answer. This used to be skipped in
				// silence, so a timeout part way through looked like a completed run. Refs #466
				if($items === false){
					$this->save_log('Inventory Pull Incomplete','QuickBooks stopped answering after '.$startPos.' inventory items, so the rest were not updated this run. Stock already written to WooCommerce is correct. The next run starts again from the first item, so if this keeps stopping at the same point, the items after it are not being updated.','Inventory',0);
					return false;
				}

				if(!empty($items)){
					foreach($items as $Item){
						$item_id = $this->qbo_clear_braces($Item->getId());
						$Name = $Item->getName();
						$QtyOnHand = $Item->getQtyOnHand();
						$return_id = $this->UpdateWooCommerceInventory(array('qbo_inventory_id'=>$item_id,'Name'=>$Name,'QtyOnHand'=>$QtyOnHand,'cron'=>true));
					}
				}
			}
		}
	}
	
	/**/
	public function Import_All_QB_Pricing(){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			
			$ItemService = new QuickBooks_IPP_Service_Item();
			$qboMaxLimit = $this->qbo_query_limit;
			$totalCount = $ItemService->query($Context, $realm, "SELECT COUNT(*)  FROM Item WHERE Type IN ('Inventory','Service','NonInventory') ");//,'Group'

			// A failed query returns false, and (1000 >= false) is true, so a count lost to a timeout
			// used to scan only the first 1000 items and leave the rest untouched, silently. Refs #466
			if($totalCount === false){
				$this->save_log('Product Pull Failed','QuickBooks did not answer when asked how many products there are, so no prices were read this run. The next run will try again.','Product',0);
				return false;
			}
			$batchCount =  ($qboMaxLimit >= $totalCount) ? 1 : ceil($totalCount / $qboMaxLimit);
			
			$qdf = ($this->get_option('mw_wc_qbo_sync_product_pull_wpn_field') == 'Description')?', Description':'';
			for ($i=0; $i<$batchCount; $i++) {
				$startPos = $i*$qboMaxLimit;
				$items = $ItemService->query($Context, $realm, "SELECT Id, Name, Type, Sku, UnitPrice {$qdf} FROM Item WHERE Type IN ('Inventory','Service','NonInventory') STARTPOSITION $startPos MaxResults $qboMaxLimit ");//,'Group'

				// false is a failed request; an empty page is a real answer. This used to be skipped in
				// silence, so a timeout part way through looked like a completed run. Refs #466
				if($items === false){
					$this->save_log('Product Pull Incomplete','QuickBooks stopped answering after '.$startPos.' products, so the rest were not updated this run. Prices already written to WooCommerce are correct. The next run starts again from the first product, so if this keeps stopping at the same point, the products after it are not being updated.','Product',0);
					return false;
				}

				if(!empty($items)){
					foreach($items as $Item){
						$item_id = $this->qbo_clear_braces($Item->getId());
						//$Name = $Item->getName();						
						$return_id = $this->Qbo_Pull_Product(array('qbo_product_id'=>$item_id,'webhook'=>false),true,$Item);
					}
				}
			}
		}
	}
	
	/**/
	public function get_woo_refund_id_from_order_id($order_id){
		$refund_id = 0;
		$order_id = (int) $order_id;
		if($order_id){
			// wc_get_orders reads HPOS or posts, whichever is authoritative. The previous wp_posts
			// query found nothing under HPOS with compatibility sync off, so a refunded order that
			// was later cancelled had its QBO document voided on top of the refund receipt.
			$rf_ids = wc_get_orders(
				array(
					'type'    => 'shop_order_refund',
					'parent'  => $order_id,
					'status'  => 'any', // The old query had no status filter; don't limit to wc_get_order_statuses().
					'limit'   => 1,
					'orderby' => 'ID',
					'order'   => 'DESC',
					'return'  => 'ids',
				)
			);
			if ( is_array( $rf_ids ) && ! empty( $rf_ids ) ) {
				$refund_id = (int) $rf_ids[0];
			}
		}
		
		return $refund_id;
	}
	
	/**/
	public function get_frl_c_qb_tlt_val($o_data){
		$tlt_v = '';
		if($this->get_qbo_company_info('country') == 'FR'){
			if(is_array($o_data) && isset($o_data['_billing_country']) && !empty($o_data['_billing_country'])){
				$country = $this->get_array_isset($o_data,'_billing_country','',true);				
				$tlt_v = 'OutsideEU';
				
				if($country == 'FR'){
					$tlt_v = 'WithinFrance';
				}
				
				$eu_countries = array(
					"AT" => "Austria",
					"BE" => "Belgium",
					"BG" => "Bulgaria",
					"HR" => "Croatia",
					"CY" => "Cyprus",
					"CZ" => "Czech Republic",
					"DK" => "Denmark",
					"EE" => "Estonia",
					"FI" => "Finland",
					//"FR" => "France",
					"DE" => "Germany",
					"GR" => "Greece",
					"HU" => "Hungary",
					"IE" => "Ireland",
					"IT" => "Italy",
					"LV" => "Latvia",
					"LT" => "Lithuania",
					"LU" => "Luxembourg",
					"MT" => "Malta",
					"NL" => "Netherlands",
					"PL" => "Poland",
					"PT" => "Portugal",
					"RO" => "Romania",
					"SK" => "Slovakia (Slovak Republic)",
					"SI" => "Slovenia",
					"ES" => "Spain",
					"SE" => "Sweden",
					//"RD" => "Local IP" // added for testing purposes
				);
				
				if(isset($eu_countries[$country])){
					$tlt_v = 'OutsideFranceWithEU';
				}
				
				$fod_countries = array(
					"MQ" => "Martinique",
					"GP" => "Guadeloupe",
					"RE" => "Reunion Island",
				);
				
				if(isset($fod_countries[$country])){
					$tlt_v = 'FranceOverseas';
				}
			}
		}
		
		return $tlt_v;
	}
	
	public function _abs($n){
		if(!strlen($n)){
			$n = 0;
		}
		
		if(!is_int($n) && !is_float($n)){
			$n = floatval($n);
		}
		
		return abs($n);
	}

	public function get_order_txn_fee_data_by_id($order_id){
		if(is_numeric($order_id)){$order_id = (int) $order_id;}
		if(is_int($order_id) && $order_id > 0){			
			$order_meta = $this->get_all_order_meta_hpos($order_id);
			if(is_array($order_meta) && !empty($order_meta)){
				$invoice_data = [];
				foreach ($order_meta as $key => $value){
					$omv = ($value[0])?$value[0]:'';
					$invoice_data[$key] = $omv;
				}

				return $this->get_txn_fee_ld_f_o_data($invoice_data);
			}
		}
	}
	
	#New
	public function get_txn_fee_ld_f_o_data($invoice_data){
		$t_f_desc = 'Transaction Fee';
		$t_f_amnt = 0;
		$tfk = '';
		
		if(is_array($invoice_data) && !empty($invoice_data)){
			$pm_c = $this->get_array_isset($invoice_data,'_payment_method','',true);
			$_p_m_t = $this->get_array_isset($invoice_data,'_payment_method_title','',true);

			$pm_c_ori = $pm_c;
			$_p_m_t_ori = $_p_m_t;
			
			if(!empty($pm_c)){$pm_c = strtolower($pm_c);}
			if(!empty($_p_m_t)){$_p_m_t = strtolower($_p_m_t);}
			
			#New
			$skip_pm_pmt_c = true;
			
			if($skip_pm_pmt_c || strpos($pm_c, 'stripe') !== false || strpos($_p_m_t, 'stripe') !== false){
				$isf = false;
				if(isset($invoice_data['_stripe_fee'])){
					$isf = true;
					$tfk = '_stripe_fee';
				}else{
					if(isset($invoice_data['Stripe Fee'])){
						$isf = true;
						$tfk = 'Stripe Fee';
					}
				}
				
				if($isf){
					$t_f_desc = 'Stripe Fee';
				}				
			}			
			
			if($skip_pm_pmt_c || strpos($pm_c, 'paypal') !== false || strpos($_p_m_t, 'paypal') !== false){
				$ipf = false;
				
				#New WooCommerce PayPal gateway fee support
				if(isset($invoice_data['_ppcp_paypal_fees']) && !empty($invoice_data['_ppcp_paypal_fees'])){
					$_ppcp_paypal_fees = is_string($invoice_data['_ppcp_paypal_fees']) ? unserialize($invoice_data['_ppcp_paypal_fees']) : $invoice_data['_ppcp_paypal_fees'];
					//$this->_p($_ppcp_paypal_fees);
					if(is_array($_ppcp_paypal_fees) && isset($_ppcp_paypal_fees['paypal_fee']) && !empty($_ppcp_paypal_fees['paypal_fee'])){
						if($_ppcp_paypal_fees['paypal_fee']['currency_code'] == $invoice_data['_order_currency']){
							$invoice_data['_paypal_transaction_fee'] = floatval($_ppcp_paypal_fees['paypal_fee']['value']);
							$ipf = true;
							$tfk = '_paypal_transaction_fee';
						}
					}
				}

				if(isset($invoice_data['_paypal_transaction_fee'])){
					$ipf = true;
					$tfk = '_paypal_transaction_fee';
				}else{
					if(isset($invoice_data['_paypal_fee'])){
						$ipf = true;
						$tfk = '_paypal_fee';
					}else{
						if(isset($invoice_data['PayPal Transaction Fee'])){
							$ipf = true;
							$tfk = 'PayPal Transaction Fee';
						}
					}
				}
				
				if($ipf){
					$t_f_desc = 'PayPal Transaction Fee';
				}				
			}
			
			#New
			if($this->is_plugin_active('woocommerce-gateway-affirm')){
				if(isset($invoice_data['_wc_gateway_affirm_fee_amount'])){
					$tfk = '_wc_gateway_affirm_fee_amount';
					$t_f_desc = 'Affirm Transaction Fee';
				}
			}

			#New
			if($pm_c_ori == 'woocommerce_payments'){
				if(isset($invoice_data['_wcpay_transaction_fee'])){
					$tfk = '_wcpay_transaction_fee';
				}
			}

			if($pm_c_ori == 'payfast'){
				if(isset($invoice_data['payfast_amount_fee'])){
					$tfk = 'payfast_amount_fee';
					$t_f_desc = 'PayFast Transaction Fee';
				}
			}
			
			if(empty($tfk) && isset($invoice_data['_transaction_fee'])){
				$tfk = '_transaction_fee';
			}
			
			if(empty($tfk) && isset($invoice_data['transaction_fee'])){
				$tfk = 'transaction_fee';
			}
			
			if(!empty($tfk) && isset($invoice_data[$tfk])){
				$t_f_amnt = (float) $this->get_array_isset($invoice_data,$tfk,0);
				
				$t_f_amnt = abs($t_f_amnt); # negative
				
				#New
				if($tfk == '_wc_gateway_affirm_fee_amount' && $t_f_amnt > 0){
					$t_f_amnt = $t_f_amnt/100;
				}
			}
		}		
		
		$t_f_a = array(
			't_f_desc' => $t_f_desc,
			't_f_amnt' => $t_f_amnt,
		);
		
		return $t_f_a;
	}
	
	#New
	public function PushProductImg($qbp_id,$product_data,$is_variation=false){
		if(!$this->is_connected()){
			return false;
		}
		
		$sync_item = ($is_variation)?'Variation':'Product';
		$wc_product_id = (int) $this->get_array_isset($product_data,'wc_product_id',0,true);
		$p_m_img_url = $this->get_array_isset($product_data,'p_m_img_url','');
		#p_t_img_url
		$filename = basename($p_m_img_url);
		#$s_mime_type = "image/jpeg";
		
		if($qbp_id > 0 && !empty($p_m_img_url) && !empty($filename)){
			$AttachableService = new QuickBooks_IPP_Service_Attachable();
			$Attachable = new QuickBooks_IPP_Object_Attachable();
			$Attachable->setFileName($filename);
			
			$AttachableRef = new QuickBooks_IPP_Object_AttachableRef();
			
			$AttachableRef->setEntityRef("{-$qbp_id}");
			$AttachableRef->setEntityRef_type('Item');			
			$AttachableRef->setIncludeOnSend('false');
			
			$Attachable->addAttachableRef($AttachableRef);
			
			$Attachable->setCategory('Image');
			#Tag Tag_{Img_FN_Without_Ext}
			
			$Attachable->set('sparse','false');
			$Attachable->set('domain','QBO');
			
			#$this->_p($Attachable);			
			
			$xml = $Attachable->asXML(0, null, null, null, QuickBooks_IPP_IDS::VERSION_3);
			
			$Context = $this->Context;
			$realm = $this->realm;			
			
			$img_base64 = $this->img_to_base64($p_m_img_url);
			#$filename = basename($p_m_img_url);
			$mimeType = $this->qbo_get_image_mime_type($p_m_img_url);
			
			if(empty($filename) || ($mimeType != 'image/png' && $mimeType != 'image/jpg' && $mimeType != 'image/jpeg')){
				return false;
			}			
			
			$log_title = "";
			$log_details = "";
			$log_status = 0;
			
			$img_for_s = $img_base64;
			#$img_for_s = base64_decode($img_base64);
			$resp = $AttachableService->upload($Context, $realm, $Attachable,$img_for_s,$filename,$mimeType);
			$lastResponse = $this->get_IPP()->lastResponse();
			if (strpos($lastResponse, '<Id>') !== false && strpos($lastResponse, '</TempDownloadUri>') !== false) {
				$Id = $this->get_string_between($lastResponse,'<Id>','</Id>');
				$TempDownloadUri = $this->get_string_between($lastResponse,'<TempDownloadUri>','</TempDownloadUri>');
				if(!empty($Id) && !empty($TempDownloadUri)){
					#$lastRequest = $this->get_IPP()->lastRequest();
					#$lastResponse = $this->get_IPP()->lastResponse();
					#$this->add_qbo_item_obj_into_log_file('P Img Add Success',$product_data,$Attachable,$lastRequest,$lastResponse,true);
					
					#echo $Id;
					$resp = $Id;
					#Attachable Update
					$aud = array();
					$aud['qbp_id'] = $qbp_id;
					$aud['e_type'] = 'Item';
					#$this->AttachableUpdate($Id,$aud);
				}
			}
			
			/*
			if ($resp){
				$lastRequest = $this->get_IPP()->lastRequest();
				#$lastResponse = $this->get_IPP()->lastResponse();
				#$this->_p($resp);
				#$this->_p($lastRequest);
				#$this->_p($lastResponse);
				
				#$log_status = 1;
				#$this->add_qbo_item_obj_into_log_file('P Img Add Success',$product_data,$Attachable,$lastRequest,$lastResponse,true);
			}else{
				$res_err = $AttachableService->lastError($Context);
				#$lastRequest = $this->get_IPP()->lastRequest();
				#$lastResponse = $this->get_IPP()->lastResponse();
				
				#$this->_p($res_err);
				#$this->_p($lastRequest);
				#$this->_p($lastResponse);
				#$this->add_qbo_item_obj_into_log_file('P Img Add Error',$product_data,$Attachable,$lastRequest,$lastResponse,true);
			}
			*/
		}		
	}
	
	public function AttachableUpdate($Id,$aud){
		if(!$this->is_connected()){
			return false;
		}
		
		$Context = $this->Context;
		$realm = $this->realm;
		
		$AttachableService = new QuickBooks_IPP_Service_Attachable();
		$AQ = "SELECT * FROM Attachable WHERE Id='{$Id}'";
			
		$Attachables = $AttachableService->query($Context,$realm,$AQ);
		if($Attachables && !empty($Attachables)){
			$Attachable = $Attachables[0];
			#$this->_p($Attachable);			
			
			$AttachableRef = new QuickBooks_IPP_Object_AttachableRef();
			$qbp_id = $aud['qbp_id'];
			$AttachableRef->setEntityRef("{-$qbp_id}");
			$AttachableRef->setEntityRef_type($aud['e_type']);
			$AttachableRef->setIncludeOnSend(false);
			
			$Attachable->addAttachableRef($AttachableRef);
			
			#$Attachable->setNote('This is an updated attached note.');
			$Attachable->set('sparse','false');
			$Attachable->set('domain','QBO');
			
			#$this->_p($Attachable);
			if ($resp = $AttachableService->update($Context, $realm, $Attachable->getId(), $Attachable)){
				#$this->_p($resp);
				$lastRequest = $this->get_IPP()->lastRequest();
				$lastResponse = $this->get_IPP()->lastResponse();
				$this->add_qbo_item_obj_into_log_file('Attachable Update',$aud,$Attachable,$lastRequest,$lastResponse,true);
			}else{
				$res_err = $AttachableService->lastError($Context);
				#$this->_p($res_err);
			}
		}
	}
	
	public function Pull_Product_Image($qbp_id,$wpv_id,$is_variation=false,$is_update=false){
		if($this->is_connected()){
			$Context = $this->Context;
			$realm = $this->realm;
			
			$AttachableService = new QuickBooks_IPP_Service_Attachable();
			$AQ = "SELECT * FROM Attachable WHERE AttachableRef.EntityRef.Type = 'Item' and AttachableRef.EntityRef.value = '{$qbp_id}'";
			$Attachables = $AttachableService->query($Context,$realm,$AQ);
			if($Attachables && !empty($Attachables)){
				$Attachable = $Attachables[0];
				#$this->_p($Attachable);
				
				$A_Id = $this->qbo_clear_braces($Attachable->getId());
				$A_Img_Url = $Attachable->getTempDownloadUri();
				$A_Img_Name = $Attachable->getFileName();
				
				if($A_Id > 0 && $wpv_id > 0 && !empty($A_Img_Url) && !empty($A_Img_Name)){
					$this->wp_img_url_add_post_featured_image($A_Img_Url,$wpv_id,$A_Img_Name,$is_variation,$is_update);
				}
			}
		}		
	}
	
	#New
	public function check_attachable_exists_by_entity($ent_id,$ent_type,$r_arr=true){
		$ent_id = (int) $ent_id;
		if($this->is_connected() && $ent_id > 0 && !empty($ent_type)){
			$Context = $this->Context;
			$realm = $this->realm;
			
			$AttachableService = new QuickBooks_IPP_Service_Attachable();
			$AQ = "SELECT * FROM Attachable WHERE AttachableRef.EntityRef.Type = '{$ent_type}' and AttachableRef.EntityRef.value = '{$ent_id}'";
			#echo $AQ;
			$Attachables = $AttachableService->query($Context,$realm,$AQ);
			
			if($Attachables && !empty($Attachables)){
				$Attachable = $Attachables[0];
				if($r_arr){
					return array(
						'Id' => $this->qbo_clear_braces($Attachable->getId()),
						'TempDownloadUri' => $Attachable->getTempDownloadUri(),
						'FileName' => $Attachable->getFileName(),
					);
				}
				return true;
			}			
			return false;
		}
		
		return false;
	}
	
	public function wp_img_url_add_post_featured_image( $image_url, $post_id, $filename, $is_variation=false, $is_product_update=false ){
		if(empty($image_url) || empty($filename) || (int)  $post_id < 1){
			return false;
		}
		
		$image_data = file_get_contents($image_url);
		#$filename = basename($image_url);
		
		$upload_dir = wp_upload_dir();
		if(wp_mkdir_p($upload_dir['path']))     $file = $upload_dir['path'] . '/' . $filename;
		else                                    $file = $upload_dir['basedir'] . '/' . $filename;
		file_put_contents($file, $image_data);

		$wp_filetype = wp_check_filetype($filename, null );
		$attachment = array(
			'post_mime_type' => $wp_filetype['type'],
			'post_title' => sanitize_file_name($filename),
			'post_content' => '',
			'post_status' => 'inherit'
		);
		
		/*Prevent same name image when updating woocommerce product*/
		if($is_product_update){
			$old_img_dtls = $this->get_post_img_data_by_id($post_id);
			if(is_array($old_img_dtls) && !empty($old_img_dtls) && !empty($old_img_dtls[0])){
				$o_img_url = trim($old_img_dtls[0]);
				$p_info = pathinfo($o_img_url);
				if(is_array($p_info) && !empty($p_info)){
					if(isset($p_info['basename'])){
						$o_img_bn = $p_info['basename'];
					}else{
						$o_img_bn = $p_info['filename'].'.'.$p_info['extension'];
					}
					
					if(strtolower($o_img_bn) == strtolower($filename)){
						return false;
					}
				}
			}
			
			$old_featured_img_id = get_post_thumbnail_id($post_id);
			//$old_featured_img_id = '';
			if(!empty($old_featured_img_id)){
				wp_delete_attachment( $old_featured_img_id, true );
			}
		}
		
		$attach_id = wp_insert_attachment( $attachment, $file, $post_id );
		require_once(ABSPATH . 'wp-admin/includes/image.php');
		$attach_data = wp_generate_attachment_metadata( $attach_id, $file );
		$res1= wp_update_attachment_metadata( $attach_id, $attach_data );
		$res2= set_post_thumbnail( $post_id, $attach_id );
		
		$wpv_txt = ($is_variation)?'Variation':'Product';
		$log_title = '';$log_details = '';
		if($res2){
			//
			$log_title.="WooCommerce Product Image Add #$post_id\n";
			$log_details.="Product image has been imported into WooCommerce\n";
			$log_details.="Filename: {$filename}";
			$log_status = 1;			
			#$this->save_log($log_title,$log_details,'Product',$log_status,true,'Add');
		}
	}
	
	public function get_post_img_data_by_id($p_id){
		$p_id = (int) $p_id;
		if($p_id > 0){
			$p_img_data = wp_get_attachment_image_src( get_post_thumbnail_id( $p_id ), 'single-post-thumbnail' );
			if(is_array($p_img_data) && !empty($p_img_data) && !empty($p_img_data[0])){
				return $p_img_data;
			}
		}
		return array();
	}
	
	public function img_to_base64($img_path){
		$i_b64 = '';
		if(!empty($img_path)){
			#$type = pathinfo($img_path, PATHINFO_EXTENSION);
			$data = file_get_contents($img_path);
			//$i_b64 = 'data:image/' . $type . ';base64,' . base64_encode($data);
			//$data = utf8_encode($data);
			$i_b64 = base64_encode($data);
		}
		
		return $i_b64;
	}
	
	public function base64_to_img_file($base64_string, $output_file) {
		// open the output file for writing
		$ifp = fopen( $output_file, 'wb' ); 

		// split the string on commas
		// $data[ 0 ] == "data:image/png;base64"
		// $data[ 1 ] == <actual base64 string>
		$data = explode( ',', $base64_string );

		// we could add validation here with ensuring count( $data ) > 1
		fwrite( $ifp, base64_decode( $data[ 1 ] ) );

		// clean up the file resource
		fclose( $ifp ); 

		return $output_file; 
	}
	
	public function getBytesFromHexString($hexdata){
		for($count = 0; $count < strlen($hexdata); $count+=2)
			$bytes[] = chr(hexdec(substr($hexdata, $count, 2)));

		return implode($bytes);
	}
	
	public function get_base64_img_type($encoded_string){
		$mime_type = '';
		if(!empty($encoded_string)){			
			$imgdata = base64_decode($encoded_string);
			/*
			$f = finfo_open();
			$mime_type = finfo_buffer($f, $imgdata, FILEINFO_MIME_TYPE);
			finfo_close($f);
			*/
			
			$imagemimetypes = array( 
				//"jpeg" => "FFD8",
				"jpg" => "FFD8",
				"png" => "89504E470D0A1A0A", 
				"gif" => "474946",
				"bmp" => "424D", 
				//"tiff" => "4949",
				//"tiff" => "4D4D"
			);
			
			foreach ($imagemimetypes as $mime => $hexbytes){
				$bytes = $this->getBytesFromHexString($hexbytes);
				if (substr($imgdata, 0, strlen($bytes)) == $bytes)
				$mime_type = $mime;
			}
		}
		
		//if($mime_type == 'jpeg' && strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'){}
		
		return $mime_type;
	}
	
	function qbo_get_image_mime_type($image_path){
		$mimes = array(
			IMAGETYPE_GIF      => "image/gif",
			IMAGETYPE_JPEG     => "image/jpg",
			IMAGETYPE_PNG      => "image/png",
			IMAGETYPE_SWF      => "image/swf",
			IMAGETYPE_PSD      => "image/psd",
			IMAGETYPE_BMP      => "image/bmp",
			IMAGETYPE_TIFF_II  => "image/tiff",
			IMAGETYPE_TIFF_MM  => "image/tiff",
			IMAGETYPE_JPC      => "image/jpc",
			IMAGETYPE_JP2      => "image/jp2",
			IMAGETYPE_JPX      => "image/jpx",
			IMAGETYPE_JB2      => "image/jb2",
			IMAGETYPE_IFF      => "image/iff",
			IMAGETYPE_WBMP     => "image/wbmp",
			IMAGETYPE_XBM      => "image/xbm",
			IMAGETYPE_ICO      => "image/ico",
		);
		// IMAGETYPE_SWC was removed in PHP 8 — guard to avoid fatal on older constants.
		if ( defined( 'IMAGETYPE_SWC' ) ) {
			$mimes[ IMAGETYPE_SWC ] = "image/swc";
		}

		$image_type = @exif_imagetype( $image_path );
		if ( $image_type && array_key_exists( $image_type, $mimes ) ) {
			return $mimes[ $image_type ];
		}
		return false;
	}	
	
	#New
	public function PushOrderDocument($qbo_id,$os_type,$invoice_data,$cf_map_data,$cfm_iv){
		if(!$this->is_connected()){
			return false;
		}
		
		$qbo_id = (int) $qbo_id;
		if(is_array($cf_map_data) && !empty($cf_map_data) && $qbo_id > 0 && !empty($os_type) && is_array($invoice_data) && !empty($invoice_data)){
			if(is_array($cfm_iv) && !empty($cfm_iv)){
				$isod = false;
				foreach($cf_map_data as $wcfm_k_id => $wcfm_v){
					$wcfm_k = $this->get_woo_field_fm_cmd($wcfm_k_id,$cfm_iv);
					$wcfm_k = trim($wcfm_k);
					$wcfm_v = trim($wcfm_v);
					if($wcfm_v == 'O_S_Attachments' && isset($invoice_data[$wcfm_k]) && !empty($invoice_data[$wcfm_k])){
						if(!$this->check_attachable_exists_by_entity($qbo_id,$os_type,false)){
							$od_url = trim($invoice_data[$wcfm_k]);
							if(filter_var($od_url, FILTER_VALIDATE_URL) !== FALSE) {
								$od_fn = basename($od_url);
								if(empty($od_fn)){
									return false;
								}
								
								$od_fn = strtok($od_fn, '?');
								#$od_headers = get_headers($od_url, 1);
								#$od_headers['Content-Type'] == 'image/'
								
								$od_fe = pathinfo($od_fn, PATHINFO_EXTENSION);
								
								#New - Supported Doc Types
								$smte_arr = array(
									#Text PDF CSV
									'pdf' => 'application/pdf',
									'csv' => 'text/csv',
									'txt' => 'text/plain',
									
									#MS Ofice
									'doc' => 'application/msword',
									'docx' => 'application/msword',
									
									#'xls' => 'application/vnd/ms-excel',
									#'xlsx' => 'application/vnd/ms-excel',
									
									#Image
									'jpg' => 'image/jpg',
									'jpeg' => 'image/jpeg',
									'png' => 'image/png',									
								);								
								
								if(!empty($od_fe) && isset($smte_arr[$od_fe]) && !empty($smte_arr[$od_fe])){
									$is_img_doc = false;
									if($od_fe == 'jpg' || $od_fe == 'jpeg' || $od_fe == 'png'){
										$is_img_doc = true;
									}
									
									$mimeType = $smte_arr[$od_fe];
									
									if($is_img_doc){
										$mimeType = $this->qbo_get_image_mime_type($od_url);			
										if(empty($od_fn) || ($mimeType != 'image/png' && $mimeType != 'image/jpg' && $mimeType != 'image/jpeg')){
											return false;
										}										
									}else{
										#other mime types checks to be done if needed
									}
									
									$AttachableService = new QuickBooks_IPP_Service_Attachable();
									$Attachable = new QuickBooks_IPP_Object_Attachable();
									$Attachable->setFileName($od_fn);
									
									$AttachableRef = new QuickBooks_IPP_Object_AttachableRef();
									$AttachableRef->setEntityRef("{-$qbo_id}");
									$AttachableRef->setEntityRef_type($os_type);		
									$AttachableRef->setIncludeOnSend('false');
									
									$Attachable->addAttachableRef($AttachableRef);
									
									if($is_img_doc){
										$Attachable->setCategory('Image');
									}else{
										$Attachable->setCategory('Document');
									}
									
									$Attachable->set('sparse','false');
									$Attachable->set('domain','QBO');
									
									#$this->_p($Attachable);
									$xml = $Attachable->asXML(0, null, null, null, QuickBooks_IPP_IDS::VERSION_3);
									
									#echo '<textarea>'.$xml.'</textarea>';
									#return;
									
									$Context = $this->Context;
									$realm = $this->realm;
									
									$f_base64 = $this->img_to_base64($od_url);
									
									#$log_title = "";$log_details = "";$log_status = 0;
									$resp = $AttachableService->upload($Context, $realm, $Attachable,$f_base64,$od_fn,$mimeType);
									
									#$lastRequest = $this->get_IPP()->lastRequest();
									#$lastResponse = $this->get_IPP()->lastResponse();
									#$this->add_qbo_item_obj_into_log_file('Order Doc Sync Debug',$invoice_data,$Attachable,$lastRequest,$lastResponse,true);
								}
							}
						}						
						
						break;
					}
				}
			}			
		}		
	}

	# New
	public function is_sync_estimate_payment($invoice_data){		
		$_paid_date = $this->get_array_isset($invoice_data,'_paid_date','',true);
		if(empty($_paid_date)){
			return false;
		}

		$_transaction_id = $this->get_array_isset($invoice_data,'_transaction_id','',true);
		if(empty($_transaction_id)){
			return false;
		}

		$_order_currency = $this->get_array_isset($invoice_data,'_order_currency','',true);
		$_payment_method = $this->get_array_isset($invoice_data,'_payment_method','',true);

		# Empty/unmapped payment methods fall back to the "Other" mapping. Refs Xero#78
		$payment_method_map_data  = $this->get_pm_map_data_with_other_fallback($_payment_method,$_order_currency);

		$enable_payment = $this->get_array_isset($payment_method_map_data,'enable_payment',0,false);
		if($enable_payment == 1){
			return true;
		}

		return false;
	}

	public function PushEstimatePayment($payment_data){
		if($this->is_connected()){
			$wc_inv_id = (int) $this->get_array_isset($payment_data,'wc_inv_id',0);
			$payment_id = (int) $this->get_array_isset($payment_data,'wc_inv_id',0);
			$wc_inv_num = $this->get_array_isset($payment_data,'wc_inv_num','');

			$ord_id_num = ($wc_inv_num!='')?$wc_inv_num:$wc_inv_id;

			# Checkings
			$_paid_date = $this->get_array_isset($payment_data,'wc_inv_date','',true);
			if(empty($_paid_date)){
				return false;
			}

			$_transaction_id = $this->get_array_isset($payment_data,'_transaction_id','',true);

			if(empty($_transaction_id)){
				return false;
			}

			$payment_amount = (float) $this->get_array_isset($payment_data,'_order_total',0);
			if($payment_amount <= 0){
				return false;
			}
			
			$qbo_customerid = (int) $this->get_array_isset($payment_data,'qbo_customerid',0);

			if(!$qbo_customerid){
				$this->save_log('Export Payment Error Order #'.$ord_id_num,'QuickBooks customer not found!','Payment',0);
				return false;
			}			

			if(!$this->check_os_payment_get_obj($payment_data)){
				$Context = $this->Context;
				$realm = $this->realm;

				$PaymentService = new QuickBooks_IPP_Service_Payment();
				$Payment = new QuickBooks_IPP_Object_Payment();

				$_order_currency = $this->get_array_isset($payment_data,'_order_currency','',true);

				$_payment_method = $this->get_array_isset($payment_data,'_payment_method','',true);
				$_payment_method_title = $this->get_array_isset($payment_data,'_payment_method_title','',true);

				# Empty/unmapped payment methods fall back to the "Other" mapping. Refs Xero#78
				$pm_map_data = $this->get_pm_map_data_with_other_fallback($_payment_method,$_order_currency);

				$enable_payment = (int) $this->get_array_isset($pm_map_data,'enable_payment',0);

				if($enable_payment && $payment_amount>0){
					$qb_p_method_id = (int) $this->get_array_isset($pm_map_data,'qb_p_method_id',0);
					$qbo_account_id = (int) $this->get_array_isset($pm_map_data,'qbo_account_id',0);

					$RefNum = $ord_id_num;
					if($this->get_option('mw_wc_qbo_sync_qb_pmnt_ref_num_vf') == 'TXN_ID' && !empty($_transaction_id)){
						$RefNum = $_transaction_id;
					}
					
					if(strlen($RefNum) > 21){
						$RefNum = substr($RefNum,-21);
					}
					
					$Payment->setPaymentRefNum($RefNum);

					$_paid_date = $this->view_date($_paid_date);
					$Payment->setTxnDate($_paid_date);

					//Payment Currency
					$qbo_home_currency = $this->get_qbo_company_setting('h_currency');
					if($_order_currency!='' && $qbo_home_currency!='' && $_order_currency!=$qbo_home_currency){

						$currency_rate_date = $_paid_date;
						$currency_rate = $this->get_qbo_cur_rate($_order_currency,$currency_rate_date,$qbo_home_currency);

						$Payment->setCurrencyRef($_order_currency);
						$Payment->setExchangeRate($currency_rate);
					}

					if($qb_p_method_id>0){
						 $Payment->setPaymentMethodRef($qb_p_method_id);
					}

					$dtar_acc_id = $qbo_account_id;
					$Payment->setTotalAmt($payment_amount);

					$Payment->setCustomerRef("{-$qbo_customerid}");
					$Payment->setDepositToAccountRef("{-$dtar_acc_id}");

					$log_title = "";
					$log_details = "";
					$log_status = 0;
					
					//$this->_p($payment_data);
					//$this->_p($Payment);
					//return false;

					if ($resp = $PaymentService->add($Context, $realm, $Payment)){
						$qbo_pmnt_id = $this->qbo_clear_braces($resp);
						$log_title.="Export Payment Order #$ord_id_num\n";
						$log_details.="Payment for Order #$ord_id_num has been exported, QuickBooks Payment ID is #$qbo_pmnt_id";
						$log_status = 1;
						$this->save_payment_id_map($payment_id,$qbo_pmnt_id,1);
						$this->save_log($log_title,$log_details,'Payment',$log_status,true,'Add');
						$this->add_qbo_item_obj_into_log_file('Order Payment Add',$payment_data,$Payment,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse(),true);
						return $qbo_pmnt_id;

					}else{
						$res_err = $PaymentService->lastError($Context);
						$log_title.="Export Payment Error Order #$ord_id_num\n";
						$log_details.="Error:$res_err";
						$this->save_log($log_title,$log_details,'Payment',$log_status,true,'Add');
						$this->add_qbo_item_obj_into_log_file('Order Payment Add',$payment_data,$Payment,$this->get_IPP()->lastRequest(),$this->get_IPP()->lastResponse());
						return false;
					}
				}
			}
		}

		return false;
	}

	public function use_new_dash_connection_url(){
		return true;
	}

	public function get_new_dash_connection_url(){
		return 'https://dash.myworks.software';
	}

	public function get_new_dash_connect_manage_c_url(){
		return $this->get_new_dash_connection_url().'/dashboard';
		#/subscription-details-qbonline/{stripe_sub_id}
		#mw_wc_qbo_sync_stripe_sub_id
	}

	public function get_new_dash_user_dashboard_url(){
		return $this->get_new_dash_connection_url().'/dashboard';
	}

	public function use_new_qbo_local_data($dType=''){
		# $dType will be used in future if needed
		return true;
	}

	public function use_connection_interval_restriction(){
		return true;
	}

	public function get_time_difference_in_minutes($datetime1, $datetime2){
		$datetime1 = new DateTime($datetime1);
		$datetime2 = new DateTime($datetime2);
		$interval = $datetime1->diff($datetime2);
		$minutes = ($interval->days * 24 * 60) + ($interval->h * 60) + $interval->i;
		return $minutes;
	}
	
	/**
	 * Round all monetary values in invoice data to 2 decimal places
	 * 
	 * @param array $invoice_data The invoice data array
	 * @return array The invoice data with rounded monetary values
	 */
	public function round_invoice_monetary_data($invoice_data) {
		// List of monetary fields at the root level
		$monetary_fields = [
			'_order_shipping',
			'_order_shipping_tax', 
			'_order_tax',
			'_order_total',
			'_cart_discount',
			'_cart_discount_tax',
			'_stripe_fee',
			'_stripe_net',
			'_order_shipping_tax_base_currency',
			'_order_tax_base_currency',
			'_order_total_base_currency',
			'_order_shipping_base_currency',
			'order_shipping_total',
			'order_shipping_total_base_currency'
		];
		
		// Round root level monetary fields
		foreach ($monetary_fields as $field) {
			if (isset($invoice_data[$field]) && is_numeric($invoice_data[$field])) {
				$invoice_data[$field] = $this->round($invoice_data[$field], 2);
			}
		}
		
		// Round shipping details monetary fields
		if (isset($invoice_data['shipping_details']) && is_array($invoice_data['shipping_details'])) {
			foreach ($invoice_data['shipping_details'] as &$shipping) {
				if (isset($shipping['cost']) && is_numeric($shipping['cost'])) {
					$shipping['cost'] = $this->round($shipping['cost'], 2);
				}
				if (isset($shipping['total_tax']) && is_numeric($shipping['total_tax'])) {
					$shipping['total_tax'] = $this->round($shipping['total_tax'], 2);
				}
			}
		}
		
		// Round tax details monetary fields
		if (isset($invoice_data['tax_details']) && is_array($invoice_data['tax_details'])) {
			foreach ($invoice_data['tax_details'] as &$tax) {
				if (isset($tax['tax_amount']) && is_numeric($tax['tax_amount'])) {
					$tax['tax_amount'] = $this->round($tax['tax_amount'], 2);
				}
				if (isset($tax['shipping_tax_amount']) && is_numeric($tax['shipping_tax_amount'])) {
					$tax['shipping_tax_amount'] = $this->round($tax['shipping_tax_amount'], 2);
				}
			}
		}
		
		// Round line item monetary fields
		if (isset($invoice_data['qbo_inv_items']) && is_array($invoice_data['qbo_inv_items'])) {
			foreach ($invoice_data['qbo_inv_items'] as &$item) {
				$line_item_monetary_fields = [
					'line_subtotal',
					'line_subtotal_tax',
					'line_total',
					'line_tax',
					'cogs_value',
					'line_subtotal_base_currency',
					'line_subtotal_tax_base_currency',
					'line_total_base_currency',
					'line_tax_base_currency'
				];

				// 4 places, not 2, for the same reason UnitPrice uses 4 below: these are
				// components that get ADDED before they are sent, so rounding each one to a
				// penny puts the error into the sum. A tax-inclusive line of GBP 13.95 at 20%
				// splits into net 11.625 + tax 2.325; rounding both to 2 gives 11.63 + 2.33 =
				// 13.96, and TaxInclusiveAmt reaches QuickBooks a penny high - any line whose
				// net and tax both land on a half-penny rounds up twice. 4 places still strips
				// the float noise this rounding exists to remove (23.250000000000004 -> 23.25,
				// which is what #288 was for) while leaving genuine sub-penny precision alone.
				// Refs #447, #288.
				foreach ($line_item_monetary_fields as $field) {
					if (isset($item[$field]) && is_numeric($item[$field])) {
						$item[$field] = $this->round($item[$field], 4);
					}
				}

				// UnitPrice supports up to 4 decimal places in QBO API — preserves small unit prices (e.g. 0.0045)
				foreach (['UnitPrice', 'UnitPrice_base_currency'] as $field) {
					if (isset($item[$field]) && is_numeric($item[$field])) {
						$item[$field] = $this->round($item[$field], 4);
					}
				}
			}
		}
		
		// Round fee-related monetary fields
		if (isset($invoice_data['dc_gt_fees']) && is_array($invoice_data['dc_gt_fees'])) {
			foreach ($invoice_data['dc_gt_fees'] as &$fee) {
				if (isset($fee['_line_total']) && is_numeric($fee['_line_total'])) {
					$fee['_line_total'] = $this->round($fee['_line_total'], 2);
				}
			}
		}
		
		// Round gift card monetary fields
		$gift_card_fields = ['pw_gift_card', 'gift_card'];
		foreach ($gift_card_fields as $gc_field) {
			if (isset($invoice_data[$gc_field]) && is_array($invoice_data[$gc_field])) {
				foreach ($invoice_data[$gc_field] as &$gc) {
					if (isset($gc['amount']) && is_numeric($gc['amount'])) {
						$gc['amount'] = $this->round($gc['amount'], 2);
					}
					if (isset($gc['_line_total']) && is_numeric($gc['_line_total'])) {
						$gc['_line_total'] = $this->round($gc['_line_total'], 2);
					}
				}
			}
		}
		
		return $invoice_data;
	}

	/**
	 * Encrypt sensitive data like API secrets
	 *
	 * @param string $value Value to encrypt
	 * @return string Encrypted value
	 */
	/**
	 * Force connection refresh to update license metadata fields
	 *
	 * Call this on plugin update to ensure new license fields are populated
	 * (user_id, plan, billing_cycle, etc.)
	 *
	 * @since 3.0.4
	 * @return bool Whether connection refresh was successful
	 */
	public function force_connection_refresh() {
		// Check if license/access token exist
		$license = $this->get_option('mw_wc_qbo_sync_license');
		$access_token = $this->get_option('mw_wc_qbo_sync_access_token');

		if (empty($license) || empty($access_token)) {
			return false;
		}

		// Clear cached connection credentials to force fresh API call
		delete_option('mw_wc_qbo_sync_conn_cred_local_key');

		// Clear OAuth2 connection data cache if exists
		if ($this->option_checked('mw_wc_qbo_sync_is_oauth2_qb_connection_fa')) {
			delete_option('mw_wc_qbo_sync_oauth2_qbc_cn_d');
		}

		// Force credentials refresh by calling creds() with force remote flag
		try {
			$this->creds(true); // $f_remote = true forces remote fetch
			return true;
		} catch (Exception $e) {
			return false;
		}
	}

}
/*Class End*/

/*Frontend Functions(WP)*/
require_once plugin_dir_path( __FILE__ ) . 'class-myworks-wc-qbo-sync-lib-frontend.php';

/*Ext*/
require_once plugin_dir_path( __FILE__ ) . 'class-myworks-wc-qbo-sync-qbo-lib-ext.php';