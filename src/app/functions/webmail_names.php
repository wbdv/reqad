<?php
/*
 * webmail.<domain> opens webmail.
 *
 * Mailbox owners often know webmail as webmail.<their domain>, and zones moved
 * here from other servers carry that name pointing at this server. Webmail
 * itself lives on the hostname's own port (webmail_url()), so the name of every
 * mail domain is answered by small servers that only redirect there: the
 * generated file WEBMAIL_NAMES_FILE in the front server's config folder
 * (web_front(): nginx `server` blocks or Apache <VirtualHost>s) - one for http
 * per set of listen addresses, and one for https per name once that name has a
 * certificate. Their listen addresses are copied from the domain's own site, so
 * a site on an address of its own keeps the name answering there. The file
 * sorts last (zz-), so it never becomes the default server for names nobody
 * serves. It is generated, never edited: webmail_names_sync() writes it again.
 *
 * Left out: names a site already serves (an addon domain, subdomain or alias
 * called webmail.<domain>, or a wildcard alias that covers it), mail domains
 * of accounts with mail off, and every name while the switch webmail-link
 * (Settings > Webmail address, shared with the sites' /webmail link) is off or
 * the server has no usable hostname.
 *
 * Certificates: each name gets a Let's Encrypt lineage of its own,
 * webmail.<domain> (webmail_names_cert_run(): the daily `reqad ssl renew` and
 * `reqad ssl webmail`), with certbot certonly --webroot into
 * WEBMAIL_NAMES_ACME, which the http server serves - certbot never edits a
 * vhost - and a deploy hook that reloads the front server when it renews. Only
 * names that point here, of active accounts whose package gives free
 * certificates; a failure waits webmail_names_retry_days(). The setting
 * ssl-webmail lists the lineages made here (only those are ever deleted, once
 * the name is no longer wanted) and the last failure per domain.
 *
 * Written by webmail_links_sync_all() (`reqad email webmail-links`, hourly
 * cron; Settings > Webmail address), so a new mail domain answers within the
 * hour, and by the certificate run.
 */

define('WEBMAIL_NAMES_FILE', 'zz-reqad-webmail-names.conf');
define('WEBMAIL_NAMES_ACME', '/var/lib/reqad/acme-webmail');

function webmail_names_path($server = null) {
	return web_server($server ?? web_front())['dir'].'/'.WEBMAIL_NAMES_FILE;
}

function webmail_names_retry_days() {
	return 7;
}

/* Lineage names under /etc/letsencrypt/live that start with webmail. (root
   only, so through sudo), as name => true. */
function webmail_names_lineages() {
	$out = array();
	foreach (explode("\n", (string)shell_exec('sudo -n ls -1 /etc/letsencrypt/live 2>/dev/null')) as $l)
		if (($l = strtolower(trim($l))) !== '' && strpos($l, 'webmail.') === 0 && valid_domain($l))
			$out[$l] = true;
	return $out;
}

/* Names the sites already answer to on $server: array(names, wildcard
   suffixes) - a suffix is ".<domain>" (from *.<domain> or nginx's .<domain>). */
function webmail_names_taken($server) {
	$names = $wild = array();
	$own = webmail_names_path($server);
	$re = $server === 'httpd' ? '/^[ \t]*Server(?:Name|Alias)[ \t]+([^\n#]+)/mi' : '/^[ \t]*server_name[ \t]+([^;#]+);/m';
	foreach ((array)glob(web_server($server)['dir'].'/*.conf') as $f) {
		if ($f === $own || !preg_match_all($re, account_vhost_file_read($f), $m))
			continue;
		foreach ($m[1] as $list)
			foreach (preg_split('/\s+/', strtolower(trim($list))) as $n) {
				$n = preg_replace('/:\d+$/', '', $n);
				if (strpos($n, '*.') === 0)
					$wild[substr($n, 1)] = true;
				elseif ($n !== '' && $n[0] === '.') {
					$wild[$n] = true;
					$names[substr($n, 1)] = true;
				} elseif ($n !== '')
					$names[$n] = true;
			}
	}
	return array($names, $wild);
}

