<?php
/*
 * Password protected directories: a folder of an account's site (or a whole
 * site) that asks the visitor for a user name and a password (HTTP Basic
 * authentication), for the account panel on 2083 (Files > Password protected
 * directories), the API (/v1/protected-dirs) and `reqad protect`.
 *
 * What is protected is a FOLDER of the account (relative to its home, such
 * as public_html/private), not an address of one site: every site of the
 * account that serves the folder asks for the password, so a folder of an
 * addon domain that sits inside public_html is closed on the main domain too.
 *
 * The inventory is one root-owned file per protected folder,
 *     /var/lib/reqad/protect/<account>/<id>     (id = protect_id(folder))
 * which is at once the password file the web server reads: comment lines in
 * front (the folder, the name shown in the browser's prompt), then one
 * "user:hash" line per user. The account cannot write there, so nothing in a
 * home folder decides who gets in, and root never reads a file of the home.
 * The directory and the files belong to root and the group of the server in
 * front (protect_group()), mode 0750 / 0640.
 *
 * The web server's part is generated from the inventory, never the other way
 * round: a "# BEGIN reqad-protect" block at the top of every server of the
 * account's front vhosts (protect_sync()).
 *   nginx in front (nginx_php-fpm, nginx_apache_php-fpm): the block sets
 *     auth_basic from a variable that an `if` on $uri fills in, so it holds
 *     for whatever location serves the address (PHP, a WordPress in a folder,
 *     an app, static files nginx serves itself in front of Apache).
 *   Apache in front (apache_modphp, apache_phpfpm): <DirectoryMatch> sections
 *     on the folder's path (whatever address leads into it) and the same as
 *     <LocationMatch> on its address (what is not a file there: a proxied
 *     address). Both are merged after <Directory> and .htaccess, so password
 *     lines of a .htaccess in the folder no longer count.
 * /.well-known/ (certificate checks, mail app setup) and the server's own
 * error pages stay open when a whole site is protected.
 *
 * A vhost written again later (a new addon domain, a changed web stack, a
 * restored backup) has no block: protect_on_event() puts it back after the
 * changes core knows about, and the health check 'protected_dirs' (every 30
 * minutes) repairs the rest and reports what it could not repair.
 *
 * Passwords are stored as SHA-512 crypt hashes ($6$): both nginx and Apache
 * check them with the system's crypt(), and they stay cheap enough for a
 * check on every request (bcrypt would cost each request 50 ms and more).
 */

const PROTECT_DIR = '/var/lib/reqad/protect';
/* protected folders an account can have, users a folder can have */
const PROTECT_MAX = 50;
const PROTECT_MAX_USERS = 100;

/* ---- the inventory ----------------------------------------------------------- */

function protect_is_root() {
	return function_exists('posix_geteuid') && posix_geteuid() === 0;
}

/* A program run without a shell, as root (through sudo when this is the panel):
   array(exit code, stdout, stderr). */
function protect_run(array $argv) {
	if (!protect_is_root())
		array_unshift($argv, '/usr/bin/sudo', '-n');
	$p = @proc_open($argv, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($p))
		return array(127, '', 'could not start '.$argv[0]);
	$out = (string)stream_get_contents($pipes[1]);
	$err = (string)stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return array(proc_close($p), $out, trim($err));
}

function protect_id($folder) {
	return substr(hash('sha256', (string)$folder), 0, 16);
}

function protect_account_dir($account) {
	return PROTECT_DIR.'/'.$account;
}

function protect_file($account, $id) {
	return protect_account_dir($account).'/'.$id;
}

/* The group that must read an account's password files: the user of the web
   server in front. With mod_ruid2 (apache_modphp) Apache has already become
   the account when it checks a password, so there it is the account's own
   group. */
function protect_group($account) {
	global $db;
	if (web_front() === 'httpd' && php_mode() === 'modphp') {
		$loaded = false;
		foreach ((array)glob('/etc/httpd/conf.modules.d/*.conf') as $f)
			if (preg_match('/^[ \t]*LoadModule[ \t]+ruid2_module\b/mi', (string)@file_get_contents($f)))
				$loaded = true;
		$acct = $loaded ? account_get($db, $account) : null;
		if ($acct && preg_match('/^[ \t]*RUidGid[ \t]+\S+[ \t]+([a-z_][a-z0-9_-]{0,31})[ \t]*$/mi', account_vhost_read($acct['domain'], 'httpd'), $m))
			return $m[1];
	}
	return web_group();
}

