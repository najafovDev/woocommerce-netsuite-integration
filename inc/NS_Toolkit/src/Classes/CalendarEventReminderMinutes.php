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

class CalendarEventReminderMinutes {
	public static $paramtypesmap = array();
	const _NONE                  = '_none';
	const _0MINUTES              = '_0minutes';
	const _10MINUTES             = '_10minutes';
	const _12HOURS               = '_12hours';
	const _15MINUTES             = '_15minutes';
	const _1DAY                  = '_1day';
	const _1HOUR                 = '_1hour';
	const _1WEEK                 = '_1week';
	const _2DAYS                 = '_2days';
	const _2HOURS                = '_2hours';
	const _30MINUTES             = '_30minutes';
	const _3DAYS                 = '_3days';
	const _3HOURS                = '_3hours';
	const _4HOURS                = '_4hours';
	const _5HOURS                = '_5hours';
	const _5MINUTES              = '_5minutes';
	const _8HOURS                = '_8hours';
}
