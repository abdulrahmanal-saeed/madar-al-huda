<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-editor.php';
require_once __DIR__ . '/academy-media.php';

/*
 * Visual lesson editor (docs/academy/EDITOR.md). One page per lesson with sections for its general information, the
 * Arabic and English article, evidence, research, the quiz, review cards, activities and media; a student preview;
 * revisions with restore. Every save is a new draft revision of the records it touches, made in one transaction and
 * refused when any record changed since the page was opened (its base revision). Fields the editor does not show are
 * kept as they are. States stay draft, published and archived: there is no review step. Errors and warnings are shown
 * inside the lesson; the original warnings are never removed. Publishing stays the owner's separate decision.
 */

const ACADEMY_EDITOR_SECTIONS = ['general' => 'معلومات عامة', 'article' => 'المقال', 'evidence' => 'الأدلة', 'research' => 'البحث والدراسات',
    'quiz' => 'الاختبار', 'cards' => 'البطاقات', 'activities' => 'الأنشطة', 'media' => 'الوسائط', 'preview' => 'معاينة الطالب', 'revisions' => 'النسخ'];
const ACADEMY_EDITOR_BLOCK_TYPES = ['heading' => 'عنوان', 'paragraph' => 'فقرة', 'quote' => 'اقتباس', 'list_item' => 'بند قائمة', 'table' => 'جدول', 'note' => 'تنبيه'];
const ACADEMY_EDITOR_LOCALIZED_GENERAL = ['description', 'objective', 'prerequisitesText'];

/** Everything the editor shows for a lesson, each record with the revision the form is based on. */
function academyEditorBundle(PDO $db, string $lessonId): ?array
{
    $item = academyItem($db, 'lesson', $lessonId);
    if ($item === null) return null;
    $record = static function (string $kind, string $id) use ($db): ?array {
        $row = academyItem($db, $kind, $id);
        $body = $row === null ? null : academyLatestBody($db, $kind, $id);
        return $body === null ? null : ['kind' => $kind, 'id' => $id, 'revision' => (int) $row['revision'], 'status' => $row['status'], 'body' => $body];
    };
    $children = static function (string $kind) use ($db, $lessonId, $record): array {
        $q = $db->prepare("SELECT id FROM academy_items WHERE kind = ? AND id LIKE ? ORDER BY id");
        $q->execute([$kind, $lessonId . '-%']);
        return array_values(array_filter(array_map(static fn (string $id): ?array => $record($kind, $id), $q->fetchAll(PDO::FETCH_COLUMN))));
    };
    $quiz = $record('quiz', $lessonId . '-QUIZ');
    $questions = [];
    foreach ((array) ($quiz['body']['questionIds'] ?? []) as $qid) if (is_string($qid) && ($r = $record('question', $qid)) !== null) $questions[$qid] = $r;
    $media = $db->prepare('SELECT id, language, type, status, bytes, duration_seconds FROM academy_media WHERE lesson_id = ? ORDER BY id');
    $media->execute([$lessonId]);
    return ['lesson' => $record('lesson', $lessonId), 'quiz' => $quiz, 'questions' => $questions, 'cards' => $children('flashcard'),
        'activities' => $children('activity'), 'media' => $media->fetchAll(PDO::FETCH_ASSOC)];
}

/** {ar, en} from the posted pair; carriage returns removed, outer whitespace trimmed. */
function academyEditorPair(mixed $value): array
{
    $clean = static fn (mixed $v): string => is_string($v) ? trim(str_replace("\r", '', $v)) : '';
    return ['ar' => $clean(is_array($value) ? ($value['ar'] ?? '') : ''), 'en' => $clean(is_array($value) ? ($value['en'] ?? '') : '')];
}

/** Sets a localized field, or removes it when both sides are empty and it is optional. */
function academyEditorSetPair(array &$body, string $field, mixed $posted, bool $required = false): void
{
    $pair = academyEditorPair($posted);
    if (!$required && $pair['ar'] === '' && $pair['en'] === '') { unset($body[$field]); return; }
    $body[$field] = $pair;
}

