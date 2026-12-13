<?php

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
class MyWorks_WC_QBO_Sync_Oth_Funcs {	
	
	/**
	 * Method description.
	 *
	 * @since    1.0.0
	 */
	protected $quickbooks_connection_dashboard_url='https://app.myworks.software';
	
	protected $is_valid_license = false;
	protected $plugin_license_status = '';
	
	private $license_data_for_conn_page_view;
	
	public function __construct(){
		/*
		if(!session_id()) {			
			session_start();
		}
		*/
	}
	
	/**/
	private function mw_license_lk_blank_check_run($licensekey,$localkey="",$realtime=false){
		$recent_llk = get_option('mw_wc_qbo_sync_localkey','');		
		if(empty($recent_llk)){
			$is_lbcr = true;
			$td = date('Y-m-d');
			$td_rc = 0;
			
			$lbcr_chk_opt = get_option('mw_wc_qbo_sync_lbcr_chk_count_dt','');
			if(!empty($lbcr_chk_opt) && is_array($lbcr_chk_opt)){
				if(isset($lbcr_chk_opt[$td])){
					$td_rc = (int) $lbcr_chk_opt[$td];
					if($td_rc  < 0){$td_rc = 0;}
					if($td_rc  >= 2){
						$is_lbcr = false;
					}
				}
			}
			
			if($is_lbcr){
				$td_rc++;
				$lbcr_nd = array();
				$lbcr_nd[$td] = $td_rc;
				
				update_option('mw_wc_qbo_sync_lbcr_chk_count_dt',$lbcr_nd);
				
				if($this->is_valid_license($licensekey,$localkey,true)){
					return true;
				}				
			}
		}
		
		return false;
	}
	
	public function is_valid_license($licensekey,$localkey="",$realtime=false){		
		if(!$this->is_valid_license){
			//$is_sn_chk = (get_option('mw_wc_qbo_sync_session_cn_ls_chk')=='true')?true:false;
			$is_sn_chk = false;
			$is_lc_func_run = false;
			if($is_sn_chk && $licensekey!='' && (!$realtime && !isset($_SESSION['mw_wc_qbo_sync_new_license_check']))){
				if(!isset($_SESSION['mw_wc_qbo_sync_rts_license_data'])){
					$license_data = $this->myworks_wc_qbo_sync_check_license($licensekey,$localkey);
					$is_lc_func_run = true;
					$_SESSION['mw_wc_qbo_sync_rts_license_data'] = $license_data;
				}else{
					$license_data = is_array($_SESSION['mw_wc_qbo_sync_rts_license_data']) ? array_map('sanitize_text_field', $_SESSION['mw_wc_qbo_sync_rts_license_data']) : array();
				}
			}else{
				$license_data = $this->myworks_wc_qbo_sync_check_license($licensekey,$localkey,$realtime);
				$is_lc_func_run = true;
			}
			
			if($is_lc_func_run){
				$this->mw_license_lk_blank_check_run($licensekey,$localkey,$realtime);
			}
			
			if($is_sn_chk){
				if(!$realtime && isset($_SESSION['mw_wc_qbo_sync_new_license_check'])){
					unset($_SESSION['mw_wc_qbo_sync_new_license_check']);
				}
			}		
			
			if(!$realtime && is_array($license_data) && count($license_data)){
				foreach($license_data as $ldk => $ldv){
					if($ldk!='status' && $ldk!='trial_expired'){
						unset($license_data[$ldk]);
					}
				}
			}
			
			$this->plugin_license_status = (isset($license_data['status']))?$license_data['status']:'';
			if(isset($license_data['status']) && $license_data['status']=='Active' && !isset($license_data['trial_expired'])){
				$this->is_valid_license = true;
			}else{
				if(isset($license_data['trial_expired'])){
					$this->plugin_license_status = 'Invalid';
				}				
			}			
		}
		
		return $this->is_valid_license;
	}
	
	public function get_license_status(){
		return $this->plugin_license_status;
	}
	
	public function lcf_debug_f($l_key,$llk,$rt,$orc){
		if(empty($l_key) || !is_admin()){
			return false;
		}
		return $this->myworks_wc_qbo_sync_check_license($l_key,$llk,$rt,$orc,true);
	}
	
