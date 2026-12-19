<?php
/*
 * PrestaShop in the app installer (app/functions/installer.php): an online
 * shop. Its makers publish ready-made packages only as the Classic edition
 * (with their own service modules), a zip holding prestashop.zip beside an
 * unpacking script (engine key `inner`). Its command-line installer
 * (install/index_cli.php) runs in the stage: it makes the tables, the
 * languages (English and the country's), installs every module of the
 * package as its web installer does, renames admin/ to admin<random>/ and
 * deletes install/ - its dashboard refuses to open before both. The
 * administrator signs in with the email address (login 'email'); the name,
 * the password and the shop's name are written afterwards, straight into its
 * tables (its installer takes no = | ` in values and only plain names). No
 * demo products.
 *
 * Its dashboard folder has a name of its own per shop (admin_dir: the
 * folder holding bootstrap.php, init.php and index.php), kept in
 * app_installs.admin_path. Two links its installer makes in
 * <admin>/bundles/ point at the stage by absolute path: made relative once
 * in place (and after an update), so moves keep them.
 *
 * Updates are its makers' own Update Assistant (the autoupgrade module) run
 * from the command line on the "local" channel with the catalog's checked
 * package and its checksum list (update_files false: the engine does not
 * copy files itself): the panel puts the catalog's autoupgrade version into
 * modules/autoupgrade and both files into <admin>/autoupgrade/download/,
 * then runs `update:start --no-chain` step after step (its --action=),
 * keeping incompatible modules and overrides as they are. The engine's own
 * backup and rollback stay around it; the shop is in maintenance mode while
 * it runs (unless it was already).
 *
 * nginx: what its .htaccess files refuse (code, settings, logs, uploads)
 * whenever nginx is in front; when nginx runs PHP also its rewrites - the
 * dashboard's and the Admin API's front controllers (index.php/<path>,
 * read back from REQUEST_URI), product and category image addresses, /api.
 * The rewrites carry no flag: `last` at server level would also skip the
 * server's later rewrite-module lines - the password protected folders'
 * `set $reqad_protect off`, so every such request would ask for a password.
 */

function installer_def_prestashop() {
	return array(
		'name' => 'PrestaShop',
		'category' => 'shop',
		'summary' => 'An online shop: products, orders, customers, payments, shipping and taxes, with modules and themes.',
		'home' => 'https://www.prestashop-project.org/',
		'admin' => 'admin/',
		'db_prefix' => 'ps',
		/* what its installer checks for (classes/ConfigurationTest.php) */
		'php_ext' => array('curl', 'dom', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'simplexml', 'zip'),
		'pw_min' => 8,
		'pw_max' => 72,                 // bcrypt reads no further
		'login' => 'email',
		'admin_name' => true,
		'where' => 'any',
		'inner' => 'prestashop.zip',
		'install' => 'installer_prestashop_install',
		'after' => 'installer_prestashop_after',
		'moved' => 'installer_prestashop_after',
		'version' => 'installer_prestashop_version',
		'vhost' => 'installer_prestashop_vhost',
		'admin_dir' => 'installer_prestashop_admin_dir',
		/* found in a site (installer_scan()): PrestaShop 1.7.7 and later */
		'markers' => array('src/Core/Version.php', 'app/AppKernel.php', 'app/config/parameters.php', 'config/defines.inc.php', 'classes/Tools.php'),
		'skip' => array('app', 'bin', 'cache', 'classes', 'config', 'controllers', 'docs', 'download', 'img', 'install', 'js',
		                'localization', 'mails', 'modules', 'override', 'pdf', 'src', 'themes', 'tools', 'translations', 'upload',
		                'var', 'vendor', 'webservice', 'admin-api'),
		'adopt' => 'installer_prestashop_adopt',
		'update_files' => false,
		'update_skip' => array('var/cache/', 'img/tmp/'),
		'update_check' => 'installer_prestashop_update_check',
		'update_before' => 'installer_prestashop_update_before',
		'update_run' => 'installer_prestashop_update_run',
		'update_restored' => 'installer_prestashop_update_restored',
		/* removing: the names at the top of its folder that are PrestaShop's (its dashboard folder
		   as its installer names it; one renamed by hand stays and is named in the dialog) */
		'own' => array('admin', 'admin-api', 'admin[0-9][0-9][0-9]*', 'app', 'bin', 'cache', 'classes', 'config', 'controllers', 'docs',
		               'download', 'img', 'install', 'js', 'localization', 'mails', 'modules', 'override', 'pdf', 'src', 'themes',
		               'tools', 'translations', 'upload', 'var', 'vendor', 'webservice', 'LICENSES', 'autoload.php', 'composer.lock',
		               'error500.html', 'index.php', 'init.php', 'INSTALL.txt', 'Makefile', 'robots.txt', '.htaccess', '.env'),
	);
}