/*
 * Mail domains whose webmail.<domain> should redirect: domain => array(domain,
 * name, account, active, vhost (the site whose listen addresses it copies)).
 * Empty while the switch is off or there is no usable hostname.
 */
function webmail_names_wanted() {
	global $db, $ini;
	if (!webmail_link_enabled() || webmail_url() === '')
		return array();
	$server = web_front($ini);
	list($taken, $wild) = webmail_names_taken($server);
	$accts = array();
	foreach (account_list($db) as $a)
		if ($a['has_email'])
			$accts[$a['user']] = $a;
	$addons = addon_domain_list($ini);
	$host = webmail_link_host();
	$out = array();
	foreach (email_userdomains() as $d => $u) {
		if (!isset($accts[$u]) || !valid_domain($d))
			continue;
		$n = 'webmail.'.$d;
		if (!valid_domain($n) || $n === $host || isset($taken[$n]))
			continue;
		foreach ($wild as $w => $x)
			if (substr($n, -strlen($w)) === $w)
				continue 2;
		$main = strtolower($accts[$u]['domain']);
		/* an addon domain's own site, else (the main domain, a mail-only
		   domain) the account's main site */
		$vhost = $d !== $main && isset($addons[$d]) && $addons[$d]['user'] === $u ? $addons[$d]['vhost'] : account_vhost_path($main);
		$out[$d] = array('domain' => $d, 'name' => $n, 'account' => $u,
		                 'active' => ($accts[$u]['status'] ?? 'active') === 'active', 'vhost' => $vhost);
	}
	ksort($out);
	return $out;
}

/* The http and https listen addresses of a site's vhost (ports 80 / 443
   only, options left out: those that may be set once per address belong to
   the site), array(http, https); the plain ports when it has none. */
function webmail_names_listens($conf, $server) {
	$http = $https = array();
	if ($server === 'httpd') {
		preg_match_all('/^[ \t]*<VirtualHost\s+([^>]+)>/mi', $conf, $m);
		foreach ($m[1] as $list)
			foreach (preg_split('/\s+/', trim($list)) as $a) {
				if (preg_match('/:443$/', $a))
					$https[$a] = true;
				elseif (preg_match('/:80$/', $a))
					$http[$a] = true;
			}
		return array($http ? array_keys($http) : array('*:80'), $https ? array_keys($https) : array('*:443'));
	}
	preg_match_all('/^[ \t]*listen[ \t]+([^;#\n]+);/m', $conf, $m);
	foreach ($m[1] as $l) {
		$p = preg_split('/\s+/', trim($l));
		$addr = array_shift($p);
		if (!preg_match('/(?:^|:)(80|443)$/', $addr, $port))
			continue;
		if (in_array('ssl', $p, true) || $port[1] === '443')
			$https[$addr] = true;
		else
			$http[$addr] = true;
	}
	return array($http ? array_keys($http) : array('80'), $https ? array_keys($https) : array('443'));
}

/* The file's text for $rows (webmail_names_wanted()), $certs (lineage name =>
   true), redirecting to $to. */
