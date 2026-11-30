<?php
/* Copyright (C) 2026 HUSCH GmbH
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\Format\JsonFormat;
use Luracast\Restler\RestException;
use Luracast\Restler\Restler;
use Luracast\Restler\Scope;
use Luracast\Restler\Util;

final class BdePinRequest extends JsonFormat
{
	private Restler $api;
	private ?string $pin = null;

	private function __construct(Restler $api)
	{
		$this->api = $api;
	}

	public static function protectCurrentRequest(): void
	{
		$api = Util::$restler;
		if (!$api instanceof Restler) {
			return;
		}

		$format = new self($api);
		Scope::set('JsonFormat', $format);
		$api->onRoute(static function () use ($api, $format) {
			if (!$format->isPinRoute()) {
				return;
			}
			$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
			if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $api->requestFormat !== $format || $contentType !== self::MIME) {
				throw new RestException(415, 'Use POST with application/json');
			}
			if ($_GET) {
				throw new RestException(400, 'Query parameters are not supported');
			}
			if (empty($_SERVER['HTTP_DOLAPIKEY'])) {
				throw new RestException(401);
			}
		});
	}

	public function decode(#[\SensitiveParameter] $data)
	{
		if (!$this->isPinRoute()) {
			return parent::decode($data);
		}
		if (strlen($data) > 1024) {
			throw new RestException(400, 'Invalid PIN request');
		}

		$body = parent::decode($data);
		$this->pin = is_string($body['pin'] ?? null) ? $body['pin'] : null;

		// Dolibarr's onCall logger reads Restler's decoded request data.
		return array();
	}

	public static function takePin(): ?string
	{
		$api = Scope::get('Restler');
		if (!($api instanceof Restler) || !($api->requestFormat instanceof self) || !$api->requestFormat->isPinRoute()) {
			dol_syslog(__METHOD__.': PIN request protection is not active', LOG_ERR);
			throw new RestException(503);
		}

		$pin = $api->requestFormat->pin;
		$api->requestFormat->pin = null;
		return $pin;
	}

	private function isPinRoute(): bool
	{
		return $this->api->requestMethod === 'POST' && strcasecmp($this->api->url ?? '', 'mrpbdepicking/pin/verify') === 0;
	}
}
