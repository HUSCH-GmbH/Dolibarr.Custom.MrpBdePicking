<?php

// Minimal WebDAV file storage for mocorrectionupload.php.
$root = getenv('MRPBDEPICKING_TEST_WEBDAV_ROOT');
if (PHP_SAPI !== 'cli-server' || !$root || !is_dir($root)) {
	http_response_code(403);
	exit;
}
$file = $root.'/'.hash('sha256', rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)));
if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
	if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '*' && is_file($file)) {
		http_response_code(412);
		exit;
	}
	file_put_contents($file, file_get_contents('php://input'));
	http_response_code(201);
	exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
	http_response_code(is_file($file) && unlink($file) ? 204 : 404);
	exit;
}
http_response_code(405);
