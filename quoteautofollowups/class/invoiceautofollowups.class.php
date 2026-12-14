<?php
/* Copyright (C) 2026		William Mead			<william@m34d.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        htdocs/quoteautofollowups/class/invoiceautofollowups.class.php
 * \ingroup     quoteautofollowups
 * \brief       Follow-ups of unpaid overdue customer invoices: eligibility rules and due dates. The rest of
 *              the logic is shared with quotes in AutoFollowupsBase.
 */

require_once __DIR__.'/autofollowups.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

/**
 * Follow-ups (payment reminders) of customer invoices.
 *
 * Only standard and down payment invoices, validated, unpaid, without any partial payment (payment, credit
 * note or down payment used) are followed up. The 1st follow-up is due a number of days after the due
 * date of the invoice.
 *
 * Also the target of the "Invoice Auto Followups" scheduled job (runScheduledFollowups()).
 */
class InvoiceAutoFollowups extends AutoFollowupsBase
{
	/**
	 * @var array<string,string> Follow-up extrafields stored on the invoice, by logical name, with their storage type
	 */
	const FIELD_TYPES = array(
		'donotfollowup' => 'int',
		'count' => 'int',
		'lastdate' => 'datetime',
		'lasterror' => 'string',
		'nextdate' => 'date',
	);

	/**
	 * @var int[] Invoice types followed up
	 */
	const TYPES = array(Facture::TYPE_STANDARD, Facture::TYPE_DEPOSIT);


	/**
	 * @inheritDoc
	 */
	public function getConstPrefix()
	{
		return 'QUOTEAUTOFOLLOWUPS_INVOICE_';
	}

	/**
	 * @inheritDoc
	 */
	public function getFieldPrefix()
	{
		return 'qafinv_';
	}

	/**
	 * @inheritDoc
	 */
	public function getThirdpartyOptOutField()
	{
		return 'qafsoc_donotfollowinvoices';
	}

	/**
	 * @inheritDoc
	 */
	public function getDefaultDelays()
	{
		return '3,10,20';
	}

	/**
	 * @inheritDoc
	 */
	public function getElementType()
	{
		return 'facture';
	}

	/**
	 * @inheritDoc
	 */
	public function getRightsKey()
	{
		return 'invoicefollowup';
	}

	/**
	 * @inheritDoc
	 */
	public function getLangPrefix()
	{
		return 'QAFInv';
	}

	/**
	 * @inheritDoc
	 */
	public function getFieldTypes()
	{
		return self::FIELD_TYPES;
	}

	/**
	 * @inheritDoc
	 */
	protected function getEditableFieldNames()
	{
		return array('donotfollowup');
	}

	/**
	 * @inheritDoc
	 */
	public function fetchObject($id)
	{
		$invoice = new Facture($this->db);
		if ($invoice->fetch((int) $id) <= 0) {
			return null;
		}
		return $invoice;
	}

	/**
	 * @inheritDoc
	 */
	public function canSendManually($object)
	{
		return (int) $object->status == Facture::STATUS_VALIDATED && empty($object->paye)
			&& in_array((int) $object->type, self::TYPES, true);
	}

	/**
	 * @inheritDoc
	 */
	public function getRecipientContactCode()
	{
		return 'BILLING';
	}

	/**
	 * @inheritDoc
	 */
	public function getSalesRepContactCode()
	{
		return 'SALESREPFOLL';
	}

	/**
	 * @inheritDoc
	 */
	public function getTemplateType()
	{
		return 'facture_send';
	}

	/**
	 * @inheritDoc
	 */
	protected function getPdfDir($entity)
	{
		global $conf;
		$invoiceconf = (isset($conf->invoice->multidir_output) ? $conf->invoice : $conf->facture);
		return $invoiceconf->multidir_output[$entity];
	}

	/**
	 * @inheritDoc
	 */
	protected function getDefaultPdfModel()
	{
		return getDolGlobalString('FACTURE_ADDON_PDF');
	}

	/**
	 * @inheritDoc
	 */
	protected function getTrackIdPrefix()
	{
		return 'inv';
	}

	/**
	 * @inheritDoc
	 */
	protected function getLangFiles()
	{
		return array('bills');
	}

	/**
	 * Number of days the invoice is overdue, available as __QAF_DAYS_OVERDUE__.
	 *
	 * @param	Facture		$object			Invoice
	 * @param	Translate	$outputlangs	Language of the email
	 * @return	array<string,string>
	 */
	protected function getExtraSubstitutions($object, $outputlangs)
	{
		$duedate = $this->toTimestamp($object->date_lim_reglement);
		$days = ($duedate ? max(0, (int) floor((dol_get_first_hour(dol_now()) - dol_get_first_hour($duedate)) / 86400)) : 0);
		return array('__QAF_DAYS_OVERDUE__' => (string) $days);
	}

