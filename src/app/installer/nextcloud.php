<?php
/*
 * Nextcloud in the app installer (app/functions/installer.php): files,
 * calendars and contacts of its own, synced to computers and phones. Only
 * at the top of a site (its address is what the apps sign in to: a
 * subdomain such as cloud.example.com). The release package is unpacked into
 * the stage and its own `occ maintenance:install` sets it up; the files
 * people upload live OUTSIDE the site's folder, in ~/nextcloud-data/<domain>.
 * Once in place: its background jobs run from a cron job of the account
 * every 5 minutes, the site's PHP gets the memory Nextcloud asks for, and on
 * nginx the site's server gets what Nextcloud's own .htaccess does on Apache
 * (installer_nextcloud_vhost(): WebDAV methods, the DAV redirects, its
 * scripts with a path after them, folders never served).
 */

function installer_def_nextcloud() {
	return array(
		'name' => 'Nextcloud',
		'category' => 'files',
		'summary' => 'Your own cloud for files, calendars and contacts, synced to computers and phones.',
		'home' => 'https://nextcloud.com/',
		'admin' => '',
		'db_prefix' => 'nc',
		/* lib/private/legacy/OC_Util.php checkServer(): the modules it refuses to run without */
		'php_ext' => array('ctype', 'curl', 'dom', 'gd', 'hash', 'json', 'libxml', 'mbstring', 'openssl', 'pdo', 'pdo_mysql',
		                   'simplexml', 'xmlreader', 'xmlwriter', 'zip', 'zlib'),
		'pw_min' => 12,
		'where' => 'root',
		/* its updater stops on files in its folder it does not know: nothing else goes in there */
		'nested' => false,
		'strip' => 'nextcloud',
		'install' => 'installer_nextcloud_install',
		'undo' => 'installer_nextcloud_undo',
		'after' => 'installer_nextcloud_after',
		'moved' => 'installer_nextcloud_moved',
		'version' => 'installer_nextcloud_version',
		/* found in a site (installer_scan()): set up (config.php says installed), its database from config.php */
		'markers' => array('version.php', 'occ', 'status.php', 'config/config.php'),
		'skip' => array('3rdparty', 'apps', 'config', 'core', 'data', 'dist', 'l10n', 'lib', 'ocs', 'ocs-provider', 'ocm-provider',
		                'resources', 'themes', 'updater'),
		'adopt' => 'installer_nextcloud_adopt',
		'vhost' => 'installer_nextcloud_vhost',
		/* updates as Nextcloud's manual upgrade: the folder made like the new release, but for its
		   config files and the apps / themes an account added (its data is outside the folder) */
		'update_sync' => array('delete' => true, 'exclude' => array('config/*config.php', 'config/CAN_INSTALL', 'data/'),
		                       'keep_extra' => array('apps', 'themes')),
		'update_check' => 'installer_nextcloud_update_check',
		'update_before' => 'installer_nextcloud_update_before',
		'update_run' => 'installer_nextcloud_update_run',
		'update_restored' => 'installer_nextcloud_update_restored',
		/* removing: its folder is its own (own = '*'), and its data folder and cron job go too */
		'remove_paths' => 'installer_nextcloud_remove_paths',
		'remove' => 'installer_nextcloud_remove',
	);
}

/* ~/nextcloud-data/<domain>: the files people keep in it, outside the site's folder */
function installer_nextcloud_data_rel(array $c) {
	return 'nextcloud-data/'.$c['domain'];
}

/* One occ command as the account in ~/$dir_rel: array(rc, output). $apcu: the
   config names APCu as its cache, so the command line must have it too. */
function installer_nextcloud_occ(array $c, $dir_rel, array $args, $apcu = false, $timeout = 300) {
	$bin = $c['php_bin'];
	$argv = array_merge(array('/home/'.$c['user'].'/'.trim($dir_rel, '/').'/occ'), $args, array('--no-interaction'));
	if (!$apcu)
		return installer_php($c['user'], $bin, $argv, $timeout);
	return installer_php($c['user'], $bin, $argv, $timeout, array('apc.enable_cli=1'));
}

