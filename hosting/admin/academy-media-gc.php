<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-media-variants.php';

/*
 * Storage garbage collection for the private Academy media folder.
 *
 * What it knows:
 *  - A lesson media file lives twice under the old design: variants/V-<hex>.<ext> (the verified download) and
 *    Academy-<hex>.<ext> (the served "slot" copy made with link() or copy()). Hostinger's PHP disables link(), so
 *    every fill was a full copy: two physical files for one media. The slot may now point at the variant file
 *    directly (academyMediaFillSlot), and this collector finishes the job for files created before that.
 *  - Nothing here deletes a file that is served, referenced, or needed for a restore unless the owner asks for it
 *    in an explicit mode and a verified copy sits in the quarantine folder first.
 *
 * Modes (default dry run):
 *  - scan:     read-only inventory and sizes (hard links counted once).
 *  - preview:  the exact action list the apply would run, without touching anything.
 *  - apply:    run the safe actions (dedup + temporary files), each one checked again immediately before it runs.
 *  - restore:  put a run's quarantined files back where they were.
 *
 * Safety rules:
 *  - Never runs while a media import holds a live job lease, an upload is open, or a variant download is in flight.
 *  - A dedup only happens when the two files are byte-identical (SHA-256 read from disk, not from the database row).
 *  - The database pointer is switched first, the now-unreferenced copy is removed afterwards, so a request that
 *    arrives in between still finds a servable file.
 *  - Every removed byte is copied to the quarantine folder and verified before the original is unlinked.
 */

const ACADEMY_GC_TEMP_AGE = 3600;
const ACADEMY_GC_QUARANTINE = 'academy-media-quarantine';
const ACADEMY_GC_ARCHIVE = 'academy-media-archive';
const ACADEMY_GC_WALK_LIMIT = 200000;

/** Bytes the file takes on the host: allocated blocks, or its size where the host reports no blocks. */
function academyGcDiskBytes(array $stat): int
{
    $disk = (int) ($stat['blocks'] ?? 0) * 512;
    return $disk > 0 ? $disk : (int) ($stat['size'] ?? 0);
}

/** The private storage folder that holds the quarantine and the archive (the CLI names it explicitly). */
function academyGcStorageRoot(): string
{
    if (defined('ACADEMY_GC_STORAGE')) return (string) constant('ACADEMY_GC_STORAGE');
    if (function_exists('storage')) return storage();
    return dirname(academyMediaDirectory());
}

/** The quarantine folder for deleted-but-restorable files, outside the media folder that is being measured. */
function academyGcQuarantineDir(): string
{
    $dir = academyGcStorageRoot() . '/' . ACADEMY_GC_QUARANTINE;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Quarantine folder unavailable');
    if (is_link($dir)) throw new RuntimeException('Quarantine folder unavailable');
    return $dir;
}

/** @return array{bytes:int, disk:int, files:int} */
function academyGcHash(string $path): string
{
    $hash = @hash_file('sha256', $path);
    if (!is_string($hash) || $hash === '') throw new RuntimeException('could not read ' . basename($path));
    return $hash;
}

/**
 * Every file under the media folder with its inode facts. Symlinks are listed but never followed.
 *
 * @return list<array{rel:string, abs:string, bytes:int, disk:int, ino:int, dev:int, nlink:int, mtime:int, link:bool}>
 */