/** Lines of a textarea as a list, empty lines dropped. */
function academyEditorLines(mixed $value): array
{
    return is_string($value) ? array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $value))), static fn (string $l): bool => $l !== '')) : [];
}

/** Posted rows in the order the editor gave them (position field), without the ones marked for removal. */
function academyEditorRows(mixed $rows): array
{
    if (!is_array($rows)) return [];
    $rows = array_values(array_filter($rows, static fn ($r): bool => is_array($r) && ($r['remove'] ?? '') !== '1'));
    usort($rows, static fn (array $a, array $b): int => ((float) ($a['position'] ?? 0)) <=> ((float) ($b['position'] ?? 0)));
    return $rows;
}

/** The next free numbered id for a lesson (A01, R01, Q01, E01), never reusing one that exists. */
function academyEditorNextId(PDO $db, string $kind, string $lessonId, string $letter, array $taken = []): string
{
    $q = $db->prepare('SELECT id FROM academy_items WHERE kind = ? AND id LIKE ?');
    $q->execute([$kind, $lessonId . '-' . $letter . '%']);
    $max = 0;
    foreach ([...$q->fetchAll(PDO::FETCH_COLUMN), ...$taken] as $id) if (preg_match('/-' . $letter . '(\d{2})$/', (string) $id, $m) === 1) $max = max($max, (int) $m[1]);
    if ($max >= 99) throw new InvalidArgumentException('No free id left');
    return sprintf('%s-%s%02d', $lessonId, $letter, $max + 1);
}

/**
 * Turns one posted section into the records to save: [kind, id, base revision (0 for new), body].
 * Only the fields the section edits are replaced; everything else in each body is kept.
 */
