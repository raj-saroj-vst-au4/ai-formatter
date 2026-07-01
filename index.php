<?php require_once __DIR__ . '/config.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>AI Formatter — PDF → Excel</title>
    <link rel="stylesheet" href="assets/vendor/bootstrap.min.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: '1' ?>">
</head>
<body class="bg-body-tertiary">

<nav class="navbar navbar-expand bg-primary" data-bs-theme="dark">
    <div class="container">
        <span class="navbar-brand fw-semibold">
            <i class="bi bi-filetype-pdf"></i> AI&nbsp;Formatter
        </span>
        <span class="navbar-text small">
            <span id="aiStatus" class="badge text-bg-secondary">
                <i class="bi bi-robot"></i> checking AI…
            </span>
        </span>
    </div>
</nav>

<div class="container py-4" style="max-width: 1100px;">

    <p class="text-secondary mb-3">
        Upload a <strong>template</strong> (CSV / Excel), then bulk-upload <strong>PDFs</strong>.
        The AI reads each PDF and fills one row per file in your template format. Review, edit if
        needed, and download.
    </p>

    <!-- Tabs -->
    <ul class="nav nav-tabs mb-4" id="mainTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-new-btn" data-bs-toggle="tab" data-bs-target="#tab-new"
                    type="button" role="tab"><i class="bi bi-magic"></i> New Extraction</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-history-btn" data-bs-toggle="tab" data-bs-target="#tab-history"
                    type="button" role="tab">
                <i class="bi bi-clock-history"></i> History
                <span id="historyBadge" class="badge rounded-pill text-bg-secondary ms-1">0/5</span>
            </button>
        </li>
    </ul>

    <div class="tab-content">
    <div class="tab-pane fade show active" id="tab-new" role="tabpanel">

    <!-- STEP 1 — template -->
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white d-flex align-items-center">
            <span class="step-badge">1</span>
            <strong class="ms-2">Upload template (CSV / Excel)</strong>
            <span id="tplState" class="ms-auto small text-secondary"></span>
        </div>
        <div class="card-body">
            <div class="row g-2 align-items-center">
                <div class="col-sm">
                    <input class="form-control" type="file" id="templateFile"
                           accept=".csv,.txt,.xlsx,.xls,.ods">
                </div>
                <div class="col-sm-auto">
                    <button class="btn btn-primary" id="analyzeBtn">
                        <i class="bi bi-robot"></i> Analyze with AI
                    </button>
                </div>
            </div>
            <div class="form-text">
                The AI reads your template (headers may be on row 1 or row 2) and detects the fields.
                You'll review and confirm them before continuing.
            </div>

            <div id="analyzeSpin" class="mt-3 d-none text-secondary small">
                <span class="spinner-border spinner-border-sm"></span> Analyzing template with AI…
            </div>

            <!-- Confirmation panel: review the AI-detected columns before continuing -->
            <div id="confirmPanel" class="mt-3 d-none">
                <div class="alert alert-info py-2 px-3 small mb-3" id="detectMsg"></div>
                <div class="row g-3">
                    <div class="col-lg-6">
                        <div class="small fw-semibold mb-1">
                            Columns to extract
                            <span class="text-secondary fw-normal">— edit text, remove, or add</span>
                        </div>
                        <div id="colEditor"></div>
                        <button class="btn btn-sm btn-outline-secondary mt-2" id="addColBtn">
                            <i class="bi bi-plus-lg"></i> Add column
                        </button>
                    </div>
                    <div class="col-lg-6">
                        <div class="small fw-semibold mb-1">Template preview</div>
                        <div class="border rounded" style="max-height:260px;overflow:auto;">
                            <table class="table table-sm table-bordered mb-0 small" id="previewTable"></table>
                        </div>
                    </div>
                </div>
                <div class="mt-3 d-flex gap-2">
                    <button class="btn btn-success" id="confirmColsBtn">
                        <i class="bi bi-check2-circle"></i> Confirm columns &amp; continue
                    </button>
                    <button class="btn btn-outline-secondary" id="resetTplBtn">Start over</button>
                </div>
            </div>

            <!-- Confirmed state -->
            <div id="confirmedBox" class="mt-3 d-none">
                <span class="text-success">
                    <i class="bi bi-check-circle-fill"></i> <span id="confirmedMsg"></span>
                </span>
                <button class="btn btn-sm btn-link p-0 ms-2 align-baseline" id="editColsBtn">edit columns</button>
                <div id="columnsList" class="d-flex flex-wrap gap-1 mt-2"></div>
            </div>
        </div>
    </div>

    <!-- STEP 2 — PDFs -->
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white d-flex align-items-center">
            <span class="step-badge">2</span>
            <strong class="ms-2">Upload PDFs &amp; extract</strong>
        </div>
        <div class="card-body">
            <div class="row g-2 align-items-center">
                <div class="col-sm">
                    <input class="form-control" type="file" id="pdfFiles" accept="application/pdf,.pdf" multiple disabled>
                </div>
                <div class="col-sm-auto">
                    <button class="btn btn-success" id="extractBtn" disabled>
                        <i class="bi bi-stars"></i> Extract data
                    </button>
                </div>
            </div>
            <div class="form-text">
                Select one or many PDFs (bulk). Each becomes one row, processed one at a time.
                <span id="uploadLimitNote" class="text-secondary"></span>
            </div>

            <div id="progressWrap" class="mt-3 d-none">
                <!-- Overall progress: REAL — number of files fully completed / total -->
                <div class="d-flex justify-content-between small mb-1">
                    <span id="progressLabel">Processing…</span>
                    <span id="progressCount"></span>
                </div>
                <div class="progress mb-2" role="progressbar" style="height:22px;">
                    <div id="progressBar" class="progress-bar bg-success fw-semibold" style="width:0%">0%</div>
                </div>
                <!-- Per-file: REAL upload % while uploading; honest elapsed timer while the AI reads -->
                <div id="fileBarWrap" class="d-none small">
                    <div class="d-flex justify-content-between mb-1 text-secondary">
                        <span id="fileBarLabel">Uploading…</span>
                        <span id="fileBarRight"></span>
                    </div>
                    <div class="progress" id="fileBarTrack" role="progressbar" style="height:8px;">
                        <div id="fileBar" class="progress-bar bg-info" style="width:0%"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- STEP 3 — results -->
    <div class="card shadow-sm mb-4 d-none" id="resultsCard">
        <div class="card-header bg-white d-flex align-items-center flex-wrap gap-2">
            <span class="step-badge">3</span>
            <strong class="ms-2">Review &amp; download</strong>
            <div class="ms-auto d-flex align-items-center gap-2">
                <div class="form-check form-switch m-0">
                    <input class="form-check-input" type="checkbox" id="includeSource" checked>
                    <label class="form-check-label small" for="includeSource">Source filename column</label>
                </div>
                <button class="btn btn-sm btn-outline-success" id="downloadXlsx">
                    <i class="bi bi-file-earmark-excel"></i> Excel
                </button>
                <button class="btn btn-sm btn-outline-secondary" id="downloadCsv">
                    <i class="bi bi-filetype-csv"></i> CSV
                </button>
            </div>
        </div>
        <div class="card-body p-0">
            <div id="dupWarning" class="alert alert-warning rounded-0 border-0 border-bottom mb-0 py-2 px-3 small d-none"></div>
            <div class="small text-secondary px-3 pt-2">
                Cells are editable — click to correct any value before downloading.
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered table-hover align-middle mb-0" id="resultsTable">
                    <thead class="table-light"></thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- STEP 3.5 — same-person consolidation (shown only when one person spans several PDFs) -->
    <div class="card shadow-sm mb-4 d-none" id="mergedCard">
        <div class="card-header bg-white d-flex align-items-center flex-wrap gap-2">
            <i class="bi bi-people-fill text-warning fs-5"></i>
            <strong>Same-person consolidation</strong>
            <span id="mergedSummary" class="small text-secondary"></span>
            <div class="ms-auto d-flex align-items-center gap-2">
                <div class="form-check form-switch m-0">
                    <input class="form-check-input" type="checkbox" id="mergedIncludeSource" checked>
                    <label class="form-check-label small" for="mergedIncludeSource">Source files column</label>
                </div>
                <button class="btn btn-sm btn-outline-success" id="mergedDownloadXlsx">
                    <i class="bi bi-file-earmark-excel"></i> Excel
                </button>
                <button class="btn btn-sm btn-outline-secondary" id="mergedDownloadCsv">
                    <i class="bi bi-filetype-csv"></i> CSV
                </button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="alert alert-info rounded-0 border-0 border-bottom mb-0 py-2 px-3 small">
                One row per person, built from all of their files. Cells where the files
                <strong>disagreed</strong> are highlighted in <span class="badge text-bg-warning">yellow</span> —
                hover to see each value and which file it came from. Edit any cell before downloading.
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered table-hover align-middle mb-0" id="mergedTable">
                    <thead class="table-light"></thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>

    </div><!-- /#tab-new -->

    <!-- HISTORY TAB -->
    <div class="tab-pane fade" id="tab-history" role="tabpanel">
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white d-flex align-items-center flex-wrap gap-2">
                <strong><i class="bi bi-clock-history"></i> Saved sessions</strong>
                <span id="historyCountText" class="text-secondary small"></span>
                <button class="btn btn-sm btn-outline-danger ms-auto" id="wipeAllBtn">
                    <i class="bi bi-trash"></i> Delete all history
                </button>
            </div>
            <div class="card-body">
                <div id="historyEmpty" class="text-secondary small">No saved sessions yet.</div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 d-none" id="historyTable">
                        <thead class="table-light">
                            <tr>
                                <th style="width:50px">#</th>
                                <th>Saved at</th>
                                <th>Template</th>
                                <th class="text-center">Files</th>
                                <th class="text-center">Columns</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Viewer for a selected past session -->
        <div class="card shadow-sm mb-4 d-none" id="historyDetailCard">
            <div class="card-header bg-white d-flex align-items-center flex-wrap gap-2">
                <strong id="historyDetailTitle">Session</strong>
                <div class="ms-auto d-flex gap-2">
                    <button class="btn btn-sm btn-outline-success" id="histDownloadXlsx">
                        <i class="bi bi-file-earmark-excel"></i> Excel
                    </button>
                    <button class="btn btn-sm btn-outline-secondary" id="histDownloadCsv">
                        <i class="bi bi-filetype-csv"></i> CSV
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0" id="historyDetailTable">
                        <thead class="table-light"></thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div><!-- /#tab-history -->
    </div><!-- /.tab-content -->

    <p class="text-center text-secondary small mt-4">
        Model: <code id="modelName"><?= htmlspecialchars(LLM_MODEL) ?></code> ·
        Text extraction via <code>pdftotext</code> · Spreadsheets via PhpSpreadsheet
        <br>
        <span class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i>
            AI may make mistakes — please review the extracted data. Human intervention is needed.</span>
        <br>
        <span class="fw-semibold">Currently Under development by Raj</span>
    </p>