/* Its own installer in the stage, then its settings: '' or why it failed. */
function installer_nextcloud_install(array $c) {
	$data = installer_nextcloud_data_rel($c);
	$l = files_list($c['user'], $data);
	if (!empty($l['ok']) && !empty($l['data']['entries']))
		return '~/'.$data.' already holds files (from an earlier Nextcloud?). Move them away first.';
	if (empty($l['ok'])) {
		files_mkdir($c['user'], 'nextcloud-data');
		$m = files_mkdir($c['user'], $data);
		if (!$m['ok'])
			return 'Its data folder ~/'.$data.' could not be made: '.$m['error'];
	}
	list($rc, $out) = installer_nextcloud_occ($c, $c['stage_rel'], array('maintenance:install',
		'--database=mysql', '--database-name='.$c['db_name'], '--database-user='.$c['db_user'], '--database-pass='.$c['db_pass'],
		'--database-host=localhost', '--admin-user='.$c['admin_user'], '--admin-pass='.$c['admin_password'],
		'--admin-email='.$c['admin_email'], '--data-dir='.$c['home'].'/'.$data), false, 600);
	if ($rc !== 0 || stripos($out, 'successfully installed') === false) {
		$why = installer_output_tail($out, array($c['admin_password'], $c['db_pass']));
		return $rc === 124 ? 'its installer took too long ('.$why.')' : ($why !== '' ? $why : 'its installer stopped (exit '.$rc.').');
	}
	$host = $c['domain'];
	$sets = array(
		array('config:system:set', 'trusted_domains', '0', '--value='.$host),
		array('config:system:set', 'overwrite.cli.url', '--value='.$c['url'].'/'),
		/* addresses without index.php on Apache (its .htaccess, written once in place); nginx keeps
		   /index.php/... - the site's location / cannot send folders such as /apps/files/ to it */
		array('config:system:set', 'htaccess.RewriteBase', '--value=/'),
		/* background jobs from the account's cron job, at night when it can (UTC hour) */
		array('background:cron'),
		array('config:system:set', 'maintenance_window_start', '--type=integer', '--value=1'),
	);
	if (strpos($host, 'www.') !== 0)
		$sets[] = array('config:system:set', 'trusted_domains', '1', '--value=www.'.$host);
	foreach ($sets as $a) {
		list($rc, $out) = installer_nextcloud_occ($c, $c['stage_rel'], $a);
		if ($rc !== 0)
			return 'its setting '.$a[1].' could not be made: '.installer_output_tail($out);
	}
	return '';
}

/* A failed install: its data folder goes too (made by install above). */
function installer_nextcloud_undo(array $c) {
	files_run($c['user'], array('verb' => 'delete', 'paths' => array(installer_nextcloud_data_rel($c))), null, null, 300);
}

/*
 * Once in place: Apache's .htaccess gets Nextcloud's rules for addresses
 * without index.php, APCu becomes its cache when the site's PHP has it, its
 * background jobs get a cron job of the account (every 5 minutes, the
 * site's PHP), and the site's PHP the 512 MB of memory it asks for.
 * Returns warnings.
 */
function installer_nextcloud_after(array $c) {
	$warn = array();
	if ($c['web'] !== 'nginx') {
		list($rc, $out) = installer_nextcloud_occ($c, $c['rel_doc'], array('maintenance:update:htaccess'));
		if ($rc !== 0)
			$warn[] = 'Its .htaccess could not be given the rules for addresses without index.php: '.installer_output_tail($out);
		else
			installer_htaccess_fit($c['user'], $c['rel_doc'].'/.htaccess');
	}
	$apcu = in_array('apcu', installer_php_modules($c['php_bin']), true);
	if ($apcu) {
		list($rc, ) = installer_nextcloud_occ($c, $c['rel_doc'], array('config:system:set', 'memcache.local', '--value=\\OC\\Memcache\\APCu'), true);
		if ($rc !== 0)
			$apcu = false;
	}
	$cron = cron_add($c['user'], array('name' => 'Nextcloud background jobs ('.$c['domain'].')', 'schedule' => '*/5 * * * *', 'type' => 'command',
	                                   'command' => $c['php_bin'].($apcu ? ' -d apc.enable_cli=1' : '').' -f '.$c['doc'].'/cron.php'));
	if (!$cron['ok'])
		$warn[] = 'Its background jobs got no cron job, so add one that runs '.$c['doc'].'/cron.php every 5 minutes (Cron jobs): '.$cron['error'];
	$cur = php_settings_get($c['user'], $c['domain']);
	$ml = $cur['ok'] ? ($cur['data']['settings']['memory_limit'] ?? array()) : array();
	$mem = (string)(($ml['value'] ?? '') !== '' ? $ml['value'] : ($ml['default'] ?? ''));
	if ($mem !== '-1' && installer_nextcloud_bytes($mem) < 512 * 1048576) {
		$r = php_settings_set($c['user'], $c['domain'], array('memory_limit' => '512M'));
		if (!$r['ok'])
			$warn[] = 'Nextcloud asks for 512 MB of PHP memory; set memory_limit for '.$c['domain'].' in PHP settings: '.$r['error'];
	}
	return $warn;
}

