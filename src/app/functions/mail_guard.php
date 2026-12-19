<?php
/*
 * Stolen-password guard: a mailbox whose password someone else has.
 *
 * Exim (rules from scripts/update/setup_mail_limits.sh, acl_check_rcpt)
 * freezes a submission and logs "REQAD HOLD ips|newip: <address> ..." when a
 * mailbox (its LOGIN, never the envelope sender)
 *   - sends from more networks than REQAD_MAX_IPS in REQAD_IPS_PERIOD, or
 *   - sends to more than REQAD_NEWIP_MAX recipients in REQAD_NEWIP_PERIOD
 *     from a network it never used before.
 * A network = the /24 of an IPv4 address, the /64 of an IPv6 one, written as
 * exim's ${mask} writes it without the "/len" (mail_guard_net()).
 *
 * `reqad email guard` (cron every minute, root; mail_guard_collect()) reads
 * the exim and Dovecot logs from where it stopped:
 *   - submissions and IMAP/POP3 logins: the networks each mailbox uses, in
 *     its own SQLite /var/lib/reqad/stats/mailguard.db (root:reqad 0640);
 *     those first seen more than a day ago are "known" and written to
 *     /etc/exim/reqad_known_nets for the newip rule;
 *   - "REQAD HOLD" lines: the mailbox goes on hold (/etc/exim/reqad_send_hold,
 *     "address: <epoch> <kind> <reason>"), which exim refuses (550) from then
 *     on; the networks of the incident are forgotten (never become known), the
 *     admins get an email at once and the health check `mail_hold` (critical,
 *     mail_hold:<account>:<address>) runs, so the account hears about it too.
 * The hold ends when the mailbox gets a new password (email_edit(), any
 * panel) or the admin releases it (mail_hold_release(): 2087 Email Accounts
 * > Edit or Email > Exim > Sending limits, `reqad email release`). Its frozen
 * messages are kept, delivered or deleted (the admin's choice); after a
 * release by a new password they wait for the admin, listed by the setting
 * mail-hold-released and the health check (warning).
 *
 * Root-only files are written through scripts/mail/hold-helper.sh.
 */

define('MAIL_HOLD_FILE', '/etc/exim/reqad_send_hold');
define('MAIL_KNOWN_FILE', '/etc/exim/reqad_known_nets');
if (!defined('MAIL_GUARD_DB'))
	define('MAIL_GUARD_DB', '/var/lib/reqad/stats/mailguard.db');
if (!defined('MAIL_GUARD_HELPER'))
	define('MAIL_GUARD_HELPER', (defined('_PATH') ? _PATH : '/usr/local/reqad').'/scripts/mail/hold-helper.sh');

const MAIL_GUARD_MATURE   = 86400;        // a network is "known" a day after its first use
const MAIL_GUARD_KEEP     = 90 * 86400;   // networks not used for 90 days are forgotten
const MAIL_GUARD_MAX_NETS = 100;          // known networks per mailbox (the latest used)
const MAIL_GUARD_BOOT_DAYS = 35;          // first run: the rotated logs of this many days
const MAIL_GUARD_READ_MAX = 200000000;    // bytes of log read in one run at most

/* Run a hold-helper verb as root. $stdin: text for the verb's stdin. */
function mail_guard_helper(array $args, &$rc = null, $stdin = null) {
	$cmd = 'sudo -n '.escapeshellarg(MAIL_GUARD_HELPER);
	foreach ($args as $a)
		$cmd .= ' '.escapeshellarg((string)$a);
	$p = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($p)) {
		$rc = 1;
		return '';
	}
	if ($stdin !== null)
		fwrite($pipes[0], (string)$stdin);
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$rc = proc_close($p);
	return $rc === 0 ? (string)$out : trim((string)$err);
}

/* ---- the settings (macros of the send-limits block in exim.conf) ---------- */

/* array(max_ips, ips_period, newip_max, newip_period, nohold, installed).
   installed = the exim rules read these (setup_mail_limits.sh ran since the
   guard was added). */
