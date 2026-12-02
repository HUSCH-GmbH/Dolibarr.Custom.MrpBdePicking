<?php

use Luracast\Restler\RestException;
use Luracast\Restler\Scope;

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';
require_once __DIR__.'/moautoclose.class.php';
require_once __DIR__.'/mopickingpoint.class.php';
require_once __DIR__.'/moprojectpolicy.class.php';

class ActionsMrpBdePicking extends CommonHookActions
{
	private const CREATE_POINT = 'mrpbdepicking_createpoint';
	private const DELETE_POINT = 'mrpbdepicking_deletepoint';
	private const CONFIRM_DELETE_POINT = 'confirm_mrpbdepicking_deletepoint';

	private DoliDB $db;

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if ($object instanceof Mo && $object->id > 0) {
			$isMoCard = $this->isContext($parameters, 'mocard');
			$isMoProduction = $this->isContext($parameters, 'moproduction');
			if ((($isMoCard || $isMoProduction) && $action === self::CREATE_POINT)
				|| ($isMoCard && $action === self::CONFIRM_DELETE_POINT)) {
				if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
					$action = '';
					$this->error = MoPickingPoint::message($langs, 'NotEnoughPermissions');
					return -1;
				}
				try {
					$points = new MoPickingPoint($this->db);
					if ($action === self::CREATE_POINT) {
						$points->assign($user, $object->id);
					} elseif (GETPOST('confirm', 'alpha') === 'yes') {
						$points->clear($user, $object->id);
					}
				} catch (DomainException | RuntimeException $exception) {
					$action = '';
					$this->error = MoPickingPoint::message($langs, $exception->getMessage());
					return -1;
				}
				header('Location: '.$this->pickingPointPage($object, $isMoProduction), true, 303);
				exit;
			}

