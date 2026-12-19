<?php
/*
 * Reqad - scripts/transfer/reqad_export.php
 *
 * Runs on the OLD server of a Reqad -> Reqad transfer, never on this one: the
 * transfer tool sends this file over SSH each time (on stdin) and the old
 * server's own PHP runs it as root against its own code, so the old server
 * needs no newer Reqad than the one it has. It only reads, and prints one
 * JSON line after "@@RQJSON ". Passwords, keys and certificates are only in
 * the output of `account <user> secrets`, which the runner keeps in memory.
 *
 *   info                     the server and its accounts
 *   sites <user>...          each account's sites with their PHP version
 *   phpm <version>...        the extensions each PHP version loads
 *   account <user> [secrets] everything a transfer of the account needs
 *
 * Usage (on the old server): php -c /etc/reqad/php-fpm/php.ini -- <command> ...
 * Functions that an older Reqad lacks are skipped (function_exists), so the
 * answer has what that version has.
 */

ini_set('display_errors', 'stderr');
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT);

function rx_out($data) {
	echo "\n@@RQJSON ".json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)."\n";
	exit(0);
}

function rx_fail($msg) {
	rx_out(array('error' => $msg));
}

if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
	rx_fail('The transfer must log in to the old server as root.');
foreach (array('/usr/local/reqad/public_html/defines.php', '/usr/local/reqad/public_html/modules/functions.php',
               '/usr/local/reqad/app/functions/domains.php') as $f)
	if (!is_file($f))
		rx_fail('This is not a Reqad server, or its Reqad is too old for transfers (no '.$f.'). Update it first.');

chdir('/usr/local/reqad/public_html');
require_once '/usr/local/reqad/public_html/defines.php';
require_once '/usr/local/reqad/public_html/modules/functions.php';
foreach (glob('/usr/local/reqad/app/functions/*.php') as $f)
	require_once $f;
if (is_file('/usr/local/reqad/app/auth/auth.php'))
	require_once '/usr/local/reqad/app/auth/auth.php';
if ($db instanceof SQLite3)
	$db->busyTimeout(10000);

$cmd = (string)($argv[1] ?? '');
$args = array_slice($argv, 2);

/* ---------------------------------------------------------------------- */

/* The version of a package: "1.0.50-28.el9" */
function rx_rpm($pkg) {
	$v = trim((string)shell_exec('rpm -q --qf %{VERSION}-%{RELEASE} '.escapeshellarg($pkg).' 2>/dev/null'));
	return preg_match('/^[0-9][0-9A-Za-z._-]*$/', $v) ? $v : '';
}

function rx_ini($k, $default = '') {
	global $ini;
	return isset($ini[$k]) ? (string)$ini[$k] : $default;
}

/* The web server sites face: nginx | httpd */
function rx_front() {
	global $ini;
	if (function_exists('web_front'))
		return (string)web_front($ini);
	return strpos(rx_ini('template'), 'apache_') === 0 ? 'httpd' : 'nginx';
}

function rx_php_bin($v) {
	return $v === rx_ini('php') ? '/usr/bin/php' : '/opt/remi/php'.str_replace('.', '', $v).'/root/usr/bin/php';
}

function rx_valid_user($u) {
	return function_exists('valid_username') ? valid_username($u) : (bool)preg_match('/^[a-z][a-z0-9]{1,15}$/', $u);
}

/* The account's line of /etc/shadow: the password hash ('' = none) and whether it is locked */
function rx_shadow($user) {
	foreach (explode("\n", (string)@file_get_contents('/etc/shadow')) as $l) {
		$f = explode(':', $l);
		if (count($f) >= 2 && $f[0] === $user)
			return $f[1];
	}
	return '';
}

/* Mailbox lines of /etc/dovecot/users: email => array(hash, home) */
function rx_dovecot_users() {
	$out = array();
	foreach (explode("\n", (string)@file_get_contents('/etc/dovecot/users')) as $l) {
		$f = explode(':', trim($l));
		if (count($f) < 6 || strpos($f[0], '@') === false)
			continue;
		$out[strtolower($f[0])] = array('hash' => $f[1], 'home' => $f[5],
		                                'compat' => strpos($l, 'userdb_namespace/inbox_compat/disabled=no') !== false,
		                                'layout' => preg_match('~(^|\s)userdb_namespace/inbox/prefix=INBOX\.(\s|$)~', $l) ? 'inbox' : 'top');
	}
	return $out;
}