</div>

<!-- Wipe warning modal: shown before a 6th session would be created -->
<div class="modal fade" id="wipeModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger text-white py-2">
                <h6 class="modal-title mb-0"><i class="bi bi-exclamation-octagon-fill"></i> Session limit reached</h6>
            </div>
            <div class="modal-body">
                <p class="mb-2">
                    You already have <strong id="wipeCount">5</strong> saved sessions — the maximum
                    (<strong><?= (int) MAX_SESSIONS ?></strong>).
                </p>
                <p class="mb-2 text-danger fw-semibold">
                    Starting a new extraction will permanently delete <u>all</u> previous sessions and
                    their saved files. This cannot be undone.
                </p>
                <p class="mb-0 small text-secondary">Download anything you still need from the History tab first.</p>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="wipeCancelBtn">Cancel</button>
                <button type="button" class="btn btn-danger" id="wipeConfirmBtn">
                    <i class="bi bi-trash"></i> Delete all &amp; start new
                </button>
            </div>
        </div>
    </div>
</div>

<!-- PDF preview modal: full PDF on the left, its extracted row on the right -->
<div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title mb-0">
                    <i class="bi bi-filetype-pdf text-danger"></i> <span id="pvTitle"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-lg-7">
                        <iframe id="pvFrame" class="w-100 border rounded" style="height:72vh;" title="PDF preview"></iframe>
                    </div>
                    <div class="col-lg-5">
                        <div class="small text-secondary mb-2">
                            <i class="bi bi-pencil-square"></i> Data extracted from this PDF (editable):
                        </div>
                        <div id="pvFields"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Hidden form used to trigger native file downloads -->
<form id="downloadForm" method="post" action="api.php" target="_blank" class="d-none">
    <input type="hidden" name="action" value="download">
    <input type="hidden" name="columns" id="dlColumns">
    <input type="hidden" name="rows" id="dlRows">
    <input type="hidden" name="format" id="dlFormat">
    <input type="hidden" name="include_source" id="dlIncludeSource">
    <input type="hidden" name="filename" id="dlFilename" value="extracted">
</form>

<script src="assets/vendor/jquery.min.js"></script>
<script src="assets/vendor/bootstrap.bundle.min.js"></script>
<script src="assets/app.js?v=<?= @filemtime(__DIR__ . '/assets/app.js') ?: '1' ?>"></script>
</body>
</html>
