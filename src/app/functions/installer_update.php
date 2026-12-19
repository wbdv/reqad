<?php
/*
 * Updates of the app installer's installs (app/functions/installer.php).
 *
 * An update is a background job (table app_install_jobs, db 1060) run by
 * `reqad installer __run <job>` in the transient unit reqad-inst-<install>,
 * one at a time per install. It gets the newest version the catalog offers
 * for the site's PHP (installer_update_target()), the same package and
 * checksum as a new install, and:
 *   1. checks the home page (so a site that was broken before is not
 *      "broken by the update"), the driver's update_before (Nextcloud:
 *      maintenance mode on);
 *   2. saves the database (root's mysqldump into INSTALLER_DB_BACKUPS, a copy
 *      written by the account into the backup folder) and the files (fm-helper
 *      instbackup, AS the account: ~/app-backups/<app>-<site>-<date>/files);
 *      the 2 newest of each are kept;
 *   3. unpacks the package into a hidden stage in the app's folder and copies
 *      it over the app (fm-helper instsync, the driver's update_sync rules:
 *      what is never touched, folders made exactly like the release's) -
 *      or, for an app whose def has update_files false (PrestaShop), leaves
 *      that to update_run, which gets the checked package and its other
 *      checked files ($ctx['package'], $ctx['files']);
 *   4. runs the driver's update_run (the app's own database updates);
 *   5. reads the version back, empties OPcache and the page cache, and checks
 *      the home page again;
 * and when 3-5 fail, puts the files and the database back (fm-helper
 * instrestore, the dump) and calls the driver's update_restored.
 *
 * Auto-updates (app_installs.auto_update: off | minor = within the same major
 * version | all): `reqad installer check` (cron, daily) reads every install's
 * version again, and runs the due auto-updates one after another.
 * Root never reads or writes in the home folder: everything there is the
 * account's (fm-helper, sudo -u).
 */

const INSTALLER_DB_BACKUPS = '/var/lib/reqad/installer-backups';
const INSTALLER_BACKUPS_KEPT = 2;

function installer_jobs_ready() {
	global $db;
	return (bool)$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'app_install_jobs'");
}

function installer_unit($id) {
	return 'reqad-inst-'.(int)$id;
}

function installer_unit_active($id) {
	exec(server_sudo().'systemctl is-active --quiet '.escapeshellarg(installer_unit($id)).' 2>/dev/null', $o, $rc);
	return $rc === 0;
}

function installer_job_get($id) {
	global $db;
	if (!installer_jobs_ready() || !ctype_digit((string)$id))
		return null;
	$r = $db->querySingle('SELECT * FROM app_install_jobs WHERE id = '.(int)$id, true);
	return $r ?: null;
}

function installer_job_set($id, array $f) {
	global $db;
	$sets = array();
	foreach ($f as $k => $v)
		$sets[] = $k.' = '.(is_int($v) ? $v : "'".SQLite3::escapeString((string)$v)."'");
	$db->exec('UPDATE app_install_jobs SET '.implode(', ', $sets).' WHERE id = '.(int)$id);
}

/* What a page shows of a job: id, install, status (queued | running | ok |
   rolled_back = updated, broke, put back | failed), from, to, message, backup
   (~/app-backups/...), by, times, output (the steps, with $output). */
function installer_job_public(array $j, $output = false) {
	$a = array('id' => (int)$j['id'], 'install' => (int)$j['install_id'], 'status' => (string)$j['status'],
	           'from' => (string)$j['from_version'], 'to' => (string)$j['to_version'], 'message' => (string)$j['message'],
	           'backup' => (string)$j['backup'] !== '' ? '~/'.$j['backup'] : '', 'by' => (string)$j['by_user'],
	           'queued' => (int)$j['queued'], 'started' => (int)$j['started'], 'finished' => (int)$j['finished']);
	if ($output)
		$a['output'] = (string)$j['output'];
	return $a;
}

/* The install's newest job: running or queued, or one that ended in the last
   day; null when there is none. A job whose unit is gone is marked failed. */
