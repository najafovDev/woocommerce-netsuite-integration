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

class EntityType {
	public static $paramtypesmap = array();
	const _COMPANY               = '_company';
	const _CONTACT               = '_contact';
	const _CUSTOMER              = '_customer';
	const _EMPLOYEE              = '_employee';
	const _GENERICRESOURCE       = '_genericResource';
	const _GROUP                 = '_group';
	const _INTERNAL              = '_internal';
	const _JOB                   = '_job';
	const _OTHERNAME             = '_otherName';
	const _PARTNER               = '_partner';
	const _RESOURCEGROUP         = '_resourceGroup';
	const _VENDOR                = '_vendor';
}
