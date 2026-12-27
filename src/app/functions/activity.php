<?php
/*
 * Account panel activity: what was done in an account's panel on 2083 -
 * sign-ins (the refused ones too), sign-outs, pages viewed, every change,
 * webmail / phpMyAdmin / terminal opened, files uploaded or downloaded -
 * with the address, the browser and the session it came from. Shown on
 * 2083 Security > Activity log, 2085 Accounts > Activity and 2087 Accounts >
 * Account panel > Activity, and by `reqad account activity <user>`.
 *
 * Written only by root (the 2083 broker: reqad-account broker/activity.php)
 * into its OWN SQLite file ACT_DB (root:reqad 0640, no WAL: 2087 opens it
 * read-only), never reqad.db: every page view is a write. Kept ACT_DAYS days.
 *
 * Never passwords, file contents, message text or commands: a change keeps
 * its route, the names in its path and only the body fields of
 * activity_safe_fields() (short values), plus the NAMES of the fields a
 * change sent (fields=password,size) - never their values.
 *
 * A deleted account's rows stay until they are ACT_DAYS days old; readers
 * never show rows older than the account (activity_list()).
 *
 * Row: id, ts, account, sess (activity_sess(): the same handle 2083's Active
 * sessions page uses), ip, device (auth_ua_label()), actor ('' = the account
 * itself, 'ai' = its AI assistant after its Approve, else who opened the
 * session with "Log in as": an admin's name or 'reseller:<name>'), kind, what,
 * args (JSON), ok.
 *   kind signin       what = password | password + 2FA code | password + recovery code | passkey | ticket
 *        signin_fail  what = bad_password | bad_2fa | bad_passkey | locked | suspended
 *        signout      what = logout | revoked (args n = how many)
 *        view         what = the page's path; args title = the page's English name ("Backups > Backups")
 *        change       what = "<METHOD> <route path>" (POST /v1/databases); args = path names + safe body fields, status
 *        open         what = webmail | phpmyadmin | terminal; args email / database
 *        transfer     what = upload | download | backup | log; args path / backup / site, day
 *        security     what = password | 2fa_on | 2fa_off | codes | passkey_added | passkey_removed | contact | notify | sessions
 * The texts people read are activity_text() (English ICU messages; 2083
 * translates them: tools/i18n.php reads activity_texts()).
 */

if (!defined('ACT_DB')) define('ACT_DB', '/var/lib/reqad/stats/activity.db');   // another file only for tests
if (!defined('ACT_DAYS')) define('ACT_DAYS', 90);

function activity_db() {
	static $adb = null, $tried = false;
	if ($tried)
		return $adb;
	$tried = true;
	$root = function_exists('posix_geteuid') && posix_geteuid() === 0;
	if (!$root) {
		if (!is_readable(ACT_DB))
			return null;
		try {
			$adb = new SQLite3(ACT_DB, SQLITE3_OPEN_READONLY);
			$adb->busyTimeout(5000);
		} catch (Exception $e) { $adb = null; }
		return $adb;
	}
	$dir = dirname(ACT_DB);
	if (!is_dir($dir)) {
		@mkdir($dir, 0750, true);
		@chgrp($dir, 'reqad');
	}
	$new = !is_file(ACT_DB);
	try {
		$adb = new SQLite3(ACT_DB);
	} catch (Exception $e) { return $adb = null; }
	$adb->busyTimeout(15000);
	if ($new) {
		@chmod(ACT_DB, 0640);
		@chgrp(ACT_DB, 'reqad');
	}
	$adb->exec("CREATE TABLE IF NOT EXISTS activity (
		id INTEGER PRIMARY KEY, ts INTEGER NOT NULL, account TEXT NOT NULL, sess TEXT NOT NULL DEFAULT '',
		ip TEXT NOT NULL DEFAULT '', device TEXT NOT NULL DEFAULT '', actor TEXT NOT NULL DEFAULT '',
		kind TEXT NOT NULL, what TEXT NOT NULL DEFAULT '', args TEXT NOT NULL DEFAULT '', ok INTEGER NOT NULL DEFAULT 1)");
	$adb->exec("CREATE INDEX IF NOT EXISTS activity_account ON activity (account, id)");
	$adb->exec("CREATE INDEX IF NOT EXISTS activity_ts ON activity (ts)");
	return $adb;
}

