<?php
declare(strict_types=1);

require_once __DIR__ . '/journeys-control.php';
require_once __DIR__ . '/lessons-model.php';

/*
 * The owner's journey explorer and lesson editor (M4-03 / REQ-043, M4-J2).
 *
 * Three different things are called "lesson" and are never merged here, because their ids differ and their owners
 * differ: the general lessons section (a managed library section), a journey lesson (the lesson store, id
 * lesson:<journey>:<session>, copied into the journey session as a `lesson` document) and an Academy lesson
 * (FND-/INT-/ADV-… in the academy store). This file edits only the journey kind, always through the lesson store, so
 * an edit is a new immutable version and never a change in place.
 *
 *  - Text edits create a new store version. Nothing is published by saving: the version needs its review gates and the
 *    owner's confirmation, and the journey keeps serving the text it was released with until it is released again.
 *  - Quran verses, hadith texts and their source notes are protected: an edit that touches or adds one is refused.
 *  - The copy a journey session carries is re-derived from a chosen store version (one revision of the session draft),
 *    which makes its review state "stale" until the owner approves it again.
 *  - Publishing, withdrawing or restoring a lesson needs the M4-PRE preview and a single-use confirmation.
 */

const JRN_EDITOR_DOMAIN = 'journeys.lesson';
const JRN_EDITOR_RENDERER = 'journeys-editor/1';
const JRN_EDITOR_ACTIONS = ['jrn_editor_lesson_save', 'jrn_editor_autosave', 'jrn_editor_autosave_discard', 'jrn_editor_sync_copy',
    'jrn_editor_schedule', 'jrn_editor_prerequisites', 'jrn_editor_unlink', 'jrn_editor_lesson_apply'];
const JRN_EDITOR_PREVIEW_ACTIONS = ['jrn_editor_lesson_preview'];

