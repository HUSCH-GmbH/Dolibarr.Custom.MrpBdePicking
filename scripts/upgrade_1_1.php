<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}
if (getenv('MRPBDEPICKING_APPLY_UPGRADE_1_1') !== '1' || count($argv) !== 2
	|| !filter_var($argv[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)))) {
	throw new RuntimeException('Run the upgrade explicitly with the target entity ID.');
}

$documentRoot = getenv('DOLIBARR_DOCUMENT_ROOT');
if (!$documentRoot || !is_file($documentRoot.'/master.inc.php')) {
	throw new RuntimeException('Set DOLIBARR_DOCUMENT_ROOT to the verified htdocs directory.');
}
require_once $documentRoot.'/master.inc.php';
require_once __DIR__.'/../core/modules/modMrpBdePicking.class.php';

if ((int) $argv[1] !== (int) $conf->entity || !isModEnabled('mrpbdepicking')) {
	throw new RuntimeException('The runtime entity must match the requested entity and MrpBdePicking must be enabled.');
}

$module = new modMrpBdePicking($db);
if ($module->installActivityExtraField() <= 0 || $module->updateActivityExtraFieldVisibility() <= 0
	|| $module->installWarehouseExtraField() <= 0
	|| $module->installPickingPointExtraField() <= 0) {
	throw new RuntimeException($module->error);
}
if ($module->installPinTable() <= 0) {
	throw new RuntimeException('Could not install the BDE PIN table.');
}
foreach ($module->tabs as $index => $tab) {
	if (dolibarr_set_const($db, $module->const_name.'_TABS_'.$index, $tab, 'chaine', 0, '', $conf->entity) <= 0) {
		throw new RuntimeException('Could not register the BDE PIN profile tab.');
	}
}
if (dolibarr_set_const($db, $module->const_name.'_HOOKS', json_encode($module->module_parts['hooks']['data'], JSON_THROW_ON_ERROR), 'chaine', 0, '', $conf->entity) <= 0) {
	throw new RuntimeException('Could not register the manufacturing production hooks.');
}
if (dolibarr_set_const($db, $module->const_name.'_TRIGGERS', (string) $module->module_parts['triggers'], 'chaine', 0, '', $conf->entity) <= 0) {
	throw new RuntimeException('Could not register the manufacturing order triggers.');
}

$module->menu = array_filter($module->menu, static fn ($entry) => $entry['leftmenu'] === 'mrpbdepicking_activities');
if (count($module->menu) !== 1) {
	throw new RuntimeException('Activity menu definition missing or ambiguous.');
}

$menu = reset($module->menu);
$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX."menu WHERE menu_handler = 'all'";
$sql .= " AND module = 'mrpbdepicking' AND entity = ".((int) $conf->entity);
$sql .= " AND url = '".$db->escape($menu['url'])."'";
$result = $db->query($sql);
if (!$result) {
	throw new RuntimeException($db->lasterror());
}
$menuExists = (bool) $db->fetch_object($result);
$db->free($result);
if (!$menuExists && $module->insert_menus() !== 0) {
	throw new RuntimeException($module->error);
}

$db->close();
print "MrpBdePicking 1.1: activity menu, activity, warehouse and picking point extra fields, BDE PIN profile, manufacturing hooks and triggers installed.\n";
