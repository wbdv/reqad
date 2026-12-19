/* Terminal page (templates/terminal.php): xterm.js (dist/libs/xtermjs) on a
   WebSocket to the terminal service (bin/reqad-terminal). Each connection
   takes a fresh single-use ticket from ajax-terminal-open. To the server: text
   frames "0<input>" and "1{cols,rows}"; from it: binary frames with the
   output. While keys are typed, ajax-terminal-ping every 4 minutes keeps the
   panel session (which the terminal ends with) from going idle. */
jQuery(function ($) {
	'use strict';
	var box = document.getElementById('term-box');
	if (!box || !window.Terminal || !window.FitAddon) return;

	var term = null, fit = null, ws = null, user = '', typed = false, size = 13;
	try { size = Math.max(10, Math.min(24, parseInt(localStorage.getItem('reqad-term-font'), 10) || 13)); } catch (e) { /* default */ }

	var ended = {
		1000: 'The shell has ended.',
		4001: 'Your panel session has ended. Log in again to open a terminal.',
		4002: 'Too many terminals are open for this user. Close one first.',
		4003: 'The terminal could not start. Reload the page and try again.',
		4004: 'This user has no shell access.'
	};

	function status(s, text) {
		$('#term-state').attr('data-s', s);
		$('#term-msg').text(text);
		$('#terminal-again').toggle(s === 'end');
	}
	function send(kind, data) {
		if (ws && ws.readyState === 1) ws.send(kind + data);
	}
	function sendSize() {
		if (term) send('1', JSON.stringify({ cols: term.cols, rows: term.rows }));
	}
	function refit() {
		if (!fit) return;
		try { fit.fit(); } catch (e) { /* not shown yet */ }
	}
	function hangUp() {
		if (ws) { var w = ws; ws = null; w.onclose = null; try { w.close(1000); } catch (e) { /* gone */ } }
	}

	function makeTerm() {
		if (term) return Promise.resolve();
		var fonts = document.fonts ? Promise.all([
			document.fonts.load('500 13px "JetBrains Mono"'), document.fonts.load('700 13px "JetBrains Mono"')
		]).catch(function () { /* fall back to the next font */ }) : Promise.resolve();
		return fonts.then(function () {
			term = new window.Terminal({
				cursorBlink: true, fontSize: size, scrollback: 5000,
				fontFamily: "'JetBrains Mono', ui-monospace, Menlo, Consolas, 'DejaVu Sans Mono', monospace",
				fontWeight: '500', fontWeightBold: '700',
				theme: { background: '#0f151c', foreground: '#cccccc', cursor: '#7dd3fc', selectionBackground: '#33506e' }
			});
			fit = new window.FitAddon.FitAddon();
			term.loadAddon(fit);
			term.open(box);
			refit();
			/* Ctrl+Shift+C copies the selection, Ctrl+Shift+V is the browser's paste */
			term.attachCustomKeyEventHandler(function (e) {
				if (e.type === 'keydown' && e.ctrlKey && e.shiftKey && (e.code === 'KeyC' || e.code === 'KeyV')) {
					if (e.code === 'KeyC' && term.hasSelection() && navigator.clipboard)
						navigator.clipboard.writeText(term.getSelection()).catch(function () { /* the browser said no */ });
					return false;
				}
				return true;
			});
			term.onData(function (d) { typed = true; send('0', d); });
			term.onResize(sendSize);
		});
	}

	function connect() {
		status('wait', 'Connecting…');
		$.post('/?ajax=1', { action: 'ajax-terminal-open', user: user, cols: term.cols, rows: term.rows }, null, 'json')
			.done(function (j) {
				if (!j || !j.ok || !j.ticket) { status('end', (j && j.error) || 'The terminal could not start.'); return; }
				ws = new WebSocket('wss://' + location.host + '/terminal/ws?t=' + j.ticket);
				ws.binaryType = 'arraybuffer';
				ws.onopen = function () { status('on', 'Connected'); sendSize(); term.focus(); };
				ws.onmessage = function (e) { term.write(typeof e.data === 'string' ? e.data : new Uint8Array(e.data)); };
				ws.onclose = function (e) {
					ws = null;
					var why = ended[e.code] || 'The connection was lost.';
					if (e.code === 4004 && e.reason) why = e.reason;
					status('end', why);
					if (e.code === 4001) setTimeout(function () { location.href = '/login/'; }, 4000);
				};
			})
			.fail(function () { status('end', 'Could not reach the panel. Try again.'); });
	}

	$('#terminal-open').on('click', function () {
		user = $('#terminal-user').val();
		$('#terminal-error').text('');
		$('#terminal-current').text(user);
		$('#terminal-picker').hide();
		$('#terminal-console').show();
		makeTerm().then(function () {
			term.reset();
			refit();
			connect();
		}).catch(function () { status('end', 'The terminal could not be loaded.'); });
	});

	$('#terminal-again').on('click', function () {
		if (term) { term.reset(); connect(); }
	});

	$('#terminal-close').on('click', function () {
		hangUp();                       // the service hangs the shell up (SIGHUP)
		$('#terminal-console').hide();
		$('#terminal-picker').show();
	});

	$(document).on('click', '[data-font]', function () {
		if (!term) return;
		size = Math.max(10, Math.min(24, size + Number($(this).attr('data-font'))));
		term.options.fontSize = size;
		try { localStorage.setItem('reqad-term-font', String(size)); } catch (e) { /* not kept then */ }
		refit();
	});

	var tm = null;
	$(window).on('resize', function () { clearTimeout(tm); tm = setTimeout(refit, 120); });
	setInterval(function () {
		if (typed && ws) { typed = false; $.post('/?ajax=1', { action: 'ajax-terminal-ping' }); }
	}, 240000);
});
