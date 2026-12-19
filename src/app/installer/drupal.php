<?php
/*
 * Drupal in the app installer (app/functions/installer.php). The release
 * package (drupal-<version>.tar.gz: core, vendor/ and the site folders) is
 * unpacked into the stage; Drupal has no installer command of its own in the
 * package, so its install API (install_drupal(), as Drush calls it) runs
 * from a small script with the standard profile. Once in place the caches
 * are built again (they hold the stage's path), and settings.php gets the
 * site's address in trusted_host_patterns (and Drupal 12's default for
 * enable_html5_validation, so its status report has nothing to ask).
 */

function installer_def_drupal() {
	return array(
		'name' => 'Drupal',
		'category' => 'cms',
		'summary' => 'Websites and online platforms with structured content, users, roles and many languages.',
		'home' => 'https://www.drupal.org/',
		'admin' => 'user/login',
		'db_prefix' => 'drp',
		/* core/composer.json's ext-* (date, filter, hash, pcre, session, spl are always built in) */
		'php_ext' => array('dom', 'gd', 'json', 'pdo', 'pdo_mysql', 'simplexml', 'tokenizer', 'xml', 'zlib'),
		'pw_min' => 0,
		'where' => 'any',
		'strip' => 'drupal-{version}',
		'install' => 'installer_drupal_install',
		'after' => 'installer_drupal_after',
		/* back from a backup or another server: caches built again, .htaccess fitted (the host names are kept) */
		'moved' => 'installer_drupal_after',
		'version' => 'installer_drupal_version',
		/* found in a site (installer_scan()): Drupal 8 and later, as its package lays it out (vendor/ inside) */
		'markers' => array('core/lib/Drupal.php', 'sites/default/settings.php', 'autoload.php', 'vendor/autoload.php'),
		'skip' => array('core', 'modules', 'profiles', 'recipes', 'sites', 'themes', 'vendor', 'libraries'),
		'adopt' => 'installer_drupal_adopt',
		'vhost' => 'installer_drupal_vhost',
		/* updates as Drupal's manual update of a package install: core/ and vendor/ replaced,
		   the files at the top and the README files written over, sites/default untouched */
		'update_sync' => array('exclude' => array('sites/default/'), 'replace' => array('core', 'vendor')),
		'update_skip' => array('sites/*/files/', 'sites/*/private/'),
		'update_run' => 'installer_drupal_update_run',
		'update_restored' => 'installer_drupal_update_restored',
		/* removing: the names at the top of its folder that are Drupal's (its packages', and the
		   libraries/ folder its modules use); anything else there stays */
		'own' => array('core', 'modules', 'profiles', 'recipes', 'sites', 'themes', 'vendor', 'libraries', 'autoload.php',
		               'autoload_runtime.php', 'composer.json', 'composer.lock', 'index.php', 'update.php', 'robots.txt', 'web.config',
		               '.htaccess', '.ht.router.php', '.csslintrc', '.editorconfig', '.eslintignore', '.eslintrc.json', '.gitattributes',
		               '.prettierignore', '.prettierrc.json', 'example.gitignore', 'INSTALL.txt', 'LICENSE.txt', 'README.md', 'README.txt'),
	);
}

/* install_drupal() with everything it would ask: the arguments come as one JSON in argv[1] */
function installer_drupal_install_code() {
	return <<<'PHP'
<?php
$p = json_decode($argv[1], true);
$base = $p['path'] !== '' ? '/'.$p['path'] : '';
foreach (array('HTTP_HOST' => $p['host'], 'SERVER_NAME' => $p['host'], 'SERVER_PORT' => $p['https'] ? '443' : '80',
               'HTTPS' => $p['https'] ? 'on' : '', 'REQUEST_URI' => $base.'/', 'SCRIPT_NAME' => $base.'/index.php',
               'SCRIPT_FILENAME' => getcwd().'/index.php', 'PHP_SELF' => $base.'/index.php', 'REQUEST_METHOD' => 'GET',
               'REMOTE_ADDR' => '127.0.0.1', 'SERVER_SOFTWARE' => 'reqad-installer', 'HTTP_USER_AGENT' => 'reqad-installer') as $k => $v)
	$_SERVER[$k] = $v;
$autoloader = require getcwd().'/autoload.php';
require_once getcwd().'/core/includes/install.core.inc';
$ns = 'Drupal\\mysql\\Driver\\Database\\mysql';
$settings = array(
	'interactive' => false,
	'parameters' => array('profile' => 'standard', 'langcode' => 'en'),
	'forms' => array(
		'install_settings_form' => array('driver' => $ns, $ns => array('database' => $p['db_name'], 'username' => $p['db_user'],
		                                 'password' => $p['db_pass'], 'host' => 'localhost', 'port' => '', 'prefix' => ''),
		                                 'op' => 'Save and continue'),
		'install_configure_form' => array('site_name' => $p['title'], 'site_mail' => $p['email'],
		                                  'account' => array('name' => $p['user'], 'mail' => $p['email'],
		                                                     'pass' => array('pass1' => $p['pass'], 'pass2' => $p['pass'])),
		                                  'enable_update_status_module' => true, 'enable_update_status_emails' => true,
		                                  'op' => 'Save and continue'),
	),
);
try {
	install_drupal($autoloader, $settings);
} catch (\Throwable $e) {
	fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
	exit(3);
}
echo "REQAD-DRUPAL-INSTALLED\n";
PHP;
}

