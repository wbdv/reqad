<?php
/*
 * Backups kept on this server: 2087 Backup > Local backup
 * (templates/backup-local.php + dist/js/backup-local.js, AJAX action
 * ajax-backup-local in modules/backup_local_admin.php), and the CLI
 * (`reqad backup create <account> --local`, `reqad backup restore-account`).
 *
 * An archive is backup_<user>_<YYYY-MM-DD_HHMM>.tar.gz in backup_local_dir()
 * (BACKUP_LOCAL_DIR = /usr/local/reqad/backup, or the folder the admin chose:
 * backup_local_dir_set(), `reqad backup folder`; see "The folder" below),
 * made by scripts/backup.sh (website -w, email -m, databases -d), the panel
 * user's, 0600. backup.sh writes it as a hidden .part file and renames it
 * only when tar did not fail, so the folder never shows a half archive.
 *
 * Jobs never run inside the panel's PHP-FPM (its restart would kill them):
 *   backup   unit reqad-localbackup-<user>: `reqad backup create <user>
 *            --local --parts= --scope=manual [--no-excludes] --job`
 *   restore  unit reqad-restore-<user> (the name backup_restore_start() uses,
 *            so a whole-account restore and a partial one never run at once):
 *            `reqad backup restore-account <file> --job` -> scripts/restore.sh
 * With --job the CLI writes the job's state to log/backup-local/<user>.json
 * (backup_local_job_put(); the panel writes it first, the unit then). A job
 * that says running while its unit is gone stopped before it finished
 * (backup_local_job_get()); what it left behind (.build_<user>_* folders,
 * .backup_<user>_*.part) is removed by backup_local_leftovers_clean().
 * Restoring parts of an account that still exists is backup_restore_start()
 * (app/functions/backups.php), the same as 2083 and `reqad backup restore`.
 */

/* What backup.sh calls each part. */
function backup_local_parts() {
	return array('website' => '-w', 'email' => '-m', 'databases' => '-d');
}

function backup_local_jobs_dir() {
	return _PATH.'/log/backup-local';
}

/* array(user, id local-YYYYMMDD-HHMM, date, time) of an archive's file name, or null */
function backup_local_name($file) {
	if (!is_string($file) || !preg_match('/^backup_([a-z][a-z0-9]{1,15})_([0-9]{4})-([0-9]{2})-([0-9]{2})_([0-9]{2})([0-9]{2})\.tar\.gz$/', $file, $m))
		return null;
	return array($m[1], 'local-'.$m[2].$m[3].$m[4].'-'.$m[5].$m[6], $m[2].'-'.$m[3].'-'.$m[4], $m[5].':'.$m[6]);
}

/* Whether a hosting account of that name is on this server (panel row or system user). */
function backup_local_account_exists($user) {
	global $db;
	return (bool)account_get($db, $user) || (bool)posix_getpwnam($user);
}

/* Every archive in the folder, newest first: file, account, id, date, time,
   ts, bytes, exists (the account is on this server), domain (its domain now,
   '' when it is gone - backup_local_detail() reads the archive's own). */
function backup_local_all() {
	global $db;
	$doms = array();
	$res = $db->query('SELECT user, domain FROM accounts');
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		$doms[$r['user']] = $r['domain'];
	$out = array();
	foreach (glob(backup_local_dir().'/backup_*.tar.gz') ?: array() as $f) {
		$n = backup_local_name(basename($f));
		if (!$n || is_link($f) || !is_file($f))
			continue;
		$out[] = array('file' => basename($f), 'account' => $n[0], 'id' => $n[1], 'date' => $n[2], 'time' => $n[3],
		               'ts' => (int)filemtime($f), 'bytes' => (int)filesize($f),
		               'exists' => isset($doms[$n[0]]) || (bool)posix_getpwnam($n[0]), 'domain' => (string)($doms[$n[0]] ?? ''));
	}
	usort($out, function ($a, $b) { return $b['ts'] <=> $a['ts'] ?: strcmp($a['file'], $b['file']); });
	return $out;
}

/* One archive by its file name, or null. */
function backup_local_find($file) {
	if (!backup_local_name($file))
		return null;
	foreach (backup_local_all() as $r)
		if ($r['file'] === $file)
			return $r;
	return null;
}

/* What an archive holds (backup_detail(): parts, databases, mailboxes,
   excluded) + the domain it was made for. Read from the archive's front, cached. */
