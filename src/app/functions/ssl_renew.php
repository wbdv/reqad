<?php
/*
 * Certificates certbot does not renew.
 *
 * A Let's Encrypt certificate issued here (its file is under /etc/letsencrypt/)
 * is renewed by certbot itself, about 30 days before it expires. A certificate
 * that came from elsewhere - copied by the cPanel transfer, or installed by
 * hand - is a plain file (/etc/ssl/certs/<domain>_newcert.pem) that nothing
 * renews. ssl_renew_kind() tells them apart:
 *   certbot  issued here: certbot renews it
 *   auto     a free certificate from elsewhere (Let's Encrypt, AutoSSL, ZeroSSL):
 *            once fewer than ssl_renew_days() are left, `reqad ssl renew`
 *            (cron, daily) gets the site a Let's Encrypt certificate in its
 *            place through ssl_site_issue(), so certbot renews it from then on.
 *            Only for active accounts whose package gives free certificates,
 *            and only for domains that point here (ssl_site_issue() checks).
 *            Never earlier: a certificate with more time left is not touched.
 *   manual   bought: renewed where it was bought, then installed here
 *   ''       none, or self-signed
 * The last failed attempt per domain is kept in the setting ssl-renew-state
 * (JSON domain => {t, e}), so the SSL pages and the health check can say why a
 * certificate was not replaced yet; a success removes it.
 */

/* Days before expiry when a free certificate from elsewhere is replaced
   (certbot renews its own the same time ahead). */
function ssl_renew_days() {
	return 30;
}

/* Is $issuer (the issuer's O, else CN) a free, automated certificate
   authority? Bought certificates from the same companies have other issuer
   names (AutoSSL's issuer is "cPanel, Inc.", a bought Sectigo one "Sectigo Limited"). */
function ssl_free_issuer($issuer) {
	return (bool)preg_match("/let'?s ?encrypt|^cpanel\b|zerossl/i", trim((string)$issuer));
}

/* certbot | auto | manual | '' for a certificate as domain_cert() gives it. */
function ssl_renew_kind($cert) {
	if (!is_array($cert) || !empty($cert['self_signed']))
		return '';
	if (!empty($cert['lets_encrypt']))
		return 'certbot';
	/* keep: its owner renews it (ssl_keep_list()) */
	return ssl_free_issuer($cert['issuer'] ?? '') && empty($cert['keep']) ? 'auto' : 'manual';
}

/* When the certificate gets renewed or replaced (unix time), 0 = not here. */
function ssl_renew_at($cert, $kind) {
	return in_array($kind, array('certbot', 'auto'), true) ? max(0, (int)$cert['until'] - ssl_renew_days() * 86400) : 0;
}

/* The last failed attempts: domain => array('t' => time, 'e' => error). */
function ssl_renew_state() {
	$s = json_decode((string)setting_get('ssl-renew-state', ''), true);
	return is_array($s) ? $s : array();
}

/* Note how the attempt for $domain went ('' = it worked, forget it). */
function ssl_renew_note($domain, $error) {
	$s = ssl_renew_state();
	if ($error === '')
		unset($s[$domain]);
	else
		$s[$domain] = array('t' => time(), 'e' => (string)$error);
	/* forget domains that are no site here any more */
	foreach ($s as $d => $x)
		if ((int)($x['t'] ?? 0) < time() - 90 * 86400)
			unset($s[$d]);
	setting_put('ssl-renew-state', $s ? json_encode($s, JSON_UNESCAPED_SLASHES) : '');
}

/*
 * Every site of every account with its certificate and how it renews:
 * rows of account, domain, active (the account is not suspended), free
 * (its package gives free certificates), cert (domain_cert()), kind (as
 * ssl_renew_kind(), 'auto' only with free), renew_at, days (left, -1 = none),
 * due (auto and fewer than ssl_renew_days() left), error / tried (the last
 * failed attempt). Sorted by expiry, soonest first.
 */
function ssl_renew_sites($account = '') {
	global $db, $ini;
	$accts = array();
	foreach (account_list($db) as $a)
		if ($account === '' || $a['user'] === $account)
			$accts[$a['user']] = $a;
	$sites = array();
	foreach ($accts as $u => $a)
		$sites[strtolower($a['domain'])] = $u;
	foreach (addon_domain_list($ini) as $d => $ad)
		if (isset($accts[$ad['user']]))
			$sites[strtolower($d)] = $ad['user'];
	$state = ssl_renew_state();
	$free = $rows = array();
	foreach ($sites as $d => $u) {
		if (!isset($free[$u]))
			$free[$u] = ssl_free_error($u) === '';
		$c = domain_cert($d);
		$kind = ssl_renew_kind($c);
		if ($kind === 'auto' && !$free[$u])
			$kind = 'manual';
		$days = $c ? (int)floor(((int)$c['until'] - time()) / 86400) : -1;
		$rows[] = array('account' => $u, 'domain' => $d, 'active' => ($accts[$u]['status'] ?? 'active') === 'active',
		                'free' => $free[$u], 'cert' => $c, 'kind' => $kind, 'renew_at' => $c ? ssl_renew_at($c, $kind) : 0,
		                'days' => $days, 'due' => $kind === 'auto' && (int)$c['until'] - time() < ssl_renew_days() * 86400,
		                'error' => (string)($state[$d]['e'] ?? ''), 'tried' => (int)($state[$d]['t'] ?? 0));
	}
	usort($rows, function ($x, $y) {
		$a = $x['cert'] ? (int)$x['cert']['until'] : PHP_INT_MAX;
		$b = $y['cert'] ? (int)$y['cert']['until'] : PHP_INT_MAX;
		return $a <=> $b ?: strcmp($x['domain'], $y['domain']);
	});
	return $rows;
}

/*
 * Replace the free certificates from elsewhere that expire within
 * ssl_renew_days() with Let's Encrypt ones (cron: `reqad ssl renew`, daily).
 * $o: dry_run (only list what would be asked), domain (just that one, also
 * when it is not due yet only if force), force, max (requests a run, default
 * 20: certbot runs one at a time, up to ~3 minutes each, and Let's Encrypt
 * limits new certificates per 3 hours). Suspended accounts wait until they are
 * active again. Returns result_ok with 'sites' => rows of domain, account,
 * until, issuer, result (issued | failed | due | later), message.
 */
function ssl_renew_run(array $o = array()) {
	$dry = !empty($o['dry_run']);
	$only = strtolower(trim((string)($o['domain'] ?? '')));
	$max = max(1, (int)($o['max'] ?? 20));
	$out = array();
	$asked = 0;
	foreach (ssl_renew_sites() as $s) {
		if ($only !== '' && $s['domain'] !== $only)
			continue;
		$force = $only !== '' && !empty($o['force']) && $s['kind'] === 'auto';
		if ((!$s['due'] && !$force) || !$s['active'])
			continue;
		$row = array('domain' => $s['domain'], 'account' => $s['account'], 'until' => (int)$s['cert']['until'],
		             'issuer' => (string)$s['cert']['issuer'], 'result' => '', 'message' => '');
		if ($dry) {
			$row['result'] = 'due';
			$row['message'] = $s['error'] !== '' ? 'last try '.date('Y-m-d H:i', $s['tried']).': '.$s['error'] : '';
		} elseif ($asked >= $max) {
			$row['result'] = 'later';
			$row['message'] = "at most $max a run; the next run asks for it";
		} else {
			$asked++;
			$r = ssl_site_issue($s['account'], $s['domain']);
			$row['result'] = $r['ok'] ? 'issued' : 'failed';
			$row['message'] = $r['ok'] ? $r['message'] : $r['error'];
			ssl_renew_note($s['domain'], $r['ok'] ? '' : $r['error']);
			route_log('ssl renew '.$s['domain'].' (was '.$row['issuer'].', until '.date('Y-m-d', $row['until']).'): '.$row['result']);
			if ($r['ok'])
				plugin_hook('ssl.renewed', array('account' => $s['account'], 'domain' => $s['domain'], 'was' => $row['issuer']));
		}
		$out[] = $row;
	}
	if ($only !== '' && !$out)
		return result_error("$only has no free certificate from elsewhere that is due (fewer than ".ssl_renew_days().' days left)'
		                    .(empty($o['force']) ? '; --force asks now if it has one' : '').'.');
	$n = count(array_filter($out, function ($r) { return $r['result'] === 'issued'; }));
	$f = count(array_filter($out, function ($r) { return $r['result'] === 'failed'; }));
	return result_ok($dry ? count($out).' certificate(s) due.' : "$n replaced, $f failed.", array('sites' => $out));
}

/* ---- mail.<domain> certificates ------------------------------------------
 * Mail programs connect to mail.<domain>, and Dovecot / Exim answer each name
 * with its own certificate (scripts/update_email_sni). When the site's
 * certificate leaves mail.<domain> out - bought for <domain> + www only, or a
 * Let's Encrypt one made while mail.<domain> pointed elsewhere - that name
 * gets a Let's Encrypt certificate of its own: certbot lineage
 * mail.<domain> (`certbot certonly`, so certbot never edits the site's vhost
 * for it, and the site keeps its certificate), renewed by certbot, picked up
 * by update_email_sni from certbot's post hook. `reqad ssl mail` (also run by
 * the daily `reqad ssl renew`) asks for the missing ones and deletes the ones
 * it made that are no longer needed (the site's certificate covers the name
 * now, or the domain has no mail here any more). The setting ssl-mail
 * (JSON domain => {issued, t, e}) lists the lineages made here - only those
 * are ever deleted - and the last failure; a failure waits
 * ssl_mail_retry_days() before the next try.
 */

function ssl_mail_retry_days() {
	return 7;
}

