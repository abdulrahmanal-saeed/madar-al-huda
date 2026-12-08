<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive-import.php';
require_once __DIR__ . '/academy-media-variants.php';

/*
 * One list of everything that stops a file from reaching the Academy, with the reason and what to do about it.
 * The MCP tool academy_error_report and the dashboard read it, and the dashboard can download it as CSV or JSON.
 * Categories: classification (a Drive file the importer cannot place), extraction (a document read with problems),
 * import (a lesson that failed in the latest import job), media (an unmatched, conflicting or rejected media file).
 * Read-only; no Drive call.
 */

const ACADEMY_ERROR_CATEGORIES = ['classification', 'extraction', 'import', 'media'];
/** Documents that are notes for the owner, not lesson content: their problems are warnings, never errors. */
const ACADEMY_OPTIONAL_NOTE_PARTS = ['review', 'script_ar', 'script_en'];

/** @return array{total: int, counts: array<string, int>, rows: list<array<string, mixed>>} */
function academyErrorReport(PDO $db, array $filter = [], int $limit = 50, int $offset = 0): array
{
    academyMigrate($db);
    $category = isset($filter['category']) ? (string) $filter['category'] : null;
    if ($category !== null && !in_array($category, ACADEMY_ERROR_CATEGORIES, true)) throw new InvalidArgumentException('unknown category');
    $prefix = strtoupper((string) preg_replace('/[^A-Za-z0-9-]/', '', (string) ($filter['prefix'] ?? '')));
    $inScope = static fn (?string $lesson, string $path = ''): bool => $prefix === ''
        || ($lesson !== null && str_starts_with($lesson, $prefix)) || ($lesson === null && str_contains(strtoupper($path), $prefix));
    $rows = [];
    $add = static function (string $cat, string $severity, ?string $lesson, string $file, string $path, string $kind, string $reason, string $action, string $fileId = '') use (&$rows): void {
        $rows[] = ['category' => $cat, 'severity' => $severity, 'lesson' => $lesson, 'file' => $file, 'path' => $path, 'kind' => $kind,
            'reason' => $reason, 'action' => $action, 'fileId' => $fileId];
    };

    // Files the classifier could not place (folders are not files).
    $stmt = $db->prepare("SELECT file_id, name, path, mime, lesson_id, part, reason, extract_error, media_type, media_lang FROM academy_drive_files
        WHERE removed = 0 AND mime <> ? ORDER BY path, name");
    $stmt->execute([ACADEMY_DRIVE_FOLDER_MIME]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $lesson = $f['lesson_id'] === null ? null : (string) $f['lesson_id'];
        if (!$inScope($lesson, (string) $f['path'])) continue;
        if ($f['part'] === 'other') {
            $add('classification', 'warning', $lesson, (string) $f['name'], (string) $f['path'], 'other', $f['reason'] !== '' ? (string) $f['reason'] : 'no rule matched the name, folder or type',
                'keep it in a numbered part folder (e.g. "06 - Quiz") or under a folder that carries the lesson id; then run reclassify', (string) $f['file_id']);
        } elseif ($lesson === null && in_array($f['part'], array_merge(ACADEMY_IMPORT_PARTS, ACADEMY_MEDIA_VARIANT_PARTS), true)) {
            $add('classification', 'error', null, (string) $f['name'], (string) $f['path'], (string) $f['part'], 'no lesson id in the name or in any folder above it',
                'keep it under the lesson folder (e.g. "FND-AQD-01 …"); renaming is not required', (string) $f['file_id']);
        } elseif (in_array($f['part'], ['media', 'subtitle'], true) && $f['media_lang'] === '') {
            $add('media', 'error', $lesson, (string) $f['name'], (string) $f['path'], (string) $f['part'], 'language not found',
                'keep it in a "Voiceover AR/EN" folder or add _AR / _EN to the name', (string) $f['file_id']);
        }
        if ($f['extract_error'] !== '' && in_array($f['part'], ACADEMY_OPTIONAL_NOTE_PARTS, true)) {
            // The lesson card / review record and the recording scripts are optional notes: kept internally, never blocking.
            $add('extraction', 'warning', $lesson, (string) $f['name'], (string) $f['path'], (string) $f['part'], (string) $f['extract_error'],
                'nothing to do for the import: this optional document is kept internally as written and does not block the lesson', (string) $f['file_id']);
        } elseif ($f['extract_error'] !== '') {
            $add('extraction', 'error', $lesson, (string) $f['name'], (string) $f['path'], (string) $f['part'], (string) $f['extract_error'],
                'correct the document in Drive (nothing is rewritten on import), then preview the import again', (string) $f['file_id']);
        }
    }

    // Lessons that failed in the latest import job (a dry run counts: it is how problems are found).
    $job = $db->query("SELECT id FROM academy_import_jobs WHERE kind = 'import' ORDER BY created_at DESC, id DESC LIMIT 1")->fetchColumn();
    if (is_string($job)) {
        $items = $db->prepare("SELECT file_id, error FROM academy_import_job_items WHERE job_id = ? AND state = 'failed' ORDER BY id");
        $items->execute([$job]);
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $i) {
            if (!$inScope((string) $i['file_id'])) continue;
            $conflict = str_contains((string) $i['error'], 'revision conflict');
            $add('import', 'error', (string) $i['file_id'], '', '', 'lesson', (string) $i['error'],
                $conflict ? 'a person edited this draft; review it in the dashboard (the import never overwrites it)' : 'fix the cause, then retry the failed lessons of job ' . $job);
        }
    }

    // Media versions in conflict or that failed their checks.
    foreach ($db->query("SELECT media_id, lesson_id, original_name, type, status, error FROM academy_media_variants WHERE status IN ('conflict', 'rejected') ORDER BY media_id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
        if (!$inScope((string) $v['lesson_id'])) continue;
        $add('media', 'error', (string) $v['lesson_id'], (string) $v['original_name'], '', (string) $v['type'],
            $v['status'] === 'conflict' ? 'two Drive files claim ' . $v['media_id'] : 'failed its checks: ' . $v['error'],
            $v['status'] === 'conflict' ? 'remove or rename the extra copy in Drive' : 'replace the file in Drive, or run the media import again with retry');
    }
    // Files uploaded by hand that matched no slot.
    foreach ($db->query('SELECT name, reason FROM academy_media_unmatched ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $lesson = academyDriveLessonId((string) $u['name']);
        if (!$inScope($lesson, (string) $u['name'])) continue;
        $add('media', 'warning', $lesson, (string) $u['name'], '', 'upload', (string) $u['reason'], 'upload it again to the right slot from the dashboard');
    }

    $counts = array_fill_keys(ACADEMY_ERROR_CATEGORIES, 0);
    foreach ($rows as $r) $counts[$r['category']]++;
    if ($category !== null) $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['category'] === $category));
    return ['total' => count($rows), 'counts' => $counts, 'rows' => array_slice($rows, max(0, $offset), max(1, min(5000, $limit)))];
}

/** The whole report as CSV (UTF-8 with BOM so spreadsheet apps read Arabic correctly). */
function academyErrorReportCsv(PDO $db, array $filter = []): string
{
    $report = academyErrorReport($db, $filter, 5000, 0);
    $h = fopen('php://temp', 'w+');
    fwrite($h, "\xEF\xBB\xBF");
    fputcsv($h, ['category', 'severity', 'lesson', 'file', 'path', 'kind', 'reason', 'action', 'fileId'], ',', '"', '');
    foreach ($report['rows'] as $r) {
        // A leading = + - @ would be read as a formula by a spreadsheet; such cells are prefixed with a quote.
        $cells = array_map(static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) === 1 ? "'" . $v : (string) $v, array_values($r));
        fputcsv($h, $cells, ',', '"', '');
    }
    rewind($h);
    $csv = (string) stream_get_contents($h);
    fclose($h);
    return $csv;
}
