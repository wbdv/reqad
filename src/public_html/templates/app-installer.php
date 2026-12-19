<?php
	/* App Installer: every account's apps from the app installer (Joomla,
	   Drupal, Nextcloud - app/functions/installer*.php), with Check version,
	   Update, Auto-updates and Remove as in the account panel, and the
	   switch of the apps it offers (the app installer itself is turned on and
	   off in Account panel > Features, or `reqad installer settings`). The
	   page's script is dist/js/app-installer.js; its requests are POST
	   action=ajax-installer (modules/installer_admin.php). */
	$ia_ok = function_exists('installer_apps');
	$ia_rows = $ia_ok ? installer_list() : array();
	$ia_cat = $ia_ok ? installer_catalog_list() : array();
	$ia_on = $ia_ok && installer_enabled();
	$ia_apfeat = function_exists('ap_switches');   // the switch is in Account panel > Features
	$ia_count = array();
	$ia_checked = 0;
	foreach ($ia_ok ? installer_rows() : array() as $r) {
		$ia_count[$r['app']] = ($ia_count[$r['app']] ?? 0) + 1;
		$ia_checked = max($ia_checked, (int)($r['checked'] ?? 0));
	}
	$ia_updates = count(array_filter($ia_rows, function ($r) { return $r['update']; }));
	$ia_panel = function_exists('ap_ticket') && function_exists('ap_account_map');
	$ia_map = $ia_panel ? ap_account_map() : array();
	$ia_open = function ($user) use ($ia_panel, $ia_map) {
		$a = $ia_map[$user] ?? null;
		if (!$ia_panel || ($a && $a['status'] !== 'active'))
			return '';
		return '<form method="post" action="/" target="_blank" class="d-inline-block"><input type="hidden" name="action" value="account-panel-open">'
			.'<input type="hidden" name="user" value="'.h($user).'"><input type="hidden" name="to" value="/software/installed/">'
			.'<button type="submit" class="btn btn-sm btn-white" title="Installed apps in the account panel of '.h($user).'">Panel</button></form>';
	};
	$ia_when = function ($ts) { return $ts ? date(date('Y-m-d', $ts) === date('Y-m-d') ? 'H:i' : 'Y-m-d', $ts) : ''; };
	/* the Install form: every site, by account (suspended accounts left out), and what it needs of each app */
	$ia_sites = array();
	if ($ia_ok) {
		foreach (account_list($db) as $a)
			if ($a['status'] === 'active' || $a['status'] === '')
				$ia_sites[$a['user']] = array(strtolower($a['domain']));
		$ia_addons = addon_domain_list($ini);
		ksort($ia_addons);
		foreach ($ia_addons as $d => $x)
			if (isset($ia_sites[$x['user']]) && !in_array(strtolower($d), $ia_sites[$x['user']], true))
				$ia_sites[$x['user']][] = strtolower($d);
	}
	$ia_form = array();
	foreach ($ia_cat as $a) {
		$d = installer_app($a['id']);
		$ia_form[$a['id']] = array('name' => $a['name'], 'version' => $a['version'], 'where' => $a['where'], 'login' => $a['login'],
		                           'user_len' => $d['user_len'] ?: null, 'logo' => $a['logo'], 'offered' => $a['offered']);
	}
	$ia_js = '/dist/js/app-installer.js?v='.@filemtime(__DIR__.'/../dist/js/app-installer.js');
	include('templates/header.php');
?>
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <div class="page-pretitle">Apps</div>
                <h2 class="page-title">App Installer</h2>
              </div>
              <div class="col-auto ms-auto d-print-none">
                <div class="btn-list flex-column flex-sm-row">
                  <button type="button" class="btn btn-primary ia-inst" data-app=""<?=$ia_sites ? '' : ' disabled title="There is no hosting account yet"'?>>
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    Install an app
                  </button>
                  <button type="button" class="btn btn-white" id="ia-scan" title="Look in every account's sites for apps the app installer knows, installed by hand or moved here from another panel, and add them to this list">
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M20 11a8.1 8.1 0 0 0 -15.5 -2m-.5 -4v4h4" /><path d="M4 13a8.1 8.1 0 0 0 15.5 2m.5 4v-4h-4" /></svg>
                    Find apps
                  </button>
                </div>
              </div>
            </div>
        </div>

<?php msg_render(); ?>

