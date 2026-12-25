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

class CostCategoryItemCostType {
	public static $paramtypesmap = array();
	const _LABORRUN              = '_laborRun';
	const _LABORRUNOVERHEAD      = '_laborRunOverhead';
	const _LABORSETUP            = '_laborSetup';
	const _LABORSETUPOVERHEAD    = '_laborSetupOverhead';
	const _LANDED                = '_landed';
	const _MACHINERUN            = '_machineRun';
	const _MACHINERUNOVERHEAD    = '_machineRunOverhead';
	const _MACHINESETUP          = '_machineSetup';
	const _MACHINESETUPOVERHEAD  = '_machineSetupOverhead';
	const _MATERIAL              = '_material';
	const _MATERIALOVERHEAD      = '_materialOverhead';
	const _OUTSOURCINGCHARGE     = '_outsourcingCharge';
	const _SERVICE               = '_service';
}
