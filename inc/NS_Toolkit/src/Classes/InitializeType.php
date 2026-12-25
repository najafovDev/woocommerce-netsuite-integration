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

class InitializeType {
	public static $paramtypesmap    = array();
	const ASSEMBLYBUILD             = 'assemblyBuild';
	const ASSEMBLYUNBUILD           = 'assemblyUnbuild';
	const BINWORKSHEET              = 'binWorksheet';
	const CASHREFUND                = 'cashRefund';
	const CASHSALE                  = 'cashSale';
	const CREDITMEMO                = 'creditMemo';
	const CUSTOMERPAYMENT           = 'customerPayment';
	const CUSTOMERREFUND            = 'customerRefund';
	const CUSTOMPURCHASE            = 'customPurchase';
	const CUSTOMSALE                = 'customSale';
	const DEPOSITAPPLICATION        = 'depositApplication';
	const ESTIMATE                  = 'estimate';
	const INVOICE                   = 'invoice';
	const ITEMFULFILLMENT           = 'itemFulfillment';
	const ITEMRECEIPT               = 'itemReceipt';
	const INVENTORYTRANSFER         = 'inventoryTransfer';
	const PURCHASEORDER             = 'purchaseOrder';
	const RETURNAUTHORIZATION       = 'returnAuthorization';
	const SALESORDER                = 'salesOrder';
	const VENDORBILL                = 'vendorBill';
	const VENDORCREDIT              = 'vendorCredit';
	const VENDORRETURNAUTHORIZATION = 'vendorReturnAuthorization';
	const VENDORPAYMENT             = 'vendorPayment';
	const WORKORDER                 = 'workOrder';
	const WORKORDERISSUE            = 'workOrderIssue';
	const WORKORDERCOMPLETION       = 'workOrderCompletion';
	const WORKORDERCLOSE            = 'workOrderClose';
}
