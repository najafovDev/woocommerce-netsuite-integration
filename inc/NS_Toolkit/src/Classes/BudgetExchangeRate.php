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

class BudgetExchangeRate {
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $period;
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $fromSubsidiary;
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $toSubsidiary;
	/**
	 * Var float
	 */
	public $currentRate;
	/**
	 * Var float
	 */
	public $averageRate;
	/**
	 * Var float
	 */
	public $historicalRate;
	public static $paramtypesmap = array(
		'period' => 'RecordRef',
		'fromSubsidiary' => 'RecordRef',
		'toSubsidiary' => 'RecordRef',
		'currentRate' => 'float',
		'averageRate' => 'float',
		'historicalRate' => 'float',
	);
}