<style>
	#ia-page .table td, #ia-page .table th { vertical-align: middle; }
	#ia-page .set-row { padding: 1.1rem 0; border-top: 1px solid rgba(98,105,118,.16); }
	#ia-page .set-row:first-child { border-top: 0; padding-top: 0; }
	#ia-page .set-label { font-weight: 600; padding-top: 2px; }
	#ia-page .set-hint { display: block; color: #656d77; font-size: 90%; margin-top: 4px; font-weight: 400; }
	#ia-page .ia-logo { width: 28px; height: 28px; object-fit: contain; flex: none; }
	#ia-page .ia-app { display: flex; gap: 10px; align-items: center; }
	#ia-page .ia-apps { display: grid; gap: 10px; }
	#ia-page .ia-apps .ia-app { justify-content: space-between; padding: 8px 12px; border: 1px solid rgba(98,105,118,.16); border-radius: 6px; }
	#ia-page .ia-apps .ia-app > div:first-child { display: flex; gap: 10px; align-items: center; }
	#ia-page .ia-sub { color: #656d77; font-size: 85%; }
	#ia-page .ia-why { color: #656d77; font-size: 85%; max-width: 260px; }
	#ia-page .ia-job { margin-top: 6px; font-size: 85%; padding: 6px 9px; border-radius: 5px; border: 1px solid rgba(98,105,118,.2); max-width: 340px; }
	#ia-page .ia-job.ok { background: rgba(47,179,68,.08); border-color: rgba(47,179,68,.35); }
	#ia-page .ia-job.warn { background: rgba(247,103,7,.08); border-color: rgba(247,103,7,.35); }
	#ia-page .ia-job.bad { background: rgba(214,57,57,.08); border-color: rgba(214,57,57,.35); }
	#ia-page .ia-job.run { background: rgba(32,107,196,.06); border-color: rgba(32,107,196,.3); }
	#ia-page .ia-upd-info { font-size: 14px; color: #656d77; }
	#ia-page .ia-upd-info p { margin-bottom: .5rem; }
	#ia-page .ia-upd-info .set-label { color: var(--tblr-body-color, #1d273b); }
	#ia-page .ia-job-out { padding: 0; margin-left: 6px; white-space: nowrap; font-size: inherit; vertical-align: baseline; }
	#ia-m-out pre { white-space: pre-wrap; font-size: 12px; max-height: 60vh; overflow: auto; margin: 0; }
	#ia-page tr[hidden] { display: none; }
	#ia-page .ia-acts { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: nowrap; white-space: nowrap; }
	#ia-m-inst .ia-logo { width: 34px; height: 34px; object-fit: contain; flex: none; }
	#ia-m-inst .masked { -webkit-text-security: disc; }
	#ia-m-inst .ia-site-st { font-size: 85%; margin-top: 5px; }
	#ia-m-inst .ia-done dt { font-weight: 600; }
	#ia-m-inst .ia-done dd { margin-bottom: .4rem; word-break: break-all; }
	#ia-toasts { position: fixed; right: 18px; bottom: 18px; z-index: 2000; display: flex; flex-direction: column; gap: 8px; max-width: 460px; }
	#ia-toasts .alert { margin: 0; box-shadow: 0 6px 22px rgba(0,0,0,.12); background: #fff; }
</style>

<div id="ia-page">
<?php if (!$ia_ok): ?>
	<div class="alert alert-warning">This Reqad has no app installer.</div>
<?php else: ?>
<?php if (!$ia_on): ?>
	<div class="alert alert-info">The app installer is off for accounts: they cannot install new apps (the apps they have keep their updates).
		<?=$ia_apfeat ? 'Turn it on in <a href="/account-panel/">Account panel</a> &gt; Features.' : 'Turn it on with <code>reqad installer settings --accounts=on</code>.'?></div>
<?php endif; ?>
	<div class="card mb-3">
	<div class="card-body">
		<div class="row set-row">
			<div class="col-md-3 set-label">Apps offered
				<span class="set-hint">Accounts cannot install an app switched off (you still can, with Install); the installs already there stay. Each version comes from the catalog, checked against its SHA-256 before it is used.</span>
			</div>
			<div class="col-md-9">
				<div class="ia-apps" id="ia-apps">
