<?php
/*
 * WordPress database updates (2026-12-19). Once WordPress's files are newer,
 * its database has to be brought up to them (wp-admin/upgrade.php). Until
 * then every wp-admin page sends the visitor to upgrade.php, logged in or
 * not, and anyone may run it. WordPress's own core updater does it at once,
 * through an HTTP request from the server to upgrade.php; when that request
 * fails (a rule blocking upgrade.php, a timeout) or the files came another
 * way, the update waits for the next person who opens wp-admin.
 *
 * For the installs the panel looks after - auto-updates on (wordpress_auto),
 * or the Security measure admin_ip_allow on their domain (it limits who may
 * open upgrade.php) - `reqad wordpress auto-run` (cron every 15 minutes) finds
 * such waiting updates and runs `wp core update-db` as the account, as a WP
 * Toolkit job (steps 'db' in the unit reqad-wp-<site>, so never next to an
 * update, copy or push of the site), after saving the database to
 * ~/wp-backups/ like every update.
 *
 *   wordpress_dbupdate_sites()        the installs it looks after
 *   wordpress_dbupdate_check($rows)   site id => what is known (no WordPress run)
 *   wordpress_dbupdate_run_due()      start the jobs (cron)
 *   wordpress_dbupdate_job($row)      one job, inside the unit
 *
 * The check runs no WordPress: fm-helper's wpdbver reads, as the account,
 * $wp_db_version from wp-includes/version.php and DB_NAME / DB_HOST /
 * $table_prefix from wp-config.php (one helper call per account), then root
 * reads the db_version option of every one in one mysql run - only from a
 * database of this server that is the account's own (database_owner()).
 * Multisite is left alone (WordPress updates a network's databases on page
 * loads itself). Files changed in the last 10 minutes are left to
 * WordPress's own request. A database newer than the files (older files put
 * back) is never touched: a health item says so.
 *
 * State: the setting `wp-db-update:<site id>` (JSON: files = the version the
 * last failure was for, fails, error, at; or newer = the database's), gone
 * once the database matches. After 3 failures in a row for the same files no
 * more jobs start (health item); new files start again.
 */

define('WP_DBUPDATE_GRACE', 600);   // files younger than this: WordPress's own request may still come
define('WP_DBUPDATE_TRIES', 3);     // failures in a row before it stops

/* The installs the panel looks after: active, with auto-updates on or the
   Security measure that limits upgrade.php on their domain. */
function wordpress_dbupdate_sites() {
	global $db;
	$auto = array();
	if (function_exists('wordpress_auto_ready') && wordpress_auto_ready()) {
		$res = $db->query("SELECT site_id FROM wordpress_auto WHERE core <> 'off' OR plugins <> 'off' OR themes <> 'off'");
		while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
			$auto[(int)$r['site_id']] = true;
	}
	$sec = array();
	$rows = array();
	$res = $db->query("SELECT * FROM wordpress WHERE status = 'active' ORDER BY user, id");
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) {
		$d = strtolower((string)$r['domain']);
		if (!isset($auto[(int)$r['id']]) && !isset($sec[$d]))
			$sec[$d] = function_exists('wp_sec_nginx_enabled') && in_array('admin_ip_allow', wp_sec_nginx_enabled($r['domain']), true);
		if (isset($auto[(int)$r['id']]) || !empty($sec[$d]))
			$rows[] = $r + array('why' => isset($auto[(int)$r['id']]) ? 'auto-updates' : 'security');
	}
	return $rows;
}

function wordpress_dbupdate_state($site_id) {
	$s = json_decode(setting_get('wp-db-update:'.(int)$site_id), true);
	return is_array($s) ? $s : array();
}

function wordpress_dbupdate_state_put($site_id, array $s) {
	global $db;
	if ($s)
		setting_put('wp-db-update:'.(int)$site_id, json_encode($s));
	else
		$db->exec("DELETE FROM settings WHERE name = 'wp-db-update:".(int)$site_id."'");
}

