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

class GiftCertificate extends Record {
	/**
	 * Var string
	 */
	public $giftCertCode;
	/**
	 * Var string
	 */
	public $sender;
	/**
	 * Var string
	 */
	public $name;
	/**
	 * Var string
	 */
	public $email;
	/**
	 * Var string
	 */
	public $message;
	/**
	 * Var string
	 */
	public $expirationDate;
	/**
	 * Var string
	 */
	public $createdDate;
	/**
	 * Var string
	 */
	public $lastModifiedDate;
	/**
	 * Var float
	 */
	public $originalAmount;
	/**
	 * Var float
	 */
	public $amountRemaining;
	/**
	 * Var string
	 */
	public $internalId;
	public static $paramtypesmap = array(
		'giftCertCode' => 'string',
		'sender' => 'string',
		'name' => 'string',
		'email' => 'string',
		'message' => 'string',
		'expirationDate' => 'dateTime',
		'createdDate' => 'dateTime',
		'lastModifiedDate' => 'dateTime',
		'originalAmount' => 'float',
		'amountRemaining' => 'float',
		'internalId' => 'string',
	);
}
