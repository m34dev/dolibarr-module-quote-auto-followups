<?php
/* Copyright (C) 2026       William Mead    <william@m34d.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    quoteautofollowups/lib/quoteautofollowups.lib.php
 * \ingroup quoteautofollowups
 * \brief   Library files with common functions for QuoteAutoFollowups
 */

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function quoteAutoFollowupsAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("quoteautofollowups@quoteautofollowups");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/quoteautofollowups/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("QAFTabQuotes");
	$head[$h][2] = 'Setup';
	$h++;

	if (isModEnabled('invoice')) {
		$head[$h][0] = dol_buildpath("/quoteautofollowups/admin/setup_invoices.php", 1);
		$head[$h][1] = $langs->trans("QAFTabInvoices");
		$head[$h][2] = 'invoices';
		$h++;
	}

	$head[$h][0] = dol_buildpath("/quoteautofollowups/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'quoteautofollowups@quoteautofollowups');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'quoteautofollowups@quoteautofollowups', 'remove');

	return $head;
}

/**
 * Value-from-post callback for a FormSetup item validating an integer within bounds, since FormSetup
 * has no validation of its own (see the TODO in FormSetupItem::setValueFromPost()).
 *
 * @param	FormSetupItem	$item	Setup item
 * @param	int				$min	Minimum value
 * @param	int				$max	Maximum value
 * @return	callable
 */
function quoteAutoFollowupsIntegerValidator($item, $min, $max)
{
	return function () use ($item, $min, $max) {
		global $langs;
		$value = trim(GETPOST($item->confKey, 'alpha'));
		if (!preg_match('/^\d+$/', $value) || (int) $value < $min || (int) $value > $max) {
			setEventMessages($langs->trans('QAFErrorIntegerBetween', $item->getNameText(), $min, $max), null, 'errors');
			return -1;
		}
		$item->fieldValue = (string) ((int) $value);
		return 1;
	};
}

/**
 * Add the setup items of a type of follow-ups (quotes or invoices) to a setup form. Both types have the
 * same settings, stored in constants with the prefix of the type.
 *
 * @param	FormSetup			$formSetup	Setup form
 * @param	Form				$form		Form helper
 * @param	AutoFollowupsBase	$helper		Business helper of the type
 * @return	void
 */
