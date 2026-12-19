<?php
	/* Server > Processes (/processes/): what the server runs now, busiest
	   first, refreshed every 5 seconds; Stop one process or every process of a
	   hosting account. Opened from the load box next to the logo (desktop) or
	   the dashboard's Load average card. Data: ajax-processes =
	   processes_list(); Stop: process_stop() / processes_stop_user() through
	   scripts/process_stop.sh (modules/functions.php). */
	include('templates/header.php');
?>
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <div class="page-pretitle">Server</div>
                <h2 class="page-title">Processes</h2>
              </div>
              <div class="col-auto ms-auto d-flex align-items-center gap-3">
                <span class="text-muted small" id="pr-status" aria-live="polite">Reading&hellip;</span>
                <button type="button" class="btn btn-white" id="pr-pause" aria-pressed="false" title="Stop or start refreshing the list every 5 seconds">
                  <svg xmlns="http://www.w3.org/2000/svg" class="icon pr-i-pause" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M6 5m0 1a1 1 0 0 1 1 -1h2a1 1 0 0 1 1 1v12a1 1 0 0 1 -1 1h-2a1 1 0 0 1 -1 -1z"/><path d="M14 5m0 1a1 1 0 0 1 1 -1h2a1 1 0 0 1 1 1v12a1 1 0 0 1 -1 1h-2a1 1 0 0 1 -1 -1z"/></svg>
                  <svg xmlns="http://www.w3.org/2000/svg" class="icon pr-i-play" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" hidden><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 4v16l13 -8z"/></svg>
                  <span class="pr-pause-label">Pause</span>
                </button>
              </div>
            </div>
        </div>

