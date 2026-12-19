#!/opt/reqad/php-current/usr/bin/php -c/etc/reqad/php-fpm/php.ini
<?php
/**
 * Reqad - transfer_reqad.php
 *
 * Runs a transfer job of the transfer tool (Server > Transfer tool) whose old
 * server is another Reqad server: moves whole accounts from it to this one,
 * one after the other. Started by transfer_job_launch() in its own systemd
 * unit (reqad-transfer-<id>), as root; the shared parts (job, logs, ssh, the
 * database copy) are in scripts/transfer/common.php.
 *
 * The old server is read by scripts/transfer/reqad_export.php, sent over ssh
 * each time and run there by that server's own PHP against its own code, so
 * it needs no newer Reqad. Both servers keep the same formats, so nothing is
 * converted except what belongs to the server: PHP versions this one does not
 * have, the PHP binaries in cron jobs, the WordPress ids in WP-Cron lines.
 *
 * Each account keeps its user name, so its databases, paths and configuration
 * files stay valid. For each one:
 *   1. the account with its main domain, PHP version, shell access, its
 *      password (the hash, unchanged) and its contact address (stored as
 *      confirmed; only sign-in messages on, so the move mails nobody);
 *   2. its addon domains and subdomains (folder, www, mail on or off, PHP
 *      version and PHP settings of each), the aliases of its main site, the
 *      redirects of every site and its password protected directories (their
 *      users with their passwords);
 *   3. the home folder, copied AS the account (tar over ssh), without its mail
 *      (step 5) and what the server writes there itself (logs, tmp, .reqad,
 *      the shell's start files);
 *   4. databases with their users and passwords (the hashes), the addresses
 *      users could connect from (remote access);
 *   5. mail: mailboxes with their passwords (and disabled / refusing ones as
 *      they were), the mail itself with each mailbox's own filters, forwarders,
 *      autoresponders, filters of a whole domain, spam lists and the Junk rule,
 *      DKIM keys, and domains whose mail is handled elsewhere;
 *   5b. mailing lists of its mail domains (settings, members, sender lists,
 *      held messages, archive; mailing_list_import(), when they are on here);
 *   6. cron jobs (this server's PHP binaries; WP-Cron lines follow the new ids
 *      of the WordPress sites), and the app installer's list of its apps
 *      (Joomla, Drupal, Nextcloud: installer_import(), once their files are here);
 *   7. certificates of the sites (a free one is replaced with Let's Encrypt
 *      here when fewer than 30 days are left and DNS points here: reqad ssl
 *      renew, daily; a bought one keeps working until it expires).
 * DNS is not touched: the sites go live when their DNS is switched. Hosting
 * packages, resellers, IP addresses, FTP accounts, deployments and Node.js / Python apps are
 * not taken (the pre-transfer check names what an account has of them).
 *
 * An account that is already here is continued only when a transfer made it
 * (/var/lib/reqad/transfer/accounts/<user>.json), so a stopped or failed
 * transfer can simply be started again; anything else is refused.
 *
 * Usage: transfer_reqad.php --job=<id>
 */

require_once __DIR__.'/transfer/common.php';
tr_run();


/* ======================================================================== */

/* What the old server has of the account (passwords and keys included, kept
   in memory only). */
function tr_reqad_facts($u) {
    global $SSH;
    $r = transfer_reqad_export($SSH, array('account', $u, 'secrets'), 600);
    if (isset($r['error']))
        throw new Exception($r['error']);
    if (($r['user'] ?? '') !== $u || !valid_domain((string)($r['domain'] ?? '')))
        throw new Exception('The old server did not describe the account.');
    return $r;
}

/* The folder of a site relative to the home ("~/x" -> "x"), '' when it is not in the home */
function tr_reqad_folder(array $s) {
    $f = (string)$s['folder'];
    if (strpos($f, '~/') !== 0 || strpos($f, '..') !== false)
        return '';
    return substr($f, 2);
}

/* The PHP version a site gets here ('off' stays off); asked once per site, so
   a version this server lacks is told once */
