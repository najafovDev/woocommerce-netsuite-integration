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

class PostingPeriodDate {
	public static $paramtypesmap             = array();
	const _FIRSTFISCALQUARTEROFLASTFY        = '_firstFiscalQuarterOfLastFy';
	const _FIRSTFISCALQUARTEROFTHISFY        = '_firstFiscalQuarterOfThisFy';
	const _FISCALQUARTERBEFORELAST           = '_fiscalQuarterBeforeLast';
	const _FISCALYEARBEFORELAST              = '_fiscalYearBeforeLast';
	const _FOURTHFISCALQUARTEROFLASTFY       = '_fourthFiscalQuarterOfLastFy';
	const _FOURTHFISCALQUARTEROFTHISFY       = '_fourthFiscalQuarterOfThisFy';
	const _LASTFISCALQUARTER                 = '_lastFiscalQuarter';
	const _LASTFISCALQUARTERONEFISCALYEARAGO = '_lastFiscalQuarterOneFiscalYearAgo';
	const _LASTFISCALQUARTERTOPERIOD         = '_lastFiscalQuarterToPeriod';
	const _LASTFISCALYEAR                    = '_lastFiscalYear';
	const _LASTFISCALYEARTOPERIOD            = '_lastFiscalYearToPeriod';
	const _LASTPERIOD                        = '_lastPeriod';
	const _LASTPERIODONEFISCALQUARTERAGO     = '_lastPeriodOneFiscalQuarterAgo';
	const _LASTPERIODONEFISCALYEARAGO        = '_lastPeriodOneFiscalYearAgo';
	const _LASTROLLING18PERIODS              = '_lastRolling18periods';
	const _LASTROLLING6FISCALQUARTERS        = '_lastRolling6fiscalQuarters';
	const _PERIODBEFORELAST                  = '_periodBeforeLast';
	const _SAMEFISCALQUARTEROFLASTFY         = '_sameFiscalQuarterOfLastFy';
	const _SAMEFISCALQUARTEROFLASTFYTOPERIOD = '_sameFiscalQuarterOfLastFyToPeriod';
	const _SAMEPERIODOFLASTFISCALQUARTER     = '_samePeriodOfLastFiscalQuarter';
	const _SAMEPERIODOFLASTFY                = '_samePeriodOfLastFy';
	const _SECONDFISCALQUARTEROFLASTFY       = '_secondFiscalQuarterOfLastFy';
	const _SECONDFISCALQUARTEROFTHISFY       = '_secondFiscalQuarterOfThisFy';
	const _THIRDFISCALQUARTEROFLASTFY        = '_thirdFiscalQuarterOfLastFy';
	const _THIRDFISCALQUARTEROFTHISFY        = '_thirdFiscalQuarterOfThisFy';
	const _THISFISCALQUARTER                 = '_thisFiscalQuarter';
	const _THISFISCALQUARTERTOPERIOD         = '_thisFiscalQuarterToPeriod';
	const _THISFISCALYEAR                    = '_thisFiscalYear';
	const _THISFISCALYEARTOPERIOD            = '_thisFiscalYearToPeriod';
	const _THISPERIOD                        = '_thisPeriod';
}
