<?php
/**
 * Core helpers: template parsing, PDF text extraction, LLM extraction,
 * and spreadsheet building.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Writer\Csv as CsvWriter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/** Send a JSON response and stop. */
function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): void
{
    json_out(['ok' => false, 'error' => $message], $status);
}

/** Normalise a column name for fuzzy key matching. */
function norm_key(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '', $s) ?? '';
    return $s;
}

/** Trim, drop empties, de-duplicate (case-insensitive), preserve order, cap count. */
function clean_columns(array $cols): array
{
    $out = [];
    $seen = [];
    foreach ($cols as $c) {
        if (!is_scalar($c)) {
            continue;
        }
        $c = trim((string) $c);
        if ($c === '') {
            continue;
        }
        $k = strtolower($c);
        if (isset($seen[$k])) {
            continue;
        }
        $seen[$k] = true;
        $out[] = $c;
        if (count($out) >= MAX_COLUMNS) {
            break;
        }
    }
    return $out;
}

/**
 * Read the first rows of a template (CSV/Excel/ODS) into a grid of cell strings.
 * Used both as context for AI column detection and for the on-screen preview.
 *
 * @return array<int,array<int,string>>
 */
function read_template_grid(string $path, string $originalName, int $maxRows = 40, int $maxCols = 60): array
{
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $rows = [];

    if ($ext === 'csv' || $ext === 'txt' || $ext === '') {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            throw new RuntimeException('Could not open the uploaded file.');
        }
        // Strip a UTF-8 BOM if present.
        $bom = fread($fh, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($fh);
        }
        $r = 0;
        while ($r < $maxRows && ($row = fgetcsv($fh)) !== false) {
            $row = array_slice($row, 0, $maxCols);
            $rows[] = array_map(static fn($c) => trim((string) $c), $row);
            $r++;
        }
        fclose($fh);
    } else {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not read the spreadsheet: ' . $e->getMessage());
        }
        $sheet = $spreadsheet->getActiveSheet();
        $lastRow = min($sheet->getHighestDataRow(), $maxRows);
        $lastCol = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), $maxCols);
        for ($rr = 1; $rr <= $lastRow; $rr++) {
            $row = [];
            for ($cc = 1; $cc <= $lastCol; $cc++) {
                $row[] = trim((string) $sheet->getCell([$cc, $rr])->getValue());
            }
            $rows[] = $row;
        }
        $spreadsheet->disconnectWorksheets();
    }

    // Drop fully-empty trailing rows.
    while (!empty($rows) && count(array_filter(end($rows), static fn($c) => $c !== '')) === 0) {
        array_pop($rows);
    }
    if (empty($rows)) {
        throw new RuntimeException('The template appears to be empty.');
    }
    return $rows;
}

/** Render a grid as readable, row-numbered text for the AI. */
function grid_to_text(array $rows): string
{
    $lines = [];
    foreach ($rows as $i => $row) {
        $lines[] = 'Row ' . ($i + 1) . ': ' . implode(' | ', $row);
    }
    return implode("\n", $lines);
}

/**
 * Deterministic fallback: pick the most likely header row among the first few
 * (handles headers on row 1 OR row 2, e.g. when row 1 is a title).
 *
 * @return string[]
 */
function best_header_row(array $rows): array
{
    $best = [];
    $bestScore = -1;
    $limit = min(3, count($rows));
    for ($i = 0; $i < $limit; $i++) {
        $cleaned = clean_columns($rows[$i]);
        // Score by number of distinct non-empty text headers.
        $score = count($cleaned);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $cleaned;
        }
    }
    return $best;
}

/**
 * Extract plain text from a PDF using poppler's pdftotext.
 * Returns ['text' => string, 'chars' => int].
 */