function academyGcWalk(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) return $out;
    $stack = [''];
    $seen = 0;
    while ($stack !== []) {
        $rel = array_pop($stack);
        $abs = $rel === '' ? $dir : $dir . '/' . $rel;
        $handle = @opendir($abs);
        if ($handle === false) continue;
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $childRel = $rel === '' ? $entry : $rel . '/' . $entry;
            $childAbs = $dir . '/' . $childRel;
            if (is_link($childAbs)) {
                $out[] = ['rel' => $childRel, 'abs' => $childAbs, 'bytes' => 0, 'disk' => 0, 'ino' => 0, 'dev' => 0, 'nlink' => 0, 'mtime' => 0, 'link' => true];
                continue;
            }
            if (is_dir($childAbs)) { $stack[] = $childRel; continue; }
            clearstatcache(true, $childAbs);
            $stat = @stat($childAbs);
            if ($stat === false) continue;
            $out[] = ['rel' => $childRel, 'abs' => $childAbs, 'bytes' => (int) $stat['size'], 'disk' => academyGcDiskBytes($stat),
                'ino' => (int) $stat['ino'], 'dev' => (int) $stat['dev'], 'nlink' => (int) $stat['nlink'], 'mtime' => (int) $stat['mtime'], 'link' => false];
            if (++$seen >= ACADEMY_GC_WALK_LIMIT) { closedir($handle); return $out; }
        }
        closedir($handle);
    }
    return $out;
}

/**
 * Read-only inventory: what the folder holds, categorised, with hard links counted once.
 *
 * Categories:
 *  active      served by academy_media or the selected variant of a slot
 *  required    a ready variant kept for a rename/restore, not selected
 *  duplicate   a second physical copy of a file that is already stored (reclaimable by repointing the slot)
 *  temp        a partial download or an upload that no session owns
 *  orphan      on disk with no database row
 *
 * @return array{totals:array<string,int>, categories:list<array<string,mixed>>, files:list<array<string,mixed>>, duplicates:int}
 */
