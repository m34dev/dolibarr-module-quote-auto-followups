<?php
/* Copyright (C) 2026		William Mead		<william@m34d.com>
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
 * \file    htdocs/quoteautofollowups/class/actions_quoteautofollowups.class.php
 * \ingroup quoteautofollowups
 * \brief   Hooks on the quote and invoice cards: "Follow up by email" button and its confirmation,
 *          follow-up status, and module permission on the follow-up extrafields
 */

require_once __DIR__."/quoteautofollowups.class.php";
require_once __DIR__."/invoiceautofollowups.class.php";

/**
 * Class ActionsQuoteAutoFollowups
 */
class ActionsQuoteAutoFollowups
{
	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var string Error code (or message)
	 */
	public $error = '';

	/**
	 * @var string[] Errors
	 */
	public $errors = array();


	/**
	 * @var mixed[] Hook results. Propagated to $hookmanager->resArray for later reuse
	 */
	public $results = array();

	/**
	 * @var ?string String displayed by executeHook() immediately after return
	 */
	public $resprints;

	/**
	 * @var int		Priority of hook (50 is used if value is not defined)
	 */
	public $priority;


	/**
	 * Constructor
	 *
	 *  @param	DoliDB	$db      Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Follow-up helper of the loaded object passed to the hook (quote or invoice).
	 *
	 * @param	CommonObject|null	$object		Object passed to the hook
	 * @return	AutoFollowupsBase|null			Null if the object is not followed up by this module
	 */
	private function getHelper($object)
	{
		if (!is_object($object) || empty($object->id)) {
			return null;
		}
		if ($object instanceof Propal) {
			return new QuoteAutoFollowups($this->db);
		}
		if ($object instanceof Facture) {
			return new InvoiceAutoFollowups($this->db);
		}
		return null;
	}

	/**
	 * Has the current user a module permission for the type of the helper.
	 *
	 * @param	AutoFollowupsBase	$helper		Helper
	 * @param	string				$perm		'read', 'send' or 'write'
	 * @return	bool
	 */
	private function hasRight($helper, $perm)
	{
		global $user;
		return (bool) $user->hasRight('quoteautofollowups', $helper->getRightsKey(), $perm);
	}

	/**
	 * Handle the confirmed "Follow up by email" action, and enforce the module 'write' permission on the
	 * editable follow-up extrafields ("Do not follow up", "Sent to customer on").
	 *
	 * The quote and invoice cards fire this hook before processing $action themselves: a negative return
	 * shows $this->errors and skips the core actions.
	 *
	 * Editing an extrafield from the card only requires the object "creer" right (see
	 * core/tpl/extrafields_view.tpl.php), and the extrafield 'perms' property only controls visibility,
	 * so the module permission is checked here instead.
	 *
	 * @param	array{socid?:int}	$parameters		Hook metadatas
	 * @param	CommonObject		&$object		The quote or invoice being displayed
	 * @param	string				&$action		Current action (if set)
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									< 0 on error, 0 on success
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs;

		$helper = $this->getHelper($object);
		if (!$helper) {
			return 0;
		}

		if (in_array($action, array('edit_extras', 'update_extras')) && in_array(GETPOST('attribute', 'aZ09'), $helper->getEditableFields())
			&& !$this->hasRight($helper, 'write')) {
			$langs->load("errors");
			$action = '';
			$this->errors[] = $langs->trans('NotEnoughPermissions');
			return -1;
		}

		if ($action != 'confirm_qafsendfollowup' || GETPOST('confirm', 'alpha') != 'yes') {
			return 0;
		}

		if (!$this->hasRight($helper, 'send') || !$helper->canSendManually($object)) {
			return 0;
		}

		$langs->load("quoteautofollowups@quoteautofollowups");

		if ($helper->sendFollowup($object, $user, 1) > 0) {
			setEventMessages($langs->trans('QAFFollowupSent'), null);
		} else {
			setEventMessages($langs->trans('QAFFollowupFailed', $helper->error), null, 'errors');
		}

		header('Location: '.$_SERVER["PHP_SELF"].'?id='.$object->id);
		exit;
	}

	/**
	 * Build the confirmation dialog of the "Follow up by email" button.
	 *
	 * The quote and invoice cards append $hookmanager->resPrint to their own $formconfirm when this
	 * returns 0.
	 *
	 * @param	array{formConfirm?:string,lineid?:int}	$parameters		Hook metadatas
	 * @param	CommonObject							&$object		The quote or invoice being displayed
	 * @param	string									&$action		Current action (if set)
	 * @param	HookManager								$hookmanager	Hook manager
	 * @return	int										< 0 on error, 0 on success (append)
	 */
	public function formConfirm($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $form;

		if ($action != 'qafsendfollowup') {
			return 0;
		}
		$helper = $this->getHelper($object);
		if (!$helper || !$this->hasRight($helper, 'send')) {
			return 0;
		}

		$langs->load("quoteautofollowups@quoteautofollowups");

		$recipients = $helper->getRecipients($object);
		$state = $helper->getState($object);

		$this->resprints = $form->formconfirm(
			$_SERVER["PHP_SELF"].'?id='.$object->id,
			$langs->trans('QAFConfirmSendFollowupTitle'),
			$langs->trans($helper->langKey('ConfirmSendFollowup'), $state['count'] + 1, dol_escape_htmltag(implode(', ', $recipients['emails']))),
			'confirm_qafsendfollowup',
			array(),
			'yes',
			1
		);

		return 0;
	}