/* The hidden INBOX. name space for mail apps set up on cPanel
   (setup_dovecot_inbox_compat.sh): 'all', 'users' (only mailboxes with the
   field on their users line) or '' (off) */
function rx_inbox_compat() {
	$c = (string)@file_get_contents('/etc/dovecot/inbox-compat.conf');
	if ($c === '' || !preg_match('/^namespace inbox_compat \{/m', (string)shell_exec('doveconf -n 2>/dev/null')))
		return '';
	return preg_match('/^\s*disabled\s*=\s*yes/m', $c) ? 'users' : 'all';
}

/* Dovecot here reads compressed mail (the mail_compress plugin; compress.conf
   is Reqad's own file for it) */
function rx_mail_compress() {
	if (is_file('/etc/dovecot/compress.conf'))
		return true;
	return (bool)preg_match('/^[^#]*\bmail_compress\b/m', (string)shell_exec('doveconf -n 2>/dev/null'));
}

/* A maildir holds a gzipped message: the first two bytes of the files in its
   cur/ folders, stopping at the first gzip one (real files only, no links;
   at most 2 minutes). Run only where Dovecot reads compressed mail. */
function rx_gz_maildir($dir) {
	$st = @lstat($dir);
	if (!$st || ($st['mode'] & 0170000) !== 0040000)
		return false;
	$dirs = array($dir.'/cur');
	foreach ((array)@scandir($dir) as $e)
		if (strlen($e) > 1 && $e[0] === '.' && $e !== '..')
			$dirs[] = $dir.'/'.$e.'/cur';
	$end = time() + 120;
	foreach ($dirs as $c) {
		$cs = @lstat($c);
		if (!$cs || ($cs['mode'] & 0170000) !== 0040000 || !($h = @opendir($c)))
			continue;
		while (($f = readdir($h)) !== false) {
			if ($f[0] === '.')
				continue;
			$fs = @lstat($c.'/'.$f);
			if (!$fs || ($fs['mode'] & 0170000) !== 0100000)
				continue;
			$fh = @fopen($c.'/'.$f, 'rb');
			$b = $fh ? (string)fread($fh, 2) : '';
			if ($fh)
				fclose($fh);
			if ($b === "\x1f\x8b") {
				closedir($h);
				return true;
			}
			if (time() > $end) {   /* not known: count it in, the list only keeps compression on */
				closedir($h);
				return true;
			}
		}
		closedir($h);
	}
	return false;
}

/* A folder's size in bytes (du, at most 2 minutes) */
function rx_du($path) {
	if (!is_dir($path) || is_link($path))
		return 0;
	return (float)trim((string)shell_exec('timeout 120 du -sb '.escapeshellarg($path).' 2>/dev/null | cut -f1'));
}

/* The certificate and key files a site's vhost names: array(cert file, key file) */
function rx_cert_files($domain) {
	foreach (array('/etc/reqad/conf.d/'.$domain.'.conf', '/etc/nginx/conf.d/'.$domain.'.conf', '/etc/httpd/conf.d/'.$domain.'.conf',
	               '/etc/httpd/conf.d/'.$domain.'-le-ssl.conf') as $file) {
		$conf = (string)@file_get_contents($file);
		if (preg_match('/^[ \t]*(?:ssl_certificate|SSLCertificateFile)[ \t]+"?([^";\s]+)/m', $conf, $c)
		    && preg_match('/^[ \t]*(?:ssl_certificate_key|SSLCertificateKeyFile)[ \t]+"?([^";\s]+)/m', $conf, $k))
			return array($c[1], $k[1]);
	}
	return array('', '');
}

/* What a certificate is: issuer, until, names, self_signed, kind (free | bought | self | expired) */
function rx_cert_meta($pem) {
	$x = @openssl_x509_parse((string)$pem);
	if (!is_array($x))
		return null;
	$names = array();
	if (preg_match_all('/DNS:([^,\s]+)/', (string)($x['extensions']['subjectAltName'] ?? ''), $m))
		$names = array_values(array_unique(array_map('strtolower', $m[1])));
	$self = ($x['issuer'] ?? null) == ($x['subject'] ?? null);
	$iss = (string)($x['issuer']['O'] ?? ($x['issuer']['CN'] ?? ''));
	$until = (int)($x['validTo_time_t'] ?? 0);
	$days = (int)round(($until - (int)($x['validFrom_time_t'] ?? 0)) / 86400);
	$free = preg_match("/let's encrypt|zerossl|google trust|cpanel/i", $iss.' '.($x['issuer']['CN'] ?? '')) || $days <= 100;
	return array('issuer' => $self ? '' : $iss, 'until' => $until, 'names' => $names, 'self_signed' => $self,
	             'kind' => $self ? 'self' : ($until < time() ? 'expired' : ($free ? 'free' : 'bought')));
}