function tr_reqad_php($u, array $s) {
    static $got = array();
    $v = (string)$s['version'];
    if ($v === 'off' || $v === '')
        return $v;
    $k = $u.' '.$s['domain'];
    if (!isset($got[$k]))
        $got[$k] = tr_local_php($u, $v, $s['domain']);
    return $got[$k];
}

function tr_account(array $a) {
    global $db, $ini, $JOB, $SRC_PHP;
    $u = $a['user'];
    $parts = $JOB['parts'];

    /* ---- what is there ---- */
    tr_step($u, 'Reading the account on the old server');
    $f = tr_reqad_facts($u);
    $SRC_PHP = (string)($f['php_default'] ?? '');
    $main = strtolower($f['domain']);
    $home = rtrim((string)$f['home'], '/');
    if ($home === '' || $home[0] !== '/')
        throw new Exception('The old server did not say where the home folder is.');
    $sites = (array)$f['sites'];
    $main_site = $sites[0] ?? null;
    if (!$main_site || $main_site['type'] !== 'main' || $main_site['domain'] !== $main)
        throw new Exception("The old server shows no main site for $u.");
    tr_log($u, 'Sites: '.implode(', ', array_map(function ($s) { return $s['domain'].' ('.$s['type'].')'; }, $sites))
               .($f['aliases'] ? '; aliases: '.implode(', ', array_column($f['aliases'], 'alias')) : ''));
    if ($f['status'] !== 'active')
        tr_warn($u, 'The account is '.$f['status'].' on the old server; it is active here.');
    $take_mail = !empty($parts['mail']) && !empty($f['email']) && ($ini['email'] ?? '') == 1;
    if (!empty($parts['mail']) && !empty($f['email']) && ($ini['email'] ?? '') != 1)
        tr_warn($u, 'This server does not handle email, so the account\'s mail is not taken.');

    /* room for it */
    $size = (float)($f['bytes']['home'] ?? 0) + (float)($f['bytes']['databases'] ?? 0);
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
        $php = tr_reqad_php($u, $main_site);
        $shell = in_array($f['shell'], array('full', 'jailed', 'none'), true) ? $f['shell'] : 'jailed';
        if ($shell === 'full' && !account_shell_full_allowed()) {
            tr_warn($u, 'It had full shell access on the old server; this server allows only jailed shells (root_access=0).');
            $shell = 'jailed';
        }
        $r = account_create($db, array('user' => $u, 'domain' => $main, 'password' => bin2hex(random_bytes(12)),
                                       'email' => $take_mail, 'mail_dns' => false, 'www' => !empty($main_site['www']), 'dns' => false,
                                       'letsencrypt' => false, 'php' => $php, 'shell' => $shell));
        if (empty($r['ok']))
            throw new Exception('The account was not made: '.$r['error']);
        $marker = tr_marker($u, array('job' => $JOB['id'], 'server' => $JOB['server'], 'remote_user' => $u, 'created' => time(),
                                      'uid' => (int)$r['data']['uid'], 'dbs' => array(), 'dbusers' => array()));
        tr_log($u, "Account $u made with $main (PHP ".($php ?: 'default').", shell $shell).");
        tr_warnings($u, $r);
        $acct = account_get($db, $u);
    }
    tr_system_hash($u, (string)($f['hash'] ?? ''));
    tr_contact($u, (string)$f['contact'], $marker);

    /* ---- 2. sites ---- */
    tr_step($u, 'Sites');
    $folders = array('public_html');
    $here_sites = array($main => true);
    foreach ($sites as $s) {
        $d = $s['domain'];
        if ($s['type'] === 'main')
            continue;
        $folder = tr_reqad_folder($s);
        if ($folder === '') {
            tr_warn($u, "$d: its folder {$s['folder']} is outside the home folder; the site is not made.");
            continue;
        }
        if (($o = addon_domain_get($ini, $d))) {
            if ($o['user'] !== $u) {
                tr_warn($u, "$d is already a site of the account {$o['user']} here; left out.");
                continue;
            }
            tr_log($u, "$d: already here.");
        } else {
            $r = domain_addon_add($u, $d, $folder, !empty($s['www']), $take_mail && !empty($s['mail']));
            if (empty($r['ok'])) {
                tr_warn($u, "$d was not made: ".$r['error'].' (its files still come with the home folder).');
                continue;
            }
            tr_log($u, "$d made (~/$folder".(!empty($s['www']) ? ', with www' : '').($take_mail && !empty($s['mail']) ? ', with mail' : '').').');
            tr_warnings($u, $r, "$d: ");
        }
        $folders[] = $folder;
        $here_sites[$d] = true;
    }
    /* PHP: version, then the settings made on the old server */
    $settings = (array)($f['php_settings'] ?? array());
    $specs = php_setting_specs();
    foreach ($sites as $s) {
        $d = $s['domain'];
        if (!isset($here_sites[$d]))
            continue;
        $want = tr_reqad_php($u, $s);
        $cur = php_site($u, $d);
        if ($want !== '' && $cur && $cur['version'] !== $want) {
            $r = php_version_set($u, $d, $want);
            if (empty($r['ok']))
                tr_warn($u, "$d: PHP $want was not set: ".$r['error']);
            else
                tr_log($u, "$d: ".($want === 'off' ? 'PHP off (as on the old server).' : "PHP $want."));
        }
        $set = array();
        foreach ((array)($settings[$d] ?? array()) as $k => $v) {
            if (!isset($specs[$k]) || !php_setting_valid($k, (string)$v)) {
                tr_warn($u, "$d: the PHP setting $k = $v is not one this server can set; set it by hand if it is needed.");
                continue;
            }
            $set[$k] = (string)$v;
        }
        if ($set && $want !== 'off') {
            $r = php_settings_set($u, $d, $set);
            if (empty($r['ok']))
                tr_warn($u, "$d: its PHP settings were not set: ".$r['error']);
            else
                tr_log($u, "$d: PHP settings ".implode(', ', array_map(function ($k, $v) { return "$k = $v"; }, array_keys($set), $set)).'.');
        }
    }
    /* aliases of the main site */
    $have_alias = array_column(domain_aliases($u), 'alias');
    foreach ((array)$f['aliases'] as $al) {
        $name = (string)$al['alias'];
        if (in_array($name, $have_alias, true))
            continue;
        $r = domain_alias_add($u, $name, false);
        if (empty($r['ok']))
            tr_warn($u, "Alias $name was not added: ".$r['error']);
        else
            tr_log($u, "Alias $name added.");
    }
    tr_reqad_redirects($u, (array)$f['redirects'], $here_sites);
    /* the folders themselves come with the files */
    tr_protected_import($u, (array)($f['protected_dirs'] ?? array()));

    /* ---- 3. files ---- */
    if (!empty($parts['files'])) {
        tr_step($u, 'Files');
        /* the welcome page a new site gets, so the site's own index.html is not hidden behind it */
        $tpl = (string)@file_get_contents(_PATH.'/scripts/templates/default-template.html');
        foreach (array_unique($folders) as $fo) {
            $rd = files_read($u, $fo.'/index.php');
            if ($tpl !== '' && !empty($rd['ok']) && (string)($rd['data']['content'] ?? '') === $tpl)
                files_delete($u, array($fo.'/index.php'));
        }
        /* the mail comes in step 5; logs, tmp, .reqad and the shell's start files are the server's */
        $script = <<<'SH'
cd "$1" || exit 3
set --
for n in .[!.]* ..?* *; do
  [ -e "$n" ] || [ -L "$n" ] || continue
  case "$n" in
    mail|logs|tmp|.reqad|.bash_profile|.bashrc|.bash_logout|.cache) continue ;;
    www) [ -L www ] && continue ;;
  esac
  set -- "$@" "$n"
