<?php
/**
 * This file is part of the netsuitephp/netsuite-php library
 * AND originally from the NetSuite PHP Toolkit.
 *
 * New content:
 * Package    ryanwinchester/netsuite-php
 * Copyright  Copyright (c) Ryan Winchester
 * License    http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * Link       https://github.com/netsuitephp/netsuite-php
 *
 * Original content:
 * Copyright  Copyright (c) NetSuite Inc.
 * License    https://raw.githubusercontent.com/netsuitephp/netsuite-php/master/original/NetSuite%20Application%20Developer%20License%20Agreement.txt
 * Link       http://www.netsuite.com/portal/developers/resources/suitetalk-sample-applications.shtml
 */

namespace NetSuite\Classes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccountType {
	public static $paramtypesmap = array();
	const _ACCOUNTSPAYABLE       = '_accountsPayable';
	const _ACCOUNTSRECEIVABLE    = '_accountsReceivable';
	const _BANK                  = '_bank';
	const _COSTOFGOODSSOLD       = '_costOfGoodsSold';
	const _CREDITCARD            = '_creditCard';
	const _DEFERREDEXPENSE       = '_deferredExpense';
	const _DEFERREDREVENUE       = '_deferredRevenue';
	const _EQUITY                = '_equity';
	const _EXPENSE               = '_expense';
	const _FIXEDASSET            = '_fixedAsset';
	const _INCOME                = '_income';
	const _LONGTERMLIABILITY     = '_longTermLiability';
	const _NONPOSTING            = '_nonPosting';
	const _OTHERASSET            = '_otherAsset';
	const _OTHERCURRENTASSET     = '_otherCurrentAsset';
	const _OTHERCURRENTLIABILITY = '_otherCurrentLiability';
	const _OTHEREXPENSE          = '_otherExpense';
	const _OTHERINCOME           = '_otherIncome';
	const _STATISTICAL           = '_statistical';
	const _UNBILLEDRECEIVABLE    = '_unbilledReceivable';
}