/* The two-letter country of the server's time zone (its installer's own list), for the
   shop's country, currency and taxes; 'us' when it names none. */
function installer_prestashop_country($user, $stage_rel, $tz) {
	$r = files_read($user, $stage_rel.'/install/data/iso_to_timezone.xml');
	if ($r['ok'] && preg_match('/<relation iso="([a-z]{2})" zone="'.preg_quote($tz, '/').'"/', (string)$r['data']['content'], $m))
		return $m[1];
	return 'us';
}

/* Its install, in the stage. '' or why. */
function installer_prestashop_install(array $c) {
	$tz = function_exists('system_timezone') ? (string)system_timezone() : '';
	if (!preg_match('#^[A-Za-z_]+(/[A-Za-z0-9_+-]+){0,2}$#', $tz))
		$tz = 'UTC';
	$country = installer_prestashop_country($c['user'], $c['stage_rel'], $tz);
	$prefix = 'ps'.substr(str_shuffle('abcdefghijkmnpqrstuvwxyz23456789'), 0, 4).'_';
	/* its installer's values may not hold = | `: the password, the administrator's name and an
	   address that has them are written afterwards. The shop's name never holds < > = { } (its
	   own rule for it, isGenericName) */
	$name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[<>={}|`\x00-\x1F]+/u', ' ', $c['title'])));
	if ($name === '')
		$name = 'Shop';
	$email = preg_match('/^[^=|`\s]+$/', $c['admin_email']) ? $c['admin_email'] : 'admin@example.com';
	$tmp_pw = mailbox_random_password(24);
	list($rc, $out) = installer_php($c['user'], $c['php_bin'], array($c['stage'].'/install/index_cli.php',
		'--domain='.$c['domain'], '--base_uri=/'.($c['path'] !== '' ? $c['path'].'/' : ''),
		'--db_server=localhost', '--db_user='.$c['db_user'], '--db_password='.$c['db_pass'], '--db_name='.$c['db_name'],
		'--prefix='.$prefix, '--db_clear=0', '--db_create=0', '--name='.$name,
		'--country='.$country, '--language=en', '--timezone='.$tz, '--firstname=Shop', '--lastname=Admin',
		'--password='.$tmp_pw, '--email='.$email, '--ssl='.(strpos($c['url'], 'https://') === 0 ? '1' : '0'),
		'--rewrite=1', '--fixtures=0'), 900);
	if (strpos($out, '-- Installation successful! --') === false) {
		$why = installer_output_tail($out, array($tmp_pw, $c['db_pass']));
		return $rc === 124 ? 'its installer took too long ('.$why.')' : $why;
	}
	/* the administrator and the shop's name as they were given */
	$n = $c['admin_name'] !== '' ? explode(' ', $c['admin_name'], 2) + array('', '') : array('Admin', '');
	$e = installer_prestashop_sql($c['user'], $c['php_bin'], $c['stage_rel'], array(
		array('UPDATE `PREFIX_employee` SET `firstname` = ?, `lastname` = ?, `email` = ?, `passwd` = ?, `last_passwd_gen` = NOW() WHERE `id_employee` = 1',
		      array(mb_substr($n[0], 0, 255), mb_substr($n[1], 0, 255), $c['admin_email'], password_hash($c['admin_password'], PASSWORD_BCRYPT))),
		array('UPDATE `PREFIX_configuration` SET `value` = ? WHERE `name` = \'PS_SHOP_EMAIL\'', array($c['admin_email'])),
	));
	if ($e !== '')
		return 'the administrator could not be given the name and password: '.$e;
	/* its installer renames admin/ and deletes install/ itself; one more check */
	if (installer_prestashop_admin_dir($c['user'], $c['stage_rel']) === '')
		return 'its dashboard folder was not found after the install.';
	if (!empty(files_list($c['user'], $c['stage_rel'].'/install')['ok'])) {
		$d = files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['stage_rel'].'/install')), null, null, 300);
		if (empty($d['ok']))
			return 'its install folder could not be deleted: '.files_result($d)['error'];
	}
	return '';
}

