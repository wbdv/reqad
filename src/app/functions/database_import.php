<?php
/*
 * Importing an SQL dump into a database (2087 Databases > Import, `reqad db
 * import`), without phpMyAdmin: the file is fed to the mysql client by a
 * background job, so its size and the time it takes do not matter.
 *
 * Sources: a file uploaded from the browser in chunks (database_import_upload_
 * chunk(), kept in DB_IMPORT_UPLOADS until the job has used it), a file in the
 * home folder of the account that owns the database (read AS the account by
 * fm-helper's download verb, never by root), or - root's CLI only - a file of
 * root's outside /home. Plain SQL, .gz, .bz2, .xz, .zst, or a .zip holding one
 * dump (which may itself be compressed); told apart by their first bytes.
 *
 * The job is unit reqad-dbimport-<database> running `reqad db __import
 * <database>` (database_import_run()), one at a time per database; its state
 * is log/db-import/<database>.json (database_import_job()).
 *
 * What is in the dump is not trusted (an account may have written it): it is
 * loaded by a MySQL login made for the job, rqimp-<hex>@localhost, that has
 * all privileges on that one database only (dropped when the job ends, and
 * left out of every list of users like phpMyAdmin's rqpma- logins:
 * database_hidden_user()). On the way, sed blanks what that login may not
 * run or what would load elsewhere - USE, CREATE / DROP DATABASE, DEFINER
 * clauses, SET @@GLOBAL / SQL_LOG_BIN - keeping the line numbers mysql gives
 * in its errors, and MySQL 8's utf8mb4_0900_* collations become
 * utf8mb4_unicode_520_ci (MariaDB has none of them). Views, triggers, routines
 * and events the dump made belong to the job's login then; before it is
 * dropped they are given to the database's own user (database_import_definers()),
 * never to root: a trigger runs as its definer.
 */

define('DB_IMPORT_UPLOADS', _PATH.'/tmp/db-import');     // the panel's (reqad 0700): uploaded files
define('DB_IMPORT_WORK', '/var/lib/reqad/db-import');     // root's (0700): the job's login file, copies from homes
define('DB_IMPORT_UPLOAD_TTL', 86400);                    // an upload no job is using goes after a day

function database_import_user_prefix() {
	return 'rqimp-';
}

/* MySQL logins the panel makes for itself (phpMyAdmin visits of the account
   panel, import jobs): never listed as a database's users. */
function database_hidden_user($user) {
	$user = (string)$user;
	return strpos($user, 'rqpma-') === 0 || strpos($user, database_import_user_prefix()) === 0;
}

function database_import_jobs_dir() {
	return _PATH.'/log/db-import';
}

function database_import_unit($database) {
	return 'reqad-dbimport-'.$database;
}

/* What a file is, from its first bytes: gzip, bzip2, xz, zstd, zip, sql, or
   '' (something else: no SQL). */
function database_import_kind($head) {
	$head = (string)$head;
	if (strncmp($head, "\x1f\x8b", 2) === 0) return 'gzip';
	if (strncmp($head, "PK\x03\x04", 4) === 0 || strncmp($head, "PK\x05\x06", 4) === 0) return 'zip';
	if (strncmp($head, 'BZh', 3) === 0) return 'bzip2';
	if (strncmp($head, "\xfd7zXZ\x00", 6) === 0) return 'xz';
	if (strncmp($head, "\x28\xb5\x2f\xfd", 4) === 0) return 'zstd';
	if ($head === '' || strpos(substr($head, 0, 65536), "\0") !== false)
		return '';
	return 'sql';
}

/* The command that unpacks a kind on the way, '' for plain SQL, null when this
   server cannot. */
function database_import_decoder($kind) {
	$bin = array('gzip' => 'gzip', 'bzip2' => 'bzip2', 'xz' => 'xz', 'zstd' => 'zstd')[$kind] ?? null;
	if ($kind === 'sql')
		return '';
	if ($bin === null)
		return null;
	foreach (array('/usr/bin/', '/bin/', '/usr/local/bin/') as $d)
		if (is_executable($d.$bin))
			return $d.$bin.' -dc';
	return null;
}

function database_import_kinds_text() {
	return 'plain SQL, or SQL compressed with gzip (.gz), bzip2 (.bz2), xz (.xz), zstd (.zst) or zip (.zip, one dump in it)';
}

/* ---- uploads ------------------------------------------------------------------------- */

function database_import_upload_dir() {
	if (!is_dir(DB_IMPORT_UPLOADS) && @mkdir(DB_IMPORT_UPLOADS, 0700, true) && function_exists('posix_geteuid') && posix_geteuid() === 0) {
		/* made by root (the CLI, the unit): the panel writes the uploads */
		@chown(DB_IMPORT_UPLOADS, fileowner(_PATH.'/log'));
		@chgrp(DB_IMPORT_UPLOADS, filegroup(_PATH.'/log'));
	}
	return DB_IMPORT_UPLOADS;
}

function database_import_upload_valid($id) {
	return is_string($id) && preg_match('/^[0-9a-f]{16}$/', $id) === 1;
}

function database_import_upload_get($id) {
	if (!database_import_upload_valid($id))
		return null;
	$dir = database_import_upload_dir();
	$m = json_decode((string)@file_get_contents($dir.'/'.$id.'.json'), true);
	if (!is_array($m) || !is_file($dir.'/'.$id.'.part'))
		return null;
	clearstatcache(true, $dir.'/'.$id.'.part');
	$m['id'] = $id;
	$m['have'] = (int)filesize($dir.'/'.$id.'.part');
	$m['file'] = $dir.'/'.$id.'.part';
	$m['done'] = $m['have'] === (int)$m['total'];
	return $m;
}

/* Uploads no running job is using, older than a day (or all of them that a
   job of $database used, once it ended). */
