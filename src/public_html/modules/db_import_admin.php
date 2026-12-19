<?php
/*
 * Databases > Import on 2087 (templates/databases.php + dist/js/db-import.js):
 * one AJAX action, ajax-db-import, with op = what to do. JSON out, the result
 * arrays of app/functions/database_import.php (ok, message, error, data):
 *   chunk   id ('' = a new upload), offset, total, name, file chunk: one piece
 *           of a file from the browser               database_import_upload_chunk()
 *   drop    id: throw an upload away                 database_import_upload_drop()
 *   start   database, source upload (+ upload) | home (+ path), empty, force
 *                                                    database_import_start()
 *   job     database: its latest import              database_import_job()
 *   jobs    the imports running or ended today       database_import_jobs()
 *   stop    database                                 database_import_stop()
 * Included by modules/ajax.php (POST only, CSRF checked).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$di_out = function (array $r) {
	echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
};
$P = $_POST;
$op = api_str($P, 'op', 20);
$database = api_str($P, 'database', 64);
$by = 'admin:'.auth_user();

switch ($op) {
case 'chunk':
	$f = $_FILES['chunk'] ?? null;
	if (!$f || !empty($f['error']) || !is_uploaded_file((string)$f['tmp_name']))
		$di_out(result_error('A piece of the file did not arrive'.(!empty($f['error']) ? ' (upload error '.(int)$f['error'].')' : '').'.'));
	$id = api_str($P, 'id', 16);
	$di_out(database_import_upload_chunk($id, (int)($P['offset'] ?? -1), (int)($P['total'] ?? 0), api_str($P, 'name', 255), $f['tmp_name'], $by));

case 'drop':
	$di_out(database_import_upload_drop(api_str($P, 'id', 16)));

case 'start':
	$di_out(database_import_start($database, array(
		'source' => api_str($P, 'source', 10),
		'upload' => api_str($P, 'upload', 16),
		'path'   => api_str($P, 'path', 1000),
		'empty'  => (bool)api_bool($P, 'empty'),
		'force'  => (bool)api_bool($P, 'force'),
	), $by));

case 'job':
	if (!valid_mysql_db_name($database))
		$di_out(result_error('Not a database name.'));
	$j = database_import_job($database);
	$di_out(result_ok('', array('job' => $j ? database_import_public($j) : null)));

case 'jobs':
	$di_out(result_ok('', array('jobs' => database_import_jobs())));

case 'stop':
	if (!valid_mysql_db_name($database))
		$di_out(result_error('Not a database name.'));
	$di_out(database_import_stop($database));
}
$di_out(result_error('Unknown request.'));
