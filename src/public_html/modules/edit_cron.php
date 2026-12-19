<?php

$orig_line = trim($_POST["orig_line"] ?? '');
$cron_type = trim($_POST["cron_type"] ?? '');
$cron_user = trim($_POST["cron_user"] ?? '');
$cron_min  = trim($_POST["cron_min"]  ?? '');
$cron_hour = trim($_POST["cron_hour"] ?? '');
$cron_dom  = trim($_POST["cron_dom"]  ?? '');
$cron_mon  = trim($_POST["cron_mon"]  ?? '');
$cron_dow  = trim($_POST["cron_dow"]  ?? '');
$cron_cmd  = trim($_POST["cron_cmd"]  ?? '');

$cron_cmd = str_replace(["\r", "\n"], '', $cron_cmd);

$errmsg     = '';
$successmsg = '';

$cron_id    = trim($_POST["cron_id"] ?? '');
$cron_on    = !empty($_POST["cron_on"]);
$cron_wason = ($_POST["cron_was_on"] ?? '1') !== '0';

// A hosting account's job (cron_id set by the list): changed by its id through
// app/functions/cron.php, as the account panel does, so a paused job keeps the
// panel's "#reqad-off " form and the job keeps its name.
$cron_by_id = $cron_id !== '' && $cron_type === 'user' && $cron_user !== 'root';

if (!$cron_by_id && $orig_line == '') {
    $errmsg = "Error: Original cron entry not specified.";
}

// Validate schedule fields
$sched_pattern = '/^[\d\*\/\-\,]+$/';
if ($errmsg == '' && (
    !preg_match($sched_pattern, $cron_min) || !preg_match($sched_pattern, $cron_hour) ||
    !preg_match($sched_pattern, $cron_dom) || !preg_match($sched_pattern, $cron_mon)  ||
    !preg_match($sched_pattern, $cron_dow))) {
    $errmsg = "Error: Invalid cron schedule fields.";
}

if ($errmsg == '' && $cron_cmd == '') {
    $errmsg = "Error: Command cannot be empty.";
}

// Block root cron management when root_access is disabled. Global crons live in
// /etc/crontab (run as root); root's user crontab is equally off-limits.
// Defaults ON when absent (matching add_ssh_key.php / delete_ssh_key.php).
if ($errmsg == '') {
    $root_access = isset($ini['root_access']) ? (int)$ini['root_access'] : 1;
    if (!$root_access && ($cron_type === 'global' || $cron_user === 'root')) {
        $errmsg = "Error: Root cron management is disabled on this server.";
    }
}

// Validate user
if ($errmsg == '') {
    $valid_users = array('root');
    $q = $db->query('SELECT user FROM accounts');
    while ($ur = $q->fetchArray()) { $valid_users[] = $ur["user"]; }
    if (!in_array($cron_user, $valid_users, true)) {
        $errmsg = "Error: Invalid user.";
    }
}

$schedule = "$cron_min $cron_hour $cron_dom $cron_mon $cron_dow";
$new_line  = $cron_type === 'global' ? "$schedule $cron_user $cron_cmd" : "$schedule $cron_cmd";
$cron_file = $cron_type === 'global' ? '/etc/crontab' : '/var/spool/cron/' . $cron_user;

if ($errmsg == '' && $cron_by_id) {
    if (!preg_match('/^x?[a-z0-9]{7,8}$/', $cron_id) || !account_get($db, $cron_user)) {
        $errmsg = "Error: Invalid cron job.";
    } else {
        $r = cron_edit($cron_user, $cron_id, array('name' => trim($_POST['cron_name'] ?? ''), 'schedule' => $schedule, 'command' => $cron_cmd, 'on' => $cron_on));
        if (!$r['ok']) {
            $errmsg = 'Error: '.$r['error'];
        } else {
            $successmsg = $cron_on === $cron_wason
                ? "Cron job for user $cron_user saved."
                : ($cron_on ? "Cron job for user $cron_user saved and enabled." : "Cron job for user $cron_user saved and disabled.");
            error_log(date("Y-m-d H:i:s") . substr((string)microtime(), 1, 8) . " " . $_SERVER["REMOTE_ADDR"] . " " . auth_user() . " edit cron (user=$cron_user, id=$cron_id" . ($cron_on ? '' : ', disabled') . "): $schedule $cron_cmd\n", 3, '../log/route_log');
        }
    }
} elseif ($errmsg == '') {
    // The helper matches on whitespace-normalised lines (the table rebuilds the
    // entry from parsed fields, while the file may be padded), replaces it in
    // place and preserves the crontab's owner and mode.
    $cmd = 'sudo ' . _PATH . '/scripts/cron_edit.sh ' . escapeshellarg($cron_file) . ' '
         . escapeshellarg($orig_line) . ' ' . escapeshellarg($new_line) . ' 2>&1';
    $out = trim((string)shell_exec($cmd . '; echo "rc=$?"'));
    $rc  = 1;
    if (preg_match('/rc=(\d+)$/', $out, $m)) {
        $rc  = (int)$m[1];
        $out = trim(preg_replace('/rc=\d+$/', '', $out));
    }

    if ($rc !== 0) {
        $errmsg = $out != '' ? $out : "Error: Cron job could not be updated.";
    } else {
        $successmsg = "Cron job successfully updated.";
        if ($cron_type !== 'global')
            account_shell_cron_sync($cron_user);
        error_log(date("Y-m-d H:i:s") . substr((string)microtime(), 1, 8) . " " . $_SERVER["REMOTE_ADDR"] . " " . auth_user() . " edit cron ($cron_type, user=$cron_user): $orig_line -> $new_line\n", 3, '../log/route_log');
    }
}
?>
