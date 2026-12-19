<?php
	/* Email > Mailing Lists: every list on the server (/mailing-lists/), and
	   one list with its tabs (/mailing-lists/<id>/[members|held|senders|settings]/,
	   templates/mailing-list.php). Lists, settings, members, sender lists and
	   held messages come from app/functions/mailing_lists.php, the same as
	   `reqad mailing-list`; the page's script is dist/js/mailing-lists.js and
	   its requests are POST action=ajax-mailing-lists op=...
	   (modules/mailing_lists_admin.php). */
	$ml_ok = function_exists('mailing_list_available') && mailing_list_available();
	$ml_id = isset($reqs[2]) ? strtolower(rawurldecode($reqs[2])) : '';
	$ml_js = '/dist/js/mailing-lists.js?v='.@filemtime(__DIR__.'/../dist/js/mailing-lists.js');
	$ml_when = function ($ts) {
		if (!$ts) return '';
		return date(date('Y-m-d', $ts) === date('Y-m-d') ? 'H:i' : 'Y-m-d H:i', $ts);
	};
	if ($ml_ok && $ml_id !== '') {
		$ml_L = mailing_list_get($ml_id);
		if (!$ml_L)
			msg_redirect('/mailing-lists/', 'There is no mailing list '.$ml_id.'.', 'error');
		include('templates/mailing-list.php');
		return;
	}
	$ml_rows = $ml_ok ? mailing_list_list() : array();
	$ml_domains = $ml_ok ? email_userdomains() : array();
	ksort($ml_domains);
	$ml_held = array_sum(array_column($ml_rows, 'held'));
	include('templates/header.php');
?>
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <div class="page-pretitle">Email</div>
                <h2 class="page-title">Mailing Lists</h2>
              </div>
<?php if ($ml_ok): ?>
              <div class="col-auto ms-auto d-print-none">
                <button type="button" class="btn btn-primary" id="ml-new"<?=$ml_domains ? '' : ' disabled title="No domain gets its mail on this server yet"'?>>
                  <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                  Create a list
                </button>
              </div>
<?php endif; ?>
            </div>
        </div>

<?php msg_render(); ?>
<?php include('templates/mailing-lists-style.php'); ?>

<div id="ml-page">
<?php if (!$ml_ok): ?>
	<div class="alert alert-warning"><?=h(function_exists('mailing_list_off_reason') ? mailing_list_off_reason() : 'Mailing lists are not part of this panel version.')?></div>
<?php else: ?>
	<div class="card mb-3">
		<div class="card-header">
			<h3 class="card-title">Lists <span class="text-muted ms-1"><?=count($ml_rows)?></span>
<?php if ($ml_held): ?>
				<span class="badge bg-yellow-lt ms-2"><?=$ml_held?> held</span>
<?php endif; ?>
			</h3>
<?php if ($ml_rows): ?>
			<div class="card-actions">
				<input type="search" class="form-control form-control-sm" id="ml-q" placeholder="Find a list, domain or account" autocomplete="off" style="width:240px">
			</div>
<?php endif; ?>
		</div>
<?php if (!$ml_rows): ?>
		<div class="card-body text-muted">No mailing lists yet. Make one with <b>Create a list</b>, or on the command line: <code>reqad mailing-list create &lt;name@domain&gt; --owners=&lt;address&gt;</code>.</div>
<?php else: ?>
		<div class="table-responsive">
			<table class="table card-table table-vcenter" id="ml-table">
				<thead><tr><th>List</th><th>Account</th><th>Members</th><th>Held</th><th>Last post</th><th>Owners</th></tr></thead>
				<tbody>
<?php foreach ($ml_rows as $r): $u = '/mailing-lists/'.rawurlencode($r['id']).'/'; ?>
					<tr data-k="<?=h(strtolower($r['address'].' '.$r['account'].' '.$r['real_name'].' '.$r['description']))?>">
						<td><a href="<?=h($u)?>" class="fw-bold"><?=h($r['address'])?></a>
							<?php if ($r['description'] !== ''): ?><div class="ml-sub"><?=h($r['description'])?></div><?php endif; ?></td>
						<td><a href="/account/<?=h($r['account'])?>/"><?=h($r['account'])?></a></td>
						<td><a href="<?=h($u)?>"><?=(int)$r['members']?></a>
							<?php if ($r['members_off']): ?><div class="ml-sub"><?=(int)$r['members_off']?> with mail stopped</div><?php endif; ?></td>
						<td><?php if ($r['held']): ?><a href="<?=h($u)?>held/" class="badge bg-yellow-lt"><?=(int)$r['held']?> waiting</a><?php else: ?><span class="text-muted">-</span><?php endif; ?></td>
						<td class="text-nowrap"><?=$r['last_post'] ? h($ml_when($r['last_post'])) : '<span class="text-muted">never</span>'?></td>
						<td class="small"><?=h(implode(', ', $r['owners']))?></td>
					</tr>
