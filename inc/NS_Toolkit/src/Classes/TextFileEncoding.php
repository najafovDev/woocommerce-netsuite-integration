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

class TextFileEncoding {
	public static $paramtypesmap = array();
	const _BIG5                  = '_big5';
	const _GB2312                = '_gb2312';
	const _GB18030               = '_gb18030';
	const _ISO88591              = '_iso88591';
	const _MACROMAN              = '_macRoman';
	const _SHIFTJIS              = '_shiftJis';
	const _UTF8                  = '_utf8';
	const _WINDOWS1252           = '_windows1252';
}
