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

class CustomerNumberFormat {
	public static $paramtypesmap                          = array();
	const _SPACEASDIGITGROUPSEPARATORANDDECIMALCOMMA      = '_spaceAsDigitGroupSeparatorAndDecimalComma';
	const _SPACEASDIGITGROUPSEPARATORANDDECIMALPOINT      = '_spaceAsDigitGroupSeparatorAndDecimalPoint';
	const _COMMAASDIGITGROUPSEPARATORANDDECIMALPOINT      = '_commaAsDigitGroupSeparatorAndDecimalPoint';
	const _POINTASDIGITGROUPSEPARATORANDDECIMALCOMMA      = '_pointAsDigitGroupSeparatorAndDecimalComma';
	const _APOSTROPHEASDIGITGROUPSEPARATORANDDECIMALCOMMA = '_apostropheAsDigitGroupSeparatorAndDecimalComma';
	const _APOSTROPHEASDIGITGROUPSEPARATORANDDECIMALPOINT = '_apostropheAsDigitGroupSeparatorAndDecimalPoint';
}