function installer_job_latest($install_id) {
	global $db;
	if (!installer_jobs_ready())
		return null;
	$j = $db->querySingle('SELECT * FROM app_install_jobs WHERE install_id = '.(int)$install_id.' ORDER BY id DESC LIMIT 1', true);
	if (!$j)
		return null;
	if (in_array($j['status'], array('queued', 'running'), true) && (int)$j['queued'] < time() - 15 && !installer_unit_active($install_id)) {
		installer_job_set($j['id'], array('status' => 'failed', 'finished' => time(),
		                                  'message' => 'The update was interrupted (time limit or restart). Its backup is in ~/app-backups.'));
		$j = installer_job_get($j['id']);
	}
	if (!in_array($j['status'], array('queued', 'running'), true) && (int)$j['finished'] < time() - 86400)
		return null;
	return $j;
}

/* "6.2.1" -> 6 */
function installer_major($v) {
	return (int)strtok((string)$v, '.');
}

/*
 * What an update of $row would get: array(catalog version, PHP command, '')
 * or array(null, '', why not) - nothing newer for the site's PHP, or the
 * driver's update_check refuses the step (Nextcloud: one major version at a
 * time). $auto: an auto-update, which also keeps to its setting (minor =
 * the same major version).
 */
function installer_update_target(array $row, $auto = false) {
	global $ini;
	$a = installer_app($row['app']);
	if (!$a)
		return array(null, '', 'The app installer does not know '.$row['app'].' any more.');
	$from = (string)$row['version'];
	if ($from === '')
		return array(null, '', 'The installed version is not known. Check the version first.');
	$php = (string)wp_site_php_version($ini, $row['domain']);
	list($v, $bin, $why) = installer_php_fit($a, $php);
	if (!$v)
		return array(null, '', $why);
	if (!version_compare($v['version'], $from, '>'))
		return array(null, '', $a['name'].' '.$from.' is the newest version offered for PHP '.$php.'.');
	if ($auto && (string)$row['auto_update'] !== 'all' && installer_major($v['version']) !== installer_major($from))
		return array(null, '', $a['name'].' '.$v['version'].' is a new major version: auto-updates stay within '.installer_major($from).'.x, so update it yourself.');
	if ($a['update_check'] !== '' && function_exists($a['update_check']) && ($e = (string)call_user_func($a['update_check'], $from, $v['version'])) !== '')
		return array(null, '', $e);
	if ($a['update_run'] === '' || !function_exists($a['update_run']))
		return array(null, '', $a['name'].' cannot be updated from this panel yet.');
	if ((string)$row['db_name'] === '')
		return array(null, '', installer_no_db_why($a['name']));
	return array($v, $bin, '');
}

/*
 * Queue an update of install $id and start its runner. $by: who asked (an
 * account, 'admin:<name>', 'auto'). result_ok with job.
 */
function installer_update_start($id, $by = '', $auto = false) {
	global $db;
	if (!installer_jobs_ready())
		return result_error('The table for app updates is missing: apply db/1060.sql (the Reqad update does it).');
	$row = installer_get($id);
	if (!$row)
		return result_error("No installed app '$id'.");
	if (!plugin_filter('account.active', true, $row['account']))
		return result_error('This account is suspended.');
	$site = $row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '');
	$cur = installer_job_latest($row['id']);
	if ($cur && in_array($cur['status'], array('queued', 'running'), true))
		return result_error("An update of $site is already running.", array('job' => installer_job_public($cur)));
	list($v, , $why) = installer_update_target($row, $auto);
	if (!$v)
		return result_error($why);
	$a = installer_app($row['app']);
	$st = $db->prepare('INSERT INTO app_install_jobs (install_id, account, kind, from_version, to_version, by_user, status, queued)
	                    VALUES (:i, :a, :k, :f, :t, :b, :s, :q)');
	foreach (array(':i' => (int)$row['id'], ':a' => $row['account'], ':k' => 'update', ':f' => (string)$row['version'],
	               ':t' => $v['version'], ':b' => (string)$by, ':s' => 'queued', ':q' => time()) as $k => $val)
		$st->bindValue($k, $val, is_int($val) ? SQLITE3_INTEGER : SQLITE3_TEXT);
	$st->execute();
	$job = (int)$db->lastInsertRowID();
	$cmd = server_sudo().'systemd-run --quiet --collect --unit='.escapeshellarg(installer_unit($row['id']))
		.' --description='.escapeshellarg('Reqad update of '.$a['name'].' at '.$site)
		.' -p RuntimeMaxSec=3600 -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7'
		.' -- '._PATH.'/bin/reqad installer __run '.$job.' 2>&1';
	exec($cmd, $out, $rc);
	if ($rc !== 0) {
		$msg = trim(implode(' ', $out));
		installer_job_set($job, array('status' => 'failed', 'finished' => time(), 'message' => 'Could not start: '.substr($msg, 0, 200)));
		return result_error(stripos($msg, 'already') !== false ? "An update of $site is already running." : 'Could not start: '.$msg);
	}
	return result_ok('The update of '.$a['name'].' at '.$site.' to '.$v['version'].' started.', array('job' => installer_job_public(installer_job_get($job))));
}

