<?php
/*
 * OpenCart in the app installer (app/functions/installer.php): an online
 * shop. Its release zip keeps the shop in upload/ beside its docs and tools
 * (strip_drop). Its own command-line installer (install/cli_install.php)
 * makes the tables and writes config.php and admin/config.php; it runs in
 * the stage, so once in place DIR_OPENCART is put right. Its storage folder
 * (logs, sessions, cache, uploads, downloads and its Composer libraries in
 * vendor/) goes OUTSIDE the site's folder, to ~/opencart-storage/<site>, as
 * OpenCart's own dashboard asks; its install/ folder is deleted, as the
 * dashboard asks too. The admin folder is made as admin/; when its dashboard
 * renames it (Move admin), the Dashboard link follows (admin_dir).
 *
 * Updates as OpenCart's UPGRADE.md says: the new files over the shop but for
 * the two config files, then its upgrade script - the steps of
 * install/index.php?route=upgrade/upgrade_N, run here one after another from
 * the command line as its upgrade page runs them - then the new vendor/ into
 * the storage folder and install/ deleted again. Only within one minor
 * series (4.1.x.x): its makers support no other step.
 */

function installer_def_opencart() {
	return array(
		'name' => 'OpenCart',
		'category' => 'shop',
		'summary' => 'An online shop: products, orders, customers, payments and shipping, with extensions and themes.',
		'home' => 'https://www.opencart.com/',
		'admin' => 'admin/',
		'db_prefix' => 'oc',
		/* what its installer refuses to go on without (install/cli_install.php, controller/install/step_2.php) */
		'php_ext' => array('curl', 'gd', 'mbstring', 'mysqli', 'openssl', 'zip', 'zlib'),
		/* its installer takes a user name of 3 to 20 characters and a password of 5 to 20 */
		'pw_min' => 5,
		'pw_max' => 20,
		'user_len' => array(3, 20),
		'admin_name' => true,
		'where' => 'any',
		'strip' => 'upload',
		'strip_drop' => true,
		'install' => 'installer_opencart_install',
		'undo' => 'installer_opencart_undo',
		'after' => 'installer_opencart_after',
		/* back from a backup or another server: the same (paths in its config files, .htaccess) */
		'moved' => 'installer_opencart_after',
		'version' => 'installer_opencart_version',
		'vhost' => 'installer_opencart_vhost',
		/* a dashboard folder renamed from its dashboard (Move admin): its link follows */
		'admin_dir' => 'installer_opencart_admin_rel',
		/* found in a site (installer_scan()): OpenCart 4, whose settings name its database */
		'markers' => array('system/startup.php', 'system/framework.php', 'config.php', 'admin/config.php', 'catalog/controller/startup/seo_url.php'),
		'skip' => array('admin', 'catalog', 'extension', 'image', 'install', 'system'),
		'adopt' => 'installer_opencart_adopt',
		/* updates: never its config files, .htaccess, the shop's images or what is in a storage
		   folder still inside the shop (its vendor/ is the release's) */
		'update_sync' => array('exclude' => array('config.php', 'admin/config.php', '.htaccess', 'image/catalog/', 'image/cache/',
		                                          'system/storage/backup/', 'system/storage/cache/', 'system/storage/download/',
		                                          'system/storage/logs/', 'system/storage/marketplace/', 'system/storage/session/',
		                                          'system/storage/upload/')),
		'update_skip' => array('image/cache/', 'system/storage/cache/', 'system/storage/session/', 'system/storage/logs/'),
		'update_check' => 'installer_opencart_update_check',
		'update_run' => 'installer_opencart_update_run',
		'update_restored' => 'installer_opencart_update_restored',
		/* removing: the names at the top of its folder that are OpenCart's; its storage folder goes too */
		'own' => array('admin', 'catalog', 'extension', 'image', 'install', 'system', 'config.php', 'config-dist.php', 'index.php',
		               'cron.php', 'error.html', 'php.ini', 'robots.txt', '.htaccess', '.htaccess.txt'),
		'remove_paths' => 'installer_opencart_remove_paths',
	);
}

