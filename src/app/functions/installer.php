<?php
/*
 * App installer: ready-made PHP apps (Joomla first; Drupal and Nextcloud
 * next) put into a site of an account the way wordpress_install() puts
 * WordPress there. Plan and steps: .claude/plans/app-installer.md.
 *
 * - The apps and what each needs: installer_apps(), one file per app in
 *   app/installer/<app>.php (installer_def_<app>() + how to run the app's own
 *   installer, read its version, ...). A new app = a new file there + its
 *   versions in the catalog.
 * - The versions offered: installer_catalog() - app/installer/catalog.json,
 *   or the copy the reqad-installer-catalog rpm ships in INSTALLER_CATALOG_PKG
 *   (per app, the file with the newer "updated" wins), so new releases and
 *   security fixes go out without a core release.
 * - Packages: downloaded once into INSTALLER_CACHE (outside every home) and
 *   checked against the catalog's sha256. Everything in the home folder is
 *   then done AS the account: fm-helper wpprep (the folder checked, a hidden
 *   stage .reqad-inst-<hex> made), instunpack (the package streamed in on
 *   stdin, unpacked), the app's own installer run with the site's PHP through
 *   `sudo -u <account>` (installer_php(): the arguments - passwords too -
 *   reach it on stdin, never on a command line), then wpplace moves it in.
 *   Anything that fails takes back what was made (folders, database).
 * - What is installed: table app_installs (db 1059), one row per install;
 *   scope type 'app_install', limit resource 'app_install', event
 *   installer.created. Installs in a folder of an nginx site get their own
 *   location from wordpress_vhost_folders() (installer_folder_paths()).
 */

const INSTALLER_CACHE = '/var/cache/reqad-installer';
const INSTALLER_CATALOG_PKG = '/usr/share/reqad/installer/catalog.json';

foreach (glob(__DIR__.'/../installer/*.php') ?: array() as $installer_app_file)
	require_once $installer_app_file;
unset($installer_app_file);

/*
 * The apps: id => name, category, summary, home (the app's site), admin (its
 * dashboard under the install's address), db_prefix (the account's new
 * database is <account>_<db_prefix>[N]), php_ext (PHP extensions it cannot
 * run without), pw_min (its own shortest admin password), admin_name (its
 * installer takes a display name for the administrator), where (any = the
 * site or a folder of it, root = only a site's own folder), strip (the one
 * folder its package keeps everything in; {version} = the version's
 * number), strip_drop (true: the package has more beside that folder, left
 * out), pw_max (its own longest admin password, 0 = no limit), user_len
 * (array(shortest, longest) admin user name it takes; empty = any), and its
 * functions: install (runs its installer in the stage),
 * undo (takes back what install made outside the stage, when a later step
 * fails), after (once in place: warnings), version (reads the installed
 * version), vhost (the lines the site's front web server needs at the top
 * of its server for an install - (array $row, $front, $php) => lines or '',
 * $front / $php = web_front() / web_php_server(): 'nginx' | 'httpd'; the
 * block installer_vhost_sync() writes). nested (default true): other installs
 * may go into folders of it; false = its folder holds nothing but itself
 * (Nextcloud: its updater stops on files it does not know). Updates
 * (installer_update.php): update_sync (how the new version is copied over:
 * exclude = paths never touched, replace = folders made exactly like the
 * release's, delete = the whole folder made like it, keep_extra = folders
 * whose entries the release lacks stay), update_skip (paths left out of the
 * backup: uploads and caches the update never touches), update_check
 * (($from, $to) => '' or why that step cannot be taken), update_before /
 * update_run / update_restored (($ctx) => '' or the error: before the
 * backup, after the new files are in place, after a rollback). Removing
 * (installer_remove.php): own (the names at the top of its folder that are
 * the app's, fnmatch patterns; default '*' = all - other names stay when it
 * is removed), remove_paths (($ctx) => more folders of it, relative to the
 * home, deleted with its files), remove (($ctx) => warnings: what it made
 * elsewhere taken back, before its files go). moved (($ctx) => warnings: an
 * install that came back from a backup or from another server, its files
 * and database in place, fitted to this server's web server and PHP;
 * installer_import()). Found in the sites (installer_scan()): markers (files
 * all there in its folder, relative to it), skip (its own folders, never
 * looked into for other installs), adopt (($user, $rel_doc) => db_name,
 * db_user, db_host, title as its settings name them - read, never run - or
 * why: why the app installer cannot look after it). inner (the name of a
 * second archive inside the package that holds the app - PrestaShop's
 * prestashop.zip -; the rest of the package is left out), login ('user', or
 * 'email': its administrator signs in with the email address, so the forms
 * ask no user name and admin_user is the address), admin_dir (($user,
 * $rel_doc) => its dashboard's folder as it is named now, 'admin123abc/', or
 * '' = admin; kept in app_installs.admin_path for the dashboard link and
 * the vhost lines), update_files (default true: the engine copies the new
 * version over the app by update_sync; false = update_run does that itself,
 * with $ctx['package'] = the checked package and $ctx['files'] = its other
 * checked files from the catalog, name => path, both root's).
 */
function installer_apps() {
	static $apps = null;
	if ($apps !== null)
		return $apps;
	$apps = array();
	foreach (glob(__DIR__.'/../installer/*.php') ?: array() as $f) {
		$id = basename($f, '.php');
		$fn = 'installer_def_'.$id;
		if (preg_match('/^[a-z][a-z0-9]{1,30}$/', $id) && function_exists($fn))
			$apps[$id] = array('id' => $id) + $fn() + array('category' => 'other', 'summary' => '', 'home' => '', 'admin' => '',
			              'db_prefix' => $id, 'php_ext' => array(), 'pw_min' => 0, 'where' => 'any', 'strip' => '',
			              'install' => '', 'after' => '', 'version' => '', 'undo' => '', 'vhost' => '', 'admin_name' => false,
			              'nested' => true, 'update_sync' => array(), 'update_skip' => array(), 'update_check' => '',
			              'update_before' => '', 'update_run' => '', 'update_restored' => '',
			              'own' => array('*'), 'remove_paths' => '', 'remove' => '', 'moved' => '',
			              'markers' => array(), 'skip' => array(), 'adopt' => '', 'strip_drop' => false, 'pw_max' => 0, 'user_len' => array(),
			              'inner' => '', 'login' => 'user', 'admin_dir' => '', 'update_files' => true);
	}
	ksort($apps);
	return $apps;
}

function installer_app($id) {
	return installer_apps()[(string)$id] ?? null;
}

/*
 * The admin's switches (2087 App Installer, `reqad installer settings`): the
 * app installer for accounts (setting installer-enabled, default on) and
 * the apps it offers (installer-apps-off: the ids it leaves out). They stop
 * new installs only; installs already made keep their updates and removal.
 */
function installer_enabled() {
	return setting_get('installer-enabled', '1') !== '0';
}

/* The server's switch above that one: app_installer=0 in server-software.ini (on
   when missing) takes the app installer away everywhere - 2087's page, the API
   and MCP routes, the CLI, the daily check, the health check and both pages of
   2083 - like wptoolkit=0 does the WordPress Toolkit. Apps already in the sites
   keep running; their list still travels with backups and transfers, and their
   web server blocks are still written, so turning it on again finds them. */
function installer_available() {
	global $ini;
	return feature_enabled(is_array($ini) ? $ini : array(), 'app_installer');
}

function installer_apps_off() {
	$out = array();
	foreach (explode(',', setting_get('installer-apps-off')) as $id)
		if (preg_match('/^[a-z][a-z0-9]{1,30}$/', $id = trim($id)))
			$out[] = $id;
	return $out;
}

/* '' when new installs of $app_id may be made, else why not. Both switches
   are about accounts: the server's admin ($admin: 2087's App Installer, root's
   CLI, a server API token) installs any app the catalog has. */
function installer_offered($app_id, $admin = false) {
	if (!installer_available())
		return 'The app installer is turned off on this server (app_installer=0 in server-software.ini).';
	if ($admin)
		return '';
	if (!installer_enabled())
		return 'The app installer is turned off on this server.';
	$a = installer_app($app_id);
	if ($a && in_array($a['id'], installer_apps_off(), true))
		return $a['name'].' is not offered on this server.';
	return '';
}

/* Save the switches: $on (null = kept), $off (app ids, null = kept). */
function installer_settings_set($on = null, array $off = null) {
	if ($on !== null)
		setting_put('installer-enabled', $on ? '1' : '0');
	if ($off !== null) {
		$off = array_values(array_intersect(array_keys(installer_apps()), array_map('strval', $off)));
		setting_put('installer-apps-off', implode(',', $off));
	}
	log_debug('[installer] '.auth_user().' set the app installer '.(installer_enabled() ? 'on' : 'off')
	          .', apps left out: '.(installer_apps_off() ? implode(', ', installer_apps_off()) : 'none'));
	return result_ok('The app installer is '.(installer_enabled() ? 'on' : 'off').' for accounts'
	                 .(installer_apps_off() ? ', without '.implode(', ', array_map(function ($id) { return installer_app($id)['name'] ?? $id; }, installer_apps_off())) : '').'.',
	                 array('enabled' => installer_enabled(), 'apps_off' => installer_apps_off()));
}

/* Category ids -> what the catalog shows */
function installer_categories() {
	return array('cms' => 'Websites and blogs', 'shop' => 'Online shops', 'files' => 'Files and collaboration',
	             'forum' => 'Forums', 'other' => 'Other');
}

/*
 * The versions offered, app => newest first: version, php_min, php_max ('' =
 * no limit), php_rec (the PHP its makers recommend, '' = not said),
 * released, url, sha256. Only well-formed entries of apps this
 * core knows.
 */
