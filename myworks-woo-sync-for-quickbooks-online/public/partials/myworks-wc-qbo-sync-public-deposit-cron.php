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
?>
<?php
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

global $MWQS_OF;
global $MSQS_QL;

if($MSQS_QL->is_plg_lc_p_l()){
	exit(0);
}

if($MSQS_QL->option_checked('mw_wc_qbo_sync_pause_up_qbo_conection')){
	//$MSQS_QL = new MyWorks_WC_QBO_Sync_QBO_Lib(true);
}

//$MSQS_QL->save_log('Deposit Cron Request Debug','Received deposit cron request from server','Deposit',3);
$req_headers = apache_request_headers();
//echo '<pre>';print_r($req_headers);echo '</pre>';

if(isset($_GET['debug']) && sanitize_text_field($_GET['debug']) == '1'){
	if(!empty($req_headers)){
		//$MSQS_QL->save_log('Deposit Cron Debug Data',print_r($req_headers,true),'Deposit',3);
	}	
}
//$MSQS_QL->save_log('Deposit Cron Debug Data',print_r($req_headers,true),'Deposit',3);

$mw_wc_qbo_sync_license = $MSQS_QL->get_option('mw_wc_qbo_sync_license');
$mw_wc_qbo_sync_access_token = $MSQS_QL->get_option('mw_wc_qbo_sync_access_token');

$dashboard_domain = $MSQS_QL->get_dashboard_domain();
$Local_dir = $MWQS_OF->get_plugin_connection_dir();
$Local_ip = $MWQS_OF->get_plugin_ip();

$req_host = (isset($req_headers['Servername']))?trim($req_headers['Servername']):'';
$Remote_LicenseKey = (isset($req_headers['Licensekey']))?trim($req_headers['Licensekey']):'';
$Remote_AccessToken = (isset($req_headers['Accesstoken']))?trim($req_headers['Accesstoken']):'';

$Dirpath = (isset($req_headers['Dirpath']))?trim($req_headers['Dirpath']):'';
$Userip = (isset($req_headers['Userip']))?trim($req_headers['Userip']):'';

//New
if(empty($req_host)){$req_host = (isset($req_headers[strtoupper('Servername')]))?trim($req_headers[strtoupper('Servername')]):'';}
if(empty($Remote_LicenseKey)){$Remote_LicenseKey = (isset($req_headers[strtoupper('Licensekey')]))?trim($req_headers[strtoupper('Licensekey')]):'';}
if(empty($Remote_AccessToken)){$Remote_AccessToken = (isset($req_headers[strtoupper('Accesstoken')]))?trim($req_headers[strtoupper('Accesstoken')]):'';}
if(empty($Dirpath)){$Dirpath = (isset($req_headers[strtoupper('Dirpath')]))?trim($req_headers[strtoupper('Dirpath')]):'';}
if(empty($Userip)){$Userip = (isset($req_headers[strtoupper('Userip')]))?trim($req_headers[strtoupper('Userip')]):'';}

$extra_validate = false;
if(!empty($mw_wc_qbo_sync_access_token) && $mw_wc_qbo_sync_access_token===$Remote_AccessToken){
// $Dirpath!='' && $Local_ip!='' &&  && $Dirpath==$Local_dir && $Userip==$Local_ip
	$extra_validate = true;
}

$return = array();
$return['success'] = 0;
$return['message'] = 'Not Authorized';

// DO NOT DELETE THIS RESET AS "DEAD CODE" - it is what keeps this endpoint closed.
// The access-token check above sets $extra_validate = true, and this line
// unconditionally clears it again, so the guard below is always false and the whole
// deposit-cron body is unreachable. That is the current intended state: the inner
// Cron_Deposit()/Cron_Deposit_Sr() calls are also commented out, so the feature is
// inert rather than half-working.
//
// Two consequences worth knowing before touching this file.
// First: removing this line does NOT "restore" the feature - it turns the
// $local_cron_key comparison below into a live authorisation check against a value
// hardcoded in a plugin that ships to every customer, i.e. a shared secret anyone
// can read. If the deposit cron is ever revived, replace that comparison with an
// HMAC over the request body using a per-install secret before re-enabling it, and
// add replay protection: a timestamp plus nonce checked server-side, or idempotent
// deposit processing. An HMAC alone still lets a captured request be replayed to
// duplicate deposits, which lands as wrong numbers in a merchant's books.
// Second: there is no test coverage on this path, so a change here fails silently.
$extra_validate = false;
// && $dashboard_domain===$req_host
if($Remote_LicenseKey!='' && $mw_wc_qbo_sync_license===$Remote_LicenseKey && $extra_validate){
	//$MSQS_QL->save_log('Deposit Cron Request','Received deposit cron request from server','Deposit',2);
	$requestBody = json_decode(file_get_contents("php://input"));
	if(isset($requestBody->cron_key)){
		$remote_cron_key = $requestBody->cron_key;
		$local_cron_key = 'ef21106211616026776039d9c5dc7437';
		if($remote_cron_key==$local_cron_key){
			$return['message'] = 'Deposit Cron Method Executed';
			$return['success'] = 1;
			//Webhook function
			$gateways = $requestBody->gateways;	
			//$MSQS_QL->save_log('Deposit Cron Request Items','Gateways: '.json_encode($gateways),'Deposit',2);
			if(is_object($gateways) && count($gateways)){
				foreach($gateways as $gateway => $currency){
					$gateway_arr = array($gateway);
					$currency_arr = explode(',',$currency);
					if($MSQS_QL->option_checked('mw_wc_qbo_sync_order_as_sales_receipt')){
						//$MSQS_QL->Cron_Deposit_Sr($gateway_arr,0,$currency_arr);
					}else{
						//$MSQS_QL->Cron_Deposit($gateway_arr,0,$currency_arr);
					}
					
				}
			}			
		}
	}
}

header('Content-Type: application/json');
echo json_encode($return);
exit(0);