<?php
/*
 * Server settings: copy one Reqad server's settings to another (`reqad settings`).
 *
 *   reqad settings export [--with-secrets] [--output=FILE]
 *   reqad settings import FILE [--dry-run] [--only=GROUPS] [--skip=GROUPS]
 *   reqad settings diff   FILE [--config=exim|dovecot|spamassassin]
 *
 * What moves are SETTINGS, not config files: the values the panel itself
 * writes (Exim / Dovecot / SpamAssassin settings forms, the settings table,
 * ModSecurity's settings, csf.conf options and lists). On import each value is
 * applied through the same function the panel uses (mail_settings_apply(),
 * modsec_apply(), limits_defaults_set()...), so the files are written by
 * their usual writer with its checks and rollback, for this server's hostname,
 * addresses and package versions.
 *
 * Never copied: the hostname, this server's addresses, name server names of
 * its own PowerDNS, install_id / csrf-secret / webmail master password / MCP
 * and panel keys, health and cache rows, db-version, the add-on flags of
 * server-software.ini (set by their rpms), the web server template and PHP
 * versions (what is installed), and anything that belongs to an account (the
 * transfer tool moves those). Secrets (sending method, DNS provider tokens,
 * API keys) only with --with-secrets; the remote backup server only when its
 * group is named in --only (two servers backing up into one folder would
 * delete each other's backups when rotating).
 *
 * Hand edits of exim.conf / Dovecot / SpamAssassin files are not settings: the
 * export carries those files with the hostname and addresses masked, and
 * `diff` shows them against this server's, to be redone by hand if wanted.
 *
 * Runs as root. Also standalone, so a server without this command can export
 * with its own code (read-only):
 *   ssh root@old '/opt/reqad/php-current/usr/bin/php -c /etc/reqad/php-fpm/php.ini -- export' < scripts/server_settings.php > old.json
 * Kept PHP 7.4-safe; functions an older server may not have are guarded.
 */

if (!defined('SSET_LIB') && !function_exists('setting_get')) {
	/* standalone: load the panel exactly as bin/reqad does (file scope, so
	   defines.php's $db / $ini are globals) */
	if (PHP_SAPI !== 'cli')
		exit(1);
	if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
		fwrite(STDERR, "server_settings: must be run as root\n");
		exit(1);
	}
	require_once '/usr/local/reqad/public_html/defines.php';
	require_once '/usr/local/reqad/public_html/modules/functions.php';
	$db->busyTimeout(5000);
	foreach (glob('/usr/local/reqad/app/functions/*.php') ?: array() as $sset_f)
		require_once $sset_f;
	foreach (array('app/auth/auth.php', 'app/api/api.php', 'app/api/routes.php', 'app/mcp/mcp.php') as $sset_f)
		if (is_file('/usr/local/reqad/'.$sset_f))
			require_once '/usr/local/reqad/'.$sset_f;
	if (function_exists('system_timezone'))
		date_default_timezone_set(system_timezone());
	if (function_exists('plugins_load'))
		plugins_load();
}

/* php does not define these when the script itself comes on standard input */
if (!defined('STDERR'))
	define('STDERR', fopen('php://stderr', 'w'));
if (!defined('STDIN'))
	define('STDIN', fopen('php://stdin', 'r'));

define('SSET_FORMAT', 'reqad-server-settings');
define('SSET_CSF_DIR', '/etc/csf');

/* ------------------------------------------------------------ the groups ---- */

/* name => label, in the order they are applied (the sending method before the
   settings that need one, the mail settings before the filters). */
function sset_groups() {
	return array(
		'secrets'      => 'Sending method, DNS provider, API keys (--with-secrets)',
		'reqad'        => 'Reqad: features, security, limits, account panel, backups, updates',
		'exim'         => 'Exim: settings, blocklists, sender checks, skip-RBL, virus scan',
		'spamassassin' => 'SpamAssassin settings',
		'dovecot'      => 'Dovecot: settings, full-text search, server-wide mail filters',
		'modsecurity'  => 'ModSecurity: mode, rules, known exploits, custom rules, firewall blocks',
		'csf'          => 'csf firewall: csf.conf options, csf.allow, csf.ignore, csf.pignore',
		'backup'       => 'Remote backup server (--with-secrets, applied only with --only=backup)',
	);
}

/* What "this server" is, for leaving it out of an export or masking it. */
function sset_self() {
	static $s = null;
	if ($s === null) {
		$ips = function_exists('domain_server_ips') ? domain_server_ips() : array();
		if (!$ips)
			foreach (preg_split('/\s+/', trim((string)shell_exec("/usr/sbin/ip -o addr show scope global 2>/dev/null | awk '{print \$4}' | cut -d/ -f1"))) as $ip)
				if (filter_var($ip, FILTER_VALIDATE_IP))
					$ips[] = strtolower($ip);
		$s = array('hostname' => strtolower((string)gethostname()), 'ips' => array_values(array_unique($ips)));
	}
	return $s;
}

/* Is $entry (an address, a CIDR /32 or /128, or a csf rule with s=/d=) one of
   this server's own addresses? */
function sset_is_self($entry) {
	$self = sset_self()['ips'];
	foreach (preg_split('/[|=\s]+/', strtolower(trim((string)$entry))) as $t) {
		$t = preg_replace('#/(32|128)$#', '', $t);
		if ($t !== '' && in_array($t, $self, true))
			return true;
	}
	return false;
}

function sset_has_hostname($v) {
	$h = sset_self()['hostname'];
	return $h !== '' && strpos($h, '.') !== false && stripos((string)$v, $h) !== false;
}

/* Scalars as strings (bool as 1/0), so a value compares the same whichever
   server and PHP version wrote it. */
function sset_norm($v) {
	if (is_array($v)) {
		$out = array();
		foreach ($v as $k => $x)
			$out[$k] = sset_norm($x);
		return $out;
	}
	if ($v === null)
		return null;
	if (is_bool($v))
		return $v ? '1' : '0';
	return (string)$v;
}

function sset_same($a, $b) {
	return json_encode($a) === json_encode($b);
}

function sset_setting_row($name) {
	global $db;
	$st = $db->prepare('SELECT value FROM settings WHERE name = :n');
	$st->bindValue(':n', $name, SQLITE3_TEXT);
	$r = $st->execute();
	$row = $r ? $r->fetchArray(SQLITE3_NUM) : false;
	return $row === false ? null : (string)$row[0];
}

/* Write a settings row; null deletes it (= the built-in default). */
function sset_setting_write($name, $value) {
	global $db;
	if ($value === null) {
		$st = $db->prepare('DELETE FROM settings WHERE name = :n');
		$st->bindValue(':n', $name, SQLITE3_TEXT);
		return $st->execute() !== false;
	}
	return setting_put($name, (string)$value);
}

function sset_settings_like($prefix) {
	global $db;
	$out = array();
	$st = $db->prepare("SELECT name, value FROM settings WHERE substr(name, 1, :l) = :p ORDER BY name");
	$st->bindValue(':l', strlen($prefix), SQLITE3_INTEGER);
	$st->bindValue(':p', $prefix, SQLITE3_TEXT);
	$r = $st->execute();
	while ($r && ($row = $r->fetchArray(SQLITE3_ASSOC)))
		$out[$row['name']] = (string)$row['value'];
	return $out;
}

function sset_msg($text) {
	return trim(html_entity_decode(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), '; ', (string)$text)), ENT_QUOTES));
}

/* ----------------------------------------------------------- reqad group ---- */

/* server-software.ini switches that are choices. Not the add-on flags (their
   rpms set them), template or PHP versions (what is installed). */
function sset_ini_keys() {
	return array('email', 'wptoolkit', 'backup', 'backupdb', 'terminal', 'transfer', 'root_access', 'filemanager',
		'filemanager_compression', 'addon_domains', 'deployments', 'api', 'mcp', 'dnscluster', 'accounts', 'mailinglists',
		'app_installer');
}

