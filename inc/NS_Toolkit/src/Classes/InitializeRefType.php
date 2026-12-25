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

class InitializeRefType {
	public static $paramtypesmap    = array();
	const ASSEMBLYITEM              = 'assemblyItem';
	const ASSEMBLYBUILD             = 'assemblyBuild';
	const CASHSALE                  = 'cashSale';
	const CREDITMEMO                = 'creditMemo';
	const CUSTOMER                  = 'customer';
	const CUSTOMERDEPOSIT           = 'customerDeposit';
	const CUSTOMPURCHASE            = 'customPurchase';
	const CUSTOMSALE                = 'customSale';
	const EMPLOYEE                  = 'employee';
	const ESTIMATE                  = 'estimate';
	const INTERCOMPANYTRANSFERORDER = 'interCompanyTransferOrder';
	const INVOICE                   = 'invoice';
	const LOCATION                  = 'location';
	const LOTNUMBEREDASSEMBLYITEM   = 'lotNumberedAssemblyItem';
	const OPPORTUNITY               = 'opportunity';
	const PURCHASEORDER             = 'purchaseOrder';
	const PURCHASEREQUISITION       = 'purchaseRequisition';
	const RETURNAUTHORIZATION       = 'returnAuthorization';
	const SALESORDER                = 'salesOrder';
	const SERIALIZEDASSEMBLYITEM    = 'serializedAssemblyItem';
	const TRANSFERORDER             = 'transferOrder';
	const VENDOR                    = 'vendor';
	const VENDORBILL                = 'vendorBill';
	const VENDORRETURNAUTHORIZATION = 'vendorReturnAuthorization';
	const WORKORDER                 = 'workOrder';
}