function database_import_uploads_clean() {
	$busy = array();
	foreach (database_import_jobs() as $j)
		if (in_array($j['state'] ?? '', array('queued', 'running'), true) && !empty($j['source']['upload']))
			$busy[] = $j['source']['upload'];
	foreach (glob(database_import_upload_dir().'/*.json') ?: array() as $f) {
		$id = basename($f, '.json');
		if (in_array($id, $busy, true) || @filemtime($f) > time() - DB_IMPORT_UPLOAD_TTL)
			continue;
		@unlink(DB_IMPORT_UPLOADS.'/'.$id.'.part');
		@unlink($f);
	}
}

function database_import_upload_drop($id) {
	if (!database_import_upload_valid($id))
		return result_error('There is no such upload.');
	foreach (database_import_jobs() as $j)
		if (in_array($j['state'] ?? '', array('queued', 'running'), true) && ($j['source']['upload'] ?? '') === $id)
			return result_error('An import is using that file.');
	@unlink(DB_IMPORT_UPLOADS.'/'.$id.'.part');
	@unlink(DB_IMPORT_UPLOADS.'/'.$id.'.json');
	return result_ok('');
}

/*
 * One piece of an upload. $id '' with $offset 0 starts one ($total bytes, file
 * name $name); $file is the piece (a file PHP received). The pieces come in
 * order: one at another offset than what is there is refused, with have = the
 * bytes there, so the page can go on from there. Returns data {id, have, done}.
 */
function database_import_upload_chunk($id, $offset, $total, $name, $file, $by = '') {
	$offset = (int)$offset;
	$total = (int)$total;
	$dir = database_import_upload_dir();
	if (!is_dir($dir) || !is_writable($dir))
		return result_error("$dir cannot be written.");
	if ($id === '') {
		if ($offset !== 0 || $total <= 0)
			return result_error('Not a valid upload.');
		database_import_uploads_clean();
		$free = (float)@disk_free_space($dir);
		if ($free < $total + 268435456)
			return result_error('There is not enough disk space for this file: '.round($free / 1048576).' MB free, it has '.round($total / 1048576).' MB.');
		$name = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]+/', '', basename(str_replace('\\', '/', (string)$name))));
		$id = bin2hex(random_bytes(8));
		$old = umask(077);
		$ok = @file_put_contents($dir.'/'.$id.'.json', json_encode(array('name' => substr($name !== '' ? $name : 'upload.sql', 0, 200),
		                         'total' => $total, 'created' => time(), 'by' => (string)$by), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false
		       && @touch($dir.'/'.$id.'.part');
		umask($old);
		if (!$ok)
			return result_error('The upload could not be started.');
	}
	$u = database_import_upload_get($id);
	if (!$u)
		return result_error('That upload is gone. Choose the file again.', array('code' => 'gone'));
	if ($u['done'])
		return result_ok('', array('id' => $id, 'have' => $u['have'], 'done' => true));
	if ($offset !== $u['have'])
		return result_error('That piece does not follow what has arrived.', array('code' => 'offset', 'id' => $id, 'have' => $u['have']));
	$size = (int)@filesize($file);
	if ($size <= 0 || $u['have'] + $size > (int)$u['total'])
		return result_error('That piece does not fit the file.');
	$in = @fopen($file, 'rb');
	$out = @fopen($u['file'], 'ab');
	$n = ($in && $out) ? stream_copy_to_stream($in, $out) : false;
	if ($in) fclose($in);
	if ($out) fclose($out);
	if ($n !== $size) {
		/* back to where it was, so the piece can be sent again */
		$h = @fopen($u['file'], 'r+b');
		if ($h) { ftruncate($h, $u['have']); fclose($h); }
		return result_error('The piece could not be saved (is the disk full?).');
	}
	@touch($dir.'/'.$id.'.json');
	$have = $u['have'] + $size;
	return result_ok('', array('id' => $id, 'have' => $have, 'done' => $have === (int)$u['total']));
}

/* ---- jobs ---------------------------------------------------------------------------- */

/* Write a database's job state (merged into what is there unless it starts
   one). Root (the unit) leaves the file to the folder's owner (reqad). */
function database_import_job_put($database, array $set, $replace = false) {
	$dir = database_import_jobs_dir();
	if (!is_dir($dir) && @mkdir($dir, 0750) && function_exists('posix_geteuid') && posix_geteuid() === 0) {
		@chown($dir, fileowner(_PATH.'/log'));
		@chgrp($dir, filegroup(_PATH.'/log'));
	}
	$j = $replace ? $set : array_merge(database_import_job_read($database) ?: array(), $set);
	$j['database'] = $database;
	$tmp = $dir.'/.'.$database.'.'.getmypid();
	if (@file_put_contents($tmp, json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) === false)
		return false;
	@chmod($tmp, 0640);
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
		@chown($tmp, fileowner($dir));
		@chgrp($tmp, filegroup($dir));
	}
	return @rename($tmp, $dir.'/'.$database.'.json');
}

function database_import_job_read($database) {
	if (!valid_mysql_db_name($database))
		return null;
	$j = json_decode((string)@file_get_contents(database_import_jobs_dir().'/'.$database.'.json'), true);
	return is_array($j) ? $j : null;
}

function database_import_unit_active($database) {
	exec('systemctl is-active --quiet '.escapeshellarg(database_import_unit($database)).' 2>/dev/null', $o, $rc);
	return $rc === 0;
}

/* The database's latest import (state queued|running|ok|failed|stopped, step,
   done / total bytes of the file read, source {kind, name, size}, message,
   errors, warnings, tables, by, queued / started / finished), or null. One
   that still says running once its unit is gone is ended here, and the
   job's MySQL login dropped. */
