<?php
declare(strict_types=1);

/*
 * M4-04 (REQ-032 / REQ-033): one read model for "what is a library series", and the rules that keep it safe to edit.
 *
 * What the shipped app does today (and therefore what must never move):
 *   - a library series is a section of kind "links"; its seasons are keyed "<section id>-<season id>" and ordered by their place in
 *     the list; an episode is identified by its NUMBER and shown in number order;
 *   - playback progress is saved under  learning:<section id>-<season id>:<episode number>  and an episode's written text under
 *     (series id, episode number) — so the number is the playback and transcript reference;
 *   - the file of a recording is a private "Library-<hex>.mp3|mp4" referenced from the published snapshot (never deleted by edits).
 * Consequences kept here: an episode's number and file never change when it is moved; the position is a separate `order` field
 * that the shipped app ignores (it needs a newer release to follow it); a published episode may not be renumbered.
 *
 * Nothing in this file writes anything. It is pure functions over the draft and the published payload (the only I/O is the
 * optional transcript index, which takes the database it is given).
 */

const LIBRARY_LINK_CONTENT_TYPES = ['seerah', 'companions', 'islamic-series'];
const LIBRARY_MAX_ALIASES = 10;

/** The content types of the library, explicit and separate from the series (`section`) and the season/episode below it. */
function libraryContentTypes(): array
{
    return [
        'prophet-story' => ['ar' => 'قصص الأنبياء', 'en' => 'Prophet stories', 'holder' => 'stories'],
        'seerah' => ['ar' => 'السيرة النبوية', 'en' => 'Prophetic biography', 'holder' => 'links'],
        'companions' => ['ar' => 'الصحابة', 'en' => 'Companions', 'holder' => 'links'],
        'islamic-series' => ['ar' => 'سلسلة إسلامية', 'en' => 'Islamic series', 'holder' => 'links'],
    ];
}

/** A legacy name made comparable: lower case, spaces and underscores as dashes. Throws when it cannot be a name. */
function libraryAliasToken(string $alias): string
{
    $token = mb_strtolower(trim($alias), 'UTF-8');
    $token = preg_replace('/[\s_]+/u', '-', $token) ?? '';
    if (preg_match('/\A[\p{L}\p{N}][\p{L}\p{N}-]{1,59}\z/u', $token) !== 1) {
        throw new InvalidArgumentException('الاسم القديم «' . $alias . '» غير صالح؛ استخدم حروفًا وأرقامًا وشرطة (٢ إلى ٦٠ حرفًا).');
    }
    return $token;
}

/** The prophets of the stories, as [id => [ar, en, aliases]]. */
function libraryStoryList(array $payload): array
{
    if (function_exists('storyProphets')) return storyProphets($payload);
    $custom = [];
    foreach ($payload['storyProphets'] ?? [] as $row) {
        if (is_array($row) && is_string($row[0] ?? null) && is_string($row[1] ?? null) && is_string($row[2] ?? null)) {
            $custom[$row[0]] = [$row[1], $row[2], is_array($row[3] ?? null) ? $row[3] : []];
        }
    }
    return $custom;
}

/** The sections of the draft as they are stored (custom series only carry the fields below). */
function libraryLinkSections(array $payload): array
{
    $out = [];
    foreach ($payload['appearance']['sections'] ?? [] as $section) {
        if (is_array($section) && ($section['kind'] ?? null) === 'links' && is_string($section['id'] ?? null)) $out[] = $section;
    }
    return $out;
}

/**
 * Every name that can reach a series or a story, mapped to the things that own it: built-in section ids, custom section
 * ids, their legacy aliases, the prophets of the stories and their file-name aliases.
 *
 * @return array<string, list<array{owner: string, kind: string, via: string}>>
 */
