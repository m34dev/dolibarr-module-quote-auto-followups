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
 * \file    htdocs/quoteautofollowups/core/triggers/interface_99_modQuoteAutoFollowups_QuoteAutoFollowupsTriggers.class.php
 * \ingroup quoteautofollowups
 * \brief   Keep the follow-up extrafields of quotes and invoices in sync with their lifecycle
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';


/**
 * Class of triggers for QuoteAutoFollowups module
 */
class InterfaceQuoteAutoFollowupsTriggers extends DolibarrTriggers
{
	/**
	 * @var string[] Events after which the next follow-up date of a quote is updated
	 */
	const PROPAL_EVENTS = array('PROPAL_CREATE', 'PROPAL_VALIDATE', 'PROPAL_SENTBYMAIL', 'PROPAL_MODIFY', 'PROPAL_CLOSE_SIGNED', 'PROPAL_CLOSE_REFUSED', 'PROPAL_CLASSIFY_BILLED', 'PROPAL_REOPEN');

	/**
	 * @var string[] Events after which the next follow-up date of an invoice is updated
	 */
	const BILL_EVENTS = array('BILL_CREATE', 'BILL_VALIDATE', 'BILL_MODIFY', 'BILL_PAYED', 'BILL_UNPAYED', 'BILL_CANCEL');

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = "crm";
		$this->description = "QuoteAutoFollowups triggers: date sent to customer, follow-up counters and next follow-up date of quotes and invoices.";
		$this->version = self::VERSIONS['prod'];
		$this->picto = 'quoteautofollowups@quoteautofollowups';
	}

	/**
	 * Values of the follow-up extrafields of a newly created quote or invoice: all empty.
	 *
	 * @param	AutoFollowupsBase	$helper		Business helper of the type
	 * @return	array<string,null>
	 */
	public static function getCreateResetValues($helper)
	{
		return array_fill_keys(array_keys($helper->getFieldTypes()), null);
	}

	/**
	 * Function called when a Dolibarr business event is done.
	 *
	 * - PROPAL_CREATE / BILL_CREATE: a new quote or invoice starts with no follow-up history and with
	 *   follow-ups on. Dolibarr copies the extrafields of the original when cloning, "Do not follow up"
	 *   included; they are written before this trigger. Quote and invoice follow-up fields have different
	 *   names (qaf_* and qafinv_*), so an invoice created from a quote does not get the quote's ones.
	 * - PROPAL_VALIDATE / BILL_VALIDATE: a (re)validated quote or invoice is a new version, so its
	 *   follow-up cycle starts over.
	 * - PROPAL_SENTBYMAIL: remember when the quote was first sent to the customer from Dolibarr, as the
	 *   starting point of the follow-ups. The user can still change it by hand (e.g. quote sent from
	 *   another mail client). Follow-up emails sent by this module do not fire this trigger.
	 * - Every listed event: update the "Next follow-up" date (status, payment, "Do not follow up"...
	 *   changed). Partial payments are taken into account by the hourly scheduled job.
	 * - COMPANY_MODIFY: update the "Next follow-up" date of the quotes and invoices of the third party, whose
	 *   "Do not follow up quotes" / "Do not follow up invoices" checkboxes may have changed.
	 *
	 * @param string		$action		Event action code
	 * @param CommonObject	$object		Object
	 * @param User			$user		Object user
	 * @param Translate		$langs		Object langs
	 * @param Conf			$conf		Object conf
	 * @return int						Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('quoteautofollowups') || empty($object->id)) {
			return 0;
		}

		if ($action == 'COMPANY_MODIFY') {
			return $this->refreshThirdparty($object);
		}

		if (in_array($action, self::PROPAL_EVENTS)) {
			dol_include_once('/quoteautofollowups/class/quoteautofollowups.class.php');
			$helper = new QuoteAutoFollowups($this->db);
		} elseif (in_array($action, self::BILL_EVENTS) && isModEnabled('invoice')) {
			dol_include_once('/quoteautofollowups/class/invoiceautofollowups.class.php');
			$helper = new InvoiceAutoFollowups($this->db);
		} else {
			return 0;
		}

		$result = 1;
		if ($action == 'PROPAL_CREATE' || $action == 'BILL_CREATE') {
			$result = $helper->saveFields($object, self::getCreateResetValues($helper));
		} elseif ($action == 'PROPAL_VALIDATE' || $action == 'BILL_VALIDATE') {
			$values = array(
				'count' => 0,
				'lastdate' => null,
				'lasterror' => null,
			);
			if ($action == 'PROPAL_VALIDATE') {
				$values['sentdate'] = null;
			}
			$result = $helper->saveFields($object, $values);
		} elseif ($action == 'PROPAL_SENTBYMAIL') {
			if (empty($object->array_options) && method_exists($object, 'fetch_optionals')) {
				$object->fetch_optionals();
			}
			if (empty($object->array_options['options_'.$helper->field('sentdate')])) {
				$result = $helper->saveFields($object, array('sentdate' => dol_now()));
			}
		}

		// Reload the object: the one received may be partially loaded or not yet up to date
		if ($result > 0) {
			$nextdate = $helper->refreshNextDateById($object->id);
			if ($nextdate === null) {
				$result = -1;
			} else {
				$object->array_options['options_'.$helper->field('nextdate')] = ($nextdate ? $nextdate : null);
			}
		}

		if ($result < 0) {
			// Never block the user's action because of follow-up bookkeeping
			dol_syslog("Trigger '".$this->name."' for action '".$action."' failed on id=".$object->id.": ".$helper->error, LOG_WARNING);
			return 0;
		}

		dol_syslog("Trigger '".$this->name."' for action '".$action."' launched by ".__FILE__.". id=".$object->id);
		return 1;
	}

	/**
	 * Update the "Next follow-up" date of the quotes and invoices of a third party.
	 *
	 * @param	Societe		$object		Third party
	 * @return	int						1 if OK, 0 on error (logged, never blocks the user's action)
	 */
	private function refreshThirdparty($object)
	{
		dol_include_once('/quoteautofollowups/class/quoteautofollowups.class.php');
		$helpers = array(new QuoteAutoFollowups($this->db));
		if (isModEnabled('invoice')) {
			dol_include_once('/quoteautofollowups/class/invoiceautofollowups.class.php');
			$helpers[] = new InvoiceAutoFollowups($this->db);
		}

		$result = 1;
		foreach ($helpers as $helper) {
			if ($helper->refreshAllNextDates($object->id) < 0) {
				dol_syslog("Trigger '".$this->name."' for action 'COMPANY_MODIFY' failed on id=".$object->id.": ".$helper->error, LOG_WARNING);
				$result = 0;
			}
		}
		return $result;
	}
}