function academyEditorChanges(PDO $db, array $bundle, string $section, array $post): array
{
    $lessonId = $bundle['lesson']['id'];
    $lesson = $bundle['lesson']['body'];
    $out = [];
    $base = static fn (?array $r): int => (int) ($r['revision'] ?? 0);
    switch ($section) {
        case 'general':
            academyEditorSetPair($lesson, 'title', $post['title'] ?? null, true);
            foreach (ACADEMY_EDITOR_LOCALIZED_GENERAL as $f) academyEditorSetPair($lesson, $f, $post[$f] ?? null);
            $duration = trim((string) ($post['duration'] ?? ''));
            if ($duration === '') unset($lesson['duration']); else $lesson['duration'] = mb_substr($duration, 0, 80);
            $out[] = ['lesson', $lessonId, $base($bundle['lesson']), $lesson];
            break;
        case 'article':
            $original = array_values((array) ($lesson['blocks'] ?? []));
            $blocks = [];
            foreach (academyEditorRows($post['blocks'] ?? null) as $row) {
                $from = isset($row['from']) && ctype_digit((string) $row['from']) ? ($original[(int) $row['from']] ?? []) : [];
                $type = array_key_exists((string) ($row['type'] ?? ''), ACADEMY_EDITOR_BLOCK_TYPES) ? (string) $row['type'] : (string) ($from['type'] ?? 'paragraph');
                $text = academyEditorPair($row['text'] ?? null);
                if ($text['ar'] === '' && $text['en'] === '') {
                    // A block the editor cannot show as text (no text field, other content) is kept as it was.
                    if ($from !== [] && !isset($from['text'])) $blocks[] = $from;
                    continue;
                }
                $block = ['type' => $type] + $from;
                $block['type'] = $type;
                $block['text'] = array_filter($text, static fn (string $t): bool => $t !== '');
                $language = (string) ($row['language'] ?? '');
                if (in_array($language, ['ar', 'en'], true)) $block['language'] = $language; else unset($block['language']);
                if ($type === 'heading') $block['level'] = max(1, min(4, (int) ($row['level'] ?? ($from['level'] ?? 2)))); else unset($block['level']);
                $blocks[] = $block;
            }
            $lesson['blocks'] = $blocks;
            $out[] = ['lesson', $lessonId, $base($bundle['lesson']), $lesson];
            break;
        case 'evidence':
            $evidence = is_array($lesson['evidence'] ?? null) ? $lesson['evidence'] : [];
            $byId = [];
            foreach ((array) ($evidence['entries'] ?? []) as $e) if (is_array($e) && is_string($e['id'] ?? null)) $byId[$e['id']] = $e;
            $entries = [];
            $taken = array_keys($byId);
            foreach (academyEditorRows($post['entries'] ?? null) as $row) {
                $id = (string) ($row['id'] ?? '');
                if (!isset($byId[$id])) {
                    // A new entry gets the next free evidence id of this lesson.
                    $max = 0;
                    foreach ($taken as $t) if (preg_match('/-E(\d{2})$/', $t, $m) === 1) $max = max($max, (int) $m[1]);
                    $id = sprintf('%s-E%02d', $lessonId, $max + 1);
                    $taken[] = $id;
                }
                $parts = [];
                foreach (academyEditorRows($row['parts'] ?? null) as $p) {
                    $label = trim((string) ($p['label'] ?? ''));
                    $lines = academyEditorLines($p['text'] ?? '');
                    if ($label === '' && $lines === []) continue;
                    $parts[] = ['label' => $label, 'text' => $lines];
                }
                if ($parts === []) continue;
                $entries[] = ['id' => $id, 'parts' => $parts] + ($byId[$id] ?? []);
                $entries[count($entries) - 1]['parts'] = $parts;
            }
            $evidence['entries'] = $entries;
            $evidence += ['register' => [], 'studies' => [], 'crossReferences' => [], 'notes' => []];
            $lesson['evidence'] = $evidence;
            $out[] = ['lesson', $lessonId, $base($bundle['lesson']), $lesson];
            break;
        case 'research':
            $evidence = is_array($lesson['evidence'] ?? null) ? $lesson['evidence'] : ['entries' => [], 'register' => [], 'crossReferences' => []];
            $old = [];
            foreach ((array) ($evidence['studies'] ?? []) as $s) if (is_array($s) && is_string($s['id'] ?? null)) $old[$s['id']] = $s;
            $studies = [];
            $n = 0;
            foreach (academyEditorRows($post['studies'] ?? null) as $row) {
                $heading = trim((string) ($row['heading'] ?? ''));
                $lines = academyEditorLines($row['text'] ?? '');
                if ($heading === '' && $lines === []) continue;
                $id = (string) ($row['id'] ?? '');
                if (!isset($old[$id])) { do { $id = sprintf('%s-S%02d', $lessonId, ++$n); } while (isset($old[$id])); }
                $studies[] = array_merge($old[$id] ?? [], ['id' => $id, 'heading' => $heading, 'text' => $lines]);
            }
            $evidence['studies'] = $studies;
            $evidence['notes'] = academyEditorLines($post['notes'] ?? '');
            $lesson['evidence'] = $evidence;
            $out[] = ['lesson', $lessonId, $base($bundle['lesson']), $lesson];
            break;
        case 'quiz':
            $quiz = $bundle['quiz']['body'] ?? ['id' => $lessonId . '-QUIZ', 'lessonId' => $lessonId, 'questionIds' => []];
            $ids = [];
            $newIds = [];
            foreach (academyEditorRows($post['questions'] ?? null) as $row) {
                $qid = (string) ($row['id'] ?? '');
                $existing = $bundle['questions'][$qid] ?? null;
                if ($existing === null) {
                    $qid = academyEditorNextId($db, 'question', $lessonId, 'Q', $newIds);
                    $newIds[] = $qid;
                }
                $q = $existing['body'] ?? ['id' => $qid, 'lessonId' => $lessonId, 'type' => 'multiple_choice', 'eligibleFor' => ['lesson_quiz']];
                academyEditorSetPair($q, 'prompt', $row['prompt'] ?? null, true);
                if (in_array($q['type'] ?? '', ['multiple_choice', 'true_false', 'scenario'], true)) {
                    $oldOptions = [];
                    foreach ((array) ($q['options'] ?? []) as $o) if (is_array($o)) $oldOptions[(string) ($o['id'] ?? '')] = $o;
                    $options = [];
                    $n = 0;
                    foreach (academyEditorRows($row['options'] ?? null) as $o) {
                        $text = academyEditorPair($o['text'] ?? null);
                        if ($text['ar'] === '' && $text['en'] === '') continue;
                        $oid = (string) ($o['id'] ?? '');
                        if (!isset($oldOptions[$oid])) { do { $oid = sprintf('O%02d', ++$n); } while (isset($oldOptions[$oid])); $oldOptions[$oid] = []; }
                        $options[] = array_merge($oldOptions[$oid], ['id' => $oid, 'text' => $text]);
                    }
                    $q['options'] = $options;
                    $answer = (string) ($row['answer'] ?? '');
                    if ($answer !== '') $q['answer'] = $answer;
                }
                $feedback = ['correct' => academyEditorPair($row['feedback']['correct'] ?? null), 'incorrect' => academyEditorPair($row['feedback']['incorrect'] ?? null)];
                foreach ($feedback as $k => $pair) if ($pair['ar'] === '' && $pair['en'] === '') unset($feedback[$k]);
                if ($feedback === []) unset($q['feedback']); else $q['feedback'] = $feedback + (array) ($q['feedback'] ?? []);
                $ids[] = $qid;
                $out[] = ['question', $qid, $base($existing), $q];
            }
            $quiz['questionIds'] = $ids;
            $pass = trim((string) ($post['passMark'] ?? ''));
            if ($pass !== '' && ctype_digit($pass)) $quiz['passMark'] = (int) $pass;
            if ($ids === [] && $bundle['quiz'] === null) break;
            array_unshift($out, ['quiz', $lessonId . '-QUIZ', $base($bundle['quiz']), $quiz]);
            break;
        case 'cards':
            $existing = [];
            foreach ($bundle['cards'] as $c) $existing[$c['id']] = $c;
            $newIds = [];
            foreach (academyEditorRows($post['cards'] ?? null) as $row) {
                $front = academyEditorPair($row['front'] ?? null);
                $back = academyEditorPair($row['back'] ?? null);
                $id = (string) ($row['id'] ?? '');
                if (!isset($existing[$id])) {
                    if ($front['ar'] === '' && $front['en'] === '') continue;
                    $id = academyEditorNextId($db, 'flashcard', $lessonId, 'R', $newIds);
                    $newIds[] = $id;
                }
                $body = ($existing[$id]['body'] ?? ['id' => $id, 'lessonId' => $lessonId]);
                $body['front'] = $front;
                $body['back'] = $back;
                $out[] = ['flashcard', $id, $base($existing[$id] ?? null), $body];
            }
            break;
        case 'activities':
            $existing = [];
            foreach ($bundle['activities'] as $a) $existing[$a['id']] = $a;
            $newIds = [];
            foreach ((array) ($post['activities'] ?? []) as $row) {
                if (!is_array($row)) continue;
                $id = (string) ($row['id'] ?? '');
                $isNew = !isset($existing[$id]);
                if ($isNew) {
                    $instructions = academyEditorPair($row['instructions'] ?? null);
                    if ($instructions['ar'] === '' && $instructions['en'] === '') continue;
                    $id = academyEditorNextId($db, 'activity', $lessonId, 'A', $newIds);
                    $newIds[] = $id;
                }
                $a = $existing[$id]['body'] ?? ['id' => $id, 'lessonId' => $lessonId, 'schemaVersion' => 2, 'type' => 'open_question',
                    'gradingMode' => 'ungraded', 'completionMode' => 'mark_complete'];
                foreach (['type' => ACADEMY_ACTIVITY_TYPES, 'gradingMode' => ACADEMY_ACTIVITY_GRADING, 'completionMode' => ACADEMY_ACTIVITY_COMPLETION] as $f => $allowed) {
                    if (in_array($row[$f] ?? null, $allowed, true)) $a[$f] = $row[$f];
                }
                foreach (['title', 'instructions', 'objective'] as $f) academyEditorSetPair($a, $f, $row[$f] ?? null);
                if (isset($row['blocks']) && is_array($row['blocks'])) {
                    $blocks = (array) ($a['blocks'] ?? []);
                    foreach ($row['blocks'] as $i => $text) {
                        if (!isset($blocks[$i]) || ($blocks[$i]['type'] ?? '') === 'table') continue;
                        $blocks[$i]['text'] = academyEditorPair($text);
                    }
                    $a['blocks'] = array_values(array_filter($blocks, static fn (array $b): bool => ($b['type'] ?? '') === 'table' || trim(implode('', (array) ($b['text'] ?? []))) !== ''));
                    if ($a['blocks'] === []) unset($a['blocks']);
                }
                $prompts = [];
                $byPrompt = [];
                $n = 0;
                $oldPrompts = [];
                foreach ((array) ($a['prompts'] ?? []) as $p) if (is_array($p)) $oldPrompts[(string) ($p['id'] ?? '')] = $p;
                foreach (academyEditorRows($row['prompts'] ?? null) as $p) {
                    $text = academyEditorPair($p['text'] ?? null);
                    if ($text['ar'] === '' && $text['en'] === '') continue;
                    $pid = (string) ($p['id'] ?? '');
                    if (!isset($oldPrompts[$pid])) { do { $pid = sprintf('P%02d', ++$n); } while (isset($oldPrompts[$pid])); $oldPrompts[$pid] = []; }
                    $prompts[] = array_merge($oldPrompts[$pid], ['id' => $pid, 'text' => $text]);
                    $model = academyEditorPair($p['model'] ?? null);
                    if ($model['ar'] !== '' || $model['en'] !== '') $byPrompt[$pid] = [$model];
                }
                if ($prompts === []) unset($a['prompts']); else $a['prompts'] = $prompts;
                $modelAnswer = is_array($a['modelAnswer'] ?? null) ? $a['modelAnswer'] : [];
                if ($byPrompt === []) unset($modelAnswer['byPrompt']); else $modelAnswer['byPrompt'] = $byPrompt;
                if ($modelAnswer === []) unset($a['modelAnswer']); else $a['modelAnswer'] = $modelAnswer;
                foreach (['items', 'categories'] as $list) {
                    if (!isset($row[$list]) || !is_array($row[$list])) continue;
                    $a[$list] = array_values(array_map(static function (array $o) use ($row, $list): array {
                        if (isset($row[$list][$o['id'] ?? ''])) $o['text'] = academyEditorPair($row[$list][$o['id']]);
                        return $o;
                    }, array_filter((array) ($a[$list] ?? []), 'is_array')));
                }
                if (isset($row['key']) && is_array($row['key'])) {
                    $key = [];
                    foreach ($row['key'] as $itemId => $target) if (is_string($target) && $target !== '') $key[(string) $itemId] = [$target];
                    if ($key === []) unset($a['key']); else $a['key'] = $key;
                }
                $out[] = ['activity', $id, $base($existing[$id] ?? null), $a];
            }
            break;
        default:
            throw new InvalidArgumentException('Unknown section');
    }
    return $out;
}