/* The handle of a panel session: the same as 2083's Active sessions page
   (reqad-account's ra_sess_handle()), so a session there links to its rows. */
function activity_sess($session_id) {
	return (string)$session_id === '' ? '' : substr(hash('sha256', 'reqad-account-session:'.$session_id), 0, 20);
}

function activity_kinds() {
	return array('signin', 'signin_fail', 'signout', 'view', 'change', 'open', 'transfer', 'security');
}

/* Body fields a change may keep (their values, cut to 120 characters):
   names of things, never secrets or contents. A list keeps its length and
   first entry. */
function activity_safe_fields() {
	return array('name', 'email', 'new_email', 'domain', 'alias', 'address', 'folder', 'path', 'paths', 'to', 'dest', 'user',
	             'database', 'dbuser', 'ip', 'app', 'version', 'type', 'from', 'kind', 'target', 'mode', 'release', 'login', 'dir',
	             'on', 'tool', 'op', 'provider', 'access', 'what', 'action', 'code', 'match', 'format', 'value', 'ids', 'items',
	             'addresses', 'members', 'numbers', 'auto_update', 'steps', 'days', 'id', 'grant', 'size');
}

/* args of a change: the route's path names + safe body/query fields + the
   names of every field it sent. */
function activity_change_args(array $params, array $query, array $body) {
	$args = array();
	$cut = function ($v) {
		if (is_bool($v))
			return $v ? 'yes' : 'no';
		if (is_array($v)) {
			$first = reset($v);
			$first = is_scalar($first) ? (string)$first : '';
			return count($v) === 1 ? mb_substr($first, 0, 120) : count($v).($first !== '' ? ' ('.mb_substr($first, 0, 80).', ...)' : '');
		}
		return is_scalar($v) ? mb_substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$v), 0, 120) : '';
	};
	foreach ($params as $k => $v)
		if (is_string($k) && is_scalar($v))
			$args[$k] = $cut(rawurldecode((string)$v));
	$safe = array_flip(activity_safe_fields());
	foreach (array($query, $body) as $src)
		foreach ($src as $k => $v)
			if (is_string($k) && isset($safe[$k]) && !isset($args[$k]) && count($args) < 12) {
				$c = $cut($v);
				if ($c !== '')
					$args[$k] = $c;
			}
	$names = array_values(array_filter(array_keys($body), function ($k) { return is_string($k) && preg_match('/^[a-z0-9_]{1,40}$/', $k); }));
	if ($names)
		$args['fields'] = implode(',', array_slice($names, 0, 12));
	return $args;
}

/*
 * One row. $who: sess (the session's id), ip, ua (the browser's user
 * agent), actor. Root only (the 2083 broker); anything else writes nothing.
 * A page view repeated in the same session within 10 seconds (a reload) is
 * not written again. Returns true when written.
 */