function libraryAliasOwners(array $payload, ?string $replaceSection = null, ?array $replaceAliases = null): array
{
    $owners = [];
    $add = static function (string $token, string $owner, string $kind, string $via) use (&$owners): void {
        $list = $owners[$token] ?? [];
        foreach ($list as $existing) if ($existing['owner'] === $owner && $existing['kind'] === $kind) return;
        $owners[$token][] = ['owner' => $owner, 'kind' => $kind, 'via' => $via];
    };
    foreach (array_keys(defined('BUILTIN_SECTIONS') ? BUILTIN_SECTIONS : []) as $id) $add(mb_strtolower((string) $id, 'UTF-8'), (string) $id, 'builtin', 'id');
    foreach ($payload['appearance']['sections'] ?? [] as $section) {
        if (!is_array($section) || !is_string($section['id'] ?? null) || ($section['kind'] ?? null) === 'builtin') continue;
        $id = $section['id'];
        $add(mb_strtolower($id, 'UTF-8'), $id, 'section', 'id');
        $aliases = $id === $replaceSection && $replaceAliases !== null ? $replaceAliases : ($section['aliases'] ?? []);
        foreach (is_array($aliases) ? $aliases : [] as $alias) {
            if (!is_string($alias)) continue;
            try { $add(libraryAliasToken($alias), $id, 'section', 'alias'); } catch (InvalidArgumentException) { /* a malformed stored alias owns nothing */ }
        }
    }
    foreach (libraryStoryList($payload) as $id => $row) {
        $add(mb_strtolower((string) $id, 'UTF-8'), (string) $id, 'story', 'id');
        foreach ($row[2] ?? [] as $alias) if (is_string($alias)) $add(mb_strtolower($alias, 'UTF-8'), (string) $id, 'story', 'alias');
    }
    return $owners;
}

/** Names that lead to more than one owner. A clean library returns []. */
function libraryAliasCollisions(array $payload): array
{
    $found = [];
    foreach (libraryAliasOwners($payload) as $token => $list) {
        if (count($list) > 1) $found[] = ['name' => $token, 'owners' => $list];
    }
    return $found;
}

/**
 * The aliases a section may be given, or an exception naming what collides. Nothing is stored here.
 *
 * @param list<string> $aliases
 * @return list<string> the normalised aliases
 */
function libraryAssertAliases(array $payload, string $sectionId, array $aliases): array
{
    $section = null;
    foreach (libraryLinkSections($payload) as $candidate) if ($candidate['id'] === $sectionId) $section = $candidate;
    if ($section === null) throw new InvalidArgumentException('السلسلة غير موجودة في المسودة.');
    if (count($aliases) > LIBRARY_MAX_ALIASES) throw new InvalidArgumentException('الحد الأقصى ' . LIBRARY_MAX_ALIASES . ' أسماء قديمة للسلسلة.');
    $clean = [];
    foreach ($aliases as $alias) {
        $token = libraryAliasToken((string) $alias);
        if ($token === mb_strtolower($sectionId, 'UTF-8')) throw new InvalidArgumentException('الاسم «' . $alias . '» هو معرّف السلسلة نفسه.');
        if (in_array($token, $clean, true)) throw new InvalidArgumentException('الاسم القديم «' . $alias . '» مكرر.');
        $clean[] = $token;
    }
    foreach (libraryAliasOwners($payload, $sectionId, $clean) as $token => $list) {
        if (count($list) > 1 && in_array($token, $clean, true)) {
            $names = array_map(static fn (array $o): string => $o['owner'] . ' (' . $o['kind'] . ')', $list);
            throw new InvalidArgumentException('الاسم «' . $token . '» يتعارض مع: ' . implode('، ', $names) . '. اختر اسمًا آخر؛ لن يُحفظ أي تغيير.');
        }
    }
    return $clean;
}

/**
 * What a name opens: found (one owner), ambiguous (several: the old link is never guessed) or unknown.
 *
 * @return array{status: string, id: ?string, kind: ?string, via: ?string, owners: list<array{owner: string, kind: string, via: string}>}
 */
function libraryResolveName(array $payload, string $name): array
{
    try { $token = libraryAliasToken($name); } catch (InvalidArgumentException) { return ['status' => 'unknown', 'id' => null, 'kind' => null, 'via' => null, 'owners' => []]; }
    $list = libraryAliasOwners($payload)[$token] ?? [];
    if ($list === []) return ['status' => 'unknown', 'id' => null, 'kind' => null, 'via' => null, 'owners' => []];
    if (count($list) > 1) return ['status' => 'ambiguous', 'id' => null, 'kind' => null, 'via' => null, 'owners' => $list];
    return ['status' => 'found', 'id' => $list[0]['owner'], 'kind' => $list[0]['kind'], 'via' => $list[0]['via'], 'owners' => $list];
}