/* settings rows copied as they are. */
function sset_raw_keys() {
	return array('auth-idle-minutes', 'auth-max-hours', 'auth-pending-minutes', 'auth-lock-failures', 'auth-lock-minutes',
		'auth-ban-failures', 'auth-ban-seconds', 'auth-permban-after', 'auth-distributed-ips', 'auth-min-password',
		'auth-sudo-minutes', 'auth-trust-days', 'auth-device-days', 'auth-code-minutes', 'auth-passkeys', 'auth-email-code',
		'email', 'header-load', 'telemetry', 'http3',
		'account-panel-provider', 'account-panel-support', 'account-panel-help-url',
		'ai-enabled', 'ai-url', 'ai-model', 'ai-provider-name', 'ai-privacy-url', 'ai-history-days', 'ai-limit',
		'installer-enabled', 'installer-apps-off');
}

function sset_read_reqad($export) {
	$items = array(); $notes = array();
	$ini = @parse_ini_file(_PATH.'/etc/server-software.ini', true);
	$sec = is_array($ini) && isset($ini['reqad']) ? $ini['reqad'] : array();
	foreach (sset_ini_keys() as $k)
		if (isset($sec[$k]))
			$items['ini:'.$k] = (string)$sec[$k];

	foreach (sset_raw_keys() as $k)
		$items['set:'.$k] = sset_setting_row($k);
	foreach (sset_settings_like('account-panel-feature-') as $k => $v)
		$items['set:'.$k] = $v;

	$items['account-default-shell'] = (string)setting_get('account-default-shell');
	$items['api-enabled'] = setting_get('api-enabled', '0') === '1' ? '1' : '0';
	$items['mcp-enabled'] = setting_get('mcp-enabled', '0') === '1' ? '1' : '0';
	$items['stats'] = array('enabled' => setting_get('stats-enabled', '1') === '0' ? '0' : '1',
	                        'geoip_update' => setting_get('stats-geoip-update', '1') === '0' ? '0' : '1');
	$items['shell-log'] = array('enabled' => setting_get('shell-log-enabled', '0') === '1' ? '1' : '0',
	                            'days' => sset_setting_row('shell-log-days'));
	if (function_exists('limits_defaults')) {
		$l = limits_defaults();
		$items['limits-default'] = sset_norm(array('cpu' => $l['cpu'], 'memory_mb' => $l['memory_mb'],
			'processes' => $l['processes'], 'db_conn' => $l['db_conn']));
	}
	$items['webmail-link'] = setting_get('webmail-link', '1') === '0' ? '0' : '1';
	if (function_exists('auto_update_status')) {
		$u = auto_update_status();
		if ($u['installed'])
			$items['auto-update'] = array('on' => $u['on'] ? '1' : '0', 'hour' => (string)(int)$u['hour']);
	}
	if (function_exists('dnf_automatic_status'))
		$items['dnf-automatic'] = dnf_automatic_status()['on'] ? '1' : '0';
	if (function_exists('root_mail_forward_active'))
		$items['root-mail-forward'] = root_mail_forward_active() ? '1' : '0';

	if (function_exists('backup_exclude_rules')) {
		$rules = array();
		foreach (backup_exclude_rules('*') as $r)
			$rules[] = array('kind' => (string)$r['kind'], 'pattern' => (string)$r['pattern'],
			                 'scope' => (string)$r['scope'], 'note' => (string)$r['note']);
		$items['backup-excludes'] = $rules;
	}
	if ($export && ($items['set:ai-url'] ?? '') !== '' && preg_match('#^https?://(127\.|localhost|\[::1\])#i', $items['set:ai-url']))
		$notes[] = 'AI assistant: its model runs on this server ('.$items['set:ai-url'].'); the new server needs one at that address too.';
	return array($items, $notes);
}

/* Change a [reqad] key of server-software.ini in place (added when missing). */
function sset_ini_set($key, $value) {
	global $ini;
	$f = _PATH.'/etc/server-software.ini';
	$lines = file($f, FILE_IGNORE_NEW_LINES);
	if ($lines === false)
		return 'cannot read '.$f;
	$sec = ''; $end = null; $done = false;
	foreach ($lines as $i => $l) {
		if (preg_match('/^\s*\[([^\]]+)\]/', $l, $m)) {
			if ($sec === 'reqad' && $end === null)
				$end = $i;
			$sec = $m[1];
			continue;
		}
		if ($sec === 'reqad' && preg_match('/^\s*'.preg_quote($key, '/').'\s*=/', $l)) {
			$lines[$i] = $key.'='.$value;
			$done = true;
			break;
		}
	}
	if (!$done) {
		if ($end === null)
			$end = count($lines);
		while ($end > 0 && trim($lines[$end - 1]) === '')
			$end--;
		array_splice($lines, $end, 0, array($key.'='.$value));
	}
	if (file_put_contents($f, implode("\n", $lines)."\n") === false)
		return 'cannot write '.$f;
	if (is_array($ini))
		$ini[$key] = $value;
	return '';
}

function sset_want_reqad(array $file, array $cur) {
	if (isset($file['shell-log']) && ($file['shell-log']['days'] ?? null) === '')
		$file['shell-log']['days'] = null;      // files from the first version wrote "not set" as ''
	/* server-wide backup exclusions: add the missing ones, keep this server's */
	if (isset($file['backup-excludes'], $cur['backup-excludes'])) {
		$have = array();
		foreach ($cur['backup-excludes'] as $r)
			$have[$r['kind'].'|'.$r['pattern']] = true;
		$want = $cur['backup-excludes'];
		foreach ($file['backup-excludes'] as $r)
			if (!isset($have[$r['kind'].'|'.$r['pattern']]))
				$want[] = $r;
		$file['backup-excludes'] = $want;
	}
	return $file;
}

