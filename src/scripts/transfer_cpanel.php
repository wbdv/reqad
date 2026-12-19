#!/opt/reqad/php-current/usr/bin/php -c/etc/reqad/php-fpm/php.ini
<?php
/**
 * Reqad - transfer_cpanel.php
 *
 * Runs a transfer job of the transfer tool (Server > Transfer tool): moves
 * whole cPanel accounts from another server to this one, one account after
 * the other. Started by transfer_job_start() in its own systemd unit
 * (reqad-transfer-<id>), as root; the job file says what to take.
 *
 * Each account keeps its user name, so its databases, paths and configuration
 * files stay valid. For each one:
 *   1. the account with its main domain, PHP version, shell and the cPanel
 *      password (the hash, unchanged: the user keeps logging in with it),
 *      and its contact address (the first one, stored as confirmed; only
 *      sign-in messages on, so the move mails nobody);
 *   2. its addon domains and subdomains (each with its PHP version) and
 *      aliases (parked domains);
 *   3. the home folder, copied AS the account (tar over ssh), without what is
 *      cPanel's own (mail, etc, logs, ssl, .cpanel...), and the sites'
 *      AWStats history (~/tmp/awstats) into the visitor stats; then its FTP
 *      accounts (name@domain, /etc/proftpd/<user>) with their passwords and
 *      folders, made by the Pure-FTPd add-on (filter transfer.ftp, part
 *      'ftp'; without the add-on or with its FTP users off, a warning);
 *   4. databases with their users and passwords (the hashes), owners of
 *      views/triggers/routines pointed at the account's own users;
 *   5. mail: mailboxes with their passwords, the mail itself, forwarders,
 *      filters, autoresponders, spam lists, DKIM keys, and each mailbox's
 *      webmail data (contacts, groups, collected addresses, identities,
 *      settings) with its CardDAV contacts, into Roundcube here;
 *   6. cron jobs (cPanel's PHP binaries changed to this server's);
 *   7. certificates of the sites (a paid one keeps working until it
 *      expires; a free one is replaced with Let's Encrypt here when fewer
 *      than 30 days are left and DNS points here: reqad ssl renew, daily);
 *   8. its hosting package and owner (part 'packages'): what cPanel says is
 *      handed to the add-ons (filters transfer.reseller, then
 *      transfer.account): Hosting Pro makes the package here and gives it,
 *      the reseller add-on gives a cPanel reseller its privileges and
 *      packages, and its accounts to it. Resellers are transferred first.
 * DNS is not touched by an account's transfer: the sites go live when their
 * DNS is switched. A job can also copy DNS zones (job 'zones', from the
 * transfer tool's DNS zones list: its accounts' zones and those no account
 * owns): each becomes a new zone here with its records as they are, keeping
 * this server's SOA and name servers (tr_zones(); row '_dns' of the state).
 *
 * An account that is already here is continued only when a transfer made it
 * (/var/lib/reqad/transfer/accounts/<user>.json), so a stopped or failed
 * transfer can simply be started again; anything else is refused.
 *
 * Usage: transfer_cpanel.php --job=<id>
 */

require_once __DIR__.'/transfer/common.php';
tr_run();


/* ======================================================================== */

/*
 * The DNS zones of the job: each zone file is read from the cPanel server
 * (/var/named, 25 at a time over one ssh login) and made a new zone here
 * holding exactly its records - dns_zone_import_new(), as DNS Zones > Import
 * zone does. The zone keeps this server's SOA and name servers; nothing else
 * is changed (addresses stay the cPanel server's). A zone that is here
 * already is left as it is. true unless no zone could be made at all.
 */
function tr_zones(array $zones) {
    global $db;
    $u = '_dns';
    dns_admin_mode(true);     /* the server's admin: NS below the apex, PTR, any name */
    if (!dns_managed()) {
        tr_log($u, 'ERROR: this server has no DNS provider (Settings > DNS Settings).');
        return false;
    }
    dns_provider_load($db);
    $all = get_zones();
    if (!is_array($all)) {
        tr_log($u, 'ERROR: the DNS provider is not answering: '.preg_replace('/^Error:\s*/', '', (string)$all));
        return false;
    }
    $have = array();
    foreach (array_keys($all) as $z)
        $have[strtolower((string)$z)] = true;
    $ns = dns_expected_nameservers();
    tr_log($u, 'Each zone gets this server\'s SOA and name servers'.($ns ? ' ('.implode(', ', $ns).')' : '')
             .'; its other records are copied as they are on the cPanel server.');
    $n = count($zones);
    $i = $made = $kept = $bad = 0;
    tr_step($u, 'Copying DNS zones', "0 of $n");
    foreach (array_chunk($zones, 25) as $chunk) {
        $files = array();
        foreach ($chunk as $z)
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/', (string)$z['file']))
                $files[] = $z['file'];
        $text = array();
        if ($files) {
            $out = tr_remote('cd /var/named || exit 1'."\n"
                           .'for f in "$@"; do [ -f "$f" ] || continue; printf \'\n@@RQ zone %s\n\' "$f"; cat -- "$f"; done', $files, 300);
            foreach (transfer_sections($out) as $s)
                if ($s[0] === 'zone')
                    $text[$s[1]] = implode("\n", $s[2]);
        }
        foreach ($chunk as $z) {
            $i++;
            $zone = (string)$z['zone'];
            tr_detail($u, "$i of $n: $zone");
            $label = $zone.((string)($z['account'] ?? '') !== '' ? " (cPanel account {$z['account']})" : ' (no cPanel account)');
            if (isset($have[$zone])) {
                tr_log($u, "$label: already on this server, left as it is.");
                $kept++;
                continue;
            }
            if (!isset($text[$z['file']])) {
                tr_warn($u, "$label: its zone file /var/named/{$z['file']} could not be read on the cPanel server.");
                $bad++;
                continue;
            }
            $t = $text[$z['file']];
            if (($origin = dns_zonefile_origin($t)) !== '' && $origin !== $zone) {
                tr_warn($u, "$label: its zone file is for $origin, not copied.");
                $bad++;
                continue;
            }
            $p = dns_zonefile_parse($zone, $t);
            $recs = $cpns = $notes = $left = array();
            foreach ($p['records'] as $r) {
                if ($r['status'] === 'new') {
                    /* this server takes TTLs of 60 s to a week (cPanel allows 1 s): the
                       record is kept with the nearest one rather than left out */
                    $ttl = (int)$r['ttl'];
                    if ($ttl > 0 && ($ttl < 60 || $ttl > 604800)) {
                        $notes[] = "$zone: {$r['name']} {$r['type']}: TTL $ttl on cPanel, ".($ttl < 60 ? 60 : 604800).' here (the shortest / longest this server takes).';
                        $ttl = $ttl < 60 ? 60 : 604800;
                    }
                    $recs[] = array('name' => $r['name'], 'type' => $r['type'], 'value' => $r['value'], 'ttl' => $ttl);
                    if ($r['note'] !== '')
                        $notes[] = "$zone: {$r['name']} {$r['type']}: {$r['note']}";
                } elseif ($r['type'] === 'NS' && $r['name'] === $zone)
                    $cpns[] = $r['value'];
                elseif ($r['type'] !== 'SOA')
                    $left[] = "$zone: left out ".mb_strimwidth(trim($r['name'].' '.$r['type'].' '.$r['value']), 0, 200, '...').' - '.$r['note'];
            }
            if (!$recs) {
                tr_warn($u, "$label: its zone file has no records to copy.");
                foreach ($left as $l)
                    tr_warn($u, $l);
                $bad++;
                continue;
            }
            $r = dns_zone_import_new($zone, $recs);
            if (!$r['ok']) {
                tr_warn($u, "$label: not copied: ".$r['error']);
                $bad++;
                continue;
            }
            $have[$zone] = true;
            $made++;
            tr_log($u, "$label: ".$r['message'].($cpns ? ' (name servers on cPanel: '.implode(', ', $cpns).')' : ''));
            if (!isset($r['data']['sets']))
                tr_warn($u, "$zone: the zone was made, but without the records of its zone file.");
            foreach ($notes as $l)
                tr_log($u, '  '.$l);
            foreach ($left as $l)
                tr_warn($u, $l);
            tr_warnings($u, $r, "$zone: ");
            $errs = (array)($r['data']['errors'] ?? array());
            if (count($errs) > 20)
                tr_warn($u, "$zone: and ".(count($errs) - 20).' more records not saved.');
        }
    }
    $sum = "$made of $n zone".($n === 1 ? '' : 's').' copied'.($kept ? ", $kept already here" : '').($bad ? ", $bad not copied" : '');
    tr_log($u, $sum.'.');
    if ($made)
        tr_log($u, 'Nothing changes on the internet until each domain\'s name servers at its registrar are this server\'s.');
    tr_step($u, ucfirst($sum));
    return $made > 0 || $bad === 0;
}

/* A filter import that left rules out (other than cPanel's bounce guard
   `if not first_delivery and error_message`) makes the account "to check":
   that mail would otherwise go somewhere else than it did on cPanel. */
function tr_import_filters($u, $label, array $args) {
    $n = 0;
    $over = array();
    foreach (tr_import($u, 'import_cpanel_filters.php', $args) as $l)
        if (preg_match('/^\s*· /u', $l) && strpos($l, 'boilerplate') === false)
            $n++;
        elseif (preg_match('/^\s*OVER LIMIT\s+(.*)$/', $l, $m))
            $over[] = $m[1];
    if ($n)
        tr_warn($u, "$label: $n filter rule(s) could not be converted (see above), set them up by hand.");
    /* a group filter with more addresses than Sieve allows (cPanel had no
       limit): imported, but it forwards nothing until the limit is raised */
    foreach ($over as $o)
        tr_warn($u, "$label: filter $o");
}

/* The account's lines of the IP map: each site's address on cPanel (its own
   or shared) and the address its mail went out from (/etc/mailips: the
   domain's line, else its "*" line, else the server's main address). Behind
   NAT (/var/cpanel/cpnat) the public address, the one DNS points at. */
