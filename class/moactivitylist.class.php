<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once DOL_DOCUMENT_ROOT.'/mrp/class/mo.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once __DIR__.'/mopickingline.class.php';

class MoActivityList
{
	const EXTRA_FIELD = 'mrpbdepicking_without_material';
	const MAX_LIMIT = 500;
	const VIEWS = array('all', 'next', 'ready');
	const MATERIAL_FILTERS = array('all', 'complete', 'open', 'not_required');

	private DoliDB $db;

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * @return int[]
	 * @throws InvalidArgumentException
	 */
	public static function parseWorkstationIds(?string $value): array
	{
		if ($value === null) {
			return array();
		}

		$ids = array();
		foreach (explode(',', $value) as $entry) {
			$entry = trim($entry);
			$id = filter_var($entry, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
			if ($id === false || !ctype_digit($entry)) {
				throw new InvalidArgumentException('workstation_ids must contain comma-separated positive integer IDs');
			}
			$ids[$id] = $id;
		}

		return array_values($ids);
	}

	/**
	 * @param int[] $workstationIds
	 * @return array[]
	 * @throws InvalidArgumentException
	 * @throws RuntimeException
	 */
	public function fetch(string $view, string $material, array $workstationIds, int $limit, int $page, string $orderSearch = '', string $serviceSearch = '', bool $lookAhead = false): array
	{
		if (!in_array($view, self::VIEWS, true) || !in_array($material, self::MATERIAL_FILTERS, true)) {
			throw new InvalidArgumentException('Invalid activity view or material filter');
		}
		if ($limit < 1 || $limit > self::MAX_LIMIT || $page < 0 || $page > intdiv(PHP_INT_MAX - $limit - 1, $limit)) {
			throw new InvalidArgumentException('Invalid activity pagination');
		}

		$prefix = MAIN_DB_PREFIX;
		$precision = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
		$remaining = 'ROUND('.MoPickingLine::SQL_QTY_TO_CONSUME.', '.$precision.')';
		$serviceType = Product::TYPE_SERVICE;
		$productType = Product::TYPE_PRODUCT;
		$activeStatuses = Mo::STATUS_VALIDATED.','.Mo::STATUS_INPROGRESS;
		$orderEntities = getEntity('mo');
		$workstationEntities = getEntity('workstation');
		$extraField = self::EXTRA_FIELD;

		// Evaluate all positions of each order before applying service or workstation filters.
		$sql = "WITH active_orders AS (
			SELECT rowid, ref, date_start_planned
			FROM {$prefix}mrp_mo
			WHERE entity IN ($orderEntities) AND status IN ($activeStatuses) AND mrptype = 0";
		if ($orderSearch !== '') {
			$sql .= natural_search('ref', $orderSearch);
		}
		$sql .= "
		), consumed_totals AS (
			SELECT c.fk_mo, c.fk_mrp_production, SUM(c.qty) AS qty_consumed
			FROM {$prefix}mrp_production c
			INNER JOIN active_orders mo ON mo.rowid = c.fk_mo
			WHERE c.role = 'consumed' AND c.fk_mrp_production > 0
			GROUP BY c.fk_mo, c.fk_mrp_production
		), planned AS (
			SELECT l.rowid AS line_id, mo.rowid AS mo_id, mo.ref AS mo_ref, mo.date_start_planned,
				l.position AS line_position, p.rowid AS service_id, p.ref AS service_ref, p.label AS service_label,
				p.fk_product_type AS product_type, l.fk_default_workstation, l.disable_stock_change,
				l.qty AS planned_qty, COALESCE(tChild.qty_consumed, 0) AS booked_qty, $remaining AS remaining_qty
			FROM active_orders mo
			INNER JOIN {$prefix}mrp_production l ON l.fk_mo = mo.rowid AND l.role = 'toconsume'
			INNER JOIN {$prefix}product p ON p.rowid = l.fk_product
			LEFT JOIN consumed_totals tChild ON tChild.fk_mrp_production = l.rowid AND tChild.fk_mo = l.fk_mo
		), material AS (
			SELECT mo_id, MAX(CASE WHEN remaining_qty <> 0 THEN 1 ELSE 0 END) AS material_open
			FROM planned
			WHERE product_type = $productType AND disable_stock_change = 0
			GROUP BY mo_id
		), service_progress AS (
			SELECT planned.*,
				CASE WHEN remaining_qty <= 0 OR ROUND(booked_qty, $precision) > 0 THEN 1 ELSE 0 END AS is_complete
			FROM planned WHERE product_type = $serviceType
		), sequenced AS (
			SELECT service_progress.*,
				MIN(is_complete) OVER (
					PARTITION BY mo_id ORDER BY line_position, line_id
					ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
				) AS predecessors_complete
			FROM service_progress
		), activities AS (
			SELECT s.line_id, s.mo_id, s.mo_ref, s.date_start_planned, s.line_position,
				s.service_id, s.service_ref, s.service_label, s.planned_qty, s.booked_qty,
				COALESCE(ef.$extraField, 0) AS without_material,
				w.rowid AS workstation_id, w.ref AS workstation_ref, w.label AS workstation_label,
				CASE WHEN m.material_open IS NULL THEN 'not_required'
					WHEN m.material_open = 0 THEN 'complete' ELSE 'open' END AS material_status,
				CASE WHEN s.is_complete = 1 THEN 'completed'
					WHEN s.predecessors_complete = 0 THEN 'waiting_predecessor'
					WHEN m.material_open = 1 AND COALESCE(ef.$extraField, 0) <> 1 THEN 'waiting_material'
					ELSE 'ready' END AS activity_status
			FROM sequenced s
			LEFT JOIN material m ON m.mo_id = s.mo_id
			LEFT JOIN {$prefix}product_extrafields ef ON ef.fk_object = s.service_id
			LEFT JOIN {$prefix}workstation_workstation w ON w.rowid = s.fk_default_workstation AND w.entity IN ($workstationEntities)
		)
		SELECT * FROM activities WHERE 1 = 1";
		if ($view === 'ready') {
			$sql .= " AND activity_status = 'ready'";
		} elseif ($view === 'next') {
			$sql .= " AND activity_status IN ('ready', 'waiting_material')";
		}
		if ($material !== 'all') {
			$sql .= " AND material_status = '".$this->db->escape($material)."'";
		}
		if ($workstationIds) {
			$sql .= ' AND workstation_id IN ('.implode(',', array_map('intval', $workstationIds)).')';
		}
		if ($serviceSearch !== '') {
			$sql .= natural_search(array('service_ref', 'service_label'), $serviceSearch);
		}
		$sql .= ' ORDER BY CASE WHEN date_start_planned IS NULL THEN 1 ELSE 0 END, date_start_planned, mo_ref, mo_id, line_position, line_id';
		$sql .= $this->db->plimit($limit + (int) $lookAhead, $limit * $page);

		$result = $this->db->query($sql);
		if (!$result) {
			dol_syslog(__METHOD__.': '.$this->db->lasterror(), LOG_ERR);
			throw new RuntimeException('Cannot load manufacturing activities');
		}

		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = array(
				'id' => (int) $row->line_id,
				'manufacturing_order' => array('id' => (int) $row->mo_id, 'ref' => $row->mo_ref),
				'position' => (int) $row->line_position,
				'service' => array('id' => (int) $row->service_id, 'ref' => $row->service_ref, 'label' => $row->service_label),
				'planned_qty' => (float) $row->planned_qty,
				'booked_qty' => (float) $row->booked_qty,
				'activity_status' => $row->activity_status,
				'material_status' => $row->material_status,
				'without_material' => (int) $row->without_material === 1,
				'planned_start' => $row->date_start_planned !== null ? $this->db->jdate($row->date_start_planned) : null,
				'workstation' => $row->workstation_id !== null
					? array('id' => (int) $row->workstation_id, 'ref' => $row->workstation_ref, 'label' => $row->workstation_label)
					: null,
			);
		}
		$this->db->free($result);

		return $rows;
	}
}