function installer_catalog() {
	static $cat = null;
	if ($cat !== null)
		return $cat;
	$files = array();
	foreach (array(INSTALLER_CATALOG_PKG, __DIR__.'/../installer/catalog.json') as $f) {
		$j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
		if (is_array($j) && is_array($j['apps'] ?? null))
			$files[] = $j;
	}
	$cat = $when = array();
	foreach ($files as $j)
		foreach ($j['apps'] as $id => $versions) {
			if (!installer_app($id) || !is_array($versions) || (isset($when[$id]) && strcmp((string)$j['updated'], $when[$id]) <= 0))
				continue;
			$ok = array();
			foreach ($versions as $v)
				if (is_array($v) && preg_match('/^\d+(\.\d+){1,3}$/', (string)($v['version'] ?? ''))
				    && preg_match('#^https://[A-Za-z0-9.-]+/\S+\.(zip|tar\.gz|tgz|tar\.bz2|tar\.xz)$#', (string)($v['url'] ?? ''))
				    && preg_match('/^[a-f0-9]{64}$/', (string)($v['sha256'] ?? ''))) {
					/* more files an app's update needs beside its package (PrestaShop: the release's
					   checksum list and its makers' update tool), each checked like the package */
					$more = array();
					foreach (is_array($v['files'] ?? null) ? $v['files'] : array() as $n => $f)
						if (preg_match('/^[a-z][a-z0-9]{0,30}$/', (string)$n) && is_array($f)
						    && preg_match('#^https://[A-Za-z0-9.-]+/\S+\.(zip|xml)$#', (string)($f['url'] ?? ''))
						    && preg_match('/^[a-f0-9]{64}$/', (string)($f['sha256'] ?? '')))
							$more[$n] = array('url' => $f['url'], 'sha256' => $f['sha256'], 'version' => (string)($f['version'] ?? ''));
					$ok[] = array('version' => $v['version'], 'php_min' => (string)($v['php_min'] ?? ''), 'php_max' => (string)($v['php_max'] ?? ''),
					              'php_rec' => (string)($v['php_rec'] ?? ''), 'released' => (string)($v['released'] ?? ''),
					              'url' => $v['url'], 'sha256' => $v['sha256'], 'files' => $more);
				}
			usort($ok, function ($a, $b) { return version_compare($b['version'], $a['version']); });
			if ($ok) {
				$cat[$id] = $ok;
				$when[$id] = (string)$j['updated'];
			}
		}
	return $cat;
}

/* The newest version of $app that runs on PHP $php (major.minor), or null. */
function installer_version_for($app, $php) {
	foreach (installer_catalog()[$app] ?? array() as $v)
		if (($v['php_min'] === '' || version_compare($php, $v['php_min'], '>='))
		    && ($v['php_max'] === '' || version_compare($php, $v['php_max'], '<=')))
			return $v;
	return null;
}

/* The lowest PHP any offered version of $app needs ('' = unknown). */
function installer_php_min($app) {
	$min = '';
	foreach (installer_catalog()[$app] ?? array() as $v)
		if ($v['php_min'] !== '' && ($min === '' || version_compare($v['php_min'], $min, '<')))
			$min = $v['php_min'];
	return $min;
}

/* The apps for a catalog page: id, name, category, summary, home, admin
   (its dashboard's path), where (any | root), version, released, php_min
   php_max and php_rec of the newest version offered, versions (each offered
   version: version, released, php_min, php_max, php_rec),
   php_lowest (the lowest PHP any version runs on), logo (installer_logo()),
   offered (the admin has not left it out: installer_apps_off()). */
function installer_catalog_list() {
	$out = array();
	foreach (installer_apps() as $id => $a) {
		$v = installer_catalog()[$id][0] ?? null;
		if (!$v)
			continue;
		$versions = array();
		foreach (installer_catalog()[$id] as $x)
			$versions[] = array('version' => $x['version'], 'released' => $x['released'], 'php_min' => $x['php_min'], 'php_max' => $x['php_max'],
			                    'php_rec' => $x['php_rec']);
		$out[] = array('id' => $id, 'name' => $a['name'], 'category' => $a['category'], 'summary' => $a['summary'],
		               'home' => $a['home'], 'admin' => $a['admin'], 'where' => $a['where'], 'admin_name' => (bool)$a['admin_name'],
		               'login' => $a['login'] === 'email' ? 'email' : 'user',
		               'version' => $v['version'],
		               'released' => $v['released'], 'php_min' => $v['php_min'], 'php_max' => $v['php_max'], 'php_rec' => $v['php_rec'],
		               'versions' => $versions,
		               'php_lowest' => installer_php_min($id), 'logo' => installer_logo($id),
		               'offered' => !in_array($id, installer_apps_off(), true));
	}
	return $out;
}

/*
 * WordPress as the catalog shows it, or null while the WordPress Toolkit is
 * off: it has its own installer (wordpress_install()), so it is not one of
 * installer_apps() and POST /v1/installer/apps does not take it - the
 * catalog only points there. version = the newest release wordpress.org's
 * stable-check calls latest (wp_stable_versions()' cache, read as it is: a
 * page never waits for wordpress.org), '' before it was ever fetched;
 * released = its date (wordpress_latest_release()) once it is known.
 */
function installer_wordpress_entry() {
	global $ini;
	if (!feature_enabled($ini, 'wptoolkit') || !function_exists('wordpress_install'))
		return null;
	$f = _PATH.'/wptoolkit/stable-check.json';
	$map = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
	$latest = '';
	foreach (is_array($map) ? $map : array() as $v => $st)
		if ($st === 'latest' && preg_match('/^\d+(\.\d+){1,3}$/', (string)$v) && ($latest === '' || version_compare((string)$v, $latest, '>')))
			$latest = (string)$v;
	list($rv, $rdate) = wordpress_latest_release();
	return array('id' => 'wordpress', 'name' => 'WordPress', 'category' => 'cms',
	             'summary' => 'Websites, blogs and online shops, with the largest choice of themes and plugins.',
	             'home' => 'https://wordpress.org/', 'version' => $latest, 'released' => $rv === $latest ? $rdate : '',
	             'php_min' => wordpress_min_php(), 'php_rec' => wordpress_php_recommended(), 'logo' => installer_logo('wordpress'));
}

/* An app's logo as a data: address ('' = none): app/installer/<id>.svg, the
   app's own brand mark from its package. Shown only in <img> (a data: SVG
   there runs nothing), never put into a page as markup. */
function installer_logo($id) {
	static $memo = array();
	$id = (string)$id;
	if (!isset($memo[$id])) {
		$f = __DIR__.'/../installer/'.$id.'.svg';
		$svg = preg_match('/^[a-z][a-z0-9]{1,30}$/', $id) && is_file($f) && filesize($f) < 65536 ? (string)file_get_contents($f) : '';
		$memo[$id] = $svg !== '' ? 'data:image/svg+xml;base64,'.base64_encode($svg) : '';
	}
	return $memo[$id];
}

/* The command-line PHP of a site's version ("8.3"), '' when it is not there. */
function installer_php_bin($version) {
	global $ini;
	if (!preg_match('/^\d\.\d+$/', (string)$version))
		return '';
	$bin = $version === (string)($ini['php'] ?? '') ? '/usr/bin/php' : '/opt/remi/php'.str_replace('.', '', $version).'/root/usr/bin/php';
	return is_file($bin) ? $bin : '';
}

/* The extensions a PHP binary has (lowercase), from `php -m`. */
function installer_php_modules($bin) {
	static $cache = array();
	if (!isset($cache[$bin])) {
		$out = (string)shell_exec(escapeshellarg($bin).' -m 2>/dev/null');
		$cache[$bin] = array_values(array_filter(array_map(function ($l) { return strtolower(trim($l)); }, explode("\n", $out)),
		                                         function ($l) { return $l !== '' && $l[0] !== '['; }));
	}
	return $cache[$bin];
}

/*
 * Run a PHP script of an app AS the account, with the site's PHP: $argv
 * (the script first) goes to a small launcher on stdin, which hands it to the
 * script as its own $argv / $_SERVER['argv'] - so passwords for the app's
 * installer never show on a command line. array(rc, output).
 */
function installer_php($user, $bin, array $argv, $timeout = 300, array $ini_extra = array()) {
	$launch = '$a = json_decode((string)fgets(STDIN), true);'
		.' if (!is_array($a) || !$a || !is_string($a[0]) || !is_file($a[0])) { fwrite(STDERR, "launcher: no script\n"); exit(97); }'
		.' $_SERVER["argv"] = $GLOBALS["argv"] = $argv = array_values($a); $_SERVER["argc"] = $GLOBALS["argc"] = $argc = count($a);'
		.' $_SERVER["SCRIPT_NAME"] = $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $a[0];'
		.' chdir(dirname($a[0])); unset($a); require $argv[0];';
	$more = '';
	foreach ($ini_extra as $d)
		if (preg_match('/^[a-z0-9_.]+=[A-Za-z0-9_.-]*$/', (string)$d))
			$more .= ' -d '.escapeshellarg($d);
	$cmd = 'timeout -k 10 '.(int)$timeout.' sudo -n -u '.escapeshellarg($user).' '.escapeshellarg($bin)
		.' -d memory_limit=512M -d max_execution_time=0 -d display_errors=stderr'.$more.' -r '.escapeshellarg($launch).' 2>&1';
	$p = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $pipes);
	if (!is_resource($p))
		return array(255, 'PHP could not be started.');
	fwrite($pipes[0], json_encode(array_values($argv), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
	fclose($pipes[0]);
	$out = (string)stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$rc = proc_close($p);
	/* colours and the console's box drawing, for a message people read */
	$out = preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $out);
	return array($rc, rtrim($out));
}

/* The last lines of an app's output worth showing, without passwords. */
/*
 * Run PHP code as the account in ~/$dir_rel (the stage, or an install's
 * folder) with the site's PHP: the code is saved there as a hidden file
 * (as the account), run through installer_php() with $args as its argv[1..]
 * (on stdin, never on a command line), and deleted. For apps whose own
 * installer is a PHP function, not a command. array(rc, output).
 */
function installer_php_code($user, $bin, $dir_rel, $code, array $args = array(), $timeout = 300) {
	$rel = trim((string)$dir_rel, '/').'/.reqad-run-'.bin2hex(random_bytes(6)).'.php';
	$w = files_save($user, $rel, $code, null, true);
	if (!$w['ok'])
		return array(255, 'The setup script could not be written: '.$w['error']);
	files_chmod($user, $rel, '0600');
	$r = installer_php($user, $bin, array_merge(array('/home/'.$user.'/'.$rel), array_values($args)), $timeout);
	files_run($user, array('verb' => 'delete', 'paths' => array($rel)), null, null, 60);
	return $r;
}