/** An episode as the shipped app draws it: its number, files and place. Episodes the app drops (no file) are left out. */
function libraryAppEpisodes(array $season): array
{
    $out = [];
    foreach ($season['episodes'] ?? [] as $episode) {
        if (!is_array($episode) || !is_int($episode['number'] ?? null) || !is_array($episode['media'] ?? null)) continue;
        $files = [];
        foreach (['audio', 'video'] as $format) {
            $file = $episode['media'][$format]['file'] ?? null;
            if (is_string($file)) $files[$format] = $file;
        }
        if ($files !== []) $out[$episode['number']] = ['id' => (string) ($episode['id'] ?? ''), 'number' => $episode['number'], 'files' => $files];
    }
    return $out;
}

/**
 * Every playback key the shipped app can produce from the payload, learning:<section>-<season>:<number>, with what it plays.
 * The key is also where progress and the written text of an episode hang.
 *
 * @return array<string, array{section: string, season: string, series: string, number: int, episode: string, files: array<string, string>}>
 */
function libraryPlaybackKeys(array $payload): array
{
    $keys = [];
    foreach (libraryLinkSections($payload) as $section) {
        foreach ($section['seasons'] ?? [] as $season) {
            $seasonId = $season['id'] ?? null;
            if (!is_string($seasonId) || preg_match('/\Aseason-[a-f0-9]{16}\z/', $seasonId) !== 1) continue;   // the app drops it
            foreach (libraryAppEpisodes($season) as $number => $episode) {
                $series = $section['id'] . '-' . $seasonId;
                $keys['learning:' . $series . ':' . $number] = ['section' => $section['id'], 'season' => $seasonId, 'series' => $series,
                    'number' => $number, 'episode' => $episode['id'], 'files' => $episode['files']];
            }
        }
    }
    ksort($keys, SORT_STRING);   // a map: where a season sits in the list does not change a key
    return $keys;
}

/**
 * A published episode keeps its number. Every episode that exists in the published payload and in the draft (same series,
 * season and episode id) must carry the same number, because the number is where playback progress and the written text hang.
 * Removing an episode and adding another is allowed (a replacement is a visible decision); renumbering is not.
 */
function libraryAssertPlaybackStable(array $draft, ?array $published): void
{
    if ($published === null) return;
    $was = [];
    foreach (libraryLinkSections($published) as $section) {
        foreach ($section['seasons'] ?? [] as $season) {
            foreach ($season['episodes'] ?? [] as $episode) {
                if (is_array($episode) && is_string($episode['id'] ?? null) && is_int($episode['number'] ?? null)) {
                    $was[$section['id'] . '|' . ($season['id'] ?? '') . '|' . $episode['id']] = $episode['number'];
                }
            }
        }
    }
    foreach (libraryLinkSections($draft) as $section) {
        foreach ($section['seasons'] ?? [] as $season) {
            foreach ($season['episodes'] ?? [] as $episode) {
                if (!is_array($episode) || !is_string($episode['id'] ?? null) || !is_int($episode['number'] ?? null)) continue;
                $key = $section['id'] . '|' . ($season['id'] ?? '') . '|' . $episode['id'];
                if (isset($was[$key]) && $was[$key] !== $episode['number']) {
                    throw new InvalidArgumentException('رقم الحلقة المنشورة (' . $was[$key] . ') لا يتغيّر إلى ' . $episode['number']
                        . ': رقمها هو مرجع التقدّم ونصها المكتوب عند المستخدمين. لتغيير مكانها استخدم «نقل الحلقة»، أو احذفها وأضف حلقة جديدة عن قصد.');
                }
            }
        }
    }
}

/** The episodes of a season in the order the owner chose: `order` when set, otherwise the number. */
function libraryDisplayOrder(array $season): array
{
    $episodes = array_values(array_filter($season['episodes'] ?? [], 'is_array'));
    usort($episodes, static function (array $a, array $b): int {
        $order = (is_int($a['order'] ?? null) ? $a['order'] : (int) ($a['number'] ?? 0)) <=> (is_int($b['order'] ?? null) ? $b['order'] : (int) ($b['number'] ?? 0));
        return $order !== 0 ? $order : ((int) ($a['number'] ?? 0) <=> (int) ($b['number'] ?? 0));
    });
    return $episodes;
}

