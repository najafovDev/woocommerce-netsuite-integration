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

class TransactionLinkType {
	public static $paramtypesmap           = array();
	const _ADVANCEDCOSTAMORTIZATION        = '_advancedCostAmortization';
	const _ADVANCEDEXPENSEAMORTIZATION     = '_advancedExpenseAmortization';
	const _AUTHORIZATIONDEPOSIT            = '_authorizationDeposit';
	const _BLCGAJEFULLFILLMENT             = '_blcgaJeFullfillment';
	const _CAPTUREAUTHORIZATION            = '_captureAuthorization';
	const _CLOSEDPERIODFXVARIANCE          = '_closedPeriodFxVariance';
	const _CLOSEWORKORDER                  = '_closeWorkOrder';
	const _COGSLINK                        = '_cogsLink';
	const _COLLECTTEGATA                   = '_collectTegata';
	const _COMMISSION                      = '_commission';
	const _CONTRACTCOSTDEFERRAL            = '_contractCostDeferral';
	const _CONTRACTCOSTDEFERRALREVERSAL    = '_contractCostDeferralReversal';
	const _DEFERREDREVENUEREALLOCATION     = '_deferredRevenueReallocation';
	const _DEPOSITAPPLICATION              = '_depositApplication';
	const _DEPOSITREFUNDCHECK              = '_depositRefundCheck';
	const _DISCOUNTTEGATA                  = '_discountTegata';
	const _DROPSHIPMENT                    = '_dropShipment';
	const _ENDORSETEGATA                   = '_endorseTegata';
	const _ESTIMATEINVOICING               = '_estimateInvoicing';
	const _FULFILLMENTREQUESTFULFILLMENT   = '_fulfillmentRequestFulfillment';
	const _GLIMPACTADJUSTMENT              = '_glImpactAdjustment';
	const _INTERCOMPANYADJUSTMENT          = '_intercompanyAdjustment';
	const _INTRANSITPAYMENT                = '_inTransitPayment';
	const _INVENTORYCOUNTADJUSTMENT        = '_inventoryCountAdjustment';
	const _KITSHIPMENT                     = '_kitShipment';
	const _LANDEDCOST                      = '_landedCost';
	const _LINKEDRETURNCOST                = '_linkedReturnCost';
	const _OPPORTUNITYCLOSE                = '_opportunityClose';
	const _OPPORTUNITYESTIMATE             = '_opportunityEstimate';
	const _ORDERBILLINVOICE                = '_orderBillInvoice';
	const _ORDERFULFILLMENTREQUEST         = '_orderFulfillmentRequest';
	const _ORDERPICKINGPACKING             = '_orderPickingPacking';
	const _OUTSOURCEDMANUFACTURING         = '_outsourcedManufacturing';
	const _OWNERSHIPTRANSFERITEMRECEIPT    = '_ownershipTransferItemReceipt';
	const _PAYMENT                         = '_payment';
	const _PAYMENTREFUND                   = '_paymentRefund';
	const _PAYTEGATA                       = '_payTegata';
	const _POTOOWNERSHIPTRANSFER           = '_poToOwnershipTransfer';
	const _PREPAYMENTAPPLICATION           = '_prepaymentApplication';
	const _PURCHASECONTRACTORDER           = '_purchaseContractOrder';
	const _PURCHASEORDERPREPAYMENT         = '_purchaseOrderPrepayment';
	const _PURCHASEORDERREQUISITION        = '_purchaseOrderRequisition';
	const _PURCHASEORDERTOBLANKET          = '_purchaseOrderToBlanket';
	const _PURCHASERETURN                  = '_purchaseReturn';
	const _RECEIPTBILL                     = '_receiptBill';
	const _RECEIPTFULFILLMENT              = '_receiptFulfillment';
	const _REIMBURSEMENT                   = '_reimbursement';
	const _REVALUEWORKORDER                = '_revalueWorkOrder';
	const _REVENUEAMORTIZATONRECOGNITION   = '_revenueAmortizatonRecognition';
	const _REVENUEARRANGEMENT              = '_revenueArrangement';
	const _REVENUECOMMITTED                = '_revenueCommitted';
	const _RFQTOVENDORRFQ                  = '_rfqToVendorRfq';
	const _SALERETURN                      = '_saleReturn';
	const _SALESORDERAUTHORIZATION         = '_salesOrderAuthorization';
	const _SALESORDERDEGROSS               = '_salesOrderDegross';
	const _SALESORDERDEPOSIT               = '_salesOrderDeposit';
	const _SALESORDERREVENUEREVALUATION    = '_salesOrderRevenueRevaluation';
	const _SOURCEOFREVENUECONTRACT         = '_sourceOfRevenueContract';
	const _SPECIALORDER                    = '_specialOrder';
	const _SYSTEMJOURNAL                   = '_systemJournal';
	const _TRANSFERORDERFULFILLMENTRECEIPT = '_transferOrderFulfillmentReceipt';
	const _TRANSFORMATION                  = '_transformation';
	const _VENDORBILLVARIANCE              = '_vendorBillVariance';
	const _VENDORRFQTOPURCHASECONTRACT     = '_vendorRfqToPurchaseContract';
	const _WAVEORDER                       = '_waveOrder';
	const _WAVESHIPMENT                    = '_waveShipment';
	const _WIPBUILD                        = '_wipBuild';
	const _WORKORDERBUILD                  = '_workOrderBuild';
}