/* "512M" in bytes (0 = not known) */
function installer_nextcloud_bytes($v) {
	if (!preg_match('/^\s*(\d+)\s*([kmg]?)\s*$/i', (string)$v, $m))
		return 0;
	return (int)$m[1] * array('' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824)[strtolower($m[2])];
}

/* A Nextcloud found in ~/<rel_doc>: its database from config/config.php (read, never run). */
function installer_nextcloud_adopt($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/config/config.php');
	if (!$r['ok'])
		return array('why' => 'its config/config.php could not be read.');
	$c = installer_php_uncommented($r['data']['content']);
	$get = function ($k) use ($c) {
		return preg_match('/([\'"])'.preg_quote($k, '/').'\1\s*=>\s*([\'"])((?:(?!\2)[^\\\\]|\\\\.)*)\2/', $c, $m) ? stripslashes($m[3]) : '';
	};
	if (!preg_match('/([\'"])installed\1\s*=>\s*true\b/i', $c))
		return array('why' => 'it is not set up yet (its config.php does not say installed).');
	if (!in_array($get('dbtype'), array('mysql', 'mariadb'), true))
		return array('why' => 'its database is not MySQL or MariaDB.');
	return array('db_name' => $get('dbname'), 'db_user' => $get('dbuser'), 'db_host' => $get('dbhost'), 'title' => '');
}

/* The version of the Nextcloud in ~/<rel_doc>, '' when there is none. */
function installer_nextcloud_version($user, $rel_doc) {
	$r = files_read($user, trim($rel_doc, '/').'/version.php');
	return $r['ok'] && preg_match("/OC_VersionString\s*=\s*'([0-9][0-9.]*)'/", (string)$r['data']['content'], $m) ? $m[1] : '';
}

/*
 * Apache in front: only the calendar / contacts discovery redirects (at the
 * VirtualHost, before the server's rule that keeps dot folders closed sees
 * them; the rest is Nextcloud's .htaccess). nginx in front of Apache: the
 * WebDAV methods and those redirects. nginx running PHP: all of what
 * Nextcloud's .htaccess and its documented nginx settings do,
 * at the top of the site's server (it is always the whole site): the WebDAV
 * methods its web pages and sync apps use (the template allows GET, POST,
 * HEAD, OPTIONS only), the calendar / contacts discovery addresses, its
 * scripts with a path after them (remote.php/dav/...: the path is read back
 * from REQUEST_URI), its code folders never served, and its JavaScript
 * modules (.mjs) with a JavaScript type - the server's mime.types may not
 * know them, and browsers refuse to run a module of another type (the
 * location is matched: the site's location / has no rule for .mjs).
 */
function installer_nextcloud_vhost(array $r, $front, $php) {
	$dav = '^(GET|POST|HEAD|OPTIONS|PUT|DELETE|MKCOL|COPY|MOVE|PROPFIND|PROPPATCH|LOCK|UNLOCK|REPORT|SEARCH)$';
	if ($front === 'httpd')
		return '# Nextcloud'."\n".'RedirectMatch 301 ^/\.well-known/(?:carddav|caldav)$ /remote.php/dav/';
	if ($php !== 'nginx')
		return '# Nextcloud'."\n".'allow_methods "'.$dav.'";'."\n".'rewrite ^/\.well-known/(?:carddav|caldav)$ /remote.php/dav/ permanent;';
	return '# Nextcloud'."\n"
	      .'allow_methods "'.$dav.'";'."\n"
	      .'if ($uri ~ "^/(?:build|tests|config|lib|3rdparty|templates|data)(?:$|/)") { return 404; }'."\n"
	      .'if ($uri ~ "^/(?:\.(?!well-known/)|autotest|occ|issue|indie|db_|console)") { return 404; }'."\n"
	      .'rewrite ^/\.well-known/(?:carddav|caldav)$ /remote.php/dav/ permanent;'."\n"
	      /* no `last`: at server level it would skip the later rewrite-module lines (the password
	         protected folders' set $reqad_protect off: every WebDAV request would ask for a password) */
	      .'rewrite ^/((?:index|remote|public|cron|status|ocs/v[12]|ocs-provider/index|ocm-provider/index|core/ajax/update|updater/index)\.php)/ /$1;'."\n"
	      .'location ~ \.mjs$ { types { text/javascript mjs; } try_files $uri =404; }';
}

/* One major version at a time (its upgrade refuses to skip one). */
function installer_nextcloud_update_check($from, $to) {
	$fm = installer_major($from);
	if (installer_major($to) - $fm > 1)
		return 'Nextcloud goes up one major version at a time: from '.$from.' to the newest '.($fm + 1).' first, with its own updater (Administration settings > Overview), then here.';
	return '';
}