function quoteAutoFollowupsBuildSetupForm($formSetup, $form, $helper)
{
	global $langs;

	$yesnooptions = array(
		'1' => $langs->trans('Yes'),
		'0' => $langs->trans('No'),
	);

	$formSetup->newItem($helper->langKey('SetupSectionSending'))->setAsTitle();

	// Not setAsYesNo(): that renders as an ajax on/off toggle that DELETES the constant row when switched
	// off and bypasses the form save (so the start date below could not be initialized on activation).
	// A plain select always writes the literal '0'/'1'.
	$enableditem = $formSetup->newItem($helper->constName('ENABLED'));
	$enableditem->setAsSelect($yesnooptions);
	$enableditem->defaultFieldValue = '0';

	$maxitem = $formSetup->newItem($helper->constName('MAX'));
	$maxitem->defaultFieldValue = '3';
	$maxitem->fieldAttr = array('type' => 'number', 'min' => 1, 'max' => 99, 'class' => 'flat width75');
	$maxitem->setValueFromPostCallBack(quoteAutoFollowupsIntegerValidator($maxitem, 1, 99));

	$delaysitem = $formSetup->newItem($helper->constName('DELAYS'));
	$delaysitem->setAsString();
	$delaysitem->defaultFieldValue = $helper->getDefaultDelays();
	$delaysitem->fieldAttr = array('placeholder' => $helper->getDefaultDelays(), 'class' => 'flat minwidth200');
	$delaysitem->setValueFromPostCallBack(function () use ($delaysitem) {
		global $langs;
		$value = preg_replace('/\s+/', '', GETPOST($delaysitem->confKey, 'alpha'));
		if (!AutoFollowupsBase::isValidDelays($value)) {
			setEventMessages($langs->trans('QAFErrorInvalidDelays'), null, 'errors');
			return -1;
		}
		$delaysitem->fieldValue = $value;
		return 1;
	});

	$startdatekey = $helper->constName('START_DATE');
	$startdateitem = $formSetup->newItem($startdatekey);
	$startdate = $helper->getStartDate();
	$startdateitem->fieldInputOverride = $form->selectDate($startdate ? $startdate : -1, $startdatekey, 0, 0, 1, '', 1, 1, 0, '', '', '', '', 1, '', '', 'tzserver');
	$startdateitem->fieldOutputOverride = ($startdate ? dol_print_date($startdate, 'day', 'tzserver') : '');
	$startdateitem->setValueFromPostCallBack(function () use ($startdateitem, $startdatekey) {
		$year = GETPOSTINT($startdatekey.'year');
		$month = GETPOSTINT($startdatekey.'month');
		$day = GETPOSTINT($startdatekey.'day');
		$startdateitem->fieldValue = ($year > 0 && $month > 0 && $day > 0) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : '';
		return 1;
	});

	$formSetup->newItem('QAFSetupSectionSchedule')->setAsTitle();

	$batchitem = $formSetup->newItem($helper->constName('BATCH_SIZE'));
	$batchitem->defaultFieldValue = '10';
	$batchitem->fieldAttr = array('type' => 'number', 'min' => 1, 'max' => 1000, 'class' => 'flat width75');
	$batchitem->setValueFromPostCallBack(quoteAutoFollowupsIntegerValidator($batchitem, 1, 1000));

	$hours = array();
	for ($h = 0; $h <= 24; $h++) {
		$hours[(string) $h] = sprintf('%02d:00', $h);
	}
	$hourstartitem = $formSetup->newItem($helper->constName('HOUR_START'));
	$hourstartitem->setAsSelect(array_slice($hours, 0, 24, true));
	$hourstartitem->defaultFieldValue = '9';
	$hourenditem = $formSetup->newItem($helper->constName('HOUR_END'));
	$hourenditem->setAsSelect(array_slice($hours, 1, 24, true));
	$hourenditem->defaultFieldValue = '18';

	$workdaysitem = $formSetup->newItem($helper->constName('WORKDAYS_ONLY'));
	$workdaysitem->setAsSelect($yesnooptions);
	$workdaysitem->defaultFieldValue = '1';

	$formSetup->newItem('QAFSetupSectionEmail')->setAsTitle();

	$senderitem = $formSetup->newItem($helper->constName('SENDER'));
	$senderitem->setAsSelect($helper->getSenderOptions());
	$senderitem->defaultFieldValue = 'company';

	$templateitem = $formSetup->newItem($helper->constName('EMAIL_TEMPLATE'));
	// Not setAsEmailTemplate(): it also lists the private templates of the current user, which the
	// scheduled job (running as another user) could not use.
	$templateitem->setAsSelect(array(0 => $langs->trans('None')) + $helper->getTemplateOptions());

	$bccmodekey = $helper->constName('BCC_MODE');
	$bccmodeitem = $formSetup->newItem($bccmodekey);
	$bccmodeitem->setAsSelect(array(
		'none' => $langs->trans('QAFBccNone'),
		'salesrep' => $langs->trans($helper->langKey('BccSalesRep')),
		'fixed' => $langs->trans('QAFBccFixed'),
	));
	$bccmodeitem->defaultFieldValue = 'none';

	$bccemailitem = $formSetup->newItem($helper->constName('BCC_EMAIL'));
	$bccemailitem->setAsString();
	$bccemailitem->setValueFromPostCallBack(function () use ($bccemailitem, $bccmodekey) {
		global $langs;
		$value = trim(GETPOST($bccemailitem->confKey, 'alpha'));
		if ($value !== '' && !isValidEmail($value)) {
			setEventMessages($langs->trans('ErrorBadEMail', $value), null, 'errors');
			return -1;
		}
		if ($value === '' && GETPOST($bccmodekey, 'aZ09') == 'fixed') {
			setEventMessages($langs->trans('QAFErrorBccEmailRequired'), null, 'errors');
			return -1;
		}
		$bccemailitem->fieldValue = $value;
		return 1;
	});
}

/**
 * Save a setup form posted from a setup tab. Same as core/actions_setmoduleoptions.inc.php does for a
 * FormSetup, but keeping the result, initializing the start date and updating the next follow-up dates.
 *
 * @param	DoliDB				$db			Database handler
 * @param	FormSetup			$formSetup	Setup form
 * @param	AutoFollowupsBase	$helper		Business helper of the type
 * @return	int								>0 if saved, <=0 if KO
 */
function quoteAutoFollowupsSaveSetup($db, $formSetup, $helper)
{
	global $conf, $langs;

	$result = $formSetup->saveConfFromPost();
	if ($result <= 0) {
		return $result;
	}

	// When automatic follow-ups are switched on without a start date, start from today: otherwise every
	// old object would be followed up at once.
	if ($helper->isAutoEnabled() && !getDolGlobalString($helper->constName('START_DATE'))) {
		dolibarr_set_const($db, $helper->constName('START_DATE'), dol_print_date(dol_now(), '%Y-%m-%d', 'tzserver'), 'chaine', 0, '', $conf->entity);
		setEventMessages($langs->trans($helper->langKey('StartDateInitialized'), dol_print_date(dol_now(), 'day', 'tzserver')), null, 'warnings');
	}

	// The delays, start date or on/off switch may have changed
	if ($helper->refreshAllNextDates() < 0) {
		setEventMessages($langs->trans('QAFErrorRefreshNextDates', $helper->error), null, 'warnings');
	}

	return $result;
}

