<?php
/*
 * Mailing lists (core; replaces cPanel's Mailman 2): lists, their settings,
 * members, sender rules and held messages. Shared by `reqad mailing-list`,
 * the panels and the API; returns result_ok() / result_error().
 *
 * The mail side is the engine bin/reqad-mailing-list (installed as
 * /usr/local/bin/reqad-mailing-list, runs only as the system user reqadlist).
 * Its data is /var/lib/reqad/mailing-lists (reqadlist:reqad 2770):
 * lists.db holds settings, members, sender rules and held messages (schema in
 * the engine). This file writes settings, members and sender rules into
 * lists.db directly (group reqad); everything that sends mail or touches the
 * list's files (welcome / goodbye notices, held posts, deleting a list) goes
 * through the engine as reqadlist: scripts/mail/mailing-list-helper.sh engine
 * <command>. Which addresses are lists reaches exim through the helper's
 * `sync` (/etc/exim/mailing_lists/<domain>), run after a list is made or
 * deleted. Settings keep Mailman 2's names and meanings, so a moved list
 * behaves as before (plan: .claude/plans/mailing-lists.md).
 *
 * A list is <name>@<domain>, id "<name>_<domain>". Besides its own address it
 * takes <name>-request, -owner, -admin, -bounces[+...], -confirm[+...],
 * -join, -leave, -subscribe and -unsubscribe: none of them may be a mailbox
 * or a forwarder (mailing_list_claims(), asked by email_create() and
 * forwarder_create()), and the other way round (mailing_list_name_conflict()).
 */

if (!defined('ML_BASE'))
	define('ML_BASE', '/var/lib/reqad/mailing-lists');
define('ML_DB', ML_BASE.'/lists.db');
define('ML_ENGINE', '/usr/local/bin/reqad-mailing-list');
if (!defined('ML_HELPER'))
	define('ML_HELPER', (defined('_PATH') ? _PATH : '/usr/local/reqad').'/scripts/mail/mailing-list-helper.sh');

/* The addresses a list takes besides its own (exim router reqad_mailing_lists;
   the two ending in '+' take anything after it). */
function mailing_list_suffixes() {
	return array('-request', '-owner', '-admin', '-bounces', '-bounces+', '-confirm', '-confirm+',
	             '-join', '-leave', '-subscribe', '-unsubscribe');
}

/* Mailing lists are off by default: mailinglists=1 in etc/server-software.ini
   (with email=1, feature_enabled()) turns them on, then
   scripts/update/setup_mailing_lists.sh (every update) sets up the engine,
   its services, the exim router and the list pages. Turned off again, that
   script takes the services, router and pages out; lists.db and the archives
   stay, and lists.db is still read so a list's addresses stay reserved and an
   account's or domain's removal still deletes its lists. */
function mailing_list_enabled() {
	return feature_enabled(isset($GLOBALS['ini']) && is_array($GLOBALS['ini']) ? $GLOBALS['ini'] : array(), 'mailinglists');
}

/* Is the engine installed (setup_mailing_lists.sh ran at least once)? */
function mailing_list_installed() {
	return is_file(ML_DB) && is_executable(ML_ENGINE);
}

/* Turned on and set up: what the pages, the CLI and the API ask. */
function mailing_list_available() {
	return mailing_list_enabled() && mailing_list_installed();
}

/* Why mailing lists cannot be used now, '' = they can. */
function mailing_list_off_reason() {
	if (!mailing_list_enabled())
		return 'Mailing lists are turned off on this server: set mailinglists=1 in /usr/local/reqad/etc/server-software.ini, then run bash /usr/local/reqad/scripts/update/setup_mailing_lists.sh as root.';
	if (!mailing_list_installed())
		return 'Mailing lists are not set up on this server yet: run bash /usr/local/reqad/scripts/update/setup_mailing_lists.sh as root.';
	return '';
}

/* lists.db, null when the engine is not installed. */
function mailing_list_db() {
	static $c = null;
	if ($c !== null)
		return $c;
	if (!mailing_list_installed())
		return null;
	try {
		$c = new SQLite3(ML_DB, SQLITE3_OPEN_READWRITE);
		$c->busyTimeout(30000);
		$c->enableExceptions(false);
	} catch (Throwable $e) {
		$c = null;
	}
	return $c;
}

/* Rows of a query; $p = array(':name' => value). */
function ml_rows($sql, array $p = array()) {
	$c = mailing_list_db();
	if (!$c)
		return array();
	$st = @$c->prepare($sql);
	if (!$st)
		return array();
	foreach ($p as $k => $v)
		$st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : (is_float($v) ? SQLITE3_FLOAT : SQLITE3_TEXT));
	$res = @$st->execute();
	$out = array();
	while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
		$out[] = $r;
	return $out;
}

/* Run a change; '' or the database's error. Files sqlite makes on the way (its
   journal) must stay readable for the engine's group. */
function ml_exec($sql, array $p = array()) {
	$c = mailing_list_db();
	if (!$c)
		return 'The mailing list engine is not installed.';
	$old = umask(0007);
	$st = @$c->prepare($sql);
	$ok = false;
	if ($st) {
		foreach ($p as $k => $v)
			$st->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : (is_float($v) ? SQLITE3_FLOAT : SQLITE3_TEXT));
		$ok = (bool)@$st->execute();
	}
	umask($old);
	return $ok ? '' : 'The mailing list database said: '.$c->lastErrorMsg();
}

/* Run a helper verb as root; its output, or its error when $rc is not 0. */
function mailing_list_helper(array $args, &$rc = null, $stdin = null) {
	$cmd = 'sudo -n '.escapeshellarg(ML_HELPER);
	foreach ($args as $a)
		$cmd .= ' '.escapeshellarg((string)$a);
	$p = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($p)) {
		$rc = 1;
		return 'The mailing list helper could not be started.';
	}
	if ($stdin !== null)
		fwrite($pipes[0], (string)$stdin);
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$rc = proc_close($p);
	return $rc === 0 ? trim((string)$out) : trim((string)$err."\n".(string)$out);
}

/* Write exim's list of list addresses again; '' or the error. */
function mailing_list_sync() {
	$out = mailing_list_helper(array('sync'), $rc);
	return $rc === 0 ? '' : 'The mail server was not told about the lists: '.$out;
}

/* ---- names and addresses ------------------------------------------------- */

/* A member's / owner's address: what the engine takes (it is Mailman's rule,
   so imported addresses pass), lower-cased domain. '' when it is not one. */
function ml_addr($a) {
	$a = trim((string)$a, " \t<>");
	$at = strrpos($a, '@');
	if ($at === false)
		return '';
	$a = substr($a, 0, $at + 1).strtolower(substr($a, $at + 1));
	if (strlen($a) > 254 || !preg_match('/^[^\s@<>()",;:\\\\]{1,64}@[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $a))
		return '';
	return strtolower($a);
}

/* "Name <a@b>", "a@b (Name)" or "a@b" -> array(address, name); address ''
   when none. */
function ml_addr_parse($line) {
	$line = trim(str_replace(array("\r", "\n", "\t"), ' ', (string)$line));
	$name = '';
	if (preg_match('/^(.*)<([^<>]+)>\s*$/', $line, $m)) {
		$name = trim($m[1], " \"'");
		$addr = $m[2];
	} elseif (preg_match('/^(\S+)\s+\((.*)\)\s*$/', $line, $m)) {
		$addr = $m[1];
		$name = trim($m[2]);
	} else
		$addr = $line;
	return array(ml_addr($addr), mb_substr($name, 0, 100));
}

/* '' or why $name cannot be a list's name. */
function mailing_list_name_error($name) {
	$name = (string)$name;
	if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $name) || substr($name, -1) === '.' || strpos($name, '..') !== false)
		return 'A list name is 1-64 lower-case letters, digits, dots, dashes and underscores, starting with a letter or a digit.';
	foreach (mailing_list_suffixes() as $s)
		if (substr($s, -1) !== '+' && substr($name, -strlen($s)) === $s)
			return "A list name cannot end in $s: the list's own $s address would clash with it.";
	if (in_array($name, array('postmaster', 'abuse', 'mailer-daemon', 'root', 'hostmaster', 'webmaster'), true))
		return "$name is an address every domain keeps for itself.";
	return '';
}

/* Does list $name take the local part $local? */
function ml_takes($name, $local) {
	$local = strtolower((string)$local);
	if ($local === $name)
		return true;
	if (strpos($local, $name) !== 0)
		return false;
	$rest = substr($local, strlen($name));
	foreach (mailing_list_suffixes() as $s)
		if ($rest === $s || (substr($s, -1) === '+' && strpos($rest, $s) === 0))
			return true;
	return false;
}

/* The list ("name@domain") that takes address $email, '' = none. */
function mailing_list_claims($email) {
	if (!mailing_list_installed())
		return '';
	list($local, $domain) = email_split(strtolower((string)$email));
	if ($local === '' || !valid_domain($domain))
		return '';
	foreach (ml_rows('SELECT name FROM lists WHERE domain = :d', array(':d' => $domain)) as $r)
		if (ml_takes($r['name'], $local))
			return $r['name'].'@'.$domain;
	return '';
}

/* The address of $domain (mailbox, forwarder, autoresponder alias) that list
   $name would take, '' = none. */
function mailing_list_name_conflict($name, $domain) {
	$locals = array_map('trim', explode("\n", trim((string)shell_exec('sudo -n cat '.escapeshellarg('/etc/exim/domains/'.$domain).' 2>/dev/null'))));
	foreach (mailbox_list(true) as $m) {
		list($l, $d) = email_split($m);
		if ($d === $domain)
			$locals[] = $l;
	}
	foreach (forwarder_list($domain) as $f)
		$locals[] = email_split($f['email'])[0];
	foreach ($locals as $l) {
		$l = strtolower(trim(explode(':', $l, 2)[0]));
		if ($l !== '' && ml_takes($name, $l))
			return $l.'@'.$domain;
	}
	return '';
}

/* ---- the settings -------------------------------------------------------- */

/*
 * The settings a list has, Mailman 2's names: key => array(type, what it is,
 * extra). Types: bool; int (extra = array(min, max)); float (the same); enum
 * (extra = name => stored number); line (one line, extra = max length); text
 * (lines); addresses (one a line); address ('' allowed); url; regexes (one a
 * line). Only these are read from callers; the engine reads the same columns.
 */
