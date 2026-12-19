<?php
/*
 * Local backup pane of /backup/ - included from templates/backup.php.
 * The archives in backup_local_dir() (app/functions/backup_local.php;
 * /usr/local/reqad/backup unless Change chose another folder: op folder),
 * newest first; what each holds is read by the page after it shows (op
 * detail: the archive's front, cached a day). Back up, Restore and Delete are
 * POST action=ajax-backup-local op=... (modules/backup_local_admin.php);
 * backups and whole-account restores run as systemd units, so the list of
 * jobs above the archives follows them (op jobs, every 4 s while one runs).
 * Script: dist/js/backup-local.js.
 */

$bl_rows = backup_local_all();
$bl_root = isset($ini['root_access']) ? (int)$ini['root_access'] : 1;
$bl_dir = backup_local_dir();
$bl_dir_error = backup_local_dir_error();
$bl_free = @disk_free_space($bl_dir);
$bl_size = function ($b) {
	return $b >= 1073741824 ? round($b / 1073741824, 1).' GB' : ($b >= 1048576 ? round($b / 1048576, 1).' MB' : max(1, round($b / 1024)).' KB');
};
$bl_used = array_sum(array_column($bl_rows, 'bytes'));
$bl_accounts = array();
$res = $db->query('SELECT user, domain FROM accounts ORDER BY domain');
while ($res && ($r = $res->fetchArray(SQLITE3_ASSOC)))
	$bl_accounts[] = $r;
$bl_state = array('jobs' => backup_local_jobs(), 'restores' => backup_local_part_restores(), 'move' => backup_local_job_get('_move'));
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
?>
<style>
	#bl-table td { vertical-align: middle; }
	#bl-table .bl-parts .badge { margin-right: 4px; }
	#bl-info-body dl { display: grid; grid-template-columns: 150px 1fr; gap: 12px 12px; margin: 0; }
	#bl-info-body dt { font-weight: 500; color: #626976; }
	#bl-info-body dd { margin: 0; word-break: break-all; }
	#bl-info-body dd .badge { margin-right: 4px; }
	#bl-info-body h4 { margin: 20px 0 8px; }
	#bl-info-body .bl-list { max-height: 240px; overflow: auto; }
	#bl-restore-confirm .bl-sum { border: 1px solid #e6e8ec; border-radius: 6px; padding: 12px 14px; margin-bottom: 12px; }
	#bl-restore-confirm .bl-sum dt { font-weight: 600; }
	#bl-restore-confirm .bl-sum dd { margin-bottom: 6px; }
	#bl-jobs .bl-job { display: flex; align-items: flex-start; gap: 12px; padding: 10px 14px; border-bottom: 1px solid #eef0f3; }
	#bl-jobs .bl-job:last-child { border-bottom: 0; }
	#bl-jobs .bl-job .bl-what { flex: 1; min-width: 0; }
	#bl-jobs .bl-job .bl-msg { font-size: 90%; word-break: break-word; }
	#bl-restore-body .bl-opt { margin-bottom: 14px; }
	#bl-restore-body .bl-opt label, #bl-restore-body .bl-opt .form-check-input { cursor: pointer; }
	#bl-restore-body .bl-opt .bl-sub { margin: 10px 0 0 26px; display: none; }
	#bl-restore-body .bl-opt.active .bl-sub { display: block; }
	#bl-tbl-list { max-height: 260px; overflow: auto; padding: 4px 10px; }
	#bl-tbl-list .bl-tbl { display: flex; align-items: center; margin: 0; padding: 5px 0 5px 1.75rem; cursor: pointer; }
	#bl-tbl-list .bl-tbl[hidden] { display: none; }
	#bl-tbl-list .bl-tbl + .bl-tbl { border-top: 1px solid #f0f2f5; }
	#bl-tbl-list .bl-tbl .form-check-label { cursor: pointer; }
	#bl-tbl-warn ul { margin-top: 4px; }
	#bl-toasts { position: fixed; top: 70px; right: 20px; z-index: 2000; width: 420px; max-width: calc(100vw - 40px); display: flex; flex-direction: column; gap: 8px; }
	#bl-toasts .alert { margin: 0; box-shadow: 0 6px 22px rgba(0,0,0,.12); background: #fff; }
