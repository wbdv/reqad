<?php
/* Email > Autoresponders: change (autoresponder_edit(), app/functions/emails.php).
   The address comes from the saved row, never from the form. A reply
   formatted in the account panel keeps its formatting while its text is sent
   back unchanged (this page edits only the text). */
$o = array(
	'id'        => (int)($_POST["id"] ?? 0),
	'subject'   => (string)($_POST["subject"] ?? ''),
	'message'   => (string)($_POST["message"] ?? ''),
	'date_from' => (string)($_POST["date_from"] ?? ''),
	'date_to'   => (string)($_POST["date_to"] ?? ''),
);
$old = autoresponder_get($o['id']);
if ($old && $old['html'] !== '' && trim(str_replace("\r\n", "\n", $o['message'])) === $old['message'])
	unset($o['message']);
$r = autoresponder_edit($o);
result_redirect($_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].'/autoresponders/', $r);
