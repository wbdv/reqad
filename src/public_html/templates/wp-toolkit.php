<?php
#phpinfo(32);
	$settings = array();
	$results = $db->query('SELECT name,value FROM settings');
	while ($row = $results->fetchArray()) {
		#echo $row["name"].' = '.$row["value"].'<br>';
		$settings_name = $row["name"];
		$settings[$settings_name] = $row["value"];
	}
	#echo "<pre>"; print_r($settings);exit;
	/* keep the message of an action (Install) that ran before the page */
	list($wp_versions, $stable_err) = wp_stable_versions();
	if (empty($errmsg))
		$errmsg = $stable_err;
	$wp_latest = array_search('latest', $wp_versions);

	include('templates/header.php');	
?>
        <!-- Page title -->
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <!-- Page pre-title -->
                <div class="page-pretitle">
                  Wordpress Toolkit
                </div>
                <h2 class="page-title">
                  List of Wordpress Websites
                </h2>
              </div>
              <div class="col-auto ms-auto d-print-none">
                <div class="btn-list flex-column flex-sm-row">
                  <a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal-wp-install">
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    Install Wordpress
                  </a>
                  <a href="#" class="btn btn-white" id="btn-wp-rescan">
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-tabler icons-tabler-outline icon-tabler-refresh" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none" /><path d="M20 11a8.1 8.1 0 0 0 -15.5 -2m-.5 -4v4h4" /><path d="M4 13a8.1 8.1 0 0 0 15.5 2m.5 4v-4h-4" /></svg>
                    Rescan Wordpress
                  </a>
                </div>
              </div>
            </div>
        </div>

		<? if(isset($errmsg) && $errmsg != '') { ?>
          <div class="alert alert-warning" role="alert" style="background:#FFE;">
            <div class="d-flex">
				<div style="width:55px;">
                	<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-danger icon-md" width="48" height="48" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M12 9v2m0 4v.01"></path><path d="M5 19h14a2 2 0 0 0 1.84 -2.75l-7.1 -12.25a2 2 0 0 0 -3.5 0l-7.1 12.25a2 2 0 0 0 1.75 2.75"></path></svg>
             	</div>
             	<div>
				 <h3 class="text-danger" style="margin-top:6px;margin-bottom:0">Error</h3>
				 <div class="text-danger"><?=str_replace('Error: ', '', clean($errmsg));?></div>
              	</div>
            </div>
          </div>
		<? } ?>
		<? if(isset($successmsg) && $successmsg != '') { ?>
          <div class="alert alert-success" role="alert" style="background:#EFE;">
            <div class="d-flex">
				<div style="width:55px;">
					<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-success icon-md icon-tabler-circle-check" width="48" height="48" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="12" cy="12" r="9" /><path d="M9 12l2 2l4 -4" /></svg>
              	</div>
              	<div>
                	<h3 class="text-success" style="margin-top:6px;margin-bottom:0">Success</h3>
                	<div class="text-success"><?=clean($successmsg);?></div>
              	</div>
            </div>
          </div>
		<? } ?>

		<?
			/* every site is drawn; search, the two status filters, sorting and the
			   pages work on the rows in the browser (wptk-* below), like Accounts */
			$wp_rows = array();
			$results = $db->query('SELECT * FROM wordpress');
			while ($results && ($row = $results->fetchArray(SQLITE3_ASSOC)))
				$wp_rows[] = $row;
			$wp_total = count($wp_rows);
			$wp_per_page = 10;

			/* Sort order: the Domain / Created At headers (the script sorts the rows
			   and keeps the choice in a cookie, so the next visit comes in that order).
			   Domain = A-Z first, Created = newest first; a second click reverses. */
			$wp_sort = (string)($_COOKIE['reqad_wptk_sort'] ?? '');
			if (!in_array($wp_sort, array('domain', 'domain-desc', 'created', 'created-asc'), true))
				$wp_sort = 'domain';
			$wp_key = function ($r) { return strtolower($r['domain'].'/'.trim((string)$r['path'], '/')); };
			usort($wp_rows, function ($a, $b) use ($wp_sort, $wp_key) {
				$ta = (int)strtotime((string)$a['created_at']);
				$tb = (int)strtotime((string)$b['created_at']);
				switch ($wp_sort) {
					case 'domain-desc': return strcmp($wp_key($b), $wp_key($a));
					case 'created':     return ($tb <=> $ta) ?: strcmp($wp_key($a), $wp_key($b));
					case 'created-asc': return ($ta <=> $tb) ?: strcmp($wp_key($a), $wp_key($b));
					default:            return strcmp($wp_key($a), $wp_key($b));
				}
			});
			$sort_svg = array(
				'up'   => "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 10l3 -3l3 3'/></svg>",
				'down' => "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 6l3 3l3 -3'/></svg>",
				'both' => "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' width='16' height='16' style='opacity:.35'><path fill='none' stroke='currentColor' stroke-linecap='round' stroke-linejoin='round' stroke-width='1' d='M5 6l3 -3l3 3M5 10l3 3l3 -3'/></svg>",
			);
			/* the arrow a header shows for the current order */
			$sort_arrow = function ($col) use ($wp_sort, $sort_svg) {
				if ($wp_sort === $col)          return $col === 'created' ? $sort_svg['down'] : $sort_svg['up'];
				if ($wp_sort === $col.'-desc')  return $sort_svg['down'];
				if ($wp_sort === $col.'-asc')   return $sort_svg['up'];
				return $sort_svg['both'];
			};

			/* the filters list only the values some site has, with their counts */
			$wp_site_states = array('active' => 'Active', 'inactive' => 'Inactive', 'suspended' => 'Suspended', 'maintenance' => 'Maintenance');
			$wp_core_states = array('latest' => 'Latest', 'outdated' => 'Outdated', 'insecure' => 'Insecure', 'unknown' => 'Unknown');
			$wp_counts = array();
			foreach ($wp_rows as $row) {
				$st = (string)$row['status'];
				$wp_counts['site:'.$st] = ($wp_counts['site:'.$st] ?? 0) + 1;
				$cs = $wp_versions[(string)$row['wp_version']] ?? 'unknown';
				$wp_counts['core:'.$cs] = ($wp_counts['core:'.$cs] ?? 0) + 1;
			}
			$wp_select_style = 'width:auto;display:inline-block;font-size:10pt;';
		?>
		<style>
			/* sortable headers (Domain, Created At): look like the other headers */
			.wptk-sort { color:inherit; text-decoration:none; white-space:nowrap; cursor:pointer; }
			.wptk-sort:hover { color:var(--tblr-primary,#206bc4); text-decoration:none; }
		</style>
		<div class="col-12">
            <div class="card">
			<div class="table-responsive">
				<table class="table table-vcenter card-table table-nowrap">
				<thead>
					<tr>
						<th class="w-1" style="background-color:#DEF;">ID</th>
						<th style="background-color:#DEF;"><a href="#" class="wptk-sort" data-col="domain" title="Sort by domain (click again to reverse)">Domain <span class="wptk-sort-arrow"><?=$sort_arrow('domain');?></span></a></th>
						<th style="background-color:#DEF;">Title</th>
						<th style="background-color:#DEF;" colspan="2">WP Version</th>
						<th style="background-color:#DEF;">Comments</th>
						<th style="background-color:#DEF;">Status</th>
						<th style="background-color:#DEF;"><a href="#" class="wptk-sort" data-col="created" title="Sort by date, newest first (click again to reverse)">Created At <span class="wptk-sort-arrow"><?=$sort_arrow('created');?></span></a></th>
						<th class="w-5" style="background-color:#DEF;"></th>
					</tr>
				<? if ($wp_total > 1) { ?>
					<tr style="background-color:#FFF;">
						<td style="padding:4px 8px;">&nbsp;</td>
						<td style="padding:4px 8px;" colspan="2">
							<div style="position:relative;max-width:350px;">
								<input type="text" id="wptk-search" class="form-control" placeholder="Search..." title="Search in domains, titles, user names and comments" style="padding:6px;;padding-right:26px;line-height:8pt;font-size:10pt;border:none;" autocomplete="off">
								<button id="wptk-search-clear" type="button" title="Clear" style="display:none;position:absolute;right:7px;top:50%;transform:translateY(-50%);background:none;border:none;padding:0;cursor:pointer;color:#aaa;font-size:15px;line-height:1;">&#x2715;</button>
							</div>
						</td>
						<td style="padding:4px 8px;" colspan="2">
							<select id="wptk-core" class="form-select form-select-sm" style="<?=$wp_select_style;?>" aria-label="WordPress version">
								<option value="">All versions</option>
							<? foreach ($wp_core_states as $k => $label) if (!empty($wp_counts['core:'.$k])) { ?>
								<option value="<?=h($k);?>"><?=h($label);?> (<?=(int)$wp_counts['core:'.$k];?>)</option>
							<? } ?>
							</select>
						</td>
						<td style="padding:4px 8px;"></td>
						<td style="padding:4px 8px;">
							<select id="wptk-status" class="form-select form-select-sm" style="<?=$wp_select_style;?>" aria-label="Status">
								<option value="">All statuses</option>
							<? foreach ($wp_site_states as $k => $label) if (!empty($wp_counts['site:'.$k])) { ?>
								<option value="<?=h($k);?>"><?=h($label);?> (<?=(int)$wp_counts['site:'.$k];?>)</option>
							<? } ?>
							</select>
						</td>
						<td colspan="2" style="padding:4px 8px;"></td>
					</tr>
				<? } ?>
				</thead>
				<tbody>
					<?
						$i=0;
						foreach ($wp_rows as $row) {
                        	$i++;
							$wp_version = (string)$row['wp_version'];
							$core_state = $wp_versions[$wp_version] ?? 'unknown';
							$wp_sub = trim((string)$row['path'], '/');
							$wp_title = wordpress_title_garbled((string)$row['title']) ? '' : (string)$row['title'];
							$wp_title_short = function_exists('mb_strimwidth') ? mb_strimwidth($wp_title, 0, 80, '…', 'UTF-8') : (strlen($wp_title) > 80 ? substr($wp_title, 0, 79).'…' : $wp_title);
							$wp_search = (function_exists('mb_strtolower') ? 'mb_strtolower' : 'strtolower')($row['domain'].($wp_sub !== '' ? '/'.$wp_sub : '').' '.$wp_title.' '.$row['user'].' '.$row['comments']);
					?>
					<tr class="wptk-row" data-idx="<?=$i;?>" data-domain="<?=h($wp_key($row));?>" data-created="<?=(int)strtotime((string)$row['created_at']);?>" data-status="<?=h($row['status']);?>" data-core="<?=h($core_state);?>" data-search="<?=h($wp_search);?>"<?=$i > $wp_per_page ? ' style="display:none;"' : '';?>>
                        <td data-label="ID">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted wptk-num"><?=$i;?>.</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Domain">
                          <div class="d-flex">
                            <div class="flex-fill">
								<div class="font-weight-medium"><a href="https://<?=h($row["domain"].($wp_sub !== '' ? '/'.$wp_sub.'/' : ''));?>" target="_blank" rel="noopener">
								  <svg xmlns="http://www.w3.org/2000/svg" class="icon icon-tabler icon-tabler-link" width="24" height="24" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round">   <path stroke="none" d="M0 0h24v24H0z" fill="none"></path>   <path d="M10 14a3.5 3.5 0 0 0 5 0l4 -4a3.5 3.5 0 0 0 -5 -5l-.5 .5"></path>   <path d="M14 10a3.5 3.5 0 0 0 -5 0l-4 4a3.5 3.5 0 0 0 5 5l.5 -.5"></path></svg>
								  <?=h($row["domain"]);?><? if ($wp_sub !== '') { ?><span class="text-muted">/<?=h($wp_sub);?></span><? } ?></a></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Title">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted"<?=$wp_title_short !== $wp_title ? ' title="'.h($wp_title).'"' : '';?>><?=h($wp_title_short);?></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="WP Version">
                          <div class="d-flex">
                            <div class="flex-fill">
                              	<div class="text-muted"><?=h($wp_version);?></div>
                            </div>
                          </div>
                        </td>
                        <td>
                          <div class="d-flex">
                            <div class="flex-fill">
                              	<div class="text-muted">
								<? if($core_state == 'latest') { ?>
		                        	<span class="badge bg-success">Latest</span>
								<? } else if($core_state == 'outdated') { ?>
		                        	<span class="badge bg-orange">Outdated</span>
								<? } else if($core_state == 'insecure') { ?>
		                        	<span class="badge bg-red">Insecure</span>
								<? } ?>
								</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Comments">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted"><?=$row['comments']!=''?h($row['comments']):'-';?></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Status">
                          <div class="d-flex">
                            <div class="flex-fill">
							<? if($row["status"] == 'active') { ?>
	                        	<span class="badge bg-success">Active</span>
					    	<? } else if($row["status"] == 'inactive') { ?>
                          		<span class="badge bg-orange">Inactive</span>
                        	<? } else if($row["status"] == 'suspended') { ?>
                          		<span class="badge bg-danger">Suspended</span>
						  	<? } else if($row["status"] == 'maintenance') { ?>
                          		<span class="badge bg-danger">Maintenance</span>
                        	<? } ?>
                            </div>
                          </div>
                        </td>
                        <td data-label="Created on" class="text-muted">
                              <div class="font-weight-medium"><?=date("M jS, Y - H:i", strtotime($row["created_at"]));?></div>
                        </td>
                        <td>
                          <div class="btn-list flex-nowrap">
                            <a href="/wp-toolkit/<?=(int)$row["id"];?>/" class="btn btn-white btn-md">Manage</a>
                            <form method="post" action="./wp-toolkit/" target="_blank" style="display:inline;margin:0;">
                            <input type="hidden" name="action" value="wp-auto-login">
                            <input type="hidden" name="user" value="<?=htmlspecialchars($row["user"], ENT_QUOTES);?>">
                            <input type="hidden" name="id" value="<?=(int)$row["id"];?>">
                            <button type="submit" class="btn btn-white btn-md">Login</button></form>
                            <?=plugin_filter('wptoolkit.site_buttons', '', $row);?>
<? /*                            <a href="#" class="btn btn-white disabled" data-bs-toggle="modal" data-bs-target="#modal-wp-clone" data-bs-user="<?=$row["user"];?>">Clone</a> */ ?>
                          </div>
                        </td>
					</tr>
					<? } ?>
					<tr id="wptk-none"<?=$wp_total ? ' style="display:none;"' : '';?>>
						<td colspan="9" class="text-center text-muted py-4"><?=$wp_total ? 'No WordPress sites match the search or filter.' : 'No WordPress sites yet. Install one, or rescan to find the ones already on the server.';?></td>
					</tr>
				</tbody>
           		</table>
            </div>
			<div id="wptk-footer" class="card-footer d-flex flex-wrap align-items-center gap-2">
				<p id="wptk-count" class="m-0 text-muted"><? if ($wp_total > $wp_per_page) { ?><span class="d-none d-xl-inline">Showing </span>1 to <?=$wp_per_page;?> of <?=$wp_total;?> WordPress sites<? } else { ?>Total: <?=$wp_total;?> WordPress site<?=$wp_total != 1 ? 's' : '';?>.<? } ?></p>
				<ul id="wptk-pages" class="pagination m-0 ms-auto"></ul>
			</div>
            </div>
        </div>




		<form method="post" action="/" id="wp-install" class="needs-validation" novalidate="" style="padding-left:14px;margin-left:-14px;">
		<input type="hidden" name="action" value="wp-install">
		<div class="modal modal-blur fade" id="modal-wp-install" tabindex="-1" role="dialog" aria-hidden="true">
      	<div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Install Wordpress</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
		  	<p>You can install Wordpress in just few seconds. Database is created automatically.</p>

			<div class="mb-3">
				<div class="form-label">Select domain:</div>
				<select class="form-select" name="domain" id="domain" required>
				<?
					/* every site: the accounts' main domains, then their addon domains and subdomains */
					$wp_sites = array();
					$results = $db->query('SELECT user, domain FROM accounts ORDER BY domain');
					while ($results && ($row = $results->fetchArray(SQLITE3_ASSOC)))
						$wp_sites[strtolower($row['domain'])] = $row['user'];
					$wp_addons = array();
					foreach (addon_domain_list($ini) as $d => $a)
						if (!isset($wp_sites[strtolower($d)]))
							$wp_addons[strtolower($d)] = $a['user'];
					ksort($wp_addons);
				?>
					<optgroup label="Main domains">
				<?	foreach ($wp_sites as $d => $u) { ?>
					<option value="<?=h($d);?>"><?=h($d);?></option>
				<? 	} ?>
					</optgroup>
				<?	if ($wp_addons) { ?>
					<optgroup label="Addon domains and subdomains">
				<?	foreach ($wp_addons as $d => $u) { ?>
					<option value="<?=h($d);?>"><?=h($d);?> (<?=h($u);?>)</option>
				<? 	} ?>
					</optgroup>
				<?	} ?>
				</select>
				<div id="invalid-domain" class="invalid-feedback">
					Please select another domain.
				</div>
				<span class="form-check-description">Note: Please select a domain whose folder (public_html for a main domain, the site's own folder for an addon domain) is empty.</span>
				<br/>
				<div class="row">
					<div class="col-lg-12">
						<label class="form-label">Site title:</label>
						<input type="text" name="title" value="Default Wordpress Site" class="form-control" placeholder="Default Wordpress Site" required><br/>
						<div id="invalid-title" class="invalid-feedback">
							Please choose a site title.
						</div>
					</div>
				</div>
				<div class="row">
					<div class="col-lg-6">
						<label class="form-label">User:</label>
						<input type="text" name="user" id="user" value="" class="form-control" required  pattern="[a-z][a-z0-9]{1,11}" maxlength="12" autocomplete="off">
						<div class="invalid-feedback">
							Please choose a username.
						</div>
						<small class="form-text text-warning" id="user-hint" hidden></small>
						<script>
						/* only a hint (the install takes the name): shown while it is one password guessers try first */
						document.getElementById('user').addEventListener('input', function () {
							var v = this.value.trim(), h = document.getElementById('user-hint');
							h.hidden = ['admin', 'administrator', 'root', 'user', 'test', 'demo', 'wordpress', 'wp'].indexOf(v.toLowerCase()) < 0;
							h.textContent = h.hidden ? '' : '"' + v + '" is the first user name password guessers try.';
						});
						</script>
						<br />
					</div>
				</div>
				<div class="row">
					<div class="col-lg-6">
						<label class="form-label">Password:</label>
						<input type="text" class="form-control" name="password" id="password" autocomplete="off" aria-describedby="passwordHelpBlock" required pattern="[^ ]{8,24}" maxlength="24">
						<div class="pwstrength_viewport_progress"></div>
						<div class="invalid-feedback">
							<br>
							Please enter a password.
						</div>
					</div>
					<div class="col-lg-6">
						<div class="mb-3 top27">
							<input type="button" value="Generate" class="btn btn-white" onClick="$('#password').val(genPass()).pwstrength('forceUpdate');">
							<input type="button" value="Hide password" class="btn btn-white" onClick="if($(this).val()=='Hide password') { $('#password').attr('type', 'password');$(this).val('Show password'); } else {$('#password').attr('type', 'text');$(this).val('Hide password'); }">
						</div>
					</div>
					<small id="passwordHelpBlock" class="form-text text-muted" style="display:block;">
							Your password must be 8-24 characters long, contain letters and numbers, and must not contain spaces.
					</small>
				</div>
				<br/>
				<div class="row">
					<div class="col-lg-12">
						<label class="form-label">Email:</label>
        	        	<input type="text" class="form-control" name="email" id="email" placeholder="user@example.com" autocomplete="off" required pattern="[A-Za-z0-9\+\-_\.]{1,32}@[a-z0-9\-\.]{2,32}\.[a-z]{2,10}.*" maxlength="256">
					</div>
				</div>
			</div>
		</div>
		<div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">
              Cancel
            </a>
			<input type="submit" id="submit-btn" class="btn btn-primary" value="Install Wordpress" />
          </div>
        </div>
      	</div>
    	</div>
		</form>


	<?php
    include('templates/footer.php');
?>
<script>
jQuery(document).ready(function () {
	'use strict';
	$('.alert-warning').delay(5000).fadeOut(2000);
	$('.alert-success').delay(5000).fadeOut(2000);
	$('#wp-install').on('submit', function (event) {
		event.preventDefault();
		event.stopPropagation();
		var button = event.relatedTarget;
		jQuery.ajax({
			method: "POST",
			url: "./ajax-wp-install/",
			data: { action: 'ajax-wp-install', domain: $('#domain').val() }
			}).done(function( msg ) {
			if(msg != 'OK') {
				$('#invalid-domain').html(msg);
				$('#domain').addClass('is-invalid');
				$('#domain').removeClass('was-validated');
				$("#create-account").removeClass('was-validated');
		//		console.log(msg);
			} else {
				$('#invalid-domain').html('');
				$('#domain').removeClass('is-invalid');
				$('#domain').addClass('was-validated');
		//		console.log('domain ok');
				
				$("#wp-install").addClass('was-validated');
				if($('#wp-install').is(':valid')) {
					$('#submit-btn').prop('value', 'Installing Wordpress ...');
					$('#submit-btn').prop('disabled', true);
					$('#wp-install').unbind('submit').submit();
				}
			}
		});
	});

	/* Search, the two status filters, sorting and pages, as on the Accounts and
	   Email lists. Every site is in the table; the rows that match are shown a
	   page at a time. Search / filters / page stay in the address (?q=&status=
	   &version=&page=), so Rescan (a reload) or Back from Manage keeps them. */
	var wptkSvgPrev = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="15 6 9 12 15 18"></polyline></svg>';
	var wptkSvgNext = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="9 6 15 12 9 18"></polyline></svg>';
	var wptkTotal = $('.wptk-row').length;
	var wptkPer = <?=(int)$wp_per_page;?>;
	var wptkPage = 1;
	(function () {
		var u = new URLSearchParams(window.location.search);
		var pick = function (sel, v) {
			if (v && $(sel + ' option').filter(function () { return this.value === v; }).length) $(sel).val(v);
		};
		if (u.get('q')) { $('#wptk-search').val(u.get('q')); $('#wptk-search-clear').show(); }
		pick('#wptk-status', u.get('status'));
		pick('#wptk-core', u.get('version'));
		wptkPage = Math.max(1, parseInt(u.get('page') || '1', 10) || 1);
	})();

	function wptkEsc(t) { return $('<span>').text(t).html(); }

	function wptkSaveState() {
		if (!(window.history && history.replaceState)) return;
		var u = new URLSearchParams();
		var q = ($('#wptk-search').val() || '').trim();
		if (q !== '') u.set('q', q);
		if ($('#wptk-status').val()) u.set('status', $('#wptk-status').val());
		if ($('#wptk-core').val()) u.set('version', $('#wptk-core').val());
		if (wptkPage > 1) u.set('page', wptkPage);
		var qs = u.toString();
		history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : ''));
	}

	function wptkDraw() {
		var q = ($('#wptk-search').val() || '').toLowerCase().trim();
		var st = $('#wptk-status').val() || '', core = $('#wptk-core').val() || '';
		var matched = $('.wptk-row').filter(function () {
			var $r = $(this);
			return (q === '' || String($r.attr('data-search')).indexOf(q) !== -1)
				&& (st === '' || $r.attr('data-status') === st)
				&& (core === '' || $r.attr('data-core') === core);
		});
		var total = matched.length;
		var pages = Math.max(1, Math.ceil(total / wptkPer));
		if (wptkPage > pages) wptkPage = pages;
		var first = (wptkPage - 1) * wptkPer;
		$('.wptk-row').hide();
		matched.slice(first, first + wptkPer).show();
		$('#wptk-none').toggle(total === 0);

		/* the count on the left: what is shown, and what picked it */
		var what = [];
		if (q !== '') what.push('for &ldquo;' + wptkEsc(q) + '&rdquo;');
		if (core !== '') what.push(wptkEsc($('#wptk-core option:selected').text().replace(/\s*\(\d+\)$/, '').toLowerCase()) + ' version');
		if (st !== '') what.push(wptkEsc($('#wptk-status option:selected').text().replace(/\s*\(\d+\)$/, '').toLowerCase()));
		var by = what.length ? ' (' + what.join(', ') + ')' : '';
		var count;
		if (total > wptkPer)
			count = '<span class="d-none d-xl-inline">Showing </span>' + (first + 1) + ' to ' + Math.min(first + wptkPer, total) + ' of ' + total + ' WordPress site' + (total !== 1 ? 's' : '') + by;
		else if (what.length)
			count = total + ' of ' + wptkTotal + ' WordPress site' + (wptkTotal !== 1 ? 's' : '') + by;
		else
			count = 'Total: ' + total + ' WordPress site' + (total !== 1 ? 's' : '') + '.';
		$('#wptk-count').html(count);

		/* the pages on the right: 1 2 … 4 5 [6] 7 8 … 57 58 */
		var html = '';
		if (pages > 1) {
			html += '<li class="page-item' + (wptkPage === 1 ? ' disabled' : '') + '"><a class="page-link" href="#" data-page="' + (wptkPage - 1) + '">' + wptkSvgPrev + ' prev</a></li>';
			var shown = {}, last = 0;
			[1, 2, wptkPage - 2, wptkPage - 1, wptkPage, wptkPage + 1, wptkPage + 2, pages - 1, pages].forEach(function (p) { if (p >= 1 && p <= pages) shown[p] = 1; });
			Object.keys(shown).map(Number).sort(function (a, b) { return a - b; }).forEach(function (p) {
				if (p - last > 1) html += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
				html += '<li class="page-item' + (p === wptkPage ? ' active' : '') + '"><a class="page-link" href="#" data-page="' + p + '">' + p + '</a></li>';
				last = p;
			});
			html += '<li class="page-item' + (wptkPage === pages ? ' disabled' : '') + '"><a class="page-link" href="#" data-page="' + (wptkPage + 1) + '">next ' + wptkSvgNext + '</a></li>';
		}
		$('#wptk-pages').html(html);
		wptkSaveState();
	}

	/* Sorting (Domain / Created At headers): the rows are reordered here and
	   numbered again; the choice goes into a cookie the page reads, so the next
	   visit comes already sorted. Same order as the PHP sort above. */
	var wptkSort = <?=json_encode($wp_sort);?>;
	var wptkSortSvg = <?=json_encode($sort_svg);?>;
	function wptkSortArrows() {
		$('.wptk-sort').each(function () {
			var col = $(this).data('col'), svg = wptkSortSvg.both;
			if (wptkSort === col) svg = col === 'created' ? wptkSortSvg.down : wptkSortSvg.up;
			else if (wptkSort === col + '-desc') svg = wptkSortSvg.down;
			else if (wptkSort === col + '-asc') svg = wptkSortSvg.up;
			$(this).find('.wptk-sort-arrow').html(svg);
		});
	}
	function wptkSortRows() {
		var rows = $('.wptk-row').get();
		if (!rows.length) return;
		var dom = function (r) { return String(r.getAttribute('data-domain')); };
		var byDomain = function (a, b) { var x = dom(a), y = dom(b); return x < y ? -1 : (x > y ? 1 : 0); };
		var created = function (r) { return parseInt(r.getAttribute('data-created'), 10) || 0; };
		rows.sort(function (a, b) {
			switch (wptkSort) {
				case 'domain-desc': return byDomain(b, a);
				case 'created':     return (created(b) - created(a)) || byDomain(a, b);
				case 'created-asc': return (created(a) - created(b)) || byDomain(a, b);
				default:            return byDomain(a, b);
			}
		});
		var $body = $(rows[0]).parent();
		rows.forEach(function (r, i) {
			r.setAttribute('data-idx', i + 1);
			$(r).find('.wptk-num').text((i + 1) + '.');
			$body.append(r);
		});
		$body.append($('#wptk-none'));
		wptkPage = 1;
		wptkDraw();
	}
	$('.wptk-sort').on('click', function (e) {
		e.preventDefault();
		var col = $(this).data('col');
		if (col === 'created') wptkSort = wptkSort === 'created' ? 'created-asc' : 'created';
		else                   wptkSort = wptkSort === 'domain' ? 'domain-desc' : 'domain';
		document.cookie = 'reqad_wptk_sort=' + wptkSort + '; path=/; max-age=31536000; SameSite=Strict; Secure';
		wptkSortArrows();
		wptkSortRows();
	});

	$('#wptk-pages').on('click', '.page-link', function (e) {
		e.preventDefault();
		if ($(this).closest('.page-item').hasClass('disabled')) return;
		wptkPage = parseInt($(this).data('page'), 10) || 1;
		wptkDraw();
	});
	$('#wptk-search').on('input', function () {
		$('#wptk-search-clear').toggle($(this).val() !== '');
		wptkPage = 1;
		wptkDraw();
	}).on('keydown', function (e) {
		if (e.key === 'Escape') clearWptkSearch();
	});
	$('#wptk-search-clear').on('click', clearWptkSearch);
	function clearWptkSearch() {
		$('#wptk-search').val('');
		$('#wptk-search-clear').hide();
		wptkPage = 1;
		wptkDraw();
	}
	$('#wptk-status, #wptk-core').on('change', function () { wptkPage = 1; wptkDraw(); });
	if (wptkTotal) wptkDraw();

	// "Rescan Wordpress": scan_for_wordpress runs detached server-side; poll
	// until it finishes, then reload so the list shows what it found.
	var rescanBtnHtml = $('#btn-wp-rescan').html();
	function rescanBusy(busy) {
		var $b = $('#btn-wp-rescan');
		if(busy) {
			$b.addClass('disabled').attr('aria-disabled', 'true')
			  .html('<span class="spinner-border spinner-border-sm me-2" role="status"></span>Rescanning ...');
		} else {
			$b.removeClass('disabled').removeAttr('aria-disabled').html(rescanBtnHtml);
		}
	}
	function rescanPoll() {
		$.post('./ajax-wp-rescan-status/', { action: 'ajax-wp-rescan-status' }, null, 'json').done(function(r) {
			if(r.running) { setTimeout(rescanPoll, 2000); return; }
			if(r.exit === 0) { location.reload(); return; }
			rescanBusy(false);
			alert('Wordpress rescan failed. Check wptoolkit/rescan.log on the server.');
		}).fail(function() { setTimeout(rescanPoll, 5000); });
	}
	$('#btn-wp-rescan').on('click', function(e) {
		e.preventDefault();
		if($(this).hasClass('disabled')) return;
		rescanBusy(true);
		$.post('./ajax-wp-rescan/', { action: 'ajax-wp-rescan' }, null, 'json').done(function() {
			setTimeout(rescanPoll, 2000);
		}).fail(function() {
			rescanBusy(false);
			alert('Could not start the Wordpress rescan.');
		});
	});
	// Scan already in progress (started from another tab / before a reload)?
	$.post('./ajax-wp-rescan-status/', { action: 'ajax-wp-rescan-status' }, null, 'json').done(function(r) {
		if(r.running) { rescanBusy(true); setTimeout(rescanPoll, 2000); }
	});

});
</script>
</html>
