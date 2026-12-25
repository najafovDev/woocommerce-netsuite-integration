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

class EmployeeEmergencyContact {
	/**
	 * Var integer
	 */
	public $id;
	/**
	 * Var string
	 */
	public $contact;
	/**
	 * Var string
	 */
	public $relationship;
	/**
	 * Var string
	 */
	public $address;
	/**
	 * Var string
	 */
	public $phone;
	public static $paramtypesmap = array(
		'id' => 'integer',
		'contact' => 'string',
		'relationship' => 'string',
		'address' => 'string',
		'phone' => 'string',
	);
}