</style>
<div id="bl-toasts"></div>

<div class="d-flex flex-wrap align-items-center gap-3 mb-3 text-muted" style="font-size:90%;">
	<div>Archives in <code><?=$h($bl_dir);?></code> on this server:
		<?=count($bl_rows);?> (<?=$bl_size($bl_used);?>)<?php if ($bl_free !== false && !$bl_dir_error) { ?>, <?=$bl_size($bl_free);?> free<?php } ?>.
		<a href="#" id="bl-folder-btn" class="ms-1">Change folder</a></div>
	<?php if (count($bl_rows) > 8) { ?>
	<div class="ms-auto"><input type="search" class="form-control form-control-sm" id="bl-q" placeholder="Find an account or domain" style="width:260px;"></div>
	<?php } ?>
</div>

<div class="card mb-3" id="bl-jobs-card" style="display:none;">
	<div class="card-header py-2"><h3 class="card-title" style="font-size:14px;">Backups and restores</h3></div>
	<div id="bl-jobs" data-state="<?=$h(json_encode($bl_state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));?>"></div>
</div>

<?php if ($bl_dir_error) { ?>
	<div class="alert alert-danger" role="alert"><div class="text"><?=$h($bl_dir_error);?></div></div>
<?php } ?>

<?php if (!$bl_rows) { ?>
	<div class="alert alert-info" role="alert" style="background:#EEF0FF;">
		<div class="text">There are no backups on this server yet. <a href="#" class="bl-new">Back up an account</a> to make one.
		An archive made elsewhere (<code>backup_&lt;user&gt;_&lt;YYYY-MM-DD_HHMM&gt;.tar.gz</code>) shows here once it is copied into
		<code><?=$h($bl_dir);?></code>, owned by <code>reqad</code>.</div>
	</div>
<?php } else { ?>
	<div class="card">
		<div class="table-responsive">
			<table class="table table-vcenter card-table" id="bl-table">
				<thead>
					<tr>
						<th style="background-color:#DEF;">Account</th>
						<th style="background-color:#DEF;">Made</th>
						<th style="background-color:#DEF;" class="text-end">Size</th>
						<th style="background-color:#DEF;">Holds</th>
						<th style="background-color:#DEF;" class="w-1"></th>
					</tr>
				</thead>
				<tbody>
<?php foreach ($bl_rows as $r) { ?>
					<tr data-file="<?=$h($r['file']);?>" data-account="<?=$h($r['account']);?>" data-exists="<?=$r['exists'] ? 1 : 0;?>"
					    data-k="<?=$h(strtolower($r['account'].' '.$r['domain']));?>">
						<td>
							<b><?=$h($r['account']);?></b>
							<span class="text-muted bl-domain ms-1"><?=$h($r['domain']);?></span>
							<?php if (!$r['exists']) { ?><span class="badge bg-orange-lt ms-1" title="This account is not on the server now: Restore makes it again.">not on this server</span><?php } ?>
							<div class="text-muted" style="font-size:85%;"><?=$h($r['file']);?></div>
						</td>
						<td class="text-nowrap"><?=$h($r['date'].' '.$r['time']);?></td>
						<td class="text-end text-nowrap"><?=$bl_size($r['bytes']);?></td>
						<td class="bl-parts"><span class="text-muted">&hellip;</span></td>
						<td>
							<div class="btn-list flex-nowrap">
								<a href="#" class="btn btn-white btn-sm bl-info" title="What this backup holds">
									<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3 12a9 9 0 1 0 18 0a9 9 0 0 0 -18 0" /><path d="M12 9h.01" /><path d="M11 12h1v4h1" /></svg>
									Details</a>
								<?php if ($bl_root) { ?>
								<a href="/backup/?tab=local&amp;download=<?=rawurlencode($r['file']);?>" class="btn btn-white btn-sm" title="Download the archive. It holds the account's password hashes, keys and certificates: keep it safe.">
									<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2 -2v-2" /><path d="M7 11l5 5l5 -5" /><path d="M12 4l0 12" /></svg>
									Download</a>
								<?php } else { ?>
								<span class="btn btn-white btn-sm disabled" title="Downloading backups is disabled (root_access=0 in server-software.ini).">Download</span>
								<?php } ?>
								<a href="#" class="btn btn-white btn-sm bl-restore">
									<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3.06 13a9 9 0 1 0 .49 -4.087" /><path d="M3 4.001v5h5" /></svg>
									Restore</a>
								<a href="#" class="btn btn-white btn-sm bl-delete" title="Delete this archive">
									<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon m-0"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg></a>
							</div>
						</td>
					</tr>
<?php } ?>
				</tbody>
			</table>
		</div>
	</div>
	<div class="text-muted mt-2" id="bl-none-found" style="display:none;">No backup of that account or domain.</div>
<?php } ?>