/** Field errors for the records, by record id; nothing is saved while any remains. */
function academyEditorErrors(array $changes): array
{
    $errors = [];
    foreach ($changes as [$kind, $id, , $body]) {
        $list = academyValidate($kind, $body);
        if ($kind === 'question' && isset($body['answer']) === false && in_array($body['type'] ?? '', ['multiple_choice', 'true_false', 'scenario'], true)) $list[] = 'choose the correct answer';
        if ($list !== []) $errors[$id] = array_values(array_unique($list));
    }
    return $errors;
}

/**
 * Saves one section as new draft revisions, all or nothing. Refuses when a record changed since its base revision.
 * @return array{saved: bool, changed: list<string>, errors: array<string, list<string>>, conflict?: string, changes: list<array>}
 */
function academyEditorSave(PDO $db, array $user, string $lessonId, string $section, array $post): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    $bundle = academyEditorBundle($db, $lessonId) ?? throw new InvalidArgumentException('Lesson not found');
    $bases = is_array($post['base'] ?? null) ? $post['base'] : [];
    $changes = academyEditorChanges($db, $bundle, $section, $post);
    // The revision each record had when the page was opened, not the one now: a later change by anyone is a conflict.
    foreach ($changes as &$c) {
        $key = $c[0] . ':' . $c[1];
        if ($c[2] > 0 && isset($bases[$key]) && ctype_digit((string) $bases[$key])) $c[2] = (int) $bases[$key];
    }
    unset($c);
    $errors = academyEditorErrors($changes);
    if ($errors !== []) return ['saved' => false, 'changed' => [], 'errors' => $errors, 'changes' => $changes];
    $actor = academyActor($user);
    try {
        $changed = academyTx($db, static function () use ($db, $changes, $actor): array {
            $done = [];
            foreach ($changes as [$kind, $id, $baseRevision, $body]) {
                $saved = academySave($db, $kind, $body, $baseRevision, $actor);
                if ($saved['changed']) {
                    academyEvent($db, $kind, $id, $saved['revision'], 'edited', $actor, 'visual editor');
                    $done[] = $id;
                }
            }
            return $done;
        });
    } catch (RuntimeException $conflict) {
        return ['saved' => false, 'changed' => [], 'errors' => [], 'conflict' => $conflict->getMessage(), 'changes' => $changes];
    }
    return ['saved' => true, 'changed' => $changed, 'errors' => [], 'changes' => $changes];
}