/**
 * Moves one episode up or down inside its season by rewriting `order` (1..n) for the whole season. The number, the id, the
 * files, the titles and the written text are not touched; the playback keys before and after are compared and must be equal.
 */
function libraryEpisodeMove(array $section, string $seasonId, string $episodeId, string $direction): array
{
    if (!in_array($direction, ['up', 'down'], true)) throw new InvalidArgumentException('اتجاه غير صالح.');
    $before = libraryPlaybackKeys(['appearance' => ['sections' => [$section]]]);
    foreach ($section['seasons'] ?? [] as $seasonIndex => $season) {
        if (($season['id'] ?? null) !== $seasonId) continue;
        $ordered = libraryDisplayOrder($season);
        $position = null;
        foreach ($ordered as $i => $episode) if (($episode['id'] ?? null) === $episodeId) $position = $i;
        if ($position === null) throw new InvalidArgumentException('الحلقة غير موجودة في هذا الموسم.');
        $target = $position + ($direction === 'up' ? -1 : 1);
        if (isset($ordered[$target])) [$ordered[$position], $ordered[$target]] = [$ordered[$target], $ordered[$position]];
        $place = [];
        foreach ($ordered as $i => $episode) $place[(string) $episode['id']] = $i + 1;
        foreach ($section['seasons'][$seasonIndex]['episodes'] as $k => $episode) {
            if (is_array($episode)) $section['seasons'][$seasonIndex]['episodes'][$k]['order'] = $place[(string) ($episode['id'] ?? '')] ?? ($k + 1);
        }
        $after = libraryPlaybackKeys(['appearance' => ['sections' => [$section]]]);
        if ($before !== $after) throw new RuntimeException('Moving an episode changed a playback reference; nothing was saved');
        return $section;
    }
    throw new InvalidArgumentException('الموسم غير موجود في هذه السلسلة.');
}

/**
 * The transcript flags of every (series, number): [ "<series>|<number>" => ['draft' => bool, 'published' => bool] ].
 * Reads only; returns [] when the texts table does not exist yet.
 */
function libraryTranscriptIndex(PDO $db): array
{
    try {
        $rows = $db->query('SELECT series, episode, draft_ar, draft_en, published_ar, published_en FROM episode_texts')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        $out[$row['series'] . '|' . (int) $row['episode']] = [
            'draft' => trim((string) $row['draft_ar'] . (string) $row['draft_en']) !== '',
            'published' => trim((string) ($row['published_ar'] ?? '') . (string) ($row['published_en'] ?? '')) !== '',
        ];
    }
    return $out;
}

/**
 * The file name tokens of a story recording ("Madar-Idris-007.mp3" → prophet id and number), or null.
 *
 * @return array{prophet: string, number: int}|null
 */
function libraryStoryEpisode(string $key, array $payload): ?array
{
    if (preg_match('/\A([A-Za-z][A-Za-z-]*)-([0-9]{1,6})\z/', $key, $m) !== 1) return null;
    $token = strtolower($m[1]);
    foreach (libraryStoryList($payload) as $id => $row) {
        $names = [strtolower((string) $id), ...array_map(static fn ($a): string => strtolower((string) $a), $row[2] ?? [])];
        if (in_array($token, $names, true)) return ['prophet' => (string) $id, 'number' => (int) $m[2]];
    }
    return null;
}

/** What happens to the story recordings [$keys] ("Idris-007") if they are hidden from, or shown in, the app. */
function libraryStoryImpact(array $payload, array $keys, array $transcripts, string $mode): array
{
    $rows = [];
    foreach ($keys as $key) {
        $identity = libraryStoryEpisode((string) $key, $payload);
        $text = $identity === null ? null : ($transcripts[$identity['prophet'] . '|' . $identity['number']] ?? null);
        $rows[] = [
            'key' => (string) $key, 'known' => $identity !== null,
            'playback' => $identity === null ? null : 'learning:' . $identity['prophet'] . ':' . $identity['number'],
            'transcript' => $text === null ? 'none' : ($text['published'] ? 'published' : ($text['draft'] ? 'draft' : 'none')),
            'effect' => $mode === 'withdraw'
                ? 'تختفي الحلقة من فهرس التطبيق؛ ويبقى الملف في الأرشيف الخاص ولا يُحذف.'
                : 'تظهر الحلقة في فهرس التطبيق بنفس رقمها ومرجع تشغيلها.',
        ];
    }
    return $rows;
}