function academyGcScan(PDO $db, array $opts = []): array
{
    $dir = academyMediaDirectory();
    $slots = [];
    foreach ($db->query("SELECT id, lesson_id, language, type, file, sha256, bytes, status FROM academy_media WHERE file IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $slots[(string) $row['file']] = $row;
    }
    $variants = [];
    foreach ($db->query("SELECT media_id, lesson_id, lang, type, path, sha256, bytes, status, is_active FROM academy_media_variants WHERE path <> ''")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $variants[(string) $row['path']] = $row;
    }
    $activeVariants = [];
    foreach ($variants as $path => $row) if ((int) $row['is_active'] === 1) $activeVariants[$path] = $row;
    unset($activeVariants); // listed only to keep the intent obvious: selected variants are read from the table above

    $uploads = [];
    foreach ($db->query('SELECT id, created_at FROM academy_media_uploads')->fetchAll(PDO::FETCH_ASSOC) as $row) $uploads['upload-' . $row['id'] . '.part'] = (int) $row['created_at'];

    $files = academyGcWalk($dir);
    $inodes = [];
    $duplicateGroups = [];
    foreach ($files as $index => $file) {
        if ($file['link']) { $files[$index]['category'] = 'unknown'; $files[$index]['reason'] = 'symlink not followed'; continue; }
        $rel = $file['rel'];
        $name = basename($rel);
        $category = 'unknown';
        $reason = '';
        $refs = [];
        if (isset($slots[$rel])) {
            $category = 'active';
            $reason = 'served slot ' . $slots[$rel]['id'];
            $refs[] = 'academy_media:' . $slots[$rel]['id'];
        } elseif (isset($variants[$rel])) {
            $refs[] = 'academy_media_variants:' . $variants[$rel]['media_id'];
            if ((int) $variants[$rel]['is_active'] === 1) {
                $category = 'active';
                $reason = 'selected variant ' . $variants[$rel]['media_id'];
            } elseif ($variants[$rel]['status'] === 'ready') {
                $category = 'required';
                $reason = 'verified variant kept for a later choice or restore';
            } elseif ($variants[$rel]['status'] === 'archived') {
                $category = 'required';
                $reason = 'archived variant (restorable from the archive folder)';
            } else {
                $category = 'required';
                $reason = 'variant record ' . $variants[$rel]['status'];
            }
        } elseif ($name !== '' && (str_starts_with($name, '.part-') || preg_match('/\Aupload-[a-f0-9]{32}\.part\z/', $name) === 1 || str_contains($name, '.gc-tmp-'))) {
            $age = time() - $file['mtime'];
            $owned = isset($uploads[$name]) && (time() - $uploads[$name]) < ACADEMY_MEDIA_UPLOAD_TTL;
            $category = $owned ? 'temp' : 'temp';
            $reason = $owned ? 'open upload session' : 'leftover partial file (' . intdiv(max(0, $age), 60) . ' min old)';
            $files[$index]['safe'] = !$owned && $age > ACADEMY_GC_TEMP_AGE;
        } else {
            $category = 'orphan';
            $reason = 'no database row points at this file';
        }
        $files[$index]['category'] = $category;
        $files[$index]['reason'] = $reason;
        $files[$index]['refs'] = $refs;
        $inodes[$file['dev'] . ':' . $file['ino']] = true;
        if ($category === 'active' || $category === 'required') {
            // Group the physical copies by content so a second copy can be recognised.
            $row = $slots[$rel] ?? $variants[$rel] ?? null;
            if ($row !== null && is_string($row['sha256'] ?? null) && $row['sha256'] !== '') {
                $duplicateGroups[$row['sha256']][] = $rel;
            }
        }
    }

    // A slot and a variant that share one SHA-256 are one file stored twice when their inodes differ.
    $duplicates = 0;
    $reclaimable = 0;
    foreach ($duplicateGroups as $sha => $rels) {
        if (count($rels) < 2) continue;
        $unique = [];
        foreach ($rels as $rel) {
            $path = $dir . '/' . $rel;
            $stat = @stat($path);
            if ($stat === false) continue;
            $key = $stat['dev'] . ':' . $stat['ino'];
            if (!isset($unique[$key])) $unique[$key] = ['rel' => $rel, 'disk' => academyGcDiskBytes($stat), 'bytes' => (int) $stat['size']];
        }
        if (count($unique) < 2) continue;
        // Keep the variant (the verified source); every additional copy is reclaimable.
        $keptVariant = null;
        foreach ($unique as $entry) if (isset($variants[$entry['rel']])) { $keptVariant = $entry['rel']; break; }
        if ($keptVariant === null) continue;
        foreach ($unique as $entry) {
            if ($entry['rel'] === $keptVariant) continue;
            if (!isset($slots[$entry['rel']])) continue; // only a served slot copy is safe to drop
            if (($slots[$entry['rel']]['sha256'] ?? '') !== $sha) continue;
            $duplicates++;
            $reclaimable += $entry['disk'];
        }
    }

    $totals = ['files' => 0, 'logicalBytes' => 0, 'physicalBytes' => 0, 'uniqueInodes' => count($inodes)];
    $byCategory = [];
    $seenInode = [];
    foreach ($files as $file) {
        $totals['files']++;
        $totals['logicalBytes'] += $file['bytes'];
        $key = $file['dev'] . ':' . $file['ino'];
        $isNew = !isset($seenInode[$key]);
        if ($isNew) { $seenInode[$key] = true; $totals['physicalBytes'] += $file['disk']; }
        $cat = $file['category'];
        $byCategory[$cat] ??= ['category' => $cat, 'files' => 0, 'logicalBytes' => 0, 'physicalBytes' => 0];
        $byCategory[$cat]['files']++;
        $byCategory[$cat]['logicalBytes'] += $file['bytes'];
        if ($isNew) $byCategory[$cat]['physicalBytes'] += $file['disk'];
    }
    ksort($byCategory);
    $tempBytes = 0;
    foreach ($files as $file) if ($file['category'] === 'temp' && !empty($file['safe'])) $tempBytes += $file['disk'];
    $activeBytes = ($byCategory['active']['physicalBytes'] ?? 0);
    $requiredBytes = ($byCategory['required']['physicalBytes'] ?? 0);
    $totals['activeBytes'] = $activeBytes;
    $totals['supersededBytes'] = $requiredBytes;
    $totals['duplicateBytes'] = $reclaimable;
    $totals['temporaryBytes'] = $tempBytes;
    $totals['orphanBytes'] = ($byCategory['orphan']['physicalBytes'] ?? 0);
    $totals['reclaimableBytes'] = $reclaimable + $tempBytes;
    $totals['quarantineBytes'] = academyGcFolderBytes(academyGcQuarantineDir());

    usort($files, static fn (array $a, array $b): int => $b['disk'] <=> $a['disk']);
    return ['totals' => $totals, 'categories' => array_values($byCategory), 'files' => $files, 'duplicates' => $duplicates,
        'mediaDir' => $dir, 'freeBytes' => (int) (@disk_free_space($dir) ?: 0), 'scannedAt' => time()];
}

function academyGcFolderBytes(string $dir): int
{
    $total = 0;
    foreach (academyGcWalk($dir) as $file) $total += $file['bytes'];
    return $total;
}

/** Refuses to touch the folder while an import, an upload or a download is in flight. */
function academyGcAssertIdle(PDO $db): void
{
    $now = time();
    $live = $db->prepare("SELECT id FROM academy_import_jobs WHERE status IN ('running','queued') AND (lease_until > ? OR updated_at > ?) LIMIT 1");
    $live->execute([$now, $now - 600]);
    if ($live->fetchColumn() !== false) throw new RuntimeException('an import job is running; wait for it to finish before cleaning storage');
    $upload = $db->prepare('SELECT id FROM academy_media_uploads WHERE created_at > ? LIMIT 1');
    $upload->execute([$now - ACADEMY_MEDIA_UPLOAD_TTL]);
    if ($upload->fetchColumn() !== false) throw new RuntimeException('an upload is open; finish or drop it before cleaning storage');
    $downloading = $db->prepare("SELECT media_id FROM academy_media_variants WHERE status = 'downloading' AND updated_at > ? LIMIT 1");
    $downloading->execute([$now - 900]);
    if ($downloading->fetchColumn() !== false) throw new RuntimeException('a media download is in flight; try again when it ends');
    $part = glob(academyMediaVariantDirectory() . '/.part-*') ?: [];
    foreach ($part as $path) if (time() - (int) @filemtime($path) < ACADEMY_GC_TEMP_AGE) throw new RuntimeException('a media download is in flight; try again when it ends');
}

/**
 * The actions the apply would run. Only two kinds are produced:
 *  repoint_slot  the served slot file is a byte-identical copy of the selected variant: point the slot at the
 *                variant and drop the copy (the delivered bytes never change).
 *  temp          a partial file no session owns.
 *  archive       a verified but not selected variant, moved to the archive folder (only when asked for).
 *
 * @param array{includeSuperseded?:bool} $opts
 * @return list<array<string,mixed>>
 */
function academyGcPlan(PDO $db, array $opts = []): array
{
    $dir = academyMediaDirectory();
    $scan = academyGcScan($db);
    $slots = [];
    foreach ($db->query("SELECT id, lesson_id, language, type, file, sha256, bytes, status FROM academy_media WHERE file IS NOT NULL AND status = 'ready'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $slots[(string) $row['file']] = $row;
    }
    $variants = [];
    foreach ($db->query("SELECT * FROM academy_media_variants WHERE path <> ''")->fetchAll(PDO::FETCH_ASSOC) as $row) $variants[(string) $row['path']] = $row;
    $active = [];
    foreach ($variants as $path => $row) if ((int) $row['is_active'] === 1) $active[$row['lesson_id'] . '|' . strtolower((string) $row['lang']) . '|' . $row['type']] = $row;

    $plan = [];
    foreach ($scan['files'] as $file) {
        if ($file['category'] === 'temp' && !empty($file['safe'])) {
            $plan[] = ['action' => 'temp', 'path' => $file['rel'], 'bytes' => $file['bytes'], 'disk' => $file['disk'],
                'reason' => $file['reason'], 'detail' => 'partial file with no owner'];
        }
    }
    foreach ($slots as $rel => $slot) {
        if (!preg_match('/\AAcademy-[a-f0-9]{32}\.(mp3|mp4|vtt)\z/', $rel)) continue; // already pointing at a variant
        $slotAbs = $dir . '/' . $rel;
        if (!is_file($slotAbs)) continue;
        $key = $slot['lesson_id'] . '|' . strtolower((string) $slot['language']) . '|' . $slot['type'];
        $variant = $active[$key] ?? null;
        if ($variant === null) continue;
        $variantAbs = $dir . '/' . $variant['path'];
        if (!is_file($variantAbs)) continue;
        $statSlot = @stat($slotAbs);
        $statVariant = @stat($variantAbs);
        if ($statSlot === false || $statVariant === false) continue;
        if ($statSlot['dev'] === $statVariant['dev'] && $statSlot['ino'] === $statVariant['ino']) continue; // one file, nothing to do
        if ($slot['sha256'] !== $variant['sha256']) continue;
        $plan[] = ['action' => 'repoint_slot', 'path' => $rel, 'slot_id' => $slot['id'], 'variant_path' => $variant['path'],
            'media_id' => $variant['media_id'], 'sha256' => $slot['sha256'], 'bytes' => (int) $statSlot['size'], 'disk' => academyGcDiskBytes($statSlot),
            'reason' => 'the slot copy and the selected variant are the same media', 'detail' => 'point the slot at the variant, keep the variant'];
    }
    if (!empty($opts['includeSuperseded'])) {
        foreach ($variants as $rel => $variant) {
            if ((int) $variant['is_active'] === 1 || $variant['status'] !== 'ready') continue;
            $abs = $dir . '/' . $rel;
            if (!is_file($abs)) continue;
            $stat = @stat($abs);
            if ($stat === false) continue;
            $plan[] = ['action' => 'archive', 'path' => $rel, 'media_id' => $variant['media_id'], 'sha256' => (string) $variant['sha256'],
                'bytes' => (int) $stat['size'], 'disk' => academyGcDiskBytes($stat),
                'reason' => 'verified variant that is not selected', 'detail' => 'move to the archive folder, keep the row for a restore'];
        }
    }
    return $plan;
}

function academyGcRunStart(PDO $db, string $actor, string $mode, string $detail = ''): int
{
    $db->prepare('INSERT INTO academy_media_gc_runs(actor, mode, status, detail, created_at) VALUES (?,?,?,?,?)')
        ->execute([$actor, $mode, 'running', mb_substr($detail, 0, 500), time()]);
    return (int) $db->lastInsertId();
}

function academyGcRunFinish(PDO $db, int $runId, string $status, int $actions, int $saved, string $detail = ''): void
{
    $db->prepare('UPDATE academy_media_gc_runs SET status = ?, actions = ?, bytes_saved = ?, detail = ?, finished_at = ? WHERE id = ?')
        ->execute([$status, $actions, $saved, mb_substr($detail, 0, 500), time(), $runId]);
}

function academyGcRunItem(PDO $db, int $runId, array $item): void
{
    $db->prepare('INSERT INTO academy_media_gc_items(run_id, action, path, slot_id, quarantine, sha256, bytes, detail) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$runId, (string) $item['action'], (string) $item['path'], (string) ($item['slot_id'] ?? ''), (string) ($item['quarantine'] ?? ''),
            (string) ($item['sha256'] ?? ''), (int) ($item['bytes'] ?? 0), mb_substr((string) ($item['detail'] ?? ''), 0, 500)]);
}

/** Copies a file into the quarantine of a run and returns its relative path there. */
function academyGcQuarantine(PDO $db, int $runId, string $rel, string $abs): string
{
    $target = academyGcQuarantineDir() . '/' . $runId . '/' . $rel;
    $parent = dirname($target);
    if (!is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent)) throw new RuntimeException('quarantine folder unavailable');
    if (!@copy($abs, $target)) throw new RuntimeException('could not copy ' . $rel . ' to the quarantine');
    @chmod($target, 0600);
    clearstatcache(true, $target);
    if ((int) @filesize($target) !== (int) @filesize($abs)) { @unlink($target); throw new RuntimeException('quarantine copy of ' . $rel . ' has a different size'); }
    if (academyGcHash($target) !== academyGcHash($abs)) { @unlink($target); throw new RuntimeException('quarantine copy of ' . $rel . ' has a different checksum'); }
    return $target;
}