<?php foreach ($ia_cat as $a): $n = (int)($ia_count[$a['id']] ?? 0); ?>
					<div class="ia-app">
						<div>
							<?php if ($a['logo'] !== ''): ?><img class="ia-logo" src="<?=h($a['logo'])?>" alt=""><?php endif; ?>
							<div><b><?=h($a['name'])?> <?=h($a['version'])?></b>
								<div class="ia-sub"><?=h($a['released'] !== '' ? 'released '.$a['released'].', ' : '')?>PHP <?=h($a['php_min'] !== '' ? $a['php_min'].($a['php_max'] !== '' ? ' to '.$a['php_max'] : ' or newer') : 'any')?><?=$a['php_rec'] !== '' ? h(', '.$a['php_rec'].' recommended') : ''?>
									&middot; <?=$n === 0 ? 'not installed' : ($n === 1 ? 'installed once' : 'installed '.$n.' times')?><?=$a['where'] === 'root' ? ' &middot; a site of its own' : ''?></div></div>
						</div>
						<div class="d-flex gap-3 align-items-center">
						<button type="button" class="btn btn-sm btn-white ia-inst" data-app="<?=h($a['id'])?>"<?=$ia_sites ? '' : ' disabled'?>>Install</button>
						<label class="form-check form-switch mb-0" title="Offer <?=h($a['name'])?> to accounts">
							<input class="form-check-input ia-offer" type="checkbox" value="<?=h($a['id'])?>"<?=$a['offered'] ? ' checked' : ''?>>
						</label>
						</div>
					</div>
<?php endforeach; ?>
				</div>
			</div>
		</div>
		<div class="set-row ia-upd-info">
			<div class="set-label mb-1">Updates</div>
			<p>Before an update, an app's files go to ~/app-backups of its account and its database is saved; when the update fails or its home page breaks, both are put back.</p>
			<p>Each app's version is read again once a day (04:40), when its auto-updates run, one after another.
				<?=$ia_checked ? 'Last check: '.h(date('Y-m-d H:i', $ia_checked)).'.' : 'Not checked yet.'?>
				Auto-updates are off until the account (or you, below) turns them on; after 3 failures in a row they stop.</p>
			<p class="mb-0">Command line: <code>reqad installer list|update|auto|remove|check|settings</code>.</p>
		</div>
	</div>
	</div>

	<div class="card mb-3">
		<div class="card-header">
			<h3 class="card-title">Installed apps <span class="text-muted ms-1"><?=count($ia_rows)?></span></h3>
			<div class="card-actions d-flex gap-2 align-items-center">
<?php if ($ia_updates): ?>
				<label class="form-check mb-0"><input class="form-check-input" type="checkbox" id="ia-only-upd"> <span class="form-check-label"><?=$ia_updates?> with an update</span></label>
<?php endif; ?>
<?php if ($ia_rows): ?>
				<input type="search" class="form-control form-control-sm" id="ia-q" placeholder="Find an app, site or account" autocomplete="off" style="width:240px">
<?php endif; ?>
			</div>
		</div>
<?php if (!$ia_rows): ?>
		<div class="card-body text-muted">No apps installed yet. Install one with <b>Install an app</b>, or accounts install them in their panel (Software &gt; App installer); the command line can too: <code>reqad installer install &lt;app&gt; &lt;domain&gt;</code>.
			Apps installed by hand or moved here from another panel join the list with <b>Find apps</b> (<code>reqad installer scan</code>).</div>
<?php else: ?>
		<div class="table-responsive">
			<table class="table card-table table-vcenter" id="ia-table">
				<thead><tr><th>App</th><th>Account</th><th>Version</th><th>Auto-updates</th><th>Database</th><th></th></tr></thead>
				<tbody>
