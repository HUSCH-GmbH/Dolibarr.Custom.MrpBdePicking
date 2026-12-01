<?php

use Luracast\Restler\RestException;
use Luracast\Restler\Scope;

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';
require_once __DIR__.'/moautoclose.class.php';
require_once __DIR__.'/moprojectpolicy.class.php';

class ActionsMrpBdePicking extends CommonHookActions
{
	private DoliDB $db;

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if ($object instanceof Mo && $object->id > 0 && $user->hasRight('mrp', 'write')
			&& MoProjectPolicy::enabled() && $this->isContext($parameters, array('mocard', 'moproduction'))) {
			$status = (int) $object->status;
			$key = null;
			if ($status !== Mo::STATUS_DRAFT && (in_array($action, array('classify', 'classin'), true)
				|| ($action === 'update' && GETPOSTISSET('fk_project') && GETPOSTINT('fk_project') !== (int) $object->fk_project))) {
				$key = MoProjectPolicy::PROJECT_LOCKED;
			} elseif ($action === 'update' && GETPOSTISSET('status')
				&& MoProjectPolicy::requiresProject($status, GETPOSTINT('status'))) {
				$projectId = GETPOSTISSET('fk_project') ? GETPOSTINT('fk_project') : (int) $object->fk_project;
				$key = MoProjectPolicy::releaseError($this->db, $projectId);
			}
			if ($key !== null) {
				$action = '';
				$this->error = MoProjectPolicy::message($langs, $key);
				return -1;
			}
		}

		if (!$this->isContext($parameters, 'moproduction') || !getDolGlobalInt(MoAutoClose::CONFIG_KEY)
			|| ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !GETPOSTINT('autoclose')
			|| !in_array($action, array('confirm_consumeorproduce', 'confirm_consumeandproduceall'), true)
			|| !$object instanceof Mo || $object->id <= 0 || (int) $object->mrptype !== 0
			|| !$user->hasRight('mrp', 'write')) {
			return 0;
		}

		$mo = new MoAutoClose($this->db);
		if ($mo->fetch($object->id) <= 0) {
			$langs->load('mrpbdepicking@mrpbdepicking');
			$this->error = $mo->error ?: $langs->trans('MrpBdePickingAutoCloseLoadError');
			return -1;
		}
		$mo->thirdparty = $object->thirdparty;
		$mo->context = $object->context;
		$object = $mo;
		return 0;
	}

	public function formDolBanner($parameters, &$object, &$action, $hookmanager)
	{
		if ($object instanceof Mo && $object->id > 0 && (int) $object->status !== Mo::STATUS_DRAFT
			&& MoProjectPolicy::enabled() && $this->isContext($parameters, array('mocard', 'moproduction'))) {
			// The native banner already contains the read-only project; remove only its edit link.
			$parameters['morehtmlref'] = preg_replace(
				'~<a class="editfielda" href="[^"]*[?&]action=classify(?:&amp;|&)[^"]*">.*?</a> ~s',
				'',
				$parameters['morehtmlref']
			);
		}
		return 0;
	}

	public function beforeApiCall($parameters, &$object, &$action, $hookmanager)
	{
		if (($parameters['classfile'] ?? '') !== 'mos') {
			return 0;
		}

		$restler = $object->r;
		$db = $this->db;
		$restler->onCall(static function () use ($restler, $db) {
			$method = $restler->apiMethodInfo;
			if (!isModEnabled('mrpbdepicking') || strcasecmp($method->className, 'Mos') !== 0) {
				return;
			}
			if (MoProjectPolicy::enabled()) {
				self::checkApiProjectPolicy($db, $method->methodName, $method->parameters);
			}
			if ($restler->requestMethod !== 'POST' || !getDolGlobalInt(MoAutoClose::CONFIG_KEY)
				|| !in_array($method->methodName, array('produceAndConsume', 'produceAndConsumeAll'), true)) {
				return;
			}
			$request = $method->parameters[1] ?? null;
			if (!is_array($request) || (array_key_exists('autoclose', $request) && !($request['autoclose'] > 0))) {
				return;
			}
			// This variant creates a new plan and books it in one step, without linked bookings.
			if ($method->methodName === 'produceAndConsumeAll' && !empty($request['arraytoconsume']) && !empty($request['arraytoproduce'])) {
				return;
			}

			// Restler uses this same instance for the native method immediately after onCall.
			$api = Scope::get($method->className);
			$api->mo = new MoAutoClose($db);
		});
		return 0;
	}

	private static function checkApiProjectPolicy(DoliDB $db, string $method, array $parameters): void
	{
		global $langs;

		if (!in_array($method, array('put', 'validate'), true)) {
			return;
		}
		$request = $method === 'put' && is_array($parameters[1] ?? null) ? $parameters[1] : array();
		if ($method === 'put' && !array_key_exists('status', $request) && !array_key_exists('fk_project', $request)) {
			return;
		}
		$apiUser = DolibarrApiAccess::$user;
		$id = (int) $parameters[0];
		if (!$apiUser->hasRight('mrp', 'write') || !checkUserAccessToObject($apiUser, array('mrp'), $id, 'mrp_mo', '', 'fk_soc', 'rowid')) {
			return;
		}
		$order = new Mo($db);
		$result = $order->fetchCommon($id, null, '', 1);
		if ($result === 0) {
			return;
		}
		if ($result < 0) {
			dol_syslog(__METHOD__.': cannot read MO '.$id.': '.$order->error, LOG_ERR);
			throw new RestException(500, MoProjectPolicy::message($langs, MoProjectPolicy::CHECK_FAILED));
		}

		$status = (int) $order->status;
		$project = (int) $order->fk_project;
		$newProject = array_key_exists('fk_project', $request) ? (int) $request['fk_project'] : $project;
		if ($status !== Mo::STATUS_DRAFT && $project !== $newProject) {
			throw new RestException(409, MoProjectPolicy::message($langs, MoProjectPolicy::PROJECT_LOCKED));
		}
		$newStatus = $method === 'validate' ? Mo::STATUS_VALIDATED : (int) ($request['status'] ?? $status);
		if (MoProjectPolicy::requiresProject($status, $newStatus)) {
			$key = MoProjectPolicy::releaseError($db, $newProject);
			if ($key !== null) {
				throw new RestException($key === MoProjectPolicy::CHECK_FAILED ? 500 : 409, MoProjectPolicy::message($langs, $key));
			}
		}
	}
}