/* ~/opencart-storage/<domain>[-<folder>]: where a new install keeps its storage folder */
function installer_opencart_storage_rel(array $c) {
	return 'opencart-storage/'.$c['domain'].($c['path'] !== '' ? '-'.str_replace('/', '-', $c['path']) : '');
}

/* The define()s with a plain value in one of its config files (read, never run): name => value. */
function installer_opencart_conf($user, $rel_file) {
	$r = files_read($user, $rel_file);
	if (!$r['ok'])
		return null;
	$out = array();
	if (preg_match_all('/^\s*define\(\s*([\'"])([A-Z_]+)\1\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\)\s*;/m',
	                   installer_php_uncommented($r['data']['content']), $all, PREG_SET_ORDER))
		foreach ($all as $m)
			if (!isset($out[$m[2]]))
				$out[$m[2]] = stripslashes($m[3]);
	return $out;
}

/* Its install: config files from their -dist copies, its installer, the shop's name and the
   administrator's name, install/ deleted, storage moved out of the site's folder. '' or why. */
function installer_opencart_install(array $c) {
	$store = installer_opencart_storage_rel($c);
	$l = files_list($c['user'], $store);
	if (!empty($l['ok']))
		return '~/'.$store.' is there already (from an earlier OpenCart?). Move it away first.';
	$copy = '<?php foreach (array("config-dist.php" => "config.php", "admin/config-dist.php" => "admin/config.php") as $a => $b)'
	       .' if (!copy($a, $b)) { fwrite(STDERR, "$a could not be copied\n"); exit(2); } echo "REQAD-OK\n";';
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['stage_rel'], $copy);
	if ($rc !== 0 || strpos($out, 'REQAD-OK') === false)
		return 'its config files could not be made: '.installer_output_tail($out);
	$prefix = 'oc'.substr(str_shuffle('abcdefghijkmnpqrstuvwxyz23456789'), 0, 4).'_';
	list($rc, $out) = installer_php($c['user'], $c['php_bin'], array($c['stage'].'/install/cli_install.php', 'install',
		'--username', $c['admin_user'], '--email', $c['admin_email'], '--password', $c['admin_password'],
		'--http_server', rtrim($c['url'], '/').'/', '--language', 'en-gb', '--db_driver', 'mysqli', '--db_hostname', 'localhost',
		'--db_username', $c['db_user'], '--db_password', $c['db_pass'], '--db_database', $c['db_name'], '--db_port', '3306',
		'--db_prefix', $prefix), 300);
	if (strpos($out, 'SUCCESS! OpenCart successfully installed') === false) {
		$why = installer_output_tail($out, array($c['admin_password'], $c['db_pass']));
		return $rc === 124 ? 'its installer took too long ('.$why.')' : $why;
	}
	/* the shop's name and the administrator's (its installer names everybody John Doe) */
	$name = array_map(function ($x) { return mb_substr($x, 0, 32); }, explode(' ', $c['admin_name'], 2) + array('', ''));
	$set = <<<'PHP'