/* The text of an entry's file. */
function protect_render(array $e) {
	$t = "# reqad-protect 1\n# account: {$e['account']}\n# folder: {$e['folder']}\n# name: {$e['name']}\n# created: ".(int)$e['created']."\n";
	foreach ($e['users'] as $u => $hash)
		$t .= $u.':'.$hash."\n";
	return $t;
}

/* The entries in the text of one or more files, one after the other; with
   $any also those of another account or with a folder that is not valid (a
   file from a backup, checked by protect_import()). */
function protect_parse($text, $any = false) {
	$out = array();
	$cur = null;
	foreach (explode("\n", (string)$text) as $line) {
		$line = rtrim($line, "\r");
		if (preg_match('/^# reqad-protect \d+$/', $line)) {
			if ($cur !== null)
				$out[] = $cur;
			$cur = array('id' => '', 'account' => '', 'folder' => '', 'name' => '', 'created' => 0, 'users' => array());
			continue;
		}
		if ($cur === null || $line === '')
			continue;
		if ($line[0] === '#') {
			if (preg_match('/^# (account|folder|name|created): (.*)$/', $line, $m))
				$cur[$m[1]] = $m[1] === 'created' ? (int)$m[2] : $m[2];
			continue;
		}
		$i = strpos($line, ':');
		if ($i > 0)
			$cur['users'][substr($line, 0, $i)] = substr($line, $i + 1);
	}
	if ($cur !== null)
		$out[] = $cur;
	$ok = array();
	foreach ($out as $e) {
		if (!$any && (!valid_username($e['account']) || protect_folder_error($e['folder']) !== ''))
			continue;
		$e['id'] = protect_id($e['folder']);
		$ok[] = $e;
	}
	return $ok;
}

/* The files' text under $dir, $depth levels down (1 = an account's folder). */
function protect_read_tree($dir, $depth) {
	if (!@is_dir($dir))
		return '';
	if (protect_is_root()) {
		$text = '';
		$dirs = $depth === 1 ? array($dir) : array_filter((array)glob($dir.'/*', GLOB_ONLYDIR));
		foreach ($dirs as $d)
			foreach ((array)glob($d.'/[0-9a-f]*') as $f)
				if (is_file($f) && !is_link($f))
					$text .= rtrim((string)@file_get_contents($f), "\n")."\n";
		return $text;
	}
	$r = protect_run(array('/usr/bin/find', $dir, '-mindepth', (string)$depth, '-maxdepth', (string)$depth, '-type', 'f',
	                       '-name', '[0-9a-f]*', '-exec', '/usr/bin/cat', '{}', '+'));
	return $r[1];
}

/* The protected folders of an account: id => entry (id, account, folder,
   name, created, users: name => hash), by folder. */
function protect_entries($account) {
	if (!valid_username((string)$account))
		return array();
	$out = array();
	foreach (protect_parse(protect_read_tree(protect_account_dir($account), 1)) as $e)
		if ($e['account'] === $account)
			$out[$e['id']] = $e;
	uasort($out, function ($a, $b) { return strcmp($a['folder'], $b['folder']); });
	return $out;
}

/* Every account's: account => (id => entry). */
function protect_entries_all() {
	$out = array();
	foreach (protect_parse(protect_read_tree(PROTECT_DIR, 2)) as $e)
		$out[$e['account']][$e['id']] = $e;
	ksort($out);
	foreach ($out as &$list)
		uasort($list, function ($a, $b) { return strcmp($a['folder'], $b['folder']); });
	unset($list);
	return $out;
}

/* Write an entry's file (through a temporary file: the web server never
   reads half of one). '' or the error. */
function protect_write(array $e) {
	$dir = protect_account_dir($e['account']);
	$grp = protect_group($e['account']);
	$file = $dir.'/'.$e['id'];
	protect_perms($e['account']);
	$tmp = tempnam(sys_get_temp_dir(), 'reqad');
	if ($tmp === false || file_put_contents($tmp, protect_render($e)) === false)
		return 'Could not write a temporary file.';
	$steps = array();
	if (!@is_dir(PROTECT_DIR))
		$steps[] = array('/usr/bin/install', '-d', '-m', '0711', '-o', 'root', '-g', 'root', PROTECT_DIR);
	if (!@is_dir($dir))
		$steps[] = array('/usr/bin/install', '-d', '-m', '0750', '-o', 'root', '-g', $grp, $dir);
	array_push($steps,
		array('/usr/bin/install', '-m', '0640', '-o', 'root', '-g', $grp, $tmp, $dir.'/.'.$e['id'].'.new'),
		array('/usr/bin/mv', '-f', $dir.'/.'.$e['id'].'.new', $file));
	$err = '';
	foreach ($steps as $argv) {
		$r = protect_run($argv);
		if ($r[0] !== 0) {
			$err = 'Could not save the password file: '.($r[2] !== '' ? $r[2] : 'exit code '.$r[0]).'.';
			break;
		}
	}
	@unlink($tmp);
	return $err;
}

