<?php
declare(strict_types=1);

/*
 * Journey packages, settings, history and releases for any journey that is
 * not built in. A package carries a definition and the session drafts in
 * one file. Every import goes to private drafts: the definition is checked
 * to stay draft or in-review, the preview shows what would be created,
 * updated, left unchanged or held by a conflict, and the commit needs the
 * preview's token and the owner's explicit confirmation. An import can be
 * rolled back as one batch while nothing newer was saved on top of it.
 *
 * Releasing is a separate owner decision in the dashboard: it records an
 * exact snapshot of approved revisions and only when the readiness report
 * has nothing left open. Nothing in this file deploys or publishes; the
 * staging bundle is built from release snapshots only, so an unreleased or
 * unapproved session never reaches a public file.
 */

require_once __DIR__ . '/journeys-model.php';
require_once __DIR__ . '/hijri-calendar.php';

const JRN_PACKAGE_KIND = 'madar-journey-package';
const JRN_PACKAGE_MAX_BYTES = 20 * 1024 * 1024;
const JRN_PACKAGE_MAX_DOCUMENTS = 20;
const JRN_PACKAGE_MAX_TEXT = 100000;
const JRN_TEXT_KINDS = ['overview', 'detailed', 'reflection', 'note', 'vocabulary'];
/**
 * The same lesson with its pictures and a question, for a story read with a
 * child. A kind of its own, so an app that does not know it skips it and
 * goes on showing the lesson, which must hold exactly the same words.
 */
const JRN_STORY = 'story';
/**
 * Kinds a session draft's documents may have: the text blocks above, and
 * `lesson`, one finished lesson in the madar.lesson/1 markup (see
 * jrnLessonProblems). A lesson is not a definition block: apps that know it
 * draw it in place of the session's short texts, and older apps skip it and
 * keep the overview, so a session with a lesson still carries one.
 */
const JRN_DOCUMENT_KINDS = [...JRN_TEXT_KINDS, 'lesson', JRN_STORY];
const JRN_LESSON_PRACTICE = ['تطبيق عملي اختياري', 'Optional practical step'];
const JRN_LESSON_SUMMARY = ['خلاصة الدرس', 'Summary'];
const JRN_SETTINGS_DEFAULT = ['enabled' => false, 'homeVisible' => false, 'homePriority' => 100, 'offline' => true, 'cover' => null];
/**
 * Optional controls added by M4-J1/J2. They are stored only once the owner sets them explicitly (a journey saved
 * before M4 keeps exactly the bytes it had), and a missing key reads as the value shown here: no window, and the
 * legacy behaviour in which publishing a journey also switches it on.
 */
const JRN_CONTROL_EXTRA = ['availableFrom' => null, 'availableUntil' => null, 'explicit' => false];
const JRN_COVER_PATTERN = '#^/journey-media/[A-Za-z0-9][A-Za-z0-9._-]{0,63}/[A-Za-z0-9][A-Za-z0-9._/-]{0,190}\.(?:jpg|jpeg|png|webp)$#D';

/** Append one line to the journey history. It never holds content text. */
function jrnEvent(PDO $db, string $journeyId, string $action, array $detail, string $actor): void
{
    if ($journeyId === 'ramadan-v2') catalogCacheClear($db);
    $db->prepare('INSERT INTO journey_events(journey_id, action, detail, actor, at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$journeyId, $action, catalogJson($detail), $actor, time()]);
}

function jrnEvents(PDO $db, string $journeyId, int $limit = 50): array
{
    jrnMigrate($db);
    $query = $db->prepare('SELECT id, action, detail, actor, at FROM journey_events WHERE journey_id = ? ORDER BY id DESC LIMIT ?');
    $query->bindValue(1, $journeyId);
    $query->bindValue(2, max(1, min(200, $limit)), PDO::PARAM_INT);
    $query->execute();
    return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'action' => $row['action'],
        'detail' => json_decode($row['detail'], true) ?? [], 'actor' => $row['actor'], 'at' => (int) $row['at']],
        $query->fetchAll(PDO::FETCH_ASSOC));
}

/** One session draft from a package: the package's own words, unchanged. */
function jrnPackageSession(mixed $raw, int $index, array &$invalid): ?array
{
    $at = "sessions[$index]";
    if (!is_array($raw) || !jrnIsId($raw['id'] ?? null)) {
        $invalid[] = "$at: id";
        return null;
    }
    $id = $raw['id'];
    if (isset($raw['baseRevision']) && (!is_int($raw['baseRevision']) || $raw['baseRevision'] < 0)) {
        $invalid[] = "session $id: baseRevision";
    }
    $title = null;
    if (isset($raw['title'])) {
        $title = jrnText($raw['title']);
        if ($title === null) $invalid[] = "session $id: title needs Arabic and English";
    }
    $docs = $raw['documents'] ?? null;
    if (!is_array($docs) || !array_is_list($docs) || $docs === [] || count($docs) > JRN_PACKAGE_MAX_DOCUMENTS) {
        $invalid[] = "session $id: documents must be a list of 1 to " . JRN_PACKAGE_MAX_DOCUMENTS;
        $docs = [];
    }
    $documents = [];
    $seen = [];
    foreach ($docs as $d => $doc) {
        $where = "session $id: documents[$d]";
        if (!is_array($doc) || !in_array($doc['kind'] ?? null, JRN_DOCUMENT_KINDS, true)
            || !in_array($doc['language'] ?? null, ['ar', 'en'], true)
            || !is_string($doc['plainText'] ?? null) || trim($doc['plainText']) === ''
            || mb_strlen($doc['plainText']) > JRN_PACKAGE_MAX_TEXT
            || (isset($doc['title']) && (!is_string($doc['title']) || mb_strlen($doc['title']) > 300))) {
            $invalid[] = $where;
            continue;
        }
        if ($doc['kind'] === 'lesson') {
            foreach (jrnLessonProblems($doc['plainText']) as $problem) $invalid[] = "$where: lesson $problem";
        }
        if ($doc['kind'] === JRN_STORY) {
            foreach (jrnLessonProblems($doc['plainText'], true) as $problem) $invalid[] = "$where: story $problem";
        }
        $key = $doc['kind'] . '|' . $doc['language'];
        if (isset($seen[$key])) $invalid[] = "$where: a second {$doc['kind']} in {$doc['language']}";
        $seen[$key] = true;
        $documents[] = ['kind' => $doc['kind'], 'language' => $doc['language'],
            'title' => isset($doc['title']) ? $doc['title'] : null, 'plainText' => $doc['plainText']];
    }
    foreach (['ar', 'en'] as $language) {
        if (isset($seen["lesson|$language"]) && !isset($seen["overview|$language"])) {
            $invalid[] = "session $id: a lesson in $language needs an overview in $language for apps that do not show lessons";
        }
    }
    foreach (jrnStoryMismatches($documents) as $problem) $invalid[] = "session $id: $problem";
    $source = [];
    if (isset($raw['source'])) {
        if (!is_array($raw['source']) || array_is_list($raw['source']) || count($raw['source']) > 10) {
            $invalid[] = "session $id: source";
        } else {
            foreach ($raw['source'] as $field => $value) {
                if (!jrnIsId($field) || ($value !== null && (!is_string($value) || mb_strlen($value) > 200))) {
                    $invalid[] = "session $id: source.$field";
                    continue;
                }
                $source[$field] = $value;
            }
        }
    }
    $body = ['title' => $title, 'documents' => $documents] + ($source === [] ? [] : ['source' => $source]);
    $json = catalogJson($body);
    return ['id' => $id, 'baseRevision' => $raw['baseRevision'] ?? null, 'body' => $json, 'hash' => hash('sha256', $json)];
}