<div id="bl-modals">
	<!-- Back up an account -->
	<div class="modal modal-blur fade" id="bl-new" tabindex="-1" role="dialog" aria-hidden="true">
		<div class="modal-dialog modal-lg" role="document">
			<form class="modal-content" id="bl-new-form" novalidate>
				<div class="modal-header">
					<h5 class="modal-title">Back up an account</h5>
					<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body">
					<div class="mb-3">
						<label class="form-label" for="bl-account">Account</label>
						<select class="form-select" id="bl-account" required>
							<option value="">Choose an account &hellip;</option>
<?php foreach ($bl_accounts as $a) { ?>
							<option value="<?=$h($a['user']);?>"><?=$h($a['domain'].' - '.$a['user']);?></option>
<?php } ?>
						</select>
						<div class="invalid-feedback">Choose the account to back up.</div>
					</div>
					<div class="mb-2">
						<label class="form-check">
							<input class="form-check-input bl-part" type="checkbox" value="website" checked>
							<span class="form-check-label">Website</span>
							<span class="form-check-description">the home folder without mail, the sites' web and PHP settings, certificates, cron jobs, DNS zone, and the user itself (needed to make a deleted account again)</span>
						</label>
					</div>
					<div class="mb-2">
						<label class="form-check">
							<input class="form-check-input bl-part" type="checkbox" value="email" checked>
							<span class="form-check-label">Email</span>
							<span class="form-check-description">mailboxes, forwarders, autoresponders, filters, DKIM keys, mailing lists, mail DNS records</span>
						</label>
					</div>
					<div class="mb-2">
						<label class="form-check">
							<input class="form-check-input bl-part" type="checkbox" value="databases" checked>
							<span class="form-check-label">Databases</span>
							<span class="form-check-description">a dump of each database with its users and their privileges</span>
						</label>
					</div>
					<div class="text-danger mb-2" id="bl-parts-err" style="display:none;">Choose at least one part.</div>
					<div class="mb-1">
						<label class="form-check">
							<input class="form-check-input" type="checkbox" id="bl-full">
							<span class="form-check-label">Ignore exclusions (full copy)</span>
							<span class="form-check-description">also what the <a href="/backup/?tab=exclude">Exclusions</a> rules and <code>.nobackup</code> markers leave out; file systems mounted inside the home folder stay out while that is switched on there</span>
						</label>
					</div>
					<div class="text-muted mt-3" style="font-size:90%;">The backup runs in the background; this page shows when it is done.
						A restore of a deleted account needs the Website part.</div>
				</div>
				<div class="modal-footer">
					<a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</a>
					<button type="submit" class="btn btn-primary" id="bl-new-go">Back up</button>
				</div>
			</form>
		</div>
	</div>

	<!-- Change folder -->
	<div class="modal modal-blur fade" id="bl-folder" tabindex="-1" role="dialog" aria-hidden="true">
		<div class="modal-dialog" role="document">
			<form class="modal-content" id="bl-folder-form" novalidate>
				<div class="modal-header">
					<h5 class="modal-title">Where backups are kept</h5>
					<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body">
					<div class="mb-3">
						<label class="form-label" for="bl-folder-dir">Folder</label>
						<input type="text" class="form-control" id="bl-folder-dir" value="<?=$h($bl_dir);?>" data-now="<?=$h($bl_dir);?>"
						       placeholder="/backup" autocomplete="off" spellcheck="false" maxlength="200">
						<div class="invalid-feedback" id="bl-folder-err"></div>
						<small class="form-hint">A full path, like <code>/backup</code> - a disk of its own mounted there keeps backups from filling up the system's disk.
							It is made when missing; a folder that is there already must be empty (or hold only backups).
							Not in a system folder, a home folder or the panel's own folder (<code><?=$h(BACKUP_LOCAL_DIR);?></code> itself is fine).
							Should the disk not be mounted one day, no backup is written there until it is back.</small>
					</div>
