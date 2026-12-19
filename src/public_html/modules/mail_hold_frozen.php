<?php
/* Email > Exim > Sending limits > Mailboxes on hold: the messages frozen
   during a hold that already ended (with a new password): deliver or delete
   them (mail_hold_frozen_do() in app/functions/mail_guard.php). */
$email = strtolower(trim((string)($_POST['email'] ?? '')));
$do    = (string)($_POST['do'] ?? '');
$n = mail_hold_frozen_do($email, $do);
route_log("mail hold frozen $email ($do): $n");
result_redirect('/email-config/exim/?tab=limits', is_int($n)
	? result_ok($n.' frozen message'.($n === 1 ? '' : 's').' of '.$email.($do === 'delete' ? ' deleted.' : ' sent on.'))
	: result_error($n));
