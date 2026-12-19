<?php
/* Stop a process of a hosting account (Resource Usage > <account> > Running
   now). POST: user, pid, start (its start time, so a pid used again is never
   hit), range. resources_stop() sends TERM, then KILL after 5 seconds, AS the
   account (fm-helper verb kill). */

$rs_user = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim((string)($_POST['user'] ?? ''))));
$rs_range = ($_POST['range'] ?? '') === '2days' ? '2days' : 'day';
$rs_base = $_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].'/resources/'.rawurlencode($rs_user).'/?range='.$rs_range.'#now';

if ($rs_user === '' || !account_get($db, $rs_user))
	msg_redirect($_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].'/resources/', 'Error: Account not found.', 'error');

result_redirect($rs_base, resources_stop($rs_user, (int)($_POST['pid'] ?? 0), (string)($_POST['start'] ?? '')));