function pdf_to_text(string $path): array
{
    $pageCap = ' -l ' . MAX_PDF_PAGES . ' ';
    // Use -raw (natural reading order). On the application forms these templates
    // target, fields like Date of Birth are laid out as individual digit boxes;
    // -layout scatters those digits across whitespace (so the model has to guess
    // the grouping), while -raw keeps them in order — e.g. "0 7 0 8 1 9 9 5".
    $cmd = 'pdftotext -enc UTF-8 -raw' . $pageCap . '-q ' . escapeshellarg($path) . ' - 2>/dev/null';
    $text = trim((string) shell_exec($cmd));

    // If -raw produced almost nothing, retry with -layout (some PDFs prefer it).
    if (mb_strlen($text) < 20) {
        $cmd2 = 'pdftotext -enc UTF-8 -layout' . $pageCap . '-q ' . escapeshellarg($path) . ' - 2>/dev/null';
        $alt = trim((string) shell_exec($cmd2));
        if (mb_strlen($alt) > mb_strlen($text)) {
            $text = $alt;
        }
    }

    if (mb_strlen($text) > MAX_PDF_CHARS) {
        $text = mb_substr($text, 0, MAX_PDF_CHARS);
    }
    return ['text' => $text, 'chars' => mb_strlen($text)];
}

/**
 * Render page 1 of a PDF to a small PNG (via poppler's pdftoppm) and return it
 * as a data: URI. Returns '' if rendering fails.
 */
function pdf_thumbnail(string $path, int $scaleTo = 380): string
{
    $prefix = sys_get_temp_dir() . '/aiff_' . bin2hex(random_bytes(6));
    $cmd = 'pdftoppm -png -f 1 -l 1 -scale-to ' . (int) $scaleTo . ' '
        . escapeshellarg($path) . ' ' . escapeshellarg($prefix) . ' 2>/dev/null';
    shell_exec($cmd);

    $candidates = glob($prefix . '*.png') ?: [];
    if (empty($candidates)) {
        return '';
    }
    $png = $candidates[0];
    $data = @file_get_contents($png);
    foreach ($candidates as $f) {
        @unlink($f);
    }
    if ($data === false || $data === '') {
        return '';
    }
    return 'data:image/png;base64,' . base64_encode($data);
}

/**
 * Call the OpenAI-compatible chat endpoint and return the assistant message
 * content as a string. Throws on transport/HTTP error.
 */
function llm_chat(array $messages, bool $jsonObject = true): string
{
    $payload = [
        'model'       => LLM_MODEL,
        'messages'    => $messages,
        'temperature' => 0,
        'stream'      => false,
        'max_tokens'  => LLM_MAX_TOKENS,
    ];
    if ($jsonObject) {
        $payload['response_format'] = ['type' => 'json_object'];
    }
    // Turn off the model's hidden reasoning when it's a thinking model. vLLM /
    // GLM read this from chat_template_kwargs; harmless to other backends.
    if (!LLM_ENABLE_THINKING) {
        $payload['chat_template_kwargs'] = ['enable_thinking' => false];
        $payload['reasoning_effort'] = 'none';   // OpenAI-style hint, ignored if unknown
    }

    $ch = curl_init(LLM_BASE_URL . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => LLM_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . LLM_API_KEY,
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        throw new RuntimeException('LLM request failed: ' . $err);
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException('LLM returned HTTP ' . $httpCode . ': ' . substr((string) $resp, 0, 300));
    }
    $data = json_decode((string) $resp, true);
    $content = $data['choices'][0]['message']['content'] ?? null;
    if (!is_string($content)) {
        throw new RuntimeException('Unexpected LLM response shape.');
    }
    // If a thinking model still leaks its chain of thought inline, drop it so
    // the JSON parser sees only the answer.
    $content = preg_replace('#<think>.*?</think>#is', '', $content) ?? $content;
    return trim($content);
}

/**
 * Ask the server which model it is actually serving (via /models) and return a
 * tidy display name. With an aliasing setup (several ids all pointing at one
 * model) the real model is the entry's "root", so an alias such as
 * "deepseek-v4-flash" doesn't hide the GLM-5.1 that is really loaded. Falls back
 * to the configured LLM_MODEL when the server can't be reached.
 *
 * @return array{online:bool, model:string, configured:string, served:array<int,string>, mismatch:bool}
 */