/*
 * An app's .htaccess (~/$rel) made fit for the sites' AllowOverride, which
 * lets Options take only Indexes, MultiViews, SymLinksIfOwnerMatch and
 * IncludesNOEXEC - any other answers every request under the file with 500:
 * FollowSymLinks becomes SymLinksIfOwnerMatch, ExecCGI and Includes are
 * left out (the apps only ever turn those off, and the server never turns
 * them on). Written as the account; $mode: the file's mode afterwards, for
 * one the app keeps read-only. '' or the error (no file = '').
 */
function installer_htaccess_fit($user, $rel, $mode = '') {
	$r = files_read($user, $rel);
	if (!$r['ok'])
		return '';
	$old = (string)$r['data']['content'];
	$new = preg_replace_callback('/^([ \t]*Options[ \t]+)([^\n]*)$/mi', function ($m) {
		$keep = array();
		foreach (preg_split('/\s+/', trim($m[2])) as $o) {
			if (preg_match('/^([+-]?)FollowSymlinks$/i', $o, $x))
				$o = $x[1].'SymLinksIfOwnerMatch';
			elseif (preg_match('/^[+-]?(?:ExecCGI|Includes)$/i', $o))
				continue;
			$keep[] = $o;
		}
		return $keep ? $m[1].implode(' ', $keep) : '# (reqad-installer) '.trim($m[0]);
	}, $old);
	if ($new === $old)
		return '';
	/* a file the app made read-only ($mode = what it gets back, e.g. 0444) */
	if ($mode !== '')
		files_chmod($user, $rel, '0644');
	$w = files_save($user, $rel, $new, $r['data']['mtime'], false, true);
	if ($mode !== '')
		files_chmod($user, $rel, $mode);
	return $w['ok'] ? '' : $w['error'];
}

function installer_output_tail($out, array $secrets = array(), $lines = 6) {
	foreach ($secrets as $s)
		if ((string)$s !== '')
			$out = str_replace((string)$s, '********', $out);
	$keep = array();
	foreach (explode("\n", (string)$out) as $l) {
		$l = trim($l, " \t\r-=!*[]");
		if ($l !== '' && !preg_match('/^(OK|Checking|Collecting|Validating|Creating|Writing|Deleting)\b.*(\.\.\.|OK)$/', $l))
			$keep[] = $l;
	}
	$t = implode(' ', array_slice($keep, -$lines));
	return $t !== '' ? mb_substr($t, 0, 600) : 'no output';
}

/* ---- packages ------------------------------------------------------------------ */

/* "zip" | "tgz" | "tbz" | "txz" of a package address */
function installer_pkg_kind($url) {
	$u = strtolower((string)$url);
	foreach (array('.zip' => 'zip', '.tar.gz' => 'tgz', '.tgz' => 'tgz', '.tar.bz2' => 'tbz', '.tar.xz' => 'txz') as $ext => $k)
		if (substr($u, -strlen($ext)) === $ext)
			return $k;
	return '';
}

/*
 * The package of a version, downloaded into INSTALLER_CACHE when it is not
 * there yet and checked against its sha256: array(path, '') or array('', why
 * not). The cache belongs to the panel's user (root makes it), so the panel,
 * the CLI and the account panel's broker share it; accounts cannot read it.
 */
function installer_fetch($app, array $v) {
	$kind = installer_pkg_kind($v['url']);
	if ($kind === '' || !preg_match('/^[a-z0-9]+$/', $app) || !preg_match('/^[a-f0-9]{64}$/', $v['sha256']))
		return array('', 'The catalog entry is not valid.');
	return installer_download($app, $app.'-'.$v['version'].'.'.$kind, $v['url'], $v['sha256']);
}

/* The other files of a catalog version ($v['files']): array(name => path, '') or array(null, why). */
function installer_fetch_files($app, array $v) {
	$out = array();
	foreach ((array)($v['files'] ?? array()) as $n => $f) {
		$ext = substr((string)$f['url'], -3) === 'xml' ? 'xml' : 'zip';
		list($file, $err) = installer_download($app, $app.'-'.$v['version'].'-'.$n.($f['version'] !== '' ? '-'.preg_replace('/[^0-9A-Za-z.-]/', '', $f['version']) : '').'.'.$ext,
		                                       $f['url'], $f['sha256']);
		if ($file === '')
			return array(null, $err);
		$out[$n] = $file;
	}
	return array($out, '');
}

/* $url into the download cache as $name, checked against $sha256: array(path, '') or array('', why). */
function installer_download($app, $name, $url, $sha256) {
	if (!preg_match('/^[a-z0-9]+-[A-Za-z0-9.-]+$/', $name) || !preg_match('/^[a-f0-9]{64}$/', $sha256))
		return array('', 'The catalog entry is not valid.');
	if (!is_dir(INSTALLER_CACHE))
		shell_exec('sudo -n /usr/bin/install -d -o reqad -g reqad -m 0750 '.escapeshellarg(INSTALLER_CACHE).' 2>&1');
	$file = INSTALLER_CACHE.'/'.$name;
	$v = array('url' => $url, 'sha256' => $sha256);
	if (is_file($file) && hash_file('sha256', $file) === $v['sha256'])
		return array($file, '');
	if (!is_dir(INSTALLER_CACHE) || !is_writable(INSTALLER_CACHE))
		return array('', 'The download folder '.INSTALLER_CACHE.' cannot be written.');
	$tmp = INSTALLER_CACHE.'/.dl-'.bin2hex(random_bytes(6));
	$out = (string)shell_exec('curl -fsSL --proto =https --proto-redir =https --max-time 600 --max-filesize 1073741824 -o '
		.escapeshellarg($tmp).' '.escapeshellarg($v['url']).' 2>&1; echo "|rc:$?"');
	$rc = (int)substr($out, strrpos($out, '|rc:') + 4);
	if ($rc !== 0 || !is_file($tmp)) {
		@unlink($tmp);
		return array('', 'The package could not be downloaded from '.parse_url($v['url'], PHP_URL_HOST).': '.trim(substr($out, 0, strrpos($out, '|rc:'))));
	}
	if (hash_file('sha256', $tmp) !== $v['sha256']) {
		@unlink($tmp);
		log_debug('[installer] '.$v['url'].': sha256 differs from the catalog');
		return array('', 'The downloaded package is not the one expected (its checksum differs). Nothing was installed.');
	}
	@chmod($tmp, 0644);              // the folder (0750, the panel's user) keeps accounts out
	if (!@rename($tmp, $file)) {
		@unlink($tmp);
		return array('', 'The package could not be stored.');
	}
	/* older versions of the same app are not needed any more */
	foreach (glob(INSTALLER_CACHE.'/'.$app.'-*') ?: array() as $old)
		if ($old !== $file && filemtime($old) < time() - 30 * 86400)
			@unlink($old);
	return array($file, '');
}

/* ---- the inventory --------------------------------------------------------------- */

function installer_rows($where = '', array $bind = array()) {
	global $db;
	$out = array();
	$stmt = @$db->prepare('SELECT * FROM app_installs'.($where !== '' ? ' WHERE '.$where : '').' ORDER BY domain, path');
	if (!$stmt)
		return $out;           // before db 1059
	foreach ($bind as $k => $v)
		$stmt->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
	$res = $stmt->execute();
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		$out[] = $r;
	return $out;
}

/* One install by id, or null. */
function installer_get($id) {
	if (!ctype_digit((string)$id))
		return null;
	return installer_rows('id = :id', array(':id' => (int)$id))[0] ?? null;
}

/* What the list shows of a row: id, account, app, name, domain, path, url,
   admin_url, version, latest (the newest version offered for the site's
   PHP), update (latest is newer), update_why ('' or why this panel cannot
   take that step), php, created, auto_update (off|minor|all), auto_fails,
   checked (epoch of the daily check), job (the newest update job: running,
   or ended in the last day; installer_job_public()). */
function installer_public(array $r) {
	global $ini;
	$a = installer_app($r['app']);
	$path = trim((string)$r['path'], '/');
	$c = function_exists('domain_cert') ? domain_cert($r['domain']) : null;
	$url = ($c ? 'https' : 'http').'://'.$r['domain'].'/'.($path !== '' ? $path.'/' : '');
	$php = wp_site_php_version($ini, $r['domain']);
	$v = preg_match('/^\d\.\d+$/', (string)$php) ? installer_version_for($r['app'], $php) : null;
	$latest = $v ? $v['version'] : '';
	$out = array('id' => (int)$r['id'], 'account' => $r['account'], 'app' => $r['app'], 'name' => $a ? $a['name'] : $r['app'],
	             'domain' => $r['domain'], 'path' => $path, 'url' => $url,
	             'admin_url' => $url.((string)($r['admin_path'] ?? '') !== '' ? $r['admin_path'] : ($a ? $a['admin'] : '')),
	             'title' => (string)$r['title'], 'version' => (string)$r['version'], 'latest' => $latest,
	             'update' => $latest !== '' && $r['version'] !== '' && version_compare($latest, $r['version'], '>'),
	             'update_why' => '', 'php' => (string)$php, 'database' => (string)$r['db_name'], 'admin_user' => (string)$r['admin_user'],
	             'created' => (string)$r['created'], 'auto_update' => (string)($r['auto_update'] ?? 'off'),
	             'auto_fails' => (int)($r['auto_fails'] ?? 0), 'checked' => (int)($r['checked'] ?? 0), 'job' => null);
	if ($out['update'] && $a && $a['update_check'] !== '' && function_exists($a['update_check']))
		$out['update_why'] = (string)call_user_func($a['update_check'], $r['version'], $latest);
	if ($out['update'] && $a && ($a['update_run'] === '' || !function_exists($a['update_run'])))
		$out['update_why'] = $a['name'].' cannot be updated from this panel yet.';
	elseif ($out['update'] && $a && (string)$r['db_name'] === '')
		$out['update_why'] = installer_no_db_why($a['name']);
	if (function_exists('installer_job_latest') && ($j = installer_job_latest($r['id'])))
		$out['job'] = installer_job_public($j);
	return $out;
}