/* The runner (root, inside the unit): run one queued job. */
function installer_job_execute($id) {
	global $db;
	$db->busyTimeout(10000);
	$j = installer_job_get($id);
	if (!$j || $j['status'] !== 'queued')
		return;
	$row = installer_get($j['install_id']);
	if (!$row || $row['account'] !== $j['account']) {
		installer_job_set($id, array('status' => 'failed', 'finished' => time(), 'message' => 'The app is no longer in the list.'));
		return;
	}
	installer_job_set($id, array('status' => 'running', 'started' => time()));
	try {
		$r = installer_update_run($row, (int)$id, $j['by_user'] === 'auto');
	} catch (Throwable $e) {
		$r = result_error('The update stopped: '.$e->getMessage());
	}
	$status = !$r['ok'] ? (!empty($r['data']['rolled_back']) ? 'rolled_back' : 'failed') : 'ok';
	installer_job_set($id, array('status' => $status, 'finished' => time(),
	                             'message' => substr($r['ok'] ? $r['message'] : $r['error'], 0, 2000),
	                             'backup' => (string)($r['data']['backup'] ?? '')));
	if ($j['by_user'] === 'auto')
		installer_auto_done($row, $status, $r['ok'] ? $r['message'] : $r['error']);
	plugin_hook('installer.updated', array('account' => $row['account'], 'app' => $row['app'], 'id' => (int)$row['id'],
	                                       'domain' => $row['domain'], 'path' => $row['path'], 'status' => $status,
	                                       'from' => $j['from_version'], 'to' => $j['to_version']));
	health_run($db, array('installer'));
}

/* What the driver functions get for an install (as installer_install()'s ctx, without passwords). */
function installer_ctx(array $row, $php, $bin) {
	global $ini;
	$user = $row['account'];
	$home = '/home/'.$user;
	$doc = rtrim(wp_site_docroot($user, $row['path'], $row['domain']), '/');
	$c = function_exists('domain_cert') ? domain_cert($row['domain']) : null;
	return array('id' => (int)$row['id'], 'user' => $user, 'home' => $home, 'domain' => $row['domain'], 'path' => (string)$row['path'],
	             'doc' => $doc, 'rel_doc' => substr($doc, strlen($home) + 1), 'php' => $php, 'php_bin' => $bin,
	             'url' => ($c ? 'https' : 'http').'://'.$row['domain'].($row['path'] !== '' ? '/'.$row['path'] : ''),
	             'db_name' => (string)$row['db_name'], 'db_user' => (string)$row['db_user'],
	             'web' => web_php_server($ini), 'rewrite' => web_php_server($ini) === 'nginx' ? 'nginx' : 'apache');
}

/* Folders inside $doc that belong to other sites or other installs (any
   depth), relative to it: never copied, written or deleted by an update. */