function activity_add($account, $kind, $what, array $args = array(), $ok = true, array $who = array()) {
	if ((string)$account === '' || !in_array($kind, activity_kinds(), true))
		return false;
	if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
		return false;
	$adb = activity_db();
	if (!$adb)
		return false;
	$sess = activity_sess((string)($who['sess'] ?? ''));
	$what = mb_substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$what), 0, 200);
	$now = time();
	try {
		if ($kind === 'view' && $sess !== '') {
			$st = $adb->prepare('SELECT ts, kind, what, sess FROM activity WHERE account = :a ORDER BY id DESC LIMIT 1');
			$st->bindValue(':a', (string)$account, SQLITE3_TEXT);
			$last = $st->execute()->fetchArray(SQLITE3_ASSOC);
			if ($last && $last['kind'] === 'view' && $last['what'] === $what && $last['sess'] === $sess && $now - (int)$last['ts'] < 10)
				return false;
		}
		$ua = (string)($who['ua'] ?? '');
		$device = $ua !== '' && function_exists('auth_ua_label') ? auth_ua_label($ua) : '';
		$st = $adb->prepare('INSERT INTO activity (ts, account, sess, ip, device, actor, kind, what, args, ok)
		                     VALUES (:ts, :a, :s, :ip, :d, :ac, :k, :w, :ar, :ok)');
		$st->bindValue(':ts', $now, SQLITE3_INTEGER);
		$st->bindValue(':a', (string)$account, SQLITE3_TEXT);
		$st->bindValue(':s', $sess, SQLITE3_TEXT);
		$ip = (string)($who['ip'] ?? '');
		$st->bindValue(':ip', filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '', SQLITE3_TEXT);
		$st->bindValue(':d', mb_substr($device, 0, 80), SQLITE3_TEXT);
		$st->bindValue(':ac', mb_substr((string)($who['actor'] ?? ''), 0, 80), SQLITE3_TEXT);
		$st->bindValue(':k', $kind, SQLITE3_TEXT);
		$st->bindValue(':w', $what, SQLITE3_TEXT);
		$st->bindValue(':ar', $args ? json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '', SQLITE3_TEXT);
		$st->bindValue(':ok', $ok ? 1 : 0, SQLITE3_INTEGER);
		$st->execute();
		if (mt_rand(1, 500) === 1)
			activity_purge();
	} catch (Exception $e) {
		return false;
	}
	return true;
}

/* Rows older than ACT_DAYS days go (now and then from activity_add(), and
   from `reqad account activity --purge`). Returns how many. */
function activity_purge() {
	$adb = activity_db();
	if (!$adb || !function_exists('posix_geteuid') || posix_geteuid() !== 0)
		return 0;
	$st = $adb->prepare('DELETE FROM activity WHERE ts < :old');
	$st->bindValue(':old', time() - ACT_DAYS * 86400, SQLITE3_INTEGER);
	$st->execute();
	return $adb->changes();
}

/* Which kinds a filter shows: '' = all. */
function activity_groups() {
	return array(
		'signin' => array('signin', 'signin_fail', 'signout'),
		'view'   => array('view'),
		'change' => array('change', 'security'),
		'other'  => array('open', 'transfer'),
	);
}

/*
 * The rows of $account ('*' = every account: the server's admin only, never
 * a value from an account or reseller), newest first. $f: group (activity_groups() key),
 * sess (a handle), ip, before (an id: older rows only, for the next page),
 * since / until (time stamps), limit (50, at most 500). Each row gets args
 * decoded, text + text_args (activity_text()) and detail (activity_detail()).
 * Returns array(rows, more = there are older ones).
 */
