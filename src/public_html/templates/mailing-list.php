<?php
	/* One mailing list on 2087 (included by templates/mailing-lists.php with
	   $ml_L = its row): tabs Members, Held, Senders, Settings at
	   /mailing-lists/<id>/<tab>/. Changes go through dist/js/mailing-lists.js
	   (POST action=ajax-mailing-lists, modules/mailing_lists_admin.php). Held
	   messages are mail from outside: everything of theirs is escaped here and
	   shown with .text() in the script. */
	$ml_tabs = array('members' => 'Members', 'held' => 'Held messages', 'senders' => 'Sender lists', 'settings' => 'Settings');
	$ml_tab = isset($reqs[3]) && isset($ml_tabs[$reqs[3]]) ? $reqs[3] : 'members';
	$ml_addr = $ml_L['name'].'@'.$ml_L['domain'];
	$ml_base = '/mailing-lists/'.rawurlencode($ml_L['id']).'/';
	$ml_info = array();
	foreach (mailing_list_list('', $ml_L['domain']) as $x)
		if ($x['id'] === $ml_L['id'])
			$ml_info = $x;
	$ml_pub = mailing_list_public($ml_L + $ml_info, true);
	$ml_set = $ml_pub['settings'];
	$ml_web = mailing_list_web_url($ml_L).'listinfo/'.$ml_L['id'];
	$ml_arch = mailing_list_archive($ml_L['id']);
	$ml_arch = $ml_arch['ok'] ? $ml_arch['data'] : array('messages' => 0, 'link' => '', 'keeping' => false);
	$ml_kinds = mailing_list_sender_kinds();
	$ml_enum = array(
		'reply_goes_to_list' => array('poster' => 'The poster', 'list' => 'The list', 'address' => 'The Reply-To address below'),
		'member_moderation_action' => array('hold' => 'Held for an owner', 'reject' => 'Sent back with the notice below', 'discard' => 'Dropped'),
		'generic_nonmember_action' => array('accept' => 'Accepted', 'hold' => 'Held for an owner', 'reject' => 'Sent back with the notice below', 'discard' => 'Dropped'),
		'spam_action' => array('deliver' => 'Delivered like any post', 'hold' => 'Held for an owner', 'discard' => 'Dropped'),
		'subscribe_policy' => array('open' => 'Open (no confirmation)', 'confirm' => 'The subscriber confirms by mail', 'approve' => 'An owner approves', 'confirm-approve' => 'Confirm, then an owner approves'),
		'private_roster' => array('anyone' => 'Anyone', 'members' => 'Members only', 'owners' => 'Owners only'),
	);
	$ml_held_n = (int)($ml_info['held'] ?? 0);
	include('templates/header.php');
?>
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <div class="page-pretitle"><a href="/mailing-lists/">Mailing Lists</a></div>
                <h2 class="page-title"><?=h($ml_addr)?></h2>
              </div>
              <div class="col-auto ms-auto d-print-none">
                <div class="btn-list">
                  <a class="btn btn-white" href="<?=h($ml_web)?>" target="_blank" rel="noopener" title="The list's own page: description, subscribe, member options">List page</a>
<? if (($ml_arch['messages'] || $ml_arch['keeping']) && $ml_arch['link'] !== '') { ?>
                  <a class="btn btn-white" href="<?=h($ml_arch['link'])?>" target="_blank" rel="noopener noreferrer" title="Opens the archive in this browser for 8 hours, where you can also remove messages (the link works for 1 hour: reload this page for a new one)">Archive <span class="badge bg-secondary-lt ms-1"><?=(int)$ml_arch['messages']?></span></a>
<? } ?>
                  <button type="button" class="btn btn-ghost-danger" id="ml-del">Delete</button>
                </div>
              </div>
            </div>
        </div>

<?php msg_render(); ?>
<?php include('templates/mailing-lists-style.php'); ?>