<style>
	#pr-page .pr-sum { display: flex; flex-wrap: wrap; gap: 12px 40px; }
	#pr-page .pr-sum > div { display: grid; align-content: start; min-width: 150px; }
	#pr-page .pr-sum b { font-size: 1.25rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
	#pr-page .pr-sum b small { font-size: .8rem; color: #656d77; font-weight: 500; }
	#pr-page .pr-sum > div > span { color: #656d77; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; font-weight: 600; margin-bottom: 2px; }
	#pr-page .pr-sum .pr-ic { color: #a5abb4; margin: -2px 6px 0 0; vertical-align: middle; }
	#pr-page .pr-sum em { font-style: normal; color: #656d77; font-size: .8rem; }
	#pr-page .pr-sum .pr-meter { height: 4px; margin: 4px 0 2px; background: rgba(98,105,118,.12); border-radius: 2px; overflow: hidden; }
	#pr-page .pr-sum .pr-meter i { display: block; height: 100%; width: 0; background: #206bc4; transition: width .4s; }
	#pr-page .pr-sum .pr-meter i.warn { background: #f59f00; }
	#pr-page .pr-sum .pr-meter i.high { background: #d63939; }
	#pr-page .pr-busy { color: #f59f00; }
	#pr-page .pr-high { color: #d63939; }

	#pr-page .table td, #pr-page .table th { vertical-align: middle; }
	#pr-page .pr-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
	#pr-page td.pr-pid { font-variant-numeric: tabular-nums; color: #656d77; }
	#pr-page td.pr-user { white-space: nowrap; }
	#pr-page .pr-bar { display: flex; align-items: center; justify-content: flex-end; gap: 8px; }
	#pr-page .pr-bar i { display: block; width: 64px; height: 6px; border-radius: 3px; background: rgba(98,105,118,.1); overflow: hidden; flex: none; }
	#pr-page .pr-bar i b { display: block; height: 100%; background: #206bc4; }
	#pr-page .pr-bar i b.warn { background: #f59f00; }
	#pr-page .pr-bar i b.high { background: #d63939; }
	#pr-page .pr-bar small { color: #9aa0ac; }
	#pr-page .pr-bar span { min-width: 3.2em; }
	#pr-page tr.pr-idle .pr-bar span { color: #9aa0ac; }
	#pr-page td.pr-cmd { max-width: 0; width: 55%; }
	#pr-page td.pr-cmd code { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; background: none; border: 0; box-shadow: none; padding: 0; color: #232e3c; font-size: .8125rem; }
	#pr-page tr.pr-open td.pr-cmd code { white-space: pre-wrap; word-break: break-all; }
	#pr-page td.pr-cmd .pr-meta { display: none; color: #656d77; font-size: .8rem; margin-top: 4px; }
	#pr-page tr.pr-open td.pr-cmd .pr-meta { display: block; }
	#pr-page tbody tr { cursor: pointer; }
	#pr-page tbody tr.pr-kernel td.pr-cmd code { color: #656d77; }
	#pr-page .pr-tag { display: inline-block; font-size: .7rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: #656d77;
	                   background: rgba(98,105,118,.08); border-radius: 3px; padding: 0 5px; margin-left: 6px; vertical-align: 1px; }
	#pr-page .pr-stop { visibility: hidden; }
	#pr-page tbody tr:hover .pr-stop, #pr-page tbody tr.pr-open .pr-stop, #pr-page .pr-stop:focus { visibility: visible; }
	@media (hover: none) { #pr-page .pr-stop { visibility: visible; } }
	#pr-page th .pr-sort { all: unset; cursor: pointer; display: inline-flex; gap: 4px; align-items: center; text-transform: inherit; letter-spacing: inherit; font: inherit; color: inherit; }
	#pr-page th .pr-sort:hover { color: #206bc4; }
	#pr-page th .pr-sort:focus-visible { outline: 2px solid #206bc4; outline-offset: 2px; }
	#pr-page th .pr-sort::after { content: "\2195"; opacity: .35; font-size: .9em; }
	#pr-page th[aria-sort="descending"] .pr-sort, #pr-page th[aria-sort="ascending"] .pr-sort { color: #206bc4; }
	#pr-page th[aria-sort="descending"] .pr-sort::after { content: "\2193"; opacity: 1; }
	#pr-page th[aria-sort="ascending"] .pr-sort::after { content: "\2191"; opacity: 1; }
	#pr-page .pr-more { text-align: center; padding: .75rem; border-top: 1px solid rgba(98,105,118,.16); }
	#pr-pause[aria-pressed="true"] { color: #206bc4; border-color: #206bc4; }
	@media (max-width: 767.98px) {
		#pr-page .pr-hide-sm { display: none; }
		#pr-page td.pr-cmd { width: auto; }
	}
</style>

<div id="pr-page">
	<div id="pr-msg"></div>

	<div class="card mb-3">
		<div class="card-body">
			<div class="pr-sum">
				<div>
					<span><svg xmlns="http://www.w3.org/2000/svg" class="pr-ic" width="16" height="16" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3 12h4l3 8l4 -16l3 8h4"/></svg>Load average</span>
					<b id="pr-load">&nbsp;</b>
					<em id="pr-load-sub">1, 5 and 15 minutes</em>
				</div>
				<div>
					<span><svg xmlns="http://www.w3.org/2000/svg" class="pr-ic" width="16" height="16" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M5 5m0 1a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v12a1 1 0 0 1 -1 1h-12a1 1 0 0 1 -1 -1z"/><path d="M9 9h6v6h-6z"/><path d="M3 10h2"/><path d="M3 14h2"/><path d="M10 3v2"/><path d="M14 3v2"/><path d="M21 10h-2"/><path d="M21 14h-2"/><path d="M14 21v-2"/><path d="M10 21v-2"/></svg>CPU in use</span>
					<b id="pr-cpu">&nbsp;</b>
					<div class="pr-meter"><i id="pr-cpu-bar"></i></div>
				</div>
				<div>
					<span><svg xmlns="http://www.w3.org/2000/svg" class="pr-ic" width="16" height="16" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3 7m0 1a1 1 0 0 1 1 -1h16a1 1 0 0 1 1 1v7a1 1 0 0 1 -1 1h-16a1 1 0 0 1 -1 -1z"/><path d="M7 10h2v3h-2z"/><path d="M11 10h2v3h-2z"/><path d="M15 10h2v3h-2z"/><path d="M6 16v2"/><path d="M10 16v2"/><path d="M14 16v2"/><path d="M18 16v2"/></svg>Memory in use</span>
					<b id="pr-mem">&nbsp;</b>
					<div class="pr-meter"><i id="pr-mem-bar"></i></div>
					<em id="pr-swap"></em>
				</div>
				<div>
					<span><svg xmlns="http://www.w3.org/2000/svg" class="pr-ic" width="16" height="16" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M13 5h8"/><path d="M13 9h5"/><path d="M13 15h8"/><path d="M13 19h5"/><path d="M3 4m0 1a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1z"/><path d="M3 14m0 1a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1z"/></svg>Processes</span>
					<b id="pr-count">&nbsp;</b>
					<em id="pr-count-sub"></em>
				</div>
				<div>
					<span><svg xmlns="http://www.w3.org/2000/svg" class="pr-ic" width="16" height="16" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3 12a9 9 0 1 0 18 0a9 9 0 0 0 -18 0"/><path d="M12 7v5l3 3"/></svg>Up for</span>
					<b id="pr-up">&nbsp;</b>
				</div>
			</div>
		</div>
	</div>

	<div class="card">
		<div class="card-body border-bottom py-3">
			<div class="row g-2 align-items-center">
				<div class="col-12 col-md-auto">
					<input type="search" class="form-control" id="pr-q" placeholder="Find a process, user or PID" autocomplete="off" style="min-width:260px">
				</div>
				<div class="col-auto">
					<select class="form-select" id="pr-who" aria-label="Whose processes">
						<option value="">Everyone</option>
						<option value="acct">Hosting accounts</option>
						<option value="sys">The server (not accounts)</option>
					</select>
				</div>
				<div class="col-12 col-md-auto ms-md-auto">
					<div class="input-group">
						<select class="form-select" id="pr-kill-user" aria-label="Hosting account">
							<option value="">Hosting account&hellip;</option>
						</select>
						<button type="button" class="btn btn-outline-danger" id="pr-kill-user-btn" disabled>Stop all its processes</button>
					</div>
				</div>
			</div>
		</div>
		<div class="table-responsive">
			<table class="table card-table table-vcenter" id="pr-table">
				<thead>
					<tr>
						<th class="pr-num"><button type="button" class="pr-sort" data-s="pid">PID</button></th>
						<th><button type="button" class="pr-sort" data-s="user">User</button></th>
						<th class="pr-num pr-hide-sm" title="Nice value: higher = gives way to others"><button type="button" class="pr-sort" data-s="ni">Nice</button></th>
						<th class="pr-num" aria-sort="descending" title="100% = one CPU, over the last few seconds"><button type="button" class="pr-sort" data-s="cpu">CPU</button></th>
						<th class="pr-num" title="Memory it holds now (resident), as a share of the server's RAM; the bar compares it with the biggest one"><button type="button" class="pr-sort" data-s="mem">Memory</button></th>
						<th class="pr-num pr-hide-sm" title="How long it has been running"><button type="button" class="pr-sort" data-s="age">Running</button></th>
						<th><button type="button" class="pr-sort" data-s="cmd">Command</button></th>
						<th class="w-1"></th>
					</tr>
				</thead>
				<tbody id="pr-rows">
					<tr><td colspan="8" class="text-muted text-center py-4">Reading the processes&hellip;</td></tr>
				</tbody>
			</table>
		</div>
		<div class="pr-more" id="pr-more" hidden><a href="#" id="pr-more-link"></a></div>
	</div>
	<p class="text-muted small mt-2 mb-0">Click a row for its full command and details. Kernel threads are listed only while they use the CPU.
		Stop sends TERM, and KILL when the process is still running 5 seconds later.</p>

	<div class="modal modal-blur fade" id="pr-modal" tabindex="-1" aria-hidden="true">
		<div class="modal-dialog modal-dialog-centered" role="document">
			<div class="modal-content">
				<div class="modal-status bg-danger"></div>
				<div class="modal-header">
					<h5 class="modal-title" id="pr-modal-title">Stop process</h5>
					<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body" id="pr-modal-body"></div>
				<div class="modal-footer">
					<button type="button" class="btn" data-bs-dismiss="modal">Cancel</button>
					<button type="button" class="btn btn-danger" id="pr-modal-go">Stop</button>
				</div>
			</div>
		</div>
	</div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
	var LIMIT = 100, EVERY = 5000;
	var rowsEl = document.getElementById('pr-rows'), statusEl = document.getElementById('pr-status');
	var qEl = document.getElementById('pr-q'), whoEl = document.getElementById('pr-who');
	var killSel = document.getElementById('pr-kill-user'), killBtn = document.getElementById('pr-kill-user-btn');
	var pauseBtn = document.getElementById('pr-pause'), table = document.getElementById('pr-table');
	var modalEl = document.getElementById('pr-modal');
	document.body.appendChild(modalEl);      // outside the footer's unclosed div
	var modal = bootstrap.Modal.getOrCreateInstance(modalEl);

	var data = null, sort = { key: 'cpu', dir: 'desc' }, showAll = false, paused = false, hover = false,
	    open = {}, timer = null, busy = false, pending = null, lastAt = 0;
	var TEXT = { user: 1, cmd: 1 };

	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function post(params) {
		var body = new URLSearchParams(params);
		return fetch('/', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-CSRF-Token': window.CSRF } })
			.then(function (r) { if (!r.ok) throw new Error('The panel answered ' + r.status + '.'); return r.json(); });
	}
	function mb(kb) {
		var m = kb / 1024;
		return m >= 1024 ? (m / 1024).toFixed(m >= 10240 ? 0 : 1) + ' GB' : (m >= 10 ? Math.round(m) : m.toFixed(1)) + ' MB';
	}
	function pct(v) { return (v >= 10 ? Math.round(v) : (Math.round(v * 10) / 10)) + '%'; }
	function dur(s) {
		var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
		if (d) return d + ' d' + (h ? ' ' + h + ' h' : '');
		if (h) return h + ' h' + (m ? ' ' + m + ' m' : '');
		if (m) return m + ' m';
		return s + ' s';
	}
	function level(v, warn, high) { return v >= high ? 'high' : (v >= warn ? 'warn' : ''); }
	var STATES = { R: 'running', S: 'sleeping', D: 'waiting for the disk (D)', Z: 'zombie (ended, parent has not collected it)', T: 'stopped', t: 'stopped by a debugger', I: 'idle' };

	function message(type, text) {
		var el = document.getElementById('pr-msg');
		el.innerHTML = '<div class="alert alert-' + type + ' alert-dismissible" role="alert"><div>' + esc(text) + '</div>'
			+ '<a class="btn-close" data-bs-dismiss="alert" aria-label="close"></a></div>';
	}

	function summary(r) {
		var l = r.load, cores = l.cores;
		var lv = l.load.map(function (v) { return Number(v).toFixed(2); });
		var cls = l.level === 'high' ? 'pr-high' : (l.level === 'busy' ? 'pr-busy' : '');
		var arrow = l.trend === 'up' ? ' <small title="Going up: the last minute is busier than the last 15">&#8599;</small>'
		          : (l.trend === 'down' ? ' <small title="Going down: the last minute is quieter than the last 15">&#8600;</small>' : '');
		document.getElementById('pr-load').innerHTML = '<span class="' + cls + '">' + lv[0] + '</span> <small>' + lv[1] + ' &nbsp;' + lv[2] + '</small>' + arrow;
		document.getElementById('pr-load-sub').textContent = '1, 5 and 15 minutes; ' + cores + ' CPU' + (cores === 1 ? '' : 's')
			+ (l.level === 'ok' ? '' : (l.level === 'busy' ? ', more work than CPUs' : ', twice as much work as CPUs'));
		document.getElementById('pr-cpu').innerHTML = pct(r.cpu) + ' <small>of ' + cores + ' CPU' + (cores === 1 ? '' : 's') + '</small>';
		var cb = document.getElementById('pr-cpu-bar');
		cb.style.width = Math.min(100, r.cpu) + '%'; cb.className = level(r.cpu, 70, 90);
		var mp = r.mem.total ? r.mem.used / r.mem.total * 100 : 0;
		document.getElementById('pr-mem').innerHTML = mb(r.mem.used) + ' <small>of ' + mb(r.mem.total) + '</small>';
		var mbEl = document.getElementById('pr-mem-bar');
		mbEl.style.width = mp + '%'; mbEl.className = level(mp, 80, 92);
		document.getElementById('pr-swap').textContent = r.mem.swap ? 'swap ' + mb(r.mem.swap_used) + ' of ' + mb(r.mem.swap) : 'no swap';
		document.getElementById('pr-count').textContent = r.count;
		document.getElementById('pr-count-sub').textContent = r.running + ' running, ' + r.threads + ' threads';
		document.getElementById('pr-up').textContent = dur(r.uptime);
		if (window.hdrLoadShow) window.hdrLoadShow(l);       // the box next to the logo

		/* accounts with something running, for "Stop all its processes" */
		var users = {};
		r.procs.forEach(function (p) { if (p.acct) users[p.user] = (users[p.user] || 0) + 1; });
		var keep = killSel.value, html = '<option value="">Hosting account&hellip;</option>';
		Object.keys(users).sort().forEach(function (u) {
			html += '<option value="' + esc(u) + '">' + esc(u) + ' (' + users[u] + ')</option>';
		});
		if (keep && !users[keep]) html += '<option value="' + esc(keep) + '">' + esc(keep) + ' (0)</option>';
		killSel.innerHTML = html;
		killSel.value = keep;
		killBtn.disabled = !killSel.value;
	}

	function visible() {
		var q = qEl.value.trim().toLowerCase(), who = whoEl.value;
		var list = data.procs.filter(function (p) {
			if (who === 'acct' && !p.acct) return false;
			if (who === 'sys' && p.acct) return false;
			if (!q) return true;
			return String(p.pid) === q || p.user.toLowerCase().indexOf(q) !== -1 || p.cmd.toLowerCase().indexOf(q) !== -1;
		});
		var k = sort.key, m = sort.dir === 'asc' ? 1 : -1;
		list.sort(function (a, b) {
			var x = a[k], y = b[k];
			var c = TEXT[k] ? String(x).localeCompare(String(y)) : (x - y);
			return (c || (b.cpu - a.cpu) || (b.mem - a.mem)) * (c ? m : 1);
		});
		return list;
	}

	function render() {
		if (!data) return;
		var list = visible(), shown = showAll ? list : list.slice(0, LIMIT), self = data.self, html = '';
		var now = data.at, memTop = Math.max.apply(null, list.map(function (p) { return p.mem; }).concat([0.01]));
		shown.forEach(function (p) {
			var key = p.pid + ':' + p.start, isOpen = !!open[key];
			var cpuW = Math.min(100, p.cpu), memW = Math.min(100, p.mem / memTop * 100);
			var tags = '';
			if (p.kthread) tags += '<span class="pr-tag">kernel</span>';
			if (p.pid === self[0]) tags += '<span class="pr-tag" title="The panel worker that read this list">this page</span>';
			var started = new Date((now - p.age) * 1000);
			var meta = 'PID ' + p.pid + ' &middot; ' + esc(STATES[p.state] || p.state) + ' &middot; parent ' + p.ppid
				+ ' &middot; ' + p.threads + ' thread' + (p.threads === 1 ? '' : 's') + ' &middot; nice ' + p.ni
				+ ' &middot; started ' + esc(started.toLocaleString()) + ' &middot; ' + mb(p.rss);
			var canStop = !p.kthread && p.pid > 1 && p.state !== 'Z';
			html += '<tr data-k="' + key + '" class="' + (isOpen ? 'pr-open ' : '') + (p.kthread ? 'pr-kernel ' : '') + (p.cpu < 0.1 ? 'pr-idle' : '') + '" tabindex="0" aria-expanded="' + isOpen + '">'
				+ '<td class="pr-num pr-pid">' + p.pid + '</td>'
				+ '<td class="pr-user">' + (p.acct ? '<a href="/account/' + encodeURIComponent(p.user) + '/" title="Account page">' + esc(p.user) + '</a>' : esc(p.user)) + '</td>'
				+ '<td class="pr-num pr-hide-sm">' + p.ni + '</td>'
				+ '<td class="pr-num"><div class="pr-bar"><span>' + pct(p.cpu) + '</span><i class="pr-hide-sm"><b class="' + level(p.cpu, 50, 90) + '" style="width:' + cpuW + '%"></b></i></div></td>'
				+ '<td class="pr-num" title="' + mb(p.rss) + '"><div class="pr-bar"><span>' + pct(p.mem) + '</span><i class="pr-hide-sm"><b class="' + level(p.mem, 15, 30) + '" style="width:' + memW + '%"></b></i></div></td>'
				+ '<td class="pr-num pr-hide-sm">' + dur(p.age) + '</td>'
				+ '<td class="pr-cmd"><code title="' + esc(p.cmd) + '">' + esc(p.cmd) + tags +'</code>' +  '<div class="pr-meta">' + meta + '</div></td>'
				+ '<td>' + (canStop ? '<button type="button" class="btn btn-sm btn-ghost-danger pr-stop" data-k="' + key + '">Stop</button>' : '') + '</td>'
				+ '</tr>';
		});
		if (!shown.length)
			html = '<tr><td colspan="8" class="text-muted text-center py-4">No process matches.</td></tr>';
		rowsEl.innerHTML = html;
		var more = document.getElementById('pr-more');
		more.hidden = list.length <= LIMIT;
		document.getElementById('pr-more-link').textContent = showAll ? 'Show the busiest ' + LIMIT : 'Show all ' + list.length + ' processes';
		table.querySelectorAll('th[aria-sort]').forEach(function (th) { th.removeAttribute('aria-sort'); });
		var th = table.querySelector('.pr-sort[data-s="' + sort.key + '"]');
		if (th) th.parentNode.setAttribute('aria-sort', sort.dir === 'asc' ? 'ascending' : 'descending');
	}

	function status() {
		if (!lastAt) return;
		var t = new Date(lastAt).toLocaleTimeString();
		statusEl.textContent = paused ? 'Paused, read at ' + t
			: (hover ? 'Held while you point at the list, read at ' + t : 'Every 5 seconds, read at ' + t);
	}

	function load() {
		clearTimeout(timer);
		if (busy) return;
		if (paused || hover || document.hidden || modalEl.classList.contains('show')) {
			status();
			timer = setTimeout(load, 1000);
			return;
		}
		busy = true;
		post({ action: 'ajax-processes' }).then(function (r) {
			data = r;
			lastAt = Date.now();
			summary(r);
			render();
			status();
		}).catch(function (e) {
			statusEl.textContent = 'Could not read the processes: ' + e.message;
		}).then(function () {
			busy = false;
			timer = setTimeout(load, EVERY);
		});
	}

	/* rows: open / close on click; Stop */
	rowsEl.addEventListener('click', function (e) {
		var b = e.target.closest('.pr-stop');
		if (b) { askStop(b.getAttribute('data-k')); return; }
		if (e.target.closest('a')) return;
		var tr = e.target.closest('tr[data-k]');
		if (!tr) return;
		var k = tr.getAttribute('data-k');
		open[k] = !open[k];
		tr.classList.toggle('pr-open', open[k]);
		tr.setAttribute('aria-expanded', open[k] ? 'true' : 'false');
	});
	rowsEl.addEventListener('keydown', function (e) {
		if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('tr[data-k]')) { e.preventDefault(); e.target.click(); }
	});
	/* rows don't move under the pointer */
	table.addEventListener('mouseenter', function () { hover = true; status(); });
	table.addEventListener('mouseleave', function () { hover = false; status(); });

	table.querySelectorAll('.pr-sort').forEach(function (b) {
		b.addEventListener('click', function () {
			var k = b.getAttribute('data-s');
			sort = { key: k, dir: sort.key === k ? (sort.dir === 'asc' ? 'desc' : 'asc') : (TEXT[k] || k === 'pid' ? 'asc' : 'desc') };
			render();
		});
	});
	qEl.addEventListener('input', render);
	whoEl.addEventListener('change', render);
	document.getElementById('pr-more-link').addEventListener('click', function (e) { e.preventDefault(); showAll = !showAll; render(); });
	pauseBtn.addEventListener('click', function () {
		paused = !paused;
		pauseBtn.setAttribute('aria-pressed', paused ? 'true' : 'false');
		pauseBtn.querySelector('.pr-pause-label').textContent = paused ? 'Resume' : 'Pause';
		pauseBtn.querySelector('.pr-i-pause').toggleAttribute('hidden', paused);
		pauseBtn.querySelector('.pr-i-play').toggleAttribute('hidden', !paused);
		status();
		if (!paused) load();
	});
	killSel.addEventListener('change', function () { killBtn.disabled = !killSel.value; });
	killBtn.addEventListener('click', function () { if (killSel.value) askStopUser(killSel.value); });

	/* the confirmation dialog */
	function ask(title, body, button, run) {
		document.getElementById('pr-modal-title').textContent = title;
		document.getElementById('pr-modal-body').innerHTML = body;
		var go = document.getElementById('pr-modal-go');
		go.textContent = button;
		go.disabled = false;
		pending = run;
		modal.show();
	}
	document.getElementById('pr-modal-go').addEventListener('click', function () {
		if (!pending) return;
		var go = this, run = pending;
		go.disabled = true;
		go.textContent = 'Stopping…';
		run().then(function (r) {
			message(r.ok ? 'success' : 'danger', r.ok ? r.message : r.error);
		}).catch(function (e) {
			message('danger', e.message);
		}).then(function () {
			pending = null;
			modal.hide();
			hover = false;
			load();
		});
	});

	function askStop(key) {
		var p = data && data.procs.filter(function (x) { return x.pid + ':' + x.start === key; })[0];
		if (!p) return;
		var warn = p.acct ? ''
			: '<div class="alert alert-warning mt-3 mb-0">This process belongs to <b>' + esc(p.user) + '</b>, not to a hosting account. '
			  + 'Stopping part of a service can take it down for every site; Services Status starts services again.</div>';
		ask('Stop process ' + p.pid + '?',
			'<div class="text-muted small mb-1">' + esc(p.user) + ', running for ' + dur(p.age) + ', ' + pct(p.cpu) + ' CPU</div>'
			+ '<code class="d-block text-wrap" style="word-break:break-all">' + esc(p.cmd) + '</code>'
			+ '<p class="mt-3 mb-0">It gets TERM to end by itself, and KILL if it is still running 5 seconds later.</p>' + warn,
			'Stop process',
			function () { return post({ action: 'ajax-process-stop', pid: p.pid, start: p.start }); });
	}
	function askStopUser(u) {
		var n = data ? data.procs.filter(function (x) { return x.user === u; }).length : 0;
		ask('Stop all processes of ' + u + '?',
			'<p>' + (n ? n + ' process' + (n === 1 ? '' : 'es') + ' of <b>' + esc(u) + '</b> run now.' : 'Nothing of <b>' + esc(u) + '</b> seems to run now.')
			+ ' Their SSH and terminal sessions, cron jobs and running scripts end.</p>'
			+ '<p class="mb-0 text-muted">Its sites keep working: PHP starts new workers for them on the next visit, and its apps are started again by their service when they are set to restart.</p>',
			'Stop all its processes',
			function () { return post({ action: 'ajax-processes-stop-user', user: u }); });
	}

	document.addEventListener('visibilitychange', function () { if (!document.hidden) load(); });
	load();
});
</script>

<?php include('templates/footer.php'); ?>
