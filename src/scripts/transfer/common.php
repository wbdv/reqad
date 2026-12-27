<?php
/*
 * Reqad - scripts/transfer/common.php
 *
 * What every transfer runner shares (scripts/transfer_cpanel.php for a cPanel
 * server, scripts/transfer_reqad.php for another Reqad server). A runner is
 * started by transfer_job_launch() in its own systemd unit
 * (reqad-transfer-<id>), as root, with --job=<id>; the job file says what to
 * take. It requires this file, defines tr_account($a) (one account, true when
 * it got through) and calls tr_run(), which takes the accounts one after the
 * other (and a cPanel job's DNS zones with tr_zones(), when it has some).
 *
 * Here: the job, its state and logs, the ssh connection to the old server and
 * the copy over it (tr_remote(), tr_pipe()), the marker of an account a
 * transfer made (a stopped or failed transfer can simply be started again),
 * and the steps that work the same whatever the old server was (databases).
 */

if (posix_geteuid() !== 0)
    exit("ERROR: run as root\n");

require_once '/usr/local/reqad/public_html/defines.php';
require_once '/usr/local/reqad/public_html/modules/functions.php';
foreach (glob(_PATH.'/app/functions/*.php') as $app_functions_file)
    require_once $app_functions_file;
require_once _PATH.'/app/auth/auth.php';     /* the account's contact address */
$db->busyTimeout(10000);   /* the panel and other jobs write too: wait, do not fail */
plugins_load();

$opt = getopt('', array('job:'));
$JOB = transfer_job_get((string)($opt['job'] ?? ''));
if (!$JOB)
    exit("usage: ".basename($_SERVER['argv'][0] ?? 'transfer')." --job=<id>\n");

define('TR_PHP', '/opt/reqad/php-current/usr/bin/php -c /etc/reqad/php-fpm/php.ini');
/* a systemd unit has no HOME: mysql, mysqldump and the importers find root's settings there */
putenv('HOME=/root');
define('TR_VAR', '/var/lib/reqad/transfer');

/* the versions chosen for PHP versions this server does not have */
transfer_php_map((array)($JOB['php_map'] ?? array()));

$ssh = transfer_ssh($JOB['server'], (int)$JOB['port'], $JOB['ruser'], $err);
if ($err !== '')
    exit("ERROR: $err\n");
/* the panel's key and known_hosts (reqad's); keep long copies alive */
$SSH = 'runuser -u reqad -- '.preg_replace('/^ssh /', 'ssh -o ServerAliveInterval=30 -o ServerAliveCountMax=10 ', $ssh);

$STATE = transfer_job_state($JOB['id']);
$ZONES = (array)($JOB['zones'] ?? array());

/* The old server, as the logs name it */
function tr_src() {
    global $JOB;
    return ($JOB['source'] ?? 'cpanel') === 'reqad' ? 'the old server' : 'cPanel';
}

/* Run the job: every account (tr_account() of the runner), then the DNS zones. */
function tr_run() {
    global $JOB, $STATE, $ZONES;
    $STATE['status']  = 'running';
    $STATE['started'] = $STATE['started'] ?? time();
    $STATE['pid']     = getmypid();
    /* resellers first: their accounts are given to them as they come */
    usort($JOB['accounts'], function ($x, $y) { return (int)!empty($y['reseller']) - (int)!empty($x['reseller']); });
    foreach ($JOB['accounts'] as $a)
        if (!isset($STATE['accounts'][$a['user']]) || in_array($STATE['accounts'][$a['user']]['status'] ?? '', array('running', 'stopped'), true))
            $STATE['accounts'][$a['user']] = array('status' => 'queued', 'step' => '', 'detail' => '', 'warnings' => 0);
    /* the DNS zones: one row '_dns' (an account name never starts with _) */
    if ($ZONES && (!isset($STATE['accounts']['_dns']) || in_array($STATE['accounts']['_dns']['status'] ?? '', array('running', 'stopped'), true)))
        $STATE['accounts']['_dns'] = array('status' => 'queued', 'step' => '', 'detail' => '', 'warnings' => 0);
    tr_state_save(true);
    transfer_job_log($JOB['id'], 'Running: '.implode(' and ', array_filter(array(
        $JOB['accounts'] ? count($JOB['accounts']).' account'.(count($JOB['accounts']) === 1 ? '' : 's') : '',
        $ZONES ? count($ZONES).' DNS zone'.(count($ZONES) === 1 ? '' : 's') : ''))).' (pid '.getmypid().').');

    @mkdir(TR_VAR.'/accounts', 0700, true);
    @chmod(TR_VAR, 0700);
    /* what a stopped job left (pulled filters, autoresponders, spam lists) */
    foreach (glob(TR_VAR.'/*', GLOB_ONLYDIR) ?: array() as $old)
        if (preg_match('#/[a-f0-9]{16}$#', $old) && basename($old) !== $JOB['id'])
            exec('rm -rf '.escapeshellarg($old));

    foreach ($JOB['accounts'] as $a) {
        $u = $a['user'];
        if (in_array($STATE['accounts'][$u]['status'] ?? '', array('done', 'warn'), true))
            continue;
        $STATE['accounts'][$u] = array('status' => 'running', 'step' => 'Starting', 'detail' => '', 'warnings' => 0, 'started' => time());
        tr_state_save(true);
        tr_log($u, '=== '.$u.' ('.$a['domain'].') from '.$JOB['server'].' ===');
        $ok = false;
        try {
            $ok = tr_account($a);
        } catch (Throwable $e) {
            tr_log($u, 'ERROR: '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')');
        }
        $w = (int)$STATE['accounts'][$u]['warnings'];
        $STATE['accounts'][$u]['status'] = $ok ? ($w ? 'warn' : 'done') : 'failed';
        $STATE['accounts'][$u]['step'] = $ok ? 'Done' : $STATE['accounts'][$u]['step'];
        $STATE['accounts'][$u]['finished'] = time();
        tr_log($u, $ok ? ('Finished'.($w ? " with $w thing".($w === 1 ? '' : 's').' to check (marked with !).' : '.')) : 'Stopped: the account was not finished.');
        transfer_job_log($JOB['id'], "$u ({$a['domain']}): ".($ok ? ($w ? "done, $w thing".($w === 1 ? '' : 's').' to check' : 'done') : 'failed at "'.$STATE['accounts'][$u]['step'].'"'));
        tr_state_save(true);
        exec('rm -rf '.escapeshellarg(TR_VAR.'/'.$JOB['id'].'/'.$u));
    }
    if ($ZONES && function_exists('tr_zones') && !in_array($STATE['accounts']['_dns']['status'] ?? '', array('done', 'warn'), true)) {
        $STATE['accounts']['_dns'] = array('status' => 'running', 'step' => 'Starting', 'detail' => '', 'warnings' => 0, 'started' => time());
        tr_state_save(true);
        tr_log('_dns', '=== '.count($ZONES).' DNS zone'.(count($ZONES) === 1 ? '' : 's').' from '.$JOB['server'].' ===');
        $ok = false;
        try {
            $ok = tr_zones($ZONES);
        } catch (Throwable $e) {
            tr_log('_dns', 'ERROR: '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')');
        }
        $w = (int)$STATE['accounts']['_dns']['warnings'];
        $STATE['accounts']['_dns']['status'] = $ok ? ($w ? 'warn' : 'done') : 'failed';
        $STATE['accounts']['_dns']['finished'] = time();
        transfer_job_log($JOB['id'], 'DNS zones: '.($ok ? $STATE['accounts']['_dns']['step'] : 'failed').($w ? ", $w thing".($w === 1 ? '' : 's').' to check' : '').'.');
        tr_state_save(true);
    }
    @rmdir(TR_VAR.'/'.$JOB['id']);
    if ($JOB['accounts'])
        shell_exec(_PATH.'/scripts/update_email_sni >/dev/null 2>&1 &');
    $STATE['status'] = 'done';
    $STATE['finished'] = time();
    tr_state_save(true);
    $n = array('done' => 0, 'warn' => 0, 'failed' => 0);
    foreach ($STATE['accounts'] as $x)
        if (isset($n[$x['status'] ?? '']))
            $n[$x['status']]++;
    transfer_job_log($JOB['id'], "Finished: {$n['done']} done, {$n['warn']} to check, {$n['failed']} failed.");
    exit(0);
}