/**
 * Names the platform uses for its own records (fiqh-088, hadeethenc:4810,
 * RAM-HLOOK-13, mh:…, kind:id, article slugs with a number). They belong in
 * a lesson's source records, never in the words a reader sees.
 */
const JRN_INTERNAL_ID = '/(?<![\w:-])(?:(?:mh|hadeethenc|fiqh_issue|quran_verse|tafsir|article|hadith|lesson):[a-z0-9]|RAM-[A-Z]+-\d+|QTJ-\d+|[a-z]+(?:-[a-z]+)*-\d{3,}(?![\w-]))/u';

/** The internal names found in the text a reader sees. */
function jrnLessonInternalIds(string $markup): array
{
    $visible = preg_replace('/^::(?:quran|hadith) \S+( \|)?/mu', '', $markup);
    preg_match_all(JRN_INTERNAL_ID, (string) $visible, $found);
    return array_values(array_unique($found[0]));
}

/**
 * Problems in one lesson's markup (madar.lesson/1), as short phrases; an
 * empty list means the app can draw it. The same rules as the app's
 * LessonDocument.parse, so a lesson the app would refuse never gets saved:
 * a title, known directives only, verse and hadith lines followed by their
 * words, every footnote marker with one note and every note used, and no
 * link, tag or markdown link anywhere in the words. Pictures and questions
 * are known only in a story ([$story]).
 */
function jrnLessonProblems(string $markup, bool $story = false): array
{
    $problems = [];
    if (preg_match('#<\s*/?\s*[a-zA-Z]|https?://|javascript:|\]\(#i', $markup)) $problems[] = 'has a link or a tag';
    foreach (jrnLessonInternalIds($markup) as $found) $problems[] = "shows an internal id to the reader ($found)";
    $lines = preg_split('/\R/u', $markup);
    $title = 0;
    $blocks = 0;
    $notes = [];
    $marks = [];
    for ($i = 0, $n = count($lines); $i < $n; $i++) {
        $line = rtrim($lines[$i]);
        if (trim($line) === '') continue;
        if (str_starts_with($line, '@title ')) {
            $title++;
            if (trim(substr($line, 7)) === '') $problems[] = 'title is empty';
            continue;
        }
        if (str_starts_with($line, '@subtitle ')) continue;
        if (str_starts_with($line, '## ')) {
            if (trim(substr($line, 3)) === '') $problems[] = 'has an empty heading';
            $blocks++;
            continue;
        }
        if (preg_match('/^::quran (\d{1,3}):(\d{1,3})$/D', $line, $m) || preg_match('/^::hadith [a-z]+:[0-9a-z]+ \| .+$/D', $line)) {
            $next = $lines[$i + 1] ?? '';
            $i++;
            if (trim($next) === '') $problems[] = 'line ' . $i . ': a verse or hadith without its words';
            if (isset($m[1]) && ((int) $m[1] < 1 || (int) $m[1] > 114 || (int) $m[2] < 1)) $problems[] = "line $i: no such verse";
            $m = [];
            $blocks++;
            continue;
        }
        if ($story && preg_match(JRN_STORY_IMAGE, $line) === 1) {
            $blocks++;
            continue;
        }
        if ($story && str_starts_with($line, '::quiz ')) {
            $end = jrnStoryQuestionEnd($lines, $i);
            if ($end === null) $problems[] = 'line ' . ($i + 1) . ': a question needs two to four answers, one of them right, and the words said for it';
            else $i = $end;
            $blocks++;
            continue;
        }
        if (str_starts_with($line, '::') || str_starts_with($line, '@')) {
            $problems[] = 'line ' . ($i + 1) . ': unknown directive';
            continue;
        }
        if (preg_match('/^\[\^(\d{1,3})\]: \S/u', $line, $m)) {
            if (isset($notes[$m[1]])) $problems[] = "note {$m[1]} appears twice";
            $notes[$m[1]] = true;
            continue;
        }
        preg_match_all('/\[\^(\d{1,3})\]/', $line, $found);
        foreach ($found[1] as $number) $marks[$number] = true;
        $blocks++;
    }
    if ($title !== 1) $problems[] = 'needs one @title line';
    if ($blocks === 0) $problems[] = 'has no text';
    foreach (array_keys($marks) as $number) if (!isset($notes[$number])) $problems[] = "marker $number has no note";
    foreach (array_keys($notes) as $number) if (!isset($marks[$number])) $problems[] = "note $number is not used";
    return array_values(array_unique($problems));
}

/** A picture line of a story: a file name in the journey's own media folder, never an address, and what it shows. */
const JRN_STORY_IMAGE = '/^::image ([a-z0-9][a-z0-9-]{0,62}\.(?:webp|jpg|png)) \| \S.*$/Du';

/**
 * The last line of the question that starts at [$at], or null when it is
 * not whole: `- ` answers with one `* ` right one, two to four together,
 * then `= ` and the words said for the right answer.
 *
 * @param list<string> $lines
 */
function jrnStoryQuestionEnd(array $lines, int $at): ?int
{
    if (trim(substr($lines[$at], 7)) === '') return null;
    $answers = $right = 0;
    for ($i = $at + 1, $n = count($lines); $i < $n; $i++) {
        if (preg_match('/^([-*=]) \S/u', trim($lines[$i]), $m) !== 1) return null;
        if ($m[1] === '=') return $answers >= 2 && $answers <= 4 && $right === 1 ? $i : null;
        $answers++;
        if ($m[1] === '*') $right++;
    }
    return null;
}

/**
 * The picture files a story names, in order.
 *
 * @return list<string>
 */
function jrnStoryPictures(string $markup): array
{
    $out = [];
    foreach (preg_split('/\R/u', $markup) as $line) if (preg_match(JRN_STORY_IMAGE, rtrim($line), $m) === 1) $out[] = $m[1];
    return $out;
}

/** A story without its pictures and questions, one line of words after another: what its lesson must say. */
function jrnStoryWords(string $markup): array
{
    $lines = preg_split('/\R/u', $markup);
    $out = [];
    for ($i = 0, $n = count($lines); $i < $n; $i++) {
        $line = rtrim($lines[$i]);
        if (trim($line) === '' || preg_match(JRN_STORY_IMAGE, $line) === 1) continue;
        if (str_starts_with($line, '::quiz ')) {
            $i = jrnStoryQuestionEnd($lines, $i) ?? $i;
            continue;
        }
        $out[] = $line;
    }
    return $out;
}