function mail_guard_settings() {
	static $s = null;
	if ($s !== null)
		return $s;
	$conf = function_exists('mail_config_read') ? (string)mail_config_read('exim')
	      : (string)shell_exec('sudo -n cat /etc/exim/exim.conf 2>/dev/null');
	$m = function ($name, $def) use ($conf) {
		return preg_match('/^'.preg_quote($name, '/').'[ \t]*=[ \t]*(\S*)[ \t]*$/m', $conf, $x) ? $x[1] : $def;
	};
	$s = array(
		'max_ips'      => (int)$m('REQAD_MAX_IPS', '4'),
		'ips_period'   => $m('REQAD_IPS_PERIOD', '1h'),
		'newip_max'    => (int)$m('REQAD_NEWIP_MAX', '30'),
		'newip_period' => $m('REQAD_NEWIP_PERIOD', '15m'),
		'installed'    => strpos($conf, 'REQAD HOLD ips:') !== false,
	);
	return $s;
}

/* exim's period ("15m", "1h", "1d") in seconds, and in words */
function mail_guard_period_seconds($p) {
	if (!preg_match('/^(\d+)([smhd])$/', (string)$p, $m))
		return 3600;
	return (int)$m[1] * array('s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400)[$m[2]];
}

function mail_guard_period_words($p) {
	if (!preg_match('/^(\d+)([smhd])$/', (string)$p, $m))
		return (string)$p;
	$w = array('s' => 'second', 'm' => 'minute', 'h' => 'hour', 'd' => 'day')[$m[2]];
	return $m[1].' '.$w.((int)$m[1] === 1 ? '' : 's');
}

/* ---- holds ------------------------------------------------------------------ */

/* address => array('since' => epoch, 'kind' => ips|newip|admin, 'reason' => text) */
function mail_holds($fresh = false) {
	static $map = null;
	if ($map !== null && !$fresh)
		return $map;
	$map = array();
	foreach (explode("\n", mail_guard_helper(array('holds'), $rc)) as $l) {
		if ($rc !== 0 || !preg_match('/^([^\s:@]+@[^\s:]+):\s*(\d+)\s+([a-z]+)\s*(.*)$/', trim($l), $m))
			continue;
		$map[strtolower($m[1])] = array('since' => (int)$m[2], 'kind' => $m[3], 'reason' => trim($m[4]));
	}
	return $map;
}

function mail_hold_get($email) {
	$h = mail_holds();
	return $h[strtolower(trim((string)$email))] ?? null;
}

/* Put $email on hold ($kind: ips | newip | admin). '' or the error. */
function mail_hold_set($email, $kind, $reason, $since = 0) {
	$email = strtolower(trim((string)$email));
	if (!preg_match('/^[a-z0-9._%+=-]{1,64}@[a-z0-9.-]+$/', $email))
		return 'Not an email address.';
	$out = mail_guard_helper(array('hold', $email, (string)($since ?: time()), $kind,
	                               preg_replace('/[^\x20-\x7e]/', ' ', (string)$reason)), $rc);
	mail_holds(true);
	if ($rc !== 0)
		return 'Could not write '.MAIL_HOLD_FILE.($out !== '' ? ': '.$out : '.');
	route_log("mail hold: $email ($kind) $reason");
	plugin_hook('mailbox.held', array('email' => $email, 'kind' => $kind, 'reason' => (string)$reason));
	return '';
}

/* Ids of the frozen messages $email sent (its login, not the sender). */
function mail_hold_frozen($email) {
	$email = strtolower(trim((string)$email));
	if (!preg_match('/^[a-z0-9._%+=-]{1,64}@[a-z0-9.-]+$/', $email))
		return array();
	$out = mail_guard_helper(array('frozen', $email), $rc);
	return $rc === 0 ? array_values(array_filter(array_map('trim', explode("\n", $out)), 'strlen')) : array();
}

/* Deliver or delete the frozen messages of $email; how many, or the error. */
function mail_hold_frozen_do($email, $what) {
	if (!in_array($what, array('deliver', 'delete'), true))
		return 'Choose deliver or delete.';
	$out = mail_guard_helper(array('frozen-'.$what, strtolower(trim((string)$email))), $rc);
	if (function_exists('mq_cache_clear'))
		mq_cache_clear();
	mail_hold_released_forget($email);
	return $rc === 0 ? (int)trim($out) : ($out !== '' ? $out : 'The mail queue could not be changed.');
}

/*
 * End the hold of $email. $frozen: keep | deliver | delete (its frozen
 * messages); $by: who ('admin', 'password', ...). Kept frozen messages are
 * remembered (setting mail-hold-released) so the admin still sees them.
 */
function mail_hold_release($email, $frozen = 'keep', $by = '') {
	global $db;
	$email = strtolower(trim((string)$email));
	$hold  = mail_hold_get($email);
	if (!$hold)
		return result_error("Sending from $email is not on hold.");
	if (!in_array($frozen, array('keep', 'deliver', 'delete'), true))
		return result_error('Frozen messages: choose keep, deliver or delete.');
	$out = mail_guard_helper(array('release', $email), $rc);
	mail_holds(true);
	if ($rc !== 0 || mail_hold_get($email))
		return result_error('Could not write '.MAIL_HOLD_FILE.($out !== '' ? ': '.$out : '.'));
	route_log("mail hold released: $email".($by !== '' ? " ($by)" : '').", frozen messages: $frozen");
	$msg = "Sending from $email is allowed again.";
	$warn = array();
	if ($frozen === 'keep') {
		$n = count(mail_hold_frozen($email));
		if ($n) {
			mail_hold_released_note($email, $n, $by);
			$msg .= " Its $n frozen message".($n === 1 ? ' waits' : 's wait').' in the mail queue.';
		}
	} else {
		$r = mail_hold_frozen_do($email, $frozen);
		if (is_int($r))
			$msg .= ' '.$r.' frozen message'.($r === 1 ? '' : 's').($frozen === 'delete' ? ' deleted.' : ' sent on.');
		else
			$warn[] = 'Frozen messages: '.$r;
	}
	list(, $domain) = email_split($email);
	$acct = function_exists('email_domain_owner') ? email_domain_owner($domain) : '';
	if ($db instanceof SQLite3 && function_exists('health_item_refresh'))
		health_item_refresh($db, 'mail_hold:'.$acct.':'.$email);
	plugin_hook('mailbox.hold_released', array('email' => $email, 'by' => $by, 'frozen' => $frozen));
	return result_ok($msg, array('email' => $email, 'frozen' => $frozen), $warn);
}

/* Released holds whose frozen messages are still in the queue:
   address => array(at, n, by). Dropped once they are gone or after 8 days
   (exim's timeout_frozen_after is 7). */
function mail_hold_released() {
	$all = json_decode((string)setting_get('mail-hold-released', ''), true);
	if (!is_array($all))
		return array();
	return array_filter($all, function ($r) { return is_array($r) && (int)($r['at'] ?? 0) > time() - 8 * 86400; });
}

function mail_hold_released_note($email, $n, $by) {
	$all = mail_hold_released();
	$all[strtolower($email)] = array('at' => time(), 'n' => (int)$n, 'by' => (string)$by);
	setting_put('mail-hold-released', json_encode($all));
}

function mail_hold_released_forget($email) {
	$all = mail_hold_released();
	if (!isset($all[strtolower($email)]))
		return;
	unset($all[strtolower($email)]);
	setting_put('mail-hold-released', $all ? json_encode($all) : '');
}

/* ---- networks ---------------------------------------------------------------- */

/* The network of an address as exim's rules write it: 1.2.3.0 for IPv4,
   2a02.2f0c.0000.0001.0000.0000.0000.0000 for IPv6 (its /64). '' if none. */
function mail_guard_net($ip) {
	if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
		return preg_replace('/\.\d+$/', '.0', $ip);
	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))
		return '';
	$hex = bin2hex((string)inet_pton($ip));
	$g = str_split(substr($hex, 0, 16).'0000000000000000', 4);
	return implode('.', $g);
}