/* The PHP version and handler of a site: array(version, handler) */
function rx_site_php($user, $domain) {
	if (function_exists('php_site')) {
		$s = php_site($user, $domain);
		if ($s)
			return array((string)$s['version'], (string)$s['handler']);
	}
	return array(rx_ini('php'), '');
}

/* The account's sites: main first, then its addon domains and subdomains; aliases apart */
function rx_sites($user, $certs = false) {
	$out = array();
	foreach (domain_sites($user, false) as $s) {
		list($v, $h) = rx_site_php($user, $s['domain']);
		$out[] = array('domain' => (string)$s['domain'], 'type' => $s['kind'] === 'main' ? 'main' : ((string)($s['subdomain_of'] ?? '') !== '' ? 'sub' : 'addon'),
		               'subdomain_of' => (string)($s['subdomain_of'] ?? ''), 'docroot' => (string)$s['docroot'], 'folder' => (string)$s['folder'],
		               'www' => !empty($s['www']), 'mail' => !empty($s['mail']), 'mail_state' => (string)($s['mail_state'] ?? ''),
		               'version' => $v, 'handler' => $h, 'aliases' => array_values((array)($s['aliases'] ?? array())));
	}
	return $out;
}

/* ---------------------------------------------------------------------- */

if ($cmd === 'info') {
	$accounts = array();
	$owners = function_exists('account_owners') ? (array)@account_owners() : array();
	$contact_ok = function_exists('auth_ready') && auth_ready() && function_exists('account_contact');
	$res = $db->query('SELECT * FROM accounts ORDER BY domain');
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) {
		$u = (string)$r['user'];
		$susp = (string)$r['status'] !== 'active';
		$accounts[] = array('user' => $u, 'domain' => strtolower((string)$r['domain']), 'owner' => (string)($owners[$u] ?? ''),
		                    'disk_mb' => (float)$r['disk_usage'], 'email' => (int)($r['has_email'] === 'true' || $r['has_email'] == 1),
		                    'status' => (string)$r['status'], 'suspended' => $susp, 'created' => (string)$r['created_at'],
		                    'contact' => $contact_ok ? (string)@account_contact($u) : '');
	}
	$ips = function_exists('domain_server_ips') ? array_values((array)domain_server_ips('')) : array();
	rx_out(array(
		'reqad' => rx_rpm('reqad'), 'hostname' => (string)gethostname(), 'template' => rx_ini('template'), 'front' => rx_front(),
		'php' => rx_ini('php'), 'php_versions' => array_values(array_filter(array_map('trim', explode(',', rx_ini('php_versions'))))),
		'email' => rx_ini('email') === '1', 'mysql' => trim((string)shell_exec("mysql -N -B -e 'SELECT VERSION()' 2>/dev/null")),
		'dovecot' => trim((string)shell_exec('dovecot --version 2>/dev/null | head -1')),
		'pop3uidl' => trim((string)shell_exec('{ doveconf -f protocol=pop3 -h pop3_uidl_format || doveconf -f service=pop3 -h pop3_uidl_format || doveconf -h pop3_uidl_format; } 2>/dev/null | head -1')),
		'ips' => $ips, 'ns' => function_exists('dns_expected_nameservers') ? array_values((array)@dns_expected_nameservers()) : array(),
		'dns_provider' => function_exists('setting_get') ? (string)setting_get('dns-provider') : '',
		'plugins' => array_map('basename', glob('/usr/local/reqad/public_html/plugins/*', GLOB_ONLYDIR) ?: array()),
		'accounts' => $accounts));
}

if ($cmd === 'sites') {
	$out = array();
	foreach ($args as $u) {
		if (!rx_valid_user($u) || !account_get($db, $u))
			continue;
		$out[] = array('user' => $u, 'domain' => strtolower((string)account_get($db, $u)['domain']), 'sites' => rx_sites($u),
		               'aliases' => function_exists('domain_aliases') ? array_values(array_filter(domain_aliases($u), function ($a) { return empty($a['www']); })) : array());
	}
	rx_out(array('accounts' => $out, 'php' => rx_ini('php')));
}

