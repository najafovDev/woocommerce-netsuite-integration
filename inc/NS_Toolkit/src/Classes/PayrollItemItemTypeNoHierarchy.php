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

class PayrollItemItemTypeNoHierarchy {
	public static $paramtypesmap = array();
	const _ADDITION              = '_addition';
	const _COMMISSION            = '_commission';
	const _DEDUCTION             = '_deduction';
	const _DIRECTDEPOSIT         = '_directDeposit';
	const _DISABILITY            = '_disability';
	const _EARNING               = '_earning';
	const _EMPLOYERCONTRIBUTION  = '_employerContribution';
	const _EXPENSE               = '_expense';
	const _FEDERAL               = '_federal';
	const _MEDICARE              = '_medicare';
	const _OTHER                 = '_other';
	const _SALARY                = '_salary';
	const _SICK                  = '_sick';
	const _SOCIALSECURITY        = '_socialSecurity';
	const _STATE                 = '_state';
	const _TAX                   = '_tax';
	const _UNEMPLOYMENT          = '_unemployment';
	const _VACATION              = '_vacation';
	const _WAGE                  = '_wage';
}