function backup_local_detail($file) {
	$r = backup_local_find($file);
	if (!$r)
		return result_error('That backup is no longer there. Reload the page.');
	$d = backup_detail($r['account'], $r['id']);
	if (!$d['ok'])
		return $d;
	$data = $d['data'];
	$data['file'] = $r['file'];
	$data['account'] = $r['account'];
	if ($data['domain'] === '')
		$data['domain'] = $r['domain'];
	$data['exists'] = $r['exists'];
	/* restore.sh rebuilds an account only from an archive with its website part (meta/) */
	$data['whole'] = in_array('website', $data['parts'], true);
	return result_ok('', $data);
}

/* '' when the folder has room for a backup of the account, else why not
   (the staged dumps sit beside the archive until it is made). */
function backup_local_space_error($acct, $dir = null) {
	global $db;
	$dir = $dir ?? backup_local_dir();
	$mb = (int)$db->querySingle("SELECT disk_usage FROM accounts WHERE user = '".SQLite3::escapeString($acct)."'");
	$need = $mb + (int)ceil(array_sum(array_column(database_list($acct), 'size_mb')));
	$free = (int)floor((float)@disk_free_space($dir) / 1048576);
	return $free < $need ? "$dir has $free MB free; the backup of $acct may need up to $need MB (its files and databases)." : '';
}

/* ---- jobs ---------------------------------------------------------------------------- */

function backup_local_unit($kind, $acct) {
	if ($kind === 'move')
		return 'reqad-localbackup-move';
	return ($kind === 'restore' ? 'reqad-restore-' : 'reqad-localbackup-').$acct;
}

function backup_local_unit_active($unit) {
	exec('systemctl is-active --quiet '.escapeshellarg($unit).' 2>/dev/null', $o, $rc);
	return $rc === 0;
}

/* Write an account's job state (merged into what is there). Root (the unit)
   leaves the file to the folder's owner, so the panel can replace it. */
function backup_local_job_put($acct, array $set) {
	$dir = backup_local_jobs_dir();
	if (!is_dir($dir) && @mkdir($dir, 0750) && function_exists('posix_geteuid') && posix_geteuid() === 0) {
		@chown($dir, fileowner(_PATH.'/log'));
		@chgrp($dir, filegroup(_PATH.'/log'));
	}
	/* a job starting (started given) replaces the last one; else merged into it */
	$j = isset($set['started']) ? $set : $set + (backup_local_job_read($acct) ?: array());
	$j['account'] = $acct;
	$tmp = $dir.'/.'.$acct.'.'.getmypid();
	if (@file_put_contents($tmp, json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false)
		return false;
	@chmod($tmp, 0640);
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
		@chown($tmp, fileowner($dir));
		@chgrp($tmp, filegroup($dir));
	}
	return @rename($tmp, $dir.'/'.$acct.'.json');
}

function backup_local_job_read($acct) {
	$f = backup_local_jobs_dir().'/'.$acct.'.json';
	$j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
	return is_array($j) ? $j : null;
}

/* The account's latest job (kind backup|restore, state running|ok|failed,
   message, file, parts, full, started, finished, by), or null. A job that
   still says running once its unit is gone is marked failed here. */
function backup_local_job_get($acct) {
	$j = backup_local_job_read($acct);
	if (!$j || ($j['state'] ?? '') !== 'running')
		return $j;
	if (backup_local_unit_active(backup_local_unit($j['kind'] ?? 'backup', $acct)))
		return $j;
	/* the unit may have just written its end: read again before deciding */
	$j = backup_local_job_read($acct);
	if (($j['state'] ?? '') === 'running') {
		$j['state'] = 'failed';
		$j['finished'] = time();
		$j['message'] = 'It stopped before it finished (the server or the panel was restarted, or it was stopped by hand). See log/'
		              .(($j['kind'] ?? '') === 'restore' ? 'restore' : 'backup').'.log.';
		if (($j['kind'] ?? '') === 'move')
			$j['message'] = 'Moving the archives stopped before it finished. The ones not moved yet are still in '.($j['from'] ?? 'the old folder')
			              .'; choosing the folder again with "Move the archives" moves the rest.';
		backup_local_job_put($acct, $j);
		if (($j['kind'] ?? '') === 'backup')
			backup_local_leftovers_clean($acct);
		/* a copy it had under way */
		if (($j['kind'] ?? '') === 'move' && !empty($j['to']) && backup_local_dir_valid($j['to']))
			exec(server_sudo().'find '.escapeshellarg($j['to']).' -mindepth 1 -maxdepth 1 -name '.escapeshellarg('.backup_*.tar.gz.moving').' -delete 2>/dev/null');
	}
	return $j;
}