/**
 * The read model of the whole library: the explicit content types, the series (custom sections and the prophets), their seasons
 * and episodes with the source, the transcript and the playback references, and the state against the published payload.
 *
 * @param array{transcripts?: array, stories?: array, held?: array} $context stories = live story episodes, held = hidden ones (groupStoryFiles rows)
 */
function libraryCatalog(array $draft, ?array $published, array $context = []): array
{
    $transcripts = $context['transcripts'] ?? [];
    $publishedKeys = $published === null ? [] : libraryPlaybackKeys($published);
    $series = [];
    foreach (libraryLinkSections($draft) as $section) {
        $type = in_array($section['contentType'] ?? null, LIBRARY_LINK_CONTENT_TYPES, true) ? $section['contentType'] : 'islamic-series';
        $seasons = [];
        foreach ($section['seasons'] ?? [] as $season) {
            $episodes = [];
            foreach (libraryDisplayOrder($season) as $episode) {
                $number = is_int($episode['number'] ?? null) ? $episode['number'] : 0;
                $seasonId = (string) ($season['id'] ?? '');
                $seriesId = $section['id'] . '-' . $seasonId;
                $key = 'learning:' . $seriesId . ':' . $number;
                $text = $transcripts[$seriesId . '|' . $number] ?? null;
                $media = [];
                foreach (['audio', 'video'] as $format) {
                    if (is_array($episode['media'][$format] ?? null)) {
                        $media[$format] = ['file' => $episode['media'][$format]['file'] ?? null, 'bytes' => $episode['media'][$format]['bytes'] ?? null,
                            'sha256' => $episode['media'][$format]['sha256'] ?? null];
                    }
                }
                $episodes[] = ['id' => $episode['id'] ?? null, 'number' => $number, 'title' => $episode['title'] ?? null,
                    'order' => is_int($episode['order'] ?? null) ? $episode['order'] : null, 'media' => $media, 'playbackKey' => $key,
                    'transcript' => $text === null ? 'none' : ($text['published'] ? 'published' : ($text['draft'] ? 'draft' : 'none')),
                    'state' => isset($publishedKeys[$key]) ? 'published' : 'draft'];
            }
            $seasons[] = ['id' => $season['id'] ?? null, 'title' => $season['title'] ?? null, 'cover' => $season['cover'] ?? null, 'episodes' => $episodes];
        }
        $series[] = ['id' => $section['id'], 'type' => $type, 'kind' => 'section', 'title' => $section['title'] ?? null, 'visible' => ($section['visible'] ?? true) !== false,
            'aliases' => array_values(array_filter($section['aliases'] ?? [], 'is_string')), 'cover' => $section['cover'] ?? null, 'seasons' => $seasons];
    }
    foreach (libraryStoryList($draft) as $id => $row) {
        $live = [];
        foreach (($context['stories'] ?? []) as $episode) {
            $identity = libraryStoryEpisode((string) $episode['key'], $draft);
            if ($identity !== null && $identity['prophet'] === (string) $id) $live[] = ['key' => $episode['key'], 'number' => $identity['number'], 'files' => array_keys($episode['files']), 'state' => 'live'];
        }
        foreach (($context['held'] ?? []) as $episode) {
            $identity = libraryStoryEpisode((string) $episode['key'], $draft);
            if ($identity !== null && $identity['prophet'] === (string) $id) $live[] = ['key' => $episode['key'], 'number' => $identity['number'], 'files' => array_keys($episode['files']), 'state' => 'held'];
        }
        usort($live, static fn (array $a, array $b): int => $a['number'] <=> $b['number']);
        foreach ($live as &$one) {
            $text = $transcripts[$id . '|' . $one['number']] ?? null;
            $one['playbackKey'] = 'learning:' . $id . ':' . $one['number'];
            $one['transcript'] = $text === null ? 'none' : ($text['published'] ? 'published' : ($text['draft'] ? 'draft' : 'none'));
        }
        unset($one);
        $series[] = ['id' => (string) $id, 'type' => 'prophet-story', 'kind' => 'story', 'title' => ['ar' => $row[0], 'en' => $row[1]], 'visible' => ($draft['stories'][$id]['hidden'] ?? false) !== true,
            'aliases' => array_values(array_filter($row[2] ?? [], 'is_string')), 'cover' => null, 'seasons' => [], 'episodes' => $live,
            'order' => array_values(array_filter($draft['stories'][$id]['order'] ?? [], 'is_int'))];
    }
    return ['types' => libraryContentTypes(), 'series' => $series, 'collisions' => libraryAliasCollisions($draft)];
}