function ssl_mail_state() {
	$s = json_decode((string)setting_get('ssl-mail', ''), true);
	return is_array($s) ? $s : array();
}

function ssl_mail_state_put(array $s) {
	setting_put('ssl-mail', $s ? json_encode($s, JSON_UNESCAPED_SLASHES) : '');
}

/* mail.<domain>'s own certificate: array(file, until) or null. */
function ssl_mail_lineage($domain) {
	$f = '/etc/letsencrypt/live/mail.'.$domain.'/fullchain.pem';
	if (!is_file($f))
		return null;
	$c = @openssl_x509_parse((string)@file_get_contents($f));
	return array('file' => $f, 'until' => is_array($c) ? (int)($c['validTo_time_t'] ?? 0) : 0);
}

/*
 * Every mail domain of an account with mail on (its /etc/exim/userdomains
 * lines): domain, account, active, free (its package gives free
 * certificates), site_covers (the site's certificate serves mail.<domain>:
 * names it, not self-signed, in date), own (ssl_mail_lineage()), ours (made
 * here), error / tried (the last failure). Root only (reads certificates).
 */
function ssl_mail_sites() {
	global $db;
	$accts = array();
	foreach (account_list($db) as $a)
		if ($a['has_email'])
			$accts[$a['user']] = $a;
	$state = ssl_mail_state();
	$free = $rows = array();
	foreach (email_userdomains() as $d => $u) {
		if (!isset($accts[$u]) || !valid_domain($d))
			continue;
		if (!isset($free[$u]))
			$free[$u] = ssl_free_error($u) === '';
		$c = domain_cert($d);
		$covers = $c && !$c['self_signed'] && !$c['expired'] && domain_cert_covers($c['names'], 'mail.'.$d);
		$rows[$d] = array('domain' => $d, 'account' => $u, 'active' => ($accts[$u]['status'] ?? 'active') === 'active',
		                  'free' => $free[$u], 'site_covers' => $covers, 'own' => ssl_mail_lineage($d),
		                  'ours' => !empty($state[$d]['issued']),
		                  'error' => (string)($state[$d]['e'] ?? ''), 'tried' => (int)($state[$d]['t'] ?? 0));
	}
	ksort($rows);
	return $rows;
}

/* Ask Let's Encrypt for mail.<domain> (HTTP-01 through the front server's
   plugin, certonly: nothing installed in a vhost), at most ~3 minutes. */
function ssl_mail_issue($domain) {
	global $ini;
	$plugin = web_server(web_front($ini))['certbot'];
	$out = array();
	exec('sudo -n timeout 170 certbot certonly --non-interactive --agree-tos --'.$plugin
	     .' --cert-name '.escapeshellarg('mail.'.$domain).' -d '.escapeshellarg('mail.'.$domain).' 2>&1', $out, $rc);
	if ($rc !== 0) {
		log_debug('[ssl_mail_issue] '.$domain.': '.implode("\n", $out));
		return result_error("Let's Encrypt did not issue the certificate: ".ssl_certbot_why($out, $rc));
	}
	return result_ok("Certificate issued for mail.$domain. It renews by itself.");
}

/* Delete the lineage mail.<domain> (certbot's renewal entry with it). */
function ssl_mail_delete($domain) {
	exec('sudo -n certbot delete --non-interactive --cert-name '.escapeshellarg('mail.'.$domain).' 2>&1', $out, $rc);
	return $rc === 0 || !ssl_mail_lineage($domain);
}

/*
 * Give mail.<domain> its own certificate where the site's leaves it out, and
 * delete the ones made here that are no longer needed. $o: dry_run (only list),
 * domain (just that one), force (ask now even within ssl_mail_retry_days() of
 * a failure), max (requests a run, default 20). Only for active accounts whose
 * package gives free certificates, and names that point here. Returns
 * result_ok with 'sites' => rows of domain, account, result (issued | failed |
 * removed | due | waiting | later | elsewhere), message; then update_email_sni
 * runs once when something changed.
 */
function ssl_mail_run(array $o = array()) {
	$dry = !empty($o['dry_run']);
	$only = strtolower(trim((string)($o['domain'] ?? '')));
	$max = max(1, (int)($o['max'] ?? 20));
	$sites = ssl_mail_sites();
	$state = ssl_mail_state();
	if ($only !== '' && !isset($sites[$only]) && empty($state[$only]['issued']))
		return result_error("$only is not a mail domain of an account with mail on.");
	$out = array();
	$changed = false;

	/* made here, but no longer needed */
	foreach ($state as $d => $x) {
		if (($only !== '' && $d !== $only) || empty($x['issued']))
			continue;
		$s = $sites[$d] ?? null;
		if ($s && !$s['site_covers'])
			continue;
		$why = $s ? 'the site\'s certificate covers mail.'.$d.' now' : 'no mail for it here any more';
		$row = array('domain' => $d, 'account' => $s['account'] ?? '', 'result' => 'removed', 'message' => $why);
		if ($dry)
			$row['result'] = 'remove';
		elseif (!ssl_mail_lineage($d) || ssl_mail_delete($d)) {
			unset($state[$d]);
			$changed = true;
			route_log("ssl mail $d: certificate deleted ($why)");
		} else {
			$row['result'] = 'failed';
			$row['message'] = 'certbot could not delete it';
		}
		$out[] = $row;
	}
	/* drop failures of domains that are gone */
	foreach ($state as $d => $x)
		if (empty($x['issued']) && !isset($sites[$d]))
			unset($state[$d]);

	/* missing: the site's certificate leaves the name out and it has none of its own */
	$want = array();
	foreach ($sites as $d => $s) {
		if (($only !== '' && $d !== $only) || $s['site_covers'] || $s['own'] || !$s['active'] || !$s['free'])
			continue;
		$want[$s['account']][] = $d;
	}
	$asked = 0;
	foreach ($want as $u => $ds) {
		$p = domain_points(array_map(function ($d) { return 'mail.'.$d; }, $ds), $u);
		foreach ($ds as $d) {
			$s = $sites[$d];
			$row = array('domain' => $d, 'account' => $u, 'result' => '', 'message' => '');
			if (empty($p['mail.'.$d]['here'])) {
				$ips = $p['mail.'.$d]['ips'] ?? array();
				$row['result'] = 'elsewhere';
				$row['message'] = 'mail.'.$d.' '.($ips ? 'points to '.implode(', ', $ips) : 'has no address in DNS');
			} elseif ($s['tried'] > time() - ssl_mail_retry_days() * 86400 && $s['error'] !== '' && !(!empty($o['force']) && $only !== '')) {
				$row['result'] = 'waiting';
				$row['message'] = 'failed '.date('Y-m-d', $s['tried']).': '.$s['error'];
			} elseif ($dry) {
				$row['result'] = 'due';
				$row['message'] = $s['error'] !== '' ? 'last try '.date('Y-m-d', $s['tried']).': '.$s['error'] : '';
			} elseif ($asked >= $max) {
				$row['result'] = 'later';
				$row['message'] = "at most $max a run; the next run asks for it";
			} else {
				$asked++;
				$r = ssl_mail_issue($d);
				$row['result'] = $r['ok'] ? 'issued' : 'failed';
				$row['message'] = $r['ok'] ? $r['message'] : $r['error'];
				$state[$d] = $r['ok'] ? array('issued' => time()) : array('t' => time(), 'e' => $r['error']);
				$changed = $changed || $r['ok'];
				route_log("ssl mail $d: ".$row['result'].($r['ok'] ? '' : ' - '.$r['error']));
			}
			$out[] = $row;
		}
	}
	if (!$dry)
		ssl_mail_state_put($state);
	if ($changed)
		shell_exec('sudo -n '._PATH.'/scripts/update_email_sni >/dev/null 2>&1');
	$n = count(array_filter($out, function ($r) { return $r['result'] === 'issued'; }));
	$f = count(array_filter($out, function ($r) { return $r['result'] === 'failed'; }));
	$x = count(array_filter($out, function ($r) { return $r['result'] === 'removed'; }));
	return result_ok($dry ? count(array_filter($out, function ($r) { return in_array($r['result'], array('due', 'remove'), true); })).' to do.'
	                      : "$n issued, $f failed, $x removed.", array('sites' => $out));
}

/* ---- certbot's own certificates: why a renewal failed, renew one now -----
 * certbot renews the certificates it issued (lineages in /etc/letsencrypt/
 * renewal/<name>.conf) from its timer, certbot-renew.timer, about 30 days
 * before they expire. What went wrong is only in that run's output (the
 * journal, kept a few days on a busy server) and certbot's own logs (rotated
 * at every certbot call), so after each run `reqad ssl certbot-record`
 * (ExecStopPost of certbot-renew.service, drop-in written by
 * scripts/update/setup_certbot_renew_record.sh) reads the run's lines and
 * keeps, per lineage, the last real attempt in the setting ssl-certbot
 * (JSON name => {t, result: renewed | failed, why, log: its lines, by:
 * timer | hand}, plus run => {t, ok, message} of the last renewal asked by
 * hand, with its id). 2087's SSL page marks a failed one in the list, and
 * its Details dialog (ssl_certbot_details) shows why, renews one lineage now
 * (`reqad ssl certbot-renew <name>`: certbot renew --cert-name, never every
 * certificate) or gets it again with other names or another method
 * (`reqad ssl certbot-update <domain>`: HTTP-01 through the web server or
 * DNS-01 through the DNS provider, which allows wildcards), both in the unit
 * reqad-certbot-<name>, certbot's lines shown as they come
 * (ssl_certbot_out_file).
 * A lineage certbot renews without an installer (DNS-01 through the manual
 * hook: wildcards) is not reloaded into the web server by certbot itself, so
 * both paths reload the front web server after such a renewal.
 */