function tr_state_save($now = false) {
    global $JOB, $STATE;
    static $last = 0;
    if (!$now && microtime(true) - $last < 2)
        return;
    $last = microtime(true);
    $f = transfer_job_file($JOB['id'], 'state.json');
    @file_put_contents($f.'.tmp', json_encode($STATE, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    @chmod($f.'.tmp', 0640);
    @chgrp($f.'.tmp', 'reqad');
    @rename($f.'.tmp', $f);
}

function tr_log($u, $msg) {
    global $JOB;
    $f = transfer_job_file($JOB['id'], $u.'.log');
    $new = !is_file($f);
    $lines = '';
    foreach (explode("\n", rtrim((string)$msg, "\n")) as $l)
        $lines .= date('H:i:s').' '.$l."\n";
    @file_put_contents($f, $lines, FILE_APPEND);
    if ($new) {
        @chmod($f, 0640);
        @chgrp($f, 'reqad');
    }
}

function tr_warn($u, $msg) {
    global $STATE;
    $STATE['accounts'][$u]['warnings'] = (int)($STATE['accounts'][$u]['warnings'] ?? 0) + 1;
    tr_log($u, '  ! '.$msg);
    tr_state_save();
}

function tr_step($u, $step, $detail = '') {
    global $STATE;
    $STATE['accounts'][$u]['step'] = $step;
    $STATE['accounts'][$u]['detail'] = $detail;
    tr_log($u, '-- '.$step.($detail !== '' ? ': '.$detail : ''));
    tr_state_save(true);
}

function tr_detail($u, $detail) {
    global $STATE;
    $STATE['accounts'][$u]['detail'] = $detail;
    tr_state_save();
}

/* warnings of a result_ok(), each as a ! line; "does not point here yet"
   is what every site of a transfer says until its DNS is switched */
function tr_warnings($u, array $r, $prefix = '') {
    foreach ((array)($r['warnings'] ?? array()) as $w)
        if (trim((string)$w) !== '' && !preg_match('/ points to .*not to this server| has no address in DNS yet|is not on this server: add its mail records/', $w))
            tr_warn($u, $prefix.$w);
}

/* a script on the old server with $args as its $1, $2... (each checked by
   the caller, and quoted here); its output */
function tr_remote($script, array $args = array(), $timeout = 300) {
    global $SSH;
    $cmd = ($args ? 'set -- '.implode(' ', array_map('escapeshellarg', $args))."\n" : '').$script;
    return transfer_remote($SSH, $cmd, '', $timeout);
}

/*
 * Stream the output of $remote (a command on the old server) into the stdin
 * of $local (a command here). $filter: called with each line (a dump), returns
 * what goes on. Progress goes to the account's state every few seconds.
 * array(ok, bytes, error text of either side)
 */
function tr_pipe($u, $remote, $local, $label, $total = 0, $filter = null) {
    global $SSH;
    $rerr = tempnam(sys_get_temp_dir(), 'rqtr');
    $lerr = tempnam(sys_get_temp_dir(), 'rqtl');
    $rp = proc_open($SSH.' '.escapeshellarg($remote), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $rerr, 'w')), $rpipes);
    $lp = proc_open($local, array(0 => array('pipe', 'r'), 1 => array('file', $lerr, 'a'), 2 => array('file', $lerr, 'a')), $lpipes);
    if (!is_resource($rp) || !is_resource($lp)) {
        @unlink($rerr);
        @unlink($lerr);
        return array(false, 0, 'could not start the copy');
    }
    $bytes = 0;
    $broken = false;
    $t0 = microtime(true);
    while (!feof($rpipes[1])) {
        $chunk = $filter ? fgets($rpipes[1]) : fread($rpipes[1], 1048576);
        if ($chunk === false || $chunk === '')
            continue;
        $bytes += strlen($chunk);
        if ($filter)
            $chunk = $filter($chunk);
        for ($off = 0, $n = strlen($chunk); $off < $n; $off += $w) {
            $w = @fwrite($lpipes[0], substr($chunk, $off, 1048576));
            if ($w === false || $w === 0) {
                $broken = true;
                break 2;
            }
        }
        tr_detail($u, $label.': '.transfer_bytes($bytes).($total > 0 ? ' of about '.transfer_bytes($total) : '')
                      .', '.transfer_bytes($bytes / max(1, microtime(true) - $t0)).'/s');
    }
    if ($broken)
        proc_terminate($rp);
    fclose($rpipes[1]);
    fclose($lpipes[0]);
    $rrc = proc_close($rp);
    $lrc = proc_close($lp);
    $e = trim(implode("\n", array_slice(array_filter(array_map('trim', explode("\n", (string)@file_get_contents($rerr)."\n".(string)@file_get_contents($lerr)))), -12)));
    @unlink($rerr);
    @unlink($lerr);
    return array(!$broken && $rrc === 0 && $lrc === 0, $bytes, $e);
}