function tr_ip_map($u, array $sites, array $f) {
    global $JOB;
    $ip = $f['ip'];
    $pub = function ($a) use ($ip) { return $ip['nat'][$a] ?? $a; };
    $rows = array();
    foreach ($sites as $s) {
        $b4 = @inet_pton((string)($s['ip4'] ?? ''));
        $a4 = $b4 !== false && strlen($b4) === 4 ? (string)inet_ntop($b4) : $ip['acct'];
        $b6 = @inet_pton((string)($s['ip6'] ?? ''));
        $a6 = $b6 !== false && strlen($b6) === 16 ? (string)inet_ntop($b6) : '';
        $m = $ip['mail'][$s['domain']] ?? ($ip['mailall'] !== '' ? $ip['mailall'] : $ip['main']);
        $rows[] = array('domain' => $s['domain'], 'account' => $u, 'kind' => $s['type'] === 'parked' ? 'alias' : $s['type'],
                        'ipv4' => $a4 !== '' ? $pub($a4) : '', 'ipv4_use' => $a4 === '' ? '' : (in_array($a4, $ip['own'], true) && $a4 !== $ip['main'] ? 'dedicated' : 'shared'),
                        'ipv6' => $a6, 'ipv6_use' => $a6 === '' ? '' : (!empty($s['ip6_own']) ? 'dedicated' : 'shared'),
                        'mail_from' => $m !== '' ? $pub($m) : '');
    }
    if (!transfer_ip_map_save($JOB['id'], $u, $rows)) {
        tr_warn($u, 'The IP map could not be saved in '.transfer_job_file($JOB['id'], 'ips').'.');
        return;
    }
    $main = $rows[0];
    foreach ($rows as $r)
        if ($r['kind'] === 'main')
            $main = $r;
    $mail = array();
    foreach ($rows as $r)
        if ($r['mail_from'] !== '' && $r['kind'] !== 'sub')
            $mail[$r['mail_from']][] = $r['domain'];
    tr_log($u, 'IP addresses on cPanel (kept in the IP map): '.($main['ipv4'] !== '' ? $main['ipv4'].' ('.($main['ipv4_use'] === 'dedicated' ? 'its own' : 'shared').')' : 'no IPv4')
               .($main['ipv6'] !== '' ? ', '.$main['ipv6'].' ('.($main['ipv6_use'] === 'dedicated' ? 'its own' : 'shared').')' : '')
               .($mail ? '; mail from '.implode('; ', array_map(function ($a, $d) { return $a.' ('.implode(', ', $d).')'; }, array_keys($mail), $mail)) : '').'.');
}

/* what the cPanel server has of the account (passwords and keys included,
   kept in memory only) */
function tr_facts($u, array $sites) {
    $args = array($u);
    foreach ($sites as $s)
        if ($s['type'] !== 'parked')
            $args[] = $s['domain'].':'.(string)($s['twin'] ?? '');
    $script = <<<'SH'
u="$1"; shift
h=$(getent passwd "$u" | cut -d: -f6)
if [ -z "$h" ] || [ ! -d "$h" ]; then echo "@@RQ nouser"; exit 0; fi
b64() { [ -f "$1" ] && [ ! -L "$1" ] && base64 -w0 < "$1" 2>/dev/null; echo; }
# Dovecot there reads gzipped mail (mail_compress, zlib before 2.4): then a
# mailbox may hold some. gzbox = exit 0 at its first gzipped message in a cur/
# (2 bytes read, real files only, never through a link).
gzmail=0
{ doveconf -n 2>/dev/null || cat /etc/dovecot/dovecot.conf 2>/dev/null; } | grep -qE '^[^#]*\b(mail_compress|zlib)\b' && gzmail=1
gzbox() { timeout 120 perl -e '
  my $m = shift; my @d = ("$m/cur");
  if (opendir(my $h, $m)) { push @d, map { "$m/$_/cur" } grep { /^\.[^.]/ } readdir $h; closedir $h }
  for my $c (@d) {
    lstat $c; next unless -d _;
    opendir(my $ch, $c) or next;
    while (defined(my $f = readdir $ch)) {
      next if $f =~ /^\./; lstat "$c/$f"; next unless -f _;
      open(my $fh, "<", "$c/$f") or next; my $b = ""; read($fh, $b, 2); close $fh;
      exit 0 if $b eq "\x1f\x8b";
    }
  }
  exit 1;' "$1"; }
echo "@@RQ gzon"; echo "$gzmail"
echo "@@RQ home"; echo "$h"
echo "@@RQ shell"; getent passwd "$u" | cut -d: -f7
echo "@@RQ hash"; getent shadow "$u" | cut -d: -f2
echo "@@RQ suspended"; [ -e "/var/cpanel/suspended/$u" ] && echo yes
c=$(grep -m1 '^CONTACTEMAIL=' "/var/cpanel/users/$u" 2>/dev/null | cut -d= -f2-)
[ -z "$c" ] && [ -f "$h/.contactemail" ] && [ ! -L "$h/.contactemail" ] && c=$(head -c 1000 "$h/.contactemail")
echo "@@RQ contact"; printf '%s' "$c" | tr '\n' ' '; echo
p=$(grep -m1 '^PLAN=' "/var/cpanel/users/$u" 2>/dev/null | cut -d= -f2-)
echo "@@RQ plan"; printf '%s\n' "$p"
case "$p" in ''|*/*|.*) ;; *) [ -s "/var/cpanel/packages/$p" ] && [ ! -L "/var/cpanel/packages/$p" ] && { echo "@@RQ pkg"; b64 "/var/cpanel/packages/$p"; } ;; esac
echo "@@RQ owner"; grep -m1 '^OWNER=' "/var/cpanel/users/$u" 2>/dev/null | cut -d= -f2-
echo "@@RQ locale"; grep -m1 '^LOCALE=' "/var/cpanel/users/$u" 2>/dev/null | cut -d= -f2-
echo "@@RQ limits"; grep -E '^(BWLIMIT|MAXPOP|MAXSQL|MAXADDON|MAXSUB|MAXPARK|MAXPASSENGERAPPS|MAX_EMAILACCT_QUOTA)=' "/var/cpanel/users/$u" 2>/dev/null | base64 -w0; echo
echo "@@RQ disklimit"; whmapi1 --output=json accountsummary user="$u" 2>/dev/null | base64 -w0; echo
r=$(grep -m1 "^$u:" /var/cpanel/resellers 2>/dev/null); [ -n "$r" ] && { echo "@@RQ reseller"; printf '%s\n' "${r#*:}"; }
echo "@@RQ ipmain"; head -c 100 /var/cpanel/mainip 2>/dev/null; echo
echo "@@RQ ipacct"; grep -m1 '^IP=' "/var/cpanel/users/$u" 2>/dev/null | cut -d= -f2
echo "@@RQ ipown"; awk -F': *' '/^[0-9a-fA-F.:]+:/{print $1}' /etc/domainips 2>/dev/null
echo "@@RQ ipnat"; grep -v '^#' /var/cpanel/cpnat 2>/dev/null
echo "@@RQ mailipall"; awk -F': *' '$1=="*"{print $2; exit}' /etc/mailips 2>/dev/null
for d in $(awk -F': ' -v u="$u" '$2==u{print $1}' /etc/userdomains 2>/dev/null); do
  case "$d" in ''|*[!a-z0-9.-]*) continue ;; esac
  r=local; grep -qxF "$d" /etc/remotedomains 2>/dev/null && r=remote; grep -qxF "$d" /etc/secondarymx 2>/dev/null && r=secondary
  echo "@@RQ dom $d $r"
  mi=$(awk -F': *' -v d="$d" '$1==d{print $2; exit}' /etc/mailips 2>/dev/null); [ -n "$mi" ] && echo "@@RQ mailip $d $mi"
  [ -s "$h/etc/$d/shadow" ] && { echo "@@RQ shadow $d"; b64 "$h/etc/$d/shadow"; }
  [ -s "/etc/valiases/$d" ] && { echo "@@RQ valiases $d"; b64 "/etc/valiases/$d"; }
  [ -s "/var/cpanel/domain_keys/private/$d" ] && { echo "@@RQ dkim $d"; b64 "/var/cpanel/domain_keys/private/$d"; }
  [ -s "/etc/vfilters/$d" ] && { echo "@@RQ vfilter $d"; b64 "/etc/vfilters/$d"; }
  for f in "$h/etc/$d"/*/filter; do [ -s "$f" ] || continue; b=${f%/filter}; echo "@@RQ filter $d ${b##*/}"; b64 "$f"; done
  if [ -d "$h/mail/$d" ] && [ ! -L "$h/mail/$d" ]; then
    echo "@@RQ maildu $d"; timeout 120 du -sb "$h/mail/$d" 2>/dev/null | cut -f1
    for m in "$h/mail/$d"/*/; do [ -d "${m}storage" ] && { b=${m%/}; echo "@@RQ mdbox $d ${b##*/}"; }; done
    if [ "$gzmail" = 1 ]; then
      for m in "$h/mail/$d"/*/; do b=${m%/}; [ -L "$b" ] && continue; gzbox "$b" && echo "@@RQ gzmail $d ${b##*/}"; done
    fi
  fi
done
for s in "$@"; do
  d=${s%%:*}; t=${s#*:}
  for n in "$d" "$t"; do
    [ -n "$n" ] && [ -s "/var/cpanel/ssl/apache_tls/$n/combined" ] && { echo "@@RQ ssl $d"; b64 "/var/cpanel/ssl/apache_tls/$n/combined"; break; }
  done
done
echo "@@RQ cron"; crontab -l -u "$u" 2>/dev/null | base64 -w0; echo
[ -s "$h/.spamassassin/user_prefs" ] && { echo "@@RQ prefs"; b64 "$h/.spamassassin/user_prefs"; }
[ -e "$h/.spamassassinboxenable" ] && { echo "@@RQ spambox"; echo yes; }
if [ -d "$h/.autorespond" ] && [ ! -L "$h/.autorespond" ]; then
  for f in "$h/.autorespond"/*; do [ -f "$f" ] && [ ! -L "$f" ] || continue; echo "@@RQ ar ${f##*/}"; b64 "$f"; done
