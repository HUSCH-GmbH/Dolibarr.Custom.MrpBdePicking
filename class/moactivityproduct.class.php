<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/product.lib.php';

class MoActivityProduct
{
	private DoliDB $db;
	private ExtraFields $extrafields;
	private array $fields = array();
	private array $extraContext = array();

	public function __construct(DoliDB $db, User $user)
	{
		$this->db = $db;
		$this->extrafields = new ExtraFields($db);
		if (!$user->hasRight('product', 'read')) {
			return;
		}

		$this->fields = array(
			'label' => array('label' => 'ProductLabel'),
			'description' => array('label' => 'Description', 'type' => 'description'),
			'finished' => array('label' => 'Nature', 'type' => 'integer'),
			'weight' => array('label' => 'Weight', 'type' => 'number'),
			'weight_units' => array('label' => 'WeightUnits', 'type' => 'integer'),
			'fk_country' => array('label' => 'Country', 'type' => 'integer'),
			'fk_state' => array('label' => 'State', 'type' => 'integer'),
			'datec' => array('label' => 'DateCreation', 'type' => 'datetime'),
			'tms' => array('label' => 'DateModificationShort', 'type' => 'datetime'),
			'tosell' => array('label' => 'OnSell', 'type' => 'integer'),
			'tobuy' => array('label' => 'OnBuy', 'type' => 'integer'),
			'import_key' => array('label' => 'ImportId'),
		);
		if (getDolGlobalInt('MAIN_LIST_SHOW_REF_EXT')) {
			$this->fields['ref_ext'] = array('label' => 'RefExt');
		}
		if (isModEnabled('barcode')) {
			$this->fields['barcode'] = array('label' => 'Gencod');
		}
		foreach (array('Length', 'Width', 'Height', 'Surface', 'Volume') as $label) {
			$dimension = strtolower($label);
			$disabled = in_array($dimension, array('surface', 'volume'), true) ? strtoupper($dimension) : 'SIZE';
			if (!getDolGlobalInt('PRODUCT_DISABLE_'.$disabled)) {
				$this->fields[$dimension] = array('label' => $label, 'type' => 'number');
				$this->fields[$dimension.'_units'] = array('label' => $label.'Units', 'type' => 'integer');
			}
		}
		if (getDolGlobalInt('PRODUCT_USE_UNITS')) {
			$this->fields['fk_unit'] = array('label' => 'DefaultUnitToShow', 'type' => 'integer');
		}
		if (isModEnabled('productbatch')) {
			$this->fields['tobatch'] = array('label' => 'ManageLotSerial', 'type' => 'integer');
		}
		if (isModEnabled('stock') && $user->hasRight('stock', 'read')) {
			$this->fields['seuil_stock_alerte'] = array('label' => 'StockLimit', 'type' => 'number');
			$this->fields['desiredstock'] = array('label' => 'DesiredStock', 'type' => 'number');
			$this->fields['stockable_product'] = array('label' => 'StockableProduct', 'type' => 'integer');
		}
		$advanced = getDolGlobalInt('MAIN_USE_ADVANCED_PERMS');
		if ((!$advanced || $user->hasRight('product', 'product_advance', 'read_prices'))
			&& !getDolGlobalInt('PRODUIT_MULTIPRICES') && !getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')) {
			$this->fields['price'] = array('label' => 'SellingPriceHT', 'type' => 'price');
			$this->fields['tva_tx'] = array('label' => 'VATRate', 'type' => 'number');
		}
		if ($user->hasRight('fournisseur', 'lire') && (!$advanced || $user->hasRight('product', 'product_advance', 'read_supplier_prices'))) {
			$this->fields['cost_price'] = array('label' => 'CostPrice', 'type' => 'price');
		}
		if (!getDolGlobalInt('PRODUCT_DISABLE_ACCOUNTING')) {
			global $mysoc;
			foreach (array('sell' => 'Sell', 'buy' => 'Buy') as $operation => $label) {
				$this->fields['accountancy_code_'.$operation] = array('label' => 'ProductAccountancy'.$label.'Code');
				if (is_object($mysoc) && isInEEC($mysoc)) {
					$this->fields['accountancy_code_'.$operation.'_intra'] = array('label' => 'ProductAccountancy'.$label.'IntraCode');
				}
				$this->fields['accountancy_code_'.$operation.'_export'] = array('label' => 'ProductAccountancy'.$label.'ExportCode');
			}
		}

		if (getDolGlobalInt('MAIN_EXTRAFIELDS_DISABLED')) {
			return;
		}
		$labels = $this->extrafields->fetch_name_optionals_label('product');
		if ($this->extrafields->error) {
			throw new RuntimeException('Cannot load produced product extra fields');
		}
		$attributes = $this->extrafields->attributes['product'];
		foreach ($labels as $key => $label) {
			$type = $attributes['type'][$key];
			if (in_array($type, array('separate', 'password'), true) || !preg_match('/^[a-zA-Z0-9_]+$/D', $key)) {
				continue;
			}
			$visibility = (int) dol_eval((string) $attributes['list'][$key]);
			$enabled = (string) $attributes['enabled'][$key];
			$permission = (string) $attributes['perms'][$key];
			if (($enabled !== '' && (int) dol_eval($enabled) <= 0)
				|| ($permission !== '' && (int) dol_eval($permission) <= 0)) {
				continue;
			}
			$field = array(
				'label' => $label,
				'langfile' => $attributes['langfile'][$key],
				'type' => $type,
				'extra' => $key,
				'computed' => getDolGlobalInt('MAIN_STORE_COMPUTED_EXTRAFIELDS') ? '' : (string) $attributes['computed'][$key],
			);
			$this->extraContext[$key] = $field;
			if ($visibility && abs($visibility) !== 3) {
				$this->fields['ef.'.$key] = $field;
			}
		}
	}

