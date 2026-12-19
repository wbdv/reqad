<?php
	/* Accounts & Domains > Resource Usage > one account: /resources/<user>/
	   (from templates/resources.php). Its CPU, memory, processes, PHP workers
	   and database connections over 24 or 48 hours, how much of the server it
	   takes, how close it came to its limits, and what it runs now (with Stop:
	   action resources-stop). Data: resources_account_view() (the usage
	   database, read-only) and `reqad resources processes` (root: memory of
	   other users' processes is only readable by root). */
	$ra_user = (string)$reqs[2];
	$ra_acct = valid_username($ra_user) ? account_get($db, $ra_user) : null;
	if (!$ra_acct) {
		include('templates/header.php');
		echo '<div class="alert alert-danger m-3">There is no hosting account '.h($ra_user).'. <a href="/resources/">Back to Resource Usage</a></div>';
		include('templates/footer.php');
		return;
	}
	$ra_range = isset($_GET['range']) && $_GET['range'] === '2days' ? '2days' : 'day';
	$ra_r = resources_account_view($ra_user, $ra_range);
	$ra = $ra_r['ok'] ? $ra_r['data'] : null;
	$ra_procs = null;
	$out = (string)shell_exec('sudo -n '.escapeshellarg(_PATH.'/bin/reqad').' resources processes '.escapeshellarg($ra_user).' --json 2>/dev/null');
	$j = json_decode($out, true);
	if (is_array($j) && !empty($j['ok'])) $ra_procs = $j['data'];

	$ra_pc = function ($v) { $v = (float)$v; if ($v > 0 && $v < 0.005) return '<0.01%'; return ($v < 0.995 ? rtrim(rtrim(number_format($v, 2), '0'), '.') : ($v < 10 ? rtrim(rtrim(number_format($v, 1), '0'), '.') : number_format($v))).'%'; };
	$ra_mb = function ($v) { $v = (float)$v; return $v > 0 && $v < 1 ? '<1 MB' : ($v >= 1024 ? number_format($v / 1024, $v >= 10240 ? 0 : 1).' GB' : number_format($v).' MB'); };
	$ra_when = function ($t) { return $t ? date(date('Y-m-d', $t) === date('Y-m-d') ? 'H:i' : 'M j, H:i', $t) : ''; };
	$ra_age = function ($s) { return $s < 60 ? $s.' s' : ($s < 3600 ? floor($s / 60).' min' : ($s < 172800 ? floor($s / 3600).' h '.floor($s % 3600 / 60).' min' : floor($s / 86400).' days')); };
	$ra_label = $ra_range === '2days' ? 'the last 48 hours' : 'the last 24 hours';
	$ra_panel = function_exists('ap_ticket') && $ra_acct['status'] === 'active';
	$ra_limits_url = '/account/'.rawurlencode($ra_user).'/?tab=config&cfg=limits';

	/* ---- what the numbers say ---------------------------------------------- */
	$ra_load = null;
	$ra_checks = array();     // array(state ok|warn|bad, what, detail, link)
	if ($ra) {
		$L = $ra['limits'];
		$cores = max(1, (int)$L['cores']);
		$cap = $cores * 100;
		$ram = max(1, (int)$L['ram_mb']);
		$T = $ra['total'];
		$S = $ra['server'];
		$K = $ra['kinds'];
		$ev = array();
		foreach ($ra['events'] as $e) {
			$x = &$ev[$e['kind']][$e['subject']];
			if ($x === null) $x = array('times' => 0, 'n' => 0, 'detail' => (array)$e['detail']);
			$x['times']++;
			$x['n'] += $e['n'];
			unset($x);
		}
		$cpu_share = $T['cpu'] / $cap * 100;
		$cpu_peak_share = $T['cpu_max'] / $cap * 100;
		$mem_share = $T['mem'] / $ram * 100;
		$mem_peak_share = $T['mem_max'] / $ram * 100;
		$of_used = $S['cpu'] > 0 ? min(100, $T['cpu'] / $S['cpu'] * 100) : 0;
		$level = ($cpu_share >= 25 || $mem_share >= 25 || $cpu_peak_share >= 75) ? 'heavy'
		       : (($cpu_share >= 5 || $mem_share >= 10 || $cpu_peak_share >= 40 || $mem_peak_share >= 25) ? 'moderate' : 'light');
		$ra_load = array('level' => $level, 'cpu_share' => $cpu_share, 'cpu_peak_share' => $cpu_peak_share,
		                 'mem_share' => $mem_share, 'mem_peak_share' => $mem_peak_share, 'of_used' => $of_used, 'cap' => $cap, 'ram' => $ram);
		$near = function ($v, $max) { return $max > 0 && $v >= $max * 0.8; };
		$free_mb = max(0, $ram - $S['mem_max']);

		/* each site's PHP workers */
		foreach ($L['sites'] as $s) {
			if ($s['handler'] !== 'fpm' || !$s['max_children']) continue;
			$k = $K['php:'.$s['domain']] ?? null;
			$peak = $k ? $k['pr_max'] : 0;
			$max = (int)$s['max_children'];
			$full = $ev['php_full'][$s['domain']] ?? null;
			$link = $s['domain'] === $ra_acct['domain'] ? '/account/'.rawurlencode($ra_user).'/?tab=config&cfg=fpm' : '';
			$per = $k && $k['pr_max'] > 0 ? max(1, $k['mem_max'] / $k['pr_max']) : 0;   // MB a worker, at the busiest check
			$more = $per ? ' Each worker held about '.$ra_mb($per).'; '.(int)ceil($max / 2).' more would need about '.$ra_mb($per * ceil($max / 2)).' at the busiest time (the server had '.$ra_mb($free_mb).' free then).' : '';
			if ($full)
				$ra_checks[] = array('bad', 'PHP of '.$s['domain'], 'All '.$max.' workers were busy '.$full['times'].' '.($full['times'] === 1 ? 'time' : 'times').': visitors waited, some got a 502/504 error. Raise its workers, or find the slow page or the bots in its log.'.$more, $link);
			elseif ($near($peak, $max))
				$ra_checks[] = array('warn', 'PHP of '.$s['domain'], 'Up to '.$peak.' of its '.$max.' workers were busy at once: close to the limit.'.$more, $link);
			else
				$ra_checks[] = array('ok', 'PHP of '.$s['domain'], $peak ? 'Up to '.$peak.' of its '.$max.' workers busy at once.' : 'No PHP worker was running at a check (limit '.$max.').', '');
			if (!empty($ev['timeout'][$s['domain']])) {
				$tm = $ev['timeout'][$s['domain']];
				$ra_checks[] = array('warn', 'Slow requests on '.$s['domain'], $tm['n'].' '.($tm['n'] === 1 ? 'request was' : 'requests were').' stopped at the '.($s['timeout'] ? $s['timeout'].' s ' : '').'time limit'
					.(!empty($tm['detail']['script']) ? ' (last: '.$tm['detail']['script'].')' : '').'. Usually slow code or a slow outside service, not a lack of resources.', '');
			}
		}
		/* SSH, cron and terminal: the session limits */
		$ses = $L['session'];
		$sk = $K['ses'] ?? array('cpu_max' => 0, 'mem_max' => 0, 'pr_max' => 0);
		if ($ses && !in_array($ses['mode'], array('none', 'missing'), true)) {
			if (!empty($ev['mem_kill']))
				$ra_checks[] = array('bad', 'Session memory', 'The '.$ra_mb($ses['memory_mb']).' memory limit of SSH, cron and terminal stopped a process '.array_sum(array_column($ev['mem_kill'], 'n')).' '.(array_sum(array_column($ev['mem_kill'], 'n')) === 1 ? 'time' : 'times').'.', $ra_limits_url);
			elseif ($ses['memory_mb'])
				$ra_checks[] = array($near($sk['mem_max'], $ses['memory_mb']) ? 'warn' : 'ok', 'Session memory', 'Highest '.$ra_mb($sk['mem_max']).' of '.$ra_mb($ses['memory_mb']).'.', $near($sk['mem_max'], $ses['memory_mb']) ? $ra_limits_url : '');
			if (!empty($ev['cpu_held']))
				$ra_checks[] = array('warn', 'Session CPU', 'SSH, cron and terminal were held at their '.$ra_pc($ses['cpu']).' CPU limit for '.array_sum(array_column($ev['cpu_held'], 'n')).' min: they ran slower, nothing was stopped.', $ra_limits_url);
			elseif ($ses['cpu'])
				$ra_checks[] = array('ok', 'Session CPU', 'Highest '.$ra_pc($sk['cpu_max']).' of '.$ra_pc($ses['cpu']).'.', '');
			if (!empty($ev['tasks']))
				$ra_checks[] = array('bad', 'Session processes', 'A new process was refused at the limit of '.(int)$ses['tasks'].' '.array_sum(array_column($ev['tasks'], 'n')).' '.(array_sum(array_column($ev['tasks'], 'n')) === 1 ? 'time' : 'times').'. Often a script that starts processes and does not wait for them.', $ra_limits_url);
			elseif ($ses['tasks'] && $near($sk['pr_max'], $ses['tasks']))
				$ra_checks[] = array('warn', 'Session processes', 'Up to '.$sk['pr_max'].' of '.(int)$ses['tasks'].' processes.', $ra_limits_url);
		} else
			$ra_checks[] = array('ok', 'SSH, cron and terminal', 'No session limits: nothing holds them back (Limits sets them).', '');
		/* database connections */
		$dbl = (int)$L['db_per_user'];
		foreach ($K as $k => $x) {
			if (strncmp($k, 'db:', 3) !== 0) continue;
			$name = substr($k, 3);
			if (!empty($ev['db_full'][$name]))
				$ra_checks[] = array('bad', 'Database user '.$name, 'Used all its '.$dbl.' connections at '.$ev['db_full'][$name]['n'].' '.($ev['db_full'][$name]['n'] === 1 ? 'check' : 'checks').': new ones were refused. Often slow queries keep them open.', $ra_limits_url);
			elseif ($dbl && $near($x['pr_max'], $dbl))
				$ra_checks[] = array('warn', 'Database user '.$name, 'Up to '.$x['pr_max'].' of '.$dbl.' connections open.', $ra_limits_url);
		}
		usort($ra_checks, function ($a, $b) { $o = array('bad' => 0, 'warn' => 1, 'ok' => 2); return $o[$a[0]] <=> $o[$b[0]]; });
	}
	$ra_states = array_column($ra_checks, 0);
	$ra_need = in_array('bad', $ra_states, true) ? 'bad' : (in_array('warn', $ra_states, true) ? 'warn' : 'ok');

	/* the rows of the table: sessions, sites, mail, the rest, then database users */
	$ra_rows = array();
	if ($ra) {
		$order = array('ses');
		foreach ($ra['limits']['sites'] as $s) $order[] = 'php:'.$s['domain'];
		$order[] = 'mail';
		$order[] = 'oth';
		foreach (array_keys($ra['kinds']) as $k) if (!in_array($k, $order, true)) $order[] = $k;
		usort($order, function ($a, $b) { return (strncmp($a, 'db:', 3) === 0) <=> (strncmp($b, 'db:', 3) === 0); });
		$sites = array();
		foreach ($ra['limits']['sites'] as $s) $sites[$s['domain']] = $s;
		foreach ($order as $k) {
			$x = $ra['kinds'][$k] ?? null;
			$site = strncmp($k, 'php:', 4) === 0 ? ($sites[substr($k, 4)] ?? null) : null;
			if (!$x && !($site && $site['handler'] === 'fpm')) continue;
			$lim = '';
			if ($k === 'ses' && $ra['limits']['session'] && !in_array($ra['limits']['session']['mode'], array('none', 'missing'), true)) {
				$ss = $ra['limits']['session'];
				$lim = implode(', ', array_filter(array($ss['cpu'] ? $ra_pc($ss['cpu']).' CPU' : '', $ss['memory_mb'] ? $ra_mb($ss['memory_mb']) : '', $ss['tasks'] ? $ss['tasks'].' processes' : '')));
			} elseif ($site && $site['max_children'])
				$lim = $site['max_children'].' workers'.($site['timeout'] ? ', '.$site['timeout'].' s' : '');
			elseif (strncmp($k, 'db:', 3) === 0 && $ra['limits']['db_per_user'])
				$lim = $ra['limits']['db_per_user'].' connections';
			$ra_rows[] = array('k' => $k, 'name' => $k === 'ses' ? 'SSH, cron and terminal' : ($site ? 'PHP of '.$site['domain'] : (strncmp($k, 'db:', 3) === 0 ? 'Database user '.substr($k, 3) : resources_kind_name($k))),
			                   'x' => $x ?: array('cpu' => 0, 'cpu_max' => 0, 'mem' => 0, 'mem_max' => 0, 'pr_max' => 0), 'lim' => $lim,
			                   'unit' => strncmp($k, 'php:', 4) === 0 ? 'workers' : (strncmp($k, 'db:', 3) === 0 ? 'connections' : ($k === 'mail' ? 'logins' : 'processes')));
		}
	}
	$ra_ev_names = array('php_full' => 'All PHP workers busy', 'timeout' => 'Request stopped at the time limit', 'db_full' => 'Database connections at the limit',
	                     'mem_kill' => 'Stopped by the session memory limit', 'tasks' => 'Process refused at the session process limit', 'cpu_held' => 'Held at the session CPU limit');
	include('templates/header.php');