fi
echo "@@RQ dbs"; whmapi1 --output=json list_mysql_databases_and_users user="$u" 2>/dev/null | base64 -w0; echo
fl="/etc/proftpd/$u"; [ -f "$fl" ] || fl="/etc/pure-ftpd/$u"
if [ -f "$fl" ] && [ ! -L "$fl" ]; then
  echo "@@RQ ftp"
  awk -F: 'index($1, "@") > 1 { print $1 ":" $2 ":" $6 }' "$fl" | while IFS=: read -r l p d; do
    e=0; [ -d "$d" ] && e=1; printf '%s:%s:%s:%s\n' "$l" "$p" "$e" "$d"
  done | base64 -w0; echo
fi
SH;
    $f = array('home' => '', 'shell' => '', 'hash' => '', 'suspended' => false, 'contact' => '', 'locale' => '', 'doms' => array(), 'cron' => '', 'prefs' => '', 'spambox' => false,
               'ar' => array(), 'dbs' => array(), 'ssl' => array(), 'gzon' => false, 'ftp' => array(), 'plan' => '', 'pkg' => null, 'own' => array(), 'owner' => '', 'reseller' => null,
               'ip' => array('main' => '', 'acct' => '', 'own' => array(), 'nat' => array(), 'mail' => array(), 'mailall' => ''));
    $ipn = function ($x) { $b = @inet_pton(trim((string)$x)); return $b === false ? '' : (string)inet_ntop($b); };
    $out = tr_remote($script, $args, 600);
    if (trim($out) === '')
        throw new Exception('The cPanel server did not answer.');
    $dom = function ($d) use (&$f) {
        if (!isset($f['doms'][$d]))
            $f['doms'][$d] = array('route' => 'local', 'shadow' => '', 'valiases' => '', 'dkim' => '', 'vfilter' => '', 'filters' => array(),
                                   'maildu' => 0, 'mdbox' => array(), 'gz' => array());
        return $d;
    };
    foreach (transfer_sections($out) as $s) {
        list($name, $arg, $lines) = $s;
        $first = trim((string)($lines[0] ?? ''));
        $b64 = $first === '' ? '' : (string)base64_decode($first, true);
        $p = explode(' ', $arg);
        switch ($name) {
            case 'nouser':    throw new Exception("The cPanel server has no user $arg.");
            case 'home':      $f['home'] = $first; break;
            case 'gzon':      $f['gzon'] = $first === '1'; break;
            case 'shell':     $f['shell'] = $first; break;
            case 'hash':      $f['hash'] = $first; break;
            case 'suspended': $f['suspended'] = $first === 'yes'; break;
            case 'contact':   /* cPanel may hold several: only the first */
                foreach (preg_split('/[\s,;]+/', strtolower($first), -1, PREG_SPLIT_NO_EMPTY) as $c)
                    if (filter_var($c, FILTER_VALIDATE_EMAIL) && strlen($c) <= 254) {
                        $f['contact'] = $c;
                        break;
                    }
                break;
            case 'locale':    /* cPanel's language code: en, ro, fr, pt_br, es_419... */
                if (preg_match('/^[a-z]{2,3}(_[a-z0-9]{2,8})?$/', strtolower($first)))
                    $f['locale'] = strtolower($first);
                break;
            case 'dom':       if (valid_domain($p[0])) $f['doms'][$dom($p[0])]['route'] = $p[1] ?? 'local'; break;
            case 'shadow': case 'valiases': case 'dkim': case 'vfilter':
                if (valid_domain($p[0])) $f['doms'][$dom($p[0])][$name] = $b64;
                break;
            case 'filter':
                if (valid_domain($p[0]) && valid_email_user($p[1] ?? '')) $f['doms'][$dom($p[0])]['filters'][$p[1]] = $b64;
                break;
            case 'maildu':    if (valid_domain($p[0])) $f['doms'][$dom($p[0])]['maildu'] = (float)$first; break;
            case 'mdbox':     if (valid_domain($p[0]) && valid_email_user($p[1] ?? '')) $f['doms'][$dom($p[0])]['mdbox'][] = $p[1]; break;
            case 'gzmail':    if (valid_domain($p[0]) && valid_email_user($p[1] ?? '')) $f['doms'][$dom($p[0])]['gz'][] = $p[1]; break;
            case 'ssl':       if (valid_domain($p[0])) $f['ssl'][$p[0]] = $b64; break;
            case 'cron':      $f['cron'] = $b64; break;
            case 'plan':      $f['plan'] = mb_substr($first, 0, 100); break;
            case 'pkg':       $f['pkg'] = tr_kv($b64); break;
            case 'limits':    /* the account's own limits, in a package file's units (BWLIMIT here is bytes) */
                foreach (tr_kv($b64) as $k => $v)
                    $f['own'][$k] = $k === 'BWLIMIT' && ctype_digit($v) && (int)$v > 0 ? (string)(int)ceil((int)$v / 1048576) : $v;
                break;
            case 'disklimit': /* "2000M", "unlimited" (a quota, not in the users file) */
                $x = strtolower(trim((string)(json_decode($b64, true)['data']['acct'][0]['disklimit'] ?? '')));
                if ($x === 'unlimited' || $x === '0' || $x === '0m')
                    $f['own']['QUOTA'] = 'unlimited';
                elseif (preg_match('/^([0-9.]+)\s*([kmgt]?)b?$/', $x, $m))
                    $f['own']['QUOTA'] = (string)max(1, (int)ceil((float)$m[1] * array('' => 1, 'k' => 1 / 1024, 'm' => 1, 'g' => 1024, 't' => 1048576)[$m[2]]));
                break;
            case 'owner':     $f['owner'] = preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $first) ? $first : ''; break;
            case 'reseller':  /* its ACLs: "add-pkg,create-acct,..." (or a named list) */
                $f['reseller'] = array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', strtolower($first))),
                    function ($x) { return preg_match('/^[a-z0-9_.=-]{1,64}$/', $x); }));
                break;
            case 'prefs':     $f['prefs'] = $b64; break;
            case 'spambox':   $f['spambox'] = true; break;
            case 'ar':        if (preg_match('/^[A-Za-z0-9@._+=-]{1,200}$/', $arg) && $arg[0] !== '.') $f['ar'][$arg] = $b64; break;
            case 'dbs':       $f['dbs'] = (array)(json_decode($b64, true)['data'] ?? array()); break;
            case 'ftp':       /* "<login>:<hash>:<folder there 0|1>:<folder>" */
                foreach (explode("\n", $b64) as $l) {
                    $q = explode(':', rtrim($l, "\r"), 4);
                    if (count($q) === 4 && strpos($q[0], '@') > 0 && strlen($q[0]) <= 300 && $q[3] !== '' && $q[3][0] === '/')
                        $f['ftp'][] = array('login' => $q[0], 'hash' => $q[1], 'exists' => $q[2] === '1', 'dir' => $q[3]);
                }
                break;
            case 'ipmain':    $f['ip']['main'] = $ipn($first); break;
            case 'ipacct':    $f['ip']['acct'] = $ipn($first); break;
            case 'mailipall': $f['ip']['mailall'] = $ipn($first); break;
            case 'ipown':     foreach ($lines as $l) if (($x = $ipn($l)) !== '') $f['ip']['own'][] = $x; break;
            case 'ipnat':     /* cPanel behind NAT: "<local> <public>" */
                foreach ($lines as $l) { $q = preg_split('/\s+/', trim($l)); if (count($q) >= 2 && $ipn($q[0]) !== '' && $ipn($q[1]) !== '') $f['ip']['nat'][$ipn($q[0])] = $ipn($q[1]); }
                break;
            case 'mailip':    if (valid_domain($p[0]) && ($x = $ipn($p[1] ?? '')) !== '') $f['ip']['mail'][$p[0]] = $x; break;
        }
    }
    if ($f['home'] === '' || $f['home'][0] !== '/')
        throw new Exception('Could not read the home folder of the cPanel account.');
    return $f;
}

/* mailboxes of a domain from cPanel's ~/etc/<domain>/shadow: box => hash */
function tr_boxes($shadow) {
    $boxes = array();
    foreach (explode("\n", (string)$shadow) as $l) {
        $p = explode(':', trim($l));
        if (count($p) >= 2 && valid_email_user(strtolower($p[0])))
            $boxes[strtolower($p[0])] = $p[1];
    }
    return $boxes;
}

/* the cPanel account's mail domains: those with mailboxes, forwarders,
   autoresponders, domain filters or a default address that is not a refusal
   (its mail is refused here, as an unknown address; the rest comes along),
   and the parked domains made sites for their mail ($also) */
function tr_mail_domains(array $f, $u, array $also = array()) {
    $out = array();
    foreach ($f['doms'] as $d => $x) {
        $ar = false;
        foreach (array_keys($f['ar']) as $n)
            if (substr($n, -strlen($d) - 1) === '@'.$d || strpos($n, '@'.$d.'.') !== false)
                $ar = true;
        if (tr_boxes($x['shadow']) || tr_forwards($x['valiases'], $d, '')[0] || $ar
            || trim($x['vfilter']) !== '' || tr_catchall($x['valiases'], $u) !== '' || in_array($d, $also, true))
            $out[$d] = true;
    }
    return $out;
}

/* the default address (*) of cPanel's /etc/valiases/<domain> when it
   delivers somewhere ('' = none, :fail: / :blackhole:, or cPanel's own
   default: the account's system mailbox, which most domains have) */
function tr_catchall($text, $ruser) {
    foreach (explode("\n", (string)$text) as $line)
        if (preg_match('/^\*\s*:\s*(.*)$/', trim($line), $m)) {
            $v = trim(trim($m[1]), '"');
            return ($v === '' || $v[0] === ':' || $v === $ruser) ? '' : $v;
        }
    return '';
}

/*
 * cPanel's /etc/valiases/<domain> as forwarders: array(forwarders: local =>
 * array(to[], pipe), notes[]). cPanel leaves same-domain destinations
 * unqualified ("other"), so those get @domain. Its autoresponder pipe is
 * dropped (the autoresponder import makes it again), and so is the default
 * address (*): a catch-all is not taken.
 */
