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

class PaymentCardBrand {
	public static $paramtypesmap = array();
	const _AMEX                  = '_amex';
	const _CIRRUS                = '_cirrus';
	const _DINERSCLUB            = '_dinersClub';
	const _DISCOVER              = '_discover';
	const _JCB                   = '_jcb';
	const _LASER                 = '_laser';
	const _LOCALCARD             = '_localCard';
	const _MAESTRO               = '_maestro';
	const _MASTERCARD            = '_masterCard';
	const _SOLO                  = '_solo';
	const _UNIONPAY              = '_unionPay';
	const _VISA                  = '_visa';
}