<?php if ($bl_rows) { ?>
					<label class="form-check">
						<input class="form-check-input" type="checkbox" id="bl-folder-move" checked>
						<span class="form-check-label">Move the <?=count($bl_rows);?> archive<?=count($bl_rows) === 1 ? '' : 's';?> (<?=$bl_size($bl_used);?>) there</span>
						<span class="form-check-description">in the background, one at a time; else they stay in <code><?=$h($bl_dir);?></code> and are not listed any more</span>
					</label>
<?php } ?>
				</div>
				<div class="modal-footer">
					<a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</a>
					<button type="submit" class="btn btn-primary" id="bl-folder-go">Use this folder</button>
				</div>
			</form>
		</div>
	</div>

	<!-- Details of one backup -->
	<div class="modal modal-blur fade" id="bl-info" tabindex="-1" role="dialog" aria-hidden="true">
		<div class="modal-dialog modal-lg" role="document">
			<div class="modal-content">
				<div class="modal-header">
					<h5 class="modal-title">Backup of <span id="bl-info-title"></span></h5>
					<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body" id="bl-info-body"></div>
				<div class="modal-footer">
					<a href="#" class="btn btn-link link-secondary me-auto" data-bs-dismiss="modal">Close</a>
					<?php if ($bl_root) { ?><a href="#" class="btn btn-white" id="bl-info-dl">Download</a><?php } ?>
					<button type="button" class="btn btn-primary" id="bl-info-restore">Restore</button>
				</div>
			</div>
		</div>
	</div>

	<!-- Restore -->
	<div class="modal modal-blur fade" id="bl-restore" tabindex="-1" role="dialog" aria-hidden="true">
		<div class="modal-dialog modal-lg" role="document">
			<form class="modal-content" id="bl-restore-form" novalidate>
				<div class="modal-header">
					<h5 class="modal-title">Restore from <span id="bl-restore-title"></span></h5>
					<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body" id="bl-restore-body"></div>
				<!-- the second step: what will happen, before anything starts -->
				<div class="modal-body" id="bl-restore-confirm" style="display:none;"></div>
				<div class="modal-footer">
					<a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</a>
					<button type="button" class="btn btn-white" id="bl-restore-back" style="display:none;">Back</button>
					<button type="submit" class="btn btn-primary" id="bl-restore-go" disabled>Restore</button>
				</div>
			</form>
		</div>
	</div>

	<!-- Delete -->
	<div class="modal modal-blur fade" id="bl-delete" tabindex="-1" role="dialog" aria-hidden="true">
		<div class="modal-dialog modal-sm modal-dialog-centered" role="document">
			<div class="modal-content">
				<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
				<div class="modal-status bg-danger"></div>
				<div class="modal-body text-center py-4">
					<h3>Delete this backup?</h3>
					<div class="text-muted" id="bl-delete-file" style="word-break:break-all;"></div>
				</div>
				<div class="modal-footer">
					<div class="w-100"><div class="row">
						<div class="col"><a href="#" class="btn btn-white w-100" data-bs-dismiss="modal">Cancel</a></div>
						<div class="col"><button type="button" class="btn btn-danger w-100" id="bl-delete-go">Delete</button></div>
					</div></div>
				</div>
			</div>
		</div>
	</div>
</div>
