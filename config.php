<?php
/**
 * AI Formatter – configuration.
 *
 * Values are read from the environment when present (e.g. set in the Apache
 * vhost or a .env loaded by your process manager) and otherwise fall back to
 * the defaults below. Edit the defaults here if you don't use env vars.
 */

declare(strict_types=1);

// --- Load a local .env file if present (simple KEY=VALUE parser) -------------
$envFile = __DIR__ . '/.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if (getenv($k) === false) {
            putenv("$k=$v");
        }
    }
}

function cfg(string $key, string $default): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

// Use a consistent timezone for all timestamps / date math.
date_default_timezone_set(cfg('APP_TIMEZONE', 'Asia/Kolkata'));

// --- LLM (OpenAI-compatible) endpoint ----------------------------------------
define('LLM_BASE_URL', rtrim(cfg('LLM_BASE_URL', 'http://10.195.102.52:8000/v1'), '/'));
define('LLM_API_KEY',  cfg('LLM_API_KEY',  'sk-12345678987654321'));
// Model name sent in requests. Note: the UI now DISPLAYS the model the server
// actually reports from /v1/models (see api.php 'health'); this value is only
// what we *ask* for. With an aliasing server it may differ from the display.
define('LLM_MODEL',    cfg('LLM_MODEL',    'deepseek-v4-flash'));

// Reasoning ("thinking") models (e.g. GLM-5.1) emit a long hidden chain of
// thought before the answer, which is slow and pointless for a copy-out task
// like extraction. Off by default; set LLM_ENABLE_THINKING=true to re-enable.
define('LLM_ENABLE_THINKING', filter_var(cfg('LLM_ENABLE_THINKING', 'false'), FILTER_VALIDATE_BOOLEAN));
// Hard cap on generated tokens (bounds a runaway/looping model). The extraction
// JSON for a few dozen fields is tiny, so this is generous.
define('LLM_MAX_TOKENS', (int) cfg('LLM_MAX_TOKENS', '4096'));

// --- Limits / behaviour ------------------------------------------------------
// Max characters of extracted PDF text sent to the model. Trimmed from 120k:
// the identity/qualification fields these templates want sit in the first pages,
// and a smaller prompt is markedly faster to process.
define('MAX_PDF_CHARS', (int) cfg('MAX_PDF_CHARS', '40000'));
// Only read the first N pages of a PDF (bounds time on very large files).
define('MAX_PDF_PAGES', (int) cfg('MAX_PDF_PAGES', '10'));
// Per-request LLM timeout in seconds.
define('LLM_TIMEOUT', (int) cfg('LLM_TIMEOUT', '180'));
// Accepted template / output column count safety cap.
define('MAX_COLUMNS', (int) cfg('MAX_COLUMNS', '200'));

// Uniform output formats for any extracted date / date-time values.
// Day-first (dd-mm-yyyy) to match the regional convention and how DoB is shown.
define('DATE_FORMAT', cfg('DATE_FORMAT', 'd-m-Y'));         // e.g. 15-08-1988
define('DATETIME_FORMAT', cfg('DATETIME_FORMAT', 'd-m-Y H:i')); // e.g. 15-08-1988 14:30

// History: number of sessions kept in SQLite before a full wipe is required.
define('MAX_SESSIONS', (int) cfg('MAX_SESSIONS', '5'));
define('STORAGE_DIR', __DIR__ . '/storage');
define('DB_PATH', STORAGE_DIR . '/aiformatter.sqlite');