/**
 * Runs the plan. Default is a dry run; the caller must ask for apply explicitly and confirm.
 *
 * @param array{apply?:bool, actions?:list<string>, includeSuperseded?:bool, actor?:string, limit?:int} $opts
 * @return array<string,mixed>
 */
function academyGcRun(PDO $db, array $opts = []): array
{
    $actor = (string) ($opts['actor'] ?? 'system');
    $apply = !empty($opts['apply']);
    $wanted = (array) ($opts['actions'] ?? ['repoint_slot', 'temp']);
    $limit = (int) ($opts['limit'] ?? 0);
    $plan = academyGcPlan($db, ['includeSuperseded' => !empty($opts['includeSuperseded'])]);
    $plan = array_values(array_filter($plan, static fn (array $a): bool => in_array($a['action'], $wanted, true)));
    if ($limit > 0) $plan = array_slice($plan, 0, $limit);

    $out = ['mode' => $apply ? 'apply' : 'preview', 'planned' => count($plan), 'done' => 0, 'skipped' => 0, 'failed' => 0,
        'bytesSaved' => 0, 'actions' => [], 'runId' => null];
    if (!$apply) {
        $out['actions'] = array_map(static fn (array $a): array => $a + ['result' => 'would_apply'], $plan);
        return $out;
    }
    if (getenv('MADAR_M1') === '1') {
        // The current GC plan cannot establish all retained and scheduled references.
        throw new RuntimeException('Media dependency inventory incomplete. Preview only.');
    }
    academyGcAssertIdle($db);
    $runId = academyGcRunStart($db, $actor, 'apply', json_encode(['actions' => $wanted, 'planned' => count($plan)], JSON_UNESCAPED_UNICODE) ?: '');
    $out['runId'] = $runId;
    $dir = academyMediaDirectory();
    foreach ($plan as $action) {
        $record = $action;
        try {
            $abs = $dir . '/' . $action['path'];
            if (!is_file($abs)) { $record['result'] = 'skip_missing'; $out['skipped']++; $out['actions'][] = $record; continue; }
            if ($action['action'] === 'temp') {
                $quarantine = academyGcQuarantine($db, $runId, $action['path'], $abs);
                if (!@unlink($abs)) throw new RuntimeException('could not remove ' . $action['path']);
                $record['result'] = 'removed';
                $record['quarantine'] = $quarantine;
                $out['bytesSaved'] += (int) $action['disk'];
                $out['done']++;
            } elseif ($action['action'] === 'repoint_slot') {
                $variantAbs = $dir . '/' . $action['variant_path'];
                if (!is_file($variantAbs)) { $record['result'] = 'skip_variant_missing'; $out['skipped']++; $out['actions'][] = $record; continue; }
                $hashSlot = academyGcHash($abs);
                $hashVariant = academyGcHash($variantAbs);
                if ($hashSlot !== $hashVariant || $hashSlot !== $action['sha256']) { $record['result'] = 'skip_hash_mismatch'; $out['skipped']++; $out['actions'][] = $record; continue; }
                $row = $db->prepare('SELECT file, sha256, status FROM academy_media WHERE id = ?');
                $row->execute([$action['slot_id']]);
                $current = $row->fetch(PDO::FETCH_ASSOC);
                if ($current === false || $current['file'] !== $action['path'] || $current['status'] !== 'ready') { $record['result'] = 'skip_db_changed'; $out['skipped']++; $out['actions'][] = $record; continue; }
                $variantRow = $db->prepare('SELECT path, sha256, is_active, status FROM academy_media_variants WHERE media_id = ?');
                $variantRow->execute([$action['media_id']]);
                $variant = $variantRow->fetch(PDO::FETCH_ASSOC);
                if ($variant === false || (int) $variant['is_active'] !== 1 || $variant['path'] !== $action['variant_path']) { $record['result'] = 'skip_variant_changed'; $out['skipped']++; $out['actions'][] = $record; continue; }
                $quarantine = academyGcQuarantine($db, $runId, $action['path'], $abs);
                // The pointer moves first: a request that arrives in between still finds the variant file.
                $db->prepare('UPDATE academy_media SET file = ?, updated_at = ? WHERE id = ?')->execute([$action['variant_path'], time(), $action['slot_id']]);
                if (!@unlink($abs)) throw new RuntimeException('could not remove ' . $action['path']);
                $record['result'] = 'repointed';
                $record['quarantine'] = $quarantine;
                $out['bytesSaved'] += (int) $action['disk'];
                $out['done']++;
            } elseif ($action['action'] === 'archive') {
                $archiveDir = academyGcStorageRoot() . '/' . ACADEMY_GC_ARCHIVE . '/' . $runId;
                $target = $archiveDir . '/' . $action['path'];
                if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0700, true) && !is_dir(dirname($target))) throw new RuntimeException('archive folder unavailable');
                if (!@copy($abs, $target)) throw new RuntimeException('could not archive ' . $action['path']);
                @chmod($target, 0600);
                if (academyGcHash($target) !== academyGcHash($abs)) { @unlink($target); throw new RuntimeException('archive copy of ' . $action['path'] . ' has a different checksum'); }
                $db->prepare("UPDATE academy_media_variants SET status = 'archived', updated_at = ? WHERE media_id = ?")->execute([time(), $action['media_id']]);
                if (!@unlink($abs)) throw new RuntimeException('could not remove ' . $action['path']);
                $record['result'] = 'archived';
                $record['quarantine'] = $target;
                $out['bytesSaved'] += (int) $action['disk'];
                $out['done']++;
            } else {
                $record['result'] = 'unknown_action';
                $out['skipped']++;
            }
        } catch (Throwable $error) {
            $record['result'] = 'failed';
            $record['detail'] = $error->getMessage();
            $out['failed']++;
        }
        academyGcRunItem($db, $runId, $record);
        $out['actions'][] = $record;
    }
    academyGcRunFinish($db, $runId, $out['failed'] > 0 ? 'partial' : 'done', $out['done'], $out['bytesSaved']);
    return $out;
}