function installer_nested(array $row, $doc) {
	$out = array();
	foreach (installer_targets($row['account']) as $t) {
		$dirs = array(rtrim($t['docroot'], '/'));
		foreach (array_keys($t['taken']) as $p)
			if ((string)$p !== '')
				$dirs[] = rtrim($t['docroot'], '/').'/'.$p;
		foreach ($dirs as $d)
			if (strpos($d.'/', $doc.'/') === 0 && $d !== $doc)
				$out[] = substr($d, strlen($doc) + 1).'/';
	}
	return array_values(array_unique($out));
}

/* The start of an install's backup folder names: <app>-<domain>[-<path>] */
function installer_backup_prefix(array $row) {
	$p = trim((string)$row['path'], '/');
	return preg_replace('/[^a-z0-9.]+/', '-', strtolower($row['app'].'-'.$row['domain'].($p !== '' ? '-'.$p : '')));
}

/*
 * The install's database saved by root's mysqldump into
 * INSTALLER_DB_BACKUPS/<id>/<stamp>.sql.gz (root only: a rollback restores
 * from it, so the account cannot change what root loads), and a copy
 * written by the account into ~/$bk_rel (its backup folder), for the
 * account's own use. The file, or '' + $err.
 */
function installer_db_dump(array $row, $stamp, $bk_rel, &$err) {
	$name = (string)$row['db_name'];
	if (!valid_mysql_db_name($name) || database_owner($name) !== $row['account']) {
		$err = "The app's database $name is not one of {$row['account']}'s databases.";
		return '';
	}
	$dir = INSTALLER_DB_BACKUPS.'/'.(int)$row['id'];
	exec(server_sudo().'install -d -m 0700 '.escapeshellarg(INSTALLER_DB_BACKUPS).' '.escapeshellarg($dir).' 2>&1', $mk, $rc);
	$o = array();
	$file = $dir.'/'.$stamp.'.sql.gz';
	$cmd = 'set -o pipefail; umask 077; '.server_sudo().'mysqldump --single-transaction --quick --routines --triggers --default-character-set=utf8mb4 '
	      .escapeshellarg($name).' | gzip -6 > '.escapeshellarg($file);
	exec('bash -c '.escapeshellarg($cmd).' 2>&1', $o, $rc);
	if ($rc !== 0) {
		@unlink($file);
		$err = 'mysqldump of '.$name.' failed: '.trim(implode(' ', $o));
		return '';
	}
	/* the account's copy (a failure here is no reason to stop) */
	$copy = '/home/'.$row['account'].'/'.$bk_rel.'/database-'.$name.'.sql.gz';
	exec('cat '.escapeshellarg($file).' | sudo -n -u '.escapeshellarg($row['account']).' sh -c '.escapeshellarg('umask 077; cat > '.escapeshellarg($copy)).' 2>&1');
	/* the newest kept */
	$all = glob($dir.'/*.sql.gz') ?: array();
	rsort($all);
	foreach (array_slice($all, INSTALLER_BACKUPS_KEPT) as $old)
		@unlink($old);
	return $file;
}

/* Put the install's database back as $file (installer_db_dump()) holds it: its
   tables and views dropped first (an update may have made new ones). '' or why not. */
function installer_db_restore(array $row, $file) {
	$name = (string)$row['db_name'];
	if (!valid_mysql_db_name($name) || !is_file($file) || strpos($file, INSTALLER_DB_BACKUPS.'/') !== 0)
		return 'The database backup is missing.';
	$drop = array('SET FOREIGN_KEY_CHECKS=0;');
	foreach (mysql_rows("SELECT CONCAT(IF(table_type = 'VIEW', 'VIEW', 'TABLE'), ' ', table_name) FROM information_schema.tables WHERE table_schema = '"
	                    .SQLite3::escapeString($name)."'") as $l) {
		list($kind, $t) = explode(' ', $l, 2) + array('', '');
		if ($t !== '' && preg_match('/^[A-Za-z0-9_$]{1,64}$/', $t))
			$drop[] = 'DROP '.$kind.' IF EXISTS `'.$t.'`;';
	}
	$sql = sys_get_temp_dir().'/reqad-inst-drop-'.bin2hex(random_bytes(4)).'.sql';
	file_put_contents($sql, implode("\n", $drop)."\n");
	$cmd = 'set -o pipefail; '.server_sudo().'mysql '.escapeshellarg($name).' < '.escapeshellarg($sql)
	      .' && gzip -dc '.escapeshellarg($file).' | '.server_sudo().'mysql '.escapeshellarg($name);
	exec('bash -c '.escapeshellarg($cmd).' 2>&1', $o, $rc);
	@unlink($sql);
	return $rc === 0 ? '' : 'the database could not be put back: '.trim(implode(' ', array_slice($o, -3)));
}