function protect_unlink($account, $id) {
	if (!valid_username((string)$account) || !preg_match('/^[0-9a-f]{16}$/D', (string)$id))
		return;
	protect_run(array('/usr/bin/rm', '-f', '--', protect_file($account, $id)));
}

/* The password files follow the server that reads them: after a change of
   the web stack (or of how Apache runs an account's sites) the group is
   another one, and until it is put right the folder answers with an error
   instead of asking. True when something had to be changed. */
function protect_perms($account) {
	$dir = protect_account_dir($account);
	if (!@is_dir($dir) || !function_exists('posix_getgrnam'))
		return false;
	$grp = protect_group($account);
	$g = posix_getgrnam($grp);
	if (!$g)
		return false;
	$off = @filegroup($dir) !== $g['gid'];
	/* only root can look at the files themselves */
	if (!$off && protect_is_root())
		foreach ((array)glob($dir.'/[0-9a-f]*') as $f)
			if (@filegroup($f) !== $g['gid'])
				$off = true;
	if ($off)
		protect_run(array('/usr/bin/chgrp', '-R', '--', $grp, $dir));
	return $off;
}

/* ---- rules -------------------------------------------------------------------- */

/* A folder as it is stored: relative to the home, no "~/", no slashes at the ends. */
function protect_folder_clean($folder) {
	$f = trim((string)$folder);
	$f = preg_replace('#^~(/|$)#', '', $f);
	return trim(preg_replace('#/+#', '/', $f), '/');
}

/* '' when $folder (cleaned) can be protected, else why not. The names end up
   in the web server's configuration, so only characters that are plain text
   there - and the D in the patterns matters: without it "$" also matches in
   front of a line break at the end, and a folder can be named that. */
function protect_folder_error($folder) {
	if ($folder === '')
		return 'Say which folder to protect, such as public_html/private.';
	if (strlen($folder) > 400)
		return 'That folder path is too long.';
	foreach (explode('/', $folder) as $seg) {
		if ($seg === '.' || $seg === '..')
			return 'The folder cannot have . or .. in its path.';
		if ($seg[0] === '.')
			return 'Folders whose name starts with a dot are never served to visitors, so there is nothing to protect.';
		if (strlen($seg) > 255 || !preg_match('/^[\p{L}\p{N}_~@+,=-][\p{L}\p{N}._~@+,= -]*$/uD', $seg) || substr($seg, -1) === ' ')
			return 'A folder name here can have letters, digits, spaces and . _ - ~ @ + , = only. Rename the folder first.';
	}
	return '';
}

function protect_name_error($name) {
	if ($name === '' || strlen($name) > 60)
		return 'The name must be 1 to 60 characters long.';
	/* it travels in a header line: browsers do not agree on how to read anything but plain letters there */
	if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._,:!()@&+-]*$/D', $name))
		return 'The name can have plain letters (a-z), digits, spaces and . , : ! ( ) @ & + - only, and starts with a letter or a digit.';
	if (strtolower($name) === 'off')
		return 'Choose another name.';
	return '';
}

function protect_user_error($user) {
	if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{0,63}$/D', (string)$user))
		return 'A user name has 1 to 64 letters, digits and . _ - @, and starts with a letter or a digit.';
	return '';
}

function protect_password_error($password) {
	if (strlen($password) < 8 || strlen($password) > 128)
		return 'Password must be 8 to 128 characters long.';
	if (preg_match('/[\x00-\x1F\x7F]/', $password))
		return 'Password cannot contain line breaks or control characters.';
	return '';
}

/* SHA-512 crypt: what both web servers check with crypt(). */
function protect_hash($password) {
	$salt = substr(strtr(base64_encode(random_bytes(12)), '+=', '..'), 0, 16);
	$h = crypt($password, '$6$'.$salt.'$');
	return is_string($h) && strncmp($h, '$6$', 3) === 0 && strlen($h) > 80 ? $h : '';
}

/* ---- sites ------------------------------------------------------------------- */

/* The account's sites as this needs them: domain, docroot (absolute), vhost
   (the front server's file), main first. Kept for the request; $fresh reads
   them again (after a site was added or removed). */
