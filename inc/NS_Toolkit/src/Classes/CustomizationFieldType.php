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

class CustomizationFieldType {
	public static $paramtypesmap = array();
	const _CHECKBOX              = '_checkBox';
	const _CURRENCY              = '_currency';
	const _DATE                  = '_date';
	const _DATETIME              = '_datetime';
	const _DECIMALNUMBER         = '_decimalNumber';
	const _DOCUMENT              = '_document';
	const _EMAILADDRESS          = '_eMailAddress';
	const _FREEFORMTEXT          = '_freeFormText';
	const _HELP                  = '_help';
	const _HYPERLINK             = '_hyperlink';
	const _IMAGE                 = '_image';
	const _INLINEHTML            = '_inlineHTML';
	const _INTEGERNUMBER         = '_integerNumber';
	const _LISTRECORD            = '_listRecord';
	const _LONGTEXT              = '_longText';
	const _MULTIPLESELECT        = '_multipleSelect';
	const _PASSWORD              = '_password';
	const _PERCENT               = '_percent';
	const _PHONENUMBER           = '_phoneNumber';
	const _RICHTEXT              = '_richText';
	const _TEXTAREA              = '_textArea';
	const _TIMEOFDAY             = '_timeOfDay';
}
