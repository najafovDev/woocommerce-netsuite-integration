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

class ItemAccountMappingItemAccount {
	public static $paramtypesmap                   = array();
	const _ASSET                                   = '_asset';
	const _COSTOFGOODS                             = '_costOfGoods';
	const _CUSTOMERRETURNVARIANCE                  = '_customerReturnVariance';
	const _DEFERRAL                                = '_deferral';
	const _DEFERREDREVENUE                         = '_deferredRevenue';
	const _DISCOUNT                                = '_discount';
	const _DROPSHIPEXPENSE                         = '_dropShipExpense';
	const _EXCHANGERATEVARIANCE                    = '_exchangeRateVariance';
	const _EXPENSE                                 = '_expense';
	const _FOREIGNCURRENCYADJUSTMENTREVENUEACCOUNT = '_foreignCurrencyAdjustmentRevenueAccount';
	const _GAINLOSS                                = '_gainLoss';
	const _INCOME                                  = '_income';
	const _INTERCOMPANYCOSTOFGOODS                 = '_intercompanyCostOfGoods';
	const _INTERCOMPANYDEFERREDREVENUE             = '_intercompanyDeferredRevenue';
	const _INTERCOMPANYEXPENSE                     = '_intercompanyExpense';
	const _INTERCOMPANYINCOME                      = '_intercompanyIncome';
	const _LIABILITY                               = '_liability';
	const _MARKUP                                  = '_markup';
	const _PAYMENT                                 = '_payment';
	const _PRICEVARIANCE                           = '_priceVariance';
	const _PRODUCTIONPRICEVARIANCE                 = '_productionPriceVariance';
	const _PRODUCTIONQUANTITYVARIANCE              = '_productionQuantityVariance';
	const _PURCHASEPRICEVARIANCE                   = '_purchasePriceVariance';
	const _QUANTITYVARIANCE                        = '_quantityVariance';
	const _SCRAP                                   = '_scrap';
	const _UNBUILDVARIANCE                         = '_unbuildVariance';
	const _VENDORRETURNVARIANCE                    = '_vendorReturnVariance';
	const _WIPVARIANCE                             = '_wipVariance';
	const _WORKINPROCESS                           = '_workInProcess';
	const _WRITEOFF                                = '_writeOff';
}