/*
 * Statements run as the account against the shop's database, whose settings
 * it reads from its own app/config/parameters.php (in ~/$dir_rel). $ops:
 * array(sql with PREFIX_ for its table prefix, values for its ?s). Returns
 * '' or the error; $answer gets what the last statement read (rows).
 */
function installer_prestashop_sql($user, $bin, $dir_rel, array $ops, &$answer = null) {
	$code = <<<'PHP'
<?php
$ops = json_decode($argv[1], true);
$p = (require getcwd().'/app/config/parameters.php')['parameters'];
mysqli_report(MYSQLI_REPORT_OFF);
$port = (int)($p['database_port'] ?? 0);
$host = (string)$p['database_host'];
if (strpos($host, ':') !== false && !$port) {
	list($host, $port) = explode(':', $host, 2);
	$port = (int)$port;
}
$db = @new mysqli($host, $p['database_user'], $p['database_password'], $p['database_name'], $port ?: 3306);
if ($db->connect_errno)
	exit("REQAD-FAILED the database: ".$db->connect_error."\n");
$db->set_charset('utf8mb4');
$rows = array();
foreach ($ops as $o) {
	$st = $db->prepare(str_replace('PREFIX_', $p['database_prefix'], $o[0]));
	if (!$st)
		exit("REQAD-FAILED ".$db->error."\n");
	if ($o[1])
		$st->bind_param(str_repeat('s', count($o[1])), ...$o[1]);
	if (!$st->execute())
		exit("REQAD-FAILED ".$st->error."\n");
	$r = $st->get_result();
	$rows = $r ? $r->fetch_all(MYSQLI_NUM) : array();
}
echo "REQAD-OK ".json_encode($rows)."\n";
PHP;
	list($rc, $out) = installer_php_code($user, $bin, $dir_rel, $code, array(json_encode($ops)), 120);
	if (!preg_match('/^REQAD-OK (.*)$/m', $out, $m)) {
		$answer = null;
		return installer_output_tail($out);
	}
	$answer = json_decode($m[1], true);
	return '';
}

/* Its dashboard folder in ~/<rel_doc> as it is named now ('' when there is none): a folder
   with its bootstrap.php, init.php and index.php - admin/, or what its installer or the
   shop's owner renamed it to. */
function installer_prestashop_admin_dir($user, $rel_doc) {
	$rel_doc = trim($rel_doc, '/');
	$l = files_list($user, $rel_doc);
	$core = array('admin-api', 'app', 'bin', 'cache', 'classes', 'config', 'controllers', 'docs', 'download', 'img', 'install', 'js',
	              'localization', 'mails', 'modules', 'override', 'pdf', 'src', 'themes', 'tools', 'translations', 'upload', 'var',
	              'vendor', 'webservice', 'LICENSES');
	$dirs = array();
	foreach ((array)($l['data']['entries'] ?? array()) as $e)
		if ($e['t'] === 'd' && preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $e['n']) && $e['n'][0] !== '.' && !in_array($e['n'], $core, true))
			$dirs[] = $e['n'];
	/* its own names first */
	usort($dirs, function ($a, $b) { return (int)(strpos($b, 'admin') === 0) - (int)(strpos($a, 'admin') === 0); });
	foreach (array_slice($dirs, 0, 20) as $d) {
		$in = files_list($user, $rel_doc.'/'.$d);
		$names = array_column((array)($in['data']['entries'] ?? array()), 'n');
		if (!array_diff(array('bootstrap.php', 'init.php', 'index.php'), $names) && in_array('themes', $names, true))
			return $d;
	}
	return '';
}

/*
 * Once in place (or back from a backup or another server): the links in
 * its dashboard's bundles/ made relative, its Symfony cache emptied (it
 * holds the folder's path), friendly addresses off when the web server
 * cannot give them, and on Apache its .htaccess fitted to the sites'
 * AllowOverride. Returns warnings.
 */