function protect_sites($account, $fresh = false) {
	global $db, $ini;
	static $cache = array();
	if (isset($cache[$account]) && !$fresh)
		return $cache[$account];
	$acct = account_get($db, $account);
	if (!$acct)
		return array();
	$main = strtolower($acct['domain']);
	$file = account_vhost_path($main, web_front($ini));
	$doc = '/home/'.$account.'/public_html';
	if (preg_match('/^[ \t]*(?:DocumentRoot[ \t]+"?([^"\s]+)"?|root[ \t]+([^;\s]+)[ \t]*;)/mi', account_vhost_file_read($file), $m))
		$doc = rtrim($m[1] !== '' ? $m[1] : $m[2], '/');
	$out = array(array('domain' => $main, 'docroot' => $doc, 'vhost' => $file));
	foreach (addon_domain_list($ini) as $d => $a)
		if ($a['user'] === $account && (string)$a['docroot'] !== '')
			$out[] = array('domain' => $d, 'docroot' => rtrim((string)$a['docroot'], '/'), 'vhost' => $a['vhost']);
	return $cache[$account] = $out;
}

/* A site's folder relative to the account's home, null when it is elsewhere. */
function protect_site_folder($account, array $site) {
	$home = '/home/'.$account.'/';
	return strncmp($site['docroot'].'/', $home, strlen($home)) === 0 && strlen($site['docroot']) > strlen($home) - 1
		? substr($site['docroot'], strlen($home)) : null;
}

/* Where a protected folder is in a site: "/" when the site's own folder is
   it or inside it, "/sub/folder" when it is inside the site's folder, null
   when the site does not serve it. */
function protect_prefix($folder, $site_folder) {
	if ($site_folder === null)
		return null;
	if ($folder === $site_folder || strncmp($site_folder.'/', $folder.'/', strlen($folder) + 1) === 0)
		return '/';
	if (strncmp($folder.'/', $site_folder.'/', strlen($site_folder) + 1) === 0)
		return '/'.substr($folder, strlen($site_folder) + 1);
	return null;
}

/* The sites that serve an entry's folder: domain, path. */
function protect_entry_sites($account, array $e) {
	$out = array();
	foreach (protect_sites($account) as $s)
		if (($p = protect_prefix($e['folder'], protect_site_folder($account, $s))) !== null)
			$out[] = array('domain' => $s['domain'], 'path' => $p);
	return $out;
}

/* ---- the web server's part ------------------------------------------------------ */

/* The lines of a site's "reqad-protect" block for $server (nginx | httpd),
   null when none of the entries is served by the site. */
function protect_vhost_lines($account, array $site, array $entries, $server) {
	$sf = protect_site_folder($account, $site);
	$rows = array();
	foreach ($entries as $e)
		if (($p = protect_prefix($e['folder'], $sf)) !== null)
			$rows[] = array($p, $e);
	if (!$rows)
		return null;
	/* the folder closest to the file decides: outer folders first, in both servers the last match wins */
	usort($rows, function ($a, $b) { return strlen($a[1]['folder']) - strlen($b[1]['folder']) ?: strcmp($a[1]['folder'], $b[1]['folder']); });
	$lines = array();
	/* a whole site: everything but these */
	$open = '\.well-known/|reqad-error/|[Aa]utodiscover/[Aa]utodiscover\.xml$';
	if ($server === 'httpd') {
		$auth = function (array $e) use ($account) {
			return "    AuthType Basic\n    AuthName \"{$e['name']}\"\n    AuthBasicProvider file\n"
			      .'    AuthUserFile "'.protect_file($account, $e['id'])."\"\n    Require valid-user\n";
		};
		/* by the folder's path: whatever address leads into it */
		$whole = false;
		foreach ($rows as $r) {
			list($p, $e) = $r;
			if ($p !== '/' && $whole) {
				$lines[] = protect_httpd_open($site['docroot']);
				$whole = false;
			}
			$lines[] = '<DirectoryMatch "^'.preg_quote('/home/'.$account.'/'.$e['folder']).'(?:/|$)">'."\n".$auth($e).'</DirectoryMatch>';
			if ($p === '/')
				$whole = true;
		}
		if ($whole)
			$lines[] = protect_httpd_open($site['docroot']);
		/* and by the address, read last: what is not a file of the folder (a proxied address, an Alias) */
		foreach ($rows as $r) {
			list($p, $e) = $r;
			$lines[] = '<LocationMatch "'.($p === '/' ? '^/(?!'.$open.')' : '^'.preg_quote($p).'(?:/|$)').'">'."\n".$auth($e).'</LocationMatch>';
		}
		return implode("\n", $lines);
	}
	$lines[] = 'set $reqad_protect off;';
	$lines[] = 'set $reqad_protect_file /dev/null;';
	foreach ($rows as $r) {
		list($p, $e) = $r;
		$cond = $p === '/' ? '$uri !~ "^/(?:'.$open.')"' : '$uri ~ "^'.preg_quote($p).'(?:/|$)"';
		$lines[] = 'if ('.$cond.') { set $reqad_protect "'.$e['name'].'"; set $reqad_protect_file "'.protect_file($account, $e['id']).'"; }';
	}
	$lines[] = 'auth_basic $reqad_protect;';
	$lines[] = 'auth_basic_user_file $reqad_protect_file;';
	return implode("\n", $lines);
}

