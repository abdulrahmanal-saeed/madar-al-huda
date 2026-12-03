<?php
declare(strict_types=1);

/*
 * Verified relationships between a hadith and other content (Quran verses, tafsir, fiqh issues, adhkar, articles, lessons, other hadiths…).
 *
 * A relationship is its own record (kind "relationship") with immutable revisions and the same review lifecycle as every hadith record:
 * draft → pending review → approved → published, each step a human one. It never changes the hadith it is about, and two records are never
 * related because their wording looks alike: only an explicit, evidenced, human-approved record links them.
 *
 *   id            rel-<24 hex>, derived from (source hadith, target type, target id, relation type): the same link cannot exist twice
 *   sourceHadithId the hadith the relationship is shown on (stable id; must exist)
 *   targetType    see HADITH_REL_TARGETS
 *   targetId      the target's own stable id (formats per type, below); must exist before a draft is saved and be published before publication
 *   relationType  exact_narration | excerpt | related_narration | supporting_evidence | thematic
 *   description   bilingual editorial wording (never the hadith's own text)
 *   evidence      what supports the link: a source id and/or a reference and a note
 */

const HADITH_REL_TYPES = ['exact_narration', 'excerpt', 'related_narration', 'supporting_evidence', 'thematic'];
const HADITH_REL_TARGETS = ['quran_verse', 'tafsir', 'fiqh_issue', 'adhkar', 'hisn', 'merit', 'article', 'lesson', 'quiz', 'name_of_allah',
    'seerah_episode', 'companion_story', 'hadith'];
/** Relation types that say "this is the same or part of the same narration". */
const HADITH_REL_NARRATION_TYPES = ['exact_narration', 'excerpt', 'related_narration'];
/** Targets that can carry a narration: another hadith, or the wording of a remembrance (adhkar entry, Hisn al-Muslim topic, a merit of remembrance). */
const HADITH_REL_NARRATION_TARGETS = ['hadith', 'adhkar', 'hisn', 'merit'];
/**
 * The tafsir works a link may point to: the ones the app can open through the Quran service (supabase/functions/quran selects the Arabic
 * Ibn Kathir and al-Tabari editions by these slugs). A new tafsir is added here after review; a tafsir id that is not listed is a broken link.
 */
const HADITH_TAFSIR_REGISTRY = [
    'ar-tafsir-ibn-kathir' => ['ar' => 'تفسير ابن كثير', 'en' => 'Tafsir Ibn Kathir'],
    'ar-tafsir-al-tabari' => ['ar' => 'تفسير الطبري', 'en' => 'Tafsir al-Tabari'],
];
const HADITH_REL_MAX_EVIDENCE = 10;

function hadithRelationshipId(string $sourceHadithId, string $targetType, string $targetId, string $relationType): string
{
    return 'rel-' . substr(hash('sha256', implode("\0", [$sourceHadithId, $targetType, $targetId, $relationType])), 0, 24);
}

/** The canonical form of a target id of this type, or null when it is not written the way that type is. */
function hadithRelationshipTargetId(string $type, mixed $id): ?string
{
    if (!is_string($id) || $id === '' || strlen($id) > 160) return null;
    switch ($type) {
        case 'quran_verse':
            // `surah:ayah` or `surah:from-to`.
            if (preg_match('/^(\d{1,3}):(\d{1,3})(?:-(\d{1,3}))?$/D', $id, $m) !== 1) return null;
            $surah = (int) $m[1];
            $from = (int) $m[2];
            $to = isset($m[3]) ? (int) $m[3] : $from;
            if ($surah < 1 || $surah > 114 || $from < 1 || $to < $from || $to > hadithVerseCount($surah)) return null;
            return $from === $to ? $surah . ':' . $from : $surah . ':' . $from . '-' . $to;
        case 'tafsir':
            // `<tafsir id>:<surah>:<ayah>`: the tafsir must be in HADITH_TAFSIR_REGISTRY (a trusted list, not just a well-formed name) and the verse real.
            if (preg_match('/^([a-z0-9][a-z0-9_-]{0,63}):(\d{1,3}):(\d{1,3})$/D', $id, $m) !== 1 || !isset(HADITH_TAFSIR_REGISTRY[$m[1]])) return null;
            return hadithRelationshipTargetId('quran_verse', $m[2] . ':' . $m[3]) === null ? null : $id;
        case 'hadith':
            return hadithStableId($id) ? $id : null;
        case 'seerah_episode':
        case 'companion_story':
            // `<section id>/<episode id>`.
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\/[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $id) === 1 ? $id : null;
        case 'hisn':
            // A topic's stable id (e.g. "daily", "hisn-1a2b3c4d5e"), never its position in the list.
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $id) === 1 && !ctype_digit($id) ? $id : null;
        default:
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,95}$/D', $id) === 1 ? $id : null;
    }
}

