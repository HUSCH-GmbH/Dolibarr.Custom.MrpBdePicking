<?php

if (PHP_SAPI !== 'cli' || getenv('MRPBDEPICKING_TEST_CORRECTION_UPLOAD') !== '1') {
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
require_once __DIR__.'/../../class/api_mrpbdepicking.class.php';

if ($db->database_host !== 'db-service-test' || (int) $conf->entity !== 1
	|| !isModEnabled('mrpbdepicking') || !isModEnabled('huschfilemanagement') || !isModEnabled('agenda')) {
	throw new RuntimeException('Run on the verified Test instance, entity 1, with MrpBdePicking, HuschFileManagement and Agenda enabled.');
}
require_once __DIR__.'/../../class/mocorrectionupload.class.php';
require_once __DIR__.'/../../class/mocorrectionfilestore.class.php';
dol_include_once('/huschfilemanagement/class/HuschFileManagementWebDavClient.class.php');

use Luracast\Restler\RestException;

// Real upload rules and WebDAV requests, but against the local storage instead of Nextcloud.
class CorrectionUploadTestStore extends MoCorrectionFileStore
{
	public function __construct(private HuschFileManagementWebDavClient $client)
	{
		parent::__construct();
	}

	protected function getObjectContext($modulepart, $id, $write = false)
	{
		return array('client' => $this->client, 'basePath' => 'Orders/'.$id);
	}
}

class CorrectionUploadTestFailure extends MoCorrectionUpload
{
	public int $failAt = 0;
	private int $events = 0;

	protected function newEvent(): ActionComm
	{
		$event = parent::newEvent();
		if (++$this->events !== $this->failAt) {
			return $event;
		}
		return new class($event->db) extends ActionComm {
			public function create(User $user, $notrigger = 0)
			{
				$this->errors[] = 'Forced test failure';
				return -1;
			}
		};
	}
}

class CorrectionUploadTestRestler extends Luracast\Restler\Restler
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

function assertCorrectionUpload($expected, $actual, string $test): void
{
	if ($expected !== $actual) {
		throw new RuntimeException($test.': unexpected result '.var_export($actual, true));
	}
}

function correctionUploadFailure(callable $call, string $test): Exception
{
	try {
		$call();
	} catch (Exception $exception) {
		return $exception;
	}
	throw new RuntimeException($test.': expected a failure');
}

function assertCorrectionUploadStatus(int $status, callable $call, string $test): void
{
	$exception = correctionUploadFailure($call, $test);
	assertCorrectionUpload(array(RestException::class, $status), array(get_class($exception), $exception->getCode()), $test);
}

function correctionUploadQuery(DoliDB $db, string $sql)
{
	$result = $db->query($sql);
	if (!$result) {
		throw new RuntimeException($db->lasterror());
	}
	return $result;
}

/** @return ActionComm[] */
function correctionEvents(DoliDB $db, int $orderId): array
{
	$events = (new ActionComm($db))->getActions(0, $orderId, 'mo');
	if (!is_array($events)) {
		throw new RuntimeException('Cannot read the agenda events: '.$events);
	}
	return $events;
}

function assertCorrectionEvent(DoliDB $db, ?int $id, int $orderId, array $recipients, int $author, string $label, string $path, string $test): void
{
	$event = new ActionComm($db);
	assertCorrectionUpload(true, $id > 0 && $event->fetch($id) > 0, $test.': event exists');
	$assigned = array();
	$result = correctionUploadQuery($db, 'SELECT fk_element FROM '.MAIN_DB_PREFIX."actioncomm_resources WHERE element_type = 'user' AND fk_actioncomm = ".$id.' ORDER BY rowid');
	while ($row = $db->fetch_object($result)) {
		$assigned[] = (int) $row->fk_element;
	}
	assertCorrectionUpload(
		array('mo', $orderId, 0, $recipients[0], $recipients, $author, 'AC_OTH', $label, true),
		array($event->elementtype, (int) $event->elementid, (int) $event->percentage, (int) $event->userownerid, $assigned,
			(int) $event->authorid, $event->type_code, $event->label, str_contains((string) $event->note_private, $path)),
		$test
	);
}

$ids = array();
$result = correctionUploadQuery($db, 'SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE statut = 1 AND entity IN (0, 1) ORDER BY rowid LIMIT 4');
while ($row = $db->fetch_object($result)) {
	$ids[] = (int) $row->rowid;
}
$product = (int) $db->fetch_object(correctionUploadQuery($db, 'SELECT MIN(rowid) AS id FROM '.MAIN_DB_PREFIX.'product'))->id;
if (count($ids) < 4 || $product <= 0) {
	throw new RuntimeException('Test fixtures require four active users and a product.');
}
list($author, $first, $second, $third) = $ids;

$root = sys_get_temp_dir().'/mrpbdepicking-correction-upload-'.bin2hex(random_bytes(8));
if (!mkdir($root)) {
	throw new RuntimeException('Cannot create the local storage.');
}
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
	throw new RuntimeException('Cannot reserve a test port.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open(
	array(PHP_BINARY, '-S', $address, __DIR__.'/mocorrectionupload_webdav.php'),
	array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'a'), 2 => array('file', '/dev/null', 'a')),
	$pipes,
	null,
	array_merge(getenv(), array('MRPBDEPICKING_TEST_WEBDAV_ROOT' => $root, 'XDEBUG_MODE' => 'off'))
);
if (!is_resource($server)) {
	throw new RuntimeException('Cannot start the local storage.');
}