/* Apache, a whole site protected: /.well-known/ (certificate checks) stays open. */
function protect_httpd_open($docroot) {
	return '<DirectoryMatch "^'.preg_quote($docroot.'/.well-known').'(?:/|$)">'."\n    Require all granted\n</DirectoryMatch>";
}

/* The sites whose vhost does not carry what $entries ask for: domain => vhost file. */
function protect_out_of_step($account, array $entries = null) {
	$entries = $entries ?? protect_entries($account);
	$server = web_front();
	$bad = array();
	foreach (protect_sites($account) as $s) {
		$conf = account_vhost_file_read($s['vhost']);
		$lines = protect_vhost_lines($account, $s, $entries, $server);
		$has = strpos($conf, "# BEGIN reqad-protect\n") !== false;
		if ($lines === null ? $has : (trim($conf) === '' || !vhost_marker_in_place($conf, 'protect', $lines, $server)))
			$bad[$s['domain']] = $s['vhost'];
	}
	return $bad;
}

/* Bring the account's front vhosts in step with its entries: every server of
   every site gets its block, or loses it. The configuration is tested once
   and everything is put back when the test fails. '' or the error. */
function protect_sync($account, array $entries = null) {
	$entries = $entries ?? protect_entries($account);
	$server = web_front();
	protect_perms($account);
	$changed = array();
	foreach (protect_sites($account) as $s) {
		$orig = account_vhost_file_read($s['vhost']);
		if (trim($orig) === '')
			continue;
		$lines = protect_vhost_lines($account, $s, $entries, $server);
		$new = vhost_marker_edit($orig, 'protect', $lines, $server);
		if ($new === null) {
			if ($lines === null)
				continue;
			return 'The web server settings of '.$s['domain'].' have no server block to put the protection in.';
		}
		if ($new !== $orig)
			$changed[$s['vhost']] = array($orig, $new);
	}
	return account_vhost_files_apply($changed);
}

/* After a change that can write a vhost again (core_hooks()): the account's
   blocks go back in; a deleted account's password files go. */
function protect_on_event(array $d) {
	$user = (string)($d['user'] ?? $d['account'] ?? '');
	if ($user === '' || !valid_username($user) || !@is_dir(protect_account_dir($user)))
		return;
	if (($d['event'] ?? '') === 'account.deleted') {
		protect_forget($user);
		return;
	}
	$entries = protect_entries($user);
	protect_sites($user, true);
	protect_perms($user);
	if ($entries && protect_out_of_step($user, $entries) && ($e = protect_sync($user, $entries)) !== '')
		log_debug("[protect] password protected directories of $user: $e");
}

/* An account that is gone: its password files too. */
function protect_forget($account) {
	if (valid_username((string)$account) && @is_dir(protect_account_dir($account)))
		protect_run(array('/usr/bin/rm', '-rf', '--', protect_account_dir($account)));
}

/* ---- what the panels and the API call ------------------------------------------ */

/* An entry for people: no hashes. */
function protect_public($account, array $e, array $bad = array()) {
	$sites = protect_entry_sites($account, $e);
	$active = (bool)$sites;
	foreach ($sites as $s)
		if (isset($bad[$s['domain']]))
			$active = false;
	return array('id' => $e['id'], 'folder' => $e['folder'], 'name' => $e['name'], 'users' => array_map('strval', array_keys($e['users'])),
	             'sites' => $sites, 'active' => $active, 'created' => (int)$e['created']);
}

/* The account's protected folders: dirs (id, folder, name, users, sites:
   [domain, path], active: every site that serves it asks for the password),
   sites (domain, folder: the site's folder, relative to the home), max,
   max_users. */
