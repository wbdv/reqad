<?php
/*
 * Maintenance mode of a site: every visitor gets a "back soon" page with the
 * status 503 (search engines keep the site's pages and come back later),
 * except the IP addresses let in, who see the site as it is. For the account
 * panel on 2083 (Domains > Maintenance mode), the API (/v1/maintenance) and
 * `reqad maintenance`.
 *
 * The page is Reqad's own (/usr/share/reqad/error-pages/maintenance.html, in
 * the visitor's language) or a page of the site: an .html file in its folder,
 * such as /maintenance.html. That page is the only address of the site that
 * stays open, so it has to carry its styles and images inside itself.
 * Always open as well: /.well-known/ (certificate checks, mail app setup),
 * Outlook's /autodiscover/autodiscover.xml, /cpanel and /webmail, and the
 * server's error pages.
 *
 * What is on is kept in the settings table, one row per site
 * ("maintenance:<domain>" => JSON page, allow, since, account), and the web
 * server's part is generated from it, never the other way round: a
 * "# BEGIN reqad-maintenance" block at the top of every server of the site's
 * front vhost (nginx `server`, Apache <VirtualHost>), so it is read before the
 * site's own rules and a `return 503` there wins over every location:
 *   nginx  a variable cleared by `if`s on $uri and $remote_addr, return 503,
 *          error_page 503 to the page. The page itself is an internal request
 *          that runs the server's rewrites again, which is why it is let
 *          through; in a server that only redirects http to https the
 *          visitor still gets the redirect (its `return 301` runs then).
 *   Apache RewriteConds on the address and REMOTE_ADDR, RewriteRule ^ -
 *          [R=503], ErrorDocument 503 to the page. The page is an internal
 *          redirect that runs the vhost's rewrites again, and the :80 vhost's
 *          https rule uses %{REQUEST_URI} (the page's address by then): it
 *          would send the visitor to https://site/<page> for good (301). So
 *          the first rule ends the rewrites of that internal request
 *          (REDIRECT_STATUS 503, [END], .htaccess rules too) and plain http
 *          shows the page itself.
 * The page answers 503 too: browsers show it, search engines do not index it.
 *
 * A vhost written again later (a new certificate, a changed PHP version, a
 * changed web stack) has no block: maintenance_on_event() puts it back after
 * the changes core knows about, and the health check 'site_maintenance'
 * (every 30 minutes) repairs the rest.
 */

const MAINTENANCE_MAX_IPS = 20;
const MAINTENANCE_PAGE = '/reqad-error/maintenance.html';
/* addresses that stay open: certificate checks and mail app setup, the panel links, the error pages */
const MAINTENANCE_OPEN = '^/(?:\.well-known/|reqad-error/|(?:cpanel|webmail)/?$|[Aa]utodiscover/[Aa]utodiscover\.xml$)';

/* ---- the inventory --------------------------------------------------------------- */

function maintenance_key($domain) {
	return 'maintenance:'.strtolower((string)$domain);
}

/* A site's entry (page, allow, since, account), null when it is not in maintenance. */
function maintenance_get($domain) {
	$v = setting_get(maintenance_key($domain), '');
	$e = $v !== '' ? json_decode($v, true) : null;
	return is_array($e) ? maintenance_entry_clean($e) : null;
}

/* Every site in maintenance: domain => entry. */
function maintenance_all() {
	global $db;
	$out = array();
	$res = @$db->query("SELECT name, value FROM settings WHERE name LIKE 'maintenance:%'");
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC))) {
		$e = json_decode((string)$r['value'], true);
		$d = substr((string)$r['name'], strlen('maintenance:'));
		if (is_array($e) && valid_domain($d))
			$out[$d] = maintenance_entry_clean($e);
	}
	ksort($out);
	return $out;
}

function maintenance_entry_clean(array $e) {
	$allow = array();
	foreach ((array)($e['allow'] ?? array()) as $ip)
		if (($ip = maintenance_ip_clean($ip)) !== '')
			$allow[] = $ip;
	$page = (string)($e['page'] ?? '');
	return array('account' => (string)($e['account'] ?? ''), 'page' => maintenance_page_error($page) === '' ? $page : '',
	             'allow' => array_values(array_unique($allow)), 'since' => (int)($e['since'] ?? 0));
}