/** Structural errors; an empty list means the record can be saved as a draft (targets are resolved separately, with the database). */
function hadithRelationshipValidate(array $body): array
{
    $errors = [];
    $add = static function (?string $error) use (&$errors): void {
        if ($error !== null) $errors[] = $error;
    };
    $add(hadithKeysError($body, ['id', 'sourceHadithId', 'targetType', 'targetId', 'relationType', 'description', 'evidence'], 'relationship'));
    if (!hadithStableId($body['sourceHadithId'] ?? null)) $errors[] = 'sourceHadithId: a hadith stable id is required';
    $type = $body['targetType'] ?? null;
    if (!in_array($type, HADITH_REL_TARGETS, true)) {
        $errors[] = 'targetType: one of ' . implode(', ', HADITH_REL_TARGETS);
        $type = null;
    }
    $relation = $body['relationType'] ?? null;
    if (!in_array($relation, HADITH_REL_TYPES, true)) $errors[] = 'relationType: one of ' . implode(', ', HADITH_REL_TYPES);
    $target = $type === null ? null : hadithRelationshipTargetId($type, $body['targetId'] ?? null);
    if ($type !== null && $target === null) $errors[] = 'targetId: not a valid ' . $type . ' identifier';
    if ($type !== null && $target !== null && $target !== ($body['targetId'] ?? null)) $errors[] = 'targetId: write it as "' . $target . '"';
    if (in_array($relation, HADITH_REL_NARRATION_TYPES, true) && $type !== null && !in_array($type, HADITH_REL_NARRATION_TARGETS, true)) {
        $errors[] = 'relationType: "' . $relation . '" links a narration to another hadith or to a remembrance (' . implode(', ', HADITH_REL_NARRATION_TARGETS) . '); use supporting_evidence or thematic for a ' . $type;
    }
    if ($type === 'hadith' && ($body['sourceHadithId'] ?? null) === ($body['targetId'] ?? null)) $errors[] = 'targetId: a hadith cannot be related to itself';
    $add(hadithBilingualError($body['description'] ?? null, 'description', true));
    $evidence = $body['evidence'] ?? [];
    if (!is_array($evidence) || !array_is_list($evidence) || count($evidence) > HADITH_REL_MAX_EVIDENCE) {
        $errors[] = 'evidence: a list of at most ' . HADITH_REL_MAX_EVIDENCE . ' entries';
    } else {
        foreach ($evidence as $i => $row) {
            $where = 'evidence[' . $i . ']';
            if (!is_array($row) || array_is_list($row)) { $errors[] = $where . ': object'; continue; }
            $add(hadithKeysError($row, ['sourceId', 'reference', 'note'], $where));
            if (($row['sourceId'] ?? null) !== null && !hadithId($row['sourceId'])) $errors[] = $where . '.sourceId: invalid';
            if (($row['reference'] ?? '') !== '' && (!is_string($row['reference']) || mb_strlen($row['reference']) > 500)) $errors[] = $where . '.reference: text of at most 500';
            $add(hadithBilingualError($row['note'] ?? null, $where . '.note'));
        }
    }
    if (is_string($body['id'] ?? null) && $type !== null && $relation !== null && $target !== null && hadithStableId($body['sourceHadithId'] ?? null)) {
        $expected = hadithRelationshipId($body['sourceHadithId'], $type, $target, (string) $relation);
        if ($body['id'] !== $expected) $errors[] = 'id: for this link it must be "' . $expected . '" (it is derived from the hadith, target and relation type, so a link cannot be saved twice)';
    }
    return $errors;
}