function mailing_list_settings() {
	return array(
		'real_name'      => array('line', 'The list\'s name as shown: [prefix], List-Id, notices', 60),
		'description'    => array('line', 'A short description (List-Id, list pages)', 200),
		'info'           => array('text', 'A longer introduction (list pages)'),
		'owners'         => array('addresses', 'Owner addresses: notices about held messages and bounces go there'),
		'moderators'     => array('addresses', 'Moderator addresses: notices about held messages'),
		'subject_prefix' => array('line', 'Put in front of every subject, e.g. "[Sales] "', 60),
		'reply_goes_to_list' => array('enum', 'Where replies go: the poster, the list, or reply_to_address', array('poster' => 0, 'list' => 1, 'address' => 2)),
		'reply_to_address' => array('address', 'The Reply-To address when reply_goes_to_list is address'),
		'first_strip_reply_to' => array('bool', 'Remove the poster\'s own Reply-To first'),
		'msg_header'     => array('text', 'Text put at the top of every message (Mailman %(name)s placeholders)'),
		'msg_footer'     => array('text', 'Text put at the end of every message (Mailman %(name)s placeholders)'),
		'max_message_size' => array('int', 'Largest message in KB; larger ones are held (0 = no limit)', array(0, 1000000)),
		'max_num_recipients' => array('int', 'Hold a message with this many recipients or more (0 = no limit)', array(0, 10000)),
		'require_explicit_destination' => array('bool', 'Hold messages that do not name the list in To or Cc'),
		'acceptable_aliases' => array('regexes', 'Other addresses that count as the list in To/Cc (one a line, regex)'),
		'administrivia'  => array('bool', 'Hold messages that look like (un)subscribe requests'),
		'default_member_moderation' => array('bool', 'New members are moderated'),
		'member_moderation_action' => array('enum', 'What happens to a moderated member\'s post', array('hold' => 0, 'reject' => 1, 'discard' => 2)),
		'member_moderation_notice' => array('text', 'Text sent back when a moderated member\'s post is rejected'),
		'generic_nonmember_action' => array('enum', 'What happens to posts from non-members not in a sender list', array('accept' => 0, 'hold' => 1, 'reject' => 2, 'discard' => 3)),
		'nonmember_rejection_notice' => array('text', 'Text sent back when a non-member\'s post is rejected'),
		'forward_auto_discards' => array('bool', 'Send discarded non-member posts to the owners'),
		'spam_action'    => array('enum', 'Posts the mail server marked as spam', array('deliver' => 0, 'hold' => 1, 'discard' => 3)),
		'emergency'      => array('bool', 'Hold every post'),
		'max_days_to_hold' => array('int', 'Discard held messages older than this many days (0 = keep)', array(0, 3650)),
		'subscribe_policy' => array('enum', 'Subscribing by mail', array('open' => 0, 'confirm' => 1, 'approve' => 2, 'confirm-approve' => 3)),
		'unsubscribe_policy' => array('bool', 'An owner approves unsubscribing'),
		'send_welcome_msg' => array('bool', 'Send new members a welcome message'),
		'welcome_msg'    => array('text', 'Extra text in the welcome message'),
		'send_goodbye_msg' => array('bool', 'Send a message to members who leave'),
		'goodbye_msg'    => array('text', 'Text of the goodbye message'),
		'admin_immed_notify' => array('bool', 'Tell the owners at once about each held message'),
		'admin_notify_mchanges' => array('bool', 'Tell the owners when members join or leave by mail'),
		'respond_to_post_requests' => array('bool', 'Tell posters their message is held'),
		'include_rfc2369_headers' => array('bool', 'Add the List-Help / List-Unsubscribe / List-Archive headers'),
		'include_list_post_header' => array('bool', 'Add the List-Post header (off for announcement lists)'),
		'include_sender_header' => array('bool', 'Set Sender: to the list\'s bounce address'),
		'bounce_processing' => array('bool', 'Count bounces and stop mail to addresses that keep bouncing'),
		'bounce_score_threshold' => array('float', 'Bounce score that stops a member\'s mail', array(1, 100)),
		'bounce_info_stale_after' => array('int', 'Days after which a member\'s bounce score starts again', array(1, 365)),
		'bounce_you_are_disabled_warnings' => array('int', 'Warnings sent to a stopped member before it is removed (0 = remove at once)', array(0, 20)),
		'bounce_you_are_disabled_warnings_interval' => array('int', 'Days between those warnings', array(1, 365)),
		'bounce_notify_owner_on_disable' => array('bool', 'Tell the owners when a member\'s mail is stopped'),
		'bounce_notify_owner_on_removal' => array('bool', 'Tell the owners when a bouncing member is removed'),
		'bounce_unrecognized_goes_to_list_owner' => array('bool', 'Send bounces the list cannot read to the owners'),
		'archive'        => array('bool', 'Keep a copy of every post in the archive'),
		'archive_private' => array('bool', 'Only members may read the archive'),
		'advertised'     => array('bool', 'Show the list on the domain\'s list of lists'),
		'private_roster' => array('enum', 'Who may see the member list', array('anyone' => 0, 'members' => 1, 'owners' => 2)),
		'new_member_nodupes' => array('bool', 'New members get one copy when also named in To/Cc'),
		'web_url'        => array('url', 'Base of the list\'s pages ("" = https://<domain>/mailman/)'),
	);
}

/* $value checked and made into what the column stores: array(value, error). */
function mailing_list_setting_value($key, $value) {
	$spec = mailing_list_settings();
	if (!isset($spec[$key]))
		return array(null, "There is no list setting '$key'.");
	list($type, , $extra) = $spec[$key] + array(2 => null);
	$v = is_string($value) ? $value : (is_bool($value) ? ($value ? '1' : '0') : (string)$value);
	switch ($type) {
	case 'bool':
		$b = strtolower(trim($v));
		if (in_array($b, array('1', 'on', 'yes', 'true'), true)) return array(1, '');
		if (in_array($b, array('0', 'off', 'no', 'false', ''), true)) return array(0, '');
		return array(null, "$key is on or off.");
	case 'int':
	case 'float':
		$t = trim($v);
		if (!is_numeric($t) || ($type === 'int' && !ctype_digit($t)))
			return array(null, "$key is a number from {$extra[0]} to {$extra[1]}.");
		$n = $type === 'int' ? (int)$t : (float)$t;
		if ($n < $extra[0] || $n > $extra[1])
			return array(null, "$key is a number from {$extra[0]} to {$extra[1]}.");
		return array($n, '');
	case 'enum':
		$t = strtolower(trim($v));
		if (isset($extra[$t])) return array($extra[$t], '');
		if (ctype_digit($t) && in_array((int)$t, $extra, true)) return array((int)$t, '');
		return array(null, "$key is one of: ".implode(', ', array_keys($extra)).'.');
	case 'line':
		$t = trim($v);
		if (preg_match('/[\x00-\x1f\x7f]/', rtrim($t)) || mb_strlen($t) > $extra)
			return array(null, "$key is one line of at most $extra characters.");
		/* a subject prefix keeps its space after the bracket */
		return array($key === 'subject_prefix' ? ltrim($v, "\r\n") : $t, '');
	case 'text':
		$t = str_replace("\r\n", "\n", $v);
		if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $t) || strlen($t) > 20000)
			return array(null, "$key is text of at most 20000 characters.");
		return array($t, '');
	case 'address':
		$t = trim($v);
		if ($t === '') return array('', '');
		$a = ml_addr($t);
		return $a !== '' ? array($a, '') : array(null, "$t is not an email address.");
	case 'addresses':
		$out = array();
		foreach (preg_split('/[\s,;]+/', $v, -1, PREG_SPLIT_NO_EMPTY) as $t) {
			$a = ml_addr($t);
			if ($a === '')
				return array(null, "$t is not an email address.");
			$out[$a] = $a;
		}
		if ($key === 'owners' && !$out)
			return array(null, 'A list needs at least one owner address.');
		return array(implode("\n", $out), '');
	case 'regexes':
		$out = array();
		foreach (preg_split('/\r?\n/', $v, -1, PREG_SPLIT_NO_EMPTY) as $t) {
			$t = trim($t);
			if ($t === '') continue;
			if (($e = ml_regex_error($t)) !== '')
				return array(null, $e);
			$out[] = $t;
		}
		return array(implode("\n", $out), '');
	case 'url':
		$t = trim($v);
		if ($t === '') return array('', '');
		if (!preg_match('#^https?://[a-z0-9.-]+(:[0-9]+)?(/[A-Za-z0-9._~/-]*)?$#D', $t))
			return array(null, "$key is an address like https://example.com/mailman/.");
		return array(rtrim($t, '/').'/', '');
	}
	return array(null, "$key cannot be set.");
}

/* '' when $re is a pattern the engine can use (Python's re, the common part). */
function ml_regex_error($re) {
	if (strlen($re) > 500 || preg_match('/[\x00-\x1f]/', $re))
		return 'A pattern is one line of at most 500 characters.';
	if (@preg_match("\x01".$re."\x01i", '') === false)
		return "$re is not a valid regular expression.";
	return '';
}

/* A stored value as callers see it: enums by name, lists as arrays. */
function mailing_list_setting_out($key, $v) {
	$spec = mailing_list_settings();
	if (!isset($spec[$key]))
		return $v;
	switch ($spec[$key][0]) {
	case 'bool':      return (bool)$v;
	case 'int':       return (int)$v;
	case 'float':     return (float)$v;
	case 'enum':      $k = array_search((int)$v, $spec[$key][2], true); return $k === false ? (int)$v : $k;
	case 'addresses':
	case 'regexes':   return array_values(array_filter(explode("\n", (string)$v), 'strlen'));
	}
	return (string)$v;
}

/* ---- lists --------------------------------------------------------------- */

/* A list by "name@domain" or its id "name_domain"; the row or null. */
function mailing_list_get($ref) {
	$ref = strtolower(trim((string)$ref));
	if ($ref === '')
		return null;
	if (strpos($ref, '@') !== false) {
		list($n, $d) = email_split($ref);
		$rows = ml_rows('SELECT * FROM lists WHERE name = :n AND domain = :d', array(':n' => $n, ':d' => $d));
	} else
		$rows = ml_rows('SELECT * FROM lists WHERE id = :i', array(':i' => $ref));
	return $rows ? $rows[0] : null;
}