	public function getColumns(): array
	{
		$columns = array();
		foreach ($this->fields as $key => $field) {
			$columns['product.'.$key] = $field + array('checked' => 0, 'class' => 'tdoverflowmax250');
		}
		return $columns;
	}

	public function getSortExpression(string $column): ?string
	{
		if (!str_starts_with($column, 'product.')) {
			return null;
		}
		$key = substr($column, strlen('product.'));
		$field = $this->fields[$key] ?? null;
		if ($field === null || !empty($field['computed'])) {
			return null;
		}
		$prefix = MAIN_DB_PREFIX;
		if (isset($field['extra'])) {
			return '(SELECT '.$this->extraExpression($field['extra'], $field['type'])
				." FROM {$prefix}product_extrafields pef WHERE pef.fk_object = activities.produced_product_id)";
		}
		if (str_starts_with($key, 'accountancy_code_') && getDolGlobalInt('MAIN_PRODUCT_PERENTITY_SHARED')) {
			global $conf;
			return "(SELECT pe.$key FROM {$prefix}product_perentity pe WHERE pe.fk_product = activities.produced_product_id AND pe.entity = ".((int) $conf->entity).')';
		}
		return "(SELECT p.$key FROM {$prefix}product p WHERE p.rowid = activities.produced_product_id)";
	}

	/**
	 * Load each requested product once per page, regardless of how many activities reference it.
	 * @param array[] $rows
	 * @param string[]|null $columns Enabled web columns, or null for all API fields
	 * @return array[]
	 */
	public function addDetails(array $rows, ?array $columns = null): array
	{
		$fields = $this->fields;
		if ($columns !== null) {
			$visible = array_fill_keys($columns, true);
			$fields = array_filter($fields, static fn (string $key): bool => isset($visible['product.'.$key]), ARRAY_FILTER_USE_KEY);
		}
		if (!$fields) {
			return $rows;
		}
		$ids = array();
		foreach ($rows as $row) {
			if ($row['produced_product'] !== null) {
				$ids[$row['produced_product']['id']] = $row['produced_product']['id'];
			}
		}
		if (!$ids) {
			return $rows;
		}

		$prefix = MAIN_DB_PREFIX;
		$productEntities = getEntity('product');
		$sharedAccounts = false;
		$computed = false;
		$extraExpressions = array();
		$selects = array();
		foreach ($fields as $key => $field) {
			if (isset($field['extra'])) {
				$extraExpressions[$field['extra']] = $this->extraExpression($field['extra'], $field['type']);
				$computed = $computed || $field['computed'] !== '';
			} elseif (str_starts_with($key, 'accountancy_code_') && getDolGlobalInt('MAIN_PRODUCT_PERENTITY_SHARED')) {
				$selects[] = 'pe.'.$key.' AS '.$key;
				$sharedAccounts = true;
			} else {
				$selects[] = 'p.'.$key;
			}
		}
		if ($computed) {
			$selects = array_merge(array('p.*'), $sharedAccounts ? array_filter($selects, static fn ($field) => str_starts_with($field, 'pe.')) : array());
			foreach ($this->extraContext as $key => $field) {
				$extraExpressions[$key] = $this->extraExpression($key, $field['type']);
			}
		} else {
			array_unshift($selects, 'p.rowid');
		}
		foreach ($extraExpressions as $key => $expression) {
			$selects[] = $expression.' AS options_'.$key;
		}

		$sql = 'SELECT '.implode(', ', $selects)." FROM {$prefix}product p";
		if ($extraExpressions) {
			$sql .= " LEFT JOIN {$prefix}product_extrafields pef ON pef.fk_object = p.rowid";
		}
		if ($sharedAccounts) {
			global $conf;
			$sql .= " LEFT JOIN {$prefix}product_perentity pe ON pe.fk_product = p.rowid AND pe.entity = ".((int) $conf->entity);
		}
		$sql .= ' WHERE p.rowid IN ('.implode(',', $ids).') AND p.entity IN ('.$productEntities.') AND p.fk_product_type = '.Product::TYPE_PRODUCT;
		$result = $this->db->query($sql);
		if (!$result) {
			dol_syslog(__METHOD__.': '.$this->db->lasterror(), LOG_ERR);
			throw new RuntimeException('Cannot load produced product details');
		}
		$details = array();
		try {
			while ($record = $this->db->fetch_object($result)) {
				$details[(int) $record->rowid] = $this->readDetails($record, $fields, $computed);
			}
		} finally {
			$this->db->free($result);
		}
		foreach ($rows as &$row) {
			if ($row['produced_product'] !== null && isset($details[$row['produced_product']['id']])) {
				$row['produced_product'] += $details[$row['produced_product']['id']];
			}
		}
		unset($row);
		return $rows;
	}

