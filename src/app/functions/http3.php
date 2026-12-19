<?php
/*
 * HTTP/3 (QUIC) for the sites. Off by default: the setting `http3` (Settings >
 * HTTP/3, `reqad http3 on|off|status|sync`).
 *
 * Offered only where it is safe (http3_support()): nginx is the front server
 * (web_front()), built with the HTTP/3 module, running with OpenSSL 3.5 or newer
 * (nginx's own QUIC support - EL9; EL8's OpenSSL 1.1.1 would need nginx's
 * compatibility layer, so it is not offered there), and Reqad's nginx package
 * 1.30.7-2 or newer: its ModSecurity connector passes the HTTP/3 host
 * (":authority") as the Host header. Before that ModSecurity saw no Host on
 * HTTP/3 and CRS rule 920280 refused every request.
 *
 * On:
 *   - every server in the front's config folder with a "listen <addr>:443 ...
 *     ssl" line gets "listen <addr>:443 quic; # reqad-http3" right after it
 *     (http3_vhost_edit()). The lines carry no socket options: those may be
 *     set only once per address, and HTTP3_FILE sets them;
 *   - the generated HTTP3_FILE (00-: read first): a server with "listen 443
 *     quic reuseport default_server" (+ [::]:443 when a site listens on IPv6)
 *     and ssl_reject_handshake, so a name no site serves gets no answer over
 *     QUIC; a site on an address of its own is served through that wildcard
 *     socket, as with TCP. Plus the Alt-Svc header for every https answer on
 *     port 443, with more_set_headers at http level: headers-more merges it
 *     into locations that have their own headers (add_header would be dropped
 *     there). Its load_module line is added to nginx.conf when missing, and
 *     never taken out;
 *   - UDP 443 open in csf (the default csf.conf already has it).
 * Off: the lines and the file go.
 *
 * A vhost written again loses the lines: http3_on_event() (core_hooks()) and
 * the health check `http3` (every 30 minutes, as root) put them back;
 * vhost_listen_edit() never copies them and calls http3_vhost_edit() itself,
 * and webmail_names_sync() writes its https servers with them. A quic line
 * written by hand (no # reqad-http3) is left alone, and none is added next to
 * it. 0-RTT (ssl_early_data) stays off: early data can be replayed, and a
 * replayed POST would run twice in the sites' PHP.
 */

define('HTTP3_FILE', '00-reqad-http3.conf');
define('HTTP3_TAG', '# reqad-http3');
define('HTTP3_MIN_PACKAGE', '1.30.7-2');   // first nginx with the ModSecurity Host patch
define('HTTP3_MIN_OPENSSL', '3.5.0');
define('HTTP3_HEADERS_MORE', 'ngx_http_headers_more_filter_module.so');

/* Can this server do HTTP/3: array(ok, why, nginx (package version), openssl). */
function http3_support() {
	static $cache = null;
	if ($cache !== null)
		return $cache;
	$r = array('ok' => false, 'why' => '', 'nginx' => '', 'openssl' => '');
	if (web_front() !== 'nginx') {
		$r['why'] = 'The sites are served by Apache. HTTP/3 needs nginx in front.';
		return $cache = $r;
	}
	$v = (string)shell_exec('/usr/sbin/nginx -V 2>&1');
	if (preg_match('/running with OpenSSL ([0-9][0-9.]*)/', $v, $m) || preg_match('/built with OpenSSL ([0-9][0-9.]*)/', $v, $m))
		$r['openssl'] = rtrim($m[1], '.');
	$pkg = trim((string)shell_exec("rpm -q --qf '%{VERSION}-%{RELEASE}' nginx 2>/dev/null"));
	$r['nginx'] = preg_match('/^[0-9][0-9.]*-[0-9]/', $pkg) ? $pkg : '';
	if (strpos($v, '--with-http_v3_module') === false)
		$r['why'] = 'nginx was built without the HTTP/3 module.';
	elseif ($r['openssl'] === '' || version_compare($r['openssl'], HTTP3_MIN_OPENSSL, '<'))
		$r['why'] = 'HTTP/3 needs OpenSSL '.preg_replace('/\.0$/', '', HTTP3_MIN_OPENSSL).' or newer (Rocky Linux / AlmaLinux 9); nginx here runs with OpenSSL '.($r['openssl'] !== '' ? $r['openssl'] : 'of an unknown version').'.';
	elseif ($r['nginx'] === '' || !http3_package_ok($r['nginx']))
		$r['why'] = 'HTTP/3 needs Reqad\'s nginx package '.HTTP3_MIN_PACKAGE.' or newer (this server has '.($r['nginx'] !== '' ? $r['nginx'] : 'nginx from elsewhere').'): older ones make ModSecurity refuse HTTP/3 requests. Run: dnf update nginx';
	else
		$r['ok'] = true;
	return $cache = $r;
}