/* The lists, with member / held counts; $account / $domain narrow them. */
function mailing_list_list($account = '', $domain = '') {
	$rows = ml_rows("SELECT l.id, l.name, l.domain, l.account, l.real_name, l.description, l.owners, l.created, l.last_post, l.emergency,
		(SELECT COUNT(*) FROM members m WHERE m.list_id = l.id) AS members,
		(SELECT COUNT(*) FROM members m WHERE m.list_id = l.id AND m.delivery = 0) AS members_off,
		(SELECT COUNT(*) FROM held h WHERE h.list_id = l.id) AS held
		FROM lists l ORDER BY l.domain, l.name");
	$out = array();
	foreach ($rows as $r) {
		if ($domain !== '' && $r['domain'] !== strtolower($domain))
			continue;
		/* the domain's owner now, as scope_check() asks it */
		$owner = function_exists('scope_domain_owner') ? scope_domain_owner($r['domain']) : $r['account'];
		$r['account'] = $owner !== '' ? $owner : $r['account'];
		if ($account !== '' && $r['account'] !== $account)
			continue;
		$out[] = mailing_list_public($r);
	}
	return $out;
}

/* What callers get for a list row. */
function mailing_list_public(array $r, $all = false) {
	$out = array('id' => $r['id'], 'address' => $r['name'].'@'.$r['domain'], 'name' => $r['name'], 'domain' => $r['domain'],
	             'account' => $r['account'], 'real_name' => $r['real_name'], 'description' => $r['description'],
	             'owners' => mailing_list_setting_out('owners', $r['owners']));
	foreach (array('members', 'members_off', 'held') as $k)
		if (isset($r[$k]))
			$out[$k] = (int)$r[$k];
	$out['created'] = (int)($r['created'] ?? 0);
	$out['last_post'] = (int)($r['last_post'] ?? 0);
	if ($all)
		foreach (mailing_list_settings() as $k => $s)
			$out['settings'][$k] = mailing_list_setting_out($k, $r[$k] ?? '');
	return $out;
}

/*
 * Make a list.
 * $o keys: address ("name@domain") or name + domain; owners (addresses, array
 *   or text; required); any key of mailing_list_settings(); members (array of
 *   "Name <address>" lines, optional, added without welcome messages).
 * The domain must get its mail on this server (an account's mail domain).
 */
function mailing_list_create(array $o) {
	if (($why = mailing_list_off_reason()) !== '')
		return result_error($why);
	if (!empty($o['address']))
		list($name, $domain) = email_split(strtolower((string)$o['address']));
	else {
		$name = strtolower(trim((string)($o['name'] ?? '')));
		$domain = strtolower(trim((string)($o['domain'] ?? '')));
	}
	if (($e = mailing_list_name_error($name)) !== '')
		return result_error($e);
	if (!valid_domain($domain))
		return result_error("$domain is not a domain name.");
	$account = email_domain_owner($domain);
	if ($account === '' || !email_domain_exists($domain))
		return result_error("Mail is not turned on for $domain on this server.");
	if (mailing_list_get($name.'@'.$domain))
		return result_error("$name@$domain is already a mailing list.");
	if (($l = mailing_list_claims($name.'@'.$domain)) !== '')
		return result_error("$name@$domain is an address of the mailing list $l.");
	if (($a = mailing_list_name_conflict($name, $domain)) !== '')
		return result_error($a === $name.'@'.$domain ? "$a is already a mailbox or a forwarder."
			: "The list would take $a, which is already a mailbox or a forwarder.");
	if (($e = limit_allows($account, 'mailing_list', array('list' => $name.'@'.$domain))) !== '')
		return result_error($e);

	$real = ucfirst($name);
	$vals = array(
		'real_name' => $real,
		'subject_prefix' => '['.$real.'] ',
		'msg_footer' => "_______________________________________________\n%(real_name)s mailing list\n%(real_name)s@%(host_name)s\n%(web_page_url)slistinfo/%(_internal_name)s",
	);
	if (isset($o['owner']) && !isset($o['owners']))
		$o['owners'] = $o['owner'];
	if (!isset($o['owners']))
		return result_error('Give at least one owner address.');
	foreach (mailing_list_settings() as $k => $s) {
		if (!array_key_exists($k, $o) || $o[$k] === null)
			continue;
		list($v, $e) = mailing_list_setting_value($k, is_array($o[$k]) ? implode("\n", $o[$k]) : $o[$k]);
		if ($e !== '')
			return result_error($e);
		$vals[$k] = $v;
	}
	if (isset($o['real_name']) && !isset($o['subject_prefix']))
		$vals['subject_prefix'] = '['.$vals['real_name'].'] ';

	$id = $name.'_'.$domain;
	$cols = array('id' => $id, 'name' => $name, 'domain' => $domain, 'account' => $account, 'created' => time(), 'updated' => time()) + $vals;
	$p = array();
	foreach ($cols as $k => $v)
		$p[':'.$k] = $v;
	route_log("create mailing list $name@$domain");
	if (($e = ml_exec('INSERT INTO lists ('.implode(', ', array_keys($cols)).') VALUES ('.implode(', ', array_keys($p)).')', $p)) !== '')
		return result_error($e);
	if (($e = mailing_list_sync()) !== '') {
		ml_exec('DELETE FROM lists WHERE id = :i', array(':i' => $id));
		return result_error($e);
	}
	$warn = array();
	$added = 0;
	if (!empty($o['members'])) {
		$r = mailing_list_members_add($id, (array)$o['members'], false);
		$added = $r['ok'] ? count($r['data']['added']) : 0;
		$warn = $r['ok'] ? $r['warnings'] : array($r['error']);
	}
	plugin_hook('mailing_list.created', array('account' => $account, 'list' => $name.'@'.$domain, 'id' => $id));
	return result_ok("Mailing list $name@$domain made".($added ? " with $added members" : '').'.',
		array('id' => $id, 'address' => $name.'@'.$domain, 'account' => $account), $warn);
}

/* Change settings: $changes = key => value (keys of mailing_list_settings()). */
function mailing_list_edit($ref, array $changes) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	if (!$changes)
		return result_error('Nothing to change.');
	$set = array();
	$p = array(':id' => $L['id'], ':now' => time());
	foreach ($changes as $k => $v) {
		list($val, $e) = mailing_list_setting_value($k, is_array($v) ? implode("\n", $v) : $v);
		if ($e !== '')
			return result_error($e);
		$set[] = "$k = :$k";
		$p[':'.$k] = $val;
	}
	$addr = $L['name'].'@'.$L['domain'];
	route_log("mailing list $addr: change ".implode(', ', array_keys($changes)));
	if (($e = ml_exec('UPDATE lists SET '.implode(', ', $set).', updated = :now WHERE id = :id', $p)) !== '')
		return result_error($e);
	plugin_hook('mailing_list.changed', array('account' => $L['account'], 'list' => $addr, 'id' => $L['id'], 'changed' => array_keys($changes)));
	return result_ok("$addr changed: ".implode(', ', array_keys($changes)).'.', array('id' => $L['id'], 'changed' => array_keys($changes)));
}

/* Delete a list with its members, held messages and archive. */
function mailing_list_delete($ref) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	$addr = $L['name'].'@'.$L['domain'];
	route_log("delete mailing list $addr");
	$out = mailing_list_helper(array('engine', 'drop', $L['id']), $rc);
	if ($rc !== 0)
		return result_error("$addr was not deleted: $out");
	$warn = array();
	if (($e = mailing_list_sync()) !== '')
		$warn[] = $e;
	plugin_hook('mailing_list.deleted', array('account' => $L['account'], 'list' => $addr, 'id' => $L['id']));
	return result_ok("Mailing list $addr deleted, with its members, held messages and archive.", array('id' => $L['id']), $warn);
}

/* Delete the lists of a domain whose mail goes away ($domain), or of an
   account being deleted (its domains' lists and those it made). Warnings. */
function mailing_list_forget($account, $domain = '') {
	if (!mailing_list_installed())
		return array();
	$ids = array();
	foreach (ml_rows('SELECT id, domain, account FROM lists') as $r)
		if ($domain !== '' ? $r['domain'] === strtolower($domain)
		                   : ($r['account'] === $account || scope_domain_owner($r['domain']) === $account))
			$ids[] = $r['id'];
	$warn = array();
	foreach ($ids as $id) {
		$r = mailing_list_delete($id);
		if (!$r['ok'])
			$warn[] = $r['error'];
	}
	return $warn;
}

/* ---- members ------------------------------------------------------------- */

/* Members of a list; $q = part of the address or name; $state = '' | 'on' |
   'off' (mail stopped: by bounces, by them or by an owner) | 'moderated'. */
function mailing_list_members($ref, $q = '', $state = '') {
	$L = mailing_list_get($ref);
	if (!$L)
		return array();
	$w = 'list_id = :l';
	$p = array(':l' => $L['id']);
	if ($q !== '') {
		$w .= " AND (address LIKE :q ESCAPE '\\' OR name LIKE :q ESCAPE '\\')";
		$p[':q'] = '%'.addcslashes(strtolower($q), '%_\\').'%';
	}
	if ($state === 'on')        $w .= ' AND delivery = 1';
	if ($state === 'off')       $w .= ' AND delivery = 0';
	if ($state === 'moderated') $w .= ' AND moderate = 1';
	$out = array();
	foreach (ml_rows("SELECT * FROM members WHERE $w ORDER BY address", $p) as $m)
		$out[] = array('address' => $m['address'], 'name' => $m['name'], 'mail' => (bool)$m['delivery'],
		               'stopped_by' => $m['delivery'] ? '' : ($m['disabled_reason'] !== '' ? $m['disabled_reason'] : 'admin'),
		               'stopped_at' => (int)$m['disabled_at'], 'moderated' => (bool)$m['moderate'],
		               'ack' => (bool)$m['ack'], 'not_metoo' => (bool)$m['not_metoo'], 'nodupes' => (bool)$m['nodupes'],
		               'conceal' => (bool)$m['conceal'], 'bounce_score' => (float)$m['bounce_score'],
		               'bounce_date' => $m['bounce_date'], 'created' => (int)$m['created']);
	return $out;
}

/* Add members: $lines = "Name <address>" / "address" each; $welcome null =
   as the list says (send_welcome_msg). Addresses already there are left as
   they are. */
function mailing_list_members_add($ref, array $lines, $welcome = null) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	$addr = $L['name'].'@'.$L['domain'];
	$new = $bad = $have = array();
	foreach ($lines as $line) {
		if (trim((string)$line) === '')
			continue;
		list($a, $n) = ml_addr_parse($line);
		if ($a === '') { $bad[] = trim((string)$line); continue; }
		if (mailing_list_claims($a) !== '') { $bad[] = $a; continue; }   // a list's own addresses loop
		$new[$a] = $n;
	}
	if (!$new && !$bad)
		return result_error('Give at least one address.');
	$c = mailing_list_db();
	$old = umask(0007);
	$c->exec('BEGIN IMMEDIATE');
	$added = array();
	$st = $c->prepare('INSERT OR IGNORE INTO members (list_id, address, name, nodupes, moderate, created) VALUES (:l, :a, :n, :d, :m, :t)');
	foreach ($new as $a => $n) {
		$st->reset();
		foreach (array(':l' => $L['id'], ':a' => $a, ':n' => $n) as $k => $v)
			$st->bindValue($k, $v, SQLITE3_TEXT);
		$st->bindValue(':d', (int)$L['new_member_nodupes'], SQLITE3_INTEGER);
		$st->bindValue(':m', (int)$L['default_member_moderation'], SQLITE3_INTEGER);
		$st->bindValue(':t', time(), SQLITE3_INTEGER);
		if (@$st->execute() && $c->changes() > 0)
			$added[] = $a;
		else
			$have[] = $a;
	}
	$ok = @$c->exec('COMMIT');
	umask($old);
	if (!$ok) {
		@$c->exec('ROLLBACK');
		return result_error('The members were not saved: '.$c->lastErrorMsg());
	}
	if ($added)
		route_log("mailing list $addr: ".count($added).' member(s) added');
	$warn = array();
	if ($bad)
		$warn[] = 'Not added (not an email address, or a list\'s own address): '.implode(', ', array_slice($bad, 0, 20)).(count($bad) > 20 ? ' and '.(count($bad) - 20).' more' : '');
	$send = $welcome === null ? (bool)$L['send_welcome_msg'] : (bool)$welcome;
	if ($added && $send) {
		$out = mailing_list_helper(array('engine', 'welcome', $L['id'], '-'), $rc, implode("\n", $added)."\n");
		if ($rc !== 0)
			$warn[] = 'The welcome messages were not sent: '.$out;
	}
	if ($added)
		plugin_hook('mailing_list.members', array('account' => $L['account'], 'list' => $addr, 'added' => $added, 'removed' => array()));
	return result_ok(count($added).' member(s) added to '.$addr.($have ? ', '.count($have).' already there' : '').
		($added && $send ? ', welcome messages sent' : '').'.',
		array('added' => $added, 'already' => $have, 'refused' => $bad), $warn);
}

