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

class OpportunityCompetitors {
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $competitor;
	/**
	 * Var string
	 */
	public $url;
	/**
	 * Var string
	 */
	public $notes;
	/**
	 * Var string
	 */
	public $strategy;
	/**
	 * Var boolean
	 */
	public $winner;
	public static $paramtypesmap = array(
		'competitor' => 'RecordRef',
		'url' => 'string',
		'notes' => 'string',
		'strategy' => 'string',
		'winner' => 'boolean',
	);
}