function activity_list($account, array $f = array()) {
	$adb = activity_db();
	if (!$adb || (string)$account === '')
		return array(array(), false);
	$all = $account === '*';          // every account: the server's admin only (2087, the CLI)
	$where = $all ? array('1') : array('account = :a');
	$bind = $all ? array() : array(':a' => array((string)$account, SQLITE3_TEXT));
	$groups = activity_groups();
	$g = (string)($f['group'] ?? '');
	if (isset($groups[$g])) {
		$in = array();
		foreach ($groups[$g] as $i => $k) {
			$in[] = ':k'.$i;
			$bind[':k'.$i] = array($k, SQLITE3_TEXT);
		}
		$where[] = 'kind IN ('.implode(', ', $in).')';
	}
	if (preg_match('/^[0-9a-f]{20}$/', (string)($f['sess'] ?? ''))) {
		$where[] = 'sess = :s';
		$bind[':s'] = array((string)$f['sess'], SQLITE3_TEXT);
	}
	if (($ip = (string)($f['ip'] ?? '')) !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
		$where[] = 'ip = :ip';
		$bind[':ip'] = array($ip, SQLITE3_TEXT);
	}
	foreach (array('before' => 'id < :before', 'since' => 'ts >= :since', 'until' => 'ts < :until') as $k => $cond)
		if (isset($f[$k]) && (int)$f[$k] > 0) {
			$where[] = $cond;
			$bind[':'.$k] = array((int)$f[$k], SQLITE3_INTEGER);
		}
	$limit = max(1, min(500, (int)($f['limit'] ?? 50)));
	/* a deleted account's rows stay until they are ACT_DAYS days old (what
	   happened before a deletion can matter); a new account of the same
	   name never sees them */
	global $db;
	$acc = !$all && $db && function_exists('account_get') ? account_get($db, (string)$account) : null;
	$born = $acc ? (int)strtotime((string)$acc['created_at']) : 0;
	if ($born > 0 && (!isset($bind[':since']) || $bind[':since'][0] < $born)) {
		if (!isset($bind[':since']))
			$where[] = 'ts >= :since';
		$bind[':since'] = array($born, SQLITE3_INTEGER);
	}
	try {
		$st = $adb->prepare('SELECT * FROM activity WHERE '.implode(' AND ', $where).' ORDER BY id DESC LIMIT '.($limit + 1));
		foreach ($bind as $k => $v)
			$st->bindValue($k, $v[0], $v[1]);
		$r = $st->execute();
	} catch (Exception $e) {
		return array(array(), false);
	}
	$rows = array();
	while ($r && ($row = $r->fetchArray(SQLITE3_ASSOC))) {
		$row['id'] = (int)$row['id'];
		$row['ts'] = (int)$row['ts'];
		$row['ok'] = (int)$row['ok'] === 1;
		$a = $row['args'] !== '' ? json_decode($row['args'], true) : array();
		$row['args'] = is_array($a) ? $a : array();
		list($row['text'], $row['text_args'], $used) = activity_text($row);
		$row['detail'] = activity_detail($row, $used);
		$rows[] = $row;
	}
	$more = count($rows) > $limit;
	return array(array_slice($rows, 0, $limit), $more);
}

/* The English texts of the log (ICU MessageFormat): signin:<what>,
   signout:<what>, open:<what>, transfer:<what>, security:<what>, view, and
   the changes by "<method>:<route path>" (lowercase method). 2083 shows
   them through t() (tools/i18n.php extracts this function). A change not
   listed shows its route's summary. */