$orderId = 0;
try {
	$ready = false;
	for ($attempt = 0; $attempt < 50 && !$ready; $attempt++) {
		$connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
		if ($connection !== false) {
			fclose($connection);
			$ready = true;
		} else {
			usleep(50000);
		}
	}
	assertCorrectionUpload(true, $ready, 'Local storage is ready');

	$user->id = $author;
	$user->rights->mrp = (object) array('read' => 1, 'write' => 1);
	DolibarrApiAccess::$user = $user;
	$langs->load('mrpbdepicking@mrpbdepicking');

	$ref = 'CORRECTION-UPLOAD-TEST-'.bin2hex(random_bytes(6));
	correctionUploadQuery($db, 'INSERT INTO '.MAIN_DB_PREFIX.'mrp_mo (entity, ref, date_creation, qty, fk_user_creat, fk_product, status)'
		." VALUES (1, '".$ref."', CURRENT_TIMESTAMP, 1, ".$author.', '.$product.', '.Mo::STATUS_VALIDATED.')');
	$orderId = (int) $db->last_insert_id(MAIN_DB_PREFIX.'mrp_mo');

	$store = new CorrectionUploadTestStore(new HuschFileManagementWebDavClient('http://'.$address, 'fixture', 'fixture'));
	$uploader = new MoCorrectionUpload($db, $store);
	$bytes = "%PDF-1.4 fixture\n\0\xff";
	$upload = static fn (string $name, bool $drawing, bool $productionplan, string $content = '', ?MoCorrectionUpload $with = null)
		=> ($with ?? $uploader)->upload($user, $orderId, $name, base64_encode($content !== '' ? $content : $bytes), 'base64', $drawing, $productionplan);
	$stored = static fn (string $name) => $root.'/'.hash('sha256', '/remote.php/dav/files/fixture/Orders/'.$orderId.'/'.$name);
	$metadata = static fn (string $name, ?int $drawing, ?int $productionplan) => array(
		'name' => $name, 'path' => $name, 'size' => strlen($bytes), 'mimeType' => 'application/pdf',
		'drawingCorrectionEventId' => $drawing, 'productionplanCorrectionEventId' => $productionplan,
	);
	$title = static fn (string $key) => $langs->transnoentitiesnoconv($key, $ref);
	$setRecipients = static function (string $drawing, string $productionplan) use ($conf): void {
		$conf->global->{MoCorrectionUpload::DRAWING_USERS} = $drawing;
		$conf->global->{MoCorrectionUpload::PRODUCTIONPLAN_USERS} = $productionplan;
	};
	assertCorrectionUpload(true, str_contains($title('MrpBdeCorrectionDrawingRequested'), $ref)
		&& str_contains($title('MrpBdeCorrectionProductionplanRequested'), $ref), 'Event titles contain the order reference');

	// Upload without flags.
	$setRecipients($first.','.$second, (string) $third);
	$name = '261208143324 '.$ref.'.pdf';
	assertCorrectionUpload($metadata($name, null, null), $upload($name, false, false), 'Upload without flags');
	assertCorrectionUpload($bytes, file_get_contents($stored($name)), 'Upload without flags stores the file');
	assertCorrectionUpload(0, count(correctionEvents($db, $orderId)), 'Upload without flags creates no event');

	// A requested correction without recipients stores nothing.
	$setRecipients('', ' , 0,x');
	foreach (array('drawing' => array(true, false), 'productionplan' => array(false, true), 'both' => array(true, true)) as $case => list($drawing, $productionplan)) {
		$name = 'missing-'.$case.'.pdf';
		$exception = correctionUploadFailure(static fn () => $upload($name, $drawing, $productionplan), 'Missing recipients for '.$case);
		assertCorrectionUpload(array(DomainException::class, 422), array(get_class($exception), $exception->getCode()), 'Missing recipients for '.$case);
		assertCorrectionUpload(false, file_exists($stored($name)), 'Missing recipients for '.$case.' store no file');
	}
	$setRecipients((string) $first, '');
	$exception = correctionUploadFailure(static fn () => $upload('missing-second.pdf', true, true), 'Missing recipients for the second correction');
	assertCorrectionUpload(array(422, 'MrpBdeCorrectionProductionplanUsersMissing', false),
		array($exception->getCode(), $exception->getMessage(), file_exists($stored('missing-second.pdf'))), 'Missing recipients for the second correction');
	assertCorrectionUpload(0, count(correctionEvents($db, $orderId)), 'Missing recipients create no event');

	// Each flag on its own; several users share one event.
	$setRecipients(' '.$first.', '.$second.' ,'.$first.',x', (string) $third);
	$result = $upload('drawing.pdf', true, false);
	assertCorrectionUpload($metadata('drawing.pdf', $result['drawingCorrectionEventId'], null), $result, 'Drawing correction response');
	assertCorrectionEvent($db, $result['drawingCorrectionEventId'], $orderId, array($first, $second), $author,
		$title('MrpBdeCorrectionDrawingRequested'), 'drawing.pdf', 'Drawing correction event');
	assertCorrectionUpload(1, count(correctionEvents($db, $orderId)), 'Several recipients share one event');

	$result = $upload('productionplan.pdf', false, true);
	assertCorrectionUpload($metadata('productionplan.pdf', null, $result['productionplanCorrectionEventId']), $result, 'Production plan correction response');
	assertCorrectionEvent($db, $result['productionplanCorrectionEventId'], $orderId, array($third), $author,
		$title('MrpBdeCorrectionProductionplanRequested'), 'productionplan.pdf', 'Production plan correction event');
	assertCorrectionUpload(2, count(correctionEvents($db, $orderId)), 'One event per single correction');

	// Both flags together.
	$result = $upload('both.pdf', true, true);
	assertCorrectionUpload($metadata('both.pdf', $result['drawingCorrectionEventId'], $result['productionplanCorrectionEventId']), $result, 'Both corrections response');
	assertCorrectionEvent($db, $result['drawingCorrectionEventId'], $orderId, array($first, $second), $author,
		$title('MrpBdeCorrectionDrawingRequested'), 'both.pdf', 'Drawing event of both corrections');
	assertCorrectionEvent($db, $result['productionplanCorrectionEventId'], $orderId, array($third), $author,
		$title('MrpBdeCorrectionProductionplanRequested'), 'both.pdf', 'Production plan event of both corrections');
	assertCorrectionUpload(4, count(correctionEvents($db, $orderId)), 'Two events for both corrections');

	// A repeated upload changes nothing.
	foreach (array(array(true, true), array(false, false)) as list($drawing, $productionplan)) {
		assertCorrectionUploadStatus(409, static fn () => $upload('both.pdf', $drawing, $productionplan, 'changed'), 'Repeated upload');
	}
	assertCorrectionUpload($bytes, file_get_contents($stored('both.pdf')), 'Repeated upload keeps the stored file');
	assertCorrectionUpload(4, count(correctionEvents($db, $orderId)), 'Repeated upload creates no event');

	// A failing event removes the stored file and every event of the request.
	foreach (array(1, 2) as $failAt) {
		$failing = new CorrectionUploadTestFailure($db, $store);
		$failing->failAt = $failAt;
		$name = 'failure-'.$failAt.'.pdf';
		$exception = correctionUploadFailure(static fn () => $upload($name, true, true, '', $failing), 'Failing event '.$failAt);
		assertCorrectionUpload(array(RuntimeException::class, MoCorrectionUpload::FAILED), array(get_class($exception), $exception->getMessage()), 'Failing event '.$failAt);
		assertCorrectionUpload(false, file_exists($stored($name)), 'Failing event '.$failAt.' removes the file');
		assertCorrectionUpload(4, count(correctionEvents($db, $orderId)), 'Failing event '.$failAt.' leaves no event');
	}

	// Rejected input stores nothing.
	foreach (array('../scan.pdf', 'sub/scan.pdf', 'sub\\scan.pdf', '/scan.pdf', '.', '..', '.scan.pdf', '') as $invalid) {
		assertCorrectionUploadStatus(400, static fn () => $upload($invalid, true, true), 'Invalid filename '.$invalid);
	}
	assertCorrectionUploadStatus(400, static fn () => $uploader->upload($user, $orderId, 'broken.pdf', 'kein base64!', 'base64', true, true), 'Invalid content');
	assertCorrectionUploadStatus(400, static fn () => $uploader->upload($user, $orderId, 'binary.pdf', $bytes, 'binary', true, true), 'Invalid encoding');
	assertCorrectionUpload(false, file_exists($stored('broken.pdf')) || file_exists($stored('binary.pdf')) || file_exists($stored('scan.pdf')), 'Rejected input stores no file');
	assertCorrectionUpload(4, count(correctionEvents($db, $orderId)), 'Rejected input creates no event');
	$unknown = (int) $db->fetch_object(correctionUploadQuery($db, 'SELECT MAX(rowid) AS id FROM '.MAIN_DB_PREFIX.'mrp_mo'))->id + 1;
	$exception = correctionUploadFailure(static fn () => $uploader->upload($user, $unknown, 'unknown.pdf', base64_encode($bytes), 'base64', false, false), 'Unknown order');
	assertCorrectionUpload(array(DomainException::class, 404), array(get_class($exception), $exception->getCode()), 'Unknown order');

	// API route, rights and errors raised before the file store is used.
	$restler = new CorrectionUploadTestRestler();
	$restler->addAPIClass('MrpBdePicking', 'mrpbdepicking');
	$body = array('filename' => 'api.pdf', 'filecontent' => base64_encode($bytes), 'fileencoding' => 'base64',
		'changeDrawingRequested' => false, 'changeProductionplanRequested' => true);
	$route = Luracast\Restler\Routes::find('mrpbdepicking/mos/'.$orderId.'/upload', 'POST', 1, $body);
	assertCorrectionUpload(array('uploadMoFile', true, 201, true),
		array($route->methodName, $route->accessLevel > 0, (int) $route->metadata['status'], $route->parameters == array_merge(array($orderId), array_values($body))), 'Protected upload route');
	$callApi = static fn (int $id, array $data) => $restler->dispatchRequest('mrpbdepicking/mos/'.$id.'/upload', 'POST', $data);
	$setRecipients((string) $first, '');
	assertCorrectionUploadStatus(422, static fn () => $callApi($orderId, $body), 'API without recipients');
	assertCorrectionUploadStatus(404, static fn () => $callApi($unknown, $body), 'API with an unknown order');
	assertCorrectionUploadStatus(400, static fn () => $callApi($orderId, array('filename' => 'api.pdf')), 'API without content');
	assertCorrectionUploadStatus(400, static fn () => $callApi($orderId, array('changeDrawingRequested' => 'maybe') + $body), 'API with an invalid flag');
	$user->rights->mrp->write = 0;
	assertCorrectionUploadStatus(403, static fn () => $callApi($orderId, $body), 'API without write permission');
	$user->rights->mrp->write = 1;
	$user->socid = 1;
	assertCorrectionUploadStatus(403, static fn () => $callApi($orderId, $body), 'API with an external user');
	$user->socid = 0;
	assertCorrectionUpload(4, count(correctionEvents($db, $orderId)), 'Rejected API calls create no event');
} finally {
	if ($orderId > 0) {
		foreach (correctionEvents($db, $orderId) as $event) {
			if ($event->delete($user) <= 0) {
				fwrite(STDERR, 'Agenda event '.$event->id.' of the test order was not deleted.'.PHP_EOL);
			}
		}
		correctionUploadQuery($db, 'DELETE FROM '.MAIN_DB_PREFIX.'mrp_mo WHERE rowid = '.$orderId." AND ref LIKE 'CORRECTION-UPLOAD-TEST-%'");
	}
	proc_terminate($server);
	proc_close($server);
	array_map('unlink', glob($root.'/*'));
	rmdir($root);
}

print "MO upload with correction requests: storage, events, recipients, conflicts and rollback verified.\n";
