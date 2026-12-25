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

class TransactionLineType {
	public static $paramtypesmap           = array();
	const _ADJUSTEDQUANTITY                = '_adjustedQuantity';
	const _ADVANCETOAPPLYAMOUNT            = '_advanceToApplyAmount';
	const _BILLEXCHANGERATEVARIANCE        = '_billExchangeRateVariance';
	const _BILLPRICEVARIANCE               = '_billPriceVariance';
	const _BILLQUANTITYVARIANCE            = '_billQuantityVariance';
	const _COUNTQUANTITY                   = '_countQuantity';
	const _DROPSHIPEXPENSE                 = '_dropshipExpense';
	const _GAINLOSS                        = '_gainLoss';
	const _INTRANSIT                       = '_inTransit';
	const _ITEM                            = '_item';
	const _MATERIALOVERHEAD                = '_materialOverhead';
	const _NONREIMBURSUABLEEXPENSEOFFSET   = '_nonReimbursuableExpenseOffset';
	const _NONREIMBURSUABLEEXPENSEORIGINAL = '_nonReimbursuableExpenseOriginal';
	const _OUTSOURCINGCHARGE               = '_outsourcingCharge';
	const _OWNERSHIPTRANSFER               = '_ownershipTransfer';
	const _PERSONALEXPENSESNETTINGLINE     = '_personalExpensesNettingLine';
	const _PERSONALEXPENSESTHEEXPENSELINE  = '_personalExpensesTheExpenseLine';
	const _PICKINGLINE                     = '_pickingLine';
	const _PRODUCTIONPRICEVARIANCE         = '_productionPriceVariance';
	const _PRODUCTIONQUANTITYVARIANCE      = '_productionQuantityVariance';
	const _PURCHASEPRICEVARIANCE           = '_purchasePriceVariance';
	const _RECEIVING                       = '_receiving';
	const _ROUTINGITEM                     = '_routingItem';
	const _ROUTINGWORKINPROCESS            = '_routingWorkInProcess';
	const _SCRAP                           = '_scrap';
	const _SHIPPING                        = '_shipping';
	const _SNAPSHOTQUANTITY                = '_snapshotQuantity';
	const _STAGINGLINE                     = '_stagingLine';
	const _TOTALBILLVARIANCE               = '_totalBillVariance';
	const _UNBUILDVARIANCE                 = '_unbuildVariance';
	const _WORKINPROCESS                   = '_workInProcess';
	const _WORKINPROCESSVARIANCE           = '_workInProcessVariance';
}