<div id="ml-page" data-id="<?=h($ml_L['id'])?>" data-addr="<?=h($ml_addr)?>">
<?php if ($ml_set['emergency']): ?>
	<div class="alert alert-warning">Every post is held (<b>Hold every post</b> is on in Settings &gt; Posting).</div>
<?php endif; ?>
	<div class="ml-facts mb-3">
		<span>Account <a href="/account/<?=h($ml_info['account'] ?? $ml_L['account'])?>/"><b><?=h($ml_info['account'] ?? $ml_L['account'])?></b></a></span>
		<span>Name <b><?=h($ml_set['real_name'])?></b></span>
		<span><b><?=(int)($ml_info['members'] ?? 0)?></b> members<?=!empty($ml_info['members_off']) ? ', '.(int)$ml_info['members_off'].' with mail stopped' : ''?></span>
		<span>Last post <b><?=$ml_L['last_post'] ? h(date('Y-m-d H:i', (int)$ml_L['last_post'])) : 'never'?></b></span>
		<span>Created <b><?=$ml_L['created'] ? h(date('Y-m-d', (int)$ml_L['created'])) : '-'?></b></span>
	</div>

	<div class="card mb-3">
		<div class="card-header">
			<ul class="nav nav-tabs card-header-tabs">
<?php foreach ($ml_tabs as $t => $label): ?>
				<li class="nav-item"><a class="nav-link<?=$t === $ml_tab ? ' active' : ''?>" href="<?=h($ml_base.($t === 'members' ? '' : $t.'/'))?>"<?=$t === $ml_tab ? ' aria-current="page"' : ''?>><?=h($label)?>
<?php if ($t === 'held' && $ml_held_n): ?> <span class="badge bg-yellow-lt ms-1"><?=$ml_held_n?></span><?php endif; ?>
<?php if ($t === 'members'): ?> <span class="text-muted ms-1"><?=(int)($ml_info['members'] ?? 0)?></span><?php endif; ?>
				</a></li>
<?php endforeach; ?>
			</ul>
		</div>
		<div class="ml-tab-pane">
<?php
/* ======================================================================= members */
if ($ml_tab === 'members'):
	$q = isset($_GET['q']) && is_string($_GET['q']) ? substr(trim($_GET['q']), 0, 200) : '';
	$st = isset($_GET['state']) && in_array($_GET['state'], array('on', 'off', 'moderated'), true) ? $_GET['state'] : '';
	$all = mailing_list_members($ml_L['id'], $q, $st);
	$per = 100;
	$pages = max(1, (int)ceil(count($all) / $per));
	$pg = isset($_GET['p']) && ctype_digit((string)$_GET['p']) ? min($pages, max(1, (int)$_GET['p'])) : 1;
	$rows = array_slice($all, ($pg - 1) * $per, $per);
	$link = function ($p) use ($ml_base, $q, $st) {
		$a = array_filter(array('q' => $q, 'state' => $st, 'p' => $p > 1 ? $p : ''), 'strlen');
		return $ml_base.($a ? '?'.http_build_query($a) : '');
	};
	$stop = array('bounce' => 'stopped by bounces', 'user' => 'stopped by the member', 'admin' => 'stopped by an owner');
?>
			<div class="card-body border-bottom py-3">
				<div class="d-flex flex-wrap gap-2 align-items-center">
					<form method="get" action="<?=h($ml_base)?>" class="d-flex gap-2 align-items-center">
						<input type="search" class="form-control form-control-sm" name="q" value="<?=h($q)?>" placeholder="Find an address or name" style="width:230px">
						<select name="state" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
							<option value="">Everyone</option>
							<option value="on"<?=$st === 'on' ? ' selected' : ''?>>Getting mail</option>
							<option value="off"<?=$st === 'off' ? ' selected' : ''?>>Mail stopped</option>
							<option value="moderated"<?=$st === 'moderated' ? ' selected' : ''?>>Moderated</option>
						</select>
						<button type="submit" class="btn btn-sm btn-white">Find</button>
					</form>
					<div class="ms-auto d-flex gap-2">
						<button type="button" class="btn btn-sm btn-primary" id="ml-add">Add members</button>
						<button type="button" class="btn btn-sm btn-white" id="ml-rmmany">Remove members</button>
						<button type="button" class="btn btn-sm btn-white" id="ml-export" title="Every member as a text file, one a line">Export</button>
					</div>
				</div>
			</div>
