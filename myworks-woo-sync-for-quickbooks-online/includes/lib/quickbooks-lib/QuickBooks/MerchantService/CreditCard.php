<?php

/**
 * Credit card class
 * 
 * Copyright (c) {2010-04-16} {Keith Palmer / ConsoliBYTE, LLC.
 * All rights reserved. This program and the accompanying materials
 * are made available under the terms of the Eclipse Public License v1.0
 * which accompanies this distribution, and is available at
 * http://www.opensource.org/licenses/eclipse-1.0.php
 * 
 *
 * @author Keith Palmer Jr. <keith@ConsoliBYTE.com>
 *
 * @package QuickBooks
 * @subpackage MerchantService 
 */

/**
 * 
 * 
 */
class QuickBooks_MerchantService_CreditCard 
{
	protected $_name;
	protected $_number;
	protected $_expyear;
	protected $_expmonth;
	protected $_address;
	protected $_postalcode;
	protected $_cvv;
	
	protected $_lodging;
	
	protected $_restaurant;
	
	/**
	 * Create a new credit card object
	 * 
	 * @param string $name		The name on the credit card
	 * @param string $number	The credit card number
	 * @param 
	 */
	public function __construct($name, $number, $expyear, $expmonth, $address = null, $postalcode = null, $cvv = null)
	{
		$this->_name = $name;
		$this->_number = str_replace(array('.', '-', ' '), '', $number);
		$this->_expyear = (int) $expyear;
		$this->_expmonth = (int) $expmonth;
		$this->_address = $address;
		$this->_postalcode = str_replace(array('.', '-', ' '), '', $postalcode);
		$this->_cvv = $cvv;
		
		// MyWorks patch (Refs #419): the name and address are kept raw here. This used to
		// escape, truncate the escaped string to 30, then partially decode it again through
		// an incomplete map - it had no entry for &#039;, so an apostrophe stayed escaped and
		// was escaped a second time downstream, and truncating escaped text could cut an
		// entity in half. The 30-character limit is a QuickBooks field limit on the value,
		// so it belongs on the raw string; MerchantService applies it immediately before
		// escaping for XML.
		// RE-APPLY THIS BLOCK AFTER ANY REFRESH OF THE VENDORED SDK.
	}
	
	public function addLodgingData()
	{
		
	}
	
	public function addRestaurantData()
	{
		
	}
	
	public function setName($name)
	{
		$this->_name = $name;
	}
	
	public function getName()
	{
		return $this->_name;
	}
	
	public function setNumber($number)
	{
		$this->_number = $number;
	}
	
	public function getNumber($mask = false)
	{
		if ($mask)
		{
			return str_repeat('x', min(strlen($this->_number), 12)) . substr($this->_number, 12);
		}
		
		return $this->_number;
	}
	
	public function setExpirationYear($year)
	{
		$this->_expyear = $year;
	}
	
	public function getExpirationYear()
	{
		return $this->_expyear;
	}
	
	public function setExpirationMonth($month)
	{
		$this->_expmonth = $month;
	}
	
	public function getExpirationMonth()
	{
		return $this->_expmonth;
	}
	
	public function setAddress($addr)
	{
		$this->_address = $addr;
	}
	
	public function getAddress()
	{
		return $this->_address;
	}
	
	public function setPostalCode($postalcode)
	{
		$this->_postalcode = $postalcode;
	}
	
	public function getPostalCode()
	{
		return $this->_postalcode;
	}
	
	public function setCVVCode($cvv)
	{
		$this->_cvv = $cvv;
	}
	
	public function getCVVCode()
	{
		return $this->_cvv;
	}
}