function protect_list($account) {
	if (($e = files_account_error($account)) !== '')
		return result_error($e);
	$entries = protect_entries($account);
	$bad = $entries ? protect_out_of_step($account, $entries) : array();
	$dirs = array();
	foreach ($entries as $en)
		$dirs[] = protect_public($account, $en, $bad);
	$sites = array();
	foreach (protect_sites($account) as $s)
		if (($f = protect_site_folder($account, $s)) !== null)
			$sites[] = array('domain' => $s['domain'], 'folder' => $f);
	return result_ok('', array('dirs' => $dirs, 'sites' => $sites, 'max' => PROTECT_MAX, 'max_users' => PROTECT_MAX_USERS));
}

function protect_get($account, $id) {
	$entries = preg_match('/^[0-9a-f]{16}$/D', (string)$id) ? protect_entries($account) : array();
	return $entries[$id] ?? null;
}

/*
 * Protect a folder of the account with a password.
 * $o: folder (relative to the home, such as public_html/private), or domain +
 * path (a folder of that site: "" or "/" = the whole site); name (what the
 * browser's prompt says, default "Protected area"); user + password (the
 * first user; without one nobody gets in until a user is added).
 */
function protect_add($account, array $o) {
	if (($e = files_account_error($account)) !== '')
		return result_error($e);
	$sites = protect_sites($account);
	if (trim((string)($o['domain'] ?? '')) !== '') {
		$domain = strtolower(trim((string)$o['domain']));
		$sf = null;
		foreach ($sites as $s)
			if ($s['domain'] === $domain)
				$sf = protect_site_folder($account, $s);
		if ($sf === null)
			return result_error('That site is not one of yours.');
		$folder = protect_folder_clean($sf.'/'.protect_folder_clean((string)($o['path'] ?? '')));
	} else
		$folder = protect_folder_clean((string)($o['folder'] ?? ''));
	if (($e = protect_folder_error($folder)) !== '')
		return result_error($e);
	$probe = array('id' => '', 'account' => $account, 'folder' => $folder, 'name' => '', 'created' => 0, 'users' => array());
	/* ~/www is the usual link to public_html */
	if (!protect_entry_sites($account, $probe) && preg_match('#^www(/|$)#', $folder)) {
		$alt = $probe;
		$alt['folder'] = 'public_html'.substr($folder, 3);
		if (protect_entry_sites($account, $alt))
			$folder = $alt['folder'];
	}
	$probe['folder'] = $folder;
	if (!protect_entry_sites($account, $probe))
		return result_error("None of your sites serves ~/$folder, so there is nothing to protect there. Choose a folder of a site, such as public_html/private.");

	$name = trim((string)($o['name'] ?? ''));
	if ($name === '')
		$name = 'Protected area';
	if (($e = protect_name_error($name)) !== '')
		return result_error($e);
	$user = trim((string)($o['user'] ?? ''));
	$password = (string)($o['password'] ?? '');
	$users = array();
	if ($user !== '' || $password !== '') {
		if (($e = protect_user_error($user)) !== '' || ($e = protect_password_error($password)) !== '')
			return result_error($e);
		if (($h = protect_hash($password)) === '')
			return result_error('The password could not be stored.');
		$users[$user] = $h;
	}

	$entries = protect_entries($account);
	$id = protect_id($folder);
	if (isset($entries[$id]))
		return result_error("~/$folder is protected already.");
	if (count($entries) >= PROTECT_MAX)
		return result_error('An account can have at most '.PROTECT_MAX.' password protected folders.');
	$st = files_run($account, array('verb' => 'stat', 'path' => $folder));
	$t = $st['entry']['t'] ?? '';
	if (empty($st['ok']) || !($t === 'd' || ($t === 'l' && ($st['entry']['lt'] ?? '') === 'd')))
		return result_error(empty($st['ok']) ? "There is no folder ~/$folder." : "~/$folder is a file, not a folder.");
	if (($e = limit_allows($account, 'protected_dir', array('folder' => $folder))) !== '')
		return result_error($e);

	$entry = array('id' => $id, 'account' => $account, 'folder' => $folder, 'name' => $name, 'created' => time(), 'users' => $users);
	route_log("account $account: password protect ~/$folder".($user !== '' ? " (user $user)" : ''));
	if (($e = protect_write($entry)) !== '')
		return result_error($e);
	$entries[$id] = $entry;
	if (($e = protect_sync($account, $entries)) !== '') {
		protect_unlink($account, $id);
		return result_error($e);
	}
	$warn = array();
	if (!$users)
		$warn[] = 'It has no users yet, so nobody can open it. Add a user.';
	/* password lines in the folder's own .htaccess: Apache in front reads ours
	   after them (they stop counting), Apache behind nginx asks again with them */
	if (web_front() === 'httpd' || web_backend() !== 'none') {
		$ht = files_read($account, $folder.'/.htaccess');
		if ($ht['ok'] && preg_match('/^[ \t]*(AuthType|AuthUserFile|AuthName)\b/mi', (string)($ht['data']['content'] ?? '')))
			$warn[] = web_front() === 'httpd'
				? "The folder's .htaccess file has password settings of its own. They no longer count: only the users made here get in."
				: "The folder's .htaccess file has password settings of its own. Take those lines out of it, or visitors are asked again for the users of that file.";
	}
	plugin_hook('protected_dir.created', array('account' => $account, 'id' => $id, 'folder' => $folder, 'name' => $name));
	return result_ok("~/$folder now asks for a password.", protect_public($account, $entry), $warn);
}

