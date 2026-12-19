<?php
	/* Addon domains — extra domains hosted under an existing account, created
	   with scripts/adddomain. They have no accounts row (unique indexes on user
	   and domain), so the list is built from the vhost files themselves; see
	   addon_domain_list() in modules/functions.php. */
	$items       = 10;
	$addons      = addon_domain_list($ini);
	$nb_addons   = count($addons);
	$php_versions = array_map('trim', explode(',', $ini['php_versions']));
	$modphp      = (php_mode($ini) === 'modphp');   // handler choice: mod_php or php-fpm
	/* email per site: on / off (chosen) / missing (should have it, has none)
	   / '' (the account has no email); see domain_mail_wanted() */
	$mail_col    = feature_enabled($ini, 'email');
	$mail_state  = array();
	if ($mail_col && $nb_addons) {
		$ud = email_userdomains();
		$mprefs = domain_mail_prefs();
		$mhad = domain_mail_had();
		$acct_mail = array();
		foreach ($addons as $d => $a) {
			$u = $a['user'];
			if (!isset($acct_mail[$u]))
				$acct_mail[$u] = domain_mail_available($u) === '' ? domain_account_names($u) : false;
			$mail_state[$d] = $acct_mail[$u] === false ? '' : (($ud[$d] ?? '') === $u ? 'on'
				: (domain_mail_wanted($d, domain_parent_of($u, $d, $acct_mail[$u]), $mprefs, $mhad) ? 'missing' : 'off'));
		}
	}
	$php_version_colors = [
		'7.2' => '#4299e1',
		'7.4' => '#2da6b4',
		'8.0' => '#1ab38c',
		'8.1' => '#09bf62',
		'8.2' => '#01c940',
		'8.3' => '#05ce29',
		'8.4' => '#33cf14',
		'8.5' => '#64cf0c',
	];

	/* accounts for the Add modal */
	$add_accounts = array();
	$rs = $db->query('SELECT user, domain, has_email FROM accounts ORDER BY domain');
	while ($rs && ($r = $rs->fetchArray(SQLITE3_ASSOC)))
		$add_accounts[] = $r;

	/* whole-site redirects (from "/") of each addon domain, and where each
	   account's sites can be sent: its main domain first, then its other
	   addon domains (https when the site has a certificate that is not
	   self-signed) */
	$redirects = array();
	$targets   = array();
	if ($nb_addons) {
		$front = web_front($ini);
		$mains = array_column($add_accounts, 'domain', 'user');
		foreach ($addons as $d => $a) {
			$u = $a['user'];
			if (!isset($targets[$u]) && isset($mains[$u])) {
				$m = strtolower($mains[$u]);
				$k = addon_domain_ssl_kind($m, account_vhost_file_read(account_vhost_path($m, $front)));
				$targets[$u] = array(array('domain' => $m, 'main' => true, 'url' => ($k === 'letsencrypt' || $k === 'custom' ? 'https' : 'http').'://'.$m));
			}
			$redirects[$d] = array_values(array_filter(redirect_rules_parse(account_vhost_file_read($a['vhost'])),
			                                          function ($x) { return $x['from'] === '/'; }));
		}
		foreach ($addons as $d => $a)
			if (isset($targets[$a['user']]))
				$targets[$a['user']][] = array('domain' => $d, 'main' => false,
				                               'url' => ($a['ssl'] === 'letsencrypt' || $a['ssl'] === 'custom' ? 'https' : 'http').'://'.$d);
	}

	if(!isset($errmsg))
		$errmsg = '';
	include('templates/header.php');
?>
          <!-- Page title -->
          <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <!-- Page pre-title -->
                <div class="page-pretitle">
                  Accounts
                </div>
                <h2 class="page-title" style="white-space:nowrap !important;">
                  Addon Domains
                </h2>
              </div>
			<? if($add_accounts): ?>
              <div class="col-auto ms-auto d-print-none">
                <div class="btn-list">
                  <a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal-add-addon">
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    Add <span class="d-none d-sm-inline">&nbsp;an&nbsp;</span> addon domain
                  </a>
                </div>
              </div>
			<? endif; ?>
            </div>
          </div>

<?php msg_render(); /* flash message (PRG) */ ?>

