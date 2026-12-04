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
	const MAX_LIST_LIMIT = 5000;
	const VIEWS = array('all', 'next', 'ready');
	const MATERIAL_FILTERS = array('all', 'complete', 'open', 'not_required');
	const SORT_FIELDS = array('mo_ref', 'produced_product_ref', 'line_position', 'service_ref', 'workstation_ref', 'planned_qty', 'booked_qty', 'activity_status', 'material_status', 'date_start_planned', 'date_end_planned');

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
		$this->validatePagination($limit, $page, self::MAX_LIMIT);
		$sql = $this->buildFilteredQuery($view, $material, $workstationIds, $orderSearch, $serviceSearch);
		return $this->fetchRows($sql, $limit + (int) $lookAhead, $limit * $page);
	}

	/**
	 * @param int[] $workstationIds
	 * @return array{rows: array[], total: int|string, page: int}
	 */
	public function fetchListPage(string $view, string $material, array $workstationIds, int $limit, int $page, string $orderSearch, string $serviceSearch, string $sortfield, string $sortorder, ?MoActivityProduct $productFields = null): array
	{
		$this->validatePagination($limit, $page, self::MAX_LIST_LIMIT);
		$sortExpression = $productFields?->getSortExpression($sortfield);
		if ((!in_array($sortfield, self::SORT_FIELDS, true) && $sortExpression === null) || !in_array($sortorder, array('ASC', 'DESC'), true)) {
			throw new InvalidArgumentException('Invalid activity list sort');
		}

		$sql = $this->buildFilteredQuery($view, $material, $workstationIds, $orderSearch, $serviceSearch, true);
		$total = '';
		if (!getDolGlobalInt('MAIN_DISABLE_FULL_SCANLIST')) {
			$result = $this->query('SELECT COUNT(*) AS total FROM ('.$sql.') AS filtered_activities');
			$total = (int) $this->db->fetch_object($result)->total;
			$this->db->free($result);
			if ($page * $limit >= $total) {
				$page = 0;
			}
		}

		$rows = $this->fetchRows($sql, $limit + 1, $limit * $page, $sortExpression ?? $sortfield, $sortorder);
		if ($total === '' && $page > 0 && !$rows) {
			$page = 0;
			$rows = $this->fetchRows($sql, $limit + 1, 0, $sortExpression ?? $sortfield, $sortorder);
		}
		return array('rows' => $rows, 'total' => $total, 'page' => $page);
	}

	private function validatePagination(int $limit, int $page, int $maxLimit): void
	{
		if ($limit < 1 || $limit > $maxLimit || $page < 0 || $page > intdiv(PHP_INT_MAX - $limit - 1, $limit)) {
			throw new InvalidArgumentException('Invalid activity pagination');
		}
	}

	public function buildOrderReadinessQuery(): string
	{
		$table = MAIN_DB_PREFIX.'mrp_production';
		$precision = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
		return $this->buildActivityCtes()."
		SELECT mo.rowid AS fk_mo,
			CASE WHEN a.activity_ready = 1 OR (
				COALESCE(a.activity_open, 0) = 0 AND COALESCE(m.material_open, 0) = 0
				AND EXISTS (
					SELECT 1 FROM $table AS plan
					WHERE plan.fk_mo = mo.rowid AND plan.role = 'toproduce'
						AND ROUND(plan.qty - COALESCE((
							SELECT SUM(booked.qty) FROM $table AS booked
							WHERE booked.fk_mo = plan.fk_mo AND booked.fk_mrp_production = plan.rowid
								AND booked.role = 'produced'
						), 0), $precision) > 0
				)
			) THEN 1 ELSE 0 END AS status_can_produce
		FROM active_orders mo
		LEFT JOIN material m ON m.mo_id = mo.rowid
		LEFT JOIN (
			SELECT mo_id, MAX(CASE WHEN activity_status = 'ready' THEN 1 ELSE 0 END) AS activity_ready,
				MAX(CASE WHEN activity_status <> 'completed' THEN 1 ELSE 0 END) AS activity_open
			FROM activity_states GROUP BY mo_id
		) a ON a.mo_id = mo.rowid";
	}

	private function buildActivityCtes(string $orderSearch = '', bool $withLinkData = false): string
	{
		$prefix = MAIN_DB_PREFIX;
		$precision = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
		$remaining = 'ROUND('.MoPickingLine::SQL_QTY_TO_CONSUME.', '.$precision.')';
		$serviceType = Product::TYPE_SERVICE;
		$productType = Product::TYPE_PRODUCT;
		$activeStatuses = Mo::STATUS_VALIDATED.','.Mo::STATUS_INPROGRESS;
		$orderEntities = getEntity('mo');
		$extraField = self::EXTRA_FIELD;
		$orderLinkFields = $withLinkData ? ', status, label, qty' : '';
		$plannedLinkFields = $withLinkData ? ', mo.status AS mo_status, mo.label AS mo_label, mo.qty AS mo_qty' : '';

		// Evaluate all positions of each order before applying service or workstation filters.
		$sql = "WITH active_orders AS (
			SELECT rowid, ref, fk_product, date_start_planned, date_end_planned$orderLinkFields
			FROM {$prefix}mrp_mo
			WHERE entity IN ($orderEntities) AND status IN ($activeStatuses) AND mrptype = 0";
		if ($orderSearch !== '') {
			$sql .= natural_search('ref', $orderSearch);
		}
		return $sql."
		), consumed_totals AS (
			SELECT c.fk_mo, c.fk_mrp_production, SUM(c.qty) AS qty_consumed
			FROM {$prefix}mrp_production c
			INNER JOIN active_orders mo ON mo.rowid = c.fk_mo
			WHERE c.role = 'consumed' AND c.fk_mrp_production > 0
			GROUP BY c.fk_mo, c.fk_mrp_production
		), planned AS (
			SELECT l.rowid AS line_id, mo.rowid AS mo_id, mo.ref AS mo_ref, mo.fk_product AS produced_product_id,
				mo.date_start_planned, mo.date_end_planned$plannedLinkFields,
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
		), activity_states AS (
			SELECT s.*, COALESCE(ef.$extraField, 0) AS without_material,
				CASE WHEN m.material_open IS NULL THEN 'not_required'
					WHEN m.material_open = 0 THEN 'complete' ELSE 'open' END AS material_status,
				CASE WHEN s.is_complete = 1 THEN 'completed'
					WHEN s.predecessors_complete = 0 THEN 'waiting_predecessor'
					WHEN m.material_open = 1 AND COALESCE(ef.$extraField, 0) <> 1 THEN 'waiting_material'
					ELSE 'ready' END AS activity_status
			FROM sequenced s
			LEFT JOIN material m ON m.mo_id = s.mo_id
			LEFT JOIN {$prefix}product_extrafields ef ON ef.fk_object = s.service_id
		)";
	}

	private function buildFilteredQuery(string $view, string $material, array $workstationIds, string $orderSearch, string $serviceSearch, bool $withLinkData = false): string
	{
		if (!in_array($view, self::VIEWS, true) || !in_array($material, self::MATERIAL_FILTERS, true)) {
			throw new InvalidArgumentException('Invalid activity view or material filter');
		}

		$prefix = MAIN_DB_PREFIX;
		$productType = Product::TYPE_PRODUCT;
		$productEntities = getEntity('product');
		$workstationEntities = getEntity('workstation');
		$activityLinkFields = $withLinkData ? ', s.mo_status, s.mo_label, s.mo_qty, target.tosell, target.tobuy,
				target.stockable_product, target.barcode, target.tobatch, target.sell_or_eat_by_mandatory' : '';
		$sql = $this->buildActivityCtes($orderSearch, $withLinkData).",
		activities AS (
			SELECT s.line_id, s.mo_id, s.mo_ref, s.date_start_planned, s.date_end_planned, s.line_position,
				target.rowid AS produced_product_id, target.ref AS produced_product_ref, target.label AS produced_product_label,
				s.service_id, s.service_ref, s.service_label, s.planned_qty, s.booked_qty, s.without_material$activityLinkFields,
				w.rowid AS workstation_id, w.ref AS workstation_ref, w.label AS workstation_label,
				s.material_status, s.activity_status
			FROM activity_states s
			LEFT JOIN {$prefix}workstation_workstation w ON w.rowid = s.fk_default_workstation AND w.entity IN ($workstationEntities)
			LEFT JOIN {$prefix}product target ON target.rowid = s.produced_product_id AND target.entity IN ($productEntities) AND target.fk_product_type = $productType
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
		return $sql;
	}

	private function fetchRows(string $sql, int $limit, int $offset, string $sortfield = 'date_start_planned', string $sortorder = 'ASC'): array
	{
		$sql .= ' ORDER BY ';
		if (in_array($sortfield, array('date_start_planned', 'date_end_planned', 'produced_product_ref'), true)) {
			$sql .= 'CASE WHEN '.$sortfield.' IS NULL THEN 1 ELSE 0 END, ';
		}
		$sql .= $sortfield.' '.$sortorder;
		$sql .= ', mo_ref, mo_id, line_position, line_id';
		$sql .= $this->db->plimit($limit, $offset);

		$result = $this->query($sql);
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$activity = array(
				'id' => (int) $row->line_id,
				'manufacturing_order' => array('id' => (int) $row->mo_id, 'ref' => $row->mo_ref),
				'produced_product' => $row->produced_product_id === null ? null : array(
					'id' => (int) $row->produced_product_id, 'ref' => $row->produced_product_ref, 'label' => $row->produced_product_label,
				),
				'position' => (int) $row->line_position,
				'service' => array('id' => (int) $row->service_id, 'ref' => $row->service_ref, 'label' => $row->service_label),
				'planned_qty' => (float) $row->planned_qty,
				'booked_qty' => (float) $row->booked_qty,
				'activity_status' => $row->activity_status,
				'material_status' => $row->material_status,
				'without_material' => (int) $row->without_material === 1,
				'planned_start' => $row->date_start_planned !== null ? $this->db->jdate($row->date_start_planned) : null,
				'planned_end' => $row->date_end_planned !== null ? $this->db->jdate($row->date_end_planned) : null,
				'workstation' => $row->workstation_id !== null
					? array('id' => (int) $row->workstation_id, 'ref' => $row->workstation_ref, 'label' => $row->workstation_label)
					: null,
			);
			if (isset($row->mo_status)) {
				$activity['manufacturing_order'] += array('status' => (int) $row->mo_status, 'label' => $row->mo_label, 'qty' => (float) $row->mo_qty);
				if ($activity['produced_product'] !== null) {
					$activity['produced_product'] += array(
						'tosell' => (int) $row->tosell, 'tobuy' => (int) $row->tobuy, 'stockable_product' => (int) $row->stockable_product,
						'barcode' => $row->barcode, 'tobatch' => (int) $row->tobatch, 'sell_or_eat_by_mandatory' => (int) $row->sell_or_eat_by_mandatory,
					);
				}
			}
			$rows[] = $activity;
		}
		$this->db->free($result);

		return $rows;
	}

	private function query(string $sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			dol_syslog(__METHOD__.': '.$this->db->lasterror(), LOG_ERR);
			throw new RuntimeException('Cannot load manufacturing activities');
		}
		return $result;
	}
}
