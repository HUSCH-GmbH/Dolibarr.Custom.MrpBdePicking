<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('DOL_DOCUMENT_ROOT', getenv('DOLIBARR_DOCUMENT_ROOT') ?: dirname(__DIR__, 4));
define('DOL_URL_ROOT', '');
define('MAIN_DB_PREFIX', 'llx_');

require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/conf.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/translate.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/db/sqlite3.class.php';
require_once DOL_DOCUMENT_ROOT.'/includes/restler/framework/Luracast/Restler/RestException.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once dirname(__DIR__, 2).'/class/api_mrpbdepicking.class.php';

class PickingLinesTestDatabase extends DoliDBSqlite3
{
    public function __construct()
    {
        $this->db = new SQLite3(':memory:');
        $this->db->enableExceptions(true);
    }

    public function num_rows($resultset)
    {
        $count = 0;
        while ($resultset->fetchArray(SQLITE3_NUM) !== false) {
            $count++;
        }
        $resultset->reset();
        return $count;
    }
}

function checkPickingLines($expected, $actual, $scenario)
{
    if ($expected !== $actual) {
        throw new RuntimeException($scenario.': expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
}

function checkPickingLinesStatus($expected, callable $call)
{
    try {
        $call();
    } catch (\Luracast\Restler\RestException $exception) {
        checkPickingLines($expected, $exception->getCode(), 'HTTP status');
        return;
    }
    throw new RuntimeException('Expected HTTP status '.$expected);
}

$conf = new Conf();
$conf->entity = 1;
$conf->modules['mrp'] = 'mrp';
$conf->file->dol_document_root = array(DOL_DOCUMENT_ROOT);
$conf->global->MAIN_MAX_DECIMALS_STOCK = 6;
$langs = new Translate('', $conf);
$db = new PickingLinesTestDatabase();
$extrafields = (object) array('attributes' => array('mrp_mo' => array('loaded' => true)));
$user = new User($db);
$user->rights->mrp = (object) array('read' => true);
DolibarrApiAccess::$user = $user;

$orderColumns = array('rowid INTEGER PRIMARY KEY', 'entity INTEGER', 'fk_warehouse INTEGER');
foreach ((new Mo($db))->fields as $field => $definition) {
    if (!in_array($field, array('rowid', 'entity', 'fk_warehouse'), true)) {
        $orderColumns[] = $field.($field === 'status' || $field === 'fk_product' ? ' INTEGER' : '');
    }
}
$db->query('CREATE TABLE llx_mrp_mo ('.implode(', ', $orderColumns).')');
$db->query('CREATE TABLE llx_product (rowid INTEGER PRIMARY KEY, ref TEXT, fk_default_warehouse INTEGER)');
$db->query('CREATE TABLE llx_product_stock (fk_product INTEGER, fk_entrepot INTEGER, reel REAL, UNIQUE (fk_product, fk_entrepot))');
$db->query('CREATE TABLE llx_mrp_production (rowid INTEGER PRIMARY KEY, fk_mo INTEGER, fk_product INTEGER, fk_warehouse INTEGER, qty REAL, role TEXT, fk_mrp_production INTEGER)');
$db->query("INSERT INTO llx_product VALUES (10, 'MATERIAL-A', 1), (20, 'MATERIAL-B', 1), (30, 'MADE-PRODUCT', NULL)");
$db->query('INSERT INTO llx_product_stock VALUES (10, 1, 0.125), (10, 3, 10), (20, 1, 0), (20, 3, 4)');
$db->query("INSERT INTO llx_mrp_mo (rowid, entity, status, fk_warehouse, fk_product, ref) VALUES
    (1, 1, 1, 3, 30, 'MO-VALIDATED'), (2, 1, 2, NULL, 30, 'MO-IN-PROGRESS'),
    (3, 1, 3, NULL, 30, 'MO-COMPLETED'), (4, 1, 9, NULL, 30, 'MO-CANCELED'),
    (5, 1, 0, NULL, 30, 'MO-DRAFT'), (6, 2, 1, NULL, 30, 'MO-OTHER-ENTITY')");
$db->query("INSERT INTO llx_mrp_production VALUES
    (11, 1, 10, 2, 1, 'toconsume', NULL), (12, 1, 10, NULL, 0.5, 'toconsume', NULL),
    (13, 1, 10, 1, 1, 'toconsume', NULL), (14, 1, 20, NULL, 2, 'toconsume', NULL),
    (15, 2, 10, NULL, 0.000001, 'toconsume', NULL), (16, 2, 30, NULL, 1, 'toproduce', NULL),
    (17, 1, 30, NULL, 1, 'toconsume', NULL),
    (21, 3, 10, NULL, 0.3, 'toconsume', NULL), (22, 3, 10, NULL, 1, 'toconsume', NULL),
    (23, 3, 10, NULL, 0.5, 'toconsume', NULL), (24, 4, 10, NULL, 1, 'toconsume', NULL),
    (25, 5, 10, NULL, 1, 'toconsume', NULL), (26, 6, 10, NULL, 1, 'toconsume', NULL),
    (31, 1, 10, 1, 0.5, 'consumed', 12), (32, 1, 10, 1, 0.25, 'consumed', 13),
    (33, 3, 10, 1, 0.1, 'consumed', 21), (34, 3, 10, 3, 0.2, 'consumed', 21),
    (35, 3, 10, 1, 0.25, 'consumed', 22), (36, 3, 10, 1, 0.500001, 'consumed', 23),
    (37, 4, 10, 1, 1, 'consumed', 24)");

$api = new MrpBdePicking();
$active = $api->getMoPickingLines(mode: 'active');
checkPickingLines($active == $api->getMoPickingLines(), true, 'Default equals active');
checkPickingLines(array(11, 12, 13, 14, 17, 15), array_column($active, 'molinerowid'), 'Active');
checkPickingLines(array(13, 15), array_column($api->getMoPickingLines(mode: 'actionable'), 'molinerowid'), 'Actionable');
checkPickingLines(array(11, 12, 13, 14, 17, 15, 21), array_column($api->getMoPickingLines(mode: 'all'), 'molinerowid'), 'All');
checkPickingLines(array(1.0, 0.0, 0.75, 2.0, 1.0, 0.000001), array_column($active, 'qtytoconsum'), 'Remaining quantities');
checkPickingLines(array(2, 1, 1, 1, null, 1), array_column($active, 'warehousetoconsume'), 'Picking warehouse');

$productFilter = '(t.consumableproductrowid:=:10)';
$pageIds = array();
foreach (array(0, 1, 2) as $page) {
    $rows = $api->getMoPickingLines('t.ref', 'ASC', 2, $page, $productFilter, 'all');
    $pageIds[] = array_column($rows, 'molinerowid');
}
checkPickingLines(array(array(21, 15), array(11, 12), array(13)), $pageIds, 'Filtered, sorted pages');
checkPickingLines(array(13, 15), array_column($api->getMoPickingLines(sqlfilters: $productFilter, mode: 'actionable'), 'molinerowid'), 'Actionable product filter');
checkPickingLinesStatus(404, fn () => $api->getMoPickingLines(sqlfilters: '(t.consumableproductrowid:=:20)', mode: 'actionable'));
checkPickingLinesStatus(400, fn () => $api->getMoPickingLines(mode: 'unknown'));
checkPickingLinesStatus(400, fn () => $api->getMoPickingLines(mode: ''));
checkPickingLinesStatus(400, fn () => $api->getMoPickingLines(mode: 'orderOverview'));

$conf->global->STOCK_CONSUMPTION_FROM_MANUFACTURING_WAREHOUSE = '1';
checkPickingLines(array(13, 14, 15), array_column($api->getMoPickingLines(mode: 'actionable'), 'molinerowid'), 'Manufacturing warehouse setting');
$user->rights->mrp->read = false;
checkPickingLinesStatus(401, fn () => $api->getMoPickingLines());

echo "mopickinglines: OK\n";

$user->rights->mrp->read = true;
$db->query('ALTER TABLE llx_product ADD fk_product_type INTEGER');
$db->query('ALTER TABLE llx_product ADD label TEXT');
$db->query('ALTER TABLE llx_product ADD entity INTEGER DEFAULT 1');
$db->query('ALTER TABLE llx_product ADD tosell INTEGER');
$db->query('ALTER TABLE llx_product ADD tobuy INTEGER');
$db->query('ALTER TABLE llx_product ADD stockable_product INTEGER DEFAULT 1');
$db->query('ALTER TABLE llx_product ADD barcode TEXT');
$db->query('ALTER TABLE llx_product ADD tobatch INTEGER DEFAULT 0');
$db->query('ALTER TABLE llx_product ADD sell_or_eat_by_mandatory INTEGER DEFAULT 0');
$db->query('ALTER TABLE llx_mrp_production ADD position INTEGER');
$db->query('ALTER TABLE llx_mrp_production ADD fk_default_workstation INTEGER');
$db->query('ALTER TABLE llx_mrp_production ADD disable_stock_change INTEGER DEFAULT 0');
$db->query('CREATE TABLE llx_mrp_mo_extrafields (fk_object INTEGER PRIMARY KEY)');
$db->query('CREATE TABLE llx_projet (rowid INTEGER PRIMARY KEY, entity INTEGER, ref TEXT, title TEXT)');
$db->query("CREATE TABLE llx_extrafields (rowid INTEGER PRIMARY KEY, name, label, type, size, elementtype, fieldunique, fieldrequired,
	param, pos, alwayseditable, emptyonclone, perms, langs, list, printable, showintooltip, totalizable, fielddefault, fieldcomputed,
	entity, enabled, help, aiprompt, css, cssview, csslist, hidden, personal_data)");
$db->query('CREATE TABLE llx_product_extrafields (fk_object INTEGER PRIMARY KEY, mrpbdepicking_without_material INTEGER)');
$db->query('CREATE TABLE llx_workstation_workstation (rowid INTEGER PRIMARY KEY, entity INTEGER, ref TEXT, label TEXT)');
$db->query("INSERT INTO llx_workstation_workstation VALUES (4, 1, 'PREP', 'Preparation'), (7, 1, 'SLS', 'Laser sintering'), (8, 2, 'OTHER', 'Other entity')");
$db->query("INSERT INTO llx_product (rowid, ref, fk_product_type, label) VALUES
	(40, 'POWDER', 0, 'Powder'), (41, 'NON-STOCK', 0, 'Non-stock material'),
	(50, '000_SLS_Ruest', 1, 'Lasersintern rüsten'), (51, 'SLS', 1, 'Lasersintern')");
$db->query('INSERT INTO llx_product_stock VALUES (40, 3, 1), (41, 3, 5), (50, 3, 4), (51, 3, 4)');
$db->query('INSERT INTO llx_product_extrafields VALUES (50, 1)');
$db->query("INSERT INTO llx_mrp_mo (rowid, entity, status, mrptype, ref, date_start_planned) VALUES
	(101, 1, 1, 0, 'MO2611-0018', '2026-11-30 09:00:00'),
	(102, 1, 2, 0, 'MO-WITHOUT-MATERIAL', NULL),
	(103, 1, 3, 0, 'MO-PRODUCED', NULL), (104, 2, 1, 0, 'MO-OTHER-ENTITY', NULL),
	(105, 1, 0, 0, 'MO-DRAFT', NULL), (106, 1, 9, 0, 'MO-CANCELED', NULL),
	(107, 1, 1, 1, 'MO-DISASSEMBLY', NULL)");
$db->query("UPDATE llx_product SET fk_product_type = 0, label = 'Fertigteil', stockable_product = 0 WHERE rowid = 30");
$db->query('UPDATE llx_product SET fk_product_type = 0 WHERE rowid IN (10, 20)');
$db->query("INSERT INTO llx_product (rowid, ref, label, fk_product_type, entity) VALUES (31, 'OTHER-PRODUCT', 'Other entity', 0, 2)");
$db->query("UPDATE llx_mrp_mo SET fk_product = 30, date_end_planned = '2026-12-01 15:00:00' WHERE rowid = 101");
$db->query('UPDATE llx_mrp_mo SET fk_product = 31 WHERE rowid = 102');
$db->query("INSERT INTO llx_mrp_production
	(rowid, fk_mo, fk_product, qty, role, fk_mrp_production, position, fk_default_workstation, disable_stock_change) VALUES
	(111, 101, 50, 1, 'toconsume', NULL, 10, 4, 1),
	(112, 101, 40, 2, 'toconsume', NULL, 15, NULL, 0),
	(113, 101, 51, 1, 'toconsume', NULL, 20, 7, 1),
	(114, 101, 50, 1, 'toconsume', NULL, 20, 7, 1),
	(115, 101, 41, 5, 'toconsume', NULL, 30, NULL, 1),
	(121, 102, 51, 1, 'toconsume', NULL, 10, 8, 0),
	(130, 103, 51, 1, 'toconsume', NULL, 10, 7, 1),
	(131, 104, 51, 1, 'toconsume', NULL, 10, 8, 1),
	(132, 105, 51, 1, 'toconsume', NULL, 10, 7, 1),
	(133, 106, 51, 1, 'toconsume', NULL, 10, 7, 1),
	(134, 107, 51, 1, 'toconsume', NULL, 10, 7, 1),
	(142, 101, 40, 1.5, 'consumed', 112, 0, NULL, 0),
	(143, 104, 50, 10, 'consumed', 111, 0, NULL, 0)");
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role) VALUES (150, 101, 30, 2, 'toproduce')");

$orderStatuses = static function (string $ref) use ($api): array {
    $orders = $api->getMoBdeObjects(sqlfilters: "(t.ref:=:'".$ref."')");
    return array($orders[0]->status_can_picking, $orders[0]->status_can_produce);
};
checkPickingLines(array(1, 1), $orderStatuses('MO2611-0018'), 'Open material with stock and a ready setup are independent');
checkPickingLines(array(0, 1), $orderStatuses('MO-WITHOUT-MATERIAL'), 'A service with stock can be ready but never pickable');
checkPickingLines(array(0, 0), $orderStatuses('MO-COMPLETED'), 'A completed order cannot be picked even if it has open material and stock');

$produceableFilter = '(1:=:1) AND (readiness.status_can_produce:=:1) AND (t.status:in:1,2)';
checkPickingLines(array(102), array_column($api->getMoBdeObjects(limit: 1, page: 1, sqlfilters: $produceableFilter), 'id'), 'Production filter is applied before the page offset');
checkPickingLines(array(101), array_column($api->getMoBdeObjects(sqlfilters: $produceableFilter.' AND (xl.status_can_picking:=:1)'), 'id'), 'Production and picking filters can be combined');
checkPickingLines(array(), $api->getMoBdeObjects(limit: 1, page: 2, sqlfilters: $produceableFilter), 'An empty filtered page returns an empty list');

checkPickingLines(array(111, 121), array_column($api->getMoActivities(view: 'ready'), 'id'), 'Unbooked setup with a material exception is ready');
checkPickingLines(array(), $api->getMoActivities(workstation_ids: '7', view: 'next'), 'Unbooked predecessor at another workstation still blocks');
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, fk_mrp_production) VALUES (141, 101, 50, 0.5, 'consumed', 111)");
checkPickingLines(array(1, 0), $orderStatuses('MO2611-0018'), 'Unpicked material blocks the next regular activity');

$all = $api->getMoActivities();
checkPickingLines(array(111, 113, 114, 121), array_column($all, 'id'), 'Active manufacturing activities only, ordered by order and position');
checkPickingLines(array('completed', 'waiting_material', 'waiting_predecessor', 'ready'), array_column($all, 'activity_status'), 'Partial setup completes and releases only its immediate successor for the sequence');
checkPickingLines(array('open', 'open', 'open', 'not_required'), array_column($all, 'material_status'), 'Material is based on the entire order and independent from the exception');
checkPickingLines(array('id' => 4, 'ref' => 'PREP', 'label' => 'Preparation'), $all[0]['workstation'], 'Workstation response');
checkPickingLines(null, $all[3]['workstation'], 'Workstations are scoped to the current entity');
checkPickingLines(0.5, $all[0]['booked_qty'], 'Only consumption records for the same order and position count');
checkPickingLines(array('id' => 30, 'ref' => 'MADE-PRODUCT', 'label' => 'Fertigteil'), $all[0]['produced_product'], 'Produced product is selected from the order, never from the activity service');
checkPickingLines($db->jdate('2026-12-01 15:00:00'), $all[0]['planned_end'], 'Scheduled end comes from the manufacturing order');
checkPickingLines(null, $all[3]['planned_end'], 'A missing scheduled end stays null');
checkPickingLines(null, $all[3]['produced_product'], 'A product of another entity is not exposed and the activity remains listed');
checkPickingLines(array(111, 113, 114), array_column($api->getMoActivities(workstation_ids: '7,4,7'), 'id'), 'Filter by any selected workstation without duplicates');
checkPickingLines(array(121), array_column($api->getMoActivities(material: 'not_required'), 'id'), 'No material required filter');
checkPickingLines(array(114), array_column($api->getMoActivities(workstation_ids: '4,7', limit: 2, page: 1), 'id'), 'Pagination runs after filtering');
checkPickingLines(array(), $api->getMoActivities(workstation_ids: '999'), 'Valid workstation filter without matches');
checkPickingLines(array(), $api->getMoActivities(workstation_ids: '8'), 'A workstation in another entity cannot match');

checkPickingLines(array(113, 121), array_column($api->getMoActivities(view: 'next'), 'id'), 'Next includes the activity waiting for material');
checkPickingLines('waiting_material', $api->getMoActivities(view: 'next')[0]['activity_status'], 'A regular activity still needs fully picked material');
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, fk_mrp_production) VALUES (145, 101, 40, 0.4999999, 'consumed', 112)");
checkPickingLines(array(0, 1), $orderStatuses('MO2611-0018'), 'Material is picked at stock precision and stock-disabled products do not count');
checkPickingLines(array(113), array_column($api->getMoActivities(workstation_ids: '7', view: 'ready', material: 'complete'), 'id'), 'Picking is complete at configured precision and ignores non-stock lines');
$list = new MoActivityList($db);
checkPickingLines(array(), $list->fetch('ready', 'all', array(), 10, 0, 'MO2611-0018', 'rüsten'), 'Service search does not hide a blocking predecessor');
$firstPage = $list->fetchListPage('all', 'complete', array(7), 1, 0, 'MO2611-0018', '', 'service_ref', 'ASC');
$secondPage = $list->fetchListPage('all', 'complete', array(7), 1, 1, 'MO2611-0018', '', 'service_ref', 'ASC');
checkPickingLines(2, $firstPage['total'], 'Web list counts all matches before pagination');
checkPickingLines(array(114, 113), array_column($firstPage['rows'], 'id'), 'Web list sorts before paging and includes the next-page marker row');
checkPickingLines(array(113), array_column($secondPage['rows'], 'id'), 'Web list applies the same filters and sort to the next page');
checkPickingLines('waiting_predecessor', $firstPage['rows'][0]['activity_status'], 'Display order cannot change activity sequencing');
checkPickingLines(Mo::STATUS_VALIDATED, $firstPage['rows'][0]['manufacturing_order']['status'], 'Order link tooltip uses the actual order status');
checkPickingLines(0, $firstPage['rows'][0]['produced_product']['stockable_product'], 'Article link tooltip uses the actual stock management setting');
checkPickingLines(0, $list->fetchListPage('all', 'complete', array(7), 1, 3, 'MO2611-0018', '', 'service_ref', 'ASC')['page'], 'Out-of-range web page resets to the first page');

$conf->global->MAIN_DISABLE_FULL_SCANLIST = 1;
$unscannedPage = $list->fetchListPage('all', 'all', array(), 5000, 1, '', '', 'material_status', 'ASC');
checkPickingLines('', $unscannedPage['total'], 'No total if full list scans are disabled');
checkPickingLines(0, $unscannedPage['page'], 'An empty out-of-range page resets even without a total');
checkPickingLines(array(111, 113, 114, 121), array_column($unscannedPage['rows'], 'id'), 'Native large page size and stable sorting for equal statuses');
unset($conf->global->MAIN_DISABLE_FULL_SCANLIST);

$db->query("UPDATE llx_mrp_mo SET date_end_planned = '2026-11-29 12:00:00' WHERE rowid = 102");
$byEnd = $list->fetchListPage('all', 'all', array(), 1, 0, '', '', 'date_end_planned', 'ASC');
checkPickingLines(array(121, 111), array_column($byEnd['rows'], 'id'), 'Planned end is sorted before web pagination');

checkPickingLinesStatus(400, fn () => $api->getMoActivities(include_product_details: 2));
checkPickingLinesStatus(403, fn () => $api->getMoActivities(include_product_details: 1));
$conf->modules['product'] = 'product';
$conf->global->MAIN_USE_ADVANCED_PERMS = 1;
$conf->global->PRODUCT_DISABLE_ACCOUNTING = 1;
$conf->global->PRODUCT_DISABLE_SIZE = 1;
$conf->global->PRODUCT_DISABLE_SURFACE = 1;
$conf->global->PRODUCT_DISABLE_VOLUME = 1;
$user->rights->produit = (object) array('lire' => true);
$db->query('ALTER TABLE llx_product ADD description TEXT');
$db->query('ALTER TABLE llx_product ADD finished INTEGER');
$db->query('ALTER TABLE llx_product ADD weight REAL');
$db->query('ALTER TABLE llx_product ADD weight_units INTEGER');
$db->query('ALTER TABLE llx_product ADD fk_country INTEGER');
$db->query('ALTER TABLE llx_product ADD fk_state INTEGER');
$db->query('ALTER TABLE llx_product ADD datec TEXT');
$db->query('ALTER TABLE llx_product ADD tms TEXT');
$db->query('ALTER TABLE llx_product ADD import_key TEXT');
$db->query("UPDATE llx_product SET description = 'Zielartikel', weight = 1.25 WHERE rowid = 30");
$db->query("INSERT INTO llx_extrafields (name, label, type, elementtype, pos, perms, list, fieldcomputed, entity, enabled) VALUES
	('finish', 'Ausführung', 'varchar', 'product', 1, NULL, '-1', NULL, 1, '1'),
	('internal', 'Intern', 'varchar', 'product', 2, NULL, '0', NULL, 1, '1'),
	('protected', 'Restricted', 'varchar', 'product', 3, '0', '1', NULL, 1, '1'),
	('total_weight', 'Total weight', 'double', 'product', 4, NULL, '1', '2 * \$objectoffield->weight', 1, '1')");
$db->query('ALTER TABLE llx_product_extrafields ADD finish TEXT');
$db->query('ALTER TABLE llx_product_extrafields ADD internal TEXT');
$db->query('ALTER TABLE llx_product_extrafields ADD protected TEXT');
$db->query('ALTER TABLE llx_product_extrafields ADD total_weight REAL');
$db->query("INSERT INTO llx_product_extrafields (fk_object, finish, internal, protected) VALUES (30, 'Grau', 'hidden', 'restricted')");
$db->query("UPDATE llx_product_extrafields SET finish = 'Service' WHERE fk_object = 50");
$withDetails = $api->getMoActivities(workstation_ids: '7', include_product_details: 1)[0]['produced_product'];
checkPickingLines('Zielartikel', $withDetails['standard_fields']->description, 'API opt-in returns the target article master data');
checkPickingLines(array('options_finish' => 'Grau', 'options_total_weight' => 2.5), (array) $withDetails['extrafields'], 'API only returns visible, permitted target extra fields, including computed values');
checkPickingLines(false, property_exists($withDetails['standard_fields'], 'price'), 'Advanced Dolibarr price permissions are respected');
$webProducts = new MoActivityProduct($db, $user);
$webDetails = $webProducts->addDetails($all, array('product.ef.finish'))[0]['produced_product'];
checkPickingLines(array('options_finish' => 'Grau'), (array) $webDetails['extrafields'], 'Web page only enriches enabled article columns');
checkPickingLines('Grau', $webProducts->render('product.ef.finish', $webProducts->getColumns()['product.ef.finish'], $webDetails), 'Web page renders target extra fields with Dolibarr formatting');
$db->query("UPDATE llx_mrp_mo SET fk_product = 10 WHERE rowid = 102");
$db->query("INSERT INTO llx_product_extrafields (fk_object, finish) VALUES (10, 'Blau')");
$byFinish = $list->fetchListPage('all', 'all', array(), 1, 0, '', '', 'product.ef.finish', 'ASC', $webProducts);
checkPickingLines(array(121, 111), array_column($byFinish['rows'], 'id'), 'Target article extra fields sort before pagination');
unset($conf->modules['product'], $conf->global->MAIN_USE_ADVANCED_PERMS, $conf->global->PRODUCT_DISABLE_ACCOUNTING,
	$conf->global->PRODUCT_DISABLE_SIZE, $conf->global->PRODUCT_DISABLE_SURFACE, $conf->global->PRODUCT_DISABLE_VOLUME, $user->rights->produit);

$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, fk_mrp_production) VALUES
	(146, 101, 51, 1, 'consumed', 113), (147, 101, 40, -0.5, 'consumed', 112)");
checkPickingLines(array(114), array_column($api->getMoActivities(workstation_ids: '7', view: 'ready', material: 'open'), 'id'), 'Second use of the setup service still open and ready despite the material correction');
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, fk_mrp_production) VALUES (148, 101, 50, -0.25, 'consumed', 111)");
checkPickingLines(array(114), array_column($api->getMoActivities(workstation_ids: '7', view: 'ready'), 'id'), 'A partial correction still leaves a positive net booking');
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, fk_mrp_production) VALUES (149, 101, 50, -0.25, 'consumed', 111)");
checkPickingLines(array(), $api->getMoActivities(workstation_ids: '7', view: 'ready'), 'Reversing the full net booking re-blocks later open activities');

$db->query("INSERT INTO llx_mrp_production (fk_mo, fk_product, qty, role, fk_mrp_production) VALUES
	(101, 40, 0.5, 'consumed', 112), (101, 50, 0.25, 'consumed', 111), (101, 50, 0.25, 'consumed', 114),
	(101, 30, 1, 'produced', 150)");
checkPickingLines(array(0, 1), $orderStatuses('MO2611-0018'), 'No activity is open but the final product can still be booked');
$db->query("INSERT INTO llx_mrp_production (fk_mo, fk_product, qty, role, fk_mrp_production) VALUES (101, 30, 1, 'produced', 150)");
checkPickingLines(array(0, 0), $orderStatuses('MO2611-0018'), 'All inputs and outputs are booked even though the order is still active');
$db->query("INSERT INTO llx_mrp_production (fk_mo, fk_product, qty, role, fk_mrp_production) VALUES (101, 30, -0.5, 'produced', 150)");
checkPickingLines(array(0, 1), $orderStatuses('MO2611-0018'), 'Reversing output makes the final product bookable again');

checkPickingLinesStatus(400, fn () => $api->getMoActivities(workstation_ids: '4,,7'));
checkPickingLinesStatus(400, fn () => $api->getMoActivities(workstation_ids: '0,7'));
checkPickingLinesStatus(400, fn () => $api->getMoActivities(view: 'unknown'));
checkPickingLinesStatus(400, fn () => $api->getMoActivities(limit: 501));
$user->socid = 1;
checkPickingLinesStatus(403, fn () => $api->getMoActivities());
$user->socid = 0;
$user->rights->mrp->read = false;
checkPickingLinesStatus(403, fn () => $api->getMoActivities());

echo "moactivities: OK\n";

require_once dirname(__DIR__, 2).'/core/modules/modMrpBdePicking.class.php';

$activityField = MoActivityList::EXTRA_FIELD;
$activityOption = 'options_'.$activityField;
$oldVisibility = '($objectoffield && $objectoffield->type == 1) ? 3 : 0';
$db->query("INSERT INTO llx_extrafields (name, label, type, elementtype, list, entity, enabled) VALUES
    ('".$activityField."', 'Without material', 'boolean', 'product', '".$oldVisibility."', 1, '1'),
    ('".$activityField."', 'Without material', 'boolean', 'product', '".$oldVisibility."', 2, '1')");
$module = new modMrpBdePicking($db);
checkPickingLines(1, $module->updateActivityExtraFieldVisibility(), 'Upgrade the existing visibility rule');
checkPickingLines(1, $module->updateActivityExtraFieldVisibility(), 'The upgrade can be repeated');
$otherEntityField = $db->fetch_object($db->query("SELECT list FROM llx_extrafields WHERE name = '".$activityField."' AND entity = 2"));
checkPickingLines($oldVisibility, $otherEntityField->list, 'The upgrade leaves another entity unchanged');

$activityFields = new ExtraFields($db);
$activityFields->fetch_name_optionals_label('product');
$objectoffield = null;
$object = new Product($db);
foreach (array(
    array(Product::TYPE_SERVICE, true, '1'),
    array(Product::TYPE_SERVICE, false, ''),
    array(Product::TYPE_PRODUCT, true, null),
) as [$type, $checked, $expected]) {
    $object->type = $type;
    $object->array_options[$activityOption] = null;
    $_POST = array($activityOption.'_boolean' => '1');
    if ($checked) {
        $_POST[$activityOption] = '1';
    }
    $activityFields->setOptionalsFromPost(null, $object, $activityField);
    checkPickingLines($expected, $object->array_options[$activityOption], 'Quick edit checkbox: type='.$type.', checked='.(int) $checked);
}
unset($object, $objectoffield);
$_POST = array();

require_once dirname(__DIR__, 2).'/class/actions_mrpbdepicking.class.php';
require_once DOL_DOCUMENT_ROOT.'/includes/restler/framework/Luracast/Restler/AutoLoader.php';
spl_autoload_register(Luracast\Restler\AutoLoader::instance());
require_once DOL_DOCUMENT_ROOT.'/mrp/class/api_mos.class.php';

class ProductionTestRestler extends Luracast\Restler\Restler
{
    public function dispatchRequest(string $path, string $verb, array $data)
    {
        $this->requestMethod = $verb;
        $this->apiMethodInfo = Luracast\Restler\Routes::find($path, $verb, 1, $data);
        $this->validate();
        $this->call();
        return $this->responseData;
    }
}

$lineColumns = array();
$schema = $db->query('PRAGMA table_info(llx_mrp_production)');
while ($column = $db->fetch_object($schema)) {
    $lineColumns[] = $column->name;
}
$db->free($schema);
foreach (array_diff(array_keys((new MoLine($db))->fields), $lineColumns) as $column) {
    $db->query('ALTER TABLE llx_mrp_production ADD '.$column);
}
$db->query("INSERT INTO llx_mrp_mo (rowid, entity, status, mrptype, ref) VALUES
    (201, 1, 2, 0, 'MO-AUTOCLOSE'), (202, 1, 2, 0, 'MO-NO-OUTPUT')");
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, fk_mrp_production, position) VALUES
    (201, 201, 30, 4, 'toproduce', NULL, 1), (202, 201, 40, 2, 'toconsume', NULL, 2),
    (203, 201, 30, 1, 'produced', 201, 3), (204, 201, 30, 3, 'produced', 201, 4)");
$user->id = 1;
$user->rights->mrp->write = true;
$extrafields->attributes['mrp_production']['loaded'] = true;
$conf->modules['mrpbdepicking'] = 'mrpbdepicking';
$conf->global->{MoAutoClose::CONFIG_KEY} = '1';
$productionHook = new ActionsMrpBdePicking($db);
$webProduction = static function (bool $autoclose, string $action, int $nativeStatus) use ($db, $productionHook): int {
    $order = new Mo($db);
    checkPickingLines(201, $order->fetch(201), 'Load production order');
    $context = array('currentcontext' => 'moproduction', 'context' => 'moproduction:globalcard');
    $_POST = $autoclose ? array('autoclose' => '1') : array();
    $lineCount = count($order->lines);
    checkPickingLines(0, $productionHook->doActions($context, $order, $action, null), 'Native form continues');
    checkPickingLines($lineCount, count($order->lines), 'Native production lines remain loaded'.($order->error ? ': '.$order->error : ''));
    checkPickingLines(1, $order->setStatut($nativeStatus, 0, '', 'MRP_MO_PRODUCED'), 'Native status update succeeds');
    return (int) $db->fetch_object($db->query('SELECT status FROM llx_mrp_mo WHERE rowid = 201'))->status;
};
$_SERVER['REQUEST_METHOD'] = 'POST';
checkPickingLines(Mo::STATUS_INPROGRESS, $webProduction(false, 'confirm_consumeorproduce', Mo::STATUS_INPROGRESS), 'Unchecked auto-close leaves the order open');
checkPickingLines(Mo::STATUS_PRODUCED, $webProduction(true, 'confirm_consumeorproduce', Mo::STATUS_INPROGRESS), '4 of 4 produced despite open consumption');
$db->query('UPDATE llx_mrp_mo SET status = 2 WHERE rowid = 201');
$db->query("INSERT INTO llx_mrp_production (rowid, fk_mo, fk_product, qty, role, position) VALUES (205, 201, 30, 1, 'toproduce', 5)");
checkPickingLines(Mo::STATUS_INPROGRESS, $webProduction(true, 'confirm_consumeandproduceall', Mo::STATUS_PRODUCED), 'Missing output on a separate line of the same product keeps the order open');
$db->query("UPDATE llx_mrp_production SET role = 'produced', qty = -0.5, fk_mrp_production = 201 WHERE rowid = 205");
checkPickingLines(Mo::STATUS_INPROGRESS, $webProduction(true, 'confirm_consumeorproduce', Mo::STATUS_PRODUCED), 'A correction below the planned net output keeps the order open');
$_POST = array();
$db->query('UPDATE llx_mrp_production SET qty = -0.0000001 WHERE rowid = 205');

$restProduction = static function (string $operation, array $request, int $orderId = 201) use ($db, $productionHook): int {
    $restler = new ProductionTestRestler();
    $restler->addAPIClass('Mos');
    Luracast\Restler\Scope::set('Mos', new Mos());
    $dispatcher = (object) array('r' => $restler);
    $verb = $restler->requestMethod;
    $productionHook->beforeApiCall(array('classfile' => 'mos'), $dispatcher, $verb, null);
    $request += array('inventorylabel' => 'Auto-close regression', 'inventorycode' => 'AUTOCLOSE-TEST');
    checkPickingLines($orderId, $restler->dispatchRequest('mos/'.$orderId.'/'.$operation, 'POST', array('request_data' => $request)), 'REST returns the order ID');
    return (int) $db->fetch_object($db->query('SELECT status FROM llx_mrp_mo WHERE rowid = '.$orderId))->status;
};
checkPickingLines(Mo::STATUS_INPROGRESS, $restProduction('produceandconsume', array('autoclose' => false)), 'REST respects explicit false');
$conf->global->{MoAutoClose::CONFIG_KEY} = '0';
checkPickingLines(Mo::STATUS_INPROGRESS, $restProduction('produceandconsume', array()), 'Disabled setting keeps the native consumption check');
$conf->global->{MoAutoClose::CONFIG_KEY} = '1';
checkPickingLines(Mo::STATUS_PRODUCED, $restProduction('produceandconsume', array()), 'REST defaults to auto-close and respects stock precision');
checkPickingLines(Mo::STATUS_INPROGRESS, $restProduction('produceandconsumeall', array('autoclose' => 1), 202), 'The bulk endpoint cannot close without a planned output');

echo "moautoclose: OK\n";

require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';

$conf->modules['project'] = 'project';
$conf->file->dol_document_root['alt0'] = dirname(__DIR__, 3);
$conf->modules_parts['triggers']['mrpbdepicking'] = '/mrpbdepicking/core/triggers/';
$db->query('ALTER TABLE llx_mrp_mo ADD fk_project INTEGER');
$db->query('ALTER TABLE llx_mrp_mo ADD fk_user_valid INTEGER');
$db->query('INSERT INTO llx_projet (rowid, entity) VALUES (71, 1), (72, 2)');
$db->query("INSERT INTO llx_mrp_mo (rowid, entity, status, mrptype, ref, fk_project) VALUES
    (211, 1, 0, 0, 'MO-PROJECT-MISSING', NULL), (212, 1, 0, 0, 'MO-PROJECT-ASSIGNED', 71),
    (213, 1, 0, 0, 'MO-OTHER-PROJECT-ENTITY', 72), (214, 1, 0, 0, 'MO-PROJECT-OPTION-OFF', NULL)");

$order = new Mo($db);
$order->fetch(214);
checkPickingLines(1, $order->validate($user), 'The disabled option preserves normal release');
$conf->global->{MoProjectPolicy::CONFIG_KEY} = '1';

foreach (array(211, 213) as $orderId) {
    $order = new Mo($db);
    $order->fetch($orderId);
    checkPickingLines(-1, $order->validate($user), 'Native release requires an existing project of the entity');
    $order->fetch($orderId);
    checkPickingLines(Mo::STATUS_DRAFT, (int) $order->status, 'Rejected release rolls back');
}
$order = new Mo($db);
$order->fetch(212);
checkPickingLines(1, $order->validate($user), 'Native release accepts an assigned project');

$cardContext = array('currentcontext' => 'mocard', 'context' => 'mocard:globalcard');
$action = 'classin';
$_POST = array('projectid' => '0');
checkPickingLines(-1, $productionHook->doActions($cardContext, $order, $action, null), 'Cannot remove the project after release');
checkPickingLines('', $action, 'The native project write is skipped');
$projectBanner = '<a class="editfielda" href="/mrp/mo_card.php?action=classify&id=212&token=test">Edit project</a> <span>Project 71</span>';
$banner = $cardContext + array('morehtmlref' => &$projectBanner);
$productionHook->formDolBanner($banner, $order, $action, null);
checkPickingLines('<span>Project 71</span>', $projectBanner, 'Released order shows the project without the edit link');
$order = new Mo($db);
$order->fetch(211);
$action = 'classin';
$_POST = array('projectid' => '71');
checkPickingLines(0, $productionHook->doActions($cardContext, $order, $action, null), 'Draft retains native project editing');
$_POST = array();

$restler = new ProductionTestRestler();
$restler->addAPIClass('Mos');
Luracast\Restler\Scope::set('Mos', new Mos());
$dispatcher = (object) array('r' => $restler);
$verb = $restler->requestMethod;
$productionHook->beforeApiCall(array('classfile' => 'mos'), $dispatcher, $verb, null);
checkPickingLinesStatus(409, fn () => $restler->dispatchRequest('mos/211/validate', 'POST', array('notrigger' => 1)));
checkPickingLinesStatus(409, fn () => $restler->dispatchRequest('mos/211', 'PUT', array('request_data' => array('status' => Mo::STATUS_VALIDATED))));
checkPickingLinesStatus(409, fn () => $restler->dispatchRequest('mos/212', 'PUT', array('request_data' => array('fk_project' => null))));

echo "moprojectpolicy: OK\n";