/* Change the name the browser's prompt shows. */
function protect_edit($account, $id, array $o) {
	if (!($en = protect_get($account, $id)))
		return result_error('That protected folder was not found.');
	$name = trim((string)($o['name'] ?? ''));
	if (($e = protect_name_error($name)) !== '')
		return result_error($e);
	if ($name === $en['name'])
		return result_ok('Nothing to change.', protect_public($account, $en));
	$old = $en;
	$en['name'] = $name;
	if (($e = protect_write($en)) !== '')
		return result_error($e);
	if (($e = protect_sync($account)) !== '') {
		protect_write($old);
		return result_error($e);
	}
	route_log("account $account: password protected ~/{$en['folder']} renamed");
	plugin_hook('protected_dir.changed', array('account' => $account, 'id' => $en['id'], 'folder' => $en['folder'], 'name' => $name));
	return result_ok('The name was changed.', protect_public($account, $en));
}

/* Take the protection off a folder: visitors get in without a password again. */
function protect_remove($account, $id) {
	if (!($en = protect_get($account, $id)))
		return result_error('That protected folder was not found.');
	$entries = protect_entries($account);
	unset($entries[$en['id']]);
	route_log("account $account: remove password protection of ~/{$en['folder']}");
	/* the vhosts first: they must not point at a file that is gone */
	if (($e = protect_sync($account, $entries)) !== '')
		return result_error($e);
	protect_unlink($account, $en['id']);
	plugin_hook('protected_dir.deleted', array('account' => $account, 'id' => $en['id'], 'folder' => $en['folder']));
	return result_ok("~/{$en['folder']} no longer asks for a password.", array('id' => $en['id'], 'folder' => $en['folder']));
}

/* Add a user to a protected folder, or give an existing one a new password. */
function protect_user_set($account, $id, $user, $password) {
	if (!($en = protect_get($account, $id)))
		return result_error('That protected folder was not found.');
	$user = trim((string)$user);
	if (($e = protect_user_error($user)) !== '' || ($e = protect_password_error((string)$password)) !== '')
		return result_error($e);
	$new = !isset($en['users'][$user]);
	if ($new && count($en['users']) >= PROTECT_MAX_USERS)
		return result_error('A protected folder can have at most '.PROTECT_MAX_USERS.' users.');
	if (($h = protect_hash((string)$password)) === '')
		return result_error('The password could not be stored.');
	$en['users'][$user] = $h;
	if (($e = protect_write($en)) !== '')
		return result_error($e);
	route_log("account $account: password protected ~/{$en['folder']}: ".($new ? 'user' : 'new password for')." $user");
	plugin_hook('protected_dir.changed', array('account' => $account, 'id' => $en['id'], 'folder' => $en['folder'], 'user' => $user));
	return result_ok($new ? "$user can now open ~/{$en['folder']}." : "The password of $user was changed.",
	                 array('id' => $en['id'], 'folder' => $en['folder'], 'user' => $user, 'created' => $new));
}

function protect_user_remove($account, $id, $user) {
	if (!($en = protect_get($account, $id)))
		return result_error('That protected folder was not found.');
	$user = trim((string)$user);
	if (!isset($en['users'][$user]))
		return result_error("~/{$en['folder']} has no user $user.");
	unset($en['users'][$user]);
	if (($e = protect_write($en)) !== '')
		return result_error($e);
	route_log("account $account: password protected ~/{$en['folder']}: user $user removed");
	plugin_hook('protected_dir.changed', array('account' => $account, 'id' => $en['id'], 'folder' => $en['folder'], 'user' => $user));
	return result_ok("$user can no longer open ~/{$en['folder']}.", array('id' => $en['id'], 'folder' => $en['folder'], 'user' => $user),
	                 $en['users'] ? array() : array('It has no users now, so nobody can open it.'));
}

