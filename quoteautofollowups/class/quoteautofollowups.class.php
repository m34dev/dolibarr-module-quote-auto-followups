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
 * \file        htdocs/quoteautofollowups/class/quoteautofollowups.class.php
 * \ingroup     quoteautofollowups
 * \brief       Follow-ups of commercial proposals (quotes): eligibility rules and due dates. The rest of the
 *              logic is shared with invoices in AutoFollowupsBase.
 */

require_once __DIR__.'/autofollowups.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

/**
 * Follow-ups of quotes.
 *
 * Also the target of the "Quote Auto Followups" scheduled job (runScheduledFollowups()).
 */
class QuoteAutoFollowups extends AutoFollowupsBase
{
	/** Agenda event code Dolibarr uses when a proposal is sent by email from its card */
	const EVENT_PROPAL_SENTBYMAIL = 'AC_PROPAL_SENTBYMAIL';

	/**
	 * @var array<string,string> Follow-up extrafields stored on the proposal, by logical name, with their storage type
	 */
	const FIELD_TYPES = array(
		'donotfollowup' => 'int',
		'sentdate' => 'date',
		'count' => 'int',
		'lastdate' => 'datetime',
		'lasterror' => 'string',
		'nextdate' => 'date',
	);


	/**
	 * @inheritDoc
	 */
	public function getConstPrefix()
	{
		return 'QUOTEAUTOFOLLOWUPS_';
	}

	/**
	 * @inheritDoc
	 */
	public function getFieldPrefix()
	{
		return 'qaf_';
	}

	/**
	 * @inheritDoc
	 */
	public function getThirdpartyOptOutField()
	{
		return 'qafsoc_donotfollowquotes';
	}

	/**
	 * @inheritDoc
	 */
	public function getElementType()
	{
		return 'propal';
	}

	/**
	 * @inheritDoc
	 */
	public function getRightsKey()
	{
		return 'followup';
	}

	/**
	 * @inheritDoc
	 */
	public function getLangPrefix()
	{
		return 'QAF';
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
		return array('donotfollowup', 'sentdate');
	}

	/**
	 * @inheritDoc
	 */
	public function fetchObject($id)
	{
		$propal = new Propal($this->db);
		if ($propal->fetch((int) $id) <= 0) {
			return null;
		}
		return $propal;
	}

	/**
	 * @inheritDoc
	 */
	public function canSendManually($object)
	{
		return (int) $object->status == Propal::STATUS_VALIDATED;
	}

	/**
	 * @inheritDoc
	 */
	public function getRecipientContactCode()
	{
		return 'CUSTOMER';
	}

	/**
	 * @inheritDoc
	 */
	public function getSalesRepContactCode()
	{
		return 'SALESREPFOLLOW';
	}

	/**
	 * @inheritDoc
	 */
	public function getTemplateType()
	{
		return 'propal_send';
	}

	/**
	 * @inheritDoc
	 */
	protected function getPdfDir($entity)
	{
		global $conf;
		return $conf->propal->multidir_output[$entity];
	}

	/**
	 * @inheritDoc
	 */
	protected function getDefaultPdfModel()
	{
		return getDolGlobalString('PROPALE_ADDON_PDF');
	}

	/**
	 * @inheritDoc
	 */
	protected function getTrackIdPrefix()
	{
		return 'pro';
	}

	/**
	 * @inheritDoc
	 */
	protected function getLangFiles()
	{
		return array('propal');
	}

	/**
	 * Start of the follow-ups of a quote: the most recent of
	 * - the date the quote was sent to the customer ("sentdate" field, entered by the user or filled when the
	 *   quote is sent by email from Dolibarr), or the validation date if unknown;
	 * - the last time the quote was sent by email from Dolibarr (AC_PROPAL_SENTBYMAIL event).
	 * Events older than the validation date (from a previous version of the quote) are naturally
	 * outweighed by the validation date itself.
	 *
	 * @param	int		$datevalid	Validation date
	 * @param	int		$sentdate	Date sent to customer ("sentdate" field), 0 if unknown
	 * @param	int		$lastsent	Last AC_PROPAL_SENTBYMAIL event date, 0 if none
	 * @return	int
	 */
	private function getFollowupStart($datevalid, $sentdate, $lastsent)
	{
		return max(($sentdate ? $sentdate : $datevalid), $lastsent);
	}

