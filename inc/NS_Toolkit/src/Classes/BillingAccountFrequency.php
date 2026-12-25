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

class BillingAccountFrequency {
	public static $paramtypesmap = array();
	const _ANNUALLY              = '_annually';
	const _CUSTOM                = '_custom';
	const _DAILY                 = '_daily';
	const _ENDOFPERIOD           = '_endOfPeriod';
	const _EVERYFOURWEEKS        = '_everyFourWeeks';
	const _EVERYTHREEYEARS       = '_everyThreeYears';
	const _EVERYTWOMONTHS        = '_everyTwoMonths';
	const _EVERYTWOWEEKS         = '_everyTwoWeeks';
	const _EVERYTWOYEARS         = '_everyTwoYears';
	const _HOURLY                = '_hourly';
	const _MONTHLY               = '_monthly';
	const _NEVER                 = '_never';
	const _ONETIME               = '_oneTime';
	const _QUARTERLY             = '_quarterly';
	const _STARTOFPERIOD         = '_startOfPeriod';
	const _TWICEAMONTH           = '_twiceAMonth';
	const _TWICEAYEAR            = '_twiceAYear';
	const _WEEKLY                = '_weekly';
}