/* Is the app's home page fine: array(ok, http code, what is wrong). Fetched
   through this server (not DNS), redirects followed (to its sign-in page). */
function installer_site_check($url) {
	$h = parse_url($url, PHP_URL_HOST);
	$port = parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443;
	$code = (int)trim((string)shell_exec('curl -sk -L --max-redirs 5 -o /dev/null -w "%{http_code}" --max-time 60 --resolve '
		.escapeshellarg($h.':'.$port.':127.0.0.1').' '.escapeshellarg(rtrim($url, '/').'/').' 2>/dev/null'));
	if ($code === 0)
		return array(false, 0, 'it does not answer');
	if ($code >= 500)
		return array(false, $code, 'it answers with an error ('.$code.')');
	return array(true, $code, '');
}

/* OPcache of the site's PHP emptied (a graceful reload of its PHP-FPM): the
   old code could run for a while otherwise. '' or why not. */
function installer_opcache_reset($php) {
	global $ini;
	if (!preg_match('/^\d\.\d+$/', (string)$php) || !function_exists('addon_fpm_service'))
		return '';
	$svc = addon_fpm_service($ini, $php);
	exec(server_sudo().'systemctl reload '.escapeshellarg($svc).' 2>&1', $o, $rc);
	return $rc === 0 ? '' : 'Could not reload '.$svc.' to empty OPcache: '.trim(implode(' ', $o));
}

/*
 * The update itself (see the top of this file). result_ok(message, backup)
 * or result_error(why, backup, rolled_back). 2083's update dialog ticks its
 * steps off by the $say lines (STEPS in reqad-account's installer.js): keep
 * "Home page before:", "Files saved in", "Database ... saved.", "New files in
 * place", "... database and settings updated." and "Home page after:" as they are.
 */