function hadithRelationshipNormalize(array $body): array
{
    $bilingual = static fn (mixed $value): array => [
        'ar' => is_array($value) && is_string($value['ar'] ?? null) ? $value['ar'] : '',
        'en' => is_array($value) && is_string($value['en'] ?? null) ? $value['en'] : '',
    ];
    return ['id' => $body['id'], 'sourceHadithId' => $body['sourceHadithId'], 'targetType' => $body['targetType'], 'targetId' => $body['targetId'],
        'relationType' => $body['relationType'], 'description' => $bilingual($body['description'] ?? null),
        'evidence' => array_map(static fn (array $e): array => ['sourceId' => $e['sourceId'] ?? null, 'reference' => (string) ($e['reference'] ?? ''),
            'note' => $bilingual($e['note'] ?? null)], $body['evidence'] ?? [])];
}

/**
 * Where each kind of target lives, read once per resolver. A target "exists" when it is in the draft library (or the hadith table / fiqh
 * tables) and is "published" when users can see it now: in the published library, a published hadith, a published fiqh issue.
 *
 * @return callable(string, string): array{exists: bool, published: bool, label: ?array{ar: string, en: string}}
 */
function hadithLibraryTargetVisible(array $row): bool
{
    return ($row['visible'] ?? true) !== false && ($row['hidden'] ?? false) !== true
        && ($row['published'] ?? true) !== false && ($row['visibility'] ?? 'visible') !== 'hidden';
}