function resolve_served_model(): array
{
    $configured = LLM_MODEL;
    $out = ['online' => false, 'model' => $configured, 'configured' => $configured, 'served' => [], 'mismatch' => false];

    $ch = curl_init(LLM_BASE_URL . '/models');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . LLM_API_KEY],
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $code < 200 || $code >= 300) {
        return $out;   // offline — keep the configured name as a best guess
    }
    $out['online'] = true;

    $data   = json_decode((string) $resp, true);
    $models = $data['data'] ?? null;
    if (!is_array($models) || empty($models)) {
        return $out;
    }
    foreach ($models as $m) {
        if (isset($m['id'])) {
            $out['served'][] = (string) $m['id'];
        }
    }
    $out['mismatch'] = !in_array($configured, $out['served'], true);

    // Prefer the entry whose id is the one we request; else the first served.
    $chosen = null;
    foreach ($models as $m) {
        if (($m['id'] ?? null) === $configured) {
            $chosen = $m;
            break;
        }
    }
    if ($chosen === null) {
        $chosen = $models[0];
    }

    $root = (string) ($chosen['root'] ?? '');
    $name = ($root !== '' && $root !== ($chosen['id'] ?? null)) ? $root : (string) ($chosen['id'] ?? $configured);
    if (strpos($name, '/') !== false) {            // QuantTrio/GLM-5.1-AWQ -> GLM-5.1-AWQ
        $name = substr($name, strrpos($name, '/') + 1);
    }
    $out['model'] = $name !== '' ? $name : $configured;
    return $out;
}