function installer_update_run(array $row, $job = 0, $auto = false) {
	$log = array();
	$say = function ($l) use (&$log, $job) {
		$log[] = date('H:i:s').'  '.$l;
		if ($job)
			installer_job_set($job, array('output' => implode("\n", $log)));
	};
	$a = installer_app($row['app']);
	$user = $row['account'];
	$site = $row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '');
	if (!$a)
		return result_error('The app installer does not know '.$row['app'].' any more.');
	if (!plugin_filter('account.active', true, $user))
		return result_error('This account is suspended.');

	/* the version in the files now (it may have updated itself) */
	$rf = installer_refresh($row['id']);
	if (!$rf['ok'])
		return result_error($rf['error']);
	$row = installer_get($row['id']);
	$from = (string)$row['version'];
	list($v, $bin, $why) = installer_update_target($row, $auto);
	if (!$v)
		return result_error($why);
	$to = $v['version'];
	$say("Updating {$a['name']} at $site from $from to $to.");
	list($pkg, $err) = installer_fetch($a['id'], $v);
	if ($pkg === '')
		return result_error($err);
	list($more, $err) = installer_fetch_files($a['id'], $v);
	if ($more === null)
		return result_error($err);
	$php = (string)wp_site_php_version($GLOBALS['ini'], $row['domain']);
	$c = installer_ctx($row, $php, $bin);
	$c['from'] = $from;
	$c['to'] = $to;
	$c['package'] = $pkg;
	$c['package_entry'] = $v;
	$c['files'] = $more;
	$doc = $c['doc'];
	$nested = installer_nested($row, $doc);
	$rules = (array)$a['update_sync'] + array('exclude' => array(), 'replace' => array(), 'delete' => false, 'keep_extra' => array());
	$skip = array_merge($nested, (array)$a['update_skip']);

	list($ok_before, $code_before, ) = installer_site_check($c['url']);
	$say('Home page before: '.($ok_before ? 'fine ('.$code_before.')' : 'not working ('.$code_before.'), so it is not checked afterwards'));

	if ($a['update_before'] !== '' && function_exists($a['update_before'])) {
		$e = (string)call_user_func($a['update_before'], $c);
		if ($e !== '')
			return result_error($a['name'].' could not be got ready for the update: '.$e);
		$say('Ready for the update (maintenance mode).');
	}
	$restored = function () use ($a, $c) {
		if ($a['update_restored'] !== '' && function_exists($a['update_restored']))
			call_user_func($a['update_restored'], $c);
	};

	/* the files, then the database */
	$stamp = date('Ymd-His');
	$prefix = installer_backup_prefix($row);
	$bk_name = $prefix.'-'.$stamp;
	$bk = files_run($user, array('verb' => 'instbackup', 'path' => $c['rel_doc'], 'name' => $bk_name, 'prefix' => $prefix,
	                             'keep' => INSTALLER_BACKUPS_KEPT, 'skip' => $skip), null, null, 1800);
	if (empty($bk['ok'])) {
		$restored();
		return result_error('The files could not be saved before the update, so nothing was changed: '.files_result($bk)['error']);
	}
	$bk_rel = (string)$bk['backup'];
	$say('Files saved in ~/'.$bk_rel.'/files.');
	$dump = installer_db_dump($row, $stamp, $bk_rel, $err);
	if ($dump === '') {
		$restored();
		return result_error('The database could not be saved before the update, so nothing was changed: '.$err, array('backup' => $bk_rel));
	}
	$say('Database '.$row['db_name'].' saved.');

	$data = array('backup' => $bk_rel);
	$fail = '';
	$changed = false;
	/* the new version beside the app, then over it - or the app's own update tool does that (update_files false) */
	if (!$a['update_files'])
		$changed = true;
	else {
		$stage = files_run($user, array('verb' => 'inststage', 'path' => $c['rel_doc'], 'stage' => '.reqad-inst-'.bin2hex(random_bytes(6))), null, null, 60);
		if (empty($stage['ok']))
			$fail = 'The new version could not be unpacked: '.files_result($stage)['error'];
		else {
			$stage_rel = (string)$stage['stage'];
			$un = files_run($user, array('verb' => 'instunpack', 'stage' => $stage_rel, 'kind' => installer_pkg_kind($v['url']),
			                             'size' => filesize($pkg), 'sha256' => $v['sha256'], 'strip' => str_replace('{version}', $to, $a['strip']), 'strip_drop' => (bool)$a['strip_drop'],
			                             'inner' => (string)$a['inner']),
			                function ($pipe) use ($pkg) {
			                	$fh = fopen($pkg, 'rb');
			                	if ($fh) {
			                		stream_copy_to_stream($fh, $pipe);
			                		fclose($fh);
			                	}
			                }, null, 900);
			if (empty($un['ok']))
				$fail = 'The new version could not be unpacked: '.files_result($un)['error'];
			else {
				$say('Unpacked '.$a['name'].' '.$to.'.');
				$changed = true;
				$sy = files_run($user, array('verb' => 'instsync', 'stage' => $stage_rel, 'to' => $c['rel_doc'],
				                             'exclude' => array_merge($nested, (array)$rules['exclude']), 'replace' => (array)$rules['replace'],
				                             'delete' => (bool)$rules['delete'], 'keep_extra' => (array)$rules['keep_extra']), null, null, 1800);
				if (empty($sy['ok']))
					$fail = files_result($sy)['error'];
				else
					$say('New files in place ('.(int)($sy['files'] ?? 0).' written).');
			}
			files_run($user, array('verb' => 'delete', 'paths' => array($stage_rel)), null, null, 600);
		}
	}
	if ($fail === '') {
		$c['say'] = $say;                            // its steps into the job's output
		$e = (string)call_user_func($a['update_run'], $c);
		if ($e !== '')
			$fail = $a['name'].'\'s own update steps failed: '.$e;
		else
			$say($a['name'].'\'s database and settings updated.');
	}
	if (($e = installer_opcache_reset($php)) !== '')
		$say($e);
	if ($fail === '') {
		$fn = $a['version'];
		$now = function_exists($fn) ? (string)$fn($user, $c['rel_doc']) : '';
		if ($now !== $to)
			$fail = 'After the update the files say '.$a['name'].' '.($now !== '' ? $now : '(no version)').', not '.$to.'.';
	}
	if ($fail === '' && $ok_before) {
		list($ok, $code, $what) = installer_site_check($c['url']);
		$say('Home page after: '.($ok ? 'fine ('.$code.')' : $what));
		if (!$ok)
			$fail = 'After the update the home page broke: '.$what.'.';
	}

	if ($fail !== '') {
		$say($fail);
		if (!$changed) {
			$restored();
			return result_error($fail.' Nothing was changed.', $data);
		}
		/* everything back as it was */
		$rs = files_run($user, array('verb' => 'instrestore', 'to' => $c['rel_doc'], 'name' => $bk_name, 'exclude' => $skip), null, null, 1800);
		$e1 = empty($rs['ok']) ? files_result($rs)['error'] : '';
		$e2 = installer_db_restore($row, $dump);
		$restored();
		installer_opcache_reset($php);
		installer_refresh($row['id']);
		$data['rolled_back'] = $e1 === '' && $e2 === '';
		if ($data['rolled_back']) {
			$say('Files and database put back: '.$a['name'].' '.$from.' again.');
			return result_error($fail.' The files and the database were put back, so '.$a['name'].' '.$from.' runs as before.', $data);
		}
		$say('Putting it back failed: '.trim($e1.' '.$e2));
		return result_error($fail.' Putting the old version back failed too ('.trim($e1.' '.$e2).'): the files are in ~/'.$bk_rel
		                    .', the database in '.$dump.'.', $data);
	}

	$db_upd = $GLOBALS['db']->prepare('UPDATE app_installs SET version = :v, latest = :v, checked = :t, updated = datetime("now") WHERE id = :id');
	$db_upd->bindValue(':v', $to, SQLITE3_TEXT);
	$db_upd->bindValue(':t', time(), SQLITE3_INTEGER);
	$db_upd->bindValue(':id', (int)$row['id'], SQLITE3_INTEGER);
	$db_upd->execute();
	if (($e = installer_cache_sync($row['domain'])) !== '')
		$say('The page cache could not be emptied: '.$e);
	log_debug('[installer] updated '.$a['name'].' at '.$site.' from '.$from.' to '.$to);
	$say('Done.');
	return result_ok($a['name'].' at '.$site.' was updated from '.$from.' to '.$to.'. The old files are kept in ~/'.$bk_rel.'.', $data);
}

