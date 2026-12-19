/*
 * Databases > Import (templates/databases.php): the Import dialog and the
 * "Importing" badges of the list. Every request is POST / with
 * action=ajax-db-import op=... (modules/db_import_admin.php); answers are
 * {ok, message, error, data}. A file from the computer goes up in pieces of
 * 8 MB (op chunk), then the import runs as a background job on the server
 * (op start) and this page only follows it (op job every 2 s).
 */
jQuery(function ($) {
    'use strict';

    var CHUNK = 8 * 1024 * 1024;
    var $m = $('#modal-import-database');
    if (!$m.length) return;

    var cur = { db: '', account: '', poll: null, xhr: null, uploadId: '', cancelled: false, last: null, stopping: 0, emptyOk: false };
    var leaving = null;     // a link or form the admin wants to go to once the upload is given up (or done)

    function post(op, data) {
        return $.ajax({ url: '/', method: 'POST', dataType: 'json',
                        data: $.extend({ action: 'ajax-db-import', op: op }, data || {}) });
    }
    function bytes(n) {
        n = +n || 0;
        if (n >= 1073741824) return (n / 1073741824).toFixed(1) + ' GB';
        if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
        return Math.max(1, Math.round(n / 1024)) + ' KB';
    }
    function secs(s) {
        s = Math.max(0, Math.round(s));
        if (s < 60) return s + ' s';
        if (s < 3600) return Math.floor(s / 60) + ' min ' + (s % 60) + ' s';
        return Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min';
    }
    /* Import with "Empty first" ticked asks in the dialog itself: the box
       appears and the button turns into "Empty and import" */
    function emptyAsk(on) {
        cur.emptyOk = on;
        $('#imp-confirm').toggleClass('d-none', !on);
        $('#imp-go').text(on ? 'Empty and import' : 'Import').toggleClass('btn-danger', on).toggleClass('btn-primary', !on);
    }
    function view(which) {
        emptyAsk(false);
        $('#imp-keep, #imp-leave').addClass('d-none');
        $('#imp-form').toggleClass('d-none', which !== 'form');
        $('#imp-run').toggleClass('d-none', which !== 'run');
        $('#imp-result').toggleClass('d-none', which !== 'result');
        $('#imp-go').toggleClass('d-none', which !== 'form').prop('disabled', false);
        $('#imp-stop').toggleClass('d-none', which !== 'run').prop('disabled', false).text('Stop');
        $('#imp-again').addClass('d-none');
        $('#imp-close').text(which === 'form' ? 'Cancel' : 'Close');
    }
    function progress(step, done, total, detail) {
        var pct = total > 0 ? Math.min(100, Math.floor(100 * done / total)) : 0;
        $('#imp-step').text(step);
        $('#imp-pct').text(total > 0 ? pct + '%' : '');
        $('#imp-bar').css('width', pct + '%').toggleClass('progress-bar-indeterminate', !(total > 0));
        $('#imp-detail').text(detail || '');
    }

    /* ---- the badges in the list ------------------------------------------ */
    var listTimer = null;
    function badges(jobs) {
        var running = false;
        $('.db-import-badge').each(function () {
            var j = jobs[$(this).attr('data-db')];
            var $b = $(this).empty();
            if (j && (j.state === 'running' || j.state === 'queued')) {
                running = true;
                var pct = j.total > 0 && j.step === 'load' ? ' ' + Math.floor(100 * j.done / j.total) + '%' : '';
                $b.append($('<span class="badge border bg-blue-lt text-blue ms-2">').text('Importing' + pct));
            } else if (j && j.state !== 'ok' && j.finished > Date.now() / 1000 - 3600) {
                $b.append($('<span class="badge border bg-red-lt text-red ms-2">').attr('title', j.message || '')
                    .text(j.state === 'stopped' ? 'Import stopped' : 'Import failed'));
            }
        });
        clearTimeout(listTimer);
        if (running) listTimer = setTimeout(loadJobs, 5000);
    }
    function loadJobs() {
        post('jobs').done(function (r) { if (r.ok) badges(r.data.jobs || {}); });
    }
    loadJobs();

    /* ---- following a job --------------------------------------------------- */
    var STEPS = { prepare: 'Getting ready', copy: 'Copying the file out of the home folder', empty: 'Deleting what is in the database',
                  load: 'Loading', finish: 'Giving views and triggers to the database\'s user' };
    function show(j) {
        cur.last = j;
        if (j.state === 'queued' || j.state === 'running') {
            if ($('#imp-run').hasClass('d-none') || !$('#imp-go').hasClass('d-none')) view('run');
            /* Stop asked: wait; after 20 s it may be asked again (the job is then ended at once) */
            var waited = cur.stopping ? Date.now() - cur.stopping : -1;
            $('#imp-stop').prop('disabled', waited >= 0 && waited < 21000)
                .text(waited < 0 ? 'Stop' : (waited < 21000 ? 'Stopping…' : 'Stop now'));
            var el = j.started ? Date.now() / 1000 - j.started : 0;
            var detail = '';
            if ((j.step === 'load' || j.step === 'copy') && j.total > 0) {
                detail = bytes(j.done) + ' of ' + bytes(j.total) + (j.member ? ' (' + j.member + ' in the zip)' : '') + ' · ' + secs(el);
                if (j.done > 0 && el > 10 && j.done < j.total)
                    detail += ' · about ' + secs(el * (j.total - j.done) / j.done) + ' left' + (j.step === 'copy' ? ' for the copy' : '');
            } else if (el)
                detail = secs(el);
            progress((STEPS[j.step] || 'Waiting to start') + '…', j.done || 0, (j.step === 'load' || j.step === 'copy') ? j.total : 0, detail);
            clearTimeout(cur.poll);
            cur.poll = setTimeout(follow, 2000);
            return;
        }
        cur.stopping = 0;
        view('result');
        var cls = j.state === 'ok' ? 'bg-green-lt text-green' : 'bg-red-lt text-red';
        var word = j.state === 'ok' ? 'Done' : (j.state === 'stopped' ? 'Stopped' : 'Failed');
        $('#imp-summary').empty()
            .append($('<span class="badge border me-2">').addClass(cls).text(word))
            .append($('<span>').text(j.message || ''));
        var $w = $('#imp-warnings').empty();
        $.each(j.warnings || [], function (i, t) { $w.append($('<li>').text(t)); });
        var errs = j.errors || [];
        $('#imp-errors').toggleClass('d-none', !errs.length).text(errs.join('\n'));
        var again = j.state !== 'ok' && (j.upload_left || (j.source && j.source.kind === 'home'));
        $('#imp-again').toggleClass('d-none', !again);
    }
    function follow() {
        if (!cur.db || !$m.hasClass('show')) return;
        var db = cur.db;
        post('job', { database: db }).done(function (r) {
            if (db !== cur.db || !r.ok || !r.data.job) return;
            show(r.data.job);
            if (r.data.job.state !== 'queued' && r.data.job.state !== 'running') loadJobs();
        }).fail(function () {
            if (db === cur.db) cur.poll = setTimeout(follow, 5000);
        });
    }

    /* ---- the dialog -------------------------------------------------------- */
    $m.on('show.bs.modal', function (e) {
        var t = e.relatedTarget;
        if (!t) return;
        var db = t.getAttribute('data-bs-database');
        if (cur.xhr && db !== cur.db) return e.preventDefault();      // an upload into another database is under way
        if (cur.xhr) return;                                          // reopened during its own upload
        cur.db = db;
        cur.stopping = 0;
        cur.account = t.getAttribute('data-bs-account') || '';
        $('#imp-db, .imp-dbname').text(db);
        $('#imp-account').text(cur.account);
        $('#imp-home-opt').toggleClass('d-none', !cur.account);
        $('input[name="imp-source"][value="upload"]').prop('checked', true).trigger('change');
        $('#imp-file').val('');
        $('#imp-path').val('');
        $('#imp-empty, #imp-force').prop('checked', false);
        $('#imp-msg').text('');
        view('form');
        /* an import of this database that is running: follow it */
        post('job', { database: db }).done(function (r) {
            var j = r.ok && r.data.job;
            if (db === cur.db && j && (j.state === 'queued' || j.state === 'running')) show(j);
        });
    });
    /* leaving the page cuts an upload off (an import on the server goes on).
       Links and forms of this page ask in the dialog (#imp-leave); closing
       or reloading the tab can only get the browser's own question. */
    window.addEventListener('beforeunload', function (e) {
        if (cur.xhr) { e.preventDefault(); e.returnValue = ''; }
    });
    function askLeave(go) {
        leaving = go;
        var show = function () {
            $('#imp-leave').removeClass('d-none');
            $('#imp-leave-go, #imp-stay').prop('disabled', false);
            bootstrap.Modal.getOrCreateInstance($m[0]).show();
        };
        var $open = $('.modal.show').not($m);
        if (!$open.length) return show();
        $open.first().one('hidden.bs.modal', show);
        bootstrap.Modal.getOrCreateInstance($open[0]).hide();
    }
    window.addEventListener('click', function (e) {
        if (!cur.xhr || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download')) return;
        var u = new URL(a.href, location.href);
        if (!/^https?:$/.test(u.protocol)) return;
        if (u.origin === location.origin && u.pathname === location.pathname && u.search === location.search) return;   // only #...
        e.preventDefault();
        askLeave(function () { location.href = u.href; });
    });
    window.addEventListener('submit', function (e) {
        var f = e.target;
        if (!cur.xhr || e.defaultPrevented || (f.target && f.target !== '_self')) return;
        e.preventDefault();
        var by = e.submitter && e.submitter.form === f ? e.submitter : null;
        askLeave(function () { if (f.requestSubmit) { if (by) f.requestSubmit(by); else f.requestSubmit(); } else f.submit(); });
    });
    function goOn() {           // the upload was given up or is done: go where the admin wanted to
        var go = leaving;
        leaving = null;
        if (!go) return;
        if (!$m.hasClass('show')) return go();
        $m.one('hidden.bs.modal', go);
        bootstrap.Modal.getOrCreateInstance($m[0]).hide();
    }
    $('#imp-stay').on('click', function () {
        leaving = null;
        $('#imp-leave').addClass('d-none');
    });
    $('#imp-leave-go').on('click', function () {
        $('#imp-leave-go, #imp-stay').prop('disabled', true);
        cancelUpload().always(function () { view('form'); goOn(); });
    });
    $m.on('hidden.bs.modal', function () {
        clearTimeout(cur.poll);
        if (!cur.xhr) cur.db = '';
        leaving = null;                 // closed with the question open: Stay
        $('#imp-leave').addClass('d-none');
    });
    $('#imp-empty').on('change', function () { emptyAsk(false); });
    $('input[name="imp-source"]').on('change', function () {
        var home = $('input[name="imp-source"]:checked').val() === 'home';
        $('#imp-upload-box').toggleClass('d-none', home);
        $('#imp-home-box').toggleClass('d-none', !home);
    });

    function start(data) {
        view('run');
        progress('Starting…', 0, 0, '');
        post('start', $.extend({ database: cur.db }, data)).done(function (r) {
            if (!r.ok) {
                if (r.data && r.data.job) return show(r.data.job);
                view('form');
                $('#imp-msg').text(r.error);
                return;
            }
            loadJobs();
            show(r.data.job);
        }).fail(function (xhr) {
            view('form');
            $('#imp-msg').text('Request failed (' + xhr.status + ').');
        }).always(goOn);
    }

    /* stop an upload and throw away what arrived */
    function cancelUpload() {
        cur.cancelled = true;
        if (cur.xhr) cur.xhr.abort();
        cur.xhr = null;
        var id = cur.uploadId;
        cur.uploadId = '';
        return id ? post('drop', { id: id }) : $.Deferred().resolve().promise();
    }

    /* a file from the computer: in pieces, each sent again up to 3 times */
    function upload(file, done) {
        var id = '', offset = 0, tries = 0, t0 = Date.now();
        cur.cancelled = false;
        function next() {
            if (cur.cancelled) return;
            var fd = new FormData();
            fd.append('action', 'ajax-db-import');
            fd.append('op', 'chunk');
            fd.append('id', id);
            fd.append('offset', offset);
            fd.append('total', file.size);
            fd.append('name', file.name);
            fd.append('chunk', file.slice(offset, Math.min(offset + CHUNK, file.size)), 'chunk');
            cur.xhr = $.ajax({ url: '/', method: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' });
            cur.xhr.done(function (r) {
                if (r.data && r.data.id) id = cur.uploadId = r.data.id;
                if (!r.ok && r.data && r.data.code === 'offset') { offset = r.data.have; return next(); }
                if (!r.ok) { cur.xhr = null; view('form'); $('#imp-msg').text(r.error); return goOn(); }
                tries = 0;
                offset = r.data.have;
                var el = (Date.now() - t0) / 1000;
                progress('Uploading ' + file.name + '…', offset, file.size,
                         bytes(offset) + ' of ' + bytes(file.size) + (el > 5 && offset < file.size ? ' · about ' + secs(el * (file.size - offset) / offset) + ' left' : ''));
                if (r.data.done) { cur.xhr = null; return done(id); }
                next();
            }).fail(function (xhr) {
                if (cur.cancelled) return;
                if (++tries <= 3) return setTimeout(next, 2000 * tries);
                cur.xhr = null;
                view('form');
                $('#imp-msg').text('The upload failed (' + (xhr.status || 'no connection') + '). Try again.');
                goOn();
            });
        }
        view('run');
        $('#imp-keep').removeClass('d-none');
        $('#imp-stop').text('Cancel upload');
        progress('Uploading ' + file.name + '…', 0, file.size, '');
        next();
    }

    $('#imp-go').on('click', function () {
        $('#imp-msg').text('');
        var o = { empty: $('#imp-empty').is(':checked') ? 1 : 0, force: $('#imp-force').is(':checked') ? 1 : 0 };
        var home = $('input[name="imp-source"]:checked').val() === 'home', path = '', f = null;
        if (home) {
            path = $.trim($('#imp-path').val());
            if (!path) { $('#imp-msg').text('Give the file\'s place in the home folder.'); return; }
        } else {
            f = $('#imp-file')[0].files[0];
            if (!f) { $('#imp-msg').text('Choose a file.'); return; }
            if (!f.size) { $('#imp-msg').text(f.name + ' is empty.'); return; }
        }
        if (o.empty && !cur.emptyOk) return emptyAsk(true);      // asked in the dialog; the next click goes
        if (home) return start($.extend(o, { source: 'home', path: path }));
        upload(f, function (id) { start($.extend(o, { source: 'upload', upload: id })); });
    });

    $('#imp-stop').on('click', function () {
        if (cur.xhr) {          // still uploading: stop and throw away what arrived
            cancelUpload();
            view('form');
            leaving = null;
            return;
        }
        if (!cur.stopping) cur.stopping = Date.now();
        $(this).prop('disabled', true).text('Stopping…');
        post('stop', { database: cur.db }).done(function (r) {
            if (!r.ok) $('#imp-detail').text(r.error);
            clearTimeout(cur.poll);
            follow();
        });
    });

    $('#imp-again').on('click', function () {
        var j = cur.last;
        if (!j || !j.source) return;
        var o = { empty: j.empty ? 1 : 0, force: j.force ? 1 : 0, source: j.source.kind };
        if (j.source.kind === 'upload') o.upload = j.source.upload;
        else o.path = j.source.path;
        start(o);
    });
});
