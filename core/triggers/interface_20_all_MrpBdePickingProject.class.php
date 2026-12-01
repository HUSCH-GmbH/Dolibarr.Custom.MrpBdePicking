<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
require_once __DIR__.'/../../class/moprojectpolicy.class.php';

class InterfaceMrpBdePickingProject extends DolibarrTriggers
{
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!in_array($action, array('MRP_MO_VALIDATE', 'MO_CREATE'), true) || !$object instanceof Mo
			|| !isModEnabled('mrpbdepicking') || !MoProjectPolicy::enabled()
			|| ($action === 'MO_CREATE' && !MoProjectPolicy::requiresProject(Mo::STATUS_DRAFT, (int) $object->status))) {
			return 0;
		}

		$order = new Mo($this->db);
		if ($order->fetchCommon($object->id, null, '', 1) <= 0) {
			dol_syslog(__METHOD__.': cannot read MO '.(int) $object->id.': '.$order->error, LOG_ERR);
			$key = MoProjectPolicy::CHECK_FAILED;
		} else {
			$key = MoProjectPolicy::releaseError($this->db, (int) $order->fk_project);
		}
		if ($key === null) {
			return 0;
		}

		$this->error = MoProjectPolicy::message($langs, $key);
		$this->errors = array($this->error);
		$object->error = $this->error;
		return -1;
	}
}
