<?php
/*
 * Is the DNS of a name "local"? For certificates checked through DNS (DNS-01:
 * certbot's DNS hook for Let's Encrypt, the DigiCert add-on): the TXT record
 * _acme-challenge.<name> is written through the DNS provider set in Settings
 * > DNS Settings - this server's PowerDNS, the DNS cluster, another server's
 * PowerDNS API, Cloudflare, cPanel - and the certificate authority reads it
 * from the name servers the registry gives for the zone. Local = both are
 * the same: the provider holds the zone (the longest one that holds the
 * name, dns_zone_for()) AND every name server the registry delegates the
 * zone to is the provider's.
 *
 * ssl_dns_local() decides that from what the provider says and the
 * registry's answer (dns_delegation(): the TLD's servers, no cache), without
 * writing anything; for a provider with no rule to compare with (cPanel) it
 * answers null. ssl_dns_probe() proves it: a random TXT value written at
 * _acme-challenge.<name> through the provider, each delegated name server
 * asked directly (no recursion, no cache) until all of them answer it, then
 * the value taken out again (other values there stay).
 * `reqad ssl dns-check <name>... [--probe]` shows both.
 */

/* $name without a leading "*.", lower case, no final dot. */
function ssl_dns_base($name) {
	$n = strtolower(rtrim(trim((string)$name), '.'));
	return substr($n, 0, 2) === '*.' ? substr($n, 2) : $n;
}

/* The DNS provider and its zones, once per process: array(provider, label,
   zones (name => info) or the error text). */
function ssl_dns_provider() {
	static $memo = null;
	if ($memo !== null)
		return $memo;
	global $db;
	$prov = dns_provider_load($db);
	$label = array('powerdns' => 'PowerDNS', 'cloudflare' => 'Cloudflare', 'cpanel' => 'cPanel DNS')[$prov] ?? $prov;
	if ($prov === 'none')
		return $memo = array($prov, $label, 'No DNS provider is set in Settings > DNS Settings.');
	$zones = get_zones();
	if (!is_array($zones))
		$zones = (string)$zones !== '' ? preg_replace('/^Error:\s*/', '', (string)$zones) : "$label did not list its zones.";
	return $memo = array($prov, $label, $zones);
}

/* The name servers the provider serves $zone from ([] = no rule to compare
   with). $info: the zone's entry in get_zones(). */
function ssl_dns_provider_ns($prov, $zone, array $info) {
	if ($prov === 'cloudflare') {
		/* the two Cloudflare gave this zone */
		$ns = array_filter(array_map('dns_host_canon', explode(',', (string)($info['nameservers'] ?? ''))));
		return array_values(array_unique($ns));
	}
	if ($prov === 'powerdns' && function_exists('dns_expected_nameservers'))
		return dns_expected_nameservers($zone);
	return array();
}

/*
 * Is the DNS of $name local? Returns name, base (without "*."), record
 * (_acme-challenge.<base>), provider (its label), zone ('' = the provider
 * holds none for it), delegation (ok | none | unknown: what the registry
 * said), ns (the name servers it gives), expected (the provider's), local
 * (true | false | null = cannot tell without a probe), why (when not true).
 * $cache: kept between calls (the TLD servers and each zone's answer).
 */