function hadithRelationshipResolver(PDO $db): callable
{
    $catalog = null;
    $fiqh = null;
    $load = static function () use ($db): array {
        $has = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'library'")->fetchColumn();
        $row = $has ? $db->query('SELECT draft, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC) : false;
        $decode = static function (mixed $raw): array {
            if (!is_string($raw) || $raw === '') return [];
            try {
                $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }
            return is_array($value) ? $value : [];
        };
        $index = static function (array $payload, bool $public): array {
            $out = [];
            $label = static fn (mixed $title): ?array => is_array($title) ? ['ar' => (string) ($title['ar'] ?? ''), 'en' => (string) ($title['en'] ?? '')] : null;
            // What users can open: a built-in library section the owner hid is not a place a published link may point to.
            $sectionVisible = static function (string $id) use ($payload): bool {
                foreach ($payload['appearance']['sections'] ?? [] as $section) {
                    if (is_array($section) && ($section['id'] ?? null) === $id) return ($section['visible'] ?? true) !== false;
                }
                return true;
            };
            foreach ($payload['adhkar']['daily']['entries'] ?? [] as $row) if (is_array($row) && is_string($row['id'] ?? null)) $out['adhkar'][$row['id']] = $label($row['title'] ?? null);
            foreach ($payload['adhkar']['merits'] ?? [] as $row) if (is_array($row) && is_string($row['id'] ?? null)) $out['merit'][$row['id']] = $label($row['title'] ?? null);
            // A Hisn topic is identified by its stable id, never by its position in the list (see hisn-ids.php).
            foreach ($payload['adhkar']['hisn']['topics'] ?? [] as $row) if (is_array($row) && ($topicId = hisnTopicId($row)) !== null) $out['hisn'][$topicId] = $label($row['title'] ?? null);
            foreach (['article' => ['articles', 'articles'], 'lesson' => ['lessons', 'lessons'], 'name_of_allah' => ['names', 'names']] as $type => [$key, $section]) {
                if ($public && !$sectionVisible($section)) continue;
                foreach ($payload['library'][$key] ?? [] as $row) {
                    if (is_array($row) && is_string($row['id'] ?? null)) $out[$type][$row['id']] = $label($row['title'] ?? null);
                    if ($type === 'lesson' && is_array($row) && is_string($row['id'] ?? null) && ($row['questions'] ?? []) !== []) $out['quiz'][$row['id']] = $label($row['title'] ?? null);
                }
            }
            // Library series (sections of kind "links" with seasons and episodes) are only a seerah or a companion-stories target when the owner
            // declared the section's contentType; an undeclared series is neither, and a hidden one is not reachable by users.
            foreach ($payload['appearance']['sections'] ?? [] as $section) {
                if (!is_array($section) || !is_string($section['id'] ?? null) || ($section['kind'] ?? '') !== 'links') continue;
                if ($public && !hadithLibraryTargetVisible($section)) continue;
                $type = ['seerah' => 'seerah_episode', 'companions' => 'companion_story'][$section['contentType'] ?? ''] ?? null;
                if ($type === null) continue;
                foreach ($section['seasons'] ?? [] as $season) {
                    if (!is_array($season) || ($public && !hadithLibraryTargetVisible($season))) continue;
                    foreach ($season['episodes'] ?? [] as $episode) {
                        if ($public && is_array($episode) && !hadithLibraryTargetVisible($episode)) continue;
                        if (is_array($episode) && is_string($episode['id'] ?? null)) {
                            $out[$type][$section['id'] . '/' . $episode['id']] = $label($episode['title'] ?? null);
                            // How the app opens it: the season and the episode's number inside the series.
                            if (is_string($season['id'] ?? null) && is_int($episode['number'] ?? null)) {
                                $out['locator'][$type][$section['id'] . '/' . $episode['id']] = ['season' => $season['id'], 'episode' => (string) $episode['number']];
                            }
                        }
                    }
                }
            }
            return $out;
        };
        return ['draft' => $index($row === false ? [] : $decode($row['draft']), false), 'published' => $index($row === false ? [] : $decode($row['published']), true)];
    };
    return static function (string $type, string $id) use ($db, &$catalog, &$fiqh, $load): array {
        $none = ['exists' => false, 'published' => false, 'label' => null, 'locator' => null];
        switch ($type) {
            case 'quran_verse':
                $ok = hadithRelationshipTargetId($type, $id) !== null;
                return ['exists' => $ok, 'published' => $ok, 'label' => null];
            case 'tafsir':
                // Verified against the trusted registry, never by its shape alone.
                $ok = hadithRelationshipTargetId($type, $id) !== null;
                return ['exists' => $ok, 'published' => $ok, 'label' => $ok ? HADITH_TAFSIR_REGISTRY[explode(':', $id)[0]] : null];
            case 'hadith':
                $item = hadithItem($db, 'hadith', $id);
                if ($item === null) return $none;
                // The label users could see comes from the PUBLISHED revision only: a draft's title never travels with a published link.
                $published = hadithPublishedBody($db, 'hadith', $id);
                return ['exists' => true, 'published' => $published !== null, 'label' => $published['title'] ?? null];
            case 'fiqh_issue':
                $has = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'fiqh_issues'")->fetchColumn();
                if (!$has) return $none;
                $row = $db->prepare('SELECT 1 FROM fiqh_issues WHERE id = ?');
                $row->execute([$id]);
                if ($row->fetchColumn() === false) return $none;
                if ($fiqh === null) {
                    try {
                        require_once __DIR__ . '/fiqh-public.php';
                        $fiqh = [];
                        foreach (fiqhPublicCatalog($db)['issues'] as $issue) $fiqh[(string) $issue['id']] = $issue['title'] ?? null;
                    } catch (Throwable) {
                        $fiqh = [];
                    }
                }
                return ['exists' => true, 'published' => array_key_exists($id, $fiqh), 'label' => $fiqh[$id] ?? null];
            default:
                $catalog ??= $load();
                $inDraft = array_key_exists($id, $catalog['draft'][$type] ?? []);
                $inPublished = array_key_exists($id, $catalog['published'][$type] ?? []);
                // The label comes from the published library only (a draft title is never shown with a published link).
                return ['exists' => $inDraft || $inPublished, 'published' => $inPublished, 'label' => $catalog['published'][$type][$id] ?? null,
                    'locator' => $catalog['published']['locator'][$type][$id] ?? null];
        }
    };
}

/**
 * Before a DRAFT is saved: the hadith it is shown on and its target must exist (a broken link is never stored).
 * Throws InvalidArgumentException.
 */
function hadithRelationshipAssertDraftable(PDO $db, array $body): void
{
    if (hadithItem($db, 'hadith', $body['sourceHadithId']) === null) throw new InvalidArgumentException('sourceHadithId: hadith "' . $body['sourceHadithId'] . '" does not exist');
    $target = hadithRelationshipResolver($db)($body['targetType'], $body['targetId']);
    if (!$target['exists']) throw new InvalidArgumentException('targetId: ' . $body['targetType'] . ' "' . $body['targetId'] . '" was not found; a broken link is not saved');
    foreach ($body['evidence'] ?? [] as $i => $row) {
        if (($row['sourceId'] ?? null) !== null && hadithItem($db, 'source', $row['sourceId']) === null) {
            throw new InvalidArgumentException('evidence[' . $i . '].sourceId: unknown source "' . $row['sourceId'] . '"');
        }
    }
}

/**
 * Gates for publishing a relationship. [$lookup] answers `published('hadith:<id>')` and `target('<type>|<id>')`.
 *
 * @return string[]
 */
function hadithRelationshipPublishErrors(array $body, callable $lookup): array
{
    $errors = [];
    if (!$lookup('published', 'hadith:' . $body['sourceHadithId'])) $errors[] = 'the hadith "' . $body['sourceHadithId'] . '" is not published';
    $target = $lookup('target', $body['targetType'] . '|' . $body['targetId']);
    if (!is_array($target) || !$target['exists']) $errors[] = 'the target ' . $body['targetType'] . ' "' . $body['targetId'] . '" does not exist';
    elseif (!$target['published']) $errors[] = 'the target ' . $body['targetType'] . ' "' . $body['targetId'] . '" is not published';
    $hasEvidence = false;
    foreach ($body['evidence'] ?? [] as $i => $row) {
        if (trim($row['reference'] . hadithText($row['note'], 'ar') . hadithText($row['note'], 'en')) !== '' || ($row['sourceId'] ?? null) !== null) $hasEvidence = true;
        if (($row['sourceId'] ?? null) !== null && $lookup('source', $row['sourceId']) === null) $errors[] = 'evidence[' . $i . ']: unknown source "' . $row['sourceId'] . '"';
    }
    if (!$hasEvidence) $errors[] = 'evidence is required: a source, a reference or a note saying why the link holds';
    if (hadithText($body['description'], 'ar') === '') $errors[] = 'description.ar is required to publish';
    return $errors;
}

/** IDs that can be opened in a visible public book. Call after syncing the published index. */
function hadithRelationshipReadableHadiths(PDO $db): array
{
    $visible = iterator_to_array(hadithFeedVisibleBooks($db));
    $ids = [];
    $rows = $db->query('SELECT DISTINCT e.stable_id, e.book_id FROM hadith_published_entries e
        JOIN hadith_published_index p ON p.stable_id = e.stable_id AND p.eligible = 1');
    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        if (isset($visible[$row['book_id']])) $ids[$row['stable_id']] = true;
    }
    return $ids;
}

/**
 * Published relationships, by hadith. A relationship is returned only when its own record is published AND both its hadith and its target
 * are still published, so a link never points at something users cannot open.
 *
 * @param list<string>|null $hadithIds only these hadiths (null: all)
 * @return array<string, list<array<string, mixed>>> hadith id => relationships, in a stable order
 */
function hadithPublishedRelationships(PDO $db, ?array $hadithIds = null): array
{
    $resolve = hadithRelationshipResolver($db);
    $wanted = $hadithIds === null ? null : array_flip($hadithIds);
    // Only hadiths users may receive now: published AND every source they cite still allows redistribution.
    hadithPublishedSync($db);
    $eligible = hadithRelationshipReadableHadiths($db);
    $sources = hadithSources($db);
    $out = [];
    $rows = $db->query("SELECT i.id, i.published_revision FROM hadith_items i WHERE i.kind = 'relationship' AND i.published_revision IS NOT NULL ORDER BY i.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $body = hadithRevisionBody($db, 'relationship', (string) $row['id'], (int) $row['published_revision']);
        if ($body === null || ($wanted !== null && !isset($wanted[$body['sourceHadithId']]))) continue;
        if (!isset($eligible[$body['sourceHadithId']])) continue;
        $target = $resolve($body['targetType'], $body['targetId']);
        if (!$target['exists'] || !$target['published']) continue;
        if ($body['targetType'] === 'hadith' && !isset($eligible[$body['targetId']])) continue;
        // Evidence that cites a source which no longer allows redistribution is not shown.
        $blocked = false;
        foreach ($body['evidence'] as $e) if (($e['sourceId'] ?? null) !== null && ($sources[$e['sourceId']]['redistribution'] ?? 'unknown') !== 'allowed') $blocked = true;
        if ($blocked) continue;
        $out[$body['sourceHadithId']][] = ['id' => $body['id'], 'revision' => (int) $row['published_revision'], 'targetType' => $body['targetType'], 'targetId' => $body['targetId'],
            'targetLabel' => $target['label'], 'targetLocator' => $target['locator'] ?? null, 'relationType' => $body['relationType'], 'description' => $body['description'],
            'evidence' => array_map(static fn (array $e): array => ['sourceId' => $e['sourceId'], 'reference' => $e['reference'], 'note' => $e['note']], $body['evidence'])];
    }
    return $out;
}

/**
 * Draft/validate/list helpers for the MCP tools and the dashboard.
 *
 * @return array{errors: string[], warnings: string[], blockers: string[], id: ?string}
 */
function hadithRelationshipCheck(PDO $db, array $record): array
{
    $out = ['errors' => hadithRelationshipValidate($record), 'warnings' => [], 'blockers' => [], 'id' => is_string($record['id'] ?? null) ? $record['id'] : null];
    if ($out['errors'] !== []) return $out;
    $body = hadithRelationshipNormalize($record);
    try {
        hadithRelationshipAssertDraftable($db, $body);
    } catch (InvalidArgumentException $error) {
        $out['errors'][] = $error->getMessage();
        return $out;
    }
    $existing = hadithItem($db, 'relationship', $body['id']);
    if ($existing !== null) $out['warnings'][] = 'this link already exists (revision ' . $existing['revision'] . ', ' . $existing['status'] . '); saving changes its wording as a new draft revision';
    // The same pair under another relation type is a different, legitimate link, but it is worth a look.
    $others = $db->prepare("SELECT id FROM hadith_items WHERE kind = 'relationship' AND id <> ? AND id IN (" . implode(',', array_map(
        static fn (string $t): string => $db->quote(hadithRelationshipId($body['sourceHadithId'], $body['targetType'], $body['targetId'], $t)), HADITH_REL_TYPES)) . ')');
    $others->execute([$body['id']]);
    foreach ($others->fetchAll(PDO::FETCH_COLUMN) as $other) $out['warnings'][] = 'the same hadith and target are already linked by ' . $other . ' with another relation type';
    $out['blockers'] = hadithRelationshipPublishErrors($body, hadithLookup($db));
    return $out;
}

/** @return array{rows: list<array<string, mixed>>, total: int} */
function hadithRelationshipList(PDO $db, array $filters, int $limit, int $offset): array
{
    $where = ["i.kind = 'relationship'"];
    $args = [];
    if (isset($filters['status'])) { $where[] = 'i.status = ?'; $args[] = $filters['status']; }
    $rows = [];
    $matches = static function (array $body, array $filters): bool {
        foreach (['hadithId' => 'sourceHadithId', 'targetType' => 'targetType', 'targetId' => 'targetId', 'relationType' => 'relationType'] as $filter => $field) {
            if (isset($filters[$filter]) && $body[$field] !== $filters[$filter]) return false;
        }
        return true;
    };
    $query = $db->prepare('SELECT i.id, i.revision, i.status, i.published_revision FROM hadith_items i WHERE ' . implode(' AND ', $where) . ' ORDER BY i.id');
    $query->execute($args);
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = hadithRevisionBody($db, 'relationship', (string) $row['id'], (int) $row['revision']);
        if ($body === null || !$matches($body, $filters)) continue;
        $rows[] = ['id' => $row['id'], 'revision' => (int) $row['revision'], 'status' => $row['status'],
            'publishedRevision' => $row['published_revision'] === null ? null : (int) $row['published_revision'], 'record' => $body];
    }
    return ['rows' => array_slice($rows, $offset, $limit), 'total' => count($rows)];
}