<?php
$p = json_decode($argv[1], true);
require getcwd().'/config.php';
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$db->set_charset('utf8mb4');
$q = function ($sql, array $v) use ($db) { $st = $db->prepare($sql); $st->bind_param(str_repeat('s', count($v)), ...$v); return $st->execute(); };
$ok = $q('UPDATE `'.DB_PREFIX.'user` SET `firstname` = ?, `lastname` = ? WHERE `user_id` = 1', array($p['first'], $p['last']));
$ok = $ok && $q('UPDATE `'.DB_PREFIX.'setting` SET `value` = ? WHERE `store_id` = 0 AND `key` = ?', array($p['title'], 'config_name'));
/* the title of its pages: config_description, per language */
$r = $db->query("SELECT `value` FROM `".DB_PREFIX."setting` WHERE `store_id` = 0 AND `key` = 'config_description'");
$d = $r && ($row = $r->fetch_row()) ? json_decode($row[0], true) : null;
if (is_array($d)) {
	foreach ($d as $lang => $x)
		if (is_array($x))
			$d[$lang]['meta_title'] = $p['title'];
	$ok = $ok && $q('UPDATE `'.DB_PREFIX.'setting` SET `value` = ? WHERE `store_id` = 0 AND `key` = ?', array(json_encode($d), 'config_description'));
}
echo $ok ? "REQAD-OK\n" : "REQAD-FAILED\n";
PHP;
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['stage_rel'], $set,
	                                     array(json_encode(array('first' => $name[0], 'last' => $name[1], 'title' => $c['title']))));
	if (strpos($out, 'REQAD-OK') === false)
		return 'the shop\'s name could not be set: '.installer_output_tail($out);
	/* install/ goes (its dashboard asks for it), the storage folder moves out of the site */
	$d = files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['stage_rel'].'/install')), null, null, 120);
	if (empty($d['ok']))
		return 'its install folder could not be deleted: '.files_result($d)['error'];
	files_mkdir($c['user'], 'opencart-storage');
	$m = files_rename($c['user'], $c['stage_rel'].'/system/storage', $store);
	if (!$m['ok'])
		return 'its storage folder could not be moved to ~/'.$store.': '.$m['error'];
	foreach (array('config.php', 'admin/config.php') as $f) {
		$r = files_read($c['user'], $c['stage_rel'].'/'.$f);
		$text = $r['ok'] ? preg_replace('/^define\(\'DIR_STORAGE\',[^\n]*$/m', "define('DIR_STORAGE', '".addslashes($c['home'].'/'.$store.'/')."');",
		                                (string)$r['data']['content'], 1, $n) : '';
		if (!$r['ok'] || $n !== 1 || !files_save($c['user'], $c['stage_rel'].'/'.$f, $text, $r['data']['mtime'])['ok'])
			return $f.' could not be told where its storage folder is.';
	}
	return '';
}

/* A failed install: the storage folder it moved out goes too. */
function installer_opencart_undo(array $c) {
	files_run($c['user'], array('verb' => 'delete', 'paths' => array(installer_opencart_storage_rel($c))), null, null, 300);
}

/*
 * Once in place (or back from a backup or another server): DIR_OPENCART in
 * both config files is the site's folder (its installer wrote the stage's),
 * the files readable by the account only (PHP runs as the account; not with
 * Apache's own PHP), and on Apache its .htaccess from its .htaccess.txt (the
 * RewriteBase of a folder, Options fitted to the sites' AllowOverride), so
 * its SEO URLs work once they are turned on (System > Settings > Server).
 * Returns warnings.
 */