/* occ with APCu on the command line when the site's PHP has it (the config may name it as the cache) */
function installer_nextcloud_occ_site(array $c, array $args, $timeout = 300) {
	$apcu = in_array('apcu', installer_php_modules($c['php_bin']), true);
	return installer_nextcloud_occ($c, $c['rel_doc'], $args, $apcu, $timeout);
}

function installer_nextcloud_update_before(array $c) {
	list($rc, $out) = installer_nextcloud_occ_site($c, array('maintenance:mode', '--on'));
	return $rc === 0 ? '' : installer_output_tail($out);
}

/*
 * After the new files: its upgrade (the database and the apps), maintenance
 * mode off, on Apache the .htaccess rules again (the release's .htaccess
 * replaced the one with them), and its cron job on the site's PHP.
 */
function installer_nextcloud_update_run(array $c) {
	list($rc, $out) = installer_nextcloud_occ_site($c, array('upgrade'), 1800);
	if ($rc !== 0)
		return 'occ upgrade: '.installer_output_tail($out);
	list($rc, $out) = installer_nextcloud_occ_site($c, array('maintenance:mode', '--off'));
	if ($rc !== 0)
		return 'maintenance mode could not be turned off: '.installer_output_tail($out);
	if ($c['web'] !== 'nginx') {
		list($rc, $out) = installer_nextcloud_occ_site($c, array('maintenance:update:htaccess'));
		if ($rc !== 0)
			return 'its .htaccess could not be given its rules again: '.installer_output_tail($out);
		if (($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/.htaccess')) !== '')
			return '.htaccess could not be fitted to this server: '.$e;
	}
	installer_nextcloud_cron_sync($c);
	return '';
}

/* After a rollback: the old version out of maintenance mode. */
function installer_nextcloud_update_restored(array $c) {
	installer_nextcloud_occ_site($c, array('maintenance:mode', '--off'));
	return '';
}

/* Its cron job runs the site's PHP (as installer_nextcloud_after() made it): after a PHP change of the site, the command follows. */
function installer_nextcloud_cron_sync(array $c) {
	$l = cron_list($c['user']);
	if (!$l['ok'])
		return;
	$apcu = in_array('apcu', installer_php_modules($c['php_bin']), true);
	$want = $c['php_bin'].($apcu ? ' -d apc.enable_cli=1' : '').' -f '.$c['doc'].'/cron.php';
	foreach ($l['data']['jobs'] as $j)
		if ($j['name'] === 'Nextcloud background jobs ('.$c['domain'].')' && $j['command'] !== $want
		    && preg_match('#^/\S+/php( -d apc\.enable_cli=1)? -f '.preg_quote($c['doc'], '#').'/cron\.php$#', $j['command']))
			cron_edit($c['user'], $j['id'], array('type' => 'command', 'command' => $want));
}

/* Back from a backup or another server (installer_import()): on Apache its
   .htaccess rules (a copy from an nginx server has none), and its cron job -
   which came with the account's other cron jobs - on this site's PHP. */
function installer_nextcloud_moved(array $c) {
	$warn = array();
	if ($c['web'] !== 'nginx') {
		list($rc, $out) = installer_nextcloud_occ_site($c, array('maintenance:update:htaccess'));
		if ($rc !== 0)
			$warn[] = 'Its .htaccess could not be given the rules for addresses without index.php: '.installer_output_tail($out);
		elseif (($e = installer_htaccess_fit($c['user'], $c['rel_doc'].'/.htaccess')) !== '')
			$warn[] = '.htaccess could not be fitted to this server (its pages may answer 500): '.$e;
	}
	installer_nextcloud_cron_sync($c);
	return $warn;
}

/* Removing: the files its users keep (~/nextcloud-data/<domain>) go with it */
function installer_nextcloud_remove_paths(array $c) {
	return array(installer_nextcloud_data_rel($c));
}

/* Removing: its cron job (as installer_nextcloud_after() made it) goes first, so
   it never runs cron.php of a folder that is being deleted. Warnings. */
function installer_nextcloud_remove(array $c) {
	$l = cron_list($c['user']);
	if (!$l['ok'])
		return array('Its cron job could not be read, so delete the one that runs '.$c['doc'].'/cron.php (Cron jobs): '.$l['error']);
	$warn = array();
	foreach ($l['data']['jobs'] as $j)
		if (preg_match('#^/\S+/php( -d apc\.enable_cli=1)? -f '.preg_quote($c['doc'], '#').'/cron\.php$#', (string)$j['command'])) {
			$d = cron_delete($c['user'], $j['id']);
			if (!$d['ok'])
				$warn[] = 'Its cron job could not be deleted (Cron jobs): '.$d['error'];
		}
	return $warn;
}