function sset_apply_reqad(array $ch, array $cur) {
	$out = array();
	$add = function ($r, $what) use (&$out) {
		if (is_string($r))
			$r = $r === '' ? result_ok($what) : result_error($r);
		$out[] = $r['ok'] ? array('ok', $what.($r['message'] !== '' && $r['message'] !== $what ? ': '.sset_msg($r['message']) : ''))
		                  : array('error', $what.': '.sset_msg($r['error']));
		foreach ($r['warnings'] ?? array() as $w)
			$out[] = array('warn', $what.': '.sset_msg($w));
	};
	foreach ($ch as $k => $v)
		if (strpos($k, 'ini:') === 0)
			$add(sset_ini_set(substr($k, 4), $v), 'server-software.ini '.substr($k, 4).'='.$v);
	/* mailing lists on or off: their services, mail router and pages follow the switch */
	if (isset($ch['ini:mailinglists']) && is_file(_PATH.'/scripts/update/setup_mailing_lists.sh')) {
		$o = array();
		exec('sudo -n /bin/bash '.escapeshellarg(_PATH.'/scripts/update/setup_mailing_lists.sh').' 2>&1', $o, $rc);
		$out[] = $rc === 0 ? array('ok', 'mailing lists set up '.($ch['ini:mailinglists'] === '1' ? 'on' : 'off'))
		                   : array('error', 'mailing lists: setup_mailing_lists.sh failed: '.sset_msg(implode('; ', array_slice($o, -3))));
	}
	foreach ($ch as $k => $v)
		if (strpos($k, 'set:') === 0)
			$add(sset_setting_write(substr($k, 4), $v) ? '' : 'could not be saved', substr($k, 4));
	if (($ch['set:ai-enabled'] ?? '') === '1' && setting_get('ai-key') === '' && !preg_match('#^https?://(127\.|localhost|\[::1\])#i', setting_get('ai-url')))
		$out[] = array('warn', 'the account panel AI assistant is on but has no API key here: export with --with-secrets, or set it in Accounts > AI assistant');

	if (isset($ch['account-default-shell'])) {
		$sh = $ch['account-default-shell'];
		if ($sh !== '' && function_exists('account_shell_modes') && !isset(account_shell_modes()[$sh]))
			$add('not a shell mode here', 'default shell of new accounts');
		else
			$add(setting_put('account-default-shell', $sh) ? '' : 'could not be saved', 'default shell of new accounts');
	}
	if (isset($ch['api-enabled']) && function_exists('api_set_enabled'))
		$add(api_set_enabled($ch['api-enabled'] === '1'), 'REST API');
	if (isset($ch['mcp-enabled']) && function_exists('mcp_set_enabled'))
		$add(mcp_set_enabled($ch['mcp-enabled'] === '1'), 'AI access (MCP)');
	if (isset($ch['stats']) && function_exists('stats_settings_set'))
		$add(stats_settings_set($ch['stats']['enabled'] === '1', $ch['stats']['geoip_update'] === '1'), 'visitor stats');
	if (isset($ch['shell-log']) && function_exists('shelllog_set')) {
		$d = (int)$ch['shell-log']['days'];
		$add(shelllog_set($ch['shell-log']['enabled'] === '1', $d > 0 ? $d : null), 'shell activity log');
		if ($ch['shell-log']['days'] === null)
			sset_setting_write('shell-log-days', null);
	}
	if (isset($ch['limits-default']) && function_exists('limits_defaults_set')) {
		$l = $ch['limits-default'];
		$add(limits_defaults_set((int)$l['cpu'], (int)$l['memory_mb'], (int)$l['processes'], (int)$l['db_conn']), 'default session limits');
	}
	if (isset($ch['webmail-link'])) {
		setting_put('webmail-link', $ch['webmail-link']);
		$w = function_exists('webmail_links_sync_all') ? webmail_links_sync_all() : array();
		$add($w ? implode('; ', (array)$w) : '', '/webmail address on the sites');
	}
	if (isset($ch['auto-update'])) {
		$u = auto_update_status();
		setting_put('auto-update-time', (int)$ch['auto-update']['hour'].':'.(int)$u['min']);
		$add(auto_update_cron_write($ch['auto-update']['on'] === '1', (int)$ch['auto-update']['hour'], (int)$u['min']), 'nightly Reqad update');
	}
	if (isset($ch['dnf-automatic']))
		$add(dnf_automatic_set($ch['dnf-automatic'] === '1'), 'automatic system updates (dnf-automatic)');
	if (isset($ch['root-mail-forward'])) {
		$on = $ch['root-mail-forward'] === '1';
		if ($on && (setting_get('email') === '' || !smtp_configured()))
			$out[] = array('warn', 'root mail forwarding: not turned on - it needs a contact email and a sending method (Settings)');
		else {
			shell_exec('sudo -n '._PATH.'/scripts/setup_root_mail_alias.sh '.escapeshellarg($on ? 'enable' : 'disable').' 2>&1');
			$add(root_mail_forward_active() === $on ? '' : 'the alias did not change', 'root mail forwarding');
		}
	}
	if (isset($ch['backup-excludes'])) {
		$have = array();
		foreach ($cur['backup-excludes'] ?? array() as $r)
			$have[$r['kind'].'|'.$r['pattern']] = true;
		foreach ($ch['backup-excludes'] as $r)
			if (!isset($have[$r['kind'].'|'.$r['pattern']]))
				$add(backup_exclude_add('*', $r['kind'], $r['pattern'], $r['scope'], $r['note']), 'backup exclusion '.$r['pattern']);
	}
	return $out;
}

/* ------------------------------------------------------- mail settings ---- */

/* The settings forms of Email > Exim / Dovecot / SpamAssassin. */
function sset_mail_conf($which, $export, array $leave_out = array()) {
	$items = array(); $notes = array();
	if (!function_exists('mail_settings_current') || mail_config_read($which) === null || mail_config_read($which) === '')
		return array($items, $notes);
	$defs = mail_setting_keys($which);
	foreach (mail_settings_current($which) as $k => $v) {
		if (in_array($k, $leave_out, true))
			continue;
		/* an empty macro with a default is one the file does not have (an
		   update step not run yet): applying it would write the default */
		if ($v === '' && !empty($defs[$k]['macro']) && (string)($defs[$k]['default'] ?? '') !== '')
			continue;
		if ($export && sset_has_hostname($v)) {
			$notes[] = "$which $k names this server's hostname, not copied";
			continue;
		}
		$items['conf:'.$k] = (string)$v;
	}
	return array($items, $notes);
}

/* Apply 'conf:' changes through the settings form's own path; a value this
   server's form does not take is reported and left out. */
function sset_mail_conf_apply($which, array $ch, $label) {
	$out = array(); $posted = array();
	$defs = mail_setting_keys($which);
	foreach ($ch as $k => $v) {
		if (strpos($k, 'conf:') !== 0)
			continue;
		$key = substr($k, 5);
		if (!isset($defs[$key]))
			continue;
		/* the form's empty memory limit means "leave it"; here it means back to
		   Dovecot's default, which the script that owns limits.conf does */
		if ($which === 'dovecot' && ($defs[$key]['special'] ?? '') === 'vsz' && (string)$v === '') {
			exec('sudo -n /bin/bash '.escapeshellarg(_PATH.'/scripts/update/setup_dovecot_vsz.sh').' --reset 2>&1', $o, $rc);
			$out[] = $rc === 0 ? array('ok', 'Dovecot memory limit per mail process: back to the default')
			                   : array('error', 'Dovecot memory limit per mail process: '.trim(implode(' ', $o)));
			continue;
		}
		$err = mail_setting_validate($key, $defs[$key], (string)$v);
		if ($err !== '') {
			$out[] = array('warn', "$label $key: ".sset_msg($err).' Not copied.');
			continue;
		}
		$posted[$key] = (string)$v;
	}
	if (!$posted)
		return $out;
	$r = mail_settings_apply($which, $posted);
	$out[] = $r['error'] !== '' ? array('error', "$label settings: ".sset_msg($r['error']))
	                            : array('ok', "$label settings (".implode(', ', array_keys($posted))."): ".sset_msg($r['success']));
	return $out;
}

function sset_read_exim($export) {
	list($items, $notes) = sset_mail_conf('exim', $export, array('primary_hostname'));
	if (!$items)
		return array(array(), array());
	if (function_exists('exim_dnslists_read')) {
		$lists = array();
		foreach (exim_dnslists_read() as $l)
			$lists[] = isset($l['names']) ? array_values($l['names'])
				: array_values(array_map(function ($h) { return preg_replace('/[=!&\/].*$/s', '', trim($h)); }, $l['hosts']));
		$items['dnslists'] = $lists;
	}
	if (function_exists('exim_dbl_status'))
		$items['dbl'] = exim_dbl_status() ? '1' : '0';
	if (function_exists('skiprbl_extra')) {
		$extra = array();
		foreach (preg_split('/\r\n|\r|\n/', skiprbl_extra()) as $line) {
			if (trim($line) === '')
				continue;
			if ($export && sset_is_self(preg_replace('/#.*$/', '', $line))) {
				$notes[] = 'skip-RBL: '.trim(preg_replace('/#.*$/', '', $line)).' is this server, not copied';
				continue;
			}
			$extra[] = rtrim($line);
		}
		$items['skiprbl-extra'] = implode("\n", $extra);
		$items['skiprbl-providers-off'] = skiprbl_disabled();
		$items['skiprbl-providers-on'] = skiprbl_enabled_keys();
		$g = skiprbl_exim_status();
		$items['skiprbl-guard'] = $g['total'] > 0 && $g['guarded'] === $g['total'] ? '1' : '0';
	}
	$wire = '/usr/libexec/reqad/clamav-exim-wire.sh';
	if (is_executable($wire)) {
		$m = trim((string)shell_exec('sudo -n '.$wire.' status 2>/dev/null'));
		if (in_array($m, array('tag', 'deny', 'disabled'), true))
			$items['clamav'] = $m;
	}
	return array($items, $notes);
}