			if (($isMoCard || $isMoProduction) && $user->hasRight('mrp', 'write')) {
				if (!empty($object->array_options[MoPickingPoint::OPTION])
					&& (in_array($action, array('classify', 'classin', 'setfk_project'), true)
						|| ($action === 'update' && GETPOSTISSET('fk_project')
							&& max(0, (int) $object->fk_project) !== max(0, GETPOSTINT('fk_project'))))) {
					$action = '';
					$this->error = MoPickingPoint::message($langs, MoPickingPoint::PROJECT_LOCKED);
					return -1;
				}
				if ($action === 'update') {
					// Ordinary card edits must never write the value loaded before the edit.
					unset($object->array_options[MoPickingPoint::OPTION]);
				}
			}
		}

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

	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $extrafields, $langs, $user;

		$isMoCard = $this->isContext($parameters, 'mocard');
		$isMoProduction = $this->isContext($parameters, 'moproduction');
		if ((!$isMoCard && !$isMoProduction) || !$object instanceof Mo || $object->id <= 0
			|| !MoPickingPoint::canWrite($user)
			|| empty($extrafields->attributes[$object->table_element]['type'][MoPickingPoint::FIELD])) {
			return 0;
		}

		$url = $this->pickingPointPage($object, $isMoProduction);
		$hasPoint = !empty($object->array_options[MoPickingPoint::OPTION]);
		// The native MRP action bars do not print HookManager::resPrint.
		if (!$hasPoint && MoPickingPoint::canCreate((int) $object->status)) {
			print '<form method="post" class="inline-block" action="'.dol_escape_htmltag($url).'">'
				.'<input type="hidden" name="token" value="'.newToken().'">'
				.'<input type="hidden" name="action" value="'.self::CREATE_POINT.'">'
				.'<input type="submit" class="butAction" style="line-height: inherit; margin-bottom: 1.4em;" value="'
				.dol_escape_htmltag(MoPickingPoint::message($langs, 'MrpPickingPointCreate')).'"></form>';
		} elseif ($isMoCard && $hasPoint && (int) $object->status === Mo::STATUS_DRAFT) {
			print dolGetButtonAction('', MoPickingPoint::message($langs, 'MrpPickingPointDelete'), 'delete', $url.'&action='.self::DELETE_POINT);
		}
		return 0;
	}

	private function pickingPointPage(Mo $order, bool $production): string
	{
		return DOL_URL_ROOT.'/mrp/'.($production ? 'mo_production.php' : 'mo_card.php').'?id='.(int) $order->id;
	}

	public function formConfirm($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if ($action === self::DELETE_POINT && $this->isContext($parameters, 'mocard') && $object instanceof Mo
			&& $object->id > 0 && (int) $object->status === Mo::STATUS_DRAFT && MoPickingPoint::canWrite($user)
			&& !empty($object->array_options[MoPickingPoint::OPTION])) {
			$form = new Form($this->db);
			$this->resprints = $form->formconfirm(
				$this->pickingPointPage($object, false),
				MoPickingPoint::message($langs, 'MrpPickingPointDelete'),
				$langs->trans('MrpPickingPointConfirmDelete'),
				self::CONFIRM_DELETE_POINT
			);
		}
		return 0;
	}

	public function formDolBanner($parameters, &$object, &$action, $hookmanager)
	{
		if ($object instanceof Mo && $object->id > 0 && $this->isContext($parameters, array('mocard', 'moproduction'))
			&& (!empty($object->array_options[MoPickingPoint::OPTION])
				|| (MoProjectPolicy::enabled() && (int) $object->status !== Mo::STATUS_DRAFT))) {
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
			self::checkApiOrderChanges($db, $method->methodName, $method->parameters);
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

	private static function checkApiOrderChanges(DoliDB $db, string $method, array $parameters): void
	{
		global $langs;

		$apiUser = DolibarrApiAccess::$user;
		if (!$apiUser->hasRight('mrp', 'write')) {
			return;
		}
		$body = $parameters[$method === 'post' ? 0 : 1] ?? null;
		$request = in_array($method, array('post', 'put'), true) && is_array($body) ? $body : array();
		$options = $request['array_options'] ?? null;
		if (array_key_exists(MoPickingPoint::FIELD, $request) || array_key_exists(MoPickingPoint::OPTION, $request)
			|| (is_array($options) && (array_key_exists(MoPickingPoint::FIELD, $options) || array_key_exists(MoPickingPoint::OPTION, $options)))) {
			throw new RestException(403, MoPickingPoint::message($langs, MoPickingPoint::READ_ONLY));
		}

		if (!in_array($method, array('put', 'validate'), true)) {
			return;
		}
		$projectPolicy = MoProjectPolicy::enabled();
		$checksProjectChange = array_key_exists('fk_project', $request);
		if (!$checksProjectChange && (!$projectPolicy || ($method === 'put' && !array_key_exists('status', $request)))) {
			return;
		}
		$id = (int) $parameters[0];
		if (!checkUserAccessToObject($apiUser, array('mrp'), $id, 'mrp_mo', '', 'fk_soc', 'rowid')) {
			return;
		}
		$order = new Mo($db);
		$result = $order->fetchCommon($id, null, '', $checksProjectChange ? 0 : 1);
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
		if ($project !== $newProject) {
			if (!empty($order->array_options[MoPickingPoint::OPTION])) {
				throw new RestException(409, MoPickingPoint::message($langs, MoPickingPoint::PROJECT_LOCKED));
			}
			if ($projectPolicy && $status !== Mo::STATUS_DRAFT) {
				throw new RestException(409, MoProjectPolicy::message($langs, MoProjectPolicy::PROJECT_LOCKED));
			}
		}
		$newStatus = $method === 'validate' ? Mo::STATUS_VALIDATED : (int) ($request['status'] ?? $status);
		if ($projectPolicy && MoProjectPolicy::requiresProject($status, $newStatus)) {
			$key = MoProjectPolicy::releaseError($db, $newProject);
			if ($key !== null) {
				throw new RestException($key === MoProjectPolicy::CHECK_FAILED ? 500 : 409, MoProjectPolicy::message($langs, $key));
			}
		}
	}
}