/* Every account's latest job: the running ones, and the others of the last day. */
function backup_local_jobs() {
	$out = array();
	foreach (glob(backup_local_jobs_dir().'/*.json') ?: array() as $f) {
		$acct = basename($f, '.json');
		if (!valid_username($acct) || !($j = backup_local_job_get($acct)))
			continue;
		if (($j['state'] ?? '') === 'running' || (int)($j['finished'] ?? 0) > time() - 86400)
			$out[] = $j;
	}
	usort($out, function ($a, $b) { return (int)($b['started'] ?? 0) <=> (int)($a['started'] ?? 0); });
	return $out;
}

/* Restores of parts of live accounts from local archives (backup_restores):
   the running ones, and the others of the last day. */
function backup_local_part_restores() {
	global $db;
	$out = array();
	if (!backup_restores_ready())
		return $out;
	$res = $db->query("SELECT * FROM backup_restores WHERE backup LIKE 'local-%'".(backup_restores_v2() ? ' AND preview = 0' : '')
	                 ." AND (status IN ('queued', 'running') OR finished > ".(time() - 86400).') ORDER BY id DESC LIMIT 50');
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		$out[] = array('account' => $r['account']) + backup_restore_public($r);
	return $out;
}

/* Take away what a backup of the account that was stopped left in the folder:
   hidden .build_<user>_* staging folders and .backup_<user>_*.part archives.
   Only ones nothing has written to for 30 minutes (a backup run by hand from
   the command line may be under way). */
function backup_local_leftovers_clean($acct, $dir = null) {
	if (!valid_username($acct))
		return;
	$dir = $dir ?? backup_local_dir();
	exec(server_sudo().'find '.escapeshellarg($dir).' -mindepth 1 -maxdepth 1 -mmin +30 \( -name '.escapeshellarg('.build_'.$acct.'_*')
	     .' -o -name '.escapeshellarg('.backup_'.$acct.'_*.part').' \) -exec rm -rf -- {} + 2>/dev/null');
}

/* Start a backup of the account into the folder, in the background. */
function backup_local_start($acct, array $parts, $excludes = true, $by = '') {
	global $db;
	if (!valid_username($acct) || !account_get($db, $acct) || !posix_getpwnam($acct))
		return result_error("There is no hosting account $acct.");
	$parts = array_values(array_intersect(array_keys(backup_local_parts()), $parts));
	if (!$parts)
		return result_error('Choose what to back up: website, email or databases.');
	$cur = backup_local_job_get($acct);
	if ($cur && ($cur['state'] ?? '') === 'running')
		return result_error(($cur['kind'] ?? '') === 'restore' ? "$acct is being restored. Wait until it has finished." : "A backup of $acct is running already.");
	if (($e = backup_local_moving()) !== '' || ($e = backup_local_dir_error()) !== '')
		return result_error($e);
	if (($e = backup_local_space_error($acct)) !== '')
		return result_error($e);
	backup_local_job_put($acct, array('kind' => 'backup', 'state' => 'running', 'parts' => $parts, 'full' => !$excludes, 'file' => '',
	                                  'message' => '', 'started' => time(), 'finished' => 0, 'by' => (string)$by));
	$cmd = server_sudo().'systemd-run --quiet --collect --unit='.escapeshellarg(backup_local_unit('backup', $acct))
		.' --description='.escapeshellarg('Reqad local backup of '.$acct).' --setenv=HOME=/root'
		.' -p RuntimeMaxSec=86400 -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7'
		.' -- '._PATH.'/bin/reqad backup create '.escapeshellarg($acct).' --local --job --quiet --scope=manual'
		.' --parts='.escapeshellarg(implode(',', $parts)).($excludes ? '' : ' --no-excludes').' 2>&1';
	exec($cmd, $out, $rc);
	if ($rc !== 0) {
		$msg = trim(implode(' ', $out));
		backup_local_job_put($acct, array('state' => 'failed', 'finished' => time(), 'message' => 'Could not start: '.substr($msg, 0, 300)));
		return result_error(stripos($msg, 'already') !== false ? "A backup of $acct is running already." : 'Could not start the backup: '.$msg);
	}
	route_log("local backup of $acct (".implode(', ', $parts).($excludes ? '' : ', full copy').') started');
	return result_ok("The backup of $acct started (".implode(', ', $parts).').', array('job' => backup_local_job_read($acct)));
}

/* Make a deleted account again from an archive, in the background (restore.sh). */
/* $replace: the account is on this server and is deleted first (in the unit,
   after the archive was checked whole), then made again from the backup. */