done
[ $# -gt 0 ] || exit 0
exec nice -n 10 ionice -c2 -n7 tar --numeric-owner -cf - -- "$@"
SH;
        $remote = 'set -- '.escapeshellarg($home)."\n".$script;
        $local = 'runuser -u '.escapeshellarg($u).' -- tar -xpf - -C '.escapeshellarg('/home/'.$u).' --no-overwrite-dir --no-same-owner';
        list($ok, $bytes, $e) = tr_pipe($u, $remote, $local, 'Copying the home folder', max(0, (float)$f['bytes']['home'] - (float)$f['bytes']['mail']));
        tr_log($u, 'Copied '.transfer_bytes($bytes).'.');
        if (!$ok)
            tr_warn($u, 'The copy of the home folder reported problems'.($e !== '' ? ":\n".$e : '.'));
        tr_htpasswds($u);
    }

    /* ---- 4. databases ---- */
    if (!empty($parts['databases']) && $f['databases']) {
        $dbmap = array();
        foreach ((array)$f['databases'] as $x)
            $dbmap[(string)$x['name']] = array_values(array_map('strval', (array)$x['users']));
        $remote = array();
        foreach ((array)$f['dbusers'] as $x)
            foreach ((array)$x['remote'] as $rg)
                $remote[] = array((string)$x['user'], (string)$rg['database'], (string)$rg['host']);
        tr_databases($u, $dbmap, $marker, $remote);
    }

    /* ---- 5. mail ---- */
    if ($take_mail && $f['mail'])
        tr_reqad_mail($u, $f, $home);

    /* ---- 5b. mailing lists ---- */
    if ($take_mail && !empty($f['mailing_lists']))
        tr_reqad_lists($u, $f);

    /* ---- 6. cron jobs ---- */
    if (!empty($parts['cron']) && trim((string)$f['cron']) !== '')
        tr_reqad_cron($u, (string)$f['cron']);

    /* ---- 7. certificates ---- */
    if (!empty($parts['ssl']) && $f['certs']) {
        tr_step($u, 'Certificates');
        $reload = false;
        foreach ((array)$f['certs'] as $d => $c) {
            if (!isset($here_sites[$d]))
                continue;
            if (($c['kind'] ?? '') === 'self') {
                tr_log($u, "$d: a self-signed certificate on the old server; not taken.");
                continue;
            }
            if (($c['kind'] ?? '') === 'expired') {
                tr_log($u, "$d: the certificate on the old server has expired; not taken.");
                continue;
            }
            if (tr_certificate($u, $d, (string)($c['key'] ?? ''), (string)($c['cert'] ?? '')))
                $reload = true;
        }
        if ($reload) {
            $ws = web_server(web_front($ini));
            shell_exec('systemctl reload '.escapeshellarg($ws['service']).' 2>&1');
        }
    }

    /* ---- after ---- */
    tr_step($u, 'Finishing');
    if (function_exists('wordpress_scan')) {
        $w = wordpress_scan($u);
        $n = is_array($w) ? count((array)($w['data']['sites'] ?? ($w['data'] ?? array()))) : 0;
        if (!empty($w['ok']))
            tr_log($u, 'WordPress sites found: '.$n.'.');
        if (!empty($parts['cron']))
            tr_reqad_wpcron_ids($u, (array)$f['wordpress']);
    }
    /* the app installer's list: each app whose files came along (its version is read from them) */
    if (!empty($parts['files']) && !empty($f['app_installs']) && function_exists('installer_import')) {
        $r = installer_import($u, (array)$f['app_installs']);
        if (!empty($r['ok']))
            tr_log($u, $r['message']);
        else
            tr_warn($u, 'The app installer\'s list was not taken: '.$r['error']);
        tr_warnings($u, $r);
    }
    account_shell_cron_sync($u);
    $skip = (array)($f['not_taken'] ?? array());
    $labels = array('package' => 'hosting package %s', 'deployments' => '%d Git deployment(s)', 'apps' => '%d Node.js / Python app(s)',
                    'staging' => '%d WordPress staging copy / clone (made here as ordinary sites)', 'ftp' => '%d FTP account(s)');
    $l = array();
    foreach ($skip as $k => $v)
        if (isset($labels[$k]))
            $l[] = sprintf($labels[$k], $v);
    if ($l)
        tr_warn($u, 'Not taken by this transfer (set up by hand if needed): '.implode('; ', $l).'.');
    return true;
}