/* Remove members; $goodbye null = as the list says (send_goodbye_msg). */
function mailing_list_members_remove($ref, array $addresses, $goodbye = null) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	$addr = $L['name'].'@'.$L['domain'];
	$gone = $missing = array();
	foreach ($addresses as $a) {
		$a = strtolower(trim((string)$a, " \t<>"));
		if ($a === '')
			continue;
		if (ml_exec('DELETE FROM members WHERE list_id = :l AND address = :a', array(':l' => $L['id'], ':a' => $a)) === ''
		    && mailing_list_db()->changes() > 0)
			$gone[] = $a;
		else
			$missing[] = $a;
	}
	if (!$gone)
		return result_error($missing ? 'Not a member of '.$addr.': '.implode(', ', array_slice($missing, 0, 20)) : 'Give at least one address.');
	route_log("mailing list $addr: ".count($gone).' member(s) removed');
	$warn = $missing ? array('Not members: '.implode(', ', array_slice($missing, 0, 20))) : array();
	$send = $goodbye === null ? (bool)$L['send_goodbye_msg'] : (bool)$goodbye;
	if ($send) {
		$out = mailing_list_helper(array('engine', 'goodbye', $L['id'], '-'), $rc, implode("\n", $gone)."\n");
		if ($rc !== 0)
			$warn[] = 'The goodbye messages were not sent: '.$out;
	}
	plugin_hook('mailing_list.members', array('account' => $L['account'], 'list' => $addr, 'added' => array(), 'removed' => $gone));
	return result_ok(count($gone).' member(s) removed from '.$addr.'.', array('removed' => $gone, 'missing' => $missing), $warn);
}

/*
 * Change one member: $o keys mail (on/off: off = stopped by an owner, on =
 * starts again with its bounce score cleared), moderated, name, ack,
 * not_metoo, nodupes, conceal.
 */
function mailing_list_member_set($ref, $address, array $o) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	$a = strtolower(trim((string)$address, " \t<>"));
	$m = ml_rows('SELECT * FROM members WHERE list_id = :l AND address = :a', array(':l' => $L['id'], ':a' => $a));
	if (!$m)
		return result_error("$a is not a member of {$L['name']}@{$L['domain']}.");
	$set = array();
	$p = array(':l' => $L['id'], ':a' => $a);
	$flags = array('moderated' => 'moderate', 'ack' => 'ack', 'not_metoo' => 'not_metoo', 'nodupes' => 'nodupes', 'conceal' => 'conceal');
	foreach ($o as $k => $v) {
		if ($v === null)
			continue;
		if (isset($flags[$k])) {
			list($b, $e) = mailing_list_setting_value('archive', $v);   // any bool setting checks on/off
			if ($e !== '')
				return result_error("$k is on or off.");
			$set[] = $flags[$k].' = :'.$k;
			$p[':'.$k] = $b;
		} elseif ($k === 'mail') {
			list($b, $e) = mailing_list_setting_value('archive', $v);
			if ($e !== '')
				return result_error('mail is on or off.');
			if ($b)
				$set[] = "delivery = 1, disabled_reason = '', disabled_at = 0, bounce_score = 0, bounce_date = '', bounce_warnings = 0, bounce_warned_at = 0";
			elseif ($m[0]['delivery'])
				$set[] = "delivery = 0, disabled_reason = 'admin', disabled_at = ".time();
		} elseif ($k === 'name') {
			$set[] = 'name = :name';
			$p[':name'] = mb_substr(trim(str_replace(array("\r", "\n"), ' ', (string)$v)), 0, 100);
		} else
			return result_error("A member has no setting '$k'.");
	}
	if (!$set)
		return result_error('Nothing to change.');
	if (($e = ml_exec('UPDATE members SET '.implode(', ', $set).' WHERE list_id = :l AND address = :a', $p)) !== '')
		return result_error($e);
	route_log("mailing list {$L['name']}@{$L['domain']}: member $a changed: ".implode(', ', array_keys(array_filter($o, function ($v) { return $v !== null; }))));
	return result_ok("$a changed.", array('address' => $a));
}

/* The same change for several members ($o: mail / moderated, on|off):
   result with data.changed, the members that failed as warnings. */
function mailing_list_members_set($ref, array $addresses, array $o) {
	$n = 0;
	$err = array();
	foreach ($addresses as $a) {
		$r = mailing_list_member_set($ref, (string)$a, $o);
		if ($r['ok'])
			$n++;
		else
			$err[] = $r['error'];
	}
	if (!$n)
		return result_error($err ? $err[0] : 'Choose at least one member.');
	return result_ok($n === 1 ? '1 member changed.' : "$n members changed.", array('changed' => $n), array_slice($err, 0, 5));
}

/* The members as text, one "Name <address>" or address a line (what Add
   members takes back). */
function mailing_list_members_text($ref) {
	$out = array();
	foreach (mailing_list_members($ref) as $m)
		$out[] = $m['name'] !== '' ? str_replace(array('<', '>', '"'), '', $m['name']).' <'.$m['address'].'>' : $m['address'];
	return $out ? implode("\n", $out)."\n" : '';
}

/* ---- sender rules ---------------------------------------------------------- */

/* Mailman's sender lists: accept_these_nonmembers, hold_these_nonmembers,
   reject_these_nonmembers, discard_these_nonmembers, ban_list. */
function mailing_list_sender_kinds() {
	return array('accept' => 'Post without moderation (non-members)', 'hold' => 'Held for an owner (non-members)',
	             'reject' => 'Sent back (non-members)', 'discard' => 'Dropped (non-members)',
	             'ban' => 'May not subscribe');
}

/* kind => patterns. */
function mailing_list_senders($ref) {
	$L = mailing_list_get($ref);
	$out = array_fill_keys(array_keys(mailing_list_sender_kinds()), array());
	if (!$L)
		return $out;
	foreach (ml_rows('SELECT kind, pattern FROM sender_rules WHERE list_id = :l ORDER BY kind, pattern', array(':l' => $L['id'])) as $r)
		$out[$r['kind']][] = $r['pattern'];
	return $out;
}

/* '' or why $p cannot be a sender pattern: an address, or a regex in ^...$ form. */
function mailing_list_sender_error($p) {
	if ($p !== '' && $p[0] === '^')
		return ml_regex_error($p);
	return ml_addr($p) !== '' ? '' : "$p is neither an email address nor a pattern starting with ^.";
}

function mailing_list_sender_add($ref, $kind, array $patterns) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	if (!isset(mailing_list_sender_kinds()[$kind]))
		return result_error('The kind is one of: '.implode(', ', array_keys(mailing_list_sender_kinds())).'.');
	$done = $moved = array();
	foreach ($patterns as $p) {
		$p = trim((string)$p);
		if ($p === '')
			continue;
		if (($e = mailing_list_sender_error($p)) !== '')
			return result_error($e);
		if ($p[0] !== '^')
			$p = ml_addr($p);
		/* one sender in one of accept / hold / reject / discard at a time
		   (Mailman would ask accept first, so a second entry did nothing) */
		if (($e = ml_exec('DELETE FROM sender_rules WHERE list_id = :l AND pattern = :p AND kind <> :k AND kind <> \'ban\' AND :k <> \'ban\'',
		                  array(':l' => $L['id'], ':p' => $p, ':k' => $kind))) !== '')
			return result_error($e);
		if (mailing_list_db()->changes() > 0)
			$moved[] = $p;
		if (($e = ml_exec('INSERT OR IGNORE INTO sender_rules (list_id, kind, pattern) VALUES (:l, :k, :p)',
		                     array(':l' => $L['id'], ':k' => $kind, ':p' => $p))) !== '')
			return result_error($e);
		$done[] = $p;
	}
	if (!$done)
		return result_error('Give at least one address or pattern.');
	route_log("mailing list {$L['name']}@{$L['domain']}: $kind ".implode(', ', $done));
	return result_ok(count($done)." sender(s) now in the $kind list of {$L['name']}@{$L['domain']}"
		.($moved ? ' (moved from another list: '.implode(', ', $moved).')' : '').'.', array('kind' => $kind, 'patterns' => $done, 'moved' => $moved));
}

function mailing_list_sender_remove($ref, $kind, array $patterns) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	if (!isset(mailing_list_sender_kinds()[$kind]))
		return result_error('The kind is one of: '.implode(', ', array_keys(mailing_list_sender_kinds())).'.');
	$gone = array();
	foreach ($patterns as $p) {
		$p = trim((string)$p);
		if ($p !== '' && $p[0] !== '^')
			$p = strtolower($p);
		if ($p !== '' && ml_exec('DELETE FROM sender_rules WHERE list_id = :l AND kind = :k AND pattern = :p', array(':l' => $L['id'], ':k' => $kind, ':p' => $p)) === ''
		    && mailing_list_db()->changes() > 0)
			$gone[] = $p;
	}
	if (!$gone)
		return result_error("None of those is in the $kind list.");
	route_log("mailing list {$L['name']}@{$L['domain']}: removed from $kind ".implode(', ', $gone));
	return result_ok(count($gone)." sender(s) taken out of the $kind list.", array('kind' => $kind, 'patterns' => $gone));
}

/* ---- held messages --------------------------------------------------------- */

/* Held posts and (un)subscription requests; $ref '' = every list's (then
   $account narrows them). */
function mailing_list_held($ref = '', $account = '') {
	if ($ref !== '') {
		$L = mailing_list_get($ref);
		if (!$L)
			return array();
		$rows = ml_rows('SELECT h.*, l.name AS lname, l.domain FROM held h JOIN lists l ON l.id = h.list_id WHERE h.list_id = :l ORDER BY h.id', array(':l' => $L['id']));
	} else
		$rows = ml_rows('SELECT h.*, l.name AS lname, l.domain FROM held h JOIN lists l ON l.id = h.list_id ORDER BY l.domain, l.name, h.id');
	$out = array();
	foreach ($rows as $h) {
		if ($account !== '' && scope_domain_owner($h['domain']) !== $account)
			continue;
		$out[] = array('id' => (int)$h['id'], 'list' => $h['lname'].'@'.$h['domain'], 'kind' => $h['kind'],
		               'from' => $h['address'], 'name' => $h['name'], 'subject' => $h['subject'], 'reason' => $h['reason'],
		               'spam' => (bool)$h['spam'], 'size' => (int)$h['size'], 'received' => (int)$h['received']);
	}
	return $out;
}

/* One held item of a list, null when the list has no such item. */
function mailing_list_held_get($ref, $hid) {
	foreach (mailing_list_held($ref) as $h)
		if ($h['id'] === (int)$hid)
			return $h;
	return null;
}

/*
 * A held post to look at: its headers and the text of its first text part
 * (at most 20 KB read from 256 KB of the file). Mail from outside: whoever
 * shows it must escape it.
 */