/* A DB_HOST that is this server's MySQL (root reads it with `mysql`). */
function wordpress_dbupdate_local_host($h) {
	return (bool)preg_match('/^(|localhost|127\.0\.0\.1|::1|\[::1\])(:[0-9]{1,5}|:\/[^\s]*)?$/i', trim((string)$h));
}

/*
 * What is known of each install (rows of the wordpress table): site id =>
 * {state: pending | ok | newer | young | skip, files, db (the database's
 * db_version, null = not read), why (for skip), changed}. pending = the
 * database waits for the files; young = it waits, but the files changed in
 * the last 10 minutes.
 */
function wordpress_dbupdate_check(array $rows) {
	$out = $by_user = array();
	foreach ($rows as $r) {
		$doc = wordpress_docroot($r);
		$home = '/home/'.$r['user'].'/';
		if (strpos($doc, $home) !== 0) {
			$out[(int)$r['id']] = array('state' => 'skip', 'why' => 'its folder is not in the home folder');
			continue;
		}
		$by_user[$r['user']][substr($doc, strlen($home))][] = (int)$r['id'];
	}
	$sql = '';
	$facts = array();
	$assigned = database_assignments();
	$accounts = database_account_names();
	foreach ($by_user as $user => $paths) {
		$a = files_run($user, array('verb' => 'wpdbver', 'paths' => array_map('strval', array_keys($paths))), null, null, 30);
		foreach ($paths as $rel => $ids)
			foreach ($ids as $id) {
				$f = (!empty($a['ok']) && isset($a['sites'][$rel]) && is_array($a['sites'][$rel])) ? $a['sites'][$rel] : null;
				if ($f === null)
					$why = empty($a['ok']) ? 'its files could not be read ('.($a['error'] ?? 'no answer').')' : 'wp-config.php or version.php does not say plainly what is needed';
				elseif (!empty($f['multisite']))
					$why = 'it is a multisite network';
				elseif (!wordpress_dbupdate_local_host($f['host'] ?? ''))
					$why = 'its database is on another server';
				elseif (!valid_mysql_db_name((string)$f['db']) || database_owner((string)$f['db'], $assigned, $accounts) !== $user)
					$why = "its database {$f['db']} is not one of $user's databases";
				else
					$why = '';
				if ($why !== '') {
					$out[$id] = array('state' => 'skip', 'why' => $why);
					continue;
				}
				$facts[$id] = $f;
				$sql .= 'SELECT '.$id.', option_value FROM `'.$f['db'].'`.`'.$f['prefix']."options` WHERE option_name = 'db_version';\n";
			}
	}
	/* one mysql run for all; --force: a missing table only loses its own line */
	$got = array();
	if ($sql !== '')
		foreach (explode("\n", (string)shell_with_stdin(server_sudo().'mysql -N --force 2>/dev/null', $sql)) as $l)
			if (preg_match('/^([0-9]+)\t([0-9]+)$/', trim($l), $m))
				$got[(int)$m[1]] = (int)$m[2];
	foreach ($facts as $id => $f) {
		$o = array('files' => (int)$f['files'], 'db' => $got[$id] ?? null, 'changed' => (int)$f['changed']);
		if ($o['db'] === null)
			$out[$id] = $o + array('state' => 'skip', 'why' => 'the db_version option could not be read');
		elseif ($o['db'] === $o['files'])
			$out[$id] = $o + array('state' => 'ok');
		elseif ($o['db'] > $o['files'])
			$out[$id] = $o + array('state' => 'newer');
		else
			$out[$id] = $o + array('state' => $o['changed'] > time() - WP_DBUPDATE_GRACE ? 'young' : 'pending');
	}
	return $out;
}

/* Start the jobs of installs whose database waits (cron, after the
   auto-updates). Returns lines for the log; $dry: only say what it would do. */
