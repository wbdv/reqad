<?php
/*
 * Joomla in the app installer (app/functions/installer.php). The full
 * package is unpacked into the stage; its own command-line installer
 * (installation/joomla.php install, Joomla 4.3+) makes the tables, writes
 * configuration.php and deletes the installation folder. Since it runs in
 * the stage, the two paths configuration.php keeps are put right once the
 * site is in place.
 */

function installer_def_joomla() {
	return array(
		'name' => 'Joomla',
		'category' => 'cms',
		'summary' => 'Websites, blogs and online magazines, with thousands of extensions and templates.',
		'home' => 'https://www.joomla.org/',
		'admin' => 'administrator/',
		'db_prefix' => 'jml',
		/* what its installer refuses to go on without (installation/src/Model/ChecksModel.php) */
		'php_ext' => array('json', 'mbstring', 'mysqli', 'simplexml', 'xml', 'zlib'),
		/* its password rule (com_users' minimum length) */
		'pw_min' => 12,
		'admin_name' => true,
		'where' => 'any',
		'strip' => '',
		'install' => 'installer_joomla_install',
		'after' => 'installer_joomla_after',
		/* back from a backup or another server: the same (it keeps an .htaccess that is there, never turns pretty addresses off) */
		'moved' => 'installer_joomla_after',
		'version' => 'installer_joomla_version',
		/* found in a site (installer_scan()): Joomla 3.8 and later have the version file; its settings name its database */
		'markers' => array('libraries/src/Version.php', 'configuration.php', 'administrator/index.php'),
		'skip' => array('administrator', 'api', 'bin', 'cache', 'cli', 'components', 'images', 'includes', 'installation', 'language',
		                'layouts', 'libraries', 'media', 'modules', 'plugins', 'templates', 'tmp'),
		'adopt' => 'installer_joomla_adopt',
		/* updates: the full package over the site (as Joomla's own updater unpacks its update
		   package), never its installer, configuration, media or caches; then its own finishing step */
		'update_sync' => array('exclude' => array('installation/', 'images/', 'configuration.php', '.htaccess', 'tmp/', 'cache/',
		                                          'administrator/cache/', 'administrator/logs/')),
		'update_skip' => array('images/', 'tmp/', 'cache/', 'administrator/cache/', 'administrator/logs/'),
		'update_check' => 'installer_joomla_update_check',
		'update_run' => 'installer_joomla_update_run',
		/* removing: the names at the top of its folder that are Joomla's (its packages', and what it
		   writes); anything else there stays */
		'own' => array('administrator', 'api', 'bin', 'cache', 'cli', 'components', 'files', 'images', 'includes', 'installation',
		               'language', 'layouts', 'libraries', 'logs', 'media', 'modules', 'plugins', 'templates', 'tmp', 'index.php',
		               'configuration.php', 'configuration.php-dist', '.htaccess', 'htaccess.txt', 'web.config', 'web.config.txt',
		               'LICENSE.txt', 'README.txt', 'robots.txt', 'robots.txt.dist'),
	);
}

/* Run Joomla's installer in the stage: '' or why it failed. */
function installer_joomla_install(array $c) {
	$script = $c['stage'].'/installation/joomla.php';
	/* a prefix of its own: j + 4 letters/digits */
	$prefix = 'j'.substr(str_shuffle('abcdefghijkmnpqrstuvwxyz23456789'), 0, 4).'_';
	$argv = array($script, 'install',
	              '--site-name='.$c['title'], '--admin-user='.$c['admin_name'], '--admin-username='.$c['admin_user'],
	              '--admin-password='.$c['admin_password'], '--admin-email='.$c['admin_email'],
	              '--db-type=mysqli', '--db-host=localhost', '--db-user='.$c['db_user'], '--db-pass='.$c['db_pass'],
	              '--db-name='.$c['db_name'], '--db-prefix='.$prefix, '--db-encryption=0');
	list($rc, $out) = installer_php($c['user'], $c['php_bin'], $argv, 300);
	if ($rc === 0 && strpos($out, 'Joomla has been installed') !== false)
		return '';
	$why = installer_output_tail($out, array($c['admin_password'], $c['db_pass']));
	return $rc === 124 ? 'its installer took too long ('.$why.')' : $why;
}