function mailing_list_held_message($ref, $hid) {
	$L = mailing_list_get($ref);
	$h = $L ? mailing_list_held_get($ref, $hid) : null;
	if (!$h)
		return result_error('There is no such held message.');
	if ($h['kind'] !== 'post')
		return result_ok('', array('held' => $h, 'headers' => array(), 'text' => ''));
	$f = ML_BASE.'/lists/'.$L['id'].'/held/'.(int)$hid.'.eml';
	$raw = is_file($f) && !is_link($f) ? (string)@file_get_contents($f, false, null, 0, 262144) : '';
	if ($raw === '')
		return result_error('The held message\'s file is missing.');
	list($head, $body) = ml_mime_split($raw);
	$hdr = array();
	foreach (array('From', 'To', 'Cc', 'Subject', 'Date', 'Reply-To', 'X-Spam-Status') as $k)
		if (($v = ml_mime_header($head, $k)) !== '')
			$hdr[$k] = $v;
	return result_ok('', array('held' => $h, 'headers' => $hdr, 'text' => mb_substr(ml_mime_text($head, $body), 0, 20000)));
}

function ml_mime_split($raw) {
	$raw = str_replace("\r\n", "\n", $raw);
	$p = strpos($raw, "\n\n");
	return $p === false ? array($raw, '') : array(substr($raw, 0, $p), substr($raw, $p + 2));
}

/* A header, unfolded and decoded to UTF-8. */
function ml_mime_header($head, $name) {
	if (!preg_match('/^'.preg_quote($name, '/').':[ \t]*(.*(?:\n[ \t].*)*)/mi', $head, $m))
		return '';
	$v = preg_replace('/\n[ \t]+/', ' ', $m[1]);
	$d = function_exists('iconv_mime_decode') ? @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
	return trim($d !== false ? $d : $v);
}

/* The first text/plain part (else text/html stripped), decoded. */
function ml_mime_text($head, $body, $depth = 0) {
	$ct = strtolower(ml_mime_header($head, 'Content-Type'));
	if ($ct === '')
		$ct = 'text/plain';
	if ($depth < 5 && strpos($ct, 'multipart/') === 0 && preg_match('/boundary="?([^";]+)"?/i', ml_mime_header($head, 'Content-Type'), $bm)) {
		$parts = explode('--'.$bm[1], $body);
		$html = '';
		foreach (array_slice($parts, 1) as $part) {
			if (strpos($part, '--') === 0)
				break;
			list($ph, $pb) = ml_mime_split(ltrim($part, "\n"));
			$pct = strtolower(ml_mime_header($ph, 'Content-Type'));
			if ($pct === '' || strpos($pct, 'text/plain') === 0 || strpos($pct, 'multipart/') === 0) {
				$t = ml_mime_text($ph, $pb, $depth + 1);
				if (trim($t) !== '')
					return $t;
			} elseif ($html === '' && strpos($pct, 'text/html') === 0)
				$html = ml_mime_text($ph, $pb, $depth + 1);
		}
		return $html;
	}
	if (strpos($ct, 'text/') !== 0)
		return '';
	$enc = strtolower(ml_mime_header($head, 'Content-Transfer-Encoding'));
	if ($enc === 'base64')
		$body = (string)base64_decode(preg_replace('/\s+/', '', $body));
	elseif ($enc === 'quoted-printable')
		$body = quoted_printable_decode($body);
	$cs = preg_match('/charset="?([A-Za-z0-9_.:-]+)/i', $ct, $cm) ? $cm[1] : 'utf-8';
	if (strcasecmp($cs, 'utf-8') !== 0 && strcasecmp($cs, 'us-ascii') !== 0) {
		$c = @mb_convert_encoding($body, 'UTF-8', $cs);
		if ($c !== false)
			$body = $c;
	}
	if (strpos($ct, 'text/html') === 0)
		$body = html_entity_decode(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#is', '', $body)), ENT_QUOTES, 'UTF-8');
	return mb_scrub($body, 'UTF-8');
}

/* approve | discard | reject a held item; $reason for reject, $notify for
   discard (tell the poster). */
function mailing_list_held_action($ref, $hid, $action, $reason = '', $notify = false) {
	$L = mailing_list_get($ref);
	$h = $L ? mailing_list_held_get($ref, $hid) : null;
	if (!$h)
		return result_error('There is no such held message.');
	if (!in_array($action, array('approve', 'discard', 'reject'), true))
		return result_error('approve, discard or reject.');
	$args = array('engine', 'held-'.$action, (string)(int)$hid);
	if ($action === 'reject' && trim($reason) !== '')
		$args[] = mb_substr(trim(str_replace(array("\r", "\n"), ' ', $reason)), 0, 500);
	if ($action === 'discard' && $notify)
		$args[] = '--notify';
	$out = mailing_list_helper($args, $rc);
	if ($rc !== 0 || strpos($out, 'ok') !== 0)
		return result_error("Held #$hid: ".($out !== '' ? $out : 'the engine failed.'));
	$what = $h['kind'] === 'post' ? 'message' : $h['kind'].' request';
	$done = array('approve' => 'approved', 'discard' => 'discarded', 'reject' => 'rejected')[$action];
	route_log("mailing list {$h['list']}: held #$hid $done");
	return result_ok("Held $what #$hid from {$h['from']} $done.", array('id' => (int)$hid, 'action' => $action));
}

/*
 * approve | discard | reject several held items of one list ($hids). With
 * $sender (accept | hold | reject | discard | ban) each held post's sender is
 * first put in that sender list, as Mailman's "add the sender to..." boxes
 * did. Result: data.done, data.added (senders put in the list); the items
 * that failed come back as warnings.
 */
function mailing_list_held_many($ref, array $hids, $action, $reason = '', $notify = false, $sender = '') {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	if (!in_array($action, array('approve', 'discard', 'reject'), true))
		return result_error('approve, discard or reject.');
	if ($sender !== '' && !isset(mailing_list_sender_kinds()[$sender]))
		return result_error('The sender list is one of: '.implode(', ', array_keys(mailing_list_sender_kinds())).'.');
	$done = 0;
	$err = $warn = $added = array();
	foreach (array_unique(array_map('intval', $hids)) as $hid) {
		$h = mailing_list_held_get($L['id'], $hid);
		if (!$h) {
			$err[] = "Held #$hid is no longer there.";
			continue;
		}
		if ($sender !== '' && $h['kind'] === 'post' && $h['from'] !== '' && !in_array($h['from'], $added, true)) {
			$s = mailing_list_sender_add($L['id'], $sender, array($h['from']));
			if ($s['ok'])
				$added[] = $h['from'];
			else
				$warn[] = $s['error'];
		}
		$r = mailing_list_held_action($L['id'], $hid, $action, (string)$reason, (bool)$notify);
		if ($r['ok'])
			$done++;
		else
			$err[] = $r['error'];
	}
	if (!$done && !$added)
		return result_error($err ? implode(' ', array_slice($err, 0, 3)) : 'Choose at least one held message.');
	$what = array('approve' => 'approved', 'discard' => 'discarded', 'reject' => 'rejected')[$action];
	$msg = ($done === 1 ? '1 held item ' : "$done held items ").$what.'.';
	if ($added)
		$msg .= ' Now in the '.$sender.' list: '.implode(', ', $added).'.';
	return result_ok($msg, array('done' => $done, 'added' => $added), array_merge($warn, array_slice($err, 0, 5)));
}

/* ---- archive (L7) -----------------------------------------------------------
 * The engine keeps every post in lists/<id>/archive/YYYY-MM.mbox and indexes
 * it in lists.db (archive_msgs); the list pages show it Mailman-style at
 * /pipermail/<id>/ (public archive) or /mailman/private/<id>/ (members, who
 * get a sign-in link by mail). Owners open it from a panel with a link made
 * here: 1 hour, then that browser may read it - and remove messages - for 8.
 */

/* Base address of a list's pages (Mailman's web_page_url), ends in "/". */
function mailing_list_web_url(array $L) {
	return ($L['web_url'] !== '' ? rtrim($L['web_url'], '/') : 'https://'.$L['domain'].'/mailman').'/';
}

/* The archive's own address (what List-Archive names). */
function mailing_list_archive_url(array $L) {
	return !empty($L['archive_private']) ? mailing_list_web_url($L).'private/'.$L['id'].'/'
		: 'https://'.$L['domain'].'/pipermail/'.$L['id'].'/';
}

/* The key a list's links are signed with (binary), '' when the engine's
   secret cannot be read: the one it brought from another server (state
   'key:<id>', set by an import) or one made from the server's secret and the
   list's id - the engine's list_key(). */
function mailing_list_key($id) {
	$r = ml_rows('SELECT v FROM state WHERE k = :k', array(':k' => 'key:'.$id));
	if ($r && preg_match('/^[0-9a-f]{64}$/D', (string)$r[0]['v']))
		return hex2bin($r[0]['v']);
	$secret = @file_get_contents(ML_BASE.'/secret');
	if ($secret === false || trim($secret) === '')
		return '';
	return hash_hmac('sha256', "list\0".$id, trim($secret), true);
}

/* A link that opens the archive for the list's owners (valid 1 hour); '' when
   the engine's key cannot be read. The engine checks it (arch_token()). */
function mailing_list_archive_link($ref) {
	$L = is_array($ref) ? $ref : mailing_list_get($ref);
	if (!$L)
		return '';
	$key = mailing_list_key($L['id']);
	if ($key === '')
		return '';
	$exp = time() + 3600;
	$tok = substr(hash_hmac('sha256', "archive-admin\0".$L['id']."\0*\0".$exp, $key), 0, 32);
	return mailing_list_web_url($L).'private/'.$L['id'].'/admin/'.$exp.'.'.$tok;
}

/* What the archive holds: messages, months (newest first: month, count),
   first / last post, url, private, keeping (the archive setting), link (see
   mailing_list_archive_link(), only when $link). */
function mailing_list_archive($ref, $link = true) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	$months = array();
	$n = 0;
	$first = $last = 0;
	foreach (ml_rows('SELECT month, COUNT(*) AS n, MIN(date) AS f, MAX(date) AS l FROM archive_msgs
		WHERE list_id = :i AND hidden = 0 GROUP BY month ORDER BY month DESC', array(':i' => $L['id'])) as $r) {
		$months[] = array('month' => $r['month'], 'count' => (int)$r['n']);
		$n += (int)$r['n'];
		$first = $first ? min($first, (int)$r['f']) : (int)$r['f'];
		$last = max($last, (int)$r['l']);
	}
	$out = array('messages' => $n, 'months' => $months, 'first' => $first, 'last' => $last,
	             'url' => mailing_list_archive_url($L), 'private' => (bool)$L['archive_private'], 'keeping' => (bool)$L['archive']);
	if ($link)
		$out['link'] = mailing_list_archive_link($L);
	return result_ok('', $out);
}

/* Take messages out of the archive by their numbers (000123.html = 123): the
   engine overwrites their text in the mbox file. */
function mailing_list_archive_remove($ref, array $nums) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	/* numbers start at 0, as Mailman's (000000.html) */
	$nums = array_values(array_unique(array_map('intval', array_filter($nums, function ($n) { return ctype_digit(trim((string)$n)) && strlen(trim((string)$n)) < 10; }))));
	if (!$nums)
		return result_error('Give the numbers of the messages to remove (000123.html = 123).');
	if (count($nums) > 500)
		return result_error('At most 500 messages at a time.');
	$out = mailing_list_helper(array_merge(array('engine', 'archive-remove', $L['id']), $nums), $rc);
	if ($rc !== 0)
		return result_error($out !== '' ? $out : 'The messages could not be removed.');
	if (function_exists('plugin_hook'))
		plugin_hook('mailing_list.changed', array('id' => $L['id'], 'archive_removed' => $nums));
	return result_ok((count($nums) === 1 ? 'Message '.$nums[0].' was' : count($nums).' messages were').' removed from the archive of '.$L['name'].'@'.$L['domain'].'.', array('removed' => $nums));
}