/* Why an install without a database in the list (found in a site, its
   database not one of the account's here) is not updated from the panel. */
function installer_no_db_why($name) {
	return $name.'\'s database is not one of this account\'s databases on this server, so the panel cannot save it before an update: update it from its own dashboard.';
}

/* The installs ($account '' = every account), as installer_public(). */
function installer_list($account = '') {
	$rows = $account !== '' ? installer_rows('account = :a', array(':a' => (string)$account)) : installer_rows();
	return array_map('installer_public', $rows);
}

/* Folders of $domain holding an install (not the site itself): nginx gives
   each its own location (wordpress_vhost_folders()). */
function installer_folder_paths($user, $domain) {
	$out = array();
	foreach (installer_rows('account = :a AND domain = :d', array(':a' => (string)$user, ':d' => strtolower((string)$domain))) as $r) {
		$p = trim((string)$r['path'], '/');
		if ($p !== '')
			$out[] = $p;
	}
	return $out;
}

/* The page cache rules for $domain's installs (wp_cache_rules_site()): each
   app's folder, '/' for an app at the top of the site. */
function installer_cache_pages($domain) {
	$out = array();
	foreach (installer_rows('domain = :d', array(':d' => strtolower((string)$domain))) as $r) {
		$p = trim((string)$r['path'], '/');
		$out[] = $p === '' ? '/' : '/'.$p.'/';
	}
	return $out;
}

/*
 * After an install came or went: when the site has the WordPress page cache
 * on (nginx in front, either kind), its blocks are written again so the
 * app's folder is never cached, and what it holds is emptied (an address of
 * the new folder may have been kept from before, a 404 say). '' or why not.
 */
function installer_cache_sync($domain) {
	global $ini;
	if (!function_exists('wp_is_nginx') || !wp_is_nginx($ini))
		return '';
	$conf = wp_read_conf(wp_nginx_conf_path($domain));
	if (!preg_match('/^# BEGIN reqad-nginx-cache[ \t]*$/m', $conf))
		return '';
	list($err, ) = wp_nginx_cache_refresh($domain);
	if ($err !== '')
		return $err;
	if (preg_match('/keys_zone=([a-z0-9_]+):/', $conf, $zm))
		wp_nginx_cache_purge_all($zm[1]);
	return '';
}

/*
 * The `# BEGIN reqad-installer` block at the top of each server
 * (VirtualHost) of $domain's front vhost, from the installs there whose app
 * has vhost lines for this server, or taken out when none has. On nginx an
 * app line starting `allow_methods` replaces the template's own
 * allow_methods line, which is kept as a comment (`#reqad-installer `) and
 * comes back with the block's removal - nginx refuses two in one server.
 * Called after an install and from installer_on_event() (a vhost written
 * again loses the block). '' or the error.
 */
function installer_vhost_sync($user, $domain) {
	global $ini;
	$front = web_front();
	$php = web_php_server($ini);
	$s = function_exists('domain_site') ? domain_site($user, $domain) : null;
	if (!$s)
		return '';
	$file = redirect_vhost($s);
	$orig = account_vhost_file_read($file);
	if (trim($orig) === '')
		return '';
	$lines = array();
	$methods = '';
	foreach (installer_rows('account = :a AND domain = :d', array(':a' => (string)$user, ':d' => strtolower((string)$domain))) as $r) {
		$a = installer_app($r['app']);
		if (!$a || $a['vhost'] === '' || !function_exists($a['vhost']))
			continue;
		foreach (preg_split('/\n/', trim((string)call_user_func($a['vhost'], $r, $front, $php))) as $l) {
			if (trim($l) === '')
				continue;
			if ($front === 'nginx' && preg_match('/^\s*allow_methods\b/', $l))
				$methods = trim($l);
			else
				$lines[] = $l;
		}
	}
	$conf = preg_replace('/^([ \t]*)#reqad-installer (allow_methods\b[^\n]*)$/m', '$1$2', $orig);
	$block = null;
	if ($lines || $methods !== '') {
		if ($methods !== '')
			$conf = preg_replace('/^([ \t]*)(allow_methods\b[^\n]*)$/m', '$1#reqad-installer $2', $conf);
		$block = '# the app installer\'s apps (app/functions/installer.php)'."\n".($methods !== '' ? $methods."\n" : '').implode("\n", $lines);
	}
	$new = vhost_marker_edit($conf, 'installer', $block, $front);
	if ($new === null)
		return $block === null ? '' : 'The web server settings of '.$domain.' have no server block.';
	return $new === $orig ? '' : account_vhost_files_apply(array($file => array($orig, $new)));
}

/* The installed version, read again from the files (as the account). */
function installer_refresh($id) {
	global $db;
	$r = installer_get($id);
	$a = $r ? installer_app($r['app']) : null;
	if (!$r || !$a)
		return result_error('No such install.');
	$doc = rtrim(wp_site_docroot($r['account'], $r['path'], $r['domain']), '/');
	$fn = $a['version'];
	$v = $fn !== '' && function_exists($fn) ? (string)$fn($r['account'], substr($doc, strlen('/home/'.$r['account']) + 1)) : '';
	if ($v === '')
		return result_error($a['name'].'\'s version could not be read in ~/'.substr($doc, strlen('/home/'.$r['account']) + 1).' (is it still there?).');
	if ($v !== $r['version']) {
		$st = $db->prepare('UPDATE app_installs SET version = :v, updated = datetime("now") WHERE id = :id');
		$st->bindValue(':v', $v, SQLITE3_TEXT);
		$st->bindValue(':id', (int)$r['id'], SQLITE3_INTEGER);
		$st->execute();
	}
	installer_admin_path_sync($r);
	return result_ok($a['name'].' '.$v.' at '.$r['domain'].($r['path'] !== '' ? '/'.$r['path'] : '').'.', installer_public(installer_get($id)));
}

/* An install's dashboard folder as it is named now, 'admin123abc/' (the
   driver's admin_dir), or '' = the app's own name ($a['admin']). */
function installer_admin_dir_read(array $a, $user, $rel_doc) {
	if ($a['admin_dir'] === '' || !function_exists($a['admin_dir']))
		return '';
	$d = trim((string)call_user_func($a['admin_dir'], $user, $rel_doc), '/');
	return $d !== '' && preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $d) && $d.'/' !== $a['admin'] ? $d.'/' : '';
}

/* app_installs.admin_path read again from the files (the dashboard's folder
   renamed since); the web server's lines follow when it changed. */
function installer_admin_path_sync(array $r) {
	global $db;
	$a = installer_app($r['app']);
	if (!$a || $a['admin_dir'] === '' || !array_key_exists('admin_path', $r))
		return;
	$doc = rtrim(wp_site_docroot($r['account'], $r['path'], $r['domain']), '/');
	$d = installer_admin_dir_read($a, $r['account'], substr($doc, strlen('/home/'.$r['account']) + 1));
	if ($d === (string)$r['admin_path'])
		return;
	$st = $db->prepare('UPDATE app_installs SET admin_path = :ap WHERE id = :id');
	$st->bindValue(':ap', $d, SQLITE3_TEXT);
	$st->bindValue(':id', (int)$r['id'], SQLITE3_INTEGER);
	$st->execute();
	if ($a['vhost'] !== '')
		installer_vhost_sync($r['account'], $r['domain']);
}

/* The rows of a site that is gone (addon.deleted; account_delete() drops an
   account's own), with their jobs and database dumps; after any other change that can write a vhost again
   (core_hooks()), the installer's blocks of the account's sites go back in. */
function installer_on_event(array $e) {
	global $db;
	if (($e['event'] ?? '') === 'addon.deleted' && !empty($e['domain'])) {
		$gone = array_column(installer_rows('domain = :d', array(':d' => strtolower((string)$e['domain']))), 'id');
		$st = @$db->prepare('DELETE FROM app_installs WHERE domain = :d');
		if ($st) {
			$st->bindValue(':d', strtolower((string)$e['domain']), SQLITE3_TEXT);
			$st->execute();
			installer_forget($gone);
		}
		return;
	}
	$user = (string)($e['user'] ?? $e['account'] ?? '');
	if ($user === '' || !valid_username($user) || ($e['event'] ?? '') === 'account.deleted')
		return;
	$done = array();
	foreach (installer_rows('account = :a', array(':a' => $user)) as $r) {
		$a = installer_app($r['app']);
		if (!$a || $a['vhost'] === '' || isset($done[$r['domain']]))
			continue;
		$done[$r['domain']] = true;
		if (($err = installer_vhost_sync($user, $r['domain'])) !== '')
			log_debug("[installer] web server block of {$r['domain']}: $err");
	}
	/* a site's new PHP: Nextcloud's cron job runs it too */
	if (($e['event'] ?? '') === 'php.version' && !empty($e['domain']) && preg_match('/^\d\.\d+$/', (string)($e['to'] ?? '')))
		foreach (installer_rows('account = :a AND domain = :d', array(':a' => $user, ':d' => strtolower((string)$e['domain']))) as $r)
			if ($r['app'] === 'nextcloud' && ($bin = installer_php_bin((string)$e['to'])) !== '')
				installer_nextcloud_cron_sync(installer_ctx($r, (string)$e['to'], $bin));
}

/* ---- backups, restores, transfers ------------------------------------------------- */

/*
 * $account's installs as a backup or a transfer carries them (backup.sh's
 * meta/app_installs.json, the Reqad transfer's export): the list only - the
 * apps' files and databases travel with the home folder and the databases.
 */
function installer_export($account) {
	$out = array();
	foreach (installer_rows('account = :a', array(':a' => (string)$account)) as $r)
		$out[] = array('app' => $r['app'], 'domain' => $r['domain'], 'path' => (string)$r['path'], 'version' => (string)$r['version'],
		               'db_name' => (string)$r['db_name'], 'db_user' => (string)$r['db_user'], 'admin_user' => (string)$r['admin_user'],
		               'title' => (string)$r['title'], 'created' => (string)$r['created'], 'auto_update' => (string)($r['auto_update'] ?? 'off'));
	return $out;
}