function backup_local_restore_account($file, $by = '', $replace = false) {
	$d = backup_local_detail($file);
	if (!$d['ok'])
		return $d;
	$d = $d['data'];
	$acct = $d['account'];
	if ($replace) {
		if (($e = backup_local_replace_error($acct)) !== '')
			return result_error($e);
	} else if (backup_local_account_exists($acct))
		return result_error("$acct is on this server: restoring a whole account only makes a deleted one again. Restore its files, a database or a mailbox instead.");
	if (!$d['whole'])
		return result_error('This backup has no website part, so it cannot make the account again (that part holds the user, its settings and certificates).');
	if (($e = backup_local_moving()) !== '')
		return result_error($e);
	$cur = backup_local_job_get($acct);
	if (($cur && ($cur['state'] ?? '') === 'running') || backup_local_unit_active(backup_local_unit('restore', $acct)))
		return result_error("A backup or restore of $acct is running. Wait until it has finished.");
	backup_local_job_put($acct, array('kind' => 'restore', 'state' => 'running', 'parts' => $d['parts'], 'full' => false, 'file' => $file,
	                                  'replace' => (bool)$replace, 'message' => '', 'started' => time(), 'finished' => 0, 'by' => (string)$by));
	/* KillMode=process: restore.sh leaves work in the background when it ends
	   (the Let's Encrypt re-issue, mail certificates, disk usage), which the
	   end of the unit must not take with it */
	$cmd = server_sudo().'systemd-run --quiet --collect --unit='.escapeshellarg(backup_local_unit('restore', $acct))
		.' --description='.escapeshellarg('Reqad restore of account '.$acct).' --setenv=HOME=/root -p KillMode=process'
		.' -p RuntimeMaxSec=86400 -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7'
		.' -- '._PATH.'/bin/reqad backup restore-account '.escapeshellarg($file).($replace ? ' --replace' : '').' --job --quiet 2>&1';
	exec($cmd, $out, $rc);
	if ($rc !== 0) {
		$msg = trim(implode(' ', $out));
		backup_local_job_put($acct, array('state' => 'failed', 'finished' => time(), 'message' => 'Could not start: '.substr($msg, 0, 300)));
		return result_error('Could not start the restore: '.$msg);
	}
	route_log(($replace ? "delete and restore of account $acct" : "restore of account $acct")." from $file started");
	return result_ok(($replace ? "Deleting account $acct and making it again" : "Restoring account $acct")
		." from the backup of {$d['backup']['date']} {$d['backup']['time']}.", array('job' => backup_local_job_read($acct)));
}

/* '' when $acct may be deleted and made again from a backup, else why not. */
function backup_local_replace_error($acct) {
	global $db;
	if (!account_get($db, $acct))
		return "$acct is not on this server: restore the whole account instead.";
	if (in_array($acct, account_reserved_names(), true))
		return "$acct is a system user.";
	/* deleting a reseller hands its accounts to the admin and drops its
	   privileges, which the backup does not bring back */
	if (function_exists('reseller_get') && reseller_get($acct))
		return "$acct has reseller privileges: deleting it would give its accounts to the server admin. Remove the privileges first, or restore its parts.";
	if (array_diff(account_owned_by($acct), array($acct)))
		return "$acct owns other accounts: restore its parts instead.";
	return '';
}

/* Delete $acct for a restore over it (the unit, root): what the panel keeps
   outside the backup - its owner and hosting package - is returned so it can
   be given back afterwards. Waits for the system user to be gone (the account
   delete removes it in the background). result_ok(data: owner, package). */
function backup_local_replace_delete($acct) {
	global $db;
	if (($e = backup_local_replace_error($acct)) !== '')
		return result_error($e);
	$keep = array('owner' => account_owner($acct), 'package' => '');
	if (function_exists('hosting_account_package') && ($p = hosting_account_package($acct)))
		$keep['package'] = (string)$p['id'];
	$r = account_delete($db, $acct);
	if (!$r['ok'])
		return result_error('Could not delete the account: '.$r['error']);
	for ($i = 0; $i < 180 && posix_getpwnam($acct); $i++)
		sleep(1);
	if (posix_getpwnam($acct))
		return result_error("$acct was deleted from the panel, but its system user is still there after 3 minutes (see log/debug_log). Nothing was restored: once the user is gone, restore the backup as a deleted account.");
	/* php-fpm and the web server restart in the background after a delete */
	sleep(5);
	return result_ok('', $keep, $r['warnings'] ?? array());
}

/* Delete an archive. */
function backup_local_delete($file) {
	$r = backup_local_find($file);
	if (!$r)
		return result_error('That backup is no longer there. Reload the page.');
	$path = backup_local_dir().'/'.$r['file'];
	if (!@unlink($path) && file_exists($path))
		exec(server_sudo().'rm -f -- '.escapeshellarg($path));
	if (file_exists($path))
		return result_error("Could not delete {$r['file']}.");
	route_log("local backup {$r['file']} deleted");
	return result_ok("{$r['file']} was deleted.");
}