function database_import_job($database) {
	$j = database_import_job_read($database);
	if (!$j || !in_array($j['state'] ?? '', array('queued', 'running'), true))
		return $j;
	if (database_import_unit_active($database))
		return $j;
	if (($j['state'] ?? '') === 'queued' && (int)($j['queued'] ?? 0) > time() - 30)
		return $j;      // its unit is starting
	usleep(200000);
	$j = database_import_job_read($database);
	if (!in_array($j['state'] ?? '', array('queued', 'running'), true))
		return $j;
	if (!empty($j['login']))
		database_import_login_drop($j['login']);
	if (!empty($j['remove']) && ($j['source']['kind'] ?? '') === 'home')
		files_delete((string)$j['source']['account'], array((string)$j['source']['path']));
	$stop = is_file(database_import_jobs_dir().'/'.$database.'.stop');
	@unlink(database_import_jobs_dir().'/'.$database.'.stop');
	$j['state'] = $stop ? 'stopped' : 'failed';
	$j['finished'] = time();
	$j['message'] = ($stop ? 'The import was stopped.' : 'The import ended before it finished (the server was restarted, or it was stopped by hand).')
	              .' The tables it loaded until then stay in '.$database.'.';
	database_import_job_put($database, $j, true);
	return $j;
}

/* The imports of every database: the running ones and those of the last day. */
function database_import_jobs() {
	$out = array();
	foreach (glob(database_import_jobs_dir().'/*.json') ?: array() as $f) {
		$d = basename($f, '.json');
		if (!valid_mysql_db_name($d) || !($j = database_import_job_read($d)))
			continue;
		if (in_array($j['state'] ?? '', array('queued', 'running'), true))
			$j = database_import_job($d);
		if (in_array($j['state'] ?? '', array('queued', 'running'), true) || (int)($j['finished'] ?? 0) > time() - 86400)
			$out[$d] = database_import_public($j);
	}
	return $out;
}

/* A job as the page and the CLI show it (never the login). */
function database_import_public(array $j) {
	unset($j['login'], $j['path_abs']);
	$j['upload_left'] = !empty($j['source']['upload']) && in_array($j['state'] ?? '', array('failed', 'stopped'), true)
	                    && database_import_upload_get($j['source']['upload']) !== null;
	return $j;
}

/* A file in the database owner's home folder: {size, name} or a reason. */
function database_import_home_file($account, $path) {
	$path = trim(str_replace('\\', '/', (string)$path));
	if (strpos($path, '~/') === 0)
		$path = substr($path, 2);
	$path = trim($path, '/');
	if ($path === '' || strlen($path) > 1000 || preg_match('#(^|/)\.\.?(/|$)|//|[\x00-\x1f]#', $path))
		return 'Give the file\'s place in the home folder of '.$account.', like backups/shop.sql.gz.';
	$i = strrpos($path, '/');
	$dir = $i === false ? '' : substr($path, 0, $i);
	$base = $i === false ? $path : substr($path, $i + 1);
	$r = files_list($account, $dir);
	if (!$r['ok'])
		return "~/$path: ".$r['error'];
	foreach ((array)($r['data']['entries'] ?? array()) as $e)
		if (($e['n'] ?? '') === $base) {
			$t = $e['t'] ?? '';
			if ($t === 'f' || ($t === 'l' && ($e['lt'] ?? '') === 'f'))
				return array('path' => $path, 'name' => $base, 'size' => (int)($e['s'] ?? 0));
			return "~/$path is not a file.";
		}
	return "There is no ~/$path in the home folder of $account.";
}

/*
 * Start an import into $database. $o: source upload (+ upload: its id, from
 * database_import_upload_chunk()) | home (+ path: relative to the home of the
 * account that owns the database) | file (+ path: absolute; root only, a
 * file of root's outside /home); empty (true = delete the tables, views,
 * routines and events in the database first); force (true = go on after an
 * SQL error, as mysql --force); remove (source home: delete the file AS the
 * account when the import has ended, however it went - the account panel
 * uploads into ~/tmp for it).
 */
function database_import_start($database, array $o, $by = '') {
	if (!db_is_managed($database))
		return result_error("There is no database $database.");
	$cur = database_import_job($database);
	if ($cur && in_array($cur['state'] ?? '', array('queued', 'running'), true))
		return result_error("An import into $database is running already.", array('job' => database_import_public($cur)));
	$kind = (string)($o['source'] ?? '');
	$src = array('kind' => $kind);
	$abs = '';
	if ($kind === 'upload') {
		$u = database_import_upload_get((string)($o['upload'] ?? ''));
		if (!$u)
			return result_error('The uploaded file is gone. Choose it again.');
		if (!$u['done'])
			return result_error('The file has not arrived whole yet.');
		$src += array('upload' => $u['id'], 'name' => $u['name'], 'size' => $u['have']);
	} elseif ($kind === 'home') {
		$acct = database_owner($database);
		if ($acct === '')
			return result_error("$database belongs to no hosting account, so there is no home folder to take a file from. Upload the file instead.");
		$f = database_import_home_file($acct, (string)($o['path'] ?? ''));
		if (!is_array($f))
			return result_error($f);
		$src += array('account' => $acct, 'path' => $f['path'], 'name' => $f['name'], 'size' => $f['size']);
	} elseif ($kind === 'file') {
		if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
			return result_error('Only root can import a file of the server by its path.');
		$p = (string)($o['path'] ?? '');
		$real = $p !== '' ? realpath($p) : false;
		if ($real === false || !is_file($real))
			return result_error("There is no file $p.");
		/* a file in a home is the account's: it could lead root anywhere (a link) */
		if (strpos($real.'/', '/home/') === 0 || @fileowner($real) !== 0)
			return result_error("$real is not root's own file outside /home. A file in an account's home folder is imported with --home (read as the account).");
		$src += array('name' => basename($real), 'size' => (int)filesize($real));
		$abs = $real;
	} else
		return result_error('Choose the file to import.');
	if ($src['size'] <= 0)
		return result_error($src['name'].' is empty.');

	@unlink(database_import_jobs_dir().'/'.$database.'.stop');
	$j = array('id' => bin2hex(random_bytes(6)), 'state' => 'queued', 'step' => '', 'done' => 0, 'total' => $src['size'],
	           'source' => $src, 'empty' => !empty($o['empty']), 'force' => !empty($o['force']), 'by' => (string)$by,
	           'remove' => $kind === 'home' && !empty($o['remove']),
	           'queued' => time(), 'started' => 0, 'finished' => 0, 'message' => '', 'errors' => array(), 'warnings' => array());
	if ($abs !== '')
		$j['path_abs'] = $abs;
	if (!database_import_job_put($database, $j, true))
		return result_error('The import could not be queued: '.database_import_jobs_dir().' cannot be written.');
	$cmd = server_sudo().'systemd-run --quiet --collect --unit='.escapeshellarg(database_import_unit($database))
	     .' --description='.escapeshellarg('Reqad import of '.$src['name'].' into '.$database)
	     .' -p RuntimeMaxSec=172800 -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7'
	     .' -- '._PATH.'/bin/reqad db __import '.escapeshellarg($database).' 2>&1';
	exec($cmd, $out, $rc);
	if ($rc !== 0) {
		$msg = trim(implode(' ', $out));
		database_import_job_put($database, array('state' => 'failed', 'finished' => time(), 'message' => 'Could not start: '.substr($msg, 0, 300)));
		return result_error('The import could not start: '.$msg);
	}
	route_log('import '.$src['name'].' ('.$kind.', '.$src['size'].' bytes) into database '.$database.(!empty($o['empty']) ? ' (emptied first)' : ''));
	return result_ok("The import of {$src['name']} into $database started.", array('job' => database_import_public(database_import_job_read($database))));
}