/* "1.30.7-2.el9" at least HTTP3_MIN_PACKAGE (version, then the release's number). */
function http3_package_ok($pkg) {
	list($ver, $rel) = array_pad(explode('-', $pkg, 2), 2, '0');
	list($min_ver, $min_rel) = explode('-', HTTP3_MIN_PACKAGE, 2);
	$c = version_compare($ver, $min_ver);
	return $c > 0 || ($c === 0 && (int)$rel >= (int)$min_rel);
}

/* The switch (the setting), whether or not the server can do it. */
function http3_enabled() {
	return setting_get('http3', '0') === '1';
}

/* Switched on and possible: what the vhosts should say. */
function http3_active() {
	return http3_enabled() && http3_support()['ok'];
}

/* The front's site config files (every *.conf of its folder but our own). */
function http3_conf_files() {
	$dir = web_server('nginx')['dir'];
	$files = array();
	foreach (glob($dir.'/*.conf') ?: array() as $f)
		if (basename($f) !== HTTP3_FILE && is_file($f))
			$files[] = $f;
	return $files;
}

/* "443", "*:443", "0.0.0.0:443" -> "0.0.0.0:443"; others as they are ("[::]:443",
   "1.2.3.4:443"). '' when it is not port 443. */
function http3_addr_key($addr) {
	if (preg_match('/^(?:\*:|0\.0\.0\.0:)?443$/', $addr))
		return '0.0.0.0:443';
	return preg_match('/^(?:\[[0-9a-fA-F:.]+\]|[0-9.]+):443$/', $addr) ? strtolower($addr) : '';
}

/*
 * $conf (an nginx file) with our quic lines taken out, and with $on put back:
 * after each "listen <addr>:443 ... ssl ...;" of a server, unless that server
 * already listens with quic on the address. Null when the file's braces do not
 * balance (nothing safe to do with it).
 */
function http3_vhost_edit($conf, $on) {
	$conf = preg_replace('/^[ \t]*listen\b[^\n]*'.preg_quote(HTTP3_TAG, '/').'\b[^\n]*(?:\n|$)/m', '', $conf);
	if (!$on)
		return $conf;
	$blocks = nginx_conf_blocks($conf);
	if ($blocks === null)
		return null;
	$servers = array_values(array_filter($blocks, function ($b) { return $b[3] === 'server'; }));
	usort($servers, function ($a, $b) { return $b[1] - $a[1]; });   // back to front keeps the offsets valid
	foreach ($servers as $b) {
		$body = substr($conf, $b[1] + 1, $b[2] - $b[1] - 1);
		if (!preg_match_all('/^([ \t]*)listen\s+([^\s;]+)([^;\n]*);[^\n]*$/m', $body, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE))
			continue;
		$have = $add = array();
		foreach ($m as $l) {
			$key = http3_addr_key($l[2][0]);
			if ($key === '')
				continue;
			if (preg_match('/\bquic\b/', $l[3][0]))
				$have[$key] = true;
			elseif (preg_match('/\bssl\b/', $l[3][0]))
				$add[] = array($key, $l[0][1] + strlen($l[0][0]), $l[1][0], $l[2][0]);
		}
		foreach (array_reverse($add) as $a) {
			list($key, $end, $indent, $addr) = $a;
			if (isset($have[$key]))
				continue;
			$have[$key] = true;
			$body = substr($body, 0, $end)."\n".$indent.'listen '.$addr.' quic; '.HTTP3_TAG.substr($body, $end);
		}
		$conf = substr($conf, 0, $b[1] + 1).$body.substr($conf, $b[2]);
	}
	return $conf;
}

