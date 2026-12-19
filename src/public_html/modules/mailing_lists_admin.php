<?php
/*
 * Mailing lists on 2087 (templates/mailing-lists.php + dist/js/mailing-lists.js):
 * one AJAX action, ajax-mailing-lists, with op = what to do. JSON out, the
 * result arrays of app/functions/mailing_lists.php (ok, message, warnings,
 * error, data) - the same functions as `reqad mailing-list` and the API:
 *   create          address, owners, real_name, description, subscribe_policy,
 *                   members (lines), welcome (1|0)       mailing_list_create()
 *   edit            id, settings[key] = value            mailing_list_edit()
 *   delete          id, confirm (the list's address)    mailing_list_delete()
 *   members-add     id, lines, welcome (1|0)             mailing_list_members_add()
 *   members-remove  id, addresses[] or lines, goodbye   mailing_list_members_remove()
 *   member-set      id, address, mail|moderated|name|ack|not_metoo|nodupes|conceal
 *   members-set     id, addresses[], mail|moderated (1|0)  the same, for each
 *   members-export  id: "Name <address>" lines
 *   senders-add     id, kind, patterns (lines)           mailing_list_sender_add()
 *   senders-remove  id, kind, pattern                    mailing_list_sender_remove()
 *   held-show       id, hid: headers + first text part   mailing_list_held_message()
 *   held            id, hids[], do (approve|discard|reject), reason, notify (1|0),
 *                   sender ('' | accept|hold|reject|discard|ban: its From goes there
 *                   first, Mailman's "add to a sender filter")
 * Held message text is mail from outside: the page shows it with .text() only.
 * Included by modules/ajax.php (POST only, CSRF checked).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$ml_out = function (array $r) {
	echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
};
$P = $_POST;
$op = api_str($P, 'op', 20);
if (!function_exists('mailing_list_off_reason'))
	$ml_out(result_error('Mailing lists are not part of this panel version.'));
if (($why = mailing_list_off_reason()) !== '')
	$ml_out(result_error($why));
$lines = function ($k) use ($P) {
	if (isset($P[$k]) && is_array($P[$k]))
		return array_values(array_filter(array_map('strval', array_filter($P[$k], 'is_scalar')), 'strlen'));
	$t = isset($P[$k]) && is_string($P[$k]) ? substr($P[$k], 0, 2000000) : '';
	return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $t)), 'strlen'));
};

$L = null;
if ($op !== 'create') {
	$L = mailing_list_get(api_str($P, 'id', 400));
	if (!$L)
		$ml_out(result_error('That mailing list is no longer here. Reload the page.'));
}
@set_time_limit(600);

switch ($op) {
case 'create':
	$o = array('address' => strtolower(api_str($P, 'address', 300)), 'owners' => api_str($P, 'owners', 5000));
	foreach (array('real_name', 'description', 'subscribe_policy') as $k)
		if (api_str($P, $k, 300) !== '')
			$o[$k] = api_str($P, $k, 300);
	$r = mailing_list_create($o);
	if ($r['ok'] && ($m = $lines('members'))) {
		$a = mailing_list_members_add($r['data']['id'], $m, (bool)api_bool($P, 'welcome'));
		if ($a['ok'])
			$r['message'] .= ' '.$a['message'];
		$r['warnings'] = array_merge($r['warnings'], $a['ok'] ? $a['warnings'] : array($a['error']));
	}
	$ml_out($r);

case 'edit':
	$spec = mailing_list_settings();
	$ch = array();
	foreach (isset($P['settings']) && is_array($P['settings']) ? $P['settings'] : array() as $k => $v)
		if (isset($spec[$k]) && is_scalar($v))
			$ch[$k] = (string)$v;
	$ml_out(mailing_list_edit($L['id'], $ch));

case 'delete':
	if (strtolower(api_str($P, 'confirm', 300)) !== $L['name'].'@'.$L['domain'])
		$ml_out(result_error('Type the list\'s address to delete it.'));
	$ml_out(mailing_list_delete($L['id']));

case 'members-add':
	$ml_out(mailing_list_members_add($L['id'], $lines('lines'), (bool)api_bool($P, 'welcome')));

case 'members-remove':
	$a = array();
	foreach ($lines(isset($P['addresses']) ? 'addresses' : 'lines') as $x) {
		list($addr) = ml_addr_parse($x);
		$a[] = $addr !== '' ? $addr : $x;
	}
	$ml_out(mailing_list_members_remove($L['id'], $a, (bool)api_bool($P, 'goodbye')));

case 'member-set':
	$o = array();
	foreach (array('mail', 'moderated', 'ack', 'not_metoo', 'nodupes', 'conceal') as $k)
		if (($b = api_bool($P, $k)) !== null)
			$o[$k] = $b ? 'on' : 'off';
	if (isset($P['name']))
		$o['name'] = api_str($P, 'name', 200);
	$ml_out(mailing_list_member_set($L['id'], api_str($P, 'address', 300), $o));

case 'members-set':
	$o = array();
	foreach (array('mail', 'moderated') as $k)
		if (($b = api_bool($P, $k)) !== null)
			$o[$k] = $b ? 'on' : 'off';
	$ml_out(mailing_list_members_set($L['id'], $lines('addresses'), $o));

case 'members-export':
	$ml_out(result_ok('', array('text' => mailing_list_members_text($L['id']), 'file' => $L['id'].'-members.txt')));

case 'senders-add':
	$ml_out(mailing_list_sender_add($L['id'], api_str($P, 'kind', 10), $lines('patterns')));

case 'senders-remove':
	$ml_out(mailing_list_sender_remove($L['id'], api_str($P, 'kind', 10), array(isset($P['pattern']) && is_string($P['pattern']) ? $P['pattern'] : '')));

case 'held-show':
	$ml_out(mailing_list_held_message($L['id'], (int)api_str($P, 'hid', 12)));

case 'held':
	$ml_out(mailing_list_held_many($L['id'], $lines('hids'), api_str($P, 'do', 10), api_str($P, 'reason', 500),
	                               (bool)api_bool($P, 'notify'), api_str($P, 'sender', 10)));
}
$ml_out(result_error('Unknown request.'));