function sset_apply_exim(array $ch, array $cur) {
	$out = sset_mail_conf_apply('exim', $ch, 'Exim');
	if (isset($ch['dnslists'])) {
		$now = $cur['dnslists'];
		if (count($now) !== count($ch['dnslists']))
			$out[] = array('warn', 'Exim blocklists: the source has '.count($ch['dnslists']).' blocklist checks and this server '.count($now)
				.', so they cannot be matched one to one. Not copied; set them on Email > Exim > Blocklists: '
				.implode(' | ', array_map(function ($l) { return implode(' : ', $l); }, $ch['dnslists'])));
		else
			foreach ($ch['dnslists'] as $i => $names)
				if (!sset_same($names, $now[$i])) {
					$r = exim_dnslists_apply($i, $names);
					$out[] = $r['error'] !== '' ? array('error', 'Exim blocklist '.($i + 1).': '.sset_msg($r['error']))
					                            : array('ok', 'Exim blocklist '.($i + 1).': '.implode(' : ', $names));
				}
	}
	if (isset($ch['dbl'])) {
		$r = exim_dbl_apply($ch['dbl'] === '1');
		$out[] = $r['error'] !== '' ? array('error', sset_msg($r['error'])) : array('ok', sset_msg($r['success']));
	}
	$rebuild = false;
	if (isset($ch['skiprbl-extra'])) {
		$err = '';
		$clean = skiprbl_clean_extra($ch['skiprbl-extra'], $err);
		if ($err !== '')
			$out[] = array('error', 'skip-RBL addresses: '.$err);
		else {
			setting_put('skiprbl-extra', implode("\n", $clean));
			$rebuild = true;
		}
	}
	$keys = array_keys(skiprbl_providers());
	foreach (array('skiprbl-providers-off' => 'skiprbl-disabled', 'skiprbl-providers-on' => 'skiprbl-enabled') as $k => $row)
		if (isset($ch[$k])) {
			setting_put($row, implode(',', array_values(array_intersect($ch[$k], $keys))));
			$rebuild = true;
		}
	if ($rebuild) {
		$r = skiprbl_rebuild();
		$out[] = $r['error'] !== '' ? array('error', 'skip-RBL list: '.sset_msg($r['error'])) : array('ok', sset_msg($r['success']));
	}
	if (isset($ch['skiprbl-guard'])) {
		$r = skiprbl_exim_apply($ch['skiprbl-guard'] === '1');
		$out[] = $r['error'] !== '' ? array('error', 'skip-RBL in Exim: '.sset_msg($r['error'])) : array('ok', sset_msg($r['success']));
	}
	if (isset($ch['clamav'])) {
		$wire = '/usr/libexec/reqad/clamav-exim-wire.sh';
		$cmd = $ch['clamav'] === 'disabled' ? 'disable' : 'enable '.$ch['clamav'];
		$o = trim((string)shell_exec('sudo -n '.$wire.' '.$cmd.' 2>&1'));
		$now = trim((string)shell_exec('sudo -n '.$wire.' status 2>/dev/null'));
		$out[] = $now === $ch['clamav'] ? array('ok', 'virus scanning of incoming mail: '.$now)
		                                : array('error', 'virus scanning of incoming mail: Exim refused the change. '.$o);
		if (function_exists('mail_stack_cache_clear'))
			mail_stack_cache_clear();
	}
	return $out;
}

function sset_read_spamassassin($export) {
	list($items, $notes) = sset_mail_conf('spamassassin', $export);
	foreach (array('conf:trusted_networks', 'conf:internal_networks') as $k)
		if ($export && isset($items[$k])) {
			$keep = array();
			foreach (preg_split('/\s+/', trim($items[$k])) as $t)
				if ($t !== '' && !sset_is_self(ltrim($t, '!')))
					$keep[] = $t;
			$items[$k] = implode(' ', $keep);
		}
	return array($items, $notes);
}

/* the networks: the source's list, plus this server's own addresses it had */
function sset_want_spamassassin(array $file, array $cur) {
	foreach (array('conf:trusted_networks', 'conf:internal_networks') as $k)
		if (isset($file[$k], $cur[$k]) && $file[$k] !== '') {
			$list = preg_split('/\s+/', trim($file[$k]));
			foreach (preg_split('/\s+/', trim($cur[$k])) as $t)
				if ($t !== '' && sset_is_self(ltrim($t, '!')) && !in_array($t, $list, true))
					$list[] = $t;
			$file[$k] = implode(' ', $list);
		}
	return $file;
}

function sset_apply_spamassassin(array $ch, array $cur) {
	return sset_mail_conf_apply('spamassassin', $ch, 'SpamAssassin');
}

function sset_read_dovecot($export) {
	/* the troubleshooting switches are for a while, not for a new server */
	list($items, $notes) = sset_mail_conf('dovecot', $export, array('auth_verbose', 'auth_debug', 'auth_debug_passwords', 'mail_debug'));
	if (!$items)
		return array(array(), array());
	if (function_exists('dovecot_fts_info'))
		$items['fts'] = dovecot_fts_info()['state'] === 'enabled' ? '1' : '0';
	global $db;
	$rows = array();
	$r = $db->query("SELECT name, enabled, priority, match_type, conditions, actions, stop FROM email_filters WHERE scope = 'global' ORDER BY priority, id");
	while ($r && ($row = $r->fetchArray(SQLITE3_ASSOC)))
		$rows[] = sset_norm($row);
	$items['filters'] = $rows;
	return array($items, $notes);
}

