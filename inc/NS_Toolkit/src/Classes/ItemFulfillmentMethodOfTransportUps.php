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

class ItemFulfillmentMethodOfTransportUps {
	public static $paramtypesmap       = array();
	const _AIR                         = '_air';
	const _AIRCONTAINERIZED            = '_airContainerized';
	const _AUTO                        = '_auto';
	const _FIXEDTRANSPORTINSTALLATIONS = '_fixedTransportInstallations';
	const _MAIL                        = '_mail';
	const _PASSENGERHANDCARRIED        = '_passengerHandcarried';
	const _PEDESTRIAN                  = '_pedestrian';
	const _RAIL                        = '_rail';
	const _RAILCONTAINERIZED           = '_railContainerized';
	const _ROADOTHER                   = '_roadOther';
	const _SEABARGE                    = '_seaBarge';
	const _SEACONTAINERIZED            = '_seaContainerized';
	const _SEANONCONTAINERIZED         = '_seaNoncontainerized';
	const _TRUCK                       = '_truck';
	const _TRUCKCONTAINERIZED          = '_truckContainerized';
}
