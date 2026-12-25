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

class DemandPlanMonth {
	public static $paramtypesmap = array();
	const _APRIL                 = '_april';
	const _AUGUST                = '_august';
	const _DECEMBER              = '_december';
	const _FEBRUARY              = '_february';
	const _JANUARY               = '_january';
	const _JULY                  = '_july';
	const _JUNE                  = '_june';
	const _MARCH                 = '_march';
	const _MAY                   = '_may';
	const _NOVEMBER              = '_november';
	const _OCTOBER               = '_october';
	const _SEPTEMBER             = '_september';
}