function sset_apply_dovecot(array $ch, array $cur) {
	global $db;
	$out = sset_mail_conf_apply('dovecot', $ch, 'Dovecot');
	if (isset($ch['fts'])) {
		if ($ch['fts'] === '0')
			$out[] = array('warn', 'full-text search is on here and off on the source; left on (there is no switch to turn it off)');
		else {
			exec('sudo -n /bin/bash '.escapeshellarg(_PATH.'/scripts/update/setup_dovecot_fts.sh').' 2>&1', $o, $rc);
			$out[] = $rc === 0 && dovecot_fts_info()['state'] === 'enabled' ? array('ok', 'full-text search in mailboxes: on')
				: array('error', 'full-text search in mailboxes: '.trim(implode(' ', array_slice($o, -3))));
		}
	}
	if (isset($ch['filters'])) {
		$old = $cur['filters'];
		$put = function (array $rows) use ($db) {
			$db->exec("DELETE FROM email_filters WHERE scope = 'global'");
			foreach ($rows as $f) {
				$st = $db->prepare("INSERT INTO email_filters (scope, target, name, enabled, priority, match_type, conditions, actions, stop)
				                    VALUES ('global', '', :n, :e, :p, :m, :c, :a, :s)");
				$st->bindValue(':n', (string)$f['name'], SQLITE3_TEXT);
				$st->bindValue(':e', (int)$f['enabled'], SQLITE3_INTEGER);
				$st->bindValue(':p', (int)$f['priority'], SQLITE3_INTEGER);
				$st->bindValue(':m', (string)$f['match_type'], SQLITE3_TEXT);
				$st->bindValue(':c', (string)$f['conditions'], SQLITE3_TEXT);
				$st->bindValue(':a', (string)$f['actions'], SQLITE3_TEXT);
				$st->bindValue(':s', (int)$f['stop'], SQLITE3_INTEGER);
				$st->execute();
			}
			return sieve_write_system($db, 'global', '');
		};
		$err = $put($ch['filters']);
		if ($err !== '') {
			$put($old);
			$out[] = array('error', 'server-wide mail filters: the script did not compile, the old filters were put back. '.sset_msg($err));
		} else
			$out[] = array('ok', 'server-wide mail filters: '.count($ch['filters']).' filter(s)');
	}
	return $out;
}

/* ------------------------------------------------------ ModSecurity ---- */

function sset_modsec_here() {
	return function_exists('modsec_enabled') && modsec_enabled() && function_exists('modsec_settings');
}

function sset_read_modsecurity($export) {
	$items = array(); $notes = array();
	if (!sset_modsec_here())
		return array($items, $notes);
	$s = modsec_settings();
	foreach (array('mode', 'pl', 'threshold', 'body_mb', 'new_accounts', 'patches_off', 'removed', 'custom', 'data') as $k)
		$items[$k] = sset_norm($s[$k]);
	$fw = function_exists('modsec_fw_settings') ? modsec_fw_settings() : json_decode(setting_get('modsec-fw', ''), true);
	if (is_array($fw)) {
		if ($export && isset($fw['never'])) {
			$keep = array();
			foreach (preg_split('/\r\n|\r|\n/', (string)$fw['never']) as $line)
				if (!sset_is_self(preg_replace('/#.*$/', '', $line)))
					$keep[] = $line;
			$fw['never'] = implode("\n", $keep);
		}
		$items['fw'] = sset_norm($fw);
	}
	if ($export && defined('MODSEC_DATA_DIR'))
		foreach (array_keys($s['data']) as $n)
			if (strpos($s['custom'], MODSEC_DATA_DIR.'/'.$n) === false)
				$notes[] = "ModSecurity data file $n is copied but no custom rule uses it";
	return array($items, $notes);
}

function sset_apply_modsecurity(array $ch, array $cur) {
	$out = array();
	if (($e = modsec_front_error()) !== '')
		return array(array('error', 'ModSecurity: '.$e));
	$s = modsec_settings();
	$base = array_diff(array_keys($ch), array('fw'));
	if ($base) {
		foreach (array('pl', 'threshold', 'body_mb', 'new_accounts') as $k)
			if (isset($ch[$k]))
				$s[$k] = (int)$ch[$k];
		if (isset($ch['mode'])) {
			if (!isset(modsec_modes()[$ch['mode']]))
				return array(array('error', 'ModSecurity: unknown mode '.$ch['mode']));
			$s['mode'] = $ch['mode'];
		}
		if (!isset(modsec_paranoia_levels()[$s['pl']]) || $s['threshold'] < 2 || $s['threshold'] > 999 || $s['body_mb'] < 1 || $s['body_mb'] > 1024)
			return array(array('error', 'ModSecurity: the paranoia level, threshold or request size is out of range here'));
		if (isset($ch['patches_off']))
			$s['patches_off'] = array_values(array_filter((array)$ch['patches_off'], 'is_string'));
		if (isset($ch['removed'])) {
			$s['removed'] = array();
			foreach ((array)$ch['removed'] as $r)
				if (isset($r['id']) && modsec_rule_id_valid($r['id']) && (($r['path'] ?? '') === '' || modsec_path_valid($r['path'])))
					$s['removed'][] = $r + array('path' => '', 'note' => '', 'added' => date('Y-m-d H:i'), 'by' => 'settings import');
				else
					$out[] = array('warn', 'ModSecurity: switched-off rule '.json_encode($r).' is not valid here, left out');
		}
		if (isset($ch['custom'])) {
			if (preg_match('/^\s*Include(?:Optional)?\s/mi', $ch['custom']))
				return array(array('error', 'ModSecurity: the custom rules have an Include line, which is not allowed; nothing was changed'));
			$s['custom'] = str_replace("\r\n", "\n", $ch['custom']);
		}
		if (isset($ch['data'])) {
			$s['data'] = array();
			foreach ((array)$ch['data'] as $n => $t)
				if (modsec_data_name_valid($n))
					$s['data'][$n] = (string)$t;
		}
		$r = modsec_apply($s);
		if (!$r['ok']) {
			$err = sset_msg($r['error']);
			if (isset($ch['custom']) && function_exists('modsec_custom_error'))
				$err = modsec_custom_error($err);
			return array(array('error', 'ModSecurity: nginx did not take the configuration, nothing was changed. '.$err));
		}
		foreach (array('mode', 'pl', 'threshold', 'body_mb', 'new_accounts') as $k)
			setting_put('modsec-'.str_replace('_', '-', $k), (string)$s[$k]);
		if ($s['mode'] === 'detect' && setting_get('modsec-detect-since', '') === '')
			setting_put('modsec-detect-since', date('Y-m-d'));
		setting_put('modsec-patches-off', json_encode($s['patches_off']));
		setting_put('modsec-removed', json_encode($s['removed']));
		setting_put('modsec-custom', $s['custom']);
		setting_put('modsec-data', json_encode($s['data']));
		if (function_exists('route_log'))
			route_log('modsecurity settings imported: '.implode(', ', $base));
		$out[] = array('ok', 'ModSecurity ('.implode(', ', $base).'): applied, mode '.$s['mode']);
	}
	if (isset($ch['fw'])) {
		if (!function_exists('modsec_fw_save'))
			$out[] = array('warn', 'ModSecurity firewall blocks: this server\'s add-on has no firewall part yet; not copied');
		else {
			$r = modsec_fw_save($ch['fw'], 'settings import');
			$out[] = $r['ok'] ? array('ok', 'ModSecurity firewall blocks: '.sset_msg($r['message'])) : array('error', 'ModSecurity firewall blocks: '.sset_msg($r['error']));
		}
	}
	return $out;
}

/* ------------------------------------------------------------------ csf ---- */

function sset_csf_here() {
	return is_file(SSET_CSF_DIR.'/csf.conf') && (is_executable('/usr/sbin/csf') || is_executable('/usr/local/sbin/csf'));
}

/* csf.conf options that describe this machine, hold secrets or name files. */
function sset_csf_skip($key, $value) {
	static $exact = array('TESTING', 'TESTING_INTERVAL', 'ETH_DEVICE', 'ETH6_DEVICE', 'ETH_DEVICE_SKIP', 'URLGET', 'URLPROXY',
		'MM_LICENSE_KEY', 'RECAPTCHA_SITEKEY', 'RECAPTCHA_SECRET', 'ST_MYSQL_USER', 'ST_MYSQL_PASS', 'ST_MYSQL_HOST',
		'GENERIC', 'DEBUG', 'DOCKER', 'DOCKER_DEVICE', 'DOCKER_NETWORK4', 'DOCKER_NETWORK6');
	return in_array($key, $exact, true)
		|| preg_match('/^(UI|MESSENGER\w*|CLUSTER_\w+|CUSTOM\d_LOG)$|^UI_/', $key)
		|| substr((string)$value, 0, 1) === '/';
}

/* The port lists: what the source opens is added, nothing here is closed. */
function sset_csf_port_keys() {
	return array('TCP_IN', 'TCP_OUT', 'UDP_IN', 'UDP_OUT', 'TCP6_IN', 'TCP6_OUT', 'UDP6_IN', 'UDP6_OUT');
}

function sset_csf_conf_read() {
	$out = array();
	foreach (file(SSET_CSF_DIR.'/csf.conf', FILE_IGNORE_NEW_LINES) ?: array() as $l)
		if (preg_match('/^([A-Z0-9_]+)\s*=\s*"(.*)"\s*$/', $l, $m))
			$out[$m[1]] = $m[2];
	return $out;
}

/* A csf list file as entry => the whole line ('#' comments kept with it). */
function sset_csf_list_read($name) {
	$out = array();
	foreach (@file(SSET_CSF_DIR.'/'.$name, FILE_IGNORE_NEW_LINES) ?: array() as $l) {
		$entry = trim(preg_replace('/#.*$/', '', $l));
		if ($entry !== '' && !isset($out[$entry]))
			$out[$entry] = trim($l);
	}
	return $out;
}

function sset_read_csf($export) {
	$items = array(); $notes = array();
	if (!sset_csf_here())
		return array($items, $notes);
	foreach (sset_csf_conf_read() as $k => $v) {
		if (sset_csf_skip($k, $v))
			continue;
		if ($export && (sset_has_hostname($v) || sset_is_self($v))) {
			$notes[] = "csf $k names this server, not copied";
			continue;
		}
		$items['conf:'.$k] = $v;
	}
	foreach (array('allow' => 'csf.allow', 'ignore' => 'csf.ignore', 'pignore' => 'csf.pignore') as $k => $file) {
		$list = array();
		foreach (sset_csf_list_read($file) as $entry => $line) {
			if ($export) {
				/* Reqad's own lines are written from its database (remote MySQL
				   access, the panel allowlist); Include names a local file */
				if (preg_match('/#\s*reqad-/', $line) || preg_match('/^Include\s/i', $entry))
					continue;
				if (in_array($entry, array('127.0.0.1', '::1'), true))
					continue;
				if ($k !== 'pignore' && sset_is_self($entry)) {
					$notes[] = "$file: $entry is this server, not copied";
					continue;
				}
			}
			$list[$entry] = $line;
		}
		$items[$k] = $list;
	}
	return array($items, $notes);
}

function sset_want_csf(array $file, array $cur) {
	foreach ($file as $k => $v) {
		if (strpos($k, 'conf:') === 0) {
			$key = substr($k, 5);
			if (!isset($cur[$k]))
				continue;
			if (sset_csf_skip($key, $cur[$k])) {
				unset($file[$k]);
				continue;
			}
			if (in_array($key, sset_csf_port_keys(), true)) {
				$have = array_values(array_filter(array_map('trim', explode(',', $cur[$k])), 'strlen'));
				foreach (array_filter(array_map('trim', explode(',', $v)), 'strlen') as $p)
					if (!in_array($p, $have, true))
						$have[] = $p;
				$file[$k] = implode(',', $have);
			} elseif (in_array($key, array('DENY_IP_LIMIT', 'DENY_TEMP_IP_LIMIT'), true) && ctype_digit($v) && ctype_digit($cur[$k]))
				$file[$k] = (string)max((int)$v, (int)$cur[$k]);
		} elseif (isset($cur[$k]) && is_array($v)) {
			$file[$k] = $cur[$k] + $v;      // entries already here keep their line
		}
	}
	/* A port in csf's per-country rule (FTP limited to some countries) stays
	   out of the open lists, or the merge would open it to every country. */
	$cc_list = $file['conf:CC_ALLOW_PORTS'] ?? ($cur['conf:CC_ALLOW_PORTS'] ?? '');
	if (trim((string)$cc_list) !== '') {
		$cc_ports = array_filter(array_map('trim', explode(',', (string)($file['conf:CC_ALLOW_PORTS_TCP'] ?? ($cur['conf:CC_ALLOW_PORTS_TCP'] ?? '')))), 'strlen');
		foreach (array('TCP_IN', 'TCP6_IN') as $key)
			if ($cc_ports && isset($file['conf:'.$key]))
				$file['conf:'.$key] = implode(',', array_values(array_diff(
					array_filter(array_map('trim', explode(',', $file['conf:'.$key])), 'strlen'), $cc_ports)));
	}
	return $file;
}

function sset_apply_csf(array $ch, array $cur) {
	$out = array();
	$files = array('csf.conf', 'csf.allow', 'csf.ignore', 'csf.pignore');
	$bak = '/var/lib/reqad/settings-import/csf-'.date('Ymd-His');
	@mkdir($bak, 0700, true);
	foreach ($files as $f)
		if (is_file(SSET_CSF_DIR.'/'.$f) && !copy(SSET_CSF_DIR.'/'.$f, "$bak/$f"))
			return array(array('error', "csf: could not back up $f, nothing was changed"));
	$restore = function () use ($files, $bak) {
		foreach ($files as $f)
			if (is_file("$bak/$f"))
				file_put_contents(SSET_CSF_DIR.'/'.$f, file_get_contents("$bak/$f"));
	};

	$conf = array();
	foreach ($ch as $k => $v)
		if (strpos($k, 'conf:') === 0)
			$conf[substr($k, 5)] = $v;
	if ($conf) {
		$lines = file(SSET_CSF_DIR.'/csf.conf', FILE_IGNORE_NEW_LINES);
		foreach ($lines as $i => $l)
			if (preg_match('/^([A-Z0-9_]+)\s*=\s*"/', $l, $m) && isset($conf[$m[1]]))
				$lines[$i] = $m[1].' = "'.str_replace('"', '', $conf[$m[1]]).'"';
		file_put_contents(SSET_CSF_DIR.'/csf.conf', implode("\n", $lines)."\n");    // in place: owner and mode stay
	}
	$added = array();
	foreach (array('allow' => 'csf.allow', 'ignore' => 'csf.ignore', 'pignore' => 'csf.pignore') as $k => $file) {
		if (!isset($ch[$k]))
			continue;
		$new = array_diff_key($ch[$k], $cur[$k] ?? array());
		if (!$new)
			continue;
		$text = "\n# added by reqad settings import, ".date('Y-m-d H:i')."\n".implode("\n", $new)."\n";
		file_put_contents(SSET_CSF_DIR.'/'.$file, $text, FILE_APPEND);
		$added[] = count($new)." in $file";
	}
	exec('csf -r 2>&1', $o, $rc);
	if ($rc !== 0) {
		$restore();
		exec('csf -r 2>&1');
		return array(array('error', 'csf: the firewall did not start with the new settings, the old files were put back ('
			.trim(implode(' ', array_slice($o, -2))).')'));
	}
	exec('systemctl restart lfd 2>&1', $o2, $rc2);
	if ($conf)
		$out[] = array('ok', 'csf.conf: '.implode(', ', array_keys($conf)));
	if ($added)
		$out[] = array('ok', 'csf lists: added '.implode(', ', $added));
	if ($rc2 !== 0)
		$out[] = array('warn', 'lfd did not restart: '.trim(implode(' ', $o2)));
	$out[] = array('ok', "csf restarted (the files from before are in $bak)");
	return $out;
}

/* ------------------------------------------------------ secrets, backup ---- */

function sset_read_secrets($export) {
	$items = array(); $notes = array();
	foreach (array('mail-provider', 'smtp_server', 'smtp_user', 'smtp_password', 'smtp_port', 'smtp_from', 'pagespeed-api-key', 'ai-key') as $k)
		$items['set:'.$k] = sset_setting_row($k);

	$dns = array('dns-provider', 'cloudflare-api-token', 'cpanel-api-token', 'cpanel-server', 'cpanel-username', 'cpanel-insecure-tls',
		'powerdns-server', 'powerdns-api-key', 'powerdns-mode', 'powerdns-insecure-tls', 'powerdns-ns1', 'powerdns-ns2',
		'powerdns-agent-url', 'powerdns-agent-token', 'powerdns-cpanel-ssh-host', 'powerdns-cpanel-ssh-user');
	$skip_dns = false;
	if ($export && setting_get('dns-provider') === 'powerdns') {
		$host = strtolower(trim((string)parse_url(setting_get('powerdns-server'), PHP_URL_HOST), '[]'));
		if ($host === '' || in_array($host, array('localhost', '127.0.0.1', '::1'), true) || sset_is_self($host) || $host === sset_self()['hostname']) {
			$skip_dns = true;
			$notes[] = 'DNS provider: this server runs its own PowerDNS, not copied. The new server can keep its zones here with a DNS API key (Settings > DNS Settings > API keys).';
		}
	}
	if (!$skip_dns)
		foreach ($dns as $k)
			$items['set:'.$k] = sset_setting_row($k);
	if ($export && !$skip_dns && setting_get('powerdns-cpanel-ssh-key') !== '')
		$notes[] = 'DNS provider: the ssh key file '.setting_get('powerdns-cpanel-ssh-key').' is not copied; copy it by hand and set it in DNS Settings.';
	return array($items, $notes);
}

function sset_apply_secrets(array $ch, array $cur) {
	$out = array();
	foreach ($ch as $k => $v)
		if (strpos($k, 'set:') === 0)
			$out[] = sset_setting_write(substr($k, 4), $v) ? array('ok', substr($k, 4)) : array('error', substr($k, 4).': could not be saved');
	if (isset($ch['set:powerdns-server']) && (string)$ch['set:powerdns-server'] !== '') {
		$u = parse_url((string)$ch['set:powerdns-server']);
		$port = isset($u['port']) ? (int)$u['port'] : 0;
		if ($port > 0 && !in_array($port, array(80, 443), true) && function_exists('csf_open_tcp_out')) {
			$fw = csf_open_tcp_out($port);
			if ($fw === 'updated')
				$out[] = array('ok', "outgoing port $port opened in csf for the DNS server");
			elseif ($fw === 'error')
				$out[] = array('warn', "outgoing port $port could not be opened in csf (TCP_OUT)");
		}
	}
	if (isset($ch['set:smtp_server']) || isset($ch['set:smtp_from']))
		$out[] = array('warn', 'a sending method is set now: admins without two-factor login get their login codes by mail');
	return $out;
}

function sset_read_backup($export) {
	$items = array(); $notes = array();
	foreach (array('backup-remote-host', 'backup-remote-user', 'backup-remote-port', 'backup-remote-dest',
	               'backup-remote-keep', 'backup-remote-dbmax', 'backup-remote-notify') as $k)
		$items['set:'.$k] = sset_setting_row($k);
	if ($export && setting_get('backup-remote-key') !== '')
		$notes[] = 'Remote backup: the ssh key '.setting_get('backup-remote-key').' is not copied.';
	return array($items, $notes);
}

function sset_apply_backup(array $ch, array $cur) {
	$out = array();
	foreach ($ch as $k => $v)
		if (strpos($k, 'set:') === 0)
			$out[] = sset_setting_write(substr($k, 4), $v) ? array('ok', substr($k, 4)) : array('error', substr($k, 4).': could not be saved');
	$out[] = array('warn', "remote backup: add this server's ssh public key on the backup server, and make sure its folder is not the source server's (rotation deletes the other server's backups)");
	return $out;
}

/* ------------------------------------------------------ config files ---- */

/* exim.conf, Dovecot's local.conf, SpamAssassin's local.cf with the hostname,
   addresses and secret-looking values masked: only to compare. */
function sset_configs() {
	$out = array();
	foreach (array('exim', 'dovecot', 'spamassassin') as $w) {
		$t = function_exists('mail_config_read') ? mail_config_read($w) : null;
		if ($t !== null && $t !== '')
			$out[$w] = sset_mask($t);
	}
	return $out;
}

function sset_mask($text) {
	$self = sset_self();
	$text = str_replace("\r\n", "\n", (string)$text);
	$text = preg_replace('/^(\s*[\w ]*(?:password|_pass|secret|client_send|api_?key)\s*=\s*).+$/mi', '$1<hidden>', $text);
	if ($self['hostname'] !== '')
		$text = str_ireplace($self['hostname'], '<hostname>', $text);
	foreach ($self['ips'] as $ip)
		$text = preg_replace('/(?<![\w.:])'.preg_quote($ip, '/').'(?![\w:]|\.\d)/i', '<ip>', $text);
	return $text;
}

/* ------------------------------------------------------ export / import ---- */

function sset_reqad_version() {
	$reqad_version = null;
	@include _PATH.'/public_html/modules/version.php';
	return is_array($reqad_version) ? (string)$reqad_version[0] : '';
}

function sset_read($g, $export) {
	$fn = 'sset_read_'.$g;
	list($items, $notes) = $fn($export);
	return array(sset_norm($items), $notes);
}

function sset_export($with_secrets) {
	$data = array(
		'format'  => SSET_FORMAT,
		'version' => 1,
		'created' => date('Y-m-d H:i:s T'),
		'source'  => array('hostname' => sset_self()['hostname'], 'reqad' => sset_reqad_version(),
		                   'os' => trim((string)shell_exec('. /etc/os-release 2>/dev/null; echo "$ID $VERSION_ID"'))),
		'secrets' => (bool)$with_secrets,
		'groups'  => array(),
		'notes'   => array(),
		'configs' => sset_configs(),
	);
	foreach (array_keys(sset_groups()) as $g) {
		if (!$with_secrets && ($g === 'secrets' || $g === 'backup'))
			continue;
		list($items, $notes) = sset_read($g, true);
		if ($items)
			$data['groups'][$g] = $items;
		foreach ($notes as $n)
			$data['notes'][] = $n;
	}
	return $data;
}

/* Read and check an export file. */
function sset_load($file) {
	$text = $file === '-' ? stream_get_contents(STDIN) : @file_get_contents($file);
	if ($text === false || $text === '')
		return result_error("cannot read $file");
	$d = json_decode($text, true);
	if (!is_array($d) || ($d['format'] ?? '') !== SSET_FORMAT || !isset($d['groups']) || !is_array($d['groups']))
		return result_error("$file is not a Reqad settings export");
	if ((int)($d['version'] ?? 0) > 1)
		return result_error("$file was made by a newer Reqad (format ".(int)$d['version']."); update this server first");
	return result_ok('', $d);
}

/* What an import would change: group => array(skip => reason) or
   array(changes => key => array(old, new), want => key => new, cur => all). */
function sset_plan(array $d, array $only, array $skip) {
	$plan = array();
	foreach (sset_groups() as $g => $label) {
		if (!isset($d['groups'][$g]))
			continue;
		if ($only && !in_array($g, $only, true))
			continue;
		if (in_array($g, $skip, true))
			continue;
		if ($g === 'backup' && !in_array('backup', $only, true)) {
			$plan[$g] = array('skip' => 'only with --only=backup (two servers backing up into the same folder delete each other\'s backups)');
			continue;
		}
		if ($g === 'modsecurity' && !sset_modsec_here()) {
			$plan[$g] = array('skip' => 'the ModSecurity add-on is not installed here');
			continue;
		}
		if ($g === 'csf' && !sset_csf_here()) {
			$plan[$g] = array('skip' => 'csf is not installed here');
			continue;
		}
		list($cur) = sset_read($g, false);
		if (!$cur) {
			$plan[$g] = array('skip' => 'nothing of it here ('.($g === 'exim' || $g === 'dovecot' || $g === 'spamassassin' ? 'no '.$g.' configuration' : 'not available').')');
			continue;
		}
		$file = sset_norm($d['groups'][$g]);
		$fn = 'sset_want_'.$g;
		$want = function_exists($fn) ? $fn($file, $cur) : $file;
		$changes = array(); $unknown = array();
		foreach ($want as $k => $v) {
			if (!array_key_exists($k, $cur)) {
				/* a settings row or ini key may simply not exist here yet */
				$row = strpos($k, 'set:') === 0 || strpos($k, 'ini:') === 0;
				if ($row && $v !== null)
					$changes[$k] = array(null, $v);
				elseif (!$row)
					$unknown[] = $k;
				continue;
			}
			if (!sset_same($cur[$k], $v))
				$changes[$k] = array($cur[$k], $v);
		}
		$plan[$g] = array('changes' => $changes, 'unknown' => $unknown, 'cur' => $cur);
	}
	return $plan;
}

function sset_apply(array $plan) {
	$res = array();
	foreach ($plan as $g => $p) {
		if (isset($p['skip']) || !$p['changes'])
			continue;
		$want = array();
		foreach ($p['changes'] as $k => $c)
			$want[$k] = $c[1];
		$fn = 'sset_apply_'.$g;
		$res[$g] = $fn($want, $p['cur']);
	}
	if (function_exists('route_log'))
		route_log('settings import: '.implode(', ', array_keys($res)));
	return $res;
}

/* A value for the dry-run list. */
function sset_show($k, $v, $old = null) {
	if (preg_match('/password|token|api-key|-key$|ai-key/', $k) && $v !== null && $v !== '')
		return '(hidden)';
	if ($v === null)
		return '(not set)';
	if (is_array($v)) {
		if (!$v)
			return '(none)';
		$is_list = array_keys($v) === range(0, count($v) - 1);
		if (!$is_list && is_array($old) && $old) {
			$new = array_diff_key($v, $old);
			if ($new && !array_diff_key($old, $v))
				return '+'.count($new).': '.mb_strimwidth(implode(', ', array_keys($new)), 0, 70, '...');
		}
		if ($is_list && !is_array($v[0]))
			return mb_strimwidth(implode(', ', $v), 0, 70, '...');
		if ($is_list && isset($v[0][0]))
			return mb_strimwidth(implode(' | ', array_map(function ($l) { return implode(' : ', (array)$l); }, $v)), 0, 70, '...');
		if ($is_list)
			return count($v).' item(s)';
		$parts = array();
		foreach ($v as $a => $b)
			$parts[] = $a.'='.(is_array($b) ? count($b) : mb_strimwidth((string)$b, 0, 20, '...'));
		return mb_strimwidth(implode(' ', $parts), 0, 70, '...');
	}
	if ($v === '')
		return '(default)';
	/* a list that only grows (csf ports): what is added */
	if (is_string($old) && $old !== '' && strpos($v, ',') !== false && strpos($v, $old) === 0)
		return '+ '.ltrim(substr($v, strlen($old)), ',');
	if (strpos($v, "\n") !== false)
		return (substr_count(rtrim($v), "\n") + 1).' lines';
	return mb_strimwidth($v, 0, 60, '...');
}

/* --------------------------------------------------------------- the CLI ---- */

function sset_usage() {
	$groups = '';
	foreach (sset_groups() as $g => $l)
		$groups .= sprintf("  %-14s %s\n", $g, $l);
	return <<<TXT
Usage: reqad settings export [--with-secrets] [--output=FILE]
       reqad settings import FILE [--dry-run] [--only=GROUPS] [--skip=GROUPS]
       reqad settings diff   FILE [--config=exim|dovecot|spamassassin]
       reqad settings groups

Copy server settings to another Reqad server: Exim, Dovecot and SpamAssassin
settings, Reqad's own settings, ModSecurity and the csf firewall. Not the
hostname, the server's addresses or anything of the hosting accounts (the
transfer tool moves those).

export:
  --with-secrets    Also the sending method, DNS provider, API keys and the
                    remote backup server (the file is then a password store)
  --output=FILE     Write to FILE (mode 0600) instead of standard output

import:
  --dry-run         Show what would change, change nothing
  --only=a,b        Only these groups (backup is applied only when named here)
  --skip=a,b        Leave these groups out
  Port lists and csf.allow / csf.ignore / csf.pignore are merged: what the
  source opens or lists is added, nothing here is taken away.

diff:
  The source's exim.conf, Dovecot local.conf and SpamAssassin local.cf against
  this server's (hostname and addresses masked): edits made by hand, which
  are not settings and are not imported.

Groups:
{$groups}
On a server without this command, export with its own code:
  ssh root@OLD '/opt/reqad/php-current/usr/bin/php -c /etc/reqad/php-fpm/php.ini -- export' < /usr/local/reqad/scripts/server_settings.php > old.json
TXT;
}