function maintenance_put($domain, array $e = null) {
	global $db;
	if ($e === null) {
		$st = $db->prepare('DELETE FROM settings WHERE name = :n');
		if (!$st)
			return false;
		$st->bindValue(':n', maintenance_key($domain), SQLITE3_TEXT);
		$ok = $st->execute() !== false;
		$st->close();
		return $ok;
	}
	return setting_put(maintenance_key($domain), json_encode(maintenance_entry_clean($e), JSON_UNESCAPED_SLASHES));
}

/* ---- rules -------------------------------------------------------------------------- */

/* An IP address as the web server writes it ($remote_addr / REMOTE_ADDR), '' when it is none. */
function maintenance_ip_clean($ip) {
	$ip = trim((string)$ip);
	$bin = @inet_pton($ip);
	return $bin === false ? '' : strtolower((string)inet_ntop($bin));
}

/* '' when $page can be the maintenance page: '' (Reqad's page) or the address
   of an .html file of the site, such as /maintenance.html. It ends up in the
   web server's settings, so only plain characters. */
function maintenance_page_error($page) {
	if ($page === '')
		return '';
	if (strlen($page) > 200 || !preg_match('#^(?:/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)+\.html?$#D', $page))
		return 'The page must be the address of an .html file of the site, such as /maintenance.html: letters, digits, dot, dash and underscore.';
	if (strpos($page, '..') !== false || preg_match('#^/(?:reqad-error|\.well-known)/#i', $page))
		return 'That address cannot be the maintenance page.';
	return '';
}

/* The site of the account (domain_sites() row), null when it is not one. */
function maintenance_site($account, $domain) {
	return domain_site($account, $domain);
}

/* The lines of a site's "reqad-maintenance" block for $server (nginx | httpd). */
function maintenance_vhost_lines(array $e, $server) {
	$page = $e['page'] !== '' ? $e['page'] : MAINTENANCE_PAGE;
	$ips = array();
	foreach ($e['allow'] as $ip)
		$ips[] = preg_quote($ip);
	$ips = $ips ? '^(?:'.implode('|', $ips).')$' : '';
	if ($server === 'httpd') {
		$l = array('RewriteEngine On', 'RewriteCond %{ENV:REDIRECT_STATUS} =503', 'RewriteRule ^ - [END]',
		           'RewriteCond %{REQUEST_URI} !'.MAINTENANCE_OPEN);
		if ($ips !== '')
			$l[] = 'RewriteCond %{REMOTE_ADDR} !'.$ips;
		if ($e['page'] !== '')
			$l[] = 'RewriteCond %{REQUEST_URI} !='.$e['page'];
		$l[] = 'RewriteRule ^ - [R=503,L]';
		$l[] = 'ErrorDocument 503 '.$page;
		return implode("\n", $l);
	}
	$l = array('set $reqad_maintenance 1;', 'if ($uri ~ "'.MAINTENANCE_OPEN.'") { set $reqad_maintenance 0; }');
	if ($ips !== '')
		$l[] = 'if ($remote_addr ~ "'.$ips.'") { set $reqad_maintenance 0; }';
	if ($e['page'] !== '')
		$l[] = 'if ($uri = "'.$e['page'].'") { set $reqad_maintenance 0; }';
	$l[] = 'if ($reqad_maintenance) { return 503; }';
	$l[] = 'error_page 503 '.$page.';';
	return implode("\n", $l);
}

/* The vhost change that puts the site's block in (or takes it out: $e null):
   array(file, old, new) or a string with the error. */
function maintenance_vhost_change(array $site, array $e = null) {
	$server = web_front();
	$file = redirect_vhost($site);
	$orig = account_vhost_file_read($file);
	if (trim($orig) === '')
		return $e === null ? array($file, '', '') : 'The web server settings of '.$site['domain'].' were not found.';
	$new = vhost_marker_edit($orig, 'maintenance', $e === null ? null : maintenance_vhost_lines($e, $server), $server);
	if ($new === null)
		return 'The web server settings of '.$site['domain'].' have no server block to put the maintenance page in.';
	return array($file, $orig, $new);
}

/* True when the site's vhost carries what $e asks for (no block when $e is null). */
function maintenance_in_step(array $site, array $e = null) {
	$server = web_front();
	$conf = account_vhost_file_read(redirect_vhost($site));
	if ($e === null)
		return strpos($conf, "# BEGIN reqad-maintenance\n") === false;
	return trim($conf) !== '' && vhost_marker_in_place($conf, 'maintenance', maintenance_vhost_lines($e, $server), $server);
}