/* ---- auto-updates and the daily check ------------------------------------------------ */

/* Turn an install's auto-updates off, or on for minor versions (the same
   major version) or all. */
function installer_auto_set($id, $mode) {
	global $db;
	$row = installer_get($id);
	if (!$row)
		return result_error("No installed app '$id'.");
	if (!in_array($mode, array('off', 'minor', 'all'), true))
		return result_error('Auto-updates are off, minor (within the same major version) or all.');
	$st = $db->prepare('UPDATE app_installs SET auto_update = :m, auto_fails = 0 WHERE id = :id');
	$st->bindValue(':m', $mode, SQLITE3_TEXT);
	$st->bindValue(':id', (int)$row['id'], SQLITE3_INTEGER);
	$st->execute();
	$site = $row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '');
	return result_ok(array('off' => 'Auto-updates of '.$site.' are off.', 'minor' => 'Auto-updates of '.$site.' are on (within the same major version).',
	                       'all' => 'Auto-updates of '.$site.' are on (all versions).')[$mode], installer_public(installer_get($row['id'])));
}

/* After an auto-update (installer_job_execute()): the failure count and the account's message. */
function installer_auto_done(array $row, $status, $msg) {
	global $db;
	$db->exec('UPDATE app_installs SET auto_fails = '.($status === 'ok' ? '0' : 'auto_fails + 1').' WHERE id = '.(int)$row['id']);
	if (!function_exists('account_notify_send'))
		return;
	$a = installer_app($row['app']);
	$site = $row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '');
	$name = $a ? $a['name'] : $row['app'];
	$subject = $status === 'ok' ? "$name at $site was updated" : ($status === 'rolled_back' ? "$name at $site: an update was taken back" : "$name at $site: the automatic update failed");
	account_notify_send($row['account'], 'updates', $subject, array(array($subject, $msg)), array(), 'The automatic update of your app ran.');
}