/*
 * Add an mbox file to a list's archive (Mailman 2's
 * archives/private/<list>.mbox/<list>.mbox, or any mbox), in its order;
 * messages whose Message-ID the archive has already are skipped, so a second
 * run adds only what is new. Old Mailman links (2026-March/000123.html) keep
 * working when the import comes before the list's first post here.
 * $file is read by the caller (root's CLI); data: imported, duplicates,
 * empty, first, last, numbers [first, last], had (messages before).
 */
function mailing_list_archive_import($ref, $file, $dry = false) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	if (!is_file($file) || !is_readable($file))
		return result_error("Cannot read $file.");
	return ml_archive_import_run($L, array('file', $file, 'r'), $dry);
}

/* archive-import of list row $L reading $stdin (a proc_open descriptor: a
   file, or the output pipe of another process). */
function ml_archive_import_run(array $L, $stdin, $dry, $numbers = '') {
	$args = ' engine archive-import '.escapeshellarg($L['id']).($dry ? ' --dry-run' : '')
		.($numbers !== '' ? ' '.escapeshellarg('--numbers='.$numbers) : '');
	$cmd = 'sudo -n '.escapeshellarg(ML_HELPER).$args;
	if (function_exists('posix_geteuid') && posix_geteuid() === 0)
		$cmd = escapeshellarg(ML_HELPER).$args;
	$p = proc_open($cmd, array(0 => $stdin, 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($p))
		return result_error('The mailing list helper could not be started.');
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$rc = proc_close($p);
	$j = json_decode(trim((string)$out), true);
	if (!is_array($j))
		return result_error(trim($err."\n".$out) ?: 'The import failed.');
	if ($rc !== 0 || isset($j['error']))
		return result_error($j['error'] ?? 'The import failed.', $j);
	$msg = ($dry ? 'Would import ' : 'Imported ').$j['imported'].' message'.($j['imported'] == 1 ? '' : 's')
		.($j['first'] ? ' from '.date('Y-m-d', $j['first']).' to '.date('Y-m-d', $j['last']) : '').'.';
	if ($j['duplicates'])
		$msg .= ' '.$j['duplicates'].' were in the archive already.';
	$warn = array();
	if ($j['had'] && $j['imported'])
		$warn[] = 'The archive had '.$j['had'].' messages before, so the imported ones were numbered after them: their old Mailman links (000123.html) point elsewhere now.';
	if (!$dry && function_exists('plugin_hook'))
		plugin_hook('mailing_list.changed', array('id' => $L['id'], 'archive_imported' => (int)$j['imported']));
	return result_ok($msg, $j, $warn);
}

/* Make the archive index again from its files (after copying files in). */
function mailing_list_archive_reindex($ref) {
	$L = mailing_list_get($ref);
	if (!$L)
		return result_error('There is no mailing list '.strtolower(trim((string)$ref)).'.');
	$out = mailing_list_helper(array('engine', 'archive-reindex', $L['id']), $rc);
	if ($rc !== 0)
		return result_error($out ?: 'The archive could not be indexed.');
	$n = (int)preg_replace('/^\S+\s+/', '', $out);
	return result_ok("The archive of {$L['name']}@{$L['domain']} has $n messages.", array('messages' => $n));
}

/* ---- moving lists (L8: backups, restores, Reqad transfers) ------------------
 * An account's lists travel as one tar made by the engine (`export`): per
 * list its settings, members, sender lists, held items, pending
 * confirmations, the key its links are signed with (so unsubscribe links in
 * mail already sent keep working on the new server; it opens nothing of other
 * lists), its held messages and its archive files. backup.sh keeps it as
 * email/mailing-lists.tar, restore.sh and the Reqad transfer hand it to
 * mailing_list_import(). Root only: the tar holds members' addresses and
 * held mail.
 */

/* Write the tar of $account's lists to $file ('' = standard output); data:
   lists (addresses). With no list nothing is written and lists is empty. */
function mailing_list_export($account, $file = '') {
	if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
		return result_error('Only root can export mailing lists.');
	if (!mailing_list_installed())
		return result_ok('No mailing lists here.', array('lists' => array()));
	$rows = mailing_list_list($account);
	if (!$rows)
		return result_ok("$account has no mailing lists.", array('lists' => array()));
	$cmd = escapeshellarg(ML_HELPER).' engine export';
	foreach ($rows as $r)
		$cmd .= ' '.escapeshellarg($r['id']);
	if ($file !== '') {
		$old = umask(0077);
		$fh = @fopen($file, 'wb');
		umask($old);
		if (!$fh)
			return result_error("Cannot write $file.");
	} else
		$fh = STDOUT;
	$p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => $fh, 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($p))
		return result_error('The mailing list helper could not be started.');
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[2]);
	$rc = proc_close($p);
	if ($file !== '')
		fclose($fh);
	if ($rc !== 0) {
		if ($file !== '')
			@unlink($file);
		return result_error('The mailing lists were not exported: '.trim((string)$err));
	}
	$addrs = array_column($rows, 'address');
	return result_ok(count($addrs).' mailing list'.(count($addrs) === 1 ? '' : 's').' exported: '.implode(', ', $addrs).'.', array('lists' => $addrs));
}

/*
 * Make the lists of an export ($file, '-' = standard input) for $account.
 * A list is made only when its domain gets its mail here as a mail domain of
 * $account and none of its addresses is taken; a list already here is left as
 * it is, so a second run (a transfer started again) adds only what is
 * missing. Not counted against the account's package limit (like the rest of
 * a restore). data: imported (address, members, held, archive), skipped
 * (address, why). With mailing lists off here the result is an error that
 * says how to take them later.
 */
function mailing_list_import($account, $file) {
	if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
		return result_error('Only root can import mailing lists.');
	if (($why = mailing_list_off_reason()) !== '')
		return result_error('The mailing lists were not taken: '.$why);
	if (!valid_username($account) || !posix_getpwnam($account))
		return result_error("There is no account $account.");
	$dir = ML_BASE.'/import';
	if (!is_dir($dir) && !@mkdir($dir, 0700))
		return result_error("Cannot make $dir.");
	@chown($dir, 'reqadlist');
	@chmod($dir, 0700);
	$tmp = $dir.'/'.bin2hex(random_bytes(8)).'.tar';
	$in = $file === '-' ? fopen('php://stdin', 'rb') : @fopen($file, 'rb');
	if (!$in)
		return result_error("Cannot read $file.");
	$old = umask(0077);
	$out = @fopen($tmp, 'wb');
	umask($old);
	if (!$out)
		return result_error("Cannot write $tmp.");
	$n = stream_copy_to_stream($in, $out);
	fclose($out);
	if ($file !== '-')
		fclose($in);
	try {
		if (!$n)
			return result_ok('No mailing lists to take.', array('imported' => array(), 'skipped' => array()));
		@chown($tmp, 'reqadlist');
		$scan = json_decode(mailing_list_helper(array('engine', 'import-scan', $tmp), $rc), true);
		if (!is_array($scan) || isset($scan['error']))
			return result_error('The mailing lists cannot be read: '.($scan['error'] ?? 'the engine gave no answer.'));
		$warn = (array)($scan['errors'] ?? array());
		$skipped = $take = array();
		$mine = array();
		foreach (email_userdomains() as $d => $owner)
			if ($owner === $account)
				$mine[$d] = true;
		foreach ((array)$scan['lists'] as $l) {
			$addr = $l['address'];
			$why = '';
			if (!empty($l['here']))
				$why = 'it is here already (left as it is)';
			elseif (!isset($mine[$l['domain']]) || !email_domain_exists($l['domain']))
				$why = "the mail of {$l['domain']} is not on this server as $account's";
			elseif (($o = mailing_list_claims($addr)) !== '')
				$why = "$addr is an address of the mailing list $o";
			elseif (($a = mailing_list_name_conflict($l['name'], $l['domain'])) !== '')
				$why = "$a is a mailbox or a forwarder here";
			if ($why !== '')
				$skipped[] = array('address' => $addr, 'why' => $why);
			else
				$take[$l['id']] = $addr;
		}
		$imported = array();
		if ($take) {
			route_log("import mailing lists for $account: ".implode(', ', $take));
			$res = json_decode(mailing_list_helper(array_merge(array('engine', 'import', $tmp, '--account='.$account), array_keys($take)), $rc), true);
			if (!is_array($res) || isset($res['error']))
				return result_error('The mailing lists were not taken: '.($res['error'] ?? 'the engine gave no answer.'));
			foreach ((array)$res['imported'] as $x) {
				$addr = $take[$x['id']] ?? $x['id'];
				$imported[] = array('address' => $addr, 'members' => (int)$x['members'], 'held' => (int)$x['held'], 'archive' => (int)$x['archive']);
				plugin_hook('mailing_list.created', array('account' => $account, 'list' => $addr, 'id' => $x['id'], 'imported' => true));
			}
			foreach ((array)$res['skipped'] as $x)
				$skipped[] = array('address' => $take[$x['id']] ?? $x['id'], 'why' => (string)$x['why']);
			if ($imported && ($e = mailing_list_sync()) !== '')
				$warn[] = $e;
		}
	} finally {
		@unlink($tmp);
	}
	foreach ($skipped as $s)
		$warn[] = "{$s['address']} not taken: {$s['why']}.";
	$msg = $imported ? 'Mailing lists taken: '.implode(', ', array_map(function ($x) {
			return $x['address'].' ('.$x['members'].' members'.($x['held'] ? ', '.$x['held'].' held' : '').($x['archive'] ? ', '.$x['archive'].' archived messages' : '').')';
		}, $imported)).'.'
		: 'No mailing list was taken.';
	return result_ok($msg, array('imported' => $imported, 'skipped' => $skipped), $warn);
}

/* ---- lists from Mailman 2 (cPanel; plan step L3) ----------------------------
 * scripts/transfer/mailman_dump.py runs on the old server with Mailman's own
 * python (it changes nothing there, and never reads member or admin
 * passwords or held messages) and prints the lists as JSON. Each list becomes
 * the engine's export form (list.json, mailing_list_mailman_meta()) and goes
 * through mailing_list_import() - so the same checks: the domain's mail is an
 * account's here, its addresses are free - then its Mailman mbox
 * (archives/private/<id>.mbox/<id>.mbox) is streamed over ssh into the
 * archive: in order, so Mailman's message numbers and old /pipermail/ links
 * stay, when it comes before the list's first post here; messages already in
 * it (same Message-ID) are skipped, so running it again adds only what is new.
 * Held posts and waiting (un)subscriptions stay behind (user's decision, plan
 * section 5): they are counted in the warnings. Archives become members-only
 * (archive_private), whatever Mailman had. `reqad mailing-list
 * import-cpanel` and the cPanel transfer's mail step (tr_mailman()).
 */