/*
 * Once in place: configuration.php's log and tmp folders point at the site
 * (not the stage), pretty addresses on when the web server sends them to
 * index.php ($c['rewrite']: true = nginx has a location for it, 'apache' =
 * .htaccess, which is made here from Joomla's htaccess.txt), and the file is
 * readable by the account only. Returns warnings.
 */
function installer_joomla_after(array $c) {
	$warn = array();
	$rewrite = (bool)$c['rewrite'];
	if ($c['rewrite'] === 'apache') {
		$h = files_read($c['user'], $c['rel_doc'].'/htaccess.txt');
		$have = files_read($c['user'], $c['rel_doc'].'/.htaccess');
		if ($have['ok'])
			$rewrite = strpos((string)$have['data']['content'], 'RewriteEngine On') !== false;
		elseif (!$h['ok'])
			$rewrite = false;
		else {
			$text = preg_replace('/^([ \t]*)# RewriteBase \/[ \t]*$/m', '${1}RewriteBase /'.($c['path'] !== '' ? $c['path'].'/' : ''),
			                     (string)$h['data']['content'], 1);
			/* the sites' AllowOverride lets .htaccess turn on SymLinksIfOwnerMatch, not FollowSymLinks
			   (that line alone answers every page with 500); mod_rewrite works with either */
			$text = preg_replace('/^([ \t]*)Options \+FollowSymlinks[ \t]*$/mi', '${1}Options +SymLinksIfOwnerMatch', $text);
			$w = files_save($c['user'], $c['rel_doc'].'/.htaccess', $text, null, true);
			if (!$w['ok']) {
				$warn[] = '.htaccess could not be written, so page addresses keep index.php: '.$w['error'];
				$rewrite = false;
			}
		}
	}
	$f = $c['rel_doc'].'/configuration.php';
	$r = files_read($c['user'], $f);
	if (!$r['ok'])
		return array_merge($warn, array('configuration.php could not be read: '.$r['error']));
	$conf = (string)$r['data']['content'];
	foreach (array('log_path' => $c['doc'].'/administrator/logs', 'tmp_path' => $c['doc'].'/tmp') as $k => $dir)
		$conf = preg_replace_callback('/^(\s*public \$'.$k.' = )\'[^\'\n]*\';/m', function ($m) use ($dir) {
			return $m[1]."'".addcslashes($dir, "'\\")."';";
		}, $conf, 1);
	if ($rewrite)
		$conf = preg_replace('/^(\s*public \$sef_rewrite = )(?:false|0|\'0\');/m', '${1}true;', $conf, 1);
	if ($conf !== $r['data']['content']) {
		$w = files_save($c['user'], $f, $conf, $r['data']['mtime']);
		if (!$w['ok'])
			$warn[] = 'configuration.php could not be finished (its log and temporary folders): '.$w['error'];
	}
	/* PHP running as the account reads it; Apache's own PHP (mod_php) is another user */
	$ps = function_exists('php_site') ? php_site($c['user'], $c['domain']) : null;
	if (!$ps || $ps['handler'] !== 'mod_php')
		files_chmod($c['user'], $f, '0640');
	return $warn;
}

/* A Joomla found in ~/<rel_doc>: its database and site name, from configuration.php (read, never run). */
function installer_joomla_adopt($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/configuration.php');
	if (!$r['ok'])
		return array('why' => 'its configuration.php could not be read.');
	$c = installer_php_uncommented($r['data']['content']);
	$get = function ($k) use ($c) {
		return preg_match('/\bpublic\s+\$'.$k.'\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*;/', $c, $m) ? stripslashes($m[1]) : '';
	};
	if (!in_array($get('dbtype'), array('mysqli', 'mysql', 'pdomysql'), true))
		return array('why' => 'its database is not MySQL or MariaDB.');
	return array('db_name' => $get('db'), 'db_user' => $get('user'), 'db_host' => $get('host'), 'title' => $get('sitename'));
}