	private function extraExpression(string $key, string $type): string
	{
		$expression = 'pef.'.$key;
		return in_array($type, array('point', 'multipts', 'linestrg', 'polygon'), true) ? 'ST_AsWKT('.$expression.')' : $expression;
	}

	private function readDetails(stdClass $record, array $fields, bool $computed): array
	{
		$standard = array();
		$options = array();
		foreach ($fields as $key => $field) {
			$type = $field['type'] ?? '';
			if (isset($field['extra'])) {
				$name = 'options_'.$field['extra'];
				$options[$name] = $this->normalize($record->$name, $type);
			} else {
				$standard[$key] = $this->normalize($record->$key, $type);
			}
		}
		if ($computed) {
			$options = array_intersect_key($this->computeOptions($record), $options);
		}
		return array('standard_fields' => (object) $standard, 'extrafields' => (object) $options);
	}

	private function computeOptions(stdClass $record): array
	{
		$product = new Product($this->db);
		$product->setVarsFromFetchObj($record);
		$properties = get_object_vars($product);
		foreach (get_object_vars($record) as $key => $value) {
			if (!isset($product->fields[$key]) && array_key_exists($key, $properties)) {
				$product->$key = $value;
			}
		}
		$product->type = (int) $record->fk_product_type;
		$product->status = (int) ($record->tosell ?? 0);
		$product->status_buy = (int) ($record->tobuy ?? 0);
		foreach ($this->extraContext as $key => $field) {
			$name = 'options_'.$key;
			$product->array_options[$name] = $this->normalize($record->$name, $field['type']);
		}

		global $objectoffield;
		$previous = $objectoffield;
		$objectoffield = $product;
		try {
			foreach ($this->extraContext as $key => $field) {
				if ($field['computed'] !== '') {
					$value = dol_eval($field['computed'], 1, 1, '2');
					if (is_string($value) && (str_starts_with($value, 'Bad string syntax to evaluate') || str_starts_with($value, 'Bad call of dol_eval'))) {
						throw new RuntimeException('Cannot calculate produced product extra fields');
					}
					$product->array_options['options_'.$key] = $value;
				}
			}
		} finally {
			$objectoffield = $previous;
		}
		return $product->array_options;
	}

	private function normalize($value, string $type)
	{
		if ($value === null) {
			return null;
		}
		return match ($type) {
			'datetime', 'date', 'timestamp' => $value === '' ? null : $this->db->jdate($value),
			'int', 'integer' => (int) $value,
			'number', 'price', 'double' => (float) $value,
			default => $value,
		};
	}

	public function render(string $key, array $field, array $product): string
	{
		global $langs;
		if (isset($field['extra'])) {
			$extra = $field['extra'];
			$value = $product['extrafields']->{'options_'.$extra} ?? null;
			return $value === null ? '' : $this->extrafields->showOutputField($extra, $value, '', 'product', $langs, null, 'list');
		}

		$key = substr($key, strlen('product.'));
		$value = $product['standard_fields']->$key ?? null;
		if ($value === null || $value === '') {
			return '';
		}
		if (str_ends_with($key, '_units')) {
			$dimension = str_replace(array('width', 'height'), 'length', substr($key, 0, -6));
			return dol_escape_htmltag(measuring_units_string((int) $value, $dimension));
		}
		if ($key === 'finished') {
			$article = new Product($this->db);
			$article->finished = (int) $value;
			return $article->getLibFinished();
		}
		return match ($key) {
			'fk_country' => getCountry((int) $value),
			'fk_state' => getState((int) $value),
			'fk_unit' => dol_escape_htmltag(measuring_units_string(null, '', (int) $value)),
			'datec', 'tms' => dol_print_date($value, 'dayhour'),
			'tosell', 'tobuy', 'tobatch', 'stockable_product' => yn($value),
			'description' => dol_escape_htmltag(dolGetFirstLineOfText(dol_string_nohtmltag($value), 2)),
			'price', 'cost_price' => price($value),
			'tva_tx' => vatrate($value, true),
			default => dol_escape_htmltag((string) $value),
		};
	}
}
