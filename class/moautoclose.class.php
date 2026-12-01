<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once DOL_DOCUMENT_ROOT.'/mrp/class/mo.class.php';

class MoAutoClose extends Mo
{
	public const CONFIG_KEY = 'MRPBDEPICKING_AUTOCLOSE_PRODUCTION_ONLY';

	public function setStatut($status, $elementId = null, $elementType = '', $trigkey = '', $fieldstatus = '')
	{
		if ($trigkey === 'MRP_MO_PRODUCED' && empty($elementId) && $elementType === '' && $fieldstatus === ''
			&& $this->id > 0 && $this->mrptype !== null && (int) $this->mrptype === 0
			&& in_array((int) $this->status, array(self::STATUS_VALIDATED, self::STATUS_INPROGRESS), true)
			&& in_array($status, array(self::STATUS_INPROGRESS, self::STATUS_PRODUCED), true)) {
			$complete = $this->isOutputComplete();
			if ($complete === null) {
				return -1;
			}
			$status = $complete ? self::STATUS_PRODUCED : self::STATUS_INPROGRESS;
		}

		return parent::setStatut($status, $elementId, $elementType, $trigkey, $fieldstatus);
	}

	private function isOutputComplete(): ?bool
	{
		// Read persisted bookings in the production transaction, including corrections.
		$table = MAIN_DB_PREFIX.'mrp_production';
		$sql = "SELECT plan.qty AS planned_qty, COALESCE(SUM(booked.qty), 0) AS booked_qty
			FROM $table AS plan
			LEFT JOIN $table AS booked ON booked.fk_mrp_production = plan.rowid
				AND booked.fk_mo = plan.fk_mo AND booked.role = 'produced'
			WHERE plan.fk_mo = ".((int) $this->id)." AND plan.role = 'toproduce'
			GROUP BY plan.rowid, plan.qty";
		$result = $this->db->query($sql);
		if (!$result) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.': '.$this->error, LOG_ERR);
			return null;
		}

		$hasOutput = false;
		$complete = true;
		$precision = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
		while ($row = $this->db->fetch_object($result)) {
			if (round((float) $row->planned_qty, $precision) > 0) {
				$hasOutput = true;
			}
			if (round((float) $row->planned_qty - (float) $row->booked_qty, $precision) > 0) {
				$complete = false;
				break;
			}
		}
		$this->db->free($result);

		return $hasOutput && $complete;
	}
}

// fetchLinesCommon() derives the line class from the order's runtime class.
class_alias(MoLine::class, 'MoAutoCloseLine');
