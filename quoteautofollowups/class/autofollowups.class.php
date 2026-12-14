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
 * \file        htdocs/quoteautofollowups/class/autofollowups.class.php
 * \ingroup     quoteautofollowups
 * \brief       Business logic shared by quote and invoice follow-ups: configuration, sender, recipients,
 *              email template, sending, history (agenda events + extrafields), next follow-up date and
 *              scheduled job
 */

require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

/**
 * Base class of the follow-ups of one type of object (quotes, invoices).
 *
 * Each subclass is also the target of a scheduled job declared in modQuoteAutoFollowups
 * (runScheduledFollowups()), which is why it exposes the $entity, $error, $errors and $output properties
 * the cron runner uses.
 */
abstract class AutoFollowupsBase
{
	/** Agenda event code for a follow-up that was sent */
	const EVENT_SENT = 'AC_QAF_SENT';

	/** Agenda event code for a follow-up that could not be sent */
	const EVENT_FAILED = 'AC_QAF_FAILED';

	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var int Entity (set by the cron runner)
	 */
	public $entity;

	/**
	 * @var string Error message
	 */
	public $error = '';

	/**
	 * @var string[] Error messages
	 */
	public $errors = array();

	/**
	 * @var string Output of the scheduled job, shown as its "last result" in the scheduled jobs list
	 */
	public $output = '';


	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}


	/*
	 * Description of the followed-up object type, implemented by each subclass
	 */

	/**
	 * Prefix of the setup constants, e.g. 'QUOTEAUTOFOLLOWUPS_'.
	 *
	 * @return	string
	 */
	abstract public function getConstPrefix();

	/**
	 * Element of the followed-up objects ($object->element, also the agenda event elementtype and the
	 * extrafields elementtype), e.g. 'propal'.
	 *
	 * @return	string
	 */
	abstract public function getElementType();

	/**
	 * Permission sub-key of the module rights for this type ('followup', 'invoicefollowup').
	 *
	 * @return	string
	 */
	abstract public function getRightsKey();

	/**
	 * Prefix of the translation keys specific to this type ('QAF' for quotes, 'QAFInv' for invoices).
	 *
	 * @return	string
	 */
	abstract public function getLangPrefix();

	/**
	 * Prefix of the follow-up extrafields of this type ('qaf_' for quotes, 'qafinv_' for invoices).
	 * Quotes and invoices use different names so that Dolibarr, which copies the extrafields with the
	 * same name when an invoice is created from a quote, never copies the follow-up state of the quote.
	 *
	 * @return	string
	 */
	abstract public function getFieldPrefix();

	/**
	 * Follow-up extrafields stored on the object, by logical name (without prefix, e.g. 'count'), with
	 * their storage type.
	 *
	 * @return	array<string,string>
	 */
	abstract public function getFieldTypes();

	/**
	 * Logical names of the extrafields that only users with the module 'write' permission may change.
	 *
	 * @return	string[]
	 */
	abstract protected function getEditableFieldNames();

	/**
	 * Name of a follow-up extrafield (column of the extrafields table, without 'options_').
	 *
	 * @param	string	$name	Logical name, e.g. 'count'
	 * @return	string			e.g. 'qaf_count'
	 */
	public function field($name)
	{
		return $this->getFieldPrefix().$name;
	}

	/**
	 * Extrafields of the object that only users with the module 'write' permission may change.
	 *
	 * @return	string[]	Extrafield names, as posted in the 'attribute' parameter of the card
	 */
	public function getEditableFields()
	{
		return array_map(array($this, 'field'), $this->getEditableFieldNames());
	}

	/**
	 * Load an object with its extrafields.
	 *
	 * @param	int		$id		Object id
	 * @return	CommonObject|null
	 */
	abstract public function fetchObject($id);

	/**
	 * Can a follow-up be sent manually from the card of this object (status check only).
	 *
	 * @param	CommonObject	$object		Object
	 * @return	bool
	 */
	abstract public function canSendManually($object);

	/**
	 * Check the conditions that permanently or durably stop automatic follow-ups of an object (everything
	 * except the due date and the on/off switch).
	 *
	 * @param	CommonObject	$object		Object
	 * @param	string			$reason		Translation key of the reason why it cannot be followed up
	 * @return	bool
	 */
	abstract public function canBeFollowedUp($object, &$reason = '');

	/**
	 * Next automatic follow-up date of an object.
	 *
	 * @param	CommonObject	$object		Object
	 * @return	int							Timestamp, 0 if it cannot be computed
	 */
	abstract public function getNextFollowupDate($object);

	/**
	 * Objects of the current entity that can be followed up automatically, with their due date. Same rules
	 * as canBeFollowedUp() and getNextFollowupDate(), filtered in SQL, except the third party opt-out
	 * (see fetchFollowedCandidates()).
	 *
	 * @param	int		$socid		Only the objects of this third party, 0 for all
	 * @return	array<int,array{id:int,socid:int,due:int}>|int	List, or -1 on SQL error
	 */
	abstract protected function fetchCandidates($socid = 0);

	/**
	 * Third party extrafield (checkbox) turning off the automatic follow-ups of all its objects of this type.
	 *
	 * @return	string
	 */
	abstract public function getThirdpartyOptOutField();

	/**
	 * Code of the external contact role receiving the follow-ups ('CUSTOMER', 'BILLING').
	 *
	 * @return	string
	 */
	abstract public function getRecipientContactCode();

	/**
	 * Code of the internal contact role of the sales representative following up the object.
	 *
	 * @return	string
	 */
	abstract public function getSalesRepContactCode();

	/**
	 * Email template type (c_email_templates.type_template), e.g. 'propal_send'.
	 *
	 * @return	string
	 */
	abstract public function getTemplateType();

	/**
	 * Document directory of the objects, for an entity.
	 *
	 * @param	int		$entity		Entity
	 * @return	string
	 */
	abstract protected function getPdfDir($entity);

	/**
	 * Default PDF model of the objects.
	 *
	 * @return	string
	 */
	abstract protected function getDefaultPdfModel();

	/**
	 * Prefix of the email tracking id ('pro', 'inv').
	 *
	 * @return	string
	 */
	abstract protected function getTrackIdPrefix();

	/**
	 * Language files to load to write an email.
	 *
	 * @return	string[]
	 */
	abstract protected function getLangFiles();

	/**
	 * Substitution variables specific to this type, added to the standard ones.
	 *
	 * @param	CommonObject	$object			Object
	 * @param	Translate		$outputlangs	Language of the email
	 * @return	array<string,string>
	 */
	protected function getExtraSubstitutions($object, $outputlangs)
	{
		return array();
	}

	/**
	 * Translation key specific to this type.
	 *
	 * @param	string	$suffix		Key without its prefix, e.g. 'EventSentLabel'
	 * @return	string
	 */
	public function langKey($suffix)
	{
		return $this->getLangPrefix().$suffix;
	}


	/*
	 * Configuration
	 */

	/**
	 * Name of a setup constant of this type.
	 *
	 * @param	string	$name	Name without prefix, e.g. 'ENABLED'
	 * @return	string
	 */
	public function constName($name)
	{
		return $this->getConstPrefix().$name;
	}

	/**
	 * Is the automatic sending (scheduled job) enabled in the module setup.
	 *
	 * @return	bool
	 */
	public function isAutoEnabled()
	{
		return getDolGlobalInt($this->constName('ENABLED')) == 1;
	}

	/**
	 * Default delays (in days) between follow-ups.
	 *
	 * @return	string
	 */
	public function getDefaultDelays()
	{
		return '7,15,30';
	}

	/**
	 * Maximum number of automatic follow-ups per object.
	 *
	 * @return	int
	 */
	public function getMaxFollowups()
	{
		return max(0, getDolGlobalInt($this->constName('MAX'), 3));
	}

	/**
	 * Maximum number of sending attempts per run of the scheduled job.
	 *
	 * @return	int
	 */
	public function getBatchSize()
	{
		return max(1, getDolGlobalInt($this->constName('BATCH_SIZE'), 10));
	}

	/**
	 * Check the format of a delays setting: a comma separated list of strictly positive numbers of days.
	 *
	 * @param	string	$value	Value to check, e.g. "7,15,30"
	 * @return	bool
	 */
	public static function isValidDelays($value)
	{
		if (!preg_match('/^\s*\d+\s*(,\s*\d+\s*)*$/', (string) $value)) {
			return false;
		}
		foreach (explode(',', $value) as $delay) {
			if ((int) trim($delay) <= 0) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Delays (in days) between follow-ups: first entry = delay before the 1st follow-up, second = delay
	 * between the 1st and 2nd, etc. The last one is reused when the maximum exceeds the list length.
	 *
	 * @return	int[]
	 */
	public function getDelays()
	{
		$value = getDolGlobalString($this->constName('DELAYS'), $this->getDefaultDelays());
		if (!self::isValidDelays($value)) {
			dol_syslog(__METHOD__.' invalid '.$this->constName('DELAYS').' value "'.$value.'", falling back to 7 days', LOG_WARNING);
			return array(7);
		}
		return array_map('intval', array_map('trim', explode(',', $value)));
	}

	/**
	 * Delay in days before the next follow-up, given the number of follow-ups already sent.
	 *
	 * @param	int		$count	Number of follow-ups already sent
	 * @return	int
	 */
	public function getDelayForFollowup($count)
	{
		$delays = $this->getDelays();
		return $delays[min(max(0, (int) $count), count($delays) - 1)];
	}

	/**
	 * Start date of automatic follow-ups (0 = no restriction). Stored as YYYY-MM-DD by the setup page.
	 * What it is compared to depends on the type (validation date of quotes, due date of invoices).
	 *
	 * @return	int		Timestamp (start of day, server time zone) or 0
	 */
	public function getStartDate()
	{
		$value = getDolGlobalString($this->constName('START_DATE'));
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $reg)) {
			return (int) dol_mktime(0, 0, 0, (int) $reg[2], (int) $reg[3], (int) $reg[1], 'tzserver');
		}
		return 0;
	}

	/**
	 * Is the scheduled job allowed to send now: within the configured hours (server time zone) and,
	 * if configured, on a working day (Monday to Friday).
	 *
	 * @param	int|null	$now	Timestamp to test (default: now)
	 * @return	bool
	 */
	public function isInSendingWindow($now = null)
	{
		$now = ($now === null ? dol_now() : $now);
		$tmp = dol_getdate($now, true);
		$hour = (int) $tmp['hours'];
		$weekday = (int) $tmp['wday']; // 0 = Sunday, 6 = Saturday

		if (getDolGlobalInt($this->constName('WORKDAYS_ONLY'), 1) && ($weekday == 0 || $weekday == 6)) {
			return false;
		}

		$start = min(23, max(0, getDolGlobalInt($this->constName('HOUR_START'), 9)));
		$end = min(24, max(0, getDolGlobalInt($this->constName('HOUR_END'), 18)));
		if ($start == $end) {
			return true;
		}
		if ($start < $end) {
			return $hour >= $start && $hour < $end;
		}
		// Window spanning midnight, e.g. 20 -> 6
		return $hour >= $start || $hour < $end;
	}


	/*
	 * Follow-up state of an object
	 */

	/**
	 * Convert a date value read from the database or from array_options into a timestamp.
	 *
	 * @param	mixed	$value	Timestamp, SQL date string, '' or null
	 * @return	int				Timestamp, or 0 if empty
	 */
	protected function toTimestamp($value)
	{
		if (empty($value)) {
			return 0;
		}
		if (is_numeric($value)) {
			return (int) $value;
		}
		return (int) $this->db->jdate($value);
	}

	/**
	 * Date of the most recent agenda event with the given code linked to an object of this type.
	 *
	 * @param	int		$id		Object id
	 * @param	string	$code	Event code
	 * @return	int				Timestamp, or 0 if none
	 */
	protected function getLastEventDate($id, $code)
	{
		$sql = "SELECT MAX(a.datep) as lastdate FROM ".$this->db->prefix()."actioncomm as a";
		$sql .= " WHERE a.fk_element = ".((int) $id)." AND a.elementtype = '".$this->db->escape($this->getElementType())."'";
		$sql .= " AND a.code = '".$this->db->escape($code)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return 0;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		return $obj ? $this->toTimestamp($obj->lastdate) : 0;
	}

	/**
	 * SQL subquery returning the date of the most recent agenda event with the given code linked to the
	 * object of the main query.
	 *
	 * @param	string	$code		Event code
	 * @param	string	$idfield	Id column of the main query, e.g. 'p.rowid'
	 * @return	string
	 */
	protected function sqlLastEventDate($code, $idfield)
	{
		$sql = "(SELECT MAX(a.datep) FROM ".$this->db->prefix()."actioncomm as a";
		$sql .= " WHERE a.fk_element = ".$idfield." AND a.elementtype = '".$this->db->escape($this->getElementType())."'";
		$sql .= " AND a.code = '".$this->db->escape($code)."')";
		return $sql;
	}

	/**
	 * Compute when the next follow-up is due, from the date the follow-ups start from (the type decides
	 * it) and the follow-up history.
	 *
	 * Reference date = the most recent of:
	 * - the start of the follow-ups;
	 * - the last follow-up sent ("lastdate" field);
	 * - the last failed follow-up (AC_QAF_FAILED event), so a failure is retried after the next delay
	 *   instead of at every run of the hourly job.
	 *
	 * @param	int		$count		Number of follow-ups already sent
	 * @param	int		$start		Start of the follow-ups
	 * @param	int		$lastdate	Last follow-up date ("lastdate" field), 0 if none
	 * @param	int		$lastfailed	Last AC_QAF_FAILED event date, 0 if none
	 * @return	int					Due date timestamp, 0 if it cannot be computed
	 */
	public function computeDueDate($count, $start, $lastdate, $lastfailed)
	{
		$reference = max($start, $lastdate, $lastfailed);
		if (empty($reference)) {
			return 0;
		}
		return $reference + $this->getDelayForFollowup($count) * 24 * 3600;
	}

	/**
	 * Follow-up state of an object, from its extrafields (the object must have been fetched with its
	 * extrafields, which fetch() does by default).
	 *
	 * @param	CommonObject	$object		Object
	 * @return	array{donotfollowup:int,count:int,sentdate:int,lastdate:int,lasterror:string,nextdate:int}
	 */
	public function getState($object)
	{
		$options = is_array($object->array_options) ? $object->array_options : array();
		return array(
			'donotfollowup' => (int) ($options['options_'.$this->field('donotfollowup')] ?? 0),
			'count' => (int) ($options['options_'.$this->field('count')] ?? 0),
			'sentdate' => $this->toTimestamp($options['options_'.$this->field('sentdate')] ?? 0),
			'lastdate' => $this->toTimestamp($options['options_'.$this->field('lastdate')] ?? 0),
			'lasterror' => (string) ($options['options_'.$this->field('lasterror')] ?? ''),
			'nextdate' => $this->toTimestamp($options['options_'.$this->field('nextdate')] ?? 0),
		);
	}


	/*
	 * Next follow-up date ("nextdate" extrafield)
	 */

	/**
	 * Date to store in the "Next follow-up" extrafield of an object: the due date of its next automatic
	 * follow-up, or 0 if it is not followed up automatically.
	 *
	 * @param	CommonObject	$object		Object
	 * @return	int
	 */
	public function computeNextDateField($object)
	{
		if (!$this->isAutoEnabled()) {
			return 0;
		}
		$reason = '';
		if (!$this->canBeFollowedUp($object, $reason)) {
			return 0;
		}
		return $this->getNextFollowupDate($object);
	}

	/**
	 * Update the "Next follow-up" extrafield of an object.
	 *
	 * @param	CommonObject	$object		Object (fetched, with its extrafields)
	 * @return	int							1 if OK, -1 if KO
	 */
	public function refreshNextDate($object)
	{
		$next = $this->computeNextDateField($object);
		return $this->saveFields($object, array('nextdate' => ($next ? $next : null)));
	}

	/**
	 * Reload an object and update its "Next follow-up" extrafield. Used by triggers, which may receive an
	 * object that is not fully loaded or not yet up to date.
	 *
	 * @param	int		$id		Object id
	 * @return	int|null		New value (timestamp, 0 if empty), null if KO
	 */
	public function refreshNextDateById($id)
	{
		$object = $this->fetchObject($id);
		if (!$object) {
			$this->error = 'Failed to load '.$this->getElementType().' id '.((int) $id);
			return null;
		}
		if ($this->refreshNextDate($object) < 0) {
			return null;
		}
		return $this->getState($object)['nextdate'];
	}

	/**
	 * Update the "Next follow-up" extrafield of all objects of the current entity: set it on the objects
	 * followed up automatically, empty it on the others. Keeps it right when things change with time
	 * (validity or due date passed, payments...) or in the setup.
	 *
	 * @param	int		$socid		Only the objects of this third party (e.g. its opt-out changed), 0 for all
	 * @return	int					Number of objects updated, <0 if KO
	 */
	public function refreshAllNextDates($socid = 0)
	{
		global $conf;

		$candidates = array();
		if ($this->isAutoEnabled()) {
			$candidates = $this->fetchFollowedCandidates($socid);
			if (!is_array($candidates)) {
				return -1;
			}
		}

		// Dates currently stored. Read here rather than in fetchCandidates(), so that sending keeps working
		// on an install updated without reactivating the module, where the column does not exist yet.
		$table = $this->db->prefix().$this->getElementType();
		$column = $this->field('nextdate');
		$sql = "SELECT ef.fk_object, ef.".$column." as nextdate FROM ".$table."_extrafields as ef";
		$sql .= " INNER JOIN ".$table." as t ON t.rowid = ef.fk_object";
		$sql .= " WHERE ef.".$column." IS NOT NULL AND t.entity = ".((int) $conf->entity);
		if ($socid > 0) {
			$sql .= " AND t.fk_soc = ".((int) $socid);
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		$stored = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$stored[(int) $obj->fk_object] = $this->toTimestamp($obj->nextdate);
		}
		$this->db->free($resql);

		$nbupdated = 0;
		foreach ($candidates as $candidate) {
			$id = (int) $candidate['id'];
			$due = (int) $candidate['due'];
			$current = ($stored[$id] ?? 0);
			unset($stored[$id]);
			if ($this->sameDay($due, $current)) {
				continue;
			}
			if ($this->saveFieldsById($id, array('nextdate' => ($due ? $due : null))) < 0) {
				return -1;
			}
			$nbupdated++;
		}

		// What is left is no longer followed up
		$toclear = array_keys($stored);

		foreach (array_chunk($toclear, 500) as $chunk) {
			$sql = "UPDATE ".$table."_extrafields SET ".$column." = NULL WHERE fk_object IN (".$this->db->sanitize(implode(',', $chunk)).")";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
				return -1;
			}
			$nbupdated += count($chunk);
		}

		return $nbupdated;
	}

	/**
	 * fetchCandidates() without the objects of the third parties that opted out of automatic follow-ups.
	 *
	 * @param	int		$socid		Only the objects of this third party, 0 for all
	 * @return	array<int,array{id:int,socid:int,due:int}>|int	List, or -1 on SQL error
	 */
	protected function fetchFollowedCandidates($socid = 0)
	{
		$candidates = $this->fetchCandidates($socid);
		if (!is_array($candidates)) {
			return $candidates;
		}
		$optedout = $this->getOptedOutThirdparties();
		if (empty($optedout)) {
			return $candidates;
		}
		return array_values(array_filter($candidates, function ($candidate) use ($optedout) {
			return !isset($optedout[(int) $candidate['socid']]);
		}));
	}

	/**
	 * Third parties whose checkbox getThirdpartyOptOutField() is checked.
	 *
	 * Read on its own rather than joined in fetchCandidates(), so that follow-ups keep working on an install
	 * updated without reactivating the module, where the column does not exist yet (nobody can have checked
	 * it then): on error, no third party is excluded.
	 *
	 * @return	array<int,bool>		Third party id => true
	 */
	public function getOptedOutThirdparties()
	{
		$sql = "SELECT fk_object FROM ".$this->db->prefix()."societe_extrafields";
		$sql .= " WHERE ".$this->getThirdpartyOptOutField()." = 1";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return array();
		}
		$optedout = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$optedout[(int) $obj->fk_object] = true;
		}
		$this->db->free($resql);
		return $optedout;
	}

	/**
	 * Has a third party opted out of the automatic follow-ups of this type (getThirdpartyOptOutField()).
	 *
	 * @param	int		$socid		Third party id
	 * @return	bool				False on error (see getOptedOutThirdparties())
	 */
	public function isThirdpartyOptedOut($socid)
	{
		if (empty($socid)) {
			return false;
		}
		$sql = "SELECT ".$this->getThirdpartyOptOutField()." as optout FROM ".$this->db->prefix()."societe_extrafields";
		$sql .= " WHERE fk_object = ".((int) $socid);
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return false;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		return ($obj && !empty($obj->optout));
	}

	/**
	 * Are two timestamps on the same day (server time zone), as stored in a date extrafield.
	 *
	 * @param	int		$a	Timestamp or 0
	 * @param	int		$b	Timestamp or 0
	 * @return	bool
	 */
	private function sameDay($a, $b)
	{
		if (empty($a) || empty($b)) {
			return empty($a) && empty($b);
		}
		return dol_print_date($a, '%Y-%m-%d', 'tzserver') == dol_print_date($b, '%Y-%m-%d', 'tzserver');
	}


	/*
	 * Recipients, sender and attachment
	 */

	/**
	 * Recipients of a follow-up: active external contacts of the object with the configured role and a
	 * valid email.
	 *
	 * @param	CommonObject	$object		Object
	 * @return	array{nbcontacts:int,emails:string[],contactids:int[]}
	 */
	public function getRecipients($object)
	{
		$result = array('nbcontacts' => 0, 'emails' => array(), 'contactids' => array());

		$contacts = $object->liste_contact(-1, 'external', 0, $this->getRecipientContactCode());
		if (!is_array($contacts)) {
			return $result;
		}

		foreach ($contacts as $contact) {
			if (isset($contact['statuscontact']) && (int) $contact['statuscontact'] === 0) {
				continue; // Contact disabled
			}
			$result['nbcontacts']++;
			$email = trim((string) $contact['email']);
			if ($email !== '' && isValidEmail($email) && !in_array($email, $result['emails'])) {
				$result['emails'][] = $email;
				$result['contactids'][] = (int) $contact['id'];
			}
		}

		return $result;
	}

	/**
	 * Internal "Sales representative following-up" of an object (role getSalesRepContactCode()).
	 *
	 * @param	CommonObject	$object		Object
	 * @return	User|null
	 */
	public function getSalesRep($object)
	{
		$userids = $object->getIdContact('internal', $this->getSalesRepContactCode());
		if (empty($userids)) {
			return null;
		}
		$salesrep = new User($this->db);
		if ($salesrep->fetch((int) reset($userids)) <= 0) {
			return null;
		}
		return $salesrep;
	}

	/**
	 * Sender choices offered in the module setup, with the email each one currently resolves to.
	 *
	 * @return	array<string,string>	Setting value => label
	 */
	public function getSenderOptions()
	{
		global $langs;

		$options = array();
		$companyemail = getDolGlobalString('MAIN_INFO_SOCIETE_MAIL');
		$options['company'] = $langs->trans('QAFSenderCompany').' ('.($companyemail ? $companyemail : $langs->trans('NotDefined')).')';
		$robotemail = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
		$options['robot'] = $langs->trans('QAFSenderRobot').' ('.($robotemail ? $robotemail : $langs->trans('NotDefined')).')';
		$options['salesrep'] = $langs->trans($this->langKey('SenderSalesRep'));

		$sql = "SELECT rowid, label, email FROM ".$this->db->prefix()."c_email_senderprofile";
		$sql .= " WHERE active = 1 AND (private = 0 OR private IS NULL) AND entity IN (".getEntity('c_email_senderprofile').")";
		$sql .= " ORDER BY position ASC, label ASC";
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$options['senderprofile_'.$obj->rowid] = $langs->trans('QAFSenderProfile').' '.$obj->label.' ('.$obj->email.')';
			}
			$this->db->free($resql);
		}

		return $options;
	}

	/**
	 * Active public sender profile (Setup > Emails > Sender profiles), as offered by getSenderOptions().
	 *
	 * @param	int		$id		Sender profile id
	 * @return	array{email:string,name:string,signature:string}|null	Null if not found, disabled or private
	 */
	public function getSenderProfile($id)
	{
		$sql = "SELECT label, email, signature FROM ".$this->db->prefix()."c_email_senderprofile";
		$sql .= " WHERE rowid = ".((int) $id)." AND active = 1 AND (private = 0 OR private IS NULL)";
		$sql .= " AND entity IN (".getEntity('c_email_senderprofile').")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			return null;
		}
		return array('email' => (string) $obj->email, 'name' => (string) $obj->label, 'signature' => (string) $obj->signature);
	}

	/**
	 * Resolve the configured sender of follow-up emails for an object. Same sources as the sender
	 * selector of Dolibarr's email form (core/actions_sendmails.inc.php).
	 *
	 * @param	CommonObject	$object		Object
	 * @return	array{email:string,name:string,signature:string}|null	Null if no valid email found
	 */
	public function getSender($object)
	{
		global $langs;

		$mode = getDolGlobalString($this->constName('SENDER'), 'company');
		$sender = null;

		if ($mode == 'salesrep') {
			$salesrep = $this->getSalesRep($object);
			if ($salesrep && isValidEmail($salesrep->email)) {
				$sender = array('email' => $salesrep->email, 'name' => $salesrep->getFullName($langs), 'signature' => (string) $salesrep->signature);
			} else {
				$mode = 'robot'; // No sales representative with an email: fall back on the default sender
			}
		} elseif (preg_match('/^senderprofile_(\d+)$/', $mode, $reg)) {
			$sender = $this->getSenderProfile((int) $reg[1]);
		}

		if ($mode == 'company') {
			$sender = array('email' => getDolGlobalString('MAIN_INFO_SOCIETE_MAIL'), 'name' => getDolGlobalString('MAIN_INFO_SOCIETE_NOM'), 'signature' => '');
		} elseif ($mode == 'robot') {
			$sender = array('email' => getDolGlobalString('MAIN_MAIL_EMAIL_FROM'), 'name' => getDolGlobalString('MAIN_MAIL_EMAIL_FROM_NAME', getDolGlobalString('MAIN_INFO_SOCIETE_NOM')), 'signature' => '');
		}

		if (empty($sender) || !isValidEmail($sender['email'])) {
			return null;
		}
		return $sender;
	}

	/**
	 * Blind carbon copy of follow-up emails, as configured in the module setup.
	 *
	 * @param	CommonObject	$object		Object
	 * @return	string						Email, or '' for none
	 */
	public function getBcc($object)
	{
		$mode = getDolGlobalString($this->constName('BCC_MODE'), 'none');
		if ($mode == 'salesrep') {
			$salesrep = $this->getSalesRep($object);
			return ($salesrep && isValidEmail($salesrep->email)) ? $salesrep->email : '';
		}
		if ($mode == 'fixed') {
			$email = getDolGlobalString($this->constName('BCC_EMAIL'));
			return isValidEmail($email) ? $email : '';
		}
		return '';
	}

	/**
	 * PDF of the object to attach. Uses the main document already generated (<ref>/<ref>.pdf) and
	 * generates it with the object's model if it does not exist yet.
	 *
	 * @param	CommonObject	$object			Object
	 * @param	Translate		$outputlangs	Language to generate the document in
	 * @return	string							Full path of the PDF, or '' if not available
	 */
	public function getPdfFile($object, $outputlangs)
	{
		global $conf;

		$entity = (!empty($object->entity) ? $object->entity : $conf->entity);
		$ref = dol_sanitizeFileName($object->ref);
		$file = $this->getPdfDir($entity).'/'.$ref.'/'.$ref.'.pdf';

		if (!dol_is_file($file)) {
			$model = (!empty($object->model_pdf) ? $object->model_pdf : $this->getDefaultPdfModel());
			if ($model) {
				$result = $object->generateDocument($model, $outputlangs);
				if ($result <= 0) {
					dol_syslog(__METHOD__.' failed to generate document of '.$object->ref.': '.$object->error, LOG_WARNING);
				}
			}
		}

		return dol_is_file($file) ? $file : '';
	}


	/*
	 * Sending
	 */

	/**
	 * Language to write the email in, when multi-language support is enabled: the default language of the
	 * contact, else of the third party, else the language of the contact's country, else of the third
	 * party's country. A single email goes to all follow-up contacts, so the first one decides.
	 *
	 * @param	CommonObject	$object		Object (thirdparty must be loaded)
	 * @param	Contact|null	$contact	First follow-up contact of the object
	 * @return	Translate
	 */
	private function getOutputLangs($object, $contact = null)
	{
		global $conf, $langs;

		$newlang = '';
		if (getDolGlobalInt('MAIN_MULTILANGS')) {
			$thirdparty = (is_object($object->thirdparty) ? $object->thirdparty : null);
			if (is_object($contact) && !empty($contact->default_lang)) {
				$newlang = $contact->default_lang;
			} elseif ($thirdparty && !empty($thirdparty->default_lang)) {
				$newlang = $thirdparty->default_lang;
			} elseif (is_object($contact) && !empty($contact->country_code)) {
				$newlang = (string) getLanguageCodeFromCountryCode($contact->country_code);
			}
			if (empty($newlang) && $thirdparty && !empty($thirdparty->country_code)) {
				$newlang = (string) getLanguageCodeFromCountryCode($thirdparty->country_code);
			}
		}
		if (empty($newlang)) {
			return $langs;
		}

		$outputlangs = new Translate('', $conf);
		$outputlangs->setDefaultLang($newlang);
		$outputlangs->loadLangs(array_merge(array('main', 'companies', 'quoteautofollowups@quoteautofollowups'), $this->getLangFiles()));
		return $outputlangs;
	}

	/**
	 * SQL filter of the email templates usable for follow-ups: active public templates of this type.
	 * Private templates are excluded because the scheduled job runs as another user than the one who
	 * selected the template, and would not see it.
	 *
	 * @return	string
	 */
	private function getTemplateSqlFilter()
	{
		$sql = " WHERE type_template IN ('".$this->db->escape($this->getTemplateType())."', 'all')";
		$sql .= " AND active = 1 AND private = 0";
		$sql .= " AND entity IN (".getEntity('c_email_templates').")";
		return $sql;
	}

	/**
	 * Email templates offered in the module setup, one per label: language variants of a template share
	 * its label, and the variant matching the customer's language is chosen when sending.
	 *
	 * @return	array<int,string>	Template id => label
	 */
	public function getTemplateOptions()
	{
		global $langs;

		$selectedid = getDolGlobalInt($this->constName('EMAIL_TEMPLATE'));

		$sql = "SELECT rowid, label, module FROM ".$this->db->prefix()."c_email_templates";
		$sql .= $this->getTemplateSqlFilter();
		$sql .= " ORDER BY position ASC, label ASC, rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return array();
		}

		$idbylabel = array();
		$nbbylabel = array();
		while ($obj = $this->db->fetch_object($resql)) {
			if (!empty($obj->module) && !isModEnabled($obj->module)) {
				continue;
			}
			// Keep the configured variant if it is one of them, so the select shows the current value
			if (!isset($idbylabel[$obj->label]) || (int) $obj->rowid == $selectedid) {
				$idbylabel[$obj->label] = (int) $obj->rowid;
			}
			$nbbylabel[$obj->label] = ($nbbylabel[$obj->label] ?? 0) + 1;
		}
		$this->db->free($resql);

		$options = array();
		foreach ($idbylabel as $label => $id) {
			$options[$id] = $langs->trans(preg_replace('/\(|\)/', '', $label));
			if ($nbbylabel[$label] > 1) {
				$options[$id] .= ' ('.$langs->trans('SeveralLangugeVariatFound').')';
			}
		}
		return $options;
	}

	/**
	 * Load the configured email template, in the customer's language when a variant with the same label
	 * exists for it (templates are grouped by label in Setup > Emails > Email templates).
	 *
	 * Variant priority: customer language (e.g. es_MX), then its main language (es_ES), then the variant
	 * without language, then the configured template itself. Dolibarr's own lookup sorts on position
	 * before language, which could pick the variant without language over the customer's one.
	 *
	 * @param	Translate	$outputlangs	Customer language
	 * @return	object{topic:string,content:string}|null	Null if the configured template is missing, disabled or private
	 */
	private function getEmailTemplate($outputlangs)
	{
		global $conf;

		$templateid = getDolGlobalInt($this->constName('EMAIL_TEMPLATE'));
		if ($templateid <= 0) {
			return null;
		}

		$lang = (is_object($outputlangs) ? (string) $outputlangs->defaultlang : '');
		$mainlang = '';
		if ($lang !== '') {
			// Let Dolibarr expand the short code, which is not always xx_XX (en => en_US, el => el_GR, ...)
			$tmplangs = new Translate('', $conf);
			$tmplangs->setDefaultLang(substr($lang, 0, strpos($lang.'_', '_')));
			$mainlang = (string) $tmplangs->defaultlang;
		}

		$sql = "SELECT t.rowid, t.lang, t.topic, t.content FROM ".$this->db->prefix()."c_email_templates as t";
		$sql .= $this->getTemplateSqlFilter();
		$sql .= " AND label = (SELECT t2.label FROM ".$this->db->prefix()."c_email_templates as t2 WHERE t2.rowid = ".((int) $templateid).")";
		$sql .= " ORDER BY position ASC, rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}

		$template = null;
		$bestscore = -1;
		$found = false;
		while ($obj = $this->db->fetch_object($resql)) {
			if ((int) $obj->rowid == $templateid) {
				$found = true;
			}
			if ($lang !== '' && $obj->lang == $lang) {
				$score = 3;
			} elseif ($mainlang !== '' && $obj->lang == $mainlang) {
				$score = 2;
			} elseif (empty($obj->lang)) {
				$score = 1;
			} elseif ((int) $obj->rowid == $templateid) {
				$score = 0;
			} else {
				continue; // Variant in another language
			}
			if ($score > $bestscore) {
				$bestscore = $score;
				$template = $obj;
			}
		}
		$this->db->free($resql);

		// The configured template itself must still be usable (active and public)
		return $found ? $template : null;
	}

	/**
	 * Send a follow-up email for an object, with its PDF attached, to its follow-up contacts, and record
	 * the result: extrafields (counter, last date, last error, next date) and an agenda event linked to
	 * the object.
	 *
	 * Used by both the scheduled job and the manual "Follow up by email" button. It does not check the
	 * eligibility rules (see canBeFollowedUp()): the caller decides.
	 *
	 * @param	CommonObject	$object		Object (fetched, with its extrafields)
	 * @param	User			$user		User sending (event author)
	 * @param	int				$manual		1 if triggered manually from the card
	 * @return	int							>0 if sent, <0 if failed ($this->error contains the reason)
	 */
	public function sendFollowup($object, User $user, $manual = 0)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

		$langs->loadLangs(array_merge(array('main', 'mails', 'quoteautofollowups@quoteautofollowups'), $this->getLangFiles()));
		$this->error = '';
		$this->errors = array();

		if (!is_object($object->thirdparty)) {
			$object->fetch_thirdparty();
		}

		$recipients = $this->getRecipients($object);
		if (empty($recipients['nbcontacts'])) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv($this->langKey('ErrorNoFollowupContact')), $manual);
		}
		if (empty($recipients['emails'])) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv($this->langKey('ErrorNoValidEmail')), $manual);
		}

		// First recipient: decides the language and fills __CONTACTCIVNAME__, same as the core email form does
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$contact = new Contact($this->db);
		if ($contact->fetch($recipients['contactids'][0]) <= 0) {
			$contact = null;
		}
		$outputlangs = $this->getOutputLangs($object, $contact);

		$sender = $this->getSender($object);
		if (empty($sender)) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv('QAFErrorNoSender'), $manual);
		}

		$template = $this->getEmailTemplate($outputlangs);
		if (empty($template)) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv('QAFErrorNoTemplate'), $manual);
		}

		$file = $this->getPdfFile($object, $outputlangs);
		if (empty($file)) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv($this->langKey('ErrorNoPdf')), $manual);
		}

		$state = $this->getState($object);

		$contactcivname = ($contact ? $contact->getFullName($outputlangs, 1) : '');

		$substitutionarray = getCommonSubstitutionArray($outputlangs, 0, null, $object);
		$substitutionarray['__CONTACTCIVNAME__'] = $contactcivname;
		$substitutionarray['__SENDEREMAIL_SIGNATURE__'] = $sender['signature'];
		$substitutionarray['__QAF_FOLLOWUP_NUMBER__'] = $state['count'] + 1;
		foreach ($this->getExtraSubstitutions($object, $outputlangs) as $key => $value) {
			$substitutionarray[$key] = $value;
		}
		complete_substitutions_array($substitutionarray, $outputlangs, $object);

		$subject = make_substitutions($template->topic, $substitutionarray, $outputlangs);
		$message = make_substitutions($template->content, $substitutionarray, $outputlangs);
		$ishtml = dol_textishtml($message) ? 1 : 0;

		$from = dol_string_nospecial($sender['name'], ' ', array(",")).' <'.$sender['email'].'>';
		$to = implode(', ', $recipients['emails']);
		$bcc = $this->getBcc($object);

		$mailfile = new CMailFile(
			$subject,
			$to,
			$from,
			$message,
			array($file),
			array(dol_mimetype($file)),
			array(basename($file)),
			'',
			$bcc,
			0,
			$ishtml,
			'',
			'',
			$this->getTrackIdPrefix().$object->id,
			'',
			'standard'
		);
		if (!empty($mailfile->error)) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv('QAFErrorSendFailed', $mailfile->error), $manual);
		}
		if (!$mailfile->sendfile()) {
			return $this->recordFailure($object, $user, $langs->transnoentitiesnoconv('QAFErrorSendFailed', $mailfile->error), $manual);
		}

		$number = $state['count'] + 1;
		$result = $this->saveFields($object, array(
			'count' => $number,
			'lastdate' => dol_now(),
			'lasterror' => null,
		));
		if ($result < 0) {
			dol_syslog(__METHOD__.' follow-up sent for '.$object->ref.' but counters not saved: '.$this->error, LOG_ERR);
		}

		$label = $langs->transnoentitiesnoconv($this->langKey($manual ? 'EventSentManualLabel' : 'EventSentLabel'), $number, $object->ref);
		$note = $langs->transnoentitiesnoconv('MailFrom').': '.dol_escape_htmltag($from).'<br>';
		$note .= $langs->transnoentitiesnoconv('MailTo').': '.dol_escape_htmltag($to).'<br>';
		if ($bcc) {
			$note .= $langs->transnoentitiesnoconv('MailCCC').': '.dol_escape_htmltag($bcc).'<br>';
		}
		$note .= $langs->transnoentitiesnoconv('MailTopic').': '.dol_escape_htmltag($subject).'<br>';
		$note .= $langs->transnoentitiesnoconv('AttachedFiles').': '.dol_escape_htmltag(basename($file)).'<br><br>';
		$note .= ($ishtml ? $message : dol_nl2br(dol_escape_htmltag($message)));

		$this->logEvent($object, $user, self::EVENT_SENT, $label, $note, array(
			'from' => $from,
			'to' => $to,
			'bcc' => $bcc,
			'subject' => $subject,
			'msgid' => (string) $mailfile->msgid,
			'contactids' => $recipients['contactids'],
		));

		$this->refreshNextDate($object);

		return 1;
	}

	/**
	 * Record a failed follow-up: last error extrafield + agenda event linked to the object.
	 *
	 * @param	CommonObject	$object		Object
	 * @param	User			$user		User
	 * @param	string			$reason		Reason, already translated
	 * @param	int				$manual		1 if triggered manually
	 * @return	int							-1 (so callers can return it directly)
	 */
	private function recordFailure($object, User $user, $reason, $manual = 0)
	{
		global $langs;

		$this->error = $reason;
		$this->errors = array($reason);

		dol_syslog(get_class($this).' follow-up of '.$object->ref.' failed: '.$reason, LOG_WARNING);

		$lasterror = dol_trunc(dol_print_date(dol_now(), 'dayhour').' - '.$reason, 250, 'right', 'UTF-8', 1);
		$this->saveFields($object, array('lasterror' => $lasterror));

		$label = $langs->transnoentitiesnoconv($this->langKey($manual ? 'EventFailedManualLabel' : 'EventFailedLabel'), $object->ref);
		$this->logEvent($object, $user, self::EVENT_FAILED, $label, dol_escape_htmltag($reason));

		// The failure postpones the next attempt
		$this->refreshNextDate($object);

		$this->error = $reason; // saveFields() may have reset it
		$this->errors = array($reason);

		return -1;
	}

	/**
	 * Write follow-up extrafields directly, without going through updateExtraField(): no trigger, no
	 * permission or "editable" check (the read-only fields are not editable by design), and it works
	 * whether or not the extrafields row of the object already exists.
	 *
	 * @param	CommonObject			$object		Object
	 * @param	array<string,mixed>		$values		Logical field name (e.g. 'count') => value (timestamp for dates, null to empty)
	 * @return	int									1 if OK, -1 if KO
	 */
	public function saveFields($object, $values)
	{
		$result = $this->saveFieldsById($object->id, $values);
		if ($result > 0) {
			$fieldtypes = $this->getFieldTypes();
			foreach ($values as $name => $value) {
				if (isset($fieldtypes[$name])) {
					$object->array_options['options_'.$this->field($name)] = $value;
				}
			}
		}
		return $result;
	}

	/**
	 * Write follow-up extrafields of an object given by its id. See saveFields().
	 *
	 * @param	int						$id			Object id
	 * @param	array<string,mixed>		$values		Logical field name => value (timestamp for dates, null to empty)
	 * @return	int									1 if OK, -1 if KO
	 */
	public function saveFieldsById($id, $values)
	{
		$fieldtypes = $this->getFieldTypes();
		$sqlvalues = array();
		foreach ($values as $name => $value) {
			if (!isset($fieldtypes[$name])) {
				continue;
			}
			$type = $fieldtypes[$name];
			$field = $this->field($name);
			if ($value === null || $value === '') {
				$sqlvalues[$field] = 'NULL';
			} elseif ($type == 'int') {
				$sqlvalues[$field] = (string) ((int) $value);
			} elseif ($type == 'date' || $type == 'datetime') {
				$sqlvalues[$field] = "'".$this->db->idate($value)."'";
			} else {
				$sqlvalues[$field] = "'".$this->db->escape($value)."'";
			}
		}
		if (empty($sqlvalues)) {
			return 1;
		}

		$table = $this->db->prefix().$this->getElementType().'_extrafields';
		$resql = $this->db->query("SELECT rowid FROM ".$table." WHERE fk_object = ".((int) $id));
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$exists = ($this->db->num_rows($resql) > 0);
		$this->db->free($resql);

		if ($exists) {
			$sets = array();
			foreach ($sqlvalues as $field => $sqlvalue) {
				$sets[] = $field.' = '.$sqlvalue;
			}
			$sql = "UPDATE ".$table." SET ".implode(', ', $sets)." WHERE fk_object = ".((int) $id);
		} else {
			$sql = "INSERT INTO ".$table." (fk_object, ".implode(', ', array_keys($sqlvalues)).")";
			$sql .= " VALUES (".((int) $id).", ".implode(', ', $sqlvalues).")";
		}
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}

		return 1;
	}

	/**
	 * Create an agenda event linked to the object and its thirdparty.
	 *
	 * @param	CommonObject			$object		Object
	 * @param	User					$user		Author
	 * @param	string					$code		Event code (EVENT_SENT or EVENT_FAILED)
	 * @param	string					$label		Label
	 * @param	string					$note		Description (HTML)
	 * @param	array<string,mixed>		$email		Email details: from, to, bcc, subject, msgid, contactids
	 * @return	int								Event id if OK, <0 if KO
	 */
	private function logEvent($object, User $user, $code, $label, $note, $email = array())
	{
		$now = dol_now();

		$actioncomm = new ActionComm($this->db);
		$actioncomm->type_code = 'AC_OTH_AUTO';
		$actioncomm->code = $code;
		$actioncomm->label = dol_trunc($label, 255, 'right', 'UTF-8', 1);
		$actioncomm->note_private = $note;
		$actioncomm->datep = $now;
		$actioncomm->datef = $now;
		$actioncomm->durationp = 0;
		$actioncomm->percentage = -1;
		$actioncomm->socid = $object->socid;
		$actioncomm->fk_project = $object->fk_project;
		$actioncomm->authorid = $user->id;
		$actioncomm->userownerid = $user->id;
		$actioncomm->fk_element = $object->id;
		$actioncomm->elementid = $object->id;
		$actioncomm->elementtype = $this->getElementType();

		if (!empty($email)) {
			$actioncomm->email_from = $email['from'];
			$actioncomm->email_to = $email['to'];
			$actioncomm->email_tobcc = $email['bcc'];
			$actioncomm->email_subject = $email['subject'];
			$actioncomm->email_msgid = $email['msgid'];
			foreach ($email['contactids'] as $contactid) {
				$actioncomm->socpeopleassigned[$contactid] = array('id' => $contactid);
			}
		}

		$result = $actioncomm->create($user);
		if ($result < 0) {
			dol_syslog(__METHOD__.' failed to create agenda event for '.$object->ref.': '.$actioncomm->error.' '.implode(',', $actioncomm->errors), LOG_WARNING);
		}
		return $result;
	}


	/*
	 * Scheduled job
	 */

	/**
	 * Objects whose automatic follow-up is due, most overdue first.
	 *
	 * @return	array<int,array{id:int,due:int}>|int	List, or -1 on SQL error
	 */
	public function fetchDueObjects()
	{
		$candidates = $this->fetchFollowedCandidates();
		if (!is_array($candidates)) {
			return -1;
		}

		$now = dol_now();
		$due = array();
		foreach ($candidates as $candidate) {
			if ($candidate['due'] && $candidate['due'] <= $now) {
				$due[] = $candidate;
			}
		}
		usort($due, function ($a, $b) {
			return $a['due'] <=> $b['due'];
		});

		return $due;
	}

	/**
	 * Scheduled job (hourly): update the "Next follow-up" field of all objects, then send the follow-ups
	 * that are due, at most BATCH_SIZE attempts (sent + failed) per run, most overdue first. Objects left
	 * over are handled by the next runs.
	 *
	 * @return	int		0 if OK, <0 if technical error (the cron runner treats any non-zero value as an error)
	 */
	public function runScheduledFollowups()
	{
		global $langs, $user;

		$langs->loadLangs(array_merge(array('main', 'quoteautofollowups@quoteautofollowups'), $this->getLangFiles()));
		$this->output = '';
		$this->error = '';
		$this->errors = array();

		if ($this->refreshAllNextDates() < 0) {
			dol_syslog(__METHOD__.' failed to update the next follow-up dates: '.$this->error, LOG_WARNING);
			$this->error = '';
		}

		if (!$this->isAutoEnabled()) {
			$this->output = $langs->trans('QAFCronAutoDisabled');
			return 0;
		}
		if (!$this->isInSendingWindow()) {
			$this->output = $langs->trans('QAFCronOutsideWindow');
			return 0;
		}

		$list = $this->fetchDueObjects();
		if (!is_array($list)) {
			return -1;
		}

		$batchsize = $this->getBatchSize();
		$now = dol_now();
		$nbsent = 0;
		$nbfailed = 0;
		$nbskipped = 0;
		$processed = 0;
		$details = array();

		foreach ($list as $item) {
			if ($nbsent + $nbfailed >= $batchsize) {
				break;
			}
			$processed++;

			$object = $this->fetchObject($item['id']);
			if (!$object) {
				$nbskipped++;
				continue;
			}

			// Check again on the fully loaded object, in case it changed since the selection
			$reason = '';
			if (!$this->canBeFollowedUp($object, $reason)) {
				$nbskipped++;
				$this->refreshNextDate($object);
				continue;
			}
			$due = $this->getNextFollowupDate($object);
			if (empty($due) || $due > $now) {
				$nbskipped++;
				continue;
			}

			if ($this->sendFollowup($object, $user) > 0) {
				$nbsent++;
				$details[] = $object->ref.': '.$langs->trans('QAFSent');
			} else {
				$nbfailed++;
				$details[] = $object->ref.': '.$this->error;
			}
		}

		$remaining = count($list) - $processed;
		$this->error = '';
		$this->errors = array();
		$this->output = $langs->trans('QAFCronSummary', $nbsent, $nbfailed, $nbskipped, $remaining);
		if (!empty($details)) {
			$this->output .= "\n".implode("\n", $details);
		}

		return 0;
	}
}
