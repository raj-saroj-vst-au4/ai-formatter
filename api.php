<?php
/**
 * AI Formatter – API router.
 * Actions: health | template | process | download
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/helpers.php';
require_once __DIR__ . '/src/db.php';

ini_set('memory_limit', '512M');
set_time_limit(LLM_TIMEOUT + 60);

$action = $_REQUEST['action'] ?? '';

try {
    switch ($action) {

        // --- AI connectivity check ------------------------------------------
        case 'health':
            // Ask the server what it is actually serving rather than echoing the
            // configured name (which may be a stale alias).
            $m = resolve_served_model();
            json_out([
                'ok'         => true,
                'online'     => $m['online'],
                'model'      => $m['model'],        // the model the server really runs
                'configured' => $m['configured'],   // what we request (LLM_MODEL)
                'mismatch'   => $m['mismatch'],      // requested name not offered by the server
                'limits' => [
                    'upload_max_filesize' => ini_get('upload_max_filesize'),
                    'post_max_size'       => ini_get('post_max_size'),
                ],
            ]);
            break;

        // --- Parse an uploaded template into a column list ------------------
        case 'template':
            if (empty($_FILES['template']['tmp_name']) || !is_uploaded_file($_FILES['template']['tmp_name'])) {
                fail('No template file was uploaded.');
            }
            if ($_FILES['template']['error'] !== UPLOAD_ERR_OK) {
                fail('Upload error code ' . $_FILES['template']['error'] . '.');
            }
            $grid = read_template_grid(
                $_FILES['template']['tmp_name'],
                $_FILES['template']['name']
            );
            $detected = ai_detect_columns($grid);
            json_out([
                'ok'          => true,
                'columns'     => $detected['columns'],
                'detected_by' => $detected['by'],          // 'ai' or 'header'
                'count'       => count($detected['columns']),
                'preview'     => array_slice($grid, 0, 6),  // first rows for confirmation
                'name'        => $_FILES['template']['name'],
            ]);
            break;

        // --- Extract one PDF into a row -------------------------------------
        case 'process':
            if (empty($_FILES['pdf']['tmp_name']) || !is_uploaded_file($_FILES['pdf']['tmp_name'])) {
                fail('No PDF was uploaded.');
            }
            if ($_FILES['pdf']['error'] !== UPLOAD_ERR_OK) {
                fail('Upload error code ' . $_FILES['pdf']['error'] . '.');
            }
            $columns = json_decode($_POST['columns'] ?? '[]', true);
            if (!is_array($columns) || empty($columns)) {
                fail('Missing or invalid columns.');
            }
            $columns = array_values(array_filter(array_map('strval', $columns), static fn($c) => $c !== ''));

            $name = $_FILES['pdf']['name'];
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext !== 'pdf') {
                fail('"' . $name . '" is not a PDF.');
            }

            $thumb = pdf_thumbnail($_FILES['pdf']['tmp_name']);

            $extracted = pdf_to_text($_FILES['pdf']['tmp_name']);
            if ($extracted['chars'] < 5) {
                json_out([
                    'ok'     => true,
                    'file'   => $name,
                    'row'    => array_fill_keys($columns, ''),
                    'chars'  => $extracted['chars'],
                    'thumb'  => $thumb,
                    'note'   => 'No selectable text found (likely a scanned/image PDF). OCR is not enabled.',
                ]);
            }

            $result = extract_fields($extracted['text'], $columns);
            json_out([
                'ok'    => true,
                'file'  => $name,
                'row'   => $result['row'],
                'chars' => $extracted['chars'],
                'thumb' => $thumb,
                'note'  => '',
            ]);
            break;

        // --- Build and stream the final spreadsheet -------------------------
        case 'download':
            $columns = json_decode($_POST['columns'] ?? '[]', true);
            $rows    = json_decode($_POST['rows'] ?? '[]', true);
            if (!is_array($columns) || empty($columns) || !is_array($rows)) {
                http_response_code(400);
                echo 'Invalid download payload.';
                exit;
            }
            $columns = array_values(array_filter(array_map('strval', $columns), static fn($c) => $c !== ''));
            $format  = (($_POST['format'] ?? 'xlsx') === 'csv') ? 'csv' : 'xlsx';
            $filename = trim((string) ($_POST['filename'] ?? 'extracted')) ?: 'extracted';
            $includeSource = (($_POST['include_source'] ?? '1') === '1');

            stream_spreadsheet($columns, $rows, $format, $filename, $includeSource);
            break;

        // --- History (SQLite, capped at MAX_SESSIONS) -----------------------
        case 'sessions_list':
            json_out([
                'ok'       => true,
                'sessions' => sessions_list(),
                'count'    => sessions_count(),
                'max'      => MAX_SESSIONS,
            ]);
            break;

        case 'session_get':
            $s = session_get((int) ($_REQUEST['id'] ?? 0));
            if (!$s) {
                fail('Session not found.', 404);
            }
            json_out(['ok' => true, 'session' => $s]);
            break;

        case 'session_save':
            $columns = json_decode($_POST['columns'] ?? '[]', true);
            $rows    = json_decode($_POST['rows'] ?? '[]', true);
            $tplName = trim((string) ($_POST['template_name'] ?? ''));
            if (!is_array($columns) || empty($columns) || !is_array($rows)) {
                fail('Invalid session payload.');
            }
            $columns = array_values(array_filter(array_map('strval', $columns), static fn($c) => $c !== ''));
            $res = session_save($tplName, $columns, $rows);
            json_out(['ok' => true, 'id' => $res['id'], 'count' => $res['count'], 'max' => MAX_SESSIONS]);
            break;

        case 'sessions_wipe':
            $removed = sessions_wipe();
            json_out(['ok' => true, 'removed' => $removed, 'count' => 0]);
            break;

        default:
            fail('Unknown action.', 404);
    }
} catch (\Throwable $e) {
    fail($e->getMessage(), 500);
}
