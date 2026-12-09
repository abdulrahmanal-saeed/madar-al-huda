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
const CATALOG_DRIVE_MAX_TOTAL_BYTES = 8388608;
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

/** Read one Drive file into memory, with the hashes needed by the manifest. */
function catalogDriveReadEntry(AcademyDriveClient $drive, array $file, int &$totalBytes): ?array
{
    $name = (string) $file['name'];
    $path = (string) $file['path'];
    $mime = (string) $file['mimeType'];
    $base = strtolower($name);
    if ($mime === 'application/vnd.google-apps.document') {
        $document = $drive->exportDocument((string) $file['id']);
        $text = catalogDriveDocText($document);
        $data = catalogDriveJsonFromText($text);
        $bytes = strlen($text);
        $totalBytes += $bytes;
        return ['id' => (string) $file['id'], 'name' => $name, 'path' => $path, 'mimeType' => $mime, 'bytes' => $bytes, 'data' => $data,
            'hashRaw' => null, 'hashText' => hash('sha256', $text),
            'hashJson' => $data === null ? null : hash('sha256', catalogJson($data))];
    }
    if ($mime !== 'application/json' && !str_ends_with($base, '.json')) return null;
    if (isset($file['size']) && (int) $file['size'] > CATALOG_DRIVE_MAX_BYTES) throw new RuntimeException('file too large');
    $tmp = tempnam(sys_get_temp_dir(), 'madar-catalog-');
    if ($tmp === false) throw new RuntimeException('temporary file unavailable');
    try {
        $received = $drive->downloadTo((string) $file['id'], $tmp, CATALOG_DRIVE_MAX_BYTES);
        $raw = (string) file_get_contents($tmp);
    } finally { @unlink($tmp); }
    $totalBytes += $received;
    $decoded = json_decode($raw, true, 128);
    return ['id' => (string) $file['id'], 'name' => $name, 'path' => $path, 'mimeType' => $mime, 'bytes' => $received,
        'data' => is_array($decoded) ? $decoded : null, 'hashRaw' => hash('sha256', $raw), 'hashText' => null,
        'hashJson' => is_array($decoded) ? hash('sha256', catalogJson($decoded)) : null];
}

/** Normalize the manifest's files list to name/path/sha/size/hashBasis entries. */
function catalogDriveManifestFiles(array $manifest): array
{
    $files = [];
    $node = $manifest['files'] ?? [];
    if (!is_array($node)) $node = [];
    foreach ($node as $name => $spec) {
        if (is_string($spec)) $spec = ['sha256' => $spec];
        if (!is_array($spec)) $spec = [];
        $file = $spec;
        $file['name'] = (string) ($spec['name'] ?? (is_string($name) ? $name : ''));
        if ($file['name'] === '') continue;
        $file['path'] = isset($spec['path']) ? (string) $spec['path'] : null;
        $file['sha256'] = isset($spec['sha256']) ? strtolower((string) $spec['sha256']) : null;
        $file['size'] = isset($spec['size']) ? (int) $spec['size'] : null;
        $file['hashBasis'] = isset($spec['hashBasis']) ? (string) $spec['hashBasis'] : null;
        $files[] = $file;
    }
    // A required-files list can add entries that are not described under files.
    foreach (is_array($manifest['requiredFiles'] ?? null) ? $manifest['requiredFiles'] : [] as $name) {
        if (!is_string($name) || $name === '') continue;
        $found = false;
        foreach ($files as $file) if ($file['name'] === $name) { $found = true; break; }
        if (!$found) $files[] = ['name' => $name, 'path' => null, 'sha256' => null, 'size' => null, 'hashBasis' => null];
    }
    return $files;
}

/**
 * Reads and verifies a package from a Drive folder.
 *
 * Verification rules:
 * - JSON files: SHA-256 of the exact downloaded bytes.
 * - Google Docs: the API has no binary file; SHA-256 is computed over the
 *   extracted UTF-8 document text by default, or over canonical JSON when the
 *   manifest says hashBasis=json. A Doc hash without a basis is treated as text.
 * - Every file listed in the manifest is required. Missing, unreadable,
 *   duplicated or hash-mismatched files block the import.
 * - The whole package has a total byte cap, Docs included.
 */
