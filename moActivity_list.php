<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

$res = 0;
if (!empty($_SERVER['CONTEXT_DOCUMENT_ROOT']) && is_file($_SERVER['CONTEXT_DOCUMENT_ROOT'].'/main.inc.php')) {
	$res = include $_SERVER['CONTEXT_DOCUMENT_ROOT'].'/main.inc.php';
}
if (!$res && is_file(__DIR__.'/../../main.inc.php')) {
	$res = include __DIR__.'/../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/workstation/class/workstation.class.php';
require_once __DIR__.'/class/moactivitylist.class.php';
require_once __DIR__.'/class/moactivityproduct.class.php';

$langs->loadLangs(array('mrpbdepicking@mrpbdepicking', 'mrp', 'products', 'stocks', 'companies', 'productbatch'));

if ($user->socid > 0) {
	accessforbidden();
}
restrictedArea($user, 'mrp');

$file = dol_buildpath('/mrpbdepicking/moActivity_list.php', 1);
$contextpage = 'moactivitylist';
$action = 'list';
$limit = max(1, min(GETPOSTINT('limit') ?: $conf->liste_limit, MoActivityList::MAX_LIST_LIMIT));
$sortfield = GETPOST('sortfield', 'aZ09');
$sortorder = strtoupper(GETPOST('sortorder', 'aZ09')) === 'DESC' ? 'DESC' : 'ASC';
$page = GETPOSTISSET('pageplusone') ? GETPOSTINT('pageplusone') - 1 : GETPOSTINT('page');
$page = max(0, $page);
$reset = GETPOSTISSET('button_removefilter') || GETPOSTISSET('button_removefilter_x');
$search = GETPOSTISSET('button_search') || GETPOSTISSET('button_search_x');
$limitChanged = GETPOSTISSET('limitold') && $limit !== GETPOSTINT('limitold');
if ($reset || $search || $limitChanged) {
	$page = 0;
}

$orderSearch = $reset ? '' : GETPOST('search_mo', 'alphanohtml');
$serviceSearch = $reset ? '' : GETPOST('search_service', 'alphanohtml');
$view = $reset || !GETPOSTISSET('search_view') ? 'ready' : GETPOST('search_view', 'aZ09');
$material = $reset || !GETPOSTISSET('search_material') ? 'all' : GETPOST('search_material', 'aZ09');
$selected = $reset ? array() : GETPOST('search_workstations', 'array:int');

$arrayfields = array(
	'mo_ref' => array('label' => 'ManufacturingOrder', 'checked' => 1, 'class' => 'nowraponall'),
	'produced_product_ref' => array('label' => 'ProductRef', 'checked' => 1, 'class' => 'nowraponall'),
	'line_position' => array('label' => 'Rank', 'checked' => 1, 'class' => 'right'),
	'service_ref' => array('label' => 'Service', 'checked' => 1, 'class' => ''),
	'workstation_ref' => array('label' => 'Workstation', 'checked' => 1, 'class' => ''),
	'planned_qty' => array('label' => 'MrpActivityPlannedQty', 'checked' => 1, 'class' => 'right'),
	'booked_qty' => array('label' => 'MrpActivityBookedQty', 'checked' => 1, 'class' => 'right'),
	'activity_status' => array('label' => 'Status', 'checked' => 1, 'class' => ''),
	'material_status' => array('label' => 'MrpActivityMaterialStatus', 'checked' => 1, 'class' => ''),
	'date_start_planned' => array('label' => 'DateStartPlannedMo', 'checked' => 1, 'class' => 'center nowraponall'),
	'date_end_planned' => array('label' => 'DateEndPlannedMo', 'checked' => 1, 'class' => 'center nowraponall'),
);

include DOL_DOCUMENT_ROOT.'/core/actions_changeselectedfields.inc.php';

$form = new Form($db);
$actionsLeft = getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN');
$canReadProduct = $user->hasRight('product', 'read');
$productFields = null;
try {
	$productFields = new MoActivityProduct($db, $user);
	$arrayfields += $productFields->getColumns();
} catch (RuntimeException $exception) {
	setEventMessages($langs->trans('MrpActivityProductLoadError'), null, 'errors');
}
if (!in_array($sortfield, MoActivityList::SORT_FIELDS, true) && $productFields?->getSortExpression($sortfield) === null) {
	$sortfield = 'date_start_planned';
}
$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $contextpage, $actionsLeft);
$columns = array_filter($arrayfields, static fn ($field) => !empty($field['checked']));
$actionColumn = array('actions' => array('class' => 'center maxwidthsearch'));
$columns = $actionsLeft ? $actionColumn + $columns : $columns + $actionColumn;