/* A certbot lineage name (what --cert-name takes). */
function ssl_certbot_name_ok($name) {
	return is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/D', $name) && strpos($name, '..') === false;
}

/* The lineage of a certificate file in /etc/letsencrypt/live/<name>/ ('' = not certbot's). */
function ssl_certbot_name_of_file($file) {
	return preg_match('~^/etc/letsencrypt/(?:live|archive)/([^/]+)/~', (string)$file, $m) && ssl_certbot_name_ok($m[1]) ? $m[1] : '';
}

/* certbot still renews the lineage (its renewal entry is there). */
function ssl_certbot_renewable($name) {
	if (!ssl_certbot_name_ok($name))
		return false;
	$f = '/etc/letsencrypt/renewal/'.$name.'.conf';
	if ((function_exists('posix_geteuid') && posix_geteuid() === 0) || is_readable(dirname($f)))
		return is_file($f);
	return trim((string)shell_exec('sudo -n test -f '.escapeshellarg($f).' && echo y')) === 'y';
}

function ssl_certbot_state() {
	$s = json_decode((string)setting_get('ssl-certbot', ''), true);
	return is_array($s) ? $s : array();
}

/* Keep $rec (t, result, why, log, by) as the last attempt for $name; with
   $run, the outcome of a renewal asked by hand (t, ok, message). */
function ssl_certbot_note($name, ?array $rec, ?array $run = null) {
	$s = ssl_certbot_state();
	$e = $s[$name] ?? array();
	if ($rec) {
		$rec['log'] = array_slice(array_values($rec['log'] ?? array()), -80);
		$e = array_merge(array_diff_key($e, array_flip(array('t', 'result', 'why', 'log', 'by'))), $rec);
	}
	if ($run)
		$e['run'] = $run;
	$s[$name] = $e;
	/* lineages certbot no longer has (not $name itself: a first certificate
	   that failed has no lineage, and the panel still reads how it went) */
	if (function_exists('posix_geteuid') && posix_geteuid() === 0)
		foreach (array_keys($s) as $n)
			if ($n !== $name && !ssl_certbot_renewable($n))
				unset($s[$n]);
	setting_put('ssl-certbot', $s ? json_encode($s, JSON_UNESCAPED_SLASHES) : '');
}

/*
 * What `certbot renew` output says per lineage. $lines: array of
 * array(time, text) in order (one or more runs). Returns name =>
 * array(t, result: renewed | failed | not_due, why, log). A later run of the
 * same lineage wins. Dry runs are left out.
 */
function ssl_certbot_parse(array $lines) {
	$out = array();
	$name = '';
	$block = array();
	$t = 0;
	$close = function () use (&$out, &$name, &$block, &$t) {
		if ($name === '')
			return;
		$text = implode("\n", $block);
		$r = array('t' => $t, 'result' => '', 'why' => '', 'log' => $block);
		if (stripos($text, 'Simulating') !== false || stripos($text, 'dry run') !== false)
			$r = null;
		elseif (stripos($text, 'not yet due') !== false)
			$r['result'] = 'not_due';
		elseif (preg_match('/Failed to renew certificate|is broken|could not be renewed|Traceback|An unexpected error/i', $text)) {
			$r['result'] = 'failed';
			$r['why'] = ssl_certbot_why($block, 1);
			/* our DNS-01 hook says where the TXT record did not show: clearer than the CA's "no TXT record" */
			if (preg_match('/^\s*certbot_dns_hook:\s*(.+)$/mi', $text, $m))
				$r['why'] = trim($m[1]);
		} elseif (stripos($text, 'Renewing an existing') !== false)
			$r['result'] = 'renewed';
		else
			$r = null;
		if ($r)
			$out[$name] = $r;
		$name = '';
		$block = array();
	};
	foreach ($lines as $l) {
		list($lt, $text) = $l;
		$text = rtrim((string)$text);
		if (preg_match('~^Processing /etc/letsencrypt/renewal/(.+)\.conf$~', $text, $m)) {
			$close();
			$name = ssl_certbot_name_ok($m[1]) ? $m[1] : '';
			$t = (int)$lt;
			continue;
		}
		if ($name === '')
			continue;
		/* the run's summary starts: the block is over */
		if (preg_match('/^(The following (certificates|renewals)|Congratulations|All renewals|No renewals were attempted|\d+ renew failure|\*\* DRY RUN)/i', $text)) {
			$close();
			continue;
		}
		if ($text === '' || preg_match('/^(- )+-?$/', $text) || stripos($text, 'Saving debug log') === 0)
			continue;
		$block[] = $text;
		$t = max($t, (int)$lt);
	}
	$close();
	return $out;
}

/* Reload the front web server when a renewed lineage has no installer
   (`certbot renew` reloaded the others itself). $always: after `certbot
   certonly`, which never runs the installer, so even a lineage with one
   (installer = nginx, left from its first install) needs the reload. */
function ssl_certbot_reload_after(array $names, $always = false) {
	global $ini;
	foreach ($names as $n) {
		$conf = (string)@file_get_contents('/etc/letsencrypt/renewal/'.$n.'.conf');
		if ($always || !preg_match('/^\s*installer\s*=\s*(nginx|apache)\s*$/m', $conf)) {
			$ws = web_server(web_front($ini));
			exec($ws['test'].' >/dev/null 2>&1 && systemctl reload '.escapeshellarg($ws['service']).' 2>&1');
			return;
		}
	}
}

/*
 * After a run of certbot-renew.service (its ExecStopPost; root): read the
 * run's lines from the journal and note each lineage it tried. Without
 * INVOCATION_ID in the environment (by hand, the update script) every run the
 * journal still has. Returns name => result.
 */
function ssl_certbot_record() {
	$inv = (string)getenv('INVOCATION_ID');
	$sel = preg_match('/^[0-9a-f]{32}$/', $inv) ? '_SYSTEMD_INVOCATION_ID='.$inv : '-u certbot-renew.service';
	$lines = array();
	for ($try = 0; $try < 5; $try++) {
		shell_exec('journalctl --sync >/dev/null 2>&1');
		$lines = array();
		$raw = (string)shell_exec('journalctl --no-pager -q -o short-unix -t certbot '.$sel.' 2>/dev/null');
		foreach (explode("\n", $raw) as $l)
			if (preg_match('/^(\d+)(?:\.\d+)?\s+\S+\s+certbot\[\d+\]:\s?(.*)$/', $l, $m))
				$lines[] = array((int)$m[1], $m[2]);
		/* this run's summary is there (stdout reaches the journal a moment after certbot ends) */
		if ($sel[0] !== '_' || preg_match('/renew failure|Congratulations|No renewals were attempted|not due for renewal yet|could not be renewed/i', implode("\n", array_column($lines, 1))))
			break;
		usleep(500000);
	}
	$res = array();
	$renewed = array();
	foreach (ssl_certbot_parse($lines) as $name => $r) {
		$res[$name] = $r['result'];
		if ($r['result'] === 'not_due')
			continue;
		$old = ssl_certbot_state()[$name] ?? array();
		if ((int)($old['t'] ?? 0) > $r['t'])
			continue;	// a newer attempt by hand
		ssl_certbot_note($name, array('t' => $r['t'], 'result' => $r['result'], 'why' => $r['why'], 'log' => $r['log'], 'by' => 'timer'));
		if ($r['result'] === 'renewed')
			$renewed[] = $name;
		elseif ($sel[0] === '_')
			route_log("certbot renew $name failed: ".$r['why']);
	}
	if ($renewed && $sel[0] === '_')
		ssl_certbot_reload_after($renewed);
	return $res;
}


/*
 * Renew one certbot lineage now (root; `reqad ssl certbot-renew`, which the
 * panel starts as unit reqad-certbot-<name>). Without force only when
 * certbot says it is due (fewer than 30 days left, or expired). The attempt
 * is noted like the timer's; another certbot running is only reported.
 * $o: force (renew now even when not due), run (the panel's id of this run:
 * certbot's lines go to ssl_certbot_out_file() as they come, and the
 * outcome is noted with it), echo (print the lines as they come).
 */
function ssl_certbot_renew($name, array $o = array()) {
	$run = ssl_certbot_run_id($o['run'] ?? '');
	$finish = function ($ok, $msg, ?array $rec = null) use ($name, $run) {
		ssl_certbot_note($name, $rec, array('t' => $rec ? (int)$rec['t'] : time(), 'ok' => $ok, 'message' => $msg, 'id' => $run));
		return $ok ? result_ok($msg) : result_error($msg);
	};
	if (!ssl_certbot_renewable($name))
		return result_error("certbot has no certificate named '$name' to renew.");
	list($out, $rc) = ssl_certbot_exec('timeout 900 certbot renew --non-interactive --no-random-sleep-on-renew'
	                                   .(!empty($o['force']) ? ' --force-renewal' : '').' --cert-name '.escapeshellarg($name),
	                                   $name, $run, !empty($o['echo']));
	$now = time();
	$p = ssl_certbot_parse(array_map(function ($l) use ($now) { return array($now, $l); }, $out))[$name] ?? null;
	$text = implode("\n", $out);
	route_log("certbot renew $name by hand: ".($p['result'] ?? "rc $rc"));
	if (stripos($text, 'Another instance of Certbot') !== false)
		return $finish(false, 'Another certbot is running right now (perhaps the automatic renewal). Try again in a few minutes.');
	if ((int)$rc === 124)
		return $finish(false, 'certbot took longer than 15 minutes and was stopped.', array('t' => $now, 'result' => 'failed', 'by' => 'hand',
		               'why' => 'certbot took longer than 15 minutes and was stopped.', 'log' => array_slice($out, -60)));
	if ($p && $p['result'] === 'not_due')
		return $finish(false, 'certbot says it is not due yet: it renews certificates 30 days before they expire.');
	if ($p && $p['result'] === 'renewed' && (int)$rc === 0) {
		ssl_certbot_reload_after(array($name));
		return $finish(true, "Certificate $name renewed.", array('t' => $now, 'result' => 'renewed', 'why' => '', 'log' => $p['log'], 'by' => 'hand'));
	}
	$why = $p && $p['why'] !== '' ? $p['why'] : ssl_certbot_why($out, $rc);
	return $finish(false, "Renewal failed: $why", array('t' => $now, 'result' => 'failed', 'why' => $why, 'by' => 'hand',
	               'log' => $p ? $p['log'] : array_slice($out, -60)));
}

