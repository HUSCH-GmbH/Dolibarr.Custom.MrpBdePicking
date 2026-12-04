<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';

class OrderAvailability
{
	public const SOURCE_CONFIG = 'MRPBDEPICKING_ORDER_SOURCE_WAREHOUSES';

	private const MAX_PAGE_SIZE = 500;

	private DoliDB $db;

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/** @return array<int,string> */
	public function sourceOptions(): array
	{
		$options = array();
		foreach ($this->warehouses() as $id => $warehouse) {
			if ($this->allowsTransfer((int) $warehouse->statut)) {
				$options[$id] = $warehouse->ref;
			}
		}
		return $options;
	}

	/** @return array<int, array{id:int,ref:string,status:int,warehouse_id:int,status_can_picking:0|1,status_can_send:0|1,thirdparty_name:string,order_date:int|null,delivery_date:int|null}> */
	public function fetch(User $user, int $limit, int $page, string $sqlfilters = ''): array
	{
		if ($limit < 1 || $limit > self::MAX_PAGE_SIZE || $page < 0 || $page > intdiv(PHP_INT_MAX - $limit, $limit)) {
			throw new InvalidArgumentException('Invalid order availability pagination');
		}

		$filters = $this->parseStatusFilters($sqlfilters);
		list($warehouses, $sources) = $this->configuredWarehouses();
		if (!$filters) {
			return $this->withAvailability($this->orders($user, $limit, $page), $warehouses, $sources);
		}

		// Traverse candidates in batches, applying the page offset only to matching orders.
		$after = 0;
		$skip = $limit * $page;
		$matches = array();
		do {
			$orders = $this->orders($user, self::MAX_PAGE_SIZE, 0, afterOrderId: $after);
			$after = array_key_last($orders);
			foreach ($this->withAvailability($orders, $warehouses, $sources) as $order) {
				foreach ($filters as $field => $value) {
					if ($order[$field] !== $value) {
						continue 2;
					}
				}
				if ($skip > 0) {
					--$skip;
					continue;
				}
				$matches[] = $order;
				if (count($matches) === $limit) {
					return $matches;
				}
			}
		} while (count($orders) === self::MAX_PAGE_SIZE);

		return $matches;
	}

	/** @return array<string, 0|1> */
	private function parseStatusFilters(string $sqlfilters): array
	{
		$sqlfilters = trim($sqlfilters);
		if ($sqlfilters === '') {
			return array();
		}

		$filters = array();
		foreach (preg_split('/\s+AND\s+/i', $sqlfilters) as $criterion) {
			if (!preg_match('/^\(\s*availability\.(status_can_picking|status_can_send)\s*:=:\s*(\'?)([01])\2\s*\)$/iD', $criterion, $parts)) {
				throw new InvalidArgumentException('Invalid sqlfilters: expected (availability.status_can_picking:=:0|1) or (availability.status_can_send:=:0|1), optionally joined with AND');
			}
			$field = strtolower($parts[1]);
			if (isset($filters[$field])) {
				throw new InvalidArgumentException('Duplicate order availability filter: '.$field);
			}
			$filters[$field] = (int) $parts[3];
		}
		return $filters;
	}