function catalogDriveReadPackage(string $folderId): array
{
    $folderId = catalogDriveFolderId($folderId);
    $drive = catalogDriveClient();
    $inventory = catalogDriveInventory($folderId);
    $errors = [];
    $conflicts = [];
    $missing = [];
    $verified = [];
    $files = [];
    $skipped = [];
    if ($inventory['truncated']) $errors[] = 'The folder inventory was truncated; narrow the folder or raise the limit manually.';
    $entries = [];
    $byName = [];
    $totalBytes = 0;
    foreach ($inventory['files'] as $file) {
        $name = (string) $file['name'];
        $lower = strtolower($name);
        try {
            $entry = catalogDriveReadEntry($drive, $file, $totalBytes);
        } catch (Throwable $error) {
            $errors[] = 'Could not read required file ' . $file['path'] . ': ' . $error->getMessage();
            $skipped[] = ['name' => $name, 'reason' => $error->getMessage()];
            continue;
        }
        if ($entry === null) { $skipped[] = ['name' => $name, 'reason' => 'not JSON or a Google Doc']; continue; }
        $entries[] = $entry;
        $byName[strtolower(basename($name))][] = $entry;
        if ($totalBytes > CATALOG_DRIVE_MAX_TOTAL_BYTES) {
            $errors[] = 'The package exceeds the total limit of ' . CATALOG_DRIVE_MAX_TOTAL_BYTES . ' bytes (Google Docs included).';
            break;
        }
    }
    // The manifest is mandatory for a Drive commit: it names required files and their hashes.
    $manifestEntry = null;
    foreach ($entries as $entry) if (strtolower($entry['name']) === 'import-manifest.json') { $manifestEntry = $entry; break; }
    if ($manifestEntry === null || !is_array($manifestEntry['data'])) {
        $errors[] = 'import-manifest.json is missing or is not a JSON object; a Drive package cannot be committed without it.';
        return ['package' => [], 'files' => $files, 'skipped' => $skipped, 'errors' => $errors, 'conflicts' => $conflicts,
            'missing' => $missing, 'verified' => [], 'bytes' => $totalBytes, 'truncated' => $inventory['truncated']];
    }
    $manifest = $manifestEntry['data'];
    $specs = catalogDriveManifestFiles($manifest);
    if ($specs === []) $errors[] = 'The manifest does not list any package file.';
    // Duplicate basenames are a conflict unless the manifest gives distinct paths.
    $matched = [];
    foreach ($specs as $spec) {
        $candidates = [];
        foreach ($entries as $entry) {
            if ($spec['path'] !== null && $spec['path'] !== '') {
                if ($entry['path'] === $spec['path'] || $entry['name'] === $spec['path']) $candidates[] = $entry;
            } elseif (strtolower($entry['name']) === strtolower($spec['name'])) {
                $candidates[] = $entry;
            }
        }
        if ($candidates === []) { $missing[] = $spec['name']; $errors[] = 'Required file is missing: ' . $spec['name']; continue; }
        if (count($candidates) > 1) {
            $conflicts[] = $spec['name'];
            $errors[] = 'Required file name is ambiguous across folders: ' . $spec['name'];
            continue;
        }
        $entry = $candidates[0];
        if (!is_array($entry['data'])) { $errors[] = 'File does not contain a JSON object: ' . $entry['path']; continue; }
        if ($spec['sha256'] !== null && $spec['sha256'] !== '') {
            if (preg_match('/^[a-f0-9]{64}$/', $spec['sha256']) !== 1) {
                $errors[] = 'Manifest sha256 is malformed for ' . $spec['name'];
                continue;
            }
            $basis = $spec['hashBasis'] ?? ($entry['mimeType'] === 'application/vnd.google-apps.document' ? 'text' : 'raw');
            $actual = match ($basis) {
                'raw' => $entry['hashRaw'],
                'json' => $entry['hashJson'],
                'text', 'docs-text' => $entry['hashText'],
                default => null,
            };
            if ($actual === null) { $errors[] = 'Cannot verify hash basis "' . $basis . '" for ' . $spec['name']; continue; }
            if (!hash_equals($spec['sha256'], $actual)) {
                $errors[] = 'SHA-256 mismatch for ' . $spec['name'] . ' (' . $basis . ')';
                continue;
            }
            $verified[] = ['name' => $spec['name'], 'basis' => $basis, 'sha256' => $actual];
        }
        if ($spec['size'] !== null && $entry['bytes'] !== $spec['size']) {
            $errors[] = 'Size mismatch for ' . $spec['name'] . ': expected ' . $spec['size'] . ', got ' . $entry['bytes'];
            continue;
        }
        $matched[] = $entry;
    }
    // Two different files must not collapse to one package key.
    $package = [];
    $keys = [];
    foreach ($matched as $entry) {
        $key = preg_replace('/\.json$/i', '', strtolower($entry['name'])) ?? strtolower($entry['name']);
        if (isset($keys[$key])) {
            $conflicts[] = $entry['name'];
            $errors[] = 'Two files would map to the same package key "' . $key . '": ' . $entry['name'];
            continue;
        }
        $keys[$key] = true;
        $data = $entry['data'];
        foreach (['schemaVersion', 'importManifest', 'manifest'] as $top) {
            if (array_key_exists($top, $data) && !array_key_exists($top, $package)) $package[$top] = $data[$top];
        }
        $payload = $data;
        if (isset($data[$key]) && is_array($data[$key]) && array_is_list($data[$key])) $payload = $data[$key];
        $package[$key] = $payload;
        $files[] = ['id' => $entry['id'] ?? null, 'name' => $entry['name'], 'path' => $entry['path'],
            'mimeType' => $entry['mimeType'], 'bytes' => $entry['bytes']];
    }
    if (!isset($package['importManifest'])) $package['importManifest'] = $manifest;
    if (!isset($package['schemaVersion']) && isset($manifest['schemaVersion'])) $package['schemaVersion'] = $manifest['schemaVersion'];
    return ['package' => $package, 'files' => $files, 'skipped' => $skipped, 'errors' => $errors, 'conflicts' => $conflicts,
        'missing' => $missing, 'verified' => $verified, 'bytes' => $totalBytes, 'truncated' => $inventory['truncated']];
}