/* The text of HTTP3_FILE. */
function http3_catchall_conf($v6) {
	return "# Generated by Reqad: HTTP/3 (Settings > HTTP/3, reqad http3). Do not edit,\n"
	     . "# http3_sync() writes it again. The sites' own \"listen ... quic\" lines\n"
	     . "# (".HTTP3_TAG.") carry no socket options: they are set here, once per\n"
	     . "# address. This server refuses the TLS handshake for names no site serves.\n\n"
	     . "map \"\$https:\$server_port\" \$reqad_http3_alt_svc {\n"
	     . "    \"on:443\"  'h3=\":443\"; ma=86400';\n"
	     . "    default   \"\";\n"
	     . "}\n"
	     . "more_set_headers \"Alt-Svc: \$reqad_http3_alt_svc\";\n\n"
	     . "server {\n"
	     . "    listen 443 quic reuseport default_server;\n"
	     . ($v6 ? "    listen [::]:443 quic reuseport default_server;\n" : '')
	     . "    ssl_reject_handshake on;\n"
	     . "}\n";
}

/* nginx.conf with the headers-more module loaded: as it is, uncommented, or
   with the line added at the top. Null when the module file is missing. */
function http3_nginx_conf_module($conf) {
	if (!is_file('/usr/lib64/nginx/modules/'.HTTP3_HEADERS_MORE))
		return null;
	$q = preg_quote(HTTP3_HEADERS_MORE, '/');
	if (preg_match('/^[ \t]*load_module[ \t]+[^;\n]*'.$q.'[ \t]*;/m', $conf))
		return $conf;
	if (preg_match('/^[ \t]*#[ \t]*(load_module[ \t]+[^;\n]*'.$q.'[ \t]*;)/m', $conf))
		return preg_replace('/^[ \t]*#[ \t]*(load_module[ \t]+[^;\n]*'.$q.'[ \t]*;)/m', '$1', $conf, 1);
	return 'load_module modules/'.HTTP3_HEADERS_MORE.";\n".$conf;
}

/*
 * Bring the files in step with the switch: the quic lines in $files (default:
 * every site config file), HTTP3_FILE, the headers-more module. Tested with
 * nginx -t and reloaded once; a failed test puts every file back. '' or the
 * error.
 */