	private function withAvailability(array $orders, array $warehouses, array $sources): array
	{
		if (!$orders) {
			return array();
		}

		$needs = $this->remainingByProduct(implode(',', array_keys($orders)));
		$productIds = array();
		foreach ($needs as $products) {
			foreach ($products as $productId => $qty) {
				$productIds[$productId] = $productId;
			}
		}
		$targetIds = array_column($orders, 'warehouse_id');
		$stock = $productIds ? $this->stock(
			implode(',', $productIds),
			implode(',', array_unique(array_merge(array_keys($sources), $targetIds)))
		) : array();

		$precision = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
		$sourceCounts = array();
		foreach ($stock as $productId => $levels) {
			foreach ($levels as $warehouseId => $qty) {
				if (isset($sources[$warehouseId]) && round($qty, $precision) > 0) {
					$sourceCounts[$productId] = ($sourceCounts[$productId] ?? 0) + 1;
				}
			}
		}

		foreach ($orders as $id => &$order) {
			$target = $order['warehouse_id'];
			$status = isset($warehouses[$target]) ? (int) $warehouses[$target]->statut : Entrepot::STATUS_CLOSED;
			$open = false;
			$short = false;
			if ($this->allowsTransfer($status)) {
				foreach ($needs[$id] ?? array() as $productId => $qty) {
					if (round($qty, $precision) <= 0) {
						continue;
					}
					$open = true;
					$targetQty = $stock[$productId][$target] ?? 0.0;
					if ($this->missingQuantity($qty, $targetQty, $precision) > 0) {
						$short = true;
						$targetCountsAsSource = isset($sources[$target]) && round($targetQty, $precision) > 0;
						if (($sourceCounts[$productId] ?? 0) > (int) $targetCountsAsSource) {
							$order['status_can_picking'] = 1;
						}
					}
				}
			}
			$order['status_can_send'] = (int) ($status === Entrepot::STATUS_OPEN_ALL && $open && !$short);
		}
		unset($order);
		return array_values($orders);
	}

	/**
	 * @return array{id:int,warehouse_id:int,products:list<array{product_id:int,missing_qty:float,sources:list<array{warehouse_id:int,warehouse_ref:string,available_qty:float}>}>}|null
	 */
	public function pickingSources(User $user, int $orderId): ?array
	{
		$orders = $this->orders($user, 1, 0, $orderId);
		if (!isset($orders[$orderId])) {
			return null;
		}

		list($warehouses, $sources) = $this->configuredWarehouses();
		$target = $orders[$orderId]['warehouse_id'];
		$response = array('id' => $orderId, 'warehouse_id' => $target, 'products' => array());
		unset($sources[$target]);
		if (!$sources || !isset($warehouses[$target]) || !$this->allowsTransfer((int) $warehouses[$target]->statut)) {
			return $response;
		}
		$needs = $this->remainingByProduct((string) $orderId)[$orderId] ?? array();
		if (!$needs) {
			return $response;
		}

		$stock = $this->stock(implode(',', array_keys($needs)), implode(',', array_keys($sources)).','.$target);
		$precision = getDolGlobalInt('MAIN_MAX_DECIMALS_STOCK', 5);
		ksort($needs, SORT_NUMERIC);
		foreach ($needs as $productId => $qty) {
			if (round($qty, $precision) <= 0) {
				continue;
			}
			$levels = $stock[$productId] ?? array();
			$missing = $this->missingQuantity($qty, $levels[$target] ?? 0.0, $precision);
			if ($missing <= 0) {
				continue;
			}

			$locations = array();
			ksort($levels, SORT_NUMERIC);
			foreach ($levels as $id => $qtyInWarehouse) {
				$available = round($qtyInWarehouse, $precision);
				if (isset($sources[$id]) && $available > 0) {
					$locations[] = array(
						'warehouse_id' => $id,
						'warehouse_ref' => (string) $warehouses[$id]->ref,
						'available_qty' => $available,
					);
				}
			}
			if ($locations) {
				$response['products'][] = array('product_id' => $productId, 'missing_qty' => $missing, 'sources' => $locations);
			}
		}
		return $response;
	}

	private function missingQuantity(float $remaining, float $targetQty, int $precision): float
	{
		return round($remaining - $targetQty, $precision);
	}

	private function configuredWarehouses(): array
	{
		$config = getDolGlobalString(self::SOURCE_CONFIG);
		if ($config === '') {
			throw new DomainException('MrpBdePickingOrderSourcesRequired');
		}
		$warehouses = $this->warehouses();
		return array($warehouses, $this->sourceTree(explode(',', $config), $warehouses));
	}

	private function allowsTransfer(int $status): bool
	{
		return in_array($status, array(Entrepot::STATUS_OPEN_ALL, Entrepot::STATUS_OPEN_INTERNAL), true);
	}