$ids = array();
$rows = null;
$total = '';
try {
	if ($selected) {
		$ids = MoActivityList::parseWorkstationIds(implode(',', $selected));
	}
	$list = (new MoActivityList($db))->fetchListPage($view, $material, $ids, $limit, $page, $orderSearch, $serviceSearch, $sortfield, $sortorder, $productFields);
	$rows = $list['rows'];
	$total = $list['total'];
	$page = $list['page'];
} catch (InvalidArgumentException $exception) {
	setEventMessages($langs->trans('MrpActivityInvalidFilter'), null, 'errors');
} catch (RuntimeException $exception) {
	setEventMessages($langs->trans('MrpActivityLoadError'), null, 'errors');
}
if ($rows !== null && $productFields !== null) {
	try {
		$visibleRows = $productFields->addDetails(array_slice($rows, 0, $limit), array_keys($columns));
		$rows = array_replace($rows, $visibleRows);
	} catch (RuntimeException $exception) {
		setEventMessages($langs->trans('MrpActivityProductLoadError'), null, 'errors');
	}
}

$workstation = new Workstation($db);
$workstations = $workstation->fetchAll('ASC', 't.ref', 0);
$options = array();
if ($workstations === -1) {
	setEventMessages($langs->trans('MrpActivityWorkstationsLoadError'), null, 'errors');
} else {
	foreach ($workstations as $station) {
		$options[$station->id] = dol_string_nohtmltag($station->ref.' – '.$station->label, 1, 'UTF-8', 1);
	}
}

$viewLabels = array(
	'ready' => $langs->transnoentitiesnoconv('MrpActivityReady'),
	'next' => $langs->transnoentitiesnoconv('MrpActivityNextPerOrder'),
	'all' => $langs->transnoentitiesnoconv('MrpActivityAll'),
);
$materialLabels = array(
	'complete' => $langs->transnoentitiesnoconv('MrpActivityMaterialComplete'),
	'open' => $langs->transnoentitiesnoconv('MrpActivityMaterialOpen'),
	'not_required' => $langs->transnoentitiesnoconv('MrpActivityMaterialNotRequired'),
);
$statusLabels = array(
	'ready' => 'MrpActivityReady',
	'waiting_predecessor' => 'MrpActivityWaitingPredecessor',
	'waiting_material' => 'MrpActivityWaitingMaterial',
	'completed' => 'MrpActivityCompleted',
);
$filters = array(
	'mo_ref' => array('search_mo' => $orderSearch),
	'service_ref' => array('search_service' => $serviceSearch),
	'workstation_ref' => array('search_workstations' => $ids),
	'activity_status' => array('search_view' => $view),
	'material_status' => array('search_material' => $material),
);
$param = '&'.http_build_query(array('limit' => $limit) + array_merge(...array_values($filters)), '', '&');

$title = $langs->trans('MrpActivityList');
llxHeader('', $title);

print '<form method="POST" id="searchFormList" action="'.dol_escape_htmltag($file).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="action" value="list">';
print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';
print '<input type="hidden" name="page" value="'.$page.'">';
print '<input type="hidden" name="limitold" value="'.$limit.'">';
foreach (array_diff_key($filters, $columns) as $filter) {
	foreach ($filter as $name => $values) {
		if (is_array($values)) {
			$name .= '[]';
		}
		foreach ((array) $values as $value) {
			print '<input type="hidden" name="'.$name.'" value="'.dol_escape_htmltag((string) $value).'">';
		}
	}
}
print_barre_liste($title, $page, $file, $param, $sortfield, $sortorder, '', count($rows ?? array()), $total, 'object_mrp', 0, '', '', $limit, 0, 0, 1);

print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste">';
print '<tr class="liste_titre">';
foreach ($columns as $key => $field) {
	$filter = match ($key) {
		'actions' => $form->showFilterButtons($actionsLeft ? 'left' : ''),
		'mo_ref' => '<input type="text" class="flat maxwidth100" name="search_mo" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ManufacturingOrder')).'" value="'.dol_escape_htmltag($orderSearch).'">',
		'service_ref' => '<input type="text" class="flat maxwidth150" name="search_service" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Service')).'" value="'.dol_escape_htmltag($serviceSearch).'">',
		'workstation_ref' => Form::multiselectarray('search_workstations', $options, $ids, 0, 0, 'minwidth150', 0, 0, '', '', $langs->transnoentitiesnoconv('Workstation')),
		'activity_status' => Form::selectarray('search_view', $viewLabels, $view),
		'material_status' => Form::selectarray('search_material', array('all' => $langs->transnoentitiesnoconv('All')) + $materialLabels, $material),
		default => '',
	};
	print '<td class="liste_titre '.$field['class'].'">'.$filter.'</td>';
}
print '</tr>';