/** A story stands beside a lesson with the same words, so readers of every app version read one approved text. */
function jrnStoryMismatches(array $documents): array
{
    $texts = [];
    foreach ($documents as $doc) $texts[$doc['kind'] . '|' . $doc['language']] = $doc['plainText'];
    $problems = [];
    foreach (['ar', 'en'] as $language) {
        $story = $texts[JRN_STORY . "|$language"] ?? null;
        if ($story === null) continue;
        $lesson = $texts["lesson|$language"] ?? null;
        if ($lesson === null) $problems[] = "a story in $language needs a lesson in $language for apps that do not show stories";
        elseif (jrnStoryWords($story) !== jrnStoryWords($lesson)) $problems[] = "the story in $language does not have the same words as its lesson";
    }
    return $problems;
}

/**
 * A lesson's words as plain reading text, for the catalog and for AI
 * readers: directives and markers removed, verses and hadith kept with
 * their references, notes listed at the end.
 */
function jrnLessonPlainText(string $markup): string
{
    $out = [];
    $notes = [];
    $lines = preg_split('/\R/u', $markup);
    for ($i = 0, $n = count($lines); $i < $n; $i++) {
        $line = trim($lines[$i]);
        if ($line === '') continue;
        if (str_starts_with($line, '@title ') || str_starts_with($line, '@subtitle ')) {
            $out[] = trim(substr($line, strpos($line, ' ') + 1));
        } elseif (str_starts_with($line, '## ')) {
            $out[] = trim(substr($line, 3));
        } elseif (preg_match('/^::quran (\d{1,3}:\d{1,3})$/D', $line, $m)) {
            $out[] = '﴿' . trim($lines[++$i] ?? '') . '﴾ [' . $m[1] . ']';
        } elseif (preg_match('/^::hadith ([a-z]+:[0-9a-z]+) \| (.+)$/D', $line, $m)) {
            $out[] = '«' . trim($lines[++$i] ?? '') . '» (' . trim($m[2]) . ')';
        } elseif (preg_match('/^\[\^(\d{1,3})\]: (.+)$/u', $line, $m)) {
            $notes[] = $m[1] . '. ' . $m[2];
        } else {
            $out[] = str_replace('**', '', preg_replace('/\[\^(\d{1,3})\]/', '[$1]', $line));
        }
    }
    return implode("\n\n", $out) . ($notes === [] ? '' : "\n\n" . implode("\n", $notes));
}

/**
 * Read a journey package. The file is untrusted data: every field is
 * checked, nothing in it is followed, and a package that asks to be
 * published is refused. Problems are listed; a package with any problem
 * can be previewed but not saved.
 */
function jrnReadPackage(string $json): array
{
    if (strlen($json) > JRN_PACKAGE_MAX_BYTES) throw new InvalidArgumentException('The journey package exceeds the size limit.');
    $raw = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($raw) || array_is_list($raw) || ($raw['schemaVersion'] ?? null) !== 1
        || ($raw['kind'] ?? null) !== JRN_PACKAGE_KIND) {
        throw new InvalidArgumentException('This is not a journey package (schemaVersion 1, kind ' . JRN_PACKAGE_KIND . ').');
    }
    if (($raw['publishAllowed'] ?? null) !== false) {
        throw new InvalidArgumentException('A journey package must say publishAllowed: false. Importing never publishes.');
    }
    if (!is_string($raw['packageId'] ?? null) || preg_match('/^[a-z0-9][a-z0-9._-]{0,79}$/iD', $raw['packageId']) !== 1) {
        throw new InvalidArgumentException('The journey package needs a packageId.');
    }
    $invalid = [];
    $warnings = [];
    $payload = jrnDefinitionPayload(catalogJson($raw['definition'] ?? null));
    $def = $payload['definition'];
    foreach ($payload['issues'] as $issue) $invalid[] = "definition: $issue";
    if (($raw['journeyId'] ?? null) !== $def['id']) $invalid[] = 'journeyId: does not match the definition id';
    $base = $raw['baseDefinitionRevision'] ?? null;
    if ($base !== null && (!is_int($base) || $base < 0)) $invalid[] = 'baseDefinitionRevision';
    $sessions = jrnSessions($def);
    $list = $raw['sessions'] ?? [];
    if (!is_array($list) || !array_is_list($list) || count($list) > JRN_MAX_SESSIONS) {
        $invalid[] = 'sessions: a list was expected';
        $list = [];
    }
    $rows = [];
    foreach ($list as $i => $item) {
        $row = jrnPackageSession($item, $i, $invalid);
        if ($row === null) continue;
        if (isset($rows[$row['id']])) {
            $invalid[] = "session {$row['id']}: appears twice";
            continue;
        }
        if (!isset($sessions[$row['id']])) $invalid[] = "session {$row['id']}: not in the definition";
        $rows[$row['id']] = $row;
    }
    foreach ($sessions as $id => $session) {
        $text = array_filter($session['blocks'] ?? [], static fn (array $b): bool => in_array($b['type'], JRN_TEXT_KINDS, true));
        if ($text !== [] && !isset($rows[$id])) $warnings[] = "session $id: has text blocks but no draft in this package";
    }
    $ordered = [];
    foreach (array_keys($sessions) as $id) if (isset($rows[$id])) $ordered[] = $rows[$id];
    foreach ($rows as $id => $row) if (!isset($sessions[$id])) $ordered[] = $row;
    $digest = hash('sha256', catalogJson([$raw['packageId'], $payload['hash'], $base,
        array_map(static fn (array $r): array => [$r['id'], $r['hash'], $r['baseRevision']], $ordered)]));
    return ['packageId' => $raw['packageId'], 'journeyId' => $def['id'], 'digest' => $digest,
        'definition' => $def, 'definitionBody' => $payload['body'], 'definitionHash' => $payload['hash'],
        'baseDefinitionRevision' => $base, 'rows' => $ordered, 'invalid' => $invalid, 'warnings' => $warnings];
}

/** Resolve a package's references. journey-session links are checked against the package itself. */
function jrnPackageReferences(PDO $db, array $package): array
{
    $sessions = jrnSessions($package['definition']);
    $counts = [];
    $open = [];
    foreach ($sessions as $id => $session) {
        foreach ($session['blocks'] ?? [] as $block) {
            if (!isset($block['ref'])) continue;
            $ref = $block['ref'];
            $result = $ref['kind'] === 'journey-session'
                ? ['kind' => $ref['kind'], 'id' => $ref['id'], 'status' => isset($sessions[$ref['id']]) ? 'ok' : 'not_found']
                : jrnResolveReference($db, $package['journeyId'], $ref);
            $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
            if (!in_array($result['status'], ['ok', 'draft'], true) && count($open) < 300) {
                $open[] = ['sessionId' => $id, 'blockId' => $block['id']] + $result;
            }
        }
    }
    ksort($counts);
    return ['counts' => $counts, 'unresolved' => $open];
}

/**
 * Lesson copies in a package that point at the lesson store (source.lessonId
 * in the lesson:<journey>:<session> form, or source.lessonVersion) must carry
 * exactly that store version's words. Older pilot packages that name no store
 * version are checked by the markup rules only.
 */