	private function warehouses(): array
	{
		$result = $this->query('SELECT rowid, ref, fk_parent, statut FROM '.MAIN_DB_PREFIX.'entrepot'
			.' WHERE entity IN ('.getEntity('stock').') ORDER BY ref, rowid');
		$warehouses = array();
		while ($row = $this->db->fetch_object($result)) {
			$warehouses[(int) $row->rowid] = $row;
		}
		$this->db->free($result);
		return $warehouses;
	}

	/** @return array<int,true> */
	private function sourceTree(array $selected, array $warehouses): array
	{
		$children = array();
		foreach ($warehouses as $id => $warehouse) {
			$children[(int) $warehouse->fk_parent][] = $id;
		}

		$pending = array();
		foreach ($selected as $value) {
			$id = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
			if ($id === false || !isset($warehouses[$id]) || !$this->allowsTransfer((int) $warehouses[$id]->statut)) {
				throw new DomainException('MrpBdePickingOrderSourcesInvalid');
			}
			$pending[] = $id;
		}

		$sources = array();
		$visited = array();
		while ($pending) {
			$id = array_pop($pending);
			if (isset($visited[$id])) {
				continue;
			}
			$visited[$id] = true;
			if ($this->allowsTransfer((int) $warehouses[$id]->statut)) {
				$sources[$id] = true;
			}
			foreach ($children[$id] ?? array() as $child) {
				$pending[] = $child;
			}
		}
		return $sources;
	}

	private function stockLines(): string
	{
		return ' FROM '.MAIN_DB_PREFIX.'commandedet AS l'
			.' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = l.fk_product'
			.' AND p.fk_product_type = '.Product::TYPE_PRODUCT.' AND p.stockable_product = '.Product::ENABLED_STOCK
			.' AND p.entity IN ('.getEntity('product').')';
	}