<?php if (!$all): ?>
			<div class="card-body text-muted"><?=$q !== '' || $st !== '' ? 'No member matches.' : 'No members yet. Add them with <b>Add members</b>; people can also subscribe on the list page or by mail to <code>'.h($ml_L['name']).'-request@'.h($ml_L['domain']).'</code> (subject <code>subscribe</code>).'?></div>
<?php else: ?>
			<div class="card-body border-bottom py-2 ml-bulk" id="ml-mbulk">
				<span class="text-muted small me-1" id="ml-msel">None chosen</span>
				<button type="button" class="btn btn-sm btn-white ml-mb" data-set="moderated" data-v="1" disabled>Moderate</button>
				<button type="button" class="btn btn-sm btn-white ml-mb" data-set="moderated" data-v="0" disabled>Stop moderating</button>
				<button type="button" class="btn btn-sm btn-white ml-mb" data-set="mail" data-v="0" disabled>Stop mail</button>
				<button type="button" class="btn btn-sm btn-white ml-mb" data-set="mail" data-v="1" disabled>Start mail</button>
				<button type="button" class="btn btn-sm btn-ghost-danger ml-mb" data-set="remove" disabled>Remove</button>
			</div>
			<div class="table-responsive">
				<table class="table card-table table-vcenter" id="ml-members">
					<thead><tr><th class="ml-check"><input type="checkbox" class="form-check-input" id="ml-mall" aria-label="Choose all on this page"></th>
						<th>Member</th><th>Mail</th><th>Moderated</th><th>Bounces</th><th>Joined</th><th></th></tr></thead>
					<tbody>
<?php foreach ($rows as $m): ?>
						<tr data-a="<?=h($m['address'])?>" data-m="<?=h(json_encode(array('name' => $m['name'], 'ack' => $m['ack'], 'not_metoo' => $m['not_metoo'], 'nodupes' => $m['nodupes'], 'conceal' => $m['conceal'])))?>">
							<td><input type="checkbox" class="form-check-input ml-msel" aria-label="Choose <?=h($m['address'])?>"></td>
							<td><span class="font-monospace"><?=h($m['address'])?></span><?php if ($m['name'] !== ''): ?><div class="ml-sub"><?=h($m['name'])?></div><?php endif; ?></td>
							<td><label class="form-check form-switch mb-0" title="Mail on or off">
									<input class="form-check-input ml-mset" type="checkbox" data-set="mail"<?=$m['mail'] ? ' checked' : ''?>></label>
								<?php if (!$m['mail']): ?><div class="ml-sub"><?=h($stop[$m['stopped_by']] ?? 'stopped')?><?=$m['stopped_at'] ? ' '.h(date('Y-m-d', $m['stopped_at'])) : ''?></div><?php endif; ?></td>
							<td><label class="form-check form-switch mb-0" title="Posts are moderated">
									<input class="form-check-input ml-mset" type="checkbox" data-set="moderated"<?=$m['moderated'] ? ' checked' : ''?>></label></td>
							<td class="small"><?=$m['bounce_score'] > 0 ? h(rtrim(rtrim(number_format($m['bounce_score'], 1), '0'), '.')).($m['bounce_date'] !== '' ? ' <span class="text-muted">('.h($m['bounce_date']).')</span>' : '') : '<span class="text-muted">-</span>'?></td>
							<td class="small text-nowrap"><?=$m['created'] ? h(date('Y-m-d', $m['created'])) : ''?></td>
							<td><div class="ml-acts">
								<button type="button" class="btn btn-sm btn-white ml-medit">Options</button>
								<button type="button" class="btn btn-sm btn-ghost-danger ml-mrm">Remove</button>
							</div></td>
						</tr>