/* Stop a running import: it stops at the next piece of the file (mysql ends
   the statement it is in); asked again after 20 s, its unit is stopped. */
function database_import_stop($database) {
	$j = database_import_job($database);
	if (!$j || !in_array($j['state'] ?? '', array('queued', 'running'), true))
		return result_error("No import into $database is running.");
	$flag = database_import_jobs_dir().'/'.$database.'.stop';
	if (is_file($flag) && @filemtime($flag) < time() - 20) {
		exec(server_sudo().'systemctl stop '.escapeshellarg(database_import_unit($database)).' 2>&1');
		database_import_job($database);
	} else
		@touch($flag);
	route_log("stop the import into database $database");
	return result_ok('The import is stopping.', array('job' => database_import_public(database_import_job_read($database) ?: array())));
}

/* ---- the runner (root, in the unit) -------------------------------------------------- */

/* The mysql client's switches for SQL that is not ours (a dump, or names and
   bodies a dump made): no client commands (\! system, source, tee, connect -
   only DELIMITER stays), no LOAD DATA LOCAL (the client would read the file). */
function database_import_client_flags() {
	static $f = null;
	if ($f === null)
		$f = ' --binary-mode --local-infile=0'.(strpos((string)shell_exec('mysql --help 2>/dev/null'), '--sandbox') !== false ? ' --sandbox' : '');
	return $f;
}

/* Who runs the mysql client that reads the dump: never root. The database's
   account (the login it gets has no more than the account has), else nobody.
   [uid, gid] or null. */
function database_import_client_user($database) {
	$acct = function_exists('database_owner') ? (string)database_owner($database) : '';
	$pw = $acct !== '' ? @posix_getpwnam($acct) : false;
	if (!$pw || (int)$pw['uid'] < 1000)
		$pw = @posix_getpwnam('nobody');
	return $pw && (int)$pw['uid'] > 0 ? array((int)$pw['uid'], (int)$pw['gid']) : null;
}

/* Root's mysql with $sql on stdin: [exit code, output]. */
function database_import_root_sql($sql, $db = '', $args = '') {
	$p = proc_open('mysql --default-character-set=utf8mb4'.database_import_client_flags().' '.$args.' '.($db !== '' ? escapeshellarg($db) : '').' 2>&1',
	               array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $pp);
	if (!is_resource($p))
		return array(1, 'mysql could not start');
	fwrite($pp[0], $sql);
	fclose($pp[0]);
	$out = stream_get_contents($pp[1]);
	fclose($pp[1]);
	return array(proc_close($p), trim((string)$out));
}

function database_import_login_drop($login) {
	if (!preg_match('/^rqimp-[0-9a-f]{10}$/', (string)$login))
		return;
	$sql = "DROP USER IF EXISTS '".$login."'@'localhost';";
	if (function_exists('posix_geteuid') && posix_geteuid() === 0)
		database_import_root_sql($sql);
	else
		mysql_exec($sql);
	@unlink(DB_IMPORT_WORK.'/'.$login.'.cnf');
}

/* The sed program run over the dump (see the top of this file). Lines are
   blanked, not deleted, so mysql's "at line N" is the file's own line. */
function database_import_sed() {
	$id = '(`[^`]*`|\'[^\']*\'|[A-Za-z0-9_.%-]+)';
	return array(
		's/\r$//',
		's/DEFINER[[:space:]]*=[[:space:]]*'.$id.'@'.$id.'//g',
		'/^[[:space:]]*USE[[:space:]]/Is/.*//',
		'/^[[:space:]]*(\/\*![0-9]+[[:space:]]*)?(CREATE|DROP)[[:space:]]+(DATABASE|SCHEMA)[[:space:]]/Is/.*//',
		'/^[[:space:]]*(\/\*![0-9]+[[:space:]]*)?SET[[:space:]]+@@(GLOBAL\.|SESSION\.SQL_LOG_BIN|SQL_LOG_BIN)/Is/.*//',
		's/utf8mb4_0900_[a-z_]+/utf8mb4_unicode_520_ci/g',
	);
}

/* Give what the job's login made (views, triggers, routines, events) to
   $owner (the database's own user), as root: '' or what went wrong. Views
   are altered, triggers made again in their order (their bodies hold ';',
   hence the delimiter), routines and events changed in mysql.proc / .event. */