/**
 * Problems in the configuration that would prevent follow-ups from being sent, shown on the setup page.
 *
 * @param	DoliDB				$db		Database handler
 * @param	AutoFollowupsBase	$helper	Business helper of the type
 * @return	string[]					Translated warnings (HTML)
 */
function quoteAutoFollowupsGetSetupWarnings($db, $helper)
{
	global $conf, $langs;

	$warnings = array();

	if (getDolGlobalString('MAIN_DISABLE_ALL_MAILS')) {
		$warnings[] = $langs->trans('QAFWarningMailsDisabled');
	}
	if (getDolGlobalString('MAIN_MAIL_FORCE_SENDTO')) {
		// CMailFile then sends everything to this address and drops cc/bcc
		$warnings[] = $langs->trans('QAFWarningMailsForcedTo', getDolGlobalString('MAIN_MAIL_FORCE_SENDTO'));
	}

	// Scheduled job declared by the module descriptor, which the admin may have disabled
	$sql = "SELECT COUNT(rowid) as nb FROM ".$db->prefix()."cronjob";
	$sql .= " WHERE methodename = 'runScheduledFollowups' AND objectname = '".$db->escape(get_class($helper))."'";
	$sql .= " AND classesname LIKE '%quoteautofollowups%'";
	$sql .= " AND status = 1 AND entity IN (0, ".((int) $conf->entity).")";
	$resql = $db->query($sql);
	$obj = $resql ? $db->fetch_object($resql) : null;
	if ($resql) {
		$db->free($resql);
	}
	if (!isModEnabled('cron') || !$obj || (int) $obj->nb == 0) {
		$warnings[] = $langs->trans($helper->langKey('WarningCronDisabled')).' <a href="'.DOL_URL_ROOT.'/cron/list.php">'.$langs->trans('CronList').'</a>';
	}

	$mode = getDolGlobalString($helper->constName('SENDER'), 'company');
	if ($mode == 'company' && !isValidEmail(getDolGlobalString('MAIN_INFO_SOCIETE_MAIL'))) {
		$warnings[] = $langs->trans('QAFWarningNoCompanyEmail').' <a href="'.DOL_URL_ROOT.'/admin/company.php">'.$langs->trans('CompanyFoundation').'</a>';
	} elseif (($mode == 'robot' || $mode == 'salesrep') && !isValidEmail(getDolGlobalString('MAIN_MAIL_EMAIL_FROM'))) {
		$warnings[] = $langs->trans('QAFWarningNoRobotEmail').' <a href="'.DOL_URL_ROOT.'/admin/mails.php">'.$langs->trans('EMails').'</a>';
	} elseif (preg_match('/^senderprofile_(\d+)$/', $mode, $reg)) {
		$profile = $helper->getSenderProfile((int) $reg[1]);
		if (!$profile || !isValidEmail($profile['email'])) {
			$warnings[] = $langs->trans('QAFWarningSenderProfileUnavailable').' <a href="'.DOL_URL_ROOT.'/admin/mails_senderprofile_list.php">'.$langs->trans('EmailSenderProfiles').'</a>';
		}
	}

	$templateid = getDolGlobalInt($helper->constName('EMAIL_TEMPLATE'));
	if ($templateid <= 0) {
		$warnings[] = $langs->trans('QAFWarningNoTemplate');
	} elseif (!array_key_exists($templateid, $helper->getTemplateOptions())) {
		$warnings[] = $langs->trans('QAFWarningTemplateUnavailable');
	}

	if (!AutoFollowupsBase::isValidDelays(getDolGlobalString($helper->constName('DELAYS'), $helper->getDefaultDelays()))) {
		$warnings[] = $langs->trans('QAFErrorInvalidDelays').' ('.implode(',', $helper->getDelays()).')';
	}

	return $warnings;
}

/**
 * Substitution variables most useful in a follow-up email template, with their description.
 * Every standard substitution variable of the object type can be used as well.
 *
 * @param	AutoFollowupsBase	$helper		Business helper of the type
 * @return	array<string,string>			Variable => translation key of its description
 */