/* The version of the Joomla in ~/<rel_doc>, '' when there is none. */
function installer_joomla_version($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/libraries/src/Version.php');
	if (!$r['ok'])
		return '';
	$v = array();
	foreach (array('MAJOR', 'MINOR', 'PATCH') as $k) {
		if (!preg_match('/const '.$k.'_VERSION\s*=\s*(\d+);/', (string)$r['data']['content'], $m))
			return '';
		$v[] = $m[1];
	}
	return implode('.', $v);
}

/* A new major version only from the last minor of the one before (x.4), as Joomla's own updater asks. */
function installer_joomla_update_check($from, $to) {
	$fm = installer_major($from);
	$tm = installer_major($to);
	if ($tm === $fm)
		return '';
	$minor = (int)(explode('.', (string)$from)[1] ?? 0);
	if ($tm - $fm > 1 || $minor < 4)
		return 'Joomla goes to '.$tm.' only from the newest '.($tm - 1).'.x: update it to '.($tm - 1).'.4 from its own dashboard first (System > Update > Joomla).';
	return '';
}

/*
 * Joomla's own finishing step of an update, as its command line's
 * core:update runs it once the files are in place (com_joomlaupdate's
 * UpdateModel::finaliseUpgrade(): the database schema, files it no longer
 * has deleted, its update sites), from a console command of our own - the
 * package came from the catalog, not from Joomla's update server.
 */
function installer_joomla_update_code() {
	return <<<'PHP'
<?php
/* the console reads its command from argv when it is made */
$_SERVER['argv'] = $argv = array('joomla.php', 'reqad:update-finalise');
$_SERVER['argc'] = $argc = 2;
const _JEXEC = 1;
define('JPATH_BASE', getcwd());
require_once JPATH_BASE.'/includes/defines.php';
require_once JPATH_BASE.'/includes/framework.php';
$container = \Joomla\CMS\Factory::getContainer();
$container->alias('session', 'session.cli')->alias('JSession', 'session.cli')
          ->alias(\Joomla\CMS\Session\Session::class, 'session.cli')->alias(\Joomla\Session\Session::class, 'session.cli')
          ->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
$app = $container->get(\Joomla\Console\Application::class);
\Joomla\CMS\Factory::$application = $app;
$cmd = new class extends \Joomla\Console\Command\AbstractCommand {
	protected static $defaultName = 'reqad:update-finalise';
	protected function doExecute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int {
		$app = $this->getApplication();
		$lang = \Joomla\CMS\Factory::getLanguage();
		$lang->load('lib_joomla', JPATH_ADMINISTRATOR);
		$lang->load('', JPATH_ADMINISTRATOR);
		$lang->load('com_joomlaupdate', JPATH_ADMINISTRATOR);
		$model = $app->bootComponent('com_joomlaupdate')->getMVCFactory($app)->createModel('Update', 'Administrator');
		$ok = $model->finaliseUpgrade();
		$errors = method_exists($model, 'getErrors') ? $model->getErrors() : array();
		if (!$ok) {
			$output->writeln('REQAD-JOOMLA-FAILED '.json_encode(array_map(function ($e) { return is_object($e) && method_exists($e, 'getMessage') ? $e->getMessage() : (string)(is_array($e) ? json_encode($e) : $e); }, (array)$errors)));
			return 2;
		}
		foreach (array(JPATH_ADMINISTRATOR.'/cache/autoload_psr4.php', JPATH_CACHE.'/autoload_psr4.php', JPATH_BASE.'/joomla.xml') as $f)
			if (is_file($f))
				@unlink($f);
		$model->purge();
		$output->writeln('REQAD-JOOMLA-UPDATED');
		return 0;
	}
};
$app->addCommand($cmd);
$app->execute();
PHP;
}

function installer_joomla_update_run(array $c) {
	list($rc, $out) = installer_php_code($c['user'], $c['php_bin'], $c['rel_doc'], installer_joomla_update_code(), array(), 900);
	if (strpos($out, 'REQAD-JOOMLA-UPDATED') !== false)
		return '';
	$why = installer_output_tail($out);
	return $rc === 124 ? 'it took too long ('.$why.')' : ($why !== '' ? $why : 'it stopped (exit '.$rc.').');
}