if ($cmd === 'phpm') {
	$out = array();
	foreach ($args as $v) {
		if (!preg_match('/^\d\.\d{1,2}$/', $v))
			continue;
		$bin = rx_php_bin($v);
		$out[$v] = is_executable($bin) ? array_values(array_filter(array_map('trim', explode("\n", (string)shell_exec('env -u PHP_INI_SCAN_DIR -u PHPRC '.escapeshellarg($bin).' -m 2>/dev/null'))))) : array();
	}
	rx_out(array('modules' => $out));
}

if ($cmd !== 'account')
	rx_fail('Unknown command.');

/* ---- account <user> [secrets] ---------------------------------------------- */

$user = (string)($args[0] ?? '');
$secrets = ($args[1] ?? '') === 'secrets';
if (!rx_valid_user($user))
	rx_fail('Not an account name.');
$acct = account_get($db, $user);
$pw = posix_getpwnam($user);
if (!$acct || !$pw)
	rx_fail("The old server has no account $user.");
$home = (string)$pw['dir'];
$main = strtolower((string)$acct['domain']);
$has_email = $acct['has_email'] === 'true' || $acct['has_email'] == 1;

$out = array('user' => $user, 'domain' => $main, 'home' => $home, 'status' => (string)$acct['status'], 'php_default' => rx_ini('php'),
             'created' => (string)$acct['created_at'], 'disk_mb' => (float)$acct['disk_usage'], 'email' => $has_email,
             'shell' => function_exists('account_shell_get') ? account_shell_get($user) : '',
             'contact' => function_exists('auth_ready') && auth_ready() && function_exists('account_contact') ? (string)@account_contact($user) : '',
             'owner' => function_exists('account_owner') ? (string)@account_owner($user) : '');
if ($secrets)
	$out['hash'] = rx_shadow($user);

/* sites, aliases, PHP settings, redirects, certificates */
$out['sites'] = rx_sites($user);
$out['aliases'] = function_exists('domain_aliases') ? array_values(array_filter(domain_aliases($user), function ($a) { return empty($a['www']); })) : array();
$out['php_settings'] = array();
foreach ($out['sites'] as $s) {
	if (!function_exists('php_settings_get') || $s['version'] === 'off')
		continue;
	$r = php_settings_get($user, $s['domain']);
	if (!empty($r['ok']))
		foreach ((array)$r['data']['settings'] as $k => $v)
			if ((string)($v['value'] ?? '') !== '')
				$out['php_settings'][$s['domain']][$k] = (string)$v['value'];
}
$out['redirects'] = function_exists('redirect_list') ? array_values((array)(redirect_list($user)['redirects'] ?? array())) : array();
/* password protected directories: folder, the prompt's name, users (their password hashes only with the secrets) */
$out['protected_dirs'] = array();
if (function_exists('protect_entries'))
	foreach (protect_entries($user) as $e)
		$out['protected_dirs'][] = array('folder' => $e['folder'], 'name' => $e['name'], 'created' => (int)$e['created'],
		                                 'users' => $secrets ? $e['users'] : array_fill_keys(array_keys($e['users']), ''));
$out['certs'] = array();
foreach ($out['sites'] as $s) {
	list($cf, $kf) = rx_cert_files($s['domain']);
	$pem = $cf !== '' ? (string)@file_get_contents($cf) : '';
	$meta = rx_cert_meta($pem);
	if (!$meta)
		continue;
	$meta['lets_encrypt'] = strpos($cf, '/etc/letsencrypt/') === 0;
	if ($secrets && $meta['kind'] !== 'self' && $meta['kind'] !== 'expired') {
		$meta['cert'] = $pem;
		$meta['key'] = $kf !== '' ? (string)@file_get_contents($kf) : '';
	}
	$out['certs'][$s['domain']] = $meta;
}

/* mail */
$boxes = rx_dovecot_users();
$refuse = function_exists('email_refuse_list') ? email_refuse_list() : array();
$remote = function_exists('mail_remote_list') ? mail_remote_list() : array();
$out['mail'] = array();
$maildoms = array();
foreach ((function_exists('email_userdomains') ? email_userdomains() : array()) as $d => $owner)
	if ($owner === $user)
		$maildoms[] = $d;