function ssl_dns_local($name, array &$cache = array()) {
	$base = ssl_dns_base($name);
	$out = array('name' => strtolower(rtrim(trim((string)$name), '.')), 'base' => $base, 'record' => '_acme-challenge.'.$base,
	             'provider' => '', 'zone' => '', 'delegation' => '', 'ns' => array(), 'expected' => array(), 'local' => false, 'why' => '');
	if (!valid_domain($base)) {
		$out['why'] = 'This is not a valid name.';
		return $out;
	}
	list($prov, $label, $zones) = ssl_dns_provider();
	$out['provider'] = $label;
	if (!is_array($zones)) {
		$out['why'] = $zones;
		return $out;
	}
	$zone = dns_zone_for($base, $zones);
	if ($zone === '') {
		$out['why'] = "$label holds no zone for $base, so the TXT record cannot be written there.";
		return $out;
	}
	$out['zone'] = $zone;
	$exp = ssl_dns_provider_ns($prov, $zone, (array)$zones[$zone]);
	$out['expected'] = $exp;

	/* the registry's answer for the zone, asked once per zone */
	if (!isset($cache['zone'][$zone])) {
		if (!isset($cache['tld']))
			$cache['tld'] = array();
		list($state, $ns) = dns_delegation($zone, $cache['tld']);
		if ($state === 'unknown') {
			/* no answer from the registry: what resolvers say instead */
			foreach ((array)@dns_get_record($zone.'.', DNS_NS) as $r)
				if (!empty($r['target']))
					$ns[] = dns_host_canon($r['target']);
		}
		$cache['zone'][$zone] = array($state, array_values(array_unique(array_map('dns_host_canon', $ns))));
	}
	list($state, $ns) = $cache['zone'][$zone];
	$out['delegation'] = $state;
	$out['ns'] = $ns;
	if ($state === 'none') {
		$out['why'] = "The registry does not delegate $zone (not registered, expired, or on hold), so nobody can read its DNS.";
		return $out;
	}
	if (!$ns) {
		$out['local'] = null;
		$out['why'] = "The registry did not answer for $zone and no name servers were found for it.";
		return $out;
	}
	if (!$exp) {
		$out['local'] = null;
		$out['why'] = "$zone is delegated to ".implode(', ', $ns).". $label gives no name servers to compare with: the probe decides.";
		return $out;
	}
	$foreign = array_values(array_diff($ns, $exp));
	if (!$foreign || (function_exists('dns_ns_aliases') && dns_ns_aliases($ns, $exp))) {
		$out['local'] = true;
		return $out;
	}
	$out['why'] = count($foreign) === count($ns)
		? "$zone is delegated to ".implode(', ', $ns).", not to $label (".implode(', ', $exp).'), so a TXT record written there is not read.'
		: "$zone is delegated to ".implode(', ', $ns).'; '.implode(', ', $foreign)." are not $label's (".implode(', ', $exp)
		  .'), so a certificate authority asking them would not find the TXT record.';
	return $out;
}

/* IPv4 addresses of name servers (at most 2 each; this server may have no
   IPv6 route, and an unreachable address would only look like a failure). */
function ssl_dns_ns_ips(array $names) {
	$out = array();
	foreach ($names as $n)
		$out[$n] = array_slice(array_values(array_unique((array)@gethostbynamel($n.'.'))), 0, 2);
	return $out;
}

/* The TXT values $ip answers for $record with authority (null = no answer,
   or not authoritative). */
function ssl_dns_ask_txt($ip, $record) {
	$r = dns_wire_query($ip, 53, $record, 'TXT', array('timeout' => 2));
	if ($r && $r['tc'])
		$r = dns_wire_query($ip, 53, $record, 'TXT', array('timeout' => 3, 'tcp' => true));
	if (!$r || !$r['aa'] || !in_array($r['rcode'], array(0, 3), true))
		return null;
	$vals = array();
	foreach ($r['answer'] as $rr)
		if ($rr[1] === 16 && $rr[0] === $record && is_string($rr[3]))
			$vals[] = $rr[3];
	return $vals;
}

/* Add $value to the TXT values at $record through the DNS provider (the
   values there stay). '' or why not. */
function ssl_dns_txt_add($record, $value) {
	ssl_dns_provider();	/* loads the provider's dns_rrset_* */
	$have = dns_rrset_get($record, 'TXT');
	if ($have === null)
		return "The DNS provider holds no zone for $record.";
	if (in_array($value, $have, true))
		return '';
	$e = dns_rrset_set($record, 'TXT', array_merge($have, array($value)));
	return $e === '' ? '' : "The DNS provider did not take the TXT record $record: ".preg_replace('/^Error:\s*/', '', $e);
}

/* Take $value out of the TXT values at $record (only it: another may have
   come meanwhile). '' or why not. */
function ssl_dns_txt_remove($record, $value) {
	ssl_dns_provider();
	$have = dns_rrset_get($record, 'TXT');
	if ($have === null || !in_array($value, $have, true))
		return '';
	$e = dns_rrset_set($record, 'TXT', array_values(array_diff($have, array($value))));
	return $e === '' ? '' : "$value could not be taken out of the TXT record $record: ".preg_replace('/^Error:\s*/', '', $e);
}

/*
 * Wait until every server of $ips (ns => [ip], ssl_dns_ns_ips()) answers
 * every one of $want (record => [values]) with authority, at most $timeout
 * seconds. Returns array(all, servers (ns => ip => true | false | null = no
 * authoritative answer), seconds, missing (texts)).
 */