/**
 * What the next publication removes: playback keys that are in the published payload and not in the draft, with the written
 * text each of them carries. Nothing is deleted by this; the files stay in private storage.
 */
function libraryRemovalImpact(array $draft, ?array $published, array $transcripts): array
{
    if ($published === null) return [];
    $now = libraryPlaybackKeys($draft);
    $out = [];
    foreach (libraryPlaybackKeys($published) as $key => $row) {
        if (isset($now[$key])) continue;
        $text = $transcripts[$row['series'] . '|' . $row['number']] ?? null;
        $out[] = ['playbackKey' => $key, 'files' => $row['files'], 'transcript' => $text === null ? 'none' : ($text['published'] ? 'published' : ($text['draft'] ? 'draft' : 'none')),
            'effect' => 'تختفي الحلقة من التطبيق عند التحديث؛ ملفها يبقى محفوظًا ولا يُحذف.'];
    }
    return $out;
}

/** Cover references of the draft that differ from the published ones: a cover is something people SEE (a visual change). */
function libraryCoverChanges(array $draft, ?array $published): array
{
    $covers = static function (?array $payload): array {
        $out = [];
        foreach ($payload === null ? [] : libraryLinkSections($payload) as $section) {
            $out['section:' . $section['id']] = $section['cover'] ?? null;
            foreach ($section['seasons'] ?? [] as $season) $out['season:' . $section['id'] . ':' . ($season['id'] ?? '')] = $season['cover'] ?? null;
        }
        return $out;
    };
    $was = $covers($published);
    $changed = [];
    foreach ($covers($draft) as $key => $cover) {
        if (($was[$key] ?? null) !== $cover) $changed[] = $key;
    }
    return $changed;
}

/**
 * Moves one story episode (by number) in the owner's order for a prophet. The order is a list of numbers kept beside the
 * titles; the recordings, their names, the titles and the written text are not touched, so playback references and
 * transcripts keep pointing at the same episode. The shipped app lists story episodes by number and ignores this list.
 *
 * @param list<int> $known the numbers that exist (recordings and titled episodes)
 */
function libraryStoryMove(array $content, string $prophet, int $number, string $direction, array $known = []): array
{
    if (!isset(libraryStoryList($content)[$prophet])) throw new InvalidArgumentException('اختر قصة صالحة.');
    if (!in_array($direction, ['up', 'down'], true)) throw new InvalidArgumentException('اتجاه غير صالح.');
    $entry = $content['stories'][$prophet] ?? [];
    $numbers = array_map('intval', array_keys($entry['episodes'] ?? []));
    $numbers = array_values(array_unique([...$numbers, ...array_map('intval', $known), ...array_values(array_filter($entry['order'] ?? [], 'is_int'))]));
    sort($numbers);
    if (!in_array($number, $numbers, true)) throw new InvalidArgumentException('الحلقة غير موجودة في هذه القصة.');
    $listed = array_values(array_filter($entry['order'] ?? [], static fn ($n): bool => is_int($n) && in_array($n, $numbers, true)));
    $order = array_values(array_unique([...$listed, ...array_values(array_diff($numbers, $listed))]));
    $at = array_search($number, $order, true);
    $to = $at + ($direction === 'up' ? -1 : 1);
    if (isset($order[$to])) [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
    $entry['order'] = $order;
    $content['stories'][$prophet] = $entry;
    return $content;
}