/* Send an archive to the browser (2087's Download), then exit. Streamed in
   pieces, not buffered: archives can be many GB. */
function backup_local_send($file) {
	$r = backup_local_find($file);
	$fh = $r ? @fopen(backup_local_dir().'/'.$r['file'], 'rb') : false;
	if (!$fh)
		return false;
	@set_time_limit(0);
	while (ob_get_level() > 0)
		@ob_end_clean();
	header('Content-Type: application/gzip');
	header('Content-Length: '.$r['bytes']);
	header('Content-Disposition: attachment; filename="'.$r['file'].'"');
	header('Cache-Control: private, no-store');
	header('X-Content-Type-Options: nosniff');
	/* nginx passes it on as it comes instead of spooling it to a temporary file */
	header('X-Accel-Buffering: no');
	while (!feof($fh) && !connection_aborted()) {
		echo fread($fh, 1048576);
		flush();
	}
	fclose($fh);
	exit;
}

/* ---- the folder ----------------------------------------------------------------------- *
 * The admin may keep the archives elsewhere, a disk of their own mounted on
 * /backup for instance (2087 Local backup > Change, `reqad backup folder`).
 * backup_local_dir_set() runs as root (the CLI; the panel calls it with
 * sudo): the folder is checked (backup_local_dir_check()), made when missing,
 * given to the panel user (reqad, 0700, like the default one: the panel lists,
 * sends and deletes the archives), and the settings backup-local-dir +
 * backup-local-mount (the mount point it was on then) are written. With
 * "move", unit reqad-localbackup-move (`reqad backup __move <old folder>`,
 * backup_local_move_run()) moves the archives there, one at a time: a rename
 * on the same disk, else a copy into a hidden .<file>.moving that is renamed
 * once whole, then the old one deleted - so no half archive is ever listed and
 * nothing is lost when it stops. Its state is the job file _move.json.
 * The default folder keeps config/ (the Advanced Config history) either way.
 * When the chosen folder's disk is not mounted (its mount point changed), no
 * backup is written there (backup_local_dir_error()) and the health check
 * backup_local says so: else a missing disk would fill the root file system.
 */

/* Where a path is mounted (findmnt's TARGET), '' when unknown. */
function backup_local_mount_of($path) {
	exec('findmnt -n -o TARGET -T '.escapeshellarg($path).' 2>/dev/null', $o, $rc);
	return $rc === 0 ? trim((string)($o[0] ?? '')) : '';
}

/* '' when backups can be written into the folder now, else why not. */
function backup_local_dir_error() {
	$dir = backup_local_dir();
	if (!is_dir($dir))
		return "The backup folder $dir is missing. Make it again or choose another one (Backup > Local backup > Change).";
	$want = $dir === BACKUP_LOCAL_DIR ? '' : setting_get('backup-local-mount', '');
	if ($want !== '' && $want !== '/' && ($now = backup_local_mount_of($dir)) !== '' && $now !== $want)
		return "The disk of the backup folder $dir is not mounted: it was on $want when the folder was chosen. "
		     .'No backup is written there until it is mounted again (or another folder is chosen).';
	return '';
}

/* '' unless the archives are being moved to another folder. */
function backup_local_moving() {
	$j = backup_local_job_get('_move');
	return $j && ($j['state'] ?? '') === 'running' ? 'The backups are being moved to '.($j['to'] ?? 'another folder').'. Wait until that has finished.' : '';
}

/* Folders that never hold backups, nor anything under them. */
function backup_local_dir_denied() {
	return array('/bin', '/boot', '/dev', '/etc', '/lib', '/lib64', '/proc', '/root', '/run', '/sbin', '/sys', '/tmp', '/usr',
	             '/var/cache', '/var/lib', '/var/log', '/var/mail', '/var/run', '/var/spool', '/var/tmp', '/var/www', '/home');
}

/* Check a folder for backups (root: it reads folders the panel cannot).
   array('error' => '' or why not, 'dir' => the real path it would be,
   'missing' => the parts that are made, 'archives' => archives in it now).
   The archives hold the accounts' password hashes, keys and databases, root
   writes them and the panel user reads them, so: not in a system folder, an
   account's home or the panel's tree (BACKUP_LOCAL_DIR itself is fine); every
   folder above it root's alone (owned by root, writable by no one else) and
   open for passing through (the panel reaches it); the folder itself root's
   or the panel user's, and empty but for backups (and lost+found) - it is
   given to the panel user. */