function tr_forwards($text, $domain, $ruser) {
    $fw = array();
    $notes = array();
    foreach (explode("\n", (string)$text) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || ($i = strpos($line, ':')) === false)
            continue;
        $k = strtolower(trim(substr($line, 0, $i)));
        $v = trim(substr($line, $i + 1));
        if (substr($k, -strlen($domain) - 1) === '@'.$domain)
            $k = substr($k, 0, -strlen($domain) - 1);
        if ($k === '*') {
            if (!preg_match('/^(:fail:|:blackhole:|"?:fail:|'.preg_quote($ruser, '/').'$)/', $v))
                $notes[] = "The default address of $domain went to \"$v\"; a catch-all is not taken.";
            continue;
        }
        if (!valid_email_user($k))
            continue;
        if (preg_match('/^"(.*)"$/', $v, $m))
            $v = trim($m[1]);
        if ($v !== '' && $v[0] === ':') {
            $notes[] = "$k@$domain answered \"".substr($v, 0, 60)."\" (".(strpos($v, ':blackhole:') === 0 ? 'discarded mail' : 'refused mail').'); not taken.';
            continue;
        }
        $to = array();
        $pipe = '';
        foreach (explode(',', $v) as $t) {
            $t = trim(trim($t), '"\'');
            if ($t === '')
                continue;
            if ($t[0] === '|') {
                if (strpos($t, 'autorespond') !== false)
                    continue;
                /* a Mailman list's address: the lists are taken by tr_mailman() */
                if (preg_match('#/mailman/mail/mailman\s#', $t))
                    continue;
                if ($pipe === '')
                    $pipe = trim(substr($t, 1));
                else
                    $notes[] = "$k@$domain: a second program ($t) is not taken.";
                continue;
            }
            if ($t === $ruser) {
                $notes[] = "$k@$domain also went to the cPanel account's own mailbox, which does not exist here.";
                continue;
            }
            if (strpos($t, '@') === false)
                $t .= '@'.$domain;
            if (valid_email_address(strtolower($t)))
                $to[] = strtolower($t);
            else
                $notes[] = "$k@$domain: \"$t\" is not an address; left out.";
        }
        if ($to || $pipe !== '')
            $fw[$k] = array('to' => array_values(array_unique($to)), 'pipe' => $pipe);
    }
    return array($fw, $notes);
}

/* certificate blocks of cPanel's apache_tls/<vhost>/combined: array(key, leaf + chain) */
function tr_cert_split($pem) {
    $key = preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----.+?-----END [A-Z ]*PRIVATE KEY-----/s', (string)$pem, $m) ? $m[0] : '';
    preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', (string)$pem, $c);
    return array($key, implode("\n", $c[0]));
}


/* ======================================================================== */

function tr_account(array $a) {
    global $db, $ini, $JOB, $SSH;
    $u = $a['user'];
    $parts = $JOB['parts'];

    /* ---- what is there ---- */
    tr_step($u, 'Reading the cPanel account');
    $r = transfer_sites($SSH, array($u));
    if ($r['error'] !== '')
        throw new Exception($r['error']);
    $sites = $r['accounts'][0]['sites'] ?? array();
    $main = $r['accounts'][0]['domain'] ?? '';
    if ($main === '' || !$sites)
        throw new Exception("The cPanel server shows no sites for $u.");
    /* parked domains with mail (chosen on the Transfer step): an alias here
       cannot have mail, so each becomes a site of its own showing the same
       folder (its docroot on cPanel: the main site's, or its parent's) */
    $park_addon = array_flip((array)($a['park_addon'] ?? array()));
    $main_docroot = '';
    foreach ($sites as $s)
        if ($s['type'] === 'main')
            $main_docroot = (string)$s['docroot'];
    foreach ($sites as $i => $s)
        if ($s['type'] === 'parked' && isset($park_addon[$s['domain']])) {
            $sites[$i]['type'] = 'addon';
            $sites[$i]['parked'] = true;
            $sites[$i]['twin'] = '';
            if ((string)$s['docroot'] === '')
                $sites[$i]['docroot'] = $main_docroot;
        }
    $f = tr_facts($u, $sites);
    $home = rtrim($f['home'], '/');
    $main_site = null;
    foreach ($sites as $s)
        if ($s['type'] === 'main')
            $main_site = $s;
    $maildoms = tr_mail_domains($f, $u, array_keys($park_addon));
    tr_log($u, 'Sites: '.implode(', ', array_map(function ($s) { return $s['domain'].' ('.$s['type'].')'; }, $sites)));
    tr_ip_map($u, $sites, $f);
    if ($f['suspended'])
        tr_warn($u, 'The account is suspended on the cPanel server; it is active here.');

    /* room for it */
    $size = 0;
    if (preg_match('/^([0-9.]+)([KMGT]?)$/i', (string)$a['diskused'], $m))
        $size = (float)$m[1] * array('' => 1048576, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, 'T' => 1099511627776)[strtoupper($m[2])];
    $free = (float)@disk_free_space('/home');
    if ($size > 0 && $free > 0 && $size * 1.1 > $free)
        throw new Exception('Not enough space in /home: the account uses about '.transfer_bytes($size).', '.transfer_bytes($free).' is free.');

    /* ---- 1. the account ---- */
    tr_step($u, 'Account');
    $marker = tr_marker($u);
    $acct = account_get($db, $u);
    if ($acct) {
        $marker = tr_marker_check($u, $acct, $main);
    } else {
        if (($o = account_get($db, '', $main)))
            throw new Exception("$main is already the domain of the account {$o['user']} here.");
        if (($o = addon_domain_get($ini, $main)))
            throw new Exception("$main is already a site of the account {$o['user']} here.");
        $php = tr_local_php($u, (string)($main_site['version'] ?? ''), $main);
        $sh = basename($f['shell']);
        $shell = $sh === 'jailshell' ? 'jailed' : (in_array($sh, array('noshell', 'nologin', 'false'), true) ? 'none' : 'full');
        if ($shell === 'full' && !account_shell_full_allowed())
            $shell = 'jailed';
        $r = account_create($db, array('user' => $u, 'domain' => $main, 'password' => bin2hex(random_bytes(12)),
                                       'email' => !empty($parts['mail']) && $maildoms, 'mail_dns' => false, 'www' => true, 'dns' => false, 'letsencrypt' => false,
                                       'php' => $php, 'shell' => $shell));
        if (empty($r['ok']))
            throw new Exception('The account was not made: '.$r['error']);
        $marker = tr_marker($u, array('job' => $JOB['id'], 'server' => $JOB['server'], 'remote_user' => $u, 'created' => time(),
                                      'uid' => (int)$r['data']['uid'], 'dbs' => array(), 'dbusers' => array()));
        tr_log($u, "Account $u made with $main (PHP ".($php ?: 'default').", shell $shell).");
        tr_warnings($u, $r);
        $acct = account_get($db, $u);
    }
    /* the cPanel password, as it is (its hash) */
    tr_system_hash($u, $f['hash']);
    tr_contact($u, $f['contact'], $marker);

    /* its language in cPanel: an add-on keeps it (the account panel, for 2083) */
    /* 'english' = an old cPanel name of en */
    if (!in_array(strtolower($f['locale']), array('', 'en', 'english'), true)) {
        $lines = plugin_filter('transfer.locale', array(), $u, $f['locale']);
        if ($lines)
            tr_lines($u, $lines);
        else
            tr_log($u, 'Language in cPanel: '.$f['locale'].' (not taken: no add-on here keeps a language for the account).');
    }

    /* ---- 2. sites ---- */
    tr_step($u, 'Sites');
    $folders = array('public_html');
    $here_sites = array($main => true);
    foreach ($sites as $s) {
        $d = $s['domain'];
        if ($s['type'] === 'main' || $s['type'] === 'parked')
            continue;
        if (substr($d, 0, 2) === '*.') {
            tr_warn($u, "$d (all subdomains) is not taken: here that is an alias of the main site (Domains > Aliases).");
            continue;
        }
        $docroot = rtrim((string)$s['docroot'], '/');
        if (strpos($docroot, $home.'/') !== 0) {
            tr_warn($u, "$d: its folder $docroot is outside the home folder; the site is not made.");
            continue;
        }
        $folder = substr($docroot, strlen($home) + 1);
        /* cPanel lets an addon / parked domain show the main site's folder */
        $shared = $folder === 'public_html';
        if (($o = addon_domain_get($ini, $d))) {
            if ($o['user'] !== $u) {
                tr_warn($u, "$d is already a site of the account {$o['user']} here; left out.");
                continue;
            }
            tr_log($u, "$d: already here.");
        } else {
            $r = domain_addon_add($u, $d, $folder, null, isset($maildoms[$d]) && !empty($parts['mail']), $shared);
            if (empty($r['ok'])) {
                tr_warn($u, "$d was not made: ".$r['error'].' (its files still come with the home folder).');
                continue;
            }
            tr_log($u, "$d made (~/$folder".($shared ? ', the main site\'s folder, as on cPanel' : '').')'
                       .(!empty($s['parked']) ? ': parked on cPanel, a site of its own here so it keeps its mail.' : '.'));
            tr_warnings($u, $r, "$d: ");
        }
        $folders[] = $folder;
        $here_sites[$d] = true;
    }
    foreach ($sites as $s) {
        if (!isset($here_sites[$s['domain']]) || (string)$s['version'] === '')
            continue;
        $want = tr_local_php($u, $s['version'], $s['domain']);
        $cur = php_site($u, $s['domain']);
        if ($want !== '' && $cur && $cur['version'] !== $want) {
            $r = php_version_set($u, $s['domain'], $want);
            if (empty($r['ok']))
                tr_warn($u, $s['domain'].': PHP '.$want.' was not set: '.$r['error']);
            else
                tr_log($u, $s['domain'].': PHP '.$want.'.');
        }
    }
    $have_alias = array_column(domain_aliases($u), 'alias');
    foreach ($sites as $s) {
        if ($s['type'] !== 'parked' || in_array($s['domain'], $have_alias, true))
            continue;
        $r = domain_alias_add($u, $s['domain'], false);
        if (empty($r['ok']))
            tr_warn($u, "Alias {$s['domain']} was not added: ".$r['error']);
        else
            tr_log($u, "Alias {$s['domain']} added.");
    }

    /* ---- 3. files ---- */
    $mail_bytes = 0;
    foreach ($f['doms'] as $x)
        $mail_bytes += $x['maildu'];
    if (!empty($parts['files'])) {
        tr_step($u, 'Files');
        /* the welcome page a new site gets, so the site's own index.html is not hidden behind it */
        $tpl = (string)@file_get_contents(_PATH.'/scripts/templates/default-template.html');
        foreach (array_unique($folders) as $fo) {
            $rd = files_read($u, $fo.'/index.php');
            if ($tpl !== '' && !empty($rd['ok']) && (string)($rd['data']['content'] ?? '') === $tpl)
                files_delete($u, array($fo.'/index.php'));
        }
        $script = <<<'SH'
cd "$1" || exit 3
set --
for n in .[!.]* ..?* *; do
  [ -e "$n" ] || [ -L "$n" ] || continue
  case "$n" in
    mail|etc|tmp|logs|access-logs|ssl|.cpanel|.trash|.caldav|.cphorde|.spamassassin|.autorespond|.cagefs|.cl.selector|.cpaddons|.sqmaildata|.contactemail|.lastlogin|.bash_profile|.bashrc|.bash_logout|.MirrorSearch|.cpobjcache) continue ;;
    www) [ -L www ] && continue ;;
  esac
  set -- "$@" "$n"
