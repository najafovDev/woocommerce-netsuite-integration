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

class Source {
	public static $paramtypesmap         = array();
	const _ADP                           = '_adp';
	const _AUTOMATEDMEMORIZEDTRANSACTION = '_automatedMemorizedTransaction';
	const _CSV                           = '_csv';
	const _CUSTOMERCENTER                = '_customerCenter';
	const _EBAY                          = '_ebay';
	const _MOBILE                        = '_mobile';
	const _OFFLINECLIENT                 = '_offlineClient';
	const _PERQUEST                      = '_perquest';
	const _QIF                           = '_qif';
	const _QUICKBOOKS                    = '_quickbooks';
	const _SCIS                          = '_scis';
	const _SMBXML                        = '_smbxml';
	const _SYNC                          = '_sync';
	const _WEB                           = '_web';
	const _WEBSERVICES                   = '_webServices';
	const _YAHOO                         = '_yahoo';
}