function backup_local_dir_check($dir) {
	global $db;
	$out = array('error' => '', 'dir' => '', 'missing' => array(), 'archives' => 0);
	$dir = is_string($dir) ? rtrim(trim($dir), '/') : '';
	$dir = preg_replace('#/{2,}#', '/', $dir);
	if (!backup_local_dir_valid($dir))
		return array('error' => 'Give a full path, like /backup: letters, digits, dots, dashes and underscores between the slashes.') + $out;
	if ($dir === BACKUP_LOCAL_DIR)
		return array('dir' => $dir, 'archives' => count(glob($dir.'/backup_*.tar.gz') ?: array())) + $out;
	/* the part that exists already; the rest is made */
	$parts = explode('/', ltrim($dir, '/'));
	$have = '';
	$missing = array();
	foreach ($parts as $i => $p) {
		if (!file_exists($have.'/'.$p) && !is_link($have.'/'.$p)) {
			$missing = array_slice($parts, $i);
			break;
		}
		$have .= '/'.$p;
	}
	$real = realpath($have === '' ? '/' : $have);
	if ($real === false || !is_dir($real))
		return array('error' => "$have is not a folder.") + $out;
	$target = rtrim($real, '/').($missing ? '/'.implode('/', $missing) : '');
	if ($target === '' || $target === '/' || substr_count($target, '/') < 1)
		return array('error' => 'Choose a folder, not the whole disk.') + $out;
	if ($target === BACKUP_LOCAL_DIR)
		return array('dir' => $target) + $out;
	$homes = array();
	$res = $db->query('SELECT user FROM accounts');
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		if (($pw = posix_getpwnam($r['user'])) && $pw['dir'] !== '' && $pw['dir'] !== '/')
			$homes[] = rtrim($pw['dir'], '/');
	foreach (array_merge(backup_local_dir_denied(), $homes, array(rtrim(realpath(_PATH) ?: _PATH, '/'), _PATH)) as $d)
		if ($target === $d || strpos($target.'/', $d.'/') === 0)
			return array('error' => "Not in $d: choose a folder of its own, like /backup.") + $out;
	/* the folders above it (and the folder, when it is there) */
	$above = $missing ? $real : dirname($real);
	for ($d = $above; ; $d = dirname($d)) {
		$st = @stat($d);
		if (!$st)
			return array('error' => "Cannot read $d.") + $out;
		if ($st['uid'] !== 0 || ($st['mode'] & 0002) || (($st['mode'] & 0020) && $st['gid'] !== 0))
			return array('error' => "$d can be changed by a user other than root (owner ".(posix_getpwuid($st['uid'])['name'] ?? $st['uid'])
			                       .', mode '.sprintf('%04o', $st['mode'] & 07777).'), so backups are not kept under it.') + $out;
		if (!($st['mode'] & 0001))
			return array('error' => "$d is closed to other users (mode ".sprintf('%04o', $st['mode'] & 07777).'), so the panel could not reach the backups. Choose a folder elsewhere.') + $out;
		if ($d === '/')
			break;
	}
	$n = 0;
	if (!$missing) {
		$st = @stat($real);
		$panel = posix_getpwnam('reqad');
		if (!$st || ($st['uid'] !== 0 && (!$panel || $st['uid'] !== $panel['uid'])))
			return array('error' => "$real belongs to ".(posix_getpwuid($st['uid'] ?? -1)['name'] ?? 'another user').': choose a new folder, or one of root\'s.') + $out;
		/* a folder of the system (/mnt, /srv, /opt ...: a package owns it) is never
		   taken over - a disk mounted there, or a folder under it, is fine */
		$mounted = backup_local_mount_of($real) === $real;
		exec('rpm -qf --quiet '.escapeshellarg($real).' 2>/dev/null', $o, $pkg_rc);
		if (!$mounted && $pkg_rc === 0)
			return array('error' => "$real is a folder of the system: choose a folder under it, like $real/backup, or mount a disk there.") + $out;
		$other = array();
		foreach (scandir($real) ?: array() as $f) {
			if ($f === '.' || $f === '..' || $f === 'lost+found')
				continue;
			if (backup_local_name($f) && is_file($real.'/'.$f) && !is_link($real.'/'.$f)) {
				$n++;
				continue;
			}
			if (preg_match('/^\.(build_[a-z0-9]+_.+|backup_[a-z0-9]+_.+\.part|backup_.+\.tar\.gz\.moving)$/', $f))
				continue;
			$other[] = $f;
		}
		if ($other)
			return array('error' => "$real holds other things (".implode(', ', array_slice($other, 0, 3)).(count($other) > 3 ? ', ...' : '')
			                       .'). Choose an empty folder or a new one, so the panel never takes it over.') + $out;
	}
	return array('dir' => $target, 'missing' => $missing, 'archives' => $n) + $out;
}