/* Where Mailman 2 lives: cPanel's, then a stock install's. */
function mailing_list_mailman_prefixes() {
	return array('/usr/local/cpanel/3rdparty/mailman', '/usr/lib/mailman', '/usr/local/mailman', '/var/lib/mailman');
}

/* The Mailman lists of the server $ssh reaches (an ssh command line, as
   transfer_ssh() makes it; root there): array(dump or null, error). The dump:
   version, prefix, lists (id, config, members, pending, archive_mbox,
   archive_bytes), errors; 'none' = no Mailman there. $ids: only these. */
function mailing_list_mailman_read($ssh, array $ids = array()) {
	$script = @file_get_contents(_PATH.'/scripts/transfer/mailman_dump.py');
	if ($script === false || trim($script) === '')
		return array(null, 'scripts/transfer/mailman_dump.py is missing.');
	$sh = ($ids ? 'set -- '.implode(' ', array_map('escapeshellarg', $ids))."\n" : '')
	    .'M=; for p in '.implode(' ', mailing_list_mailman_prefixes()).'; do [ -f "$p/Mailman/mm_cfg.py" ] && { M=$p; break; }; done'."\n"
	    .'[ -n "$M" ] || { echo \'{"lists":[],"errors":[],"none":1}\'; exit 0; }'."\n"
	    .'PY=$(sed -n "1s/^#! *//p" "$M/bin/list_members" 2>/dev/null)'."\n"
	    .'case "$PY" in *python*) ;; *) PY=python3 ;; esac'."\n"
	    .'exec $PY - "$M" "$@"'."\n";
	$out = trim((string)transfer_remote($ssh, $sh, $script, 600));
	$j = json_decode($out, true);
	if (!is_array($j))
		return array(null, 'The old server gave no list of Mailman lists'.($out !== '' ? ': '.mb_substr($out, 0, 300) : ' (ssh did not connect, or Mailman could not be read).'));
	if (isset($j['error']))
		return array(null, (string)$j['error']);
	$j['lists'] = (array)($j['lists'] ?? array());
	$j['errors'] = (array)($j['errors'] ?? array());
	return array($j, '');
}

/* name and domain of a Mailman list: cPanel's ids are <name>_<domain>, a
   stock Mailman's only <name> (its domain is host_name). array('', '') when
   it cannot be told. */
function ml_mailman_address(array $l) {
	$id = strtolower((string)($l['id'] ?? ''));
	$host = strtolower(trim((string)($l['config']['host_name'] ?? '')));
	if ($host !== '' && substr($id, -strlen($host) - 1) === '_'.$host)
		return array(substr($id, 0, -strlen($host) - 1), $host);
	if (strpos($id, '_') === false && valid_domain($host))
		return array($id, $host);
	if (($i = strrpos($id, '_')) !== false && valid_domain(substr($id, $i + 1)))
		return array(substr($id, 0, $i), substr($id, $i + 1));
	return array('', '');
}

/*
 * One Mailman list (an entry of the dump) as the engine's export:
 * array(list.json data or null, notes, error). Settings go through
 * mailing_list_setting_value(), so a value this server cannot take keeps its
 * default and is named in the notes; what Reqad does not do (digests, DMARC
 * munging, header filters, topics...) is named when the list used it.
 */
function mailing_list_mailman_meta(array $l) {
	$c = (array)($l['config'] ?? array());
	list($name, $domain) = ml_mailman_address($l);
	if ($name === '' || ($e = mailing_list_name_error($name)) !== '' || !valid_domain($domain))
		return array(null, array(), 'its name or domain cannot be used here'.(isset($e) && $e !== '' ? " ($e)" : ''));
	$notes = array();
	$days = function ($s) {
		return max(1, (int)round((float)$s / 86400));
	};
	$set = array();
	foreach (mailing_list_settings() as $k => $spec) {
		switch ($k) {
		case 'owners':     $v = $c['owner'] ?? null; break;
		case 'moderators': $v = $c['moderator'] ?? null; break;
		case 'bounce_info_stale_after':
		case 'bounce_you_are_disabled_warnings_interval':     /* Mailman keeps seconds */
			$v = isset($c[$k]) ? $days($c[$k]) : null; break;
		case 'new_member_nodupes':
			$v = isset($c['new_member_options']) ? (((int)$c['new_member_options'] & 256) ? 1 : 0) : null; break;
		case 'web_url':
			/* its pages on its own domain = '' (https://<domain>/mailman/); a
			   host under the domain stays; the old server's name does not */
			$v = '';
			$h = strtolower((string)parse_url((string)($c['web_page_url'] ?? ''), PHP_URL_HOST));
			$path = (string)parse_url((string)($c['web_page_url'] ?? ''), PHP_URL_PATH);
			if ($h !== '' && $h !== $domain && $h !== 'www.'.$domain && substr($h, -strlen($domain) - 1) === '.'.$domain && rtrim($path, '/') === '/mailman')
				$v = 'https://'.$h.'/mailman/';
			break;
		case 'archive_private':
			$v = 1;
			if (empty($c['archive_private']) && !empty($c['archive']))
				$notes[] = 'its archive was public on the old server; here only members can read it';
			break;
		case 'spam_action':
			$v = null; break;
		default:
			$v = array_key_exists($k, $c) ? $c[$k] : null;
		}
		if ($v === null)
			continue;
		if (is_array($v))
			$v = implode("\n", array_map('strval', $v));
		elseif (is_bool($v))
			$v = $v ? '1' : '0';
		elseif (is_float($v) && floor($v) == $v)
			$v = (string)(int)$v;
		list($val, $e) = mailing_list_setting_value($k, (string)$v);
		if ($e !== '') {
			$notes[] = "$k kept this server's default ($e)";
			continue;
		}
		$set[$k] = $val;
	}
	if (empty($set['owners']))
		return array(null, $notes, 'it has no owner address this server can use');

	$row = $set + array('name' => $name, 'domain' => $domain);
	$row['created'] = (int)($c['created_at'] ?? 0) ?: time();
	$row['updated'] = time();
	$row['post_id'] = max(0, (int)($c['post_id'] ?? 0));
	$row['last_post'] = max(0, (int)($c['last_post_time'] ?? 0));
	if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string)($c['preferred_language'] ?? '')))
		$row['preferred_language'] = $c['preferred_language'];

	/* members: Mailman's delivery status 0 on, 1 off (old), 2 by the member,
	   3 by an owner, 4 by bounces */
	$members = array();
	$bad = $digest = 0;
	$warns = (int)($c['bounce_you_are_disabled_warnings'] ?? 3);
	foreach ((array)($l['members'] ?? array()) as $m) {
		$a = ml_addr((string)($m['address'] ?? ''));
		if ($a === '') {
			$bad++;
			continue;
		}
		$st = (int)($m['status'] ?? 0);
		$r = array('address' => $a,
		           'name' => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)($m['name'] ?? ''))), 0, 100),
		           'delivery' => $st === 0 ? 1 : 0,
		           'disabled_reason' => $st === 0 ? '' : (array(2 => 'user', 4 => 'bounce')[$st] ?? 'admin'),
		           'disabled_at' => $st === 0 ? 0 : max(0, (int)($m['status_time'] ?? 0)),
		           'moderate' => (int)!empty($m['moderate']), 'ack' => (int)!empty($m['ack']),
		           'not_metoo' => (int)!empty($m['not_metoo']), 'nodupes' => (int)!empty($m['nodupes']),
		           'conceal' => (int)!empty($m['conceal']), 'digest' => (int)!empty($m['digest']), 'created' => time());
		if (!empty($m['bounce']) && is_array($m['bounce'])) {
			$b = $m['bounce'];
			$r['bounce_score'] = max(0, (float)($b['score'] ?? 0));
			$r['bounce_date'] = !empty($b['date']) ? date('Y-m-d', (int)$b['date']) : '';
			if ($st === 4) {
				$r['bounce_warnings'] = max(0, $warns - (int)($b['noticesleft'] ?? 0));
				$r['bounce_warned_at'] = max(0, (int)($b['lastnotice'] ?? 0));
			}
		}
		$digest += $r['digest'];
		$members[] = $r;
	}
	if ($bad)
		$notes[] = "$bad member address".($bad === 1 ? ' is' : 'es are').' not valid and stayed behind';
	if ($digest)
		$notes[] = "$digest member".($digest === 1 ? ' gets' : 's get').' digests on the old server; here every post comes on its own (no digests)';

	/* sender lists; "@otherlist" (members of another list) is Mailman-only */
	$senders = array();
	$kinds = array('accept_these_nonmembers' => 'accept', 'hold_these_nonmembers' => 'hold', 'reject_these_nonmembers' => 'reject',
	               'discard_these_nonmembers' => 'discard', 'ban_list' => 'ban');
	foreach ($kinds as $src => $kind)
		foreach ((array)($c[$src] ?? array()) as $p) {
			$p = trim((string)$p);
			if ($p === '')
				continue;
			if ($p[0] === '@') {
				$notes[] = "$kind list: \"$p\" (the members of another list) is not taken";
				continue;
			}
			if (($e = mailing_list_sender_error($p)) !== '') {
				$notes[] = "$kind list entry not taken: ".rtrim($e, '.');
				continue;
			}
			$senders[] = array('kind' => $kind, 'pattern' => $p[0] === '^' ? $p : ml_addr($p));
		}

	/* what this server does not do */
	$off = array(
		'from_is_list' => 'DMARC From munging (from_is_list)', 'dmarc_moderation_action' => 'the DMARC moderation action',
		'header_filter_rules' => 'spam filter rules (header_filter_rules)', 'topics_enabled' => 'topics',
		'personalize' => 'personalized messages', 'gateway_to_mail' => 'the news gateway', 'gateway_to_news' => 'the news gateway',
		'anonymous_list' => 'anonymous posting', 'regular_include_lists' => 'regular_include_lists',
		'regular_exclude_lists' => 'regular_exclude_lists', 'autorespond_postings' => 'the auto-responder to posts',
		'autorespond_admin' => 'the auto-responder to -owner mail', 'autorespond_requests' => 'the auto-responder to -request mail',
		'filter_content' => 'content filtering (filter_content)');
	$said = array();
	foreach ($off as $k => $what)
		if (!empty($c[$k]) && !isset($said[$what])) {
			$said[$what] = true;
			$notes[] = "it used $what, which this server does not have";
		}
	$bmh = array_filter(array_map('trim', explode("\n", (string)($c['bounce_matching_headers'] ?? ''))), function ($x) {
		return $x !== '' && $x[0] !== '#' && !in_array(strtolower($x), array('to: friend@public.com', 'message-id: relay.comanche.denmark.eu',
			'from: list@listme.com', 'from: .*@uplinkpro.com'), true);
	});
	if ($bmh)
		$notes[] = 'its bounce_matching_headers rules are not taken: '.implode('; ', $bmh);
	$pend = (array)($l['pending'] ?? array());
	$left = array();
	foreach (array('held' => 'held message', 'subscriptions' => 'subscription request', 'unsubscriptions' => 'unsubscription request') as $k => $what)
		if (!empty($pend[$k]))
			$left[] = (int)$pend[$k].' '.$what.((int)$pend[$k] === 1 ? '' : 's');
	if ($left)
		$notes[] = implode(', ', $left).' stayed on the old server (handle them there)';

	$meta = array('format' => 1, 'exported' => time(), 'list' => $row, 'members' => $members, 'senders' => $senders,
	              'held' => array(), 'pending' => array());
	return array($meta, $notes, '');
}