/** The cleaning history, newest first. */
function academyGcRuns(PDO $db, int $limit = 20): array
{
    $rows = $db->query('SELECT id, actor, mode, status, actions, bytes_saved, detail, created_at, finished_at FROM academy_media_gc_runs ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $count = $db->prepare('SELECT COUNT(*) FROM academy_media_gc_items WHERE run_id = ? AND restored_at IS NULL');
        $count->execute([$row['id']]);
        $row['restorable'] = (int) $count->fetchColumn();
    }
    unset($row);
    return $rows;
}

/** Check the audit sink before filesystem writes. Never overwrite a newer slot. */
function academyGcAuditedRestore(PDO $db, array $item, string $dir, string $source): void
{
    $parts = explode('/', (string) $item['path']);
    $target = $dir;
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..' || strpbrk($part, "\\:") !== false) {
            throw new RuntimeException('Invalid restoration path');
        }
        $target .= '/' . $part;
        if (is_link($target)) throw new RuntimeException('Restore requires an unlinked target');
    }
    $digest = academyGcHash($source);
    $created = false;
    try {
        academyTx($db, static function () use ($db, $item, $source, $target, $digest, &$created): void {
            $mark = $db->prepare('UPDATE academy_media_gc_items SET restored_at=? WHERE id=? AND restored_at IS NULL');
            $mark->execute([time(), $item['id']]);
            if ($mark->rowCount() !== 1) throw new RuntimeException('Restore already claimed');
            if ($item['action'] === 'repoint_slot' && (string) $item['slot_id'] !== '') {
                $slot = $db->prepare('UPDATE academy_media SET file=?,updated_at=? WHERE id=? AND sha256=?');
                $slot->execute([$item['path'], time(), $item['slot_id'], $digest]);
                if ($slot->rowCount() !== 1) throw new RuntimeException('Restore target changed');
            }
            if (!file_exists($target)) {
                if (!is_dir(dirname($target))) @mkdir(dirname($target), 0700, true);
                $out = @fopen($target, 'xb');
                if (!$out) throw new RuntimeException('Restore target unavailable');
                $created = true;
                try {
                    @chmod($target, 0600);
                    $in = @fopen($source, 'rb');
                    if (!$in) throw new RuntimeException('Archived file unavailable');
                    try { stream_copy_to_stream($in, $out); } finally { fclose($in); }
                } finally { fclose($out); }
            }
            if (!hash_equals($digest, academyGcHash($target))) throw new RuntimeException('Restore content mismatch');
        });
    } catch (Throwable $e) {
        if ($created) @unlink($target);
        throw $e;
    }
}