function webmail_names_conf(array $rows, array $certs, $server, $to) {
	$acme = WEBMAIL_NAMES_ACME;
	$http = $https = array();
	foreach ($rows as $r) {
		list($h, $s) = webmail_names_listens(account_vhost_file_read($r['vhost']), $server);
		$http[implode(' ', $h)][] = $r['name'];
		if (isset($certs[$r['name']]))
			$https[$r['name']] = $s;
	}
	$out = "# reqad-webmail-names - generated by webmail_names_sync() (app/functions/webmail_names.php)\n"
	     . "# and written again every hour: changes made here are lost.\n"
	     . "# webmail.<domain> of each mail domain sends the browser to webmail, $to.\n"
	     . "# https only for the names with a certificate of their own (reqad ssl webmail).\n";
	if ($server === 'httpd') {
		/* a DirectoryMatch, read after the hidden-folder deny of
		   reqad-site-denies.conf (also one, and this file sorts later), so
		   .well-known is open in this folder only */
		$out .= "\n# the challenge files of reqad ssl webmail (the hidden-folder deny would refuse .well-known)\n"
		      . "<DirectoryMatch \"^".preg_quote($acme)."(/|\$)\">\n    Options None\n    AllowOverride None\n    Require all granted\n</DirectoryMatch>\n";
		foreach ($http as $listen => $names) {
			$out .= "\n<VirtualHost $listen>\n    ServerName ".$names[0]."\n";
			if (count($names) > 1)
				$out .= '    ServerAlias '.implode(' ', array_slice($names, 1))."\n";
			$out .= "    Alias /.well-known/acme-challenge/ $acme/.well-known/acme-challenge/\n"
			      . "    RedirectMatch 302 ^/(?!\\.well-known/acme-challenge/) $to\n</VirtualHost>\n";
		}
		foreach ($https as $name => $listen)
			$out .= "\n<VirtualHost ".implode(' ', $listen).">\n    ServerName $name\n    SSLEngine on\n"
			      . "    SSLCertificateFile /etc/letsencrypt/live/$name/fullchain.pem\n"
			      . "    SSLCertificateKeyFile /etc/letsencrypt/live/$name/privkey.pem\n"
			      . "    RedirectMatch 302 ^/ $to\n</VirtualHost>\n";
		return $out;
	}
	foreach ($http as $listen => $names) {
		$out .= "\nserver {\n";
		foreach (explode(' ', $listen) as $l)
			$out .= "    listen $l;\n";
		$out .= '    server_name '.implode(' ', $names).";\n"
		      . "    location ^~ /.well-known/acme-challenge/ {\n        root $acme;\n    }\n"
		      . "    location / {\n        return 302 $to;\n    }\n}\n";
	}
	foreach ($https as $name => $listen) {
		$out .= "\nserver {\n";
		foreach ($listen as $l)
			$out .= "    listen $l ssl;\n";
		$out .= "    server_name $name;\n"
		      . "    ssl_certificate /etc/letsencrypt/live/$name/fullchain.pem;\n"
		      . "    ssl_certificate_key /etc/letsencrypt/live/$name/privkey.pem;\n"
		      . "    location / {\n        return 302 $to;\n    }\n}\n";
	}
	return $out;
}

/* 'account.ips' (Hosting Pro gave an account an address or took it back): the
   webmail.<domain> servers copy their sites' listen lines, and a stale
   `listen <address>` there would take that address from every other site. */
function webmail_names_on_event(array $d) {
	if (!webmail_link_enabled())
		return;
	if (($e = webmail_names_sync()) !== '')
		log_debug('[webmail names] after the addresses of '.($d['user'] ?? '?').": $e");
}

/* Write the file for the names wanted now ($remove: take it away), test the
   front server's configuration and reload it; on a failed test the previous
   file is put back. '' or the error. */
