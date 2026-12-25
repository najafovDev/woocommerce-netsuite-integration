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

class TransferOrderItem {
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $item;
	/**
	 * Var integer
	 */
	public $line;
	/**
	 * Var float
	 */
	public $quantityAvailable;
	/**
	 * Var float
	 */
	public $quantityOnHand;
	/**
	 * Var float
	 */
	public $quantityBackOrdered;
	/**
	 * Var float
	 */
	public $quantityCommitted;
	/**
	 * Var float
	 */
	public $quantityFulfilled;
	/**
	 * Var float
	 */
	public $quantityPacked;
	/**
	 * Var float
	 */
	public $quantityPicked;
	/**
	 * Var float
	 */
	public $quantityReceived;
	/**
	 * Var float
	 */
	public $quantity;
	/**
	 * Var float
	 */
	public $rate;
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $units;
	/**
	 * Var float
	 */
	public $amount;
	/**
	 * Var string
	 */
	public $description;
	/**
	 * Var \NetSuite\Classes\InventoryDetail
	 */
	public $inventoryDetail;
	/**
	 * Var string
	 */
	public $serialNumbers;
	/**
	 * Var \NetSuite\Classes\TransferOrderItemCommitInventory
	 */
	public $commitInventory;
	/**
	 * Var float
	 */
	public $orderPriority;
	/**
	 * Var \NetSuite\Classes\CustomFieldList
	 */
	public $options;
	/**
	 * Var boolean
	 */
	public $isClosed;
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $department;
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $class;
	/**
	 * Var float
	 */
	public $lastPurchasePrice;
	/**
	 * Var float
	 */
	public $averageCost;
	/**
	 * Var string
	 */
	public $expectedShipDate;
	/**
	 * Var string
	 */
	public $expectedReceiptDate;
	/**
	 * Var string
	 */
	public $requestedDate;
	/**
	 * Var \NetSuite\Classes\RecordRef
	 */
	public $orderAllocationStrategy;
	/**
	 * Var \NetSuite\Classes\CustomFieldList
	 */
	public $customFieldList;
	public static $paramtypesmap = array(
		'item' => 'RecordRef',
		'line' => 'integer',
		'quantityAvailable' => 'float',
		'quantityOnHand' => 'float',
		'quantityBackOrdered' => 'float',
		'quantityCommitted' => 'float',
		'quantityFulfilled' => 'float',
		'quantityPacked' => 'float',
		'quantityPicked' => 'float',
		'quantityReceived' => 'float',
		'quantity' => 'float',
		'rate' => 'float',
		'units' => 'RecordRef',
		'amount' => 'float',
		'description' => 'string',
		'inventoryDetail' => 'InventoryDetail',
		'serialNumbers' => 'string',
		'commitInventory' => 'TransferOrderItemCommitInventory',
		'orderPriority' => 'float',
		'options' => 'CustomFieldList',
		'isClosed' => 'boolean',
		'department' => 'RecordRef',
		'class' => 'RecordRef',
		'lastPurchasePrice' => 'float',
		'averageCost' => 'float',
		'expectedShipDate' => 'dateTime',
		'expectedReceiptDate' => 'dateTime',
		'requestedDate' => 'dateTime',
		'orderAllocationStrategy' => 'RecordRef',
		'customFieldList' => 'CustomFieldList',
	);
}
