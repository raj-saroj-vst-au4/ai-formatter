/* AI Formatter — front-end logic */
(function ($) {
    'use strict';

    var COLUMNS = [];        // confirmed template columns
    var DRAFT_COLUMNS = [];  // columns being edited in the confirm panel
    var PREVIEW = [];        // template preview grid (rows of cells)
    var RESULTS = [];        // [{ _source, status, note, data:{col:val}, thumb, file, uploadPct, readStart }]
    var MERGED = [];         // same-person consolidation: [{ data:{col:val}, conflicts:{col:[{v,src}]}, sources:[] }]

    var tickTimer = null;    // drives the live "AI reading" elapsed counter
    var activeIndex = -1;    // row currently being read by the AI

    var TEMPLATE_NAME = '';  // name of the confirmed template file (for history)
    var SESSION_COUNT = 0;   // saved sessions in history
    var MAX_SESSIONS = 5;    // cap before a wipe is required
    var CURRENT_HIST = null; // session currently shown in the history viewer
    var pendingFiles = null; // files awaiting the wipe confirmation
    var wipeModalInst = null;

    // ====================================================================
    //  AI health badge + upload limit
    // ====================================================================
    function checkHealth() {
        $.getJSON('api.php?action=health')
            .done(function (r) {
                var $b = $('#aiStatus');
                var model = r.model || 'AI';
                // Show the model the server actually serves (auto-fetched), in the
                // badge and the footer.
                $('#modelName').text(model);
                if (r.online) {
                    // Warn if the model name we *request* isn't one the server offers.
                    var warn = r.mismatch
                        ? ' <i class="bi bi-exclamation-triangle-fill" title="The server does not list the configured model name (' +
                          escapeHtml(r.configured || '') + '). Update LLM_MODEL in .env to a served name."></i>'
                        : '';
                    $b.removeClass('text-bg-secondary text-bg-danger').addClass('text-bg-success')
                      .html('<i class="bi bi-robot"></i> AI online · ' + escapeHtml(model) + warn);
                } else {
                    $b.removeClass('text-bg-secondary text-bg-success').addClass('text-bg-danger')
                      .html('<i class="bi bi-robot"></i> AI offline');
                }
                if (r.limits && r.limits.upload_max_filesize) {
                    $('#uploadLimitNote').text('Max upload: ' + r.limits.upload_max_filesize + ' per file.');
                }
            })
            .fail(function () {
                $('#aiStatus').removeClass('text-bg-secondary text-bg-success')
                    .addClass('text-bg-danger').html('<i class="bi bi-robot"></i> AI offline');
            });
    }

    // ====================================================================
    //  STEP 1 — analyze template with AI, then confirm columns
    // ====================================================================
    $('#analyzeBtn').on('click', function () {
        var file = $('#templateFile')[0].files[0];
        if (!file) { alert('Please choose a template file first.'); return; }

        $('#confirmPanel, #confirmedBox').addClass('d-none');
        $('#analyzeSpin').removeClass('d-none');
        $('#tplState').text('');
        var $btn = $(this).prop('disabled', true);

        var fd = new FormData();
        fd.append('action', 'template');
        fd.append('template', file);

        $.ajax({ url: 'api.php', method: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
            .done(function (r) {
                if (!r.ok) { showTplError(r.error); return; }
                PREVIEW = r.preview || [];
                DRAFT_COLUMNS = (r.columns || []).slice();
                TEMPLATE_NAME = r.name || '';

                var msg = (r.detected_by === 'ai')
                    ? '<i class="bi bi-robot"></i> AI detected <strong>' + r.columns.length +
                      '</strong> columns in <strong>' + escapeHtml(r.name) + '</strong>.'
                    : '<i class="bi bi-table"></i> Detected <strong>' + r.columns.length +
                      '</strong> columns (header row) in <strong>' + escapeHtml(r.name) + '</strong>.';
                $('#detectMsg').html(msg + ' Review &amp; confirm below — edit anything that looks wrong.');

                renderColEditor();
                renderPreview(PREVIEW, r.columns || []);
                $('#confirmPanel').removeClass('d-none');
            })
            .fail(function (xhr) {
                showTplError((xhr.responseJSON && xhr.responseJSON.error) || 'Request failed.');
            })
            .always(function () {
                $('#analyzeSpin').addClass('d-none');
                $btn.prop('disabled', false);
            });
    });

    function showTplError(msg) {
        $('#tplState').html('<span class="text-danger"><i class="bi bi-exclamation-triangle-fill"></i> ' +
            escapeHtml(msg) + '</span>');
    }

    // --- editable column list ------------------------------------------------
    function gatherEditor() {
        return $('#colEditor .col-input').map(function () { return $(this).val(); }).get();
    }
    function renderColEditor() {
        var $e = $('#colEditor').empty();
        DRAFT_COLUMNS.forEach(function (c, idx) {
            var $g = $('<div class="input-group input-group-sm mb-1"></div>');
            $g.append('<span class="input-group-text text-secondary" style="width:36px">' + (idx + 1) + '</span>');
            $g.append($('<input type="text" class="form-control col-input">').val(c));
            var $rm = $('<button class="btn btn-outline-danger" type="button" title="Remove column"><i class="bi bi-x-lg"></i></button>');
            $rm.on('click', function () {
                DRAFT_COLUMNS = gatherEditor();
                DRAFT_COLUMNS.splice(idx, 1);
                renderColEditor();
            });
            $g.append($rm);
            $e.append($g);
        });
    }
    $('#addColBtn').on('click', function () {
        DRAFT_COLUMNS = gatherEditor();
        DRAFT_COLUMNS.push('');
        renderColEditor();
        $('#colEditor .col-input').last().focus();
    });

    function renderPreview(rows, cols) {
        // Highlight the row that best matches the detected headers (for confirmation).
        var set = {};
        cols.forEach(function (c) { set[String(c).toLowerCase().trim()] = true; });
        var headerIdx = -1, best = 0, maxCols = 0;
        rows.forEach(function (r, i) {
            maxCols = Math.max(maxCols, r.length);
            var n = 0;
            r.forEach(function (c) { if (set[String(c).toLowerCase().trim()]) { n++; } });
            if (n > best) { best = n; headerIdx = i; }
        });

        var $t = $('#previewTable').empty();
        rows.forEach(function (r, i) {
            var $tr = $('<tr></tr>');
            if (i === headerIdx) { $tr.addClass('table-primary'); }
            $tr.append($('<td class="text-secondary" style="width:26px"></td>').text(i + 1));
            for (var c = 0; c < maxCols; c++) {
                var $td = $('<td></td>').text(r[c] != null ? r[c] : '');
                if (i === headerIdx) { $td.addClass('fw-semibold'); }
                $tr.append($td);
            }
            if (i === headerIdx) {
                $tr.children().last().after('<td class="text-primary small fst-italic">← headers</td>');
            }
            $t.append($tr);
        });
    }

    // --- confirm / edit / reset ---------------------------------------------
    $('#confirmColsBtn').on('click', function () {
        var cols = cleanCols(gatherEditor());
        if (!cols.length) { alert('Please keep at least one column.'); return; }
        COLUMNS = cols;

        $('#confirmPanel').addClass('d-none');
        $('#confirmedBox').removeClass('d-none');
        $('#confirmedMsg').text(COLUMNS.length + ' column(s) confirmed — ready for PDFs.');
        $('#tplState').html('<i class="bi bi-check-circle-fill text-success"></i> confirmed');
        renderColumnsBadges();
        $('#pdfFiles, #extractBtn').prop('disabled', false);
    });

    $('#editColsBtn').on('click', function () {
        DRAFT_COLUMNS = COLUMNS.slice();
        $('#confirmedBox').addClass('d-none');
        $('#confirmPanel').removeClass('d-none');
        renderColEditor();
        renderPreview(PREVIEW, COLUMNS);
        $('#pdfFiles, #extractBtn').prop('disabled', true);
    });

    $('#resetTplBtn').on('click', function () {
        COLUMNS = []; DRAFT_COLUMNS = []; PREVIEW = [];
        $('#confirmPanel, #confirmedBox').addClass('d-none');
        $('#templateFile').val('');
        $('#tplState').text('');
        $('#pdfFiles, #extractBtn').prop('disabled', true);
    });

    function renderColumnsBadges() {
        var $list = $('#columnsList').empty();
        COLUMNS.forEach(function (c) {
            $list.append($('<span class="badge text-bg-light border"></span>').text(c));
        });
    }

    function cleanCols(arr) {
        var out = [], seen = {};
        arr.forEach(function (c) {
            c = String(c == null ? '' : c).trim();
            if (!c) { return; }
            var k = c.toLowerCase();
            if (seen[k]) { return; }
            seen[k] = true;
            out.push(c);
        });
        return out;
    }

    // ====================================================================
    //  STEP 2 — bulk upload, processed one PDF at a time
    // ====================================================================
    $('#extractBtn').on('click', function () {
        var files = Array.prototype.slice.call($('#pdfFiles')[0].files);
        if (!files.length) { alert('Please choose at least one PDF.'); return; }
        if (!COLUMNS.length) { alert('Confirm your template columns first.'); return; }

        // History is full → a new session requires wiping everything first.
        if (SESSION_COUNT >= MAX_SESSIONS) {
            pendingFiles = files;
            $('#wipeCount').text(SESSION_COUNT);
            getWipeModal().show();
            return;
        }
        runExtraction(files);
    });

    function getWipeModal() {
        if (!wipeModalInst) { wipeModalInst = new bootstrap.Modal('#wipeModal'); }
        return wipeModalInst;
    }

    $('#wipeConfirmBtn').on('click', function () {
        var $b = $(this).prop('disabled', true);
        $.post('api.php?action=sessions_wipe').always(function () {
            $b.prop('disabled', false);
            getWipeModal().hide();
            SESSION_COUNT = 0;
            CURRENT_HIST = null;
            $('#historyDetailCard').addClass('d-none');
            updateHistoryBadge();
            refreshSessions();
            if (pendingFiles) {
                var f = pendingFiles;
                pendingFiles = null;
                runExtraction(f);
            }
        });
    });

    function runExtraction(files) {
        RESULTS = files.map(function (f) {
            return { _source: f.name, status: 'queued', note: '', data: {}, thumb: '', file: f, uploadPct: 0, readStart: 0 };
        });
        buildTable();
        $('#resultsCard').removeClass('d-none');
        $('#mergedCard').addClass('d-none');
        MERGED = [];

        var total = files.length;
        $('#progressWrap').removeClass('d-none');
        $('#extractBtn, #pdfFiles, #analyzeBtn, #templateFile, #editColsBtn, #resetTplBtn').prop('disabled', true);
        updateProgress(0, total, 0);
        startTick();

        // Strictly sequential: start the next PDF only after the current finishes.
        var i = 0;
        function next() {
            if (i >= total) { finishProcessing(total); return; }
            updateProgress(i, total, i);
            processOne(i).always(function () {
                i++;
                updateProgress(i, total, i);
                next();
            });
        }
        next();
    }

    // XMLHttpRequest gives a REAL upload-progress percentage.
    function processOne(i) {
        var item = RESULTS[i];
        var dfd = $.Deferred();

        item.status = 'uploading';
        item.uploadPct = 0;
        updateRow(i);
        updateFileUI(i);

        var fd = new FormData();
        fd.append('action', 'process');
        fd.append('columns', JSON.stringify(COLUMNS));
        fd.append('pdf', item.file);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'api.php', true);

        xhr.upload.onprogress = function (e) {
            if (e.lengthComputable) {
                item.uploadPct = Math.round(e.loaded / e.total * 100);
                if (item.uploadPct < 100) { item.status = 'uploading'; }
                updateRow(i);
                updateFileUI(i);
            }
        };
        xhr.upload.onload = function () {
            // Upload finished; the server is now rendering + reading the PDF with AI.
            item.status = 'reading';
            item.readStart = Date.now();
            activeIndex = i;
            updateRow(i);
            updateFileUI(i);
        };
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) { return; }
            var r = null;
            try { r = JSON.parse(xhr.responseText); } catch (e) { /* ignore */ }
            if (xhr.status >= 200 && xhr.status < 300 && r && r.ok) {
                item.data = r.row || {};
                item.note = r.note || '';
                item.thumb = r.thumb || '';
                item.status = r.note ? 'warn' : 'done';
            } else {
                item.status = 'error';
                item.note = (r && r.error) || ('HTTP ' + xhr.status);
            }
            if (activeIndex === i) { activeIndex = -1; }
            updateRow(i);
            dfd.resolve();
        };
        xhr.send(fd);
        return dfd.promise();
    }

    function finishProcessing(total) {
        stopTick();
        $('#progressLabel').text('All ' + total + ' file(s) processed');
        $('#fileBarWrap').addClass('d-none');
        $('#extractBtn, #pdfFiles, #analyzeBtn, #templateFile, #editColsBtn, #resetTplBtn').prop('disabled', false);
        detectDuplicates();
        buildMerge();
        autoSaveSession();
    }

    // --- duplicate detection -------------------------------------------------
    function colTokens(c) { return String(c).toLowerCase().split(/[^a-z0-9]+/); }

    function pickIdentityColumn() {
        var prefs = ['email', 'id', 'name'];
        for (var p = 0; p < prefs.length; p++) {
            for (var c = 0; c < COLUMNS.length; c++) {
                if (colTokens(COLUMNS[c]).indexOf(prefs[p]) >= 0) { return COLUMNS[c]; }
            }
        }
        return COLUMNS[0] || null;
    }

    function detectDuplicates() {
        var $w = $('#dupWarning').addClass('d-none').empty();
        $('#resultsTable tbody tr').removeClass('table-warning');

        var key = pickIdentityColumn();
        var byKey = {}, byFile = {}, dupRows = {}, msgs = [];

        RESULTS.forEach(function (item, i) {
            if (key) {
                var v = String(item.data[key] != null ? item.data[key] : '').trim().toLowerCase();
                if (v) { (byKey[v] = byKey[v] || []).push(i); }
            }
            var f = String(item._source).trim().toLowerCase();
            (byFile[f] = byFile[f] || []).push(i);
        });

        Object.keys(byKey).forEach(function (k) {
            if (byKey[k].length > 1) {
                byKey[k].forEach(function (i) { dupRows[i] = true; });
                msgs.push('<strong>' + escapeHtml(RESULTS[byKey[k][0]].data[key]) + '</strong> (same ' +
                    escapeHtml(key) + ') in ' + byKey[k].length + ' files: ' +
                    byKey[k].map(function (i) { return escapeHtml(RESULTS[i]._source); }).join(', '));
            }
        });
        Object.keys(byFile).forEach(function (k) {
            if (byFile[k].length > 1) {
                byFile[k].forEach(function (i) { dupRows[i] = true; });
                msgs.push('file <strong>' + escapeHtml(RESULTS[byFile[k][0]]._source) + '</strong> uploaded ' +
                    byFile[k].length + ' times');
            }
        });

        Object.keys(dupRows).forEach(function (i) { $('#row-' + i).addClass('table-warning'); });

        if (msgs.length) {
            $w.html('<i class="bi bi-exclamation-triangle-fill"></i> <strong>Possible duplicates detected</strong> ' +
                '(highlighted below — review before downloading):<ul class="mb-0 mt-1">' +
                msgs.map(function (m) { return '<li>' + m + '</li>'; }).join('') + '</ul>')
                .removeClass('d-none');
        }
    }

    // --- same-person consolidation ------------------------------------------
    // When one person appears in several PDFs, build a single row that takes the
    // most complete value per column and flags any column where the files
    // disagreed (so it can be reviewed rather than silently chosen).
    function normIdent(s) {
        return String(s == null ? '' : s).trim().toLowerCase().replace(/\s+/g, ' ');
    }

    // A stable identity for grouping: Email > ID > Name (first such column).
    function identityKey(item) {
        var prefs = ['email', 'id', 'name'];
        for (var p = 0; p < prefs.length; p++) {
            for (var c = 0; c < COLUMNS.length; c++) {
                if (colTokens(COLUMNS[c]).indexOf(prefs[p]) >= 0) {
                    var v = normIdent(item.data[COLUMNS[c]]);
                    if (v) { return prefs[p] + ':' + v; }
                }
            }
        }
        return '';   // no identity value → not mergeable
    }

    function buildMerge() {
        MERGED = [];
        $('#mergedCard').addClass('d-none');

        var groups = {};
        RESULTS.forEach(function (item, i) {
            if (item.status === 'error') { return; }
            var key = identityKey(item);
            if (key) { (groups[key] = groups[key] || []).push(i); }
        });

        var people = 0, files = 0;
        Object.keys(groups).forEach(function (k) {
            var idxs = groups[k];
            if (idxs.length < 2) { return; }     // only consolidate true multi-file people
            people++; files += idxs.length;

            var merged = { data: {}, conflicts: {}, sources: idxs.map(function (i) { return RESULTS[i]._source; }) };
            COLUMNS.forEach(function (col) {
                var seen = [];
                idxs.forEach(function (i) {
                    var v = String(RESULTS[i].data[col] != null ? RESULTS[i].data[col] : '').trim();
                    if (v) { seen.push({ v: v, src: RESULTS[i]._source }); }
                });
                var distinct = [];
                seen.forEach(function (o) {
                    if (!distinct.some(function (d) { return d.v.toLowerCase() === o.v.toLowerCase(); })) { distinct.push(o); }
                });
                // Keep the most complete (longest) value; flag if they disagreed.
                var best = '';
                seen.forEach(function (o) { if (o.v.length > best.length) { best = o.v; } });
                merged.data[col] = best;
                if (distinct.length > 1) { merged.conflicts[col] = distinct; }
            });
            MERGED.push(merged);
        });

        if (!MERGED.length) { return; }
        renderMerged();
        $('#mergedSummary').text('— ' + people + (people === 1 ? ' person' : ' people') +
            ' consolidated from ' + files + ' files');
        $('#mergedCard').removeClass('d-none');
    }

    function renderMerged() {
        var $head = $('#mergedTable thead').empty();
        var $tr = $('<tr></tr>');
        $tr.append('<th style="width:34px">#</th>');
        $tr.append('<th style="min-width:150px">Source Files</th>');
        COLUMNS.forEach(function (c) { $tr.append($('<th></th>').text(c)); });
        $head.append($tr);

        var $body = $('#mergedTable tbody').empty();
        MERGED.forEach(function (m, i) {
            var $r = $('<tr></tr>').attr('id', 'merged-' + i);
            $r.append($('<td class="text-secondary small"></td>').text(i + 1));
            $r.append($('<td class="small text-secondary text-truncate" style="max-width:160px"></td>')
                .text(m.sources.join(', ')).attr('title', m.sources.join('\n')));
            COLUMNS.forEach(function (col) {
                var $td = $('<td contenteditable="true" class="editable"></td>')
                    .attr('data-col', col).text(m.data[col] || '');
                if (m.conflicts[col]) {
                    var tip = m.conflicts[col].map(function (d) { return '• ' + d.v + '  (' + d.src + ')'; }).join('\n');
                    $td.addClass('table-warning').attr('title', 'Files disagreed:\n' + tip);
                }
                $r.append($td);
            });
            $body.append($r);
        });

        $('#mergedTable tbody').off('input.mcell').on('input.mcell', 'td.editable', function () {
            var $td = $(this);
            var i = parseInt($td.closest('tr').attr('id').replace('merged-', ''), 10);
            MERGED[i].data[$td.attr('data-col')] = $td.text().trim();
        });
    }

    function mergedRowsForDownload() {
        return MERGED.map(function (m) {
            var o = { _source: m.sources.join(', ') };
            COLUMNS.forEach(function (c) { o[c] = m.data[c] != null ? m.data[c] : ''; });
            return o;
        });
    }
    $('#mergedDownloadXlsx').on('click', function () {
        if (!MERGED.length) { return; }
        submitDownload(COLUMNS, mergedRowsForDownload(), 'xlsx', 'merged', $('#mergedIncludeSource').is(':checked'));
    });
    $('#mergedDownloadCsv').on('click', function () {
        if (!MERGED.length) { return; }
        submitDownload(COLUMNS, mergedRowsForDownload(), 'csv', 'merged', $('#mergedIncludeSource').is(':checked'));
    });

    // --- session history -----------------------------------------------------
    function autoSaveSession() {
        var rows = RESULTS.map(function (item) {
            var o = { _source: item._source };
            COLUMNS.forEach(function (c) { o[c] = item.data[c] != null ? item.data[c] : ''; });
            return o;
        });
        $.ajax({
            url: 'api.php', method: 'POST', dataType: 'json',
            data: {
                action: 'session_save',
                template_name: TEMPLATE_NAME || '',
                columns: JSON.stringify(COLUMNS),
                rows: JSON.stringify(rows)
            }
        }).done(function (r) {
            if (r.ok) {
                SESSION_COUNT = r.count;
                MAX_SESSIONS = r.max || MAX_SESSIONS;
                updateHistoryBadge();
                refreshSessions();
            }
        });
    }

    function refreshSessions() {
        $.getJSON('api.php?action=sessions_list').done(function (r) {
            if (!r.ok) { return; }
            SESSION_COUNT = r.count;
            MAX_SESSIONS = r.max || MAX_SESSIONS;
            updateHistoryBadge();
            renderHistory(r.sessions);
        });
    }

    function updateHistoryBadge() {
        $('#historyBadge').text(SESSION_COUNT + '/' + MAX_SESSIONS)
            .removeClass('text-bg-secondary text-bg-danger')
            .addClass(SESSION_COUNT >= MAX_SESSIONS ? 'text-bg-danger' : 'text-bg-secondary');
        $('#historyCountText').text(SESSION_COUNT + ' of ' + MAX_SESSIONS + ' slots used' +
            (SESSION_COUNT >= MAX_SESSIONS ? ' — the next extraction will require clearing history.' : ''));
    }

    function renderHistory(sessions) {
        var $body = $('#historyTable tbody').empty();
        if (!sessions || !sessions.length) {
            $('#historyTable').addClass('d-none');
            $('#historyEmpty').removeClass('d-none');
            return;
        }
        $('#historyEmpty').addClass('d-none');
        $('#historyTable').removeClass('d-none');
        sessions.forEach(function (s) {
            var $tr = $('<tr></tr>');
            $tr.append($('<td class="text-secondary"></td>').text('#' + s.id));
            $tr.append($('<td></td>').text(s.created_at));
            $tr.append($('<td></td>').text(s.template_name || '—'));
            $tr.append($('<td class="text-center"></td>').text(s.file_count));
            $tr.append($('<td class="text-center"></td>').text(s.column_count));
            var $act = $('<td class="text-end text-nowrap"></td>');
            $('<button class="btn btn-sm btn-outline-primary me-1"><i class="bi bi-eye"></i> View</button>')
                .on('click', function () { viewSession(s.id); }).appendTo($act);
            $('<button class="btn btn-sm btn-outline-success" title="Download Excel"><i class="bi bi-file-earmark-excel"></i></button>')
                .on('click', function () { downloadSession(s.id, 'xlsx'); }).appendTo($act);
            $tr.append($act);
            $body.append($tr);
        });
    }

    function viewSession(id) {
        $.getJSON('api.php?action=session_get&id=' + id).done(function (r) {
            if (!r.ok) { return; }
            CURRENT_HIST = r.session;
            $('#historyDetailTitle').html('Session #' + r.session.id +
                ' <span class="text-secondary small fw-normal">' + escapeHtml(r.session.created_at) +
                ' · ' + escapeHtml(r.session.template_name || '') + '</span>');
            renderHistoryDetail(r.session);
            $('#historyDetailCard').removeClass('d-none');
            $('#historyDetailCard')[0].scrollIntoView({ behavior: 'smooth' });
        });
    }

    function renderHistoryDetail(s) {
        var $head = $('#historyDetailTable thead').empty();
        var $tr = $('<tr></tr>');
        $tr.append('<th style="width:34px">#</th>');
        $tr.append('<th>Source File</th>');
        s.columns.forEach(function (c) { $tr.append($('<th></th>').text(c)); });
        $head.append($tr);

        var $body = $('#historyDetailTable tbody').empty();
        s.rows.forEach(function (row, i) {
            var $r = $('<tr></tr>');
            $r.append($('<td class="text-secondary small"></td>').text(i + 1));
            $r.append($('<td></td>').text(row._source || ''));
            s.columns.forEach(function (c) { $r.append($('<td></td>').text(row[c] != null ? row[c] : '')); });
            $body.append($r);
        });
    }

    function downloadSession(id, format) {
        if (CURRENT_HIST && CURRENT_HIST.id === id) {
            submitDownload(CURRENT_HIST.columns, CURRENT_HIST.rows, format, 'session_' + id, true);
        } else {
            $.getJSON('api.php?action=session_get&id=' + id).done(function (r) {
                if (r.ok) { submitDownload(r.session.columns, r.session.rows, format, 'session_' + id, true); }
            });
        }
    }

    $('#histDownloadXlsx').on('click', function () {
        if (CURRENT_HIST) { submitDownload(CURRENT_HIST.columns, CURRENT_HIST.rows, 'xlsx', 'session_' + CURRENT_HIST.id, true); }
    });
    $('#histDownloadCsv').on('click', function () {
        if (CURRENT_HIST) { submitDownload(CURRENT_HIST.columns, CURRENT_HIST.rows, 'csv', 'session_' + CURRENT_HIST.id, true); }
    });

    $('#wipeAllBtn').on('click', function () {
        if (!SESSION_COUNT) { alert('History is already empty.'); return; }
        if (!confirm('Delete ALL ' + SESSION_COUNT + ' saved session(s) and their files? This cannot be undone.')) { return; }
        $.post('api.php?action=sessions_wipe').always(function () {
            CURRENT_HIST = null;
            $('#historyDetailCard').addClass('d-none');
            refreshSessions();
        });
    });

    $('#tab-history-btn').on('shown.bs.tab', refreshSessions);

    // Live ticker: refreshes the elapsed time shown for the file the AI is reading.
    function startTick() {
        if (tickTimer) { return; }
        tickTimer = setInterval(function () {
            if (activeIndex >= 0) {
                updateRow(activeIndex);
                updateFileUI(activeIndex);
            }
        }, 200);
    }
    function stopTick() {
        if (tickTimer) { clearInterval(tickTimer); tickTimer = null; }
    }

    // Overall bar: REAL — files fully completed out of the total.
    function updateProgress(done, total, current) {
        var pct = total ? Math.round(done / total * 100) : 0;
        $('#progressBar').css('width', pct + '%').text(pct + '%');
        $('#progressCount').text(done + ' / ' + total + ' files');
        if (done < total) {
            $('#progressLabel').text('Processing file ' + (current + 1) + ' of ' + total + '…');
        } else {
            $('#progressLabel').text('Done');
        }
    }

    // Per-file area: REAL upload % while uploading; honest elapsed timer while reading.
    function updateFileUI(i) {
        var item = RESULTS[i];
        if (!item) { return; }
        $('#fileBarWrap').removeClass('d-none');
        if (item.status === 'uploading') {
            $('#fileBarTrack').show();
            $('#fileBar').css('width', item.uploadPct + '%');
            $('#fileBarLabel').html('Uploading ' + escapeHtml(item._source));
            $('#fileBarRight').text(item.uploadPct + '%');
        } else if (item.status === 'reading') {
            // No fake bar — the AI step has no knowable %, so show a live timer.
            $('#fileBarTrack').hide();
            $('#fileBarLabel').html('<span class="spinner-border spinner-border-sm"></span> AI reading ' +
                escapeHtml(item._source) + '…');
            $('#fileBarRight').text(elapsed(item.readStart));
        }
    }

    function elapsed(startMs) {
        if (!startMs) { return ''; }
        return ((Date.now() - startMs) / 1000).toFixed(1) + 's';
    }

    // ====================================================================
    //  Results table (with PDF preview thumbnails)
    // ====================================================================
    function buildTable() {
        var $head = $('#resultsTable thead').empty();
        var $tr = $('<tr></tr>');
        $tr.append('<th style="width:34px">#</th>');
        $tr.append('<th style="min-width:120px">Status</th>');
        $tr.append('<th style="width:70px" class="text-center">Preview</th>');
        $tr.append('<th style="min-width:150px">Source File</th>');
        COLUMNS.forEach(function (c) { $tr.append($('<th></th>').text(c)); });
        $head.append($tr);

        var $body = $('#resultsTable tbody').empty();
        RESULTS.forEach(function (item, i) {
            var $row = $('<tr></tr>').attr('id', 'row-' + i);
            $row.append($('<td class="text-secondary small"></td>').text(i + 1));
            $row.append($('<td class="status-cell"></td>'));
            $row.append($('<td class="preview-cell text-center"></td>'));
            $row.append($('<td class="source-cell text-truncate" style="max-width:200px"></td>')
                .text(item._source).attr('title', item._source));
            COLUMNS.forEach(function (c) {
                $row.append($('<td contenteditable="true" class="editable"></td>').attr('data-col', c));
            });
            $body.append($row);
        });

        $('#resultsTable tbody').off('input.cell').on('input.cell', 'td.editable', function () {
            var $td = $(this);
            var i = parseInt($td.closest('tr').attr('id').replace('row-', ''), 10);
            RESULTS[i].data[$td.attr('data-col')] = $td.text();
        });
        $('#resultsTable tbody').off('click.preview').on('click.preview', '.preview-cell', function () {
            var i = parseInt($(this).closest('tr').attr('id').replace('row-', ''), 10);
            openPreview(i);
        });
    }

    function updateRow(i) {
        var item = RESULTS[i];
        var $row = $('#row-' + i);
        if (!$row.length) { return; }

        var s = item.status, html;
        if (s === 'queued')         html = '<span class="badge text-bg-light border">queued</span>';
        else if (s === 'uploading') html = '<span class="badge text-bg-info">uploading ' + (item.uploadPct || 0) + '%</span>';
        else if (s === 'reading')   html = '<span class="badge text-bg-primary"><span class="spinner-border spinner-border-sm"></span> AI reading ' + elapsed(item.readStart) + '</span>';
        else if (s === 'done')      html = '<span class="badge text-bg-success"><i class="bi bi-check-lg"></i> done</span>';
        else if (s === 'warn')      html = '<span class="badge text-bg-warning" title="' + escapeHtml(item.note) + '"><i class="bi bi-exclamation-triangle"></i> no text</span>';
        else                        html = '<span class="badge text-bg-danger" title="' + escapeHtml(item.note) + '"><i class="bi bi-x-lg"></i> error</span>';
        $row.find('.status-cell').html(html);

        var $pv = $row.find('.preview-cell');
        if (item.thumb) {
            if (!$pv.find('img').length) {
                $pv.html('<img class="pdf-thumb" src="' + item.thumb + '" alt="preview" title="Click to view full PDF">');
            }
        } else if (s === 'queued' || s === 'uploading' || s === 'reading') {
            if (!$pv.find('.spinner-border, .bi-hourglass-split').length) {
                $pv.html('<span class="text-secondary"><i class="bi bi-hourglass-split"></i></span>');
            }
        } else {
            $pv.html('<span class="text-secondary" title="Click to view PDF"><i class="bi bi-file-earmark-pdf fs-5"></i></span>');
        }

        $row.find('td.editable').each(function () {
            var col = $(this).attr('data-col');
            $(this).text(item.data[col] != null ? item.data[col] : '');
        });
    }

    // --- PDF preview modal ---------------------------------------------------
    var previewModal = null;
    function openPreview(i) {
        var item = RESULTS[i];
        if (!item) { return; }
        if (!item.url) { item.url = URL.createObjectURL(item.file); }

        $('#pvTitle').text(item._source);
        $('#pvFrame').attr('src', item.url);

        var $fields = $('#pvFields').empty();
        if (item.status === 'queued' || item.status === 'uploading' || item.status === 'reading') {
            $fields.html('<div class="text-secondary"><span class="spinner-border spinner-border-sm"></span> Still extracting…</div>');
        } else {
            if (item.note) {
                $fields.append($('<div class="alert alert-warning py-2 px-3 small"></div>').text(item.note));
            }
            COLUMNS.forEach(function (col) {
                var val = item.data[col] != null ? item.data[col] : '';
                var $g = $('<div class="mb-2"></div>');
                $g.append($('<label class="form-label mb-0 fw-semibold small"></label>').text(col));
                var $inp = $('<input type="text" class="form-control form-control-sm">').val(val).attr('data-col', col);
                $inp.on('input', function () {
                    var c = $(this).attr('data-col');
                    RESULTS[i].data[c] = $(this).val();
                    $('#row-' + i + ' td.editable').filter(function () {
                        return $(this).attr('data-col') === c;
                    }).text($(this).val());
                });
                $g.append($inp);
                $fields.append($g);
            });
        }

        if (!previewModal) { previewModal = new bootstrap.Modal('#previewModal'); }
        previewModal.show();
    }

    // ====================================================================
    //  STEP 3 — downloads
    // ====================================================================
    function submitDownload(columns, rows, format, filename, includeSource) {
        $('#dlColumns').val(JSON.stringify(columns));
        $('#dlRows').val(JSON.stringify(rows));
        $('#dlFormat').val(format);
        $('#dlIncludeSource').val(includeSource ? '1' : '0');
        $('#dlFilename').val(filename || 'extracted');
        $('#downloadForm')[0].submit();
    }
    function triggerDownload(format) {
        if (!RESULTS.length) { alert('Nothing to download yet.'); return; }
        var rows = RESULTS.map(function (item) {
            var o = { _source: item._source };
            COLUMNS.forEach(function (c) { o[c] = item.data[c] != null ? item.data[c] : ''; });
            return o;
        });
        submitDownload(COLUMNS, rows, format, 'extracted', $('#includeSource').is(':checked'));
    }
    $('#downloadXlsx').on('click', function () { triggerDownload('xlsx'); });
    $('#downloadCsv').on('click', function () { triggerDownload('csv'); });

    // ====================================================================
    //  utils
    // ====================================================================
    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
        });
    }

    checkHealth();
    setInterval(checkHealth, 60000);
    refreshSessions();

})(jQuery);
