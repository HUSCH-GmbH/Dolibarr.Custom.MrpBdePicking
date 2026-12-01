<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once DOL_DOCUMENT_ROOT.'/mrp/class/mo.class.php';

class MoProjectPolicy
{
	public const CONFIG_KEY = 'MRPBDEPICKING_REQUIRE_PROJECT_FOR_RELEASE';
	public const PROJECT_REQUIRED = 'MrpBdePickingProjectRequired';
	public const PROJECT_LOCKED = 'MrpBdePickingProjectLocked';
	public const CHECK_FAILED = 'MrpBdePickingProjectCheckFailed';

	public static function enabled(): bool
	{
		return (bool) getDolGlobalInt(self::CONFIG_KEY);
	}

	public static function requiresProject(int $currentStatus, int $newStatus): bool
	{
		return $currentStatus !== $newStatus && ($newStatus === Mo::STATUS_VALIDATED
			|| (in_array($currentStatus, array(Mo::STATUS_DRAFT, Mo::STATUS_CANCELED), true)
				&& in_array($newStatus, array(Mo::STATUS_INPROGRESS, Mo::STATUS_PRODUCED), true)));
	}

	public static function releaseError(DoliDB $db, int $projectId): ?string
	{
		if ($projectId <= 0) {
			return self::PROJECT_REQUIRED;
		}

		// Check only existence in the project entities visible to the current entity.
		$result = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'projet WHERE rowid = '.$projectId
			.' AND entity IN ('.$db->sanitize(getEntity('project')).')');
		if (!$result) {
			dol_syslog(__METHOD__.': '.$db->lasterror(), LOG_ERR);
			return self::CHECK_FAILED;
		}
		$exists = (bool) $db->fetch_object($result);
		$db->free($result);
		return $exists ? null : self::PROJECT_REQUIRED;
	}

	public static function message(Translate $langs, string $key): string
	{
		$langs->load('mrpbdepicking@mrpbdepicking');
		return $langs->transnoentities($key);
	}
}