/* The account's mailing lists (settings, members, sender lists, held
   messages, archive): the old server's `reqad mailing-list export` copied into
   a file here, then mailing_list_import() - only lists of its mail domains
   taken above, a list already here (a transfer started again) stays as it is. */
function tr_reqad_lists($u, array $f) {
    $lists = (array)$f['mailing_lists'];
    $names = implode(', ', array_column($lists, 'address'));
    tr_step($u, 'Mailing lists', count($lists).' list'.(count($lists) === 1 ? '' : 's'));
    if (!function_exists('mailing_list_import') || ($why = mailing_list_off_reason()) !== '') {
        tr_warn($u, "Mailing lists not taken ($names): ".($why ?? 'this server has no mailing lists.'));
        return;
    }
    if (empty($f['mailing_list_export'])) {
        tr_warn($u, "Mailing lists not taken ($names): the old server's Reqad cannot send them yet; update it, then start the transfer again.");
        return;
    }
    $tmp = TR_VAR.'/lists-'.$u.'-'.bin2hex(random_bytes(4)).'.tar';
    list($ok, $bytes, $e) = tr_pipe($u, '/usr/local/reqad/bin/reqad mailing-list export '.escapeshellarg($u),
                                    'umask 077; cat > '.escapeshellarg($tmp), 'Copying the mailing lists');
    if (!$ok) {
        @unlink($tmp);
        tr_warn($u, "Mailing lists not taken ($names): the old server did not send them".($e !== '' ? ":
".$e : '.'));
        return;
    }
    $r = mailing_list_import($u, $tmp);
    @unlink($tmp);
    if (empty($r['ok'])) {
        tr_warn($u, 'Mailing lists not taken: '.$r['error']);
        return;
    }
    tr_log($u, $r['message'].' ('.transfer_bytes($bytes).')');
    tr_warnings($u, $r);
}

/* The redirects of the account's sites, those not here yet. */
function tr_reqad_redirects($u, array $rules, array $here_sites) {
    if (!$rules)
        return;
    $have = array();
    foreach ((array)(redirect_list($u)['redirects'] ?? array()) as $r)
        $have[$r['domain'].' '.$r['from'].' '.($r['host'] ?? '')] = true;
    foreach ($rules as $r) {
        $d = (string)$r['domain'];
        $host = (string)($r['host'] ?? '');
        if (!isset($here_sites[$d]) || isset($have[$d.' '.$r['from'].' '.$host]))
            continue;
        $www = $host === '' ? 'any' : ($host === $d ? 'no' : 'only');
        $res = redirect_add($u, array('domain' => $d, 'from' => (string)$r['from'], 'to' => (string)$r['to'], 'code' => (int)$r['code'],
                                      'match' => (string)$r['match'], 'keep' => !empty($r['keep']), 'www' => $www));
        if (empty($res['ok']))
            tr_warn($u, "Redirect of $d{$r['from']} to {$r['to']} was not made: ".$res['error']);
        else
            tr_log($u, "Redirect: ".($host !== '' ? $host : $d)."{$r['from']} -> {$r['to']} ({$r['code']}).");
    }
}


function tr_reqad_mail($u, array $f, $home) {
    global $JOB;
    tr_step($u, 'Email', count($f['mail']).' mail domain'.(count($f['mail']) === 1 ? '' : 's'));
    $doms = array();
    $made = $weak = 0;
    foreach ((array)$f['mail'] as $m) {
        $d = (string)$m['domain'];
        if (!email_domain_exists($d)) {
            $r = domain_mail_enable($u, $d);
            if (empty($r['ok']) || !email_domain_exists($d)) {
                tr_warn($u, "Mail could not be turned on for $d here (".($r['error'] ?? 'not a site of the account here').'), so its mail is not taken.');
                continue;
            }
            tr_log($u, "   $d: mail turned on.");
        }
        $doms[$d] = $m;
        /* mailboxes, with their passwords; a disabled one stays disabled */
        foreach ((array)$m['mailboxes'] as $b) {
            $email = (string)$b['email'];
            if (!in_array($email, mailbox_list(true), true)) {
                $r = email_create(array('email' => $email, 'password' => mailbox_random_password()));
                if (empty($r['ok'])) {
                    tr_warn($u, "$email was not made: ".$r['error']);
                    continue;
                }
                tr_warnings($u, $r, "$email: ");
                $made++;
            }
            $e = mailbox_set_hash($email, ltrim((string)($b['hash'] ?? ''), '!'));
            if ($e !== '')
                tr_warn($u, "$email: its password was not set ($e); it has a random one.");
            elseif (tr_weak_hash(ltrim((string)($b['hash'] ?? ''), '!')))
                $weak++;
            $o = array('email' => $email);
            if (empty($b['enabled']))
                $o['enabled'] = false;
            if ($b['refuse'] !== null) {
                $o['refuse_incoming'] = true;
                $o['refuse_message'] = (string)$b['refuse'];
            }
            if (count($o) > 1) {
                $r = email_edit($o);
                if (empty($r['ok']))
                    tr_warn($u, "$email: ".$r['error']);
                else
                    tr_log($u, "   $email: ".implode(', ', array_filter(array(empty($b['enabled']) ? 'logins off' : '', $b['refuse'] !== null ? 'refuses incoming mail' : ''))).' (as on the old server).');
            }
        }
    }
    tr_log($u, 'Mailboxes: '.$made.' made.');
    tr_weak_hashes($u, $weak);

    /* the mail itself with each mailbox's own filters, as the account (dovecot builds its indexes again) */
    $tar = array();
    $mb = 0;
    foreach ($doms as $d => $m)
        if ($m['mailboxes']) {
            $tar[] = $d;
            $mb += (float)$m['bytes'];
        }
    /* gzipped messages: Dovecot here must read them before they arrive, or
       clients get errors for them (an older exporter says nothing: no gz) */
    $gz = array();
    $here = mailbox_list(true);
    foreach ($tar as $d)
        foreach ((array)$doms[$d]['mailboxes'] as $b)
            if (!empty($b['gz']) && in_array((string)$b['email'], $here, true))
                $gz[] = (string)$b['email'];
    if ($gz || ($tar && !empty($f['mail_compress'])))
        tr_mail_compressed($u, $gz);

    if ($tar) {
        $st = files_run($u, array('verb' => 'stat', 'path' => 'mail'));
        if (empty($st['ok']))
            files_mkdir($u, 'mail');
        $remote = 'cd '.escapeshellarg($home.'/mail').' && exec nice -n 10 ionice -c2 -n7 tar --numeric-owner -cf -'
                . " --exclude='dovecot.index*' --exclude='dovecot.list.index*' --exclude=maildirsize --exclude='*.lock' --exclude='*.svbin'"
                . ' -- '.implode(' ', array_map('escapeshellarg', $tar));
        $local = 'runuser -u '.escapeshellarg($u).' -- tar -xpf - -C '.escapeshellarg('/home/'.$u.'/mail').' --no-overwrite-dir --no-same-owner';
        list($ok, $bytes, $e) = tr_pipe($u, $remote, $local, 'Copying mail', $mb);
        tr_log($u, 'Mail: '.transfer_bytes($bytes).' copied.');
        if (!$ok)
            tr_warn($u, 'The copy of the mail reported problems'.($e !== '' ? ":\n".$e : '.'));
        /* mailboxes that list their folders under INBOX there (moved from
           cPanel) do the same here first, so their apps download nothing again
           and their INBOX.* folders are never merged; then the INBOX. folder
           names as on the old server; when they are on here, merge leftovers */
        $layout = $compat = array();
        foreach ($tar as $d)
            foreach ((array)$doms[$d]['mailboxes'] as $b)
                if (in_array((string)$b['email'], $here, true)) {
                    if (($b['layout'] ?? '') === 'inbox')
                        $layout[] = (string)$b['email'];
                    elseif (!empty($b['inbox_compat']))
                        $compat[] = (string)$b['email'];
                }
        $compat = array_merge($compat, tr_mail_layout($u, $layout));
        tr_inbox_compat($u, $compat, ($f['inbox_compat'] ?? '') === 'all');
    }

    foreach ($doms as $d => $m) {
        /* forwarders */
        foreach ((array)$m['forwarders'] as $fw) {
            $email = (string)$fw['email'];
            if (forwarder_get($email)) {
                tr_log($u, "   $email: forwarder already here.");
                continue;
            }
            $pipes = (array)$fw['pipes'];
            $r = forwarder_create(array('email' => $email, 'to' => (array)$fw['to'], 'pipe' => (string)($pipes[0] ?? '')));
            if (empty($r['ok']) && $pipes && $fw['to']) {
                tr_warn($u, "$email: the program |{$pipes[0]} is not taken (".$r['error'].').');
                $r = forwarder_create(array('email' => $email, 'to' => (array)$fw['to']));
            }
            if (empty($r['ok']))
                tr_warn($u, "Forwarder $email was not made: ".$r['error']);
            else
                tr_log($u, "   $email -> ".implode(', ', array_merge((array)$fw['to'], $pipes ? array('|'.$pipes[0]) : array())));
            foreach (array_slice($pipes, 1) as $p)
                tr_warn($u, "$email: a second program (|$p) is not taken.");
            foreach ((array)$fw['other'] as $o)
                tr_warn($u, "$email: the target \"$o\" (written by hand on the old server) is not taken.");
        }
        /* autoresponders */
        foreach ((array)$m['autoresponders'] as $ar) {
            if (autoresponder_get((string)$ar['email'])) {
                tr_log($u, "   {$ar['email']}: autoresponder already here.");
                continue;
            }
            $r = autoresponder_create($ar);
            if (empty($r['ok']))
                tr_warn($u, "Autoresponder of {$ar['email']} was not made: ".$r['error']);
            else
                tr_log($u, "   {$ar['email']}: autoresponder \"{$ar['subject']}\"".($ar['date_to'] !== '' ? ' until '.$ar['date_to'] : '').'.');
        }
        /* filters for every mailbox of the domain (a mailbox's own came with its mail) */
        foreach ((array)$m['filters'] as $rule) {
            if (!email_domain_filter_name_free($d, (string)$rule['name'])) {
                tr_log($u, "   $d: filter \"{$rule['name']}\" already here.");
                continue;
            }
            $r = email_domain_filter_create($d, $rule, true);
            if (empty($r['ok']))
                tr_warn($u, "$d: the filter \"{$rule['name']}\" was not made: ".$r['error']);
            else
                tr_log($u, "   $d: filter \"{$rule['name']}\".");
        }
        if (!empty($m['junk']) && !spam_junk_get($d)) {
            $e = spam_junk_set($d, true);
            if ($e !== '')
                tr_warn($u, "$d: spam could not be sent to the Junk folder: $e");
            else
                tr_log($u, "   $d: spam goes to the Junk folder.");
        }
        /* DKIM key: the DNS record of the domain already has its public half */
        if (!empty($m['dkim']) && tr_dkim($d, (string)$m['dkim']))
            tr_log($u, "   $d: DKIM key from the old server.");
        /* the domain's mail is handled elsewhere (Google, Microsoft...) */
        if (!empty($m['remote'])) {
            mail_remote_set($d, true);
            tr_log($u, "   $d: its mail is handled by another server (as on the old server); mail from the sites goes there.");
        }
    }

    /* spam lists and threshold (also in ~/.spamassassin, which the files bring) */
    if (!empty($f['spam'])) {
        $o = array('allow' => (array)$f['spam']['allow'], 'block' => (array)$f['spam']['block']);
        if ($f['spam']['score'] !== null)
            $o['score'] = $f['spam']['score'];
        $r = spam_settings_set($u, $o);
        if (empty($r['ok']))
            tr_warn($u, 'Spam settings: '.$r['error']);
        elseif ($o['allow'] || $o['block'] || isset($o['score']))
            tr_log($u, '   Spam settings: '.count($o['allow']).' allowed, '.count($o['block']).' blocked senders'.(isset($o['score']) ? ', score '.$o['score'] : '').'.');
    }
}

/*
 * The crontab of the old server, as it is, except the PHP binaries: its
 * /usr/bin/php is that server's default version, /opt/remi/phpXY/... a given
 * one; here each becomes this server's binary of that version (or of the one
 * used instead). The jailed shell's SHELL= line is set again for this server
 * afterwards (account_shell_cron_sync()).
 */
function tr_reqad_cron($u, $text) {
    global $SRC_PHP;
    tr_step($u, 'Cron jobs');
    $notes = array();
    $bin = function ($v) use (&$notes) {
        if (transfer_php_local($v)['status'] !== 'installed') {
            $near = transfer_php_nearest($v);
            $notes[$v] = "PHP $v is not installed here: its cron jobs run with PHP $near";
            $v = $near;
        }
        return cron_php_bin($v);
    };
    $src = (string)$SRC_PHP;
    $text = preg_replace_callback('#/opt/remi/php(\d)(\d+)/root/usr/bin/php(?![\w.-])|(?<![\w/.-])/usr/bin/php(?![\w.-])#', function ($m) use ($bin, $src) {
        return ($m[1] ?? '') !== '' ? $bin($m[1].'.'.$m[2]) : ($src !== '' ? $bin($src) : $m[0]);
    }, $text);
    list($hash, $cur) = cron_read($u);
    if ($hash === null) {
        tr_warn($u, 'Cron jobs were not taken: '.$cur);
        return;
    }
    if (trim($cur) !== '' && trim($cur) !== trim($text))
        tr_log($u, '   The crontab here is replaced by the old server\'s.');
    $e = cron_write($u, $hash, $text);
    if ($e !== '') {
        tr_warn($u, 'Cron jobs were not taken: '.$e);
        return;
    }
    $n = 0;
    foreach (cron_parse($text)[1] as $j) {
        $n++;
        tr_log($u, '   '.($j['on'] ? '' : '[paused] ').$j['schedule'].' '.$j['command']);
    }
    tr_log($u, "Cron jobs: $n.");
    foreach ($notes as $n)
        tr_warn($u, $n.'.');
}

/* The WP-Cron line of a WordPress site that is not the main site's top one
   names its id (# reqad-wpcron-<account>-<id>): here the sites have new ids. */
function tr_reqad_wpcron_ids($u, array $old) {
    global $db;
    if (!$old)
        return;
    $new = array();
    $st = $db->prepare('SELECT id, domain, path FROM wordpress WHERE user = :u');
    $st->bindValue(':u', $u, SQLITE3_TEXT);
    $res = $st->execute();
    while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
        $new[strtolower($r['domain']).'|'.trim((string)$r['path'], '/')] = (int)$r['id'];
    $map = array();
    foreach ($old as $w)
        if (isset($new[$w['domain'].'|'.$w['path']]))
            $map[(int)$w['id']] = $new[$w['domain'].'|'.$w['path']];
    list($hash, $text) = cron_read($u);
    if ($hash === null || strpos($text, '# reqad-wpcron-') === false)
        return;
    $lost = 0;
    $out = preg_replace_callback('/(# reqad-wpcron-[a-z0-9]+)-(\d+)([ \t]*)$/m', function ($m) use ($map, &$lost) {
        if (!isset($map[(int)$m[2]])) {
            $lost++;
            return $m[0];
        }
        return $m[1].'-'.$map[(int)$m[2]].$m[3];
    }, $text);
    if ($out !== $text) {
        $e = cron_write($u, $hash, $out);
        if ($e !== '')
            tr_warn($u, 'The WP-Cron lines could not be given the new WordPress ids: '.$e);
    }
    if ($lost)
        tr_warn($u, "$lost WP-Cron line(s) name a WordPress site that was not found here; check WordPress Toolkit > the site > WP-Cron.");
}
