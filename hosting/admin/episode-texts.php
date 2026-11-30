<?php
declare(strict_types=1);

/*
 * Written text for episodes (prophet stories and the dashboard's library
 * series, such as the Seerah or the Companions), so the app can offer
 * «read» beside «listen» and «watch».
 *
 * Texts live in their own table, not in the library JSON, so long stories
 * never push the library feed past the size the app accepts. Each row has
 * a draft and a published copy; publishing the library publishes the texts
 * with it. The app reads a small index (?feed=episode-texts) and fetches one
 * text at a time (?feed=episode-text&series=…&episode=…).
 */

const EPISODE_TEXT_MAX_CHARS = 60000;
const EPISODE_TEXT_BULK_MAX = 50;

function episodeTextsTable(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS episode_texts (
        series TEXT NOT NULL,
        episode INTEGER NOT NULL,
        draft_ar TEXT NOT NULL DEFAULT \'\',
        draft_en TEXT NOT NULL DEFAULT \'\',
        published_ar TEXT,
        published_en TEXT,
        updated_at INTEGER NOT NULL DEFAULT 0,
        updated_by TEXT NOT NULL DEFAULT \'\',
        published_at INTEGER,
        PRIMARY KEY (series, episode)
    )');
}

/** Series ids as the app knows them: a prophet id, or "<section>-season-<hex>". */
function episodeTextSeriesId(mixed $value): string
{
    if (!is_string($value) || preg_match('/\A[a-z0-9][a-z0-9-]{0,120}\z/', $value) !== 1) {
        throw new InvalidArgumentException('معرّف السلسلة غير صالح.');
    }
    return $value;
}

function episodeTextNumber(mixed $value): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999]]);
    if ($number === false) throw new InvalidArgumentException('رقم الحلقة غير صالح.');
    return $number;
}

/** Normalises line endings, drops control characters, and enforces the size limit. */
function episodeTextClean(mixed $value): string
{
    if ($value === null) return '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('النص غير صالح.');
    }
    $text = str_replace(["\r\n", "\r"], "\n", $value);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    $text = trim($text);
    if (mb_strlen($text) > EPISODE_TEXT_MAX_CHARS) {
        throw new InvalidArgumentException('النص أطول من الحد المسموح (' . EPISODE_TEXT_MAX_CHARS . ' حرف).');
    }
    return $text;
}