/* Write the site's block (tested, put back on a failure). '' or the error. */
function maintenance_sync_site(array $site, array $e = null) {
	$c = maintenance_vhost_change($site, $e);
	if (is_string($c))
		return $c;
	list($file, $orig, $new) = $c;
	return $new === $orig ? '' : account_vhost_files_apply(array($file => array($orig, $new)));
}

/* ---- what the panels and the API call --------------------------------------------- */

/* A site for people: domain, kind, subdomain_of, on, page ('' = Reqad's own),
   allow, since, active (the web server shows the page now). */
function maintenance_public(array $site, array $e = null) {
	return array('domain' => $site['domain'], 'kind' => $site['kind'], 'subdomain_of' => (string)($site['subdomain_of'] ?? ''),
	             'on' => $e !== null, 'page' => $e['page'] ?? '', 'allow' => $e['allow'] ?? array(), 'since' => (int)($e['since'] ?? 0),
	             'active' => $e !== null && maintenance_in_step($site, $e));
}

/* The account's sites and which of them are in maintenance: sites (see
   maintenance_public()), max_ips. */
function maintenance_list($account) {
	global $db;
	if (!account_get($db, $account))
		return result_error("Account $account not found.");
	$sites = array();
	foreach (domain_sites($account, false) as $s) {
		$e = maintenance_get($s['domain']);
		$sites[] = maintenance_public($s, $e !== null && $e['account'] === $account ? $e : null);
	}
	return result_ok('', array('sites' => $sites, 'max_ips' => MAINTENANCE_MAX_IPS));
}

/*
 * Put a site into maintenance, or change what its maintenance lets in.
 * $o: page ('' = Reqad's page, or /some-page.html of the site), allow (IP
 * addresses that see the site as it is: a list, or one string with commas,
 * spaces or new lines between them).
 */
function maintenance_on($account, $domain, array $o) {
	$domain = strtolower(trim((string)$domain));
	$site = maintenance_site($account, $domain);
	if (!$site)
		return result_error("$domain is not one of the sites of $account.");

	$page = trim((string)($o['page'] ?? ''));
	if ($page !== '' && $page[0] !== '/')
		$page = '/'.$page;
	if (($e = maintenance_page_error($page)) !== '')
		return result_error($e);
	if ($page !== '') {
		$home = '/home/'.$account.'/';
		if (strncmp($site['docroot'].'/', $home, strlen($home)) !== 0)
			return result_error("The folder of $domain is not in the account's home, so it cannot have a page of its own. Use the standard page.");
		$rel = trim(substr($site['docroot'], strlen($home)), '/').$page;
		$st = files_run($account, array('verb' => 'stat', 'path' => ltrim($rel, '/')));
		$t = $st['entry']['t'] ?? '';
		if (empty($st['ok']) || !($t === 'f' || ($t === 'l' && ($st['entry']['lt'] ?? '') === 'f')))
			return result_error("$domain has no file $page (~/".ltrim($rel, '/')."). Upload the page first, or use the standard page.");
	}

	$raw = $o['allow'] ?? array();
	if (is_string($raw))
		$raw = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
	$allow = array();
	foreach ((array)$raw as $ip) {
		if (!is_string($ip) || trim($ip) === '')
			continue;
		$c = maintenance_ip_clean($ip);
		if ($c === '')
			return result_error("$ip is not an IP address.");
		$allow[$c] = true;
	}
	$allow = array_keys($allow);
	if (count($allow) > MAINTENANCE_MAX_IPS)
		return result_error('At most '.MAINTENANCE_MAX_IPS.' IP addresses can be let in.');

	$old = maintenance_get($domain);
	if ($old !== null && $old['account'] !== $account)
		$old = null;
	$entry = array('account' => $account, 'page' => $page, 'allow' => $allow, 'since' => $old['since'] ?? time());
	if (($err = maintenance_sync_site($site, $entry)) !== '')
		return result_error($err);
	if (!maintenance_put($domain, $entry)) {
		maintenance_sync_site($site, $old);
		return result_error('The setting could not be saved, nothing was changed.');
	}
	route_log("account $account: maintenance mode ".($old ? 'changed' : 'on')." for $domain (page ".($page !== '' ? $page : 'standard')
	          .', let in: '.($allow ? implode(' ', $allow) : 'nobody').')');
	plugin_hook('maintenance.changed', array('account' => $account, 'domain' => $domain, 'on' => true, 'page' => $page, 'allow' => $allow));
	$warn = array();
	if (!$allow)
		$warn[] = 'No IP address is let in, so you see the maintenance page too.';
	$msg = $old ? "The maintenance mode of $domain was changed." : "$domain is in maintenance mode: visitors see the maintenance page.";
	return result_ok($msg, maintenance_public($site, $entry), $warn);
}

