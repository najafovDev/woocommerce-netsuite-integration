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

class LocationTimeZone {
	public static $paramtypesmap       = array();
	const _AFRICACAIRO                 = '_africaCairo';
	const _AFRICACASABLANCA            = '_africaCasablanca';
	const _AFRICAJOHANNESBURG          = '_africaJohannesburg';
	const _AFRICANAIROBI               = '_africaNairobi';
	const _AFRICATUNIS                 = '_africaTunis';
	const _AFRICAWINDHOEK              = '_africaWindhoek';
	const _AMERICAANCHORAGE            = '_americaAnchorage';
	const _AMERICAARGENTINABUENOSAIRES = '_americaArgentinaBuenosAires';
	const _AMERICABOGOTA               = '_americaBogota';
	const _AMERICACARACAS              = '_americaCaracas';
	const _AMERICACAYENNE              = '_americaCayenne';
	const _AMERICACHICAGO              = '_americaChicago';
	const _AMERICACHIHUAHUA            = '_americaChihuahua';
	const _AMERICADENVER               = '_americaDenver';
	const _AMERICAGODTHAB              = '_americaGodthab';
	const _AMERICAGUATEMALA            = '_americaGuatemala';
	const _AMERICAHALIFAX              = '_americaHalifax';
	const _AMERICAINDIANAINDIANAPOLIS  = '_americaIndianaIndianapolis';
	const _AMERICALAPAZ                = '_americaLaPaz';
	const _AMERICALOSANGELES           = '_americaLosAngeles';
	const _AMERICAMANAUS               = '_americaManaus';
	const _AMERICAMEXICOCITY           = '_americaMexicoCity';
	const _AMERICAMONTEVIDEO           = '_americaMontevideo';
	const _AMERICANEWYORK              = '_americaNewYork';
	const _AMERICANORONHA              = '_americaNoronha';
	const _AMERICAPHOENIX              = '_americaPhoenix';
	const _AMERICAREGINA               = '_americaRegina';
	const _AMERICASANTIAGO             = '_americaSantiago';
	const _AMERICASAOPAULO             = '_americaSaoPaulo';
	const _AMERICASTJOHNS              = '_americaStJohns';
	const _AMERICATIJUANA              = '_americaTijuana';
	const _ASIAALMATY                  = '_asiaAlmaty';
	const _ASIAAMMAN                   = '_asiaAmman';
	const _ASIABAGHDAD                 = '_asiaBaghdad';
	const _ASIABAKU                    = '_asiaBaku';
	const _ASIABANGKOK                 = '_asiaBangkok';
	const _ASIABEIRUT                  = '_asiaBeirut';
	const _ASIADHAKA                   = '_asiaDhaka';
	const _ASIAHONGKONG                = '_asiaHongKong';
	const _ASIAIRKUTSK                 = '_asiaIrkutsk';
	const _ASIAJERUSALEM               = '_asiaJerusalem';
	const _ASIAKABUL                   = '_asiaKabul';
	const _ASIAKARACHI                 = '_asiaKarachi';
	const _ASIAKATHMANDU               = '_asiaKathmandu';
	const _ASIAKOLKATA                 = '_asiaKolkata';
	const _ASIAKRASNOYARSK             = '_asiaKrasnoyarsk';
	const _ASIAKUALALUMPUR             = '_asiaKualaLumpur';
	const _ASIAMAGADAN                 = '_asiaMagadan';
	const _ASIAMANILA                  = '_asiaManila';
	const _ASIAMUSCAT                  = '_asiaMuscat';
	const _ASIARANGOON                 = '_asiaRangoon';
	const _ASIARIYADH                  = '_asiaRiyadh';
	const _ASIASEOUL                   = '_asiaSeoul';
	const _ASIATAIPEI                  = '_asiaTaipei';
	const _ASIATASHKENT                = '_asiaTashkent';
	const _ASIATBILISI                 = '_asiaTbilisi';
	const _ASIATEHRAN                  = '_asiaTehran';
	const _ASIATOKYO                   = '_asiaTokyo';
	const _ASIAVLADIVOSTOK             = '_asiaVladivostok';
	const _ASIAYAKUTSK                 = '_asiaYakutsk';
	const _ASIAYEKATERINBURG           = '_asiaYekaterinburg';
	const _ASIAYEREVAN                 = '_asiaYerevan';
	const _ATLANTICAZORES              = '_atlanticAzores';
	const _ATLANTICCAPEVERDE           = '_atlanticCapeVerde';
	const _ATLANTICREYKJAVIK           = '_atlanticReykjavik';
	const _AUSTRALIAADELAIDE           = '_australiaAdelaide';
	const _AUSTRALIABRISBANE           = '_australiaBrisbane';
	const _AUSTRALIADARWIN             = '_australiaDarwin';
	const _AUSTRALIAHOBART             = '_australiaHobart';
	const _AUSTRALIAPERTH              = '_australiaPerth';
	const _AUSTRALIASYDNEY             = '_australiaSydney';
	const _ETCGMTPLUS12                = '_etcGmtPlus12';
	const _EUROPEAMSTERDAM             = '_europeAmsterdam';
	const _EUROPEBUDAPEST              = '_europeBudapest';
	const _EUROPEISTANBUL              = '_europeIstanbul';
	const _EUROPEKIEV                  = '_europeKiev';
	const _EUROPELONDON                = '_europeLondon';
	const _EUROPEMINSK                 = '_europeMinsk';
	const _EUROPEMOSCOW                = '_europeMoscow';
	const _EUROPEPARIS                 = '_europeParis';
	const _EUROPEWARSAW                = '_europeWarsaw';
	const _PACIFICAUCKLAND             = '_pacificAuckland';
	const _PACIFICGUAM                 = '_pacificGuam';
	const _PACIFICHONOLULU             = '_pacificHonolulu';
	const _PACIFICKWAJALEIN            = '_pacificKwajalein';
	const _PACIFICPAGOPAGO             = '_pacificPagoPago';
	const _PACIFICTONGATAPU            = '_pacificTongatapu';
}