function http3_sync(array $files = null) {
	$on = http3_active();
	$dir = web_server('nginx')['dir'];
	$catch = $dir.'/'.HTTP3_FILE;
	$old_catch = is_file($catch) ? account_vhost_file_read($catch) : '';
	$v6 = $files !== null && strpos($old_catch, 'listen [::]:443') !== false;
	$changed = array();
	$skipped = array();
	foreach ($files ?? http3_conf_files() as $f) {
		if (!is_file($f) || basename($f) === HTTP3_FILE)
			continue;
		$old = account_vhost_file_read($f);
		$new = http3_vhost_edit($old, $on);
		if ($new === null) {
			$skipped[] = basename($f);
			continue;
		}
		if (preg_match('/^[ \t]*listen\s+\[[^\]]*\]:443\b[^;\n]*\bquic\b/m', $new))
			$v6 = true;
		if ($new !== $old)
			$changed[$f] = array($old, $new);
	}
	if ($skipped)
		log_debug('[http3] braces do not balance, left as they are: '.implode(', ', $skipped));
	$new_catch = $on ? http3_catchall_conf($v6) : '';
	if ($new_catch !== $old_catch)
		$changed[$catch] = array($old_catch, $new_catch);
	if ($on) {
		$nc = '/etc/nginx/nginx.conf';
		$old_nc = account_vhost_file_read($nc);
		$new_nc = $old_nc !== '' ? http3_nginx_conf_module($old_nc) : null;
		if ($new_nc === null)
			return 'The nginx module headers-more ('.HTTP3_HEADERS_MORE.') is missing, it sends the Alt-Svc header. Run: dnf reinstall nginx';
		if ($new_nc !== $old_nc)
			$changed[$nc] = array($old_nc, $new_nc);
	}
	if (!$changed)
		return '';

	$put = function ($file, $text) {
		if ($text === '') {
			shell_exec('sudo -n rm -f '.escapeshellarg($file));
			return;
		}
		$tmp = tempnam('/tmp', 'reqad');
		file_put_contents($tmp, $text);
		/* cp onto an existing file keeps its owner and mode; a new one is root's */
		if (is_file($file))
			shell_exec('sudo -n cp '.escapeshellarg($tmp).' '.escapeshellarg($file));
		else
			shell_exec('sudo -n install -m 0644 -o root -g root '.escapeshellarg($tmp).' '.escapeshellarg($file));
		unlink($tmp);
	};
	foreach ($changed as $f => $c)
		$put($f, $c[1]);
	$test = (string)shell_exec('sudo -n nginx -t 2>&1');
	if (stripos($test, 'test is successful') === false) {
		foreach ($changed as $f => $c)
			$put($f, $c[0]);
		return 'The nginx configuration test failed, nothing was changed: '.trim(preg_replace('/\s+/', ' ', $test));
	}
	shell_exec('sudo -n systemctl reload nginx >> '._PATH.'/log/debug_log 2>&1');
	return '';
}

/* Turn it on or off: the setting, the files, the firewall. A result array. */
function http3_set($on) {
	$s = http3_support();
	if ($on && !$s['ok'])
		return result_error('HTTP/3 is not available on this server: '.$s['why']);
	$prev = setting_get('http3', '0');
	setting_put('http3', $on ? '1' : '0');
	$err = http3_sync();
	if ($err !== '') {
		setting_put('http3', $prev);
		return result_error($err);
	}
	$warn = array();
	if ($on) {
		$fw = csf_open_udp_in(443);
		if ($fw === 'error')
			$warn[] = 'UDP port 443 could not be opened in csf (UDP_IN): browsers need it for HTTP/3, until then they stay on HTTP/2.';
	}
	return result_ok($on ? 'HTTP/3 is on: browsers that support it reach the sites over QUIC (UDP port 443) from their next visit.'
	                     : 'HTTP/3 is off: the sites answer over HTTP/1.1 and HTTP/2 only.', http3_status(), $warn);
}

/* After a vhost of an account was written again: its files only. */
function http3_on_event(array $d) {
	if (!http3_enabled() || ($d['event'] ?? '') === 'account.deleted')
		return;
	$user = (string)($d['user'] ?? $d['account'] ?? '');
	if ($user === '' || !valid_username($user))
		return;
	$files = account_vhost_files($user);
	if ($files && ($e = http3_sync($files)) !== '')
		log_debug("[http3] the quic lines of $user's sites: $e");
}

/* UDP port 443 in csf's UDP_IN: 'open', 'closed' or 'nocsf' ('unknown' when
   csf.conf cannot be read). */
