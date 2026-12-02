<?php

if (PHP_SAPI !== 'cli') {
	exit(1);
}

define('DOL_DOCUMENT_ROOT', getenv('DOLIBARR_DOCUMENT_ROOT') ?: dirname(__DIR__, 4));
define('DOL_URL_ROOT', '');
define('MAIN_DB_PREFIX', 'llx_');

require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/conf.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/translate.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/db/sqlite3.class.php';
require_once DOL_DOCUMENT_ROOT.'/includes/restler/framework/Luracast/Restler/AutoLoader.php';
spl_autoload_register(Luracast\Restler\AutoLoader::instance());
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once dirname(__DIR__, 2).'/class/api_mrpbdepicking.class.php';
require_once dirname(__DIR__, 2).'/class/orderavailability.class.php';

class OrderAvailabilityTestDatabase extends DoliDBSqlite3
{
	public function __construct()
	{
		$this->db = new SQLite3(':memory:');
		$this->db->enableExceptions(true);
	}
}

class OrderAvailabilityTestRestler extends Luracast\Restler\Restler
{
	public function listOrders(array $query = array()): array
	{
		$this->requestMethod = 'GET';
		$this->apiMethodInfo = Luracast\Restler\Routes::find('mrpbdepicking/orderavailability', 'GET', 1, $query);
		$this->validate();
		$this->call();
		return $this->responseData;
	}
}

function assertOrderAvailability($expected, $actual, string $scenario): void
{
	if ($expected !== $actual) {
		throw new RuntimeException($scenario.': expected '.var_export($expected, true).', got '.var_export($actual, true));
	}
}

function assertOrderAvailabilityStatus(int $status, callable $call): void
{
	try {
		$call();
	} catch (Luracast\Restler\RestException $exception) {
		assertOrderAvailability($status, $exception->getCode(), 'HTTP status');
		return;
	}
	throw new RuntimeException('Expected HTTP status '.$status);
}

$conf = new Conf();
$conf->entity = 1;
$conf->modules = array_fill_keys(array('commande', 'stock', 'societe'), true);
$conf->file->dol_document_root = array(DOL_DOCUMENT_ROOT);
$langs = new Translate('en_US', $conf);
$db = new OrderAvailabilityTestDatabase();
$user = new User($db);
$user->id = 7;
$user->rights->commande = (object) array('lire' => 1);
$user->rights->stock = (object) array('lire' => 1);
$user->rights->societe = (object) array('client' => (object) array('voir' => 1));
DolibarrApiAccess::$user = $user;
$api = new OrderAvailabilityTestRestler();
$api->addAPIClass('MrpBdePicking', 'mrpbdepicking');

$db->query('CREATE TABLE llx_entrepot (rowid INTEGER PRIMARY KEY, ref TEXT, entity INTEGER, fk_parent INTEGER, statut INTEGER)');
$db->query('CREATE TABLE llx_societe (rowid INTEGER PRIMARY KEY)');
$db->query('CREATE TABLE llx_societe_commerciaux (fk_soc INTEGER, fk_user INTEGER)');
$db->query('CREATE TABLE llx_commande (rowid INTEGER PRIMARY KEY, ref TEXT, entity INTEGER, fk_soc INTEGER, fk_statut INTEGER, fk_warehouse INTEGER)');
$db->query('CREATE TABLE llx_commandedet (rowid INTEGER PRIMARY KEY, fk_commande INTEGER, fk_product INTEGER, qty REAL)');
$db->query('CREATE TABLE llx_product (rowid INTEGER PRIMARY KEY, entity INTEGER, fk_product_type INTEGER, stockable_product INTEGER)');
$db->query('CREATE TABLE llx_product_stock (fk_product INTEGER, fk_entrepot INTEGER, reel REAL)');
$db->query('CREATE TABLE llx_expedition (rowid INTEGER PRIMARY KEY, entity INTEGER, fk_statut INTEGER)');
$db->query('CREATE TABLE llx_expeditiondet (fk_expedition INTEGER, fk_elementdet INTEGER, element_type TEXT, fk_product INTEGER, fk_entrepot INTEGER, qty REAL)');

