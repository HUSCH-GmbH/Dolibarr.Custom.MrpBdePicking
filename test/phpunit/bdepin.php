<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli' || getenv('MRPBDEPICKING_TEST_PIN') !== '1') {
	throw new RuntimeException('Run explicitly against the verified test instance.');
}
$documentRoot = getenv('DOLIBARR_DOCUMENT_ROOT');
if (!$documentRoot || !is_file($documentRoot.'/master.inc.php')) {
	throw new RuntimeException('Set DOLIBARR_DOCUMENT_ROOT to the verified htdocs directory.');
}
require_once $documentRoot.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/includes/restler/framework/Luracast/Restler/AutoLoader.php';
spl_autoload_register(Luracast\Restler\AutoLoader::instance());
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/usergroups.lib.php';
require_once dirname(__DIR__, 2).'/class/bdepin.class.php';

use Luracast\Restler\Defaults;
use Luracast\Restler\Restler;
use Luracast\Restler\Scope;

function expectPinTest($condition, string $message): void
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

class PinTestRestler extends Restler
{
	public string $json = '';

	public function getRequestStream()
	{
		$stream = fopen('php://temp', 'r+');
		fwrite($stream, $this->json);
		rewind($stream);
		return $stream;
	}
}

function verifyPinRequest(#[\SensitiveParameter] string $apiKey, #[\SensitiveParameter] string $json, int $status, string $type = 'application/json'): void
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REQUEST_URI'] = '/api/index.php/mrpbdepicking/pin/verify';
	$_SERVER['SCRIPT_NAME'] = '/api/index.php';
	$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
	$_SERVER['SERVER_NAME'] = 'localhost';
	$_SERVER['CONTENT_TYPE'] = $type;
	$_SERVER['HTTP_DOLAPIKEY'] = $apiKey;
	$_GET = array();

	Defaults::$returnResponse = true;
	$restler = new PinTestRestler();
	$restler->json = $json;
	$restler->setSupportedFormats('JsonFormat', 'XmlFormat', 'UploadFormat');
	$restler->addAuthenticationClass('DolibarrApiAccess', '');
	DolibarrApiAccess::$user = null;
	Scope::set('DolibarrApiAccess', new DolibarrApiAccess());
	if (!class_exists('MrpBdePicking', false)) {
		require_once dirname(__DIR__, 2).'/class/api_mrpbdepicking.class.php';
	} else {
		BdePinRequest::protectCurrentRequest();
	}
	$restler->addAPIClass('MrpBdePicking');
	$restler->onCall(static function () use ($restler) {
		// api/index.php uses getRequestData() for MAIN_API_DEBUG.
		$data = $restler->getRequestData();
		expectPinTest(count($data) === 1 && reset($data) === array(), 'The API logger can still see the PIN request body.');
	});

	$body = $restler->handle();
	expectPinTest((int) $restler->responseCode === $status, 'Unexpected HTTP status: '.$restler->responseCode.'; expected '.$status);
	expectPinTest(http_response_code() === $status, 'Restler did not send the expected HTTP status.');
	expectPinTest($status !== 204 || $body === '', '204 must have an empty body.');
}

