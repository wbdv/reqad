<?php
/*
 * App Installer on 2087 (templates/app-installer.php + dist/js/app-installer.js):
 * one AJAX action, ajax-installer, with op = what to do. JSON out, the result
 * arrays of app/functions/ (ok, message, warnings, error, data) - the same
 * functions as the account panel, the API and `reqad installer`:
 *   settings   on (1|0), apps_off[] (app ids)       installer_settings_set()
 *   refresh    id: read the version again          installer_refresh()
 *   update     id: start an update job             installer_update_start()
 *   job        id, job: how it goes                installer_job_get()
 *   auto       id, mode (off|minor|all)            installer_auto_set()
 *   plan       id: what Remove deletes and keeps   installer_remove_preview()
 *   remove     id, files, database, backups (1|0)  installer_remove()
 *   scan       (every account) apps already in the sites  installer_scan()
 *   site       app, domain: what the Install form needs for that site
 *              (its account, the version it gets or why not, defaults)  installer_install_options()
 *   install    app, domain, path, title, admin_user, admin_email,
 *              admin_password ('' = made up)       installer_install()
 * Site and install are the admin's: the switches (apps offered, the app
 * installer for accounts) do not apply (installer_offered()).
 * Included by modules/ajax.php (POST only, CSRF checked).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$ia_out = function (array $r) {
	echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
};
$P = $_POST;
$op = api_str($P, 'op', 20);
$id = api_str($P, 'id', 12);
if (!function_exists('installer_apps'))
	$ia_out(result_error('This Reqad has no app installer.'));
if (!in_array($op, array('settings', 'scan', 'site', 'install'), true) && !installer_get($id))
	$ia_out(result_error('That app is no longer in the list. Reload the page.'));
$by = 'admin:'.auth_user();

switch ($op) {
case 'settings':
	$off = isset($P['apps_off']) && is_array($P['apps_off']) ? array_values(array_filter($P['apps_off'], 'is_string')) : array();
	$on = isset($P['on']) ? api_bool($P, 'on') : null;
	$ia_out(installer_settings_set($on, isset($P['apps_form']) ? $off : null));

case 'refresh':
	$ia_out(installer_refresh($id));

case 'update':
	$ia_out(installer_update_start($id, $by));

case 'job':
	$j = installer_job_get(api_str($P, 'job', 12));
	if (!$j || (int)$j['install_id'] !== (int)$id)
		$ia_out(result_error('No such update of this app.'));
	if (in_array($j['status'], array('queued', 'running'), true)) {
		installer_job_latest($id);           // marks it failed when its unit is gone
		$j = installer_job_get($j['id']);
	}
	$ia_out(result_ok('', installer_job_public($j, true)));

case 'auto':
	$ia_out(installer_auto_set($id, api_str($P, 'mode', 10)));

case 'plan':
	$ia_out(installer_remove_preview($id));

case 'scan':
	global $db;
	/* every account's sites; what was added and what could not be, per account */
	@set_time_limit(900);
	$added = $skipped = $warn = $err = array();
	foreach (account_list($db) as $a) {
		$r = installer_scan($a['user']);
		if (!$r['ok']) {
			$err[] = $a['user'].': '.$r['error'];
			continue;
		}
		foreach ($r['data']['added'] as $x)
			$added[] = $x['name'].' '.$x['version'].' at '.$x['where'].' ('.$a['user'].')';
		foreach ($r['data']['skipped'] as $x)
			$skipped[] = $x['app'].' at '.$x['where'].' ('.$a['user'].'): '.$x['why'];
		$warn = array_merge($warn, $r['warnings']);
	}
	$msg = $added ? 'Found and added to the list: '.implode(', ', $added).'.' : 'No new app found in the accounts\' sites.';
	if ($skipped)
		$msg .= ' Not added: '.implode(' ', $skipped);
	$ia_out(result_ok($msg, array('added' => count($added), 'skipped' => count($skipped)), array_merge($warn, $err)));

case 'site':
case 'install':
	@set_time_limit(900);
	$domain = strtolower(api_str($P, 'domain', 255));
	$app = api_str($P, 'app', 40);
	$owner = $domain !== '' ? scope_domain_owner($domain) : '';
	if ($owner === '')
		$ia_out(result_error('No hosting account has the site '.$domain.'.'));
	if ($op === 'site') {
		$r = installer_install_options($owner, $app, true);
		if (!$r['ok'])
			$ia_out($r);
		$site = null;
		foreach ($r['data']['sites'] as $x)
			if ($x['domain'] === $domain)
				$site = $x;
		if (!$site)
			$ia_out(result_error($domain.' is not a site the app installer can use (an alias, or its folder is outside the home folder).'));
		$ia_out(result_ok('', array('account' => $owner, 'site' => $site, 'email' => $r['data']['email'],
		                            'password_min' => $r['data']['password_min'], 'password_max' => $r['data']['password_max'])));
	}
	$o = array();
	foreach (array('path', 'title', 'admin_user', 'admin_email') as $k)
		$o[$k] = api_str($P, $k, $k === 'title' ? 400 : 255);
	$o['domain'] = $domain;
	$o['admin_password'] = isset($P['admin_password']) && is_string($P['admin_password']) ? substr($P['admin_password'], 0, 256) : '';
	$r = installer_install($owner, $app, $o, true);
	if ($r['ok'])
		$r['data']['hint'] = installer_admin_hint($r['data']['admin_user'], $app);
	$ia_out($r);

case 'remove':
	$o = array();
	foreach (array('files', 'database', 'backups') as $k)
		if (isset($P[$k]))
			$o[$k] = (bool)api_bool($P, $k);
	@set_time_limit(900);
	$ia_out(installer_remove($id, $o));
}
$ia_out(result_error('Unknown request.'));
