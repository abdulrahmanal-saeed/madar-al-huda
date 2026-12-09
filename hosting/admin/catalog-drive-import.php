<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog-import.php';
require_once __DIR__ . '/academy-drive.php';

/*
 * Read-only Google Drive import for Knowledge Graph packages.
 *
 * It reuses the same service-account client the Academy Drive pipeline already
 * uses (drive.readonly). Nothing is written back to Drive. Files are read into
 * one package, validated with the normal importer, previewed, and only then
 * committed as drafts after owner confirmation.
 */

const CATALOG_DRIVE_MAX_FILES = 40;
const CATALOG_DRIVE_MAX_BYTES = 4194304;
const CATALOG_DRIVE_MAX_DEPTH = 3;

function catalogDriveClient(): AcademyDriveClient
{
    $override = $GLOBALS['academy_drive_client'] ?? null;
    if ($override instanceof AcademyDriveClient) return $override;
    $path = academyDriveCredentialsPath();
    $status = academyDriveSetupStatus($path);
    if (!$status['configured']) throw new RuntimeException('Google Drive is not connected: ' . $status['reason']);
    return AcademyGoogleDrive::fromFile($path);
}

function catalogDriveStatus(): array
{
    $override = $GLOBALS['academy_drive_client'] ?? null;
    if ($override instanceof AcademyDriveClient) {
        return ['configured' => true, 'reason' => null, 'readOnly' => true,
            'maxFiles' => CATALOG_DRIVE_MAX_FILES, 'maxBytes' => CATALOG_DRIVE_MAX_BYTES];
    }
    $path = academyDriveCredentialsPath();
    $status = academyDriveSetupStatus($path);
    return ['configured' => $status['configured'], 'reason' => $status['reason'] ?? null,
        'readOnly' => true, 'maxFiles' => CATALOG_DRIVE_MAX_FILES, 'maxBytes' => CATALOG_DRIVE_MAX_BYTES];
}

function catalogDriveFolderId(string $value): string
{
    if (preg_match('#/folders/([A-Za-z0-9_-]{10,})#', $value, $match) === 1) $value = $match[1];
    if (!academyDriveId($value)) throw new InvalidArgumentException('A Drive folder id or folder link is required');
    return $value;
}

/**
 * A safe inventory of a folder tree: names, ids, MIME types and sizes only.
 *
 * @return array{files: list<array<string, mixed>>, folders: list<array<string, mixed>>, truncated: bool}
 */
function catalogDriveInventory(string $folderId, int $maxFiles = CATALOG_DRIVE_MAX_FILES): array
{
    $folderId = catalogDriveFolderId($folderId);
    $drive = catalogDriveClient();
    $queue = [[$folderId, '', 0]];
    $seenFolders = [];
    $files = [];
    $folders = [];
    $truncated = false;
    while ($queue !== []) {
        [$id, $path, $depth] = array_shift($queue);
        if (isset($seenFolders[$id]) || $depth > CATALOG_DRIVE_MAX_DEPTH) continue;
        $seenFolders[$id] = true;
        $folders[] = ['id' => $id, 'path' => $path, 'depth' => $depth];
        $pageToken = null;
        do {
            $page = $drive->listFolder($id, $pageToken);
            foreach ($page['files'] as $file) {
                $name = (string) ($file['name'] ?? '');
                $mime = (string) ($file['mimeType'] ?? '');
                $fileId = (string) ($file['id'] ?? '');
                if ($mime === 'application/vnd.google-apps.folder') {
                    $queue[] = [$fileId, ltrim($path . '/' . $name, '/'), $depth + 1];
                    continue;
                }
                if (count($files) >= $maxFiles) {
                    return ['files' => $files, 'folders' => $folders, 'truncated' => true];
                }
                $files[] = ['id' => $fileId, 'name' => $name, 'mimeType' => $mime,
                    'size' => isset($file['size']) ? (int) $file['size'] : null,
                    'modifiedTime' => $file['modifiedTime'] ?? null, 'path' => ltrim($path . '/' . $name, '/')];
            }
            $pageToken = $page['next'] ?? null;
        } while ($pageToken !== null);
    }
    return ['files' => $files, 'folders' => $folders, 'truncated' => $truncated];
}

/** Plain text of a Google Docs document (body paragraphs; tabs included when present). */
function catalogDriveDocText(array $document): string
{
    $text = '';
    $walk = static function (array $content) use (&$walk, &$text): void {
        foreach ($content as $block) {
            if (!is_array($block)) continue;
            if (isset($block['paragraph']['elements']) && is_array($block['paragraph']['elements'])) {
                foreach ($block['paragraph']['elements'] as $element) {
                    if (isset($element['textRun']['content']) && is_string($element['textRun']['content'])) $text .= $element['textRun']['content'];
                }
            }
            if (isset($block['table']['tableRows']) && is_array($block['table']['tableRows'])) {
                foreach ($block['table']['tableRows'] as $row) foreach ($row['tableCells'] ?? [] as $cell) $walk($cell['content'] ?? []);
            }
            if (isset($block['content']) && is_array($block['content'])) $walk($block['content']);
        }
    };
    $walk($document['body']['content'] ?? []);
    foreach ($document['tabs'] ?? [] as $tab) {
        if (is_array($tab)) $walk($tab['documentTab']['body']['content'] ?? []);
    }
    return $text;
}

