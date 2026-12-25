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

class VendorSearchRowBasic extends SearchRowBasic {
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $accountNumber;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $address;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $address1;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $address2;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $address3;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $addressee;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $addressInternalId;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $addressLabel;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $addressPhone;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $altContact;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $altEmail;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $altName;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $altPhone;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $attention;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $balance;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billAddress;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billAddress1;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billAddress2;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billAddress3;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billAddressee;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billAttention;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billCity;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $billCountry;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billCountryCode;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billPhone;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billState;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $billZipCode;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $category;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $city;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $comments;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $companyName;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $contact;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $country;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $countryCode;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $creditLimit;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $currency;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $currentExchangeRate;
	/**
	 * Var \NetSuite\Classes\SearchColumnDateField[]
	 */
	public $dateCreated;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $defaultTaxReg;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $eligibleForCommission;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $email;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $emailPreference;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $emailTransactions;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $entityId;
	/**
	 * Var \NetSuite\Classes\SearchColumnLongField[]
	 */
	public $entityNumber;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $expenseAccount;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $externalId;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $fax;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $faxTransactions;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $firstName;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $fxBalance;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $fxUnbilledOrders;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $giveAccess;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $globalSubscriptionStatus;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $hasDuplicates;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $homePhone;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $image;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $incoterm;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $internalId;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $is1099Eligible;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $isDefaultBilling;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $isDefaultShipping;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $isInactive;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $isJobResourceVend;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $isPerson;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $laborCost;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $language;
	/**
	 * Var \NetSuite\Classes\SearchColumnDateField[]
	 */
	public $lastModifiedDate;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $lastName;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $level;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $middleName;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $mobilePhone;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $payablesAccount;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $pec;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $permission;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $phone;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $phoneticName;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $predConfidence;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $predictedDays;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $printOnCheckAs;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $printTransactions;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $purchaseOrderAmount;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $purchaseOrderQuantity;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $purchaseOrderQuantityDiff;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $receiptAmount;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $receiptQuantity;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $receiptQuantityDiff;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $salutation;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipAddress;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipAddress1;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipAddress2;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipAddress3;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipAddressee;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipAttention;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipCity;
	/**
	 * Var \NetSuite\Classes\SearchColumnEnumSelectField[]
	 */
	public $shipCountry;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipCountryCode;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipPhone;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipState;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $shipZip;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $state;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $subscription;
	/**
	 * Var \NetSuite\Classes\SearchColumnDateField[]
	 */
	public $subscriptionDate;
	/**
	 * Var \NetSuite\Classes\SearchColumnBooleanField[]
	 */
	public $subscriptionStatus;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $subsidiary;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $taxIdNum;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $terms;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $timeApprover;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $title;
	/**
	 * Var \NetSuite\Classes\SearchColumnDoubleField[]
	 */
	public $unbilledOrders;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $url;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $vatRegNumber;
	/**
	 * Var \NetSuite\Classes\SearchColumnSelectField[]
	 */
	public $workCalendar;
	/**
	 * Var \NetSuite\Classes\SearchColumnStringField[]
	 */
	public $zipCode;
	/**
	 * Var \NetSuite\Classes\SearchColumnCustomFieldList
	 */
	public $customFieldList;
	public static $paramtypesmap = array(
		'accountNumber' => 'SearchColumnStringField[]',
		'address' => 'SearchColumnStringField[]',
		'address1' => 'SearchColumnStringField[]',
		'address2' => 'SearchColumnStringField[]',
		'address3' => 'SearchColumnStringField[]',
		'addressee' => 'SearchColumnStringField[]',
		'addressInternalId' => 'SearchColumnStringField[]',
		'addressLabel' => 'SearchColumnStringField[]',
		'addressPhone' => 'SearchColumnStringField[]',
		'altContact' => 'SearchColumnStringField[]',
		'altEmail' => 'SearchColumnStringField[]',
		'altName' => 'SearchColumnStringField[]',
		'altPhone' => 'SearchColumnStringField[]',
		'attention' => 'SearchColumnStringField[]',
		'balance' => 'SearchColumnDoubleField[]',
		'billAddress' => 'SearchColumnStringField[]',
		'billAddress1' => 'SearchColumnStringField[]',
		'billAddress2' => 'SearchColumnStringField[]',
		'billAddress3' => 'SearchColumnStringField[]',
		'billAddressee' => 'SearchColumnStringField[]',
		'billAttention' => 'SearchColumnStringField[]',
		'billCity' => 'SearchColumnStringField[]',
		'billCountry' => 'SearchColumnEnumSelectField[]',
		'billCountryCode' => 'SearchColumnStringField[]',
		'billPhone' => 'SearchColumnStringField[]',
		'billState' => 'SearchColumnStringField[]',
		'billZipCode' => 'SearchColumnStringField[]',
		'category' => 'SearchColumnSelectField[]',
		'city' => 'SearchColumnStringField[]',
		'comments' => 'SearchColumnStringField[]',
		'companyName' => 'SearchColumnStringField[]',
		'contact' => 'SearchColumnStringField[]',
		'country' => 'SearchColumnEnumSelectField[]',
		'countryCode' => 'SearchColumnStringField[]',
		'creditLimit' => 'SearchColumnDoubleField[]',
		'currency' => 'SearchColumnSelectField[]',
		'currentExchangeRate' => 'SearchColumnDoubleField[]',
		'dateCreated' => 'SearchColumnDateField[]',
		'defaultTaxReg' => 'SearchColumnStringField[]',
		'eligibleForCommission' => 'SearchColumnBooleanField[]',
		'email' => 'SearchColumnStringField[]',
		'emailPreference' => 'SearchColumnEnumSelectField[]',
		'emailTransactions' => 'SearchColumnBooleanField[]',
		'entityId' => 'SearchColumnStringField[]',
		'entityNumber' => 'SearchColumnLongField[]',
		'expenseAccount' => 'SearchColumnSelectField[]',
		'externalId' => 'SearchColumnSelectField[]',
		'fax' => 'SearchColumnStringField[]',
		'faxTransactions' => 'SearchColumnBooleanField[]',
		'firstName' => 'SearchColumnStringField[]',
		'fxBalance' => 'SearchColumnDoubleField[]',
		'fxUnbilledOrders' => 'SearchColumnDoubleField[]',
		'giveAccess' => 'SearchColumnBooleanField[]',
		'globalSubscriptionStatus' => 'SearchColumnEnumSelectField[]',
		'hasDuplicates' => 'SearchColumnBooleanField[]',
		'homePhone' => 'SearchColumnStringField[]',
		'image' => 'SearchColumnSelectField[]',
		'incoterm' => 'SearchColumnSelectField[]',
		'internalId' => 'SearchColumnSelectField[]',
		'is1099Eligible' => 'SearchColumnBooleanField[]',
		'isDefaultBilling' => 'SearchColumnBooleanField[]',
		'isDefaultShipping' => 'SearchColumnBooleanField[]',
		'isInactive' => 'SearchColumnBooleanField[]',
		'isJobResourceVend' => 'SearchColumnBooleanField[]',
		'isPerson' => 'SearchColumnBooleanField[]',
		'laborCost' => 'SearchColumnDoubleField[]',
		'language' => 'SearchColumnEnumSelectField[]',
		'lastModifiedDate' => 'SearchColumnDateField[]',
		'lastName' => 'SearchColumnStringField[]',
		'level' => 'SearchColumnEnumSelectField[]',
		'middleName' => 'SearchColumnStringField[]',
		'mobilePhone' => 'SearchColumnStringField[]',
		'payablesAccount' => 'SearchColumnSelectField[]',
		'pec' => 'SearchColumnStringField[]',
		'permission' => 'SearchColumnEnumSelectField[]',
		'phone' => 'SearchColumnStringField[]',
		'phoneticName' => 'SearchColumnStringField[]',
		'predConfidence' => 'SearchColumnDoubleField[]',
		'predictedDays' => 'SearchColumnDoubleField[]',
		'printOnCheckAs' => 'SearchColumnStringField[]',
		'printTransactions' => 'SearchColumnBooleanField[]',
		'purchaseOrderAmount' => 'SearchColumnDoubleField[]',
		'purchaseOrderQuantity' => 'SearchColumnDoubleField[]',
		'purchaseOrderQuantityDiff' => 'SearchColumnDoubleField[]',
		'receiptAmount' => 'SearchColumnDoubleField[]',
		'receiptQuantity' => 'SearchColumnDoubleField[]',
		'receiptQuantityDiff' => 'SearchColumnDoubleField[]',
		'salutation' => 'SearchColumnStringField[]',
		'shipAddress' => 'SearchColumnStringField[]',
		'shipAddress1' => 'SearchColumnStringField[]',
		'shipAddress2' => 'SearchColumnStringField[]',
		'shipAddress3' => 'SearchColumnStringField[]',
		'shipAddressee' => 'SearchColumnStringField[]',
		'shipAttention' => 'SearchColumnStringField[]',
		'shipCity' => 'SearchColumnStringField[]',
		'shipCountry' => 'SearchColumnEnumSelectField[]',
		'shipCountryCode' => 'SearchColumnStringField[]',
		'shipPhone' => 'SearchColumnStringField[]',
		'shipState' => 'SearchColumnStringField[]',
		'shipZip' => 'SearchColumnStringField[]',
		'state' => 'SearchColumnStringField[]',
		'subscription' => 'SearchColumnSelectField[]',
		'subscriptionDate' => 'SearchColumnDateField[]',
		'subscriptionStatus' => 'SearchColumnBooleanField[]',
		'subsidiary' => 'SearchColumnSelectField[]',
		'taxIdNum' => 'SearchColumnStringField[]',
		'terms' => 'SearchColumnSelectField[]',
		'timeApprover' => 'SearchColumnSelectField[]',
		'title' => 'SearchColumnStringField[]',
		'unbilledOrders' => 'SearchColumnDoubleField[]',
		'url' => 'SearchColumnStringField[]',
		'vatRegNumber' => 'SearchColumnStringField[]',
		'workCalendar' => 'SearchColumnSelectField[]',
		'zipCode' => 'SearchColumnStringField[]',
		'customFieldList' => 'SearchColumnCustomFieldList',
	);
}