done
[ $# -gt 0 ] || exit 0
exec nice -n 10 ionice -c2 -n7 tar --numeric-owner -cf - -- "$@"
SH;
        $remote = 'set -- '.escapeshellarg($home)."\n".$script;
        $local = 'runuser -u '.escapeshellarg($u).' -- tar -xpf - -C '.escapeshellarg('/home/'.$u).' --no-overwrite-dir --no-same-owner';
        list($ok, $bytes, $e) = tr_pipe($u, $remote, $local, 'Copying the home folder', max(0, $size - $mail_bytes));
        tr_log($u, 'Copied '.transfer_bytes($bytes).'.');
        if (!$ok)
            tr_warn($u, 'The copy of the home folder reported problems'.($e !== '' ? ":\n".$e : '.'));
        tr_cpanel_paths($u);
        tr_htpasswds($u);
        tr_cpanel_protected($u);
        tr_awstats($u, $home, $sites);
    }
    if ($f['ftp'])
        tr_ftp($u, $f['ftp'], $home, !empty($parts['ftp']));

    /* ---- 4. databases ---- */
    if (!empty($parts['databases'])) {
        $dbmap = array();
        foreach ((array)($f['dbs']['mysql_databases'] ?? array()) as $name => $users)
            if (is_string($name))
                $dbmap[$name] = array_values(array_filter((array)$users, 'is_string'));
        tr_cpanel_unlisted_dbs($u, $dbmap);
        tr_databases($u, $dbmap, $marker);
    }

    /* ---- 5. mail ---- */
    if (!empty($parts['mail']) && $maildoms)
        tr_mail($u, $f, $maildoms, $home);

    /* ---- 6. cron jobs ---- */
    if (!empty($parts['cron']) && trim($f['cron']) !== '') {
        tr_step($u, 'Cron jobs');
        $cr = transfer_cron_convert($f['cron'], $u, $u, cron_account_php($u));
        foreach ($cr['jobs'] as $j) {
            $res = cron_add($u, array('type' => 'command', 'command' => $j['command'], 'schedule' => $j['schedule'], 'name' => 'From cPanel', 'on' => $j['on']));
            if (!empty($res['ok']))
                tr_log($u, ($j['on'] ? '   ' : '   [paused] ').$j['schedule'].' '.$j['command']);
            elseif (strpos((string)($res['error'] ?? ''), 'already') !== false)
                tr_log($u, '   (already there) '.$j['schedule'].' '.$j['command']);
            else
                tr_warn($u, 'Not added: '.$j['schedule'].' '.$j['original'].' - '.($res['error'] ?? 'unknown error'));
            foreach ($j['notes'] as $n)
                tr_warn($u, $n);
        }
        foreach ($cr['skipped'] as $sk)
            tr_warn($u, 'Not taken: '.$sk[0].' - '.$sk[1]);
        foreach ($cr['notes'] as $n)
            tr_log($u, '   '.$n);
    }

    /* ---- 7. certificates ---- */
    if (!empty($parts['ssl']) && $f['ssl']) {
        tr_step($u, 'Certificates');
        $reload = false;
        foreach ($f['ssl'] as $d => $pem) {
            if (!isset($here_sites[$d]))
                continue;
            list($key, $chain) = tr_cert_split($pem);
            if (tr_certificate($u, $d, $key, $chain))
                $reload = true;
        }
        if ($reload) {
            $ws = web_server(web_front($ini));
            shell_exec('systemctl reload '.escapeshellarg($ws['service']).' 2>&1');
        }
    }

    /* ---- 8. package and owner (last: a package's disk quota must not stop the copy) ---- */
    if (!empty($parts['packages'])) {
        tr_step($u, 'Package and owner');
        tr_package_owner($u, $f);
    }

    /* ---- after ---- */
    tr_step($u, 'Finishing');
    if (function_exists('wordpress_scan')) {
        $w = wordpress_scan($u);
        $n = is_array($w) ? count((array)($w['data']['sites'] ?? ($w['data'] ?? array()))) : 0;
        if (!empty($w['ok']))
            tr_log($u, 'WordPress sites found: '.$n.'.');
    }
    /* Joomla, Drupal, Nextcloud... in its sites: into the app installer's list, fitted to this server */
    if (!empty($parts['files']) && function_exists('installer_scan')) {
        $r = installer_scan($u, true);
        if (!empty($r['ok'])) {
            if ($r['data']['added'] || $r['data']['skipped'])
                tr_log($u, 'App installer: '.$r['message']);
            tr_warnings($u, $r);
        } else
            tr_warn($u, 'The sites were not looked at for apps of the app installer: '.$r['error']);
    }
    return true;
}

/*
 * cPanel's FTP accounts of the account (name@domain logins): the Pure-FTPd
 * add-on makes them with the same password hash and folder (filter
 * transfer.ftp). Without the add-on, or with the part not chosen, they are
 * only named in the log.
 */
function tr_ftp($u, array $users, $home, $take) {
    $n = count($users);
    $list = implode(', ', array_column($users, 'login'));
    $what = $n.' FTP account'.($n === 1 ? '' : 's');
    if (empty(transfer_caps()['ftp'])) {
        tr_warn($u, "$what on cPanel not taken: this server has no FTP server add-on (Reqad Pure-FTPd). Make ".($n === 1 ? 'it' : 'them')." again after installing it: $list.");
        return;
    }
    if (!$take) {
        tr_log($u, "$what on cPanel not taken (not chosen): $list.");
        return;
    }
    tr_step($u, 'FTP accounts', (string)$n);
    tr_lines($u, plugin_filter('transfer.ftp', array(), $u, array('home' => $home, 'users' => $users)));
}

/* KEY=VALUE lines (cPanel's users and packages files) */
function tr_kv($text) {
    $kv = array();
    foreach (explode("\n", (string)$text) as $l)
        if (preg_match('/^([A-Za-z0-9_]{1,64})=(.*)$/', rtrim($l, "\r"), $m))
            $kv[strtoupper($m[1])] = mb_substr(trim($m[2]), 0, 200);
    return $kv;
}

/* What cPanel has of a reseller: limits (reseller-limits.yaml through
   cPanel's own perl, and whmapi1 getresellerlimits), private name servers,
   addresses, its packages (name => KEY=VALUE) and how many accounts it owns. */