/** Saves the draft text of one episode. Empty Arabic and English remove it on the next publish. */
function episodeTextSave(PDO $db, string $series, int $episode, string $ar, string $en, string $actor): array
{
    episodeTextsTable($db);
    $series = episodeTextSeriesId($series);
    $episode = episodeTextNumber($episode);
    $ar = episodeTextClean($ar);
    $en = episodeTextClean($en);
    if ($ar === '' && $en !== '') {
        throw new InvalidArgumentException('اكتب النص العربي أولًا؛ الإنجليزي اختياري.');
    }
    $db->prepare('INSERT INTO episode_texts (series, episode, draft_ar, draft_en, updated_at, updated_by)
        VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(series, episode) DO UPDATE SET
        draft_ar = excluded.draft_ar, draft_en = excluded.draft_en,
        updated_at = excluded.updated_at, updated_by = excluded.updated_by')
        ->execute([$series, $episode, $ar, $en, time(), mb_substr($actor, 0, 120)]);
    return ['series' => $series, 'episode' => $episode, 'chars' => mb_strlen($ar), 'draft' => true];
}

/** Saves several episodes atomically (all or none). */
function episodeTextSaveMany(PDO $db, array $rows, string $actor): array
{
    if ($rows === [] || count($rows) > EPISODE_TEXT_BULK_MAX) {
        throw new InvalidArgumentException('أرسل من ١ إلى ' . EPISODE_TEXT_BULK_MAX . ' حلقة في المرة.');
    }
    episodeTextsTable($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $saved = [];
        foreach ($rows as $row) {
            if (!is_array($row)) throw new InvalidArgumentException('صف غير صالح.');
            $saved[] = episodeTextSave($db, (string) ($row['series'] ?? ''), (int) ($row['episode'] ?? 0),
                (string) ($row['text_ar'] ?? ''), (string) ($row['text_en'] ?? ''), $actor);
        }
        $db->exec('COMMIT');
        return $saved;
    } catch (Throwable $failure) {
        $db->exec('ROLLBACK');
        throw $failure;
    }
}

function episodeTextGet(PDO $db, string $series, int $episode): ?array
{
    episodeTextsTable($db);
    $query = $db->prepare('SELECT * FROM episode_texts WHERE series = ? AND episode = ?');
    $query->execute([episodeTextSeriesId($series), episodeTextNumber($episode)]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Draft rows of a series, keyed by episode number. */
function episodeTextsFor(PDO $db, string $series): array
{
    episodeTextsTable($db);
    $query = $db->prepare('SELECT * FROM episode_texts WHERE series = ? ORDER BY episode');
    $query->execute([episodeTextSeriesId($series)]);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[(int) $row['episode']] = $row;
    return $rows;
}

/** Whether any draft text differs from its published copy. */
function episodeTextsDirty(PDO $db): bool
{
    episodeTextsTable($db);
    return (bool) $db->query("SELECT 1 FROM episode_texts
        WHERE draft_ar IS NOT COALESCE(published_ar, '') OR draft_en IS NOT COALESCE(published_en, '') LIMIT 1")->fetchColumn();
}

/** Rows for the «changes» list before publishing, in libraryDiff()'s shape. */
function episodeTextChanges(PDO $db): array
{
    episodeTextsTable($db);
    $lines = [];
    foreach ($db->query("SELECT series, episode, draft_ar, published_ar FROM episode_texts
        WHERE draft_ar IS NOT COALESCE(published_ar, '') OR draft_en IS NOT COALESCE(published_en, '')
        ORDER BY series, episode LIMIT 200") as $row) {
        $kind = ($row['published_ar'] ?? '') === '' ? 'added' : ($row['draft_ar'] === '' ? 'removed' : 'changed');
        $lines[] = ['kind' => $kind, 'path' => 'نص الحلقة · ' . $row['series'] . ' · ' . $row['episode'],
            'detail' => mb_substr($row['draft_ar'] !== '' ? $row['draft_ar'] : (string) $row['published_ar'], 0, 80)];
    }
    return $lines;
}

/** Publishes every draft text; called inside the library publish. */
function episodeTextsPublish(PDO $db): int
{
    episodeTextsTable($db);
    $changed = $db->exec("UPDATE episode_texts SET
        published_ar = NULLIF(draft_ar, ''), published_en = NULLIF(draft_en, ''), published_at = " . time() . "
        WHERE draft_ar IS NOT COALESCE(published_ar, '') OR draft_en IS NOT COALESCE(published_en, '')");
    $db->exec("DELETE FROM episode_texts WHERE draft_ar = '' AND draft_en = '' AND published_ar IS NULL");
    return (int) $changed;
}

/** Published texts as the app's index: "series:episode" => version. */
function episodeTextIndex(PDO $db): array
{
    episodeTextsTable($db);
    $index = [];
    foreach ($db->query('SELECT series, episode, published_ar, published_en FROM episode_texts
        WHERE published_ar IS NOT NULL ORDER BY series, episode') as $row) {
        $index[$row['series'] . ':' . $row['episode']] = substr(hash('sha256',
            $row['published_ar'] . "\0" . ($row['published_en'] ?? '')), 0, 16);
    }
    return $index;
}

/** GET ?feed=episode-texts and ?feed=episode-text&series=…&episode=… (published only). */
function serveEpisodeTexts(PDO $db, string $feed): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('Access-Control-Allow-Origin: *');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    if ($feed === 'episode-texts') {
        $body = json_encode(['version' => 1, 'texts' => (object) episodeTextIndex($db)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } else {
        try {
            $row = episodeTextGet($db, (string) ($_GET['series'] ?? ''), (int) ($_GET['episode'] ?? 0));
        } catch (InvalidArgumentException) {
            $row = null;
        }
        if ($row === null || $row['published_ar'] === null) {
            http_response_code(404);
            if ($method === 'GET') echo '{"error":"not_found"}';
            exit;
        }
        $body = json_encode([
            'series' => $row['series'],
            'episode' => (int) $row['episode'],
            'ar' => $row['published_ar'],
            'en' => $row['published_en'] ?? '',
            'publishedAt' => (int) $row['published_at'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    if ($method === 'GET') echo $body;
    exit;
}

/**
 * Every series that can carry texts, with its episodes, from the draft:
 * prophet stories (episodes from the recordings on the server, or from the
 * titles set in the dashboard) and the episodes of custom library sections.
 * Each: ['id', 'title', 'kind', 'episodes' => [number => title]].
 */
function episodeTextCatalog(array $draft, ?string $storyFolder = null): array
{
    $series = [];
    $files = $storyFolder !== null && is_dir($storyFolder) ? (@scandir($storyFolder) ?: []) : [];
    foreach (storyProphets($draft) as $id => [$ar, $en, $aliases]) {
        $tokens = array_map('strtolower', array_merge([$id], is_array($aliases) ? $aliases : []));
        $numbers = [];
        foreach ($files as $file) {
            if (preg_match('/\AMadar-([A-Za-z][A-Za-z-]*)-([0-9]{1,6})\.(mp3|mp4)\z/', $file, $m)
                && in_array(strtolower($m[1]), $tokens, true)) {
                $numbers[(int) $m[2]] = '';
            }
        }
        foreach (($draft['stories'][$id]['episodes'] ?? []) as $number => $title) {
            $numbers[(int) $number] = is_array($title) ? (string) ($title['ar'] ?? '') : '';
        }
        unset($numbers[0]);
        ksort($numbers);
        $series[] = ['id' => (string) $id, 'kind' => 'story',
            'title' => (string) ($draft['stories'][$id]['ar'] ?? '' ?: 'قصة ' . $ar), 'episodes' => $numbers];
    }
    foreach ($draft['appearance']['sections'] ?? [] as $section) {
        if (($section['kind'] ?? '') !== 'links' || !is_string($section['id'] ?? null)) continue;
        foreach ($section['seasons'] ?? [] as $season) {
            if (!is_string($season['id'] ?? null)) continue;
            $episodes = [];
            foreach ($season['episodes'] ?? [] as $row) {
                if (is_int($row['number'] ?? null)) $episodes[$row['number']] = (string) ($row['title']['ar'] ?? '');
            }
            ksort($episodes);
            $series[] = ['id' => $section['id'] . '-' . $season['id'], 'kind' => 'season',
                'title' => (string) ($section['title']['ar'] ?? $section['id']) . ' · ' . (string) ($season['title']['ar'] ?? ''),
                'episodes' => $episodes];
        }
    }
    return $series;
}
