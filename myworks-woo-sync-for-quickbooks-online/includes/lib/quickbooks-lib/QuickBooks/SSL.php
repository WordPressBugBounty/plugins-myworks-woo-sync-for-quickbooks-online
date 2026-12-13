<?php
$dn = array(
"countryName" => "US",
"stateOrProvinceName" => "Connecticut",
"localityName" => "Storrs",
"organizationName" => "ConsoliBYTE, LLC",
"organizationalUnitName" => "Technical",
"commonName" => "www.xyz.com:test.www.xyz.com"
);
$privkey = openssl_pkey_new();
$csr = openssl_csr_new($dn, $privkey);
$sscert = openssl_csr_sign($csr, null, $privkey, 365);
openssl_csr_export($csr, $csrout) and var_dump($csrout); // phpcs:ignore QITStandard.PHP.DebugCode.DebugFunctionFound
openssl_x509_export($sscert, $certout) and var_dump($certout); // phpcs:ignore QITStandard.PHP.DebugCode.DebugFunctionFound
openssl_pkey_export($privkey, $pkeyout, "mypassword") and var_dump($pkeyout); // phpcs:ignore QITStandard.PHP.DebugCode.DebugFunctionFound
while (($e = openssl_error_string()) !== false) {
echo esc_html($e . "\n");
}
?>