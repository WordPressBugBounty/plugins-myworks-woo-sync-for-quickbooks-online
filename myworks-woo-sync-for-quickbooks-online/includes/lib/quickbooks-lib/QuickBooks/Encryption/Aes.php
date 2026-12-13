<?php

/**
 * AES Encryption (rewritten from mcrypt to OpenSSL — mcrypt removed PHP 7.2)
 *
 * Copyright (c) 2010 Keith Palmer / ConsoliBYTE, LLC.
 * All rights reserved. This program and the accompanying materials
 * are made available under the terms of the Eclipse Public License v1.0
 * which accompanies this distribution, and is available at
 * http://www.opensource.org/licenses/eclipse-1.0.php
 *
 * @author Keith Palmer <keith@ConsoliBYTE.com>
 *
 * @package QuickBooks
 */

//
QuickBooks_Loader::load('/QuickBooks/Encryption.php');

/**
 *
 */
class QuickBooks_Encryption_Aes extends QuickBooks_Encryption
{
	static function encrypt($key, $plain, $salt = null)
	{
		if (is_null($salt))
		{
			$salt = QuickBooks_Encryption::salt();
		}

		$plain = serialize(array( $plain, $salt ));

		// AES-256-CBC via OpenSSL (mcrypt removed PHP 7.2)
		$key = substr(hash('sha256', $key, true), 0, 32);
		$iv  = random_bytes(16);
		$encrypted = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);

		return base64_encode($iv . $encrypted);
	}

	static function decrypt($key, $encrypted)
	{
		// AES-256-CBC via OpenSSL (mcrypt removed PHP 7.2)
		$key  = substr(hash('sha256', $key, true), 0, 32);
		$data = base64_decode($encrypted);
		$iv   = substr($data, 0, 16);
		$data = substr($data, 16);

		$decrypted = openssl_decrypt($data, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);

		// MyWorks patch (Refs #419): a failed decrypt returns false, trim(false) is '',
		// unserialize('') is false, and current(false) is a TypeError on PHP 8. This path is
		// reachable from QuickBooks_Driver::oauthLoadV1()/oauthLoadV2() decrypting stored
		// OAuth fields, so fail closed instead of fatalling.
		// RE-APPLY THIS BLOCK AFTER ANY REFRESH OF THE VENDORED SDK.
		if ($decrypted === false) {
			return false;
		}

		$decrypted = trim($decrypted);

		// MyWorks patch (Refs #419): the payload is always array($plain, $salt), so object
		// construction is never needed; refusing classes removes an object-injection path if
		// the encryption key is ever compromised.
		// RE-APPLY THIS BLOCK AFTER ANY REFRESH OF THE VENDORED SDK.
		$tmp = unserialize($decrypted, array('allowed_classes' => false));
		if (!is_array($tmp) || !count($tmp)) {
			return false;
		}

		$decrypted = current($tmp);

		return $decrypted;
	}
}
