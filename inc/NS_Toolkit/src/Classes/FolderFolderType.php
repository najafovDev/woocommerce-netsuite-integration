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

class FolderFolderType {
	public static $paramtypesmap              = array();
	const _APPPACKAGES                        = '_appPackages';
	const _ATTACHMENTSRECEIVED                = '_attachmentsReceived';
	const _ATTACHMENTSSENT                    = '_attachmentsSent';
	const _CERTIFICATES                       = '_certificates';
	const _DOCUMENTSANDFILES                  = '_documentsAndFiles';
	const _EMAILTEMPLATES                     = '_emailTemplates';
	const _FAXTEMPLATES                       = '_faxTemplates';
	const _IMAGES                             = '_images';
	const _LETTERTEMPLATES                    = '_letterTemplates';
	const _MAILMERGE                          = '_mailMerge';
	const _MARKETINGTEMPLATES                 = '_marketingTemplates';
	const _PDFTEMPLATES                       = '_pdfTemplates';
	const _SUITEBUNDLES                       = '_suitebundles';
	const _SUITECOMMERCEADVANCEDSITETEMPLATES = '_suitecommerceAdvancedSiteTemplates';
	const _SUITESCRIPTS                       = '_suitescripts';
	const _TEMPLATES                          = '_templates';
	const _WEBSITEHOSTINGFILES                = '_webSiteHostingFiles';
}