expectPinTest($db->type === 'mysqli' && isModEnabled('mrpbdepicking'), 'Run with the MySQL driver and module enabled.');
$conf->global->API_COUNTER_ENABLED = 0;
$conf->global->API_IN_TOKEN_TABLE = 0;
$pinTable = MAIN_DB_PREFIX.'mrpbdepicking_bdepin';
$userTable = MAIN_DB_PREFIX.'user';
// Temporary tables on this connection shadow the installed tables without modifying real accounts.
foreach (array($pinTable, $userTable, MAIN_DB_PREFIX.'user_rights') as $table) {
	$temporary = $table.'_pin_test';
	expectPinTest($db->query('CREATE TEMPORARY TABLE '.$temporary.' LIKE '.$table), 'Cannot clone test schema: '.$db->lasterrno());
	expectPinTest($db->query('ALTER TABLE '.$temporary.' RENAME TO '.$table), 'Cannot isolate test table: '.$db->lasterrno());
}
$keyFirst = 'pin-test-'.bin2hex(random_bytes(16));
$keySecond = 'pin-test-'.bin2hex(random_bytes(16));
expectPinTest($db->query('INSERT INTO '.$userTable." (rowid, login, entity, admin, statut, api_key) VALUES
	(101, 'pin-test-one', 1, 1, 1, '".$db->escape($keyFirst)."'), (102, 'pin-test-two', 1, 0, 1, '".$db->escape($keySecond)."')"), 'Cannot insert test accounts.');

$first = new User($db);
$second = new User($db);
foreach (array(101 => $first, 102 => $second) as $id => $account) {
	$account->id = $id;
	$account->entity = 1;
	$account->admin = 1;
	expectPinTest($account->addrights(0, 'mrp', 'read', 1, 1) > 0, 'Cannot assign MRP read permission.');
	$account->loadRights();
}

$user = $first;
expectPinTest(in_array('mrpbdepickingpin', array_column(user_prepare_head($first), 2), true), 'Own PIN tab is missing.');
expectPinTest(!in_array('mrpbdepickingpin', array_column(user_prepare_head($second), 2), true), 'PIN tab is visible on another profile.');

$pins = new BdePin($db);
verifyPinRequest($keyFirst, '{"pin":"0123"}', 403);
foreach (array('012', '01234', '012345', '01a3') as $pin) {
	try {
		$pins->save($first, $pin);
		throw new RuntimeException('Out-of-range PIN accepted.');
	} catch (InvalidArgumentException $exception) {
		expectPinTest($exception->getMessage() === 'MrpBdePinInvalid', 'Unexpected invalid PIN error.');
	}
}
$pins->save($first, '0123');
$storedPin = $db->query('SELECT pin_code FROM '.$pinTable.' WHERE fk_user = 101');
expectPinTest($storedPin && $db->fetch_object($storedPin)->pin_code === '0123', 'The stored PIN must keep its leading zero.');
$db->free($storedPin);
foreach (array(array($second, '0123'), array($first, '9876')) as $index => [$account, $pin]) {
	try {
		$pins->save($account, $pin);
		throw new RuntimeException('Duplicate PIN accepted.');
	} catch (DomainException $exception) {
		expectPinTest($exception->getMessage() === 'MrpBdePinDuplicate', 'Unexpected duplicate error.');
	}
	if ($index === 0) {
		expectPinTest(!$pins->isSet($second), 'Failed assignment created a PIN for the other account.');
		$pins->save($second, '9876');
	}
}

verifyPinRequest($keyFirst, '{"pin":"0123"}', 204);
verifyPinRequest($keyFirst, '{"pin":"9876","user_id":102}', 403);
verifyPinRequest($keySecond, '{"pin":9876}', 403);
verifyPinRequest($keyFirst, '{}', 403);
verifyPinRequest('', '{"pin":"0123"}', 401);
verifyPinRequest('pin-test-invalid-key', '{"pin":"0123"}', 401);
verifyPinRequest($keyFirst, 'pin=0123', 415, 'application/x-www-form-urlencoded');
verifyPinRequest($keyFirst, '{"pin":', 400);
expectPinTest($db->query("UPDATE ".$pinTable." SET pin_code = '01234' WHERE fk_user = 101"), 'Cannot set a legacy PIN in the test table.');
verifyPinRequest($keyFirst, '{"pin":"01234"}', 403);
$pins->save($first, '0124');
verifyPinRequest($keyFirst, '{"pin":"0123"}', 403);
verifyPinRequest($keyFirst, '{"pin":"0124"}', 204, 'application/json; charset=UTF-8');
verifyPinRequest($keySecond, '{"pin":"9876"}', 204);

$db->close();
print "bdepin: OK\n";
