/* Backup > Local backup on 2087 (templates/backup-local.php): the archives in
   the local backup folder, what each holds (read after the page shows), the
   backups and restores running and archives being moved to another folder
   (followed every 4 s while one runs), Back up an account, Restore (a deleted
   account made again, or files / a database / a mailbox of one that is here),
   Delete and Change folder. Every request is POST
   action=ajax-backup-local op=... (modules/backup_local_admin.php); answers are
   {ok, message, warnings, error, data}. Text from the server only ever goes on
   the page through .text(). */
jQuery(function ($) {
  'use strict';
  $('#bl-modals .modal').appendTo(document.body);

  function call(op, data) {
    return $.ajax({ url: '/', method: 'POST', dataType: 'json', traditional: false, headers: { 'X-CSRF-Token': window.CSRF },
                    data: $.extend({ action: 'ajax-backup-local', op: op }, data || {}) })
      .then(function (j) { return j && typeof j === 'object' ? j : { ok: false, error: 'The panel gave no answer. Try again.' }; },
            function (x) { return $.Deferred().resolve({ ok: false, error: x.status === 401 ? 'Your session ended: sign in again.' : 'Could not reach the panel (' + (x.status || 'no answer') + '). Try again.' }).promise(); });
  }
  function toast(msg, kind) {
    if (!msg) return;
    var a = $('<div class="alert alert-dismissible" role="status"></div>').addClass(kind === 'error' ? 'alert-danger' : (kind === 'warn' ? 'alert-warning' : 'alert-success'));
    a.append($('<div>').text(msg)).append('<a class="btn-close" aria-label="Close"></a>');
    a.find('.btn-close').on('click', function () { a.remove(); });
    $('#bl-toasts').append(a);
    setTimeout(function () { a.fadeOut(300, function () { a.remove(); }); }, kind === 'error' || kind === 'warn' ? 15000 : 6000);
  }
  function said(j) {
    if (!j.ok) { toast(j.error, 'error'); return; }
    toast([j.message].concat(j.warnings || []).filter(Boolean).join(' '), (j.warnings || []).length ? 'warn' : 'ok');
  }
  function reloadSaying(msg, kind) {
    try { sessionStorage.setItem('bl-toast', JSON.stringify({ m: msg, k: kind })); } catch (e) { /* no notice then */ }
    location.reload();
  }
  try { var kept = sessionStorage.getItem('bl-toast'); if (kept) { sessionStorage.removeItem('bl-toast'); kept = JSON.parse(kept); toast(kept.m, kept.k); } } catch (e) { /* none */ }
  function modal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
  function busy(btn, on) {
    btn = $(btn);
    if (on) btn.prop('disabled', true).prepend('<span class="spinner-border spinner-border-sm me-2"></span>');
    else btn.prop('disabled', false).find('.spinner-border').remove();
  }
  function ago(ts) {
    var s = Math.max(0, Math.round(Date.now() / 1000 - ts));
    if (s < 60) return 'just now';
    if (s < 3600) return Math.floor(s / 60) + ' min ago';
    if (s < 36 * 3600) return Math.floor(s / 3600) + ' h ago';
    return Math.round(s / 86400) + ' days ago';
  }
  function took(a, b) {
    var s = Math.max(0, b - a);
    return s < 60 ? s + ' s' : (s < 3600 ? Math.round(s / 60) + ' min' : (s / 3600).toFixed(1) + ' h');
  }
  var PART = { website: 'Website', email: 'Email', databases: 'Databases' };
  var PART_CLS = { website: 'bg-blue-lt', email: 'bg-green-lt', databases: 'bg-purple-lt' };

  /* ---------- what each archive holds, one after another ---------- */
  var details = {};
  function partsCell(tr, d) {
    var c = tr.find('.bl-parts').empty();
    if (!d) { c.append($('<span class="text-muted">').text('could not be read')); return; }
    $.each(d.parts || [], function (i, p) { c.append($('<span class="badge border">').addClass(PART_CLS[p] || 'bg-secondary-lt').text(PART[p] || p)); });
    if (d.domain && !tr.find('.bl-domain').text()) tr.find('.bl-domain').text(d.domain);
  }
  function detail(file) {
    /* kept whole ({ok, data}): callers read j.ok / j.data either way */
    if (details[file]) return $.Deferred().resolve(details[file]).promise();
    return call('detail', { file: file }).then(function (j) {
      if (j.ok) details[file] = j;
      return j;
    });
  }
  /* ---------- Details: what one backup holds ---------- */
  var infoRow = null;
  function infoShow(tr, d) {
    var b = $('#bl-info-body').empty(), bk = d.backup || {};
    var dl = $('<dl>');
    function line(k, v) { dl.append($('<dt>').text(k)).append($('<dd>').append(v)); }
    var acct = $('<span>').append($('<b>').text(d.account));
    if (d.domain) acct.append($('<span class="text-muted ms-1">').text(d.domain));
    if (!d.exists) acct.append($('<span class="badge border bg-orange-lt ms-2">').text('not on this server'));
    line('Account', acct);
    line('Made', $('<span>').text((bk.date || '') + ' ' + (bk.time || '')));
    line('Size', $('<span>').text(bk.bytes ? size(bk.bytes) : 'not known'));
    line('File', $('<code>').text(d.file));
    var parts = $('<span>');
    $.each(d.parts || [], function (i, p) { parts.append($('<span class="badge border">').addClass(PART_CLS[p] || 'bg-secondary-lt').text(PART[p] || p)); });
    if (!(d.parts || []).length) parts.text('nothing that can be restored');
    line('Holds', parts);
    line('Restore', $('<span>').text(d.exists
      ? 'Files, a database or mail from it can be put back into the account' + (d.whole ? ', or the account deleted and made again from it.' : '.')
      : (d.whole ? 'The account is not on this server: Restore makes it again from this backup.'
                 : 'The account is not on this server, and this backup has no website part, so it cannot make the account again.')));
    b.append(dl);

    function list(title, rows, empty) {
      b.append($('<h4>').text(title));
      if (!rows.length) { b.append($('<div class="text-muted">').text(empty)); return; }
      var t = $('<table class="table table-sm table-vcenter mb-0">'), tb = $('<tbody>');
      $.each(rows, function (i, r) {
        var tr2 = $('<tr>');
        $.each(r, function (j, c) { tr2.append($('<td>').addClass(j ? 'text-end text-muted text-nowrap' : '').text(c)); });
        tb.append(tr2);
      });
      b.append($('<div class="bl-list border rounded">').append(t.append(tb)));
    }
    var has = function (p) { return (d.parts || []).indexOf(p) >= 0; };
    if (has('databases'))
      list('Databases (' + (d.databases || []).length + ')', $.map(d.databases || [], function (x) { return [[x.name, x.kb > 0 ? size(x.kb * 1024) : '']]; }), 'The backup holds no database.');
    if (has('email'))
      list('Mailboxes (' + (d.mailboxes || []).length + ')', $.map(d.mailboxes || [], function (x) { return [[x]]; }), 'The backup holds no mailbox.');
    if ((d.excluded || []).length)
      list('Left out (' + d.excluded.length + ')', $.map(d.excluded, function (x) { return [[x.path || '', x.kind || '']]; }), '');
  }
  $('#bl-table').on('click', '.bl-info', function (e) {
    e.preventDefault();
    var tr = $(this).closest('tr'), file = tr.data('file');
    infoRow = tr;
    $('#bl-info-title').text(tr.data('account'));
    $('#bl-info-dl').attr('href', tr.find('a[href*="download="]').attr('href') || '#').toggle(!!tr.find('a[href*="download="]').length);
    $('#bl-info-restore').text(tr.data('exists') ? 'Restore' : 'Make the account again');
    $('#bl-info-body').empty().append($('<div class="text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Reading what the backup holds &hellip;</div>'));
    modal('bl-info').show();
    detail(file).then(function (j) {
      if (infoRow !== tr) return;
      if (!j.ok) { $('#bl-info-body').empty().append($('<div class="alert alert-danger">').text(j.error || 'This backup could not be read.')); return; }
      partsCell(tr, j.data);
      infoShow(tr, j.data);
    });
  });
  $('#bl-info-restore').on('click', function () {
    var tr = infoRow;
    if (!tr) return;
    $('#bl-info').one('hidden.bs.modal', function () { tr.find('.bl-restore').trigger('click'); });
    modal('bl-info').hide();
  });

  (function readParts() {
    var rows = $('#bl-table tbody tr').toArray(), i = 0;
    (function next() {
      if (i >= rows.length) return;
      var tr = $(rows[i++]);
      detail(tr.data('file')).then(function (j) { partsCell(tr, j.ok ? j.data : null); next(); });
    })();
  })();

  /* ---------- find ---------- */
  $('#bl-q').on('input', function () {
    var q = $(this).val().toLowerCase().trim(), shown = 0;
    $('#bl-table tbody tr').each(function () {
      var hide = q !== '' && ($(this).attr('data-k') || '').indexOf(q) < 0;
      this.hidden = hide;
      if (!hide) shown++;
    });
    $('#bl-none-found').toggle(shown === 0);
  });

  /* ---------- the jobs ---------- */
  var seenRunning = {}, pollTimer = null;
  function jobRow(icon, title, sub, msg, msgCls) {
    var r = $('<div class="bl-job">');
    r.append($('<div style="width:22px;padding-top:2px;">').append(icon));
    var w = $('<div class="bl-what">').append($('<div>').append(title));
    if (sub) w.append($('<div class="text-muted" style="font-size:85%;">').text(sub));
    if (msg) w.append($('<div class="bl-msg">').addClass(msgCls || 'text-muted').text(msg));
    return r.append(w);
  }
  function stateIcon(st) {
    if (st === 'running' || st === 'queued') return $('<span class="spinner-border spinner-border-sm text-blue" role="status">');
    if (st === 'ok') return $('<span class="badge bg-success p-1" title="done">&#10003;</span>');
    if (st === 'warn') return $('<span class="badge bg-warning p-1" title="done, with something to look at">!</span>');
    return $('<span class="badge bg-danger p-1" title="failed">&#10005;</span>');
  }
  function size(b) {
    return b >= 1073741824 ? (b / 1073741824).toFixed(1) + ' GB' : (b >= 1048576 ? Math.round(b / 1048576) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');
  }
  function render(st) {
    var box = $('#bl-jobs').empty(), any = false, running = false;
    var m = st.move;
    if (m && (m.state === 'running' || (m.finished || 0) > Date.now() / 1000 - 86400)) {
      any = true;
      var mrun = m.state === 'running';
      if (mrun) running = true;
      var mt = $('<span>').append('Moving the archives to ').append($('<b>').text(m.to || ''))
        .append(document.createTextNode(' from ' + (m.from || '')));
      var msub = mrun ? 'started ' + ago(m.started) + ' - ' + (m.done || 0) + ' of ' + (m.total || 0) + ' (' + size(m.done_bytes || 0) + ' of ' + size(m.bytes || 0) + ')'
                         + (m.current ? ', now ' + m.current : '')
                      : (m.state === 'ok' ? 'done ' : 'failed ') + ago(m.finished) + ', took ' + took(m.started, m.finished);
      if (m.by) msub += ' - ' + String(m.by).replace(/^admin:/, '');
      box.append(jobRow(stateIcon(m.state), mt, msub, mrun ? '' : m.message, m.state === 'failed' ? 'text-danger' : 'text-muted'));
      if (mrun) seenRunning.move = true;
      else if (seenRunning.move) {
        delete seenRunning.move;
        reloadSaying(m.message || 'Moved.', m.state === 'ok' ? 'ok' : 'error');
        return;
      }
    }
    $.each(st.jobs || [], function (i, j) {
      any = true;
      var run = j.state === 'running';
      if (run) running = true;
      var t = $('<span>');
      if (j.kind === 'restore') t.append('Restoring account ').append($('<b>').text(j.account)).append(document.createTextNode(' from ' + (j.file || '')));
      else t.append('Backup of ').append($('<b>').text(j.account)).append(document.createTextNode(' (' + (j.parts || []).map(function (p) { return (PART[p] || p).toLowerCase(); }).join(', ') + (j.full ? ', full copy' : '') + ')'));
      var sub = run ? 'started ' + ago(j.started) : (j.state === 'ok' ? 'done ' : 'failed ') + ago(j.finished) + ', took ' + took(j.started, j.finished);
      if (j.by) sub += ' - ' + String(j.by).replace(/^admin:/, '');
      box.append(jobRow(stateIcon(j.state), t, sub, run ? '' : j.message, j.state === 'failed' ? 'text-danger' : 'text-muted'));
      var key = j.kind + ':' + j.account;
      if (run) seenRunning[key] = true;
      else if (seenRunning[key]) {
        delete seenRunning[key];
        /* a new archive, or an account made again: the list changed */
        if (j.state === 'ok') { reloadSaying(j.message || 'Done.', 'ok'); return false; }
        toast(j.message || 'It failed.', 'error');
      }
    });
    var KIND = { files: 'files', database: 'database', email: 'mailbox' };
    $.each(st.restores || [], function (i, r) {
      any = true;
      var run = r.status === 'running' || r.status === 'queued';
      if (run) running = true;
      var what = r.kind === 'files' ? '~/' + (r.target || '') : r.target;
      if (r.kind === 'database' && r.mode === 'new' && r.name) what += ' into ' + r.account + '_' + r.name;
      var t = $('<span>').append(document.createTextNode('Restoring ' + KIND[r.kind] + ' ')).append($('<b>').text(what))
        .append(document.createTextNode(' of ' + r.account + ' (' + r.mode + ', backup ' + r.backup + ')'));
      var sub = run ? (r.status === 'queued' ? 'waiting to start' : 'started ' + ago(r.started)) : (r.status === 'failed' ? 'failed ' : 'done ') + ago(r.finished);
      if (r.by) sub += ' - ' + String(r.by).replace(/^admin:/, '');
      var msg = run ? '' : [r.message, r.kept ? 'What it replaced is in ~/' + r.kept + '.' : ''].filter(Boolean).join(' ');
      box.append(jobRow(stateIcon(r.status), t, sub, msg, r.status === 'failed' ? 'text-danger' : 'text-muted'));
      var key = 'part:' + r.id;
      if (run) seenRunning[key] = true;
      else if (seenRunning[key]) { delete seenRunning[key]; toast(r.message || (r.status === 'failed' ? 'The restore failed.' : 'Restored.'), r.status === 'failed' ? 'error' : (r.status === 'warn' ? 'warn' : 'ok')); }
    });
    $('#bl-jobs-card').toggle(any);
    clearTimeout(pollTimer);
    if (running) pollTimer = setTimeout(poll, 4000);
  }
  function poll() {
    call('jobs').then(function (j) {
      if (j.ok) render(j.data);
      else pollTimer = setTimeout(poll, 15000);
    });
  }
  try { render(JSON.parse($('#bl-jobs').attr('data-state') || '{}')); } catch (e) { /* nothing yet */ }

  /* ---------- Back up an account ---------- */
  $(document).on('click', '#bl-new-btn, .bl-new', function (e) {
    e.preventDefault();
    $('#bl-account').removeClass('is-invalid');
    $('#bl-parts-err').hide();
    modal('bl-new').show();
  });
  $('#bl-new-form').on('submit', function (e) {
    e.preventDefault();
    var acct = $('#bl-account').val(), parts = $('.bl-part:checked').map(function () { return this.value; }).get();
    $('#bl-account').toggleClass('is-invalid', !acct);
    $('#bl-parts-err').toggle(!parts.length);
    if (!acct || !parts.length) return;
    var b = $('#bl-new-go');
    busy(b, true);
    call('create', { account: acct, parts: parts, full: $('#bl-full').prop('checked') ? 1 : 0 }).then(function (j) {
      busy(b, false);
      said(j);
      if (j.ok) { modal('bl-new').hide(); poll(); }
    });
  });

  /* ---------- Change folder ---------- */
  $(document).on('click', '#bl-folder-btn', function (e) {
    e.preventDefault();
    $('#bl-folder-dir').removeClass('is-invalid');
    modal('bl-folder').show();
  });
  $('#bl-folder-form').on('submit', function (e) {
    e.preventDefault();
    var inp = $('#bl-folder-dir'), dir = $.trim(inp.val()).replace(/\/+$/, '') || '/';
    function bad(msg) { $('#bl-folder-err').text(msg); inp.addClass('is-invalid'); }
    inp.removeClass('is-invalid');
    if (!/^(\/[A-Za-z0-9_][A-Za-z0-9._-]*)+$/.test(dir)) { bad('A full path, like /backup: letters, digits, dots, dashes and underscores between the slashes.'); return; }
    if (dir === inp.attr('data-now')) { modal('bl-folder').hide(); return; }
    var b = $('#bl-folder-go');
    busy(b, true);
    call('folder', { dir: dir, move: $('#bl-folder-move').prop('checked') ? 1 : 0 }).then(function (j) {
      busy(b, false);
      if (!j.ok) { bad(j.error); return; }
      reloadSaying([j.message].concat(j.warnings || []).filter(Boolean).join(' '), (j.warnings || []).length ? 'warn' : 'ok');
    });
  });

  /* ---------- Delete ---------- */
  var delFile = '';
  $('#bl-table').on('click', '.bl-delete', function (e) {
    e.preventDefault();
    delFile = $(this).closest('tr').data('file');
    $('#bl-delete-file').text(delFile);
    modal('bl-delete').show();
  });
  $('#bl-delete-go').on('click', function () {
    var b = this;
    busy(b, true);
    call('delete', { file: delFile }).then(function (j) {
      busy(b, false);
      if (j.ok) reloadSaying(j.message, 'ok'); else said(j);
    });
  });

  /* ---------- Restore ---------- */
  var rs = null;      // the archive being restored from: detail data
  var pending = null; // the request shown in the confirmation step, sent on its Yes
  /* "Only some tables": a preview lists the backup's tables of the chosen
     database (sizes, foreign keys); the restore then uses its copy (from) */
  var tp = null;      // { db, id, status: reading|ok|failed, d: details, msg }
  function tpDrop() {
    if (tp && tp.id && !tp.used) call('restore-drop', { id: tp.id });
    tp = null;
  }
  function tpLoad() {
    var db = $('#bl-db-target').val();
    if (!rs || !db || $('#bl-db-mode').val() !== 'some') return;
    if (tp && tp.db === db) { tpShow(); return; }
    tpDrop();
    var me = tp = { db: db, status: 'reading' };
    tpShow();
    call('restore', { file: rs.file, kind: 'database', target: db, mode: 'some', preview: 1 }).then(function (j) {
      if (tp !== me) { if (j.ok) call('restore-drop', { id: j.data.restore.id }); return; }
      if (!j.ok) { me.status = 'failed'; me.msg = j.error; tpShow(); return; }
      me.id = j.data.restore.id;
      (function tick() {
        call('restore-job', { id: me.id }).then(function (k) {
          if (tp !== me) return;
          var r = k.ok ? k.data.restore : null;
          if (r && (r.status === 'queued' || r.status === 'running')) { setTimeout(tick, 1000); return; }
          if (!r || r.status !== 'ok' || !r.details || !r.details.pick) { me.status = 'failed'; me.msg = r ? r.message : k.error; tpShow(); return; }
          me.status = 'ok';
          me.d = r.details;
          tpShow();
        });
      })();
    });
  }
  function tpChosen() { return $('#bl-tbl-list input:checked').map(function () { return this.value; }).get(); }
  /* the foreign keys a choice cuts: [chosen table, the other one, the other is in the backup] */
  function tpCut(chosen) {
    if (!tp || !tp.d) return [];
    var inBk = {}, on = {}, out = [], seen = {};
    $.each(tp.d.tables || [], function (i, t) { inBk[t[0]] = true; });
    $.each(chosen, function (i, t) { on[t] = true; });
    $.each(tp.d.links || [], function (i, l) {
      var a = l[0], b = l[1];
      $.each([[a, b], [b, a]], function (k, p) {
        if (on[p[0]] && !on[p[1]] && !seen[p[0] + '\0' + p[1]]) { seen[p[0] + '\0' + p[1]] = 1; out.push([p[0], p[1], !!inBk[p[1]]]); }
      });
    });
    return out;
  }
  function tpWarn() {
    var box = $('#bl-tbl-warn').empty(), chosen = tpChosen(), cut = tpCut(chosen);
    $('#bl-tbl-count').text(chosen.length + ' of ' + ((tp && tp.d && tp.d.tables) || []).length + ' chosen');
    if (!cut.length) { box.hide(); return; }
    var ul = $('<ul class="mb-2 ps-3">'), add = [];
    $.each(cut, function (i, c) {
      ul.append($('<li>').append($('<code>').text(c[0])).append(document.createTextNode(' is linked to '))
        .append($('<code>').text(c[1])).append(document.createTextNode(' by a foreign key' + (c[2] ? '' : ', and ' + c[1] + ' is not in the backup (made since)') + '.')));
      if (c[2] && add.indexOf(c[1]) < 0) add.push(c[1]);
    });
    box.append($('<div class="mb-1">').text('Restored alone, rows of one table can be left pointing at rows of the other that are not there.')).append(ul);
    if (add.length)
      box.append($('<button type="button" class="btn btn-white btn-sm" id="bl-tbl-add">').text('Add the linked tables (' + add.length + ')').data('add', add));
    box.show();
  }
  function tpShow() {
    var row = $('#bl-db-tables-row');
    if (!row.length) return;
    var body = row.find('.bl-tbl-body').empty();
    if (!tp || tp.status === 'reading') {
      body.append($('<div class="text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Reading the tables in the backup &hellip;</div>'));
      return;
    }
    if (tp.status === 'failed') {
      body.append($('<div class="alert alert-danger mb-0">').text(tp.msg || 'The tables of this backup could not be read.'));
      return;
    }
    var now = {};
    $.each(tp.d.now || [], function (i, t) { now[t] = true; });
    var bar = $('<div class="d-flex align-items-center gap-2 mb-2">')
      .append($('<input type="search" class="form-control" id="bl-tbl-q" placeholder="Find a table" autocomplete="off" spellcheck="false">'))
      .append($('<a href="#" class="text-nowrap" id="bl-tbl-all">All</a>'))
      .append($('<a href="#" class="text-nowrap" id="bl-tbl-none">None</a>'));
    var list = $('<div id="bl-tbl-list" class="border rounded">');
    $.each(tp.d.tables || [], function (i, t) {
      var l = $('<label class="form-check bl-tbl">').attr('data-k', t[0].toLowerCase())
        .append($('<input class="form-check-input" type="checkbox">').val(t[0]))
        .append($('<span class="form-check-label">').append($('<code>').text(t[0])));
      if (t[3] === 'view') l.find('.form-check-label').append($('<span class="badge border bg-azure-lt ms-2">').text('view'));
      if (!now[t[0]]) l.find('.form-check-label').append($('<span class="badge border bg-green-lt ms-2">').text('not there now: comes back'));
      if (t[2]) l.append($('<span class="text-muted ms-auto ps-2 text-nowrap">').text(size(t[2])));
      list.append(l);
    });
    body.append(bar).append(list)
      .append($('<div class="text-muted mt-1" style="font-size:90%;" id="bl-tbl-count">'))
      .append($('<div class="alert bg-yellow-lt alert-warning mt-2 mb-0" id="bl-tbl-warn" style="display:none;">'));
    tpWarn();
  }
  $(document).on('change', '#bl-tbl-list input', tpWarn);
  $(document).on('input', '#bl-tbl-q', function () {
    var q = $(this).val().toLowerCase().trim();
    $('#bl-tbl-list .bl-tbl').each(function () { this.hidden = q !== '' && $(this).attr('data-k').indexOf(q) < 0; });
  });
  $(document).on('click', '#bl-tbl-all, #bl-tbl-none', function (e) {
    e.preventDefault();
    var on = this.id === 'bl-tbl-all';
    $('#bl-tbl-list .bl-tbl:not([hidden]) input').prop('checked', on);
    tpWarn();
  });
  $(document).on('click', '#bl-tbl-add', function () {
    var add = $(this).data('add') || [];
    $('#bl-tbl-list input').each(function () { if (add.indexOf(this.value) >= 0) this.checked = true; });
    tpWarn();
  });
  $('#bl-restore').on('hidden.bs.modal', function () { tpDrop(); });
  /* back to choosing (a new archive, or Back) */
  function restoreStep(confirming) {
    $('#bl-restore-body').toggle(!confirming);
    $('#bl-restore-confirm').toggle(confirming);
    $('#bl-restore-back').toggle(confirming);
    if (!confirming) {
      pending = null;
      $('#bl-restore-go').removeClass('btn-danger').addClass('btn-primary').text(rs && !rs.exists ? 'Make the account again' : 'Restore');
    }
  }
  /* What the chosen restore will do, in words, and how sure to ask: danger
     when something there now is taken away or replaced. */
  function restoreSummary(d) {
    var acct = rs.account, when = rs.backup ? rs.backup.date + ' ' + (rs.backup.time || '') : '';
    var MODE = {
      files: { missing: 'only what is missing now is put back; nothing there now is changed',
               overwrite: 'files in the backup replace the ones there now; files only there now stay',
               replace: 'the folder is made exactly as in the backup: files added since are taken away' },
      database: { some: 'each chosen table is replaced with the backup\'s copy of it; the other tables stay as they are',
                  replace: 'the database is emptied, then loaded from the backup',
                  'new': 'loaded into a new database ' + acct + '_' + (d.name || '') + '; the one there now stays as it is' },
      email: { missing: 'messages not in the mailbox now are put back; nothing is taken out',
               replace: 'the mailbox is made exactly as in the backup: messages got since are taken out' }
    };
    var rows = [], danger = false, note = '';
    rows.push(['Backup', rs.file + (when ? ' (' + $.trim(when) + ')' : '')]);
    rows.push(['Account', acct]);
    if (d.kind === 'account') {
      rows.push(['What', 'the whole account: the user, files, databases, mail, sites, certificates, cron jobs and DNS zone']);
      note = acct + ' is made again with its old user id and password, as it was in the backup.';
    } else if (d.kind === 'replace') {
      rows.push(['What', 'the whole account: ' + acct + ' is deleted, then made again from the backup']);
      rows.push(['Lost', 'everything made or changed since the backup: files, databases, mail, settings']);
      danger = true;
      note = 'Nothing is kept in ~/backup-restores/: the home folder goes with the account. If you may need what is there now, back the account up first.';
    } else {
      var what = d.kind === 'files' ? '~/' + (d.target || '') + (d.target ? '' : ' (the whole home folder, without mail)')
               : (d.kind === 'database' ? 'database ' + d.target : 'mailbox ' + d.target);
      rows.push(['What', what]);
      if (d.tables) rows.push(['Tables', d.tables.length + ': ' + d.tables.slice(0, 12).join(', ') + (d.tables.length > 12 ? ', ...' : '')]);
      rows.push(['How', MODE[d.kind][d.mode] || d.mode]);
      danger = d.mode === 'replace' || d.mode === 'overwrite' || (d.kind === 'database' && d.mode === 'some');
      note = 'What it replaces is kept in ' + acct + '\'s ~/backup-restores/'
        + (d.kind === 'database' && d.mode === 'some' ? ' (a copy of the chosen tables as they are now)' : (d.kind === 'database' && d.mode !== 'new' ? ' (a copy of the database as it is now)' : '')) + '.';
    }
    var box = $('#bl-restore-confirm').empty();
    box.append($('<h4 class="mb-3">').text('Restore this?'));
    var dl = $('<dl class="bl-sum mb-3">');
    $.each(rows, function (i, r) { dl.append($('<dt>').text(r[0])).append($('<dd>').text(r[1])); });
    box.append(dl);
    if (danger) box.append($('<div class="alert alert-warning mb-2">').text('This changes what is there now.'));
    if (d.cut && d.cut.length)
      box.append($('<div class="alert bg-yellow-lt alert-warning mb-2">').text('Linked by a foreign key to a table left as it is: '
        + d.cut.map(function (c) { return c[0] + ' - ' + c[1]; }).slice(0, 6).join(', ') + (d.cut.length > 6 ? ', ...' : '') + '. Rows can be left pointing at rows that are not there.'));
    box.append($('<div class="text-muted" style="font-size:90%;">').text(note + ' It runs in the background; this page shows when it is done.'));
    return danger;
  }
  $(document).on('click', '#bl-restore-back', function () { restoreStep(false); });
  function opt(kind, title, desc, sub) {
    var o = $('<div class="bl-opt">').attr('data-kind', kind);
    var l = $('<label class="form-check mb-0">')
      .append($('<input class="form-check-input" type="radio" name="bl-kind">').val(kind))
      .append($('<span class="form-check-label fw-bold">').text(title));
    if (desc) l.append($('<span class="form-check-description">').text(desc));
    o.append(l);
    if (sub) o.append($('<div class="bl-sub">').append(sub));
    return o;
  }
  function sel(id, items) {
    var s = $('<select class="form-select">').attr('id', id);
    $.each(items, function (i, it) { s.append($('<option>').val(it[0]).text(it[1])); });
    return s;
  }
  function field(label, el) { return $('<div class="mb-3">').append($('<label class="form-label">').text(label)).append(el); }

  function restoreForm(d) {
    var body = $('#bl-restore-body').empty();
    var head = $('<div class="mb-3">').append($('<b>').text(d.account)).append(document.createTextNode(d.domain ? ' (' + d.domain + ')' : ''))
      .append(document.createTextNode(', backup of ' + d.backup.date + ' ' + d.backup.time + '. Holds: ' + (d.parts || []).map(function (p) { return PART[p] || p; }).join(', ') + '.'));
    body.append(head);
    if (!d.exists) {
      if (!d.whole) {
        body.append($('<div class="alert alert-warning">').text(d.account + ' is not on this server, and this backup has no Website part, so it cannot make the account again (that part holds the user, its settings and certificates). Restore a backup of it that has the Website part.'));
        return false;
      }
      var o = opt('account', 'Make the account again', 'The user with its old uid and password, its files, databases, mail, sites, certificates, cron jobs and DNS zone, as they were in the backup. Its Let\'s Encrypt certificates are issued again once it runs.');
      body.append(o);
      if ((d.excluded || []).length)
        body.append($('<div class="text-muted" style="font-size:90%;">').text('Left out of this backup when it was made: ' + d.excluded.map(function (x) { return x.path; }).slice(0, 8).join(', ') + (d.excluded.length > 8 ? ', ...' : '') + '.'));
      o.find('input').prop('checked', true);
      o.addClass('active');
      return true;
    }
    var n = 0;
    if ((d.parts || []).indexOf('website') >= 0 || (d.parts || []).indexOf('email') >= 0) {
      var f = $('<div>')
        .append(field('Folder in the home folder (empty = all of it, without mail)', $('<input type="text" class="form-control" id="bl-files-target" placeholder="public_html/wp-content/uploads">')))
        .append(field('How', sel('bl-files-mode', [['missing', 'Put back only what is missing (nothing there now is changed)'], ['overwrite', 'Merge, the backup wins (files only there now stay)'], ['replace', 'Make it exactly as in the backup (not for the whole home folder)']])));
      body.append(opt('files', 'Files', 'Put back a file or folder of ' + d.account + '\'s home folder.', f));
      n++;
    }
    if ((d.databases || []).length) {
      var g = $('<div>')
        .append(field('Database', sel('bl-db-target', d.databases.map(function (x) { return [x.name, x.name]; }))))
        .append(field('How', sel('bl-db-mode', [['some', 'Only some tables (each replaces the same table now; the others stay)'], ['replace', 'Make it exactly as in the backup (emptied first)'], ['new', 'Into a new database (the one there now stays as it is)']])))
        .append(field('Tables to put back', $('<div class="bl-tbl-body">')).attr('id', 'bl-db-tables-row'))
        .append(field('Name of the new database', $('<div class="input-group">').append($('<span class="input-group-text">').text(d.account + '_')).append($('<input type="text" class="form-control" id="bl-db-name">'))).attr('id', 'bl-db-name-row').hide());
      body.append(opt('database', 'A database', null, g));
      n++;
    }
    if ((d.mailboxes || []).length) {
      var m = $('<div>')
        .append(field('Mailbox', sel('bl-mail-target', d.mailboxes.map(function (x) { return [x, x]; }))))
        .append(field('How', sel('bl-mail-mode', [['missing', 'Put back missing messages (nothing is taken out)'], ['replace', 'Make the mailbox exactly as in the backup']])));
      body.append(opt('email', 'A mailbox', 'A mailbox deleted since is made again with its old password.', m));
      n++;
    }
    if (d.whole) {
      var x = $('<div>')
        .append($('<div class="alert bg-red-lt alert-danger mb-3">').text('Everything ' + d.account + ' has now goes first: its files, databases, mailboxes, sites and DNS zone, and whatever was made since this backup. Its hosting package and owner are given back afterwards.'))
        .append(field('Type ' + d.account + ' to confirm', $('<input type="text" class="form-control" id="bl-replace-confirm" autocomplete="off" spellcheck="false">')));
      body.append(opt('replace', 'Full account restore', 'Start over from this backup: ' + d.account + ' is deleted, then made again exactly as it was in the backup. The backup is checked whole before anything is deleted.', x));
      n++;
    }
    if (!n) { body.append($('<div class="alert alert-warning">').text('There is nothing in this backup that can be put back.')); return false; }
    body.append($('<div class="text-muted mt-2" style="font-size:90%;">').text('The restore runs in the background. Files, databases and mail it replaces are kept in ' + d.account + '\'s ~/backup-restores/.'));
    return true;
  }
  $(document).on('change', '#bl-restore-body input[name=bl-kind]', function () {
    $('#bl-restore-body .bl-opt').removeClass('active');
    $(this).closest('.bl-opt').addClass('active');
    $('#bl-restore-go').prop('disabled', false);
    if (this.value === 'database') tpLoad();
  });
  $(document).on('change', '#bl-db-mode', function () {
    $('#bl-db-name-row').toggle($(this).val() === 'new');
    $('#bl-db-tables-row').toggle($(this).val() === 'some');
    if ($('#bl-restore-body input[name=bl-kind]:checked').val() === 'database') tpLoad();
  });
  $(document).on('change', '#bl-db-target', function () {
    $('#bl-db-name').val($(this).val().replace(new RegExp('^' + rs.account + '_'), '') + '_restored');
    if ($('#bl-restore-body input[name=bl-kind]:checked').val() === 'database') tpLoad();
  });

  $('#bl-table').on('click', '.bl-restore', function (e) {
    e.preventDefault();
    var tr = $(this).closest('tr'), file = tr.data('file');
    tpDrop();
    rs = null;
    restoreStep(false);
    $('#bl-restore-title').text(file);
    $('#bl-restore-go').prop('disabled', true).text('Restore');
    $('#bl-restore-body').empty().append($('<div class="text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Reading what the backup holds &hellip;</div>'));
    modal('bl-restore').show();
    detail(file).then(function (j) {
      if (!j.ok) { $('#bl-restore-body').empty().append($('<div class="alert alert-danger">').text(j.error || 'This backup could not be read.')); return; }
      rs = j.data;
      partsCell(tr, rs);
      var ok = restoreForm(rs);
      $('#bl-db-target').trigger('change');
      $('#bl-db-mode').trigger('change');
      $('#bl-restore-go').prop('disabled', !ok || !$('#bl-restore-body input[name=bl-kind]:checked').length)
        .text(rs.exists ? 'Restore' : 'Make the account again');
    });
  });
  $('#bl-restore-form').on('submit', function (e) {
    e.preventDefault();
    var kind = $('#bl-restore-body input[name=bl-kind]:checked').val();
    if (!rs || !kind) return;
    /* first submit: show what will happen; the second (Yes) sends it */
    if (!pending) {
      var d = { file: rs.file, kind: kind };
      if (kind === 'files') { d.target = $.trim($('#bl-files-target').val()).replace(/^~?\/+|\/+$/g, ''); d.mode = $('#bl-files-mode').val(); }
      if (kind === 'database') { d.target = $('#bl-db-target').val(); d.mode = $('#bl-db-mode').val(); d.name = $.trim($('#bl-db-name').val()); }
      if (kind === 'database' && d.mode === 'some') {
        if (!tp || tp.db !== d.target || tp.status !== 'ok') { toast('Wait until the tables of the backup are listed.', 'error'); return; }
        d.tables = tpChosen();
        if (!d.tables.length) { toast('Choose the tables to put back.', 'error'); return; }
        d.from = tp.id;
        d.cut = tpCut(d.tables);
      }
      if (kind === 'email') { d.target = $('#bl-mail-target').val(); d.mode = $('#bl-mail-mode').val(); }
      if (kind === 'database' && d.mode === 'new' && !/^[A-Za-z0-9_]+$/.test(d.name || '')) { toast('Give the new database a name: letters, digits and _.', 'error'); return; }
      if (kind === 'replace') {
        d.confirm = $.trim($('#bl-replace-confirm').val());
        if (d.confirm !== rs.account) { toast('Type the account\'s name, ' + rs.account + ', to confirm.', 'error'); $('#bl-replace-confirm').trigger('focus'); return; }
      }
      var danger = restoreSummary(d);
      restoreStep(true);
      pending = d;
      $('#bl-restore-go').toggleClass('btn-danger', danger).toggleClass('btn-primary', !danger)
        .text(kind === 'account' ? 'Yes, make the account again' : (kind === 'replace' ? 'Yes, delete and restore' : 'Yes, restore'));
      return;
    }
    var d = $.extend({}, pending);
    delete d.cut;
    var b = $('#bl-restore-go');
    busy(b, true);
    if (d.from && tp) tp.used = true;
    call('restore', d).then(function (j) {
      busy(b, false);
      said(j);
      if (j.ok) { modal('bl-restore').hide(); poll(); }
      else {
        /* a preview that was not used stays ours to drop */
        if (d.from && tp) tp.used = false;
        restoreStep(false);
      }
    });
  });
});
