<?php
/* Web wrapper: the work is email_edit() in app/functions/emails.php. The form
   always carries the enable/disable switch; an empty password means "leave the
   password alone" and only apply the switch. */
$r = email_edit(array(
	'email'    => trim($_POST['email'] ?? ''),
	'password' => trim($_POST['password'] ?? ''),
	'enabled'  => isset($_POST['login_enabled']) && $_POST['login_enabled'] == '1',
	'size'     => trim($_POST['size'] ?? ''),      // mailbox size (Hosting Pro's field)
	'refuse_incoming' => isset($_POST['refuse_incoming']) && $_POST['refuse_incoming'] == '1',
	'refuse_message'  => isset($_POST['refuse_incoming']) ? trim($_POST['refuse_message'] ?? '') : null,
));

/* A mailbox held by the stolen-password guard (app/functions/mail_guard.php):
   a new password already released it in email_edit(); "Allow sending again"
   releases it without one. hold_frozen = what happens to the messages frozen
   during the hold. */
if ($r['ok'] && function_exists('mail_hold_get')) {
	$email = strtolower(trim($_POST['email'] ?? ''));
	$fz = (string)($_POST['hold_frozen'] ?? 'keep');
	if (!in_array($fz, array('keep', 'deliver', 'delete'), true))
		$fz = 'keep';
	if (mail_hold_get($email) && ($_POST['release_hold'] ?? '') === '1') {
		$rel = mail_hold_release($email, $fz, 'admin');
		if ($rel['ok'])
			$r['message'] .= ' '.$rel['message'];
		else
			$r['warnings'][] = $rel['error'];
		$r['warnings'] = array_merge($r['warnings'], $rel['warnings']);
	} elseif (!empty($r['data']['hold_released']) && $fz !== 'keep') {
		$n = mail_hold_frozen_do($email, $fz);
		if (is_int($n))
			$r['message'] .= ' '.$n.' frozen message'.($n === 1 ? '' : 's').($fz === 'delete' ? ' deleted.' : ' sent on.');
		else
			$r['warnings'][] = 'Frozen messages: '.$n;
	}
}

$msg_base = $_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].'/email-accounts/';
result_redirect($msg_base, $r);
