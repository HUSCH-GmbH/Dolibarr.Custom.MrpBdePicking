<?php

require_once DOL_DOCUMENT_ROOT.'/mrp/class/mo.class.php';

class MoPickingPoint
{
	public const FIELD = 'mrp_pickingpoint';
	public const OPTION = 'options_'.self::FIELD;
	public const PROJECT_LOCKED = 'MrpPickingPointProjectLocked';
	public const READ_ONLY = 'MrpPickingPointReadOnly';
	public const FAILED = 'MrpPickingPointFailed';

	public function __construct(private DoliDB $db)
	{
	}

	public static function canWrite(User $user): bool
	{
		return empty($user->socid) && $user->hasRight('mrp', 'write');
	}

	public static function canCreate(int $status): bool
	{
		return in_array($status, array(Mo::STATUS_VALIDATED, Mo::STATUS_INPROGRESS), true);
	}

	public static function message(Translate $langs, string $key): string
	{
		$langs->load('mrpbdepicking@mrpbdepicking');
		return $langs->trans($key);
	}

	public function assign(User $user, int $id): int
	{
		return $this->change($user, $id, false);
	}

	public function clear(User $user, int $id): void
	{
		$this->change($user, $id, true);
	}

	private function change(User $user, int $id, bool $clear): int
	{
		if (!self::canWrite($user)) {
			throw new DomainException('NotEnoughPermissions', 403);
		}
		if ($id <= 0) {
			throw new DomainException('MrpPickingPointOrderMissing', 404);
		}

		if (!$this->db->begin()) {
			throw $this->failure('begin', $id);
		}
		$committed = false;
		try {
			// A stable lock is needed even when the project has no orders with a number yet.
			$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."extrafields";
			$sql .= " WHERE elementtype = 'mrp_mo' AND name = '".self::FIELD."'";
			$sql .= " ORDER BY rowid LIMIT 1 FOR UPDATE";
			if (!$this->fetchRow($sql, $id)) {
				throw $this->failure('missing extrafield definition', $id);
			}

			$sql = "SELECT status, entity, fk_project FROM ".MAIN_DB_PREFIX."mrp_mo";
			$sql .= " WHERE rowid = ".$id." AND entity IN (".getEntity('mrp_mo').") FOR UPDATE";
			$row = $this->fetchRow($sql, $id);
			if (!$row) {
				throw new DomainException('MrpPickingPointOrderMissing', 404);
			}

			$order = new Mo($this->db);
			$order->id = $id;
			$order->entity = (int) $row->entity;
			if ($order->fetch_optionals() < 0) {
				throw $this->failure('load extrafields', $id, $order->error);
			}
			$current = (int) ($order->array_options[self::OPTION] ?? 0);

			if ($clear) {
				if ((int) $row->status !== Mo::STATUS_DRAFT || $current <= 0) {
					throw new DomainException('MrpPickingPointCannotDelete', 409);
				}
				$value = 0;
			} elseif ($current > 0) {
				$value = $current;
			} else {
				if (!self::canCreate((int) $row->status)) {
					throw new DomainException('MrpPickingPointCannotCreate', 409);
				}
				$value = $this->nextNumber($id, (int) $row->entity, (int) $row->fk_project);
			}

			if ($value !== $current) {
				$order->array_options[self::OPTION] = $clear ? '' : $value;
				if ($order->updateExtraField(self::FIELD, null, $user) <= 0) {
					throw $this->failure('save extrafield', $id, $order->error);
				}
			}

			if (!$this->db->commit()) {
				throw $this->failure('commit', $id);
			}
			$committed = true;
			return $value;
		} finally {
			if (!$committed && !$this->db->rollback()) {
				dol_syslog(__METHOD__.': rollback failed for MO '.$id.': '.$this->db->lasterror(), LOG_ERR);
			}
		}
	}

	private function nextNumber(int $id, int $entity, int $project): int
	{
		$sql = "SELECT MAX(ef.".self::FIELD.") AS highest";
		$sql .= " FROM ".MAIN_DB_PREFIX."mrp_mo AS m";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mrp_mo_extrafields AS ef ON ef.fk_object = m.rowid";
		$sql .= " WHERE m.entity = ".$entity;
		$sql .= $project > 0 ? " AND m.fk_project = ".$project : " AND (m.fk_project IS NULL OR m.fk_project <= 0)";
		$row = $this->fetchRow($sql, $id);
		return max(0, (int) $row->highest) + 1;
	}

	private function fetchRow(string $sql, int $id): ?object
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw $this->failure('read picking point', $id, $this->db->lasterror());
		}
		$row = $this->db->fetch_object($result);
		$this->db->free($result);
		return $row ?: null;
	}

	private function failure(string $operation, int $id, string $error = ''): RuntimeException
	{
		dol_syslog(__CLASS__.': '.$operation.' failed for MO '.$id.': '.$error, LOG_ERR);
		return new RuntimeException(self::FAILED);
	}
}