	/**
	 * @inheritDoc
	 */
	public function getNextFollowupDate($object)
	{
		$state = $this->getState($object);
		return $this->computeDueDate(
			$state['count'],
			$this->getFollowupStart(
				$this->toTimestamp($object->date_validation),
				$state['sentdate'],
				$this->getLastEventDate($object->id, self::EVENT_PROPAL_SENTBYMAIL)
			),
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

		if (in_array($status, array(Propal::STATUS_SIGNED, Propal::STATUS_NOTSIGNED, Propal::STATUS_BILLED), true)) {
			$reason = 'QAFStopClosed';
			return false;
		}
		if ($status != Propal::STATUS_VALIDATED) {
			$reason = 'QAFStopNotValidated';
			return false;
		}
		if (!empty($object->fin_validite) && $this->toTimestamp($object->fin_validite) < dol_get_first_hour(dol_now())) {
			$reason = 'QAFStopExpired';
			return false;
		}

		$state = $this->getState($object);
		if ($state['donotfollowup']) {
			$reason = 'QAFStopDoNotFollowup';
			return false;
		}
		if ($this->isThirdpartyOptedOut($object->socid)) {
			$reason = 'QAFStopThirdpartyOptOut';
			return false;
		}
		if ($state['count'] >= $this->getMaxFollowups()) {
			$reason = 'QAFStopMaxReached';
			return false;
		}
		$startdate = $this->getStartDate();
		if ($startdate && $this->toTimestamp($object->date_validation) < $startdate) {
			$reason = 'QAFStopBeforeStartDate';
			return false;
		}

		return true;
	}

	/**
	 * Quotes that can be followed up automatically, with their due date.
	 *
	 * Fixed conditions are filtered in SQL (status, validity, start date, "do not follow up", maximum);
	 * the due date depends on the delays list and on several dates, so it is computed in PHP with
	 * computeDueDate(), the same function the quote card uses.
	 *
	 * @param	int		$socid		Only the quotes of this third party, 0 for all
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

		$sql = "SELECT p.rowid, p.fk_soc, p.date_valid, ef.".$this->field('sentdate')." as followup_sentdate,";
		$sql .= " ef.".$this->field('count')." as followup_count, ef.".$this->field('lastdate')." as followup_lastdate,";
		$sql .= " ".$this->sqlLastEventDate(self::EVENT_PROPAL_SENTBYMAIL, 'p.rowid')." as last_sent,";
		$sql .= " ".$this->sqlLastEventDate(self::EVENT_FAILED, 'p.rowid')." as last_failed";
		$sql .= " FROM ".$this->db->prefix()."propal as p";
		$sql .= " LEFT JOIN ".$this->db->prefix()."propal_extrafields as ef ON ef.fk_object = p.rowid";
		$sql .= " WHERE p.entity = ".((int) $conf->entity);
		if ($socid > 0) {
			$sql .= " AND p.fk_soc = ".((int) $socid);
		}
		$sql .= " AND p.fk_statut = ".((int) Propal::STATUS_VALIDATED);
		$sql .= " AND (p.fin_validite IS NULL OR p.fin_validite >= '".$this->db->idate(dol_get_first_hour(dol_now()))."')";
		if ($startdate) {
			$sql .= " AND p.date_valid >= '".$this->db->idate($startdate)."'";
		}
		$sql .= " AND COALESCE(ef.".$this->field('donotfollowup').", 0) = 0";
		$sql .= " AND COALESCE(ef.".$this->field('count').", 0) < ".((int) $max);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}

		$quotes = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$quotes[] = array(
				'id' => (int) $obj->rowid,
				'socid' => (int) $obj->fk_soc,
				'due' => $this->computeDueDate(
					(int) $obj->followup_count,
					$this->getFollowupStart(
						$this->toTimestamp($obj->date_valid),
						$this->toTimestamp($obj->followup_sentdate),
						$this->toTimestamp($obj->last_sent)
					),
					$this->toTimestamp($obj->followup_lastdate),
					$this->toTimestamp($obj->last_failed)
				),
			);
		}
		$this->db->free($resql);

		return $quotes;
	}
}