function ssl_dns_txt_wait(array $want, array $ips, $timeout) {
	$servers = array();
	foreach ($ips as $ns => $list)
		foreach ($list as $ip)
			$servers[$ns][$ip] = null;
	$t0 = time();
	do {
		$all = true;
		foreach ($ips as $ns => $list)
			foreach ($list as $ip) {
				if (!empty($servers[$ns][$ip]))
					continue;
				$ok = true;
				foreach ($want as $record => $values) {
					$vals = ssl_dns_ask_txt($ip, $record);
					if ($vals === null) {
						$ok = null;
						break;
					}
					if (array_diff($values, $vals)) {
						$ok = false;
						break;
					}
				}
				$servers[$ns][$ip] = $ok;
				if (!$ok)
					$all = false;
			}
		if ($all || time() - $t0 >= $timeout)
			break;
		sleep(3);
	} while (true);
	$missing = array();
	foreach (array_keys(array_filter($ips, function ($l) { return !$l; })) as $ns)
		$missing[] = "$ns has no address";
	foreach ($servers as $ns => $res)
		foreach ($res as $ip => $ok)
			if ($ok !== true)
				$missing[] = "$ns ($ip) ".($ok === null ? 'gave no authoritative answer' : 'did not answer the value yet');
	return array($all && !$missing, $servers, time() - $t0, $missing);
}

/*
 * Prove that a TXT record written through the DNS provider for $name is
 * what the world reads: a random value goes to <$prefix><base>
 * (_acme-challenge. for ACME, _dnsauth. for DigiCert's own check), every name
 * server the registry delegates the zone to (the provider's own when the
 * registry gives none) is asked directly until each answers it, at most
 * $timeout seconds, then the value is taken out again. Returns result_ok /
 * result_error with data: record, zone, seconds, servers (ns => ip => true |
 * false | null = no authoritative answer), local (ssl_dns_local()), cleanup
 * ('' or why the value could not be taken out).
 */
function ssl_dns_probe($name, $timeout = 120, array &$cache = array(), $prefix = '_acme-challenge.') {
	$l = ssl_dns_local($name, $cache);
	$record = $prefix.$l['base'];
	$data = array('record' => $record, 'zone' => $l['zone'], 'seconds' => 0, 'servers' => array(), 'local' => $l, 'cleanup' => '');
	if ($l['zone'] === '')
		return result_error($l['why'], $data);
	$ask = $l['ns'] ?: $l['expected'];
	if (!$ask)
		return result_error("No name servers to ask for {$l['zone']}.", $data);
	$value = 'reqad-probe-'.bin2hex(random_bytes(8));
	if (($e = ssl_dns_txt_add($record, $value)) !== '')
		return result_error($e, $data);
	list($all, $data['servers'], $data['seconds'], $missing) = ssl_dns_txt_wait(array($record => array($value)), ssl_dns_ns_ips($ask), $timeout);
	$data['cleanup'] = ssl_dns_txt_remove($record, $value);
	if (!$all)
		return result_error("After {$data['seconds']} s: ".implode('; ', $missing)
			.'. A certificate authority asking there would not find the TXT record.', $data);
	if (!$l['ns'])
		return result_error("Every name server of {$l['provider']} answered the test value in {$data['seconds']} s, but the registry gives no name servers for {$l['zone']}.", $data);
	return result_ok("Every name server of {$l['zone']} answered the test value in {$data['seconds']} s.", $data);
}

/*
 * ssl_dns_local() for each of $names (one row per base name: *.x and x
 * share _acme-challenge.x), with $probe also ssl_dns_probe(). Rows: name,
 * names (the ones that share it), local (as ssl_dns_local; after a probe
 * its outcome, which wins), why, zone, provider, delegation, ns, expected,
 * probe (null, or {ok, message, seconds, servers, cleanup}).
 */
function ssl_dns_check(array $names, $probe = false, $timeout = 120) {
	$cache = array();
	$rows = array();
	foreach ($names as $n) {
		$b = ssl_dns_base($n);
		if (isset($rows[$b])) {
			$rows[$b]['names'][] = strtolower(rtrim(trim((string)$n), '.'));
			continue;
		}
		$l = ssl_dns_local($n, $cache);
		$l['names'] = array($l['name']);
		$l['probe'] = null;
		$rows[$b] = $l;
	}
	if ($probe)
		foreach ($rows as $b => $l) {
			if ($l['zone'] === '' || $l['delegation'] === 'none')
				continue;
			/* the names already say not local: a short look is enough */
			$p = ssl_dns_probe($b, $l['local'] === false ? min($timeout, 30) : $timeout, $cache);
			$rows[$b]['probe'] = array('ok' => $p['ok'], 'message' => $p['ok'] ? $p['message'] : $p['error'],
			                           'seconds' => (int)($p['data']['seconds'] ?? 0), 'servers' => $p['data']['servers'] ?? array(),
			                           'cleanup' => (string)($p['data']['cleanup'] ?? ''));
			/* what the servers said wins over the comparison of names
			   (a DNS cluster's secondaries, other names for the same servers) */
			$rows[$b]['local'] = $p['ok'];
			if ($p['ok'])
				$rows[$b]['why'] = '';
			elseif ($rows[$b]['why'] === '')
				$rows[$b]['why'] = $p['error'];
		}
	return array_values($rows);
}