function activity_texts() {
	return array(
		/* sign-ins */
		'signin:password'                 => 'Signed in with the password',
		'signin:password_code'            => 'Signed in with the password and a code',
		'signin:password_recovery'        => 'Signed in with the password and a recovery code',
		'signin:passkey'                  => 'Signed in with the passkey "{name}"',
		'signin:ticket'                   => 'Opened by your hosting provider ("Log in as")',
		'signin_fail:bad_password'        => 'Sign-in refused: wrong password',
		'signin_fail:bad_2fa'             => 'Sign-in refused: wrong code',
		'signin_fail:bad_passkey'         => 'Sign-in refused: passkey not accepted',
		'signin_fail:locked'              => 'Sign-in refused: the account is locked',
		'signin_fail:suspended'           => 'Sign-in refused: the account is suspended',
		'signout:logout'                  => 'Logged out',
		'signout:revoked'                 => '{n, plural, one {Signed out another session} other {Signed out # other sessions}}',
		'view'                            => 'Viewed {page}',
		'open:webmail'                    => 'Opened webmail for {email}',
		'open:phpmyadmin'                 => 'Opened phpMyAdmin',
		'open:phpmyadmin_db'              => 'Opened phpMyAdmin for the database {database}',
		'open:terminal'                   => 'Opened the terminal',
		'transfer:upload'                 => 'Uploaded {path}',
		'transfer:download'               => 'Downloaded {path}',
		'transfer:backup'                 => 'Downloaded the backup of {backup}',
		'transfer:backup_db'              => 'Downloaded the database {database} from the backup of {backup}',
		'transfer:backup_refused'         => 'Tried to download the backup of {backup}',
		'transfer:backup_db_refused'      => 'Tried to download the database {database} from the backup of {backup}',
		'transfer:log'                    => 'Downloaded the log of {site} for {day}',
		'security:password'               => 'Changed the account password',
		'security:2fa_on'                 => 'Turned two-factor authentication on',
		'security:2fa_off'                => 'Turned two-factor authentication off',
		'security:codes'                  => 'Made new recovery codes',
		'security:passkey_added'          => 'Added the passkey "{name}"',
		'security:passkey_removed'        => 'Removed the passkey "{name}"',
		'security:contact'                => 'Changed the contact address',
		'security:contact_removed'        => 'Removed the contact address',
		'security:notify'                 => 'Changed which messages come to the contact address',
		/* changes */
		'patch:/v1/accounts/{user}'                     => 'Changed the account settings',
		'post:/v1/databases'                            => 'Created the database {name}',
		'post:/v1/databases/{name}/import'              => 'Started an import into the database {name}',
		'delete:/v1/databases/{name}/import'            => 'Stopped the import into the database {name}',
		'delete:/v1/databases/{name}'                   => 'Deleted the database {name}',
		'post:/v1/database-users/{user}/password'       => 'Changed the password of the database user {user}',
		'post:/v1/database-users'                       => 'Created the database user {name}',
		'patch:/v1/database-users/{user}'               => 'Changed the access of the database user {user}',
		'post:/v1/database-remote'                      => 'Allowed remote access to a database',
		'delete:/v1/database-remote'                    => 'Removed remote access to a database',
		'delete:/v1/database-users/{user}'              => 'Deleted the database user {user}',
		'post:/v1/mailboxes'                            => 'Created the mailbox {email}',
		'patch:/v1/mailboxes/{email}'                   => 'Changed the mailbox {email}',
		'delete:/v1/mailboxes/{email}'                  => 'Deleted the mailbox {email}',
		'post:/v1/forwarders'                           => 'Created the forwarder {email}',
		'patch:/v1/forwarders/{email}'                  => 'Changed the forwarder {email}',
		'delete:/v1/forwarders/{email}'                 => 'Deleted the forwarder {email}',
		'post:/v1/autoresponders'                       => 'Created an autoresponder for {email}',
		'patch:/v1/autoresponders/{email}'              => 'Changed the autoresponder of {email}',
		'delete:/v1/autoresponders/{email}'             => 'Deleted the autoresponder of {email}',
		'post:/v1/mailing-lists'                        => 'Created a mailing list',
		'patch:/v1/mailing-lists/{list}'                => 'Changed the settings of the mailing list {list}',
		'delete:/v1/mailing-lists/{list}'               => 'Deleted the mailing list {list}',
		'post:/v1/mailing-lists/{list}/members'         => 'Added members to the mailing list {list}',
		'patch:/v1/mailing-lists/{list}/members'        => 'Changed members of the mailing list {list}',
		'delete:/v1/mailing-lists/{list}/members'       => 'Removed members from the mailing list {list}',
		'patch:/v1/mailing-lists/{list}/members/{address}' => 'Changed the member {address} of the mailing list {list}',
		'post:/v1/mailing-lists/{list}/senders'         => 'Changed the sender lists of the mailing list {list}',
		'delete:/v1/mailing-lists/{list}/senders'       => 'Changed the sender lists of the mailing list {list}',
		'post:/v1/mailing-lists/{list}/held'            => 'Handled held messages of the mailing list {list}',
		'delete:/v1/mailing-lists/{list}/archive'       => 'Removed messages from the archive of the mailing list {list}',
		'post:/v1/mailboxes/{email}/filters'            => 'Added a filter to the mailbox {email}',
		'patch:/v1/mailboxes/{email}/filters/{n}'       => 'Changed a filter of the mailbox {email}',
		'delete:/v1/mailboxes/{email}/filters/{n}'      => 'Deleted a filter of the mailbox {email}',
		'post:/v1/domain-filters'                       => 'Added a filter for every mailbox of a domain',
		'patch:/v1/domain-filters/{id}'                 => 'Changed a filter for every mailbox of a domain',
		'delete:/v1/domain-filters/{id}'                => 'Deleted a filter for every mailbox of a domain',
		'patch:/v1/php/{domain}'                        => 'Changed the PHP of {domain}',
		'post:/v1/domains'                              => 'Added the site {domain}',
		'delete:/v1/domains/{domain}'                   => 'Removed the site {domain}',
		'post:/v1/domains/{domain}/mail'                => 'Turned email on for {domain}',
		'delete:/v1/domains/{domain}/mail'              => 'Turned email off for {domain}',
		'post:/v1/aliases'                              => 'Added the alias {alias}',
		'delete:/v1/aliases/{alias}'                    => 'Removed the alias {alias}',
		'post:/v1/redirects'                            => 'Added a redirect of {domain}',
		'delete:/v1/redirects/{domain}'                 => 'Removed a redirect of {domain}',
		'post:/v1/protected-dirs'                       => 'Protected a folder with a password',
		'patch:/v1/protected-dirs/{id}'                 => 'Changed the name of a protected folder',
		'delete:/v1/protected-dirs/{id}'                => 'Took the password protection off a folder',
		'post:/v1/protected-dirs/{id}/users'            => 'Added a user to a protected folder',
		'patch:/v1/protected-dirs/{id}/users/{user}'    => 'Changed the password of {user} for a protected folder',
		'delete:/v1/protected-dirs/{id}/users/{user}'   => 'Removed {user} from a protected folder',
		'post:/v1/maintenance/{domain}'                 => 'Put {domain} into maintenance mode',
		'delete:/v1/maintenance/{domain}'               => 'Took {domain} out of maintenance mode',
		'post:/v1/dns/{zone}/records'                   => 'Added a DNS record in {zone}',
		'patch:/v1/dns/{zone}/records'                  => 'Changed a DNS record in {zone}',
		'delete:/v1/dns/{zone}/records'                 => 'Removed a DNS record from {zone}',
		'post:/v1/cron'                                 => 'Added a cron job',
		'patch:/v1/cron/{id}'                           => 'Changed a cron job',
		'delete:/v1/cron/{id}'                          => 'Removed a cron job',
		'post:/v1/cron/{id}/run'                        => 'Ran a cron job',
		'post:/v1/ssh/keys'                             => 'Added an SSH key',
		'post:/v1/ssh/keys/fix'                         => 'Fixed the permissions of the SSH keys',
		'delete:/v1/ssh/keys/{id}'                      => 'Removed an SSH key',
		'post:/v1/backups/{id}/restore'                 => 'Restored from the backup of {id}',
		'delete:/v1/backup-restores/{job}'              => 'Threw away a restore preview',
		'post:/v1/ssl/{domain}'                         => 'Asked for a certificate for {domain}',
		'patch:/v1/spam'                                => 'Changed the spam settings',
		'post:/v1/mail-dns/{domain}/fix'                => 'Added the missing mail records of {domain}',
		'post:/v1/mail-provider/{domain}'               => 'Changed the mail provider of {domain}',
		'post:/v1/mail-provider/{domain}/spf'           => 'Changed the SPF record of {domain}',
		'post:/v1/mail-provider/{domain}/dmarc'         => 'Changed the DMARC record of {domain}',
		'post:/v1/files/content'                        => 'Saved the file {path}',
		'post:/v1/files'                                => 'Made {path}',
		'patch:/v1/files'                               => 'Renamed, moved or changed the permissions of {path}',
		'post:/v1/files/copy'                           => 'Copied {path}',
		'delete:/v1/files'                              => 'Deleted files',
		'post:/v1/files/compress'                       => 'Packed files into {name}',
		'post:/v1/files/extract'                        => 'Unpacked {path}',
		'post:/v1/resources/{account}/processes/{pid}/stop' => 'Stopped a process',
		'post:/v1/health/dismiss'                       => 'Hid a problem',
		'post:/v1/health/restore'                       => 'Showed a hidden problem again',
		'post:/v1/wordpress'                            => 'Installed WordPress',
		'post:/v1/wordpress/scan'                       => 'Looked for WordPress sites',
		'post:/v1/wordpress/{site}/login'               => 'Opened the WordPress dashboard',
		'post:/v1/wordpress/{site}/update'              => 'Updated WordPress',
		'post:/v1/wordpress/{site}/jobs'                => 'Started a WordPress update',
		'post:/v1/wordpress/{site}/plugins/{plugin}/{op}' => 'WordPress plugin {plugin}: {op}',
		'post:/v1/wordpress/{site}/purge-cache'         => 'Emptied the caches of a WordPress site',
		'post:/v1/wordpress/{site}/tools/{tool}'        => 'Changed a WordPress performance switch ({tool})',
		'post:/v1/wordpress/{site}/cache-rules'         => 'Changed the page cache rules of a WordPress site',
		'post:/v1/wordpress/{site}/auto'                => 'Changed the auto-updates of a WordPress site',
		'post:/v1/wordpress/{site}/copies'              => 'Started a copy of a WordPress site',
		'post:/v1/wordpress/{site}/access'              => 'Changed who may open a WordPress copy',
		'post:/v1/wordpress/{site}/push'                => 'Pushed a staging copy to its live site',
		'delete:/v1/wordpress/{site}'                   => 'Deleted a WordPress copy',
		'post:/v1/wordpress/{site}/security'            => 'Changed the security measures of a WordPress site',
		'post:/v1/installer/apps'                       => 'Installed {app}',
		'patch:/v1/installer/apps/{id}'                 => 'Changed the auto-updates of an installed app',
		'post:/v1/installer/apps/{id}/update'           => 'Started an update of an installed app',
		'delete:/v1/installer/apps/{id}'                => 'Removed an installed app',
		'post:/v1/installer/scan'                       => 'Looked for installed apps',
		'post:/v1/deployments/{id}/deploy'              => 'Deployed a site from Git',
		'post:/v1/deployments/{id}/rollback'            => 'Went back to an earlier release',
		'post:/v1/deployments'                          => 'Set up a Git deployment for {domain}',
		'patch:/v1/deployments/{id}'                    => 'Changed a Git deployment',
		'delete:/v1/deployments/{id}'                   => 'Stopped deploying a site from Git',
		'post:/v1/apps'                                 => 'Set up an app for {domain}',
		'patch:/v1/apps/{id}'                           => 'Changed an app',
		'delete:/v1/apps/{id}'                          => 'Removed an app',
		'patch:/v1/apps/{id}/env'                       => 'Changed the environment of an app',
		'post:/v1/apps/{id}/install'                    => 'Installed the packages of an app',
		'post:/v1/apps/{id}/{op}'                       => 'App: {op}',
		'post:/v1/ftp/users'                            => 'Added an FTP account',
		'patch:/v1/ftp/users/{login}'                   => 'Changed the password of the FTP account {login}',
		'delete:/v1/ftp/users/{login}'                  => 'Removed the FTP account {login}',
		'patch:/v1/waf'                                 => 'Changed the web application firewall',
		'post:/v1/waf/rules'                            => 'Added a web application firewall rule',
		'delete:/v1/waf/rules/{id}'                     => 'Removed a web application firewall rule',
		'change'                                        => 'Changed {what}',
	);
}

