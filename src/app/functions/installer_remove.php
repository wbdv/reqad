<?php
/*
 * Removing an install of the app installer (app/functions/installer.php).
 *
 * installer_remove_plan() says what removing would delete and what stays
 * (GET /v1/installer/apps/{id}/remove, the 2083 dialog); installer_remove()
 * does it (DELETE /v1/installer/apps/{id}, `reqad installer remove`):
 *   - the driver's `remove` (Nextcloud: its cron job), when its files go;
 *   - the row, its update jobs and root's database dumps of it
 *     (installer_forget()), then the web server's parts: the nginx location of
 *     a folder install (wordpress_vhost_folders()), the `reqad-installer`
 *     block (installer_vhost_sync()), the page cache rules
 *     (installer_cache_sync());
 *   - files (option files, default on), AS the account (fm-helper
 *     instremove): everything in the app's folder but other sites' folders
 *     and installs inside it, the folder itself when it was the app's own,
 *     the driver's `remove_paths` (Nextcloud's data folder); a site's own
 *     folder gets the new site's welcome page back;
 *   - its database (option database, default on; only with the files): only
 *     when it is the account's own and no WordPress site or other install
 *     uses it - database_delete() drops its user with it when unused;
 *   - its backups in ~/app-backups (option backups, default on).
 * Event installer.deleted.
 */

/*
 * What removing $row deletes and keeps: rel (its folder, relative to the
 * home), folder (~/...), whole (the folder itself goes: an app in a folder
 * of its own), keep (paths in it that stay: other sites' folders and
 * installs), stays (what they are, for people), left (names at its top
 * that are not the app's: they stay), own (the app's patterns), extra (the
 * driver's other folders, relative to the home), backups (its folders in
 * app-backups),
 * database (name, own, used_by: what else uses it, '' = nothing). array(plan,
 * '') or array(null, why not). exists: its folder is there.
 */
function installer_remove_plan(array $row) {
	$a = installer_app($row['app']);
	$user = $row['account'];
	$home = '/home/'.$user;
	$doc = rtrim(wp_site_docroot($user, $row['path'], $row['domain']), '/');
	if (strpos($doc, $home.'/') !== 0)
		return array(null, 'The app\'s folder is not in the home folder.');
	$rel = substr($doc, strlen($home) + 1);
	$keep = $stays = array();
	$shared = false;
	foreach (installer_targets($user) as $t) {
		$root = rtrim($t['docroot'], '/');
		if ($root === $doc && strtolower($t['domain']) !== strtolower($row['domain']))
			$shared = true;               // another site shows this folder too
		$dirs = array($root => $t['domain']);
		foreach ($t['taken'] as $p => $what)
			if ((string)$p !== '')
				$dirs[$root.'/'.$p] = $what.' ('.$t['domain'].'/'.$p.')';
		foreach ($dirs as $d => $what)
			if ($d !== $doc && strpos($d.'/', $doc.'/') === 0 && !in_array(substr($d, strlen($doc) + 1), $keep, true)) {
				$keep[] = substr($d, strlen($doc) + 1);
				$stays[] = $what;
			}
	}
	/* names at the top of the folder that are not the app's stay (an app that shares its folder) */
	$own = $a ? (array)$a['own'] : array('*');
	$left = array();
	$l_dir = files_list($user, $rel);
	foreach ($l_dir['ok'] ? $l_dir['data']['entries'] : array() as $e) {
		$n = (string)$e['n'];
		if (in_array($n, $keep, true) || preg_match('/^\.reqad-(wp|inst)-[a-f0-9]{12}$/D', $n)
		    || ($row['path'] === '' && in_array($n, array('.well-known', 'cgi-bin'), true)))
			continue;
		$mine = false;
		foreach ($own as $pat)
			$mine = $mine || fnmatch($pat, $n);
		if (!$mine)
			$left[] = $n;
	}
	sort($left);
	$extra = array();
	if ($a && $a['remove_paths'] !== '' && function_exists($a['remove_paths']))
		foreach ((array)call_user_func($a['remove_paths'], installer_ctx($row, '', '')) as $p)
			if (is_string($p) && $p !== '' && strpos($p, '..') === false)
				$extra[] = trim($p, '/');
	$backups = array();
	$l = files_list($user, 'app-backups');
	$pre = installer_backup_prefix($row);
	foreach ($l['ok'] ? $l['data']['entries'] : array() as $e)
		if ($e['t'] === 'd' && preg_match('/^'.preg_quote($pre, '/').'-\d{8}-\d{6}$/D', $e['n']))
			$backups[] = 'app-backups/'.$e['n'];
	sort($backups);
	$name = (string)$row['db_name'];
	$used = '';
	if ($name !== '') {
		foreach (installer_rows('db_name = :n AND id != :id', array(':n' => $name, ':id' => (int)$row['id'])) as $o)
			$used = installer_app($o['app'])['name'] ?? $o['app'];
		$wp = wordpress_databases($user);
		if ($used === '' && $wp['ok'] && !empty($wp['data'][$name]))
			$used = 'WordPress ('.$wp['data'][$name][0]['domain'].')';
	}
	return array(array('rel' => $rel, 'folder' => '~/'.$rel, 'exists' => !empty($l_dir['ok']), 'whole' => trim((string)$row['path'], '/') !== '' && !$shared && !$keep && !$left,
	                   'keep' => $keep, 'stays' => $stays, 'left' => $left, 'own' => $own, 'extra' => $extra, 'backups' => $backups,
	                   'database' => array('name' => $name, 'own' => $name !== '' && database_owner($name) === $user, 'used_by' => $used)), '');
}

