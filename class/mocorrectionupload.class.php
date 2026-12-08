<?php

require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
require_once DOL_DOCUMENT_ROOT.'/mrp/class/mo.class.php';

/**
 * Stores a scanned document of a manufacturing order and requests corrections through agenda events.
 */
class MoCorrectionUpload
{
	public const DRAWING_USERS = 'MRPBDEPICKING_DRAWING_CORRECTION_USERS';
	public const PRODUCTIONPLAN_USERS = 'MRPBDEPICKING_PRODUCTIONPLAN_CORRECTION_USERS';
	public const ORDER_MISSING = 'MrpPickingPointOrderMissing';
	public const FAILED = 'MrpBdeCorrectionEventFailed';
	public const FAILED_FILE_KEPT = 'MrpBdeCorrectionEventFailedFileKept';

	// Response key => recipient setting and translation key prefix.
	private const CORRECTIONS = array(
		'drawingCorrectionEventId' => array(self::DRAWING_USERS, 'MrpBdeCorrectionDrawing'),
		'productionplanCorrectionEventId' => array(self::PRODUCTIONPLAN_USERS, 'MrpBdeCorrectionProductionplan'),
	);

	public function __construct(private DoliDB $db, private MoCorrectionFileStore $files)
	{
	}

	/**
	 * @return int[] Configured user IDs in stored order
	 */
	public static function recipients(string $setting): array
	{
		$ids = array();
		foreach (explode(',', getDolGlobalString($setting)) as $value) {
			$id = (int) $value;
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}
		return array_values($ids);
	}

	/**
	 * @param mixed $filename     Validated by the file store
	 * @param mixed $filecontent  Validated by the file store
	 * @param mixed $fileencoding Validated by the file store
	 * @return array{name:string,path:string,size:int,mimeType:string,drawingCorrectionEventId:?int,productionplanCorrectionEventId:?int}
	 * @throws DomainException  Translation key with the HTTP status as code
	 * @throws RuntimeException Translation key; the events could not be created
	 */
	public function upload(User $user, int $orderId, $filename, $filecontent, $fileencoding, bool $drawing, bool $productionplan): array
	{
		$order = new Mo($this->db);
		if ($order->fetch($orderId) <= 0) {
			throw new DomainException(self::ORDER_MISSING, 404);
		}

		$requested = array_filter(array('drawingCorrectionEventId' => $drawing, 'productionplanCorrectionEventId' => $productionplan));
		$recipients = array();
		foreach (array_keys($requested) as $key) {
			$recipients[$key] = self::recipients(self::CORRECTIONS[$key][0]);
			if (!$recipients[$key]) {
				throw new DomainException(self::CORRECTIONS[$key][1].'UsersMissing', 422);
			}
		}

		$file = $this->files->upload('mrp', $orderId, $filename, $filecontent, '', $fileencoding);
		try {
			$eventIds = $this->createEvents($user, $order, $file['path'], $recipients);
		} catch (Throwable $exception) {
			dol_syslog(__METHOD__.': correction events failed for MO '.$orderId.': '.$exception->getMessage(), LOG_ERR);
			throw new RuntimeException($this->removeFile($orderId, $file['path']) ? self::FAILED : self::FAILED_FILE_KEPT, 0, $exception);
		}

		return $file + array_replace(array_fill_keys(array_keys(self::CORRECTIONS), null), $eventIds);
	}

	protected function newEvent(): ActionComm
	{
		return new ActionComm($this->db);
	}

	/**
	 * @param array<string,int[]> $recipients User IDs by response key
	 * @return array<string,int> Event IDs by response key
	 */
	private function createEvents(User $user, Mo $order, string $path, array $recipients): array
	{
		global $langs;

		if (!$recipients) {
			return array();
		}
		$langs->load('mrpbdepicking@mrpbdepicking');
		if (!$this->db->begin()) {
			throw new RuntimeException('begin: '.$this->db->lasterror());
		}
		$committed = false;
		try {
			$eventIds = array();
			foreach ($recipients as $key => $userIds) {
				$event = $this->newEvent();
				$event->type_code = 'AC_OTH';
				$event->label = $langs->transnoentitiesnoconv(self::CORRECTIONS[$key][1].'Requested', $order->ref);
				$event->note_private = $langs->transnoentitiesnoconv('MrpBdeCorrectionUploadedFile', $path);
				$event->datep = dol_now();
				$event->percentage = 0;
				$event->elementtype = $order->element;
				$event->elementid = $order->id;
				$event->userownerid = $userIds[0];
				foreach ($userIds as $userId) {
					$event->userassigned[$userId] = array('id' => $userId, 'transparency' => 0);
				}
				if ($event->create($user) <= 0) {
					throw new RuntimeException($event->errorsToString());
				}
				$eventIds[$key] = (int) $event->id;
			}
			if (!$this->db->commit()) {
				throw new RuntimeException('commit: '.$this->db->lasterror());
			}
			$committed = true;
			return $eventIds;
		} finally {
			if (!$committed && !$this->db->rollback()) {
				dol_syslog(__METHOD__.': rollback failed for MO '.$order->id.': '.$this->db->lasterror(), LOG_ERR);
			}
		}
	}

	private function removeFile(int $orderId, string $path): bool
	{
		try {
			$removed = $this->files->remove($orderId, $path);
		} catch (Exception $exception) {
			$removed = false;
		}
		if (!$removed) {
			dol_syslog(__METHOD__.': uploaded file of MO '.$orderId.' could not be removed: '.$path, LOG_ERR);
		}
		return $removed;
	}
}