/*
 * Put $account's installs back in the list (restore.sh, the Reqad transfer):
 * $list as installer_export() makes it. What comes in is checked - it may come
 * from an archive: the app must be one this server knows, the site one of
 * the account's, and the app's files really there (its version is read from
 * them, never taken from the list). An install the list has already stays as
 * it is. Then the web server gets what the apps need (an nginx folder's own
 * location, the installer's block, the page cache leaving them out) and each
 * driver's `moved` fits the app to this server (Apache .htaccess, Drupal's
 * caches, Nextcloud's cron job on the site's PHP). Not counted against a
 * hosting package's limit: the apps are there already, the list only lets
 * them have updates.
 */
function installer_import($account, array $list) {
	global $db, $ini;
	$account = (string)$account;
	if (!valid_username($account) || !account_get($db, $account))
		return result_error("No account $account.");
	if (!@$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'app_installs'"))
		return result_error('The app installer\'s list is not set up on this server yet (database update 1059).');
	$sites = array();
	foreach (domain_sites($account) as $s)
		$sites[strtolower($s['domain'])] = $s;
	$home = '/home/'.$account;
	$added = $kept = $skipped = $warn = array();
	foreach (array_slice($list, 0, 500) as $in) {
		if (!is_array($in))
			continue;
		$app = installer_app((string)($in['app'] ?? ''));
		$domain = strtolower(trim((string)($in['domain'] ?? '')));
		$path = trim((string)($in['path'] ?? ''), '/');
		$where = $domain.($path !== '' ? '/'.$path : '');
		if (!$app) {
			$skipped[] = $where;
			$warn[] = $where.': '.((string)($in['app'] ?? '') !== '' ? 'the app '.mb_substr((string)$in['app'], 0, 40) : 'an app').' this server does not know, left out of the list.';
			continue;
		}
		if (!isset($sites[$domain])) {
			$skipped[] = $where;
			$warn[] = $app['name'].' at '.$where.' was left out of the list: '.$domain.' is not one of the account\'s sites here.';
			continue;
		}
		if ($path !== '' && (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]{0,63}(/[A-Za-z0-9][A-Za-z0-9._-]{0,63}){0,2}$#', $path) || $app['where'] === 'root')) {
			$skipped[] = $where;
			$warn[] = $app['name'].' at '.$where.' was left out of the list: not a folder it can be in.';
			continue;
		}
		$have = installer_rows('domain = :d AND path = :p', array(':d' => $domain, ':p' => $path));
		if ($have) {
			if ($have[0]['account'] === $account && $have[0]['app'] === $app['id'])
				$kept[] = $where;
			else {
				$skipped[] = $where;
				$warn[] = $app['name'].' at '.$where.' was left out of the list: it names '.(installer_app($have[0]['app'])['name'] ?? $have[0]['app']).' there already.';
			}
			continue;
		}
		$doc = rtrim(wp_site_docroot($account, $path, $domain), '/');
		if (strpos($doc.'/', $home.'/') !== 0) {
			$skipped[] = $where;
			$warn[] = $app['name'].' at '.$where.' was left out of the list: the site\'s folder is not in the home folder.';
			continue;
		}
		$rel = substr($doc, strlen($home) + 1);
		$v = $app['version'] !== '' && function_exists($app['version']) ? (string)call_user_func($app['version'], $account, $rel) : '';
		if ($v === '') {
			$skipped[] = $where;
			$warn[] = $app['name'].' at '.$where.' was left out of the list: its files are not in ~/'.$rel.'.';
			continue;
		}
		$name_ok = function ($x) { $x = (string)$x; return preg_match('/^[A-Za-z0-9_]{1,64}$/', $x) ? $x : ''; };
		$text = function ($x, $max) { return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$x)), 0, $max); };
		$created = (string)($in['created'] ?? '');
		$auto = (string)($in['auto_update'] ?? 'off');
		$st = $db->prepare('INSERT INTO app_installs (account, app, domain, path, version, db_name, db_user, admin_user, title, admin_path, created, updated, auto_update)
		                    VALUES (:u, :a, :d, :p, :v, :db, :du, :au, :t, :ap, :c, datetime("now"), :auto)');
		foreach (array(':u' => $account, ':a' => $app['id'], ':d' => $domain, ':p' => $path, ':v' => $v,
		               ':db' => valid_mysql_db_name($in['db_name'] ?? '') ? (string)$in['db_name'] : '', ':du' => $name_ok($in['db_user'] ?? ''),
		               ':au' => $text($in['admin_user'] ?? '', 200), ':t' => $text($in['title'] ?? '', 255),
		               ':ap' => installer_admin_dir_read($app, $account, $rel),
		               ':c' => preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $created) ? $created : '',
		               ':auto' => in_array($auto, array('off', 'minor', 'all'), true) ? $auto : 'off') as $k => $val)
			$st->bindValue($k, $val, SQLITE3_TEXT);
		if (!@$st->execute()) {
			$skipped[] = $where;
			$warn[] = $app['name'].' at '.$where.' could not be put in the list: '.$db->lastErrorMsg();
			continue;
		}
		$added[] = array('id' => (int)$db->lastInsertRowID(), 'where' => $where, 'name' => $app['name'], 'version' => $v);
	}

	$warn = array_merge($warn, installer_settle($account, $added, true));

	if ($added)
		log_debug('[installer] '.$account.': installs put back in the list: '.implode(', ', array_map(function ($a) { return $a['name'].' '.$a['version'].' at '.$a['where']; }, $added)));
	$msg = $added ? count($added).' '.(count($added) === 1 ? 'app' : 'apps').' of the app installer put back in the list: '
	                .implode(', ', array_map(function ($a) { return $a['name'].' '.$a['version'].' at '.$a['where']; }, $added)).'.'
	              : 'No app of the app installer to put back in the list.';
	if ($kept)
		$msg .= ' Already in the list: '.implode(', ', $kept).'.';
	return result_ok($msg, array('added' => $added, 'kept' => $kept, 'skipped' => $skipped), $warn);
}

/*
 * Installs just put in the list ($added: id, where = domain[/path], name):
 * the web server gets what they need, once per site (an nginx folder's own
 * location, the installer's block, the page cache leaving them out), and,
 * with $fit, each driver's `moved` fits its app to this server (Apache
 * .htaccess, Drupal's caches, Nextcloud's cron job on the site's PHP).
 * Returns warnings.
 */
function installer_settle($account, array $added, $fit) {
	global $ini;
	$warn = array();
	$web = web_php_server($ini);
	$folders_ok = array();
	foreach (array_unique(array_map(function ($a) { return explode('/', $a['where'], 2)[0]; }, $added)) as $domain) {
		$folders_ok[$domain] = true;
		if ($web === 'nginx' && installer_folder_paths($account, $domain) && ($e = wordpress_vhost_folders($account, $domain)) !== '') {
			$folders_ok[$domain] = false;
			$warn[] = 'The web server could not be given the folders of the apps at '.$domain.', so their pages keep index.php in their addresses: '.$e;
		}
		if (($e = installer_vhost_sync($account, $domain)) !== '')
			$warn[] = 'The web server could not be given the settings the apps at '.$domain.' need: '.$e;
		if (($e = installer_cache_sync($domain)) !== '')
			$warn[] = 'The page cache of '.$domain.' could not be told to leave its apps out, so turn it off (WordPress Toolkit): '.$e;
	}
	foreach ($fit ? $added : array() as $x) {
		$row = installer_get($x['id']);
		$app = $row ? installer_app($row['app']) : null;
		if (!$app || $app['moved'] === '' || !function_exists($app['moved']))
			continue;
		$php = (string)wp_site_php_version($ini, $row['domain']);
		$bin = preg_match('/^\d\.\d+$/', $php) ? installer_php_bin($php) : '';
		if ($bin === '') {
			$warn[] = $x['name'].' at '.$x['where'].': PHP is off for its site, so it was not fitted to this server; turn PHP on for it.';
			continue;
		}
		$ctx = installer_ctx($row, $php, $bin);
		if ($web === 'nginx') {
			$s = domain_site($account, $row['domain']);
			$ctx['rewrite'] = $row['path'] !== '' ? !empty($folders_ok[$row['domain']])
			                : ($s && strpos(account_vhost_file_read(redirect_vhost($s)), 'try_files $uri $uri/ /index.php') !== false);
		}
		foreach ((array)call_user_func($app['moved'], $ctx) as $w)
			$warn[] = $x['name'].' at '.$x['where'].': '.$w;
	}
	return $warn;
}

/* ---- apps already in the sites -------------------------------------------------- */

/* PHP source without its comments (a config file read, never run): what the
   drivers' `adopt` reads settings from. */
function installer_php_uncommented($code) {
	$out = '';
	foreach (@token_get_all((string)$code) as $t)
		if (!is_array($t))
			$out .= $t;
		elseif ($t[0] !== T_COMMENT && $t[0] !== T_DOC_COMMENT)
			$out .= $t[1];
	return $out;
}

/* $name when it is a database of $account's on this server ('' otherwise):
   what an install found in the sites may keep as its database - updates
   save it, and Remove may delete it. */
function installer_db_of($account, $name, $host = 'localhost') {
	$name = (string)$name;
	if (!valid_mysql_db_name($name) || !preg_match('/^(localhost|127\.0\.0\.1|::1)(:3306)?$|^localhost:\/var\/lib\/mysql\/mysql\.sock$/i', trim((string)$host)))
		return '';
	if (database_owner($name) !== (string)$account)
		return '';
	return in_array($name, mysql_rows("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '".SQLite3::escapeString($name)."'"), true) ? $name : '';
}

/*
 * Bring the app installer's apps already in $account's sites into its list:
 * moved from another panel, installed by hand or before the app installer.
 * The looking is done AS the account (fm-helper verb instfind: each driver's
 * `markers`, up to 3 folders down, its `skip` folders left out), then each
 * one is read as the app installer reads its own: the version from its
 * files, its database from its settings (the driver's `adopt`, a file read,
 * never run). An app is left out, with why, when it is somewhere the app
 * installer would not have put it (Nextcloud in a folder, beside WordPress,
 * a site deployed from Git) or its driver says it cannot be updated here
 * (Drupal managed with Composer). Its database is kept only when it is one
 * of the account's on this server; else the list shows it without one and
 * updates are refused (nothing could save it first). Its install date is
 * left empty: it is not known. Then the web server
 * gets what the apps need (installer_settle()), and with $fit (moved from
 * another server: the cPanel transfer) each app is fitted to this server.
 * Installs the list has stay as they are, and none is taken out of it.
 * Not counted against a hosting package's limit, as installer_import().
 */