function jrnPackageLessonIssues(PDO $db, array $package): array
{
    $issues = [];
    foreach ($package['rows'] as $row) {
        $body = json_decode($row['body'], true);
        $source = is_array($body['source'] ?? null) ? $body['source'] : [];
        if (!lessonIsId($source['lessonId'] ?? null) && !isset($source['lessonVersion'])) continue;
        $issues = [...$issues, ...lessonCheckJourneyCopy($db, $package['journeyId'], $row['id'], $body)];
    }
    return $issues;
}

/** What an import would do, against the drafts stored now. */
function jrnImportPlan(PDO $db, array $package): array
{
    jrnMigrate($db);
    $id = $package['journeyId'];
    $heads = $db->prepare('SELECT h.revision, h.last_revision, r.body_hash FROM journey_definition_heads h
        LEFT JOIN journey_definition_revisions r ON r.journey_id = h.journey_id AND r.revision = h.revision
        WHERE h.journey_id = ?');
    $heads->execute([$id]);
    $head = $heads->fetch(PDO::FETCH_ASSOC) ?: ['revision' => 0, 'last_revision' => 0, 'body_hash' => null];
    $current = (int) $head['revision'];
    $base = $package['baseDefinitionRevision'];
    $definition = ['revision' => $current, 'lastRevision' => (int) $head['last_revision'], 'outcome' => match (true) {
        $head['body_hash'] !== null && hash_equals($head['body_hash'], $package['definitionHash']) => 'unchanged',
        $base !== null && $base !== $current => 'conflicts',
        $current === 0 => 'created',
        default => 'updated',
    }];
    $query = $db->prepare('SELECT h.session_id, h.revision, h.last_revision, r.body_hash FROM journey_session_heads h
        LEFT JOIN journey_session_revisions r ON r.journey_id = h.journey_id AND r.session_id = h.session_id AND r.revision = h.revision
        WHERE h.journey_id = ?');
    $query->execute([$id]);
    $stored = $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => 0];
    $rows = [];
    foreach ($package['rows'] as $row) {
        $s = $stored[$row['id']] ?? ['revision' => 0, 'last_revision' => 0, 'body_hash' => null];
        $revision = (int) $s['revision'];
        $outcome = match (true) {
            $s['body_hash'] !== null && $revision > 0 && hash_equals($s['body_hash'], $row['hash']) => 'unchanged',
            $row['baseRevision'] !== null && $row['baseRevision'] !== $revision => 'conflicts',
            $revision === 0 => 'created',
            default => 'updated',
        };
        $counts[$outcome]++;
        $rows[] = ['id' => $row['id'], 'revision' => $revision, 'lastRevision' => (int) $s['last_revision'], 'outcome' => $outcome];
    }
    $sessions = jrnSessions($package['definition']);
    $orphans = [];
    foreach ($stored as $sessionId => $s) {
        if ((int) $s['revision'] > 0 && !isset($sessions[$sessionId])) $orphans[] = $sessionId;
    }
    return ['definition' => $definition, 'rows' => $rows, 'counts' => $counts, 'orphanedDrafts' => $orphans];
}

function jrnImportHash(array $package, array $plan): string
{
    return hash('sha256', catalogJson([$package['digest'], $plan['definition'], $plan['rows']]));
}

/**
 * Preview an import. It saves nothing. A confirmation token is offered only
 * when the package has no problems, no conflicts and something to save.
 */
function jrnPreviewImport(PDO $db, array $package, int $keyId): array
{
    $plan = jrnImportPlan($db, $package);
    $conflicts = $plan['counts']['conflicts'] + ($plan['definition']['outcome'] === 'conflicts' ? 1 : 0);
    $changes = $plan['counts']['created'] + $plan['counts']['updated']
        + (in_array($plan['definition']['outcome'], ['created', 'updated'], true) ? 1 : 0);
    $prior = $db->prepare('SELECT committed_at, rolled_back_at FROM journey_imports WHERE digest = ?');
    $prior->execute([$package['digest']]);
    $previous = $prior->fetch(PDO::FETCH_ASSOC);
    $report = ['packageId' => $package['packageId'], 'journeyId' => $package['journeyId'], 'digest' => $package['digest'],
        'sessions' => count(jrnSessions($package['definition'])), 'drafts' => count($package['rows']),
        'invalid' => $package['invalid'], 'warnings' => $package['warnings'],
        'references' => jrnPackageReferences($db, $package),
        'previouslyImported' => $previous === false ? null
            : ['committedAt' => (int) $previous['committed_at'], 'rolledBack' => $previous['rolled_back_at'] !== null],
        'saved' => false, 'published' => false] + $plan;
    // A lesson copy must equal the lesson-store version it names: one source of truth.
    $report['invalid'] = [...$report['invalid'], ...jrnPackageLessonIssues($db, $package)];
    $report['blocked'] = match (true) {
        $report['invalid'] !== [] => 'invalid',
        $conflicts > 0 => 'conflicts',
        $changes === 0 => 'nothing_to_save',
        $previous !== false && $previous['rolled_back_at'] !== null => 'rolled_back',
        default => null,
    };
    if ($report['blocked'] === null) {
        $report['confirmation'] = relationshipToken($db, $keyId, 'journeys', 'import', jrnImportHash($package, $plan));
    }
    return $report;
}

/**
 * Save a previewed package as private drafts, in one transaction. A replay
 * of the same confirmed commit returns the first result.
 */
function jrnCommitImport(PDO $db, array $package, int $keyId, string $actor, string $confirmation, bool $ownerConfirmed): array
{
    if (!$ownerConfirmed || $package['invalid'] !== [] || jrnPackageLessonIssues($db, $package) !== []) {
        throw new InvalidArgumentException('This journey package is blocked from import.');
    }
    jrnMigrate($db);
    relationshipTables($db);
    $id = $package['journeyId'];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $prior = $db->prepare('SELECT result, rolled_back_at FROM journey_imports WHERE digest = ?');
        $prior->execute([$package['digest']]);
        $previous = $prior->fetch(PDO::FETCH_ASSOC);
        if ($previous !== false) {
            if ($previous['rolled_back_at'] !== null) {
                throw new InvalidArgumentException('This import was rolled back. Prepare a new package to import it again.');
            }
            $lookup = $db->prepare('SELECT payload_hash, used_at, result FROM relationship_confirmations WHERE token_hash = ?');
            $lookup->execute([hash('sha256', $confirmation)]);
            $saved = $lookup->fetch(PDO::FETCH_ASSOC);
            if ($saved === false || $saved['used_at'] === null || $saved['result'] !== $previous['result']) {
                throw new InvalidArgumentException('This exact package has already been imported.');
            }
            $replay = relationshipTokenCheck($db, $confirmation, $keyId, 'journeys', 'import', $saved['payload_hash']);
            if (!$replay['ok'] || !$replay['replayed']) throw new InvalidArgumentException($replay['code']);
            $db->exec('COMMIT');
            return qtjReadJson($previous['result']) + ['replayed' => true];
        }
        $plan = jrnImportPlan($db, $package);
        $token = relationshipTokenCheck($db, $confirmation, $keyId, 'journeys', 'import', jrnImportHash($package, $plan));
        $conflicts = $plan['counts']['conflicts'] + ($plan['definition']['outcome'] === 'conflicts' ? 1 : 0);
        if (!$token['ok'] || $token['replayed'] || $conflicts > 0) {
            throw new InvalidArgumentException($conflicts > 0 ? 'REVISION_CONFLICT' : $token['code']);
        }
        $now = time();
        $definition = ['from' => $plan['definition']['revision'], 'to' => null];
        if (in_array($plan['definition']['outcome'], ['created', 'updated'], true)) {
            $next = $plan['definition']['lastRevision'] + 1;
            $db->prepare('INSERT INTO journey_definition_revisions(journey_id, revision, previous_revision, body, body_hash, actor, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, $next, $plan['definition']['revision'], $package['definitionBody'],
                    $package['definitionHash'], $actor, $now]);
            $db->prepare('INSERT INTO journey_definition_heads(journey_id, revision, last_revision) VALUES (?, ?, ?)
                ON CONFLICT(journey_id) DO UPDATE SET revision = excluded.revision, last_revision = excluded.last_revision')
                ->execute([$id, $next, $next]);
            $definition['to'] = $next;
        }
        $revision = $db->prepare('INSERT INTO journey_session_revisions(journey_id, session_id, revision, previous_revision, import_digest, body, body_hash)
            VALUES (?, ?, ?, ?, ?, ?, ?)');
        $head = $db->prepare('INSERT INTO journey_session_heads(journey_id, session_id, revision, last_revision) VALUES (?, ?, ?, ?)
            ON CONFLICT(journey_id, session_id) DO UPDATE SET revision = excluded.revision, last_revision = excluded.last_revision');
        foreach ($package['rows'] as $i => $row) {
            $step = $plan['rows'][$i];
            if ($step['outcome'] === 'unchanged') continue;
            $next = $step['lastRevision'] + 1;
            $revision->execute([$id, $row['id'], $next, $step['revision'], $package['digest'], $row['body'], $row['hash']]);
            $head->execute([$id, $row['id'], $next, $next]);
        }
        $result = ['saved' => true, 'published' => false, 'journeyId' => $id, 'packageId' => $package['packageId'],
            'digest' => $package['digest'], 'definition' => $definition, 'counts' => $plan['counts']];
        $db->prepare('INSERT INTO journey_imports(digest, journey_id, package_id, actor, committed_at, result) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$package['digest'], $id, $package['packageId'], $actor, $now, catalogJson($result)]);
        jrnEvent($db, $id, 'import', ['packageId' => $package['packageId'], 'digest' => $package['digest'],
            'definition' => $definition, 'counts' => $plan['counts']], $actor);
        relationshipTokenUse($db, $confirmation, $result);
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/** Imports of one journey, newest first. */
function jrnImportHistory(PDO $db, ?string $journeyId = null, int $limit = 50): array
{
    jrnMigrate($db);
    $sql = 'SELECT digest, journey_id, package_id, actor, committed_at, result, rolled_back_at, rolled_back_by FROM journey_imports';
    $query = $db->prepare($sql . ($journeyId === null ? '' : ' WHERE journey_id = ?') . ' ORDER BY committed_at DESC, rowid DESC LIMIT '
        . max(1, min(200, $limit)));
    $query->execute($journeyId === null ? [] : [$journeyId]);
    return array_map(static function (array $row): array {
        $result = json_decode($row['result'], true) ?: [];
        return ['digest' => $row['digest'], 'journeyId' => $row['journey_id'], 'packageId' => $row['package_id'],
            'actor' => $row['actor'], 'committedAt' => (int) $row['committed_at'], 'counts' => $result['counts'] ?? null,
            'definition' => $result['definition'] ?? null,
            'rolledBackAt' => $row['rolled_back_at'] === null ? null : (int) $row['rolled_back_at'], 'rolledBackBy' => $row['rolled_back_by']];
    }, $query->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Undo one import: restore the definition and every session draft it wrote
 * to their previous revisions. Refused as a whole when anything newer was
 * saved on top of the import. The import's revisions stay in history.
 */
function jrnRollbackImport(PDO $db, string $digest, string $actor): array
{
    jrnMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT journey_id, result FROM journey_imports WHERE digest = ? AND rolled_back_at IS NULL');
        $query->execute([$digest]);
        $batch = $query->fetch(PDO::FETCH_ASSOC);
        if ($batch === false) throw new InvalidArgumentException('No active journey import with that digest.');
        $id = $batch['journey_id'];
        $result = qtjReadJson($batch['result']);
        $to = $result['definition']['to'] ?? null;
        if ($to !== null) {
            $head = $db->prepare('UPDATE journey_definition_heads SET revision = ? WHERE journey_id = ? AND revision = ?');
            $head->execute([(int) $result['definition']['from'], $id, (int) $to]);
            if ($head->rowCount() !== 1) throw new InvalidArgumentException('A later definition draft blocks this rollback.');
        }
        $rows = $db->prepare('SELECT session_id, revision, previous_revision FROM journey_session_revisions
            WHERE journey_id = ? AND import_digest = ?');
        $rows->execute([$id, $digest]);
        $restored = 0;
        $head = $db->prepare('UPDATE journey_session_heads SET revision = ? WHERE journey_id = ? AND session_id = ? AND revision = ?');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $head->execute([(int) $row['previous_revision'], $id, $row['session_id'], (int) $row['revision']]);
            if ($head->rowCount() !== 1) throw new InvalidArgumentException('A later session draft blocks this rollback.');
            $restored++;
        }
        $db->prepare('UPDATE journey_imports SET rolled_back_at = ?, rolled_back_by = ? WHERE digest = ?')
            ->execute([time(), $actor, $digest]);
        jrnEvent($db, $id, 'import_rollback', ['digest' => $digest, 'sessions' => $restored,
            'definition' => $to === null ? null : ['from' => $to, 'to' => (int) $result['definition']['from']]], $actor);
        $db->exec('COMMIT');
        return ['journeyId' => $id, 'digest' => $digest, 'sessions' => $restored, 'definitionRestored' => $to !== null];
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/* ---------- Definition history and owner edits ---------- */

function jrnDefinitionRevisions(PDO $db, string $journeyId): array
{
    jrnMigrate($db);
    $entry = jrnDefinition($db, $journeyId);
    $query = $db->prepare('SELECT revision, previous_revision, body_hash, actor, created_at FROM journey_definition_revisions
        WHERE journey_id = ? ORDER BY revision DESC');
    $query->execute([$journeyId]);
    $current = $entry['revision'] ?? 0;
    return array_map(static fn (array $row): array => ['revision' => (int) $row['revision'],
        'previousRevision' => (int) $row['previous_revision'], 'hash' => $row['body_hash'], 'actor' => $row['actor'],
        'createdAt' => (int) $row['created_at'], 'current' => (int) $row['revision'] === $current],
        $query->fetchAll(PDO::FETCH_ASSOC));
}

/** Save a definition the owner changed in the dashboard as a new revision on top of $expected. */
function jrnOwnerDefinition(PDO $db, string $journeyId, int $expected, callable $change, string $action, array $detail, string $actor): array
{
    if ($journeyId === JRN_TAFSIR_ID) throw new InvalidArgumentException('The Tafsir Journey is built in and is configured in its own section.');
    jrnMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
        if ($entry['revision'] !== $expected) throw new InvalidArgumentException('The definition changed after you opened it. Open it again.');
        $payload = jrnDefinitionPayload(catalogJson($change($entry['definition'])));
        if ($payload['issues'] !== []) throw new InvalidArgumentException('The changed definition has problems: ' . implode('; ', $payload['issues']));
        if (hash_equals(hash('sha256', catalogJson($entry['definition'])), $payload['hash'])) {
            $db->exec('COMMIT');
            return ['saved' => false, 'journeyId' => $journeyId, 'revision' => $expected];
        }
        $last = $db->prepare('SELECT last_revision FROM journey_definition_heads WHERE journey_id = ?');
        $last->execute([$journeyId]);
        $next = (int) $last->fetchColumn() + 1;
        $db->prepare('INSERT INTO journey_definition_revisions(journey_id, revision, previous_revision, body, body_hash, actor, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$journeyId, $next, $expected, $payload['body'], $payload['hash'], $actor, time()]);
        $db->prepare('UPDATE journey_definition_heads SET revision = ?, last_revision = ? WHERE journey_id = ?')
            ->execute([$next, $next, $journeyId]);
        jrnEvent($db, $journeyId, $action, $detail + ['from' => $expected, 'to' => $next], $actor);
        $db->exec('COMMIT');
        return ['saved' => true, 'journeyId' => $journeyId, 'revision' => $next];
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/** Bring back an earlier definition revision as a new revision. History is kept. */
function jrnRevertDefinition(PDO $db, string $journeyId, int $revision, int $expected, string $actor): array
{
    $query = $db->prepare('SELECT body FROM journey_definition_revisions WHERE journey_id = ? AND revision = ?');
    $query->execute([$journeyId, $revision]);
    $body = $query->fetchColumn();
    if ($body === false) throw new InvalidArgumentException('NOT_FOUND: Unknown definition revision.');
    return jrnOwnerDefinition($db, $journeyId, $expected, static fn (): array => qtjReadJson($body),
        'definition_revert', ['restored' => $revision], $actor);
}

/** Change the journey's own labels. Session text is never edited here. */
function jrnUpdateDetails(PDO $db, string $journeyId, array $fields, int $expected, string $actor): array
{
    $title = jrnText($fields['title'] ?? null) ?? throw new InvalidArgumentException('The title needs Arabic and English.');
    $description = isset($fields['description']) ? jrnText($fields['description']) : null;
    $category = $fields['category'] ?? null;
    $icon = $fields['icon'] ?? null;
    if (!in_array($category, JRN_CATEGORIES, true)) throw new InvalidArgumentException('Unknown category.');
    if ($icon !== null && (!is_string($icon) || preg_match('/^[a-z0-9_]{1,64}$/D', $icon) !== 1)) throw new InvalidArgumentException('Invalid icon name.');
    foreach ([$title, $description ?? ['ar' => 'x', 'en' => 'x']] as $text) {
        if (mb_strlen($text['ar']) > 300 || mb_strlen($text['en']) > 300) throw new InvalidArgumentException('Labels are limited to 300 characters.');
    }
    return jrnOwnerDefinition($db, $journeyId, $expected, static function (array $def) use ($title, $description, $category, $icon): array {
        $def['title'] = $title;
        if ($description === null || ($description['ar'] === '' && $description['en'] === '')) unset($def['description']);
        else $def['description'] = $description;
        $def['category'] = $category;
        if ($icon === null || $icon === '') unset($def['icon']);
        else $def['icon'] = $icon;
        return $def;
    }, 'definition_details', [], $actor);
}

/** Move one session up or down inside its phase. Dates and prerequisites are checked again. */
function jrnMoveSession(PDO $db, string $journeyId, string $sessionId, int $step, int $expected, string $actor): array
{
    if ($step !== -1 && $step !== 1) throw new InvalidArgumentException('A session moves one place at a time.');
    return jrnOwnerDefinition($db, $journeyId, $expected, static function (array $def) use ($sessionId, $step): array {
        foreach ($def['phases'] as &$phase) {
            foreach ($phase['sessions'] as $i => $session) {
                if ($session['id'] !== $sessionId) continue;
                $j = $i + $step;
                if (!isset($phase['sessions'][$j])) throw new InvalidArgumentException('The session is already at the edge of its phase.');
                [$phase['sessions'][$i], $phase['sessions'][$j]] = [$phase['sessions'][$j], $phase['sessions'][$i]];
                return $def;
            }
        }
        throw new InvalidArgumentException('NOT_FOUND: Unknown session.');
    }, 'session_move', ['sessionId' => $sessionId, 'step' => $step], $actor);
}

/* ---------- Availability settings ---------- */

function jrnSettings(PDO $db, string $journeyId): array
{
    jrnMigrate($db);
    $query = $db->prepare('SELECT body, actor, updated_at FROM journey_settings WHERE journey_id = ?');
    $query->execute([$journeyId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return JRN_SETTINGS_DEFAULT + JRN_CONTROL_EXTRA + ['updatedAt' => null, 'updatedBy' => null];
    $known = JRN_SETTINGS_DEFAULT + JRN_CONTROL_EXTRA;
    return array_merge($known, array_intersect_key(qtjReadJson($row['body']), $known))
        + ['updatedAt' => (int) $row['updated_at'], 'updatedBy' => $row['actor']];
}

/**
 * Save how a journey is offered: whether it is on, shown on Home, its order
 * there, whether it can be downloaded, and its cover. These settings take
 * effect only for a released journey; saving them releases nothing.
 */
function jrnSaveSettings(PDO $db, string $journeyId, array $raw, string $actor): array
{
    if ($journeyId === JRN_TAFSIR_ID) throw new InvalidArgumentException('The Tafsir Journey keeps its own switches.');
    if (jrnDefinition($db, $journeyId) === null) throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    // A caller that does not know the M4 controls (the older forms) must not erase what the owner set.
    $current = jrnSettings($db, $journeyId);
    $body = jrnSettingsBody($journeyId, $raw + array_intersect_key($current, JRN_CONTROL_EXTRA));
    $db->exec('BEGIN IMMEDIATE');
    try {
        jrnWriteSettingsLocked($db, $journeyId, $body, $actor);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
    return $body + ['journeyId' => $journeyId, 'published' => false];
}

/** The day a window bound names, or null; throws for anything that is not a real calendar day. */
function jrnWindowDay(mixed $value, string $label): ?string
{
    if ($value === null || $value === '') return null;
    if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) throw new InvalidArgumentException("$label must be a day like 2027-03-01.");
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException("$label is not a real day.");
    return $value;
}

/**
 * Check one proposed set of availability settings and return the body to store. The M4 controls are written only
 * when they differ from their defaults, so a journey nobody changed keeps its stored bytes.
 */
function jrnSettingsBody(string $journeyId, array $raw): array
{
    $priority = $raw['homePriority'] ?? null;
    $cover = $raw['cover'] ?? null;
    foreach (['enabled', 'homeVisible', 'offline'] as $flag) {
        if (!is_bool($raw[$flag] ?? null)) throw new InvalidArgumentException("$flag must be true or false.");
    }
    if (!is_int($priority) || $priority < 0 || $priority > 999) throw new InvalidArgumentException('homePriority must be 0 to 999.');
    if ($cover === '') $cover = null;
    if ($cover !== null && (!is_string($cover) || preg_match(JRN_COVER_PATTERN, $cover) !== 1
        || !str_starts_with($cover, '/journey-media/' . $journeyId . '/'))) {
        throw new InvalidArgumentException('The cover must be an image path under /journey-media/' . $journeyId . '/.');
    }
    $from = jrnWindowDay($raw['availableFrom'] ?? null, 'availableFrom');
    $until = jrnWindowDay($raw['availableUntil'] ?? null, 'availableUntil');
    if ($from !== null && $until !== null && $until < $from) throw new InvalidArgumentException('availableUntil is before availableFrom.');
    $explicit = $raw['explicit'] ?? false;
    if (!is_bool($explicit)) throw new InvalidArgumentException('explicit must be true or false.');
    $body = ['enabled' => $raw['enabled'], 'homeVisible' => $raw['homeVisible'], 'homePriority' => $priority,
        'offline' => $raw['offline'], 'cover' => $cover];
    if ($from !== null) $body['availableFrom'] = $from;
    if ($until !== null) $body['availableUntil'] = $until;
    if ($explicit) $body['explicit'] = true;
    return $body;
}

/** Whether a journey's availability window (if it has one) includes [$now]. UTC days, both ends included. */
function jrnWithinWindow(array $settings, ?int $now = null): bool
{
    $today = gmdate('Y-m-d', $now ?? time());
    $from = $settings['availableFrom'] ?? null;
    $until = $settings['availableUntil'] ?? null;
    return ($from === null || $today >= $from) && ($until === null || $today <= $until);
}

/** Internal helper. Caller owns the write transaction and authorization. */
function jrnWriteSettingsLocked(PDO $db, string $journeyId, array $body, string $actor): void
{
    $db->prepare('INSERT INTO journey_settings(journey_id, body, actor, updated_at) VALUES (?, ?, ?, ?)
        ON CONFLICT(journey_id) DO UPDATE SET body = excluded.body, actor = excluded.actor, updated_at = excluded.updated_at')
        ->execute([$journeyId, catalogJson($body), $actor, time()]);
    jrnEvent($db, $journeyId, 'settings', $body, $actor);
}

/* ---------- Releases ---------- */

/** The release in force for a journey, or null when it was never released or was withdrawn. */
function jrnCurrentRelease(PDO $db, string $journeyId): ?array
{
    jrnMigrate($db);
    $query = $db->prepare('SELECT id, action, snapshot, actor, decided_at FROM journey_releases WHERE journey_id = ? ORDER BY id DESC LIMIT 1');
    $query->execute([$journeyId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false || $row['action'] !== 'release') return null;
    return ['id' => (int) $row['id'], 'actor' => $row['actor'], 'decidedAt' => (int) $row['decided_at']] + qtjReadJson($row['snapshot']);
}

/**
 * Record the owner's release of exactly what is approved now. Refused while
 * the readiness report has anything open. It deploys nothing: the staging
 * bundle is built from this snapshot by a separate, owner-run step.
 */
function jrnRelease(PDO $db, string $journeyId, int $expectedDefinition, bool $ownerConfirmed, string $actor): array
{
    if (!$ownerConfirmed) throw new InvalidArgumentException('Releasing needs the owner\'s explicit confirmation.');
    if ($journeyId === JRN_TAFSIR_ID) throw new InvalidArgumentException('The Tafsir Journey is released from its own section.');
    jrnMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $snapshot = jrnReleaseLocked($db, $journeyId, $expectedDefinition, $actor);
        $db->exec('COMMIT');
        return ['journeyId' => $journeyId, 'released' => true, 'deployed' => false] + $snapshot;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/** Internal helper. Caller owns the write transaction and authorization. */
function jrnReleaseLocked(PDO $db, string $journeyId, int $expectedDefinition, string $actor): array
{
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    if ($entry['revision'] !== $expectedDefinition) throw new InvalidArgumentException('The definition changed after you opened it.');
    $readiness = jrnReadiness($db, $journeyId);
    if (!$readiness['readyForRelease']) throw new InvalidArgumentException('Not ready: the readiness report still has open items.');
    $sessions = [];
    foreach (jrnSessionHeads($db, $journeyId) as $id => $head) $sessions[$id] = ['revision' => $head['revision'], 'hash' => $head['hash']];
    $media = [];
    foreach (jrnMediaRows($db, $journeyId) as $id => $row) $media[$id] = $row['hash'];
    $snapshot = ['definitionRevision' => $entry['revision'],
        'definitionHash' => hash('sha256', catalogJson($entry['definition'])), 'sessions' => $sessions, 'media' => $media];
    $db->prepare("INSERT INTO journey_releases(journey_id, action, snapshot, actor, decided_at) VALUES (?, 'release', ?, ?, ?)")
        ->execute([$journeyId, catalogJson($snapshot), $actor, time()]);
    jrnEvent($db, $journeyId, 'release', ['definitionRevision' => $entry['revision'], 'sessions' => count($sessions)], $actor);
    return $snapshot;
}

function jrnWithdraw(PDO $db, string $journeyId, bool $ownerConfirmed, string $actor): array
{
    if (!$ownerConfirmed) throw new InvalidArgumentException('Withdrawing needs the owner\'s explicit confirmation.');
    if (jrnCurrentRelease($db, $journeyId) === null) throw new InvalidArgumentException('This journey has no release to withdraw.');
    $db->prepare("INSERT INTO journey_releases(journey_id, action, snapshot, actor, decided_at) VALUES (?, 'withdraw', '{}', ?, ?)")
        ->execute([$journeyId, $actor, time()]);
    jrnEvent($db, $journeyId, 'withdraw', [], $actor);
    return ['journeyId' => $journeyId, 'withdrawn' => true];
}

/**
 * The public files for released, enabled journeys: a catalog and, per
 * journey, its definition and the exact released session drafts. A session
 * whose released revision is no longer approved is left out and reported.
 */
function jrnStageBundle(PDO $db, ?int $now = null): array
{
    jrnMigrate($db);
    $files = [];
    $catalog = [];
    $held = [];
    foreach (jrnList($db) as $journey) {
        $id = $journey['id'];
        if ($journey['builtIn']) continue;
        $release = jrnCurrentRelease($db, $id);
        $settings = jrnSettings($db, $id);
        if ($release === null || !$settings['enabled'] || !jrnWithinWindow($settings, $now)) continue;
        $query = $db->prepare('SELECT body, body_hash FROM journey_definition_revisions WHERE journey_id = ? AND revision = ?');
        $query->execute([$id, $release['definitionRevision']]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !hash_equals($release['definitionHash'], hash('sha256', catalogJson(qtjReadJson($row['body']))))) {
            $held[] = ['journeyId' => $id, 'reason' => 'definition_mismatch'];
            continue;
        }
        $def = qtjReadJson($row['body']);
        $def['publication'] = 'published';
        // An approval of different text is private until the next release.
        // A request for changes stops the session across revisions. Only a
        // fresh approval of the released text can restore that same text.
        $body = $db->prepare("SELECT s.body, s.body_hash,
            (SELECT r.decision FROM journey_reviews r
             WHERE r.journey_id = s.journey_id AND r.target = 'session' AND r.target_id = s.session_id
               AND (r.body_hash = s.body_hash OR r.decision = 'changes_requested')
             ORDER BY r.id DESC LIMIT 1) AS release_decision
            FROM journey_session_revisions s WHERE s.journey_id = ? AND s.session_id = ? AND s.revision = ?");
        $staged = 0;
        foreach ($release['sessions'] as $sessionId => $snap) {
            $body->execute([$id, $sessionId, $snap['revision']]);
            $stored = $body->fetch(PDO::FETCH_ASSOC);
            if ($stored === false || !hash_equals($snap['hash'], $stored['body_hash']) || $stored['release_decision'] !== 'approved') {
                $held[] = ['journeyId' => $id, 'sessionId' => $sessionId, 'reason' => 'not_approved'];
                continue;
            }
            $draft = qtjReadJson($stored['body']);
            $files["$id/sessions/$sessionId.json"] = catalogJson(['version' => 1, 'journeyId' => $id, 'id' => $sessionId,
                'title' => $draft['title'] ?? null, 'documents' => $draft['documents'] ?? []]);
            $staged++;
        }
        $files["$id/definition.json"] = catalogJson($def);
        $catalog[] = ['id' => $id, 'title' => $def['title']] + (isset($def['description']) ? ['description' => $def['description']] : [])
            + ['category' => $def['category']] + (isset($def['icon']) ? ['icon' => $def['icon']] : [])
            + ['cover' => $settings['cover'], 'homeVisible' => $settings['homeVisible'], 'homePriority' => $settings['homePriority'],
                'offline' => $settings['offline'], 'sessions' => count(jrnSessions($def)), 'staged' => $staged,
                'release' => $release['id'], 'definition' => "$id/definition.json"];
    }
    usort($catalog, static fn (array $a, array $b): int => [$a['homePriority'], $a['id']] <=> [$b['homePriority'], $b['id']]);
    $files['catalog.json'] = catalogJson(['version' => 1, 'journeys' => $catalog]);
    return ['files' => $files, 'held' => $held];
}

/* ---------- Calendar editions ---------- */

/** The civil first day of a Hijri month, in the calendar the app uses. */
function jrnCivilMonthStart(int $year, int $month): ?DateTimeImmutable
{
    $day = hijriToCivil($year, $month, 1);
    return $day === null ? null : new DateTimeImmutable($day, new DateTimeZone('UTC'));
}

/**
 * One edition of a calendar journey: the civil day each session falls on in
 * $hijriYear, from the Umm al-Qura calendar and optional corrections in the
 * app's format ({"1447-09": {"shift": 1, "length": 30}}). It reads the
 * definition only and saves nothing. Real dates follow the moon sighting.
 */
function jrnCalendarEdition(array $def, int $hijriYear, array $corrections = []): array
{
    if ($hijriYear < 1400 || $hijriYear > 1600) throw new InvalidArgumentException('hijriYear must be between 1400 and 1600.');
    $months = [];
    $month = static function (int $m) use (&$months, $hijriYear, $corrections): array {
        if (isset($months[$m])) return $months[$m];
        $start = jrnCivilMonthStart($hijriYear, $m);
        $next = $m === 12 ? jrnCivilMonthStart($hijriYear + 1, 1) : jrnCivilMonthStart($hijriYear, $m + 1);
        if ($start === null || $next === null) throw new InvalidArgumentException('That year is outside the calendar.');
        $civilLength = intdiv($next->getTimestamp() - $start->getTimestamp(), 86400);
        $key = sprintf('%d-%02d', $hijriYear, $m);
        $fix = $corrections[$key] ?? [];
        $shift = $fix['shift'] ?? 0;
        $length = $fix['length'] ?? null;
        if (!is_int($shift) || $shift < -1 || $shift > 1 || ($length !== null && $length !== 29 && $length !== 30)) {
            throw new InvalidArgumentException("Correction $key: shift is -1, 0 or 1 and length is 29 or 30.");
        }
        return $months[$m] = ['key' => $key, 'start' => $start->modify(($shift >= 0 ? '+' : '') . $shift . ' days'),
            'length' => $length ?? $civilLength, 'lengthConfirmed' => $length !== null,
            'source' => $length !== null ? 'confirmed' : ($shift !== 0 ? 'adjusted' : 'expected')];
    };
    $eventMonth = ['ramadan-start' => 9, 'eid-al-fitr' => 9, 'dhul-hijjah-start' => 12];
    $rows = [];
    $phases = [];
    foreach ($def['phases'] as $phase) {
        foreach ($phase['sessions'] as $session) {
            $anchor = $session['anchor'] ?? null;
            if ($anchor === null) throw new InvalidArgumentException("Session {$session['id']} has no date: this journey is not calendar-based.");
            $dates = $month($eventMonth[$anchor['event']]);
            $eventDay = $anchor['event'] === 'eid-al-fitr' ? $dates['start']->modify("+{$dates['length']} days") : $dates['start'];
            $offset = $anchor['offsetDays'] ?? 0;
            $day = $eventDay->modify(($offset >= 0 ? '+' : '') . $offset . ' days');
            $unlock = $anchor['unlock'] ?? 'day-start';
            $applies = !isset($anchor['condition']) || $dates['length'] === 30;
            $rows[] = ['id' => $session['id'], 'phaseId' => $phase['id'], 'date' => $day->format('Y-m-d'),
                'opens' => match ($unlock) { 'eve' => 'maghrib of ' . $day->modify('-1 day')->format('Y-m-d'),
                    'maghrib' => 'maghrib of ' . $day->format('Y-m-d'), default => 'start of ' . $day->format('Y-m-d') },
                'applies' => $applies, 'mayNotApply' => isset($anchor['condition']) && !$dates['lengthConfirmed'],
                'dateExpected' => $anchor['event'] === 'eid-al-fitr' ? !$dates['lengthConfirmed'] : $dates['source'] === 'expected',
                'onEidDay' => $anchor['event'] === 'eid-al-fitr' && $offset === 0];
            $phases[$phase['id']] = ($phases[$phase['id']] ?? 0) + ($applies ? 1 : 0);
        }
    }
    $summary = [];
    foreach ($months as $m => $dates) {
        $summary[$dates['key']] = ['start' => $dates['start']->format('Y-m-d'), 'length' => $dates['length'],
            'lengthConfirmed' => $dates['lengthConfirmed'], 'source' => $dates['source']];
    }
    return ['journeyId' => $def['id'], 'hijriYear' => $hijriYear, 'months' => $summary, 'sessionsByPhase' => $phases,
        'sessions' => $rows, 'note' => 'Tabular dates. The app lets each learner confirm the start and the length of the month.'];
}

require_once __DIR__ . '/lessons-model.php';