/* '' when the folder can change now, else what is still running. */
function backup_local_busy() {
	if (($e = backup_local_moving()) !== '')
		return $e;
	foreach (backup_local_jobs() as $j)
		if (($j['state'] ?? '') === 'running')
			return (($j['kind'] ?? '') === 'restore' ? 'A restore of ' : 'A backup of ').$j['account'].' is running. Wait until it has finished.';
	foreach (backup_local_part_restores() as $r)
		if (in_array($r['status'] ?? '', array('queued', 'running'), true))
			return 'A restore from a backup of '.$r['account'].' is running. Wait until it has finished.';
	/* a backup started by hand (`reqad backup create --local`) leaves no job */
	exec(server_sudo().'find '.escapeshellarg(backup_local_dir()).' -mindepth 1 -maxdepth 1 -mmin -30 \( -name '.escapeshellarg('.build_*')
	     .' -o -name '.escapeshellarg('.backup_*.part').' \) -print -quit 2>/dev/null', $o);
	if (trim(implode('', $o)) !== '')
		return 'A backup is being written into '.backup_local_dir().' (started from the command line?). Wait until it has finished.';
	return '';
}

/* Keep the backups in another folder (root). $move: move the archives that
   are in the old one there too, in the background. */
function backup_local_dir_set($dir, $move = false, $by = '') {
	if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
		return result_error('Only root can change the backup folder (reqad backup folder).');
	$c = backup_local_dir_check($dir);
	if ($c['error'] !== '')
		return result_error($c['error']);
	$to = $c['dir'];
	$from = backup_local_dir();
	if ($to === $from)
		return result_ok("Backups are kept in $to already.", array('dir' => $to));
	if (($e = backup_local_busy()) !== '')
		return result_error($e);
	$old = array();
	foreach (glob($from.'/backup_*.tar.gz') ?: array() as $f)
		if (backup_local_name(basename($f)) && is_file($f) && !is_link($f))
			$old[basename($f)] = (int)filesize($f);
	$bytes = array_sum($old);
	/* a copy needs room on the new disk (a rename on the same one does not) */
	$probe = $to;
	while (!is_dir($probe))
		$probe = dirname($probe);
	if ($move && $old) {
		$same = is_dir($from) && @stat($from)['dev'] === @stat($probe)['dev'];
		$free = (float)@disk_free_space($probe);
		if (!$same && $free < $bytes + 1073741824)
			return result_error('The archives need '.round($bytes / 1073741824, 1).' GB and '.$probe.' has '.round($free / 1073741824, 1)
			                    .' GB free (1 GB is kept spare). Make room there, or change the folder without moving them.');
	}
	/* folders above it made root's (0755: the panel passes through), the folder the panel user's */
	$d = rtrim(substr($to, 0, strlen($to) - strlen(implode('/', $c['missing']))), '/');
	foreach ($c['missing'] as $i => $p) {
		$d .= '/'.$p;
		$last = $i === count($c['missing']) - 1;
		if (!@mkdir($d, $last ? 0700 : 0755))
			return result_error("Could not make the folder $d.");
		@chmod($d, $last ? 0700 : 0755);
	}
	if ($to !== BACKUP_LOCAL_DIR) {
		@chown($to, 'reqad');
		@chgrp($to, 'reqad');
		@chmod($to, 0700);
	}
	clearstatcache();
	$where = backup_local_mount_of($to);
	$mount = $to === BACKUP_LOCAL_DIR ? '' : $where;
	if (!setting_put('backup-local-dir', $to === BACKUP_LOCAL_DIR ? '' : $to) || !setting_put('backup-local-mount', $mount))
		return result_error('Could not save the setting.');
	route_log("local backup folder changed from $from to $to".($mount !== '' && $mount !== '/' ? " (disk on $mount)" : '').($by !== '' ? " by $by" : ''));
	$msg = "Backups are now kept in $to.";
	$warn = array();
	if ($where === '/' && $to !== BACKUP_LOCAL_DIR)
		$warn[] = "$to is on the system's own disk (/): backups filling it up would stop the server. A disk of its own mounted there is safer.";
	if (!$old)
		return result_ok($msg, array('dir' => $to, 'moving' => false), $warn);
	$size = round($bytes / 1073741824, 1) >= 1 ? round($bytes / 1073741824, 1).' GB' : max(1, round($bytes / 1048576)).' MB';
	if (!$move)
		return result_ok($msg.' The '.count($old)." archive(s) ($size) in $from stay there and are not listed any more; move them into $to to see them again.",
		                 array('dir' => $to, 'moving' => false), $warn);
	backup_local_job_put('_move', array('kind' => 'move', 'state' => 'running', 'from' => $from, 'to' => $to, 'total' => count($old), 'bytes' => $bytes,
	                                    'done' => 0, 'done_bytes' => 0, 'current' => '', 'message' => '', 'started' => time(), 'finished' => 0, 'by' => (string)$by));
	exec('systemd-run --quiet --collect --unit='.escapeshellarg(backup_local_unit('move', '')).' --description='.escapeshellarg('Reqad: move the local backups to '.$to)
	     .' --setenv=HOME=/root -p RuntimeMaxSec=86400 -p Nice=10 -p IOSchedulingClass=best-effort -p IOSchedulingPriority=7'
	     .' -- '._PATH.'/bin/reqad backup __move '.escapeshellarg($from).' 2>&1', $out, $rc);
	if ($rc !== 0) {
		backup_local_job_put('_move', array('state' => 'failed', 'finished' => time(), 'message' => 'Could not start: '.substr(trim(implode(' ', $out)), 0, 300)));
		return result_ok($msg.' Moving the archives did not start: '.trim(implode(' ', $out)).". They are still in $from.", array('dir' => $to, 'moving' => false), $warn);
	}
	return result_ok($msg.' Moving the '.count($old)." archive(s) ($size) from $from in the background.", array('dir' => $to, 'moving' => true), $warn);
}