function installer_scan($account, $fit = false) {
	global $db, $ini;
	$account = (string)$account;
	$acct = valid_username($account) ? account_get($db, $account) : null;
	if (!$acct)
		return result_error("No hosting account '$account'.");
	if (!@$db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'app_installs'"))
		return result_error('The app installer\'s list is not set up on this server yet (database update 1059).');
	$home = '/home/'.$account;
	$norm = function ($p) { return implode('/', array_filter(explode('/', (string)$p), 'strlen')); };
	$sites = $roots = array();
	foreach (domain_sites($account) as $s) {
		$doc = rtrim((string)$s['docroot'], '/');
		if (strpos($doc.'/', $home.'/') !== 0 || $doc === $home)
			continue;
		$sites[strtolower($s['domain'])] = $s;
		$k = $norm(substr($doc, strlen($home) + 1));
		/* two sites showing one folder (an addon domain moved from cPanel in public_html): the first, the main site, has it */
		if (!isset($roots[$k]))
			$roots[$k] = strtolower($s['domain']);
	}
	$want = array();
	foreach (installer_apps() as $a)
		if (!empty($a['markers']) && $a['adopt'] !== '' && function_exists($a['adopt']))
			$want[$a['id']] = array('markers' => array_values($a['markers']), 'skip' => array_values($a['skip']));
	if (!$roots || !$want)
		return result_ok('No app found in the sites of '.$account.'.', array('added' => array(), 'known' => array(), 'skipped' => array()));
	$r = files_run($account, array('verb' => 'instfind', 'roots' => array_keys($roots), 'apps' => $want), null, null, 120);
	if (empty($r['ok']) || !isset($r['found']) || !is_array($r['found']))
		return result_error('Could not look for apps: '.($r['error'] ?? 'no answer.'));

	/* each folder once, for the site closest to it */
	$best = array();
	foreach ($r['found'] as $f) {
		if (!is_array($f) || !isset($roots[(string)($f['root'] ?? '')]) || !isset($want[(string)($f['app'] ?? '')]))
			continue;
		$k = (string)$f['real'].'|'.$f['app'];
		if (!isset($best[$k]) || strlen((string)$f['path']) < strlen((string)$best[$k]['path']))
			$best[$k] = $f;
	}
	$added = $known = $skipped = $warn = array();
	foreach ($best as $f) {
		$app = installer_app($f['app']);
		$domain = $roots[$f['root']];
		$path = $norm($f['path']);
		$where = $domain.($path !== '' ? '/'.$path : '');
		$skip = function ($why) use (&$skipped, $app, $where) { $skipped[] = array('app' => $app['name'], 'where' => $where, 'why' => $why); };
		$have = installer_rows('domain = :d AND path = :p', array(':d' => $domain, ':p' => $path));
		if ($have) {
			if ($have[0]['app'] === $app['id'])
				$known[] = $app['name'].' at '.$where;
			else
				$skip('the list names '.(installer_app($have[0]['app'])['name'] ?? $have[0]['app']).' there.');
			continue;
		}
		$s = $sites[$domain];
		if (is_link($s['docroot'])) {
			$skip('the site is deployed from Git: its files come from the deployment.');
			continue;
		}
		if ($path !== '' && (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]{0,63}(/[A-Za-z0-9][A-Za-z0-9._-]{0,63}){0,2}$#', $path) || $app['where'] === 'root')) {
			$skip($app['where'] === 'root' ? $app['name'].' is looked after only at the top of a site, not in a folder.' : 'the name of its folder is not one the app installer uses.');
			continue;
		}
		$inst = installer_taken($account)[$domain] ?? array();
		if (($e = installer_folder_conflict($inst, $domain, $path, $app['name'], (bool)$app['nested'])) !== '') {
			$skip($e);
			continue;
		}
		$rel = $norm(substr(rtrim(wp_site_docroot($account, $path, $domain), '/'), strlen($home) + 1));
		$v = $app['version'] !== '' && function_exists($app['version']) ? (string)call_user_func($app['version'], $account, $rel) : '';
		if ($v === '') {
			$skip('its version could not be read (an older release than the app installer knows?).');
			continue;
		}
		$info = (array)call_user_func($app['adopt'], $account, $rel);
		if (($info['why'] ?? '') !== '') {
			$skip((string)$info['why']);
			continue;
		}
		$dbn = installer_db_of($account, $info['db_name'] ?? '', $info['db_host'] ?? 'localhost');
		if ($dbn === '')
			$warn[] = $app['name'].' at '.$where.': its database'.(($info['db_name'] ?? '') !== '' ? ' '.mb_substr((string)$info['db_name'], 0, 64) : '')
			          .' is not one of the account\'s databases on this server, so the panel cannot update it (it saves the database first).';
		$text = function ($x, $max) { return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$x)), 0, $max); };
		$st = $db->prepare('INSERT INTO app_installs (account, app, domain, path, version, db_name, db_user, admin_user, title, admin_path, created, updated, auto_update)
		                    VALUES (:u, :a, :d, :p, :v, :db, :du, "", :t, :ap, "", datetime("now"), "off")');
		foreach (array(':u' => $account, ':a' => $app['id'], ':d' => $domain, ':p' => $path, ':v' => $v, ':db' => $dbn,
		               ':du' => $dbn !== '' && preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)($info['db_user'] ?? '')) ? (string)$info['db_user'] : '',
		               ':t' => $text($info['title'] ?? '', 255), ':ap' => installer_admin_dir_read($app, $account, $rel)) as $k => $val)
			$st->bindValue($k, $val, SQLITE3_TEXT);
		if (!@$st->execute()) {
			$skip('it could not be put in the list: '.$db->lastErrorMsg());
			continue;
		}
		$added[] = array('id' => (int)$db->lastInsertRowID(), 'where' => $where, 'name' => $app['name'], 'version' => $v);
	}
	$warn = array_merge($warn, installer_settle($account, $added, $fit));

	if ($added)
		log_debug('[installer] '.$account.': apps found in the sites and added to the list: '.implode(', ', array_map(function ($a) { return $a['name'].' '.$a['version'].' at '.$a['where']; }, $added)));
	$msg = $added ? 'Found and added to the list: '.implode(', ', array_map(function ($a) { return $a['name'].' '.$a['version'].' at '.$a['where']; }, $added)).'.'
	              : ($skipped ? 'No app could be added to the list.' : ($known ? 'No new app found.' : 'No app found in the sites of '.$account.'.'));
	foreach ($skipped as $x)
		$msg .= ' '.$x['app'].' at '.$x['where'].' was not added: '.$x['why'];
	return result_ok($msg, array('added' => $added, 'known' => $known, 'skipped' => $skipped), $warn);
}

/* ---- installing ------------------------------------------------------------------ */

/*
 * The account's sites an app can go into: domain, folder (~/...), docroot,
 * php (version, or 'disabled'), https (has a certificate), taken (folders of
 * the site holding WordPress or an app already: path => what, '' = the site
 * itself), trusted (a certificate browsers take), blocked ('' or why nothing
 * can go there).
 */
function installer_targets($account) {
	global $ini;
	$taken = installer_taken($account);
	$out = array();
	foreach (domain_sites($account) as $s) {
		$php = wp_site_php_version($ini, $s['domain']);
		$blocked = '';
		if ($php === 'disabled' || $php === '')
			$blocked = 'PHP is turned off for this site.';
		elseif (is_link($s['docroot']))
			$blocked = 'This site is deployed from Git: its files come from the deployment.';
		elseif (strpos(account_vhost_file_read(redirect_vhost($s)), '# BEGIN reqad-app') !== false)
			$blocked = 'This site runs a Node.js or Python app.';
		elseif (strpos($s['docroot'], '/home/'.$account.'/') !== 0)
			$blocked = 'This site\'s folder is not in your home folder.';
		else
			$blocked = installer_site_closed($taken[$s['domain']] ?? array());
		/* a site with a certificate sends http:// on to https://; trusted = browsers take it without a warning */
		$c = $s['cert'];
		$trusted = $c && !$c['self_signed'] && !$c['expired'] && domain_cert_covers($c['names'], $s['domain']);
		$out[] = array('domain' => $s['domain'], 'folder' => $s['folder'], 'docroot' => $s['docroot'], 'php' => $php,
		               'https' => (bool)$c, 'trusted' => $trusted, 'taken' => array_column($taken[$s['domain']] ?? array(), 'name', 'path'),
		               'inst' => $taken[$s['domain']] ?? array(), 'blocked' => $blocked);
	}
	return $out;
}

/*
 * What the panel's lists (the WordPress Toolkit's and the app installer's)
 * say is installed in $account's sites: domain => folder ('' = the site
 * itself) => path, id ('wordpress' or the app's), name, nested (other
 * installs may go into folders of it).
 */
function installer_taken($account) {
	$taken = array();
	foreach (wordpress_sites($account) as $w) {
		$p = trim((string)$w['path'], '/');
		$taken[strtolower($w['domain'])][$p] = array('path' => $p, 'id' => 'wordpress', 'name' => 'WordPress', 'nested' => true);
	}
	foreach (installer_rows('account = :a', array(':a' => (string)$account)) as $r) {
		$a = installer_app($r['app']);
		$p = trim((string)$r['path'], '/');
		$taken[strtolower($r['domain'])][$p] = array('path' => $p, 'id' => $r['app'], 'name' => $a ? $a['name'] : $r['app'],
		                                             'nested' => $a ? (bool)$a['nested'] : true);
	}
	return $taken;
}

/* '' or why nothing more can go into a site whose installs are $inst
   (installer_taken()[domain]): one at its top keeps its folder to itself */
function installer_site_closed(array $inst) {
	return isset($inst['']) && !$inst['']['nested']
		? $inst['']['name'].' is installed at this site, and nothing else can go into its folder: its updates stop on files they do not know.'
		: '';
}