/* array(text, args, names of args the text uses) for a row. Args a text
   names but the row lacks become "-", so a message always formats. */
function activity_text(array $row) {
	$texts = activity_texts();
	$a = $row['args'];
	$k = $row['kind'];
	$w = (string)$row['what'];
	$key = '';
	$args = array();
	if ($k === 'view') {
		$key = 'view';
		$args['page'] = (string)($a['title'] ?? $w);
	} elseif ($k === 'change') {
		$sp = strpos($w, ' ');
		$key = $sp !== false ? strtolower(substr($w, 0, $sp)).':'.substr($w, $sp + 1) : '';
		if (!isset($texts[$key])) {
			$key = 'change';
			$args['what'] = $w;
		}
	} elseif ($k === 'open' && $w === 'phpmyadmin' && ($a['database'] ?? '') !== '') {
		$key = 'open:phpmyadmin_db';
	} elseif ($k === 'transfer' && $w === 'backup' && ($a['database'] ?? '') !== '') {
		$key = 'transfer:backup_db';
	} elseif ($k === 'signin' && strpos($w, 'passkey') === 0) {
		$key = 'signin:passkey';
	} elseif ($k === 'signin' && strpos($w, 'password + ') === 0) {
		$key = strpos($w, 'recovery') !== false ? 'signin:password_recovery' : 'signin:password_code';   // keys must stay ids (i18n)
	} else {
		$key = $k.':'.$w;
	}
	if (!$row['ok'] && isset($texts[$key.'_refused']))
		$key .= '_refused';          // a refused download: "Tried to download ..."
	if (!isset($texts[$key]))
		return array($k.': '.$w, array(), array());
	$text = $texts[$key];
	preg_match_all('/\{([a-z_]+)[,}]/', $text, $m);
	$used = array_unique($m[1]);
	foreach ($used as $n)
		if (!isset($args[$n]))
			$args[$n] = isset($a[$n]) && is_scalar($a[$n]) && (string)$a[$n] !== '' ? $a[$n] : ($n === 'n' ? 0 : '-');
	if (isset($args['n']))
		$args['n'] = (int)$args['n'];
	return array($text, $args, $used);
}