function database_import_definers($database, $login, $owner) {
	/* the bodies come from the dump: a delimiter made now cannot be in them */
	$dl = '$$'.bin2hex(random_bytes(6));      // the client keeps at most 15 characters of a delimiter
	$q = function ($s) { return "'".str_replace(array('\\', "'"), array('\\\\', "\\'"), $s)."'"; };
	$d = $q($database);
	$old = $q($login.'@localhost');
	$new = "''".$owner."''@''localhost''";      // inside the SQL string literals below
	$bt = function ($col) { return "REPLACE($col, '`', '``')"; };
	$gen = "SELECT CONCAT('ALTER ALGORITHM=', ALGORITHM, ' DEFINER=$new SQL SECURITY ', SECURITY_TYPE,"
	     ." ' VIEW `', ".$bt('TABLE_SCHEMA').", '`.`', ".$bt('TABLE_NAME').", '` AS ', VIEW_DEFINITION,"
	     ." IF(CHECK_OPTION = 'NONE', '', CONCAT(' WITH ', CHECK_OPTION, ' CHECK OPTION')), '$dl')"
	     ." FROM information_schema.VIEWS WHERE TABLE_SCHEMA = $d AND DEFINER = $old;\n"
	     ."SELECT CONCAT('SET SESSION sql_mode = ', QUOTE(SQL_MODE), '$dl\\n',"
	     ." 'DROP TRIGGER `', ".$bt('TRIGGER_SCHEMA').", '`.`', ".$bt('TRIGGER_NAME').", '`$dl\\n',"
	     ." 'CREATE DEFINER=$new TRIGGER `', ".$bt('TRIGGER_SCHEMA').", '`.`', ".$bt('TRIGGER_NAME').", '` ',"
	     ." ACTION_TIMING, ' ', EVENT_MANIPULATION, ' ON `', ".$bt('EVENT_OBJECT_SCHEMA').", '`.`', ".$bt('EVENT_OBJECT_TABLE').", '` FOR EACH ROW ',"
	     ." ACTION_STATEMENT, '$dl')"
	     ." FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = $d AND DEFINER = $old"
	     ." ORDER BY EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER;\n";
	list($rc, $stmts) = database_import_root_sql($gen, '', '-N -B --raw');
	if ($rc !== 0)
		return $stmts;
	if (trim($stmts) !== '') {
		list($rc, $o) = database_import_root_sql("DELIMITER $dl\n".$stmts."\nDELIMITER ;\n", $database);
		if ($rc !== 0)
			return $o;
	}
	list($rc, $o) = database_import_root_sql("UPDATE mysql.proc SET definer = ".$q($owner.'@localhost')." WHERE db = $d AND definer = $old;\n"
	                                        ."UPDATE mysql.event SET definer = ".$q($owner.'@localhost')." WHERE db = $d AND definer = $old;\n");
	return $rc !== 0 ? $o : '';
}

/* The user what the dump made (views, triggers, routines, events) is given
   to: a local user of $database with no server-wide privileges and no roles,
   whose every grant is on databases of the same account (on this database
   alone when it has no account) - a trigger runs as its definer, so a user
   that also reached other databases would take the dump there. '' if none. */
function database_import_owner_user($database) {
	$acct = function_exists('database_owner') ? (string)database_owner($database) : '';
	foreach (db_local_users($database) as $u) {
		if (database_hidden_user($u) || !valid_mysql_identifier($u))
			continue;
		$uq = mysql_quote($u);
		/* server-wide privileges: any *_priv column of its mysql.user row */
		list($rc, $o) = database_import_root_sql("SELECT * FROM mysql.user WHERE User = $uq AND Host = 'localhost';", '', '-B');
		$rows = explode("\n", $rc === 0 ? $o : '');
		if (count($rows) !== 2)
			continue;
		$cols = explode("\t", $rows[0]);
		$vals = explode("\t", $rows[1]);
		$global = false;
		foreach ($cols as $i => $col)
			if (substr($col, -5) === '_priv' && ($vals[$i] ?? '') === 'Y')
				$global = true;
		if ($global)
			continue;
		if ((int)(mysql_rows("SELECT COUNT(*) FROM mysql.roles_mapping WHERE User = $uq AND Host = 'localhost'")[0] ?? 1))
			continue;
		$ok = true;
		foreach (mysql_rows("SELECT Db FROM mysql.db WHERE User = $uq AND Host = 'localhost'"
		        ." UNION SELECT Db FROM mysql.tables_priv WHERE User = $uq AND Host = 'localhost'"
		        ." UNION SELECT Db FROM mysql.columns_priv WHERE User = $uq AND Host = 'localhost'"
		        ." UNION SELECT Db FROM mysql.procs_priv WHERE User = $uq AND Host = 'localhost'") as $raw) {
			$name = database_grant_name($raw);
			if (preg_match('/(^|[^\\\\])%/', $raw) || ($acct !== '' ? (string)database_owner($name) !== $acct : $name !== $database)) {
				$ok = false;
				break;
			}
		}
		if ($ok)
			return $u;
	}
	return '';
}

/* Objects in $database whose definer is $login: views, triggers, routines, events. */
function database_import_definer_count($database, $login) {
	$d = "'".str_replace(array('\\', "'"), array('\\\\', "\\'"), $database)."'";
	$old = "'".$login."@localhost'";
	list($rc, $o) = database_import_root_sql("SELECT (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = $d AND DEFINER = $old)"
	        ." + (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = $d AND DEFINER = $old)"
	        ." + (SELECT COUNT(*) FROM mysql.proc WHERE db = $d AND definer = $old)"
	        ." + (SELECT COUNT(*) FROM mysql.event WHERE db = $d AND definer = $old);", '', '-N -B');
	return $rc === 0 ? (int)$o : 0;
}

