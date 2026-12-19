/* Email > Mailing Lists on 2087 (templates/mailing-lists.php + mailing-list.php):
   the list of lists (find, Create a list) and one list's tabs - Members (add,
   remove, mail / moderation switches, a member's options, export), Held
   messages (view, approve / reject / discard, the sender into a sender list),
   Sender lists, Settings (only the changed ones are sent) and Delete.
   Every request is POST action=ajax-mailing-lists op=... with id = the list
   (modules/mailing_lists_admin.php); answers are {ok, message, warnings,
   error, data}. A held message is mail from outside: it is put on the page
   with .text() only. */
jQuery(function ($) {
  'use strict';
  $('#ml-modals .modal').appendTo(document.body);
  var page = $('#ml-page'), listId = page.attr('data-id') || '', listAddr = page.attr('data-addr') || '';

  function call(op, data) {
    return $.ajax({ url: '/', method: 'POST', dataType: 'json', headers: { 'X-CSRF-Token': window.CSRF },
                    data: $.extend({ action: 'ajax-mailing-lists', op: op, id: listId }, data || {}) })
      .then(function (j) { return j && typeof j === 'object' ? j : { ok: false, error: 'The panel gave no answer. Try again.' }; },
            function (x) { return $.Deferred().resolve({ ok: false, error: x.status === 401 ? 'Your session ended: sign in again.' : 'Could not reach the panel (' + (x.status || 'no answer') + '). Try again.' }).promise(); });
  }
  function toast(msg, kind) {
    if (!msg) return;
    var a = $('<div class="alert alert-dismissible" role="status"></div>').addClass(kind === 'error' ? 'alert-danger' : (kind === 'warn' ? 'alert-warning' : 'alert-success'));
    a.append($('<div>').text(msg)).append('<a class="btn-close" aria-label="Close"></a>');
    a.find('.btn-close').on('click', function () { a.remove(); });
    $('#ml-toasts').append(a);
    setTimeout(function () { a.fadeOut(300, function () { a.remove(); }); }, kind === 'error' || kind === 'warn' ? 12000 : 5000);
  }
  function said(j) {
    if (!j.ok) { toast(j.error, 'error'); return; }
    toast([j.message].concat(j.warnings || []).filter(Boolean).join(' '), (j.warnings || []).length ? 'warn' : 'ok');
  }
  /* go to $url (or reload), and say it once the page is there */
  function goSaying(j, url) {
    try { sessionStorage.setItem('ml-toast', JSON.stringify(j)); } catch (e) { /* no notice then */ }
    if (url) location.href = url; else location.reload();
  }
  try { var kept = sessionStorage.getItem('ml-toast'); if (kept) { sessionStorage.removeItem('ml-toast'); said(JSON.parse(kept)); } } catch (e) { /* none */ }
  function modal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
  function busy(btn, on) {
    btn = $(btn);
    if (on) btn.prop('disabled', true).prepend('<span class="spinner-border spinner-border-sm me-2"></span>');
    else btn.prop('disabled', false).find('.spinner-border').remove();
  }
  function err(m, text) {
    var e = $('#' + m + ' .ml-err');
    if (text) e.text(text).show(); else e.hide().text('');
  }
  /* run op from a modal's button: errors stay in the modal, success reloads */
  function submit(m, btn, op, data, url) {
    err(m);
    busy(btn, true);
    call(op, data).then(function (j) {
      if (!j.ok) { busy(btn, false); err(m, j.error); return; }
      goSaying(j, url);
    });
  }
  function lines(t) { return (t || '').split(/\r?\n/).map(function (s) { return s.trim(); }).filter(Boolean); }

  /* ================= the list of lists ================= */
  $('#ml-q').on('input', function () {
    var q = this.value.toLowerCase().trim();
    $('#ml-table tbody tr').each(function () { this.hidden = !!q && (this.getAttribute('data-k') || '').indexOf(q) < 0; });
  });
  $('#ml-new').on('click', function () { err('ml-m-new'); modal('ml-m-new').show(); });
  $('#ml-m-new').on('shown.bs.modal', function () { $('#ml-n-name').trigger('focus'); });
  $('#ml-new-form').on('submit', function (e) {
    e.preventDefault();
    var name = $('#ml-n-name').val().trim().toLowerCase(), dom = $('#ml-n-domain').val();
    if (!name) { err('ml-m-new', 'Give the list a name.'); return; }
    if (!$('#ml-n-owners').val().trim()) { err('ml-m-new', 'Give at least one owner address.'); return; }
    err('ml-m-new');
    var b = $('#ml-new-ok');
    busy(b, true);
    call('create', { address: name + '@' + dom, owners: $('#ml-n-owners').val(), real_name: $('#ml-n-real').val(),
                     description: $('#ml-n-desc').val(), subscribe_policy: $('#ml-n-policy').val(),
                     members: $('#ml-n-members').val(), welcome: $('#ml-n-welcome').prop('checked') ? 1 : 0 })
      .then(function (j) {
        if (!j.ok) { busy(b, false); err('ml-m-new', j.error); return; }
        goSaying(j, '/mailing-lists/' + encodeURIComponent(j.data.id) + '/');
      });
  });

  if (!listId) return;

  /* ================= delete ================= */
  $('#ml-del').on('click', function () { err('ml-m-del'); $('#ml-del-t').val(''); $('#ml-del-ok').prop('disabled', true); modal('ml-m-del').show(); });
  $('#ml-del-t').on('input', function () { $('#ml-del-ok').prop('disabled', this.value.trim().toLowerCase() !== listAddr); });
  $('#ml-del-ok').on('click', function () { submit('ml-m-del', this, 'delete', { confirm: $('#ml-del-t').val() }, '/mailing-lists/'); });

  /* ================= members ================= */
  function chosen(cls) { return $('#ml-page ' + cls + ':checked').closest('tr'); }
  function selCount(cls, all, label, btns) {
    var n = chosen(cls).length;
    $(label).text(n ? n + ' chosen' : 'None chosen');
    $(btns).prop('disabled', !n);
    var boxes = $('#ml-page ' + cls);
    $(all).prop('checked', n > 0 && n === boxes.length).prop('indeterminate', n > 0 && n < boxes.length);
  }
  function mSel() { selCount('.ml-msel', '#ml-mall', '#ml-msel', '.ml-mb'); }
  $('#ml-mall').on('change', function () { $('#ml-page .ml-msel').prop('checked', this.checked); mSel(); });
  $('#ml-page').on('change', '.ml-msel', mSel);

  $('#ml-add').on('click', function () { err('ml-m-add'); modal('ml-m-add').show(); });
  $('#ml-m-add').on('shown.bs.modal', function () { $('#ml-add-t').trigger('focus'); });
  $('#ml-add-ok').on('click', function () {
    if (!lines($('#ml-add-t').val()).length) { err('ml-m-add', 'Give at least one address.'); return; }
    submit('ml-m-add', this, 'members-add', { lines: $('#ml-add-t').val(), welcome: $('#ml-add-w').prop('checked') ? 1 : 0 });
  });

  var rmList = null;   // null = the addresses typed in the dialog
  function rmOpen(addrs) {
    rmList = addrs;
    err('ml-m-rm');
    $('#ml-rm-t').val('').prop('hidden', !!addrs);
    $('#ml-rm-p').prop('hidden', !addrs).text(addrs ? (addrs.length === 1 ? 'Remove ' + addrs[0] + ' from ' + listAddr + '?' : 'Remove the ' + addrs.length + ' chosen members from ' + listAddr + '?') : '');
    $('#ml-rm-h').text(addrs && addrs.length === 1 ? 'Remove this member?' : 'Remove members');
    modal('ml-m-rm').show();
  }
  $('#ml-rmmany').on('click', function () { rmOpen(null); });
  $('#ml-page').on('click', '.ml-mrm', function () { rmOpen([$(this).closest('tr').attr('data-a')]); });
  $('#ml-rm-ok').on('click', function () {
    var a = rmList || lines($('#ml-rm-t').val());
    if (!a.length) { err('ml-m-rm', 'Give at least one address.'); return; }
    submit('ml-m-rm', this, 'members-remove', { addresses: a, goodbye: $('#ml-rm-g').prop('checked') ? 1 : 0 });
  });

  $('#ml-page').on('change', '.ml-mset', function () {
    var c = $(this), d = { address: c.closest('tr').attr('data-a') };
    d[c.attr('data-set')] = this.checked ? 1 : 0;
    c.prop('disabled', true);
    call('member-set', d).then(function (j) {
      c.prop('disabled', false);
      if (!j.ok) c.prop('checked', !c.prop('checked'));
      said(j);
    });
  });
  $('#ml-page').on('click', '.ml-mb', function () {
    var rows = chosen('.ml-msel'), a = rows.map(function () { return $(this).attr('data-a'); }).get(), set = $(this).attr('data-set');
    if (!a.length) return;
    if (set === 'remove') { rmOpen(a); return; }
    var d = { addresses: a }, b = this;
    d[set] = $(this).attr('data-v');
    busy(b, true);
    call('members-set', d).then(function (j) { if (j.ok) goSaying(j); else { busy(b, false); said(j); } });
  });

  var optAddr = '';
  $('#ml-page').on('click', '.ml-medit', function () {
    var tr = $(this).closest('tr'), m = {};
    try { m = JSON.parse(tr.attr('data-m')); } catch (e) { /* defaults */ }
    optAddr = tr.attr('data-a');
    err('ml-m-opts');
    $('#ml-o-h').text(optAddr);
    $('#ml-o-name').val(m.name || '');
    ['ack', 'not_metoo', 'nodupes', 'conceal'].forEach(function (k) { $('#ml-o-' + k).prop('checked', !!m[k]); });
    modal('ml-m-opts').show();
  });
  $('#ml-o-ok').on('click', function () {
    var d = { address: optAddr, name: $('#ml-o-name').val() };
    ['ack', 'not_metoo', 'nodupes', 'conceal'].forEach(function (k) { d[k] = $('#ml-o-' + k).prop('checked') ? 1 : 0; });
    submit('ml-m-opts', this, 'member-set', d);
  });

  $('#ml-export').on('click', function () {
    var b = this;
    busy(b, true);
    call('members-export').then(function (j) {
      busy(b, false);
      if (!j.ok) { said(j); return; }
      var url = URL.createObjectURL(new Blob([j.data.text], { type: 'text/plain;charset=utf-8' }));
      var a = $('<a>').attr({ href: url, download: j.data.file }).appendTo(document.body);
      a[0].click();
      a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
    });
  });

  /* ================= held messages ================= */
  function hSel() { selCount('.ml-hselc', '#ml-hall', '#ml-hsel', '.ml-hb'); }
  $('#ml-hall').on('change', function () { $('#ml-page .ml-hselc').prop('checked', this.checked); hSel(); });
  $('#ml-page').on('change', '.ml-hselc', hSel);

  var hdHids = [], hdDo = '';
  var verb = { approve: 'Approve', reject: 'Reject', discard: 'Discard' };
  function heldOpen(rows, act) {
    hdHids = rows.map(function () { return $(this).attr('data-h'); }).get();
    hdDo = act;
    if (!hdHids.length) return;
    var posts = rows.filter('[data-kind="post"]').length, one = rows.length === 1 ? rows.first() : null;
    err('ml-m-held');
    $('#ml-hd-h').text(verb[act] + (one ? (one.attr('data-kind') === 'post' ? ' this held post?' : ' this request?') : ' ' + hdHids.length + ' held items?'));
    var p = one ? (one.attr('data-kind') === 'post' ? 'From ' + one.attr('data-from') + ': ' + one.find('.ml-subj').text().trim()
                                                   : one.find('.badge').text() + ' from ' + one.attr('data-from') + '.')
                : posts + ' post(s), ' + (hdHids.length - posts) + ' request(s).';
    var what = { approve: posts === hdHids.length ? ' They go out to the members.' : ' Posts go out to the members; requests are carried out.',
                 reject: ' The poster gets the reason back.', discard: ' Dropped without a word, unless you tick the box.' }[act];
    $('#ml-hd-p').text(p + what);
    $('#ml-hd-reason').val('');
    $('#ml-hd-reason-row').prop('hidden', act !== 'reject');
    $('#ml-hd-notify').prop('checked', false);
    $('#ml-hd-notify-row').prop('hidden', act !== 'discard');
    $('#ml-hd-sender').val('');
    $('#ml-hd-sender-row').prop('hidden', !posts);
    $('#ml-hd-ok').text(verb[act]).toggleClass('btn-danger', act !== 'approve').toggleClass('btn-primary', act === 'approve');
    modal('ml-m-held').show();
  }
  $('#ml-page').on('click', '.ml-h1', function () { heldOpen($(this).closest('tr'), $(this).attr('data-do')); });
  $('#ml-page').on('click', '.ml-hb', function () { heldOpen(chosen('.ml-hselc'), $(this).attr('data-do')); });
  $('#ml-hd-ok').on('click', function () {
    submit('ml-m-held', this, 'held', { hids: hdHids, 'do': hdDo, reason: $('#ml-hd-reason').val(),
                                         notify: $('#ml-hd-notify').prop('checked') ? 1 : 0, sender: $('#ml-hd-sender').val() });
  });

  var viewRow = null;
  $('#ml-page').on('click', '.ml-hview', function () {
    viewRow = $(this).closest('tr');
    err('ml-m-view');
    $('#ml-v-wait').prop('hidden', false);
    $('#ml-v-body').prop('hidden', true);
    $('#ml-v-h').text('Held post #' + viewRow.attr('data-h'));
    modal('ml-m-view').show();
    call('held-show', { hid: viewRow.attr('data-h') }).then(function (j) {
      $('#ml-v-wait').prop('hidden', true);
      if (!j.ok) { err('ml-m-view', j.error); return; }
      var d = j.data, dl = $('#ml-v-hdrs').empty();
      $('#ml-v-why').text('Held: ' + (d.held.reason || 'no reason given') + (d.held.spam ? ' (marked as spam)' : ''));
      $.each(d.headers || {}, function (k, v) {
        dl.append($('<dt class="col-sm-2">').text(k)).append($('<dd class="col-sm-10">').text(v));
      });
      $('#ml-v-text').text(d.text && d.text.trim() ? d.text : '(no text part)');
      $('#ml-v-body').prop('hidden', false);
    });
  });
  $('#ml-m-view .ml-vdo').on('click', function () {
    var act = $(this).attr('data-do');
    modal('ml-m-view').hide();
    if (viewRow) heldOpen(viewRow, act);
  });

  /* ================= sender lists ================= */
  $('#ml-page').on('click', '.ml-sadd', function () {
    var b = this, t = $(this).closest('.card-footer').find('.ml-sadd-t'), p = lines(t.val());
    if (!p.length) { t.trigger('focus'); return; }
    busy(b, true);
    call('senders-add', { kind: $(b).attr('data-kind'), patterns: p.join('\n') }).then(function (j) {
      if (j.ok) goSaying(j); else { busy(b, false); said(j); }
    });
  });
  $('#ml-page').on('click', '.ml-srm', function () {
    var b = this;
    busy(b, true);
    call('senders-remove', { kind: $(b).attr('data-kind'), pattern: $(b).attr('data-p') }).then(function (j) {
      if (j.ok) goSaying(j); else { busy(b, false); said(j); }
    });
  });

  /* ================= settings ================= */
  function val(f) {
    if (f.type === 'checkbox') return f.checked ? '1' : '0';
    return String(f.value).replace(/\r\n/g, '\n');
  }
  function same(f) {
    var o = f.getAttribute('data-o') || '', v = val(f);
    if (f.type === 'number') return v !== '' && Number(v) === Number(o);
    return v === o;
  }
  function changed() {
    var n = 0;
    $('#ml-page .ml-f').each(function () {
      var c = !same(this);
      $(this).closest('.set-row').toggleClass('changed', c);
      if (this.type === 'checkbox') $(this).next('.form-check-label').text(this.checked ? 'On' : 'Off');
      if (c) n++;
    });
    $('#ml-changed').text(n ? n + (n === 1 ? ' setting' : ' settings') + ' changed, not saved yet.' : 'No changes.');
    $('#ml-save, #ml-undo').prop('disabled', !n);
    return n;
  }
  $('#ml-page').on('input change', '.ml-f', changed);
  $('#ml-undo').on('click', function () {
    $('#ml-page .ml-f').each(function () {
      var o = this.getAttribute('data-o') || '';
      if (this.type === 'checkbox') this.checked = o === '1'; else $(this).val(o);
    });
    changed();
  });
  $('#ml-save').on('click', function () {
    var s = {}, b = this;
    $('#ml-page .ml-f').each(function () { if (!same(this)) s[this.getAttribute('data-k')] = val(this); });
    if ($.isEmptyObject(s)) return;
    busy(b, true);
    call('edit', { settings: s }).then(function (j) {
      if (j.ok) { $(window).off('beforeunload'); goSaying(j); return; }
      busy(b, false);
      said(j);
    });
  });
  if ($('#ml-page .ml-f').length)
    $(window).on('beforeunload', function () { if (changed()) return 'Your changes are not saved yet.'; });
});