$prefs = function_exists('domain_mail_prefs') ? domain_mail_prefs($user) : array();
/* compressed mail: Dovecot here reads it, and which mailboxes hold some (the
   list compress_old_mail keeps, plus a look into the others, since mail that
   came in gzipped from a transfer may be missing from the list) */
$out['mail_compress'] = rx_mail_compress();
$out['inbox_compat'] = rx_inbox_compat();
$gzlist = array();
foreach ((array)@file('/var/lib/reqad/compressed-mailboxes', FILE_IGNORE_NEW_LINES) as $l)
	if (trim($l) !== '')
		$gzlist[strtolower(trim($l))] = true;
foreach ($maildoms as $d) {
	$m = array('domain' => $d, 'remote' => in_array($d, $remote, true), 'pref' => $prefs[$d] ?? null,
	           'mailboxes' => array(), 'forwarders' => array(), 'autoresponders' => array(), 'filters' => array(),
	           'junk' => function_exists('spam_junk_get') ? (bool)spam_junk_get($d) : false, 'bytes' => rx_du($home.'/mail/'.$d));
	foreach ($boxes as $email => $b) {
		if (substr($email, -strlen($d) - 1) !== '@'.$d)
			continue;
		$box = array('email' => $email, 'enabled' => function_exists('mailbox_login_disabled') ? !mailbox_login_disabled($b['hash']) : true,
		             'refuse' => isset($refuse[$email]) ? (string)$refuse[$email] : null);
		$md = rtrim((string)$b['home'], '/');
		$box['gz'] = isset($gzlist[$email]) || ($out['mail_compress'] && strpos($md, rtrim($home, '/').'/mail/'.$d.'/') === 0
		             && strpos($md, '/..') === false && rx_gz_maildir($md));
		$box['inbox_compat'] = $out['inbox_compat'] === 'all' || ($out['inbox_compat'] === 'users' && !empty($b['compat']));
		/* its folders listed under INBOX (setup_dovecot_inbox_compat.sh --layout=inbox) */
		$box['layout'] = $b['layout'];
		if ($secrets)
			$box['hash'] = $b['hash'];
		$m['mailboxes'][] = $box;
	}
	if (function_exists('forwarder_list'))
		foreach (forwarder_list($d) as $f)
			$m['forwarders'][] = array('email' => $f['email'], 'to' => $f['to'], 'pipes' => $f['pipes'], 'other' => $f['other']);
	if (function_exists('autoresponder_list'))
		foreach (autoresponder_list($d) as $a)
			$m['autoresponders'][] = array('email' => $a['email'], 'subject' => $a['subject'], 'message' => $a['message'],
			                               'date_from' => $a['date_from'], 'date_to' => $a['date_to'])
			                         + (($a['html'] ?? '') !== '' ? array('html' => $a['html']) : array());
	if (function_exists('email_domain_filter_list')) {
		$r = email_domain_filter_list($d, false);
		foreach ((array)($r['data']['rules'] ?? array()) as $rule)
			if (empty($rule['managed']))
				$m['filters'][] = array('name' => $rule['name'], 'enabled' => $rule['enabled'], 'match' => $rule['match'], 'stop' => $rule['stop'],
				                        'conditions' => $rule['conditions'], 'actions' => $rule['actions']);
	}
	if ($secrets) {
		$k = (string)@file_get_contents('/etc/exim/keys/'.$d.'.private.key');
		if (strpos($k, 'PRIVATE KEY') !== false)
			$m['dkim'] = $k;
	}
	$out['mail'][] = $m;
}
$out['spam'] = null;
if ($maildoms && function_exists('spam_settings_get')) {
	$r = spam_settings_get($user);
	if (!empty($r['ok']))
		$out['spam'] = array('score' => $r['data']['score'], 'allow' => array_values((array)$r['data']['allow']), 'block' => array_values((array)$r['data']['block']));
}

/* databases: name, size, its users; the account's users with the addresses they may use each one from */
$out['databases'] = array();
if (function_exists('database_list'))
	foreach (database_list($user) as $d) {
		$us = array();
		foreach ((array)$d['users'] as $uh) {
			$p = strrpos($uh, '@');
			$us[substr($uh, 0, $p)] = true;
		}
		$out['databases'][] = array('name' => (string)$d['name'], 'size_mb' => (float)$d['size_mb'], 'users' => array_keys($us));
	}