/* $sub, $pos, $opts as bin/reqad parses them. Exits. */
function sset_cli($sub, array $pos, array $opts) {
	$json = !empty($opts['json']);
	$list = function ($v) { return $v === true || $v === null ? array() : array_values(array_filter(array_map('trim', explode(',', (string)$v)), 'strlen')); };
	switch ($sub) {
	case 'groups':
		foreach (sset_groups() as $g => $l)
			printf("%-14s %s\n", $g, $l);
		exit(0);

	case 'export':
		$d = sset_export(!empty($opts['with-secrets']));
		$text = json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
		if (!empty($opts['output']) && $opts['output'] !== true) {
			$f = (string)$opts['output'];
			$old = umask(0077);
			$ok = file_put_contents($f, $text) !== false;
			umask($old);
			if (!$ok) {
				fwrite(STDERR, "reqad: cannot write $f\n");
				exit(1);
			}
			@chmod($f, 0600);
			fwrite(STDERR, "Settings written to $f (".implode(', ', array_keys($d['groups'])).").\n");
		} else
			echo $text;
		foreach ($d['notes'] as $n)
			fwrite(STDERR, "note: $n\n");
		if ($d['secrets'])
			fwrite(STDERR, "note: the file holds passwords and API keys - keep it like one, delete it after the import.\n");
		exit(0);

	case 'import':
	case 'diff':
		if (count($pos) !== 1) {
			fwrite(STDERR, "reqad: missing argument: the export file\n");
			exit(2);
		}
		$r = sset_load($pos[0]);
		if (!$r['ok']) {
			fwrite(STDERR, 'reqad: '.$r['error']."\n");
			exit(1);
		}
		$d = $r['data'];
		if ($sub === 'diff')
			sset_cli_diff($d, isset($opts['config']) && $opts['config'] !== true ? (string)$opts['config'] : '');
		$only = $list($opts['only'] ?? null);
		$skip = $list($opts['skip'] ?? null);
		foreach (array_merge($only, $skip) as $g)
			if (!isset(sset_groups()[$g])) {
				fwrite(STDERR, "reqad: unknown group '$g' (see 'reqad settings groups')\n");
				exit(2);
			}
		$plan = sset_plan($d, $only, $skip);
		$dry = !empty($opts['dry-run']);
		$res = $dry ? array() : sset_apply($plan);
		if ($json) {
			$jp = array();
			foreach ($plan as $g => $p)
				$jp[$g] = isset($p['skip']) ? array('skip' => $p['skip']) : array('changes' => array_map(function ($c) { return array('old' => $c[0], 'new' => $c[1]); }, $p['changes']), 'unknown' => $p['unknown']);
			$bad = 0;
			foreach ($res as $lines)
				foreach ($lines as $l)
					$bad += $l[0] === 'error';
			echo json_encode(array('ok' => $bad === 0, 'source' => $d['source'], 'dry_run' => $dry, 'plan' => $jp, 'results' => $res),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
			exit($bad ? 1 : 0);
		}
		$src = $d['source'];
		echo 'Settings of '.($src['hostname'] ?? '?').' (Reqad '.($src['reqad'] ?? '?').', '.($src['os'] ?? '').'), exported '.($d['created'] ?? '?')."\n";
		$here = sset_reqad_version();
		if (($src['reqad'] ?? '') !== '' && $here !== '' && version_compare($src['reqad'], $here, '!='))
			echo "  This server runs Reqad $here: settings only one of them knows are left out.\n";
		foreach ($d['notes'] ?? array() as $n)
			echo "  not in the file: $n\n";
		$total = 0;
		foreach ($plan as $g => $p) {
			echo "\n".$g.': ';
			if (isset($p['skip'])) {
				echo 'skipped - '.$p['skip']."\n";
				continue;
			}
			$n = count($p['changes']);
			$total += $n;
			echo $n ? "$n change(s)\n" : "nothing to change\n";
			foreach ($p['changes'] as $k => $c)
				printf("  %-34s %s -> %s\n", $k, sset_show($k, $c[0]), sset_show($k, $c[1], $c[0]));
			if ($p['unknown'])
				echo '  not known here, left out: '.implode(', ', $p['unknown'])."\n";
		}
		if ($dry) {
			echo "\n".($total ? "Dry run: nothing was changed. Run it again without --dry-run to apply the $total change(s)." : 'Nothing to change.')."\n";
			exit(0);
		}
		$bad = 0;
		echo "\n";
		foreach ($res as $g => $lines) {
			echo "$g:\n";
			foreach ($lines as $l) {
				echo '  '.($l[0] === 'ok' ? 'done ' : ($l[0] === 'warn' ? 'note ' : 'FAILED ')).$l[1]."\n";
				$bad += $l[0] === 'error';
			}
		}
		echo "\n".($total === 0 ? 'Nothing to change.' : ($bad ? "$bad part(s) failed, the rest was applied." : 'Settings applied.'))."\n";
		if ($total)
			echo "Run 'reqad settings diff ".$pos[0]."' to see hand edits of the mail configuration files.\n";
		exit($bad ? 1 : 0);
	}
	fwrite(STDERR, sset_usage()."\n");
	exit($sub === '' ? 2 : 2);
}

function sset_cli_diff(array $d, $only) {
	$here = sset_configs();
	$tmp = sys_get_temp_dir().'/reqad-settings-diff-'.bin2hex(random_bytes(6));
	mkdir($tmp, 0700);
	$any = false;
	foreach (array('exim' => 'exim.conf', 'dovecot' => 'dovecot local.conf', 'spamassassin' => 'spamassassin local.cf') as $w => $label) {
		if ($only !== '' && $only !== $w)
			continue;
		if (!isset($d['configs'][$w], $here[$w])) {
			echo "== $label: not on both servers\n";
			continue;
		}
		file_put_contents("$tmp/a", rtrim($d['configs'][$w])."\n");
		file_put_contents("$tmp/b", rtrim($here[$w])."\n");
		$out = (string)shell_exec('diff -u --label '.escapeshellarg('source '.$label).' --label '.escapeshellarg('this server '.$label)
			.' '.escapeshellarg("$tmp/a").' '.escapeshellarg("$tmp/b").' 2>&1');
		echo "== $label: ".($out === '' ? "the same\n" : "different\n".$out);
		$any = $any || $out !== '';
	}
	@unlink("$tmp/a");
	@unlink("$tmp/b");
	@rmdir($tmp);
	exit(0);
}

/* standalone: php server_settings.php <export|import|diff|groups> [args] */
if (!defined('SSET_LIB')) {
	$sset_args = array_slice($argv, 1);
	if ($sset_args && $sset_args[0] === '--')
		array_shift($sset_args);
	$sset_sub = $sset_args && $sset_args[0] !== '' && $sset_args[0][0] !== '-' ? array_shift($sset_args) : '';
	$sset_pos = array(); $sset_opts = array();
	foreach ($sset_args as $a) {
		if (substr($a, 0, 2) === '--') {
			$kv = explode('=', substr($a, 2), 2);
			$sset_opts[$kv[0]] = isset($kv[1]) ? $kv[1] : true;
		} else
			$sset_pos[] = $a;
	}
	sset_cli($sset_sub, $sset_pos, $sset_opts);
}