/*
 * '' or why $name (the app about to go in; $nested: it lets other installs
 * into folders of it) cannot go into folder $path ('' = the site itself) of
 * $domain, whose installs are $inst (installer_taken()[domain]).
 */
function installer_folder_conflict(array $inst, $domain, $path, $name, $nested = true) {
	$path = (string)$path;
	foreach ($inst as $x)
		if (strcasecmp($x['path'], $path) === 0)
			return $x['name'].' is already installed in this folder. Uninstall it first, or choose another folder.';
	foreach ($inst as $x) {
		if (!$x['nested'] && ($x['path'] === '' || stripos($path.'/', $x['path'].'/') === 0))
			return $x['name'].' is installed at '.$domain.($x['path'] !== '' ? '/'.$x['path'] : '').', and nothing else can go into its folder: its updates stop on files they do not know.';
		if (!$nested && ($path === '' || stripos($x['path'].'/', $path.'/') === 0))
			return $name.' needs a folder with nothing else in it, and there is a '.$x['name'].' at '.$domain.'/'.$x['path'].'.';
	}
	return '';
}

/*
 * The app whose files are in ~/$rel_doc, whether a list has it or not
 * (installed by hand, copied in): its name, '' when it is none the panel
 * knows. Read as the account.
 */
function installer_detect($user, $rel_doc) {
	$rel = trim((string)$rel_doc, '/');
	if (!empty(files_read($user, $rel.'/wp-includes/version.php')['ok']))
		return 'WordPress';
	foreach (installer_apps() as $a)
		if ($a['version'] !== '' && function_exists($a['version']) && call_user_func($a['version'], $user, $rel) !== '')
			return $a['name'];
	return '';
}

/*
 * Whether $app runs on a site's PHP $php ("8.3"): array(the catalog version
 * it gets, the command-line PHP, '') or array(null, '', why not) - too old
 * for every version offered, no command-line program, extensions missing.
 */
function installer_php_fit(array $app, $php) {
	$php = (string)$php;
	if (!preg_match('/^\d\.\d+$/', $php))
		return array(null, '', 'PHP is turned off for this site.');
	$v = installer_version_for($app['id'], $php);
	if (!$v) {
		$min = installer_php_min($app['id']);
		$top = installer_catalog()[$app['id']][0] ?? null;
		if ($top && $top['php_max'] !== '' && version_compare($php, $top['php_max'], '>'))
			return array(null, '', $app['name'].' '.$top['version'].' runs on PHP '.($top['php_min'] !== '' ? $top['php_min'].' to ' : 'up to ').$top['php_max']
			                       .', and this site runs PHP '.$php.'. Choose one of those versions for it first.');
		return array(null, '', $min !== '' ? $app['name'].' needs PHP '.$min.' or newer, and this site runs PHP '.$php.'. Choose a newer PHP version for it first.'
		                                    : 'No version of '.$app['name'].' is offered on this server.');
	}
	$bin = installer_php_bin($php);
	if ($bin === '')
		return array(null, '', 'PHP '.$php.' of this site has no command-line program on this server.');
	$missing = array_values(array_diff($app['php_ext'], installer_php_modules($bin)));
	if ($missing)
		return array(null, '', $app['name'].' needs these PHP '.$php.' extensions, which this server does not have: '.implode(', ', $missing).'. The server\'s admin can add them (PHP Settings).');
	return array($v, $bin, '');
}

/*
 * What the install form of $app needs for $account: app (as the catalog
 * lists it), sites (installer_targets() without the docroot; version = the
 * one this site would get, php_rec = the PHP its makers recommend for it,
 * blocked = '' or why this app cannot go there),
 * email (the default for the administrator), password_min.
 */
function installer_install_options($account, $app_id, $admin = false) {
	$app = installer_app($app_id);
	$entry = null;
	foreach (installer_catalog_list() as $x)
		if ($x['id'] === (string)$app_id)
			$entry = $x;
	if (!$app || !$entry)
		return result_error("There is no app '$app_id' in the app installer.");
	if (($why = installer_offered($app['id'], $admin)) !== '')
		return result_error($why);
	$sites = array();
	foreach (installer_targets($account) as $t) {
		$ver = $rec = '';
		if ($t['blocked'] === '') {
			list($v, , $why) = installer_php_fit($app, $t['php']);
			if ($why === '' && $app['where'] === 'root' && isset($t['taken']['']))
				$why = 'There is a '.$t['taken'][''].' at '.$t['domain'].' already, and '.$app['name'].' needs a site of its own.';
			if ($why === '' && $app['where'] === 'root')
				$why = installer_folder_conflict($t['inst'], $t['domain'], '', $app['name'], $app['nested']);
			$t['blocked'] = $why;
			$ver = $v ? $v['version'] : '';
			$rec = $v ? $v['php_rec'] : '';
		}
		$sites[] = array_diff_key($t, array('docroot' => 1, 'inst' => 1)) + array('version' => $ver, 'php_rec' => $rec);
	}
	return result_ok('', array('app' => $entry, 'sites' => $sites, 'email' => account_contact($account),
	                           'password_min' => max((int)auth_cfg('auth-min-password'), (int)$app['pw_min']),
	                           'password_max' => (int)$app['pw_max']));
}

/*
 * '' or a hint when the administrator's user name is one password guessers
 * try first. Only a hint: the password (made up, or held to the server's
 * policy and the app's minimum) is what keeps the dashboard closed.
 */
function installer_admin_hint($name, $app_id = '') {
	$common = array('admin', 'administrator', 'root', 'user', 'test', 'demo', 'wordpress', 'wp');
	if ($app_id !== '')
		$common[] = strtolower($app_id);
	return in_array(strtolower(trim((string)$name)), $common, true)
		? '"'.trim((string)$name).'" is the first user name password guessers try.'
		: '';
}

/*
 * The checks of a new install's settings: array(clean settings, '') or
 * array(null, why not). $o: domain, path ('' = the site itself), title,
 * admin_user, admin_password ('' = made up), admin_email ('' = the account's
 * contact address), admin_name (the name the app shows; '' = admin_user).
 * An app with login 'email' takes no admin_user: it is the email address.
 */
function installer_install_check($account, array $app, array $o, array $targets) {
	$domain = strtolower(trim((string)($o['domain'] ?? '')));
	$t = null;
	foreach ($targets as $x)
		if ($x['domain'] === $domain)
			$t = $x;
	if (!$t)
		return array(null, 'That site is not one of yours.');
	if ($t['blocked'] !== '')
		return array(null, $t['blocked']);
	$path = trim(preg_replace('#/+#', '/', str_replace('\\', '/', trim((string)($o['path'] ?? '')))), '/');
	if ($path !== '' && $app['where'] === 'root')
		return array(null, $app['name'].' goes into a site\'s own folder, not a folder of it. Make a subdomain for it (for example '.$app['id'].'.'.$domain.').');
	if ($path !== '' && (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]{0,63}(/[A-Za-z0-9][A-Za-z0-9._-]{0,63}){0,2}$#', $path)
	                     || preg_match('#(^|/)(wp-admin|wp-includes|wp-content|cgi-bin|\.well-known)(/|$)#i', $path)))
		return array(null, 'The folder may have letters, digits, dots, dashes and underscores, at most 3 levels (for example site or shop/en).');
	if (($e = installer_folder_conflict($t['inst'], $domain, $path, $app['name'], $app['nested'])) !== '')
		return array(null, $e);

	/* the site's PHP: a version of the app for it, with the extensions it needs */
	$php = (string)$t['php'];
	list($v, $bin, $why) = installer_php_fit($app, $php);
	if ($why !== '')
		return array(null, $why);

	$title = trim(preg_replace('/\s+/u', ' ', (string)($o['title'] ?? '')));
	if ($title === '')
		$title = $domain;
	if (mb_strlen($title) > 200)
		return array(null, 'The site title is too long (200 characters at most).');
	$email = trim((string)($o['admin_email'] ?? ''));
	if ($email === '')
		$email = account_contact($account);
	if (!filter_var($email, FILTER_VALIDATE_EMAIL))
		return array(null, 'Give the administrator\'s email address: '.$app['name'].($app['login'] === 'email' ? '\'s administrator signs in with it.' : ' sends password resets there.'));
	/* an app whose administrator signs in with the email address has no user name */
	$admin = $app['login'] === 'email' ? $email : trim((string)($o['admin_user'] ?? ''));
	if ($app['login'] !== 'email' && !preg_match('/^[A-Za-z0-9._@-]{2,60}$/', $admin))
		return array(null, 'The administrator\'s user name may have 2 to 60 letters, digits or . _ @ -');
	if ($app['login'] !== 'email' && $app['user_len'] && (strlen($admin) < $app['user_len'][0] || strlen($admin) > $app['user_len'][1]))
		return array(null, $app['name'].' takes an administrator\'s user name of '.$app['user_len'][0].' to '.$app['user_len'][1].' characters.');
	$name = trim(preg_replace('/\s+/u', ' ', (string)($o['admin_name'] ?? '')));
	if ($name === '')
		$name = $app['login'] === 'email' ? '' : $admin;
	if (mb_strlen($name) > 100 || preg_match('/[<>"%;()&\\\\]/', $name))
		return array(null, 'The administrator\'s name may have up to 100 characters, without < > " % ; ( ) & \\');
	$pw = (string)($o['admin_password'] ?? '');
	$generated = $pw === '';
	if ($generated)
		$pw = mailbox_random_password($app['pw_max'] ? min((int)$app['pw_max'], max(20, (int)$app['pw_min'])) : max(20, (int)$app['pw_min']));
	elseif (($e = auth_password_policy($pw, $admin)) !== '')
		return array(null, $e);
	elseif ($app['pw_min'] && strlen($pw) < $app['pw_min'])
		return array(null, $app['name'].' needs a password of at least '.$app['pw_min'].' characters.');
	elseif ($app['pw_max'] && mb_strlen($pw) > $app['pw_max'])
		return array(null, $app['name'].' takes a password of at most '.$app['pw_max'].' characters.');
	return array(array('site' => $t, 'domain' => $domain, 'path' => $path, 'title' => $title, 'admin_user' => $admin,
	                   'admin_name' => $name, 'admin_password' => $pw, 'generated' => $generated, 'admin_email' => $email,
	                   'php' => $php, 'php_bin' => $bin, 'version' => $v), '');
}