<?php endforeach; ?>
				</tbody>
			</table>
		</div>
<?php endif; ?>
	</div>
	<p class="text-muted small">A list's members get its posts from <code>name@domain</code>; its pages (subscribe, options, unsubscribe) are on its domain's site at <code>/mailman/listinfo/name_domain</code>. Command line: <code>reqad mailing-list --help</code>.</p>
<?php endif; ?>
</div>

<div id="ml-toasts" aria-live="polite"></div>

<?php if ($ml_ok): ?>
<!-- mailing-lists.js moves these to <body> (the footer leaves a <div> open) -->
<div id="ml-modals">
  <div class="modal modal-blur fade" id="ml-m-new" tabindex="-1" role="dialog" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg" role="document">
      <div class="modal-content">
        <form id="ml-new-form" autocomplete="off" novalidate>
        <div class="modal-header"><h5 class="modal-title">Create a mailing list</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <div class="row g-3">
            <div class="col-12">
              <label class="form-label" for="ml-n-name">Address</label>
              <div class="input-group">
                <input type="text" class="form-control font-monospace" id="ml-n-name" maxlength="60" spellcheck="false" autocapitalize="off" placeholder="news" required>
                <span class="input-group-text">@</span>
                <select class="form-select" id="ml-n-domain">
<?php foreach ($ml_domains as $d => $u): ?>
                  <option value="<?=h($d)?>"><?=h($d)?> (<?=h($u)?>)</option>
<?php endforeach; ?>
                </select>
              </div>
              <small class="form-hint">Letters, digits, dots, dashes and underscores. The list also takes <code>name-request</code>, <code>-owner</code>, <code>-bounces</code>, <code>-confirm</code>, <code>-join</code>, <code>-leave</code>, <code>-subscribe</code>, <code>-unsubscribe</code> and <code>-admin</code>: none of them may be a mailbox or a forwarder.</small>
            </div>
            <div class="col-12">
              <label class="form-label" for="ml-n-owners">Owners</label>
              <input type="text" class="form-control" id="ml-n-owners" maxlength="2000" spellcheck="false" placeholder="you@example.com, other@example.com" required>
              <small class="form-hint">They get the notices about held messages and bounces.</small>
            </div>
            <div class="col-md-6">
              <label class="form-label" for="ml-n-real">Name shown <span class="text-muted fw-normal">(optional)</span></label>
              <input type="text" class="form-control" id="ml-n-real" maxlength="60" placeholder="empty = the address's name">
              <small class="form-hint">Also the subject prefix: <code>[Name] </code>.</small>
            </div>
            <div class="col-md-6">
              <label class="form-label" for="ml-n-policy">Subscribing by mail or on its page</label>
              <select class="form-select" id="ml-n-policy">
                <option value="confirm" selected>The subscriber confirms by mail</option>
                <option value="confirm-approve">Confirm, then an owner approves</option>
                <option value="approve">An owner approves</option>
                <option value="open">Open (no confirmation by mail)</option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label" for="ml-n-desc">Description <span class="text-muted fw-normal">(optional)</span></label>
              <input type="text" class="form-control" id="ml-n-desc" maxlength="200">
            </div>
            <div class="col-12">
              <label class="form-label" for="ml-n-members">Members <span class="text-muted fw-normal">(optional)</span></label>
              <textarea class="form-control font-monospace" id="ml-n-members" rows="4" spellcheck="false" placeholder="one a line: address, or Name &lt;address&gt;"></textarea>
              <label class="form-check mt-2 mb-0"><input class="form-check-input" type="checkbox" id="ml-n-welcome"><span class="form-check-label">Send them the welcome message</span></label>
            </div>
          </div>
          <p class="text-muted small mt-3 mb-0">Everything else starts as in a new Mailman list (non-members' posts are held for the owners); change it in the list's Settings.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary" id="ml-new-ok">Create</button>
        </div>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php include('templates/footer.php'); ?>
<script src="<?=h($ml_js)?>"></script>