/*
 * Get $domain's certificate again with another way of checking it or other
 * names (root; `reqad ssl certbot-update`, unit reqad-certbot-<lineage>):
 * certbot certonly --cert-name <lineage> --force-renewal, so the files stay
 * where the site's vhost points and the renewal entry takes the new method
 * (certonly never touches a vhost; the entry keeps the installer it had, and
 * without one Reqad reloads the web server after renewals:
 * ssl_certbot_reload_after). $method: http (the
 * front web server's certbot plugin) | dns (Reqad's DNS hook, the DNS
 * provider; wildcards). $o: run, echo as for ssl_certbot_renew().
 */
function ssl_certbot_update($domain, $method, $names, array $o = array()) {
	global $ini;
	$domain = strtolower(trim((string)$domain));
	$c = domain_cert_info($domain);
	$name = $c ? ssl_certbot_name_of_file($c['_file'] ?? '') : '';
	if ($name === '' || !ssl_certbot_renewable($name))
		return result_error("certbot does not keep the certificate of $domain, so it cannot be changed here. Use Add or replace.");
	$run = ssl_certbot_run_id($o['run'] ?? '');
	$finish = function ($ok, $msg, ?array $rec = null) use ($name, $run) {
		ssl_certbot_note($name, $rec, array('t' => $rec ? (int)$rec['t'] : time(), 'ok' => $ok, 'message' => $msg, 'id' => $run));
		return $ok ? result_ok($msg) : result_error($msg);
	};
	$chk = ssl_certbot_check($domain, $method, $names);
	if (!$chk['can'])
		return $finish(false, ssl_certbot_check_error($chk));
	$names = $chk['names'];
	$hook = 'php '._PATH.'/scripts/certbot_dns_hook.php ';
	$how = $method === 'dns'
		? ' --manual --preferred-challenges dns --manual-auth-hook '.escapeshellarg($hook.'auth').' --manual-cleanup-hook '.escapeshellarg($hook.'cleanup')
		: ' --'.web_server(web_front($ini))['certbot'];
	$cmd = 'timeout 900 certbot certonly --non-interactive --agree-tos --force-renewal --cert-name '.escapeshellarg($name).$how;
	foreach ($names as $n)
		$cmd .= ' -d '.escapeshellarg($n);
	route_log("certbot $name: new certificate for ".implode(',', $names)." ($method), asked by hand");
	list($out, $rc) = ssl_certbot_exec($cmd, $name, $run, !empty($o['echo']));
	$now = time();
	$text = implode("\n", $out);
	if (stripos($text, 'Another instance of Certbot') !== false)
		return $finish(false, 'Another certbot is running right now (perhaps the automatic renewal). Try again in a few minutes.');
	if ((int)$rc === 0) {
		ssl_certbot_reload_after(array($name), true);	// certonly: nothing reloaded the web server
		if (preg_grep('/^mail\./', $names))
			shell_exec(_PATH.'/scripts/update_email_sni >/dev/null 2>&1');
		$t = ssl_certbot_target($domain);
		if ($t['account'] !== '')
			plugin_hook('ssl.issued', array('account' => $t['account'], 'domain' => $domain, 'names' => $names));
		return $finish(true, 'New certificate for '.implode(', ', $names).' ('.($method === 'dns' ? 'checked through DNS' : 'checked through the web server')
		               .'). certbot renews it the same way from now on.',
		               array('t' => $now, 'result' => 'renewed', 'why' => '', 'log' => array_slice($out, -60), 'by' => 'hand'));
	}
	$why = (int)$rc === 124 ? 'certbot took longer than 15 minutes and was stopped.' : (ssl_certbot_hook_why($out) ?: ssl_certbot_why($out, $rc));
	return $finish(false, "The certificate was not issued: $why", array('t' => $now, 'result' => 'failed', 'why' => $why, 'by' => 'hand',
	               'log' => array_slice($out, -60)));
}

/* What Reqad's DNS hook said went wrong ('' = nothing). */
function ssl_certbot_hook_why(array $out) {
	$why = '';
	foreach ($out as $l)
		if (preg_match('/certbot_dns_hook:\s*(.+)$/', $l, $m))
			$why = trim($m[1]);
	return $why;
}

/* A run id the panel made (16 hex), '' otherwise. */
function ssl_certbot_run_id($v) {
	return is_string($v) && preg_match('/^[0-9a-f]{16}$/D', $v) ? $v : '';
}

/* Where a run started from the panel writes certbot's lines as they come
   (root:reqad 0640, first line "# run <id> <started>"); the page shows it. */
function ssl_certbot_out_file($name) {
	return '/var/lib/reqad/certbot/'.$name.'.out';
}

/* Run a certbot command line (root) and give back array(lines, exit code).
   With $name and $run each line also goes to ssl_certbot_out_file() at once;
   with $echo it is printed. */
