<?php
	$items = 10;
	$results = $db->query('SELECT count(*) as nb FROM accounts');
	$row = $results->fetchArray();
	$nb_accounts = (int)($row["nb"]);
	$php_versions = array_map('trim', explode(',', $ini['php_versions']));
	$modphp = (php_mode($ini) === 'modphp');   // handler choice: mod_php or php-fpm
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

	$settings = array();
	$results = $db->query('SELECT name,value FROM settings');
	while ($row = $results->fetchArray()) {
    	#echo $row["name"].' = '.$row["value"].'<br>';
	    $settings_name = $row["name"];
    	$settings[$settings_name] = $row["value"];
	}
	#print_r($settings); exit;

	$zones = array();
	if($settings["dns-provider"]=='cpanel') {
		require_once(__DIR__.'/../modules/api_cpanel.php');
	} else if($settings["dns-provider"]=='cloudflare') {
		require_once(__DIR__.'/../modules/api_cloudflare.php');
		$zones = get_zones();
		#echo '<pre>'; print_r($zones); exit;
	} else if($settings["dns-provider"]=='powerdns') {
		require_once(__DIR__.'/../modules/api_powerdns.php');
	} else {
		require_once(__DIR__.'/../modules/api_none.php');
	}
	#$errmsg = 'API for '.$settings["dns-provider"].' provider is not implemented!';

	// Aliases per account, for the "Show domain aliases" toggle (www.* first).
	$aliases_by_account = array();
	$ares = $db->query('SELECT account_id, alias, is_wildcard FROM aliases ORDER BY (alias LIKE "www.%") DESC, alias ASC');
	while($ares && $ar = $ares->fetchArray(SQLITE3_ASSOC))
		$aliases_by_account[$ar['account_id']][] = $ar;
	$email_enabled = (isset($ini["email"]) && $ini["email"]==1);

	/* extra columns from plugins (accounts.columns), after User, or after
	   Domain with 'after' => 'domain' */
	$plugin_cols = array();
	$plugin_cols_d = array();
	foreach ((array)plugin_filter('accounts.columns', array()) as $pc)
		if (is_array($pc) && isset($pc['title'], $pc['cell']) && is_callable($pc['cell'])) {
			if (($pc['after'] ?? '') === 'domain') $plugin_cols_d[] = $pc;
			else                                   $plugin_cols[] = $pc;
		}
	/* core columns a plugin leaves out when its own columns would make the
	   table scroll sideways ('accounts.columns.hide': 'email', 'shell') */
	$hide_cols = array_flip(array_filter((array)plugin_filter('accounts.columns.hide', array()), 'is_string'));
	$show_email = isset($ini["email"]) && $ini["email"] == 1 && !isset($hide_cols['email']);
	$show_shell = !isset($hide_cols['shell']);
	/* resellers (db 1056): user => owner; the Owner filter shows once there are any */
	$acct_owners = account_owners();
	$owner_names = array_values(array_unique($acct_owners));
	sort($owner_names);

	/* sort order: the Domain / Usage headers (the script sorts the rows and
	   keeps the choice in a cookie, so the next visit comes in that order) */
	$acct_sorts = array(
		'domain'      => 'domain',
		'domain-desc' => 'domain DESC',
		'usage'       => 'disk_usage DESC, domain',   // biggest first
		'usage-asc'   => 'disk_usage, domain',
	);
	$acct_sort = (string)($_COOKIE['reqad_accounts_sort'] ?? '');
	if (!isset($acct_sorts[$acct_sort]))
		$acct_sort = 'domain';
	$sort_svg = array(
		'up'   => "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 10l3 -3l3 3'/></svg>",
		'down' => "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 6l3 3l3 -3'/></svg>",
		'both' => "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16' style='opacity:.35'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 6l3 -3l3 3M5 10l3 3l3 -3'/></svg>",
	);
	/* the arrow a header shows for the current order */
	$sort_arrow = function ($col) use ($acct_sort, $sort_svg) {
		if ($acct_sort === $col)          return $col === 'usage' ? $sort_svg['down'] : $sort_svg['up'];
		if ($acct_sort === $col.'-desc')  return $sort_svg['down'];
		if ($acct_sort === $col.'-asc')   return $sort_svg['up'];
		return $sort_svg['both'];
	};

	if(!isset($errmsg))
		$errmsg = '';
	#$page_wide = true;   // the table has many columns: use more of a big screen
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
                  List Accounts
                </h2>
              </div>
              <div class="col-auto ms-auto d-print-none">
                <div class="btn-list">
				<? if(!isset($ini["accounts"]) || (isset($ini["accounts"]) && (int)($ini["accounts"])!=1) || (isset($ini["accounts"]) && (int)($ini["accounts"])==1) && $nb_accounts == 0) { ?>
                  <a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal-create-account">
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    Create <span class="d-none d-sm-inline">&nbsp;a&nbsp;</span> new account
                  </a>
				<? } ?>
                </div>
              </div>
            </div>
          </div>

<?php msg_render(); /* flash message (PRG) — rendered once, shown even with 0 accounts */ ?>
<div id="ssl-toast"></div>
<?php
	// A freshly created account redirects here with ?sslmsg=<token>. The
	// background Let's Encrypt job posts its result to messages.db under that
	// token ~1 min later; the JS at the bottom polls ajax-msg and shows the toast.
	$ssl_msgtoken = (isset($_GET['sslmsg']) && preg_match('/^[0-9a-f]{16}$/', $_GET['sslmsg'])) ? $_GET['sslmsg'] : '';
?>