/* The unit reqad-localbackup-move: move the archives in $from into the folder
   in use now, one at a time (see the comment above backup_local_mount_of()). */
function backup_local_move_run($from) {
	$to = backup_local_dir();
	$from = is_string($from) ? (realpath($from) ?: '') : '';
	$put = function (array $set) { backup_local_job_put('_move', $set); };
	if ($from === '' || $from === $to || !is_dir($from) || !is_dir($to)) {
		$put(array('state' => 'failed', 'finished' => time(), 'message' => 'Nothing to move: the old or the new folder is not there.'));
		return result_error('Nothing to move.');
	}
	$files = array();
	foreach (glob($from.'/backup_*.tar.gz') ?: array() as $f)
		if (backup_local_name(basename($f)) && is_file($f) && !is_link($f))
			$files[basename($f)] = (int)filesize($f);
	$panel = posix_getpwnam('reqad');
	$done = 0; $done_bytes = 0; $kept = array();
	$put(array('total' => count($files), 'bytes' => array_sum($files)));
	foreach ($files as $f => $size) {
		$src = $from.'/'.$f;
		$dst = $to.'/'.$f;
		if (file_exists($dst)) {
			$kept[] = $f;
			continue;
		}
		$put(array('current' => $f, 'done' => $done, 'done_bytes' => $done_bytes));
		if (!@rename($src, $dst)) {
			/* another disk: a whole copy first, under a name the list skips */
			$tmp = $to.'/.'.$f.'.moving';
			$in = @fopen($src, 'rb');
			$out = @fopen($tmp, 'xb');
			$ok = $in && $out && stream_copy_to_stream($in, $out) === $size && fflush($out);
			if ($in) fclose($in);
			if ($out) fclose($out);
			if ($ok) {
				@chmod($tmp, 0600);
				$ok = filesize($tmp) === $size && @rename($tmp, $dst);
			}
			if (!$ok) {
				@unlink($tmp);
				$msg = "Could not copy $f to $to (is the disk full?). It and the ones after it are still in $from.";
				$put(array('state' => 'failed', 'finished' => time(), 'current' => '', 'message' => $msg));
				return result_error($msg);
			}
			@unlink($src);
		}
		if ($panel) {
			@chown($dst, $panel['uid']);
			@chgrp($dst, $panel['gid']);
		}
		$done++;
		$done_bytes += $size;
	}
	$msg = "Moved $done archive(s) to $to.";
	if ($kept)
		$msg .= ' '.count($kept)." had the same name as one there already and stay in $from: ".implode(', ', array_slice($kept, 0, 3)).(count($kept) > 3 ? ', ...' : '').'.';
	$put(array('state' => 'ok', 'finished' => time(), 'current' => '', 'done' => $done, 'done_bytes' => $done_bytes, 'message' => $msg));
	route_log("local backups moved from $from to $to: $done archive(s)");
	return result_ok($msg);
}