<?php foreach ($ia_rows as $r):
	$addr = $r['domain'].($r['path'] !== '' ? '/'.$r['path'] : '');
	$logo = '';
	foreach ($ia_cat as $a) if ($a['id'] === $r['app']) $logo = $a['logo'];
	$job = $r['job'];
	$running = $job && in_array($job['status'], array('queued', 'running'), true);
	$can = $r['update'] && $r['update_why'] === '' && !$running; ?>
					<tr data-ins="<?=(int)$r['id']?>" data-name="<?=h($r['name'])?>" data-site="<?=h($addr)?>" data-from="<?=h($r['version'])?>" data-to="<?=h($r['latest'])?>"
					    data-upd="<?=$r['update'] ? '1' : '0'?>" data-k="<?=h(strtolower($r['name'].' '.$addr.' '.$r['account'].' '.$r['title']))?>"<?php if ($job): ?> data-job="<?=h(json_encode($job))?>"<?php endif; ?>>
						<td>
							<div class="ia-app"><?php if ($logo !== ''): ?><img class="ia-logo" src="<?=h($logo)?>" alt=""><?php endif; ?>
								<div><b><?=h($r['name'])?></b><?php if ($r['title'] !== '' && $r['title'] !== $r['domain']): ?> <span class="text-muted"><?=h($r['title'])?></span><?php endif; ?>
									<div><a href="<?=h($r['url'])?>" target="_blank" rel="noopener" class="font-monospace small"><?=h($addr)?></a></div>
									<?php if ($r['created'] !== ''): ?><div class="ia-sub">installed <?=h(substr($r['created'], 0, 10))?></div><?php endif; ?></div></div>
							<div class="ia-job" hidden></div>
						</td>
						<td><a href="/account/<?=h($r['account'])?>/"><?=h($r['account'])?></a></td>
						<td><span data-ver><?=$r['version'] !== '' ? h($r['version']) : '?'?></span>
							<?php if ($r['update']): ?><span class="badge bg-yellow-lt ms-1"><?=h($r['latest'])?> available</span><?php endif; ?>
							<div class="ia-sub">PHP <?=h($r['php'])?></div>
							<?php if ($r['update'] && $r['update_why'] !== ''): ?><div class="ia-why"><?=h($r['update_why'])?></div><?php endif; ?></td>
						<td><select class="form-select form-select-sm ia-auto" style="width:auto" aria-label="Auto-updates of <?=h($addr)?>">
							<?php foreach (array('off' => 'Off', 'minor' => 'Same major version', 'all' => 'All versions') as $k => $l): ?>
							<option value="<?=$k?>"<?=$r['auto_update'] === $k ? ' selected' : ''?>><?=$l?></option>
							<?php endforeach; ?></select>
							<?php if ($r['auto_fails'] >= 3): ?><div class="ia-why">Stopped after 3 failed updates. Choose again to try again.</div><?php endif; ?></td>
						<td class="font-monospace small"><?=h($r['database'])?></td>
						<td><div class="ia-acts">
							<button type="button" class="btn btn-sm btn-white ia-check" title="Read the version from its files again">Check</button>
							<?php if ($can): ?><button type="button" class="btn btn-sm btn-primary ia-update">Update</button><?php endif; ?>
							<a class="btn btn-sm btn-white" href="<?=h($r['admin_url'])?>" target="_blank" rel="noopener" title="Its own sign-in page">Dashboard</a>
							<?=$ia_open($r['account'])?>
							<button type="button" class="btn btn-sm btn-ghost-danger ia-rm" title="Remove"<?=$running ? ' disabled' : ''?>>Remove</button>
						</div></td>
					</tr>
<?php endforeach; ?>
				</tbody>
			</table>
		</div>
<?php endif; ?>
	</div>
<?php endif; ?>
</div>

<div id="ia-toasts" aria-live="polite"></div>

<!-- app-installer.js moves these to <body> (the footer leaves a <div> open) -->
<div id="ia-modals">
  <div class="modal modal-blur fade" id="ia-m-inst" tabindex="-1" role="dialog" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false"
       data-apps="<?=h(json_encode($ia_form, JSON_UNESCAPED_SLASHES))?>">
    <div class="modal-dialog modal-lg" role="document">
      <div class="modal-content">
        <form id="ia-inst-form" autocomplete="off" novalidate>
        <div class="modal-header"><h5 class="modal-title" id="ia-inst-h">Install an app</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ia-err" style="display:none" role="alert"></div>
          <div id="ia-inst-fields">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label" for="ia-i-app">App</label>
              <div class="d-flex gap-2 align-items-center">
                <img class="ia-logo" id="ia-i-logo" alt="" hidden>
                <select class="form-select" id="ia-i-app">
                  <option value="">Choose an app</option>
<?php foreach ($ia_cat as $a): ?>
                  <option value="<?=h($a['id'])?>"><?=h($a['name'].' '.$a['version'])?><?=$a['offered'] ? '' : ' (not offered to accounts)'?></option>
<?php endforeach; ?>
                </select>
              </div>
            </div>
            <div class="col-md-6">
              <label class="form-label" for="ia-i-site">Site</label>
              <select class="form-select" id="ia-i-site">
                <option value="">Choose a site</option>
<?php foreach ($ia_sites as $u => $ds): ?>
                <optgroup label="<?=h($u)?>">
<?php foreach ($ds as $d): ?>
                  <option value="<?=h($d)?>"><?=h($d)?></option>
<?php endforeach; ?>
                </optgroup>