function jrnEditorMigrate(PDO $db): void
{
    jrnMigrate($db);
    lessonMigrate($db);
    $db->exec('CREATE TABLE IF NOT EXISTS journey_editor_autosave (
        lesson_id TEXT PRIMARY KEY,
        base_version INTEGER NOT NULL,
        body TEXT NOT NULL,
        actor TEXT NOT NULL,
        updated_at INTEGER NOT NULL
    )');
    // M4-R05: each working copy has its own identity, so a window that held a discarded copy cannot overwrite or delete a
    // new copy that was started afterwards, even when both hold the same text.
    $columns = array_column($db->query('PRAGMA table_info(journey_editor_autosave)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('copy_id', $columns, true)) $db->exec("ALTER TABLE journey_editor_autosave ADD COLUMN copy_id TEXT NOT NULL DEFAULT ''");
    foreach ($db->query("SELECT lesson_id FROM journey_editor_autosave WHERE copy_id = ''")->fetchAll(PDO::FETCH_COLUMN) as $orphan) {
        $db->prepare('UPDATE journey_editor_autosave SET copy_id = ? WHERE lesson_id = ?')->execute([bin2hex(random_bytes(8)), $orphan]);
    }
}

function jrnEditorRollbackSchema(PDO $db): void
{
    $db->exec('DROP TABLE IF EXISTS journey_editor_autosave');
}

function jrnEditorOwner(array $user): string
{
    return jrnControlOwner($user);
}

/** Journeys whose id or either title contains the query, for the searchable list. */
function jrnEditorSearch(PDO $db, string $query, int $limit = 30): array
{
    $needle = mb_strtolower(trim($query));
    $out = [];
    foreach (jrnList($db) as $journey) {
        $haystack = mb_strtolower($journey['id'] . ' ' . $journey['title']['ar'] . ' ' . $journey['title']['en']);
        if ($needle !== '' && !str_contains($haystack, $needle)) continue;
        $out[] = $journey;
        if (count($out) >= max(1, min(100, $limit))) break;
    }
    return $out;
}

/** Journey → plans → phases → sessions, with what each session carries. Reads only. */
function jrnEditorTree(PDO $db, string $journeyId): array
{
    jrnEditorMigrate($db);
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('رحلة غير معروفة.');
    $def = $entry['definition'];
    $heads = jrnSessionHeads($db, $journeyId);
    $rows = [];
    foreach (jrnSessionRows($db, $journeyId) as $row) $rows[$row['id']] = $row;
    $phases = [];
    foreach ($def['phases'] as $phase) {
        $sessions = [];
        foreach ($phase['sessions'] as $session) {
            $lessonId = lessonIdFor($journeyId, $session['id']);
            $latest = lessonLatestVersion($db, $lessonId);
            $sessions[] = ['id' => $session['id'], 'title' => $session['title'] ?? null, 'minutes' => $session['minutes'] ?? null,
                'optional' => !empty($session['optional']), 'prerequisites' => $session['prerequisites'] ?? [], 'anchor' => $session['anchor'] ?? null,
                'blocks' => count($session['blocks'] ?? []), 'review' => $rows[$session['id']]['review'] ?? 'no_draft',
                'draftRevision' => $heads[$session['id']]['revision'] ?? 0,
                'lesson' => $latest === null ? null : ['id' => $lessonId, 'latestVersion' => $latest['version'], 'publishedVersion' => lessonPublishedVersion($db, $lessonId)]];
        }
        $phases[] = ['id' => $phase['id'], 'title' => $phase['title'] ?? null, 'sessions' => $sessions];
    }
    return ['journeyId' => $journeyId, 'revision' => $entry['revision'], 'builtIn' => $entry['builtIn'], 'title' => $def['title'],
        'description' => $def['description'] ?? null, 'plans' => $def['plans'] ?? [], 'phases' => $phases];
}

/**
 * One session in full: the whole text in both languages (never an excerpt), the source records, the references with
 * their state, the media and the questions the session points to.
 */
function jrnEditorSession(PDO $db, string $journeyId, string $sessionId): array
{
    jrnEditorMigrate($db);
    $draft = jrnSessionDraft($db, $journeyId, $sessionId);
    $lessonId = lessonIdFor($journeyId, $sessionId);
    $latest = lessonLatestVersion($db, $lessonId);
    $texts = ['ar' => [], 'en' => []];
    $head = jrnSessionHeads($db, $journeyId, true)[$sessionId] ?? null;
    $body = $head === null ? [] : qtjReadJson($head['body']);
    foreach ($body['documents'] ?? [] as $doc) {
        if (is_array($doc) && isset($doc['language'], $doc['kind'], $doc['plainText'])) $texts[$doc['language']][$doc['kind']] = $doc['plainText'];
    }
    $references = array_values(array_filter(jrnReferences($db, $journeyId), static fn (array $r): bool => $r['sessionId'] === $sessionId));
    $media = [];
    foreach (jrnMediaRows($db, $journeyId) as $id => $row) if ($row['sessionId'] === $sessionId) $media[$id] = $row['item'];
    $questions = array_values(array_filter($draft['session']['blocks'] ?? [], static fn (array $b): bool => str_contains((string) $b['type'], 'quiz') || str_contains((string) $b['type'], 'question')));
    $lesson = null;
    if ($latest !== null) {
        $lesson = ['id' => $lessonId, 'version' => $latest['version'], 'contentHash' => $latest['contentHash'], 'publishedVersion' => lessonPublishedVersion($db, $lessonId),
            'sources' => $latest['body']['sources'], 'review' => lessonReviewState($db, $lessonId, $latest['version']), 'gaps' => lessonPublishGaps($db, $lessonId, $latest['version']),
            'content' => ['ar' => $latest['body']['content']['ar'], 'en' => $latest['body']['content']['en']],
            'protected' => ['ar' => jrnEditorProtectedSegments($latest['body']['content']['ar']['markup']), 'en' => jrnEditorProtectedSegments($latest['body']['content']['en']['markup'])]];
    }
    $copy = $body['source'] ?? [];
    return ['journeyId' => $journeyId, 'sessionId' => $sessionId, 'session' => $draft['session'], 'review' => $draft['review'], 'draftRevision' => $draft['draftRevision'],
        'title' => $draft['title'] ?? null, 'texts' => $texts, 'lesson' => $lesson, 'references' => $references, 'media' => $media, 'questions' => $questions,
        'copy' => ['linked' => isset($copy['lessonId']), 'version' => isset($copy['lessonVersion']) ? (int) $copy['lessonVersion'] : null,
            'matchesLatest' => $latest !== null && ($copy['lessonHash'] ?? null) === $latest['contentHash'], 'shared' => $latest !== null],
        'autosave' => jrnEditorAutosaveLoad($db, $lessonId)];
}

/**
 * The text a lesson editor may never change: verse and hadith blocks with the words that follow them, and the source
 * notes. Returned in order, so adding, removing, reordering or editing any of them shows as a difference.
 *
 * @return list<string>
 */
function jrnEditorProtectedSegments(string $markup): array
{
    $lines = preg_split('/\R/u', str_replace("\r\n", "\n", $markup));
    $out = [];
    for ($i = 0, $n = count($lines); $i < $n; $i++) {
        $line = rtrim($lines[$i]);
        if (preg_match('/^::(?:quran|hadith) /', $line) === 1) {
            $out[] = $line . "\n" . rtrim($lines[$i + 1] ?? '');
            $i++;
        } elseif (preg_match('/^\[\^\d{1,3}\]: /u', $line) === 1) {
            $out[] = $line;
        }
    }
    return $out;
}

/** Protected segments that differ between two markups, named so the owner sees exactly which one is the problem. */
function jrnEditorProtectedChanges(string $before, string $after): array
{
    $was = jrnEditorProtectedSegments($before);
    $will = jrnEditorProtectedSegments($after);
    if ($was === $will) return [];
    $problems = [];
    foreach (array_diff($was, $will) as $segment) $problems[] = 'محذوف أو معدّل: ' . strtok($segment, "\n");
    foreach (array_diff($will, $was) as $segment) $problems[] = 'مضاف أو معدّل: ' . strtok($segment, "\n");
    if ($problems === []) $problems[] = 'تغيّر ترتيب النصوص المحمية.';
    return $problems;
}

function jrnEditorTitleOf(string $markup): ?string
{
    return preg_match('/^@title (.+)$/mu', $markup, $m) === 1 ? trim($m[1]) : null;
}

/**
 * Save the owner's edit of a journey lesson as a new store version. [$markup] holds the new markup per language
 * (either may be left out to keep it). Protected text is checked against the version the edit is based on. Nothing
 * is published and no journey copy changes.
 *
 * @param array{ar?: string, en?: string} $markup
 */
function jrnEditorLessonSave(PDO $db, array $user, string $lessonId, int $baseVersion, array $markup, string $reason, string $seenCopy = ''): array
{
    $actor = jrnEditorOwner($user);
    jrnEditorMigrate($db);
    if (!lessonIsId($lessonId)) throw new InvalidArgumentException('رقم الدرس غير صالح.');
    $latest = lessonLatestVersion($db, $lessonId) ?? throw new InvalidArgumentException('درس غير معروف.');
    if ($latest['version'] !== $baseVersion) throw new InvalidArgumentException('تغيّر الدرس وأنت تعدّله (النسخة الحالية ' . $latest['version'] . '). أعد فتحه.');
    if (trim($reason) === '') throw new InvalidArgumentException('اكتب سبب التعديل.');
    $body = $latest['body'];
    $problems = [];
    foreach (LESSON_LANGUAGES as $language) {
        if (!isset($markup[$language])) continue;
        $new = str_replace("\r\n", "\n", $markup[$language]);
        foreach (jrnEditorProtectedChanges($body['content'][$language]['markup'], $new) as $problem) $problems[] = "$language: $problem";
        $title = jrnEditorTitleOf($new);
        if ($title === null) { $problems[] = "$language: العنوان @title مطلوب."; continue; }
        $body['content'][$language]['markup'] = $new;
        $body['content'][$language]['title'] = $title;
        unset($body['content'][$language]['markupSha256']);
    }
    if ($problems !== []) throw new InvalidArgumentException('لا يُسمح بتعديل النص المحمي أو إضافته هنا. ' . implode(' | ', $problems));
    $saved = lessonSaveVersion($db, jrnEditorToInput($body), trim($reason), $actor);
    // The working copy is dropped only when it is the one this window was looking at; another window's newer copy stays.
    $held = jrnEditorAutosaveLoad($db, $lessonId);
    if ($held !== null && $held['token'] === $seenCopy) $db->prepare('DELETE FROM journey_editor_autosave WHERE lesson_id = ? AND copy_id = ?')->execute([$lessonId, $held['copyId']]);
    return $saved + ['published' => false, 'journeyCopyChanged' => false];
}

/** A stored lesson body back into the shape lessonSaveVersion() reads. */
function jrnEditorToInput(array $body): array
{
    $content = [];
    foreach (LESSON_LANGUAGES as $language) {
        $c = $body['content'][$language];
        $content[$language] = ['title' => $c['title'], 'subtitle' => $c['subtitle'] ?? null, 'markup' => $c['markup'],
            'readingMinutes' => $c['readingMinutes'], 'wordCount' => $c['wordCount'] ?? null];
    }
    return ['schema' => LESSON_SCHEMA, 'lessonId' => $body['lessonId'], 'journeyId' => $body['journeyId'], 'sessionId' => $body['sessionId'],
        'content' => $content, 'objectives' => $body['objectives'], 'sources' => $body['sources'], 'related' => $body['related'], 'composition' => $body['composition']];
}

/* ---------- Autosave: a working copy that is not a version ---------- */

/**
 * Keep a working copy. [$seen] is the hash of the working copy this window loaded ('' when there was none): a copy
 * saved from another window in the meantime is refused instead of being overwritten without anyone seeing it.
 */
function jrnEditorAutosave(PDO $db, array $user, string $lessonId, int $baseVersion, array $markup, string $seen = ''): array
{
    $actor = jrnEditorOwner($user);
    jrnEditorMigrate($db);
    if (!lessonIsId($lessonId) || lessonLatestVersion($db, $lessonId) === null) throw new InvalidArgumentException('درس غير معروف.');
    if (preg_match('/^(?:[a-f0-9]{16}:[a-f0-9]{64})?$/D', $seen) !== 1) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد المحاولة.');
    $clean = [];
    foreach (LESSON_LANGUAGES as $language) {
        if (isset($markup[$language])) {
            if (!is_string($markup[$language]) || mb_strlen($markup[$language]) > LESSON_MAX_MARKUP) throw new InvalidArgumentException('النص طويل جدًا.');
            $clean[$language] = str_replace("\r\n", "\n", $markup[$language]);
        }
    }
    $body = catalogJson($clean);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $held = jrnEditorAutosaveLoad($db, $lessonId);
        if (($held['token'] ?? '') !== $seen) {
            throw new InvalidArgumentException('نسخة العمل المؤقتة تغيّرت من نافذة أخرى بعد أن فتحتها. أعد فتح الصفحة لترى ما كُتب قبل أن تكتب فوقه؛ لم يُحفظ شيء.');
        }
        $copyId = $held['copyId'] ?? bin2hex(random_bytes(8));
        $db->prepare('INSERT INTO journey_editor_autosave(lesson_id, base_version, body, actor, updated_at, copy_id) VALUES (?,?,?,?,?,?)
            ON CONFLICT(lesson_id) DO UPDATE SET base_version = excluded.base_version, body = excluded.body, actor = excluded.actor, updated_at = excluded.updated_at')
            ->execute([$lessonId, $baseVersion, $body, $actor, time(), $copyId]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    return ['lessonId' => $lessonId, 'baseVersion' => $baseVersion, 'savedAsVersion' => false, 'hash' => $copyId . ':' . hash('sha256', $body), 'copyId' => $copyId];
}

function jrnEditorAutosaveLoad(PDO $db, string $lessonId): ?array
{
    jrnEditorMigrate($db);
    $query = $db->prepare('SELECT base_version, body, actor, updated_at, copy_id FROM journey_editor_autosave WHERE lesson_id = ?');
    $query->execute([$lessonId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $latest = lessonLatestVersion($db, $lessonId);
    return ['baseVersion' => (int) $row['base_version'], 'markup' => qtjReadJson($row['body']), 'updatedAt' => (int) $row['updated_at'], 'copyId' => (string) $row['copy_id'], 'token' => $row['copy_id'] . ':' . hash('sha256', (string) $row['body']), 'hash' => $row['copy_id'] . ':' . hash('sha256', (string) $row['body']),
        'stale' => $latest === null || $latest['version'] !== (int) $row['base_version']];
}

/** Throws away the working copy this window was looking at ([$seen] is its token); a newer copy from another window is kept. */
function jrnEditorAutosaveDiscard(PDO $db, array $user, string $lessonId, string $seen): bool
{
    jrnEditorOwner($user);
    jrnEditorMigrate($db);
    if (preg_match('/^(?:[a-f0-9]{16}:[a-f0-9]{64})?$/D', $seen) !== 1) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد المحاولة.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        $held = jrnEditorAutosaveLoad($db, $lessonId);
        if (($held['token'] ?? '') !== $seen) {
            throw new InvalidArgumentException('نسخة العمل المؤقتة تغيّرت أو حُذفت من نافذة أخرى. أعد فتح الصفحة؛ لم يُحذف شيء.');
        }
        if ($held !== null) $db->prepare('DELETE FROM journey_editor_autosave WHERE lesson_id = ? AND copy_id = ?')->execute([$lessonId, $held['copyId']]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    return $held !== null;
}

/* ---------- History and differences ---------- */

/** Versions, newest first, with the change reason, who made it and its place in the review and publication flow. */
function jrnEditorLessonHistory(PDO $db, string $lessonId): array
{
    jrnEditorMigrate($db);
    $published = lessonPublishedVersion($db, $lessonId);
    $out = [];
    foreach (array_reverse(lessonVersions($db, $lessonId)) as $v) {
        $out[] = $v + ['published' => $published === $v['version'], 'gaps' => lessonPublishGaps($db, $lessonId, $v['version'])];
    }
    return $out;
}

/** Line-by-line difference of one language between two versions: lines only in A, only in B, and unchanged counts. */
function jrnEditorLessonDiff(PDO $db, string $lessonId, int $versionA, int $versionB, string $language): array
{
    jrnEditorMigrate($db);
    if (!in_array($language, LESSON_LANGUAGES, true)) throw new InvalidArgumentException('لغة غير معروفة.');
    $a = lessonVersion($db, $lessonId, $versionA) ?? throw new InvalidArgumentException('نسخة غير معروفة.');
    $b = lessonVersion($db, $lessonId, $versionB) ?? throw new InvalidArgumentException('نسخة غير معروفة.');
    $linesA = preg_split('/\R/u', $a['body']['content'][$language]['markup']);
    $linesB = preg_split('/\R/u', $b['body']['content'][$language]['markup']);
    $removed = array_values(array_diff($linesA, $linesB));
    $added = array_values(array_diff($linesB, $linesA));
    $segmentsA = jrnEditorProtectedSegments($a['body']['content'][$language]['markup']);
    $segmentsB = jrnEditorProtectedSegments($b['body']['content'][$language]['markup']);
    return ['lessonId' => $lessonId, 'from' => $versionA, 'to' => $versionB, 'language' => $language, 'removed' => $removed, 'added' => $added,
        'unchanged' => count(array_intersect($linesA, $linesB)), 'protectedChanged' => $segmentsA !== $segmentsB];
}

/* ---------- Impact of a lesson change on journeys ---------- */

/**
 * Where a lesson is used and what a new version changes. A journey session carries a copy of one store version; the
 * released journey carries the copy of the release. A new version changes neither by itself: it shows up here as a
 * copy that no longer matches the latest version.
 */
function jrnEditorLessonImpact(PDO $db, string $lessonId): array
{
    jrnEditorMigrate($db);
    if (!lessonIsId($lessonId)) throw new InvalidArgumentException('رقم الدرس غير صالح.');
    preg_match(LESSON_ID_PATTERN, $lessonId, $m);
    $latest = lessonLatestVersion($db, $lessonId);
    $uses = [];
    foreach (jrnList($db) as $journey) {
        if ($journey['builtIn']) continue;
        foreach (jrnSessionHeads($db, $journey['id'], true) as $sessionId => $head) {
            $body = qtjReadJson($head['body']);
            $source = is_array($body['source'] ?? null) ? $body['source'] : [];
            if (($source['lessonId'] ?? null) !== $lessonId) continue;
            $release = jrnCurrentRelease($db, $journey['id']);
            $released = $release !== null && isset($release['sessions'][$sessionId]);
            $uses[] = ['journeyId' => $journey['id'], 'sessionId' => $sessionId, 'copyVersion' => isset($source['lessonVersion']) ? (int) $source['lessonVersion'] : null,
                'copyIsLatest' => $latest !== null && ($source['lessonHash'] ?? null) === $latest['contentHash'],
                'released' => $released, 'servedToReadersNow' => $released && jrnControlWouldComplete($db, $journey['id']) && jrnSettings($db, $journey['id'])['enabled'],
                'review' => jrnReviewState(jrnLatestDecisions($db, $journey['id'], 'session')[$sessionId] ?? null, $head['hash'])];
        }
    }
    return ['lessonId' => $lessonId, 'journeyId' => $m[1], 'sessionId' => $m[2], 'latestVersion' => $latest['version'] ?? null,
        'publishedVersion' => lessonPublishedVersion($db, $lessonId), 'uses' => $uses,
        'effects' => ['aNewVersionChangesReaders' => false, 'aSessionCopyChangesReaders' => false, 'aReleaseChangesReaders' => true,
            'note' => 'نسخة جديدة من الدرس لا تغيّر ما يقرؤه المتعلمون. يتغير فقط بعد تحديث نسخة الجلسة ثم اعتمادها ثم إصدار الرحلة.']];
}

/**
 * Write the session's lesson copy from one store version as a new draft revision of the session. It is a change to
 * the private draft: the review of the session becomes stale, so the journey cannot be released until it is
 * approved again, and the released text stays as it was.
 */
function jrnEditorSyncCopy(PDO $db, array $user, string $journeyId, string $sessionId, int $version, int $expectedRevision): array
{
    $actor = jrnEditorOwner($user);
    jrnEditorMigrate($db);
    $lessonId = lessonIdFor($journeyId, $sessionId);
    $documents = lessonJourneyDocuments($db, $lessonId, $version);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $head = jrnSessionHeads($db, $journeyId, true)[$sessionId] ?? null;
        if ($head === null) throw new InvalidArgumentException('لا توجد مسودة لهذه الجلسة.');
        if ($head['revision'] !== $expectedRevision) throw new InvalidArgumentException('تغيّرت مسودة الجلسة وأنت تعدّل. أعد فتحها.');
        $body = qtjReadJson($head['body']);
        $kept = array_values(array_filter($body['documents'] ?? [], static fn ($d): bool => ($d['kind'] ?? null) !== 'lesson'));
        $body['documents'] = [...$kept, ...array_map(static fn (array $d): array => ['kind' => 'lesson', 'language' => $d['language'], 'title' => $d['title'], 'plainText' => $d['plainText']], $documents['documents'])];
        $source = is_array($body['source'] ?? null) ? $body['source'] : [];
        $body['source'] = array_merge($source, $documents['source']);
        $json = catalogJson($body);
        $hash = hash('sha256', $json);
        if (hash_equals($head['hash'], $hash)) {
            $db->exec('COMMIT');
            return ['saved' => false, 'revision' => $head['revision']];
        }
        $last = $db->prepare('SELECT last_revision FROM journey_session_heads WHERE journey_id = ? AND session_id = ?');
        $last->execute([$journeyId, $sessionId]);
        $next = (int) $last->fetchColumn() + 1;
        $db->prepare('INSERT INTO journey_session_revisions(journey_id, session_id, revision, previous_revision, import_digest, body, body_hash) VALUES (?,?,?,?,?,?,?)')
            ->execute([$journeyId, $sessionId, $next, $head['revision'], 'editor:' . substr($hash, 0, 16), $json, $hash]);
        $db->prepare('UPDATE journey_session_heads SET revision = ?, last_revision = ? WHERE journey_id = ? AND session_id = ?')->execute([$next, $next, $journeyId, $sessionId]);
        jrnEvent($db, $journeyId, 'session_copy', ['sessionId' => $sessionId, 'lessonVersion' => $version, 'revision' => $next], $actor);
        $db->exec('COMMIT');
        return ['saved' => true, 'revision' => $next, 'review' => 'stale_until_approved', 'released' => false];
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
}

/* ---------- Definition edits: dates, prerequisites, unlinking ---------- */

/** Set or clear the calendar anchor of one session. The definition is checked as a whole before it is saved. */
function jrnEditorSchedule(PDO $db, array $user, string $journeyId, string $sessionId, ?array $anchor, int $expected): array
{
    $actor = jrnEditorOwner($user);
    return jrnOwnerDefinition($db, $journeyId, $expected, static function (array $def) use ($sessionId, $anchor): array {
        foreach ($def['phases'] as &$phase) {
            foreach ($phase['sessions'] as &$session) {
                if ($session['id'] !== $sessionId) continue;
                if ($anchor === null) unset($session['anchor']);
                else $session['anchor'] = $anchor;
                return $def;
            }
        }
        throw new InvalidArgumentException('NOT_FOUND: جلسة غير معروفة.');
    }, 'definition_schedule', ['sessionId' => $sessionId, 'anchor' => $anchor], $actor);
}

/** Replace the prerequisites of one session. A cycle or an unknown session is refused by the definition check. */
function jrnEditorPrerequisites(PDO $db, array $user, string $journeyId, string $sessionId, array $ids, int $expected): array
{
    $actor = jrnEditorOwner($user);
    $ids = array_values(array_unique($ids));
    return jrnOwnerDefinition($db, $journeyId, $expected, static function (array $def) use ($sessionId, $ids): array {
        foreach ($def['phases'] as &$phase) {
            foreach ($phase['sessions'] as &$session) {
                if ($session['id'] !== $sessionId) continue;
                if ($ids === []) unset($session['prerequisites']);
                else $session['prerequisites'] = $ids;
                return $def;
            }
        }
        throw new InvalidArgumentException('NOT_FOUND: جلسة غير معروفة.');
    }, 'definition_prerequisites', ['sessionId' => $sessionId, 'prerequisites' => $ids], $actor);
}

/** Remove one reference block (a link to another record) from a session. Text blocks cannot be unlinked here. */
function jrnEditorUnlink(PDO $db, array $user, string $journeyId, string $sessionId, string $blockId, int $expected): array
{
    $actor = jrnEditorOwner($user);
    return jrnOwnerDefinition($db, $journeyId, $expected, static function (array $def) use ($sessionId, $blockId): array {
        foreach ($def['phases'] as &$phase) {
            foreach ($phase['sessions'] as &$session) {
                if ($session['id'] !== $sessionId) continue;
                foreach ($session['blocks'] ?? [] as $i => $block) {
                    if ($block['id'] !== $blockId) continue;
                    if (!isset($block['ref'])) throw new InvalidArgumentException('هذه كتلة نصية وليست رابطًا، فلا تُفكّ من هنا.');
                    if (($block['required'] ?? true) !== false) throw new InvalidArgumentException('هذا الرابط مطلوب لإتمام الجلسة، فلا يُفكّ.');
                    array_splice($session['blocks'], $i, 1);
                    return $def;
                }
                throw new InvalidArgumentException('NOT_FOUND: كتلة غير معروفة.');
            }
        }
        throw new InvalidArgumentException('NOT_FOUND: جلسة غير معروفة.');
    }, 'definition_unlink', ['sessionId' => $sessionId, 'blockId' => $blockId], $actor);
}

/* ---------- Publishing a lesson, withdrawing it, restoring one: through the preview ---------- */

/** What the catalog (the app's lesson record) would show for this lesson after the change, by language. */
function jrnEditorLessonView(PDO $db, string $lessonId): array
{
    $read = lessonRead($db, $lessonId, 'published');
    if ($read === null) return ['published' => false];
    $lesson = $read['lesson'];
    return ['published' => true, 'version' => $read['version'], 'contentHash' => $read['contentHash'],
        'ar' => ['title' => $lesson['content']['ar']['title'], 'minutes' => $lesson['content']['ar']['readingMinutes'], 'sha' => hash('sha256', $lesson['content']['ar']['markup'])],
        'en' => ['title' => $lesson['content']['en']['title'], 'minutes' => $lesson['content']['en']['readingMinutes'], 'sha' => hash('sha256', $lesson['content']['en']['markup'])]];
}

function jrnEditorLessonParts(PDO $db, string $mode, string $lessonId, int $version): array
{
    $row = lessonVersion($db, $lessonId, $version);
    $impact = jrnEditorLessonImpact($db, $lessonId);
    $publication = lessonPublication($db, $lessonId);
    return ['revision' => hash('sha256', m4PreviewCanonical([$mode, $version, $row['contentHash'] ?? null])),
        'assets' => ['sources' => $row === null ? [] : array_column($row['body']['sources'], 'id')],
        'dependencies' => ['gaps' => $row === null ? ['missing'] : lessonPublishGaps($db, $lessonId, $version),
            'uses' => array_map(static fn (array $u): array => [$u['journeyId'], $u['sessionId'], $u['copyVersion'], $u['released']], $impact['uses'])],
        'liveBase' => ['publication' => $publication === null ? null : [$publication['action'], $publication['version'], $publication['contentHash']]],
        'renderer' => JRN_EDITOR_RENDERER, 'audience' => ['catalog' => 'lessons', 'readers' => 'all'], 'schedule' => null];
}

function jrnEditorLessonSimulate(PDO $db, string $mode, string $lessonId, int $version): array
{
    jrnEditorMigrate($db);
    $errors = [];
    $parts = null;
    $after = null;
    try {
        if (!in_array($mode, ['publish', 'withdraw', 'rollback'], true) || !lessonIsId($lessonId)) throw new InvalidArgumentException('نوع التغيير غير معروف.');
        $row = lessonVersion($db, $lessonId, $version) ?? throw new InvalidArgumentException('نسخة الدرس غير معروفة.');
        if ($mode === 'withdraw') {
            if (lessonPublishedVersion($db, $lessonId) === null) throw new InvalidArgumentException('الدرس غير منشور.');
            $after = ['published' => false];
        } else {
            $gaps = lessonPublishGaps($db, $lessonId, $version);
            if ($gaps !== []) throw new InvalidArgumentException('لم يكتمل: ' . implode(', ', $gaps));
            if ($mode === 'rollback' && array_filter(lessonPublicationHistory($db, $lessonId), static fn (array $e): bool => $e['version'] === $version && $e['action'] !== 'withdraw') === []) {
                throw new InvalidArgumentException('يمكن الرجوع فقط إلى نسخة نُشرت من قبل.');
            }
            $public = lessonPublicView($row['body'], $version);
            if (isset($public['composition'])) throw new InvalidArgumentException('المعاينة كشفت سجل التأليف الخاص، فمُنعت.');
            $after = ['published' => true, 'version' => $version, 'contentHash' => $row['contentHash'],
                'ar' => ['title' => $public['content']['ar']['title'], 'minutes' => $public['content']['ar']['readingMinutes'], 'sha' => hash('sha256', $public['content']['ar']['markup'])],
                'en' => ['title' => $public['content']['en']['title'], 'minutes' => $public['content']['en']['readingMinutes'], 'sha' => hash('sha256', $public['content']['en']['markup'])]];
        }
        $parts = jrnEditorLessonParts($db, $mode, $lessonId, $version);
    } catch (InvalidArgumentException $error) {
        $errors[] = $error->getMessage();
    }
    return ['ok' => $errors === [], 'errors' => $errors, 'before' => jrnEditorLessonView($db, $lessonId), 'after' => $after, 'impact' => jrnEditorLessonImpact($db, $lessonId), 'parts' => $parts,
        'facts' => ['journeyReleasesChange' => false, 'sessionCopiesChange' => false, 'progressDeleted' => false]];
}

function jrnEditorLessonPreview(PDO $db, array $user, string $mode, string $lessonId, int $version, ?int $now = null): array
{
    $actor = jrnEditorOwner($user);
    $simulation = jrnEditorLessonSimulate($db, $mode, $lessonId, $version);
    $action = $mode === 'withdraw' ? 'withdraw' : ($mode === 'rollback' ? 'rollback' : 'publish');
    $publication = $simulation['ok'] ? m4PreviewPublication(JRN_EDITOR_DOMAIN, $action, $simulation['parts']) : null;
    $confirmation = $publication !== null && $publication['allowed'] ? m4PreviewIssue($db, $actor, JRN_EDITOR_DOMAIN, "$mode:$lessonId", $action, $simulation['parts'], $now) : null;
    return ['mode' => $mode, 'lessonId' => $lessonId, 'version' => $version, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

function jrnEditorLessonConfirm(PDO $db, array $user, string $mode, string $lessonId, int $version, string $token, bool $confirmed, string $reason, ?int $now = null): array
{
    $actor = jrnEditorOwner($user);
    if (!$confirmed) throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
    jrnEditorMigrate($db);
    if (!in_array($mode, ['publish', 'withdraw', 'rollback'], true)) throw new InvalidArgumentException('نوع التغيير غير معروف.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        m4PreviewConsume($db, $actor, $token, JRN_EDITOR_DOMAIN, "$mode:$lessonId", $mode === 'withdraw' ? 'withdraw' : ($mode === 'rollback' ? 'rollback' : 'publish'),
            jrnEditorLessonParts($db, $mode, $lessonId, $version), $now);
        $result = match ($mode) {
            'publish' => lessonPublish($db, $lessonId, $version, true, $actor, trim($reason) ?: 'publish'),
            'rollback' => lessonRollback($db, $lessonId, $version, $reason, true, $actor),
            'withdraw' => lessonWithdraw($db, $lessonId, $reason, true, $actor),
        };
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
}