?>
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <div class="page-pretitle"><a href="/resources/" class="text-reset">Resource Usage</a></div>
                <h2 class="page-title"><?=h($ra_user)?> <span class="text-muted fw-normal ms-2" style="font-size:1rem;"><?=h($ra_acct['domain'])?></span>
<?php if ($ra && $ra['limits']['package'] !== ''): ?>
                  <span class="badge bg-azure-lt border ms-2" title="Hosting package"><?=h($ra['limits']['package'])?></span>
<?php endif; ?>
<?php if ($ra_acct['status'] !== 'active'): ?>
                  <span class="badge bg-orange-lt border ms-2"><?=h($ra_acct['status'])?></span>
<?php endif; ?>
                </h2>
              </div>
              <div class="col-auto ms-auto d-flex flex-wrap gap-2">
<?php if ($ra_panel): ?>
                <form method="post" action="/" target="_blank" class="d-inline-block"><input type="hidden" name="action" value="account-panel-open"><input type="hidden" name="user" value="<?=h($ra_user)?>"><input type="hidden" name="to" value="/metrics/resources/">
                  <button type="submit" class="btn btn-white" title="The account's own Resource usage page in its account panel">Account panel</button></form>
<?php endif; ?>
                <a href="<?=h($ra_limits_url)?>" class="btn btn-white" title="CPU, memory and process limits of its SSH, cron and terminal sessions, database connections">Limits</a>
                <a href="/account/<?=h(rawurlencode($ra_user))?>" class="btn btn-white">Advanced settings</a>
              </div>
            </div>
        </div>