/* Take a site out of maintenance: everybody sees it again. */
function maintenance_off($account, $domain) {
	$domain = strtolower(trim((string)$domain));
	$site = maintenance_site($account, $domain);
	if (!$site)
		return result_error("$domain is not one of the sites of $account.");
	$old = maintenance_get($domain);
	if (($old === null || $old['account'] !== $account) && maintenance_in_step($site, null))
		return result_ok("$domain is not in maintenance mode.", maintenance_public($site, null));
	if (($err = maintenance_sync_site($site, null)) !== '')
		return result_error($err);
	maintenance_put($domain, null);
	route_log("account $account: maintenance mode off for $domain");
	plugin_hook('maintenance.changed', array('account' => $account, 'domain' => $domain, 'on' => false));
	return result_ok("$domain is open to everybody again.", maintenance_public($site, null));
}

/* ---- keeping the vhosts in step -------------------------------------------------------- */

/* The account's sites in maintenance whose vhost lost the block, or never got it:
   domain => array(site, entry). */
function maintenance_out_of_step($account) {
	$bad = array();
	foreach (domain_sites($account, false) as $s) {
		$e = maintenance_get($s['domain']);
		if ($e !== null && $e['account'] === $account && !maintenance_in_step($s, $e))
			$bad[$s['domain']] = array($s, $e);
	}
	return $bad;
}

/* Put the blocks back into the account's vhosts. '' or the errors. */
function maintenance_sync($account) {
	$errs = array();
	foreach (maintenance_out_of_step($account) as $d => $p)
		if (($e = maintenance_sync_site($p[0], $p[1])) !== '')
			$errs[] = "$d: $e";
	return implode(' ', $errs);
}

/* The entries whose site is gone (a deleted account or addon domain). */
function maintenance_forget_gone() {
	global $db;
	foreach (maintenance_all() as $d => $e)
		if ($e['account'] === '' || !account_get($db, $e['account']) || !maintenance_site($e['account'], $d))
			maintenance_put($d, null);
}

/* After a change that can write a vhost again (core_hooks()). */
function maintenance_on_event(array $d) {
	$user = (string)($d['user'] ?? $d['account'] ?? '');
	$ev = (string)($d['event'] ?? '');
	if ($ev === 'account.deleted' || $ev === 'addon.deleted') {
		maintenance_forget_gone();
		return;
	}
	if ($user === '' || !valid_username($user))
		return;
	$has = false;
	foreach (maintenance_all() as $e)
		if ($e['account'] === $user)
			$has = true;
	if ($has && ($e = maintenance_sync($user)) !== '')
		log_debug("[maintenance] maintenance mode of $user: $e");
}

/* A site in maintenance whose vhost lost its block is open to everybody. This
   check runs as root (cron, "Check now") and puts the blocks back itself; what
   is left is what it could not repair. */
function health_check_site_maintenance() {
	global $db;
	$items = array();
	$by = array();
	foreach (maintenance_all() as $d => $e)
		$by[$e['account']][] = $d;
	foreach ($by as $user => $domains) {
		if ($user === '' || !account_get($db, $user))
			continue;
		$bad = maintenance_out_of_step($user);
		if (!$bad)
			continue;
		$root = function_exists('posix_geteuid') && posix_geteuid() === 0;
		foreach ($bad as $d => $p) {
			$err = $root ? maintenance_sync_site($p[0], $p[1]) : 'not repaired: the check did not run as root';
			if ($err !== '')
				$items[] = health_item('site_maintenance', $user, $d, 'warning', "The maintenance mode of $d is not active",
				                       "$d is in maintenance mode, but its web server settings lost the maintenance page and it could not be put back ($err). Visitors see the site.");
		}
	}
	return $items;
}