/* the account's file in /var/lib/reqad/transfer/accounts: made by a transfer */
function tr_marker($u, array $set = null) {
    $f = TR_VAR.'/accounts/'.$u.'.json';
    if ($set === null) {
        $m = json_decode((string)@file_get_contents($f), true);
        return is_array($m) ? $m : null;
    }
    file_put_contents($f, json_encode($set, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    chmod($f, 0600);
    return $set;
}

/* An account of that name is here: is it one a transfer made (its uid, and
   made when the record was - a uid can be given again)? Throws when it is not. */
function tr_marker_check($u, array $acct, $main) {
    $marker = tr_marker($u);
    if (!$marker || (int)($marker['uid'] ?? -1) !== (int)$acct['id']
        || abs(strtotime($acct['created_at'].' UTC') - (int)$marker['created']) > 900)
        throw new Exception("An account $u already exists here and was not made by a transfer; it is left alone.");
    if (strtolower($acct['domain']) !== $main)
        throw new Exception("The account $u here has the domain {$acct['domain']}, not $main.");
    tr_log($u, "Already here (made by a transfer on ".date('Y-m-d H:i', (int)$marker['created'])."): continuing it.");
    return $marker;
}

/* Set the account's system password to $hash as it is, a lock (!) included
   ('' or a hash this server cannot use: it keeps the random one). */
function tr_system_hash($u, $hash) {
    $hash = (string)$hash;
    if (!preg_match('/^!*\$[0-9a-z]{1,3}\$[^\s:]{8,}$/', $hash)) {
        tr_warn($u, 'The password on '.tr_src().' is in a form this server cannot use; the account has a random one (set one in Accounts > Manage).');
        return;
    }
    $p = proc_open('chpasswd -e', array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pp);
    fwrite($pp[0], $u.':'.$hash."\n");
    fclose($pp[0]);
    if (proc_close($p) === 0)
        tr_log($u, 'Password: the same as on '.tr_src().'.');
    else
        tr_warn($u, 'The password on '.tr_src().' could not be set; the account has a random one (set one in Accounts > Manage).');
}

/* The account's contact address, as confirmed, with only sign-in messages on:
   the move mails nobody (once, not again on a resume). */
function tr_contact($u, $email, array &$marker) {
    if (!empty($marker['contact']))
        return;
    $r = account_contact_import($u, $email);
    if (empty($r['ok'])) {
        tr_warn($u, 'Contact address: '.$r['error']);
        return;
    }
    if (!empty($r['data']['kept']))
        tr_log($u, 'Contact address: '.$r['data']['email'].' (already set here, kept).');
    elseif ($email !== '')
        tr_log($u, 'Contact address: '.$email.' (confirmed, no message sent).');
    else
        tr_log($u, 'Contact address: none on '.tr_src().'.');
    tr_log($u, 'Messages to the account: only sign-ins from a new device are on.');
    $marker['contact'] = $email !== '' ? $email : '-';
    tr_marker($u, $marker);
}

/* Serve $domain with a certificate brought from the old server ($key, leaf +
   chain in $chain). true when it was installed (the caller reloads the web server). */
function tr_certificate($u, $d, $key, $chain) {
    $x = $chain !== '' ? @openssl_x509_parse($chain) : false;
    if (!$key || !is_array($x)) {
        tr_log($u, "$d: no usable certificate on ".tr_src().'.');
        return false;
    }
    $issuer = (string)($x['issuer']['O'] ?? ($x['issuer']['CN'] ?? ''));
    if (($x['issuer'] ?? null) == ($x['subject'] ?? null)) {
        tr_log($u, "$d: ".tr_src().' had a self-signed certificate; not taken.');
        return false;
    }
    if ((int)$x['validTo_time_t'] < time()) {
        tr_log($u, "$d: the certificate on ".tr_src().' has expired; not taken.');
        return false;
    }
    $e = ssl_custom_install($d, $chain, $key, false);
    if ($e !== '') {
        tr_warn($u, "$d: the certificate was not installed: $e");
        return false;
    }
    ssl_keep_set($d, false);    // a mark left by an earlier site of this name
    tr_log($u, "$d: certificate from $issuer, valid until ".date('Y-m-d', (int)$x['validTo_time_t'])
               .(ssl_free_issuer($issuer) ? '; replaced with Let\'s Encrypt from '.date('Y-m-d', (int)$x['validTo_time_t'] - ssl_renew_days() * 86400).' once it points here.'
                                          : '; it does not renew here: renew it where it was bought.'));
    return true;
}

/* Sign the mail of $domain with the DKIM key $pem brought from the old server
   (its public half is already in the domain's DNS). true when written. */
function tr_dkim($domain, $pem) {
    $k = @openssl_pkey_get_private((string)$pem);
    if (!$k || !valid_domain($domain))
        return false;
    $pub = (string)(openssl_pkey_get_details($k)['key'] ?? '');
    $base = '/etc/exim/keys/'.$domain;
    if ($pub === '' || @file_put_contents($base.'.private.key', $pem) === false)
        return false;
    file_put_contents($base.'.public.key', $pub);
    foreach (array('.private.key' => 0640, '.public.key' => 0644) as $ext => $mode) {
        @chown($base.$ext, 'exim');
        @chgrp($base.$ext, 'mail');
        @chmod($base.$ext, $mode);
    }
    return true;
}

/*
 * Compressed mail from the old server (Dovecot there reads gzipped messages:
 * cPanel compresses on save, Reqad's compress_old_mail compresses old ones).
 * Called before the mail is copied, with the mailboxes that hold some (may be
 * none: the old server has compression on, so a later run may bring some).
 * Dovecot here gets the mail_compress plugin (setup_dovecot_compress.sh, once
 * a run; it only READS compressed mail, new mail stays plain), and each
 * mailbox goes into the list of mailboxes holding compressed mail, so the
 * Dovecot page will not turn the plugin off under them.
 */
function tr_mail_compressed($u, array $emails) {
    static $on = null;
    if ($on === null) {
        $on = !empty(mail_compress_status(true)['enabled']);
        if (!$on) {
            $r = mail_compress_enable();
            $on = $r['error'] === '';
            if ($on)
                tr_log($u, 'Mail compression: the old server keeps mail gzipped, so Dovecot here now reads compressed mail.');
        }
    }
    if (!$on)
        tr_warn($u, 'The old server keeps mail gzipped, but Dovecot here could not be set to read it, so those messages give errors: run '._PATH.'/scripts/update/setup_dovecot_compress.sh');
    if (!$emails)
        return;
    $marker = '/var/lib/reqad/compressed-mailboxes';
    $have = is_file($marker) ? array_flip(array_filter(array_map('trim', file($marker)))) : array();
    $add = '';
    foreach ($emails as $e)
        if (!isset($have[$e]))
            $add .= $e."\n";
    if ($add !== '' && file_put_contents($marker, $add, FILE_APPEND | LOCK_EX) !== false)
        @chmod($marker, 0644);
    tr_log($u, count($emails).' mailbox'.(count($emails) === 1 ? ' holds' : 'es hold').' gzipped mail.');
}

/*
 * Folder names with the INBOX. prefix (setup_dovecot_inbox_compat.sh). Mail
 * apps set up on the old server may still name the folders INBOX.Sent,
 * INBOX.Trash...; without the hidden INBOX. name space they make new empty
 * folders under Inbox and keep sent mail, drafts and junk there. Called after
 * an account's mail is copied (so copied ~/.INBOX.* folders are merged too).
 * $emails = the copied mailboxes that need it; $all = turn it on for every
 * mailbox when it is off (else only for $emails). When it is already on for
 * all, only leftovers are merged; when it is on per mailbox, $emails are added.
 */
function tr_inbox_compat($u, array $emails, $all) {
    $sh = '/bin/bash '.escapeshellarg(_PATH.'/scripts/update/setup_dovecot_inbox_compat.sh');
    if (!is_file(_PATH.'/scripts/update/setup_dovecot_inbox_compat.sh'))
        return;
    $st = array();
    foreach (explode("\n", (string)shell_exec($sh.' --status 2>/dev/null')) as $l)
        if (strpos($l, '=') !== false) {
            list($k, $v) = explode('=', trim($l), 2);
            $st[$k] = $v;
        }
    $scope = $st['compat'] ?? 'no';
    $runs = array();
    if ($scope === 'all')
        $runs[] = array('--apply');
    elseif (!$emails)
        return;
    elseif ($scope === 'no' && $all)
        $runs[] = array('--on');
    else
        foreach ($emails as $e)
            $runs[] = array('--on', '--user='.$e);
    $fail = false;
    foreach ($runs as $args) {
        $out = array();
        exec($sh.' '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1', $out, $rc);
        foreach ($out as $l)
            if (trim($l) !== '')
                tr_log($u, '   '.trim($l));
        if ($rc !== 0)
            $fail = true;
    }
    if ($fail)
        tr_warn($u, 'The INBOX. folder names could not be set up for every mailbox, so mail apps set up on the old server may make new empty folders under Inbox: run '._PATH.'/scripts/update/setup_dovecot_inbox_compat.sh --on');
    elseif ($scope !== 'all')
        tr_log($u, 'Mail apps that name the folders INBOX.Sent, INBOX.Trash... (as on the old server) now use the same folders here.');
}

/*
 * Folders under INBOX for these mailboxes (setup_dovecot_inbox_compat.sh
 * --layout=inbox): they list INBOX.Sent, INBOX.spam... exactly as the old
 * server did, so the mail apps set up there keep their copies and settings
 * after the switch and download nothing again. Done before any app connects
 * here; the files on disk are as for any other mailbox. Returns the mailboxes
 * it could not set up (the caller falls back to tr_inbox_compat() for them).
 */
function tr_mail_layout($u, array $emails) {
    $script = _PATH.'/scripts/update/setup_dovecot_inbox_compat.sh';
    if (!$emails)
        return array();
    if (!is_file($script))
        return $emails;
    $failed = array();
    foreach ($emails as $e) {
        $out = array();
        exec('/bin/bash '.escapeshellarg($script).' --layout=inbox '.escapeshellarg('--user='.$e).' 2>&1', $out, $rc);
        if ($rc !== 0) {
            $failed[] = $e;
            foreach ($out as $l)
                if (trim($l) !== '')
                    tr_log($u, '   '.trim($l));
        }
    }
    $ok = count($emails) - count($failed);
    if ($ok)
        tr_log($u, $ok.' mailbox'.($ok === 1 ? ' lists its' : 'es list their').' folders under INBOX (INBOX.Sent, INBOX.spam...) as on the old server, so mail apps keep what they have.');
    if ($failed)
        tr_warn($u, 'These mailboxes list their folders at the top level here, so mail apps set up on the old server will download their mail again: '.implode(', ', $failed).'. To change one before its apps connect: '.$script.' --layout=inbox --user=<address>');
    return $failed;
}

/* run one of the scripts/import_*.php scripts; its output into the log */
/*
 * Old mailbox password hashes (MD5-CRYPT $1$, DES-CRYPT 13 characters), kept
 * as they are so the mailboxes keep their passwords: Dovecot 2.4 refuses them
 * until auth_allow_weak_schemes is on, which setup_dovecot_weak_schemes.sh
 * turns on (once per run; it does nothing when it already is). $n = how many
 * of the account's mailboxes got one.
 */
function tr_weak_hash($hash) {
    $h = preg_replace('/^\{[A-Za-z0-9.-]+\}/', '', (string)$hash);
    return strncmp($h, '$1$', 3) === 0 || preg_match('#^[./0-9A-Za-z]{13}$#', $h);
}
function tr_weak_hashes($u, $n) {
    static $done = false;
    if ($n <= 0)
        return;
    tr_log($u, "$n mailbox".($n === 1 ? ' has' : 'es have').' an old MD5/DES password hash; it works, and gets a strong one when its password is changed.');
    if ($done)
        return;
    $done = true;
    exec('/bin/bash '.escapeshellarg(_PATH.'/scripts/update/setup_dovecot_weak_schemes.sh').' --apply 2>&1', $out, $rc);
    foreach ($out as $l)
        if (trim($l) !== '')
            tr_log($u, '   '.trim($l));
    if ($rc !== 0)
        tr_warn($u, 'Dovecot could not be set to accept old MD5/DES password hashes, so those mailboxes cannot log in yet: run '._PATH.'/scripts/update/setup_dovecot_weak_schemes.sh');
}

function tr_import($u, $script, array $args) {
    $cmd = TR_PHP.' -d memory_limit=1024M '._PATH.'/scripts/'.$script.' '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1';
    exec($cmd, $out, $rc);
    foreach ($out as $l)
        if (trim($l) !== '')
            tr_log($u, '   '.rtrim($l));
    if ($rc !== 0)
        tr_warn($u, $script.' ended with an error (see above).');
    return $out;
}

/* a local version for one of the old server: the same, else the one chosen
   for it on the PHP step, else the nearest newer */
function tr_local_php($u, $version, $what) {
    if ($version === '')
        return '';
    if (transfer_php_local($version)['status'] === 'installed')
        return $version;
    $near = transfer_php_nearest($version);
    if (isset(transfer_php_map()[$version]))
        tr_log($u, "$what: PHP $version is not installed here, PHP $near is used instead (chosen for the transfer).");
    else
        tr_warn($u, "$what: PHP $version is not installed here, PHP ".($near ?: 'default').' is used instead. Install PHP '.$version.' in PHP Settings and switch the site back if it needs it.');
    return $near;
}

/* lines from the add-ons: "! ..." = a warning */
function tr_lines($u, $lines) {
    foreach ((array)$lines as $l) {
        $l = trim((string)$l);
        if ($l === '')
            continue;
        if ($l[0] === '!')
            tr_warn($u, ltrim(substr($l, 1)));
        else
            tr_log($u, $l);
    }
}

/*
 * Password files of protected folders (~/.htpasswds/<folder>/passwd, named by
 * AuthUserFile in the folder's .htaccess) arrive owned by the account alone,
 * because the home is unpacked AS the account, and the web server cannot open
 * them: the right password then answers 500. The top folder gets the web
 * server's group (root, lchgrp: never follows a link), its folders o+x and its
 * files o+r (as the account) - other accounts still cannot enter the top one.
 */
function tr_htpasswds($u) {
    $dir = '/home/'.$u.'/.htpasswds';
    $st = @lstat($dir);
    if (!$st || ($st['mode'] & 0170000) !== 0040000)
        return;
    $pw = posix_getpwnam($u);
    if (!$pw || $st['uid'] !== $pw['uid']) {
        tr_warn($u, '~/.htpasswds is not the account\'s own folder: left as it is (password-protected folders may answer 500).');
        return;
    }
    $grp = web_group();
    if (!@lchgrp($dir, $grp)) {
        tr_warn($u, "~/.htpasswds: could not give it the group $grp (password-protected folders may answer 500).");
        return;
    }
    $q = escapeshellarg($dir);
    shell_exec('runuser -u '.escapeshellarg($u).' -- sh -c '.escapeshellarg(
        "chmod 0750 $q && find $q -mindepth 1 \\( -type d -exec chmod o+x {} + \\) -o \\( -type f -exec chmod o+r {} + \\)").' 2>&1');
    tr_log($u, "~/.htpasswds (passwords of protected folders) readable by the web server ($grp).");
}

/* Password protected directories for the account panel: $dirs = array(folder,
   name, users: name => password hash), checked again by protect_import().
   Returns the folders now protected. */
function tr_protected_import($u, array $dirs, $how = 'users and passwords as they were') {
    if (!$dirs)
        return array();
    $r = protect_import($u, $dirs);
    if (empty($r['ok'])) {
        tr_warn($u, 'The password protected folders were not taken: '.$r['error']);
        return array();
    }
    if ($r['data']['folders'])
        tr_log($u, 'Password protected: ~/'.implode(', ~/', $r['data']['folders']).' ('.$how.').');
    foreach ($r['warnings'] as $w)
        tr_warn($u, $w);
    return (array)$r['data']['folders'];
}

/*
 * The account's databases: $dbmap = name => its users (the old server's
 * names, kept). Users first (with their password hashes, read from the old
 * server's MariaDB), then each database made and copied with mysqldump over
 * ssh (owners of views, triggers and routines pointed at the account's own
 * users), then the users given their databases. $remote: null = only say
 * which other addresses a user could log in from on the old server; a list of
 * array(user, database, host) = give those addresses here too
 * (database_remote_add(), which opens the firewall for them).
 */
function tr_databases($u, array $dbmap, array &$marker, $remote = null) {
    if (!$dbmap)
        return;
    tr_step($u, 'Databases', count($dbmap).' to copy');

    $users = array();
    foreach ($dbmap as $name => $us)
        foreach ($us as $x)
            $users[$x] = true;
    foreach (array_keys($users) as $x)
        if (!valid_mysql_identifier($x) || in_array(strtolower($x), array('root', 'mysql', 'reqad', 'mariadb.sys'), true)) {
            tr_warn($u, "Database user $x is not taken (not a name this server can give an account).");
            unset($users[$x]);
        }

    /* passwords (hashes) and the other addresses of the users */
    $hashes = $hosts = array();
    if ($users) {
        $in = "'".implode("','", array_keys($users))."'";
        $rows = tr_remote('mysql -N -B -e '.escapeshellarg("SELECT User, Host FROM mysql.user WHERE User IN ($in)").' 2>/dev/null');
        $sql = '';
        foreach (explode("\n", $rows) as $l) {
            $p = explode("\t", trim($l));
            if (count($p) !== 2 || !isset($users[$p[0]]))
                continue;
            $hosts[$p[0]][] = $p[1];
            if ($p[1] === 'localhost')
                $sql .= "SELECT '@@U ".$p[0]."'; SHOW CREATE USER '".$p[0]."'@'localhost';\n";
        }
        $cur = '';
        foreach (explode("\n", $sql !== '' ? tr_remote('mysql -N -B --force 2>/dev/null <<\'REQADSQL\''."\n".$sql."REQADSQL\n") : '') as $l) {
            if (strpos($l, '@@U ') === 0)
                $cur = trim(substr($l, 4));
            elseif ($cur !== '' && preg_match("/'(\*[0-9A-Fa-f]{40})'/", $l, $m))
                $hashes[$cur] = strtoupper($m[1]);
        }
    }

    /* users first: views and triggers name them as their owners */
    $made_users = array();
    $local_users = array();
    foreach (mysql_rows("SELECT User FROM mysql.user WHERE Host = 'localhost'") as $x)
        $local_users[$x] = true;
    foreach (array_keys($users) as $x) {
        $ours = in_array($x, (array)$marker['dbusers'], true);
        if (isset($local_users[$x]) && !$ours) {
            tr_warn($u, "Database user $x already exists here (not made by this transfer); left alone.");
            continue;
        }
        if (strlen($x) > 80) {
            tr_warn($u, "Database user $x: the name is too long for MariaDB; not taken.");
            continue;
        }
        if (!isset($local_users[$x]) && ($e = limit_allows($u, 'dbuser', array('user' => $x))) !== '') {
            tr_warn($u, "Database user $x: $e");
            continue;
        }
        if (isset($hashes[$x]))
            $auth = 'IDENTIFIED BY PASSWORD '.mysql_quote($hashes[$x]);
        else {
            $pw = mailbox_random_password(20);
            $auth = 'IDENTIFIED BY '.mysql_quote($pw);
            tr_warn($u, "Database user $x: its password could not be copied; it has the new password $pw - put it in the site's configuration.");
        }
        $out = mysql_exec((isset($local_users[$x]) ? 'ALTER' : 'CREATE').' USER '.mysql_quote($x).'@'.mysql_quote('localhost').' '.$auth);
        if (trim($out) !== '') {
            tr_warn($u, "Database user $x was not made: ".trim($out));
            continue;
        }
        database_conn_apply($x, 'localhost', database_conn_limit($u));
        $made_users[$x] = true;
        if (!$ours) {
            $marker['dbusers'][] = $x;
            tr_marker($u, $marker);
        }
        if (strlen($x) > database_user_max())
            tr_log($u, "   $x: longer than ".database_user_max().' characters (works, but the panel cannot make such names).');
        if ($remote === null)
            foreach (array_diff($hosts[$x] ?? array(), array('localhost')) as $h)
                tr_warn($u, "Database user $x could also log in from $h on ".tr_src()."; add that address in Databases > Remote access if it is still needed.");
    }

    $local_dbs = array_flip(mysql_rows('SHOW DATABASES'));
    $copied = array();      // name => true: made and copied here
    $replaced = array();    // database => new owner => the old owners it stands for
    foreach ($dbmap as $name => $us) {
        if (!valid_mysql_db_name($name) || in_array($name, database_system_schemas(), true)) {
            tr_warn($u, "Database $name is not taken (not a name this server can use).");
            continue;
        }
        $ours = in_array($name, (array)$marker['dbs'], true);
        if (isset($local_dbs[$name])) {
            if (!$ours) {
                tr_warn($u, "Database $name already exists here (not made by this transfer); left alone.");
                continue;
            }
            mysql_exec('DROP DATABASE `'.$name.'`');
        }
        if (strpos($name, $u.'_') === 0 && strlen($name) > strlen($u) + 1) {
            $r = database_create(array('account' => $u, 'name' => substr($name, strlen($u) + 1)));
            if (empty($r['ok'])) {
                tr_warn($u, "Database $name was not made: ".$r['error']);
                continue;
            }
        } else {
            if (($e = limit_allows($u, 'database', array('database' => $name))) !== '') {
                tr_warn($u, "Database $name: $e");
                continue;
            }
            $out = mysql_exec('CREATE DATABASE `'.$name.'`');
            /* "<user>_" alone is the account's by its name already */
            $r = trim($out) !== '' ? result_error(trim($out))
               : (database_owner($name) === $u ? result_ok('') : database_assign($name, $u));
            if (empty($r['ok'])) {
                tr_warn($u, "Database $name was not made: ".$r['error']);
                continue;
            }
        }
        if (!$ours) {
            $marker['dbs'][] = $name;
            tr_marker($u, $marker);
        }

        /* owners of views, triggers and routines: the account's own users;
           any other (root, a user not taken) becomes the database's first user */
        $owner = '';
        foreach ($us as $x)
            if (isset($made_users[$x])) {
                $owner = $x;
                break;
            }
        $fallback = $owner !== '' ? $owner : $u;
        $filter = function ($l) use ($made_users, $fallback, $name, &$replaced) {
            if (strncmp($l, 'INSERT INTO', 11) === 0)
                return $l;
            if (strncmp($l, 'SET @@GLOBAL.GTID_PURGED', 24) === 0 || strncmp($l, 'SET @@SESSION.SQL_LOG_BIN', 25) === 0)
                return '';
            if (strpos($l, '_0900_') !== false)
                $l = preg_replace(array('/\butf8mb4_0900_bin\b/', '/\butf8mb4_0900_[a-z_]+/'), array('utf8mb4_bin', 'utf8mb4_unicode_520_ci'), $l);
            if (strpos($l, 'DEFINER=') !== false)
                $l = preg_replace_callback('/DEFINER=`([^`]*)`@`([^`]*)`/', function ($m) use ($made_users, $fallback, $name, &$replaced) {
                    if (isset($made_users[$m[1]]))
                        return 'DEFINER=`'.$m[1].'`@`localhost`';
                    $replaced[$name][$fallback][$m[1]] = true;
                    return 'DEFINER=`'.$fallback.'`@`localhost`';
                }, $l);
            return $l;
        };
        /* the users get the database BEFORE the copy: a view is checked
           against its owner's rights when it is made (a view calling a
           function: "execute command denied" stopped the import there) */
        foreach ($us as $x)
            if (isset($made_users[$x])) {
                $g = database_grant($x, $name, 'all');
                if (empty($g['ok']))
                    tr_warn($u, "$x could not be given $name: ".$g['error']);
            }
        $dump = 'nice -n 10 mysqldump --single-transaction --quick --routines --triggers --events --hex-blob --no-tablespaces'
              . ' --default-character-set=utf8mb4 --max-allowed-packet=1G '.escapeshellarg($name);
        /* innodb_strict_mode off for the copy: tables made on the old server
           while it was off (InnoDB with ROW_FORMAT=FIXED, an old Magento's)
           are refused with it on ("Wrong create options") and the rest of
           the dump is lost; off, MariaDB uses its default row format */
        list($ok, $bytes, $e) = tr_pipe($u, $dump, 'mysql --default-character-set=utf8mb4 --max-allowed-packet=1G'
            .' '.escapeshellarg('--init-command=SET SESSION innodb_strict_mode=0').' '.escapeshellarg($name), "Database $name", 0, $filter);
        if ($ok)
            tr_log($u, "Database $name: ".transfer_bytes($bytes).' copied.');
        else
            tr_warn($u, "Database $name: the copy reported problems".($e !== '' ? ":\n".$e : '.'));
        tr_log($u, "   users: ".($us ? implode(', ', $us) : 'none'));
        $copied[$name] = true;
    }

    /* rights on single tables, columns and routines (the lists above are
       whole databases), then what owners changed above need in the
       account's other databases */
    tr_db_fine_grants($u, $made_users, $copied);
    tr_db_owner_refs($u, $copied, $replaced);

    /* the addresses users could connect from on the old server */
    foreach ((array)$remote as $rg) {
        list($x, $name, $h) = $rg;
        if (!isset($made_users[$x]))
            continue;
        if (in_array($h, db_remote_hosts($name, $x), true))
            continue;
        $r = database_remote_add($x, $name, $h);
        if (empty($r['ok']))
            tr_warn($u, "Remote access of $x to $name from $h was not given: ".$r['error']);
        else
            tr_log($u, "   $x may use $name from $h too".(($r['data']['firewall'] ?? '') === 'error' ? ' (the firewall could not be opened for it)' : '').'.');
    }
}

/* A table, column or routine name as an SQL identifier; null when it is not
   one this code writes into a GRANT (mysql -B escapes \t \n \\ in values). */
function tr_db_ident($s) {
    $s = (string)$s;
    if ($s === '' || strlen($s) > 64 || preg_match('/[\x00-\x1f\\\\]/', $s))
        return null;
    return '`'.str_replace('`', '``', $s).'`';
}

/*
 * Rights the account's database users had on single tables, columns and
 * routines on the old server (mysql.tables_priv / columns_priv / procs_priv:
 * given by hand, so cPanel's list of a user's databases never has them),
 * given again here - only for users this transfer made and databases it
 * copied; rights in another account's database are named, not given.
 */
function tr_db_fine_grants($u, array $made_users, array $copied) {
    if (!$made_users)
        return;
    $in = implode(',', array_map('mysql_quote', array_keys($made_users)));
    $sql = "SELECT 'T', User, Db, Table_name, '', Table_priv FROM mysql.tables_priv WHERE Host = 'localhost' AND User IN ($in) AND Table_priv <> '';\n"
         . "SELECT 'C', User, Db, Table_name, Column_name, Column_priv FROM mysql.columns_priv WHERE Host = 'localhost' AND User IN ($in);\n"
         . "SELECT 'P', User, Db, Routine_name, Routine_type, Proc_priv FROM mysql.procs_priv WHERE Host = 'localhost' AND User IN ($in);\n";
    $out = tr_remote('mysql -N -B 2>/dev/null <<\'REQADSQL\''."\n".$sql."REQADSQL\n");
    $known = array(
        'T' => array('select', 'insert', 'update', 'delete', 'create', 'drop', 'references', 'index', 'alter',
                     'create view', 'show view', 'trigger', 'delete versioning rows' => 'delete history'),
        'C' => array('select', 'insert', 'update', 'references'),
        'P' => array('execute', 'alter routine'),
    );
    $grants = $cols = array();
    $other = array();
    foreach (explode("\n", $out) as $l) {
        $p = explode("\t", rtrim($l, "\r"));
        if (count($p) !== 6 || !isset($known[$p[0]]) || !isset($made_users[$p[1]]))
            continue;
        list($kind, $user, $db, $obj, $sub, $privs) = $p;
        if (!isset($copied[$db])) {
            $other[$user.' on '.$db.'.'.$obj] = true;
            continue;
        }
        $o = tr_db_ident($obj);
        $s = $kind === 'C' ? tr_db_ident($sub) : '';
        if ($o === null || $s === null || ($kind === 'P' && !in_array($sub, array('PROCEDURE', 'FUNCTION'), true))) {
            tr_warn($u, "Database user $user: its rights on $db.$obj were not taken (a name this transfer does not write).");
            continue;
        }
        foreach (explode(',', strtolower($privs)) as $pr) {
            $pr = trim($pr);
            $map = $known[$kind];
            $name = isset($map[$pr]) ? $map[$pr] : (in_array($pr, $map, true) ? $pr : '');
            if ($name === '')
                continue;       // Grant (WITH GRANT OPTION) and unknown ones
            $on = ($kind === 'P' ? $sub.' ' : '').'`'.$db.'`.'.$o;
            if ($kind === 'C')
                $cols[$user][$on][strtoupper($name)][] = $s;
            else
                $grants[$user][$on][] = strtoupper($name);
        }
    }
    foreach ($cols as $user => $ons)
        foreach ($ons as $on => $ps)
            foreach ($ps as $pr => $list)
                $grants[$user][$on][] = $pr.' ('.implode(', ', $list).')';
    foreach ($grants as $user => $ons)
        foreach ($ons as $on => $ps) {
            $r = trim(mysql_exec('GRANT '.implode(', ', array_unique($ps)).' ON '.$on.' TO '.mysql_quote($user).'@'.mysql_quote('localhost')));
            if ($r !== '')
                tr_warn($u, "Database user $user: its rights on $on were not given: $r");
            else
                tr_log($u, "   $user may use $on: ".implode(', ', array_unique($ps)).' (as on '.tr_src().').');
        }
    foreach (array_keys($other) as $what)
        tr_warn($u, "Database user $what: it had rights there on ".tr_src().', but that database is not one this transfer copied for the account; give them by hand if they are still needed.');
    if ($grants)
        mysql_exec('FLUSH PRIVILEGES');
}

/*
 * Views, triggers, routines and events whose owner was changed by the copy
 * (on cPanel they usually belong to the account's own MySQL login, which may
 * use every database of the account; here they belong to one of the
 * database's users): what they read or write in the account's OTHER copied
 * databases is given to their new owner, table by table (SELECT for a view,
 * SELECT, INSERT, UPDATE, DELETE for the rest - the old owner had all).
 * Tables of databases not copied for the account are only named.
 */
function tr_db_owner_refs($u, array $copied, array $replaced) {
    $all = array_flip(mysql_rows('SHOW DATABASES'));
    $given = 0;
    foreach ($replaced as $db => $owners) {
        if (!isset($copied[$db]))
            continue;
        $q = mysql_quote($db);
        $rows = mysql_rows(
            "SELECT 'trigger', TRIGGER_NAME, DEFINER, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = $q\n"
          . "UNION ALL SELECT 'view', TABLE_NAME, DEFINER, VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = $q AND SECURITY_TYPE = 'DEFINER'\n"
          . "UNION ALL SELECT LOWER(ROUTINE_TYPE), ROUTINE_NAME, DEFINER, ROUTINE_DEFINITION FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = $q AND SECURITY_TYPE = 'DEFINER'\n"
          . "UNION ALL SELECT 'event', EVENT_NAME, DEFINER, EVENT_DEFINITION FROM information_schema.EVENTS WHERE EVENT_SCHEMA = $q");
        foreach ($rows as $row) {
            $p = explode("\t", $row, 4);
            if (count($p) !== 4)
                continue;
            list($kind, $obj, $definer, $body) = $p;
            $owner = preg_replace('/@[^@]*$/', '', $definer);
            if (!isset($owners[$owner]) || !valid_mysql_identifier($owner))
                continue;
            $body = str_replace(array('\\n', '\\t', '\\r'), ' ', $body);     // mysql -B's escapes
            preg_match_all('/`?([A-Za-z0-9_$-]{1,64})`?\s*\.\s*`?([A-Za-z0-9_$]{1,64})`?/', $body, $m, PREG_SET_ORDER);
            $seen = array();
            foreach ($m as $ref) {
                list(, $db2, $t) = $ref;
                if ($db2 === $db || isset($seen[$db2.'.'.$t]) || in_array($db2, database_system_schemas(), true))
                    continue;
                $seen[$db2.'.'.$t] = true;
                if (!isset($copied[$db2])) {
                    if (isset($all[$db2]) || strpos($db2, $u.'_') === 0)
                        tr_warn($u, "The $kind $obj of $db uses $db2.$t, but $db2 is not a database this transfer copied for the account: its owner $owner has no rights there, so it may fail.");
                    continue;
                }
                $has = mysql_rows('SELECT 1 FROM mysql.db WHERE Host = \'localhost\' AND User = '.mysql_quote($owner)
                                . ' AND Db IN ('.mysql_quote($db2).', '.mysql_quote(str_replace('_', '\\_', $db2)).')');
                if ($has)
                    continue;
                $exists = mysql_rows('SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = '.mysql_quote($db2)
                                   . ' AND TABLE_NAME = '.mysql_quote($t));
                if (!$exists)
                    continue;       // a column (NEW.x), an alias or a routine, not a table
                $privs = $kind === 'view' ? 'SELECT' : 'SELECT, INSERT, UPDATE, DELETE';
                $r = trim(mysql_exec("GRANT $privs ON `$db2`.`$t` TO ".mysql_quote($owner).'@'.mysql_quote('localhost')));
                if ($r !== '')
                    tr_warn($u, "The $kind $obj of $db uses $db2.$t, but its owner $owner could not be given rights there: $r");
                else {
                    $given++;
                    tr_log($u, "   $owner may use $db2.$t ($privs): the $kind $obj of $db uses it (its owner on ".tr_src()
                        .' was '.implode(', ', array_keys($owners[$owner])).').');
                }
            }
        }
    }
    if ($given)
        mysql_exec('FLUSH PRIVILEGES');
}