	private function orders(User $user, int $limit, int $page, ?int $orderId = null, ?int $afterOrderId = null): array
	{
		$sql = 'SELECT o.rowid, o.ref, o.fk_statut, o.fk_warehouse, s.nom AS thirdparty_name, o.date_commande, o.date_livraison'
			.' FROM '.MAIN_DB_PREFIX.'commande AS o'
			.' INNER JOIN '.MAIN_DB_PREFIX.'societe AS s ON s.rowid = o.fk_soc'
			.' INNER JOIN '.MAIN_DB_PREFIX.'entrepot AS w ON w.rowid = o.fk_warehouse'
			.' WHERE o.entity IN ('.getEntity('commande').') AND w.entity IN ('.getEntity('stock').')'
			.' AND o.fk_statut IN ('.Commande::STATUS_VALIDATED.','.Commande::STATUS_SHIPMENTONPROCESS.')'
			.' AND EXISTS (SELECT 1'.$this->stockLines().' WHERE l.fk_commande = o.rowid AND l.qty > 0)';
		if ($orderId !== null) {
			$sql .= ' AND o.rowid = '.$orderId;
		}
		if ($afterOrderId !== null) {
			$sql .= ' AND o.rowid > '.$afterOrderId;
		}
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux AS sc'
				.' WHERE sc.fk_soc = o.fk_soc AND sc.fk_user = '.((int) $user->id).')';
		}
		$result = $this->query($sql.' ORDER BY o.rowid'.$this->db->plimit($limit, $limit * $page));
		$orders = array();
		while ($row = $this->db->fetch_object($result)) {
			$id = (int) $row->rowid;
			$orderDate = $this->db->jdate($row->date_commande);
			$deliveryDate = $this->db->jdate($row->date_livraison);
			$orders[$id] = array(
				'id' => $id,
				'ref' => (string) $row->ref,
				'status' => (int) $row->fk_statut,
				'warehouse_id' => (int) $row->fk_warehouse,
				'status_can_picking' => 0,
				'status_can_send' => 0,
				'thirdparty_name' => (string) $row->thirdparty_name,
				'order_date' => $orderDate === '' ? null : $orderDate,
				'delivery_date' => $deliveryDate === '' ? null : $deliveryDate,
			);
		}
		$this->db->free($result);
		return $orders;
	}

	private function remainingByProduct(string $orderIds): array
	{
		$sql = 'SELECT l.fk_commande, l.fk_product, l.qty, COALESCE(SUM(ed.qty), 0) AS shipped'
			.$this->stockLines()
			.' LEFT JOIN ('.MAIN_DB_PREFIX.'expeditiondet AS ed'
			.' INNER JOIN '.MAIN_DB_PREFIX.'expedition AS e ON e.rowid = ed.fk_expedition'
			.' AND e.fk_statut IN ('.Expedition::STATUS_VALIDATED.','.Expedition::STATUS_CLOSED.')'
			.' AND e.entity IN ('.getEntity('expedition').'))'
			." ON ed.fk_elementdet = l.rowid AND ed.element_type = 'commande'"
			.' WHERE l.fk_commande IN ('.$orderIds.') AND l.qty > 0'
			.' GROUP BY l.rowid, l.fk_commande, l.fk_product, l.qty';
		$result = $this->query($sql);
		$needs = array();
		while ($row = $this->db->fetch_object($result)) {
			$order = (int) $row->fk_commande;
			$product = (int) $row->fk_product;
			$remaining = max(0.0, (float) $row->qty - (float) $row->shipped);
			if ($remaining > 0) {
				$needs[$order][$product] = ($needs[$order][$product] ?? 0.0) + $remaining;
			}
		}
		$this->db->free($result);
		return $needs;
	}

	private function stock(string $productIds, string $warehouseIds): array
	{
		$result = $this->query('SELECT fk_product, fk_entrepot, reel FROM '.MAIN_DB_PREFIX.'product_stock'
			.' WHERE fk_product IN ('.$productIds.') AND fk_entrepot IN ('.$warehouseIds.')');
		$stock = array();
		while ($row = $this->db->fetch_object($result)) {
			$stock[(int) $row->fk_product][(int) $row->fk_entrepot] = (float) $row->reel;
		}
		$this->db->free($result);

		if (!getDolGlobalInt('STOCK_CALCULATE_ON_SHIPMENT') && getDolGlobalInt('STOCK_CALCULATE_ON_SHIPMENT_CLOSE')) {
			// Validated shipments already count against demand, but Dolibarr has not debited their stock yet.
			$sql = 'SELECT ed.fk_entrepot, COALESCE(ed.fk_product, l.fk_product) AS product_id, SUM(ed.qty) AS qty'
				.' FROM '.MAIN_DB_PREFIX.'expeditiondet AS ed'
				.' INNER JOIN '.MAIN_DB_PREFIX.'expedition AS e ON e.rowid = ed.fk_expedition'
				.' LEFT JOIN '.MAIN_DB_PREFIX."commandedet AS l ON l.rowid = ed.fk_elementdet AND ed.element_type = 'commande'"
				.' WHERE e.fk_statut = '.Expedition::STATUS_VALIDATED.' AND e.entity IN ('.getEntity('expedition').')'
				.' AND ed.fk_entrepot IN ('.$warehouseIds.') AND COALESCE(ed.fk_product, l.fk_product) IN ('.$productIds.')'
				.' GROUP BY ed.fk_entrepot, COALESCE(ed.fk_product, l.fk_product)';
			$result = $this->query($sql);
			while ($row = $this->db->fetch_object($result)) {
				$product = (int) $row->product_id;
				$warehouse = (int) $row->fk_entrepot;
				$stock[$product][$warehouse] = ($stock[$product][$warehouse] ?? 0.0) - (float) $row->qty;
			}
			$this->db->free($result);
		}
		return $stock;
	}

	private function query(string $sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			dol_syslog(__METHOD__.': '.$this->db->lasterror(), LOG_ERR);
			throw new RuntimeException('Unable to load order availability');
		}
		return $result;
	}
}