<?php endforeach; ?>
              </select>
              <div class="ia-site-st" id="ia-i-st" hidden></div>
            </div>
            <div class="col-12" id="ia-i-path-row">
              <label class="form-label" for="ia-i-path">Folder <span class="text-muted fw-normal">(optional)</span></label>
              <div class="input-group">
                <span class="input-group-text font-monospace" id="ia-i-prefix">site/</span>
                <input type="text" class="form-control font-monospace" id="ia-i-path" maxlength="200" placeholder="empty = the site itself" spellcheck="false">
              </div>
              <small class="form-hint">For example <code>shop</code> or <code>shop/en</code>. The folder must be empty or not there yet.</small>
            </div>
            <div class="col-12" id="ia-i-root-note" hidden><small class="text-muted" id="ia-i-root-t"></small></div>
            <div class="col-12">
              <label class="form-label" for="ia-i-title">Site title</label>
              <input type="text" class="form-control" id="ia-i-title" maxlength="200" placeholder="empty = the site's name">
            </div>
            <div class="col-md-6" id="ia-i-user-row">
              <label class="form-label" for="ia-i-user">Administrator's user name</label>
              <input type="text" class="form-control" id="ia-i-user" maxlength="60" spellcheck="false" autocapitalize="off">
              <small class="form-hint text-warning" id="ia-i-user-hint" hidden></small>
            </div>
            <div class="col-md-6" id="ia-i-email-col">
              <label class="form-label" for="ia-i-email">Administrator's email</label>
              <input type="email" class="form-control" id="ia-i-email" maxlength="200" spellcheck="false">
              <small class="form-hint" id="ia-i-email-hint" hidden>The administrator signs in with it.</small>
            </div>
            <div class="col-12">
              <label class="form-label" for="ia-i-pw">Administrator's password <span class="text-muted fw-normal">(optional)</span></label>
              <div class="input-group">
                <input type="text" class="form-control font-monospace masked" id="ia-i-pw" maxlength="200" spellcheck="false" autocapitalize="off" placeholder="empty = one is made up and shown once">
                <button type="button" class="btn btn-white" id="ia-i-eye">Show</button>
                <button type="button" class="btn btn-white" id="ia-i-gen">Generate</button>
              </div>
              <small class="form-hint" id="ia-i-pw-hint"></small>
            </div>
          </div>
          <p class="text-muted small mt-3 mb-0">Everything in the home folder is done as the account, with a database of its own. It takes from a few seconds up to a couple of minutes.</p>
          </div>
          <div id="ia-inst-done" hidden>
            <div class="alert alert-success mb-3" id="ia-d-msg"></div>
            <dl class="ia-done mb-0" id="ia-d-list"></dl>
            <div class="alert alert-warning mt-3 mb-0" id="ia-d-warn" hidden></div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal" id="ia-inst-cancel">Cancel</button>
          <button type="submit" class="btn btn-primary" id="ia-inst-ok" disabled>Install</button>
          <button type="button" class="btn btn-primary" id="ia-inst-close" hidden>Close</button>
        </div>
        </form>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ia-m-update" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title">Update this app?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body"><p id="ia-upd-t"></p>
          <p class="text-muted mb-0">Its files and database are saved first, and put back if the update fails or the site breaks. It runs in the background and takes a few minutes; the account panel shows it too.</p></div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="ia-upd-ok">Update</button></div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ia-m-out" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="ia-out-h">What was done</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body"><pre class="font-monospace" id="ia-out-pre"></pre></div>
        <div class="modal-footer"><button type="button" class="btn" data-bs-dismiss="modal">Close</button></div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ia-m-rm"tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="ia-rm-h">Remove this app?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ia-err" style="display:none" role="alert"></div>
          <p class="text-muted" id="ia-rm-wait"><span class="spinner-border spinner-border-sm me-2"></span>Checking what it has&hellip;</p>
          <div id="ia-rm-body" style="display:none">
            <label class="form-check"><input class="form-check-input" type="checkbox" id="ia-rm-files"><span class="form-check-label" id="ia-rm-files-t"></span></label>
            <div class="text-muted small mb-2 ms-4" id="ia-rm-extra"></div>
            <div class="text-muted small mb-2 ms-4" id="ia-rm-stays"></div>
            <div class="text-muted small mb-2 ms-4" id="ia-rm-left"></div>
            <label class="form-check" id="ia-rm-db-row"><input class="form-check-input" type="checkbox" id="ia-rm-db"><span class="form-check-label" id="ia-rm-db-t"></span></label>
            <div class="text-muted small mb-2" id="ia-rm-db-kept"></div>
            <label class="form-check" id="ia-rm-bk-row"><input class="form-check-input" type="checkbox" id="ia-rm-bk"><span class="form-check-label" id="ia-rm-bk-t"></span></label>
            <div class="text-muted small" id="ia-rm-list">Without its files, it only leaves the list: the app and its database stay as they are.</div>
          </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="ia-rm-ok" disabled>Remove</button></div>
      </div>
    </div>
  </div>
</div>

<?php include('templates/footer.php'); ?>
<script src="<?=h($ia_js)?>"></script>