/**
 * The records of a relationship payload `{schemaVersion: 1, relationships: [...]}`, each with its derived id filled in when it was left out.
 *
 * @return list<array<string, mixed>>
 */
function hadithRelationshipRecords(array $payload): array
{
    if (array_diff(array_keys($payload), ['schemaVersion', 'relationships']) !== [] || ($payload['schemaVersion'] ?? null) !== 1
        || !is_array($payload['relationships'] ?? null) || !array_is_list($payload['relationships'])
        || count($payload['relationships']) < 1 || count($payload['relationships']) > HADITH_IMPORT_MAX_ITEMS) {
        throw new InvalidArgumentException('Invalid payload (schemaVersion 1 and 1–' . HADITH_IMPORT_MAX_ITEMS . ' relationships)');
    }
    $records = [];
    foreach ($payload['relationships'] as $i => $record) {
        if (!is_array($record) || array_is_list($record)) throw new InvalidArgumentException('relationships[' . $i . ']: object expected');
        if (!isset($record['id']) && is_string($record['sourceHadithId'] ?? null) && is_string($record['targetType'] ?? null) && is_string($record['relationType'] ?? null)
            && in_array($record['targetType'], HADITH_REL_TARGETS, true)) {
            $target = hadithRelationshipTargetId($record['targetType'], $record['targetId'] ?? null);
            if ($target !== null) $record['id'] = hadithRelationshipId($record['sourceHadithId'], $record['targetType'], $target, $record['relationType']);
        }
        $records[] = $record;
    }
    return $records;
}

