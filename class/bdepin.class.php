<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

final class BdePin
{
	private const TABLE = 'mrpbdepicking_bdepin';
	private const INSTANCE_ENTITY = 0;

	private DoliDB $db;

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	public static function canUse(User $account): bool
	{
		return $account->id > 0 && empty($account->socid) && $account->hasRight('mrp', 'read');
	}

	public function isSet(User $account): bool
	{
		return $this->fetchPin($account) !== null;
	}

	public function verify(User $account, #[\SensitiveParameter] $pin): bool
	{
		if (!self::isValid($pin)) {
			return false;
		}

		$stored = $this->fetchPin($account);
		return $stored !== null && hash_equals($stored, $pin);
	}

	public function save(User $account, #[\SensitiveParameter] $pin): void
	{
		if (!self::isValid($pin)) {
			throw new InvalidArgumentException('MrpBdePinInvalid');
		}
		$exists = $this->isSet($account);
		$table = MAIN_DB_PREFIX.self::TABLE;
		$entity = self::INSTANCE_ENTITY;
		$id = (int) $account->id;

		// Do not interpolate the PIN into SQL that Dolibarr could log.
		$sql = $exists ? 'UPDATE '.$table.' SET pin_code = ? WHERE entity = ? AND fk_user = ?'
			: 'INSERT INTO '.$table.' (pin_code, entity, fk_user) VALUES (?, ?, ?)';
		$stmt = false;
		try {
			$stmt = $this->db->prepare($sql);
			if (!$stmt instanceof mysqli_stmt || !$stmt->bind_param('sii', $pin, $entity, $id)) {
				throw self::storageError();
			}
			// A driver warning on duplicate keys can include the PIN.
			if (!@$stmt->execute()) {
				if ($stmt->errno === 1062) {
					throw new DomainException('MrpBdePinDuplicate');
				}
				throw self::storageError();
			}
		} catch (mysqli_sql_exception $exception) {
			if ($exception->getCode() === 1062) {
				throw new DomainException('MrpBdePinDuplicate');
			}
			throw self::storageError();
		} finally {
			if ($stmt instanceof mysqli_stmt) {
				$stmt->close();
			}
		}
	}

	private function fetchPin(User $account): ?string
	{
		if (!self::canUse($account)) {
			throw new LogicException('NotEnoughPermissions');
		}

		// One PIN per account across all entities, including accounts shared between companies.
		$sql = 'SELECT pin_code FROM '.MAIN_DB_PREFIX.self::TABLE;
		$sql .= ' WHERE fk_user = '.((int) $account->id).' AND entity = '.self::INSTANCE_ENTITY;
		$result = $this->db->query($sql);
		if (!$result) {
			throw self::storageError();
		}
		$row = $this->db->fetch_object($result);
		$this->db->free($result);

		return $row ? $row->pin_code : null;
	}

	private static function isValid(#[\SensitiveParameter] $pin): bool
	{
		return is_string($pin) && preg_match('/\A[0-9]{4}\z/', $pin) === 1;
	}

	private static function storageError(): RuntimeException
	{
		dol_syslog(__CLASS__.': PIN storage operation failed', LOG_ERR);
		return new RuntimeException('MrpBdePinStorageError');
	}
}