function installer_prestashop_after(array $c) {
	$warn = array();
	$admin = installer_prestashop_admin_dir($c['user'], $c['rel_doc']);
	if ($admin === '')
		return array('Its dashboard folder was not found in ~/'.$c['rel_doc'].'.');
	if (($e = installer_prestashop_links($c, $admin)) !== '')
		$warn[] = $e;
	foreach (array('prod', 'dev') as $env)
		if (!empty(files_list($c['user'], $c['rel_doc'].'/var/cache/'.$env)['ok']))
			files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/var/cache/'.$env)), null, null, 300);
	if ($c['rewrite'] === false) {
		$e = installer_prestashop_sql($c['user'], $c['php_bin'], $c['rel_doc'],
		                              array(array('UPDATE `PREFIX_configuration` SET `value` = \'0\' WHERE `name` = \'PS_REWRITING_SETTINGS\'', array())));
		if ($e !== '')
			$warn[] = 'Its friendly addresses could not be turned off (the web server cannot give them here): '.$e;
	}
	if ($c['rewrite'] === 'apache' && ($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/.htaccess')) !== '')
		$warn[] = '.htaccess could not be fitted to this server (its pages may answer 500): '.$e;
	return $warn;
}

/* The links in <admin>/bundles/ (assets of two of its libraries) made relative: its
   installer writes them with the stage's absolute path. '' or the error. */
function installer_prestashop_links(array $c, $admin) {
	$code = <<<'PHP'
<?php
$dir = getcwd().'/'.basename($argv[1]).'/bundles';
foreach (is_dir($dir) ? scandir($dir) : array() as $n) {
	$l = $dir.'/'.$n;
	if (!is_link($l) || ($t = readlink($l)) === false || $t[0] !== '/' || ($i = strpos($t, '/vendor/')) === false)
		continue;
	$rel = '../../vendor/'.substr($t, $i + 8);
	if (!@unlink($l) || !@symlink($rel, $l))
		exit("REQAD-FAILED $n\n");
}
echo "REQAD-OK\n";
PHP;
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], $code, array($admin), 60);
	return strpos($out, 'REQAD-OK') !== false ? '' : 'The links in its dashboard\'s bundles folder could not be made relative: '.installer_output_tail($out);
}

/* The version of the PrestaShop in ~/<rel_doc>, '' when there is none. */
function installer_prestashop_version($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/src/Core/Version.php');
	return $r['ok'] && preg_match("/const VERSION = '(\d+\.\d+\.\d+(?:\.\d+)?)'/", (string)$r['data']['content'], $m) ? $m[1] : '';
}

/* A PrestaShop found in ~/<rel_doc>: its database from app/config/parameters.php (read, never run). */
function installer_prestashop_adopt($user, $rel_doc) {
	$v = installer_prestashop_version($user, $rel_doc);
	if ($v === '' || version_compare($v, '1.7.7', '<'))
		return array('why' => 'only PrestaShop 1.7.7 and later is looked after by the app installer.');
	$r = files_read($user, trim($rel_doc, '/').'/app/config/parameters.php');
	if (!$r['ok'])
		return array('why' => 'its app/config/parameters.php could not be read.');
	$t = installer_php_uncommented((string)$r['data']['content']);
	$get = function ($k) use ($t) {
		return preg_match("/'".$k."'\s*=>\s*'((?:[^'\\\\]|\\\\.)*)'/", $t, $m) ? stripslashes($m[1]) : '';
	};
	$host = $get('database_host');
	return array('db_name' => $get('database_name'), 'db_user' => $get('database_user'), 'db_host' => $host !== '' ? $host : 'localhost', 'title' => '');
}

/*
 * The web server. In front (nginx serves files past Apache's .htaccess):
 * what its .htaccess files refuse - its code, settings, logs, mail
 * templates, customers' uploads, a module's PHP and settings, the
 * dashboard's backups and exports - for the shop's folder only. When nginx
 * runs PHP also its rewrites: the dashboard and the Admin API go to their
 * own index.php (Symfony reads the path back from REQUEST_URI), product and
 * category images by their friendly names, /api to its webservice.
 */