	/**
	 * Add the "Follow up by email" button on validated quotes and unpaid invoices.
	 *
	 * The quote and invoice cards keep printing their own buttons after this hook (append semantics), so
	 * this prints directly and returns 0.
	 *
	 * @param	array{}			$parameters		Hook metadatas (empty for this hook)
	 * @param	CommonObject	&$object		The quote or invoice being displayed
	 * @param	string			&$action		Current action (if set)
	 * @param	HookManager		$hookmanager	Hook manager
	 * @return	int								< 0 on error, 0 on success (append)
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$helper = $this->getHelper($object);
		if (!$helper || !$helper->canSendManually($object) || !$this->hasRight($helper, 'send')) {
			return 0;
		}

		$langs->load("quoteautofollowups@quoteautofollowups");

		$tooltip = $this->getRecipientWarning($helper, $object);
		if ($tooltip !== '') {
			print '<a class="butActionRefused classfortooltip" href="#" title="'.dol_escape_htmltag($tooltip).'">'.$langs->trans('QAFSendFollowupButton').'</a>';
		} else {
			print '<a class="butAction" href="'.$_SERVER["PHP_SELF"].'?id='.$object->id.'&action=qafsendfollowup&token='.newToken().'">'.$langs->trans('QAFSendFollowupButton').'</a>';
		}

		return 0;
	}

	/**
	 * Show the "Follow-up status" line on the quote and invoice cards, next to the follow-up extrafields:
	 * why the object is not followed up automatically, or whether its next follow-up is pending or overdue.
	 * The date itself is the "Next follow-up" extrafield.
	 *
	 * core/tpl/extrafields_view.tpl.php prints $hookmanager->resPrint just before the extrafields rows,
	 * inside the card table.
	 *
	 * @param	array<string,mixed>	$parameters		Hook metadatas
	 * @param	CommonObject		&$object		The quote or invoice being displayed
	 * @param	string				&$action		Current action (if set)
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									< 0 on error, 0 on success (append)
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		if ($action == 'create') {
			return 0;
		}
		$helper = $this->getHelper($object);
		if (!$helper || !$this->hasRight($helper, 'read') || (int) $object->status == 0) {
			return 0; // Draft: nothing to follow up yet
		}

		$langs->load("quoteautofollowups@quoteautofollowups");

		$this->resprints = '<tr><td class="titlefield">'.$langs->trans('QAFFollowupStatus').'</td><td class="valuefield">'.$this->getStatusText($helper, $object).'</td></tr>';

		return 0;
	}

	/**
	 * Follow-up status of a quote or invoice, as shown by formObjectOptions().
	 *
	 * @param	AutoFollowupsBase	$helper		Business helper of the type
	 * @param	CommonObject		$object		Quote or invoice
	 * @return	string							HTML
	 */
	public function getStatusText($helper, $object)
	{
		global $langs;

		$reason = '';
		if (!$helper->canBeFollowedUp($object, $reason)) {
			return '<span class="opacitymedium">'.$langs->trans($reason).'</span>';
		}
		if (!$helper->isAutoEnabled()) {
			$text = '<span class="opacitymedium">'.$langs->trans('QAFStatusAutoDisabled').'</span>';
		} else {
			$due = $helper->getNextFollowupDate($object);
			if ($due && $due <= dol_now()) {
				$text = $langs->trans('QAFStatusOverdue');
			} else {
				$text = $langs->trans('QAFStatusActive', $helper->getState($object)['count'], $helper->getMaxFollowups());
			}
		}

		// Still followed up, but the next follow-up (automatic or manual) would fail: say so before it does
		$warning = $this->getRecipientWarning($helper, $object);
		if ($warning !== '') {
			$text .= '<br><span class="warning">'.img_warning().' '.$warning.'</span>';
		}

		return $text;
	}

	/**
	 * Why no follow-up email can be sent to the customer of a quote or invoice: no contact with the
	 * recipient role (quote "Customer contact follow-up", invoice "Customer invoice contact"), or none
	 * with a valid email address.
	 *
	 * @param	AutoFollowupsBase	$helper		Business helper of the type
	 * @param	CommonObject		$object		Quote or invoice
	 * @return	string							Translated message, '' if there is at least one valid recipient
	 */
	public function getRecipientWarning($helper, $object)
	{
		global $langs;

		$recipients = $helper->getRecipients($object);
		if (!empty($recipients['emails'])) {
			return '';
		}
		return $langs->trans($helper->langKey(empty($recipients['nbcontacts']) ? 'ErrorNoFollowupContact' : 'ErrorNoValidEmail'));
	}
}
