/* App Installer on 2087 (templates/app-installer.php): the apps offered
   (the app installer itself: Account panel > Features), Install (any app
   into any account's site, the admin's: the switches do not apply), Find apps (apps
   already in the accounts' sites into the list), and per install Check,
   Update (a background job, followed every 3 s), Auto-updates and Remove
   (what goes and what stays first). Every request is POST
   action=ajax-installer op=... (modules/installer_admin.php); answers are
   {ok, message, warnings, error, data}. */
jQuery(function ($) {
  'use strict';
  $('#ia-modals .modal').appendTo(document.body);

  function call(op, data) {
    return $.ajax({ url: '/', method: 'POST', dataType: 'json', headers: { 'X-CSRF-Token': window.CSRF },
                    data: $.extend({ action: 'ajax-installer', op: op }, data || {}) })
      .then(function (j) { return j && typeof j === 'object' ? j : { ok: false, error: 'The panel gave no answer. Try again.' }; },
            function (x) { return $.Deferred().resolve({ ok: false, error: x.status === 401 ? 'Your session ended: sign in again.' : 'Could not reach the panel (' + (x.status || 'no answer') + '). Try again.' }).promise(); });
  }
  function toast(msg, kind) {
    if (!msg) return;
    var a = $('<div class="alert alert-dismissible" role="status"></div>').addClass(kind === 'error' ? 'alert-danger' : (kind === 'warn' ? 'alert-warning' : 'alert-success'));
    a.append($('<div>').text(msg)).append('<a class="btn-close" aria-label="Close"></a>');
    a.find('.btn-close').on('click', function () { a.remove(); });
    $('#ia-toasts').append(a);
    setTimeout(function () { a.fadeOut(300, function () { a.remove(); }); }, kind === 'error' || kind === 'warn' ? 12000 : 5000);
  }
  function said(j) {
    if (!j.ok) { toast(j.error, 'error'); return; }
    toast([j.message].concat(j.warnings || []).filter(Boolean).join(' '), (j.warnings || []).length ? 'warn' : 'ok');
  }
  /* reload, and say it once the page is back */
  function reloadSaying(j) {
    try { sessionStorage.setItem('ia-toast', JSON.stringify(j)); } catch (e) { /* no notice then */ }
    location.reload();
  }
  try { var kept = sessionStorage.getItem('ia-toast'); if (kept) { sessionStorage.removeItem('ia-toast'); said(JSON.parse(kept)); } } catch (e) { /* none */ }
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
    if (s < 36 * 3600) return Math.floor(s / 3600) + 'h ago';
    if (s < 30 * 86400) return Math.round(s / 86400) + ' days ago';
    var d = new Date(ts * 1000);
    return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
  }

  /* ---------- the switches ---------- */
  $('#ia-apps').on('change', '.ia-offer', function () {
    var c = $(this), off = [];
    $('#ia-apps .ia-offer').each(function () { if (!this.checked) off.push(this.value); });
    $('#ia-apps .ia-offer').prop('disabled', true);
    call('settings', { apps_form: 1, apps_off: off }).then(function (j) {
      $('#ia-apps .ia-offer').prop('disabled', false);
      if (!j.ok) c.prop('checked', !c.prop('checked'));
      said(j);
    });
  });

  /* ---------- Find apps: every account's sites looked at (modules/installer_admin.php op scan) ---------- */
  $('#ia-scan').on('click', function () {
    var b = this;
    busy(b, true);
    call('scan').then(function (j) {
      busy(b, false);
      if (j.ok && j.data && j.data.added) reloadSaying(j); else said(j);
    });
  });

  /* ---------- the list: find, only those with an update ---------- */
  function filter() {
    var q = ($('#ia-q').val() || '').toLowerCase().trim(), upd = $('#ia-only-upd').prop('checked');
    $('#ia-table tbody tr').each(function () {
      var r = $(this);
      this.hidden = (q && (r.attr('data-k') || '').indexOf(q) < 0) || (upd && r.attr('data-upd') !== '1');
    });
  }
  $('#ia-q').on('input', filter);
  $('#ia-only-upd').on('change', filter);

  /* ---------- an install's update box ---------- */
  var polls = {};
  function jobBox(row, j) {
    var box = row.find('.ia-job').empty().removeClass('ok warn bad run').prop('hidden', false), id = row.attr('data-ins');
    if (j.status === 'queued' || j.status === 'running') {
      box.addClass('run').append($('<div>').append('<span class="spinner-border spinner-border-sm me-2"></span>').append($('<b>').text('Updating to ' + j.to + '…')));
      box.append($('<div class="text-muted">').text(j.started ? 'Started ' + ago(j.started) + '. The site may be briefly unavailable.' : 'Waiting to start…'));
      row.find('.ia-update, .ia-check, .ia-rm').prop('disabled', true);
      if (!polls[id]) polls[id] = setInterval(function () { follow(row, j.id); }, 3000);
      return;
    }
    box.addClass({ ok: 'ok', rolled_back: 'warn' }[j.status] || 'bad');
    var head = j.status === 'ok' ? 'Updated to ' + j.to : j.status === 'rolled_back' ? 'The update to ' + j.to + ' was taken back' : 'The update to ' + j.to + ' failed';
    var who = j.by === 'auto' ? 'automatic' : /^admin:/.test(j.by || '') ? 'by admin' : j.by ? 'by the account' : '';
    var line = $('<div>').append($('<b>').text(head + ' (' + (who ? who + ', ' : '') + ago(j.finished) + ').'));
    if (j.output)
      line.append($('<a href="#" class="ia-job-out">').text('See more').on('click', function (e) {
        e.preventDefault();
        $('#ia-out-h').text(head + ': what was done');
        $('#ia-out-pre').text(j.output);
        modal('ia-m-out').show();
      }));
    box.append(line);
    if (j.message && j.status !== 'ok') box.append($('<div>').text(j.message));
  }
  function follow(row, jid) {
    var id = row.attr('data-ins');
    call('job', { id: id, job: jid }).then(function (j) {
      if (!j.ok) return;
      if (j.data.status === 'queued' || j.data.status === 'running') { jobBox(row, j.data); return; }
      clearInterval(polls[id]); delete polls[id];
      reloadSaying({ ok: j.data.status === 'ok', message: j.data.message, error: j.data.message });
    });
  }
  $('#ia-table tbody tr[data-job]').each(function () {
    var row = $(this), j;
    try { j = JSON.parse(row.attr('data-job')); } catch (e) { return; }
    jobBox(row, j);
    if (j.status !== 'queued' && j.status !== 'running')
      call('job', { id: row.attr('data-ins'), job: j.id }).then(function (r) { if (r.ok) jobBox(row, r.data); });
  });

  /* ---------- Check, Update, Auto-updates ---------- */
  $('#ia-table').on('click', '.ia-check', function () {
    var b = $(this), row = b.closest('tr');
    busy(b, true);
    call('refresh', { id: row.attr('data-ins') }).then(function (j) {
      busy(b, false);
      if (j.ok && j.data) row.find('[data-ver]').text(j.data.version || '?');
      said(j);
    });
  });
  var updRow = null;
  $('#ia-table').on('click', '.ia-update', function () {
    updRow = $(this).closest('tr');
    $('#ia-upd-t').text('Update ' + updRow.attr('data-name') + ' at ' + updRow.attr('data-site') + ' from ' + updRow.attr('data-from') + ' to ' + updRow.attr('data-to') + '?');
    modal('ia-m-update').show();
  });
  $('#ia-upd-ok').on('click', function () {
    var b = $(this), row = updRow;
    busy(b, true);
    call('update', { id: row.attr('data-ins') }).then(function (j) {
      busy(b, false);
      modal('ia-m-update').hide();
      if (!j.ok) { toast(j.error, 'error'); if (j.data && j.data.job) jobBox(row, j.data.job); return; }
      jobBox(row, j.data.job);
    });
  });
  $('#ia-table').on('change', '.ia-auto', function () {
    var s = $(this).prop('disabled', true), row = s.closest('tr');
    call('auto', { id: row.attr('data-ins'), mode: s.val() }).then(function (j) { s.prop('disabled', false); said(j); });
  });

  /* ---------- Install (the admin's: modules/installer_admin.php ops site + install) ---------- */
  var apps = {};
  try { apps = JSON.parse($('#ia-m-inst').attr('data-apps') || '{}'); } catch (e) { apps = {}; }
  var common = ['admin', 'administrator', 'root', 'user', 'test', 'demo', 'wordpress', 'wp'];   /* installer_admin_hint()'s */
  var inst = { seq: 0, site: null, emailSet: '', busy: false };
  function instErr(msg) { $('#ia-m-inst .ia-err').text(msg || '').toggle(!!msg); }
  function instReady() {
    var ok = !inst.busy && $('#ia-i-app').val() && inst.site && inst.site.blocked === '';
    $('#ia-inst-ok').prop('disabled', !ok);
  }
  function instApp() {
    var a = apps[$('#ia-i-app').val()];
    $('#ia-i-logo').attr('src', a && a.logo ? a.logo : '').prop('hidden', !(a && a.logo));
    var root = !!a && a.where === 'root';
    $('#ia-i-path-row').prop('hidden', root);
    if (root) $('#ia-i-path').val('');
    $('#ia-i-root-note').prop('hidden', !root);
    $('#ia-i-root-t').text(root ? a.name + ' needs a site of its own, with nothing in it yet: a subdomain is a good place for it (for example cloud.example.com).' : '');
    var email = !!a && a.login === 'email';
    $('#ia-i-user-row').prop('hidden', email);
    $('#ia-i-email-hint').prop('hidden', !email);
    $('#ia-inst-h').text(a ? 'Install ' + a.name : 'Install an app');
    userHint();
  }
  function userHint() {
    var v = $('#ia-i-user').val().trim(), app = $('#ia-i-app').val(), a = apps[app];
    var lst = common.concat(app ? [app.toLowerCase()] : []), msg = '';
    if (v && lst.indexOf(v.toLowerCase()) >= 0) msg = '"' + v + '" is the first user name password guessers try.';
    else if (v && a && a.user_len && (v.length < a.user_len[0] || v.length > a.user_len[1])) msg = a.name + ' takes a user name of ' + a.user_len[0] + ' to ' + a.user_len[1] + ' characters.';
    $('#ia-i-user-hint').text(msg).prop('hidden', !msg);
  }
  function instSite() {
    var app = $('#ia-i-app').val(), dom = $('#ia-i-site').val(), st = $('#ia-i-st'), n = ++inst.seq;
    inst.site = null;
    $('#ia-i-prefix').text((dom || 'site') + '/');
    instReady();
    if (!app || !dom) { st.prop('hidden', true); return; }
    st.prop('hidden', false).removeClass('text-danger').addClass('text-muted').html('<span class="spinner-border spinner-border-sm me-1"></span> Checking the site…');
    call('site', { app: app, domain: dom }).then(function (j) {
      if (n !== inst.seq) return;
      if (!j.ok) { st.removeClass('text-muted').addClass('text-danger').text(j.error); return; }
      var d = j.data, s = d.site, a = apps[app];
      inst.site = s;
      st.empty();
      if (s.blocked !== '') st.removeClass('text-muted').addClass('text-danger').text(s.blocked);
      else {
        st.append(document.createTextNode('Account ')).append($('<b>').text(d.account))
          .append(document.createTextNode(' · gets ' + a.name + ' ' + s.version + ' on PHP ' + s.php
            + (s.php_rec && s.php_rec !== s.php ? ' (' + s.php_rec + ' recommended)' : '')
            + (s.https ? '' : ' · no certificate yet: it will answer on http://')));
        var taken = Object.keys(s.taken || {}).map(function (p) { return s.taken[p] + (p === '' ? ' at the top' : ' in /' + p); });
        if (taken.length)
          st.append($('<div>').text('Already there: ' + taken.slice(0, 4).join(', ') + (taken.length > 4 ? ' and ' + (taken.length - 4) + ' more' : '') + '.'));
      }
      var em = $('#ia-i-email');
      if (em.val() === '' || em.val() === inst.emailSet) { em.val(d.email || ''); inst.emailSet = d.email || ''; }
      var hint = d.password_min ? 'At least ' + d.password_min + ' characters' : '';
      if (d.password_max) hint += (hint ? ', at most ' : 'At most ') + d.password_max;
      $('#ia-i-pw-hint').text(hint ? hint + '. Left empty, a strong one is made up and shown once.' : 'Left empty, a strong one is made up and shown once.');
      inst.pwMin = d.password_min || 0; inst.pwMax = d.password_max || 0;
      instReady();
    });
  }
  function pwShow(show) { $('#ia-i-pw').toggleClass('masked', !show); $('#ia-i-eye').text(show ? 'Hide' : 'Show'); }
  if (!(window.CSS && CSS.supports && CSS.supports('-webkit-text-security', 'disc'))) {
    $('#ia-i-pw').removeClass('masked').attr('type', 'password');
    pwShow = function (show) { $('#ia-i-pw').attr('type', show ? 'text' : 'password'); $('#ia-i-eye').text(show ? 'Hide' : 'Show'); };
  }
  function makePw() {
    var len = Math.max(inst.pwMin || 0, 20);
    if (inst.pwMax) len = Math.min(len, inst.pwMax);
    var cs = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789-_.!@#%', out = '', r = new Uint32Array(len);
    window.crypto.getRandomValues(r);
    for (var i = 0; i < len; i++) out += cs.charAt(r[i] % cs.length);
    return out;
  }
  $(document).on('click', '.ia-inst', function () {
    var app = $(this).attr('data-app') || '';
    inst.busy = false; inst.site = null; inst.emailSet = ''; inst.pwMin = inst.pwMax = 0;
    $('#ia-inst-form')[0].reset();
    pwShow(false);
    instErr('');
    $('#ia-inst-fields').prop('hidden', false); $('#ia-inst-done').prop('hidden', true);
    $('#ia-inst-ok, #ia-inst-cancel').prop('hidden', false); $('#ia-inst-close').prop('hidden', true);
    $('#ia-i-st').prop('hidden', true);
    $('#ia-i-pw-hint').text('Left empty, a strong one is made up and shown once.');
    $('#ia-i-app').val(app);
    instApp(); instSite();
    modal('ia-m-inst').show();
  });
  $('#ia-m-inst').on('shown.bs.modal', function () { ($('#ia-i-app').val() ? $('#ia-i-site') : $('#ia-i-app')).trigger('focus'); });
  $('#ia-i-app').on('change', function () { instApp(); instSite(); });
  $('#ia-i-site').on('change', instSite);
  $('#ia-i-user').on('input', userHint);
  $('#ia-i-eye').on('click', function () { pwShow($('#ia-i-pw').hasClass('masked') || $('#ia-i-pw').attr('type') === 'password'); });
  $('#ia-i-gen').on('click', function () { $('#ia-i-pw').val(makePw()); pwShow(true); });
  $('#ia-inst-close').on('click', function () { location.reload(); });
  $('#ia-inst-form').on('submit', function (e) {
    e.preventDefault();
    if ($('#ia-inst-ok').prop('disabled')) return;
    var app = $('#ia-i-app').val(), a = apps[app], b = $('#ia-inst-ok');
    if (a.login !== 'email' && !$('#ia-i-user').val().trim()) { instErr('Give the administrator\'s user name.'); $('#ia-i-user').trigger('focus'); return; }
    instErr('');
    inst.busy = true;
    busy(b, true);
    b.contents().last()[0].nodeValue = 'Installing…';
    $('#ia-inst-cancel, #ia-m-inst .btn-close').prop('disabled', true);
    $('#ia-inst-fields :input').prop('disabled', true);
    call('install', { app: app, domain: $('#ia-i-site').val(), path: $('#ia-i-path').val(), title: $('#ia-i-title').val(),
                      admin_user: a.login === 'email' ? '' : $('#ia-i-user').val(), admin_email: $('#ia-i-email').val(),
                      admin_password: $('#ia-i-pw').val() }).then(function (j) {
      inst.busy = false;
      busy(b, false);
      b.contents().last()[0].nodeValue = 'Install';
      $('#ia-inst-cancel, #ia-m-inst .btn-close').prop('disabled', false);
      $('#ia-inst-fields :input').prop('disabled', false);
      if (!j.ok) { instErr(j.error); instReady(); return; }
      var d = j.data, dl = $('#ia-d-list').empty();
      function row(k, v, link) {
        if (!v) return;
        dl.append($('<dt>').text(k)).append($('<dd>').append(link ? $('<a target="_blank" rel="noopener">').attr('href', v).text(v) : $('<span class="font-monospace">').text(v)));
      }
      $('#ia-d-msg').text(j.message);
      row('Site', d.url, true);
      row('Dashboard', d.admin_url, true);
      row(a.login === 'email' ? 'Signs in with' : 'User name', d.admin_user);
      if (d.admin_password) row('Password (shown only now: write it down)', d.admin_password);
      if (a.login !== 'email') row('Email', d.admin_email);
      row('Database', d.database + (d.database_user ? ' (user ' + d.database_user + ')' : ''));
      row('Folder', d.folder);
      var w = (j.warnings || []).concat(d.hint ? [d.hint] : []);
      $('#ia-d-warn').text(w.join(' ')).prop('hidden', !w.length);
      $('#ia-inst-fields').prop('hidden', true); $('#ia-inst-done').prop('hidden', false);
      $('#ia-inst-ok, #ia-inst-cancel').prop('hidden', true); $('#ia-inst-close').prop('hidden', false);
      $('#ia-m-inst .btn-close').off('click.ia').on('click.ia', function () { location.reload(); });
    });
  });

  /* ---------- Remove ---------- */
  var rmRow = null, rmPlan = null;
  function rmSync() {
    if (!rmPlan) return;
    var f = $('#ia-rm-files').prop('checked');
    $('#ia-rm-db').prop('disabled', !f);
    if (!f) $('#ia-rm-db').prop('checked', false);
    $('#ia-rm-list').toggle(!f);
    $('#ia-rm-ok').prop('disabled', !!rmPlan.running);
  }
  function say(sel, txt) { $(sel).text(txt || '').toggle(!!txt); }
  $('#ia-table').on('click', '.ia-rm', function () {
    rmRow = $(this).closest('tr'); rmPlan = null;
    var name = rmRow.attr('data-name');
    $('#ia-rm-h').text('Remove ' + name + ' from ' + rmRow.attr('data-site') + '?');
    $('#ia-rm-wait').show(); $('#ia-rm-body').hide(); $('#ia-rm-ok').prop('disabled', true); $('#ia-m-rm .ia-err').hide();
    modal('ia-m-rm').show();
    call('plan', { id: rmRow.attr('data-ins') }).then(function (j) {
      $('#ia-rm-wait').hide();
      if (!j.ok) { $('#ia-m-rm .ia-err').text(j.error).show(); return; }
      var p = rmPlan = j.data, d = p.database;
      $('#ia-rm-files-t').text(p.whole ? 'Delete ' + p.folder + ' with its files' : 'Delete its files in ' + p.folder);
      $('#ia-rm-files').prop('checked', true);
      say('#ia-rm-extra', p.extra.length ? 'With them: ' + p.extra.join(', ') + ' (what the app keeps outside its folder, such as the files its users upload).' : '');
      say('#ia-rm-stays', p.stays.length ? 'These stay in its folder: ' + p.stays.join(', ') + '.' : '');
      say('#ia-rm-left', p.left.length ? 'Files in its folder that are not ' + name + '\'s stay: ' + p.left.slice(0, 12).join(', ') + (p.left.length > 12 ? ', …' : '') + '.' : '');
      var dbGoes = !!d.name && d.own && !d.used_by;
      $('#ia-rm-db-row').toggle(dbGoes);
      $('#ia-rm-db-t').text('Delete its database ' + d.name);
      $('#ia-rm-db').prop('checked', dbGoes);
      say('#ia-rm-db-kept', !d.name || dbGoes ? '' : !d.own ? 'Its database ' + d.name + ' stays: it is not one of the account\'s databases.' : 'Its database ' + d.name + ' stays: ' + d.used_by + ' uses it.');
      $('#ia-rm-bk-row').toggle(p.backups.length > 0);
      $('#ia-rm-bk-t').text(p.backups.length === 1 ? 'Delete its backup in ~/app-backups' : 'Delete its ' + p.backups.length + ' backups in ~/app-backups');
      $('#ia-rm-bk').prop('checked', p.backups.length > 0);
      $('#ia-rm-body').show();
      if (p.running) $('#ia-m-rm .ia-err').text('An update of it is running. Remove it once that is done.').show();
      rmSync();
    });
  });
  $('#ia-rm-files').on('change', function () {
    if (this.checked && rmPlan) $('#ia-rm-db').prop('checked', $('#ia-rm-db-row').is(':visible'));
    rmSync();
  });
  $('#ia-rm-ok').on('click', function () {
    var b = $(this);
    busy(b, true);
    call('remove', { id: rmRow.attr('data-ins'), files: $('#ia-rm-files').prop('checked') ? 1 : 0,
                     database: $('#ia-rm-db').prop('checked') ? 1 : 0, backups: $('#ia-rm-bk').prop('checked') ? 1 : 0 }).then(function (j) {
      busy(b, false);
      if (!j.ok) { $('#ia-m-rm .ia-err').text(j.error).show(); return; }
      reloadSaying(j);
    });
  });
});