<?	/* the menu and title go out now; the table is held back until its last
	   row is built, so it shows in one piece instead of row by row (each row is
	   more than output_buffering's 4 KB, so PHP would send them one at a time) */
	if (ob_get_level() > 0) @ob_flush();
	flush();
	ob_start();
	if($nb_accounts == 0 ) { ?>
		<p style="padding:14px;">There are no accounts created on this server.</p>
<? 	} else { ?>

		<style>
			/* sortable headers (Domain, Usage): look like the other headers */
			.acct-sort { color:inherit; text-decoration:none; white-space:nowrap; cursor:pointer; }
			.acct-sort:hover { color:var(--tblr-primary,#206bc4); text-decoration:none; }
		</style>
		<div class="col-12">
            <div class="card">
                <div class="table-responsive">
                  <table class="table table-vcenter card-table table-nowrap">
                    <thead>
                      <tr>
                        <th class="w-1" style="background-color:#DEF;">ID</th>
                        <th style="background-color:#DEF;"><a href="#" class="acct-sort" data-col="domain" title="Sort by domain (click again to reverse)">Domain <span class="acct-sort-arrow"><?=$sort_arrow('domain');?></span></a></th>
					<? foreach($plugin_cols_d as $pc): ?>
                        <th style="background-color:#DEF;"><?=h($pc['title']);?></th>
					<? endforeach; ?>
                        <th style="background-color:#DEF;">User</th>
					<? foreach($plugin_cols as $pc): ?>
                        <th style="background-color:#DEF;"><?=h($pc['title']);?></th>
					<? endforeach; ?>
                        <th class="w-10" style="background-color:#DEF;"><a href="#" class="acct-sort" data-col="usage" title="Sort by disk usage, biggest first (click again to reverse)">Usage <span class="acct-sort-arrow"><?=$sort_arrow('usage');?></span></a></th>
                        <th style="background-color:#DEF;">Status</th>
					<? if( $show_email ) { ?>
                        <th style="background-color:#DEF;">Email</th>
					<? } ?>
                        <th style="background-color:#DEF;">PHP Version</th>
					<? if($modphp): ?>
                        <th style="background-color:#DEF;">Handler</th>
					<? endif; ?>
                        <th style="background-color:#DEF;">Created</th>
                        <th class="w-5" style="background-color:#DEF;"></th>
                      </tr>
					<? if($nb_accounts > 1 ) { ?>
                      <tr style="background-color:#FFF;">
                        <td style="padding:4px 8px;">&nbsp;</td>
                        <td style="padding:4px 8px;">
                          <div style="position:relative;">
                            <input type="text" id="account-search" class="form-control" placeholder="Search..." title="Search in domains and user names" style="padding:6px;;padding-right:26px;line-height:8pt;font-size:10pt;border:none;" autocomplete="off">
                            <button id="account-search-clear" type="button" title="Clear" style="display:none;position:absolute;right:7px;top:50%;transform:translateY(-50%);background:none;border:none;padding:0;cursor:pointer;color:#aaa;font-size:15px;line-height:1;">&#x2715;</button>
                          </div>
						</td>
						<td style="padding:4px 8px;" colspan="<?=($show_email?5:4) + count($plugin_cols) + count($plugin_cols_d); ?>"><? if($owner_names): ?>
                          <select id="account-owner" class="form-select form-select-sm" style="width:auto;display:inline-block;font-size:10pt;" aria-label="Owner">
                            <option value="*">All owners</option>
                            <option value="">Server admin (me)</option>
                          <? foreach($owner_names as $on): ?>
                            <option value="<?=h($on);?>"<?=(($_GET['owner'] ?? '') === $on) ? ' selected' : '';?>>Reseller <?=h($on);?></option>
                          <? endforeach; ?>
                          </select>
						<? else: ?>&nbsp;<? endif; ?></td>
                        <td style="padding:4px 8px;">
                        </td>
                        <td colspan="<?=7 + ($modphp ? 1 : 0);?>" style="padding:4px 8px;"></td>
                      </tr>
					<? } ?>
                    </thead>
                    <tbody>
                    <?
                    	$i = 0;
						$DISKSPACE = `lsblk -b --output TYPE,SIZE | grep 'disk' | awk {'print \$2'}`;
                      	$DISKSPACE = round((int)($DISKSPACE)/1024/1024);
                      	if($DISKSPACE == 0)
                        	$DISKSPACE = 9999999;

                      	$results = $db->query('SELECT * FROM accounts ORDER BY '.$acct_sorts[$acct_sort]);
                      	$shelllog_on = shelllog_enabled();
                      	$acct_contacts = account_contacts();
                      	while ($row = $results->fetchArray()) {
                        	$i++;
							// version/handler, or 'off'/'off' when PHP is disabled
							list($phpversion, $phphandler) = account_php($row['domain']);
							$acct_shell = account_shell_get($row['user']);
							$domain = $row["domain"];
                    ?>
                      <tr class="account-row" data-domain="<?=h($domain);?>" data-user="<?=h($row['user']);?>" data-owner="<?=h($acct_owners[$row['user']] ?? '');?>" data-usage="<?=(int)$row['disk_usage'];?>" data-idx="<?=$i;?>" style="<?=$i>$items?'display:none;':'';?><?=($row["status"] == 'suspended'||$row["status"] == 'suspended')?'background-color:#FEE;':'';?>">
                        <td data-label="ID">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted acct-num"><?=$i;?>.</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Domain">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium"><a href="https://<?=h($domain);?>" target="_blank">
								  <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-tabler icon-tabler-link" width="24" height="24" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round">   <path stroke="none" d="M0 0h24v24H0z" fill="none"></path>   <path d="M10 14a3.5 3.5 0 0 0 5 0l4 -4a3.5 3.5 0 0 0 -5 -5l-.5 .5"></path>   <path d="M14 10a3.5 3.5 0 0 0 -5 0l-4 4a3.5 3.5 0 0 0 5 5l.5 -.5"></path></svg>							  	
								  <?=h($domain);?></a>
								  <? if(array_key_exists($domain, $zones) && $zones[$domain]["status"]!='active') { ?>
									<div class="link-warning" style="display:inline; width:22px;height:22px;overflow:none;padding:0;cursor:pointer" data-bs-toggle="popover" data-bs-title="Nameservers" data-bs-content="Change nameservers to: <?=h($zones[$domain]["nameservers"]);?>">
										<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 -4 32 32" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" stroke-linejoin="round" class="icon alert-icon icon-2">
										<path d="M12 9v4"></path>
										<path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636 -2.87l-8.106 -13.536a1.914 1.914 0 0 0 -3.274 0z"></path>
										<path d="M12 16h.01"></path>
										</svg>
									</div>
								  <? } ?>
								</div>
								<?php
									$acct_aliases = isset($aliases_by_account[$row['id']]) ? $aliases_by_account[$row['id']] : array();
									$row_has_mail = ($email_enabled && $row['has_email']);
									if(count($acct_aliases) || $row_has_mail):
								?>
								<div class="account-aliases text-muted" style="display:none;margin-top:3px;font-size:.85em;">
									<?php foreach($acct_aliases as $al): ?>
									<div>&#8627; <?=htmlspecialchars($al['alias']);?><?php if($al['is_wildcard']) echo ' <span class="badge bg-purple-lt">wildcard</span>'; ?></div>
									<?php endforeach; ?>
									<?php if($row_has_mail): ?><div>&#8627; mail.<?=h($domain);?> <span class="text-muted">(mail)</span></div><?php endif; ?>
								</div>
								<?php endif; ?>
                            </div>
                          </div>
                        </td>
					<? foreach($plugin_cols_d as $pc): ?>
                        <td data-label="<?=h($pc['title']);?>"><?=call_user_func($pc['cell'], $row);?></td>
					<? endforeach; ?>
                        <td data-label="User">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                            <?=plugin_filter('accounts.user.name', h($row["user"]), $row['user']);?>
                            <? if($show_shell && ($acct_shell === 'jailed' || $acct_shell === 'none')): $sh_lbl = $acct_shell === 'jailed' ? array('jailed shell', 'Shell access: jailed (own home only)') : array('SFTP only', 'Shell access: none, SFTP only'); ?><? if($shelllog_on): ?><a href="/shell-activity/<?=h($row['user']);?>/" class="badge ms-1 text-decoration-none" style="background:#f1f3f5;color:#495057;" title="<?=h($sh_lbl[1]);?> - see what it ran"><?=h($sh_lbl[0]);?></a><? else: ?><span class="badge ms-1" style="background:#f1f3f5;color:#495057;" title="<?=h($sh_lbl[1]);?>"><?=h($sh_lbl[0]);?></span><? endif; ?><? endif; ?>
                            <?=plugin_filter('accounts.user.badge', '', $row['user']);?>
                            </div>
                          </div>
                        </td>
					<? foreach($plugin_cols as $pc): ?>
                        <td data-label="<?=h($pc['title']);?>"><?=call_user_func($pc['cell'], $row);?></td>
					<? endforeach; ?>
                        <td data-label="Usage">
						<?
							// against the account's quota when it has one (set by its Hosting Pro package), else the server's disk
							$disk_mb = function ($mb) { return $mb > 1024 ? round($mb/1024, 1).' GB' : (int)$mb.' MB'; };
							$disk_q = (int)$row["disk_quota"];
							$disk_pct = $disk_q > 0 ? round($row["disk_usage"]*100/$disk_q, 1) : ($DISKSPACE > 0 ? round($row["disk_usage"]*100/$DISKSPACE, 1) : 0);
							$disk_bar = $disk_q > 0 ? ($disk_pct >= 100 ? ' bg-red' : ($disk_pct >= 90 ? ' bg-orange' : '')) : '';
						?>
                          <div class="d-flex">
                            <div><strong><?=$disk_mb($row["disk_usage"]);?></strong><? if($disk_q > 0): ?> <span class="text-muted">/ <?=$disk_mb($disk_q);?></span><? endif; ?> <span class="text-muted" title="<?=$disk_q > 0 ? 'Of the account\'s disk quota' : 'Of the server\'s disk (no quota)';?>">(<?=$disk_pct;?>%)</span></div>
                          </div>
                          <div class="progress progress-xs">
                            <div class="progress-bar<?=$disk_bar;?>" role="progressbar" style="width: <?=min($disk_pct, 100);?>%"></div>
                          </div>
                        </td>
                        <td class="text-muted" data-label="Status">
                        <? if($row["status"] == 'active') { ?>
                          <span class="badge bg-green-lt border">Active</span>
					    <? } else if($row["status"] == 'inactive') { ?>
                          <span class="badge bg-orange-lt border">Inactive</span>
                        <? } else if($row["status"] == 'suspended') { ?>
                          <span class="badge bg-red-lt border">Suspended</span>
                        <? } ?>
                        </td>
					<? if( $show_email ) { ?>
                        <td class="text-muted" data-label="Email">
                          <? if($row["has_email"] == true) { ?>
                          <div class="badge bg-blue-lt border text-blue">Yes</div>
                          <? } else { ?>
							<span class="text-muted" style="color:#aaa !important;"> - </span>
                          <? } ?>
                        </td>
					<? } ?>
                        <td class="text-muted" data-label="PHP Version">
						<? if($phpversion == 'off'): ?>
							<span class="badge bg-grey-lt border badge-muted" title="PHP is off: .php files are not run">No PHP</span>
						<? else: ?>
							<? $php_color = $php_version_colors[$phpversion] ?? $php_version_colors[substr($phpversion, 0, 1)] ?? '#aaa'; ?>
							<span class="badge" style="background-color:<?=$php_color;?>">PHP <?=h($phpversion);?></span>
						<? endif; ?>
                        </td>
					<? if($modphp): ?>
                        <td class="text-muted" data-label="Handler">
							<span class="text-muted" style="font-size:0.85em;"><?=$phphandler == 'off' ? '-' : ($phphandler == 'fpm' ? 'php-fpm' : $phphandler);?></span>
                        </td>
					<? endif; ?>
                        <td data-label="Created on" class="text-muted">
                              <span title="<?=date("j M Y, H:i", strtotime($row["created_at"]));?>"><?=date("j M Y", strtotime($row["created_at"]));?></span>
                        </td>
                        <td>
                          <div class="btn-list flex-nowrap">
                            <a href="#" class="btn btn-white btn-md" data-bs-toggle="modal" data-bs-target="#modal-edit-account" data-bs-user="<?=h($row["user"]);?>" data-bs-domain="<?=h($row["domain"]);?>" data-bs-phpversion="<?=h($phpversion);?>" data-bs-phphandler="<?=h($phphandler);?>" data-bs-hasemail="<?=$row["has_email"];?>" data-bs-shell="<?=h($acct_shell);?>" data-bs-contact="<?=h($acct_contacts[$row["user"]] ?? '');?>">Manage</a>
                            <a href="/account/<?=h($row["user"]);?>/?tab=config" class="btn btn-white btn-md btn-icon" title="Advanced settings" aria-label="Advanced settings for <?=h($row["user"]);?>">
                              <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M10.325 4.317c.426 -1.756 2.924 -1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543 -.94 3.31 .826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756 .426 1.756 2.924 0 3.35a1.724 1.724 0 0 0 -1.066 2.573c.94 1.543 -.826 3.31 -2.37 2.37a1.724 1.724 0 0 0 -2.572 1.065c-.426 1.756 -2.924 1.756 -3.35 0a1.724 1.724 0 0 0 -2.573 -1.066c-1.543 .94 -3.31 -.826 -2.37 -2.37a1.724 1.724 0 0 0 -1.065 -2.572c-1.756 -.426 -1.756 -2.924 0 -3.35a1.724 1.724 0 0 0 1.066 -2.573c-.94 -1.543 .826 -3.31 2.37 -2.37c1 .608 2.296 .07 2.572 -1.065z"></path><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0"></path></svg>
                            </a>
                            <? if(feature_enabled($ini, 'filemanager')) { ?>
                            <a href="#" class="btn btn-white btn-md" data-bs-toggle="modal" data-bs-target="#modal-file-manager" data-bs-user="<?=h($row["user"]);?>" data-bs-domain="<?=h($row["domain"]);?>">Files</a>
                            <? } ?>
                            <a href="#" class="btn btn-white btn-md" data-bs-toggle="modal" data-bs-target="#modal-delete-account" data-bs-user="<?=h($row["user"]);?>">Delete</a>
                          </div>
                        </td>
                      </tr>
                      <? } ?>
                    </tbody>
                  </table>
                </div>
		        <!-- the count and the pages are drawn by the script (renderAccountFooter);
		             the Domain aliases switch stays put between them -->
		        <div id="account-footer" class="card-footer d-flex flex-wrap align-items-center gap-2">
					<p id="account-count" class="m-0 text-muted"><? if($nb_accounts > $items): ?><span class="d-none d-xl-inline">Showing </span>1 to <?=$items;?> of <?=$nb_accounts;?> accounts<? else: ?>Total: <?=$nb_accounts;?> account<?=$nb_accounts>1?'s':'';?>.<? endif; ?></p>

					<style>
						/* Unchecked = dark grey; checked = primary blue (id beats Tabler's default rules). */
						#toggle-aliases { background-color:#AAA; border-color:#777; }
						#toggle-aliases:checked { background-color:var(--tblr-primary,#206bc4); border-color:var(--tblr-primary,#206bc4); }
					</style>
					<label for="toggle-aliases" class="form-check form-switch m-0" style="font-size:13px;min-height:0;line-height:16px;white-space:nowrap;padding-left:4.7rem;">
						<input class="form-check-input" type="checkbox" id="toggle-aliases" style="width:1.4rem;height:0.8rem;margin-top:2px;margin-left:-1.7rem;margin-right:0.5rem;background-size:0.8rem;;">
						<span class="form-check-label" style="cursor:pointer;color:var(--tblr-primary,#206bc4);font-weight:400;">Domain aliases</span>
					</label>

					<ul id="account-pages" class="pagination m-0 ms-auto"></ul>
				</div>
            </div>
			<?  } ?>
<? ob_end_flush(); ?>

            </div>
          </div>
        </div>
      </div>
    </div>

	<form method="post" action="/" id="create-account" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="create-account">
    <div class="modal modal-blur fade" id="modal-create-account" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Create a new account</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>To create a new account, you need a domain name that will point to this server. Ensure that the domain name is registered and has the correct nameservers.</p>
            <div class="mb-3">
              <label class="form-label">Domain Name</label>
              <input type="text" class="form-control" name="domain" id="domain" placeholder="example.com" required pattern="[a-z0-9]+[a-z0-9\-\.]*[a-z0-9]+\.[a-z]{2,}" maxlength="32" autocomplete="off">
              <div class="invalid-feedback" id="invalid-domain">
                Please enter a domain name.
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label">Username</label>
              <input type="text" class="form-control" name="user" id="user" placeholder="user1" aria-describedby="userHelpBlock" required pattern="[a-z]+[a-z0-9]{1,15}" maxlength="16" autocomplete="off">
              <small id="userHelpBlock" class="form-text text-muted" style="display:block;margin-top:8px;">
                Username must be unique, 2-16 characters long, contain letters and numbers, and must not contain spaces.
              </small>
              <div class="invalid-feedback" id="invalid-user">
                Please enter a username.
              </div>
            </div>
            <div class="row">
              <div class="col-lg-6">
                <div class="mb-3" id="pwd-container">
                  <label class="form-label">Password</label>
                  <input type="text" class="form-control" name="password" id="password" autocomplete="off" aria-describedby="passwordHelpBlock" required pattern="[^ :]{8,24}" maxlength="24">
                  <div class="pwstrength_viewport_progress"></div>
                </div>
              </div>
              <div class="col-lg-6">
                <div class="mb-3 top27">
                <input type="button" value="Generate" class="btn btn-white" onClick="$('#password').val(genPass()).pwstrength('forceUpdate');">
                <input type="button" value="Hide password" class="btn btn-white" onClick="if($(this).val()=='Hide password') { $('#password').attr('type', 'password');$(this).val('Show password'); } else {$('#password').attr('type', 'text');$(this).val('Hide password'); }">
                </div>
              </div>
              <small id="passwordHelpBlock" class="form-text text-muted" style="display:block;margin-top:-8px;">
                Your password must be 8-24 characters long, contain letters and numbers, and must not contain spaces.
              </small>
              <div class="invalid-feedback">
                Please enter a password.
              </div>
            </div>

			<?=plugin_filter('accounts.create.form', '');?>

			<div class="row mt-3">
              <div class="col-lg-6">
                <div class="mb-3">
          			<label class="form-label">PHP version:</label>
		            <select name="phpversion" class="form-select">
					<? if($modphp): ?>
						<option value="<?=$ini['php'];?>:mod_php" selected>PHP <?=$ini['php'];?> (mod_php)</option>
						<option value="<?=$ini['php'];?>:fpm">PHP <?=$ini['php'];?> (php-fpm)</option>
						<? foreach ($php_versions as $pv): if($pv == $ini['php']) continue; ?>
						<option value="<?=$pv;?>:fpm">PHP <?=$pv;?> (php-fpm)</option>
						<? endforeach; ?>
					<? else: ?>
						<? foreach ($php_versions as $pv): ?>
						<option value="<?=$pv;?>" <?=$pv == $ini['php'] ? 'selected' : '';?>>PHP <?=$pv;?><?=$pv == $ini['php'] ? ' (default)' : '';?></option>
						<? endforeach; ?>
					<? endif; ?>
						<option value="off">No PHP - static site or app</option>
        		    </select>
           		</div>
			  </div>
              <div class="col-lg-6">
                <div class="mb-3">
          			<label class="form-label">Shell access:</label>
		            <select name="shell" class="form-select">
					<? foreach (account_shell_modes() as $sh_k => $sh_l): ?>
						<option value="<?=$sh_k;?>" <?=account_shell_default() === $sh_k ? 'selected' : '';?>><?=$sh_k === 'full' ? 'Full - normal shell' : ($sh_k === 'jailed' ? 'Jailed - own home only' : 'None - SFTP only');?><?=account_shell_default() === $sh_k ? ' (default)' : '';?></option>
					<? endforeach; ?>
        		    </select>
           		</div>
			  </div>
			</div>

			<div class="mb-3 <? if($settings["dns-provider"]=='') echo 'disabled';?>">
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="adddns" checked="true" <? if($settings["dns-provider"]=='') echo 'disabled';?>>
					  <span class="form-check-label">Add DNS zone record for this domain on remote DNS servers using DNS API (<?=$settings["dns-provider"];?>)</span>
					  <span class="form-check-description">Uncheck if domain already exists in DNS.</span>
                 </label>
          	</div>
			<div class="mb-3">
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="letsencrypt" checked="true">
					  <span class="form-check-label">Obtain and install a free Let's Encrypt SSL/TLS certificate</span>
					  <span class="form-check-description">Renew automatically every 90 days. <a href="https://letsencrypt.org/repository/" target="_blank">Let's Encrypt Terms and Conditions</a> applies.</span>
                 </label>
          	</div>
				<div class="mb-3">
					<label class="form-check">
						<input class="form-check-input" type="checkbox" name="www_alias" checked="true">
						  <span class="form-check-label">Create the <b>www</b> alias for this domain</span>
						  <span class="form-check-description">Adds <code>www.&lt;domain&gt;</code> as an alias. Uncheck if the domain is already a subdomain.</span>
                 </label>
          	</div>
<? if( isset($ini["email"]) && $ini["email"]==1 ) { ?>
			<div class="mb-3">
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="email">
					  <span class="form-check-label">Configure email accounts on this domain</span>
					  <span class="form-check-description">This option will create DNS records and mail settings on local server..</span>
                 </label>
          	</div>
<? } ?>
          </div>
          <div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">
              Cancel
            </a>
            <button id="submit-btn" class="btn btn-primary" type="submit"><svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg> Create account</button>
          </div>
        </div>
      </div>
    </div>
	</form>

<form method="post" action="/" id="edit-account" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="edit-account">
    <input type="hidden" name="user" id="user-edit" value="">
    <input type="hidden" name="domain" id="domain-edit" value="">
    <div class="modal modal-blur fade" id="modal-edit-account" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Manage account <span id="user-title"></span></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>You can edit the account, but you can't change the domain or username.</p>
            <div class="mb-3">
              <label class="form-label">Domain name:</label>
              <span id="domain-title"></span>
            </div>
            <div class="row">
              <div class="col-lg-6">
                <div class="mb-3" id="pwd-container2">
                  <label class="form-label">New password:</label>
                  <input type="text" class="form-control" name="password" id="password2" autocomplete="off" aria-describedby="passwordHelpBlock2" pattern="[^ :]{8,24}" maxlength="24">
                  <div class="invalid-feedback">
                    The password must be 8-24 characters, without spaces or a colon (:).
                  </div>
                  <div class="pwstrength_viewport_progress"></div>
                </div>
              </div>
              <div class="col-lg-6">
                <div class="mb-3 top27">
                <input type="button" value="Generate" class="btn btn-white" onClick="$('#password2').val(genPass()).pwstrength('forceUpdate');">
                <input type="button" value="Hide password" class="btn btn-white" onClick="if($(this).val()=='Hide password') { $('#password2').attr('type', 'password');$(this).val('Show password'); } else {$('#password2').attr('type', 'text');$(this).val('Hide password'); }">
                </div>
              </div>
              <small id="passwordHelpBlock2" class="form-text text-muted" style="display:block;margin-top:-8px;">
                Enter a new password only if you want to change the existing one.
                Your password must be 8-24 characters long, contain letters and numbers, and must not contain spaces.
              </small>
            </div>


			<div class="row">
              <div class="col-lg-6">
                <div class="mb-3">
					<br />
          			<label class="form-label">PHP version:</label>
		            <select name="phpversion" id="phpversion" class="form-select">
						<option value="off">No PHP</option>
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
		            <div class="invalid-feedback" id="invalid-phpversion">
        		        Please select a php version to use on this account.
            		</div>
           		</div>
			  </div>

			  <? if( isset($ini["email"]) && $ini["email"]==1 ) { ?>
				<div class="col-lg-6">
			  	<div class="mb-3">
					<br />
          		  	<label class="form-label">Email:</label>
				   	<label class="form-check form-switch" style="padding-top:7px">
    					<input class="form-check-input" name="hasemail" id="hasemail" type="checkbox">
    					<span class="form-check-label">Enable email on this domain</span>
					</label>
				</div>
			  	</div>
			  <? } ?>
		    </div>

			<div class="row">
              <div class="col-lg-6">
                <div class="mb-3">
          			<label class="form-label">Contact email:</label>
					<input type="email" class="form-control" name="contact" id="contact-edit" maxlength="254" autocomplete="off" placeholder="none">
					<div class="invalid-feedback">
						Please enter a valid email address, or leave it empty.
					</div>
				</div>
			  </div>
              <div class="col-lg-6">
				<div class="text-muted mb-3" style="font-size:.8rem;padding-top:30px;">Where the account gets its messages (alerts, new sign-ins). Counts as confirmed; leave empty to remove it.</div>
			  </div>
		    </div>

			<?=plugin_filter('accounts.edit.form', '');?>

			<div class="row">
              <div class="col-lg-6">
                <div class="mb-3">
          			<label class="form-label">Shell access:</label>
		            <select name="shell" id="shell-edit" class="form-select">
					<? foreach (account_shell_modes() as $sh_k => $sh_l): ?>
						<option value="<?=$sh_k;?>"><?=$sh_k === 'full' ? 'Full - normal shell' : ($sh_k === 'jailed' ? 'Jailed - own home only' : 'None - SFTP only');?></option>
					<? endforeach; ?>
						<option value="" id="shell-other" hidden>Unchanged (set outside Reqad)</option>
        		    </select>
           		</div>
			  </div>
              <div class="col-lg-6">
				<div class="text-muted mb-3" style="font-size:.8rem;padding-top:30px;" id="shell-hint"></div>
			  </div>
		    </div>

          </div>
          <div class="modal-footer">
            <!-- Advanced settings (Alias Domains / config editor) — premium-only;
                 a version gate will be added here later. Link target is set by the
                 show.bs.modal handler from the clicked row's user. -->
            <a href="#" id="advanced-settings-link" class="btn btn-white me-auto">
              <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M10.325 4.317c.426 -1.756 2.924 -1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543 -.94 3.31 .826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756 .426 1.756 2.924 0 3.35a1.724 1.724 0 0 0 -1.066 2.573c.94 1.543 -.826 3.31 -2.37 2.37a1.724 1.724 0 0 0 -2.572 1.065c-.426 1.756 -2.924 1.756 -3.35 0a1.724 1.724 0 0 0 -2.573 -1.066c-1.543 .94 -3.31 -.826 -2.37 -2.37a1.724 1.724 0 0 0 -1.065 -2.572c-1.756 -.426 -1.756 -2.924 0 -3.35a1.724 1.724 0 0 0 1.066 -2.573c-.94 -1.543 .826 -3.31 2.37 -2.37c1 .608 2.296 .07 2.572 -1.065z"></path><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0"></path></svg>
              Advanced settings
            </a>
            <a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">
              Cancel
            </a>
            <button id="submit-btn2" class="btn btn-primary" type="submit">Save changes</button>
          </div>
        </div>
      </div>
    </div>
</form>

<form method="post" action="/" id="delete-account" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="delete-account">
    <input type="hidden" name="user" id="user-delete" value="">
    <div class="modal modal-blur fade" id="modal-delete-account" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
        <div class="modal-content">
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          <div class="modal-status bg-danger"></div>
          <div class="modal-body text-center py-4">
			<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-danger icon-lg" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="#ff2825" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="12" cy="12" r="9" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
            <h3>Delete account <span id="user-title2"></span></h3>
            <div class="text-muted">Do you really want to remove this account?</div>
          </div>
          <div class="modal-footer">
            <div class="w-100">
              <div class="row">
                <div class="col"><a href="#" class="btn btn-white w-100" data-bs-dismiss="modal">
                    Cancel
                </a></div>
                <div class="col"><button id="submit-btn3" class="btn btn-danger w-100" type="submit">
					Delete account
				</button></div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
</form>	

<?php
    include('templates/footer.php');
    if(feature_enabled($ini, 'filemanager')) include('templates/file-manager-modal.php');
?>
<script>
jQuery(document).ready(function () {
	'use strict';

	// --- "Show domain aliases" toggle (persisted in localStorage) --------------
	var showAliases = localStorage.getItem('reqad_show_aliases') === '1';
	$('#toggle-aliases').prop('checked', showAliases);
	$('.account-aliases').toggle(showAliases);
	$('#toggle-aliases').on('change', function () {
		var on = $(this).is(':checked');
		$('.account-aliases').toggle(on);
		localStorage.setItem('reqad_show_aliases', on ? '1' : '0');
	});

	// --- Async toast when the background Let's Encrypt job finishes ------------
	// The account redirected here with ?sslmsg=<token>; the cert script posts its
	// result to messages.db under that token. Poll ajax-msg until it returns the
	// alert HTML (cert installed, or failed → check SSL page), then show it once.
	var sslMsgToken = '<?= $ssl_msgtoken ?>';
	if (sslMsgToken !== '') {
		var sslMsgAttempts = 0;
		var sslMsgMax = 48;               // ~4 min ceiling (48 * 5s)
		function sslMsgPoll() {
			sslMsgAttempts++;
			$.post('/?ajax=1', { action: 'ajax-msg', token: sslMsgToken }, null, 'json')
				.done(function (r) {
					if (r && r.html) {
						$('#ssl-toast').html(r.html);
						// drop ?sslmsg so a refresh doesn't re-poll
						if (window.history && history.replaceState)
							history.replaceState(null, '', window.location.pathname);
						return;
					}
					if (sslMsgAttempts < sslMsgMax) setTimeout(sslMsgPoll, 5000);
				})
				.fail(function () {
					if (sslMsgAttempts < sslMsgMax) setTimeout(sslMsgPoll, 5000);
				});
		}
		setTimeout(sslMsgPoll, 5000);
	}

	// Account search / pagination
	var accountStart = 1;
	var accountItems = <?=$items;?>;
	var accountTotal = <?=$nb_accounts;?>;
	var svgPrev = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="15 6 9 12 15 18"></polyline></svg>';
	var svgNext = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="9 6 15 12 9 18"></polyline></svg>';

	/* the count on the left and the pages on the right; the Domain aliases
	   switch between them is never redrawn */
	function renderAccountFooter(total, start) {
		var count = '', html = '';
		if (total > accountItems) {
			var pages = Math.ceil(total / accountItems);
			var curPage = Math.floor((start - 1) / accountItems) + 1;
			count = '<span class="d-none d-xl-inline">Showing </span>' + start + ' to ' + Math.min(start + accountItems - 1, total) + ' of ' + total + ' accounts';
			html += '<li class="page-item' + (start === 1 ? ' disabled' : '') + '"><a class="page-link" href="#" data-start="' + Math.max(1, start - accountItems) + '">' + svgPrev + ' prev</a></li>';
			// 1 2 … 4 5 [6] 7 8 … 57 58 - only a window around the current page
			var shown = {}, last = 0;
			[1, 2, curPage - 2, curPage - 1, curPage, curPage + 1, curPage + 2, pages - 1, pages].forEach(function (p) { if (p >= 1 && p <= pages) shown[p] = 1; });
			Object.keys(shown).map(Number).sort(function (a, b) { return a - b; }).forEach(function (p) {
				if (p - last > 1) html += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
				html += '<li class="page-item' + (p === curPage ? ' active' : '') + '"><a class="page-link" href="#" data-start="' + ((p - 1) * accountItems + 1) + '">' + p + '</a></li>';
				last = p;
			});
			html += '<li class="page-item' + ((start + accountItems) > total ? ' disabled' : '') + '"><a class="page-link" href="#" data-start="' + (start + accountItems) + '">next ' + svgNext + '</a></li>';
		} else {
			count = 'Total: ' + total + ' account' + (total !== 1 ? 's' : '') + '.';
		}
		$('#account-count').html(count);
		$('#account-pages').html(html);
	}

	function showAccountPage(start) {
		accountStart = start;
		$('.account-row').each(function() {
			var idx = parseInt($(this).attr('data-idx'), 10);   // attr: sorting renumbers the rows
			$(this).toggle(idx >= accountStart && idx < accountStart + accountItems);
		});
		renderAccountFooter(accountTotal, accountStart);
	}
	renderAccountFooter(accountTotal, accountStart);

	/* Sorting (Domain / Usage headers). The rows are all on the page, so they
	   are reordered here and numbered again; the choice goes into a cookie the
	   page reads, so the next visit comes already sorted. Domain = A-Z first,
	   Usage = biggest first; a second click reverses. Same order as SQLite's. */
	var accountSort = <?=json_encode($acct_sort);?>;
	var sortSvg = <?=json_encode($sort_svg);?>;
	function drawSortArrows() {
		$('.acct-sort').each(function () {
			var col = $(this).data('col'), svg = sortSvg.both;
			if (accountSort === col) svg = col === 'usage' ? sortSvg.down : sortSvg.up;
			else if (accountSort === col + '-desc') svg = sortSvg.down;
			else if (accountSort === col + '-asc') svg = sortSvg.up;
			$(this).find('.acct-sort-arrow').html(svg);
		});
	}
	function sortAccounts() {
		var rows = $('.account-row').get();
		if (!rows.length) return;
		var dom = function (r) { return String(r.getAttribute('data-domain')); };
		var byDomain = function (a, b) { var x = dom(a), y = dom(b); return x < y ? -1 : (x > y ? 1 : 0); };
		var use = function (r) { return parseInt(r.getAttribute('data-usage'), 10) || 0; };
		rows.sort(function (a, b) {
			switch (accountSort) {
				case 'domain-desc': return byDomain(b, a);
				case 'usage':       return (use(b) - use(a)) || byDomain(a, b);
				case 'usage-asc':   return (use(a) - use(b)) || byDomain(a, b);
				default:            return byDomain(a, b);
			}
		});
		var $body = $(rows[0]).parent();
		rows.forEach(function (r, i) {
			r.setAttribute('data-idx', i + 1);
			$(r).find('.acct-num').text((i + 1) + '.');
			$body.append(r);
		});
		accountStart = 1;
		filterAccounts();   // shows page 1, or the rows a search / owner picks
	}
	$('.acct-sort').on('click', function (e) {
		e.preventDefault();
		var col = $(this).data('col');
		if (col === 'usage') accountSort = accountSort === 'usage' ? 'usage-asc' : 'usage';
		else                 accountSort = accountSort === 'domain' ? 'domain-desc' : 'domain';
		document.cookie = 'reqad_accounts_sort=' + accountSort + '; path=/; max-age=31536000; SameSite=Strict; Secure';
		drawSortArrows();
		sortAccounts();
	});

	$('#account-footer').on('click', '.page-link', function(e) {
		e.preventDefault();
		if ($(this).closest('.page-item').hasClass('disabled')) return;
		showAccountPage(parseInt($(this).data('start')));
	});

	/* the search box filters as you type (Escape clears it) and, with
	   resellers, the Owner select */
	function filterAccounts() {
		var q = ($('#account-search').val() || '').toLowerCase().trim();
		var owner = $('#account-owner').length ? $('#account-owner').val() : '*';
		if (q === '' && owner === '*') { showAccountPage(accountStart); return; }
		var shown = 0;
		$('.account-row').each(function() {
			var matches = (q === '' || String($(this).attr('data-domain')).toLowerCase().indexOf(q) !== -1
					|| String($(this).attr('data-user')).toLowerCase().indexOf(q) !== -1)
				&& (owner === '*' || String($(this).attr('data-owner')) === owner);
			$(this).toggle(matches);
			if (matches) shown++;
		});
		var what = [];
		if (q !== '') what.push('for &ldquo;' + $('<span>').text(q).html() + '&rdquo;');
		if (owner !== '*') what.push(owner === '' ? 'owned by you' : 'of reseller ' + $('<span>').text(owner).html());
		$('#account-count').html(shown + ' account' + (shown !== 1 ? 's' : '') + ' ' + what.join(', '));
		$('#account-pages').html('');
	}

	$('#account-search').on('input', function() {
		$('#account-search-clear').toggle($(this).val() !== '');
		accountStart = 1;
		filterAccounts();
	}).on('keydown', function(e) {
		if (e.key === 'Escape') clearAccountSearch();
	});
	$('#account-owner').on('change', filterAccounts);
	if ($('#account-owner').length && $('#account-owner').val() !== '*') filterAccounts();

	$('#account-search-clear').on('click', clearAccountSearch);

	function clearAccountSearch() {
		$('#account-search').val('');
		$('#account-search-clear').hide();
		filterAccounts();
	}

	$('[data-bs-toggle="popover"]').popover({
		html: true
	}).on('shown.bs.popover', function(e){
		// get the dom element that the popover points to
		var el = $(e.target);
		// get the popover dom obj
		var po = $('#' + el.attr('aria-describedby'));
		// get the title
		var poh = po.find('.popover-header');
		poh.append('<sup class="popover-close ms-3" style="cursor:pointer;">&times;</sup>');

		// get the close button that we just added
		var cb = poh.find('.popover-close');

		// get the bootstrap popover obj
		var bpo = bootstrap.Popover.getInstance(e.target);

		cb.on('click', function(e) {
		bpo.hide();
		});
	});

	$("#modal-create-account").on('shown.bs.modal', function() {
		$('#domain').focus();
	});
	$("#create-account").submit(function(event) {
		event.preventDefault();
		if ($('#create-account')[0].checkValidity() === false) {
			event.stopPropagation();
			// show the messages of every field that is still wrong, not only the domain's
			var u = $('#user').val();
			if (!$('#user').is(':valid')) {
				$('#invalid-user').text(u == '' ? 'Please enter a username.' : 'Username must start with a letter and be 2-16 lowercase letters and numbers.');
			}
			$("#create-account").addClass('was-validated');
			$('#create-account').find(':invalid').not('form').first().focus();
		} else {
		if($('#domain').is(':valid')) {
			jQuery.ajax({
			method: "POST",
			url: "./ajax-domain/",
			data: { action: 'ajax-domain', domain: $('#domain').val() }
			}).done(function( msg ) {
			if(msg != '') {
				$('#invalid-domain').html(msg);
				$('#domain').addClass('is-invalid');
				$('#domain').removeClass('was-validated');
				$("#create-account").removeClass('was-validated');
			} else {
				$('#invalid-domain').html('');
				$('#domain').removeClass('is-invalid');
				$('#domain').addClass('was-validated');
				//console.log('domain ok');
				if ($('#user').is(':valid')) {
				jQuery.ajax({
					method: "POST",
					url: "./ajax-user/",
					data: { action: 'ajax-user', user: $('#user').val() }
				}).done(function( msg ) {
					if(msg != '') {
						$('#invalid-user').html(msg);
						$('#user').addClass('is-invalid');
						$('#user').removeClass('was-validated');
						$("#create-account").removeClass('was-validated');
					} else {
						$('#invalid-user').html('');
						$('#user').removeClass('is-invalid');
						$('#user').addClass('was-validated');
						// console.log('user ok');
						$("#create-account").addClass('was-validated');
						if($('#create-account').is(':valid')) {
							$('#submit-btn').html('Creating account ...');
							$('#submit-btn').prop('disabled', true);
							$("#create-account").unbind('submit').submit();
						}
					}
				});
				}
			}
			});
		}
		}
  	});

	$('#edit-account').on('show.bs.modal', function (event) {
		// Button that triggered the modal
		var button = event.relatedTarget;
		// Extract info from data-bs-* attributes
		var user = button.getAttribute('data-bs-user');
		var domain = button.getAttribute('data-bs-domain');
		var phpversion = button.getAttribute('data-bs-phpversion');
		var phphandler = button.getAttribute('data-bs-phphandler');
		if(button.getAttribute('data-bs-hasemail')==true)
			var hasemail = true;
		else
			var hasemail = false;
		$('#user-edit').val(user);
		$('#user-title').text(user);
		$('#domain-edit').val(domain);
		$('#domain-title').text(domain);
		$('#password2').val('');
		$('#edit-account .is-invalid').removeClass('is-invalid');
		// Advanced settings (premium) — point the link at this account's page
		$('#advanced-settings-link').attr('href', '/account/' + user + '/');
	<?php if($modphp): ?>
		$('#phpversion').val(phpversion == 'off' ? 'off' : phpversion + ':' + phphandler);
	<?php else: ?>
		$('#phpversion').val(phpversion);
	<?php endif; ?>
		$('#hasemail').prop( "checked", hasemail);
		$('#contact-edit').val(button.getAttribute('data-bs-contact') || '');
		var shell = button.getAttribute('data-bs-shell') || 'full';
		// full shell access is off on this server (root_access=0), but this account still has it
		var fullOff = shell === 'full' && !$('#shell-edit option[value="full"]').length;
		$('#shell-other').prop('hidden', shell !== 'other' && !fullOff).text(fullOff ? 'Full - not allowed here, choose one' : 'Unchanged (set outside Reqad)');
		$('#shell-edit').val(shell === 'other' || fullOff ? '' : shell).trigger('change');
		if (fullOff) $('#shell-hint').text('Full shell access is off on this server (root_access=0). The next Reqad update switches this account to Jailed; choose Jailed or None to do it now.');
  	});

	$("#edit-account").submit(function(event) {
		event.preventDefault();
		// the password is optional here: only a typed one is checked (pattern);
		// mark just the wrong fields, so the empty ones get no green tick
		var form = $('#edit-account');
		form.find('.is-invalid').removeClass('is-invalid');
		if (form[0].checkValidity() === false) {
			var bad = form.find('input:invalid, select:invalid');
			bad.addClass('is-invalid');
			bad.first().focus();
			return;
		}
		$('#submit-btn2').prop('disabled', true);
		form.unbind('submit').submit();
  	});
	$('#edit-account').on('input change', '.is-invalid', function() {
		if (this.checkValidity()) $(this).removeClass('is-invalid');
	});

	$('#delete-account').on('show.bs.modal', function (event) {
		//console.log(event);
		// Button that triggered the modal
		var button = event.relatedTarget;
		// Extract info from data-bs-* attributes
		var user = button.getAttribute('data-bs-user');
		$('#user-delete').val(user);
		$('#user-title2').text(user);
  	});

	$("#delete-account").submit(function(event) {
		$('#submit-btn3').prop('disabled', true).text('Deleting ...');
		$("#delete-account").unbind('submit').submit();
  	});

	// Shell access: one line on what the choice means
	var shellHints = {
		full:   'SSH, cron and the web terminal see the whole server, as today (other accounts\' files stay closed by permissions).',
		jailed: 'SSH, cron and the web terminal run in a sandbox: own home only, own processes only. sudo, su and mail() from the shell do not work there.',
		none:   'No SSH login and no web terminal; SFTP still works (own home only). Cron jobs still run, in the sandbox.',
		'':     'This account has a shell Reqad did not set; it is left as it is.'
	};
	$('#shell-edit').on('change', function () { $('#shell-hint').text(shellHints[$(this).val()] || ''); });
});
</script>
</body>
</html>