function quoteAutoFollowupsGetSubstitutionHelp($helper)
{
	if ($helper->getElementType() == 'facture') {
		return array(
			'__REF__' => 'QAFInvSubstRef',
			'__REF_CLIENT__' => 'QAFInvSubstRefClient',
			'__THIRDPARTY_NAME__' => 'QAFSubstThirdpartyName',
			'__CONTACTCIVNAME__' => 'QAFInvSubstContactCivName',
			'__AMOUNT_FORMATTED__' => 'QAFInvSubstAmount',
			'__AMOUNT_REMAIN_FORMATTED__' => 'QAFInvSubstAmountRemain',
			'__DATE_DUE_YMD__' => 'QAFInvSubstDueDate',
			'__QAF_DAYS_OVERDUE__' => 'QAFInvSubstDaysOverdue',
			'__ONLINE_PAYMENT_URL__' => 'QAFInvSubstOnlinePaymentUrl',
			'__QAF_FOLLOWUP_NUMBER__' => 'QAFSubstFollowupNumber',
			'__MYCOMPANY_NAME__' => 'QAFSubstMyCompanyName',
			'__SENDEREMAIL_SIGNATURE__' => 'QAFInvSubstSenderSignature',
		);
	}
	return array(
		'__REF__' => 'QAFSubstRef',
		'__REF_CLIENT__' => 'QAFSubstRefClient',
		'__THIRDPARTY_NAME__' => 'QAFSubstThirdpartyName',
		'__CONTACTCIVNAME__' => 'QAFSubstContactCivName',
		'__EXPIRATION_DATE__' => 'QAFSubstExpirationDate',
		'__ONLINE_SIGN_URL__' => 'QAFSubstOnlineSignUrl',
		'__QAF_FOLLOWUP_NUMBER__' => 'QAFSubstFollowupNumber',
		'__MYCOMPANY_NAME__' => 'QAFSubstMyCompanyName',
		'__SENDEREMAIL_SIGNATURE__' => 'QAFSubstSenderSignature',
	);
}

/**
 * Print a setup tab of a type of follow-ups (quotes or invoices): actions and view.
 *
 * @param	DoliDB				$db			Database handler
 * @param	AutoFollowupsBase	$helper		Business helper of the type
 * @param	string				$tab		Key of the tab in quoteAutoFollowupsAdminPrepareHead()
 * @return	void
 */
function quoteAutoFollowupsSetupPage($db, $helper, $tab)
{
	global $langs, $hookmanager;

	$langs->loadLangs(array("admin", "mails", "cron", "quoteautofollowups@quoteautofollowups"));

	$hookmanager->initHooks(array('quoteautofollowupssetup', 'globalsetup'));

	$action = GETPOST('action', 'aZ09');
	$backtopage = GETPOST('backtopage', 'alpha');

	if (!class_exists('FormSetup')) {
		require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
	}
	$formSetup = new FormSetup($db);
	$form = new Form($db);

	quoteAutoFollowupsBuildSetupForm($formSetup, $form, $helper);

	/*
	 * Actions
	 */

	if ($action == 'update') {
		if (quoteAutoFollowupsSaveSetup($db, $formSetup, $helper) > 0) {
			header('Location: '.$_SERVER['PHP_SELF']);
			exit;
		}
	}

	/*
	 * View
	 */

	$title = "QuoteAutoFollowupsSetup";

	llxHeader('', $langs->trans($title), '', '', 0, 0, '', '', '', 'mod-quoteautofollowups page-admin');

	$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans("BackToModuleList").'</a>';

	print load_fiche_titre($langs->trans($title), $linkback, 'object_quoteautofollowups@quoteautofollowups');

	$head = quoteAutoFollowupsAdminPrepareHead();
	print dol_get_fiche_head($head, $tab, $langs->trans($title), -1, "setup");

	print '<span class="opacitymedium">'.$langs->trans($helper->langKey('SetupPage')).'</span><br><br>';

	// Prerequisites: an active scheduled job and a valid sender
	foreach (quoteAutoFollowupsGetSetupWarnings($db, $helper) as $warning) {
		print info_admin($warning, 0, 0, 'warning');
	}

	print $formSetup->generateOutput(true);
	print '<br>';

	// Substitution variables usable in the email template
	print load_fiche_titre($langs->trans('QAFSubstitutionsTitle'), '', '');
	print '<span class="opacitymedium">'.$langs->trans($helper->langKey('SubstitutionsHelp')).'</span> ';
	print '<a href="'.DOL_URL_ROOT.'/admin/mails_templates.php?search_type_template='.urlencode($helper->getTemplateType()).'">'.img_picto('', 'email', 'class="pictofixedwidth"').$langs->trans($helper->langKey('EditEmailTemplates')).'</a><br><br>';
	print '<table class="noborder centpercent">';
	foreach (quoteAutoFollowupsGetSubstitutionHelp($helper) as $key => $labelkey) {
		print '<tr class="oddeven"><td class="tdoverflowmax300"><code>'.$key.'</code></td><td>'.$langs->trans($labelkey).'</td></tr>';
	}
	print '</table>';

	print dol_get_fiche_end();

	llxFooter();
}