function webmail_names_sync($remove = false) {
	global $ini;
	$server = web_front($ini);
	$ws = web_server($server);
	$file = webmail_names_path($server);
	$rows = $remove ? array() : webmail_names_wanted();
	$new = $rows ? webmail_names_conf($rows, webmail_names_lineages(), $server, webmail_url()) : '';
	/* HTTP/3 on: the https servers with their quic lines (app/functions/http3.php),
	   else every hourly run would drop them and the health check put them back */
	if ($new !== '' && $server === 'nginx' && function_exists('http3_active') && http3_active())
		$new = http3_vhost_edit($new, true) ?? $new;
	$had = is_file($file);
	$old = $had ? account_vhost_file_read($file) : '';
	if ($new === $old && ($new !== '' || !$had))
		return '';
	$put = function ($text) use ($file) {
		if ($text === '') {
			shell_exec('sudo -n rm -f '.escapeshellarg($file));
			return;
		}
		$tmp = tempnam('/tmp', 'reqad');
		file_put_contents($tmp, $text);
		shell_exec('sudo -n install -m 0644 -o root -g root '.escapeshellarg($tmp).' '.escapeshellarg($file));
		unlink($tmp);
	};
	if ($new !== '')
		shell_exec('sudo -n install -d -m 0755 -o root -g root '.escapeshellarg(WEBMAIL_NAMES_ACME));
	$put($new);
	$test = (string)shell_exec('sudo -n '.$ws['test'].' 2>&1');
	if (stripos($test, 'test is successful') === false && stripos($test, 'syntax ok') === false) {
		$put($old);
		return 'The web server configuration test failed, webmail.<domain> was not changed: '.trim(preg_replace('/\s+/', ' ', $test));
	}
	shell_exec('sudo -n systemctl reload '.$ws['service'].' >> '._PATH.'/log/debug_log 2>&1');
	return '';
}

/* ---- certificates ------------------------------------------------------------------- */

function webmail_names_cert_state() {
	$s = json_decode((string)setting_get('ssl-webmail', ''), true);
	return is_array($s) ? $s : array();
}

function webmail_names_cert_state_put(array $s) {
	setting_put('ssl-webmail', $s ? json_encode($s, JSON_UNESCAPED_SLASHES) : '');
}

/* Ask Let's Encrypt for webmail.<domain>: HTTP-01 through WEBMAIL_NAMES_ACME,
   which the http server of the name serves (so that server must be live
   first), at most ~3 minutes. Renewals reload the front server. */
function webmail_names_cert_issue($domain) {
	global $ini;
	$svc = web_server(web_front($ini))['service'];
	$name = 'webmail.'.$domain;
	$out = array();
	exec('sudo -n timeout 170 certbot certonly --non-interactive --agree-tos --webroot -w '.escapeshellarg(WEBMAIL_NAMES_ACME)
	     .' --cert-name '.escapeshellarg($name).' -d '.escapeshellarg($name)
	     .' --deploy-hook '.escapeshellarg('systemctl reload '.$svc).' 2>&1', $out, $rc);
	if ($rc !== 0) {
		log_debug('[webmail_names_cert_issue] '.$domain.': '.implode("\n", $out));
		return result_error("Let's Encrypt did not issue the certificate: ".ssl_certbot_why($out, $rc));
	}
	return result_ok("Certificate issued for $name. It renews by itself.");
}

function webmail_names_cert_delete($domain) {
	exec('sudo -n certbot delete --non-interactive --cert-name '.escapeshellarg('webmail.'.$domain).' 2>&1', $out, $rc);
	return $rc === 0 || !isset(webmail_names_lineages()['webmail.'.$domain]);
}

/*
 * Give each wanted webmail.<domain> its certificate, and delete the ones made
 * here whose name is no longer wanted. $o: dry_run (only list), domain (just
 * that one), force (ask now even within webmail_names_retry_days() of a
 * failure), max (requests a run, default 20). Returns result_ok with 'sites'
 * => rows of domain, name, account, result (issued | failed | removed | remove
 * | due | waiting | later | elsewhere | skipped), message.
 */