function installer_prestashop_vhost(array $r, $front, $php) {
	if ($front !== 'nginx')
		return '';
	$p = trim((string)$r['path'], '/');
	$pre = $p !== '' ? '/'.preg_quote($p) : '';
	$to = $p !== '' ? '/'.$p : '';
	$admin = trim((string)($r['admin_path'] ?? ''), '/');
	if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $admin))
		$admin = 'admin';
	$aq = preg_quote($admin);
	$out = '# PrestaShop at /'.$p."\n"
	      .'if ($uri ~ "^'.$pre.'/(?:app|bin|cache|classes|config|controllers|docs/(?!csv_import/)|download|install|localization|mails/(?!themes/)|override|src|var|vendor|tools/profiling|'.$aq.'/(?:backups|export|import|autoupgrade)|upload/[0-9a-f]{40})") { return 404; }'."\n"
	      .'if ($uri ~ "^'.$pre.'/(?:.*\.(?:tpl|twig|ya?ml|log|sql|lock|dist)|modules/.*(?:\.(?:php|txt|json|ini)|/config(?:_[a-z]+)?\.xml))$") { return 404; }';
	if ($php !== 'nginx')
		return $out;
	$out .= "\n".'rewrite "^('.$pre.'/(?:'.$aq.'|admin-api))/index\.php/" $1/index.php;'."\n"
	       .'if (!-e $request_filename) { rewrite "^('.$pre.'/(?:'.$aq.'|admin-api))/" $1/index.php; }'."\n"
	       .'rewrite "^'.$pre.'/api(?:/(.*))?$" '.$to.'/webservice/dispatcher.php?url=$1;'."\n"
	       .'rewrite "^'.$pre.'/upload/.+$" '.$to.'/index.php;'."\n"
	       .'rewrite "^'.$pre.'/c/([0-9]+)(|_thumb)(-[.*\w-]*)/.+(\.(?:jpe?g|webp|png|avif))$" '.$to.'/img/c/$1$2$3$4;'."\n"
	       .'rewrite "^'.$pre.'/c/([a-zA-Z_-]+)(|_thumb)(-[0-9]+)?/.+(\.(?:jpe?g|webp|png|avif))$" '.$to.'/img/c/$1$2$3$4;';
	/* product images: 1 to 7 digits, one folder per digit (as its .htaccess) */
	for ($n = 1; $n <= 7; $n++) {
		$digits = str_repeat('([0-9])', $n);
		$dirs = '';
		for ($k = 2; $k <= $n + 1; $k++)
			$dirs .= '$'.$k.'/';
		$out .= "\n".'rewrite "^'.$pre.'/('.$digits.'(?:-[\w-]*)?)/.+(\.(?:jpe?g|webp|png|avif))$" '.$to.'/img/p/'.$dirs.'$1$'.($n + 2).';';
	}
	return $out;
}

/* From 1.7 (its Update Assistant's own floor). */
function installer_prestashop_update_check($from, $to) {
	if (version_compare($from, '1.7.0', '<'))
		return 'PrestaShop '.$from.' takes no update from here: move the shop to '.$to.' with its own tools.';
	return '';
}

/* The maintenance switch: array(was on, '') or array(null, why). $on null = read it only. */
function installer_prestashop_maintenance(array $c, $enable_shop = null) {
	$ops = array();
	if ($enable_shop !== null)
		$ops[] = array('UPDATE `PREFIX_configuration` SET `value` = ? WHERE `name` = \'PS_SHOP_ENABLE\'', array($enable_shop ? '1' : '0'));
	$ops[] = array('SELECT `value` FROM `PREFIX_configuration` WHERE `name` = \'PS_SHOP_ENABLE\' LIMIT 1', array());
	$e = installer_prestashop_sql($c['user'], $c['php_bin'], $c['rel_doc'], $ops, $rows);
	return $e === '' ? array((string)($rows[0][0] ?? '1') === '1', '') : array(null, $e);
}

/* What its Update Assistant leaves in the dashboard folder (the release's files, its own temporary ones) */
function installer_prestashop_tool_clean(array $c, $admin) {
	foreach (array('download', 'tmp', 'latest') as $d)
		if (!empty(files_list($c['user'], $c['rel_doc'].'/'.$admin.'/autoupgrade/'.$d)['ok']))
			files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/'.$admin.'/autoupgrade/'.$d)), null, null, 300);
}

/* Before the backup: maintenance mode on (remembered in var/.reqad-maintenance when the shop
   was open, so it opens again afterwards), what an earlier update left behind gone. */
