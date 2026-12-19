<?php
/* Email > Exim > Sending limits > Mailboxes on hold: allow a mailbox held by
   the stolen-password guard to send again (mail_hold_release() in
   app/functions/mail_guard.php), keeping, delivering or deleting the
   messages frozen during the hold. */
$email  = strtolower(trim((string)($_POST['email'] ?? '')));
$frozen = (string)($_POST['frozen'] ?? 'keep');
$r = mail_hold_release($email, in_array($frozen, array('keep', 'deliver', 'delete'), true) ? $frozen : 'keep', 'admin');
route_log("mail hold release $email ($frozen): ".($r['ok'] ? 'ok' : $r['error']));
result_redirect('/email-config/exim/?tab=limits', $r);