<?	if($nb_addons == 0) { ?>
		<p style="padding:14px;">There are no addon domains on this server.<?=$add_accounts ? '' : ' Create an account first.';?></p>
<? 	} else { ?>

		<div class="col-12">
            <div class="card">
                <div class="table-responsive">
                  <table class="table table-vcenter card-table table-nowrap">
                    <thead>
                      <tr>
                        <th class="w-1" style="background-color:#DEF;">ID</th>
                        <th style="background-color:#DEF;">Domain <svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 10l3 -3l3 3'/></svg></th>
                        <th style="background-color:#DEF;">User</th>
					<? if($mail_col): ?>
                        <th style="background-color:#DEF;">Email</th>
					<? endif; ?>
                        <th style="background-color:#DEF;">Document Root</th>
                        <th style="background-color:#DEF;">Redirect</th>
                        <th style="background-color:#DEF;">PHP Version</th>
					<? if($modphp): ?>
                        <th style="background-color:#DEF;">Handler</th>
					<? endif; ?>
                        <th style="background-color:#DEF;">Created</th>
                        <th class="w-5" style="background-color:#DEF;"></th>
                      </tr>
					<? if($nb_addons > 1 ) { ?>
                      <tr style="background-color:#FFF;">
                        <td style="padding:4px 8px;">&nbsp;</td>
                        <td style="padding:4px 8px;">
                          <div style="position:relative;">
                            <input type="text" id="addon-search" class="form-control" placeholder="Filter domains..." style="padding:6px;padding-right:26px;line-height:8pt;font-size:10pt;border:none;" autocomplete="off">
                            <button id="addon-search-clear" type="button" title="Clear" style="display:none;position:absolute;right:7px;top:50%;transform:translateY(-50%);background:none;border:none;padding:0;cursor:pointer;color:#aaa;font-size:15px;line-height:1;">&#x2715;</button>
                          </div>
						</td>
                        <td colspan="<?=6 + ($modphp ? 1 : 0) + ($mail_col ? 1 : 0);?>" style="padding:4px 8px;"></td>
                      </tr>
					<? } ?>
                    </thead>
                    <tbody>
                    <?
                    	$i = 0;
                      	foreach($addons as $row) {
                        	$i++;
							$domain = $row["domain"];
                    ?>
                      <tr class="addon-row" data-domain="<?=h($domain);?>" data-idx="<?=$i;?>" style="<?=$i>$items?'display:none':'';?>">
                        <td data-label="ID">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted"><?=$i;?>.</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Domain">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium"><a href="http<?=$row["ssl"]!=''?'s':'';?>://<?=h($domain);?>" target="_blank">
								  <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-tabler icon-tabler-link" width="24" height="24" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round">   <path stroke="none" d="M0 0h24v24H0z" fill="none"></path>   <path d="M10 14a3.5 3.5 0 0 0 5 0l4 -4a3.5 3.5 0 0 0 -5 -5l-.5 .5"></path>   <path d="M14 10a3.5 3.5 0 0 0 -5 0l-4 4a3.5 3.5 0 0 0 5 5l.5 -.5"></path></svg>
								  <?=h($domain);?></a>
								  <? if($row["ssl"] == 'self-signed') { ?>
									<span class="badge bg-orange-lt border text-orange" style="font-size:.7em;" title="No Let's Encrypt certificate — a self-signed one is in use">self-signed</span>
								  <? } ?>
							  </div>
                            </div>
                          </div>
                        </td>
                        <td data-label="User">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
<?php /*                              <a href="/account/<?=h($row["user"]);?>/"><?=h($row["user"]);?></a> */ ?>
                              <?=h($row["user"]);?>
                            </div>
                          </div>
                        </td>
					<? if($mail_col): $ms = $mail_state[$domain] ?? ''; ?>
                        <td data-label="Email">
						<? /* the switch = whether the site should have email; "missing"
						      is on (wanted) but not set up, fixed by turning it on again */ ?>
							<div class="d-flex align-items-center" style="white-space:nowrap;">
								<label class="form-check form-switch m-0" title="<?=$ms === '' ? 'Email is off for the whole account (Accounts &gt; Edit)' : ($ms === 'off' ? 'Turn on email for this domain' : 'Turn off email for this domain');?>">
									<input class="form-check-input addon-mail-switch" type="checkbox" data-domain="<?=h($domain);?>"<?=$ms === 'on' || $ms === 'missing' ? ' checked' : '';?><?=$ms === '' ? ' disabled' : '';?>>
								</label>
							<? if($ms === ''): ?>
								<span class="text-muted ms-1" style="font-size:0.85em;">account off</span>
							<? elseif($ms === 'missing'): ?>
								<span class="badge bg-red-lt ms-1" title="The rest of the account has email, but this site has none: mail to it is refused">not set up</span>
								<a href="#" class="addon-mail-fix ms-1" style="font-size:0.85em;" data-domain="<?=h($domain);?>">fix</a>
							<? endif; ?>
							</div>
                        </td>
					<? endif; ?>
                        <td class="text-muted" data-label="Document Root">
                          <span style="font-family:monospace;white-space:nowrap;"><?=h($row["docroot"]);?></span>
                        </td>
                        <td data-label="Redirect">
						<? $rd = $redirects[$domain] ?? array(); ?>
						<? if(!$rd): ?>
							<span class="text-muted">-</span>
						<? else: foreach($rd as $x): ?>
							<div style="white-space:nowrap;" title="<?=$x['code'] == 301 ? 'Permanent (301)' : 'Temporary (302)';?><?=$x['keep'] ? ', keeps the rest of the address' : '';?>">
								<?=$x['host'] !== '' ? '<span class="text-muted">'.h($x['host']).'</span> ' : '';?>&rarr; <?=h(preg_replace('#^https?://#', '', $x['to']));?>
								<span class="badge <?=$x['code'] == 301 ? 'bg-purple' : 'bg-orange';?>" style="font-size:0.8em;font-weight:bold;vertical-align:top"><?=(int)$x['code'];?></span>
							</div>
						<? endforeach; endif; ?>
                        </td>
                        <td class="text-muted" data-label="PHP Version">
							<? $php_color = $php_version_colors[$row["version"]] ?? '#aaa'; ?>
							<? if($row["handler"] == 'none') { ?>
							<span class="badge bg-danger" title="No php-fpm pool for this domain — PHP requests will fail">no pool</span>
							<? } elseif($row["version"] == 'off') { ?>
							<span class="badge bg-grey-lt border badge-muted" title="PHP is off: .php files are not run (they answer 403)">No PHP</span>
							<? } else { ?>
							<span class="badge" style="background-color:<?=$php_color;?>">PHP <?=h($row["version"]);?></span>
							<? } ?>
                        </td>
					<? if($modphp): ?>
                        <td class="text-muted" data-label="Handler">
							<span class="text-muted" style="font-size:0.85em;"><?=$row["handler"] == 'off' ? '-' : ($row["handler"] == 'fpm' ? 'php-fpm' : $row["handler"]);?></span>
                        </td>
					<? endif; ?>
                        <td data-label="Created on" class="text-muted">
                              <span title="<?=date("j M Y, H:i", strtotime($row["created"]));?>"><?=date("j M Y", strtotime($row["created"]));?></span>
                        </td>
                        <td>
                          <div class="btn-list flex-nowrap">
                            <a href="#" class="btn btn-white btn-md" data-bs-toggle="modal" data-bs-target="#modal-edit-addon" data-bs-domain="<?=h($domain);?>" data-bs-user="<?=h($row["user"]);?>" data-bs-phpversion="<?=h($row["version"]);?>" data-bs-phphandler="<?=h($row["handler"]);?>">Manage</a>
<? $rd0 = null; foreach(($redirects[$domain] ?? array()) as $x) if($x['host'] === '') $rd0 = $x; ?>
                            <a href="#" class="btn btn-white btn-md" data-bs-toggle="modal" data-bs-target="#modal-redirect-addon" data-bs-domain="<?=h($domain);?>" data-bs-user="<?=h($row["user"]);?>" data-bs-count="<?=count($redirects[$domain] ?? array());?>"<? if($rd0): ?> data-bs-to="<?=h($rd0['to']);?>" data-bs-code="<?=(int)$rd0['code'];?>" data-bs-keep="<?=$rd0['keep'] ? '1' : '0';?>"<? endif; ?>>Redirect</a>
                            <a href="#" class="btn btn-white btn-md" data-bs-toggle="modal" data-bs-target="#modal-delete-addon" data-bs-domain="<?=h($domain);?>" data-bs-docroot="<?=h($row["docroot"]);?>">Delete</a>
                          </div>
                        </td>
                      </tr>
                      <? } ?>
                    </tbody>
                  </table>
                </div>
		        <div id="addon-footer" class="card-footer d-flex align-items-center">
				<? if($nb_addons > $items): ?>
					<p class="m-0 text-muted"><span class="d-none d-xl-inline">Showing </span>1 to <?=$items;?> of <?=$nb_addons;?> addon domains</p>
					<ul class="pagination m-0 ms-auto">
						<li class="page-item disabled"><a class="page-link" href="#" data-start="1"><svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="15 6 9 12 15 18"></polyline></svg> prev</a></li>
						<? for($p = 1; $p <= ceil($nb_addons/$items); $p++): ?>
						<li class="page-item <?=$p===1?'active':'';?>"><a class="page-link" href="#" data-start="<?=($p-1)*$items+1;?>"><?=$p;?></a></li>
						<? endfor; ?>
						<li class="page-item"><a class="page-link" href="#" data-start="<?=$items+1;?>">next <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="9 6 15 12 9 18"></polyline></svg></a></li>
					</ul>
				<? else: ?>
					<p class="m-0 text-muted">Total: <?=$nb_addons;?> addon domain<?=$nb_addons>1?'s':'';?>.</p>
				<? endif; ?>
				</div>
            </div>
			<?  } ?>

            </div>
          </div>
        </div>
      </div>
    </div>

	<form method="post" action="/" id="add-addon" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="add-addon-domain">
    <div class="modal modal-blur fade" id="modal-add-addon" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Add an addon domain</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>A new site of an account, with its own folder, web server settings and PHP pool (the same PHP version as the account's main site).</p>
            <div class="row">
              <div class="col-lg-6">
                <div class="mb-3">
                  <label class="form-label required">Account</label>
                  <select name="account" id="add-addon-account" class="form-select" required>
                  <? foreach ($add_accounts as $a): ?>
                    <option value="<?=h($a['user']);?>" data-domain="<?=h($a['domain']);?>" data-email="<?=$a['has_email'] ? '1' : '0';?>"><?=h($a['domain']);?> (<?=h($a['user']);?>)</option>
                  <? endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="col-lg-6">
                <div class="mb-3">
                  <label class="form-label required">Domain name</label>
                  <input type="text" name="domain" id="add-addon-domain" class="form-control" placeholder="example.com or shop.example.com" pattern="^[A-Za-z0-9]([A-Za-z0-9-]{0,62}\.)+[A-Za-z]{2,}\.?$" autocomplete="off" required>
                  <div class="invalid-feedback">Please enter a domain name, such as example.com.</div>
                </div>
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label">Folder</label>
              <div class="input-group">
                <span class="input-group-text" id="add-addon-home">/home/<?=h($add_accounts[0]['user'] ?? '');?>/</span>
                <input type="text" name="folder" id="add-addon-folder" class="form-control" placeholder="" autocomplete="off">
              </div>
              <small class="form-hint">Empty = a folder named after the domain, right in the home folder. Or a folder inside public_html, such as <code>public_html/shop</code>. It is made when it does not exist.</small>
            </div>
            <div class="mb-1">
              <label class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="www" id="add-addon-www" checked>
                <span class="form-check-label">Also serve <span id="add-addon-www-name">www.&lt;domain&gt;</span></span>
              </label>
              <? if($mail_col): ?>
              <label class="form-check form-switch" id="add-addon-mail-row">
                <input class="form-check-input" type="checkbox" name="mail" id="add-addon-mail" checked>
                <span class="form-check-label">Email for this domain</span>
              </label>
              <small class="form-hint" id="add-addon-mail-off" style="display:none;">This account has email turned off (Accounts &gt; Edit), so the domain gets no email for now.</small>
              <? endif; ?>
            </div>
          </div>
          <div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">
              Cancel
            </a>
            <button id="addon-submit-add" class="btn btn-primary" type="submit"><svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg> Add domain</button>
          </div>
        </div>
      </div>
    </div>
</form>

	<form method="post" action="/" id="edit-addon" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="edit-addon-domain">
    <input type="hidden" name="domain" id="addon-domain-edit" value="">
    <div class="modal modal-blur fade" id="modal-edit-addon" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Manage addon domain</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>Change the PHP version for this addon domain, or turn PHP off for a static site or an app.</p>
            <div class="mb-3">
              <label class="form-label">Domain name:</label>
              <code id="addon-domain-title"></code>
            </div>
            <div class="mb-3">
              <label class="form-label">Account:</label>
              <code id="addon-user-title"></code>
            </div>
			<div class="row">
              <div class="col-lg-6">
                <div class="mb-3">
          			<label class="form-label">PHP version:</label>
		            <select name="phpversion" id="addon-phpversion" class="form-select">
						<option value="off">No PHP - static site or app</option>
					<? if($modphp): ?>
						<option value="<?=$ini['php'];?>:mod_php">PHP <?=$ini['php'];?> (mod_php)</option>
						<option value="<?=$ini['php'];?>:fpm">PHP <?=$ini['php'];?> (php-fpm)</option>
						<? foreach ($php_versions as $pv): if($pv == $ini['php']) continue; ?>
						<option value="<?=$pv;?>:fpm">PHP <?=$pv;?> (php-fpm)</option>
						<? endforeach; ?>
					<? else: ?>
						<? foreach ($php_versions as $pv): ?>
						<option value="<?=$pv;?>">PHP <?=$pv;?></option>
						<? endforeach; ?>
					<? endif; ?>
        		    </select>
		            <div class="invalid-feedback">
        		        Please select a php version to use on this domain.
            		</div>
           		</div>
			  </div>
		    </div>
          </div>
          <div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">
              Cancel
            </a>
            <button id="addon-submit-edit" class="btn btn-primary" type="submit">Save changes</button>
          </div>
        </div>
      </div>
    </div>
</form>

<form method="post" action="/" id="redirect-addon" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="addon-domain-redirect">
    <input type="hidden" name="domain" id="addon-redirect-domain" value="">
    <input type="hidden" name="op" id="addon-redirect-op" value="set">
    <div class="modal modal-blur fade" id="modal-redirect-addon" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Redirect <span id="addon-redirect-title"></span></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>Send every visitor of this domain (with or without www.) to another address. The site's files stay; Let's Encrypt checks still reach it, so its certificate keeps renewing.</p>
            <div class="mb-3">
              <label class="form-label">Redirect to</label>
              <select id="addon-redirect-target" class="form-select"></select>
            </div>
            <div class="mb-3" id="addon-redirect-to-row" style="display:none;">
              <label class="form-label required">Target address</label>
              <input type="text" name="to" id="addon-redirect-to" class="form-control" placeholder="https://example.com" pattern="https?://\S+" autocomplete="off" required>
              <div class="invalid-feedback">A full address such as https://example.com or https://example.com/page.</div>
            </div>
            <div class="mb-3">
              <label class="form-label">Type</label>
              <select name="code" id="addon-redirect-code" class="form-select">
                <option value="301">Permanent (301) - search engines move to the new address</option>
                <option value="302">Temporary (302)</option>
              </select>
            </div>
            <label class="form-check form-switch">
              <input class="form-check-input" type="checkbox" name="keep" id="addon-redirect-keep" value="1" checked>
              <span class="form-check-label">Keep the rest of the address</span>
            </label>
            <small class="form-hint mb-2">For example <code id="addon-redirect-example"></code></small>
            <small class="form-hint" id="addon-redirect-replace" style="display:none;">This replaces the domain's current redirect of the whole site. Redirects of single addresses stay.</small>
          </div>
          <div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary me-auto" data-bs-dismiss="modal">
              Cancel
            </a>
            <button id="addon-redirect-remove" class="btn btn-outline-danger" type="button" style="display:none;">Stop redirecting</button>
            <button id="addon-submit-redirect" class="btn btn-primary" type="submit">Redirect</button>
          </div>
        </div>
      </div>
    </div>
</form>

<form method="post" action="/" id="addon-mail">
    <input type="hidden" name="action" value="addon-domain-mail">
    <input type="hidden" name="domain" id="addon-mail-domain" value="">
    <input type="hidden" name="state" id="addon-mail-state" value="">
</form>

<form method="post" action="/" id="delete-addon" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="delete-addon-domain">
    <input type="hidden" name="domain" id="addon-domain-delete" value="">
    <div class="modal modal-blur fade" id="modal-delete-addon" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Delete addon domain</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-status bg-danger"></div>
          <div class="modal-body text-center py-4">
			<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-danger icon-lg" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="#ff2825" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="12" cy="12" r="9" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
            <h3>Delete <span id="addon-domain-title2"></span></h3>
            <div class="text-muted">The vhost and the php-fpm pool are removed. The account and its main domain stay untouched.</div>
            <label class="form-check form-switch d-inline-flex mt-3" style="text-align:left;">
              <input class="form-check-input" type="checkbox" name="delete_docroot" id="addon-delete-docroot">
              <span class="form-check-label">Also delete the document root <span class="text-muted" id="addon-docroot-title"></span> and all its files</span>
            </label>
          </div>
          <div class="modal-footer">
            <div class="w-100">
              <div class="row">
                <div class="col"><a href="#" class="btn btn-white w-100" data-bs-dismiss="modal">
                    Cancel
                </a></div>
                <div class="col"><button id="addon-submit-delete" class="btn btn-primary w-100" type="submit">
					Delete domain
				</button></div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
</form>

<?php include('templates/footer.php'); ?>
<script>
jQuery(document).ready(function () {
	'use strict';

	// Search / pagination — same behaviour as the accounts list
	var addonStart = 1;
	var addonItems = <?=$items;?>;
	var addonTotal = <?=$nb_addons;?>;
	var svgPrev = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="15 6 9 12 15 18"></polyline></svg>';
	var svgNext = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="9 6 15 12 9 18"></polyline></svg>';

	function renderAddonFooter(total, start) {
		var html = '';
		if (total > addonItems) {
			var pages = Math.ceil(total / addonItems);
			var curPage = Math.floor((start - 1) / addonItems) + 1;
			html += '<p class="m-0 text-muted"><span class="d-none d-xl-inline">Showing </span>' + start + ' to ' + Math.min(start + addonItems - 1, total) + ' of ' + total + ' addon domains</p>';
			html += '<ul class="pagination m-0 ms-auto">';
			html += '<li class="page-item' + (start === 1 ? ' disabled' : '') + '"><a class="page-link" href="#" data-start="' + Math.max(1, start - addonItems) + '">' + svgPrev + ' prev</a></li>';
			for (var p = 1; p <= pages; p++) {
				html += '<li class="page-item' + (p === curPage ? ' active' : '') + '"><a class="page-link" href="#" data-start="' + ((p - 1) * addonItems + 1) + '">' + p + '</a></li>';
			}
			html += '<li class="page-item' + ((start + addonItems) > total ? ' disabled' : '') + '"><a class="page-link" href="#" data-start="' + (start + addonItems) + '">next ' + svgNext + '</a></li>';
			html += '</ul>';
		} else {
			html = '<p class="m-0 text-muted">Total: ' + total + ' addon domain' + (total !== 1 ? 's' : '') + '.</p>';
		}
		$('#addon-footer').html(html);
	}

	function showAddonPage(start) {
		addonStart = start;
		$('.addon-row').each(function() {
			var idx = parseInt($(this).data('idx'));
			$(this).toggle(idx >= addonStart && idx < addonStart + addonItems);
		});
		renderAddonFooter(addonTotal, addonStart);
	}

	$('#addon-footer').on('click', '.page-link', function(e) {
		e.preventDefault();
		if ($(this).closest('.page-item').hasClass('disabled')) return;
		showAddonPage(parseInt($(this).data('start')));
	});

	$('#addon-search').on('input', function() {
		$('#addon-search-clear').toggle($(this).val() !== '');
		var q = $(this).val().toLowerCase().trim();
		if (q === '') { showAddonPage(addonStart); return; }
		var shown = 0;
		$('.addon-row').each(function() {
			var matches = $(this).data('domain').toLowerCase().indexOf(q) !== -1;
			$(this).toggle(matches);
			if (matches) shown++;
		});
		$('#addon-footer').html('<p class="m-0 text-muted">' + shown + ' result' + (shown !== 1 ? 's' : '') + ' for &ldquo;' + $('<span>').text(q).html() + '&rdquo;</p>');
	});

	$('#addon-search-clear').on('click', function() {
		$('#addon-search').val('');
		$('#addon-search-clear').hide();
		showAddonPage(addonStart);
	});

	/* Add an addon domain: a subdomain of the account's main domain gets
	   no www and no email by default (as domain_addon_add() would choose) */
	var addTouched = {www: false, mail: false};
	function addAddonRefresh() {
		var opt = $('#add-addon-account option:selected');
		var main = String(opt.data('domain') || '').toLowerCase();
		var d = $('#add-addon-domain').val().toLowerCase().trim().replace(/\.$/, '');
		var sub = main !== '' && d.length > main.length && d.slice(-main.length - 1) === '.' + main;
		$('#add-addon-home').text('/home/' + opt.val() + '/');
		$('#add-addon-folder').attr('placeholder', d !== '' ? d : 'example.com');
		$('#add-addon-www-name').text('www.' + (d !== '' ? d : '<domain>'));
		if (!addTouched.www) $('#add-addon-www').prop('checked', !sub);
		if (!addTouched.mail) $('#add-addon-mail').prop('checked', !sub);
		var mailOn = String(opt.data('email')) === '1';
		$('#add-addon-mail').prop('disabled', !mailOn);
		$('#add-addon-mail-off').toggle(!mailOn);
	}
	$('#add-addon-account').on('change', addAddonRefresh);
	$('#add-addon-domain').on('input', addAddonRefresh);
	$('#add-addon-www').on('change', function () { addTouched.www = true; });
	$('#add-addon-mail').on('change', function () { addTouched.mail = true; });
	$('#modal-add-addon').on('show.bs.modal', function () {
		addTouched = {www: false, mail: false};
		$('#add-addon').removeClass('was-validated');
		addAddonRefresh();
	}).on('shown.bs.modal', function () {
		$('#add-addon-domain').trigger('focus');
	});
	$('#add-addon').submit(function (event) {
		var f = $('#add-addon')[0];
		$('#add-addon-domain').val($('#add-addon-domain').val().trim());
		if (f.checkValidity() === false) {
			event.preventDefault();
			event.stopPropagation();
			$('#add-addon').addClass('was-validated');
			return;
		}
		$('#add-addon-mail').prop('disabled', false);
		$('#addon-submit-add').prop('disabled', true).html('Adding domain …');
		$('#add-addon').unbind('submit').submit();
	});

	$('#edit-addon').on('show.bs.modal', function (event) {
		var button = event.relatedTarget;
		var domain = button.getAttribute('data-bs-domain');
		var user = button.getAttribute('data-bs-user');
		var phpversion = button.getAttribute('data-bs-phpversion');
		var phphandler = button.getAttribute('data-bs-phphandler');
		$('#addon-domain-edit').val(domain);
		$('#addon-domain-title').html(domain);
		$('#addon-user-title').html(user);
	<?php if($modphp): ?>
		$('#addon-phpversion').val(phpversion == 'off' ? 'off' : phpversion + ':' + (phphandler === 'fpm' ? 'fpm' : 'mod_php'));
	<?php else: ?>
		$('#addon-phpversion').val(phpversion);
	<?php endif; ?>
  	});

	$('#edit-addon').submit(function(event) {
		$('#addon-submit-edit').prop('disabled', true);
		$('#edit-addon').unbind('submit').submit();
  	});

	$('#delete-addon').on('show.bs.modal', function (event) {
		var button = event.relatedTarget;
		var domain = button.getAttribute('data-bs-domain');
		var docroot = button.getAttribute('data-bs-docroot');
		$('#addon-domain-delete').val(domain);
		$('#addon-domain-title2').html(domain);
		$('#addon-docroot-title').text(docroot);
		$('#addon-delete-docroot').prop('checked', false);
  	});

	/* redirect the whole site */
	var redirectTargets = <?=json_encode($targets, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);?>;
	function redirectExample() {
		var d = $('#addon-redirect-domain').val();
		var to = $('#addon-redirect-to').val().trim() || 'https://example.com';
		$('#addon-redirect-example').text(d + '/page goes to ' + ($('#addon-redirect-keep').is(':checked')
			? to.replace(/\/+$/, '') + '/page' : to));
	}
	$('#modal-redirect-addon').on('show.bs.modal', function (event) {
		var b = event.relatedTarget;
		var d = b.getAttribute('data-bs-domain'), u = b.getAttribute('data-bs-user');
		var to = b.getAttribute('data-bs-to'), count = parseInt(b.getAttribute('data-bs-count') || '0', 10);
		$('#redirect-addon').removeClass('was-validated');
		$('#addon-redirect-domain').val(d);
		$('#addon-redirect-op').val('set');
		$('#addon-redirect-title').text(d);
		var sel = $('#addon-redirect-target').empty();
		$.each(redirectTargets[u] || [], function (i, t) {
			if (t.domain === d) return;
			sel.append($('<option>').val(t.url).text(t.url + (t.main ? ' (main domain)' : '')));
		});
		sel.append($('<option>').val('').text('Another address…'));
		if (to) {
			var m = sel.find('option').filter(function () { return this.value !== '' && to.replace(/\/+$/, '') === this.value; });
			sel.val(m.length ? m.first().val() : '');
			$('#addon-redirect-to').val(to);
			$('#addon-redirect-code').val(b.getAttribute('data-bs-code') || '301');
			$('#addon-redirect-keep').prop('checked', b.getAttribute('data-bs-keep') === '1');
		} else {
			sel.prop('selectedIndex', 0);
			$('#addon-redirect-to').val(sel.val());
			$('#addon-redirect-code').val('301');
			$('#addon-redirect-keep').prop('checked', true);
		}
		$('#addon-redirect-to-row').toggle(sel.val() === '');
		$('#addon-redirect-remove').toggle(count > 0);
		$('#addon-redirect-replace').toggle(count > 0);
		$('#addon-submit-redirect').prop('disabled', false).text(count > 0 ? 'Save redirect' : 'Redirect');
		redirectExample();
	});
	/* the address field only for "Another address…"; a site of the list fills it in */
	$('#addon-redirect-target').on('change', function () {
		var other = $(this).val() === '';
		$('#addon-redirect-to-row').toggle(other);
		$('#addon-redirect-to').val(other ? '' : $(this).val());
		if (other) $('#addon-redirect-to').trigger('focus');
		redirectExample();
	});
	$('#addon-redirect-to').on('input', redirectExample);
	$('#addon-redirect-keep').on('change', redirectExample);
	$('#addon-redirect-remove').on('click', function () {
		if (!confirm('Stop redirecting ' + $('#addon-redirect-domain').val() + '? Visitors see the site\'s own files again.'))
			return;
		$('#addon-redirect-op').val('remove');
		$('#addon-redirect-to').prop('required', false);
		$(this).prop('disabled', true);
		$('#redirect-addon').unbind('submit').submit();
	});
	$('#redirect-addon').submit(function (event) {
		var f = $('#redirect-addon')[0];
		$('#addon-redirect-to').val($('#addon-redirect-to').val().trim());
		if (f.checkValidity() === false) {
			event.preventDefault();
			event.stopPropagation();
			$('#redirect-addon').addClass('was-validated');
			return;
		}
		$('#addon-submit-redirect').prop('disabled', true).text('Saving …');
		$('#redirect-addon').unbind('submit').submit();
	});

	/* email on / off for a site (the switch), or set up what is missing (fix) */
	function addonMailPost(d, st, el) {
		$('#addon-mail-domain').val(d);
		$('#addon-mail-state').val(st);
		$('.addon-mail-switch').prop('disabled', true);
		$('.addon-mail-fix').css('pointer-events', 'none');
		$(el).closest('td').children('div').append('<span class="text-muted ms-2" style="font-size:0.85em;">working…</span>');
		$('#addon-mail').submit();
	}
	$('.addon-mail-switch').on('change', function () {
		var d = $(this).data('domain'), on = $(this).is(':checked');
		if (!on && !confirm('Turn off email for ' + d + '?\n\nRefused while it has mailboxes. Its forwarders and autoresponders are deleted, and when its DNS is at the DNS provider its MX and DKIM records go and SPF says it sends no mail.')) {
			$(this).prop('checked', true);
			return;
		}
		addonMailPost(d, on ? 'on' : 'off', this);
	});
	$('.addon-mail-fix').on('click', function (e) {
		e.preventDefault();
		addonMailPost($(this).data('domain'), 'on', this);
	});

	$('#delete-addon').submit(function(event) {
		$('#addon-submit-delete').prop('disabled', true);
		$('#delete-addon').unbind('submit').submit();
  	});
});
</script>
</body>
</html>