function installer_prestashop_update_before(array $c) {
	$admin = installer_prestashop_admin_dir($c['user'], $c['rel_doc']);
	if ($admin === '')
		return 'its dashboard folder was not found.';
	installer_prestashop_tool_clean($c, $admin);
	list($open, $e) = installer_prestashop_maintenance($c);
	if ($open === null)
		return $e;
	if ($open) {
		$w = files_save($c['user'], $c['rel_doc'].'/var/.reqad-maintenance', date('c')."\n", null, true, true);
		if (!$w['ok'])
			return 'var/.reqad-maintenance could not be written: '.$w['error'];
		list($ok, $e) = installer_prestashop_maintenance($c, false);
		if ($ok === null)
			return $e;
	}
	return '';
}

/* The shop open again when the panel closed it. */
function installer_prestashop_reopen(array $c) {
	if (empty(files_read($c['user'], $c['rel_doc'].'/var/.reqad-maintenance')['ok']))
		return '';
	list($ok, $e) = installer_prestashop_maintenance($c, true);
	if ($ok === null)
		return 'the shop could not be taken out of maintenance mode: '.$e;
	files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/var/.reqad-maintenance')), null, null, 60);
	return '';
}

/* The version in modules/autoupgrade/config.xml ('' = none) */
function installer_prestashop_tool_version(array $c) {
	$r = files_read($c['user'], $c['rel_doc'].'/modules/autoupgrade/config.xml');
	return $r['ok'] && preg_match('/<version>\s*(?:<!\[CDATA\[)?\s*([0-9][0-9.]*)/', (string)$r['data']['content'], $m) ? $m[1] : '';
}

/* $file (root's, checked) streamed into ~/<dir_rel>/<name> as the account */
function installer_prestashop_put(array $c, $file, $dir_rel, $name) {
	$u = files_run($c['user'], array('verb' => 'upload', 'dir' => $dir_rel, 'name' => $name, 'size' => filesize($file), 'overwrite' => true),
	               function ($pipe) use ($file) {
	               	$fh = fopen($file, 'rb');
	               	if ($fh) {
	               		stream_copy_to_stream($fh, $pipe);
	               		fclose($fh);
	               	}
	               }, null, 600);
	return empty($u['ok']) ? $name.' could not be put in ~/'.$dir_rel.': '.files_result($u)['error'] : '';
}

/*
 * The update: the catalog's Update Assistant in modules/autoupgrade, the
 * release and its checksum list in its download folder, then its steps one
 * by one until it says the shop is updated; its leftovers gone, the shop
 * open again, the links made relative, .htaccess fitted. '' or the error.
 */