/** Preview reading a Drive folder and validating the package it forms. */
function catalogDrivePreview(PDO $db, array $context, string $folderId): array
{
    $read = catalogDriveReadPackage($folderId);
    $driveReport = ['folderId' => catalogDriveFolderId($folderId), 'files' => $read['files'], 'skipped' => $read['skipped'],
        'errors' => $read['errors'], 'conflicts' => $read['conflicts'], 'missing' => $read['missing'],
        'verified' => $read['verified'], 'bytes' => $read['bytes'], 'truncated' => $read['truncated']];
    if ($read['errors'] !== [] || $read['package'] === []) {
        return $driveReport + ['success' => false, 'valid' => false, 'saved' => false, 'published' => false,
            'confirmationRequired' => false, 'errors' => $read['errors']];
    }
    $result = catalogImportRun($db, $read['package'], $context);
    return $driveReport + $result;
}

function catalogDriveCommit(PDO $db, array $context, string $folderId, string $confirmation): array
{
    $read = catalogDriveReadPackage($folderId);
    if ($read['errors'] !== [] || $read['package'] === []) {
        throw new InvalidArgumentException('The Drive package is incomplete or unreadable: ' . implode('; ', $read['errors']));
    }
    $result = catalogImportRun($db, $read['package'], $context, $confirmation);
    return ['folderId' => catalogDriveFolderId($folderId), 'files' => $read['files'], 'verified' => $read['verified']] + $result;
}