$db->query("INSERT INTO llx_entrepot VALUES
	(1, 'EL', 1, NULL, 1), (2, 'EL-1', 1, 1, 2), (3, 'EL-1-A', 1, 2, 1), (4, 'EL-closed', 1, 1, 0),
	(5, 'HL', 1, NULL, 1), (6, 'Other entity', 2, 1, 1), (7, 'CO', 1, NULL, 1),
	(8, 'CO-1', 1, 7, 1), (9, 'CO-1-sub', 1, 8, 1), (10, 'CO-closed', 1, 7, 0)");
$db->query('INSERT INTO llx_societe VALUES (1), (2)');
$db->query('INSERT INTO llx_societe_commerciaux VALUES (1, 7), (2, 8)');
$db->query("INSERT INTO llx_commande VALUES
	(1, 'Co-1', 1, 1, 1, 8), (2, 'Co-2', 1, 1, 2, 8), (3, 'Co-3', 1, 1, 1, 8),
	(4, 'Co-4', 1, 1, 1, 2), (5, 'Services and non-stock', 1, 1, 1, 8),
	(6, 'Draft', 1, 1, 0, 8), (7, 'Closed', 1, 1, 3, 8), (8, 'Canceled', 1, 1, -1, 8),
	(9, 'No warehouse', 1, 1, 1, NULL), (10, 'Other entity', 2, 1, 1, 8),
	(11, 'Fully shipped', 1, 1, 2, 8), (12, 'Other customer', 1, 2, 1, 8),
	(13, 'Closed warehouse', 1, 1, 1, 10), (14, 'Internal warehouse', 1, 1, 1, 2)");
$db->query('INSERT INTO llx_product VALUES
	(21, 1, 0, 1), (22, 1, 0, 1), (23, 1, 0, 1), (24, 1, 0, 1),
	(25, 1, 1, 1), (26, 1, 0, 0), (27, 1, 0, 1)');
$db->query('INSERT INTO llx_commandedet VALUES
	(11, 1, 21, 4), (12, 1, 21, 4), (13, 1, 25, 10),
	(21, 2, 22, 10), (31, 3, 23, 5), (41, 4, 24, 5),
	(51, 5, 25, 5), (52, 5, 26, 5), (53, 5, NULL, 5),
	(61, 6, 21, 5), (71, 7, 21, 5), (81, 8, 21, 5), (91, 9, 21, 5),
	(101, 10, 21, 5), (111, 11, 21, 5), (121, 12, 27, 5), (131, 13, 21, 5), (141, 14, 24, 1)');
$db->query('INSERT INTO llx_product_stock VALUES
	(21, 8, 4), (21, 3, 0.125), (22, 8, 5), (22, 5, 1),
	(23, 4, 100), (23, 6, 100), (23, 9, 100), (24, 2, 1), (27, 5, 0.01)');
$db->query('INSERT INTO llx_expedition VALUES (1, 1, 1), (2, 1, 2), (3, 1, 0), (4, 1, -1), (5, 2, 1)');
$db->query("INSERT INTO llx_expeditiondet VALUES
	(2, 11, 'commande', 21, 8, 5),
	(1, 21, 'commande', NULL, 8, 3), (2, 21, 'commande', 22, 8, 2),
	(3, 31, 'commande', 23, 8, 5), (4, 31, 'commande', 23, 8, 5),
	(5, 31, 'commande', 23, 8, 5), (2, 31, 'other', 23, 8, 5),
	(2, 111, 'commande', 21, 8, 5)");

assertOrderAvailabilityStatus(409, fn () => $api->listOrders());
$conf->global->{OrderAvailability::SOURCE_CONFIG} = '1,6';
assertOrderAvailabilityStatus(409, fn () => $api->listOrders());
$conf->global->{OrderAvailability::SOURCE_CONFIG} = '1,2,5';
assertOrderAvailabilityStatus(400, fn () => $api->listOrders(array('limit' => '501')));

$expected = array(
	array('id' => 1, 'ref' => 'Co-1', 'status' => 1, 'warehouse_id' => 8, 'status_can_picking' => false, 'status_can_send' => true),
	array('id' => 2, 'ref' => 'Co-2', 'status' => 2, 'warehouse_id' => 8, 'status_can_picking' => false, 'status_can_send' => true),
	array('id' => 3, 'ref' => 'Co-3', 'status' => 1, 'warehouse_id' => 8, 'status_can_picking' => false, 'status_can_send' => false),
	array('id' => 4, 'ref' => 'Co-4', 'status' => 1, 'warehouse_id' => 2, 'status_can_picking' => false, 'status_can_send' => false),
	array('id' => 11, 'ref' => 'Fully shipped', 'status' => 2, 'warehouse_id' => 8, 'status_can_picking' => false, 'status_can_send' => false),
	array('id' => 12, 'ref' => 'Other customer', 'status' => 1, 'warehouse_id' => 8, 'status_can_picking' => true, 'status_can_send' => false),
	array('id' => 13, 'ref' => 'Closed warehouse', 'status' => 1, 'warehouse_id' => 10, 'status_can_picking' => false, 'status_can_send' => false),
	array('id' => 14, 'ref' => 'Internal warehouse', 'status' => 1, 'warehouse_id' => 2, 'status_can_picking' => false, 'status_can_send' => false),
);
assertOrderAvailability($expected, $api->listOrders(), 'Flags, permissions, filters and response shape');
assertOrderAvailability(array_slice($expected, 3, 3), $api->listOrders(array('limit' => '3', 'page' => '1')), 'Pagination excludes ineligible orders first');
assertOrderAvailability(array(), $api->listOrders(array('limit' => '10', 'page' => '1')), 'Empty page');

$db->query('UPDATE llx_product_stock SET reel = 3.8 WHERE fk_product = 21 AND fk_entrepot = 8');
$rows = $api->listOrders();
assertOrderAvailability(array(true, false), array($rows[0]['status_can_picking'], $rows[0]['status_can_send']), 'Partially pickable via a nested source');

$conf->global->STOCK_CALCULATE_ON_SHIPMENT_CLOSE = 1;
$rows = $api->listOrders();
assertOrderAvailability(array(true, false), array($rows[1]['status_can_picking'], $rows[1]['status_can_send']), 'Do not count stock for validated shipments again when booked on close');

$user->rights->societe->client->voir = 0;
assertOrderAvailability(array(1, 2, 3, 4, 11, 13, 14), array_column($api->listOrders(), 'id'), 'Customer-specific visibility');
$user->rights->stock->lire = 0;
assertOrderAvailabilityStatus(403, fn () => $api->listOrders());

echo "Customer order availability verified.\n";