/** Revisions of the lesson record, newest first (body not included). */
function academyEditorRevisions(PDO $db, string $kind, string $id, int $limit = 50): array
{
    $q = $db->prepare('SELECT revision, actor, created_at, content_hash FROM academy_revisions WHERE kind = ? AND id = ? ORDER BY revision DESC LIMIT ' . max(1, min(200, $limit)));
    $q->execute([$kind, $id]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Restores an earlier revision as a new draft revision (history is kept; nothing is deleted). */
function academyEditorRestore(PDO $db, array $user, string $kind, string $id, int $revision, int $baseRevision): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($kind, ACADEMY_EDITABLE_KINDS, true)) throw new InvalidArgumentException('This kind cannot be edited here');
    $body = academyRevisionBody($db, $kind, $id, $revision) ?? throw new InvalidArgumentException('Revision not found');
    return academyTx($db, static function () use ($db, $user, $kind, $id, $body, $baseRevision, $revision): array {
        $saved = academySave($db, $kind, $body, $baseRevision, academyActor($user));
        if ($saved['changed']) academyEvent($db, $kind, $id, $saved['revision'], 'restored', academyActor($user), 'revision ' . $revision . ' restored as a new draft');
        return $saved;
    });
}

/** The lesson as a learner would read it in one language: text blocks only, no keys. */
function academyEditorPreview(array $bundle, string $lang): array
{
    $pick = static fn (mixed $t): string => is_array($t) ? trim((string) (($t[$lang] ?? '') !== '' ? $t[$lang] : ($t[$lang === 'ar' ? 'en' : 'ar'] ?? ''))) : (is_string($t) ? $t : '');
    $lesson = $bundle['lesson']['body'];
    $blocks = [];
    foreach ((array) ($lesson['blocks'] ?? []) as $b) {
        if (!is_array($b)) continue;
        if (isset($b['language']) && $b['language'] !== $lang) continue;
        $text = $pick($b['text'] ?? null);
        if ($text !== '') $blocks[] = ['type' => (string) ($b['type'] ?? 'paragraph'), 'text' => $text];
    }
    return ['title' => $pick($lesson['title'] ?? null), 'description' => $pick($lesson['description'] ?? null), 'objective' => $pick($lesson['objective'] ?? null), 'blocks' => $blocks,
        'questions' => array_values(array_map(static fn (array $q): array => ['prompt' => $pick($q['body']['prompt'] ?? null),
            'options' => array_map(static fn ($o): string => $pick(is_array($o) ? ($o['text'] ?? null) : null), (array) ($q['body']['options'] ?? []))], $bundle['questions'])),
        'cards' => array_map(static fn (array $c): array => ['front' => $pick($c['body']['front'] ?? null), 'back' => $pick($c['body']['back'] ?? null)], $bundle['cards']),
        'activities' => array_map(static fn (array $a): array => ['title' => $pick($a['body']['title'] ?? null), 'instructions' => $pick($a['body']['instructions'] ?? null),
            'prompts' => array_map(static fn ($p): string => $pick(is_array($p) ? ($p['text'] ?? null) : null), (array) ($a['body']['prompts'] ?? []))], $bundle['activities'])];
}