	/**
	 * @inheritDoc
	 */
	public function getNextFollowupDate($object)
	{
		$state = $this->getState($object);
		return $this->computeDueDate(
			$state['count'],
			$this->toTimestamp($object->date_lim_reglement),
			$state['lastdate'],
			$this->getLastEventDate($object->id, self::EVENT_FAILED)
		);
	}

	/**
	 * @inheritDoc
	 */
	public function canBeFollowedUp($object, &$reason = '')
	{
		$reason = '';
		$status = (int) $object->status;

		if (!in_array((int) $object->type, self::TYPES, true)) {
			$reason = 'QAFInvStopType';
			return false;
		}
		if ($status == Facture::STATUS_CLOSED || $status == Facture::STATUS_ABANDONED || !empty($object->paye)) {
			$reason = 'QAFInvStopClosed';
			return false;
		}
		if ($status != Facture::STATUS_VALIDATED) {
			$reason = 'QAFInvStopNotValidated';
			return false;
		}
		$duedate = $this->toTimestamp($object->date_lim_reglement);
		if (empty($duedate)) {
			$reason = 'QAFInvStopNoDueDate';
			return false;
		}
		$paid = (float) $object->getSommePaiement() + (float) $object->getSumCreditNotesUsed() + (float) $object->getSumDepositsUsed();
		if ($paid != 0) {
			$reason = 'QAFInvStopPartiallyPaid';
			return false;
		}

		$state = $this->getState($object);
		if ($state['donotfollowup']) {
			$reason = 'QAFStopDoNotFollowup';
			return false;
		}
		if ($this->isThirdpartyOptedOut($object->socid)) {
			$reason = 'QAFInvStopThirdpartyOptOut';
			return false;
		}
		if ($state['count'] >= $this->getMaxFollowups()) {
			$reason = 'QAFStopMaxReached';
			return false;
		}
		$startdate = $this->getStartDate();
		if ($startdate && $duedate < $startdate) {
			$reason = 'QAFInvStopBeforeStartDate';
			return false;
		}

		return true;
	}

	/**
	 * Invoices that can be followed up automatically, with their due date. Same rules as canBeFollowedUp(),
	 * filtered in SQL; the due date is computed in PHP with computeDueDate().
	 *
	 * @param	int		$socid		Only the invoices of this third party, 0 for all
	 * @return	array<int,array{id:int,socid:int,due:int}>|int	List, or -1 on SQL error
	 */
	protected function fetchCandidates($socid = 0)
	{
		global $conf;

		$max = $this->getMaxFollowups();
		if ($max <= 0) {
			return array();
		}
		$startdate = $this->getStartDate();

		$sql = "SELECT f.rowid, f.fk_soc, f.date_lim_reglement, ef.".$this->field('count')." as followup_count,";
		$sql .= " ef.".$this->field('lastdate')." as followup_lastdate,";
		$sql .= " ".$this->sqlLastEventDate(self::EVENT_FAILED, 'f.rowid')." as last_failed";
		$sql .= " FROM ".$this->db->prefix()."facture as f";
		$sql .= " LEFT JOIN ".$this->db->prefix()."facture_extrafields as ef ON ef.fk_object = f.rowid";
		$sql .= " WHERE f.entity = ".((int) $conf->entity);
		if ($socid > 0) {
			$sql .= " AND f.fk_soc = ".((int) $socid);
		}
		$sql .= " AND f.fk_statut = ".((int) Facture::STATUS_VALIDATED);
		$sql .= " AND f.paye = 0";
		$sql .= " AND f.type IN (".$this->db->sanitize(implode(',', self::TYPES)).")";
		$sql .= " AND f.date_lim_reglement IS NOT NULL";
		if ($startdate) {
			$sql .= " AND f.date_lim_reglement >= '".$this->db->idate($startdate)."'";
		}
		// No partial payment: no payment, and no credit note or down payment used on the invoice
		$sql .= " AND NOT EXISTS (SELECT pf.rowid FROM ".$this->db->prefix()."paiement_facture as pf WHERE pf.fk_facture = f.rowid)";
		$sql .= " AND NOT EXISTS (SELECT re.rowid FROM ".$this->db->prefix()."societe_remise_except as re WHERE re.fk_facture = f.rowid)";
		$sql .= " AND COALESCE(ef.".$this->field('donotfollowup').", 0) = 0";
		$sql .= " AND COALESCE(ef.".$this->field('count').", 0) < ".((int) $max);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}

		$invoices = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$invoices[] = array(
				'id' => (int) $obj->rowid,
				'socid' => (int) $obj->fk_soc,
				'due' => $this->computeDueDate(
					(int) $obj->followup_count,
					$this->toTimestamp($obj->date_lim_reglement),
					$this->toTimestamp($obj->followup_lastdate),
					$this->toTimestamp($obj->last_failed)
				),
			);
		}
		$this->db->free($resql);

		return $invoices;
	}
}