/* "1.2.3.4 (Kenya)" */
function mail_guard_ip_label($ip) {
	$cc = function_exists('stats_geo_country') ? stats_geo_country($ip) : '';
	if ($cc === '')
		return $ip;
	return $ip.' ('.(function_exists('stats_country_name') ? stats_country_name($cc) : $cc).')';
}

/* The guard's own database (root writes, the panel reads). */
function mail_guard_db() {
	static $g = null, $tried = false;
	if ($tried)
		return $g;
	$tried = true;
	$root = function_exists('posix_geteuid') && posix_geteuid() === 0;
	if (!$root) {
		if (!is_readable(MAIL_GUARD_DB))
			return null;
		try {
			$g = new SQLite3(MAIL_GUARD_DB, SQLITE3_OPEN_READONLY);
			$g->busyTimeout(5000);
		} catch (Exception $e) { $g = null; }
		return $g;
	}
	$dir = dirname(MAIL_GUARD_DB);
	if (!is_dir($dir)) {
		@mkdir($dir, 0750, true);
		@chgrp($dir, 'reqad');
	}
	$new = !is_file(MAIL_GUARD_DB);
	try {
		$g = new SQLite3(MAIL_GUARD_DB);
	} catch (Exception $e) { return $g = null; }
	$g->busyTimeout(15000);
	$g->exec('CREATE TABLE IF NOT EXISTS guard_state (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
	$g->exec('CREATE TABLE IF NOT EXISTS guard_nets (email TEXT NOT NULL, net TEXT NOT NULL, first_seen INTEGER NOT NULL,
	          last_seen INTEGER NOT NULL, last_ip TEXT NOT NULL DEFAULT \'\', n INTEGER NOT NULL DEFAULT 1, PRIMARY KEY (email, net))');
	$g->exec('CREATE INDEX IF NOT EXISTS guard_nets_seen ON guard_nets (last_seen)');
	$g->exec('CREATE TABLE IF NOT EXISTS guard_events (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, at INTEGER NOT NULL,
	          kind TEXT NOT NULL, reason TEXT NOT NULL)');
	if ($new) {
		@chmod(MAIL_GUARD_DB, 0640);
		@chgrp(MAIL_GUARD_DB, 'reqad');
	}
	return $g;
}

function mail_guard_state_get($g, $k, $def = '') {
	$st = $g->prepare('SELECT v FROM guard_state WHERE k = :k');
	$st->bindValue(':k', $k, SQLITE3_TEXT);
	$r = $st->execute();
	$row = $r ? $r->fetchArray(SQLITE3_NUM) : false;
	return $row ? (string)$row[0] : $def;
}

function mail_guard_state_put($g, $k, $v) {
	$st = $g->prepare('INSERT INTO guard_state (k, v) VALUES (:k, :v) ON CONFLICT(k) DO UPDATE SET v = :v');
	$st->bindValue(':k', $k, SQLITE3_TEXT);
	$st->bindValue(':v', (string)$v, SQLITE3_TEXT);
	$st->execute();
}

/* The networks $email used: rows net, first_seen, last_seen, last_ip, n,
   known (first used more than a day ago), latest first. */
function mail_guard_nets($email) {
	$g = mail_guard_db();
	if (!$g)
		return array();
	$st = $g->prepare('SELECT net, first_seen, last_seen, last_ip, n FROM guard_nets WHERE email = :e ORDER BY last_seen DESC LIMIT 500');
	$st->bindValue(':e', strtolower((string)$email), SQLITE3_TEXT);
	$r = $st->execute();
	$rows = array();
	while ($r && ($row = $r->fetchArray(SQLITE3_ASSOC))) {
		$row['known'] = (int)$row['first_seen'] <= time() - MAIL_GUARD_MATURE;
		$rows[] = $row;
	}
	return $rows;
}

/* ---- reading the logs -------------------------------------------------------- */

/* exim's main log ("/var/log/exim/main.log" here; log_file_path decides) */
function mail_guard_exim_log() {
	$p = trim((string)shell_exec('/usr/sbin/exim -bP -n log_file_path 2>/dev/null'));
	$p = trim(explode(':', $p)[0]);
	if ($p === '' || $p === 'syslog')
		return is_file('/var/log/exim/main.log') ? '/var/log/exim/main.log' : '';
	return str_replace('%s', 'main', $p);
}

/*
 * Feed $fn every line $path got since the last run (state key $key =
 * "inode offset"). A rotated log is finished from the copy with the old inode.
 * No state yet: the rotated copies of the last MAIL_GUARD_BOOT_DAYS days
 * first, oldest first (.gz too), then the whole live file.
 */
function mail_guard_read($g, $key, $path, callable $fn, &$budget) {
	if ($path === '' || !is_file($path))
		return;
	$st = @stat($path);
	if (!$st)
		return;
	$state = mail_guard_state_get($g, $key, '');
	$feed = function ($file, $offset) use ($fn, &$budget) {
		$gz = substr($file, -3) === '.gz';
		$h = $gz ? @gzopen($file, 'rb') : @fopen($file, 'rb');
		if (!$h)
			return $offset;
		if ($offset > 0 && !$gz)
			fseek($h, $offset);
		$pos = $offset;
		while ($budget > 0 && ($line = $gz ? gzgets($h, 65536) : fgets($h, 65536)) !== false) {
			if (substr($line, -1) !== "\n" && !$gz)
				break;                          // half a line: next run
			$pos += strlen($line);
			$budget -= strlen($line);
			$fn(rtrim($line, "\r\n"));
		}
		$gz ? gzclose($h) : fclose($h);
		return $pos;
	};
	$rotated = glob($path.'-*') ?: array();
	usort($rotated, function ($a, $b) { return filemtime($a) <=> filemtime($b); });
	if ($state === '') {
		foreach ($rotated as $f)
			if (filemtime($f) >= time() - MAIL_GUARD_BOOT_DAYS * 86400)
				$feed($f, 0);
		$pos = $feed($path, 0);
	} else {
		list($ino, $off) = array_map('intval', explode(' ', $state.' 0'));
		if ($ino === (int)$st['ino']) {
			$pos = $feed($path, $off > $st['size'] ? 0 : $off);
		} else {
			foreach ($rotated as $f) {
				$s = @stat($f);
				if ($s && (int)$s['ino'] === $ino && substr($f, -3) !== '.gz')
					$feed($f, $off);
			}
			$pos = $feed($path, 0);
		}
	}
	mail_guard_state_put($g, $key, $st['ino'].' '.$pos);
}

/* epoch of a log line's time: "2026-11-17 16:54:50", "2026-11-17T16:54:50+02:00"
   or syslog's "Nov 17 16:54:50" (no year: this year, unless that is ahead) */
function mail_guard_line_time($s) {
	$t = strtotime($s);
	if ($t === false)
		return time();
	if (!preg_match('/^\d{4}/', $s) && $t > time() + 86400)
		$t = strtotime('-1 year', $t);
	return $t;
}

/*
 * The minute job (root): learn the networks, turn "REQAD HOLD" lines into
 * holds, write the known networks for exim. Returns a result with
 * lines / networks / holds. $o (tests): exim_log, dovecot_log (paths),
 * mailboxes (the addresses that exist), notify (false: no mail, no health run).
 */
function mail_guard_collect(array $o = array()) {
	global $db;
	$lock = @fopen('/run/reqad-mailguard.lock', 'c');
	if (!$lock || !flock($lock, LOCK_EX | LOCK_NB))
		return result_error('Another run is still busy.', array('busy' => true));
	$g = mail_guard_db();
	if (!$g)
		return result_error('Could not open '.MAIL_GUARD_DB.'.');
	$now   = time();
	$own   = array_flip(function_exists('wp_sec_server_ips') ? wp_sec_server_ips() : array('127.0.0.1', '::1'));
	$holds = mail_holds(true);
	$seen  = array();     // email|net => array(email, net, first, last, ip, n)
	$trips = array();     // email => array(at, kind, ip)
	$lines = 0;
	$see = function ($email, $ip, $at) use (&$seen, $own, $holds) {
		$email = strtolower($email);
		if (isset($own[$ip]) || strpos($ip, '127.') === 0 || isset($holds[$email]))
			return;
		if (!preg_match('/^[a-z0-9._%+=-]{1,64}@[a-z0-9.-]+$/', $email) || ($net = mail_guard_net($ip)) === '')
			return;
		$k = $email.'|'.$net;
		if (!isset($seen[$k]))
			$seen[$k] = array($email, $net, $at, $at, $ip, 0);
		$seen[$k][2] = min($seen[$k][2], $at);
		if ($at >= $seen[$k][3]) {
			$seen[$k][3] = $at;
			$seen[$k][4] = $ip;
		}
		$seen[$k][5]++;
	};
	$budget = MAIL_GUARD_READ_MAX;
	mail_guard_read($g, 'exim', $o['exim_log'] ?? mail_guard_exim_log(), function ($l) use ($see, &$trips, &$lines) {
		$lines++;
		if (strpos($l, 'REQAD HOLD ') !== false) {
			/* 2026-11-17 16:55:12 H=(helo) [1.2.3.4]:5678 ... Warning: REQAD HOLD ips: a@b.ro sent ... */
			if (preg_match('/^(\S+ \S+) .*?\[([0-9a-fA-F.:]+)\].* REQAD HOLD (ips|newip): (\S+@\S+) /', $l, $m))
				$trips[strtolower($m[4])] = array('at' => mail_guard_line_time($m[1]), 'kind' => $m[3], 'ip' => $m[2]);
			return;
		}
		if (strpos($l, ' <= ') === false || strpos($l, ' A=') === false)
			return;
		if (preg_match('/^(\S+ \S+) .* <= .*?\[([0-9a-fA-F.:]+)\](?::\d+)? .*\bP=e?smtps?a\b.* A=[A-Za-z0-9_]+:(\S+@\S+?)(?: |$)/', $l, $m))
			$see($m[3], $m[2], mail_guard_line_time($m[1]));
	}, $budget);
	mail_guard_read($g, 'dovecot', $o['dovecot_log'] ?? (is_file('/var/log/maillog') ? '/var/log/maillog' : ''), function ($l) use ($see, &$lines) {
		$lines++;
		if (strpos($l, '-login: ') === false || (strpos($l, 'Logged in') === false && strpos($l, 'Login: ') === false))
			return;
		if (preg_match('/^(\S+ +\d+ [\d:]{8}|\d{4}-\d\d-\d\dT[\d:]{8}\S*) .*?(?:imap|pop3|submission)-login: (?:Logged in|Login): user=<([^>]+)>.*?\brip=([0-9a-fA-F.:]+)/', $l, $m))
			$see($m[2], $m[3], mail_guard_line_time($m[1]));
	}, $budget);

	/* networks */
	if ($seen) {
		$g->exec('BEGIN');
		$st = $g->prepare('INSERT INTO guard_nets (email, net, first_seen, last_seen, last_ip, n) VALUES (:e, :net, :f, :l, :ip, :n)
		                   ON CONFLICT(email, net) DO UPDATE SET first_seen = min(first_seen, :f),
		                   last_ip = CASE WHEN :l >= last_seen THEN :ip ELSE last_ip END, last_seen = max(last_seen, :l), n = n + :n');
		foreach ($seen as $s) {
			$st->bindValue(':e', $s[0], SQLITE3_TEXT);
			$st->bindValue(':net', $s[1], SQLITE3_TEXT);
			$st->bindValue(':f', $s[2], SQLITE3_INTEGER);
			$st->bindValue(':l', $s[3], SQLITE3_INTEGER);
			$st->bindValue(':ip', $s[4], SQLITE3_TEXT);
			$st->bindValue(':n', $s[5], SQLITE3_INTEGER);
			$st->execute();
			$st->reset();
		}
		$g->exec('COMMIT');
	}
	$g->exec('DELETE FROM guard_nets WHERE last_seen < '.($now - MAIL_GUARD_KEEP));
	$g->exec('DELETE FROM guard_events WHERE at < '.($now - 180 * 86400));

	/* holds: only for trips of the last hour (a first run reads old logs) */
	$made = array();
	$cfg = mail_guard_settings();
	$mailboxes = array_flip($o['mailboxes'] ?? mailbox_list(true));
	foreach ($trips as $email => $t) {
		if (isset($holds[$email]) || $t['at'] < $now - 3600 || !isset($mailboxes[$email]))
			continue;
		if ($t['kind'] === 'ips') {
			$from = $t['at'] - mail_guard_period_seconds($cfg['ips_period']);
			$st = $g->prepare('SELECT last_ip FROM guard_nets WHERE email = :e AND last_seen >= :f ORDER BY last_seen');
			$st->bindValue(':e', $email, SQLITE3_TEXT);
			$st->bindValue(':f', $from - 60, SQLITE3_INTEGER);
			$r = $st->execute();
			$ips = array();
			while ($r && ($row = $r->fetchArray(SQLITE3_NUM)))
				$ips[] = $row[0];
			if (!in_array($t['ip'], $ips, true))
				$ips[] = $t['ip'];
			$shown = array_map('mail_guard_ip_label', array_slice($ips, -10));
			$reason = 'sent from '.count($ips).' different networks in '.mail_guard_period_words($cfg['ips_period'])
			         .' (the limit is '.$cfg['max_ips'].'): '.implode(', ', $shown).(count($ips) > 10 ? ', ...' : '');
		} else {
			$reason = 'sent to more than '.$cfg['newip_max'].' recipients in '.mail_guard_period_words($cfg['newip_period'])
			         .' from '.mail_guard_ip_label($t['ip']).', a network it never used before';
		}
		if (mail_hold_set($email, $t['kind'], $reason, $t['at']) !== '')
			continue;
		/* the incident's networks never become "known" */
		$st = $g->prepare('DELETE FROM guard_nets WHERE email = :e AND first_seen >= :f');
		$st->bindValue(':e', $email, SQLITE3_TEXT);
		$st->bindValue(':f', $t['at'] - MAIL_GUARD_MATURE, SQLITE3_INTEGER);
		$st->execute();
		$st = $g->prepare('INSERT INTO guard_events (email, at, kind, reason) VALUES (:e, :a, :k, :r)');
		$st->bindValue(':e', $email, SQLITE3_TEXT);
		$st->bindValue(':a', $t['at'], SQLITE3_INTEGER);
		$st->bindValue(':k', $t['kind'], SQLITE3_TEXT);
		$st->bindValue(':r', $reason, SQLITE3_TEXT);
		$st->execute();
		$made[$email] = array('since' => $t['at'], 'kind' => $t['kind'], 'reason' => $reason);
	}

	/* the known networks, for exim's newip rule */
	$text = '';
	$r = $g->query('SELECT email, net FROM guard_nets WHERE first_seen <= '.($now - MAIL_GUARD_MATURE).' ORDER BY email, last_seen DESC');
	$cur = ''; $nets = array();
	$flush = function () use (&$text, &$cur, &$nets, $mailboxes) {
		if ($cur !== '' && $nets && isset($mailboxes[$cur]))
			$text .= $cur.': '.implode(',', array_slice($nets, 0, MAIL_GUARD_MAX_NETS))."\n";
	};
	while ($r && ($row = $r->fetchArray(SQLITE3_NUM))) {
		if ($row[0] !== $cur) {
			$flush();
			$cur = $row[0];
			$nets = array();
		}
		$nets[] = $row[1];
	}
	$flush();
	$known = trim(mail_guard_helper(array('known'), $rc, $text));
	mail_guard_state_put($g, 'last-run', (string)$now);

	/* tell: the admins now, the account through the health check */
	$notify = $o['notify'] ?? true;
	foreach ($made as $email => $h)
		if ($notify)
			mail_guard_notify_admins($email, $h);
	if ($made && $notify && $db instanceof SQLite3 && function_exists('health_run'))
		health_run($db, array('mail_hold'));

	flock($lock, LOCK_UN);
	return result_ok(count($made) ? 'Put on hold: '.implode(', ', array_keys($made)).'.' : '',
		array('lines' => $lines, 'networks' => count($seen), 'holds' => array_keys($made),
		      'known_file' => $rc === 0 ? $known : 'error: '.$known));
}

/* ---- telling the admins -------------------------------------------------------- */

/*
 * Mail every admin with a confirmed address (the one login codes go to)
 * through the sending method - it is another server, so it arrives even when
 * this one's mail is the trouble. No sending method or no address: root
 * (forwarded when Settings > System mail forwards it).
 */
function mail_guard_notify_admins($email, array $h) {
	$host = php_uname('n');
	list(, $domain) = email_split($email);
	$acct = function_exists('email_domain_owner') ? email_domain_owner($domain) : '';
	$frozen = count(mail_hold_frozen($email));
	$facts = array('Mailbox' => $email, 'Account' => $acct !== '' ? $acct : '-', 'Server' => $host,
	               'When' => date('Y-m-d H:i:s T', (int)$h['since']), 'Why' => 'It '.$h['reason'].'.',
	               'Frozen messages' => (string)$frozen);
	$subject = "Sending from $email is held on $host: its password may be stolen";
	$what = 'Someone else probably knows the password of this mailbox and uses it to send spam. Its messages since then are frozen in the mail queue, and the server now refuses mail sent with this login. Reading mail still works.';
	$todo = 'Give the mailbox a new password (Email Accounts > Edit, or the account panel), which allows sending again. Then delete or deliver its frozen messages: Email > Exim > Sending limits, or "reqad email release '.$email.' --frozen=delete".';
	$to = array();
	if (function_exists('auth_admins') && function_exists('auth_ready') && auth_ready())
		foreach (auth_admins() as $a)
			if (($a['status'] ?? 'active') === 'active' && filter_var($a['email'] ?? '', FILTER_VALIDATE_EMAIL))
				$to[strtolower($a['email'])] = $a['username'];
	$sent = 0;
	if ($to && function_exists('smtp_configured') && smtp_configured() && function_exists('send_mail')) {
		$html = mail_html_layout('Sending from a mailbox is held',
			'<p style="margin:0;font-size:15px;color:#232e3c;">'.htmlspecialchars($what).'</p>'
			.mail_html_facts($facts)
			.'<p style="margin:0;font-size:13px;color:#656d77;">'.htmlspecialchars($todo).'</p>');
		$text = "$what\n\n";
		foreach ($facts as $k => $v)
			$text .= str_pad($k.':', 17).$v."\n";
		$text .= "\n$todo\n";
		foreach ($to as $addr => $name) {
			$err = send_mail($addr, $subject, $html, $text, $name);
			if ($err === '')
				$sent++;
			else
				route_log("mail hold: could not mail $addr: $err");
		}
	}
	if ($sent)
		return $sent;
	/* root, through the local exim (root may always send) */
	$body = "Subject: $subject\nFrom: Reqad <root@$host>\nTo: root\n\n$what\n\n";
	foreach ($facts as $k => $v)
		$body .= str_pad($k.':', 17).$v."\n";
	$body .= "\n$todo\n";
	$p = @popen('/usr/sbin/sendmail -t -i', 'w');
	if ($p) {
		fwrite($p, $body);
		pclose($p);
	}
	return 0;
}

/* ---- health ---------------------------------------------------------------------- */

/* A critical item per held mailbox (its account sees it on 2083 Home and is
   mailed, kind 'security'); a warning for frozen messages left after a hold
   ended with a new password; a warning when the minute job stopped. */
function health_check_mail_hold() {
	global $ini;
	if (!feature_enabled($ini, 'email'))      // no mail server here: nothing to guard
		return array();
	$items = array();
	foreach (mail_holds(true) as $email => $h) {
		list(, $domain) = email_split($email);
		$acct = email_domain_owner($domain);
		$why = $h['kind'] === 'admin' ? ($h['reason'] !== '' ? $h['reason'] : 'held by the server\'s admin')
		                               : 'It '.$h['reason'].'.';
		$items[] = health_item('mail_hold', $acct, $email, 'critical',
			"Sending from $email is held: its password may be stolen",
			'Since '.date('Y-m-d H:i', $h['since']).'. '.$why.' Mail sent with this login is refused until the mailbox gets a new password.',
			'/email-accounts/', 'Email Accounts');
	}
	foreach (mail_hold_released() as $email => $r) {
		$n = count(mail_hold_frozen($email));
		if (!$n) {
			mail_hold_released_forget($email);
			continue;
		}
		$items[] = health_item('mail_hold', '', 'frozen-'.$email, 'warning',
			"$n frozen message".($n === 1 ? '' : 's')." of $email wait".($n === 1 ? 's' : '').' for you',
			'Sending from '.$email.' is allowed again since '.date('Y-m-d H:i', (int)$r['at']).($r['by'] === 'password' ? ' (it got a new password)' : '')
			.'. The messages frozen during the hold are probably spam: delete them, or deliver them if they are real. After a week exim gives up on frozen messages and bounces them to their senders (forged ones, for spam).',
			'/email-config/exim/?tab=limits', 'Sending limits');
	}
	$cfg = mail_guard_settings();
	if ($cfg['installed'] && ($cfg['max_ips'] > 0 || $cfg['newip_max'] > 0)) {
		$g = mail_guard_db();
		$last = $g ? (int)mail_guard_state_get($g, 'last-run', '0') : 0;
		if ($last < time() - 15 * 60)
			$items[] = health_item('mail_hold', '', 'collector', 'warning', 'The stolen-password guard for mailboxes is not running',
				($last ? 'Its last run was '.date('Y-m-d H:i', $last).'.' : 'It never ran.')
				.' Exim still freezes the suspicious messages, but no mailbox is put on hold and no one is told. Check the cron line "reqad email guard" in /etc/cron.d/reqad.',
				'/email-config/exim/?tab=limits', 'Sending limits');
	}
	return $items;
}
