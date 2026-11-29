<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('DOL_DOCUMENT_ROOT', dirname(__DIR__, 4));
define('MAIN_DB_PREFIX', 'llx_');

require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/conf.class.php';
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

$buildPickingSql = new ReflectionMethod(MrpBdePicking::class, 'CreateMoPickingLinesSqlStatement');
$overviewSql = $buildPickingSql->invoke($api, new MoPickingLine($db), 'orderOverview');
$overview = $db->query('SELECT DISTINCT molinerowid FROM ('.$overviewSql.') AS picking ORDER BY molinerowid');
$overviewIds = array();
while ($row = $db->fetch_object($overview)) {
    $overviewIds[] = $row->molinerowid;
}
checkPickingLines(array(11, 13, 14, 15, 22, 26), $overviewIds, 'Existing order overview stock criteria');

$conf->global->STOCK_CONSUMPTION_FROM_MANUFACTURING_WAREHOUSE = '1';
checkPickingLines(array(13, 14, 15), array_column($api->getMoPickingLines(mode: 'actionable'), 'molinerowid'), 'Manufacturing warehouse setting');
$user->rights->mrp->read = false;
checkPickingLinesStatus(401, fn () => $api->getMoPickingLines());

echo "mopickinglines: OK\n";