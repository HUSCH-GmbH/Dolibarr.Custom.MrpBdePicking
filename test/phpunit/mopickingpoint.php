<?php

if (PHP_SAPI !== 'cli' || getenv('MRPBDEPICKING_TEST_PICKING_POINT') !== '1') {
	exit(1);
}

define('NOREQUIREMENU', 1);
define('NOLOGIN', 1);
$_SERVER['PHP_SELF'] = '/mrp/mo_card.php';
$_SERVER['REQUEST_METHOD'] = 'GET';

require dirname(__DIR__, 4).'/conf/conf.php';
if (($dolibarr_main_db_host ?? '') !== 'db-service-test') {
	throw new RuntimeException('Run on the verified Test instance.');
}
require_once dirname(__DIR__, 4).'/main.inc.php';
require_once DOL_DOCUMENT_ROOT.'/includes/restler/framework/Luracast/Restler/AutoLoader.php';
spl_autoload_register(Luracast\Restler\AutoLoader::instance());
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once DOL_DOCUMENT_ROOT.'/mrp/class/api_mos.class.php';
require_once __DIR__.'/../../class/api_mrpbdepicking.class.php';
require_once __DIR__.'/../../class/actions_mrpbdepicking.class.php';

if ($db->database_host !== 'db-service-test' || (int) $conf->entity !== 1 || !isModEnabled('mrpbdepicking')) {
	throw new RuntimeException('Run on the verified Test instance, entity 1, with MrpBdePicking enabled.');
}
$conf->browser->layout = 'classic';

function assertPickingPoint($expected, $actual, string $test): void
{
	if ($expected !== $actual) {
		throw new RuntimeException($test.': unexpected result '.var_export($actual, true));
	}
}

function assertPickingPointApiStatus(int $status, callable $call): void
{
	try {
		$call();
	} catch (\Luracast\Restler\RestException $exception) {
		assertPickingPoint($status, $exception->getCode(), 'API status');
		return;
	}
	throw new RuntimeException('Expected an API error '.$status);
}

function pickingPointQuery(DoliDB $db, string $sql)
{
	$result = $db->query($sql);
	if (!$result) {
		throw new RuntimeException($db->lasterror());
	}
	return $result;
}

function pickingPointButtons(ActionsMrpBdePicking $hook, Mo $order, string $context, HookManager $hookmanager): string
{
	$action = 'view';
	ob_start();
	try {
		assertPickingPoint(0, $hook->addMoreActionsButtons(array('context' => $context.':globalcard', 'currentcontext' => 'globalcard'), $order, $action, $hookmanager), 'Native actions remain enabled');
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
	}
}

function newPickingPointOrder(DoliDB $db, int $creator, int $product, int $status, ?int $project, int $entity = 1): int
{
	$ref = 'PICKING-POINT-TEST-'.bin2hex(random_bytes(6));
	pickingPointQuery($db, "INSERT INTO ".MAIN_DB_PREFIX."mrp_mo (entity, ref, date_creation, qty, fk_user_creat, fk_product, status, fk_project)"
		." VALUES (".$entity.", '".$ref."', CURRENT_TIMESTAMP, 1, ".$creator.", ".$product.", ".$status.", ".($project ?? 'NULL').")");
	return (int) $db->last_insert_id(MAIN_DB_PREFIX.'mrp_mo');
}

class PickingPointTestRestler extends Luracast\Restler\Restler
{
	public function dispatchRequest(string $path, string $method, array $data = array())
	{
		$this->requestMethod = $method;
		$this->apiMethodInfo = Luracast\Restler\Routes::find($path, $method, 1, $data);
		$this->validate();
		$this->call();
		return $this->responseData;
	}
}

$creator = (int) $db->fetch_object(pickingPointQuery($db, 'SELECT MIN(rowid) AS id FROM '.MAIN_DB_PREFIX.'user'))->id;
$product = (int) $db->fetch_object(pickingPointQuery($db, 'SELECT MIN(rowid) AS id FROM '.MAIN_DB_PREFIX.'product'))->id;
if ($creator <= 0 || $product <= 0 || !$db->begin()) {
	throw new RuntimeException('Test fixtures require a user, a product and a database transaction.');
}