/*
 * Take the Mailman lists of the old server $ssh reaches.
 * $o: lists (ids or addresses to take, default all), domains (only lists of
 *   these), account (every list goes to it; default: the account whose mail
 *   domain it is here), dry (only say what would happen), archive (default
 *   true: import the mbox archives), replace (delete a list that is here
 *   already and take it again - only before mail reaches this server: what it
 *   got here goes), say (callable: a line of progress), dump (what
 *   mailing_list_mailman_read() gave, when read already).
 * data: lists (address, account, state imported|here|skipped|would, why,
 *   members, senders, archive {imported, duplicates} or archive_bytes, notes).
 */
function mailing_list_import_mailman($ssh, array $o = array()) {
	if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
		return result_error('Only root can import mailing lists.');
	if (($why = mailing_list_off_reason()) !== '')
		return result_error($why);
	$say = isset($o['say']) && is_callable($o['say']) ? $o['say'] : function ($s) {};
	$dry = !empty($o['dry']);
	$want = array();
	foreach ((array)($o['lists'] ?? array()) as $x) {
		$x = strtolower(trim((string)$x));
		if (strpos($x, '@') !== false) {
			list($n, $d) = email_split($x);
			$x = $n.'_'.$d;
		}
		if ($x !== '')
			$want[$x] = true;
	}
	$only_doms = array_flip(array_map('strtolower', (array)($o['domains'] ?? array())));

	if (isset($o['dump']) && is_array($o['dump']))
		list($dump, $e) = array($o['dump'] + array('lists' => array(), 'errors' => array()), '');
	else {
		$say('Reading the Mailman lists on the old server...');
		list($dump, $e) = mailing_list_mailman_read($ssh);
	}
	if (!$dump)
		return result_error($e);
	if (!empty($dump['none']))
		return result_ok('The old server has no Mailman.', array('lists' => array()));
	$warn = array();
	foreach ($dump['errors'] as $x)
		$warn[] = 'Mailman: '.$x;

	$owners = email_userdomains();
	$rows = array();
	$pages = array();       /* id => its pipermail pages [number, folder, Message-ID] */
	$todo = array();        /* account => id => meta */
	foreach ($dump['lists'] as $l) {
		list($n, $d) = ml_mailman_address($l);
		$id = $n !== '' ? $n.'_'.$d : (string)($l['id'] ?? '');
		if ($want && !isset($want[$id]) && !isset($want[strtolower((string)($l['id'] ?? ''))]))
			continue;
		if ($only_doms && !isset($only_doms[$d]))
			continue;
		list($meta, $notes, $err) = mailing_list_mailman_meta($l);
		$acct = isset($o['account']) && $o['account'] !== '' ? (string)$o['account'] : ($owners[$d] ?? '');
		$row = array('address' => $n !== '' ? $n.'@'.$d : (string)($l['id'] ?? ''), 'id' => $id, 'mailman_id' => (string)($l['id'] ?? ''),
		             'account' => $acct, 'state' => '', 'why' => '',
		             'members' => $meta ? count($meta['members']) : 0, 'senders' => $meta ? count($meta['senders']) : 0,
		             'archive_mbox' => (string)($l['archive_mbox'] ?? ''), 'archive_bytes' => (int)($l['archive_bytes'] ?? 0),
		             'notes' => $notes);
		if (!empty($l['pipermail']) && is_array($l['pipermail']))
			$pages[$id] = $l['pipermail'];
		$here = $meta ? mailing_list_get($id) : null;
		if (!$meta)
			list($row['state'], $row['why']) = array('skipped', $err);
		elseif ($acct === '' || !email_domain_exists($d))
			list($row['state'], $row['why']) = array('skipped', "the mail of $d is not on this server");
		elseif ($here && empty($o['replace']))
			list($row['state'], $row['why']) = array('here', 'it is here already: settings and members left as they are');
		elseif (!$here && ($x = mailing_list_claims($row['address'])) !== '')
			list($row['state'], $row['why']) = array('skipped', "it is an address of the mailing list $x");
		elseif (!$here && ($x = mailing_list_name_conflict($n, $d)) !== '')
			list($row['state'], $row['why']) = array('skipped', "$x is a mailbox or a forwarder here");
		else {
			$row['state'] = $dry ? 'would' : 'todo';
			if ($here)
				$row['why'] = 'it is here already and is taken again (--replace)';
			$todo[$acct][$id] = $meta;
		}
		$rows[$id] = $row;
	}
	if ($want)
		foreach (array_keys($want) as $x)
			if (!isset($rows[$x]))
				$warn[] = "$x is not a Mailman list on the old server.";

	if (!$dry)
		foreach ($todo as $acct => $metas) {
			foreach ($metas as $id => $meta)
				if (!empty($o['replace']) && mailing_list_get($id)) {
					$r = mailing_list_delete($id);
					if (!$r['ok']) {
						$rows[$id]['state'] = 'skipped';
						$rows[$id]['why'] = 'the list here could not be deleted first: '.$r['error'];
						unset($metas[$id]);
					}
				}
			if (!$metas)
				continue;
			$say('Making '.implode(', ', array_map(function ($id) use ($rows) { return $rows[$id]['address']; }, array_keys($metas)))." for $acct...");
			$stage = sys_get_temp_dir().'/reqad-mailman-'.bin2hex(random_bytes(6));
			$tar = $stage.'.tar';
			$old = umask(0077);
			$files = array();
			foreach ($metas as $id => $meta) {
				@mkdir($stage.'/'.$id, 0700, true);
				file_put_contents($stage.'/'.$id.'/list.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$files[] = $id.'/list.json';
			}
			exec('tar -C '.escapeshellarg($stage).' -cf '.escapeshellarg($tar).' '.implode(' ', array_map('escapeshellarg', $files)).' 2>&1', $tout, $trc);
			umask($old);
			exec('rm -rf '.escapeshellarg($stage));
			if ($trc !== 0) {
				@unlink($tar);
				foreach (array_keys($metas) as $id)
					list($rows[$id]['state'], $rows[$id]['why']) = array('skipped', 'its file could not be made');
				continue;
			}
			$r = mailing_list_import($acct, $tar);
			@unlink($tar);
			if (!$r['ok']) {
				foreach (array_keys($metas) as $id)
					list($rows[$id]['state'], $rows[$id]['why']) = array('skipped', $r['error']);
				continue;
			}
			$done = array_flip(array_column($r['data']['imported'], 'address'));
			$why = array_column($r['data']['skipped'], 'why', 'address');
			foreach (array_keys($metas) as $id) {
				$a = $rows[$id]['address'];
				if (isset($done[$a]))
					$rows[$id]['state'] = 'imported';
				else
					list($rows[$id]['state'], $rows[$id]['why']) = array('skipped', $why[$a] ?? 'the import did not take it');
			}
		}

	/* archives: imported lists, and those here already (only what is new) */
	foreach ($rows as $id => &$row) {
		if (in_array($row['state'], array('imported', 'here'), true) && ($o['archive'] ?? true) && !$dry) {
			$L = mailing_list_get($id);
			$mbox = $row['archive_mbox'];
			if (!$L || $mbox === '' || $row['archive_bytes'] <= 0)
				continue;
			if (!preg_match('#^/[^\n\r\0]+\.mbox$#D', $mbox)) {
				$row['notes'][] = 'its archive file name looks wrong; archive not taken';
				continue;
			}
			$say("Archive of {$row['address']}: ".transfer_bytes($row['archive_bytes']).'...');
			$sp = proc_open($ssh.' '.escapeshellarg('cat -- '.escapeshellarg($mbox)),
			                array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $spipes);
			if (!is_resource($sp)) {
				$row['notes'][] = 'the archive could not be read from the old server';
				continue;
			}
			/* the numbers its pipermail pages had, so old links open the
			   same message (pipermail skipped messages whose page failed
			   and gave a Message-ID sent twice two numbers) */
			$nf = '';
			if (!empty($pages[$id])) {
				$nf = ML_BASE.'/import/'.bin2hex(random_bytes(8)).'.json';
				$old = umask(0077);
				if (!is_dir(ML_BASE.'/import'))
					@mkdir(ML_BASE.'/import', 0700);
				@chown(ML_BASE.'/import', 'reqadlist');
				$ok = @file_put_contents($nf, json_encode(array('pipermail' => $pages[$id]), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
				umask($old);
				if ($ok)
					@chown($nf, 'reqadlist');
				else {
					@unlink($nf);
					$nf = '';
					$row['notes'][] = 'archive: the old page numbers could not be passed on; messages are numbered in the mbox\'s order';
				}
			}
			$r = ml_archive_import_run($L, $spipes[1], false, $nf);
			if ($nf !== '')
				@unlink($nf);
			fclose($spipes[1]);
			$serr = trim((string)stream_get_contents($spipes[2]));
			fclose($spipes[2]);
			$src = proc_close($sp);
			if (!$r['ok'])
				$row['notes'][] = 'archive: '.$r['error'];
			else {
				$row['archive'] = array('imported' => (int)$r['data']['imported'], 'duplicates' => (int)$r['data']['duplicates']);
				$d = $r['data'];
				if (!empty($d['unpaged']))
					$row['notes'][] = 'archive: '.$d['unpaged'].' message'.($d['unpaged'] == 1 ? ' was' : 's were')
						.' in the Mailman mbox but had no page in its web archive (a page Mailman failed to make, or posted after the first import); numbered after the last page';
				if (!empty($d['pages_missing']))
					$row['notes'][] = 'archive: '.$d['pages_missing'].' page'.($d['pages_missing'] == 1 ? '' : 's')
						.' of the Mailman web archive had no message in its mbox; those old links find nothing here';
				/* "numbered after them" only matters when the archive has
				   messages that are not this mbox's (posts made here) */
				if ((int)$r['data']['had'] > (int)$r['data']['duplicates'])
					foreach ($r['warnings'] as $w)
						$row['notes'][] = 'archive: '.$w;
			}
			if ($src !== 0)
				$row['notes'][] = 'archive: reading it on the old server stopped ('.($serr !== '' ? mb_substr($serr, 0, 200) : "exit $src").'); run the import again to add the rest';
		}
	}
	unset($row);

	$n = array();
	foreach ($rows as $r)
		$n[$r['state']] = ($n[$r['state']] ?? 0) + 1;
	$msg = $dry
		? ($n['would'] ?? 0).' of '.count($rows).' Mailman list'.(count($rows) === 1 ? '' : 's').' would be taken.'
		: ($n['imported'] ?? 0).' of '.count($rows).' Mailman list'.(count($rows) === 1 ? '' : 's').' taken'
		  .(!empty($n['here']) ? ', '.$n['here'].' here already' : '').'.';
	if (!$dry && !empty($n['imported']))
		route_log('mailing lists from Mailman: '.implode(', ', array_column(array_filter($rows, function ($r) { return $r['state'] === 'imported'; }), 'address')));
	return result_ok($msg, array('lists' => array_values($rows)), $warn);
}