/*
 * The daily check (cron, root): every install's version read again from its
 * files, the newest offered stored (app_installs.checked / latest), then the
 * due auto-updates run one after another (each waits for the one before; an
 * install that failed 3 times in a row is left alone until it is updated by
 * hand or its setting is saved again). Lines for the log.
 */
function installer_check_all() {
	global $db;
	$out = array();
	$due = array();
	foreach (installer_rows() as $r) {
		$site = $r['domain'].($r['path'] !== '' ? '/'.$r['path'] : '');
		if (!plugin_filter('account.active', true, $r['account'])) {
			$out[] = "$site: account suspended";
			continue;
		}
		$rf = installer_refresh($r['id']);
		$p = $rf['ok'] ? $rf['data'] : installer_public($r);
		$st = $db->prepare('UPDATE app_installs SET checked = :t, latest = :l WHERE id = :id');
		$st->bindValue(':t', time(), SQLITE3_INTEGER);
		$st->bindValue(':l', (string)$p['latest'], SQLITE3_TEXT);
		$st->bindValue(':id', (int)$r['id'], SQLITE3_INTEGER);
		$st->execute();
		$out[] = $site.': '.($rf['ok'] ? $p['version'].($p['update'] ? ' (update: '.$p['latest'].')' : '') : $rf['error']);
		if ($rf['ok'] && $p['update'] && $r['auto_update'] !== 'off' && (int)($r['auto_fails'] ?? 0) < 3)
			$due[] = (int)$r['id'];
	}
	foreach ($due as $id) {
		$r = installer_start_and_wait($id);
		$out[] = $r;
	}
	/* database dumps and jobs of installs no longer in the list (one gone while the list was busy) */
	$have = array();
	$res = @$db->query('SELECT id FROM app_installs');
	while ($res && ($x = $res->fetchArray(SQLITE3_NUM)))
		$have[(int)$x[0]] = true;
	$n = @$db->querySingle('SELECT COUNT(*) FROM app_installs');
	$gone = array();
	if ($res && $n !== null && $n !== false && (int)$n === count($have)) {     // only from a list read whole
		foreach (glob(INSTALLER_DB_BACKUPS.'/*', GLOB_ONLYDIR) ?: array() as $d)
			if (ctype_digit(basename($d)) && !isset($have[(int)basename($d)]))
				$gone[] = (int)basename($d);
		$jr = installer_jobs_ready() ? $db->query('SELECT DISTINCT install_id FROM app_install_jobs') : false;
		while ($jr && ($j = $jr->fetchArray(SQLITE3_NUM)))
			if (!isset($have[(int)$j[0]]))
				$gone[] = (int)$j[0];
	}
	if ($gone = array_values(array_unique($gone)))
		installer_forget($gone);
	health_run($db, array('installer'));
	return $out;
}

/* Start an auto-update and wait for it (at most an hour): one line. */
function installer_start_and_wait($id) {
	$row = installer_get($id);
	$site = $row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '');
	$r = installer_update_start($id, 'auto', true);
	if (!$r['ok'])
		return "$site: auto-update not started: ".$r['error'];
	$job = (int)$r['data']['job']['id'];
	for ($i = 0; $i < 720; $i++) {
		sleep(5);
		$j = installer_job_get($job);
		if ($j && !in_array($j['status'], array('queued', 'running'), true))
			return "$site: auto-update {$j['status']}: {$j['message']}";
		if ($i % 12 === 11 && !installer_unit_active($id)) {
			installer_job_latest($id);
			$j = installer_job_get($job);
			return "$site: auto-update {$j['status']}: {$j['message']}";
		}
	}
	return "$site: auto-update still running after an hour";
}