<?php endforeach; ?>
					</tbody>
				</table>
			</div>
<?php if ($pages > 1): ?>
			<div class="card-footer d-flex align-items-center">
				<p class="m-0 text-muted"><?=(($pg - 1) * $per + 1)?>-<?=min(count($all), $pg * $per)?> of <?=count($all)?></p>
				<ul class="pagination m-0 ms-auto">
					<li class="page-item<?=$pg <= 1 ? ' disabled' : ''?>"><a class="page-link" href="<?=h($link($pg - 1))?>">prev</a></li>
<?php for ($i = 1; $i <= $pages; $i++): if ($pages > 12 && $i > 2 && $i < $pages - 1 && abs($i - $pg) > 2) { if ($i === 3 || $i === $pages - 2) echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>'; continue; } ?>
					<li class="page-item<?=$i === $pg ? ' active' : ''?>"><a class="page-link" href="<?=h($link($i))?>"><?=$i?></a></li>
<?php endfor; ?>
					<li class="page-item<?=$pg >= $pages ? ' disabled' : ''?>"><a class="page-link" href="<?=h($link($pg + 1))?>">next</a></li>
				</ul>
			</div>
<?php endif; ?>
<?php endif; ?>
<?php
/* ======================================================================= held */
elseif ($ml_tab === 'held'):
	$held = mailing_list_held($ml_L['id']);
	$kind = array('post' => 'Post', 'subscribe' => 'Subscribe request', 'unsubscribe' => 'Unsubscribe request');
?>
<?php if (!$held): ?>
			<div class="card-body text-muted">Nothing is waiting. Posts the list's rules hold (non-members, moderated members, too large, spam...) and requests an owner must approve show here; the owners are told by mail<?=$ml_set['admin_immed_notify'] ? '' : ' (off: see Settings &gt; Moderation)'?>.
				<?=$ml_set['max_days_to_hold'] ? 'Held posts older than '.(int)$ml_set['max_days_to_hold'].' days are dropped.' : ''?></div>
<?php else: ?>
			<div class="card-body border-bottom py-2 ml-bulk" id="ml-hbulk">
				<span class="text-muted small me-1" id="ml-hsel">None chosen</span>
				<button type="button" class="btn btn-sm btn-white ml-hb" data-do="approve" disabled>Approve</button>
				<button type="button" class="btn btn-sm btn-white ml-hb" data-do="reject" disabled>Reject</button>
				<button type="button" class="btn btn-sm btn-white ml-hb" data-do="discard" disabled>Discard</button>
				<span class="ms-auto text-muted small"><?=$ml_set['max_days_to_hold'] ? 'Held posts older than '.(int)$ml_set['max_days_to_hold'].' days are dropped.' : 'Held posts are kept until someone decides.'?></span>
			</div>
			<div class="table-responsive">
				<table class="table card-table table-vcenter" id="ml-held">
					<thead><tr><th class="ml-check"><input type="checkbox" class="form-check-input" id="ml-hall" aria-label="Choose all"></th>
						<th>From</th><th>Subject</th><th>Why</th><th>Received</th><th></th></tr></thead>
					<tbody>
<?php foreach ($held as $x): ?>
						<tr data-h="<?=(int)$x['id']?>" data-kind="<?=h($x['kind'])?>" data-from="<?=h($x['from'])?>">
							<td><input type="checkbox" class="form-check-input ml-hselc" aria-label="Choose #<?=(int)$x['id']?>"></td>
							<td><span class="font-monospace"><?=h($x['from'])?></span><?php if ($x['name'] !== ''): ?><div class="ml-sub"><?=h($x['name'])?></div><?php endif; ?></td>
							<td><?php if ($x['kind'] === 'post'): ?><div class="ml-subj" title="<?=h($x['subject'])?>"><?=$x['subject'] !== '' ? h($x['subject']) : '<span class="text-muted">(no subject)</span>'?></div>
								<div class="ml-sub">#<?=(int)$x['id']?>, <?=h(number_format(max(1, $x['size'] / 1024)))?> KB</div>
								<?php else: ?><span class="badge bg-blue-lt"><?=h($kind[$x['kind']] ?? $x['kind'])?></span><?php endif; ?></td>
							<td class="small"><?=h($x['reason'])?><?php if ($x['spam']): ?> <span class="badge bg-red-lt">spam</span><?php endif; ?></td>
							<td class="small text-nowrap"><?=h(date('Y-m-d H:i', $x['received']))?></td>
							<td><div class="ml-acts">
								<?php if ($x['kind'] === 'post'): ?><button type="button" class="btn btn-sm btn-white ml-hview">View</button><?php endif; ?>
								<button type="button" class="btn btn-sm btn-white ml-h1" data-do="approve">Approve</button>
								<button type="button" class="btn btn-sm btn-white ml-h1" data-do="reject">Reject</button>
								<button type="button" class="btn btn-sm btn-white ml-h1" data-do="discard">Discard</button>
							</div></td>
						</tr>
<?php endforeach; ?>
					</tbody>
				</table>
			</div>
<?php endif; ?>
<?php
/* ======================================================================= senders */
elseif ($ml_tab === 'senders'):
	$snd = mailing_list_senders($ml_L['id']);
	$gen = $ml_enum['generic_nonmember_action'][$ml_set['generic_nonmember_action']] ?? $ml_set['generic_nonmember_action'];
?>
			<div class="card-body">
				<p class="text-muted">A post from someone who is not a member is checked against these lists in this order: accepted, held, rejected, dropped. Anyone else's post is <b><?=h(strtolower($gen))?></b> (<a href="<?=h($ml_base)?>settings/#moderation">Settings &gt; Moderation</a>). Members are not checked here: their posts go out unless they are moderated. Nobody in the last list may subscribe.
					An entry is an address, or a regular expression starting with <code>^</code> (for example <code>^.*@example\.com$</code>), as in Mailman.</p>
				<div class="row g-3">
<?php foreach ($ml_kinds as $k => $label): ?>
					<div class="col-lg-6">
						<div class="card h-100" id="ml-s-<?=h($k)?>">
							<div class="card-header py-2"><h3 class="card-title"><?=h($label)?> <span class="text-muted ms-1"><?=count($snd[$k])?></span></h3></div>
							<div class="card-body py-2">
<?php if (!$snd[$k]): ?>
								<div class="text-muted small py-1">Empty.</div>
<?php endif; ?>
<?php foreach ($snd[$k] as $p): ?>
								<div class="ml-pat"><span class="font-monospace small"><?=h($p)?></span>
									<button type="button" class="btn btn-sm btn-ghost-danger ml-srm" data-kind="<?=h($k)?>" data-p="<?=h($p)?>" title="Take out">Remove</button></div>
<?php endforeach; ?>
							</div>
							<div class="card-footer py-2">
								<div class="d-flex gap-2 align-items-start">
									<textarea class="form-control form-control-sm font-monospace ml-sadd-t" rows="1" spellcheck="false" placeholder="address or ^regex, one a line"></textarea>
									<button type="button" class="btn btn-sm btn-white ml-sadd" data-kind="<?=h($k)?>">Add</button>
								</div>
							</div>
						</div>
					</div>
<?php endforeach; ?>
				</div>
			</div>
<?php
/* ======================================================================= settings */
else:
	$spec = mailing_list_settings();
	$groups = array(
		'general' => array('General', array('real_name', 'description', 'info', 'owners', 'moderators', 'subject_prefix', 'msg_header', 'msg_footer')),
		'replies' => array('Replies', array('reply_goes_to_list', 'reply_to_address', 'first_strip_reply_to')),
		'posting' => array('Posting', array('max_message_size', 'max_num_recipients', 'require_explicit_destination', 'acceptable_aliases', 'administrivia', 'spam_action', 'emergency')),
		'moderation' => array('Moderation', array('default_member_moderation', 'member_moderation_action', 'member_moderation_notice', 'generic_nonmember_action', 'nonmember_rejection_notice', 'forward_auto_discards', 'admin_immed_notify', 'respond_to_post_requests', 'max_days_to_hold')),
		'membership' => array('Membership', array('subscribe_policy', 'unsubscribe_policy', 'send_welcome_msg', 'welcome_msg', 'send_goodbye_msg', 'goodbye_msg', 'admin_notify_mchanges', 'new_member_nodupes', 'advertised', 'private_roster')),
		'headers' => array('Headers', array('include_rfc2369_headers', 'include_list_post_header', 'include_sender_header')),
		'bounces' => array('Bounces', array('bounce_processing', 'bounce_score_threshold', 'bounce_info_stale_after', 'bounce_you_are_disabled_warnings', 'bounce_you_are_disabled_warnings_interval', 'bounce_notify_owner_on_disable', 'bounce_notify_owner_on_removal', 'bounce_unrecognized_goes_to_list_owner')),
		'archive' => array('Archive and pages', array('archive', 'archive_private', 'web_url')),
	);
	$seen = array();
	foreach ($groups as $g)
		$seen = array_merge($seen, $g[1]);
	if ($rest = array_values(array_diff(array_keys($spec), $seen)))
		$groups['other'] = array('Other', $rest);
	$field = function ($k) use ($spec, $ml_set, $ml_enum, $ml_L) {
		list($type, $desc) = $spec[$k];
		$v = $ml_set[$k];
		$id = 'ml-set-'.$k;
		switch ($type) {
		case 'bool':
			return '<label class="form-check form-switch mb-0"><input class="form-check-input ml-f" type="checkbox" id="'.$id.'" data-k="'.h($k).'" data-o="'.($v ? '1' : '0').'"'.($v ? ' checked' : '').'><span class="form-check-label">'.($v ? 'On' : 'Off').'</span></label>';
		case 'enum':
			$o = '';
			foreach ($spec[$k][2] as $name => $n)
				$o .= '<option value="'.h($name).'"'.($name === $v ? ' selected' : '').'>'.h($ml_enum[$k][$name] ?? $name).'</option>';
			return '<select class="form-select ml-f" id="'.$id.'" data-k="'.h($k).'" data-o="'.h($v).'" style="max-width:420px">'.$o.'</select>';
		case 'int':
		case 'float':
			return '<input type="number" class="form-control ml-f" id="'.$id.'" data-k="'.h($k).'" data-o="'.h((string)$v).'" value="'.h((string)$v).'" min="'.$spec[$k][2][0].'" max="'.$spec[$k][2][1].'"'.($type === 'float' ? ' step="0.1"' : ' step="1"').' style="max-width:160px">';
		case 'text':
			$t = (string)$v;
			return '<textarea class="form-control ml-f'.($k === 'msg_footer' || $k === 'msg_header' ? ' font-monospace' : '').'" id="'.$id.'" data-k="'.h($k).'" rows="'.max(3, min(10, substr_count($t, "\n") + 2)).'" data-o="'.h($t).'">'.h($t).'</textarea>';
		case 'addresses':
		case 'regexes':
			$t = implode("\n", (array)$v);
			return '<textarea class="form-control font-monospace ml-f" id="'.$id.'" data-k="'.h($k).'" rows="'.max(2, min(8, count((array)$v) + 1)).'" spellcheck="false" data-o="'.h($t).'" placeholder="one a line">'.h($t).'</textarea>';
		default:
			$extra = $type === 'line' ? ' maxlength="'.(int)$spec[$k][2].'"' : '';
			$ph = $k === 'web_url' ? ' placeholder="https://'.h($ml_L['domain']).'/mailman/"' : '';
			return '<input type="text" class="form-control ml-f'.($type !== 'line' || $k === 'subject_prefix' ? ' font-monospace' : '').'" id="'.$id.'" data-k="'.h($k).'" data-o="'.h((string)$v).'" value="'.h((string)$v).'"'.$extra.$ph.' spellcheck="false">';
		}
	};
?>
			<div class="card-body">
<?php foreach ($groups as $gid => $g): ?>
				<h3 class="mb-2<?=$gid === 'general' ? '' : ' mt-4'?>" id="<?=h($gid)?>"><?=h($g[0])?></h3>
<?php if ($gid === 'general'): ?>
				<p class="text-muted small">The header and footer texts may hold Mailman's placeholders: <code>%(real_name)s</code>, <code>%(host_name)s</code>, <code>%(web_page_url)s</code>, <code>%(_internal_name)s</code>, <code>%(listinfo_url)s</code>, <code>%(description)s</code>; a member's own address is <code>%(user_address)s</code>, its options page <code>%(user_optionsurl)s</code>.</p>
<?php endif; ?>
				<div class="mb-2">
<?php foreach ($g[1] as $k): ?>
					<div class="row set-row" data-row="<?=h($k)?>">
						<label class="col-md-5 set-label" for="ml-set-<?=h($k)?>"><?=h($spec[$k][1])?><span class="set-hint font-monospace"><?=h($k)?></span></label>
						<div class="col-md-7"><?=$field($k)?></div>
					</div>
<?php endforeach; ?>
				</div>
<?php endforeach; ?>
			</div>
			<div class="ml-savebar">
				<span class="text-muted small me-auto" id="ml-changed">No changes.</span>
				<button type="button" class="btn btn-white" id="ml-undo" disabled>Undo changes</button>
				<button type="button" class="btn btn-primary" id="ml-save" disabled>Save</button>
			</div>
<?php endif; ?>
		</div>
	</div>
	<p class="text-muted small">Command line: <code>reqad mailing-list show <?=h($ml_addr)?></code>, <code>members</code>, <code>held</code>, <code>edit</code>... (<code>reqad mailing-list --help</code>).</p>
</div>

<div id="ml-toasts" aria-live="polite"></div>

<!-- mailing-lists.js moves these to <body> (the footer leaves a <div> open) -->
<div id="ml-modals">
  <div class="modal modal-blur fade" id="ml-m-add" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title">Add members to <?=h($ml_addr)?></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <textarea class="form-control font-monospace" id="ml-add-t" rows="10" spellcheck="false" placeholder="one a line: address, or Name &lt;address&gt;"></textarea>
          <label class="form-check mt-3 mb-0"><input class="form-check-input" type="checkbox" id="ml-add-w"<?=$ml_set['send_welcome_msg'] ? ' checked' : ''?>><span class="form-check-label">Send them the welcome message</span></label>
          <p class="text-muted small mt-2 mb-0">They are added at once, without a confirmation mail<?=$ml_set['default_member_moderation'] ? ', moderated (Settings &gt; Moderation)' : ''?>. Addresses already in the list stay as they are.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="ml-add-ok">Add</button></div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ml-m-rm" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="ml-rm-h">Remove members</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <p id="ml-rm-p" hidden></p>
          <textarea class="form-control font-monospace" id="ml-rm-t" rows="8" spellcheck="false" placeholder="the addresses, one a line"></textarea>
          <label class="form-check mt-3 mb-0"><input class="form-check-input" type="checkbox" id="ml-rm-g"<?=$ml_set['send_goodbye_msg'] ? ' checked' : ''?>><span class="form-check-label">Send them the goodbye message</span></label>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="ml-rm-ok">Remove</button></div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ml-m-opts" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title font-monospace" id="ml-o-h"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <label class="form-label" for="ml-o-name">Name</label>
          <input type="text" class="form-control mb-3" id="ml-o-name" maxlength="100">
          <label class="form-check"><input class="form-check-input" type="checkbox" id="ml-o-ack"><span class="form-check-label">Tell them their post was received</span></label>
          <label class="form-check"><input class="form-check-input" type="checkbox" id="ml-o-not_metoo"><span class="form-check-label">Do not send them a copy of their own posts</span></label>
          <label class="form-check"><input class="form-check-input" type="checkbox" id="ml-o-nodupes"><span class="form-check-label">One copy when they are also named in To or Cc</span></label>
          <label class="form-check mb-0"><input class="form-check-input" type="checkbox" id="ml-o-conceal"><span class="form-check-label">Hide them from the member list</span></label>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="ml-o-ok">Save</button></div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ml-m-view" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="ml-v-h">Held message</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <p class="text-muted" id="ml-v-wait"><span class="spinner-border spinner-border-sm me-2"></span>Reading it&hellip;</p>
          <div id="ml-v-body" hidden>
            <div class="alert alert-info py-2" id="ml-v-why"></div>
            <dl class="ml-hdrs row mb-3" id="ml-v-hdrs"></dl>
            <pre id="ml-v-text"></pre>
            <p class="text-muted small mt-2 mb-0">Only the text is shown; attachments and pictures are not opened here.</p>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Close</button>
          <button type="button" class="btn btn-white ml-vdo" data-do="discard">Discard</button>
          <button type="button" class="btn btn-white ml-vdo" data-do="reject">Reject</button>
          <button type="button" class="btn btn-primary ml-vdo" data-do="approve">Approve</button>
        </div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ml-m-held" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="ml-hd-h"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <p id="ml-hd-p"></p>
          <div id="ml-hd-reason-row">
            <label class="form-label" for="ml-hd-reason">Why <span class="text-muted fw-normal">(sent to the poster)</span></label>
            <textarea class="form-control mb-3" id="ml-hd-reason" rows="2" maxlength="500" placeholder="empty = the list's standard notice"></textarea>
          </div>
          <label class="form-check" id="ml-hd-notify-row"><input class="form-check-input" type="checkbox" id="ml-hd-notify"><span class="form-check-label">Tell the poster it was discarded</span></label>
          <div id="ml-hd-sender-row">
            <label class="form-label" for="ml-hd-sender">And from now on, the sender's posts</label>
            <select class="form-select" id="ml-hd-sender">
              <option value="">are checked as before</option>
              <option value="accept">are accepted (Accept list)</option>
              <option value="hold">are always held (Hold list)</option>
              <option value="reject">are sent back (Reject list)</option>
              <option value="discard">are dropped (Discard list)</option>
            </select>
            <small class="form-hint">Mailman's "add the sender to a sender filter"; it counts for non-members (Sender lists tab).</small>
          </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="ml-hd-ok"></button></div>
      </div>
    </div>
  </div>
  <div class="modal modal-blur fade" id="ml-m-del" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title">Delete <?=h($ml_addr)?>?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <div class="alert alert-danger ml-err" style="display:none" role="alert"></div>
          <p>The list goes with its <?=(int)($ml_info['members'] ?? 0)?> members, its sender lists, <?=$ml_held_n?> held messages and its archive. Mail to its address is refused from then on. This cannot be undone.</p>
          <label class="form-label" for="ml-del-t">Type <b class="font-monospace"><?=h($ml_addr)?></b> to delete it</label>
          <input type="text" class="form-control font-monospace" id="ml-del-t" autocomplete="off" spellcheck="false">
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="ml-del-ok" disabled>Delete</button></div>
      </div>
    </div>
  </div>
</div>

<?php include('templates/footer.php'); ?>
<script src="<?=h($ml_js)?>"></script>
