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

class ItemEbayAuctionDuration {
	public static $paramtypesmap = array();
	const _10DAYS                = '_10days';
	const _120DAYS               = '_120days';
	const _1DAYS                 = '_1day';
	const _30DAYS                = '_30days';
	const _3DAYS                 = '_3days';
	const _5DAYS                 = '_5days';
	const _60DAYS                = '_60days';
	const _7DAYS                 = '_7days';
	const _90DAYS                = '_90days';
	const _GOODUNTILCANCELLED    = '_goodUntilCancelled';
}