$out['dbusers'] = array();
if (function_exists('database_users'))
	foreach (database_users($user) as $x) {
		$remote_dbs = array();
		foreach ((array)$x['databases'] as $dd)
			foreach ((array)($dd['remote'] ?? array()) as $h)
				$remote_dbs[] = array('database' => $dd['name'], 'host' => $h);
		$out['dbusers'][] = array('user' => (string)$x['user'], 'hosts' => array_values((array)$x['hosts']), 'remote' => $remote_dbs);
	}

/* cron jobs: the crontab as it is */
$out['cron'] = '';
if (function_exists('cron_read')) {
	list($h, $text) = cron_read($user);
	if ($h !== null)
		$out['cron'] = (string)$text;
}

/* WordPress installs (their ids are in the WP-Cron lines) */
$out['wordpress'] = array();
$st = @$db->prepare('SELECT id, domain, path FROM wordpress WHERE user = :u');
if ($st) {
	$st->bindValue(':u', $user, SQLITE3_TEXT);
	$res = $st->execute();
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		$out['wordpress'][] = array('id' => (int)$r['id'], 'domain' => strtolower((string)$r['domain']), 'path' => trim((string)$r['path'], '/'));
}

/* the app installer's list (Joomla, Drupal, Nextcloud): their files and databases come
   with the home folder and the databases; read from the table, so any version with it works */
$out['app_installs'] = array();
$st = @$db->prepare('SELECT * FROM app_installs WHERE account = :u ORDER BY id');
if ($st) {
	$st->bindValue(':u', $user, SQLITE3_TEXT);
	$res = $st->execute();
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		$out['app_installs'][] = array('app' => (string)$r['app'], 'domain' => strtolower((string)$r['domain']), 'path' => trim((string)$r['path'], '/'),
		                               'version' => (string)$r['version'], 'db_name' => (string)$r['db_name'], 'db_user' => (string)$r['db_user'],
		                               'admin_user' => (string)$r['admin_user'], 'title' => (string)$r['title'], 'created' => (string)$r['created'],
		                               'auto_update' => (string)($r['auto_update'] ?? 'off'));
}

/* mailing lists of its mail domains: the transfer copies them with the old
   server's `reqad mailing-list export` (mailing_list_export: Reqad with L8) */
$out['mailing_lists'] = array();
if (function_exists('mailing_list_installed') && mailing_list_installed() && function_exists('mailing_list_list'))
	foreach (mailing_list_list($user) as $l)
		$out['mailing_lists'][] = array('address' => (string)$l['address'], 'members' => (int)$l['members'], 'held' => (int)$l['held']);
$out['mailing_list_export'] = function_exists('mailing_list_export');

/* what this transfer does not take (told in the check) */
$skip = array();
if (function_exists('deploy_list') && ($n = count((array)@deploy_list($user))))
	$skip['deployments'] = $n;
if (function_exists('app_list') && ($n = count((array)@app_list($user))))
	$skip['apps'] = $n;
$q = @$db->querySingle("SELECT COUNT(*) FROM wordpress_copies WHERE account = '".SQLite3::escapeString($user)."'");
if ($q)
	$skip['staging'] = (int)$q;
$q = @$db->querySingle("SELECT p.name FROM hosting_account_packages a JOIN hosting_packages p ON p.id = a.package_id WHERE a.user = '".SQLite3::escapeString($user)."'");
if (is_string($q) && $q !== '')
	$skip['package'] = $q;
if (is_file('/etc/pure-ftpd/pureftpd.passwd')) {
	$n = 0;
	foreach (explode("\n", (string)@file_get_contents('/etc/pure-ftpd/pureftpd.passwd')) as $l) {
		$f = explode(':', $l);
		if (count($f) > 3 && (int)$f[2] === (int)$pw['uid'])
			$n++;
	}
	if ($n)
		$skip['ftp'] = $n;
}
$out['not_taken'] = $skip;

/* sizes */
$mail_bytes = 0;
foreach ($out['mail'] as $m)
	$mail_bytes += $m['bytes'];
$out['bytes'] = array('home' => rx_du($home), 'mail' => $mail_bytes,
                      'databases' => array_sum(array_map(function ($d) { return $d['size_mb'] * 1048576; }, $out['databases'])));
rx_out($out);