/* Delete what is in $database: tables, views, routines, events. '' or why not. */
function database_import_empty($database) {
	$d = "'".str_replace(array('\\', "'"), array('\\\\', "\\'"), $database)."'";
	$dq = "'`".str_replace(array('`', "'"), array('``', "''"), $database)."`.`'";
	$gen = "SELECT CONCAT('DROP ', IF(TABLE_TYPE = 'VIEW', 'VIEW', 'TABLE'), ' IF EXISTS ', $dq, REPLACE(TABLE_NAME, '`', '``'), '`;') FROM information_schema.TABLES WHERE TABLE_SCHEMA = $d;\n"
	     ."SELECT CONCAT('DROP ', ROUTINE_TYPE, ' IF EXISTS ', $dq, REPLACE(ROUTINE_NAME, '`', '``'), '`;') FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = $d;\n"
	     ."SELECT CONCAT('DROP EVENT IF EXISTS ', $dq, REPLACE(EVENT_NAME, '`', '``'), '`;') FROM information_schema.EVENTS WHERE EVENT_SCHEMA = $d;\n";
	list($rc, $drops) = database_import_root_sql($gen, '', '-N -B --raw');
	if ($rc !== 0)
		return $drops;
	if (trim($drops) === '')
		return '';
	list($rc, $o) = database_import_root_sql("SET FOREIGN_KEY_CHECKS = 0;\n".$drops."\n", $database);
	return $rc === 0 ? '' : $o;
}

function database_import_table_count($database) {
	$d = "'".str_replace(array('\\', "'"), array('\\\\', "\\'"), $database)."'";
	list($rc, $o) = database_import_root_sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = $d AND TABLE_TYPE = 'BASE TABLE';", '', '-N -B');
	return $rc === 0 ? (int)$o : 0;
}

function database_import_bytes($n) {
	$n = (float)$n;
	if ($n >= 1073741824) return round($n / 1073741824, 1).' GB';
	if ($n >= 1048576) return round($n / 1048576, 1).' MB';
	return max(1, round($n / 1024)).' KB';
}

function database_import_secs($s) {
	$s = max(0, (int)$s);
	if ($s < 60) return $s.' s';
	if ($s < 3600) return floor($s / 60).' min '.($s % 60).' s';
	return floor($s / 3600).' h '.floor(($s % 3600) / 60).' min';
}

/*
 * Feed one stream of a dump to mysql. $in: the stream, $head: its first bytes
 * (read already), $total: its size for the progress (0 = not known), $c: the
 * context {database, login, force, put($fields), stopped()}. Returns
 * [state ok|failed|stopped, message, errors[]].
 */