<?php msg_render(); ?>

<style>
	#ra-page { --ra-ses:#2a78d6; --ra-s1:#eb6834; --ra-s2:#eda100; --ra-s3:#e87ba4; --ra-s4:#008300; --ra-s5:#6250d6; --ra-mail:#1baf7a; --ra-oth:#8a96a6; --ra-more:#5f6b7a; --ra-srv:#1d273b; --ra-lim:#d63939; --ra-mark:#f76707; }
	#ra-page .ra-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
	#ra-page .ra-num small { display: block; color: #656d77; font-size: 78%; }
	#ra-page .ra-verdict { display: flex; gap: 12px; align-items: flex-start; }
	#ra-page .ra-verdict .ra-ic { flex: none; width: 36px; height: 36px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; }
	#ra-page .ra-ic.ok { background: #e6f4ea; color: #2f7d32; } #ra-page .ra-ic.warn { background: #fff4e5; color: #b35c00; } #ra-page .ra-ic.bad { background: #fdecec; color: #c62828; }
	#ra-page .ra-verdict h3 { margin: 0 0 2px; font-size: 1.05rem; }
	#ra-page .ra-meters { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 24px; margin-top: 14px; }
	#ra-page .ra-meter span { color: #656d77; font-size: .8rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 600; }
	#ra-page .ra-meter b { display: block; font-size: 1.25rem; font-variant-numeric: tabular-nums; }
	#ra-page .ra-meter b small { font-size: .8rem; color: #656d77; font-weight: 500; }
	#ra-page .ra-meter em { font-style: normal; color: #656d77; font-size: .8rem; display: block; }
	#ra-page .ra-bar { position: relative; height: 8px; border-radius: 4px; background: rgba(98,105,118,.12); margin: 6px 0 4px; overflow: hidden; }
	#ra-page .ra-bar i { position: absolute; left: 0; top: 0; bottom: 0; background: #206bc4; border-radius: 4px; }
	#ra-page .ra-bar i.pk { background: rgba(32,107,196,.3); }
	#ra-page .ra-checks { list-style: none; margin: 12px 0 0; padding: 0; }
	#ra-page .ra-checks li { display: flex; gap: 10px; padding: 7px 0; border-top: 1px solid rgba(98,105,118,.12); }
	#ra-page .ra-checks li:first-child { border-top: 0; }
	#ra-page .ra-checks .dot { flex: none; width: 10px; height: 10px; border-radius: 50%; margin-top: 6px; }
	#ra-page .ra-checks .dot.ok { background: #2fb344; } #ra-page .ra-checks .dot.warn { background: #f59f00; } #ra-page .ra-checks .dot.bad { background: #d63939; }
	#ra-page .ra-checks .t { font-weight: 600; } #ra-page .ra-checks .d { color: #495057; font-size: .875rem; }
	#ra-page .ra-tabs .btn.active { background: #206bc4; color: #fff; border-color: #206bc4; }
	#ra-page .ra-cw { position: relative; }
	#ra-page svg.ra-chart { display: block; width: 100%; height: 260px; }
	#ra-page svg.ra-chart .grid line { stroke: rgba(98,105,118,.16); stroke-width: 1; }
	#ra-page svg.ra-chart text { fill: #656d77; font-size: 11px; font-variant-numeric: tabular-nums; }
	#ra-page svg.ra-chart .ar { stroke: #fff; stroke-width: 1; stroke-linejoin: round; }
	#ra-page svg.ra-chart .ln { fill: none; stroke-width: 2; stroke-linejoin: round; }
	#ra-page svg.ra-chart .srv { fill: none; stroke: var(--ra-srv); stroke-width: 2; stroke-dasharray: 5 4; }
	#ra-page svg.ra-chart .lim { stroke: var(--ra-lim); stroke-width: 1.5; stroke-dasharray: 6 4; }
	#ra-page svg.ra-chart text.limtxt { fill: var(--ra-lim); font-weight: 600; }
	#ra-page svg.ra-chart .mark { fill: var(--ra-mark); stroke: #fff; stroke-width: 2; }
	#ra-page svg.ra-chart .cur { stroke: #1d273b; stroke-width: 1; opacity: .5; }
	#ra-page svg.ra-chart .hitzone { fill: transparent; }
	#ra-page .ra-tip { position: absolute; z-index: 5; pointer-events: none; background: #fff; border: 1px solid rgba(98,105,118,.25); border-radius: 6px; box-shadow: 0 6px 18px rgba(0,0,0,.12); padding: 8px 10px; font-size: .8rem; min-width: 190px; }
	#ra-page .ra-tip .r { display: flex; justify-content: space-between; gap: 14px; font-variant-numeric: tabular-nums; }
	#ra-page .ra-tip .r.tot { border-top: 1px solid rgba(98,105,118,.2); margin-top: 3px; padding-top: 3px; font-weight: 600; }
	#ra-page .ra-tip .ev { color: #b35c00; margin-top: 3px; }
	#ra-page .ra-tip .src { color: #656d77; }
	#ra-page .sw { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; vertical-align: -1px; }
	#ra-page .sw.dash { height: 0; border-top: 2px dashed; border-radius: 0; width: 14px; vertical-align: 3px; }
	#ra-page .ra-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: .8rem; color: #495057; }
	#ra-page .table td, #ra-page .table th { vertical-align: middle; }
	#ra-page tr.ra-g td { background: rgba(98,105,118,.045); font-weight: 600; }
	#ra-page td.ra-cmd code { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: inline-block; max-width: 520px; vertical-align: bottom; background: none; padding: 0; color: #1d273b; }
	#ra-page .ra-k { white-space: nowrap; }
	@media (max-width: 767px) { #ra-page .ra-meters { grid-template-columns: 1fr; } #ra-page td.ra-cmd code { max-width: 220px; } }
</style>

<div id="ra-page">
<?php if (!$ra): ?>
	<div class="alert alert-danger"><?=h($ra_r['error'] ?: 'The numbers could not be read.')?></div>
<?php else: ?>
	<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
		<div class="btn-group" role="group" aria-label="Period">
<?php foreach (array('day' => '24 hours', '2days' => '48 hours') as $k => $l): ?>
			<a href="/resources/<?=h(rawurlencode($ra_user))?>/?range=<?=$k?>" class="btn<?=$k === $ra_range ? ' btn-primary' : ' btn-white'?>"<?=$k === $ra_range ? ' aria-current="true"' : ''?>><?=$l?></a>
<?php endforeach; ?>
		</div>
		<span class="ms-auto text-muted small"><?=$ra['collected'] ? 'Checked every minute, last at '.h(date('Y-m-d H:i', $ra['collected'])) : 'Not checked yet: the first check runs within a minute'?></span>
	</div>

	<div class="row row-cards mb-3">
		<div class="col-lg-6">
			<div class="card h-100"><div class="card-body">
<?php
	$lv = $ra_load['level'];
	$lv_txt = array('light' => array('ok', 'Light load on the server', 'It takes a small part of the server.'),
	                'moderate' => array('warn', 'Moderate load on the server', 'A noticeable part of the server, worth watching if it grows.'),
	                'heavy' => array('bad', 'Heavy load on the server', 'It takes a large part of the server: other accounts may feel it.'))[$lv];
?>
				<div class="ra-verdict">
					<span class="ra-ic <?=$lv_txt[0]?>" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l3 8l4 -16l3 8h4"/></svg></span>
					<div><h3><?=h($lv_txt[1])?></h3><div class="text-muted small"><?=h($lv_txt[2])?> In <?=h($ra_label)?>, this account used <b><?=h($ra_pc($ra_load['of_used']))?></b> of the CPU the whole server used.</div></div>
				</div>
				<div class="ra-meters">
					<div class="ra-meter">
						<span>CPU, of the whole server</span>
						<b><?=h($ra_pc($ra_load['cpu_share']))?> <small>average</small></b>
						<div class="ra-bar" title="Average (dark) and highest check (light), of all <?=(int)$ra['limits']['cores']?> cores"><i class="pk" style="width:<?=number_format(min(100, $ra_load['cpu_peak_share']), 1, '.', '')?>%"></i><i style="width:<?=number_format(min(100, max($ra['total']['cpu'] > 0 ? 0.5 : 0, $ra_load['cpu_share'])), 1, '.', '')?>%"></i></div>
						<em><?=h($ra_pc($ra['total']['cpu']))?> of one core on average, highest <?=h($ra_pc($ra['total']['cpu_max']))?> (<?=h($ra_pc($ra_load['cpu_peak_share']))?> of the server)<?php if (!empty($ra['buckets'])): $pk = array(0, 0); foreach ($ra['buckets'] as $b) if ($b['top'][0] > $pk[0]) $pk = array($b['top'][0], $b['top'][1]); if ($pk[1]) echo ' at '.h($ra_when($pk[1])); endif; ?>. 100% = one core, the server has <?=(int)$ra['limits']['cores']?>.</em>
					</div>
					<div class="ra-meter">
						<span>Memory, of the server's RAM</span>
						<b><?=h($ra_mb($ra['total']['mem']))?> <small>average of <?=h($ra_mb($ra_load['ram']))?></small></b>
						<div class="ra-bar" title="Average (dark) and highest check (light)"><i class="pk" style="width:<?=number_format(min(100, $ra_load['mem_peak_share']), 1, '.', '')?>%"></i><i style="width:<?=number_format(min(100, max($ra['total']['mem'] > 0 ? 0.5 : 0, $ra_load['mem_share'])), 1, '.', '')?>%"></i></div>
						<em><?=h($ra_pc($ra_load['mem_share']))?> of the RAM on average, highest <?=h($ra_mb($ra['total']['mem_max']))?> (<?=h($ra_pc($ra_load['mem_peak_share']))?>). The whole server used <?=h($ra_mb($ra['server']['mem']))?> on average.</em>
					</div>
				</div>
			</div></div>
		</div>
		<div class="col-lg-6">
			<div class="card h-100"><div class="card-body">
<?php
	$nd = array('ok' => array('ok', 'Its limits are enough', 'Nothing reached or came close to a limit in '.$ra_label.'.'),
	            'warn' => array('warn', 'Close to its limits', 'Something came close to a limit, or was held back by one.'),
	            'bad' => array('bad', 'Needs more resources', 'Something reached a limit in '.$ra_label.': visitors or its jobs felt it.'))[$ra_need];
?>
				<div class="ra-verdict">
					<span class="ra-ic <?=$nd[0]?>" aria-hidden="true"><?php if ($nd[0] === 'ok'): ?><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5l10 -10"/></svg><?php else: ?><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.4 3.9l-8 13.9a1.8 1.8 0 0 0 1.6 2.7h16a1.8 1.8 0 0 0 1.6 -2.7l-8 -13.9a1.8 1.8 0 0 0 -3.2 0z"/></svg><?php endif; ?></span>
					<div><h3><?=h($nd[1])?></h3><div class="text-muted small"><?=h($nd[2])?></div></div>
				</div>
				<ul class="ra-checks">
<?php foreach ($ra_checks as $c): ?>
					<li><span class="dot <?=$c[0]?>" role="img" aria-label="<?=$c[0] === 'ok' ? 'fine' : ($c[0] === 'warn' ? 'close' : 'reached')?>"></span><div><div class="t"><?=h($c[1])?></div><div class="d"><?=h($c[2])?><?php if ($c[3] !== ''): ?> <a href="<?=h($c[3])?>">Change</a><?php endif; ?></div></div></li>
<?php endforeach; ?>
<?php if (!$ra_checks): ?>
					<li><span class="dot ok"></span><div class="d">It has no PHP-FPM sites, session limits or database users to check.</div></li>
<?php endif; ?>
				</ul>
			</div></div>
		</div>
	</div>

	<div class="card mb-3">
		<div class="card-header flex-wrap gap-2">
			<div class="btn-group ra-tabs" role="tablist" aria-label="What to show">
				<button type="button" class="btn btn-white btn-sm active" data-m="cpu" role="tab" aria-selected="true">CPU</button>
				<button type="button" class="btn btn-white btn-sm" data-m="mem" role="tab" aria-selected="false">Memory</button>
				<button type="button" class="btn btn-white btn-sm" data-m="pr" role="tab" aria-selected="false">Processes</button>
				<button type="button" class="btn btn-white btn-sm" data-m="wk" role="tab" aria-selected="false">PHP workers</button>
				<button type="button" class="btn btn-white btn-sm" data-m="db" role="tab" aria-selected="false">Database connections</button>
			</div>
			<label class="form-check form-switch ms-auto mb-0" id="ra-srv-w" title="The whole server's CPU or memory, on the same scale">
				<input class="form-check-input" type="checkbox" id="ra-srv"><span class="form-check-label">Show the whole server</span>
			</label>
		</div>
		<div class="card-body">
			<div class="ra-cw" id="ra-cw">
				<svg class="ra-chart" id="ra-svg" role="img" aria-label="Usage over time"></svg>
				<div class="ra-tip" id="ra-tip" hidden></div>
			</div>
			<div class="ra-legend mt-2" id="ra-legend"></div>
		</div>
	</div>

	<div class="card mb-3">
		<div class="card-header"><h3 class="card-title">What it used</h3><span class="text-muted small ms-2">in <?=h($ra_label)?>, average and highest check</span></div>
		<div class="table-responsive">
			<table class="table card-table table-vcenter">
				<thead><tr><th>What</th><th class="ra-num">CPU</th><th class="ra-num">Highest</th><th class="ra-num">Memory</th><th class="ra-num">Highest</th><th class="ra-num">At most</th><th>Limit</th></tr></thead>
				<tbody>
<?php foreach ($ra_rows as $r): $x = $r['x']; $db_row = strncmp($r['k'], 'db:', 3) === 0; ?>
					<tr>
						<td class="ra-k"><?php if (!$db_row): ?><span class="sw" data-k="<?=h($r['k'])?>"></span><?php endif; ?><?=h($r['name'])?></td>
						<td class="ra-num"><?=$db_row ? '' : h($ra_pc($x['cpu']))?></td>
						<td class="ra-num"><?=$db_row ? '' : h($ra_pc($x['cpu_max']))?></td>
						<td class="ra-num"><?=$db_row ? '' : h($ra_mb($x['mem']))?></td>
						<td class="ra-num"><?=$db_row ? '' : h($ra_mb($x['mem_max']))?></td>
						<td class="ra-num"><?=number_format($x['pr_max'])?> <span class="text-muted small"><?=h($r['unit'])?></span></td>
						<td class="text-muted"><?=$r['lim'] !== '' ? h($r['lim']) : '-'?></td>
					</tr>
<?php endforeach; ?>
					<tr class="ra-g">
						<td>All together</td>
						<td class="ra-num"><?=h($ra_pc($ra['total']['cpu']))?></td>
						<td class="ra-num"><?=h($ra_pc($ra['total']['cpu_max']))?></td>
						<td class="ra-num"><?=h($ra_mb($ra['total']['mem']))?></td>
						<td class="ra-num"><?=h($ra_mb($ra['total']['mem_max']))?></td>
						<td class="ra-num"><?=number_format($ra['total']['pr_max'])?> <span class="text-muted small">processes</span></td>
						<td></td>
					</tr>
				</tbody>
			</table>
		</div>
		<div class="card-footer text-muted small">
			CPU: 100% = one core. Memory: what its processes hold, a page several of them share counted once. "Highest" of each part is its own busiest check, so they need not add up.
			Database queries run in MariaDB and sites on PHP inside Apache (mod_php) run as the web server: neither is counted per account. A process shorter than a minute may not show.
		</div>
	</div>

	<div class="card mb-3">
		<div class="card-header"><h3 class="card-title">Limits reached</h3><span class="text-muted small ms-2">in <?=h($ra_label)?></span></div>
<?php if (!$ra['events']): ?>
		<div class="card-body text-muted">Nothing reached a limit.</div>
<?php else: ?>
		<div class="table-responsive">
			<table class="table card-table table-vcenter">
				<thead><tr><th>What</th><th>Where</th><th>When</th><th class="ra-num">Times</th></tr></thead>
				<tbody>
<?php foreach ($ra['events'] as $e): $d = (array)$e['detail']; ?>
					<tr>
						<td><?=h($ra_ev_names[$e['kind']] ?? $e['kind'])?><?php if (!empty($d['script'])): ?><div class="text-muted small"><?=h($d['script'])?><?=!empty($d['request']) ? ' ('.h($d['request']).')' : ''?></div><?php elseif (!empty($d['proc'])): ?><div class="text-muted small"><?=h($d['proc'])?><?=!empty($d['mb']) ? ', '.h($ra_mb($d['mb'])) : ''?></div><?php endif; ?></td>
						<td><?=h($e['subject'] !== '' ? $e['subject'] : 'SSH, cron and terminal')?></td>
						<td class="text-nowrap"><?=h($ra_when($e['first']))?><?=$e['last'] - $e['first'] >= 60 ? ' to '.h(date('H:i', $e['last'])) : ''?></td>
						<td class="ra-num"><?=number_format($e['n'])?><?=$e['kind'] === 'cpu_held' ? ' min' : ''?></td>
					</tr>
<?php endforeach; ?>
				</tbody>
			</table>
		</div>
<?php endif; ?>
	</div>

	<div class="card mb-3" id="now">
		<div class="card-header">
			<h3 class="card-title">Running now</h3>
			<span class="text-muted small ms-2"><?=$ra_procs ? 'at '.h(date('H:i:s', $ra_procs['at'])) : ''?></span>
			<a class="btn btn-white btn-sm ms-auto" href="/resources/<?=h(rawurlencode($ra_user))?>/?range=<?=h($ra_range)?>#now">Refresh</a>
		</div>
<?php if (!$ra_procs): ?>
		<div class="card-body text-muted">What it runs now could not be read.</div>
<?php else: ?>
		<div class="table-responsive">
			<table class="table card-table table-vcenter">
				<thead><tr><th>Process</th><th class="ra-num">CPU</th><th class="ra-num">Memory</th><th class="ra-num">Running for</th><th></th></tr></thead>
				<tbody>
<?php $any = false; foreach ($ra_procs['groups'] as $g): if (!$g['procs']) continue; $any = true; ?>
					<tr class="ra-g"><td><span class="sw" data-k="<?=h($g['k'])?>"></span><?=h(strncmp($g['k'], 'php:', 4) === 0 ? 'PHP of '.$g['name'] : $g['name'])?> <span class="text-muted small fw-normal ms-1"><?=count($g['procs'])?></span></td><td class="ra-num"><?=h($ra_pc($g['cpu']))?></td><td class="ra-num"><?=h($ra_mb($g['mem']))?></td><td></td><td></td></tr>
<?php foreach ($g['procs'] as $p): ?>
					<tr>
						<td class="ra-cmd"><code title="<?=h($p['cmd'])?>"><?=h($p['cmd'])?></code> <span class="text-muted small">pid <?=(int)$p['pid']?></span></td>
						<td class="ra-num<?=$p['cpu'] >= 50 ? ' text-danger fw-bold' : ''?>"><?=h($ra_pc($p['cpu']))?></td>
						<td class="ra-num"><?=h($ra_mb($p['mem']))?></td>
						<td class="ra-num"><?=h($ra_age((int)$p['age']))?></td>
						<td class="text-end">
							<form method="post" action="/" class="d-inline ra-stop" data-cmd="<?=h(mb_strimwidth($p['cmd'], 0, 80, '…'))?>" data-pid="<?=(int)$p['pid']?>">
								<input type="hidden" name="action" value="resources-stop"><input type="hidden" name="user" value="<?=h($ra_user)?>">
								<input type="hidden" name="pid" value="<?=(int)$p['pid']?>"><input type="hidden" name="start" value="<?=h($p['start'])?>"><input type="hidden" name="range" value="<?=h($ra_range)?>">
								<button type="submit" class="btn btn-white btn-sm" title="Stop it: TERM, then KILL after 5 seconds, sent as the account">Stop</button>
							</form>
						</td>
					</tr>
<?php endforeach; endforeach; ?>
<?php if (!$any): ?>
					<tr><td colspan="5" class="text-muted">Nothing running right now. A site's PHP workers start with its visitors.</td></tr>
<?php endif; ?>
				</tbody>
			</table>
		</div>
		<div class="card-footer text-muted small">CPU over the time since the last check (100% = one core). Also <code>reqad resources show <?=h($ra_user)?></code> and <code>reqad resources processes <?=h($ra_user)?></code>.</div>
<?php endif; ?>
	</div>
<?php endif; ?>
</div>

<?php if ($ra): ?>
<script type="application/json" id="ra-data"><?=json_encode(array(
	'from' => $ra['from'], 'to' => $ra['to'], 'step' => $ra['step'], 'now' => $ra['now'], 'range' => $ra_range,
	'series' => $ra['series'], 'db_users' => $ra['db_users'], 'buckets' => $ra['buckets'], 'kinds' => $ra['kinds'],
	'events' => array_map(function ($e) { return array('kind' => $e['kind'], 'subject' => $e['subject'], 'first' => $e['first'], 'last' => $e['last'], 'n' => $e['n']); }, $ra['events']),
	'sites' => $ra['limits']['sites'], 'db_per_user' => (int)$ra['limits']['db_per_user'], 'srv' => (object)$ra['srv_points'],
	'cores' => (int)$ra['limits']['cores'], 'ram' => (int)$ra['limits']['ram_mb']), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)?></script>
<script>
(function () {
	'use strict';
	var D = JSON.parse(document.getElementById('ra-data').textContent);
	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function mb(v) { v = v || 0; return v > 0 && v < 1 ? '<1 MB' : v >= 1024 ? (v / 1024).toFixed(v >= 10240 ? 0 : 1) + ' GB' : Math.round(v) + ' MB'; }
	function pc(v) { v = v || 0; if (v > 0 && v < 0.005) return '<0.01%'; return (v > 0 && v < 0.995 ? (Math.round(v * 100) / 100).toString() : v < 10 ? (Math.round(v * 10) / 10).toString() : Math.round(v)) + '%'; }
	function two(n) { return (n < 10 ? '0' : '') + n; }
	function hm(ts) { var d = new Date(ts * 1000); return two(d.getHours()) + ':' + two(d.getMinutes()); }
	function day(ts) {
		var d = new Date(ts * 1000), n = new Date();
		var days = Math.round((new Date(n.getFullYear(), n.getMonth(), n.getDate()) - new Date(d.getFullYear(), d.getMonth(), d.getDate())) / 864e5);
		return days === 0 ? 'today' : days === 1 ? 'yesterday' : d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' });
	}
	var css = getComputedStyle($('#ra-page'));
	function col(name) { return css.getPropertyValue('--ra-' + name).trim(); }

	/* series and their colours: the colour follows the part, never its rank.
	   Sessions, mail and the rest have their own; up to 5 sites get the next
	   slots, more sites are folded into one "PHP of N more sites". */
	var SITES = {}; D.sites.forEach(function (s) { SITES[s.domain] = s; });
	var use = function (k) { var x = D.kinds[k]; return x ? x.cpu + x.mem / 50 + x.pr_max : 0; };
	var php = D.series.filter(function (s) { return s.k.indexOf('php:') === 0 && D.kinds[s.k]; });
	var keep = php.slice().sort(function (a, b) { return use(b.k) - use(a.k); }).slice(0, php.length > 5 ? 4 : 5).map(function (s) { return s.k; });
	var SER = [], COLOR = { ses: col('ses'), mail: col('mail'), oth: col('oth') }, slot = 1, folded = [];
	D.series.forEach(function (s) {
		if (s.k.indexOf('php:') === 0) {
			if (!D.kinds[s.k]) return;
			if (keep.indexOf(s.k) < 0) { folded.push(s.k); return; }
			COLOR[s.k] = col('s' + slot++);
			SER.push({ k: [s.k], n: 'PHP of ' + s.name, c: COLOR[s.k], php: true });
			return;
		}
		if (!D.kinds[s.k]) return;
		SER.push({ k: [s.k], n: s.name, c: COLOR[s.k] });
	});
	if (folded.length) {
		var at = 0; SER.forEach(function (s, i) { if (s.php || s.k[0] === 'ses') at = i + 1; });
		folded.forEach(function (k) { COLOR[k] = col('more'); });
		SER.splice(at, 0, { k: folded, n: 'PHP of ' + folded.length + ' more sites', c: col('more'), php: true });
	}
	var DBS = D.db_users.map(function (u, i) { var c = col('s' + (i % 5 + 1)); COLOR[u.k] = c; return { k: [u.k], n: u.name, c: c }; });
	$$('.sw[data-k]').forEach(function (e) { var c = COLOR[e.getAttribute('data-k')]; if (c) e.style.background = c; else e.remove(); });

	var B = [], byT = {};
	D.buckets.forEach(function (b) { byT[b.t] = b; });
	for (var t = D.from; t < D.to; t += D.step) B.push(byT[t] || { t: t, n: 0, k: {}, top: [0, 0, 0, 0, 0, 0] });

	var metric = 'cpu', showSrv = false;
	function val(b, s, mk) {
		var v = 0;
		s.k.forEach(function (k) { var x = b.k[k]; if (x) v += mk === 'cpu' ? x[0] : mk === 'mem' ? x[1] : mk === 'pr' ? x[2] : x[3]; });
		return v;
	}
	function series(mk) { return mk === 'wk' ? SER.filter(function (s) { return s.php; }) : mk === 'db' ? DBS : SER; }
	function stacked(mk) { return mk === 'cpu' || mk === 'mem' || mk === 'pr'; }
	function fmtv(mk, v) { return mk === 'cpu' ? pc(v) : mk === 'mem' ? mb(v) : String(Math.round(v)); }
	function srv(b, mk) { var x = D.srv[b.t]; return x ? (mk === 'cpu' ? x[0] : x[1]) : null; }
	function limitOf(mk) {
		if (mk === 'db') return D.db_per_user || 0;
		if (mk !== 'wk') return 0;
		var m = null, same = true;
		series('wk').forEach(function (s) { s.k.forEach(function (k) { var x = SITES[k.slice(4)] && SITES[k.slice(4)].max_children; if (!x) return; if (m === null) m = x; else if (m !== x) same = false; }); });
		return same && m ? m : 0;
	}
	function niceStep(v) { if (v <= 0) return 1; var p = Math.pow(10, Math.floor(Math.log10(v))), n = v / p; return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * p; }
	var EVN = { php_full: 'All PHP workers busy', timeout: 'Request stopped', db_full: 'Database connections at the limit', mem_kill: 'Stopped by the memory limit', tasks: 'Process refused', cpu_held: 'Held at the CPU limit' };
	function bucketOf(ts) { return Math.floor((ts - D.from) / D.step); }

	function chart() {
		var svg = $('#ra-svg'), wrap = $('#ra-cw'), leg = $('#ra-legend'), mk = metric, SR = series(mk), st = stacked(mk), n = B.length;
		$('#ra-srv-w').style.visibility = mk === 'cpu' || mk === 'mem' ? 'visible' : 'hidden';
		var W = svg.clientWidth || 800, H = 260, L = 56, Rm = 10, Tm = 14, Bm = 26;
		var withSrv = showSrv && (mk === 'cpu' || mk === 'mem');
		var vals = B.map(function (b) {
			var v = st ? SR.reduce(function (a, s) { return a + val(b, s, mk); }, 0) : Math.max.apply(null, SR.map(function (s) { return val(b, s, mk); }).concat([0]));
			if (withSrv) v = Math.max(v, srv(b, mk) || 0);
			return v;
		});
		var top = Math.max.apply(null, vals.concat([mk === 'wk' ? 4 : mk === 'mem' ? 64 : mk === 'cpu' ? 1 : 2]));
		var lim = limitOf(mk), showLim = lim && lim <= top * 1.6;
		var want = Math.max(top, showLim ? lim : 0) * 1.08;
		var step = mk === 'mem' && want > 1536 ? niceStep(want / 4 / 1024) * 1024 : niceStep(want / 4);
		if (mk === 'wk' || mk === 'db' || mk === 'pr') step = Math.max(1, Math.round(step));
		var ticks = Math.max(2, Math.ceil(want / step)), max = step * ticks;
		var x = function (i) { return L + (W - L - Rm) * (i + 0.5) / n; }, y = function (v) { return Tm + (H - Tm - Bm) * (1 - Math.min(v, max) / max); };
		var h = '<g class="grid">';
		for (var g = 0; g <= ticks; g++) { var gy = y(step * g); h += '<line x1="' + L + '" x2="' + (W - Rm) + '" y1="' + gy + '" y2="' + gy + '"/><text x="' + (L - 8) + '" y="' + (gy + 4) + '" text-anchor="end">' + esc(fmtv(mk, step * g)) + '</text>'; }
		h += '</g>';
		if (st) {
			var base = B.map(function () { return 0; });
			SR.forEach(function (s) {
				var upper = B.map(function (b, i) { return base[i] + val(b, s, mk); });
				if (!upper.some(function (u, i) { return u - base[i] > 0; })) return;
				var d = 'M' + x(0).toFixed(1) + ',' + y(upper[0]).toFixed(1);
				for (var i = 1; i < n; i++) d += 'L' + x(i).toFixed(1) + ',' + y(upper[i]).toFixed(1);
				for (var j = n - 1; j >= 0; j--) d += 'L' + x(j).toFixed(1) + ',' + y(base[j]).toFixed(1);
				h += '<path class="ar" fill="' + s.c + '" d="' + d + 'Z"/>';
				base = upper;
			});
		} else {
			SR.forEach(function (s) {
				var d = '';
				B.forEach(function (b, i) { d += (i ? 'L' : 'M') + x(i).toFixed(1) + ',' + y(val(b, s, mk)).toFixed(1); });
				h += '<path class="ln" stroke="' + s.c + '" d="' + d + '"/>';
			});
		}
		if (withSrv) {
			var d2 = '', pen = 'M';
			B.forEach(function (b, i) { var v = srv(b, mk); if (v === null) { pen = 'M'; return; } d2 += pen + x(i).toFixed(1) + ',' + y(v).toFixed(1); pen = 'L'; });
			h += '<path class="srv" d="' + d2 + '"/>';
		}
		if (showLim) h += '<line class="lim" x1="' + L + '" x2="' + (W - Rm) + '" y1="' + y(lim) + '" y2="' + y(lim) + '"/><text class="limtxt" x="' + (W - Rm - 4) + '" y="' + (y(lim) - 6) + '" text-anchor="end">' + esc(mk === 'db' ? 'Limit per user' : 'Limit per site') + '</text>';
		D.events.forEach(function (e) { var i = Math.min(n - 1, Math.max(0, bucketOf(e.first))); h += '<circle class="mark" cx="' + x(i) + '" cy="' + (H - Bm - 1) + '" r="5"/>'; });
		var every = (D.range === 'day' ? 3 : 6) * (W < 560 ? 2 : 1);
		B.forEach(function (b, i) { var d = new Date((b.t + D.step) * 1000); if (d.getMinutes() < D.step / 60 && d.getHours() % every === 0) h += '<text x="' + x(i) + '" y="' + (H - 8) + '" text-anchor="middle">' + esc(d.getHours() === 0 ? d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : hm(b.t + D.step)) + '</text>'; });
		h += '<line class="cur" id="ra-cur" x1="0" x2="0" y1="' + Tm + '" y2="' + (H - Bm) + '" visibility="hidden"/>';
		h += '<rect class="hitzone" x="' + L + '" y="' + Tm + '" width="' + (W - L - Rm) + '" height="' + (H - Tm - Bm + 12) + '"/>';
		svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
		svg.innerHTML = h;

		var tip = $('#ra-tip'), cur = $('#ra-cur'), zone = $('.hitzone', svg);
		zone.addEventListener('mousemove', function (ev) {
			var r = svg.getBoundingClientRect(), px = (ev.clientX - r.left) * W / r.width;
			var i = Math.max(0, Math.min(n - 1, Math.floor((px - L) / ((W - L - Rm) / n)))), b = B[i];
			cur.setAttribute('x1', x(i)); cur.setAttribute('x2', x(i)); cur.setAttribute('visibility', 'visible');
			var s = '<b>' + esc(hm(b.t) + ' to ' + hm(Math.min(b.t + D.step, D.now)) + ', ' + day(b.t)) + '</b>';
			if (!b.n) s += '<div class="src">Not checked in this time</div>';
			else {
				SR.slice().reverse().forEach(function (x2) {
					var v = val(b, x2, mk);
					if (st && v < 0.05) return;
					s += '<div class="r"><span><i class="sw" style="background:' + x2.c + '"></i>' + esc(x2.n) + '</span><span>' + esc(fmtv(mk, v)) + '</span></div>';
				});
				if (st) s += '<div class="r tot"><span>This account, on average</span><span>' + esc(fmtv(mk, SR.reduce(function (a, x3) { return a + val(b, x3, mk); }, 0))) + '</span></div>'
					+ '<div class="r"><span>Highest check</span><span>' + esc(fmtv(mk, b.top[mk === 'cpu' ? 0 : mk === 'mem' ? 2 : 4])) + '</span></div>';
				else s += '<div class="src">Highest check in this time</div>';
			}
			if (withSrv && srv(b, mk) !== null) s += '<div class="r"><span>Whole server, on average</span><span>' + esc(fmtv(mk, srv(b, mk))) + '</span></div>';
			D.events.forEach(function (e) { var a = bucketOf(e.first), z = bucketOf(e.last); if (a === i || (a < i && z >= i)) s += '<div class="ev">' + esc(EVN[e.kind] || e.kind) + (e.subject ? ': ' + esc(e.subject) : '') + '</div>'; });
			tip.innerHTML = s; tip.hidden = false;
			var box = wrap.getBoundingClientRect(), tw = tip.offsetWidth, cx = (x(i) / W) * r.width + (r.left - box.left);
			var left = cx + 14; if (left + tw > box.width - 4) left = cx - tw - 14;
			tip.style.left = Math.max(4, left) + 'px'; tip.style.top = '4px';
		});
		zone.addEventListener('mouseleave', function () { tip.hidden = true; cur.setAttribute('visibility', 'hidden'); });

		var l = SR.map(function (s) { return '<span><i class="sw" style="background:' + s.c + '"></i>' + esc(s.n) + '</span>'; }).join('');
		if (!SR.length) l = '<span class="text-muted">' + esc(mk === 'db' ? 'No database connections in this time.' : mk === 'wk' ? 'No PHP-FPM worker ran in this time.' : 'Nothing ran in this time.') + '</span>';
		if (withSrv) l += '<span><i class="sw dash" style="color:' + col('srv') + '"></i>Whole server (all accounts and services)</span>';
		if (lim) l += '<span><i class="sw dash" style="color:' + col('lim') + '"></i>' + esc((mk === 'db' ? 'Limit for each database user: ' : 'Limit for each site: ') + lim + (showLim ? '' : ' (above the chart)')) + '</span>';
		else if (mk === 'wk') {
			var own = series('wk').filter(function (s) { return s.k.length === 1 && SITES[s.k[0].slice(4)] && SITES[s.k[0].slice(4)].max_children; }).map(function (s) { return s.k[0].slice(4) + ' ' + SITES[s.k[0].slice(4)].max_children; });
			if (own.length) l += '<span>' + esc('Each site\'s own limit: ' + own.join(', ')) + '</span>';
		}
		if (D.events.length) l += '<span><i class="sw" style="background:' + col('mark') + ';border-radius:50%"></i>A limit was reached</span>';
		if (mk === 'cpu') l += '<span class="text-muted">100% = one core; the server has ' + D.cores + ' (' + D.cores * 100 + '%)</span>';
		leg.innerHTML = l;
		svg.setAttribute('aria-label', $('.ra-tabs .active').textContent + ' over ' + (D.range === 'day' ? 'the last 24 hours' : 'the last 48 hours'));
	}

	$$('.ra-tabs .btn').forEach(function (b) {
		b.addEventListener('click', function () {
			metric = b.getAttribute('data-m');
			$$('.ra-tabs .btn').forEach(function (o) { var on = o === b; o.classList.toggle('active', on); o.setAttribute('aria-selected', on ? 'true' : 'false'); });
			chart();
		});
	});
	$('#ra-srv').addEventListener('change', function () { showSrv = this.checked; chart(); });
	$$('form.ra-stop').forEach(function (f) {
		f.addEventListener('submit', function (e) {
			if (!confirm('Stop ' + f.getAttribute('data-cmd') + ' (process ' + f.getAttribute('data-pid') + ')?\n\nIt is asked to stop, and ended after 5 seconds if it does not. A PHP worker\'s visitor gets an error page.')) e.preventDefault();
		});
	});
	var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(chart, 120); });
	chart();
})();
</script>
<?php endif; ?>

<?php include('templates/footer.php'); ?>
