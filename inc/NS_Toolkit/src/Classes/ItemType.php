<?php
/**
 * This file is part of the netsuitephp/netsuite-php library
 * AND originally from the NetSuite PHP Toolkit.
 *
 * New content:
 *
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

class ItemType {
	public static $paramtypesmap = array();
	const _ASSEMBLY              = '_assembly';
	const _DESCRIPTION           = '_description';
	const _DISCOUNT              = '_discount';
	const _DOWNLOADITEM          = '_downloadItem';
	const _GIFTCERTIFICATEITEM   = '_giftCertificateItem';
	const _INVENTORYITEM         = '_inventoryItem';
	const _ITEMGROUP             = '_itemGroup';
	const _KIT                   = '_kit';
	const _MARKUP                = '_markup';
	const _NONINVENTORYITEM      = '_nonInventoryItem';
	const _OTHERCHARGE           = '_otherCharge';
	const _PAYMENT               = '_payment';
	const _SERVICE               = '_service';
	const _SUBTOTAL              = '_subtotal';
}