function tr_reseller_facts($u) {
    $script = <<<'SH'
u="$1"
b64() { [ -f "$1" ] && [ ! -L "$1" ] && base64 -w0 < "$1" 2>/dev/null; echo; }
P=/usr/local/cpanel/3rdparty/bin/perl
echo "@@RQ limits"
[ -x "$P" ] && [ -f /var/cpanel/reseller-limits.yaml ] && "$P" -MYAML::Syck -MJSON::XS -e 'my $d = YAML::Syck::LoadFile("/var/cpanel/reseller-limits.yaml"); my $r = (ref $d->{data} eq "HASH" ? $d->{data}{$ARGV[0]} : undef) // $d->{$ARGV[0]} // {}; print JSON::XS->new->canonical->encode($r)' "$u" 2>/dev/null | base64 -w0
echo
echo "@@RQ limitsapi"; whmapi1 --output=json getresellerlimits user="$u" 2>/dev/null | base64 -w0; echo
echo "@@RQ ns"; grep -m1 "^$u:" /var/cpanel/resellers-nameservers 2>/dev/null | cut -d: -f2-
echo "@@RQ mainip"; head -c 100 "/var/cpanel/mainips/$u" 2>/dev/null; echo
echo "@@RQ dips"; head -n 100 "/var/cpanel/dips/$u" 2>/dev/null
for p in /var/cpanel/packages/"$u"_*; do
  [ -f "$p" ] && [ ! -L "$p" ] || continue
  echo "@@RQ pkg $(printf '%s' "${p##*/}" | base64 -w0)"; b64 "$p"
done
echo "@@RQ owns"; grep -lx "OWNER=$u" /var/cpanel/users/* 2>/dev/null | grep -v "/$u\$" | wc -l
SH;
    $out = tr_remote($script, array($u), 120);
    $r = array('limits' => array(), 'limits_api' => array(), 'ns' => array(), 'mainip' => '', 'ips' => array(), 'packages' => array(), 'owns' => 0);
    $ipn = function ($x) { $b = @inet_pton(trim((string)$x)); return $b === false ? '' : (string)inet_ntop($b); };
    foreach (transfer_sections($out) as $s) {
        list($name, $arg, $lines) = $s;
        $first = trim((string)($lines[0] ?? ''));
        $b64 = $first === '' ? '' : (string)base64_decode($first, true);
        switch ($name) {
            case 'limits':    $r['limits'] = (array)json_decode($b64, true); break;
            case 'limitsapi': $r['limits_api'] = (array)(json_decode($b64, true)['data'] ?? array()); break;
            case 'ns':
                foreach (preg_split('/[\s,;]+/', strtolower($first), -1, PREG_SPLIT_NO_EMPTY) as $n)
                    if (valid_domain(rtrim($n, '.')))
                        $r['ns'][] = rtrim($n, '.');
                break;
            case 'mainip':    $r['mainip'] = $ipn($first); break;
            case 'dips':      foreach ($lines as $l) if (($x = $ipn($l)) !== '') $r['ips'][] = $x; break;
            case 'pkg':
                $n = (string)base64_decode($arg, true);
                if ($n !== '' && strlen($n) <= 200 && !preg_match('/[\x00-\x1f\/]/', $n))
                    $r['packages'][$n] = tr_kv($b64);
                break;
            case 'owns':      $r['owns'] = (int)$first; break;
        }
    }
    $r['ns'] = array_values(array_unique($r['ns']));
    return $r;
}

/* Databases MySQL has under the account's prefix (its user name, or the first
   8 letters of it: cPanel's older prefix) that cPanel's list for the account
   leaves out. Only cPanel's list is copied, so these are named, never taken:
   one found only by the 8-letter prefix may be another account's. Changes
   nothing on either side. */
function tr_cpanel_unlisted_dbs($u, array $dbmap) {
    if (!preg_match('/^[a-z0-9][a-z0-9.-]{0,31}$/', $u))
        return;
    $like = function ($p) { return "s.SCHEMA_NAME LIKE '".str_replace('_', '\\\\_', $p)."\\\\_%'"; };
    $where = $like($u).(strlen($u) > 8 ? ' OR '.$like(substr($u, 0, 8)) : '');
    $sql = 'SELECT s.SCHEMA_NAME, COUNT(t.TABLE_NAME), COALESCE(SUM(t.DATA_LENGTH + t.INDEX_LENGTH), 0)'
         .' FROM information_schema.SCHEMATA s LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = s.SCHEMA_NAME'
         ." WHERE $where GROUP BY s.SCHEMA_NAME ORDER BY s.SCHEMA_NAME";
    $out = tr_remote('mysql -N -B -e '.escapeshellarg($sql).' 2>/dev/null', array(), 60);
    $listed = array_change_key_case(array_fill_keys(array_keys($dbmap), true));
    foreach (explode("\n", (string)$out) as $l) {
        $p = explode("\t", rtrim($l, "\r"));
        if (count($p) !== 3 || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,63}$/', $p[0]) || isset($listed[strtolower($p[0])]))
            continue;
        $what = (int)$p[1] === 0 ? 'it is empty (no tables)'
              : 'it has '.(int)$p[1].' tables, '.transfer_bytes((int)$p[2]);
        $whose = stripos($p[0], $u.'_') === 0 ? '' : ' (it may belong to another account starting with "'.substr($u, 0, 8).'")';
        tr_warn($u, "Database {$p[0]} is on the old server but cPanel does not list it for this account, so it was not copied: $what$whose.");
    }
}

/* cPanel settings in its files that do not work here: PHP settings naming
   cPanel's folders (its MultiPHP INI Editor writes session.save_path =
   /var/cpanel/php/sessions/ea-phpXY into .user.ini), .htaccess Options
   Apache refuses here (FollowSymLinks...: error 500) and, with PHP-FPM, bare
   .htaccess php_value lines (error 500 without mod_lsapi / mod_php: moved to
   the folder's .user.ini). Changed as the account,
   the file as it was kept beside it. */
function tr_cpanel_paths($u) {
    $r = transfer_cpanel_paths($u, true);
    if (empty($r['ok'])) {
        tr_warn($u, $r['error']);
        return;
    }
    foreach ($r['data']['files'] as $x) {
        $what = '~/'.$x['path'].': '.implode('; ', array_map(function ($l) { return mb_strimwidth($l, 0, 160, '...'); }, $x['lines']));
        if ($x['fixed'])
            tr_log($u, 'cPanel setting that does not work here changed in '.$what.' (the file as it was: '.basename($x['path']).'.from-cpanel).');
        else
            tr_warn($u, 'cPanel setting that does not work here left in '.$what.': '.$x['error'].'.');
        /* "Options All -Indexes" is boilerplate; only a folder that asked for CGI / SSI by name is worth a look */
        if ($x['fixed'] && preg_match('/not possible here: [^)]*\b(ExecCGI|Includes)\b/i', implode(' ', $x['lines'])))
            tr_warn($u, '~/'.$x['path'].': CGI scripts / server-side includes do not run on this server.');
    }
    if (!$r['data']['complete'])
        tr_warn($u, 'The home folder has more than 250,000 folders: only the first were looked at for cPanel settings that do not work here.');
}

/*
 * cPanel's Directory Privacy (password protected folders) as the account
 * panel's password protected directories. cPanel keeps a folder's users in
 * ~/.htpasswds/<folder>/passwd and protects it with a section of the folder's
 * .htaccess (AuthUserFile naming that file, Require valid-user): a passwd file
 * whose folder's .htaccess no longer names it is a leftover and is not taken.
 * Read AS the account from the copied home (files_list / files_read), never as
 * root. The users keep their passwords (the hashes are taken as they are);
 * cPanel's section is then taken out of the .htaccess, so only the panel's
 * protection asks (with Apache behind nginx both would, and a password changed
 * in the panel would then be refused by the old file). ~/.htpasswds stays.
 */
function tr_cpanel_protected($u) {
    $folders = array();
    $todo = array('.htpasswds');
    for ($n = 0; $todo && $n < 2000; $n++) {
        $dir = array_shift($todo);
        $r = files_list($u, $dir);
        if (empty($r['ok']))
            continue;
        foreach ((array)$r['data']['entries'] as $e) {
            if (!empty($e['bad']))
                continue;
            if ($e['t'] === 'd' && substr_count($dir, '/') < 30)
                $todo[] = $dir.'/'.$e['n'];
            elseif ($e['t'] === 'f' && $e['n'] === 'passwd' && $dir !== '.htpasswds')
                $folders[] = substr($dir, strlen('.htpasswds/'));
        }
    }
    if (!$folders)
        return;
    sort($folders);
    $dirs = $clean = array();
    foreach ($folders as $folder) {
        $ht = tr_cpanel_protect_rules($u, $folder);
        if ($ht === null) {
            tr_log($u, "~/.htpasswds/$folder/passwd: ~/$folder is not password protected on cPanel (its .htaccess does not use it), not taken.");
            continue;
        }
        if (($e = protect_folder_error($folder)) !== '') {
            tr_warn($u, "~/$folder was password protected on cPanel and is not here: $e Its .htaccess still asks for the password on Apache only.");
            continue;
        }
        $pw = files_read($u, '.htpasswds/'.$folder.'/passwd');
        if (empty($pw['ok'])) {
            tr_warn($u, "~/$folder was password protected on cPanel, but its users could not be read: ".$pw['error']);
            continue;
        }
        $users = array();
        foreach (preg_split('/\r?\n/', (string)$pw['data']['content']) as $l) {
            $l = trim($l);
            if ($l === '' || $l[0] === '#')
                continue;
            $p = explode(':', $l, 2);
            if (count($p) === 2)
                $users[$p[0]] = $p[1];
        }
        /* cPanel's names ("Protected 'docs'") may have characters a sign-in box here cannot show */
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ._,:!()@&+-]+/', ' ', $ht['name'])));
        $name = ltrim(substr($name, 0, 60), ' ._,:!()@&+-');
        $dirs[] = array('folder' => $folder, 'name' => $name !== '' ? $name : 'Protected area', 'users' => $users);
        $clean[$folder] = $ht;
        if (!$users)
            tr_warn($u, "~/$folder had no users on cPanel: protected here too, so nobody can open it until a user is added.");
    }
    if (!$dirs)
        return;
    foreach (tr_protected_import($u, $dirs, 'users and passwords as they were on cPanel') as $folder)
        if (isset($clean[$folder]))
            tr_cpanel_protect_unhook($u, $folder, $clean[$folder]);
}

/* What the folder's .htaccess says about its cPanel password: null when it
   does not use ~/.htpasswds/<folder>/passwd, else array(name, content, mtime,
   lines = the line numbers to take out (cPanel's own section, or the four
   lines when written without it), or null when they cannot be told apart). */
function tr_cpanel_protect_rules($u, $folder) {
    $r = files_read($u, $folder.'/.htaccess');
    if (empty($r['ok']))
        return null;
    $lines = preg_split('/\n/', (string)$r['data']['content']);
    $depth = 0;
    $found = array();
    $marks = array();
    $suffix = '/.htpasswds/'.$folder.'/passwd';
    foreach ($lines as $i => $l) {
        $t = trim($l);
        if (strpos($t, 'cp:ppd') !== false && $t[0] === '#')
            $marks[] = $i;
        if ($t === '' || $t[0] === '#')
            continue;
        if (preg_match('#^</#', $t)) {
            $depth = max(0, $depth - 1);
            continue;
        }
        if ($t[0] === '<') {
            $depth++;
            continue;
        }
        if ($depth > 0)
            continue;
        if (preg_match('/^AuthUserFile\s+"?([^"]+?)"?\s*$/i', $t, $m)) {
            if (substr($m[1], -strlen($suffix)) === $suffix)
                $found['file'][] = $i;
        } elseif (preg_match('/^AuthName\s+"?(.*?)"?\s*$/i', $t, $m))
            $found['name'][$i] = $m[1];
        elseif (preg_match('/^AuthType\s+Basic$/i', $t))
            $found['type'][] = $i;
        elseif (preg_match('/^Require\s+valid-user$/i', $t))
            $found['require'][] = $i;
        elseif (preg_match('/^(Auth|Require\b|Satisfy\b)/i', $t))
            $found['other'][] = $i;
    }
    if (empty($found['file']) || empty($found['require']))
        return null;
    $found += array('name' => array(), 'type' => array(), 'other' => array());
    $name = $found['name'] ? (string)end($found['name']) : '';
    $take = null;
    if ($marks) {
        /* cPanel's section: its marker comments and only these directives between them */
        $take = range(min($marks), max($marks));
        foreach ($take as $i) {
            $t = trim($lines[$i]);
            if ($t !== '' && $t[0] !== '#' && !preg_match('/^(AuthType|AuthName|AuthUserFile|Require)\s/i', $t))
                $take = null;
            if ($take === null)
                break;
        }
    } elseif (empty($found['other']) && count($found['file']) === 1 && count($found['require']) === 1
              && count($found['type']) === 1 && count($found['name']) <= 1) {
        $take = array_merge($found['file'], $found['require'], $found['type'], array_keys($found['name']));
        sort($take);
    }
    return array('name' => $name, 'content' => (string)$r['data']['content'], 'mtime' => (int)$r['data']['mtime'], 'lines' => $take);
}

function tr_cpanel_protect_unhook($u, $folder, array $ht) {
    if ($ht['lines'] === null) {
        tr_warn($u, "~/$folder/.htaccess still has its cPanel password lines (AuthUserFile ~/.htpasswds/$folder/passwd...): "
                    .'take them out, the panel\'s protection now asks for the password.');
        return;
    }
    $lines = preg_split('/\n/', $ht['content']);
    foreach ($ht['lines'] as $i)
        unset($lines[$i]);
    $text = implode("\n", $lines);
    if (trim($text) === '') {
        $r = files_delete($u, array($folder.'/.htaccess'));
        $what = 'the file had nothing else, so it was removed';
    } else {
        $r = files_save($u, $folder.'/.htaccess', $text, $ht['mtime']);
        $what = 'the rest of the file kept';
    }
    if (empty($r['ok']))
        tr_warn($u, "~/$folder/.htaccess: cPanel's password lines could not be taken out (".$r['error'].'); take them out by hand.');
    else
        tr_log($u, "~/$folder/.htaccess: cPanel's password lines taken out ($what); the panel's protection asks now.");
}

/* Step 8: the package the account had on cPanel and who owned it. Core only
   reads; the add-ons decide (their lines go to the log, "!" = to check). */
function tr_package_owner($u, array $f) {
    global $JOB;
    $caps = transfer_caps();
    $owner = ($f['owner'] === 'root' || $f['owner'] === $u) ? '' : $f['owner'];
    $plan = $f['plan'] === 'undefined' ? '' : $f['plan'];
    /* cPanel names a reseller's packages "<reseller>_<name>" */
    $pkg_owner = '';
    foreach (array_filter(array($owner, $f['reseller'] !== null ? $u : '')) as $o)
        if (strpos($plan, $o.'_') === 0)
            $pkg_owner = $o;
    /* cPanel copies a package's limits onto each account that gets it, so an
       account keeps them when its package is gone (one moved from another
       cPanel server has no file here): the package is then made from those */
    $pkg = $f['pkg'];
    $from = 'package';
    $own_ok = isset($f['own']['QUOTA']) && count($f['own']) > 1;
    if ($plan !== '' && $pkg === null && $own_ok) {
        $pkg = $f['own'];
        $from = 'account';
    }
    $cp = array('server' => $JOB['server'], 'plan' => $plan, 'package' => $pkg, 'package_from' => $from,
                'limits' => $own_ok ? $f['own'] : null, 'package_owner' => $pkg_owner, 'owner' => $owner, 'reseller' => null);
    $pnote = '';
    if ($plan !== '' && $f['pkg'] === null)
        $pnote = $from === 'account' ? " (not on this cPanel server: made from the account's own limits there)" : ' (no settings found)';
    tr_log($u, 'On cPanel: package '.($plan !== '' ? $plan.$pnote : 'none')
               .', owner '.($owner !== '' ? $owner : 'root').($f['reseller'] !== null ? ', a reseller' : '').'.');
    if ($f['reseller'] !== null) {
        $cp['reseller'] = tr_reseller_facts($u) + array('acls' => $f['reseller']);
        $mail = '';
        foreach ($JOB['accounts'] as $a)
            if ($a['user'] === $u)
                $mail = (string)($a['reseller_email'] ?? '');
        $cp['reseller']['email'] = $mail !== '' ? $mail : $f['contact'];
        if (empty($caps['resellers']))
            tr_warn($u, 'It is a reseller on cPanel; this server has no resellers (Reqad Reseller), so it is an ordinary account here.');
        else
            tr_lines($u, plugin_filter('transfer.reseller', array(), $u, $cp));
    }
    if ($plan !== '' && empty($caps['packages']))
        tr_log($u, 'This server has no hosting packages (Reqad Hosting Pro): the account has none.');
    if ($owner !== '' && empty($caps['resellers']))
        tr_warn($u, "It belongs to reseller $owner on cPanel; here it is the server admin's.");
    tr_lines($u, plugin_filter('transfer.account', array(), $u, $cp));
}

function tr_mail($u, array $f, array $maildoms, $home) {
    global $JOB;
    tr_step($u, 'Email', count($maildoms).' mail domain'.(count($maildoms) === 1 ? '' : 's'));
    $stage = TR_VAR.'/'.$JOB['id'].'/'.$u;
    if (!is_dir($stage))
        mkdir($stage, 0700, true);
    $tar_doms = array();
    $skip = array();
    $here = array();   /* domain/box of the mailboxes that are here */
    $made = $weak = 0;
    foreach (array_keys($maildoms) as $d) {
        $x = $f['doms'][$d];
        if (!email_domain_exists($d)) {
            tr_warn($u, "Mail is not on for $d here, so its mail is not taken.");
            unset($maildoms[$d]);
            continue;
        }
        /* mailboxes, with the cPanel passwords */
        foreach (tr_boxes($x['shadow']) as $box => $hash) {
            $email = $box.'@'.$d;
            if (in_array($box, $x['mdbox'], true)) {
                tr_warn($u, "$email: stored in cPanel's mdbox format, which is not copied; the mailbox is made empty.");
                $skip[] = $d.'/'.$box;
            }
            if (!in_array($email, mailbox_list(true), true)) {
                $r = email_create(array('email' => $email, 'password' => mailbox_random_password()));
                if (empty($r['ok'])) {
                    tr_warn($u, "$email was not made: ".$r['error']);
                    $skip[] = $d.'/'.$box;
                    continue;
                }
                tr_warnings($u, $r, "$email: ");
                $made++;
            }
            /* cPanel's "Suspend login" puts '!!' in front of the hash; here
               the login is turned off with one '!' (password kept behind it) */
            $login_off = strncmp($hash, '!!', 2) === 0;
            if ($login_off)
                $hash = '!'.substr($hash, 2);
            $e = mailbox_set_hash($email, $hash);
            if ($e !== '')
                tr_warn($u, "$email: the cPanel password was not set ($e); it has a random one.");
            else {
                if ($login_off)
                    tr_log($u, "$email: its login is suspended on cPanel, so it is turned off here too (its password is kept for when it is turned on).");
                if (tr_weak_hash(ltrim($hash, '!')))
                    $weak++;
            }
            $here[] = $d.'/'.$box;
        }
        if (tr_boxes($x['shadow']))
            $tar_doms[] = $d;
    }
    tr_log($u, 'Mailboxes: '.$made.' made.');
    tr_weak_hashes($u, $weak);

    /* gzipped messages (cPanel's mail compression): Dovecot here must read
       them before they arrive, or clients get errors / gzip bytes for them */
    $gz = array();
    foreach ($tar_doms as $d)
        foreach ($f['doms'][$d]['gz'] as $box)
            if (in_array($d.'/'.$box, $here, true))
                $gz[] = $box.'@'.$d;
    if ($gz || ($f['gzon'] && $tar_doms))
        tr_mail_compressed($u, $gz);

    /* the mail itself, as the account (dovecot builds its indexes again) */
    if ($tar_doms) {
        $mb = 0;
        foreach ($tar_doms as $d)
            $mb += $f['doms'][$d]['maildu'];
        $st = files_run($u, array('verb' => 'stat', 'path' => 'mail'));
        if (empty($st['ok']))
            files_mkdir($u, 'mail');
        $ex = '';
        foreach ($skip as $s)
            $ex .= ' --exclude='.escapeshellarg($s);
        $remote = 'cd '.escapeshellarg($home.'/mail').' && exec nice -n 10 ionice -c2 -n7 tar --numeric-owner -cf -'
                . " --exclude='dovecot.index*' --exclude='dovecot.list.index*' --exclude=maildirsize --exclude='*.lock'".$ex
                . ' -- '.implode(' ', array_map('escapeshellarg', $tar_doms));
        $local = 'runuser -u '.escapeshellarg($u).' -- tar -xpf - -C '.escapeshellarg('/home/'.$u.'/mail').' --no-overwrite-dir --no-same-owner';
        list($ok, $bytes, $e) = tr_pipe($u, $remote, $local, 'Copying mail', $mb);
        tr_log($u, 'Mail: '.transfer_bytes($bytes).' copied.');
        if (!$ok)
            tr_warn($u, 'The copy of the mail reported problems'.($e !== '' ? ":\n".$e : '.'));
        /* the old server showed every folder under INBOX (INBOX.Sent...): the
           same names here, so mail apps download nothing again (their cache
           is keyed by the folder's name); a mailbox that could not get them
           still gets the INBOX. names for apps that ask for them */
        $boxes = array();
        foreach ($here as $db) {
            list($d, $box) = explode('/', $db, 2);
            $boxes[] = $box.'@'.$d;
        }
        $left = tr_mail_layout($u, $boxes);
        if ($left)
            tr_inbox_compat($u, $left, false);
    }

    foreach (array_keys($maildoms) as $d) {
        $x = $f['doms'][$d];
        /* forwarders */
        list($fws, $notes) = tr_forwards($x['valiases'], $d, $u);
        foreach ($fws as $local => $fw) {
            $email = $local.'@'.$d;
            if (forwarder_get($email)) {
                tr_log($u, "   $email: forwarder already here.");
                continue;
            }
            $r = forwarder_create(array('email' => $email, 'to' => $fw['to'], 'pipe' => $fw['pipe']));
            if (empty($r['ok']) && $fw['pipe'] !== '' && $fw['to']) {
                tr_warn($u, "$email: the program |{$fw['pipe']} is not taken (".$r['error'].').');
                $r = forwarder_create(array('email' => $email, 'to' => $fw['to']));
            }
            if (empty($r['ok']))
                tr_warn($u, "Forwarder $email was not made: ".$r['error']);
            else
                tr_log($u, "   $email -> ".implode(', ', array_merge($fw['to'], $fw['pipe'] !== '' ? array('|'.$fw['pipe']) : array())));
        }
        foreach ($notes as $n)
            tr_warn($u, $n);

        /* DKIM key: the DNS record on the domain already has its public half */
        if ($x['dkim'] !== '' && tr_dkim($d, $x['dkim']))
            tr_log($u, "   $d: DKIM key from cPanel.");

        /* filters */
        if ($x['vfilter'] !== '') {
            file_put_contents($stage.'/vfilter-'.$d, $x['vfilter']);
            tr_import_filters($u, $d, array('--scope=domain', '--target='.$d, '--file='.$stage.'/vfilter-'.$d, '--apply'));
        }
        foreach ($x['filters'] as $box => $text) {
            if (!in_array($box.'@'.$d, mailbox_list(true), true))
                continue;
            file_put_contents($stage.'/filter-'.$box.'@'.$d, $text);
            /* --replace: a transfer started again must not add the rules twice */
            tr_import_filters($u, $box.'@'.$d, array('--scope=account', '--target='.$box.'@'.$d, '--file='.$stage.'/filter-'.$box.'@'.$d, '--apply', '--replace'));
        }

        /* the domain's mail is handled elsewhere (Google, Microsoft...) */
        if ($x['route'] === 'remote') {
            mail_remote_set($d, true);
            tr_log($u, "   $d: its mail is handled by another server (as on cPanel); mail from the sites goes there.");
        } elseif ($x['route'] === 'secondary')
            tr_warn($u, "$d was a backup mail server (secondary MX) on cPanel; here it receives the mail itself.");
    }

    /* autoresponders */
    if ($f['ar']) {
        $dir = $stage.'/.autorespond';
        if (!is_dir($dir))
            mkdir($dir, 0700);
        foreach ($f['ar'] as $n => $body)
            file_put_contents($dir.'/'.$n, $body);
        foreach (array_keys($maildoms) as $d)
            tr_import($u, 'import_cpanel_autoresponders.php', array('--domain='.$d, '--dir='.$dir, '--apply'));
    }

    /* SpamAssassin allow / block lists */
    if ($f['prefs'] !== '') {
        file_put_contents($stage.'/user_prefs', $f['prefs']);
        tr_import($u, 'import_cpanel_spam.php', array('--user='.$u, '--file='.$stage.'/user_prefs', '--apply'));
    }

    /* cPanel's "Spam Box": spam went to the mailboxes' spam folder */
    if ($f['spambox'] && $maildoms) {
        $r = spam_settings_set($u, array('junk' => true));
        if (!empty($r['ok']))
            tr_log($u, '   Spam goes to the Junk folder of every mailbox (Spam Box was on).');
        else
            tr_warn($u, 'Spam Box was on, but spam could not be sent to the Junk folder: '.$r['error']);
    }

    tr_mailman($u, array_keys($maildoms));
    tr_webmail($u, $home, $here);
}

/*
 * The Mailman lists of the account's mail domains (mailing_list_import_mailman():
 * settings, members, sender lists, archive; held messages stay on cPanel).
 * With mailing lists off here they are only named, with the command that
 * takes them later.
 */
function tr_mailman($u, array $doms) {
    global $SSH, $JOB;
    static $dump = null;        /* read once a job */
    if (!$doms || !function_exists('mailing_list_import_mailman'))
        return;
    if ($dump === null) {
        list($dump, $e) = mailing_list_mailman_read($SSH);
        if (!$dump) {
            tr_warn($u, 'Mailing lists: '.$e);
            $dump = false;
            return;
        }
    }
    if (!$dump || !empty($dump['none']))
        return;
    $mine = array();
    foreach ($dump['lists'] as $l) {
        list($n, $d) = ml_mailman_address($l);
        if ($n !== '' && in_array($d, $doms, true))
            $mine[] = $n.'@'.$d;
    }
    if (!$mine)
        return;
    if (($why = mailing_list_off_reason()) !== '') {
        tr_warn($u, 'Mailing lists not taken ('.implode(', ', $mine).'): '.$why.' Then: reqad mailing-list import-cpanel '
            .$JOB['ruser'].'@'.$JOB['server'].((int)$JOB['port'] !== 22 ? ':'.(int)$JOB['port'] : ''));
        return;
    }
    tr_step($u, 'Mailing lists', count($mine).' Mailman list'.(count($mine) === 1 ? '' : 's'));
    $r = mailing_list_import_mailman($SSH, array('domains' => $doms, 'account' => $u, 'dump' => $dump));
    if (!$r['ok']) {
        tr_warn($u, 'Mailing lists: '.$r['error']);
        return;
    }
    foreach ($r['data']['lists'] as $l) {
        $line = "Mailing list {$l['address']}: ".($l['state'] === 'imported' ? 'taken' : ($l['state'] === 'here' ? 'here already' : 'not taken'))
            .($l['why'] !== '' ? " ({$l['why']})" : '')
            .($l['state'] !== 'skipped' ? ", {$l['members']} members".(isset($l['archive']) ? ", {$l['archive']['imported']} archived messages" : '') : '').'.';
        if ($l['state'] === 'skipped')
            tr_warn($u, $line);
        else
            tr_log($u, $line);
        foreach ($l['notes'] as $n)
            tr_warn($u, "   {$l['address']}: $n");
    }
    foreach ($r['warnings'] as $w)
        tr_warn($u, $w);
}

/*
 * The sites' AWStats history. cPanel keeps it in ~/tmp/awstats (HTTPS in its
 * ssl/ folder), which the home copy leaves out (tmp). Only real files
 * awstatsMMYYYY.<site>.txt are read on the cPanel server, unpacked by reqad
 * into a temporary folder and imported by import_awstats.php into the
 * account's own sites (it reads the files line by line and never keeps the
 * visitor addresses in them). An addon domain's stats are filed under its
 * twin subdomain there: domains.map names it.
 */
function tr_awstats($u, $home, array $sites) {
    $tmp = rtrim((string)shell_exec('runuser -u reqad -- mktemp -d 2>/dev/null'));
    if (!preg_match('#^/[A-Za-z0-9/._-]+$#', $tmp) || !is_dir($tmp) || is_link($tmp)) {
        tr_warn($u, 'The AWStats history was not taken: no temporary folder could be made for it.');
        return;
    }
    $dir = $tmp.'/'.$u;
    exec('runuser -u reqad -- mkdir '.escapeshellarg($dir));
    $map = '';
    foreach ($sites as $s)
        if ($s['type'] === 'addon' && valid_domain($s['twin']) && valid_domain($s['domain']))
            $map .= $s['twin'].' '.$s['domain']."\n";
    file_put_contents($dir.'/domains.map', $map);
    $script = <<<'SH'
P=
cd "$1/tmp/awstats" 2>/dev/null && P=$(pwd -P)
for f in awstats[0-9]*.txt ssl/awstats[0-9]*.txt; do
  [ -n "$P" ] && [ -f "$f" ] && [ ! -L "$f" ] && [ "$(readlink -f -- "$f")" = "$P/$f" ] && printf '%s\0' "$f"
done | tar --null --no-recursion -T - -cf -
SH;
    $remote = 'set -- '.escapeshellarg($home)."\n".$script;
    $local = 'runuser -u reqad -- tar -xf - -C '.escapeshellarg($dir).' --no-same-owner --no-same-permissions';
    list($ok, $bytes, $e) = tr_pipe($u, $remote, $local, 'Copying the AWStats history');
    if (!$ok)
        tr_warn($u, 'The copy of the AWStats history reported problems'.($e !== '' ? ":\n".$e : '.'));
    if (glob($dir.'/awstats*.txt') || glob($dir.'/ssl/awstats*.txt')) {
        tr_log($u, 'Visitor stats from AWStats:');
        tr_import($u, 'import_awstats.php', array('--dir='.$tmp, '--user='.$u, '--apply'));
    } else
        tr_log($u, 'Visitor stats: no AWStats history on the cPanel server.');
    exec('rm -rf '.escapeshellarg($tmp));
}

/*
 * The mailboxes' webmail data. cPanel keeps each mailbox's Roundcube database
 * in ~/etc/<domain>/<box>.rcube.db (contacts, groups, collected addresses,
 * identities, settings) and its CardDAV address books (phones, Thunderbird)
 * in ~/.caldav/<box>@<domain>/<book>/*.vcf; the home copy leaves both out
 * (etc and .caldav are cPanel's). Only real files are read on the cPanel
 * server (nothing reached through a link), written here by the webmail's own
 * user into a temporary folder, and added to Roundcube by
 * import_cpanel_webmail.php (contacts already there are skipped, so a
 * transfer started again adds nothing). Calendars are not taken.
 */
function tr_webmail($u, $home, array $boxes) {
    if (!$boxes)
        return;
    $rc = roundcube_info();
    if (empty($rc['installed'])) {
        tr_log($u, 'Webmail is not installed here, so the webmail contacts and settings are not taken.');
        return;
    }
    $owner = posix_getpwuid((int)@fileowner($rc['path'].'/config/config.inc.php'));
    $tmp = $owner && (int)$owner['uid'] !== 0 ? rtrim((string)shell_exec('runuser -u '.escapeshellarg($owner['name']).' -- mktemp -d 2>/dev/null')) : '';
    if (!preg_match('#^/[A-Za-z0-9/._-]+$#', $tmp) || !is_dir($tmp) || is_link($tmp)) {
        tr_warn($u, 'The webmail contacts and settings were not taken: no temporary folder could be made for them.');
        return;
    }
    $script = <<<'SH'
cd "$1" || exit 3
shift
P=$(pwd -P)
real() { [ "$(readlink -f -- "$1")" = "$P/$1" ]; }
for x in "$@"; do
  d=${x%%/*}; b=${x#*/}
  f="etc/$d/$b.rcube.db"
  [ -f "$f" ] && [ -s "$f" ] && real "$f" && printf '%s\0' "$f"
  c=".caldav/$b@$d"
  [ -d "$c" ] && real "$c" && find "$c" -mindepth 2 -maxdepth 2 -type f \( -name '*.vcf' -o -name .metadata \) -size -5M -print0
done | tar --null --no-recursion -T - -cf -
SH;
    $remote = 'set -- '.implode(' ', array_map('escapeshellarg', array_merge(array($home), $boxes)))."\n".$script;
    $local = 'runuser -u '.escapeshellarg($owner['name']).' -- tar -xf - -C '.escapeshellarg($tmp).' --no-same-owner --no-same-permissions';
    list($ok, $bytes, $e) = tr_pipe($u, $remote, $local, 'Copying webmail data');
    if (!$ok)
        tr_warn($u, 'The copy of the webmail data reported problems'.($e !== '' ? ":\n".$e : '.'));
    tr_log($u, 'Webmail contacts and settings:');
    tr_import($u, 'import_cpanel_webmail.php', array('--dir='.$tmp, '--rc='.$rc['path'], '--apply'));
    exec('rm -rf '.escapeshellarg($tmp));
}