/** The JSON object inside a text document, or null when it does not hold one. */
function catalogDriveJsonFromText(string $text): ?array
{
    $text = trim($text);
    $text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
    $text = preg_replace('/\s*```$/', '', $text) ?? $text;
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start === false || $end === false || $end <= $start) return null;
    $decoded = json_decode(substr($text, $start, $end - $start + 1), true, 128);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Reads the package files from a folder into one package object. It accepts
 * JSON files and Google Docs that contain JSON source; it never executes text.
 *
 * @return array{package: array, files: list<array>, skipped: list<array>, bytes: int}
 */
function catalogDriveReadPackage(string $folderId): array
{
    $folderId = catalogDriveFolderId($folderId);
    $drive = catalogDriveClient();
    $inventory = catalogDriveInventory($folderId);
    $package = [];
    $files = [];
    $skipped = [];
    $bytes = 0;
    foreach ($inventory['files'] as $file) {
        $name = (string) $file['name'];
        $mime = (string) $file['mimeType'];
        $base = strtolower($name);
        $data = null;
        try {
            if ($mime === 'application/vnd.google-apps.document') {
                $data = catalogDriveJsonFromText(catalogDriveDocText($drive->exportDocument((string) $file['id'])));
            } elseif ($mime === 'application/json' || str_ends_with($base, '.json')) {
                if (isset($file['size']) && (int) $file['size'] > CATALOG_DRIVE_MAX_BYTES) {
                    $skipped[] = ['name' => $name, 'reason' => 'file too large']; continue;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'madar-catalog-');
                if ($tmp === false) throw new RuntimeException('temporary file unavailable');
                try {
                    $received = $drive->downloadTo((string) $file['id'], $tmp, CATALOG_DRIVE_MAX_BYTES);
                    $bytes += $received;
                    $raw = (string) file_get_contents($tmp, false, null, 0, CATALOG_DRIVE_MAX_BYTES + 1);
                } finally { @unlink($tmp); }
                $decoded = json_decode($raw, true, 128);
                $data = is_array($decoded) ? $decoded : null;
            } else {
                $skipped[] = ['name' => $name, 'reason' => 'not JSON or a Google Doc']; continue;
            }
        } catch (Throwable $error) {
            $skipped[] = ['name' => $name, 'reason' => $error->getMessage()]; continue;
        }
        if ($data === null) { $skipped[] = ['name' => $name, 'reason' => 'no JSON object found']; continue; }
        $key = preg_replace('/\.json$/i', '', $base) ?? $base;
        // A normal package file carries the manifest/schema at its top level;
        // flatten those so the importer sees them next to the file-shaped data.
        foreach (['schemaVersion', 'importManifest', 'manifest'] as $top) {
            if (array_key_exists($top, $data) && !array_key_exists($top, $package)) $package[$top] = $data[$top];
        }
        // A file named content-duration-metadata.json often wraps its list in a
        // matching key; unwrap that one level so the importer sees the records.
        $payload = $data;
        if (isset($data[$key]) && is_array($data[$key]) && array_is_list($data[$key])) $payload = $data[$key];
        $package[$key] = $payload;
        $files[] = ['id' => $file['id'], 'name' => $name, 'path' => $file['path'], 'mimeType' => $mime];
    }
    return ['package' => $package, 'files' => $files, 'skipped' => $skipped, 'bytes' => $bytes,
        'truncated' => $inventory['truncated']];
}

/** Preview reading a Drive folder and validating the package it forms. */
function catalogDrivePreview(PDO $db, array $context, string $folderId): array
{
    $read = catalogDriveReadPackage($folderId);
    if ($read['package'] === []) throw new InvalidArgumentException('No JSON package files were found in that folder');
    $result = catalogImportRun($db, $read['package'], $context);
    return ['folderId' => catalogDriveFolderId($folderId), 'files' => $read['files'], 'skipped' => $read['skipped'],
        'truncated' => $read['truncated'], 'bytes' => $read['bytes']] + $result;
}

function catalogDriveCommit(PDO $db, array $context, string $folderId, string $confirmation): array
{
    $read = catalogDriveReadPackage($folderId);
    if ($read['package'] === []) throw new InvalidArgumentException('No JSON package files were found in that folder');
    $result = catalogImportRun($db, $read['package'], $context, $confirmation);
    return ['folderId' => catalogDriveFolderId($folderId), 'files' => $read['files']] + $result;
}