function wordpress_dbupdate_run_due($dry = false) {
	$rows = wordpress_dbupdate_sites();
	if (!$rows)
		return array();
	$check = wordpress_dbupdate_check($rows);
	$out = array();
	foreach ($rows as $row) {
		$id = (int)$row['id'];
		$c = $check[$id] ?? array('state' => 'skip', 'why' => 'not checked');
		$site = $row['domain'].(trim((string)$row['path'], '/') !== '' ? '/'.trim($row['path'], '/') : '');
		$st = wordpress_dbupdate_state($id);
		if ($c['state'] === 'ok') {
			if ($st && !$dry)
				wordpress_dbupdate_state_put($id, array());
			continue;
		}
		if ($c['state'] === 'newer') {
			if (!$dry && (int)($st['newer'] ?? 0) !== $c['db'])
				wordpress_dbupdate_state_put($id, array('newer' => $c['db'], 'files' => $c['files'], 'at' => time()));
			$out[] = "$site: the database ({$c['db']}) is newer than the WordPress files ({$c['files']}): left alone";
			continue;
		}
		if ($c['state'] === 'skip') {
			if ($dry)
				$out[] = "$site: not checked, ".$c['why'];
			continue;
		}
		if ($c['state'] === 'young') {
			$out[] = "$site: the database ({$c['db']}) waits for the files ({$c['files']}), changed less than 10 minutes ago: WordPress may still do it";
			continue;
		}
		/* pending */
		if ((int)($st['files'] ?? 0) === $c['files'] && (int)($st['fails'] ?? 0) >= WP_DBUPDATE_TRIES) {
			$out[] = "$site: the database update failed ".(int)$st['fails'].' times: not tried again until the files change';
			continue;
		}
		if ($dry) {
			$out[] = "$site: the database ({$c['db']}) waits for the files ({$c['files']}): would update it";
			continue;
		}
		if (function_exists('plugin_filter') && !plugin_filter('account.active', true, $row['user']))
			continue;
		/* at most 2 WordPress jobs at a time on the server, like the auto-updates */
		$units = array();
		exec(server_sudo()."systemctl list-units 'reqad-wp-*' --state=active --no-legend --plain 2>/dev/null", $units);
		if (count(array_filter($units, 'trim')) >= 2) {
			$out[] = 'two WordPress jobs are running; the rest waits';
			break;
		}
		$r = wordpress_job_start($row, 'db', 'auto');
		$out[] = "$site: ".($r['ok'] ? "database update started ({$c['db']} -> {$c['files']})" : $r['error']);
	}
	return $out;
}

/*
 * One database update (inside the job's unit, or `reqad wordpress db-update`
 * through a job). Checked again first; then the database is saved and
 * `wp core update-db` runs as the account (again with plugins and theme off
 * when WordPress dies loading them). Result data: backup, output, nothing.
 */