function database_import_feed($in, $head, $total, array $c) {
	$kind = database_import_kind($head);
	if ($kind === 'zip')
		return array('failed', 'A zip inside the file: unpack it first, or import the dump in it.', array());
	if ($kind === '')
		return array('failed', 'This is not an SQL dump the import can read. It takes '.database_import_kinds_text().'.', array());
	$dec = database_import_decoder($kind);
	if ($dec === null)
		return array('failed', "The file is compressed with $kind, which this server cannot unpack (install the $kind package).", array());
	$sed = 'sed -E';
	foreach (database_import_sed() as $e)
		$sed .= ' -e '.escapeshellarg($e);
	/* the client is not root and reads no option files (an account's ~/.my.cnf);
	   its password is only in its environment, never on a command line */
	list($uid, $gid) = $c['runas'];
	$mysql = 'setpriv --reuid='.(int)$uid.' --regid='.(int)$gid.' --clear-groups --no-new-privs'
	       .' mysql --no-defaults --user='.escapeshellarg($c['login']).' --socket='.escapeshellarg($c['socket'])
	       .' --default-character-set=utf8mb4 --max-allowed-packet=1073741824 --init-command='.escapeshellarg('SET FOREIGN_KEY_CHECKS=0, UNIQUE_CHECKS=0')
	       .database_import_client_flags().($c['force'] ? ' --force' : '').' '.escapeshellarg($c['database']);
	$err = DB_IMPORT_WORK.'/'.$c['login'].'.err';
	$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/', 'LC_ALL' => 'C', 'MYSQL_PWD' => $c['password']);
	$p = proc_open(array('bash', '-c', 'set -o pipefail; '.($dec !== '' ? $dec.' | ' : '').$sed.' | '.$mysql),
	               array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', $err, 'w')), $pp, '/', $env);
	if (!is_resource($p))
		return array('failed', 'mysql could not start.', array());
	$done = 0;
	$broken = false;
	$stopped = false;
	$full = '';
	$checked = 0;
	$buf = $head;
	while (true) {
		if ($buf !== '') {
			for ($off = 0, $len = strlen($buf); $off < $len; ) {
				$w = @fwrite($pp[0], substr($buf, $off, 1048576));
				if ($w === false || $w === 0) { $broken = true; break; }
				$off += $w;
			}
			if ($broken)
				break;
			$done += strlen($buf);
			$c['put'](array('step' => 'load', 'done' => $done));
		}
		if ($c['stopped']()) { $stopped = true; break; }
		/* a small file can unpack to far more than the disk holds: stop
		   while MySQL still has room to work (and the server to run) */
		if ($done - $checked >= 33554432 && $c['datadir'] !== '') {
			$checked = $done;
			$free = @disk_free_space($c['datadir']);
			$tot = (float)@disk_total_space($c['datadir']);
			if ($free !== false && $free < max(1073741824, min(5368709120, $tot * 0.05))) {
				$full = database_import_bytes($free);
				break;
			}
		}
		if (feof($in))
			break;
		$buf = fread($in, 1048576);
		if ($buf === false)
			break;
	}
	fclose($pp[0]);
	$rc = proc_close($p);
	$c['put'](array('step' => 'load', 'done' => $done), true);
	/* the start of what mysql said (with --force it can say a lot) and how many errors */
	$lines = array_values(array_filter(array_map('trim', explode("\n", (string)@file_get_contents($err, false, null, 0, 262144))), 'strlen'));
	$nerr = (int)trim((string)shell_exec('grep -c \'^ERROR \' '.escapeshellarg($err).' 2>/dev/null'));
	@unlink($err);
	/* mysql frames the statement that failed with ------ lines: keep the errors */
	$lines = array_values(array_filter($lines, function ($l) { return $l !== '--------------'; }));
	$errs = array_values(preg_grep('/^ERROR /', $lines));
	$errors = array_map(function ($l) { return strlen($l) > 400 ? substr($l, 0, 400).' ...' : $l; }, array_slice($lines, 0, 50));
	if (count($lines) > 50)
		$errors[] = '... and '.(count($lines) - 50).' more lines';
	$nerr = max($nerr, count($errs));
	if ($stopped)
		return array('stopped', 'The import was stopped after '.database_import_bytes($done).' of the file.', array(), 0);     // its errors are only the cut
	if ($full !== '')
		return array('failed', 'The import was stopped after '.database_import_bytes($done).' of the file: the disk MySQL keeps its data on has only '.$full.' free.', array(), 0);
	if ($rc !== 0 || $broken) {
		$first = $errs ? $errs[0] : ($lines ? end($lines) : 'mysql stopped (exit code '.$rc.').');
		if ($c['force'])
			return array('failed', 'The whole file was read, with '.$nerr.' SQL error(s); the first: '.$first, $errors, $nerr);
		return array('failed', 'mysql stopped at an error: '.$first, $errors, $nerr);
	}
	return array('ok', '', $errors, $nerr);
}

/* The runner of a database's queued import (`reqad db __import`, in its unit). */
function database_import_run($database) {
	$j = database_import_job_read($database);
	if (!$j || ($j['state'] ?? '') !== 'queued')
		return;
	/* a transient unit has no HOME: mysql would not find root's ~/.my.cnf */
	if ((string)getenv('HOME') === '')
		putenv('HOME=/root');
	$t0 = time();
	$last = 0.0;
	$put = function (array $f, $now = false) use ($database, &$last) {
		$t = microtime(true);
		if (!$now && isset($f['done']) && count($f) <= 2 && $t - $last < 2)
			return;
		$last = $t;
		database_import_job_put($database, $f);
	};
	$flag = database_import_jobs_dir().'/'.$database.'.stop';
	$stopped = function () use ($flag) { return is_file($flag); };
	$put(array('state' => 'running', 'started' => $t0, 'step' => 'prepare'), true);
	$src = (array)$j['source'];
	$warn = array();
	$login = '';
	$copy = '';
	$end = function ($state, $msg, array $errors = array(), $nerr = 0) use ($database, $put, &$warn, &$login, &$copy, $flag, $src, $t0, $j) {
		if ($login !== '')
			database_import_login_drop($login);
		if ($copy !== '')
			@unlink($copy);
		@unlink($flag);
		/* a file put in the home for this import goes, as the account */
		if (!empty($j['remove']) && $src['kind'] === 'home') {
			$r = files_delete($src['account'], array($src['path']));
			if (empty($r['ok']))
				$warn[] = '~/'.$src['path'].' could not be deleted: '.($r['error'] ?? '');
		}
		/* the uploaded file has done its job; after a failure it waits a day for another try */
		if ($state === 'ok' && !empty($src['upload']) && database_import_upload_valid($src['upload'])) {
			@unlink(DB_IMPORT_UPLOADS.'/'.$src['upload'].'.part');
			@unlink(DB_IMPORT_UPLOADS.'/'.$src['upload'].'.json');
		}
		$tables = database_import_table_count($database);
		if ($state === 'ok')
			$msg = 'Imported '.$src['name'].' into '.$database.' in '.database_import_secs(time() - $t0).': it has '.$tables.' '.($tables === 1 ? 'table' : 'tables').' now.'
			     .($nerr ? ' mysql went on after '.$nerr.' SQL '.($nerr === 1 ? 'error' : 'errors').', shown below.' : ($errors ? ' mysql said more, shown below.' : ''));
		elseif ($tables)
			$msg = rtrim($msg, '. ').'. What was loaded before it stays in '.$database.' ('.$tables.' '.($tables === 1 ? 'table' : 'tables').').';
		$put(array('state' => $state, 'step' => '', 'finished' => time(), 'message' => $msg, 'errors' => $errors, 'warnings' => $warn, 'tables' => $tables), true);
		route_log("import into database $database: $state".($state !== 'ok' ? ' - '.substr($msg, 0, 200) : ''));
	};
	try {
		if (!is_dir(DB_IMPORT_WORK))
			@mkdir(DB_IMPORT_WORK, 0700, true);
		@chmod(DB_IMPORT_WORK, 0700);
		foreach (glob(DB_IMPORT_WORK.'/*') ?: array() as $f)      // left by a job that was killed
			if (@filemtime($f) < time() - 172800)
				@unlink($f);
		if (!db_is_managed($database))
			return $end('failed', "There is no database $database any more.");

		/* 1. where the bytes come from: a file (path) or the account's home */
		$path = '';
		if ($src['kind'] === 'upload') {
			$u = database_import_upload_get((string)($src['upload'] ?? ''));
			if (!$u || !$u['done'])
				return $end('failed', 'The uploaded file is gone.');
			$path = $u['file'];
		} elseif ($src['kind'] === 'file') {
			$path = (string)($j['path_abs'] ?? '');
			if ($path === '' || !is_file($path))
				return $end('failed', 'The file is gone.');
		} elseif ($src['kind'] !== 'home')
			return $end('failed', 'Not a known source.');

		/* 2. the job's own MySQL login, on this database only */
		if (!is_dir(DB_IMPORT_WORK) || !is_writable(DB_IMPORT_WORK))
			return $end('failed', DB_IMPORT_WORK.' cannot be written.');
		$runas = database_import_client_user($database);
		if (!$runas)
			return $end('failed', 'There is no user to run the mysql client as (nobody is missing).');
		list($rc, $o) = database_import_root_sql('SELECT @@socket, @@datadir;', '', '-N -B');
		list($socket, $datadir) = array_pad(explode("\t", $rc === 0 ? $o : ''), 2, '');
		if ($socket === '')
			$socket = '/var/lib/mysql/mysql.sock';
		$login = database_import_user_prefix().bin2hex(random_bytes(5));
		$pw = bin2hex(random_bytes(18));
		$put(array('login' => $login), true);
		$dbq = '`'.str_replace('`', '``', $database).'`';
		list($rc, $o) = database_import_root_sql("CREATE USER '$login'@'localhost' IDENTIFIED BY '$pw';\nGRANT ALL PRIVILEGES ON $dbq.* TO '$login'@'localhost';\n");
		if ($rc !== 0)
			return $end('failed', 'The import\'s MySQL login could not be made: '.$o);

		/* 3. emptied first, when asked */
		if (!empty($j['empty'])) {
			$put(array('step' => 'empty'), true);
			if (($e = database_import_empty($database)) !== '')
				return $end('failed', "$database could not be emptied first: $e Nothing was imported.");
		}

		$ctx = array('database' => $database, 'login' => $login, 'password' => $pw, 'runas' => $runas, 'socket' => $socket, 'datadir' => $datadir,
		             'force' => !empty($j['force']), 'put' => $put, 'stopped' => $stopped);
		/* 4a. a file of the account's: copied out of the home first, read AS the
		       account (a zip is read from its end, and a copy that arrives short
		       is seen here - a stream cut off could end on a whole statement) */
		if ($src['kind'] === 'home') {
			$copy_err = '';
			$r = files_run($src['account'], array('verb' => 'download', 'path' => $src['path']), null,
				function ($meta, $pipe) use (&$copy, &$copy_err, $put, $stopped, $src) {
					$total = (int)($meta['size'] ?? $src['size']);
					$put(array('step' => 'copy', 'done' => 0, 'total' => $total), true);
					if ((float)@disk_free_space(DB_IMPORT_WORK) < $total + 268435456) {
						$copy_err = 'There is not enough disk space to copy the file out of the home folder first ('
						          .database_import_bytes($total).', '.database_import_bytes((float)@disk_free_space(DB_IMPORT_WORK)).' free).';
						return;
					}
					$copy = DB_IMPORT_WORK.'/'.bin2hex(random_bytes(6)).'.src';
					$old = umask(077);
					$out = fopen($copy, 'xb');
					umask($old);
					$n = 0;
					while ($out && !feof($pipe) && ($buf = fread($pipe, 1048576)) !== false && $buf !== '') {
						if (fwrite($out, $buf) !== strlen($buf)) { $copy_err = 'The copy could not be written (is the disk full?).'; break; }
						$n += strlen($buf);
						$put(array('step' => 'copy', 'done' => $n));
						if ($stopped()) { $copy_err = 'stopped'; break; }
					}
					if ($out)
						fclose($out);
					if ($n !== $total && $copy_err === '')
						$copy_err = 'The file could not be read whole from the home folder.';
				}, 21600);
			if ($copy_err === 'stopped')
				return $end('stopped', 'The import was stopped before anything was loaded.');
			if ($copy_err !== '')
				return $end('failed', $copy_err);
			if ($copy === '')
				return $end('failed', '~/'.$src['path'].': '.(empty($r['ok']) ? strtr((string)($r['error'] ?? 'it could not be read.'), files_args((array)($r['args'] ?? array()))) : 'it could not be read.'));
			$path = $copy;
		}
		/* 4b. a file: a zip is opened as one, the rest read as it is */
		{
			$fh = fopen($path, 'rb');
			$head = $fh ? (string)fread($fh, 65536) : '';
			if (database_import_kind($head) === 'zip') {
				fclose($fh);
				$fh = null;
				if (!class_exists('ZipArchive'))
					return $end('failed', 'This server\'s PHP cannot read zip files: unpack it and import the .sql.');
				$z = new ZipArchive();
				if ($z->open($path) !== true)
					return $end('failed', 'The zip file could not be opened (is it whole?).');
				$names = array();
				for ($i = 0; $i < $z->numFiles; $i++) {
					$st = $z->statIndex($i);
					$nm = (string)$st['name'];
					if (substr($nm, -1) === '/' || strpos($nm, '__MACOSX/') === 0 || preg_match('#(^|/)\.[^/]*$#', $nm))
						continue;
					$names[$nm] = (int)$st['size'];
				}
				$sql = array_filter($names, function ($n) { return preg_match('/\.sql(\.(gz|bz2|xz|zst))?$/i', $n); }, ARRAY_FILTER_USE_KEY);
				if (count($names) === 1)
					$sql = $names;
				if (count($sql) !== 1) {
					$z->close();
					return $end('failed', !$names ? 'The zip file is empty.'
					     : 'The zip file holds '.count($names).' files ('.implode(', ', array_slice(array_keys($names), 0, 5)).(count($names) > 5 ? ', ...' : '')
					       .'): it should hold one dump. Unpack it and import the .sql you want.');
				}
				$member = key($sql);
				$size = current($sql);
				$zs = $z->getStream($member);
				if (!$zs) {
					$z->close();
					return $end('failed', "$member could not be read from the zip file.");
				}
				$put(array('step' => 'load', 'done' => 0, 'total' => $size, 'member' => $member), true);
				$res = database_import_feed($zs, (string)fread($zs, 65536), $size, $ctx);
				fclose($zs);
				$z->close();
			} else {
				$res = database_import_feed($fh, $head, (int)filesize($path), $ctx);
				if ($fh)
					fclose($fh);
			}
		}
		list($state, $msg, $errors, $nerr) = array_pad($res, 4, 0);

		/* 5. what the job's login made goes to the database's own user */
		$n = database_import_definer_count($database, $login);
		if ($n) {
			$owner = database_import_owner_user($database);
			if ($owner === '')
				$warn[] = "$n view(s), trigger(s) or routine(s) were made by the import's own login, which is gone now, so they cannot run:"
				         .' give the database a user of its own (with no rights on other accounts\' databases) and import the file again.';
			else {
				$put(array('step' => 'finish'), true);
				$e = database_import_definers($database, $login, $owner);
				$left = database_import_definer_count($database, $login);
				if ($e !== '' || $left)
					$warn[] = "Views, triggers or routines could not all be given to $owner".($e !== '' ? ": $e" : '.').($left ? " $left of them cannot run." : '');
				else
					$warn[] = "$n view(s), trigger(s) or routine(s) run as the database's user $owner.";
			}
		}
		return $end($state, $msg, $errors, (int)$nerr);
	} catch (Throwable $e) {
		return $end('failed', 'The import stopped with an error: '.$e->getMessage());
	}
}