function ssl_certbot_exec($cmd, $name = '', $run = '', $echo = false) {
	$fh = null;
	if ($name !== '' && $run !== '' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
		$f = ssl_certbot_out_file($name);
		$dir = dirname($f);
		if (!is_dir($dir))
			@mkdir($dir, 0750, true);
		@chgrp($dir, 'reqad');
		@chmod($dir, 0750);
		@unlink($f);	// a new file, never through something put in its place
		$fh = @fopen($f, 'x');
		if ($fh) {
			@chgrp($f, 'reqad');
			@chmod($f, 0640);
			fwrite($fh, '# run '.$run.' '.time()."\n");
			fflush($fh);
		}
	}
	$out = array();
	$p = proc_open('env PYTHONUNBUFFERED=1 '.$cmd.' 2>&1', array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w')), $pipes);
	if (!is_resource($p)) {
		if ($fh)
			fclose($fh);
		return array(array('certbot could not be started.'), 1);
	}
	while (($l = fgets($pipes[1])) !== false) {
		$l = rtrim($l, "\r\n");
		$out[] = $l;
		if ($fh) {
			fwrite($fh, $l."\n");
			fflush($fh);
		}
		if ($echo)
			echo $l."\n";
	}
	fclose($pipes[1]);
	$rc = proc_close($p);
	if ($fh)
		fclose($fh);
	return array($out, (int)$rc);
}

/* The lines a panel run has written since $offset: text, offset (the next
   one), running, done (its outcome is noted: run = {t, ok, message, id}). */
function ssl_certbot_output($name, $run, $offset = 0) {
	$f = ssl_certbot_out_file($name);
	$text = is_readable($f) ? (string)@file_get_contents($f) : (string)shell_exec('sudo -n cat '.escapeshellarg($f).' 2>/dev/null');
	$nl = strpos($text, "\n");
	$mine = $run !== '' && $nl !== false && preg_match('/^# run ([0-9a-f]{16}) (\d+)$/', substr($text, 0, $nl), $m) && $m[1] === $run;
	$body = $mine ? substr($text, $nl + 1) : '';
	$offset = max(0, min((int)$offset, strlen($body)));
	$running = ssl_certbot_renew_running($name);
	$st = ssl_certbot_state()[$name]['run'] ?? null;
	$done = !$running && is_array($st) && ($st['id'] ?? '') === $run;
	return array('text' => (string)substr($body, $offset), 'offset' => strlen($body), 'running' => $running, 'done' => $done,
	             'run' => $done ? $st : null, 'started' => $mine ? (int)$m[2] : 0);
}

/* The id of the panel run of $name now writing its output ('' = none). */
function ssl_certbot_current_run($name) {
	$f = ssl_certbot_out_file($name);
	$h = is_readable($f) ? (string)@file_get_contents($f, false, null, 0, 64) : (string)shell_exec('sudo -n head -c 64 '.escapeshellarg($f).' 2>/dev/null');
	return preg_match('/^# run ([0-9a-f]{16}) /', $h, $m) ? $m[1] : '';
}

function ssl_certbot_unit($name) {
	return 'reqad-certbot-'.$name;
}

/* certbot is working on $name for the panel (unit reqad-certbot-<name>). */
function ssl_certbot_renew_running($name) {
	$s = trim((string)shell_exec('systemctl is-active '.escapeshellarg(ssl_certbot_unit($name).'.service').' 2>/dev/null'));
	return in_array($s, array('active', 'activating', 'deactivating'), true);
}

/* Start `reqad ssl <$args> --run=<id>` in the unit of $name (the panel);
   data: run (the id to follow with ssl_certbot_output()). */
function ssl_certbot_job_start($name, $args, $what) {
	if (ssl_certbot_renew_running($name))
		return result_error('certbot is already working on this certificate.');
	$run = bin2hex(random_bytes(8));
	exec(server_sudo().'systemd-run --quiet --collect --unit='.escapeshellarg(ssl_certbot_unit($name))
	     .' --description='.escapeshellarg('Reqad certbot: '.$what).' -p RuntimeMaxSec=1200'
	     .' -- '._PATH.'/bin/reqad ssl '.$args.' --run='.$run.' --quiet 2>&1', $out, $rc);
	if ($rc !== 0)
		return result_error('certbot could not be started: '.trim(implode(' ', $out)));
	route_log("certbot $name: $what, started by hand");
	return result_ok('Started.', array('run' => $run, 'started' => time(), 'lineage' => $name));
}

/* Renew $name now in the background; $force: even when not due. */
function ssl_certbot_renew_start($name, $force = false) {
	if (!ssl_certbot_renewable($name))
		return result_error("certbot has no certificate named '$name' to renew.");
	return ssl_certbot_job_start($name, 'certbot-renew '.escapeshellarg($name).($force ? ' --force' : ''), 'renewal of '.$name);
}

/* ssl_certbot_update() in the background, after the same checks. */
function ssl_certbot_update_start($domain, $method, $names) {
	$domain = strtolower(trim((string)$domain));
	$c = domain_cert_info($domain);
	$name = $c ? ssl_certbot_name_of_file($c['_file'] ?? '') : '';
	if ($name === '' || !ssl_certbot_renewable($name))
		return result_error("certbot does not keep the certificate of $domain, so it cannot be changed here. Use Add or replace.");
	$chk = ssl_certbot_check($domain, $method, $names);
	if (!$chk['can'])
		return result_error(ssl_certbot_check_error($chk), $chk);
	return ssl_certbot_job_start($name, 'certbot-update '.escapeshellarg($domain).' --method='.escapeshellarg($method)
	                             .' --names='.escapeshellarg(implode(',', $chk['names'])), 'new certificate for '.$domain);
}

/* ---- A first certificate from certbot -------------------------------------
   For a site certbot keeps no certificate of yet (self-signed, none, expired,
   or a free one from elsewhere): `certbot certonly --cert-name <domain>`
   (no installer: certbot never edits a vhost), then the site's front vhost
   names /etc/letsencrypt/live/<domain>/ (ssl_vhost_cert_set()). certbot
   renews it the same way from then on, and Reqad reloads the web server
   after each renewal (ssl_certbot_reload_after: no installer). With method
   dns the domain need not point here yet (2087's Add or replace > Let's
   Encrypt > DNS, `reqad ssl certbot-new`). The web-server way of the same
   dialog still runs certbot with its installer (modules/update_ssl.php). */

/* '' when $domain may get its first certificate from certbot, else why not. */
function ssl_certbot_new_error($domain) {
	global $db, $ini;
	$domain = strtolower(trim((string)$domain));
	if (!valid_domain($domain) || !ssl_certbot_name_ok($domain) || !ssl_domain_exists($db, $ini, $domain))
		return "$domain is not a site on this server.";
	$c = domain_cert($domain);
	if ($c && $c['lets_encrypt']) {
		$info = domain_cert_info($domain);
		$name = $info ? ssl_certbot_name_of_file($info['_file'] ?? '') : '';
		if ($name !== '' && ssl_certbot_renewable($name))
			return "certbot already keeps the certificate of $domain. Change it with Details on the SSL page (or 'reqad ssl certbot-update').";
	}
	if ($c && !$c['expired'] && ssl_renew_kind($c) === 'manual' && empty($c['keep']))
		return "$domain is served with a bought certificate ({$c['issuer']}) that is still valid; it is not replaced with Let's Encrypt.";
	$owner = scope_domain_owner($domain);
	if ($owner !== '' && ($e = ssl_free_error($owner)) !== '')
		return $e;
	$vhost = web_vhost_path($domain, web_front($ini));
	if (!preg_match('/^[ \t]*(?:ssl_certificate|SSLCertificateFile)[ \t]/m', (string)shell_exec(server_sudo().'cat '.escapeshellarg($vhost).' 2>/dev/null')))
		return "The vhost of $domain ($vhost) has no https part to put a certificate in.";
	return '';
}

/* What a first certificate for $domain would hold with $method: every name
   the site answers for (domain, www., aliases; wildcards only with dns) that
   can be checked that way - the domain itself must. Returns names, left
   (name => why it is left out), items (ssl_certbot_check()'s, of the names
   kept), errors, warnings, can. */
function ssl_certbot_new_plan($domain, $method) {
	$domain = strtolower(trim((string)$domain));
	$e = ssl_certbot_new_error($domain);
	$t = ssl_certbot_target($domain);
	$want = array_values(array_filter($t['serves'], function ($n) use ($method) { return $method === 'dns' || substr($n, 0, 2) !== '*.'; }));
	$chk = ssl_certbot_check($domain, $method, $want);
	$names = $left = array();
	foreach ($chk['names'] as $n) {
		$it = $chk['items'][$n] ?? array('level' => 'ok', 'notes' => array());
		if ($it['level'] === 'error' && $n !== $t['domain'])
			$left[$n] = implode(' ', $it['notes']);
		else
			$names[] = $n;
	}
	$errors = $e !== '' ? array($e) : $chk['errors'];
	$can = !$errors && ($chk['items'][$t['domain']]['level'] ?? 'ok') !== 'error';
	return array('names' => $names, 'left' => $left, 'items' => array_intersect_key($chk['items'], array_flip($names)),
	             'errors' => $errors, 'warnings' => $chk['warnings'], 'can' => $can, 'method' => $method);
}

/* Point the certificate lines of $domain's front vhost at $crt / $key
   (tested, put back when the web server refuses it; reloaded). '' or why not. */
function ssl_vhost_cert_set($domain, $crt, $key) {
	global $ini;
	$server = web_front($ini);
	$ws = web_server($server);
	$vhost = web_vhost_path($domain, $server);
	$sudo = server_sudo();
	$conf = (string)shell_exec($sudo.'cat '.escapeshellarg($vhost).' 2>/dev/null');
	if ($conf === '')
		return "$domain has no vhost here ($vhost).";
	if ($server === 'httpd') {
		$new = preg_replace('/^([ \t]*SSLCertificateFile[ \t]+)\S+[ \t]*$/m', '${1}'.$crt, $conf);
		$new = preg_replace('/^([ \t]*SSLCertificateKeyFile[ \t]+)\S+[ \t]*$/m', '${1}'.$key, $new);
		$new = preg_replace('/^[ \t]*SSLCertificateChainFile[ \t][^\n]*\n/m', '', $new);	// fullchain.pem holds the chain
	} else {
		$new = preg_replace('/^([ \t]*ssl_certificate[ \t]+)[^;\n]+;/m', '${1}'.$crt.';', $conf);
		$new = preg_replace('/^([ \t]*ssl_certificate_key[ \t]+)[^;\n]+;/m', '${1}'.$key.';', $new);
	}
	if (!is_string($new) || ($new === $conf && strpos($conf, $crt) === false))
		return "The vhost of $domain names no certificate to replace.";
	if ($new !== $conf) {
		shell_with_stdin($sudo.'tee '.escapeshellarg($vhost).' > /dev/null', $new);
		exec($sudo.$ws['test'].' 2>&1', $out, $rc);
		if ($rc !== 0) {
			shell_with_stdin($sudo.'tee '.escapeshellarg($vhost).' > /dev/null', $conf);
			return $ws['label'].' refused the change: '.trim(implode(' ', array_slice($out, -2)));
		}
	}
	exec($sudo.'systemctl reload '.escapeshellarg($ws['service']).' 2>&1');
	return '';
}

/* Get $domain its first certificate from certbot (root; unit
   reqad-certbot-<domain> from the panel). $method http | dns; $names as for
   ssl_certbot_check() (none: ssl_certbot_new_plan()'s). $o: run, echo as
   for ssl_certbot_renew(). */
function ssl_certbot_new($domain, $method, $names, array $o = array()) {
	global $ini;
	$domain = strtolower(trim((string)$domain));
	$run = ssl_certbot_run_id($o['run'] ?? '');
	/* noted under the domain's name: what certbot did, and for the panel (a run id) how it went */
	$finish = function ($ok, $msg, ?array $rec = null) use ($domain, $run) {
		if ($rec || $run !== '')
			ssl_certbot_note($domain, $rec, $run !== '' ? array('t' => $rec ? (int)$rec['t'] : time(), 'ok' => $ok, 'message' => $msg, 'id' => $run) : null);
		return $ok ? result_ok($msg) : result_error($msg);
	};
	/* never noted: the name may be a lineage of certbot's already, whose state this is not */
	if (($e = ssl_certbot_new_error($domain)) !== '')
		return result_error($e);
	$names = ssl_certbot_names($names) ?: ssl_certbot_new_plan($domain, $method)['names'];
	$chk = ssl_certbot_check($domain, $method, $names);
	if (!$chk['can'])
		return $finish(false, ssl_certbot_check_error($chk));
	$names = $chk['names'];
	$hook = 'php '._PATH.'/scripts/certbot_dns_hook.php ';
	$how = $method === 'dns'
		? ' --manual --preferred-challenges dns --manual-auth-hook '.escapeshellarg($hook.'auth').' --manual-cleanup-hook '.escapeshellarg($hook.'cleanup')
		: ' --'.web_server(web_front($ini))['certbot'];
	/* a lineage of that name left from before (the vhost does not use it): get it again, with this method */
	$cmd = 'timeout 900 certbot certonly --non-interactive --agree-tos --cert-name '.escapeshellarg($domain).$how
	      .(ssl_certbot_renewable($domain) ? ' --force-renewal' : '');
	foreach ($names as $n)
		$cmd .= ' -d '.escapeshellarg($n);
	route_log("certbot $domain: first certificate for ".implode(',', $names)." ($method), asked by hand");
	list($out, $rc) = ssl_certbot_exec($cmd, $domain, $run, !empty($o['echo']));
	$now = time();
	$text = implode("\n", $out);
	if (stripos($text, 'Another instance of Certbot') !== false)
		return $finish(false, 'Another certbot is running right now (perhaps the automatic renewal). Try again in a few minutes.');
	$live = '/etc/letsencrypt/live/'.$domain.'/';
	if ((int)$rc === 0 && is_file($live.'fullchain.pem') && is_file($live.'privkey.pem')) {
		$e = ssl_vhost_cert_set($domain, $live.'fullchain.pem', $live.'privkey.pem');
		if ($e !== '')
			return $finish(false, "Let's Encrypt issued the certificate ($live), but it could not be put in the site: $e",
			               array('t' => $now, 'result' => 'failed', 'why' => $e, 'by' => 'hand', 'log' => array_slice($out, -60)));
		shell_exec(_PATH.'/scripts/update_email_sni >/dev/null 2>&1');
		$t = ssl_certbot_target($domain);
		if ($t['account'] !== '')
			plugin_hook('ssl.issued', array('account' => $t['account'], 'domain' => $domain, 'names' => $names));
		return $finish(true, 'Certificate installed for '.implode(', ', $names).' ('.($method === 'dns' ? 'checked through DNS' : 'checked through the web server')
		               .'). certbot renews it the same way from now on.',
		               array('t' => $now, 'result' => 'renewed', 'why' => '', 'log' => array_slice($out, -60), 'by' => 'hand'));
	}
	$why = (int)$rc === 124 ? 'certbot took longer than 15 minutes and was stopped.'
	     : ((int)$rc === 0 ? "certbot did not leave the certificate files in $live." : (ssl_certbot_hook_why($out) ?: ssl_certbot_why($out, $rc)));
	return $finish(false, "The certificate was not issued: $why", array('t' => $now, 'result' => 'failed', 'why' => $why, 'by' => 'hand',
	               'log' => array_slice($out, -60)));
}

/* ssl_certbot_new() in the background, after the same checks. */
function ssl_certbot_new_start($domain, $method, $names) {
	$domain = strtolower(trim((string)$domain));
	if (($e = ssl_certbot_new_error($domain)) !== '')
		return result_error($e);
	$chk = ssl_certbot_check($domain, $method, $names);
	if (!$chk['can'])
		return result_error(ssl_certbot_check_error($chk), $chk);
	return ssl_certbot_job_start($domain, 'certbot-new '.escapeshellarg($domain).' --method='.escapeshellarg($method)
	                             .' --names='.escapeshellarg(implode(',', $chk['names'])), 'first certificate for '.$domain);
}

/* How certbot checks the names of $name, from its renewal entry: method
   http (the web server's plugin) | dns (Reqad's DNS hook) | other, plus
   its authenticator and installer ('' = none). */
function ssl_certbot_conf($name) {
	$f = '/etc/letsencrypt/renewal/'.$name.'.conf';
	$c = !ssl_certbot_name_ok($name) ? '' : (is_readable($f) ? (string)@file_get_contents($f) : (string)shell_exec('sudo -n cat '.escapeshellarg($f).' 2>/dev/null'));
	$get = function ($k) use ($c) { return preg_match('/^\s*'.$k.'\s*=\s*(.*?)\s*$/m', $c, $m) ? $m[1] : ''; };
	$auth = $get('authenticator');
	$inst = $get('installer');
	$method = in_array($auth, array('nginx', 'apache'), true) ? 'http'
	        : ($auth === 'manual' && strpos($get('manual_auth_hook'), 'certbot_dns_hook.php') !== false ? 'dns' : 'other');
	return array('method' => $method, 'authenticator' => $auth, 'installer' => $inst === 'None' ? '' : $inst);
}

/* A site of the SSL page: its account ('' = the server's hostname), the
   names it answers for (domain, www., aliases), the domains names on its
   certificate may be (or be under) and the names to offer. */
function ssl_certbot_target($domain) {
	global $db, $ini;
	$domain = strtolower(trim((string)$domain));
	$a = account_get($db, '', $domain);
	$account = $a ? (string)$a['user'] : '';
	if ($account === '') {
		$ad = addon_domain_list($ini);
		$account = (string)($ad[$domain]['user'] ?? '');
	}
	$site = $account !== '' ? domain_site($account, $domain) : null;
	$serves = $bases = $offer = array($domain);
	if ($site) {
		if (!empty($site['www']))
			$serves[] = 'www.'.$domain;
		foreach ((array)($site['aliases'] ?? array()) as $al) {
			$al = strtolower((string)$al);
			$serves[] = $al;
			if (substr($al, 0, 2) !== '*.')
				$bases[] = $al;
		}
		list($n, $w) = domain_site_cert_names($account, $site);
		$offer = array_merge($n, $w);
	}
	return array('domain' => $domain, 'account' => $account, 'serves' => array_values(array_unique($serves)),
	             'bases' => array_values(array_unique($bases)), 'offer' => array_values(array_unique($offer)));
}

/* Names as typed: lower case, no final dot, each once. */
function ssl_certbot_names($names) {
	$out = array();
	foreach ((array)$names as $n) {
		$n = strtolower(rtrim(trim((string)$n), '.'));
		if ($n !== '' && !in_array($n, $out, true))
			$out[] = $n;
	}
	return $out;
}

/* How the panel names a DNS provider. */
function ssl_certbot_dns_label($prov) {
	return array('powerdns' => 'PowerDNS', 'cloudflare' => 'Cloudflare', 'cpanel' => 'cPanel DNS')[$prov] ?? (string)$prov;
}

/* Why Let's Encrypt may not see a TXT record written at the provider for
   names in $zone: its name servers are not the provider's ('' = fine, or
   nothing to compare with). */
function ssl_certbot_ns_note($zone, $prov, $label) {
	$canon = function ($h) { return strtolower(rtrim(trim((string)$h), '.')); };
	$ns = array_values(array_filter(array_map($canon, explode("\n", (string)shell_exec('dig +short +time=2 +tries=1 NS '.escapeshellarg($zone).' 2>/dev/null')))));
	$ns = array_values(array_filter($ns, function ($h) { return valid_domain($h); }));
	if (!$ns)
		return "No name servers answer for $zone. Check its DNS settings.";
	$exp = array();
	if ($prov === 'cloudflare')
		$mine = array_filter($ns, function ($h) { return substr($h, -18) === '.ns.cloudflare.com'; });
	elseif ($prov === 'powerdns' && function_exists('dns_expected_nameservers') && ($exp = array_map($canon, dns_expected_nameservers($zone))))
		$mine = array_intersect($ns, $exp);
	else
		return '';
	if ($mine)
		return '';
	return "$zone uses the name servers ".implode(', ', $ns).($exp ? ', not '.implode(', ', $exp)." ($label)" : ", not $label's")
	      .". Check its DNS settings.";
}

/*
 * Can certbot get $domain's certificate for $names with $method (http |
 * dns)? Names: the domain itself (always), names under it or under one of
 * the site's aliases; wildcards only with dns. http: every name must point
 * here. dns: the DNS provider must hold a zone for the name, and a warning
 * when the zone's name servers are not the provider's. Returns names,
 * method, items (name => {level: ok | info | warn | error, notes}), errors
 * and warnings (not about one name), can (nothing in the way).
 */
function ssl_certbot_check($domain, $method, $names) {
	global $db;
	$t = ssl_certbot_target($domain);
	$names = ssl_certbot_names($names);
	$errors = $warnings = array();
	$items = array();
	$add = function ($n, $level, $note) use (&$items) {
		static $rank = array('ok' => 0, 'info' => 1, 'warn' => 2, 'error' => 3);
		$i = $items[$n] ?? array('level' => 'ok', 'notes' => array());
		if ($rank[$level] > $rank[$i['level']])
			$i['level'] = $level;
		$i['notes'][] = $note;
		$items[$n] = $i;
	};
	$prov = dns_provider_load($db);
	if (!in_array($method, array('http', 'dns'), true))
		$errors[] = "Choose how Let's Encrypt checks the names.";
	if ($method === 'dns' && $prov === 'none')
		$errors[] = 'DNS validation writes a TXT record at the DNS provider, and none is set. Choose one in Settings > DNS Settings first.';
	if (!$names)
		$errors[] = 'Choose at least one name.';
	if (count($names) > 100)
		$errors[] = 'A certificate holds at most 100 names.';
	if ($names && !in_array($t['domain'], $names, true))
		$errors[] = $t['domain'].' itself has to stay on its certificate.';
	$http = $dns = array();
	foreach ($names as $n) {
		$wild = substr($n, 0, 2) === '*.';
		$base = $wild ? substr($n, 2) : $n;
		if (!valid_domain($base) || strpos($base, '*') !== false) {
			$add($n, 'error', 'This is not a valid name.');
			continue;
		}
		$under = false;
		foreach ($t['bases'] as $b)
			if ($base === $b || substr($base, -strlen($b) - 1) === '.'.$b)
				$under = true;
		if (!$under) {
			$add($n, 'error', 'Not a name of this site: only '.$t['domain'].', names under it and its aliases.');
			continue;
		}
		if ($wild && $method === 'http') {
			$add($n, 'error', 'A wildcard can only be checked through DNS.');
			continue;
		}
		if (!in_array($n, $t['serves'], true) && ($wild || !alias_is_covered($n, $t['serves'])))
			$add($n, 'info', $wild ? "This site answers for these names only with the alias $n (Accounts > Manage > Aliases)."
			                       : 'This site does not answer for this name (no alias), so visitors reach another site or none.');
		if ($method === 'http')
			$http[] = $n;
		else
			$dns[$n] = $base;
	}
	if ($http) {
		$p = domain_points($http, $t['account']);
		foreach ($http as $n) {
			$ips = $p[$n]['ips'] ?? array();
			if (!empty($p[$n]['here']))
				$add($n, 'ok', 'Points to this server.');
			else
				$add($n, 'error', $ips ? 'Points to '.implode(', ', $ips).', not to this server.' : 'Has no address in DNS.');
		}
	}
	if ($dns && $prov !== 'none' && function_exists('dns_rrset_get')) {
		$label = ssl_certbot_dns_label($prov);
		$zones = array();
		foreach ($dns as $n => $base) {
			if (dns_rrset_get('_acme-challenge.'.$base, 'TXT') === null) {
				$add($n, 'error', "$label has no zone holding $base, so the TXT record cannot be written.");
				continue;
			}
			/* the zone the provider holds for it, as certbot_dns_hook.php finds it */
			$pz = ssl_dns_provider()[2];
			$zone = is_array($pz) ? dns_zone_for($base, $pz) : '';
			if ($zone === '')
				$zone = implode('.', array_slice(explode('.', $base), -2));
			if (!isset($zones[$zone]))
				$zones[$zone] = ssl_certbot_ns_note($zone, $prov, $label);
			if ($zones[$zone] !== '') {
				$add($n, 'warn', "Written at $label, but the name servers differ (below).");
				$warnings[] = $zones[$zone];
			} else
				$add($n, 'ok', "Checked through $label.");
		}
	}
	$can = !$errors;
	foreach ($items as $i)
		if ($i['level'] === 'error')
			$can = false;
	return array('names' => $names, 'method' => $method, 'items' => $items, 'errors' => $errors,
	             'warnings' => array_values(array_unique($warnings)), 'can' => $can);
}

/* The first reason ssl_certbot_check() gave for refusing. */
function ssl_certbot_check_error(array $chk) {
	if ($chk['errors'])
		return $chk['errors'][0];
	foreach ($chk['items'] as $n => $i)
		if ($i['level'] === 'error')
			return $n.': '.implode(' ', $i['notes']);
	return '';
}

/* For a site's certificate: lineage, renewable, running, until, the last
   attempt (failed / renewed) and the last run asked from the panel. $c:
   domain_cert_info() when already read. */
function ssl_certbot_site($domain, $c = null) {
	$c = $c ?? domain_cert_info($domain);
	$name = $c ? ssl_certbot_name_of_file($c['_file'] ?? '') : '';
	$st = $name !== '' ? (ssl_certbot_state()[$name] ?? array()) : array();
	return array('lineage' => $name, 'renewable' => $name !== '' && ssl_certbot_renewable($name),
	             'running' => $name !== '' && ssl_certbot_renew_running($name),
	             'until' => $c ? (int)$c['validTo_time_t'] : 0,
	             'last' => isset($st['t']) ? array('t' => (int)$st['t'], 'result' => (string)$st['result'], 'why' => ssl_certbot_text((string)($st['why'] ?? '')),
	                                               'by' => (string)($st['by'] ?? ''), 'log' => $st['log'] ?? array()) : null,
	             'run' => isset($st['run']['message']) ? array('message' => ssl_certbot_text((string)$st['run']['message'])) + $st['run'] : ($st['run'] ?? null));
}

/* Reasons saved before the DNS hook's wording changed, said the new way. */
function ssl_certbot_text($s) {
	return str_replace(' Do these name servers serve the zone from the DNS provider set in DNS Settings?', " Check the domain's DNS settings.", $s);
}

/* The SSL page's Details dialog: ssl_certbot_site() plus the certificate
   (from, issuer, names), how certbot checks it (method, authenticator,
   installer), the names to offer, failed_now (the last attempt failed and
   no certificate came since), the DNS provider's name ('' = none), the web
   server and the id of the panel run now going on. */
function ssl_certbot_details($domain) {
	global $db, $ini;
	$c = domain_cert_info($domain);
	$s = ssl_certbot_site($domain, $c);
	$t = ssl_certbot_target($domain);
	$names = array();
	if ($c && preg_match_all('/DNS:([^,\s]+)/', (string)($c['extensions']['subjectAltName'] ?? ''), $m))
		$names = array_values(array_unique(array_map('strtolower', $m[1])));
	$conf = $s['lineage'] !== '' ? ssl_certbot_conf($s['lineage']) : array('method' => '', 'authenticator' => '', 'installer' => '');
	$from = $c ? (int)($c['validFrom_time_t'] ?? 0) : 0;
	$prov = dns_provider_load($db);
	return array_merge($s, $conf, array(
		'domain' => $t['domain'], 'account' => $t['account'], 'from' => $from, 'names' => $names, 'serves' => $t['serves'],
		'issuer' => $c ? trim((string)($c['issuer']['O'] ?? '').(isset($c['issuer']['CN']) ? ' ('.$c['issuer']['CN'].')' : '')) : '',
		'offer' => array_values(array_diff($t['offer'], $names)),
		'failed_now' => $s['last'] && $s['last']['result'] === 'failed' && $s['last']['t'] >= $from,
		'dns_provider' => $prov === 'none' ? '' : ssl_certbot_dns_label($prov),
		'web' => web_server(web_front($ini))['label'],
		'files' => $s['lineage'] !== '' ? '/etc/letsencrypt/live/'.$s['lineage'].'/' : '',
		'run_id' => $s['running'] ? ssl_certbot_current_run($s['lineage']) : '',
	));
}

/* The same dialog for a certificate certbot does not renew: installed by
   hand, copied by a transfer, bought. own (true), from, until, issuer, names,
   file, kind (ssl_renew_kind(), 'auto' only where the package gives free
   certificates), renew_days, tried (the last failed attempt to replace it:
   t, e; or null), warnings (names left out, a chain that leads nowhere). */
function ssl_own_details($domain) {
	$c = domain_cert_info($domain);
	if (!$c)
		return array('own' => false);
	$cert = domain_cert($domain);
	$owner = scope_domain_owner($domain);
	$kind = (string)$cert['renew'];
	if ($kind === 'auto' && ($owner === '' || ssl_free_error($owner) !== ''))
		$kind = 'manual';
	$first = function ($v) { return is_array($v) ? (string)reset($v) : (string)$v; };
	$o = $first($c['issuer']['O'] ?? '');
	$cn = $first($c['issuer']['CN'] ?? '');
	/* the certificate and its chain, which Apache may keep in a file of its own */
	$pem = (string)shell_exec(server_sudo().'cat '.escapeshellarg($c['_file']).' 2>/dev/null');
	$vhost = (string)shell_exec(server_sudo().'cat '.escapeshellarg('/etc/httpd/conf.d/'.$domain.'.conf').' 2>/dev/null');
	if (strpos($vhost, $c['_file']) !== false && preg_match('/^[ \t]*SSLCertificateChainFile[ \t]+"?([^"\s]+)/m', $vhost, $m))
		$pem .= "\n".shell_exec(server_sudo().'cat '.escapeshellarg($m[1]).' 2>/dev/null');
	$chk = ssl_custom_check($domain, $pem, null, array('force' => true));
	return array('own' => true, 'domain' => $domain, 'from' => (int)($c['validFrom_time_t'] ?? 0), 'until' => (int)$c['validTo_time_t'],
	             'issuer' => $o !== '' && $cn !== '' ? "$o ($cn)" : $o.$cn, 'names' => ssl_x509_names($c), 'file' => $c['_file'],
	             'kind' => $kind, 'renew_days' => ssl_renew_days(), 'tried' => $kind === 'auto' ? (ssl_renew_state()[$domain] ?? null) : null,
	             'warnings' => $chk['ok'] ? $chk['warnings'] : array());
}

/* For a row of the SSL page's list ($c from local_ssl_cert_info()):
   array(lineage, running | failed | ''); lineage '' = not certbot's. */
function ssl_certbot_row($c) {
	$name = is_array($c) ? ssl_certbot_name_of_file($c['_file'] ?? '') : '';
	if ($name === '' || !ssl_certbot_renewable($name))
		return array('', '');
	if (ssl_certbot_renew_running($name))
		return array($name, 'running');
	$e = ssl_certbot_state()[$name] ?? array();
	return array($name, ($e['result'] ?? '') === 'failed' && (int)($e['t'] ?? 0) >= (int)($c['validFrom_time_t'] ?? 0) ? 'failed' : '');
}

/* ---- Your own certificate ------------------------------------------------
 * A certificate got elsewhere, installed for a site (`reqad ssl install`, and
 * 2087's SSL page: Add or replace > Use your own): checked by
 * ssl_custom_check(), put in place by core's ssl_custom_install().
 * The setting ssl-keep (JSON domain => time) marks the sites whose own
 * certificate is renewed by someone else's system: ssl_renew_kind() then says
 * 'manual' also for a free issuer, so `reqad ssl renew` never replaces it.
 * The mark counts only while the site is served with such a file: a site
 * moved to certbot is certbot's.
 */
function ssl_keep_list() {
	$s = json_decode((string)setting_get('ssl-keep', ''), true);
	return is_array($s) ? $s : array();
}

function ssl_keep_set($domain, $on) {
	global $db, $ini;
	$domain = strtolower($domain);
	$old = $s = ssl_keep_list();
	if ($on)
		$s[$domain] = time();
	else
		unset($s[$domain]);
	if ($s === $old)
		return;
	$s = array_intersect_key($s, array_flip(ssl_domain_list($db, $ini)));	// sites gone since
	setting_put('ssl-keep', $s ? json_encode($s, JSON_UNESCAPED_SLASHES) : '');
}

/* The names a parsed certificate covers. */
function ssl_x509_names(array $p) {
	if (preg_match_all('/DNS:([^,\s]+)/', (string)($p['extensions']['subjectAltName'] ?? ''), $m))
		return array_values(array_unique(array_map('strtolower', $m[1])));
	$cn = $p['subject']['CN'] ?? '';
	$cn = is_array($cn) ? (string)reset($cn) : (string)$cn;
	return $cn !== '' ? array(strtolower($cn)) : array();
}

/* Does the PEM certificate $leaf lead to a certificate authority this server
   trusts, with the PEM certificates $chain in between? */
function ssl_chain_trusted($leaf, array $chain) {
	$bundle = '/etc/pki/tls/certs/ca-bundle.crt';
	if (!is_file($bundle))
		return true;
	if (!$chain)
		return @openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, array($bundle)) === true;
	$tmp = tempnam(sys_get_temp_dir(), 'reqad-chain');
	if ($tmp === false)
		return true;
	file_put_contents($tmp, implode('', $chain));
	$ok = @openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, array($bundle), $tmp) === true;
	unlink($tmp);
	return $ok;
}