/*
 * A new install of $app for $account ($o: see installer_install_check()).
 * Returns result_ok with url, admin_url, admin_user, admin_password (only
 * when it was made up: shown once, never stored), database, folder, version.
 * $admin: the server's admin installs it (installer_offered()).
 */
function installer_install($account, $app_id, array $o, $admin = false) {
	global $db, $ini;
	$app = installer_app($app_id);
	if (!$app || !isset(installer_catalog()[$app_id]))
		return result_error("There is no app '$app_id' in the app installer.");
	if (($why = installer_offered($app['id'], $admin)) !== '')
		return result_error($why);
	$acct = valid_username((string)$account) ? account_get($db, $account) : null;
	if (!$acct)
		return result_error("No hosting account '$account'.");
	$user = $acct['user'];
	$home = '/home/'.$user;
	if (!plugin_filter('account.active', true, $user))
		return result_error('This account is suspended.');
	$targets = installer_targets($user);
	list($c, $err) = installer_install_check($user, $app, $o, $targets);
	if (!$c)
		return result_error($err);
	$domain = $c['domain'];
	$path = $c['path'];
	if (($e = limit_allows($user, 'app_install', array('app' => $app['id'], 'domain' => $domain, 'path' => $path))) !== '')
		return result_error($e);
	$doc = rtrim(wp_site_docroot($user, $path, $domain), '/');
	if (strpos($doc, $home.'/') !== 0)
		return result_error('This site\'s folder is not in your home folder.');
	$site = $domain.($path !== '' ? '/'.$path : '');

	list($pkg, $err) = installer_fetch($app['id'], $c['version']);
	if ($pkg === '')
		return result_error($err);

	/* other sites' folders and other installs inside the new one stay (not in an app that keeps
	   its folder to itself: then the folder must be empty) */
	$keep = array();
	foreach ($app['nested'] ? $targets : array() as $x) {
		$dirs = array(rtrim($x['docroot'], '/'));
		foreach (array_keys($x['taken']) as $p)
			if ((string)$p !== '')
				$dirs[] = rtrim($x['docroot'], '/').'/'.$p;
		foreach ($dirs as $d)
			if (dirname($d) === $doc)
				$keep[] = basename($d);
	}
	$prep = files_run($user, array('verb' => 'wpprep', 'path' => substr($doc, strlen($home) + 1),
	                               'stage' => '.reqad-inst-'.bin2hex(random_bytes(6)), 'keep' => array_values(array_unique($keep))), null, null, 60);
	if (empty($prep['ok'])) {
		$r = files_result($prep);
		if (($prep['code'] ?? '') !== 'notempty')
			return result_error($r['error']);
		/* an app the lists do not know (installed by hand): say which */
		$other = installer_detect($user, substr($doc, strlen($home) + 1));
		return result_error($other !== '' ? $other.' is already installed in this folder. Uninstall it first, or choose another folder.'
		                                  : $r['error'].' '.$app['name'].' goes into an empty folder: move those files away first, or choose another folder.');
	}
	$stage_rel = (string)$prep['stage'];
	$made = (string)($prep['made'] ?? '');
	$database = '';
	$ctx = null;
	$undo = function () use ($user, $stage_rel, $made, &$database, &$ctx, $app) {
		if ($ctx && $app['undo'] !== '' && function_exists($app['undo']))
			call_user_func($app['undo'], $ctx);
		files_run($user, array('verb' => 'delete', 'paths' => array($made !== '' ? $made : $stage_rel)), null, null, 300);
		if ($database !== '')
			database_delete($database);
	};

	$size = filesize($pkg);
	$un = files_run($user, array('verb' => 'instunpack', 'stage' => $stage_rel, 'kind' => installer_pkg_kind($c['version']['url']),
	                             'size' => $size, 'sha256' => $c['version']['sha256'],
	                             'strip' => str_replace('{version}', $c['version']['version'], $app['strip']), 'strip_drop' => (bool)$app['strip_drop'],
	                             'inner' => (string)$app['inner']),
	                function ($pipe) use ($pkg) {
	                	$fh = fopen($pkg, 'rb');
	                	if ($fh) {
	                		stream_copy_to_stream($fh, $pipe);
	                		fclose($fh);
	                	}
	                }, null, 600);
	if (empty($un['ok'])) {
		$undo();
		return result_error($app['name'].' could not be unpacked: '.files_result($un)['error']);
	}

	/* a database and user of its own: <account>_<prefix>, _<prefix>2, ... */
	$dbs = mysql_rows('SHOW DATABASES');
	$users = mysql_rows('SELECT User FROM mysql.user');
	$name = '';
	for ($i = 1; $i <= 99 && $name === ''; $i++) {
		$n = $app['db_prefix'].($i > 1 ? $i : '');
		if (!in_array($user.'_'.$n, $dbs, true) && !in_array($user.'_'.$n, $users, true))
			$name = $n;
	}
	$dbpass = mailbox_random_password(24);
	$d = $name !== '' ? database_create(array('account' => $user, 'name' => $name, 'dbuser' => $name, 'password' => $dbpass))
	                  : result_error('There is no free database name left.');
	if (!$d['ok']) {
		$undo();
		return result_error('The database could not be made: '.$d['error']);
	}
	$database = $d['data']['database'];

	$url = ($c['site']['https'] ? 'https' : 'http').'://'.$domain.($path !== '' ? '/'.$path : '');
	$ctx = array('user' => $user, 'home' => $home, 'domain' => $domain, 'path' => $path, 'doc' => $doc,
	             'rel_doc' => substr($doc, strlen($home) + 1), 'stage' => $home.'/'.$stage_rel, 'stage_rel' => $stage_rel,
	             'php' => $c['php'], 'php_bin' => $c['php_bin'], 'version' => $c['version'], 'url' => $url,
	             'db_name' => $database, 'db_user' => $d['data']['user'], 'db_pass' => $dbpass,
	             'title' => $c['title'], 'admin_user' => $c['admin_user'], 'admin_name' => $c['admin_name'],
	             'admin_password' => $c['admin_password'], 'admin_email' => $c['admin_email'],
	             'rewrite' => false, 'web' => web_php_server($ini));
	$e = function_exists($app['install']) ? (string)call_user_func($app['install'], $ctx) : 'The app has no installer.';
	if ($e !== '') {
		$undo();
		return result_error($app['name'].' could not be set up: '.$e);
	}
	$place = files_run($user, array('verb' => 'wpplace', 'stage' => $stage_rel), null, null, 120);
	if (empty($place['ok'])) {
		$undo();
		return result_error($app['name'].' could not be moved in place: '.files_result($place)['error']);
	}
	$database_made = $database;
	$database = '';                                  // from here on, it stays
	$admin_path = installer_admin_dir_read($app, $user, $ctx['rel_doc']);

	$ins = $db->prepare('INSERT INTO app_installs (account, app, domain, path, version, db_name, db_user, admin_user, title, admin_path, created, updated)
	                     VALUES (:u, :a, :d, :p, :v, :db, :du, :au, :t, :ap, datetime("now"), datetime("now"))');
	foreach (array(':u' => $user, ':a' => $app['id'], ':d' => $domain, ':p' => $path, ':v' => $c['version']['version'],
	               ':db' => $database_made, ':du' => (string)$d['data']['user'], ':au' => $c['admin_user'],
	               ':t' => mb_substr($c['title'], 0, 255), ':ap' => $admin_path) as $k => $val)
		$ins->bindValue($k, $val, SQLITE3_TEXT);
	$ins->execute();
	$id = (int)$db->lastInsertRowID();

	$warn = array();
	/* pretty addresses: Apache reads the app's .htaccess (after() writes it); nginx sends a
	   folder's addresses to its own index.php when it has a location for it */
	if (web_php_server($ini) === 'nginx') {
		if ($path !== '') {
			if (($e = wordpress_vhost_folders($user, $domain)) !== '')
				$warn[] = 'The web server could not be set up for '.$app['name'].' in a folder, so its pages keep index.php in their addresses: '.$e;
			else
				$ctx['rewrite'] = true;
		} else {
			$s = domain_site($user, $domain);
			$ctx['rewrite'] = $s && strpos(account_vhost_file_read(redirect_vhost($s)), 'try_files $uri $uri/ /index.php') !== false;
		}
	} else
		$ctx['rewrite'] = 'apache';
	$ctx['id'] = $id;
	if ($app['vhost'] !== '' && ($e = installer_vhost_sync($user, $domain)) !== '')
		$warn[] = 'The web server could not be given the settings '.$app['name'].' needs: '.$e;
	if (($e = installer_cache_sync($domain)) !== '')
		$warn[] = 'The site\'s page cache could not be told to leave '.$app['name'].' out, so turn the page cache off for '.$domain.' (WordPress Toolkit): '.$e;
	if (function_exists($app['after']))
		$warn = array_merge($warn, (array)call_user_func($app['after'], $ctx));

	log_debug('[installer] '.auth_user().' installed '.$app['name'].' '.$c['version']['version'].' at '.$site.' ('.$database_made.')');
	plugin_hook('installer.created', array('account' => $user, 'app' => $app['id'], 'id' => $id, 'domain' => $domain, 'path' => $path,
	                                       'database' => $database_made, 'version' => $c['version']['version']));
	$row = installer_get($id);
	$data = array('install' => $row ? installer_public($row) : null, 'url' => $url.'/', 'admin_url' => $url.'/'.($admin_path !== '' ? $admin_path : $app['admin']),
	              'admin_user' => $c['admin_user'], 'admin_email' => $c['admin_email'], 'database' => $database_made,
	              'database_user' => $d['data']['user'], 'folder' => '~/'.$ctx['rel_doc'], 'version' => $c['version']['version']);
	if ($c['generated'])
		$data['admin_password'] = $c['admin_password'];
	return result_ok($app['name'].' '.$c['version']['version'].' is installed at '.$domain.($path !== '' ? '/'.$path : '').'.', $data, $warn);
}