/* Run Drupal's install in the stage: '' or why it failed. */
function installer_drupal_install(array $c) {
	$args = array('host' => $c['domain'], 'path' => $c['path'], 'https' => strncmp($c['url'], 'https:', 6) === 0,
	              'db_name' => $c['db_name'], 'db_user' => $c['db_user'], 'db_pass' => $c['db_pass'], 'title' => $c['title'],
	              'email' => $c['admin_email'], 'user' => $c['admin_user'], 'pass' => $c['admin_password']);
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['stage_rel'], installer_drupal_install_code(),
	                                     array(json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 600);
	if ($rc === 0 && strpos($out, 'REQAD-DRUPAL-INSTALLED') !== false)
		return '';
	$why = installer_output_tail($out, array($c['admin_password'], $c['db_pass']));
	return $rc === 124 ? 'its installer took too long ('.$why.')' : ($why !== '' ? $why : 'its installer stopped (exit '.$rc.').');
}

/* drupal_rebuild() in the site's folder: its caches remember the stage */
function installer_drupal_rebuild_code() {
	return <<<'PHP'
<?php
$p = json_decode($argv[1], true);
$base = $p['path'] !== '' ? '/'.$p['path'] : '';
foreach (array('HTTP_HOST' => $p['host'], 'SERVER_NAME' => $p['host'], 'REQUEST_URI' => $base.'/', 'SCRIPT_NAME' => $base.'/index.php',
               'SCRIPT_FILENAME' => getcwd().'/index.php', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1') as $k => $v)
	$_SERVER[$k] = $v;
$autoloader = require getcwd().'/autoload.php';
require_once getcwd().'/core/includes/utility.inc';
$request = \Symfony\Component\HttpFoundation\Request::createFromGlobals();
\Drupal\Core\DrupalKernel::bootEnvironment();
\Drupal\Core\Site\Settings::initialize(getcwd(), \Drupal\Core\DrupalKernel::findSitePath($request), $autoloader);
drupal_rebuild($autoloader, $request);
echo "REQAD-DRUPAL-REBUILT\n";
PHP;
}

/*
 * Once in place: the caches built again, settings.php told which host names
 * are the site's (trusted_host_patterns: Drupal's status report asks for
 * them), the settings file and its folder read-only again. Pretty addresses
 * need nothing more: Drupal's .htaccess comes in the package (Apache: fitted
 * to the sites' AllowOverride, installer_htaccess_fit()), and
 * nginx sends a folder's addresses to its index.php through the folder's
 * location (wordpress_vhost_folders()). Returns warnings.
 */
function installer_drupal_after(array $c) {
	$warn = array();
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], installer_drupal_rebuild_code(),
	                                     array(json_encode(array('host' => $c['domain'], 'path' => $c['path']))), 300);
	if ($rc !== 0 || strpos($out, 'REQAD-DRUPAL-REBUILT') === false)
		$warn[] = 'Drupal\'s caches could not be built again; empty them in its dashboard (Configuration > Performance) if a page shows an error: '
		          .installer_output_tail($out);
	$f = $c['rel_doc'].'/sites/default/settings.php';
	$r = files_read($c['user'], $f);
	/* host names the site names itself (a site found in a site, or moved here) stay as they are */
	if ($r['ok'] && strpos((string)$r['data']['content'], 'reqad-installer') === false
	    && !preg_match('/^\s*\$settings\s*\[\s*[\'"]trusted_host_patterns[\'"]\s*\]\s*=/m', (string)$r['data']['content'])) {
		$host = preg_replace('/^www\./', '', $c['domain']);
		$pats = array('^'.preg_quote($host).'$', '^www\.'.preg_quote($host).'$');
		/* + Drupal 12's default for HTML5 form validation, set now: a new site has no forms that rely on the old one */
		$text = rtrim((string)$r['data']['content'])."\n\n// reqad-installer: the host names this site answers to\n"
		      ."\$settings['trusted_host_patterns'] = ".var_export($pats, true).";\n"
		      ."\$settings['enable_html5_validation'] = FALSE;\n";
		/* Drupal left them read-only; the save writes a new file beside it */
		files_chmod($c['user'], $c['rel_doc'].'/sites/default', '0755');
		files_chmod($c['user'], $f, '0644');
		$w = files_save($c['user'], $f, $text, $r['data']['mtime'], false, true);
		if (!$w['ok'])
			$warn[] = 'settings.php could not be given the site\'s host names (trusted_host_patterns): '.$w['error'];
	}
	files_chmod($c['user'], $f, '0444');
	files_chmod($c['user'], $c['rel_doc'].'/sites/default', '0555');
	/* Apache: the .htaccess files Drupal ships and writes turn ExecCGI and Includes off, which the
	   sites' AllowOverride does not let them name (500 - for every image under files/ too). Drupal
	   writes the files/ one only when it is missing, so this holds. */
	if ($c['rewrite'] === 'apache')
		foreach (array('.htaccess' => '', 'vendor/.htaccess' => '0444', 'sites/default/files/.htaccess' => '0444') as $h => $mode)
			if (($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/'.$h, $mode)) !== '')
				$warn[] = $h.' could not be fitted to this server (its pages may answer 500): '.$e;
	return $warn;
}

/*
 * A Drupal found in ~/<rel_doc>: its database from settings.php (read, never
 * run). Only one laid out as its release package is (what updates here
 * replace: core/ and vendor/); one whose composer.json asks for more than
 * Drupal's own packages is managed with Composer, and replacing vendor/
 * would drop what Composer put there.
 */
function installer_drupal_adopt($user, $rel_doc) {
	$rel = trim($rel_doc, '/');
	$cj = files_read($user, $rel.'/composer.json');
	$j = $cj['ok'] ? json_decode((string)$cj['data']['content'], true) : null;
	if (!is_array($j))
		return array('why' => 'it has no composer.json as Drupal\'s package has, so it is not known how it was put together.');
	foreach (array_keys((array)($j['require'] ?? array())) as $pkg)
		if (!preg_match('#^(composer/installers|drupal/core|drupal/core-[a-z-]+)$#', (string)$pkg))
			return array('why' => 'it is managed with Composer (it asks for '.mb_substr((string)$pkg, 0, 80).'), so update it with Composer.');
	$r = files_read($user, $rel.'/sites/default/settings.php');
	if (!$r['ok'])
		return array('why' => 'its settings.php could not be read.');
	$c = installer_php_uncommented($r['data']['content']);
	$out = array('db_name' => '', 'db_user' => '', 'db_host' => '', 'title' => '');
	if (preg_match_all('/\$databases\s*\[\s*([\'"])default\1\s*\]\s*\[\s*([\'"])default\2\s*\]\s*=\s*(?:array\s*\(|\[)(.*?)(?:\)|\])\s*;/s', $c, $all, PREG_SET_ORDER)) {
		$body = end($all)[3];
		foreach (array('database' => 'db_name', 'username' => 'db_user', 'host' => 'db_host', 'driver' => 'driver') as $k => $to)
			if (preg_match('/([\'"])'.$k.'\1\s*=>\s*([\'"])([^\'"]*)\2/', $body, $m))
				$out[$to] = $m[3];
		if (($out['driver'] ?? 'mysql') !== 'mysql')
			return array('why' => 'its database is not MySQL or MariaDB.');
	}
	return $out;
}

/* The version of the Drupal in ~/<rel_doc>, '' when there is none. */
function installer_drupal_version($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/core/lib/Drupal.php');
	return $r['ok'] && preg_match("/const VERSION = '([0-9][0-9.]*)'/", (string)$r['data']['content'], $m) ? $m[1] : '';
}

/*
 * nginx running PHP: what Drupal's .htaccess refuses on Apache - its code
 * and settings files read as text (.yml, .module, .twig...), composer and
 * package files, vendor/ and core's scripts. For the install's folder only.
 * Apache (in front or behind nginx) reads the .htaccess itself.
 */
function installer_drupal_vhost(array $r, $front, $php) {
	if ($php !== 'nginx')
		return '';
	$p = trim((string)$r['path'], '/');
	$pre = $p !== '' ? '/'.preg_quote($p) : '';
	return '# Drupal at /'.$p."\n"
	      .'if ($uri ~ "^'.$pre.'/(?:vendor/|core/scripts/|(?:.*/)?(?:composer\.(?:json|lock)|package\.json|yarn\.lock|web\.config)$|.*\.(?:engine|inc|install|make|module|profile|po|sh|sql|theme|twig|tpl|xtmpl|yml)$)") { return 404; }';
}

/*
 * Drupal's database updates (what update.php or drush updatedb run): the
 * pending hook_update_N() of every module in their order, then the
 * post-update functions, then the caches emptied. Run after the caches were
 * built again with the new code (installer_drupal_rebuild_code()).
 */
function installer_drupal_update_code() {
	return <<<'PHP'
<?php
$p = json_decode($argv[1], true);
$base = $p['path'] !== '' ? '/'.$p['path'] : '';
foreach (array('HTTP_HOST' => $p['host'], 'SERVER_NAME' => $p['host'], 'REQUEST_URI' => $base.'/', 'SCRIPT_NAME' => $base.'/index.php',
               'SCRIPT_FILENAME' => getcwd().'/index.php', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1') as $k => $v)
	$_SERVER[$k] = $v;
$autoloader = require getcwd().'/autoload.php';
$request = \Symfony\Component\HttpFoundation\Request::createFromGlobals();
$kernel = \Drupal\Core\DrupalKernel::createFromRequest($request, $autoloader, 'prod', FALSE);
$kernel->boot();
$kernel->preHandle($request);
require_once DRUPAL_ROOT.'/core/includes/install.inc';
require_once DRUPAL_ROOT.'/core/includes/update.inc';
drupal_load_updates();
if (function_exists('update_fix_compatibility'))
	update_fix_compatibility();
$start = array();
foreach (update_get_update_list() as $module => $u) {
	if (!empty($u['warning'])) {
		echo 'REQAD-DRUPAL-FAILED '.$module.': '.strip_tags((string)$u['warning'])."\n";
		exit(3);
	}
	if (!empty($u['pending']))
		$start[$module] = $u['start'];
}
$updates = $start ? update_resolve_dependencies($start) : array();
$map = array();
foreach ($updates as $f => $u)
	$map[$f] = !empty($u['reverse_paths']) ? array_keys($u['reverse_paths']) : array();
$context = array('sandbox' => array(), 'results' => array(), 'finished' => 1);
$done = 0;
foreach ($updates as $f => $u) {
	if (empty($u['allowed'])) {
		echo 'REQAD-DRUPAL-FAILED '.$f.' cannot run: an update it needs is missing.'."\n";
		exit(3);
	}
	$context['sandbox'] = array();
	do {
		$context['finished'] = 1;
		update_do_one($u['module'], $u['number'], $map[$f], $context);
	} while ($context['finished'] < 1 && empty($context['results']['#abort']));
	if (!empty($context['results']['#abort'])) {
		echo 'REQAD-DRUPAL-FAILED '.$f.': '.strip_tags(json_encode($context['results'][$u['module']][$u['number']] ?? array()))."\n";
		exit(3);
	}
	echo "update: $f\n";
	$done++;
}
foreach (\Drupal::service('update.post_update_registry')->getPendingUpdateFunctions() as $f) {
	$context['sandbox'] = array();
	do {
		$context['finished'] = 1;
		update_invoke_post_update($f, $context);
	} while ($context['finished'] < 1 && empty($context['results']['#abort']));
	if (!empty($context['results']['#abort'])) {
		echo 'REQAD-DRUPAL-FAILED '.$f."\n";
		exit(3);
	}
	echo "post-update: $f\n";
	$done++;
}
drupal_flush_all_caches();
echo "REQAD-DRUPAL-UPDATED $done\n";
PHP;
}

/* After the new files: caches built again, the database updated, .htaccess files fitted again (Apache: the release's replaced them). */
function installer_drupal_update_run(array $c) {
	$args = array(json_encode(array('host' => $c['domain'], 'path' => $c['path'])));
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], installer_drupal_rebuild_code(), $args, 300);
	if ($rc !== 0 || strpos($out, 'REQAD-DRUPAL-REBUILT') === false)
		return 'its caches could not be built again: '.installer_output_tail($out);
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], installer_drupal_update_code(), $args, 1200);
	if ($rc !== 0 || strpos($out, 'REQAD-DRUPAL-UPDATED') === false)
		return 'its database updates failed: '.installer_output_tail($out);
	if ($c['rewrite'] === 'apache')
		foreach (array('.htaccess' => '', 'vendor/.htaccess' => '0444') as $h => $mode)
			if (($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/'.$h, $mode)) !== '')
				return $h.' could not be fitted to this server: '.$e;
	return '';
}

/* After a rollback: the caches built again with the old code. */
function installer_drupal_update_restored(array $c) {
	installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], installer_drupal_rebuild_code(),
	                   array(json_encode(array('host' => $c['domain'], 'path' => $c['path']))), 300);
	return '';
}
