<?php
/*
 * WP Toolkit site page, Update tab (templates/wp-site.php): one AJAX action,
 * ajax-wp-update, with op = what to do. JSON out, the result arrays of
 * app/functions/wordpress.php - the same functions as the account panel's
 * WordPress Toolkit > Updates, the API (/v1/wordpress/{site}[/jobs]) and
 * `reqad wordpress`:
 *   info    site, refresh (1|0): versions and available updates, read live
 *           with wp-cli (refresh asks wordpress.org first) + the site's
 *           newest update job                        wordpress_info()
 *   start   site, steps[] ({what: core|plugins|themes, items[]}): start a
 *           background update (database saved first)  wordpress_job_start()
 *   job     site, job: how a running update goes    wordpress_job_get()
 * Included by modules/ajax.php (POST only, CSRF checked).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$wu_out = function (array $r) {
	echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
};
$P = $_POST;
$op = api_str($P, 'op', 10);
$row = wp_site_row($db, api_str($P, 'site', 12));
if (!$row)
	$wu_out(result_error('Unknown WordPress site. Reload the page.'));

switch ($op) {
case 'info':
	$r = wordpress_info($row, (bool)api_bool($P, 'refresh'));
	$j = wordpress_job_latest($row['id']);
	if ($r['ok'])
		$r['data']['job'] = $j ? wordpress_job_public($j, true) : null;
	else
		$r['data'] = (array)($r['data'] ?? array()) + array('job' => $j ? wordpress_job_public($j, true) : null);
	$wu_out($r);

case 'start':
	$steps = array();
	foreach ((isset($P['steps']) && is_array($P['steps']) ? $P['steps'] : array()) as $st)
		if (is_array($st))
			$steps[] = array((string)($st['what'] ?? ''), isset($st['items']) && is_array($st['items']) ? $st['items'] : array());
	error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." wp-update user=".$row['user']
	         ." site=".$row['domain'].($row['path'] !== '' ? '/'.$row['path'] : '')." ".substr(json_encode($steps), 0, 500)."\n", 3, '../log/route_log');
	$wu_out(wordpress_job_start($row, $steps, 'admin:'.auth_user()));

case 'job':
	$jid = api_str($P, 'job', 12);
	$j = ctype_digit($jid) ? wordpress_job_get($jid) : null;
	if (!$j || (int)$j['site_id'] !== (int)$row['id'])
		$wu_out(result_error('No such update of this site.'));
	if (in_array($j['status'], array('queued', 'running'), true)) {
		wordpress_job_latest($row['id'], '');   // marks it failed when its unit is gone
		$j = wordpress_job_get($j['id']);
	}
	$wu_out(result_ok('', wordpress_job_public($j, true)));
}
$wu_out(result_error('Unknown request.'));