function http3_firewall() {
	$csf = '/etc/csf/csf.conf';
	if (!is_file('/usr/sbin/csf') && !is_file($csf))
		return 'nocsf';
	$conf = is_readable($csf) ? (string)@file_get_contents($csf) : (string)shell_exec('sudo -n cat '.escapeshellarg($csf).' 2>/dev/null');
	if (!preg_match_all('/^[ \t]*UDP_IN[ \t]*=[ \t]*"([^"]*)"/m', $conf, $m))
		return 'unknown';
	foreach (explode(',', end($m[1])) as $r) {
		$r = trim($r);
		if ($r === '443' || (preg_match('/^(\d+):(\d+)$/', $r, $p) && 443 >= (int)$p[1] && 443 <= (int)$p[2]))
			return 'open';
	}
	return 'closed';
}

/* For `reqad http3 status` and the health check: the switch, what the server
   can do, the servers with and without quic lines, UDP 443. */
function http3_status() {
	$s = http3_support();
	$st = array('enabled' => http3_enabled(), 'active' => false, 'support' => $s, 'servers' => 0, 'quic' => 0,
	            'missing' => array(), 'catchall' => is_file(web_server('nginx')['dir'].'/'.HTTP3_FILE),
	            'listening' => false, 'firewall' => http3_firewall());
	$st['active'] = $st['enabled'] && $s['ok'];
	if ($s['ok'] || $st['enabled']) {
		foreach (http3_conf_files() as $f) {
			$c = account_vhost_file_read($f);
			$want = http3_vhost_edit($c, true);
			$n = preg_match_all('/^[ \t]*listen\s+(?:(?:\*:|0\.0\.0\.0:)?443|\S+:443)\b[^;\n]*\bssl\b/m', $c);
			$st['servers'] += $n;
			$st['quic'] += preg_match_all('/^[ \t]*listen\s+\S+\s+quic\b[^\n]*'.preg_quote(HTTP3_TAG, '/').'/m', $c);
			if ($st['active'] && $want !== null && $want !== $c)
				$st['missing'][] = basename($f);
		}
		$st['listening'] = (bool)preg_match('/:443\s/', (string)shell_exec('ss -Hlun 2>/dev/null'));
	}
	return $st;
}

/* The health check: as root it repairs (lines missing after a vhost was
   written again, or left over after the server lost what it needs) and only
   reports what it could not repair, or what is not in its hands. */
function health_check_http3() {
	$catch = web_front() === 'nginx' && is_file(web_server('nginx')['dir'].'/'.HTTP3_FILE);
	if (!http3_enabled() && !$catch)
		return array();
	$items = array();
	$s = http3_support();
	$err = posix_geteuid() === 0 ? http3_sync() : '';
	if (!http3_enabled())
		return $err !== '' ? array(health_item('http3', '', 'leftover', 'warning', 'HTTP/3 is off but its nginx settings could not be taken out', $err, '/settings/#http3', 'Settings')) : array();
	if (!$s['ok'])
		return array(health_item('http3', '', 'support', 'warning', 'HTTP/3 is switched on but this server cannot use it',
		                         $s['why'].' The sites answer over HTTP/1.1 and HTTP/2 until then.', '/settings/#http3', 'Settings'));
	if ($err !== '')
		$items[] = health_item('http3', '', 'vhosts', 'warning', 'Some sites lost their HTTP/3 settings and they could not be put back',
		                       $err.' Those sites answer over HTTP/2 only.', '/settings/#http3', 'Settings');
	if (!preg_match('/:443\s/', (string)shell_exec('ss -Hlun 2>/dev/null')))
		$items[] = health_item('http3', '', 'listen', 'warning', 'nginx does not listen on UDP port 443',
		                       'HTTP/3 is on, but nothing answers QUIC. Check: nginx -t, then systemctl reload nginx.', '/services/', 'Services');
	if (http3_firewall() === 'closed')
		$items[] = health_item('http3', '', 'firewall', 'warning', 'The firewall does not let UDP port 443 in',
		                       'HTTP/3 is on, but csf drops QUIC: browsers fall back to HTTP/2. Add 443 to UDP_IN (and UDP6_IN) in /etc/csf/csf.conf, then csf -r - or switch HTTP/3 off and on again in Settings.',
		                       '/settings/#http3', 'Settings');
	return $items;
}