function installer_opencart_after(array $c) {
	$warn = array();
	$doc = rtrim($c['doc'], '/').'/';
	$ps = function_exists('php_site') ? php_site($c['user'], $c['domain']) : null;
	foreach (array('config.php', 'admin/config.php') as $f) {
		$rel = $c['rel_doc'].'/'.$f;
		$r = files_read($c['user'], $rel);
		if (!$r['ok']) {
			$warn[] = $f.' could not be read: '.$r['error'];
			continue;
		}
		$text = preg_replace('/^define\(\'DIR_OPENCART\',[^\n]*$/m', "define('DIR_OPENCART', '".addslashes($doc)."');", (string)$r['data']['content'], 1);
		if ($text !== $r['data']['content'] && !($w = files_save($c['user'], $rel, $text, $r['data']['mtime']))['ok'])
			$warn[] = $f.' could not be given the shop\'s folder: '.$w['error'];
		if (!$ps || $ps['handler'] !== 'mod_php')
			files_chmod($c['user'], $rel, '0640');
	}
	$conf = installer_opencart_conf($c['user'], $c['rel_doc'].'/config.php');
	$store = (string)($conf['DIR_STORAGE'] ?? '');
	if ($store !== '' && strpos($store, '/home/'.$c['user'].'/') === 0 && empty(files_list($c['user'], substr(rtrim($store, '/'), strlen('/home/'.$c['user'].'/')))['ok']))
		$warn[] = 'Its storage folder '.$store.' is missing: OpenCart keeps its sessions and libraries there.';
	if ($c['rewrite'] === 'apache' && !files_read($c['user'], $c['rel_doc'].'/.htaccess')['ok']) {
		$h = files_read($c['user'], $c['rel_doc'].'/.htaccess.txt');
		if ($h['ok']) {
			$text = preg_replace('/^([ \t]*)RewriteBase \/[^\n]*$/m', '${1}RewriteBase /'.($c['path'] !== '' ? $c['path'].'/' : ''), (string)$h['data']['content'], 1);
			$w = files_save($c['user'], $c['rel_doc'].'/.htaccess', $text, null, true);
			if (!$w['ok'])
				$warn[] = '.htaccess could not be written, so its SEO URLs will not work: '.$w['error'];
			elseif (($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/.htaccess')) !== '')
				$warn[] = '.htaccess could not be fitted to this server (its pages may answer 500): '.$e;
		}
	}
	return $warn;
}

/* The version of the OpenCart in ~/<rel_doc>, '' when there is none. */
function installer_opencart_version($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/index.php');
	return $r['ok'] && preg_match("/define\('VERSION', '(\d+\.\d+\.\d+\.\d+)'\)/", (string)$r['data']['content'], $m) ? $m[1] : '';
}

/* An OpenCart found in ~/<rel_doc>: its database from config.php (read, never run). OpenCart 4 only. */
function installer_opencart_adopt($user, $rel_doc) {
	$v = installer_opencart_version($user, $rel_doc);
	if ($v === '' || version_compare($v, '4.0', '<'))
		return array('why' => 'only OpenCart 4 is looked after by the app installer.');
	$conf = installer_opencart_conf($user, trim($rel_doc, '/').'/config.php');
	if (!$conf)
		return array('why' => 'its config.php could not be read.');
	if (!in_array(strtolower((string)($conf['DB_DRIVER'] ?? '')), array('mysqli', 'pdo'), true))
		return array('why' => 'its database is not MySQL or MariaDB.');
	return array('db_name' => (string)($conf['DB_DATABASE'] ?? ''), 'db_user' => (string)($conf['DB_USERNAME'] ?? ''),
	             'db_host' => (string)($conf['DB_HOSTNAME'] ?? ''), 'title' => '');
}

/*
 * The web server, in front: what its .htaccess refuses on Apache - its
 * templates, settings and logs read as text, a storage folder still inside
 * the shop, install/ - for the shop's folder only. Apache (behind nginx as
 * well) reads the .htaccess itself; nginx serves static files past it, so
 * the rules go to nginx whenever it is in front. Its SEO URLs need Apache:
 * on nginx alone they stay off (OpenCart's default).
 */
function installer_opencart_vhost(array $r, $front, $php) {
	if ($front !== 'nginx')
		return '';
	$p = trim((string)$r['path'], '/');
	$pre = $p !== '' ? '/'.preg_quote($p) : '';
	return '# OpenCart at /'.$p."\n"
	      .'if ($uri ~ "^'.$pre.'/(?:system/storage/|install/|(?:admin|catalog|extension|system)/.*\.(?:twig|tpl|ini|log|txt)$)") { return 404; }';
}

/* Within one minor series only (4.1.0.0 - 4.1.0.3 to 4.1.0.4), as its makers' UPGRADE.md says. */
function installer_opencart_update_check($from, $to) {
	$a = array_slice(explode('.', (string)$from), 0, 2);
	$b = array_slice(explode('.', (string)$to), 0, 2);
	if ($a !== $b)
		return 'OpenCart '.$to.' takes no update from '.$from.' (its makers support updates within '.implode('.', $a).'.x only): move the shop to it by hand.';
	return '';
}

/* One step of its upgrade (install/index.php?route=upgrade/upgrade_N), as its upgrade page asks for it */
function installer_opencart_upgrade_code() {
	return <<<'PHP'
<?php
$p = json_decode($argv[1], true);
$base = $p['path'] !== '' ? '/'.$p['path'] : '';
$_GET = $_REQUEST = array('route' => $p['route'], 'admin' => $p['admin']);
$_POST = $_COOKIE = $_FILES = array();
$qs = 'route='.$p['route'].'&admin='.rawurlencode($p['admin']);
foreach (array('HTTP_HOST' => $p['host'], 'SERVER_NAME' => $p['host'], 'SERVER_PORT' => $p['https'] ? '443' : '80',
               'HTTPS' => $p['https'] ? 'on' : '', 'REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => $base.'/install/index.php',
               'PHP_SELF' => $base.'/install/index.php', 'SCRIPT_FILENAME' => __DIR__.'/index.php', 'QUERY_STRING' => $qs,
               'REQUEST_URI' => $base.'/install/index.php?'.$qs, 'DOCUMENT_ROOT' => $p['docroot'], 'REMOTE_ADDR' => '127.0.0.1',
               'HTTP_USER_AGENT' => 'reqad-installer', 'HTTP_ACCEPT' => 'application/json') as $k => $v)
	$_SERVER[$k] = $v;
unset($_SERVER['argv'], $_SERVER['argc']);
echo "REQAD-START\n";
require __DIR__.'/index.php';
PHP;
}

/* The name of its admin folder: admin/, or the one its dashboard renamed it to (the folder whose
   config.php is the Admin application's) */
function installer_opencart_admin_dir(array $c) {
	$l = files_list($c['user'], $c['rel_doc']);
	foreach ((array)($l['data']['entries'] ?? array()) as $e) {
		if ($e['t'] !== 'd' || $e['n'] === 'admin' || !preg_match('/^[A-Za-z0-9_.-]+$/', $e['n'])
		    || in_array($e['n'], array('catalog', 'extension', 'image', 'install', 'system'), true))
			continue;
		$r = files_read($c['user'], $c['rel_doc'].'/'.$e['n'].'/config.php');
		if ($r['ok'] && preg_match("/define\('APPLICATION',\s*'Admin'\)/", (string)$r['data']['content']))
			return $e['n'];
	}
	return 'admin';
}

/* The admin folder's name for the dashboard link ('' = admin/) */
function installer_opencart_admin_rel($user, $rel_doc) {
	$d = installer_opencart_admin_dir(array('user' => $user, 'rel_doc' => trim($rel_doc, '/')));
	return $d === 'admin' ? '' : $d;
}

/* The release's admin/ copied over the renamed admin folder $admin (its config.php stays), then
   admin/ deleted - what OpenCart's upgrade means to do. As the account. '' or the error. */
function installer_opencart_admin_merge(array $c, $admin) {
	if (empty(files_list($c['user'], $c['rel_doc'].'/admin')['ok']))
		return '';
	$code = <<<'PHP'
<?php
$p = json_decode($argv[1], true);
$from = $p['doc'].'/admin';
$to = $p['doc'].'/'.$p['admin'];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $f) {
	$rel = substr($f->getPathname(), strlen($from) + 1);
	if ($rel === 'config.php' || $f->isLink())
		continue;
	if ($f->isDir()) {
		if (!is_dir($to.'/'.$rel) && !mkdir($to.'/'.$rel, 0755))
			exit("REQAD-FAILED $rel
");
	} elseif (!copy($f->getPathname(), $to.'/'.$rel))
		exit("REQAD-FAILED $rel
");
}
echo "REQAD-OK
";
PHP;
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], $code,
	                                     array(json_encode(array('doc' => rtrim($c['doc'], '/'), 'admin' => $admin))), 600);
	if (strpos($out, 'REQAD-OK') === false)
		return 'the new admin files could not be copied into '.$admin.'/: '.installer_output_tail($out);
	$d = files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/admin')), null, null, 300);
	return empty($d['ok']) ? 'admin/ could not be deleted (its admin is '.$admin.'/): '.files_result($d)['error'] : '';
}

/* Its storage folder when it is outside the shop's folder (~/... relative, '' = inside or unknown) */
function installer_opencart_storage_out(array $c) {
	$conf = installer_opencart_conf($c['user'], $c['rel_doc'].'/config.php');
	$s = rtrim((string)($conf['DIR_STORAGE'] ?? ''), '/');
	$home = '/home/'.$c['user'].'/';
	if ($s === '' || strpos($s.'/', $home) !== 0 || strpos($s.'/', rtrim($c['doc'], '/').'/') === 0 || strpos($s, '..') !== false)
		return '';
	return substr($s, strlen($home));
}

/*
 * After the new files: its upgrade steps one after another, then (storage
 * outside the shop) the release's vendor/ into the storage folder - the old
 * one kept as vendor.reqad-old until the next update, for a rollback - and
 * the release's system/storage and install/ deleted. '' or the error.
 */
function installer_opencart_update_run(array $c) {
	$route = 'upgrade/upgrade_1';
	$https = strpos($c['url'], 'https://') === 0;
	/* a renamed admin folder gets the release's admin/ here (its upgrade's own move fails on
	   Linux: it never empties the old folder), and admin/ goes */
	$admin = installer_opencart_admin_dir($c);
	if ($admin !== 'admin' && ($e = installer_opencart_admin_merge($c, $admin)) !== '')
		return $e;
	for ($i = 0; $i < 40; $i++) {
		list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'].'/install', installer_opencart_upgrade_code(),
		                                     array(json_encode(array('route' => $route, 'host' => $c['domain'], 'https' => $https,
		                                                             'path' => $c['path'], 'docroot' => $c['doc'], 'admin' => $admin))), 900);
		$body = substr($out, (int)strpos($out, 'REQAD-START') + 11);
		$j = preg_match('/\{.*\}/s', $body, $m) ? json_decode($m[0], true) : null;
		if (!is_array($j))
			return 'its upgrade step '.$route.' gave no answer: '.installer_output_tail($body);
		if (!empty($j['error']))
			return 'its upgrade step '.$route.': '.strip_tags(html_entity_decode(is_array($j['error']) ? json_encode($j['error']) : (string)$j['error']));
		if (!empty($j['success']) || !empty($j['redirect']))
			break;
		if (empty($j['next']) || !preg_match('/route=(upgrade\/upgrade_\d+)/', html_entity_decode(str_replace('\\/', '/', (string)$j['next'])), $n))
			return 'its upgrade stopped after '.$route.' without saying it was done.';
		$route = $n[1];
	}
	if ($i >= 40)
		return 'its upgrade did not end.';
	$store = installer_opencart_storage_out($c);
	if ($store !== '' && !empty(files_list($c['user'], $c['rel_doc'].'/system/storage/vendor')['ok'])) {
		files_run($c['user'], array('verb' => 'delete', 'paths' => array($store.'/vendor.reqad-old')), null, null, 300);
		$have = !empty(files_list($c['user'], $store.'/vendor')['ok']);
		if ($have && !files_rename($c['user'], $store.'/vendor', $store.'/vendor.reqad-old')['ok'])
			return 'its libraries in ~/'.$store.'/vendor could not be put aside.';
		$m = files_rename($c['user'], $c['rel_doc'].'/system/storage/vendor', $store.'/vendor');
		if (!$m['ok'])
			return 'its new libraries could not be moved to ~/'.$store.'/vendor: '.$m['error'];
		files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/system/storage')), null, null, 300);
	}
	files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/install')), null, null, 300);
	/* its caches hold the old templates */
	if ($store !== '')
		foreach ((files_list($c['user'], $store.'/cache')['data']['entries'] ?? array()) as $e)
			if ($e['n'] !== 'index.html')
				files_run($c['user'], array('verb' => 'delete', 'paths' => array($store.'/cache/'.$e['n'])), null, null, 120);
	return '';
}

/* After a rollback: the libraries it had back in the storage folder, install/ gone. */
function installer_opencart_update_restored(array $c) {
	$store = installer_opencart_storage_out($c);
	if ($store !== '' && !empty(files_list($c['user'], $store.'/vendor.reqad-old')['ok'])) {
		files_run($c['user'], array('verb' => 'delete', 'paths' => array($store.'/vendor')), null, null, 300);
		files_rename($c['user'], $store.'/vendor.reqad-old', $store.'/vendor');
	}
	files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/install')), null, null, 300);
	return '';
}

/* Removing: its storage folder outside the shop (~/opencart-storage/<site>) goes with it */
function installer_opencart_remove_paths(array $c) {
	$s = installer_opencart_storage_out($c);
	return $s !== '' ? array($s) : array();
}
