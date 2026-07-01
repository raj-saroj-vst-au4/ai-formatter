# AI Formatter

Grab data from thousands of PDF files. Get one clean Excel file back.


## How it works

1. **Upload a template** (CSV/Excel) — the fields you want.
2. **Upload PDFs** — bulk, one at a time, with live progress.
3. **Review & download** — edit any cell, export as `.xlsx` or `.csv`.

## Extras

- Age auto-computed from Date of Birth.
- Dates normalised to one format.
- Duplicate rows flagged (by email, ID, name, or filename).
- Last 5 runs saved in History, downloadable anytime.
- Footer disclaimer: AI can make mistakes, review the output.

## Stack

- PHP 8.3 + Apache
- PhpSpreadsheet (Excel/CSV read & write)
- poppler (`pdftotext`, `pdftoppm`)
- Bootstrap 5 + jQuery (bundled, no CDN)
- Any OpenAI-compatible LLM endpoint

## Setup

Edit `.env`:

```
LLM_BASE_URL=http://10.195.102.52:8000/v1
LLM_API_KEY=sk-...
LLM_MODEL=deepseek-v4-flash
```

## Files

| File | Purpose |
|------|---------|
| `index.php` | UI |
| `api.php` | endpoints |
| `src/helpers.php` | parsing, AI extraction, spreadsheet output |
| `config.php` / `.env` | config |
| `assets/` | JS, CSS, vendor libs |
| `db.seed.sqlite` | empty starter DB; copy to `storage/aiformatter.sqlite` on first deploy |

## Notes

- 500 MB upload limit per file.
- No OCR — scanned PDFs yield no text.
- Only first 60 pages / 120k chars of each PDF are read (raise in `.env` if needed).