function installer_prestashop_update_run(array $c) {
	$say = isset($c['say']) && is_callable($c['say']) ? $c['say'] : function ($l) {};
	$tool = (array)($c['package_entry']['files']['autoupgrade'] ?? array());
	if (empty($c['files']['autoupgrade']) || empty($c['files']['xml']) || empty($tool['sha256']))
		return 'the catalog names no Update Assistant or checksum list for '.$c['to'].'.';
	$admin = installer_prestashop_admin_dir($c['user'], $c['rel_doc']);
	if ($admin === '')
		return 'its dashboard folder was not found.';

	/* its Update Assistant, the catalog's version */
	if (installer_prestashop_tool_version($c) !== (string)$tool['version']) {
		$st = files_run($c['user'], array('verb' => 'inststage', 'path' => $c['rel_doc'].'/modules', 'stage' => '.reqad-inst-'.bin2hex(random_bytes(6))), null, null, 60);
		if (empty($st['ok']))
			return 'its Update Assistant could not be unpacked: '.files_result($st)['error'];
		$stage = (string)$st['stage'];
		$file = $c['files']['autoupgrade'];
		$un = files_run($c['user'], array('verb' => 'instunpack', 'stage' => $stage, 'kind' => 'zip', 'size' => filesize($file),
		                                  'sha256' => $tool['sha256'], 'strip' => 'autoupgrade'),
		                function ($pipe) use ($file) {
		                	$fh = fopen($file, 'rb');
		                	if ($fh) {
		                		stream_copy_to_stream($fh, $pipe);
		                		fclose($fh);
		                	}
		                }, null, 300);
		$e = '';
		if (empty($un['ok']))
			$e = 'its Update Assistant could not be unpacked: '.files_result($un)['error'];
		elseif (!empty(files_list($c['user'], $c['rel_doc'].'/modules/autoupgrade')['ok'])
		        && empty(files_run($c['user'], array('verb' => 'delete', 'paths' => array($c['rel_doc'].'/modules/autoupgrade')), null, null, 300)['ok']))
			$e = 'its old Update Assistant could not be taken out.';
		elseif (!files_rename($c['user'], $stage, $c['rel_doc'].'/modules/autoupgrade')['ok'])
			$e = 'its Update Assistant could not be put in modules/autoupgrade.';
		if ($e !== '') {
			files_run($c['user'], array('verb' => 'delete', 'paths' => array($stage)), null, null, 300);
			return $e;
		}
		$say('Update Assistant '.$tool['version'].' in modules/autoupgrade.');
	}

	/* the release and its checksum list where it looks for them */
	$dl = $c['rel_doc'].'/'.$admin.'/autoupgrade/download';
	foreach (array($admin.'/autoupgrade', $admin.'/autoupgrade/download') as $d)
		if (empty(files_list($c['user'], $c['rel_doc'].'/'.$d)['ok']) && !files_mkdir($c['user'], $c['rel_doc'].'/'.$d)['ok'])
			return '~/'.$c['rel_doc'].'/'.$d.' could not be made.';
	$zip = 'prestashop_'.$c['to'].'.zip';
	$xml = 'prestashop_'.$c['to'].'.xml';
	if (($e = installer_prestashop_put($c, $c['package'], $dl, $zip)) !== '' || ($e = installer_prestashop_put($c, $c['files']['xml'], $dl, $xml)) !== '')
		return $e;

	/* its steps, one command each (--no-chain: it would start the next with whatever php is first in PATH) */
	$console = $c['doc'].'/modules/autoupgrade/bin/console';
	$action = '';
	$done = false;
	for ($i = 0; $i < 80 && !$done; $i++) {
		$argv = array($console, 'update:start', '--no-chain', '--channel=local', '--zip='.$zip, '--xml='.$xml,
		              '--uninstall-incompatible-modules=0', '--disable-all-overrides=0');
		if ($action !== '')
			$argv[] = '--action='.$action;
		$argv[] = $admin;
		list($rc, $out) = installer_php($c['user'], $c['php_bin'], $argv, 1800);
		$info = array();
		foreach (explode("\n", $out) as $l)
			if (preg_match('/^(INFO|WARNING|ERROR|CRITICAL) - (.*)$/', trim($l), $m) && strpos($m[2], '$ ') !== 0
			    && strpos($m[2], 'Restart requested') === false)
				$info[] = $m[2];
		if ($info)
			$say(mb_substr(implode(' ', array_slice($info, -3)), 0, 400));
		if ($rc !== 0 || preg_match('/^(ERROR|CRITICAL) - /m', $out)) {
			/* the exception's own words (Symfony's console prints them under "In <file> line <n>:"), else its last lines */
			$why = preg_match('/In \S+ line \d+:\s*\n(.+?)\n\s*\n/s', $out, $m) ? trim(preg_replace('/\s+/', ' ', $m[1]))
			     : (preg_match_all('/^(?:ERROR|CRITICAL) - (.+)$/m', $out, $m) ? implode(' ', array_slice($m[1], -2)) : installer_output_tail($out, array(), 4));
			return 'its Update Assistant stopped'.($action !== '' ? ' at '.$action : '').': '.mb_substr($why, 0, 400);
		}
		if (preg_match_all('/--action=([A-Za-z]+)/', $out, $m) && strpos($out, 'Restart requested') !== false)
			$action = end($m[1]);
		else
			$done = true;
	}
	if (!$done)
		return 'its Update Assistant did not end.';
	installer_prestashop_tool_clean($c, $admin);
	if (($e = installer_prestashop_reopen($c)) !== '')
		return $e;
	if (($e = installer_prestashop_links($c, $admin)) !== '')
		$say($e);
	if ($c['web'] !== 'nginx' && ($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/.htaccess')) !== '')
		return '.htaccess could not be fitted to this server: '.$e;
	return '';
}

/* After a rollback: the shop open again, the Update Assistant's leftovers gone. */
function installer_prestashop_update_restored(array $c) {
	$admin = installer_prestashop_admin_dir($c['user'], $c['rel_doc']);
	if ($admin !== '')
		installer_prestashop_tool_clean($c, $admin);
	installer_prestashop_reopen($c);
	return '';
}