/* What a page shows of the plan (paths as ~/...). */
function installer_remove_preview($id) {
	$row = installer_get($id);
	if (!$row)
		return result_error("No installed app '$id'.");
	list($p, $err) = installer_remove_plan($row);
	if (!$p)
		return result_error($err);
	$tilde = function ($x) { return '~/'.$x; };
	return result_ok('', array('id' => (int)$row['id'], 'folder' => $p['folder'], 'whole' => $p['whole'], 'stays' => $p['stays'], 'left' => $p['left'],
	                           'extra' => array_map($tilde, $p['extra']), 'backups' => array_map($tilde, $p['backups']),
	                           'database' => $p['database'], 'running' => installer_unit_active($row['id'])));
}

/* Rows gone (removed, their site or account deleted): their update jobs and
   root's database dumps of them go too. */
function installer_forget(array $ids) {
	global $db;
	foreach ($ids as $id) {
		$id = (int)$id;
		if ($id < 1)
			continue;
		if (installer_jobs_ready())
			$db->exec('DELETE FROM app_install_jobs WHERE install_id = '.$id);
		$dir = INSTALLER_DB_BACKUPS.'/'.$id;
		exec(server_sudo().'rm -rf -- '.escapeshellarg($dir).' 2>&1');
	}
}

/*
 * Remove install $id. $o: files, database, backups (each default true; the
 * database goes only with the files). result_ok with the warnings of what
 * could not be deleted.
 */
