<?php

QuickBooks_Loader::load('/QuickBooks/IPP/Object.php');

class QuickBooks_IPP_Object_CustomExtensions extends QuickBooks_IPP_Object
{
	public function resource()
	{
		return 'CustomExtensions';
	}
}
