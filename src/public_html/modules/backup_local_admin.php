<?php
/*
 * Backup > Local backup on 2087 (templates/backup-local.php +
 * dist/js/backup-local.js): one AJAX action, ajax-backup-local, with op =
 * what to do. JSON out, the result arrays of app/functions/ (ok, message,
 * warnings, error, data):
 *   jobs      every account's latest backup / whole-account restore, the
 *             restores of parts from local archives, and the archives being
 *             moved to another folder                          backup_local_jobs()
 *   folder    dir, move (1 = move the archives there too): keep the backups in
 *             another folder - `sudo reqad backup folder` (it checks folders
 *             the panel cannot read and makes / chowns the folder)
 *                                                            backup_local_dir_set()
 *   detail    file: what the archive holds                   backup_local_detail()
 *   create    account, parts[] (website|email|databases), full (1 = no exclusions)
 *                                                            backup_local_start()
 *   delete    file                                           backup_local_delete()
 *   restore   file, kind: account (a deleted account made again)
 *                                                            backup_local_restore_account()
 *             | files (target = folder in the home, '' = all of it; mode missing|overwrite|replace)
 *             | database (target; mode some + tables[] | replace | new + name)
 *             preview (1 = a dry run; database mode some without tables lists
 *             the backup's tables and foreign keys), from (that preview's id)
 *                                                            backup_restore_start()
 *   restore-job   id: one restore or preview, with its details  backup_restore_public()
 *   restore-drop  id: throw a preview's copy away           backup_restore_discard()
 *             | email (target = mailbox; mode missing|replace)
 *                                                            backup_restore_start()
 * Included by modules/ajax.php (POST only, CSRF checked; feature backup).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$bl_out = function (array $r) {
	echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
};
$P = $_POST;
$op = api_str($P, 'op', 20);
$file = api_str($P, 'file', 80);
$by = 'admin:'.auth_user();

switch ($op) {
case 'jobs':
	$bl_out(result_ok('', array('jobs' => backup_local_jobs(), 'restores' => backup_local_part_restores(), 'move' => backup_local_job_get('_move'))));

case 'folder':
	$dir = api_str($P, 'dir', 220);
	if (!backup_local_dir_valid(rtrim(preg_replace('#/{2,}#', '/', trim($dir)), '/')))
		$bl_out(result_error('Give a full path, like /backup: letters, digits, dots, dashes and underscores between the slashes.'));
	$out = (string)shell_exec('sudo -n '._PATH.'/bin/reqad backup folder '.escapeshellarg($dir).(api_bool($P, 'move') ? ' --move' : '').' --by='.escapeshellarg($by).' --json 2>/dev/null');
	$r = json_decode($out, true);
	if (!is_array($r) || !isset($r['ok']))
		$bl_out(result_error('The folder could not be changed: the command gave no answer.'));
	$bl_out($r);

case 'detail':
	$bl_out(backup_local_detail($file));

case 'create':
	$parts = isset($P['parts']) && is_array($P['parts']) ? array_values(array_filter($P['parts'], 'is_string')) : array();
	$bl_out(backup_local_start(api_str($P, 'account', 32), $parts, !api_bool($P, 'full'), $by));

case 'delete':
	$bl_out(backup_local_delete($file));

case 'restore':
	$kind = api_str($P, 'kind', 10);
	if ($kind === 'account')
		$bl_out(backup_local_restore_account($file, $by));
	if ($kind === 'replace') {
		/* delete the account, then make it again: its name typed to confirm */
		$r = backup_local_find($file);
		if (!$r)
			$bl_out(result_error('That backup is no longer there. Reload the page.'));
		if (api_str($P, 'confirm', 64) !== $r['account'])
			$bl_out(result_error("Type the account's name, {$r['account']}, to confirm."));
		$bl_out(backup_local_restore_account($file, $by, true));
	}
	$r = backup_local_find($file);
	if (!$r)
		$bl_out(result_error('That backup is no longer there. Reload the page.'));
	if (!$r['exists'])
		$bl_out(result_error("{$r['account']} is not on this server: restore the whole account first."));
	$tables = isset($P['tables']) && is_array($P['tables']) ? array_values(array_filter($P['tables'], 'is_string')) : array();
	$bl_out(backup_restore_start($r['account'], $r['id'], array('kind' => $kind, 'target' => api_str($P, 'target', 1000),
	                             'mode' => api_str($P, 'mode', 12), 'name' => api_str($P, 'name', 64), 'tables' => $tables,
	                             'preview' => api_bool($P, 'preview') === true, 'from' => (int)($P['from'] ?? 0)), $by));

case 'restore-job':
	$j = backup_restore_get((int)($P['id'] ?? 0));
	if (!$j)
		$bl_out(result_error('There is no such restore.'));
	$bl_out(result_ok('', array('restore' => backup_restore_public($j, false, true))));

case 'restore-drop':
	$bl_out(backup_restore_discard((int)($P['id'] ?? 0)));
}
$bl_out(result_error('Unknown request.'));