function installer_remove($id, array $o = array()) {
	global $db, $ini;
	$row = installer_get($id);
	if (!$row)
		return result_error("No installed app '$id'.");
	$a = installer_app($row['app']);
	$name = $a ? $a['name'] : $row['app'];
	$user = $row['account'];
	$site = $row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '');
	$want = function ($k) use ($o) { return !array_key_exists($k, $o) || !empty($o[$k]); };
	$files = $want('files');
	$database = $want('database') && $files;
	$backups = $want('backups');
	if (installer_unit_active($row['id']))
		return result_error("$name at $site is being updated right now. Remove it once that is done.");
	list($p, $err) = installer_remove_plan($row);
	if (!$p)
		return result_error($err);
	$warn = array();

	if ($files && $a && $a['remove'] !== '' && function_exists($a['remove'])) {
		$php = wp_site_php_version($ini, $row['domain']);
		$bin = preg_match('/^\d\.\d+$/', (string)$php) ? installer_php_bin($php) : '';
		$warn = array_merge($warn, (array)call_user_func($a['remove'], installer_ctx($row, (string)$php, $bin)));
	}

	/* out of the list first: the web server's parts are written from it */
	$st = $db->prepare('DELETE FROM app_installs WHERE id = :id');
	$st->bindValue(':id', (int)$row['id'], SQLITE3_INTEGER);
	if (!$st->execute())
		return result_error('The app could not be taken out of the list: '.$db->lastErrorMsg());
	installer_forget(array($row['id']));
	if (web_php_server($ini) === 'nginx' && $row['path'] !== '' && ($e = wordpress_vhost_folders($user, $row['domain'])) !== '')
		$warn[] = 'The web server\'s location for '.$site.' could not be taken out: '.$e;
	if ($a && $a['vhost'] !== '' && ($e = installer_vhost_sync($user, $row['domain'])) !== '')
		$warn[] = 'The web server settings '.$name.' needed could not be taken out of '.$row['domain'].': '.$e;
	if (($e = installer_cache_sync($row['domain'])) !== '')
		$warn[] = 'The page cache of '.$row['domain'].' could not be told: '.$e;

	$also = array_merge($files ? $p['extra'] : array(), $backups ? $p['backups'] : array());
	if ($files || $also) {
		$req = array('verb' => 'instremove', 'path' => '', 'also' => $also);
		if ($files && $p['exists'])
			$req = array('path' => $p['rel'], 'keep' => $p['keep'], 'own' => $p['own'], 'site' => $row['path'] === '', 'whole' => $p['whole']) + $req;
		$r = files_run($user, $req, null, null, 900);
		if (empty($r['ok']))
			$warn[] = 'Its files could not be deleted: '.files_result($r)['error'];
		elseif (!empty($r['errors']))
			$warn[] = 'Some of its files could not be deleted: ~/'.implode(', ~/', array_map(function ($x) use ($p, $also) {
				return in_array($x, $also, true) ? $x : $p['rel'].'/'.$x;
			}, $r['errors'])).'.';
		/* a site's own folder: the welcome page a new site starts with */
		if ($files && $row['path'] === '' && !empty($r['ok']) && empty($r['errors'])) {
			$l = files_list($user, $p['rel']);
			$names = $l['ok'] ? array_column($l['data']['entries'], 'n') : array('index.php');
			if (!array_intersect($names, array('index.php', 'index.html', 'index.htm'))
			    && ($tpl = @file_get_contents(_PATH.'/scripts/templates/default-template.html')) !== false)
				files_save($user, $p['rel'].'/index.php', $tpl, null, true);
		}
	}

	$dbn = $p['database']['name'];
	$db_gone = false;
	if ($database && $dbn !== '') {
		if (!$p['database']['own'])
			$warn[] = 'Its database '.$dbn.' was kept: it is not one of the account\'s databases.';
		elseif ($p['database']['used_by'] !== '')
			$warn[] = 'Its database '.$dbn.' was kept: '.$p['database']['used_by'].' uses it.';
		elseif (in_array($dbn, mysql_rows('SHOW DATABASES'), true)) {
			$d = database_delete($dbn);
			if (!$d['ok'])
				$warn[] = 'Its database '.$dbn.' could not be deleted: '.$d['error'];
			else
				$db_gone = true;
		}
	}

	log_debug('[installer] '.auth_user().' removed '.$name.' '.$row['version'].' from '.$site.' (files '.($files ? 'deleted' : 'kept')
	          .', database '.($db_gone ? 'deleted' : 'kept').')');
	plugin_hook('installer.deleted', array('account' => $user, 'app' => $row['app'], 'id' => (int)$row['id'], 'domain' => $row['domain'],
	                                       'path' => $row['path'], 'files' => $files, 'database' => $db_gone ? $dbn : ''));
	health_run($db, array('installer'));
	$msg = !$files ? $name.' is out of the list. Its files in '.$p['folder'].($dbn !== '' ? ' and its database '.$dbn : '').' stay.'
	               : $name.' is removed from '.$site.'.'.($row['path'] !== '' && ($p['left'] || $p['keep'])
	                 ? ' Its folder '.$p['folder'].' stays, with '.($p['keep'] ? 'the sites and apps inside it' : 'the files in it that were not '.$name.'\'s').'.' : '');
	return result_ok($msg, array('id' => (int)$row['id'], 'files' => $files, 'database' => $db_gone), $warn);
}