function webmail_names_cert_run(array $o = array()) {
	$dry = !empty($o['dry_run']);
	$only = strtolower(trim((string)($o['domain'] ?? '')));
	$max = max(1, (int)($o['max'] ?? 20));
	/* the http servers first: Let's Encrypt asks them */
	if (!$dry && ($e = webmail_names_sync()) !== '')
		return result_error($e);
	$rows = webmail_names_wanted();
	$state = webmail_names_cert_state();
	if ($only !== '' && !isset($rows[$only]) && empty($state[$only]['issued']))
		return result_error("webmail.$only is not wanted: $only is no mail domain of an account with mail on, a site serves the name, or the webmail address switch is off.");
	$have = webmail_names_lineages();
	$out = array();
	$changed = false;

	foreach ($state as $d => $x) {
		if (($only !== '' && $d !== $only) || empty($x['issued']) || isset($rows[$d]))
			continue;
		$row = array('domain' => $d, 'name' => 'webmail.'.$d, 'account' => '', 'result' => 'removed',
		             'message' => 'not wanted any more');
		if ($dry)
			$row['result'] = 'remove';
		elseif (!isset($have['webmail.'.$d]) || webmail_names_cert_delete($d)) {
			unset($state[$d]);
			$changed = true;
			route_log("ssl webmail $d: certificate deleted (not wanted any more)");
		} else {
			$row['result'] = 'failed';
			$row['message'] = 'certbot could not delete it';
		}
		$out[] = $row;
	}
	foreach ($state as $d => $x)
		if (empty($x['issued']) && !isset($rows[$d]))
			unset($state[$d]);

	$want = array();
	$free = array();
	foreach ($rows as $d => $r) {
		if (($only !== '' && $d !== $only) || isset($have[$r['name']]))
			continue;
		if (!$r['active'] || !($free[$r['account']] = $free[$r['account']] ?? ssl_free_error($r['account']) === '')) {
			if ($only !== '')
				$out[] = $r + array('result' => 'skipped', 'message' => !$r['active'] ? 'the account is not active' : 'its package gives no free certificates');
			continue;
		}
		$want[$r['account']][] = $d;
	}
	$asked = 0;
	foreach ($want as $u => $ds) {
		$p = domain_points(array_map(function ($d) { return 'webmail.'.$d; }, $ds), $u);
		foreach ($ds as $d) {
			$n = 'webmail.'.$d;
			$s = $state[$d] ?? array();
			$err = (string)($s['e'] ?? '');
			$row = array('domain' => $d, 'name' => $n, 'account' => $u, 'result' => '', 'message' => '');
			if (empty($p[$n]['here'])) {
				$ips = $p[$n]['ips'] ?? array();
				$row['result'] = 'elsewhere';
				$row['message'] = $n.' '.($ips ? 'points to '.implode(', ', $ips) : 'has no address in DNS');
			} elseif ($err !== '' && (int)($s['t'] ?? 0) > time() - webmail_names_retry_days() * 86400 && !(!empty($o['force']) && $only !== '')) {
				$row['result'] = 'waiting';
				$row['message'] = 'failed '.date('Y-m-d', (int)$s['t']).': '.$err;
			} elseif ($dry) {
				$row['result'] = 'due';
				$row['message'] = $err !== '' ? 'last try '.date('Y-m-d', (int)$s['t']).': '.$err : '';
			} elseif ($asked >= $max) {
				$row['result'] = 'later';
				$row['message'] = "at most $max a run; the next run asks for it";
			} else {
				$asked++;
				$r = webmail_names_cert_issue($d);
				$row['result'] = $r['ok'] ? 'issued' : 'failed';
				$row['message'] = $r['ok'] ? $r['message'] : $r['error'];
				$state[$d] = $r['ok'] ? array('issued' => time()) : array('t' => time(), 'e' => $r['error']);
				$changed = $changed || $r['ok'];
				route_log("ssl webmail $d: ".$row['result'].($r['ok'] ? '' : ' - '.$r['error']));
			}
			$out[] = $row;
		}
	}
	$warn = array();
	if (!$dry) {
		webmail_names_cert_state_put($state);
		if ($changed && ($e = webmail_names_sync()) !== '')
			$warn[] = $e;
	}
	$count = function ($res) use ($out) { return count(array_filter($out, function ($r) use ($res) { return in_array($r['result'], (array)$res, true); })); };
	return result_ok($dry ? $count(array('due', 'remove')).' to do.'
	                      : $count('issued').' issued, '.$count('failed').' failed, '.$count('removed').' removed.',
	                 array('sites' => $out), $warn);
}