/* The issuer's certificate, from the address the parsed certificate $p names
   (Authority Information Access): PEM or ''. */
function ssl_issuer_fetch(array $p) {
	if (!preg_match('~CA Issuers - URI:(https?://\S+)~i', (string)($p['extensions']['authorityInfoAccess'] ?? ''), $m))
		return '';
	$x = (string)shell_exec('curl -sfL --proto =http,https --proto-redir =http,https --max-time 10 --max-filesize 100000 '.escapeshellarg($m[1]).' 2>/dev/null');
	if ($x !== '' && strpos($x, '-----BEGIN') === false)
		$x = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($x), 64, "\n")."-----END CERTIFICATE-----\n";
	return @openssl_x509_export($x, $pem) ? $pem : '';
}

/*
 * Can the certificate $cert (PEM; its chain may follow, in any order) and the
 * private key $key (PEM, RSA or EC; null = not looked at yet) serve $domain?
 * $o: force (also when it does not name the domain), fetch (get a missing
 * intermediate certificate from its issuer).
 * data: cert (the site's certificate, then its chain in order), key, issuer,
 * until, names. Warnings: names left out, a chain that leads nowhere.
 */
function ssl_custom_check($domain, $cert, $key = null, array $o = array()) {
	global $db, $ini;
	$domain = strtolower(trim((string)$domain));
	if (!valid_domain($domain) || !ssl_domain_exists($db, $ini, $domain))
		return result_error("$domain is not a site on this server.");
	$pool = array();
	preg_match_all('/-----BEGIN (?:X509 |TRUSTED )?CERTIFICATE-----.*?-----END (?:X509 |TRUSTED )?CERTIFICATE-----/s', (string)$cert, $m);
	foreach ($m[0] as $pem)
		if (@openssl_x509_export($pem, $x))
			$pool[] = $x;
	if (!$pool || count($pool) !== count($m[0]))
		return result_error('The certificate could not be read: it must be in PEM form (-----BEGIN CERTIFICATE-----).');

	$at = 0;
	if ($key !== null) {
		if (preg_match('/-----BEGIN ENCRYPTED PRIVATE KEY-----|^Proc-Type:.*ENCRYPTED/m', (string)$key))
			return result_error('The private key is protected with a passphrase; the web server needs it without one.');
		if (!preg_match('/-----BEGIN ((?:RSA |EC )?)PRIVATE KEY-----.*?-----END \1PRIVATE KEY-----/s', (string)$key, $k)
		    || !@openssl_pkey_get_private($k[0]))
			return result_error('The private key could not be read: it must be in PEM form (-----BEGIN PRIVATE KEY-----).');
		$key = $k[0]."\n";
		$at = null;
		foreach ($pool as $i => $x)
			if (@openssl_x509_check_private_key($x, $key)) {
				$at = $i;
				break;
			}
		if ($at === null)
			return result_error('The private key does not belong to the certificate.');
	}
	$leaf = $pool[$at];
	unset($pool[$at]);
	$p = openssl_x509_parse($leaf);
	if (!is_array($p))
		return result_error('The certificate could not be read.');
	$until = (int)($p['validTo_time_t'] ?? 0);
	if ($until < time())
		return result_error('The certificate expired on '.date('Y-m-d', $until).'.');
	if ((int)($p['validFrom_time_t'] ?? 0) > time() + 300)
		return result_error('The certificate is valid only from '.date('Y-m-d H:i', (int)$p['validFrom_time_t']).'.');
	$names = ssl_x509_names($p);
	$warn = array();
	if (!domain_cert_covers($names, $domain)) {
		$e = "The certificate does not name $domain; it was issued for ".($names ? implode(', ', $names) : 'no domain').'.';
		if (empty($o['force']))
			return result_error($e);
		$warn[] = $e;
	}
	/* the site's other names; mail.<domain> gets its own (ssl_mail_run()) */
	$owner = scope_domain_owner($domain);
	if ($owner !== '' && ($site = domain_site($owner, $domain))) {
		list($want, $wild) = domain_site_cert_names($owner, $site);
		$miss = array();
		foreach (array_merge($want, $wild) as $n)
			if ($n !== $domain && $n !== 'mail.'.$domain && !domain_cert_covers($names, $n))
				$miss[] = $n;
		if ($miss)
			$warn[] = 'The certificate leaves out '.implode(', ', $miss).': browsers warn there.';
	}

	/* the chain, each certificate followed by its issuer's; the root stays out */
	$chain = array();
	$cur = $p;
	$cur_pem = $leaf;
	$fetches = 3;
	while (count($chain) < 10 && ($cur['issuer'] ?? null) != ($cur['subject'] ?? null)) {
		$next = '';
		foreach ($pool as $i => $x) {
			$xp = openssl_x509_parse($x);
			if (is_array($xp) && $xp['subject'] == $cur['issuer'] && openssl_x509_verify($cur_pem, $x) === 1) {
				$next = $x;
				unset($pool[$i]);
				break;
			}
		}
		if ($next === '') {
			if (empty($o['fetch']) || $fetches-- < 1 || ssl_chain_trusted($leaf, $chain) || ($next = ssl_issuer_fetch($cur)) === ''
			    || openssl_x509_verify($cur_pem, $next) !== 1)
				break;
			$xp = openssl_x509_parse($next);
		}
		if (!is_array($xp) || $xp['issuer'] == $xp['subject'])
			break;
		$chain[] = $next;
		$cur = $xp;
		$cur_pem = $next;
	}
	if (ssl_is_self_signed($p))
		$warn[] = 'The certificate is self-signed: browsers warn about it.';
	elseif (!ssl_chain_trusted($leaf, $chain))
		$warn[] = 'The certificate does not lead to a certificate authority this server trusts'.($chain ? '' : ' (no intermediate certificate came with it)').': browsers may refuse it.';
	$issuer = $p['issuer']['O'] ?? ($p['issuer']['CN'] ?? '');
	return result_ok("The certificate fits $domain.",
	                 array('domain' => $domain, 'cert' => $leaf.implode('', $chain), 'key' => $key,
	                       'issuer' => is_array($issuer) ? (string)reset($issuer) : (string)$issuer, 'until' => $until, 'names' => $names), $warn);
}

