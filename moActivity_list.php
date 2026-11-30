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

$langs->loadLangs(array('mrpbdepicking@mrpbdepicking', 'mrp', 'products'));

if ($user->socid > 0) {
	accessforbidden();
}
restrictedArea($user, 'mrp');

$file = dol_buildpath('/mrpbdepicking/moActivity_list.php', 1);
$limit = GETPOSTINT('limit') ?: min($conf->liste_limit, MoActivityList::MAX_LIMIT);
$page = GETPOSTISSET('pageplusone') ? GETPOSTINT('pageplusone') - 1 : GETPOSTINT('page');
$page = max(0, $page);
$reset = GETPOSTISSET('button_removefilter') || GETPOSTISSET('button_removefilter_x');
$search = GETPOSTISSET('button_search') || GETPOSTISSET('button_search_x');
if ($reset || $search) {
	$page = 0;
}

$orderSearch = $reset ? '' : GETPOST('search_mo', 'alphanohtml');
$serviceSearch = $reset ? '' : GETPOST('search_service', 'alphanohtml');
$view = $reset || !GETPOSTISSET('search_view') ? 'ready' : GETPOST('search_view', 'aZ09');
$material = $reset || !GETPOSTISSET('search_material') ? 'all' : GETPOST('search_material', 'aZ09');
$selected = $reset || !GETPOSTISSET('search_workstations') ? '' : GETPOST('search_workstations', 'array:int');

$ids = array();
$rows = null;
try {
	if ($selected) {
		$ids = MoActivityList::parseWorkstationIds(implode(',', $selected));
	}
	$rows = (new MoActivityList($db))->fetch($view, $material, $ids, $limit, $page, $orderSearch, $serviceSearch, true);
} catch (InvalidArgumentException $exception) {
	setEventMessages($langs->trans('MrpActivityInvalidFilter'), null, 'errors');
} catch (RuntimeException $exception) {
	setEventMessages($langs->trans('MrpActivityLoadError'), null, 'errors');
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
$params = http_build_query(array(
	'search_mo' => $orderSearch,
	'search_service' => $serviceSearch,
	'search_view' => $view,
	'search_material' => $material,
	'search_workstations' => $ids,
), '', '&');

$form = new Form($db);
$title = $langs->trans('MrpActivityList');
llxHeader('', $title);

print '<form method="POST" id="searchFormList" action="'.dol_escape_htmltag($file).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="page" value="'.$page.'">';
print_barre_liste($title, $page, $file, '&'.$params, '', '', '', count($rows ?? array()), '', 'object_mrp', 0, '', '', $limit);

print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre_filter">';
print '<td><input type="text" class="maxwidth100" name="search_mo" aria-label="'.$langs->trans('ManufacturingOrder').'" value="'.dol_escape_htmltag($orderSearch).'"></td>';
print '<td></td>';
print '<td><input type="text" class="maxwidth150" name="search_service" aria-label="'.$langs->trans('Service').'" value="'.dol_escape_htmltag($serviceSearch).'"></td>';
print '<td>'.Form::multiselectarray('search_workstations', $options, $ids, 0, 0, 'minwidth150', 0, 0, '', '', $langs->transnoentitiesnoconv('Workstation')).'</td>';
print '<td colspan="2"></td>';
print '<td>'.Form::selectarray('search_view', $viewLabels, $view).'</td>';
print '<td>'.Form::selectarray('search_material', array('all' => $langs->transnoentitiesnoconv('All')) + $materialLabels, $material).'</td>';
print '<td class="right">'.$form->showFilterButtons().'</td>';
print '</tr>';

print '<tr class="liste_titre">';
foreach (array('ManufacturingOrder', 'Rank', 'Service', 'Workstation', 'MrpActivityPlannedQty', 'MrpActivityBookedQty', 'Status', 'MrpActivityMaterialStatus', 'DateStartPlannedMo') as $column) {
	print '<th scope="col">'.$langs->trans($column).'</th>';
}
print '</tr>';

foreach (array_slice($rows ?? array(), 0, max(0, $limit)) as $row) {
	$order = $row['manufacturing_order'];
	$service = $row['service'];
	$station = $row['workstation'];
	$productionUrl = DOL_URL_ROOT.'/mrp/mo_production.php?id='.$order['id'];
	print '<tr class="oddeven">';
	print '<td><a href="'.dol_escape_htmltag($productionUrl).'">'.dol_escape_htmltag($order['ref']).'</a></td>';
	print '<td>'.$row['position'].'</td>';
	print '<td>'.dol_escape_htmltag($service['ref'].' – '.$service['label']).'</td>';
	print '<td>'.($station === null ? $langs->trans('MrpActivityUnassigned') : dol_escape_htmltag($station['ref'].' – '.$station['label'])).'</td>';
	print '<td class="right">'.price(price2num($row['planned_qty'], 'MS'), 0, $langs, 0, 0).'</td>';
	print '<td class="right">'.price(price2num($row['booked_qty'], 'MS'), 0, $langs, 0, 0).'</td>';
	print '<td>'.$langs->trans($statusLabels[$row['activity_status']]);
	if ($row['activity_status'] === 'ready' && $row['material_status'] === 'open' && $row['without_material']) {
		print '<br><span class="opacitymedium">'.$langs->trans('MrpActivityWithoutMaterialShort').'</span>';
	}
	print '</td>';
	print '<td>'.dol_escape_htmltag($materialLabels[$row['material_status']]).'</td>';
	print '<td>'.($row['planned_start'] === null ? '' : dol_print_date($row['planned_start'], 'dayhour')).'</td>';
	print '</tr>';
}
if ($rows === array()) {
	print '<tr><td colspan="9" class="opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
}
print '</table>';
print '</div>';
print '</form>';

llxFooter();
$db->close();
