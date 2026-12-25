<?php
/**
 * This file is part of the netsuitephp/netsuite-php library
 * AND originally from the NetSuite PHP Toolkit.
 *
 * New content:
 *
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

class SearchRecordType {
	public static $paramtypesmap         = array();
	const ACCOUNT                        = 'account';
	const ACCOUNTINGPERIOD               = 'accountingPeriod';
	const ACCOUNTINGTRANSACTION          = 'accountingTransaction';
	const BILLINGACCOUNT                 = 'billingAccount';
	const BILLINGSCHEDULE                = 'billingSchedule';
	const BIN                            = 'bin';
	const BOM                            = 'bom';
	const BOMREVISION                    = 'bomRevision';
	const BUDGET                         = 'budget';
	const CALENDAREVENT                  = 'calendarEvent';
	const CAMPAIGN                       = 'campaign';
	const CHARGE                         = 'charge';
	const CLASSIFICATION                 = 'classification';
	const CONTACT                        = 'contact';
	const CONTACTCATEGORY                = 'contactCategory';
	const CONTACTROLE                    = 'contactRole';
	const COSTCATEGORY                   = 'costCategory';    
	const CONSOLIDATEDEXCHANGERATE       = 'consolidatedExchangeRate';
	const COUPONCODE                     = 'couponCode';
	const CURRENCYRATE                   = 'currencyRate';
	const CUSTOMER                       = 'customer';
	const CUSTOMERCATEGORY               = 'customerCategory';
	const CUSTOMERMESSAGE                = 'customerMessage';
	const CUSTOMERSTATUS                 = 'customerStatus';
	const CUSTOMERSUBSIDIARYRELATIONSHIP = 'customerSubsidiaryRelationship';
	const CUSTOMLIST                     = 'customList';
	const CUSTOMRECORD                   = 'customRecord';
	const DEPARTMENT                     = 'department';
	const EMPLOYEE                       = 'employee';
	const ENTITYGROUP                    = 'entityGroup';
	const EXPENSECATEGORY                = 'expenseCategory';
	const FAIRVALUEPRICE                 = 'fairValuePrice';
	const FILE                           = 'file';
	const FOLDER                         = 'folder';
	const GIFTCERTIFICATE                = 'giftCertificate';
	const GLOBALACCOUNTMAPPING           = 'globalAccountMapping';
	const HCMJOB                         = 'hcmJob';
	const INBOUNDSHIPMENT                = 'inboundShipment';
	const INVENTORYNUMBER                = 'inventoryNumber';
	const ITEM                           = 'item';
	const ITEMACCOUNTMAPPING             = 'itemAccountMapping';
	const ITEMDEMANDPLAN                 = 'itemDemandPlan';
	const ITEMREVISION                   = 'itemRevision';
	const ITEMSUPPLYPLAN                 = 'itemSupplyPlan';
	const ISSUE                          = 'issue';
	const JOB                            = 'job';
	const JOBSTATUS                      = 'jobStatus';
	const JOBTYPE                        = 'jobType';
	const LOCATION                       = 'location';
	const MANUFACTURINGCOSTTEMPLATE      = 'manufacturingCostTemplate';
	const MANUFACTURINGOPERATIONTASK     = 'manufacturingOperationTask';
	const MANUFACTURINGROUTING           = 'manufacturingRouting';
	const MERCHANDISEHIERARCHYNODE       = 'merchandiseHierarchyNode';
	const MESSAGE                        = 'message';
	const NEXUS                          = 'nexus';
	const NOTE                           = 'note';
	const NOTETYPE                       = 'noteType';
	const OPPORTUNITY                    = 'opportunity';
	const OTHERNAMECATEGORY              = 'otherNameCategory';
	const PARTNER                        = 'partner';
	const PARTNERCATEGORY                = 'partnerCategory';
	const PAYCHECK                       = 'paycheck';
	const PAYMENTMETHOD                  = 'paymentMethod';
	const PAYROLLITEM                    = 'payrollItem';
	const PHONECALL                      = 'phoneCall';
	const PRICELEVEL                     = 'priceLevel';
	const PRICINGGROUP                   = 'pricingGroup';
	const PROJECTTASK                    = 'projectTask';
	const PROMOTIONCODE                  = 'promotionCode';
	const REVRECSCHEDULE                 = 'revRecSchedule';
	const REVRECTEMPLATE                 = 'revRecTemplate';
	const SALESROLE                      = 'salesRole';
	const SALESTAXITEM                   = 'salesTaxItem';
	const SOLUTION                       = 'solution';
	const SITECATEGORY                   = 'siteCategory';
	const SUBSIDIARY                     = 'subsidiary';
	const SUPPORTCASE                    = 'supportCase';
	const TASK                           = 'task';
	const TAXGROUP                       = 'taxGroup';
	const TAXTYPE                        = 'taxType';
	const TERM                           = 'term';
	const TIMEBILL                       = 'timeBill';
	const TIMESHEET                      = 'timeSheet';
	const TOPIC                          = 'topic';
	const TRANSACTION                    = 'transaction';
	const UNITSTYPE                      = 'unitsType';
	const USAGE                          = 'usage';
	const VENDOR                         = 'vendor';
	const VENDORCATEGORY                 = 'vendorCategory';
	const VENDORSUBSIDIARYRELATIONSHIP   = 'vendorSubsidiaryRelationship';
	const WINLOSSREASON                  = 'winLossReason';
}
