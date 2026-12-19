<?php
	// A shell in the browser as root or as a hosting account: xterm.js
	// (dist/libs/xtermjs) on a WebSocket to the terminal service
	// (bin/reqad-terminal, reqad-panel-term.socket). Each connection takes a
	// single-use ticket from ajax-terminal-open. root is only offered when
	// root_access=1 (the root helper enforces it too).
	$root_access = isset($ini['root_access']) ? (int)$ini['root_access'] : 1;

	$term_users = $root_access ? array('root' => 'the whole server') : array();
	$q = $db->query('SELECT user, domain FROM accounts ORDER BY user');
	while ($row = $q->fetchArray())
		$term_users[$row["user"]] = $row["domain"];

	$term = terminal_status();

	include('templates/header.php');
?>
        <!-- Page title -->
        <div class="page-header d-print-none">
            <div class="row align-items-center">
              <div class="col" style="padding-left:22px;">
                <!-- Page pre-title -->
                <div class="page-pretitle">
                  Terminal
                </div>
                <h2 class="page-title">
                  Bash Shell
                </h2>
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
		<div class="card-body" style="padding-bottom:2px;">

		<? if(!$term['ok']) { ?>
		  <div class="alert alert-warning" role="alert" style="background:#FFE;">
			<div class="d-flex">
				<div style="width:55px;">
					<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-danger icon-md" width="48" height="48" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M12 9v2m0 4v.01"></path><path d="M5 19h14a2 2 0 0 0 1.84 -2.75l-7.1 -12.25a2 2 0 0 0 -3.5 0l-7.1 12.25a2 2 0 0 0 1.75 2.75"></path></svg>
				</div>
				<div class="flex-fill">
					<h3 class="text-danger" style="margin-top:6px;margin-bottom:4px;"><?=htmlspecialchars($term['title'], ENT_QUOTES, 'UTF-8');?></h3>
					<div><?=htmlspecialchars($term['message'], ENT_QUOTES, 'UTF-8');?></div>
					<? if($term['hint'] != '') { ?>
					<div style="margin-top:10px;">
						Run this on the server as root:
						<pre style="color:black;margin-top:4px;margin-bottom:0;"><?=htmlspecialchars($term['hint'], ENT_QUOTES, 'UTF-8');?></pre>
					</div>
					<? } ?>
					<? if($term['detail'] != '') { ?>
					<div style="margin-top:10px;">
						<a href="#" onclick="jQuery('#term-detail').toggle();return false;">Show service status</a>
						<pre id="term-detail" style="color:black;display:none;margin-top:4px;margin-bottom:0;"><?=htmlspecialchars($term['detail'], ENT_QUOTES, 'UTF-8');?></pre>
					</div>
					<? } ?>
				</div>
			</div>
		  </div>
		<? } else if(empty($term_users)) { ?>
		  <div class="alert alert-warning" role="alert" style="background:#FFE;">
			There are no accounts to open a terminal for<?=($root_access ? '' : ', and root access is disabled in server-software.ini');?>.
		  </div>
		<? } else { ?>

		<div class="mb-3 row" id="terminal-picker">
			<div class="col-auto p-2">
				<p>Select user:</p>
			</div>
			<div class="col-auto">
				<select class="form-select" id="terminal-user" style="min-width:260px;">
					<? foreach($term_users as $tu => $tdomain) { ?>
					<option value="<?=clean($tu);?>"><?=clean($tu);?><? if($tdomain != '') { ?> - <?=clean($tdomain);?><? } ?></option>
					<? } ?>
				</select>
			</div>
			<div class="col-auto">
				<button type="button" class="btn btn-primary" id="terminal-open">Open Terminal</button>
			</div>
			<div class="col-auto d-flex align-items-center">
				<span class="text-danger" id="terminal-error"></span>
			</div>
		</div>

		<div class="mb-3 row" id="terminal-console" style="display:none;">
			<div class="col-12">
				<div class="term-bar">
					<span class="term-state" id="term-state" data-s="wait"><span class="term-dot"></span><span id="term-msg">Connecting…</span></span>
					<span class="term-who">Shell as <strong id="terminal-current"></strong></span>
					<span class="term-tools">
						<button type="button" class="btn btn-sm btn-ghost-light" data-font="-1" title="Smaller text">A-</button>
						<button type="button" class="btn btn-sm btn-ghost-light" data-font="1" title="Larger text">A+</button>
						<button type="button" class="btn btn-sm btn-light" id="terminal-again" style="display:none;">Reconnect</button>
						<button type="button" class="btn btn-sm btn-primary" id="terminal-close">Close &amp; switch user</button>
					</span>
				</div>
				<div id="term-box"></div>
				<div class="text-muted small mt-2">
					Copy: select text, then Ctrl+Shift+C (Cmd+C on a Mac). Paste: Ctrl+Shift+V (Cmd+V).
					Closing the page ends the shell; programs started with nohup, screen or tmux keep running.
				</div>
			</div>
		</div>

		<? } ?>
		</div>
	<?php
    include('templates/footer.php');
?>
<link rel="stylesheet" href="/dist/libs/xtermjs/css/xterm.css">
<style>
@font-face { font-family: 'JetBrains Mono'; font-style: normal; font-weight: 500; font-display: block; src: url(/dist/fonts/JetBrainsMono-Medium.woff2) format('woff2'); }
@font-face { font-family: 'JetBrains Mono'; font-style: normal; font-weight: 700; font-display: block; src: url(/dist/fonts/JetBrainsMono-Bold.woff2) format('woff2'); }
@font-face { font-family: 'JetBrains Mono'; font-style: italic; font-weight: 500; font-display: block; src: url(/dist/fonts/JetBrainsMono-MediumItalic.woff2) format('woff2'); }
@font-face { font-family: 'JetBrains Mono'; font-style: italic; font-weight: 700; font-display: block; src: url(/dist/fonts/JetBrainsMono-BoldItalic.woff2) format('woff2'); }
.term-bar { display:flex; align-items:center; gap:12px; flex-wrap:wrap; background:#1b2430; color:#cfd8e3; padding:6px 10px; border-radius:6px 6px 0 0; }
.term-state { display:inline-flex; align-items:center; gap:6px; min-width:140px; }
.term-dot { width:9px; height:9px; border-radius:50%; background:#f59f00; }
.term-state[data-s="on"] .term-dot { background:#2fb344; }
.term-state[data-s="end"] .term-dot { background:#d63939; }
.term-who strong { color:#fff; }
.term-tools { margin-left:auto; display:flex; gap:6px; }
.term-tools .btn-ghost-light { color:#cfd8e3; }
#term-box { background:#0f151c; padding:6px 0 6px 8px; height:calc(100vh - 290px); min-height:420px; border-radius:0 0 6px 6px; overflow:hidden; }
</style>
<script src="/dist/libs/xtermjs/lib/xterm.js"></script>
<script src="/dist/libs/xtermjs/lib/addon-fit.js"></script>
<script src="/dist/js/terminal.js?v=<?=@filemtime(_PATH.'/public_html/dist/js/terminal.js');?>"></script>
</body>
</html>