try {
	$user->id = $creator;
	$user->rights->mrp = (object) array('read' => 1, 'write' => 1);
	DolibarrApiAccess::$user = $user;
	$points = new MoPickingPoint($db);
	$pickingHook = new ActionsMrpBdePicking($db);
	$restler = new PickingPointTestRestler();
	$restler->addAPIClass('MrpBdePicking', 'mrpbdepicking');
	$restler->addAPIClass('Mos');
	$dispatcher = (object) array('r' => $restler);
	$verb = $restler->requestMethod;
	$pickingHook->beforeApiCall(array('classfile' => 'mos'), $dispatcher, $verb, null);
	$assignViaApi = static fn ($id) => $restler->dispatchRequest('mrpbdepicking/mos/'.$id.'/pickingpoint', 'POST');
	$highestProject = (int) $db->fetch_object(pickingPointQuery($db, 'SELECT MAX(fk_project) AS id FROM '.MAIN_DB_PREFIX.'mrp_mo'))->id;
	$project = $highestProject + 1;
	$first = newPickingPointOrder($db, $creator, $product, Mo::STATUS_VALIDATED, $project);
	$second = newPickingPointOrder($db, $creator, $product, Mo::STATUS_INPROGRESS, $project);
	$other = newPickingPointOrder($db, $creator, $product, Mo::STATUS_VALIDATED, $project + 1);
	$draft = newPickingPointOrder($db, $creator, $product, Mo::STATUS_DRAFT, $project);
	$noProject = newPickingPointOrder($db, $creator, $product, Mo::STATUS_VALIDATED, null);
	$zeroProject = newPickingPointOrder($db, $creator, $product, Mo::STATUS_VALIDATED, 0);
	$otherEntity = newPickingPointOrder($db, $creator, $product, Mo::STATUS_VALIDATED, $project, 2);
	pickingPointQuery($db, 'INSERT INTO '.MAIN_DB_PREFIX.'mrp_mo_extrafields (fk_object, mrp_pickingpoint) VALUES ('.$otherEntity.', 99)');

	$order = new Mo($db);
	$order->fetchCommon($first);
	$context = array('context' => 'mocard', 'currentcontext' => 'mocard');
	foreach (array('mocard' => 'mo_card.php', 'moproduction' => 'mo_production.php') as $pageContext => $page) {
		$buttons = pickingPointButtons($pickingHook, $order, $pageContext, $hookmanager);
		assertPickingPoint(true, str_contains($buttons, 'name="action" value="mrpbdepicking_createpoint"')
			&& str_contains($buttons, '/mrp/'.$page.'?id='.$first), 'Creation form is printed on '.$page);
		$action = 'mrpbdepicking_createpoint';
		assertPickingPoint(-1, $pickingHook->doActions(array('context' => $pageContext.':globalcard', 'currentcontext' => 'globalcard'), $order, $action, $hookmanager), 'Creation rejects non-POST requests on '.$page);
	}

	assertPickingPoint(array('id' => $first, 'mrp_pickingpoint' => 1), $assignViaApi($first), 'First project number');
	assertPickingPoint(2, $points->assign($user, $second), 'Second project number');
	assertPickingPoint(array('id' => $first, 'mrp_pickingpoint' => 1), $assignViaApi($first), 'Idempotent API');
	assertPickingPoint(1, $points->assign($user, $other), 'Independent project');
	assertPickingPointApiStatus(409, fn () => $assignViaApi($draft));
	assertPickingPointApiStatus(404, fn () => $assignViaApi($otherEntity + 1));
	assertPickingPointApiStatus(403, fn () => $restler->dispatchRequest('mos/'.$first, 'PUT', array('request_data' => array('array_options' => array(MoPickingPoint::OPTION => null)))));
	assertPickingPointApiStatus(409, fn () => $restler->dispatchRequest('mos/'.$first, 'PUT', array('request_data' => array('fk_project' => null))));
	$user->rights->mrp->write = 0;
	assertPickingPointApiStatus(403, fn () => $assignViaApi($first));
	$user->rights->mrp->write = 1;

	$withoutProject = $points->assign($user, $noProject);
	assertPickingPoint($withoutProject + 1, $points->assign($user, $zeroProject), 'Null and zero share the no-project sequence');

	$order->fetchCommon($second);
	assertPickingPoint('', pickingPointButtons($pickingHook, $order, 'mocard', $hookmanager), 'No creation button when a number exists');
	assertPickingPoint('', pickingPointButtons($pickingHook, $order, 'moproduction', $hookmanager), 'No creation button on production when a number exists');

	try {
		$points->clear($user, $second);
		throw new RuntimeException('Clearing a running order must fail');
	} catch (DomainException $exception) {
		assertPickingPoint(409, $exception->getCode(), 'Clearing a running order');
	}
	pickingPointQuery($db, 'UPDATE '.MAIN_DB_PREFIX.'mrp_mo SET status = '.Mo::STATUS_DRAFT.' WHERE rowid = '.$second);
	$order->fetchCommon($second);
	$action = 'classin';
	assertPickingPoint(-1, $pickingHook->doActions($context, $order, $action, $hookmanager), 'Project change blocked in draft');
	assertPickingPoint(true, str_contains(pickingPointButtons($pickingHook, $order, 'mocard', $hookmanager), 'action=mrpbdepicking_deletepoint'), 'Deletion button in draft');
	assertPickingPoint('', pickingPointButtons($pickingHook, $order, 'moproduction', $hookmanager), 'No deletion button on production');
	$action = 'mrpbdepicking_deletepoint';
	$pickingHook->formConfirm($context, $order, $action, $hookmanager);
	assertPickingPoint(true, str_contains($pickingHook->resprints, 'confirm_mrpbdepicking_deletepoint')
		&& str_contains($pickingHook->resprints, 'method="POST"'), 'Native POST confirmation for deletion');
	$points->clear($user, $second);
	$order->fetchCommon($second);
	assertPickingPoint(null, $order->array_options[MoPickingPoint::OPTION], 'Clearing removes the stored number');
	pickingPointQuery($db, 'UPDATE '.MAIN_DB_PREFIX.'mrp_mo SET status = '.Mo::STATUS_VALIDATED.' WHERE rowid = '.$draft);
	assertPickingPoint(2, $points->assign($user, $draft), 'Allocation uses the highest remaining number');
} finally {
	$db->rollback();
}

print "Picking point API, numbering, order actions and removal verified.\n";