/* '' when $hash is a password hash a web server can check: crypt() forms
   ($6$, $5$, $2y$, $apr1$, $1$...), {SHA} / {SSHA}, or the old 13 characters. */
function protect_hash_error($hash) {
	return preg_match('/^(\$[0-9a-zA-Z]{1,6}\$[.\/A-Za-z0-9$=,+-]{4,200}|\{S?SHA\}[A-Za-z0-9+\/=]{20,100}|[.\/A-Za-z0-9]{13})$/D', (string)$hash)
		? '' : 'not a password hash a web server can check';
}

/*
 * Put protected folders back as they were on a backup or on another server
 * (restore.sh, the Reqad transfer): $list of array(folder, name, users:
 * name => password hash). Whatever comes in is checked like a new one, the
 * account is always $account; a folder protected here already gets the
 * list's name and users. A folder that is not there (yet) is kept: it asks
 * for the password once a site serves it. data: folders (put back), skipped.
 */
function protect_import($account, array $list) {
	if (($e = files_account_error($account)) !== '')
		return result_error($e);
	$entries = protect_entries($account);
	$done = $skipped = $warn = array();
	foreach ($list as $in) {
		$folder = protect_folder_clean((string)($in['folder'] ?? ''));
		$name = trim((string)($in['name'] ?? ''));
		if ($name === '' || protect_name_error($name) !== '')
			$name = 'Protected area';
		if (($e = protect_folder_error($folder)) !== '') {
			$skipped[] = $folder;
			$warn[] = "~/$folder was not protected again: $e";
			continue;
		}
		$id = protect_id($folder);
		if (!isset($entries[$id]) && count($entries) >= PROTECT_MAX) {
			$skipped[] = $folder;
			$warn[] = "~/$folder was not protected again: an account can have at most ".PROTECT_MAX.' password protected folders.';
			continue;
		}
		$users = array();
		foreach ((array)($in['users'] ?? array()) as $u => $hash) {
			if (count($users) < PROTECT_MAX_USERS && protect_user_error((string)$u) === '' && protect_hash_error($hash) === '')
				$users[(string)$u] = (string)$hash;
			else
				$warn[] = "~/$folder: the user $u was left out.";
		}
		$entry = array('id' => $id, 'account' => $account, 'folder' => $folder, 'name' => $name,
		               'created' => (int)($in['created'] ?? 0) > 0 ? (int)$in['created'] : time(), 'users' => $users);
		if (($e = protect_write($entry)) !== '')
			return result_error($e);
		$entries[$id] = $entry;
		$done[] = $folder;
	}
	if ($done) {
		route_log("account $account: password protected directories put back: ".implode(', ', $done));
		protect_sites($account, true);
		if (($e = protect_sync($account, $entries)) !== '')
			$warn[] = 'The password files are in place, but the sites do not ask for the password yet: '.$e;
	}
	return result_ok($done ? count($done).' password protected '.(count($done) === 1 ? 'folder' : 'folders').' put back: ~/'.implode(', ~/', $done).'.'
	                       : 'No password protected folder to put back.', array('folders' => $done, 'skipped' => $skipped), $warn);
}

/* ---- health -------------------------------------------------------------------- */

/* A site whose vhost lost its block serves the folder to everybody. This
   check runs as root (cron, "Check now") and puts the blocks back itself;
   what is left is what it could not repair. */
function health_check_protected_dirs() {
	global $db;
	$items = array();
	foreach (protect_entries_all() as $user => $entries) {
		if (!account_get($db, $user))
			continue;
		if (protect_is_root())
			protect_perms($user);
		$bad = protect_out_of_step($user, $entries);
		if (!$bad)
			continue;
		$err = protect_is_root() ? protect_sync($user, $entries) : 'not repaired: the check did not run as root';
		if ($err === '')
			continue;
		foreach ($entries as $e) {
			$open = array();
			foreach (protect_entry_sites($user, $e) as $s)
				if (isset($bad[$s['domain']]))
					$open[] = $s['domain'].($s['path'] === '/' ? '' : $s['path']);
			if ($open)
				$items[] = health_item('protected_dirs', $user, $e['id'], 'critical', 'The password protection of ~/'.$e['folder'].' is not active',
				                       implode(', ', $open).' may open without a password: the web server settings of the site lost the protection and it could not be put back ('.$err.').');
		}
	}
	return $items;
}