print '<tr class="liste_titre">';
foreach ($columns as $key => $field) {
	if ($key === 'actions') {
		print getTitleFieldOfList($selectedfields, 0, $file, '', '', '', '', '', '', $field['class'].' ');
	} else {
		$sortable = in_array($key, MoActivityList::SORT_FIELDS, true) || $productFields?->getSortExpression($key) !== null;
		print getTitleFieldOfList($field['label'], 0, $file, $sortable ? $key : '', '', $param, '', $sortfield, $sortorder, $field['class'].' ');
	}
}
print '</tr>';

$mo = new Mo($db);
$article = new Product($db);
$moLinks = array();
$articleLinks = array();
foreach (array_slice($rows ?? array(), 0, $limit) as $row) {
	$order = $row['manufacturing_order'];
	$service = $row['service'];
	$station = $row['workstation'];
	$produced = $row['produced_product'];
	if (isset($columns['mo_ref']) && !isset($moLinks[$order['id']])) {
		$mo->id = $order['id'];
		$mo->ref = dol_escape_htmltag($order['ref']);
		$mo->label = $order['label'] === null ? null : dol_escape_htmltag($order['label']);
		$mo->status = $order['status'];
		$mo->qty = $order['qty'];
		$moLinks[$order['id']] = $mo->getNomUrl(1, 'production');
	}
	if (isset($columns['produced_product_ref']) && $produced !== null && $canReadProduct && !isset($articleLinks[$produced['id']])) {
		$article->id = $produced['id'];
		$article->ref = $produced['ref'];
		$article->label = dol_escape_htmltag($produced['label']);
		$article->status = $produced['tosell'];
		$article->status_buy = $produced['tobuy'];
		$article->stockable_product = $produced['stockable_product'];
		$article->barcode = dol_escape_htmltag($produced['barcode'] ?? '');
		$article->status_batch = $produced['tobatch'];
		$article->sell_or_eat_by_mandatory = $produced['sell_or_eat_by_mandatory'];
		$articleLinks[$produced['id']] = $article->getNomUrl(1);
	}
	$status = $langs->trans($statusLabels[$row['activity_status']]);
	if ($row['activity_status'] === 'ready' && $row['material_status'] === 'open' && $row['without_material']) {
		$status .= '<br><span class="opacitymedium">'.$langs->trans('MrpActivityWithoutMaterialShort').'</span>';
	}

	print '<tr class="oddeven">';
	foreach ($columns as $key => $field) {
		$value = match ($key) {
			'mo_ref' => $moLinks[$order['id']],
			'produced_product_ref' => $produced === null ? '' : ($articleLinks[$produced['id']] ?? dol_escape_htmltag($produced['ref'])),
			'line_position' => $row['position'],
			'service_ref' => dol_escape_htmltag($service['ref'].' – '.$service['label']),
			'workstation_ref' => $station === null ? $langs->trans('MrpActivityUnassigned') : dol_escape_htmltag($station['ref'].' – '.$station['label']),
			'planned_qty', 'booked_qty' => price(price2num($row[$key], 'MS'), 0, $langs, 0, 0),
			'activity_status' => $status,
			'material_status' => dol_escape_htmltag($materialLabels[$row['material_status']]),
			'date_start_planned' => $row['planned_start'] === null ? '' : dol_print_date($row['planned_start'], 'dayhour'),
			'date_end_planned' => $row['planned_end'] === null ? '' : dol_print_date($row['planned_end'], 'dayhour'),
			default => $produced === null || $productFields === null || !str_starts_with($key, 'product.') ? '' : $productFields->render($key, $field, $produced),
		};
		print '<td class="'.$field['class'].'">'.$value.'</td>';
	}
	print '</tr>';
}
if ($rows === array()) {
	print '<tr><td colspan="'.count($columns).'" class="opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
}
print '</table>';
print '</div>';
print '</form>';

llxFooter();
$db->close();