/** Pull the first JSON object out of a string, tolerating ```json fences. */
function parse_json_object(string $s): ?array
{
    $s = trim($s);
    // Strip markdown fences if the model added them.
    if (str_starts_with($s, '```')) {
        $s = preg_replace('/^```[a-zA-Z]*\s*/', '', $s);
        $s = preg_replace('/\s*```$/', '', (string) $s);
        $s = trim((string) $s);
    }
    $decoded = json_decode($s, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    // Fall back to grabbing the outermost {...}.
    $start = strpos($s, '{');
    $end = strrpos($s, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $sub = substr($s, $start, $end - $start + 1);
        $decoded = json_decode($sub, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return null;
}

/**
 * Use the LLM to extract the requested columns from a document's text.
 * Returns an associative array keyed by the EXACT column names (always all
 * present, empty string when missing).
 *
 * @param string[] $columns
 * @return array{row: array<string,string>, raw: string}
 */
function extract_fields(string $text, array $columns): array
{
    $fieldList = json_encode(array_values($columns), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $today = date('Y-m-d');

    $system = "You are a precise document data-extraction engine. You are given the "
        . "raw text of ONE document and a list of fields. Extract each field's value "
        . "from the document.\n\nRules:\n"
        . "- Output ONLY a single JSON object, nothing else.\n"
        . "- Use EXACTLY the provided field names as the JSON keys.\n"
        . "- Each value must be a plain string copied/derived from the document.\n"
        . "- If a field is not present in the document, use an empty string \"\".\n"
        . "- Do NOT invent or guess values that are not supported by the text.\n"
        . "- Today's date is {$today}. Some fields are DERIVED from others: compute them "
        . "when the source data is in the document (e.g. Age from Date of Birth; total "
        . "years of experience from start/end dates). If the source data is missing, leave blank.\n"
        . "- DATES: output every full date as YYYY-MM-DD. When a date is written numerically "
        . "and is ambiguous, read it day-first (DD/MM/YYYY), the regional convention.\n"
        . "- DATE OF BIRTH may appear on a form as separate digit boxes labelled Day / Month / "
        . "Year, so the text shows loose digits like \"0 7 0 8 1 9 9 5\" (= day 07, month 08, "
        . "year 1995 -> 1995-08-07). Join the digits in order as DDMMYYYY and output YYYY-MM-DD. "
        . "Ignore any field number that runs on right after the year (e.g. a trailing \"5. "
        . "Nationality\" is NOT part of the year). A date of birth can never be in the future.\n"
        . "- EXPERIENCE fields (a field name containing 'experience'): output ONLY the total "
        . "duration as \"<X> years <Y> months\" (e.g. \"4 years 8 months\"); drop the months "
        . "part if it can't be determined. Compute it from the relevant start point (such as the "
        . "PhD completion / award date) up to today. Never write a description, list, or sentence "
        . "for these fields.\n"
        . "- Keep values concise; no explanations.";

    $user = "Fields to extract (use these as the JSON keys):\n" . $fieldList
        . "\n\nDocument text:\n<<<DOCUMENT\n" . $text . "\nDOCUMENT";

    $content = llm_chat([
        ['role' => 'system', 'content' => $system],
        ['role' => 'user',   'content' => $user],
    ], true);

    $obj = parse_json_object($content) ?? [];

    // Build a normalised lookup of whatever the model returned.
    $lookup = [];
    foreach ($obj as $k => $v) {
        $lookup[norm_key((string) $k)] = $v;
    }

    $row = [];
    foreach ($columns as $col) {
        $val = $lookup[norm_key($col)] ?? '';
        if (is_array($val)) {
            $val = implode(', ', array_map(static fn($x) => is_scalar($x) ? (string) $x : json_encode($x), $val));
        } elseif (is_bool($val)) {
            $val = $val ? 'true' : 'false';
        } elseif ($val === null) {
            $val = '';
        }
        $row[$col] = trim((string) $val);
    }

    // Deterministically (re)compute derivable fields like Age — more reliable
    // than trusting the model's date arithmetic.
    $row = compute_derived_fields($columns, $row);

    // Normalise any date / date-time values to a uniform format.
    foreach ($row as $k => $v) {
        $row[$k] = normalize_date_value((string) $v);
    }

    return ['row' => $row, 'raw' => $content];
}

/** True if the most recent createFromFormat() call parsed cleanly. */
function date_parsed_ok($dt): bool
{
    if (!($dt instanceof DateTime)) {
        return false;
    }
    $e = DateTime::getLastErrors();
    return !(is_array($e) && (($e['warning_count'] ?? 0) > 0 || ($e['error_count'] ?? 0) > 0));
}

/**
 * If the whole value is a recognisable date or date-time, return it reformatted
 * to the uniform DATE_FORMAT / DATETIME_FORMAT. Otherwise return it unchanged.
 * Years, plain numbers, amounts, ranges, and sentences are left as-is because
 * they don't fully match a date format.
 */
function normalize_date_value(string $s): string
{
    $t = trim($s);
    if ($t === '' || mb_strlen($t) > 40 || !preg_match('/\d/', $t)) {
        return $s;
    }

    // Date-time formats first (more specific). Day-first preferred.
    $datetimeFormats = [
        'd.m.Y H:i', 'd/m/Y H:i', 'd-m-Y H:i', 'Y-m-d H:i', 'Y/m/d H:i', 'Y.m.d H:i',
        'd.m.Y H:i:s', 'd/m/Y H:i:s', 'Y-m-d H:i:s', 'd-m-Y H:i:s', 'Y.m.d H:i:s',
        'd M Y H:i', 'j M Y H:i', 'd F Y H:i', 'j F Y H:i',
    ];
    foreach ($datetimeFormats as $f) {
        $dt = DateTime::createFromFormat('!' . $f, $t);
        if (date_parsed_ok($dt)) {
            $y = (int) $dt->format('Y');
            if ($y >= 1900 && $y <= 2100) {
                return $dt->format(DATETIME_FORMAT);
            }
        }
    }

    // Full dates (must include day, month, year). No numeric m/d/Y — day-first.
    // 2-digit-year forms are deliberately excluded here: PHP resolves them to
    // 2000-2069, which silently shifts e.g. "...45" to 2045. Birth dates get a
    // dedicated, future-safe parser (dob_to_iso); other date columns are better
    // left untouched than guessed wrong.
    $dateFormats = [
        'd.m.Y', 'j.n.Y', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y',
        'Y-m-d', 'Y/m/d', 'Y.m.d',
        'd M Y', 'j M Y', 'd F Y', 'j F Y',
        'M j, Y', 'F j, Y', 'M j Y', 'F j Y',
    ];
    foreach ($dateFormats as $f) {
        $dt = DateTime::createFromFormat('!' . $f, $t);
        if (date_parsed_ok($dt)) {
            $y = (int) $dt->format('Y');
            if ($y >= 1900 && $y <= 2100) {
                return $dt->format(DATE_FORMAT);
            }
        }
    }

    return $s;
}

/** True if $column contains $word as a distinct token (e.g. "age" in "Age (years)"). */
function col_has_word(string $column, string $word): bool
{
    $tokens = preg_split('/[^a-z0-9]+/', strtolower($column)) ?: [];
    return in_array($word, $tokens, true);
}

/** Build a DateTime from explicit named parts (e.g. d/m/Y); null if invalid. */
function dob_try(array $parts): ?DateTime
{
    $fmt = implode('/', array_keys($parts));
    $val = implode('/', array_values($parts));
    $dt = DateTime::createFromFormat('!' . $fmt, $val);
    return date_parsed_ok($dt) ? $dt : null;
}

/**
 * Parse a Date of Birth and return it as YYYY-MM-DD, or null if it isn't a
 * plausible birth date. Handles:
 *   - day-first delimited dates (the regional convention) and month-name dates,
 *   - "digit-box" form values where the whole field is loose digits with no
 *     separators, e.g. "07081995", "07 08 1995", "0 7 0 8 1 9 9 5",
 *   - 2-digit years: a DOB can never be in the future, so a year that lands
 *     ahead of today is pulled back a century ("15/08/45" -> 1945, not 2045).
 */
function dob_to_iso(string $s): ?string
{
    $t = trim($s);
    if ($t === '') {
        return null;
    }

    $dt = null;

    // Digit-box forms: value is only digits + separators (no month name).
    if (preg_match('#^[\d\s./-]+$#', $t)) {
        $digits = preg_replace('/\D/', '', $t) ?? '';
        if (strlen($digits) === 8) {
            // Day-first DDMMYYYY, else YYYYMMDD.
            $dt = dob_try(['d' => substr($digits, 0, 2), 'm' => substr($digits, 2, 2), 'Y' => substr($digits, 4, 4)])
               ?? dob_try(['Y' => substr($digits, 0, 4), 'm' => substr($digits, 4, 2), 'd' => substr($digits, 6, 2)]);
        } elseif (strlen($digits) === 6) {
            // DDMMYY — the 2-digit year is corrected to the past below.
            $dt = dob_try(['d' => substr($digits, 0, 2), 'm' => substr($digits, 2, 2), 'Y' => '20' . substr($digits, 4, 2)]);
        }
    }

    // Delimited / month-name formats (day-first preferred).
    if ($dt === null) {
        $formats = [
            'd.m.Y', 'j.n.Y', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y',
            'Y-m-d', 'Y/m/d', 'Y.m.d',
            'd M Y', 'j M Y', 'd F Y', 'j F Y',
            'M j, Y', 'F j, Y', 'M j Y', 'F j Y',
            'd.m.y', 'd/m/y', 'd-m-y',
        ];
        foreach ($formats as $f) {
            $cand = DateTime::createFromFormat('!' . $f, $t);
            if (date_parsed_ok($cand)) {
                $dt = $cand;
                break;
            }
        }
        // No strtotime() fallback on purpose: it fabricates a day/month for a
        // bare year ("1995" -> today's month/day) and reads slashed dates as
        // US month-first. A DOB we can't parse explicitly is left untouched.
    }

    if (!($dt instanceof DateTime)) {
        return null;
    }

    // A birth date is never in the future: pull 2-digit / future years back.
    $nowYear = (int) date('Y');
    if ((int) $dt->format('Y') > $nowYear) {
        $dt->modify('-100 years');
    }
    $year = (int) $dt->format('Y');
    if ($year < 1900 || $year > $nowYear) {
        return null;
    }
    $age = (int) $dt->diff(new DateTime('today'))->y;
    if ($age < 0 || $age > 130) {
        return null;
    }
    return $dt->format('Y-m-d');
}

/** Age in whole years from a date of birth, or null if unparseable. */
function age_from_dob(string $s): ?int
{
    $iso = dob_to_iso($s);
    if ($iso === null) {
        return null;
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $iso);
    return ($dt instanceof DateTime) ? (int) $dt->diff(new DateTime('today'))->y : null;
}

/** True if a value is already a concise "<X> years [<Y> months]" duration. */
function is_duration_str(string $v): bool
{
    return (bool) preg_match('/^\s*\d+\s*(years?|yrs?)(\s*,?\s*\d+\s*months?)?\s*$/i', $v);
}

/** Whole years between a 4-digit year and now (>= 0), or null if implausible. */
function years_since_year(int $year): ?int
{
    $now = (int) date('Y');
    return ($year >= 1900 && $year <= $now) ? ($now - $year) : null;
}

/**
 * Fill/override derived columns from already-extracted values:
 *   - Age            from a Date-of-Birth column,
 *   - Post-PhD experience kept as a concise total ("X years Y months"); if the
 *     model returned a description instead, fall back to whole years computed
 *     from the PhD year.
 *
 * @param string[] $columns
 * @param array<string,string> $row
 * @return array<string,string>
 */
function compute_derived_fields(array $columns, array $row): array
{
    // Locate the columns we know how to derive, by name.
    $ageCol = null;
    $dobCol = null;
    $expCol = null;
    $phdYearCol = null;
    foreach ($columns as $c) {
        $n = norm_key($c);
        if ($ageCol === null && col_has_word($c, 'age')) {
            $ageCol = $c;
        }
        if ($dobCol === null && ($n === 'dob' || col_has_word($c, 'dob')
            || strpos($n, 'birth') !== false || strpos($n, 'dateofbirth') !== false)) {
            $dobCol = $c;
        }
        if ($expCol === null && strpos($n, 'experience') !== false) {
            $expCol = $c;
        }
        if ($phdYearCol === null && strpos($n, 'phd') !== false
            && strpos($n, 'year') !== false && strpos($n, 'experience') === false) {
            $phdYearCol = $c;
        }
    }
    if ($dobCol !== null) {
        // Clean the DOB itself to an unambiguous YYYY-MM-DD (repairs digit-box
        // values, day/month order, and 2-digit/future years) before anything
        // downstream reads it.
        $iso = dob_to_iso((string) ($row[$dobCol] ?? ''));
        if ($iso !== null) {
            $row[$dobCol] = $iso;
        }
        if ($ageCol !== null) {
            $age = age_from_dob((string) ($row[$dobCol] ?? ''));
            if ($age !== null) {
                $row[$ageCol] = (string) $age;  // override — deterministic beats LLM math
            }
        }
    }

    // Post-PhD experience: keep only a concise total. Trust the model's
    // month-precise duration; if it returned prose (or nothing), fall back to
    // whole years measured from the PhD year.
    if ($expCol !== null && !is_duration_str((string) ($row[$expCol] ?? ''))) {
        if ($phdYearCol !== null
            && preg_match('/(?:19|20)\d{2}/', (string) ($row[$phdYearCol] ?? ''), $mm)) {
            $yrs = years_since_year((int) $mm[0]);
            if ($yrs !== null) {
                $row[$expCol] = $yrs . ' years';
            }
        }
    }
    return $row;
}

/**
 * Use the AI to identify the column/field list from a template's contents.
 * The header row may be the first row, the second row (after a title), etc. —
 * the model is given several rows and decides. Falls back to a deterministic
 * best-header-row guess if the AI is unavailable or returns nothing usable.
 *
 * @param array<int,array<int,string>> $grid
 * @return array{columns: string[], by: string}  by = 'ai' | 'header'
 */
function ai_detect_columns(array $grid): array
{
    $fallback = best_header_row($grid);

    $system = "You analyse the raw contents of a spreadsheet/CSV template and determine the "
        . "list of COLUMN FIELDS the user wants to fill in (one value per field, per document). "
        . "The header row is usually the FIRST row, but sometimes the SECOND row (because the "
        . "first row is a title or section heading), or headers may be surrounded by notes.\n\n"
        . "Rules:\n"
        . "- Find the single row that holds the real column headers and return those headers.\n"
        . "- Output ONLY JSON: {\"columns\": [\"Field 1\", \"Field 2\", ...]}.\n"
        . "- Preserve left-to-right order.\n"
        . "- Use the exact header text.\n"
        . "- Exclude titles, notes, example data rows, row labels, and blank cells.\n"
        . "- No duplicates.";
    $user = "Template contents (row-numbered, cells separated by |):\n<<<TEMPLATE\n"
        . grid_to_text($grid) . "\nTEMPLATE\n\nReturn the column fields as JSON.";

    try {
        $content = llm_chat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $user],
        ], true);
        $obj = parse_json_object($content);
        if (is_array($obj) && isset($obj['columns']) && is_array($obj['columns'])) {
            $cols = clean_columns($obj['columns']);
            if (!empty($cols)) {
                return ['columns' => $cols, 'by' => 'ai'];
            }
        }
    } catch (\Throwable $e) {
        // fall through to deterministic guess
    }
    return ['columns' => $fallback, 'by' => 'header'];
}

/**
 * Build a spreadsheet from rows and stream it to the browser as a download.
 *
 * @param string[] $columns
 * @param array<int,array<string,string>> $rows  each row keyed by column name; may include '_source'
 */
function build_spreadsheet(array $columns, array $rows, bool $includeSource): Spreadsheet
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Extracted');

    $header = $includeSource ? array_merge(['Source File'], $columns) : $columns;

    $colIdx = 1;
    foreach ($header as $h) {
        $sheet->setCellValue([$colIdx, 1], $h);
        $colIdx++;
    }
    $lastColLetter = Coordinate::stringFromColumnIndex(count($header));
    $sheet->getStyle('A1:' . $lastColLetter . '1')->getFont()->setBold(true);

    $r = 2;
    foreach ($rows as $row) {
        $colIdx = 1;
        if ($includeSource) {
            $sheet->setCellValueExplicit([$colIdx, $r], (string) ($row['_source'] ?? ''),
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $colIdx++;
        }
        foreach ($columns as $col) {
            $sheet->setCellValueExplicit([$colIdx, $r], (string) ($row[$col] ?? ''),
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $colIdx++;
        }
        $r++;
    }

    foreach (range(1, count($header)) as $i) {
        $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
    }
    return $spreadsheet;
}

/** Save a spreadsheet to an .xlsx file on disk. */
function save_spreadsheet_file(array $columns, array $rows, string $path, bool $includeSource): void
{
    $spreadsheet = build_spreadsheet($columns, $rows, $includeSource);
    (new XlsxWriter($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();
}

/**
 * Build a spreadsheet from rows and stream it to the browser as a download.
 *
 * @param string[] $columns
 * @param array<int,array<string,string>> $rows  each row keyed by column name; may include '_source'
 */
function stream_spreadsheet(array $columns, array $rows, string $format, string $filename, bool $includeSource): void
{
    $spreadsheet = build_spreadsheet($columns, $rows, $includeSource);
    $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'extracted';

    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safe . '.csv"');
        $writer = new CsvWriter($spreadsheet);
        $writer->setUseBOM(true);
        $writer->save('php://output');
    } else {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safe . '.xlsx"');
        $writer = new XlsxWriter($spreadsheet);
        $writer->save('php://output');
    }
    $spreadsheet->disconnectWorksheets();
    exit;
}