/** Validates a batch without saving anything: structure, the hadith and the target, duplicates, and what would still block publication. */
function hadithRelationshipValidateBatch(PDO $db, array $payload): array
{
    $results = [];
    $seen = [];
    foreach (hadithRelationshipRecords($payload) as $i => $record) {
        $check = hadithRelationshipCheck($db, $record);
        $id = $check['id'];
        if ($id !== null && isset($seen[$id])) $check['errors'][] = 'duplicate of relationships[' . $seen[$id] . '] in this batch';
        if ($id !== null) $seen[$id] ??= $i;
        $results[] = ['index' => $i, 'id' => $id, 'valid' => $check['errors'] === [], 'errors' => $check['errors'], 'warnings' => $check['warnings'],
            'publishBlockers' => $check['errors'] === [] ? $check['blockers'] : []];
    }
    return ['saved' => false, 'published' => false, 'valid' => array_filter($results, static fn (array $r): bool => !$r['valid']) === [], 'results' => $results,
        'note' => 'Publication blockers are not errors: a draft may be saved while its target is not yet published. A person reviews, approves and publishes in the dashboard.'];
}

/** Preview ([$confirmation] null, nothing saved) or commit (drafts only) a batch of relationships through the same write path as imports. */
function hadithRelationshipRun(PDO $db, array $payload, string $actor, ?string $confirmation = null): array
{
    $items = [];
    foreach (hadithRelationshipRecords($payload) as $record) $items[] = ['kind' => 'relationship', 'operation' => 'upsert', 'record' => $record];
    return hadithImportRun($db, ['schemaVersion' => 1, 'items' => $items], $actor, $confirmation);
}