/** Puts a run's files back: the quarantined bytes return to their path and the database points at them again. */
function academyGcRestore(PDO $db, string $actor, int $runId): array
{
    $audited = getenv('MADAR_M1') === '1';
    if ($audited) {
        require_once __DIR__ . '/m1.php';
        m1Boot($db);
    }
    $items = $db->prepare('SELECT * FROM academy_media_gc_items WHERE run_id = ? AND restored_at IS NULL ORDER BY id');
    $items->execute([$runId]);
    $restored = 0;
    $failed = 0;
    $detail = [];
    $dir = academyMediaDirectory();
    foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $source = (string) $item['quarantine'];
        if ($source === '' || !is_file($source)) { $failed++; $detail[] = basename((string) $item['path']) . ': the archived copy is missing'; continue; }
        if ($item['sha256'] !== '' && academyGcHash($source) !== $item['sha256']) { $failed++; $detail[] = basename((string) $item['path']) . ': the archived copy does not match its checksum'; continue; }
        if ($audited) {
            academyGcAuditedRestore($db, $item, $dir, $source);
            $restored++;
            continue;
        }
        if ($item['action'] === 'repoint_slot') {
            $target = $dir . '/' . $item['path'];
            if (!is_dir(dirname($target))) @mkdir(dirname($target), 0700, true);
            if (!@copy($source, $target)) { $failed++; $detail[] = $item['path'] . ': could not be written back'; continue; }
            @chmod($target, 0600);
            if ((string) $item['slot_id'] !== '') {
                $db->prepare('UPDATE academy_media SET file = ?, updated_at = ? WHERE id = ?')->execute([$item['path'], time(), $item['slot_id']]);
            }
        } else {
            $target = $dir . '/' . $item['path'];
            if (!is_dir(dirname($target))) @mkdir(dirname($target), 0700, true);
            if (!@copy($source, $target)) { $failed++; $detail[] = $item['path'] . ': could not be written back'; continue; }
            @chmod($target, 0600);
        }
        $db->prepare('UPDATE academy_media_gc_items SET restored_at = ? WHERE id = ?')->execute([time(), $item['id']]);
        $restored++;
    }
    return ['runId' => $runId, 'restored' => $restored, 'failed' => $failed, 'problems' => $detail, 'actor' => $actor];
}

/** The dashboard numbers: what is stored, what is wasted, and what a safe clean would free. */
function academyGcStatus(PDO $db): array
{
    $scan = academyGcScan($db);
    return $scan;
}