	protected function myworks_wc_qbo_sync_check_license($licensekey,$localkey="",$realtime=false,$only_remote_check=false,$dc=false) {
		$results_df = array('status'=>'','nextduedate'=>'','billingcycle'=>'','productname'=>'','email'=>'','validdomain'=>'');
		$results = $results_df;
		if(empty($licensekey)){
			return $results;
		}
		//$realtime = true;
		
		$licensing_secret_key = 'QM8S20LSKJ03H3J'; #ALL
		
		
		// Enter the url to your WHMCS installation here
		$whmcsurl = $this->quickbooks_connection_dashboard_url.'/';
		// Must match what is specified in the MD5 Hash Verification field
		// of the licensing product that will be used with this check.  
		
		// The number of days to wait between performing remote license checks
		$localkeydays = 2;
		// The number of days to allow failover for after local key expiry
		$allowcheckfaildays = 7;

		// -----------------------------------
		//  -- Do not edit below this line --
		// -----------------------------------
		
		
		$check_token = time() . md5(mt_rand(1000000000, 9999999999) . $licensekey);
		$checkdate = date("Ymd");
		//$domain = $_SERVER['SERVER_NAME'];
		$domain = $this->get_plugin_domain();
	   //$usersip = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : $_SERVER['LOCAL_ADDR'];
	    $usersip = $this->get_plugin_ip();
		
		$dirpath = dirname(__FILE__);
		$verifyfilepath = 'modules/servers/licensing/verify.php';
		$localkeyvalid = false;
		# True only once a remote licensing response has actually been parsed. The local
		# key blob deliberately omits pulse_site_token, so a cached check must not read
		# its absence as "revoked". Refs #419
		$is_remote_response = false;
		
		$localkeyresults = array();
		if($this->use_new_dash_license_url()){
			$whmcsurl = 'https://dash.myworks.software/';
			$verifyfilepath = 'api/license';
		}		
		
		if (!$only_remote_check && $localkey) {
			$localkey = str_replace("\n", '', $localkey); # Remove the line breaks
			$localdata = substr($localkey, 0, strlen($localkey) - 32); # Extract License Data
			$md5hash = substr($localkey, strlen($localkey) - 32); # Extract MD5 Hash
			if ($md5hash == md5($localdata . $licensing_secret_key)) {
				$localdata = strrev($localdata); # Reverse the string
				$md5hash = substr($localdata, 0, 32); # Extract MD5 Hash
				$localdata = substr($localdata, 32); # Extract License Data
				$localdata = base64_decode($localdata);
				$localkeyresults = unserialize($localdata);
				$originalcheckdate = $localkeyresults['checkdate'];
				if ($md5hash == md5($originalcheckdate . $licensing_secret_key)) {
					$localexpiry = date("Ymd", mktime(0, 0, 0, date("m"), date("d") - $localkeydays, date("Y")));
					if ($originalcheckdate > $localexpiry) {
						$localkeyvalid = true;
						$results = $localkeyresults;
						if(is_array($results)){
							if(isset($results['validdomain'])){
								$validdomains = explode(',', $results['validdomain']);
								if (!in_array($domain, $validdomains)) {
									$localkeyvalid = false;
									$localkeyresults['status'] = "Invalid";
									$results = $results_df;
								}
							}
							
							/*
							if(isset($results['validip'])){
								$validips = explode(',', $results['validip']);
								if (!in_array($usersip, $validips)) {
									$localkeyvalid = false;
									$localkeyresults['status'] = "Invalid";
									$results = $results_df;
								}
							}
							*/
							
							/*
							if(isset($results['validdirectory'])){
								$validdirs = explode(',', $results['validdirectory']);
								if (!in_array($dirpath, $validdirs)) {
									$localkeyvalid = false;
									$localkeyresults['status'] = "Invalid";
									$results = $results_df;
								}
							}
							*/
						}						
					}else{
						if(!$dc){
							//delete_option('mw_wc_qbo_sync_localkey');
						}
						
						$realtime = true;
					}
				}
			}
		}
		
		if ((!$localkeyvalid && $realtime) || $only_remote_check) {			
			$responseCode = 0;
			$postfields = array(
				'licensekey' => $licensekey,
				'domain' => $domain,
				'ip' => $usersip,
				'dir' => $dirpath,
			);
			if ($check_token) $postfields['check_token'] = $check_token;
			$query_string = '';
			foreach ($postfields AS $k=>$v) {
				$query_string .= $k.'='.urlencode($v).'&';
			}
			if (function_exists('curl_exec')) {
				$ch = curl_init();
				curl_setopt($ch, CURLOPT_URL, $whmcsurl . $verifyfilepath);
				curl_setopt($ch, CURLOPT_POST, 1);
				curl_setopt($ch, CURLOPT_POSTFIELDS, $query_string);
				curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
				curl_setopt($ch, CURLOPT_POSTREDIR, 3);
				curl_setopt($ch, CURLOPT_TIMEOUT, 30);
				curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
				// Windows PHP ships with no CA trust store (curl.cainfo unset in php.ini),
				// so HTTPS curl_exec() fails TLS verification before any HTTP response exists
				// and the check surfaces as "Remote Check Failed" / "Invalid License key".
				// Point cURL at the CA bundle WordPress ships; other platforms are untouched.
				if (PHP_OS_FAMILY === 'Windows') {
					$wp_ca_bundle = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
					if (is_readable($wp_ca_bundle)) {
						curl_setopt($ch, CURLOPT_CAINFO, $wp_ca_bundle);
					}
				}
				$data = curl_exec($ch);
				$responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
				// A no-op since PHP 8.0 and deprecated in 8.5; still frees the handle on 7.x.
				if ( PHP_VERSION_ID < 80000 ) {
					curl_close( $ch ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated,WordPress.WP.AlternativeFunctions.curl_curl_close -- only reached on PHP 7.x.
				}
			} else {
				$responseCodePattern = '/^HTTP\/\d+\.\d+\s+(\d+)/';
				$fp = @fsockopen($whmcsurl, 80, $errno, $errstr, 5);
				if ($fp) {
					$newlinefeed = "\r\n";
					$header = "POST ".$whmcsurl . $verifyfilepath . " HTTP/1.0" . $newlinefeed;
					$header .= "Host: ".$whmcsurl . $newlinefeed;
					$header .= "Content-type: application/x-www-form-urlencoded" . $newlinefeed;
					$header .= "Content-length: ".@strlen($query_string) . $newlinefeed;
					$header .= "Connection: close" . $newlinefeed . $newlinefeed;
					$header .= $query_string;
					$data = $line = '';
					@stream_set_timeout($fp, 20);
					@fputs($fp, $header);
					$status = @socket_get_status($fp);
					while (!@feof($fp)&&$status) {
						$line = @fgets($fp, 1024);
						$patternMatches = array();
						if (!$responseCode
							&& preg_match($responseCodePattern, trim($line), $patternMatches)
						) {
							$responseCode = (empty($patternMatches[1])) ? 0 : $patternMatches[1];
						}
						$data .= $line;
						$status = @socket_get_status($fp);
					}
					@fclose ($fp);
				}
			}
			if ($responseCode != 200) {
				$localexpiry = date("Ymd", mktime(0, 0, 0, date("m"), date("d") - ($localkeydays + $allowcheckfaildays), date("Y")));
				if (isset($originalcheckdate) && $originalcheckdate > $localexpiry) {
					$results = $localkeyresults;
				} else {
					$results = array();
					$results['status'] = "Invalid";
					$results['description'] = "Remote Check Failed";
					return $results;
				}
			} else {
				# Only now is this genuinely a remote response. Setting the flag before the
				# request meant a non-200 that fell back to $localkeyresults still counted as
				# remote, and the local key carries no pulse_site_token - so the very failure
				# this guard exists to survive still wiped the stored token. Refs #419
				$is_remote_response = true;
				preg_match_all('/<(.*?)>([^<]+)<\/\\1>/i', $data, $matches);
				$results = array();
				foreach ($matches[1] AS $k=>$v) {
					$results[$v] = $matches[2][$k];
				}
			}
			if (!is_array($results)) {
				//die("Invalid License Server Response");
				return $results;
			}
			if (isset($results['md5hash'])) {
				if ($results['md5hash'] != md5($licensing_secret_key . $check_token)) {
					$results['status'] = "Invalid";
					$results['description'] = "MD5 Checksum Verification Failed";
					return $results;
				}
			}
			if ($results['status'] == "Active") {
				$results['checkdate'] = $checkdate;
				// Keep the per-site Pulse token out of the reversible local-key blob;
				// it lives only in the encrypted mw_wc_qbo_sync_pulse_site_token option. Refs #122.
				$localkey_results = $results;
				unset($localkey_results['pulse_site_token']);
				$data_encoded = serialize($localkey_results);
				$data_encoded = base64_encode($data_encoded);
				$data_encoded = md5($checkdate . $licensing_secret_key) . $data_encoded;
				$data_encoded = strrev($data_encoded);
				$data_encoded = $data_encoded . md5($data_encoded . $licensing_secret_key);
				$data_encoded = wordwrap($data_encoded, 80, "\n", true);
				$results['localkey'] = $data_encoded;
			}else{
				if(!$dc){
					delete_option('mw_wc_qbo_sync_localkey');
					// License confirmed non-active - stop Pulse (fail closed). Refs #122.
					update_option('mw_wc_qbo_sync_pulse_site_token', '');
				}				
			}			
			$results['remotecheck'] = true;
		}
		//$this->_p($results);
		if($dc){
			if(isset($results['localkey'])){unset($results['localkey']);}
			if(isset($results['md5hash'])){unset($results['md5hash']);}
			return $results;
		}
		
		/**/		
		if(!empty($results)){
			$ldfcpv = array();
			$ldfcpv['status'] = $results['status'];
			$ldfcpv['nextduedate'] = $results['nextduedate'];
			$ldfcpv['billingcycle'] = $results['billingcycle'];
			$l_pln = '';
			if(!empty($results['productname']) && strpos($results['productname'],' | ')!==false){
				$pn_arr = explode(' | ',$results['productname']);
				if(is_array($pn_arr) && count($pn_arr) == 2){
					$l_pln = $pn_arr[1];
				}
			}
			$ldfcpv['plan'] = $l_pln;
			$ldfcpv['productname'] = $results['productname'];
			$this->license_data_for_conn_page_view = $ldfcpv;
			
			$pd_ff_ext_ld = array();
			$pd_ff_ext_ld['email'] = $results['email'];
			$pd_ff_ext_ld['validdomain'] = $results['validdomain'];
			update_option('mw_wc_qbo_sync_pd_ff_ext_ld',$pd_ff_ext_ld);
		}		
		
		//
		if($licensekey!=''){
			update_option('mw_wc_qbo_sync_license',$licensekey);
		}
		if ($results["status"]=="Active" && isset($results["localkey"]) && $results["localkey"]!='') {			
			update_option('mw_wc_qbo_sync_localkey',$results["localkey"]);
		}
		if ($results["status"]=="Active"){			
			//24-03-2017
			$productname = $results["productname"];
			$serviceid = $results["serviceid"];
			$billingcycle = $results["billingcycle"];
			update_option('mw_wc_qbo_sync_service_id',$serviceid);

			# New - Dash
			$stripe_sub_id = (isset($results["stripe_sub_id"]))?trim($results["stripe_sub_id"]):'';
			update_option('mw_wc_qbo_sync_stripe_sub_id',$stripe_sub_id);

			// Store license metadata fields for Pulse integration and analytics
			if(!empty($results['userid'])) {
				update_option('mw_wc_qbo_sync_user_id', $results['userid']);
			}

			if(!empty($results['regdate'])) {
				update_option('mw_wc_qbo_sync_registration_date', strtotime($results['regdate']));
			}

			if(!empty($results['validdomain'])) {
				update_option('mw_wc_qbo_sync_domain', stripslashes($results['validdomain']));
			}

			if(!empty($results['email'])) {
				update_option('mw_wc_qbo_sync_user_email', $results['email']);
			}

			if(!empty($results['companyname'])) {
				update_option('mw_wc_qbo_sync_company_name', $results['companyname']);
			}

			if(!empty($results['registeredname'])) {
				update_option('mw_wc_qbo_sync_user_name', $results['registeredname']);
			}

			if(!empty($results['productname'])) {
				update_option('mw_wc_qbo_sync_productname', $results['productname']);
			}

			if(!empty($billingcycle)) {
				update_option('mw_wc_qbo_sync_billing_cycle', $billingcycle);
			}

			// Extract and store plan from productname
			if(!empty($results['productname']) && strpos($results['productname'], ' | ') !== false) {
				$pn_arr = explode(' | ', $results['productname']);
				if(is_array($pn_arr) && count($pn_arr) == 2) {
					$l_pln = $pn_arr[1];
					update_option('mw_wc_qbo_sync_current_plan', $l_pln);
					update_option('mw_wc_qbo_sync_plan', $l_pln);
				}
			}

			// Store third-party integration credentials if provided
			if(!empty($results['plugin_licensing_secret_key'])) {
				update_option('mw_wc_qbo_sync_plugin_licensing_secret_key', $results['plugin_licensing_secret_key']);
			}

			if(!empty($results['intercom_app_id'])) {
				update_option('mw_wc_qbo_sync_intercom_app_id', $results['intercom_app_id']);
			}

			if(!empty($results['intercom_secret'])) {
				// Encrypt the secret before storing
				$encrypted_secret = $this->encrypt_secret( $results['intercom_secret'] );
				update_option('mw_wc_qbo_sync_intercom_secret', $encrypted_secret);
			}

			if(!empty($results['mixpanel_token'])) {
				// Encrypt the token before storing
				$encrypted_token = $this->encrypt_secret( $results['mixpanel_token'] );
				update_option('mw_wc_qbo_sync_mixpanel_token', $encrypted_token);
			}

			// Refresh the per-site Pulse token on every active response; clear it when the
			// response omits it so Pulse fails closed (no stale token). Refs #122.
			# Only a remote response carries pulse_site_token. The local key strips it by
			# design, so running this on a cached check wiped the stored token and disabled
			# Pulse until the next remote check - then disabled it again on the next cached
			# call. Refs #419
			if ( $is_remote_response ) {
				$pulse_site_token = ( isset($results['pulse_site_token']) && is_string($results['pulse_site_token']) ) ? trim($results['pulse_site_token']) : '';
				if ( $pulse_site_token !== '' ) {
					update_option('mw_wc_qbo_sync_pulse_site_token', $this->encrypt_secret( $pulse_site_token ));
				} else {
					update_option('mw_wc_qbo_sync_pulse_site_token', '');
				}
			}

			if(strpos($productname,'Free Trial')!==false){
					$trialdaysleft = (int) 14-((strtotime(date("Y-m-d")) - strtotime($results["regdate"]))/86400);						
				if($trialdaysleft<0){
					//					
					delete_option('mw_wc_qbo_sync_localkey');
					delete_option('mw_wc_qbo_sync_access_token');
					// Trial expired - stop Pulse (fail closed). Refs #122.
					update_option('mw_wc_qbo_sync_pulse_site_token', '');
					$results['trial_expired'] = true;
					$trialdaysleft = 0;
				}
				$serviceid = $results["serviceid"];
				update_option('mw_wc_qbo_sync_trial_license','true');
				update_option('mw_wc_qbo_sync_trial_days_left',$trialdaysleft);
				update_option('mw_wc_qbo_sync_trial_license_serviceid',$serviceid);
			}else{
				delete_option('mw_wc_qbo_sync_trial_license');
				delete_option('mw_wc_qbo_sync_trial_days_left');
				delete_option('mw_wc_qbo_sync_trial_license_serviceid');
			}
			
			//
			if(strpos($billingcycle,'Monthly')!==false){
				update_option('mw_wc_qbo_sync_monthly_license','true');
			}else{
				delete_option('mw_wc_qbo_sync_monthly_license');
			}
		}
		unset($postfields,$data,$matches,$whmcsurl,$licensing_secret_key,$checkdate,$usersip,$localkeydays,$allowcheckfaildays,$md5hash);
		return $results;
	}
	
	public function get_ldfcpv(){
		return (array) $this->license_data_for_conn_page_view;
	}
	
	public function get_connection_iframe_extra_params(){
		$extra_param = '';
		$dirpath = $this->get_plugin_connection_dir();
		$usersip = $this->get_plugin_ip();		
		$dirpath = base64_encode($dirpath);
		$extra_param.='&wc_qbo_plugin_dirpath='.$dirpath;
		$usersip = base64_encode($usersip);
		$extra_param.='&wc_qbo_plugin_usersip='.$usersip;
		return $extra_param;
	}
	
	public function get_plugin_domain(){
		$u_sn = false;
		if($u_sn && isset($_SERVER['SERVER_NAME']) && !empty($_SERVER['SERVER_NAME'])){
			return sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME']));
		}else{
			$siteurl = get_option('siteurl'); //get_site_url
			if(!empty($siteurl)){
				$psurl = parse_url(esc_url_raw($siteurl));
				if(is_array($psurl) && isset($psurl['host'])){
					return sanitize_text_field($psurl['host']);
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
		$sname = ($u_sn && isset($_SERVER['SERVER_NAME']) && !empty($_SERVER['SERVER_NAME']))?sanitize_text_field(wp_unslash($_SERVER['SERVER_NAME'])):$this->get_plugin_domain();
		if(empty($usersip) && !empty($sname)){
			$usersip = sanitize_text_field(gethostbyname($sname));
		}
		return $usersip;
	}
	
	public function get_plugin_connection_dir(){
		$dirpath = dirname(__FILE__);
		return $dirpath;
	}
	
	public function myworks_wc_qbo_sync_set_session_msg($key='',$msg=''){
		if(!is_string($key) || empty($key)){
			return;
		}
		
		if(!isset($_SESSION['myworks_wc_qbo_sync_session_msg'])){
			$_SESSION['myworks_wc_qbo_sync_session_msg'] = array();     
		}

		// Sanitize message data before storing
		if(is_array($msg)){
			$msg = array_map('sanitize_text_field', $msg);
		} else {
			$msg = sanitize_text_field($msg);
		}

		$_SESSION['myworks_wc_qbo_sync_session_msg'][sanitize_text_field($key)] = $msg;        
	}

	public function myworks_wc_qbo_sync_show_session_msg($key='',$div_class=""){
		if(isset($_SESSION['myworks_wc_qbo_sync_session_msg'][$key]) && is_string($key)){
			$session_msg = sanitize_text_field($_SESSION['myworks_wc_qbo_sync_session_msg'][$key]);
			if(!empty($session_msg)){            
			echo '<div class="myworks_wc_qbo_sync_session_msg_div ' . esc_attr(sanitize_text_field($div_class)) . '">';
			if(is_array($session_msg)){
				$sanitized_msgs = array_map('sanitize_text_field', $session_msg);
				echo wp_kses_post(implode('<br />', $sanitized_msgs));
			}
			else{
				echo wp_kses_post(sanitize_text_field($session_msg));
			}
			echo '</div>';
			}

			unset($_SESSION['myworks_wc_qbo_sync_session_msg'][$key]);
		}
	}


	public function myworks_wc_qbo_sync_get_session_msg($key='',$div_class="",$unset=true){
		$return="";
		if(isset($_SESSION['myworks_wc_qbo_sync_session_msg'][$key]) && is_string($key)){
			$session_msg = sanitize_text_field($_SESSION['myworks_wc_qbo_sync_session_msg'][$key]);
			if(!empty($session_msg)){
				$return.='<div class="myworks_wc_qbo_sync_session_msg_div '.esc_attr(sanitize_text_field($div_class)).'">';
				if(is_array($session_msg)){
					$sanitized_msgs = array_map('sanitize_text_field', $session_msg);
					$return.= wp_kses_post(implode('<br />', $sanitized_msgs));
				}
				else{
					$return.= wp_kses_post(sanitize_text_field($session_msg));
				}
				$return.= '</div>';
			}
			if($unset){
			   unset($_SESSION['myworks_wc_qbo_sync_session_msg'][$key]); 
			}
		}
		return $return;    
	}
	
	public function myworks_wc_qbo_sync_now(){
		return date('Y-m-d H:i:s');
	}
	
	public function var_p($key=''){
		if($key!='' && is_string($key)){
			if(isset($_POST[$key])){
				if(!is_array($_POST[$key])){
					return trim(sanitize_text_field(wp_unslash($_POST[$key])));
				}
				else{
					return array_map('sanitize_text_field', wp_unslash($_POST[$key]));
				}
			}
		}
		return '';
	}

	public function var_g($key=''){
		if($key!='' && is_string($key)){
			if(isset($_GET[$key])){
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input is sanitized with sanitize_text_field() on next line
				return sanitize_text_field(trim(wp_unslash($_GET[$key])));
			}
		}
		return '';
	}
	
	public function _p($item=''){
		if(is_array($item) || is_object($item)){
			echo '<pre>'; 
			// Escape output for security - but this method should only be used for debugging in development
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Debug function for development only
			echo esc_html(print_r($item, true)); 
			echo '</pre>';
		}
		else{
			echo esc_html($item);
		}
	}

public function get_select2_js($item='select', $d_item='', $pvep='no') {
	$is_ajax_dd = (get_option('mw_wc_qbo_sync_select2_ajax') == 'true') ? 1 : 0;

	$json_data_url = '';
	if ($d_item == 'qbo_product') {
		$json_data_url = site_url('index.php?mw_qbo_sync_public_get_json_item_list=1&item=qbo_product');
	} elseif ($d_item == 'qbo_customer') {
		$json_data_url = site_url('index.php?mw_qbo_sync_public_get_json_item_list=1&item=qbo_customer');
	} elseif ($d_item == 'qbo_vendor') {
		$json_data_url = site_url('index.php?mw_qbo_sync_public_get_json_item_list=1&item=qbo_vendor');
	}

	$html = '';
	$html .= '<link href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.3/css/select2.min.css" rel="stylesheet" crossorigin="anonymous" />' . "\n";
	$html .= '<script src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.3/js/select2.min.js" crossorigin="anonymous"></script>' . "\n";
	$html .= '<script type="text/javascript">
	jQuery(document).ready(function(){
		jQuery("' . esc_attr(sanitize_text_field($item)) . '").addClass("mwqs_s2");
	});

	var d_item = "' . esc_url_raw(sanitize_text_field($d_item)) . '";
	var pvep = "' . esc_url_raw(sanitize_text_field($pvep)) . '";
	jQuery(function($){
		var is_ajax_dd = ' . $is_ajax_dd . ';
		jQuery("' . esc_attr(sanitize_text_field($item)) . '").each(function(){
			var s2_width = jQuery(this).closest("td").length ? "100%" : "resolve";
			if (jQuery(this).prop("multiple")) {
				jQuery(this).select2({width: s2_width});
			} else if (jQuery(this).hasClass("mwqs_dynamic_select") && is_ajax_dd == 1) {
				jQuery(this).select2({
					width: s2_width,
					ajax: {
						url: "' . esc_url_raw($json_data_url) . '",
						dataType: "json",
						delay: 250,
						data: function (params) {
							return {
								q: params.term
							};
						},
						processResults: function (data) {
							return {
								results: data
							};
						},
						cache: true
					},
					minimumInputLength: 3
				});
			} else {
				if (d_item == "qbo_product" && pvep != "yes") {
					jQuery(this).select2({
						width: s2_width,
						templateResult: mw_qb_s_s2_format,
						templateSelection: mw_qb_s_s2_format
					});
				} else {
					jQuery(this).select2({width: s2_width});
				}
			}
			jQuery(this).removeClass("mwqs_s2");
		});

		var head = $("head");
		var headlinklast = head.find("link[rel=\'stylesheet\']:last");
		var linkElement = "<style type=\'text/css\'>ul.select2-results__options li:first-child{padding:12px 0;}</style>";
		if (headlinklast.length) {
			headlinklast.after(linkElement);
		} else {
			head.append(linkElement);
		}
	});

	function mw_qb_s_s2_format(item) {
		var selectionText = item.text.replace("- SKU: ", "<br><b>SKU:</b> ");
		var returnString = jQuery("<span style=\'font-size:13px;\'>" + selectionText + "</span>");
		return returnString;
	}
	</script>';

	return $html;
}

	public function get_tablesorter_js($item = 'table') {
		$item = esc_attr(sanitize_text_field($item));
		$js = "<script src=\"https://cdnjs.cloudflare.com/ajax/libs/jquery.tablesorter/2.28.5/js/jquery.tablesorter.js\" crossorigin=\"anonymous\" onerror=\"console.error('Failed to load tablesorter from CDN')\"></script>\n";
		$js .= "<script type=\"text/javascript\">\n";
		$js .= "jQuery(function($){\n";
		$js .= "  //jQuery('{$item}').addClass('tablesorter-blue');\n";
		$js .= "  jQuery('{$item} th').css('cursor','pointer');\n";
		$js .= "  jQuery('{$item} th').each(function(){\n";
		$js .= "    var sort_th_title = jQuery(this).attr('title');\n";
		$js .= "    if (sort_th_title == null) {\n";
		$js .= "      sort_th_title = '';\n";
		$js .= "    }\n";
		$js .= "    if (sort_th_title == '') {\n";
		$js .= "      sort_th_title = jQuery(this).text();\n";
		$js .= "    }\n";
		$js .= "    sort_th_title = jQuery.trim(sort_th_title);\n";
		$js .= "    if (sort_th_title != '') {\n";
		$js .= "      sort_th_title = 'Sort By ' + sort_th_title;\n";
		$js .= "      jQuery(this).attr('title', sort_th_title);\n";
		$js .= "    } else {\n";
		$js .= "      //jQuery(this).addClass('{sorter: false}');\n";
		$js .= "      jQuery(this).attr('data-sorter','false');\n";
		$js .= "      jQuery(this).attr('data-filter','false');\n";
		$js .= "    }\n";
		$js .= "  });\n";
		$js .= "  if (jQuery.fn.tablesorter) {\n";
		$js .= "    jQuery('{$item}').tablesorter();\n";
		$js .= "  } else {\n";
		$js .= "    console.warn('Tablesorter plugin not loaded - table sorting disabled');\n";
		$js .= "  }\n";
		$js .= "});\n";
		$js .= "</script>\n";

		return $js;
	}

	public function get_bootstrap_switch_lib() {
		$html  = "<link rel='stylesheet' href='https://maxcdn.bootstrapcdn.com/bootstrap/3.3.7/css/bootstrap.min.css' type='text/css' media='all' crossorigin='anonymous' />\n";
		$html .= "<script type='text/javascript' src='https://maxcdn.bootstrapcdn.com/bootstrap/3.3.7/js/bootstrap.min.js' crossorigin='anonymous'></script>\n";
		$html .= "<link rel='stylesheet' href='https://cdnjs.cloudflare.com/ajax/libs/bootstrap-switch/3.3.4/css/bootstrap2/bootstrap-switch.css' type='text/css' media='all' crossorigin='anonymous' />\n";
		$html .= "<script type='text/javascript' src='https://cdnjs.cloudflare.com/ajax/libs/bootstrap-switch/3.3.4/js/bootstrap-switch.js' crossorigin='anonymous'></script>\n";
		return $html;
	}
	public function get_html_msg($title='',$body=''){
		$display = '
		<html>
			<head>
			<title>'.esc_html(sanitize_text_field($title)).'</title>
			</head>
			
			<body>
			'.wp_kses_post($body).'
			</body>
		</html>';
		return $display;
	}
	
	/**
	 * Verify nonce for form processing
	 */
	public function verify_nonce($action = 'mw_wc_qbo_sync_settings', $nonce_field = '_wpnonce'){
		if (!isset($_POST[$nonce_field]) || !wp_verify_nonce(sanitize_text_field( wp_unslash( $_POST[$nonce_field] ) ), $action)) {
			wp_die(esc_html__('Security check failed. Please try again.', 'mw_wc_qbo_sync'));
		}
	}

	public function get_plugin_settings_post_data(){
		// Verify nonce before processing form data
		// Note: This should be called by the calling method to verify nonce
		// $this->verify_nonce('mw_wc_qbo_sync_settings');

		//$this->_p($_POST);die;
		return array(
		//'mw_wc_qbo_sync_sandbox_mode' => isset($_POST['mw_wc_qbo_sync_sandbox_mode'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_sandbox_mode'])):'',
		
		'mw_wc_qbo_sync_default_qbo_item' => isset($_POST['mw_wc_qbo_sync_default_qbo_item'])?(int) $_POST['mw_wc_qbo_sync_default_qbo_item']:0,

		'mw_wc_qbo_sync_default_qbo_product_account' => isset($_POST['mw_wc_qbo_sync_default_qbo_product_account'])?(int) $_POST['mw_wc_qbo_sync_default_qbo_product_account']:0,

		'mw_wc_qbo_sync_default_qbo_asset_account' => isset($_POST['mw_wc_qbo_sync_default_qbo_asset_account'])?(int) $_POST['mw_wc_qbo_sync_default_qbo_asset_account']:0,

		'mw_wc_qbo_sync_default_qbo_expense_account' => isset($_POST['mw_wc_qbo_sync_default_qbo_expense_account'])?(int) $_POST['mw_wc_qbo_sync_default_qbo_expense_account']:0,
		
		'mw_wc_qbo_sync_default_qbo_discount_account' => isset($_POST['mw_wc_qbo_sync_default_qbo_discount_account'])?(int) $_POST['mw_wc_qbo_sync_default_qbo_discount_account']:0,

		'mw_wc_qbo_sync_default_coupon_code' => isset($_POST['mw_wc_qbo_sync_default_coupon_code'])?(int) $_POST['mw_wc_qbo_sync_default_coupon_code']:0,
		
		'mw_wc_qbo_sync_default_shipping_product' => isset($_POST['mw_wc_qbo_sync_default_shipping_product'])?(int) $_POST['mw_wc_qbo_sync_default_shipping_product']:0,
		
		'mw_wc_qbo_sync_txn_fee_li_qbo_item' => isset($_POST['mw_wc_qbo_sync_txn_fee_li_qbo_item'])?(int) $_POST['mw_wc_qbo_sync_txn_fee_li_qbo_item']:0,
		
		//'mw_wc_qbo_sync_order_as_sales_receipt' => isset($_POST['mw_wc_qbo_sync_order_as_sales_receipt'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_order_as_sales_receipt'])):'false',
		
		'mw_wc_qbo_sync_invoice_min_id' => isset($_POST['mw_wc_qbo_sync_invoice_min_id'])?(int) $_POST['mw_wc_qbo_sync_invoice_min_id']:0,
		
		'mw_wc_qbo_sync_qbo_inventory_start_date' => isset($_POST['mw_wc_qbo_sync_qbo_inventory_start_date'])?trim(sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qbo_inventory_start_date']))):'',
		
		'mw_wc_qbo_sync_null_invoice' => isset($_POST['mw_wc_qbo_sync_null_invoice'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_null_invoice'])):'false',
		
		'mw_wc_qbo_sync_invoice_notes' => isset($_POST['mw_wc_qbo_sync_invoice_notes'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invoice_notes'])):'false',
		
		'mw_wc_qbo_sync_invoice_note_id' => isset($_POST['mw_wc_qbo_sync_invoice_note_id'])?(int) $_POST['mw_wc_qbo_sync_invoice_note_id']:0,
		
		'mw_wc_qbo_sync_invoice_note_name' => isset($_POST['mw_wc_qbo_sync_invoice_note_name'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invoice_note_name'])):'',
		
		'mw_wc_qbo_sync_invoice_cancelled' => isset($_POST['mw_wc_qbo_sync_invoice_cancelled'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invoice_cancelled'])):'false',
		
		'mw_wc_qbo_sync_invoice_memo' => isset($_POST['mw_wc_qbo_sync_invoice_memo'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invoice_memo'])):'false',
		'mw_wc_qbo_sync_won_qbf_sync' => isset($_POST['mw_wc_qbo_sync_won_qbf_sync'])?trim(sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_won_qbf_sync']))):'',
		
		'mw_wc_qbo_sync_onli_qbo_product' => isset($_POST['mw_wc_qbo_sync_onli_qbo_product'])?(int) $_POST['mw_wc_qbo_sync_onli_qbo_product']:0,
		
		'mw_wc_qbo_sync_use_qb_next_ord_num_iowon' => isset($_POST['mw_wc_qbo_sync_use_qb_next_ord_num_iowon'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_use_qb_next_ord_num_iowon'])):'false',

		'mw_wc_qbo_sync_use_wc_custom_order_number' => isset($_POST['mw_wc_qbo_sync_use_wc_custom_order_number'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_use_wc_custom_order_number'])):'',

		'mw_wc_qbo_sync_order_doc_num_prefix' => isset($_POST['mw_wc_qbo_sync_order_doc_num_prefix'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_order_doc_num_prefix'])):'',
		
		'mw_wc_qbo_sync_invoice_memo_statement' => isset($_POST['mw_wc_qbo_sync_invoice_memo_statement'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invoice_memo_statement'])):'false',
		
		'mw_wc_qbo_sync_invoice_date' => isset($_POST['mw_wc_qbo_sync_invoice_date'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invoice_date'])):'false',
		
		'mw_wc_qbo_sync_tax_rule' => isset($_POST['mw_wc_qbo_sync_tax_rule'])?(int) $_POST['mw_wc_qbo_sync_tax_rule']:0,
		
		'mw_wc_qbo_sync_tax_format' => isset($_POST['mw_wc_qbo_sync_tax_format'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_tax_format'])):'',
		
		'mw_wc_qbo_sync_odr_tax_as_li' => isset($_POST['mw_wc_qbo_sync_odr_tax_as_li'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_odr_tax_as_li'])):'false',
		'mw_wc_qbo_sync_odr_shipping_as_li' => isset($_POST['mw_wc_qbo_sync_odr_shipping_as_li'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_odr_shipping_as_li'])):'false',
		
		'mw_wc_qbo_sync_set_bemail_to_cus_email_addr' => isset($_POST['mw_wc_qbo_sync_set_bemail_to_cus_email_addr'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_set_bemail_to_cus_email_addr'])):'false',
		
		//
		'mw_wc_qbo_sync_po_sync_after_ord_ed' => isset($_POST['mw_wc_qbo_sync_po_sync_after_ord_ed'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_po_sync_after_ord_ed'])):'false',
		
		'mw_wc_qbo_sync_po_sync_after_ord_qb_vendor' => isset($_POST['mw_wc_qbo_sync_po_sync_after_ord_qb_vendor'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_po_sync_after_ord_qb_vendor'])):'',
		
		'mw_wc_qbo_sync_po_sync_after_ord_pa_acc' => isset($_POST['mw_wc_qbo_sync_po_sync_after_ord_pa_acc'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_po_sync_after_ord_pa_acc'])):'',
		
		'mw_wc_qbo_sync_otli_qbo_product' => isset($_POST['mw_wc_qbo_sync_otli_qbo_product'])?(int) $_POST['mw_wc_qbo_sync_otli_qbo_product']:0,		
		
		'mw_wc_qbo_sync_append_client' => isset($_POST['mw_wc_qbo_sync_append_client'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_append_client'])):'false',
		
		'mw_wc_qbo_sync_display_name_pattern' => isset($_POST['mw_wc_qbo_sync_display_name_pattern'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_display_name_pattern'])):'',
		
		'mw_wc_qbo_sync_client_sort_order' => isset($_POST['mw_wc_qbo_sync_client_sort_order'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_client_sort_order'])):'',
		'mw_wc_qbo_sync_qb_customer_type_fnc' => isset($_POST['mw_wc_qbo_sync_qb_customer_type_fnc'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_customer_type_fnc'])):'',
		
		'mw_wc_qbo_sync_client_check_email' => isset($_POST['mw_wc_qbo_sync_client_check_email'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_client_check_email'])):'false',
		
		'mw_wc_qbo_sync_block_new_cus_sync_qb' => isset($_POST['mw_wc_qbo_sync_block_new_cus_sync_qb'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_block_new_cus_sync_qb'])):'false',
		
		'mw_wc_qbo_sync_pull_enable' => isset($_POST['mw_wc_qbo_sync_pull_enable'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_pull_enable'])):'false',
		'mw_wc_qbo_sync_product_pull_wc_status' => isset($_POST['mw_wc_qbo_sync_product_pull_wc_status'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_product_pull_wc_status'])):'',
		'mw_wc_qbo_sync_product_pull_desc_field' => isset($_POST['mw_wc_qbo_sync_product_pull_desc_field'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_product_pull_desc_field'])):'none',
		//
		'mw_wc_qbo_sync_produc_push_purchase_desc_field' => isset($_POST['mw_wc_qbo_sync_produc_push_purchase_desc_field'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_produc_push_purchase_desc_field'])):'none',
		
		'mw_wc_qbo_sync_product_pull_wpn_field' => isset($_POST['mw_wc_qbo_sync_product_pull_wpn_field'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_product_pull_wpn_field'])):'',
		
		'mw_wc_qbo_sync_product_push_qpn_field' => isset($_POST['mw_wc_qbo_sync_product_push_qpn_field'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_product_push_qpn_field'])):'',
		
		'mw_wc_qbo_sync_product_push_qsku_field' => isset($_POST['mw_wc_qbo_sync_product_push_qsku_field'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_product_push_qsku_field'])):'_sku',
		
		'mw_wc_qbo_sync_auto_pull_client' => isset($_POST['mw_wc_qbo_sync_auto_pull_client'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_auto_pull_client'])):'',
		
		'mw_wc_qbo_sync_auto_pull_invoice' => isset($_POST['mw_wc_qbo_sync_auto_pull_invoice'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_auto_pull_invoice'])):'',
		
		'mw_wc_qbo_sync_auto_pull_payment' => isset($_POST['mw_wc_qbo_sync_auto_pull_payment'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_auto_pull_payment'])):'',
		
		'mw_wc_qbo_sync_auto_pull_limit' => isset($_POST['mw_wc_qbo_sync_auto_pull_limit'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_auto_pull_limit'])):'',
		
		'mw_wc_qbo_sync_auto_pull_interval' => isset($_POST['mw_wc_qbo_sync_auto_pull_interval'])?(int) $_POST['mw_wc_qbo_sync_auto_pull_interval']:0,
		'mw_wc_qbo_sync_webhook_enable' => isset($_POST['mw_wc_qbo_sync_webhook_enable'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_webhook_enable'])):'false',
		'mw_wc_qbo_sync_webhook_items' => (isset($_POST['mw_wc_qbo_sync_webhook_items']) && is_array($_POST['mw_wc_qbo_sync_webhook_items']) && count($_POST['mw_wc_qbo_sync_webhook_items']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_webhook_items']))):'',
		
		'mw_wc_qbo_sync_pause_up_qbo_conection' => isset($_POST['mw_wc_qbo_sync_pause_up_qbo_conection'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_pause_up_qbo_conection'])):'false',

		'mw_wc_qbo_sync_rt_push_enable' => isset($_POST['mw_wc_qbo_sync_rt_push_enable'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_rt_push_enable'])):'false',
		'mw_wc_qbo_sync_rt_push_items' => (isset($_POST['mw_wc_qbo_sync_rt_push_items']) && is_array($_POST['mw_wc_qbo_sync_rt_push_items']) && count($_POST['mw_wc_qbo_sync_rt_push_items']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_rt_push_items']))):'',
		
		'mw_wc_qbo_sync_queue_cron_interval_time' => isset($_POST['mw_wc_qbo_sync_queue_cron_interval_time'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_queue_cron_interval_time'])):'',
		
		'mw_wc_qbo_sync_inv_sr_txn_qb_class' => isset($_POST['mw_wc_qbo_sync_inv_sr_txn_qb_class'])?trim(sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_inv_sr_txn_qb_class']))):'',
		'mw_wc_qbo_sync_inv_sr_txn_qb_department' => isset($_POST['mw_wc_qbo_sync_inv_sr_txn_qb_department'])?trim(sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_inv_sr_txn_qb_department']))):'',
		// Multi-select: array of def_id:val_id combos, persisted as comma-joined string.
		'mw_wc_qbo_sync_inv_sr_txn_qb_dimension' => isset($_POST['mw_wc_qbo_sync_inv_sr_txn_qb_dimension'])
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the following line / at point of use; the sniff only sees the access statement
			? implode(',', array_filter(array_map(function($v){ return trim(sanitize_text_field($v)); }, (array) wp_unslash($_POST['mw_wc_qbo_sync_inv_sr_txn_qb_dimension']))))
			: '',
		
		'mw_wc_qbo_sync_disable_realtime_sync' => isset($_POST['mw_wc_qbo_sync_disable_realtime_sync'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_disable_realtime_sync'])):'false',
		
		'mw_wc_qbo_sync_disable_sync_status' => isset($_POST['mw_wc_qbo_sync_disable_sync_status'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_disable_sync_status'])):'false',
		
		'mw_wc_qbo_sync_disable_realtime_client_update' => isset($_POST['mw_wc_qbo_sync_disable_realtime_client_update'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_disable_realtime_client_update'])):'false',
		
		'mw_wc_qbo_sync_enable_invoice_prefix' => isset($_POST['mw_wc_qbo_sync_enable_invoice_prefix'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_enable_invoice_prefix'])):'false',
		'mw_wc_qbo_sync_qbo_invoice' => isset($_POST['mw_wc_qbo_sync_qbo_invoice'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qbo_invoice'])):'false',
		
		'mw_wc_qbo_sync_email_log' => isset($_POST['mw_wc_qbo_sync_email_log'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_email_log'])):'false',
		'mw_wc_qbo_sync_err_add_item_obj_into_log_file' => isset($_POST['mw_wc_qbo_sync_err_add_item_obj_into_log_file'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_err_add_item_obj_into_log_file'])):'false',
		'mw_wc_qbo_sync_qbo_push_invoice_date' => isset($_POST['mw_wc_qbo_sync_qbo_push_invoice_date'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qbo_push_invoice_date'])):'false',
		'mw_wc_qbo_sync_success_add_item_obj_into_log_file' => isset($_POST['mw_wc_qbo_sync_success_add_item_obj_into_log_file'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_success_add_item_obj_into_log_file'])):'false',
		
		'mw_wc_qbo_sync_success_add_ccqii_debug_ids_into_log' => isset($_POST['mw_wc_qbo_sync_success_add_ccqii_debug_ids_into_log'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_success_add_ccqii_debug_ids_into_log'])):'false',
		
		'mw_wc_qbo_sync_save_log_for' => isset($_POST['mw_wc_qbo_sync_save_log_for'])?(int) sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_save_log_for'])):'',
		'mw_wc_qbo_sync_wc_qbo_product_desc' => isset($_POST['mw_wc_qbo_sync_wc_qbo_product_desc'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_wc_qbo_product_desc'])):'false',
		'mw_wc_qbo_sync_auto_refresh' => isset($_POST['mw_wc_qbo_sync_auto_refresh'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_auto_refresh'])):'false',
		// Dropdown value is a WordPress user ID (see get_admin_user_dropdown_list()), not an email; sanitize as an int. sanitize_email() wiped the ID to ''.
		'mw_wc_qbo_sync_admin_email' => isset($_POST['mw_wc_qbo_sync_admin_email'])?absint(wp_unslash($_POST['mw_wc_qbo_sync_admin_email'])):0,
		//'mw_wc_qbo_sync_customer_qbo_check' => isset($_POST['mw_wc_qbo_sync_customer_qbo_check'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_customer_qbo_check'])):'',
		'mw_wc_qbo_sync_customer_qbo_check' => 'true',
		'mw_wc_qbo_sync_customer_qbo_check_ship_addr' => isset($_POST['mw_wc_qbo_sync_customer_qbo_check_ship_addr'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_customer_qbo_check_ship_addr'])):'false',
		
		'mw_wc_qbo_sync_customer_match_by_name' => isset($_POST['mw_wc_qbo_sync_customer_match_by_name'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_customer_match_by_name'])):'false',
		
		'mw_wc_qbo_sync_select2_ajax' => isset($_POST['mw_wc_qbo_sync_select2_ajax'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_select2_ajax'])):'false',
		'mw_wc_qbo_sync_orders_to_specific_cust' => intval(isset($_POST['mw_wc_qbo_sync_orders_to_specific_cust'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_orders_to_specific_cust'])):''),
		'mw_wc_qbo_sync_orders_to_specific_cust_opt' => isset($_POST['mw_wc_qbo_sync_orders_to_specific_cust_opt'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_orders_to_specific_cust_opt'])):'false',
		'mw_wc_qbo_sync_store_currency' => (isset($_POST['mw_wc_qbo_sync_store_currency']) && is_array($_POST['mw_wc_qbo_sync_store_currency']) && count($_POST['mw_wc_qbo_sync_store_currency']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_store_currency']))):'',
		
		'mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses' => (isset($_POST['mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses']) && is_array($_POST['mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses']) && count($_POST['mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses']))):'',
		
		'mw_wc_qbo_sync_pmnt_pull_order_status' => isset($_POST['mw_wc_qbo_sync_pmnt_pull_order_status'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_pmnt_pull_order_status'])):'',
		'mw_wc_qbo_sync_db_fix' => isset($_POST['mw_wc_qbo_sync_db_fix'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_db_fix'])):'false',
		
		//'mw_wc_qbo_sync_session_cn_ls_chk' => isset($_POST['mw_wc_qbo_sync_session_cn_ls_chk'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_session_cn_ls_chk'])):'',
		'mw_wc_qbo_sync_session_cn_ls_chk' => 'false',
		'mw_wc_qbo_sync_customer_qbo_check_billing_company' => isset($_POST['mw_wc_qbo_sync_customer_qbo_check_billing_company'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_customer_qbo_check_billing_company'])):'false',
		
		'mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name' => isset($_POST['mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name'])):'false',
		
		'mw_wc_qbo_sync_wam_mng_inv_ed' => isset($_POST['mw_wc_qbo_sync_wam_mng_inv_ed'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_wam_mng_inv_ed'])):'false',
		
		'mw_wc_qbo_sync_sqaiw_v_sec' => isset($_POST['mw_wc_qbo_sync_sqaiw_v_sec'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_sqaiw_v_sec'])):'false',
		'mw_wc_qbo_sync_wam_mng_inv_qrts' => isset($_POST['mw_wc_qbo_sync_wam_mng_inv_qrts'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_wam_mng_inv_qrts'])):'',
		
		'mw_wc_qbo_sync_force_shipping_line_item' => isset($_POST['mw_wc_qbo_sync_force_shipping_line_item'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_force_shipping_line_item'])):'false',
		
		'mw_wc_qbo_sync_skip_os_lid' => isset($_POST['mw_wc_qbo_sync_skip_os_lid'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_skip_os_lid'])):'false',
		'mw_wc_qbo_sync_inv_sr_qb_lid_val' => isset($_POST['mw_wc_qbo_sync_inv_sr_qb_lid_val'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_inv_sr_qb_lid_val'])):'',
		//
		'mw_wc_qbo_sync_qb_ord_df_val' => isset($_POST['mw_wc_qbo_sync_qb_ord_df_val'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_ord_df_val'])):'',
		
		'mw_wc_qbo_sync_qb_pmnt_ref_num_vf' => isset($_POST['mw_wc_qbo_sync_qb_pmnt_ref_num_vf'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_pmnt_ref_num_vf'])):'',
		
		//
		'mw_wc_qbo_sync_qb_o_print_status_v' => isset($_POST['mw_wc_qbo_sync_qb_o_print_status_v'])?sanitize_text_field( wp_unslash( $_POST['mw_wc_qbo_sync_qb_o_print_status_v'] ) ):'',
		'mw_wc_qbo_sync_qb_etpe_ops_o' => isset($_POST['mw_wc_qbo_sync_qb_etpe_ops_o'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_etpe_ops_o'])):'',
		'mw_wc_qbo_sync_qb_soli_sv' => isset($_POST['mw_wc_qbo_sync_qb_soli_sv'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_soli_sv'])):'',
		
		'mw_wc_qbo_sync_wolim_iqilid_desc' => isset($_POST['mw_wc_qbo_sync_wolim_iqilid_desc'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_wolim_iqilid_desc'])):'false',

		'mw_wc_qbo_sync_oaslim_iqbld' => isset($_POST['mw_wc_qbo_sync_oaslim_iqbld'])?sanitize_text_field(trim(wp_unslash($_POST['mw_wc_qbo_sync_oaslim_iqbld']))):'', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		
		'mw_wc_qbo_sync_discount_as_separate_line_item' => isset($_POST['mw_wc_qbo_sync_discount_as_separate_line_item'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_discount_as_separate_line_item'])):'false',

		'mw_wc_qbo_sync_default_quickBooks_discount_line_item' => isset($_POST['mw_wc_qbo_sync_default_quickBooks_discount_line_item'])?(int) $_POST['mw_wc_qbo_sync_default_quickBooks_discount_line_item']:0,
		
		'mw_wc_qbo_sync_send_inv_sr_afsi_qb_option' => isset($_POST['mw_wc_qbo_sync_send_inv_sr_afsi_qb_option'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_send_inv_sr_afsi_qb_option'])):'d_n_e',
		
		'mw_wc_qbo_sync_no_ad_discount_li' => isset($_POST['mw_wc_qbo_sync_no_ad_discount_li'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_no_ad_discount_li'])):'false',
		
		'mw_wc_qbo_sync_qb_sdioli_isli' => isset($_POST['mw_wc_qbo_sync_qb_sdioli_isli'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_sdioli_isli'])):'false',
		
		//
		'mw_wc_qbo_sync_sync_txn_fee_as_ng_li' => isset($_POST['mw_wc_qbo_sync_sync_txn_fee_as_ng_li'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_sync_txn_fee_as_ng_li'])):'false',
		//
		'mw_wc_qbo_sync_sync_skip_cf_ibs_addr' => isset($_POST['mw_wc_qbo_sync_sync_skip_cf_ibs_addr'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_sync_skip_cf_ibs_addr'])):'false',
		
		'mw_wc_qbo_sync_use_qb_ba_for_eqc' => isset($_POST['mw_wc_qbo_sync_use_qb_ba_for_eqc'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_use_qb_ba_for_eqc'])):'false',
		
		'mw_wc_qbo_sync_qb_ns_shipping_li_if_z' => isset($_POST['mw_wc_qbo_sync_qb_ns_shipping_li_if_z'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_ns_shipping_li_if_z'])):'false',
		
		'mw_wc_qbo_sync_qb_ap_tx_aft_discount' => isset($_POST['mw_wc_qbo_sync_qb_ap_tx_aft_discount'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_ap_tx_aft_discount'])):'false',
		
		'mw_wc_qbo_sync_specific_order_status' => (isset($_POST['mw_wc_qbo_sync_specific_order_status']) && is_array($_POST['mw_wc_qbo_sync_specific_order_status']) && count($_POST['mw_wc_qbo_sync_specific_order_status']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_specific_order_status']))):'',
		
		'mw_wc_qbo_sync_wc_cust_role' => (isset($_POST['mw_wc_qbo_sync_wc_cust_role']) && is_array($_POST['mw_wc_qbo_sync_wc_cust_role']) && count($_POST['mw_wc_qbo_sync_wc_cust_role']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_wc_cust_role']))):'',
		
		'mw_wc_qbo_sync_wc_cust_role_sync_as_cus' => (isset($_POST['mw_wc_qbo_sync_wc_cust_role_sync_as_cus']) && is_array($_POST['mw_wc_qbo_sync_wc_cust_role_sync_as_cus']) && count($_POST['mw_wc_qbo_sync_wc_cust_role_sync_as_cus']))?implode(',',array_map('sanitize_text_field', wp_unslash($_POST['mw_wc_qbo_sync_wc_cust_role_sync_as_cus']))):'',
		
		'mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl' => isset($_POST['mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl'])):'false',
		
		'mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl_pull' => isset($_POST['mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl_pull'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl_pull'])):'false',
		
		'mw_wc_qbo_sync_invnt_pull_set_prd_stock_sts' => isset($_POST['mw_wc_qbo_sync_invnt_pull_set_prd_stock_sts'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_invnt_pull_set_prd_stock_sts'])):'false',
		
		'mw_wc_qbo_sync_hide_vpp_fmp_pages' => isset($_POST['mw_wc_qbo_sync_hide_vpp_fmp_pages'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_hide_vpp_fmp_pages'])):'false',
		/*
		'mw_wc_qbo_sync_ignore_cdc_for_invnt_import' => isset($_POST['mw_wc_qbo_sync_ignore_cdc_for_invnt_import'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_ignore_cdc_for_invnt_import'])):'false',
		*/
		
		//
		'mw_wc_qbo_sync_allow_cdc_for_invnt_import' => isset($_POST['mw_wc_qbo_sync_allow_cdc_for_invnt_import'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_allow_cdc_for_invnt_import'])):'false',
		
		//
		'mw_wc_qbo_sync_allow_cdc_for_prc_import' => isset($_POST['mw_wc_qbo_sync_allow_cdc_for_prc_import'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_allow_cdc_for_prc_import'])):'false',
		
		'mw_wc_qbo_sync_ivnt_pull_interval_time' => isset($_POST['mw_wc_qbo_sync_ivnt_pull_interval_time'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_ivnt_pull_interval_time'])):'',
		
		//
		'mw_wc_qbo_sync_prc_pull_interval_time' => isset($_POST['mw_wc_qbo_sync_prc_pull_interval_time'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_prc_pull_interval_time'])):'',
		
		//
		'mw_wc_qbo_sync_os_price_fp_update' => isset($_POST['mw_wc_qbo_sync_os_price_fp_update'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_os_price_fp_update'])):'false',
		'mw_wc_qbo_sync_os_cost_fp_update' => isset($_POST['mw_wc_qbo_sync_os_cost_fp_update'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_os_cost_fp_update'])):'false',
		
		'mw_wc_qbo_sync_sync_product_images_pp' => isset($_POST['mw_wc_qbo_sync_sync_product_images_pp'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_sync_product_images_pp'])):'false',
		
		'mw_wc_qbo_sync_ca_ruso_dqs' => isset($_POST['mw_wc_qbo_sync_ca_ruso_dqs'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_ca_ruso_dqs'])):'false',
		'mw_wc_qbo_sync_qb_ed_invt_s_frc' => isset($_POST['mw_wc_qbo_sync_qb_ed_invt_s_frc'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_qb_ed_invt_s_frc'])):'false',
		
		'mw_wc_qbo_sync_os_skip_uprice_l_item' => isset($_POST['mw_wc_qbo_sync_os_skip_uprice_l_item'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_os_skip_uprice_l_item'])):'false',
		
		'mw_wc_qbo_sync_use_lt_if_ist_l_item' => isset($_POST['mw_wc_qbo_sync_use_lt_if_ist_l_item'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_use_lt_if_ist_l_item'])):'false',
		
		'mw_wc_qbo_sync_enable_d_o_q_add_p' => isset($_POST['mw_wc_qbo_sync_enable_d_o_q_add_p'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_enable_d_o_q_add_p'])):'false',
		
		//
		'mw_wc_qbo_sync_zero_ord_spl_qb_class' => isset($_POST['mw_wc_qbo_sync_zero_ord_spl_qb_class'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_zero_ord_spl_qb_class'])):'',

		//
		'mw_wc_qbo_sync_all_order_to_customer' => isset($_POST['mw_wc_qbo_sync_all_order_to_customer'])?sanitize_text_field(wp_unslash($_POST['mw_wc_qbo_sync_all_order_to_customer'])):'',
		
		
		);
	}
	
	public function get_plugin_option_keys(){
		$option_keys = array(
		'mw_wc_qbo_sync_sandbox_mode',
		'mw_wc_qbo_sync_default_qbo_item',
		'mw_wc_qbo_sync_default_qbo_product_account',
		'mw_wc_qbo_sync_default_qbo_asset_account',
		'mw_wc_qbo_sync_default_qbo_expense_account',
		'mw_wc_qbo_sync_default_qbo_discount_account',
		'mw_wc_qbo_sync_default_coupon_code',
		'mw_wc_qbo_sync_default_shipping_product',
		'mw_wc_qbo_sync_txn_fee_li_qbo_item',

		'mw_wc_qbo_sync_discount_as_separate_line_item',
		'mw_wc_qbo_sync_default_quickBooks_discount_line_item',
		
		'mw_wc_qbo_sync_order_as_sales_receipt',
		'mw_wc_qbo_sync_invoice_min_id',
		'mw_wc_qbo_sync_null_invoice',
		'mw_wc_qbo_sync_invoice_notes',
		'mw_wc_qbo_sync_invoice_note_id',
		'mw_wc_qbo_sync_invoice_note_name',
		'mw_wc_qbo_sync_invoice_cancelled',
		'mw_wc_qbo_sync_invoice_memo',
		'mw_wc_qbo_sync_won_qbf_sync',
		'mw_wc_qbo_sync_onli_qbo_product',
		
		'mw_wc_qbo_sync_use_qb_next_ord_num_iowon',
		'mw_wc_qbo_sync_use_wc_custom_order_number',
		'mw_wc_qbo_sync_order_doc_num_prefix',
		'mw_wc_qbo_sync_invoice_memo_statement',
		'mw_wc_qbo_sync_invoice_date',
		'mw_wc_qbo_sync_tax_rule',
		'mw_wc_qbo_sync_tax_format',
		
		'mw_wc_qbo_sync_odr_tax_as_li',
		'mw_wc_qbo_sync_odr_shipping_as_li',
		'mw_wc_qbo_sync_set_bemail_to_cus_email_addr',
		
		'mw_wc_qbo_sync_po_sync_after_ord_ed',
		'mw_wc_qbo_sync_po_sync_after_ord_qb_vendor',
		'mw_wc_qbo_sync_po_sync_after_ord_pa_acc',
		
		'mw_wc_qbo_sync_otli_qbo_product',
		
		'mw_wc_qbo_sync_append_client',
		'mw_wc_qbo_sync_display_name_pattern',
		'mw_wc_qbo_sync_client_sort_order',
		'mw_wc_qbo_sync_qb_customer_type_fnc',
		'mw_wc_qbo_sync_client_check_email',
		'mw_wc_qbo_sync_block_new_cus_sync_qb',
		'mw_wc_qbo_sync_pull_enable',
		'mw_wc_qbo_sync_product_pull_wc_status',
		'mw_wc_qbo_sync_product_pull_desc_field',
		//
		'mw_wc_qbo_sync_produc_push_purchase_desc_field',
		'mw_wc_qbo_sync_product_pull_wpn_field',
		'mw_wc_qbo_sync_product_push_qpn_field',
		'mw_wc_qbo_sync_product_push_qsku_field',
		
		'mw_wc_qbo_sync_auto_pull_client',
		'mw_wc_qbo_sync_auto_pull_invoice',
		'mw_wc_qbo_sync_auto_pull_payment',
		'mw_wc_qbo_sync_auto_pull_limit',
		'mw_wc_qbo_sync_auto_pull_interval',
		'mw_wc_qbo_sync_webhook_enable',
		'mw_wc_qbo_sync_webhook_items',
		'mw_wc_qbo_sync_rt_push_enable',
		'mw_wc_qbo_sync_rt_push_items',
		'mw_wc_qbo_sync_disable_realtime_sync',
		'mw_wc_qbo_sync_disable_sync_status',
		'mw_wc_qbo_sync_disable_realtime_client_update',
		'mw_wc_qbo_sync_enable_invoice_prefix',
		'mw_wc_qbo_sync_qbo_invoice',
		'mw_wc_qbo_sync_email_log',
		'mw_wc_qbo_sync_err_add_item_obj_into_log_file',
		'mw_wc_qbo_sync_success_add_item_obj_into_log_file',
		'mw_wc_qbo_sync_success_add_ccqii_debug_ids_into_log',
		'mw_wc_qbo_sync_save_log_for',
		'mw_wc_qbo_sync_update_option',
		'mw_wc_qbo_sync_auto_refresh',
		'mw_wc_qbo_sync_admin_email',
		'mw_wc_qbo_sync_customer_qbo_check',
		'mw_wc_qbo_sync_select2_ajax',
		'mw_wc_qbo_sync_orders_to_specific_cust',
		'mw_wc_qbo_sync_orders_to_specific_cust_opt',
		'mw_wc_qbo_sync_store_currency',
		'mw_wc_qbo_sync_specific_order_status',
		'mw_wc_qbo_sync_measurement_qty',
		'mw_wc_qbo_sync_compt_gf_qbo_is',
		'mw_wc_qbo_sync_compt_gf_qbo_item',
		'mw_wc_qbo_sync_compt_gf_qbo_is_gbf',
		'mw_wc_qbo_sync_compt_wccf_fee',
		'mw_wc_qbo_sync_compt_wccf_fee_wf_qi_map',
		'mw_wc_qbo_sync_compt_p_wod',
		'mw_wc_qbo_sync_compt_p_wsnop',
		'mw_wc_qbo_sync_compt_wpbs',
		'mw_wc_qbo_sync_compt_wpbs_ap_item',
		'mw_wc_qbo_sync_customer_qbo_check_ship_addr',
		
		'mw_wc_qbo_sync_customer_match_by_name',
		
		'mw_wc_qbo_sync_compt_wchau_enable',
		'mw_wc_qbo_sync_compt_wchau_wf_qi_map',
		'mw_wc_qbo_sync_compt_p_wacof',
		'mw_wc_qbo_sync_compt_p_wacof_m_field',
		'mw_wc_qbo_sync_compt_acof_wf_qi_map',
		'mw_wc_qbo_sync_pmnt_pull_prevent_order_statuses',
		'mw_wc_qbo_sync_pmnt_pull_order_status',
		'mw_wc_qbo_sync_w_shp_track',
		'mw_wc_qbo_sync_wcogs_fiels',
		'mw_wc_qbo_sync_wcfep_add_fld',
		'mw_wc_qbo_sync_compt_wcfep_price_wf_qi_map',
		'mw_wc_qbo_sync_wam_mng_inv_ed',
		
		'mw_wc_qbo_sync_sqaiw_v_sec',
		'mw_wc_qbo_sync_wam_mng_inv_qrts',
		'mw_wc_qbo_sync_wc_qbo_product_desc',
		'mw_wc_qbo_sync_qbo_push_invoice_date',
		'mw_wc_qbo_sync_wc_avatax_support',	
		'mw_wc_qbo_sync_db_fix',
		'mw_wc_qbo_sync_session_cn_ls_chk',
		'mw_wc_qbo_sync_wc_cust_role',
		'mw_wc_qbo_sync_wc_cust_role_sync_as_cus',
		'mw_wc_qbo_sync_customer_qbo_check_billing_company',		
		'mw_wc_qbo_sync_customer_qbo_check_billing_f_l_name',
		
		'mw_wc_qbo_sync_compt_p_wtmepo',
		'mw_wc_qbo_sync_compt_p_wapao',
		'mw_wc_qbo_sync_force_shipping_line_item',
		'mw_wc_qbo_sync_skip_os_lid',
		'mw_wc_qbo_sync_wolim_iqilid_desc',
		'mw_wc_qbo_sync_send_inv_sr_afsi_qb_option',
		'mw_wc_qbo_sync_no_ad_discount_li',
		'mw_wc_qbo_sync_qb_sdioli_isli',
		'mw_wc_qbo_sync_sync_txn_fee_as_ng_li',
		'mw_wc_qbo_sync_sync_skip_cf_ibs_addr',
		'mw_wc_qbo_sync_use_qb_ba_for_eqc',
		'mw_wc_qbo_sync_qb_ns_shipping_li_if_z',
		
		'mw_wc_qbo_sync_qb_ap_tx_aft_discount',
		
		'mw_wc_qbo_sync_wc_avatax_map_qbo_product',
		'mw_wc_qbo_sync_wc_taxify_support',
		'mw_wc_qbo_sync_wc_taxify_map_qbo_product',
		'mw_wc_qbo_sync_enable_wc_deposit',
		'mw_wc_qbo_sync_enable_wc_subs_rnord_sync',
		'mw_wc_qbo_sync_queue_cron_interval_time',
		'mw_wc_qbo_sync_inv_sr_txn_qb_class',
		'mw_wc_qbo_sync_inv_sr_txn_qb_department',
		'mw_wc_qbo_sync_inv_sr_txn_qb_dimension',
		'mw_wc_qbo_sync_qbo_inventory_start_date',
		'mw_wc_qbo_sync_compt_wapnt_li_date',
		'mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl',
		'mw_wc_qbo_sync_os_mapped_not_matched_invt_lvl_pull',
		'mw_wc_qbo_sync_compt_np_wuqbovendor_ms',
		'mw_wc_qbo_sync_compt_np_wuqbovendor_wcur',
		'mw_wc_qbo_sync_compt_np_wcprdqpef',
		'mw_wc_qbo_sync_invnt_pull_set_prd_stock_sts',
		'mw_wc_qbo_sync_pause_up_qbo_conection',
		'mw_wc_qbo_sync_enable_wc_vpc_epod',
		'mw_wc_qbo_sync_enable_wc_wevc_cvn',
		'mw_wc_qbo_sync_compt_wdotocac_fee_li_ed',
		'mw_wc_qbo_sync_compt_wcpffcp_fee_li_ed',
		'mw_wc_qbo_sync_wacs_base_cur_support',
		'mw_wc_qbo_sync_compt_woacfp_fee_li_ed',
		'mw_wc_qbo_sync_compt_np_wurqbld_ed',
		'mw_wc_qbo_sync_inv_sr_qb_lid_val',
		//
		'mw_wc_qbo_sync_qb_ord_df_val',
		'mw_wc_qbo_sync_qb_pmnt_ref_num_vf',
		//
		'mw_wc_qbo_sync_qb_o_print_status_v',
		'mw_wc_qbo_sync_qb_etpe_ops_o',
		'mw_wc_qbo_sync_qb_soli_sv',
		
		'mw_wc_qbo_sync_hide_vpp_fmp_pages',
		'mw_wc_qbo_sync_ignore_cdc_for_invnt_import',
		
		'mw_wc_qbo_sync_allow_cdc_for_invnt_import',
		'mw_wc_qbo_sync_allow_cdc_for_prc_import',
		
		'mw_wc_qbo_sync_ivnt_pull_interval_time',
		'mw_wc_qbo_sync_prc_pull_interval_time',
		'mw_wc_qbo_sync_product_pull_interval_time',
		'mw_wc_qbo_sync_payment_pull_interval_time',
		//
		'mw_wc_qbo_sync_os_price_fp_update',
		'mw_wc_qbo_sync_os_cost_fp_update',
		'mw_wc_qbo_sync_sync_product_images_pp',
		'mw_wc_qbo_sync_compt_np_oli_fee_sync',
		'mw_wc_qbo_sync_compt_np_nfli_asli',
		'mw_wc_qbo_sync_ca_ruso_dqs',
		
		'mw_wc_qbo_sync_compt_yithwgcp_gpc_ed',
		'mw_wc_qbo_sync_compt_yithwgcp_gcp_qb_acc',
		'mw_wc_qbo_sync_compt_yithwgcp_gcp_pm_lbl',
		'mw_wc_qbo_sync_compt_yithwgcp_gcp_qb_pmethod',
		
		'mw_wc_qbo_sync_wc_ebay_sync_qb_loc_s_ed',
		'mw_wc_qbo_sync_compt_wes_ebay_ord_qb_loc',
		'mw_wc_qbo_sync_compt_wes_oth_ord_qb_loc',
		
		'mw_wc_qbo_sync_compt_dntp_qbo_item',
		'mw_wc_qbo_sync_compt_dntp_fn_itxt',
		
		'mw_wc_qbo_sync_compt_np_oli_fee_qb_class',
		'mw_wc_qbo_sync_compt_p_wconmkn',
		'mw_wc_qbo_sync_qb_ed_invt_s_frc',
		
		'mw_wc_qbo_sync_os_skip_uprice_l_item',
		'mw_wc_qbo_sync_use_lt_if_ist_l_item',
		'mw_wc_qbo_sync_enable_d_o_q_add_p',
		
		'mw_wc_qbo_sync_wwpfps_qb',
		'mw_wc_qbo_sync_fotali_waste',
		'mw_wc_qbo_sync_zero_ord_spl_qb_class',
		
		'mw_wc_qbo_sync_compt_pwwgc_gpc_qbo_item',
		'mw_wc_qbo_sync_compt_wgcp_gpc_qbo_item',
		'mw_wc_qbo_sync_compt_wsc_dis_qbo_item',
		'mw_wc_qbo_sync_all_order_to_customer',
		);
		return $option_keys;
	}
	
	//
	public function get_mpp_bs_msg($p=''){
		$msg = __('Please set a search criteria or click Reset','mw_wc_qbo_sync');
		return $msg;
	}

	public function use_new_dash_license_url(){
		return true;
	}

	/**
	 * Encrypt sensitive data using AES-256-CBC
	 *
	 * @param string $value The value to encrypt
	 * @return string Encrypted value in format: iv:encrypted_data (base64 encoded)
	 */
	public function encrypt_secret( $value ) {
		if ( empty( $value ) ) {
			return '';
		}

		// Use WordPress AUTH_KEY as encryption key
		if ( ! defined( 'AUTH_KEY' ) || empty( AUTH_KEY ) ) {
			// Fallback to base64 if no AUTH_KEY defined
			return base64_encode( $value );
		}

		// Check if OpenSSL is available
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			// Fallback to base64 if OpenSSL not available
			return base64_encode( $value );
		}

		$key = hash( 'sha256', AUTH_KEY, true );
		$iv = openssl_random_pseudo_bytes( 16 );

		$encrypted = openssl_encrypt(
			$value,
			'AES-256-CBC',
			$key,
			OPENSSL_RAW_DATA,
			$iv
		);

		if ( $encrypted === false ) {
			// Encryption failed, use base64 fallback
			return base64_encode( $value );
		}

		// Return IV + encrypted data, base64 encoded
		return base64_encode( $iv . $encrypted );
	}

	/**
	 * Decrypt sensitive data encrypted with encrypt_secret
	 *
	 * @param string $encrypted The encrypted value
	 * @return string Decrypted value
	 */
	public function decrypt_secret( $encrypted ) {
		if ( empty( $encrypted ) ) {
			return '';
		}

		// Use WordPress AUTH_KEY as encryption key
		if ( ! defined( 'AUTH_KEY' ) || empty( AUTH_KEY ) ) {
			// Try base64 decode for fallback values
			$decoded = base64_decode( $encrypted, true );
			return $decoded !== false ? $decoded : $encrypted;
		}

		// Check if OpenSSL is available
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			// Try base64 decode for fallback values
			$decoded = base64_decode( $encrypted, true );
			return $decoded !== false ? $decoded : $encrypted;
		}

		$data = base64_decode( $encrypted, true );
		if ( $data === false || strlen( $data ) < 17 ) {
			// Not properly encrypted, might be plaintext or base64 only
			$decoded = base64_decode( $encrypted, true );
			return $decoded !== false ? $decoded : $encrypted;
		}

		$key = hash( 'sha256', AUTH_KEY, true );
		$iv = substr( $data, 0, 16 );
		$ciphertext = substr( $data, 16 );

		$decrypted = openssl_decrypt(
			$ciphertext,
			'AES-256-CBC',
			$key,
			OPENSSL_RAW_DATA,
			$iv
		);

		if ( $decrypted === false ) {
			// Decryption failed, try base64 fallback
			$decoded = base64_decode( $encrypted, true );
			return $decoded !== false ? $decoded : $encrypted;
		}

		return $decrypted;
	}
}