function wordpress_dbupdate_job(array $row) {
	$site = $row['domain'].(trim((string)$row['path'], '/') !== '' ? '/'.trim($row['path'], '/') : '');
	$c = wordpress_dbupdate_check(array($row))[(int)$row['id']] ?? array('state' => 'skip', 'why' => 'not checked');
	if ($c['state'] === 'ok')
		return result_ok("The database of $site is already up to date.", array('nothing' => true));
	if ($c['state'] === 'newer')
		return result_error("The database of $site ({$c['db']}) is newer than its WordPress files ({$c['files']}): older files were put back. Nothing was changed.");
	if ($c['state'] === 'skip')
		return result_error("The database of $site was not updated: ".$c['why'].'.');
	$backup = wordpress_db_backup($row, $err);
	if ($backup === '')
		return result_error("The database of $site was not updated: the backup failed first. $err");
	$path = ' --path='.escapeshellarg(wordpress_docroot($row));
	$r = wordpress_cli($row, 'core update-db'.$path, 1200);
	$output = '$ wp core update-db'."\n".$r['out'];
	$safe = '';
	if ($r['rc'] !== 0 && wordpress_load_failed($r)) {
		$safe = wp_cli_error($r);
		$r = wordpress_cli($row, 'core update-db --skip-plugins --skip-themes'.$path, 1200);
		$output .= "\n\n# WordPress did not start with its plugins and theme on. Again with them off:\n".'$ wp core update-db --skip-plugins --skip-themes'."\n".$r['out'];
	}
	log_debug('[wp] database update of '.$site.' (rc '.$r['rc'].')');
	$after = wordpress_dbupdate_check(array($row))[(int)$row['id']] ?? array();
	$saved = ' The database was saved first to ~/'.substr($backup, strlen('/home/'.$row['user'].'/')).'.';
	$data = array('backup' => $backup, 'output' => $output, 'safe_mode' => $safe !== '');
	if ($r['rc'] !== 0 || ($after['state'] ?? '') !== 'ok')
		return result_error("The database update of $site failed: ".(wp_cli_error($r) ?: 'the database still waits for the files.').$saved, $data);
	plugin_hook('wordpress.updated', array('account' => $row['user'], 'domain' => $row['domain'], 'what' => 'database', 'items' => array()));
	return result_ok("The database of $site was updated for its WordPress files ({$c['db']} -> {$c['files']}).".$saved
		.($safe !== '' ? ' WordPress does not start with its plugins and theme on, so it ran with them off. Look at the site: '.$safe : ''), $data);
}

/* After a job (wordpress_job_execute()): the failure count. */
function wordpress_dbupdate_done(array $row, array $r) {
	$id = (int)$row['id'];
	if ($r['ok']) {
		wordpress_dbupdate_state_put($id, array());
		return;
	}
	$c = wordpress_dbupdate_check(array($row))[$id] ?? array();
	if (($c['state'] ?? '') === 'newer' || !isset($c['files']))
		return;
	$st = wordpress_dbupdate_state($id);
	$fails = (int)($st['files'] ?? 0) === (int)$c['files'] ? (int)($st['fails'] ?? 0) + 1 : 1;
	wordpress_dbupdate_state_put($id, array('files' => (int)$c['files'], 'fails' => $fails, 'error' => mb_substr($r['error'], 0, 500), 'at' => time()));
}

/* Health items (health_check_wordpress()): updates that failed 3 times, and databases newer than their files. */
function wordpress_dbupdate_health_items() {
	global $db;
	$items = array();
	$res = $db->query("SELECT s.name, s.value, w.id, w.user, w.domain, w.path FROM settings s JOIN wordpress w ON s.name = 'wp-db-update:' || w.id WHERE s.name LIKE 'wp-db-update:%'");
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) {
		$st = json_decode((string)$r['value'], true);
		if (!is_array($st))
			continue;
		$site = $r['domain'].($r['path'] !== '' ? '/'.trim($r['path'], '/') : '');
		if (isset($st['newer']))
			$items[] = health_item('wordpress', $r['user'], 'dbnewer:'.$site, 'warning', "The database of $site is newer than its WordPress files",
			                       "Older WordPress files were put back (database version {$st['newer']}, files {$st['files']}). Update WordPress again, or put the database back from the same time.",
			                       '/wp-toolkit/'.(int)$r['id'].'/', 'WP Toolkit');
		elseif ((int)($st['fails'] ?? 0) >= WP_DBUPDATE_TRIES)
			$items[] = health_item('wordpress', $r['user'], 'dbupdate:'.$site, 'warning', "The database update of $site failed {$st['fails']} times",
			                       'Its wp-admin pages send everyone to wp-admin/upgrade.php until it is done. '.mb_substr((string)($st['error'] ?? ''), 0, 300),
			                       '/wp-toolkit/'.(int)$r['id'].'/', 'WP Toolkit');
	}
	return $items;
}