/*
 * Install a certificate got elsewhere for $domain (checked first, see
 * ssl_custom_check()), also for the domain's mail. $o: force; dry_run (only
 * check); keep: true = Reqad never replaces it, false = a free one may be
 * replaced with Let's Encrypt when it nears its end, null = as it was marked.
 */
function ssl_custom_site_install($domain, $cert, $key, array $o = array()) {
	$r = ssl_custom_check($domain, $cert, (string)$key, array('force' => !empty($o['force']), 'fetch' => true));
	if (!$r['ok'])
		return $r;
	$d = $r['data'];
	$domain = $d['domain'];
	$pub = array('domain' => $domain, 'issuer' => $d['issuer'], 'until' => $d['until'], 'names' => $d['names']);
	$what = ($d['issuer'] !== '' ? 'issued by '.$d['issuer'].', ' : '').'valid until '.date('Y-m-d', $d['until']).', for '.implode(', ', $d['names']);
	if (!empty($o['dry_run']))
		return result_ok("The certificate fits $domain: $what. Nothing was changed.", $pub, $r['warnings']);

	$was = domain_cert($domain);
	if (($e = ssl_custom_install($domain, $d['cert'], $d['key'])) !== '')
		return result_error($e);
	if (isset($o['keep']))
		ssl_keep_set($domain, (bool)$o['keep']);
	ssl_renew_note($domain, '');
	/* mail.<domain> and <domain> in Dovecot and Exim; it makes the key readable for exim */
	shell_exec(server_sudo()._PATH.'/scripts/update_email_sni >/dev/null 2>&1'.(server_sudo() === '' ? '' : ' &'));
	$owner = scope_domain_owner($domain);
	if ($owner !== '')
		plugin_hook('ssl.renewed', array('account' => $owner, 'domain' => $domain, 'was' => (string)($was['issuer'] ?? ''), 'ca' => 'own'));
	$warn = $r['warnings'];
	$panel = (string)shell_exec(server_sudo().'cat '.escapeshellarg('/etc/reqad/conf.d/'.$domain.'.conf').' 2>/dev/null');
	if (preg_match('/^[ \t]*ssl_certificate[ \t]/m', $panel) && strpos($panel, $domain.'_newcert.pem') === false)
		$warn[] = 'The panel (port 2087) keeps the certificate it had.';
	$msg = "Certificate installed for $domain: $what.";
	if (ssl_free_issuer($d['issuer']))
		$msg .= isset(ssl_keep_list()[$domain]) ? ' Reqad will not replace it: install the next one before it expires.'
			: " Reqad may replace it with its own Let's Encrypt one when fewer than ".ssl_renew_days().' days are left.';
	return result_ok($msg, $pub, $warn);
}