/* The rest of a row's args, for a detail line: "version=8.3, fields=...". */
function activity_detail(array $row, array $used) {
	$skip = array_flip(array_merge($used, array('title', 'account')));
	$out = array();
	foreach ($row['args'] as $k => $v)
		if (!isset($skip[$k]) && is_scalar($v) && (string)$v !== '' && !($row['kind'] === 'change' && $k === 'status' && $row['ok']))
			$out[] = $k.'='.(string)$v;
	return implode(', ', $out);
}

/* A row as plain English for 2087, 2085 and the CLI (2083 translates instead). */
function activity_english(array $row) {
	$text = $row['text'];
	$args = $row['text_args'];
	if (class_exists('MessageFormatter') && $args) {
		$s = MessageFormatter::formatMessage('en', $text, $args);
		if (is_string($s))
			return $s;
	}
	$repl = array();
	foreach ($args as $k => $v)
		$repl['{'.$k.'}'] = (string)$v;
	return strtr(preg_replace('/\{n, plural, one \{([^}]*)\} other \{([^}]*)\}\}/', '$2', $text), $repl);
}

/* Who did it, for 2087 and the CLI. */
function activity_actor_label($actor) {
	$actor = (string)$actor;
	if ($actor === '')
		return 'account';
	if ($actor === 'ai')
		return 'AI assistant (approved)';
	if (strpos($actor, 'reseller:') === 0)
		return 'reseller '.substr($actor, 9);
	return 'admin '.$actor;
}
