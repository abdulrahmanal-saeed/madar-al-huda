<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-curriculum.php';
require_once __DIR__ . '/academy-certificates.php';
require_once __DIR__ . '/academy-exam-runtime.php';
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-catalog-rules.php';
require_once __DIR__ . '/m1-publish-m4.php';

/*
 * M4-10 (REQ-044/046/048/049): levels, subjects, units, lessons, questions and exams the owner creates from the dashboard.
 *
 *  - The three levels, ten subjects and 34 exams every installed app knows are not touched: they stay constants with their
 *    ids. The owner may only rename, describe, reorder or hide them for the new reader, and choose their transition rules
 *    (the CORE record).
 *  - New entities live in their own tables under their own id grammar (X-LS-7K3M9Q2X). No old pattern, in PHP or in the app,
 *    accepts such an id, so nothing here can reach the v2 or v3 feeds.
 *  - Every save is an immutable revision of a private record. "ready" only means it goes into the next version.
 *  - A published version is a snapshot: an outline for readers and the exact content behind it, addressed by hash. Later
 *    edits never change it, and an exam attempt is graded against the version it began with.
 *  - Publishing, withdrawing and going back all run through m1-publish-m4.php: preview, then one confirmation.
 *  - Exam keys never leave the server before grading. Lesson quizzes are self-checks and carry their keys, as the existing
 *    lessons do; a question marked for exams is refused in a quiz and the other way round.
 */

const ACADEMY_CATALOG_SCHEMA = 1;
/** The oldest reader protocol that understands this outline. A reader sends its own; an older one is told so. */
const ACADEMY_CATALOG_READER = 1;
const ACADEMY_CATALOG_CORE = 'X-CORE';
const ACADEMY_CATALOG_CODES = ['level' => 'LV', 'subject' => 'SB', 'unit' => 'UN', 'lesson' => 'LS', 'question' => 'QN', 'exam' => 'EX', 'media' => 'MD'];
const ACADEMY_CATALOG_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
const ACADEMY_CATALOG_STATES = ['draft', 'ready', 'archived'];
/** What may hold what. A subject may also hang under a core level, next to its existing subjects. */
const ACADEMY_CATALOG_PARENTS = ['level' => [], 'subject' => ['level'], 'unit' => ['subject'], 'lesson' => ['unit'], 'question' => [], 'exam' => ['unit', 'subject', 'level']];
const ACADEMY_CATALOG_BLOCKS = ['heading', 'paragraph', 'quote', 'list_item', 'note'];
const ACADEMY_CATALOG_QUESTIONS = ['multiple_choice', 'true_false', 'scenario', 'multiple_select', 'ordering', 'matching'];
const ACADEMY_CATALOG_LIMITS = ['level' => 20, 'subject' => 60, 'unit' => 200, 'lesson' => 2000, 'question' => 8000, 'exam' => 600];
const ACADEMY_CATALOG_UNIT_ITEMS = 60;
const ACADEMY_CATALOG_EXAM_QUESTIONS = 100;
const ACADEMY_CATALOG_TEXT_MAX = 60000;
const ACADEMY_CATALOG_KINDS = ['level' => 'مستوى', 'subject' => 'مادة', 'unit' => 'وحدة', 'lesson' => 'درس', 'question' => 'سؤال', 'exam' => 'امتحان', 'core' => 'المسار الأساسي'];

// ---------- Ids ----------

function academyCatalogIdValid(string $id, ?string $kind = null): bool
{
    if (preg_match('/^X-(LV|SB|UN|LS|QN|EX|MD)-[0-9A-HJKMNP-TV-Z]{8}$/D', $id, $m) !== 1) return false;
    return $kind === null || ($m[1] === (ACADEMY_CATALOG_CODES[$kind] ?? ''));
}

function academyCatalogKind(string $id): ?string
{
    if ($id === ACADEMY_CATALOG_CORE) return 'core';
    return academyCatalogIdValid($id) ? array_search(substr($id, 2, 2), ACADEMY_CATALOG_CODES, true) : null;
}

function academyCatalogNewId(PDO $db, string $kind): string
{
    $known = $db->prepare('SELECT 1 FROM ' . ($kind === 'media' ? 'academy_catalog_media' : 'academy_catalog_items') . ' WHERE id = ?');
    do {
        $id = 'X-' . ACADEMY_CATALOG_CODES[$kind] . '-';
        for ($i = 0; $i < 8; $i++) $id .= ACADEMY_CATALOG_ALPHABET[random_int(0, 31)];
        $known->execute([$id]);
    } while ($known->fetchColumn());
    return $id;
}

/** A short random option id. Never numbered, so the order of an ordering question cannot be read from its ids. */
function academyCatalogOptionId(array $taken): string
{
    do {
        $id = 'O';
        for ($i = 0; $i < 4; $i++) $id .= ACADEMY_CATALOG_ALPHABET[random_int(0, 31)];
    } while (in_array($id, $taken, true));
    return $id;
}

// ---------- Records ----------

function academyCatalogReady(PDO $db): bool
{
    return (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'academy_catalog_versions'")->fetchColumn();
}

function academyCatalogRow(array $row): array
{
    return ['position' => (int) $row['position'], 'revision' => (int) $row['revision'], 'body' => json_decode((string) $row['body'], true, 64, JSON_THROW_ON_ERROR)] + $row;
}

function academyCatalogItem(PDO $db, string $id): ?array
{
    $q = $db->prepare('SELECT * FROM academy_catalog_items WHERE id = ?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : academyCatalogRow($row);
}

/** Every record, by id, in display order. */
function academyCatalogItems(PDO $db): array
{
    $out = [];
    foreach ($db->query('SELECT * FROM academy_catalog_items ORDER BY position, created_at, id')->fetchAll(PDO::FETCH_ASSOC) as $row) $out[$row['id']] = academyCatalogRow($row);
    return $out;
}

function academyCatalogEvent(PDO $db, string $subject, string $event, string $actor, string $detail = ''): void
{
    $db->prepare('INSERT INTO academy_m4_events(domain, subject, event, actor, detail, at) VALUES (?,?,?,?,?,?)')
        ->execute(['academy.catalog', $subject, $event, $actor, mb_substr($detail, 0, 1000), time()]);
}

/** One line or a text, without control characters. The words themselves are never altered. */
function academyCatalogText(mixed $value, string $label, int $max, bool $lines = false): string
{
    if ($value === null) return '';
    if (!is_string($value)) throw new InvalidArgumentException("{$label}: قيمة غير صالحة.");
    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if (!mb_check_encoding($value, 'UTF-8') || preg_match($lines ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $value) === 1) throw new InvalidArgumentException("{$label}: يحتوي على رموز غير مسموحة.");
    if (mb_strlen($value) > $max) throw new InvalidArgumentException("{$label}: أطول من المسموح ({$max} حرف).");
    return $value;
}

/** @return array{ar: string, en: string} */
function academyCatalogPair(mixed $value, string $label, int $max, bool $arabic, bool $english, bool $lines = false): array
{
    $value = is_array($value) ? $value : [];
    $pair = ['ar' => academyCatalogText($value['ar'] ?? '', "{$label} (عربي)", $max, $lines), 'en' => academyCatalogText($value['en'] ?? '', "{$label} (إنجليزي)", $max, $lines)];
    if ($arabic && $pair['ar'] === '') throw new InvalidArgumentException("{$label}: النص العربي مطلوب.");
    if ($english && $pair['en'] === '') throw new InvalidArgumentException("{$label}: النص الإنجليزي مطلوب.");
    return $pair;
}

function academyCatalogInt(mixed $value, string $label, int $min, int $max, int $default): int
{
    if ($value === null || $value === '') return $default;
    $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($n === false) throw new InvalidArgumentException("{$label}: رقم من {$min} إلى {$max}.");
    return $n;
}

/** Ids of things that must be finished first; core levels and core subjects are named by their own codes. */
function academyCatalogRequires(mixed $value): array
{
    $out = [];
    foreach (is_array($value) ? $value : [] as $ref) {
        if (!is_string($ref) || $ref === '') continue;
        $kind = academyCatalogKind($ref);
        if (!in_array($kind, ['level', 'subject', 'unit', 'lesson', 'exam'], true) && !academyCatalogCoreRef($ref)) throw new InvalidArgumentException("الشرط {$ref} غير معروف.");
        $out[$ref] = true;
    }
    if (count($out) > 20) throw new InvalidArgumentException('الشروط أكثر من 20.');
    ksort($out);
    return array_keys($out);
}

/** The article: "# " heading, "> " quote, "- " list line, "! " note, and a paragraph between empty lines. */
function academyCatalogBlocks(array $texts): array
{
    $blocks = [];
    foreach (['ar', 'en'] as $language) {
        $text = academyCatalogText($texts[$language] ?? '', 'نص الدرس', ACADEMY_CATALOG_TEXT_MAX, true);
        $paragraph = [];
        $flush = static function () use (&$paragraph, &$blocks, $language): void {
            if ($paragraph !== []) $blocks[] = ['type' => 'paragraph', 'language' => $language, 'text' => [$language => implode("\n", $paragraph)]];
            $paragraph = [];
        };
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') { $flush(); continue; }
            if (preg_match('/^(#{1,3}|>|-|!) +(\S.*)$/u', $line, $m) !== 1) { $paragraph[] = $line; continue; }
            $flush();
            $type = match ($m[1][0]) { '#' => 'heading', '>' => 'quote', '-' => 'list_item', '!' => 'note' };
            $blocks[] = ['type' => $type, 'language' => $language, 'text' => [$language => $m[2]]] + ($type === 'heading' ? ['level' => strlen($m[1]) + 1] : []);
        }
        $flush();
    }
    return $blocks;
}

/** The text a person edits, back from the blocks. */
function academyCatalogBlocksText(array $blocks, string $language): string
{
    $out = '';
    $last = '';
    foreach ($blocks as $block) {
        if (($block['language'] ?? '') !== $language) continue;
        $mark = match ($block['type']) { 'heading' => str_repeat('#', max(1, (int) ($block['level'] ?? 2) - 1)) . ' ', 'quote' => '> ', 'list_item' => '- ', 'note' => '! ', default => '' };
        $out .= ($out === '' ? '' : ($last === 'list_item' && $block['type'] === 'list_item' ? "\n" : "\n\n")) . $mark . $block['text'][$language];
        $last = $block['type'];
    }
    return $out;
}

/** A question from the form rows, in the shape the existing exam runtime grades. */
function academyCatalogQuestion(array $in, array $old): array
{
    $type = (string) ($in['type'] ?? '');
    if (!in_array($type, ACADEMY_CATALOG_QUESTIONS, true)) throw new InvalidArgumentException('نوع السؤال غير معروف.');
    $use = ($in['use'] ?? '') === 'quiz' ? 'quiz' : 'exam';
    $known = array_merge(array_column($old['options'] ?? [], 'id'), array_column($old['matches'] ?? [], 'id'));
    $options = $matches = $right = $pairs = [];
    foreach (array_values(is_array($in['options'] ?? null) ? $in['options'] : []) as $i => $row) {
        if (!is_array($row)) continue;
        $text = academyCatalogPair($row['text'] ?? null, 'الاختيار ' . ($i + 1), 600, false, false);
        $other = academyCatalogPair($row['match'] ?? null, 'المقابل ' . ($i + 1), 600, false, false);
        if ($text === ['ar' => '', 'en' => ''] && $other === ['ar' => '', 'en' => '']) continue;
        if ($text['ar'] === '') throw new InvalidArgumentException('الاختيار ' . ($i + 1) . ': النص العربي مطلوب.');
        $id = (string) ($row['id'] ?? '');
        if (!in_array($id, array_column($old['options'] ?? [], 'id'), true) || in_array($id, array_column($options, 'id'), true)) $known[] = $id = academyCatalogOptionId($known);
        $options[] = ['id' => $id, 'text' => $text];
        if (($row['correct'] ?? '') === '1') $right[] = $id;
        if ($type === 'matching') {
            if ($other['ar'] === '') throw new InvalidArgumentException('المقابل ' . ($i + 1) . ': النص العربي مطلوب.');
            $mid = (string) ($row['matchId'] ?? '');
            if (!in_array($mid, array_column($old['matches'] ?? [], 'id'), true) || in_array($mid, array_column($matches, 'id'), true)) $known[] = $mid = academyCatalogOptionId($known);
            $matches[] = ['id' => $mid, 'text' => $other];
            $pairs[] = "{$id}:{$mid}";
        }
    }
    if (count($options) < 2 || count($options) > 10) throw new InvalidArgumentException('السؤال يحتاج من اختيارين إلى عشرة.');
    if ($type === 'true_false' && count($options) !== 2) throw new InvalidArgumentException('سؤال صح أو خطأ له اختياران فقط.');
    $single = in_array($type, ['multiple_choice', 'true_false', 'scenario'], true);
    if ($single && count($right) !== 1) throw new InvalidArgumentException('حدد إجابة صحيحة واحدة.');
    if ($type === 'multiple_select' && $right === []) throw new InvalidArgumentException('حدد إجابة صحيحة واحدة على الأقل.');
    // Same words twice cannot be told apart by the learner.
    foreach ([$options, $matches] as $list) if (count(array_unique(array_map(static fn (array $o): string => $o['text']['ar'], $list))) !== count($list)) throw new InvalidArgumentException('اختياران بالنص نفسه.');
    $question = ['type' => $type, 'use' => $use, 'prompt' => academyCatalogPair($in['prompt'] ?? null, 'نص السؤال', 3000, true, false, true), 'options' => $options];
    if ($type === 'matching') {
        usort($matches, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));   // stored apart from the pairs' order
        $question['matches'] = $matches;
    }
    $question['answer'] = $type === 'matching' ? implode(',', $pairs) : ($type === 'ordering' ? implode(',', array_column($options, 'id')) : implode(',', $right));
    $question['answer'] = academyExamNormalizeAnswer($question, $question['answer']) ?? throw new InvalidArgumentException('إجابة السؤال غير صالحة.');
    $problem = academyExamKeyProblem($question, ['answer' => $question['answer']]);
    if ($problem !== null) throw new InvalidArgumentException('إجابة السؤال غير صالحة: ' . $problem);
    return $question + ['explanation' => academyCatalogPair($in['explanation'] ?? null, 'شرح الإجابة', 3000, false, false, true), 'reference' => academyCatalogText($in['reference'] ?? '', 'مرجع السؤال', 600)];
}

function academyCatalogIdList(mixed $value, string $kind, int $max, string $label): array
{
    $out = [];
    foreach (is_array($value) ? $value : [] as $id) {
        if (!is_string($id) || $id === '') continue;
        if (!academyCatalogIdValid($id, $kind)) throw new InvalidArgumentException("{$label}: {$id} غير صالح.");
        $out[$id] = true;
    }
    if (count($out) > $max) throw new InvalidArgumentException("{$label}: أكثر من {$max}.");
    return array_keys($out);
}

/** The stored form of a record from the fields of its form. Only known fields survive. */
function academyCatalogBody(string $kind, array $in, array $old = []): array
{
    $yes = static fn (string $field): bool => in_array($in[$field] ?? false, [true, '1', 'yes'], true);
    if ($kind === 'question') return academyCatalogQuestion($in, $old);
    if ($kind === 'core') return academyCatalogCoreBody($in);
    $body = ['title' => academyCatalogPair($in['title'] ?? null, 'الاسم', 160, true, true), 'description' => academyCatalogPair($in['description'] ?? null, 'الوصف', 1200, false, false, true),
        'requires' => academyCatalogRequires($in['requires'] ?? [])];
    switch ($kind) {
        case 'level':
        case 'subject':
            return $body + ['ordered' => $yes('ordered'), 'certificate' => $yes('certificate')];
        case 'unit':
            return $body + ['ordered' => $yes('ordered'), 'optional' => $yes('optional'), 'minLessons' => academyCatalogInt($in['minLessons'] ?? null, 'أقل عدد دروس لإتمام الوحدة', 0, ACADEMY_CATALOG_UNIT_ITEMS, 0)];
        case 'lesson':
            $references = array_slice(array_values(array_filter(array_map('trim', explode("\n", academyCatalogText($in['references'] ?? '', 'المراجع', 8000, true))), static fn (string $l): bool => $l !== '')), 0, 60);
            $quiz = academyCatalogIdList($in['quiz'] ?? [], 'question', 40, 'أسئلة الاختبار القصير');
            return $body + ['minutes' => academyCatalogInt($in['minutes'] ?? null, 'مدة الدرس بالدقائق', 0, 600, 0), 'blocks' => academyCatalogBlocks(is_array($in['text'] ?? null) ? $in['text'] : []),
                'references' => $references, 'quiz' => $quiz, 'quizPass' => academyCatalogInt($in['quizPass'] ?? null, 'درجة نجاح الاختبار القصير', 0, 40, 0),
                'completion' => ($in['completion'] ?? '') === 'quiz' ? 'quiz' : 'read'];
        case 'exam':
            return $body + ['after' => academyCatalogIdList([$in['after'] ?? ''], 'lesson', 1, 'موضع الامتحان')[0] ?? '',
                'questions' => academyCatalogIdList($in['questions'] ?? [], 'question', ACADEMY_CATALOG_EXAM_QUESTIONS, 'أسئلة الامتحان'),
                'passMark' => academyCatalogInt($in['passMark'] ?? null, 'درجة النجاح', 1, ACADEMY_CATALOG_EXAM_QUESTIONS, 1),
                'required' => $yes('required'), 'shuffle' => $yes('shuffle'), 'review' => ($in['review'] ?? '') === 'score' ? 'score' : 'full',
                'maxAttempts' => academyCatalogInt($in['maxAttempts'] ?? null, 'حد المحاولات', 0, 20, 0), 'cooldownHours' => academyCatalogInt($in['cooldownHours'] ?? null, 'ساعات الانتظار', 0, 720, 0),
                'durationMinutes' => academyCatalogInt($in['durationMinutes'] ?? null, 'مدة الامتحان بالدقائق', 0, 600, 0)];
    }
    throw new InvalidArgumentException('نوع غير معروف.');
}

function academyCatalogParentAllowed(PDO $db, string $kind, string $parent): void
{
    if ($parent === '') return;
    if ($kind === 'subject' && isset(ACADEMY_LEVELS[$parent])) return;
    if (!in_array(academyCatalogKind($parent), ACADEMY_CATALOG_PARENTS[$kind] ?? [], true) || academyCatalogItem($db, $parent) === null) throw new InvalidArgumentException('لا يمكن وضع ' . ACADEMY_CATALOG_KINDS[$kind] . ' هنا.');
}

/** Writes one revision. [$expected] is the revision the form was opened at (0 for a new record). @internal inside a transaction */
function academyCatalogWrite(PDO $db, string $actor, string $id, string $kind, string $parent, array $body, int $expected, ?int $position = null, string $state = 'draft'): array
{
    $now = time();
    $json = m4PreviewCanonical($body);
    $hash = hash('sha256', $json);
    $old = academyCatalogItem($db, $id);
    if ($old === null) {
        if ($expected !== 0) throw new InvalidArgumentException('السجل غير موجود.');
        if ($position === null) {
            $q = $db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM academy_catalog_items WHERE parent = ? AND kind = ?');
            $q->execute([$parent, $kind]);
            $position = (int) $q->fetchColumn();
        }
        $db->prepare('INSERT INTO academy_catalog_items(id, kind, parent, position, state, revision, body, hash, created_by, created_at, updated_by, updated_at) VALUES (?,?,?,?,?,1,?,?,?,?,?,?)')
            ->execute([$id, $kind, $parent, $position, $state, $json, $hash, $actor, $now, $actor, $now]);
        $revision = 1;
    } else {
        if ($old['revision'] !== $expected) throw new RuntimeException('تغيّر هذا السجل منذ فتحته (النسخة الآن ' . $old['revision'] . '). أعد فتح الصفحة ثم طبّق تعديلك. لم يُحفظ شيء.');
        if ($old['hash'] === $hash) return $old + ['changed' => false];
        $revision = $old['revision'] + 1;
        $db->prepare('UPDATE academy_catalog_items SET body = ?, hash = ?, revision = ?, updated_by = ?, updated_at = ? WHERE id = ?')->execute([$json, $hash, $revision, $actor, $now, $id]);
    }
    $db->prepare('INSERT INTO academy_catalog_revisions(id, revision, body, hash, actor, at) VALUES (?,?,?,?,?,?)')->execute([$id, $revision, $json, $hash, $actor, $now]);
    academyCatalogEvent($db, $id, $revision === 1 ? 'created' : 'saved', $actor, 'revision ' . $revision);
    return academyCatalogItem($db, $id) + ['changed' => true];
}

/** Creates or edits a record. Nothing readers see changes. */
function academyCatalogSave(PDO $db, array $user, string $kind, string $id, string $parent, array $input, int $expected): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, static function () use ($db, $user, $kind, $id, $parent, $input, $expected): array {
        if (!isset(ACADEMY_CATALOG_KINDS[$kind])) throw new InvalidArgumentException('نوع غير معروف.');
        $old = $id === '' ? null : academyCatalogItem($db, $id);
        if ($kind === 'core') $id = ACADEMY_CATALOG_CORE;
        elseif ($id !== '' && ($old === null || $old['kind'] !== $kind)) throw new InvalidArgumentException('السجل غير موجود.');
        if ($old === null && $kind !== 'core') {
            $n = $db->prepare('SELECT COUNT(*) FROM academy_catalog_items WHERE kind = ?');
            $n->execute([$kind]);
            if ((int) $n->fetchColumn() >= ACADEMY_CATALOG_LIMITS[$kind]) throw new InvalidArgumentException('وصل العدد إلى الحد الأقصى من هذا النوع.');
            academyCatalogParentAllowed($db, $kind, $parent);
            $id = academyCatalogNewId($db, $kind);
        }
        $body = academyCatalogBody($kind, $input, $old['body'] ?? []);
        if (in_array($id, $body['requires'] ?? [], true)) throw new InvalidArgumentException('لا يمكن أن يشترط العنصر نفسه.');
        return academyCatalogWrite($db, academyActor($user), $id, $kind, $old['parent'] ?? $parent, $body, $expected, null, $kind === 'core' ? 'ready' : 'draft');
    });
}

/** @return list<string> [$id] and everything under it, parents first */
function academyCatalogSubtree(array $items, string $id): array
{
    $out = [$id];
    foreach ($items as $item) if ($item['parent'] === $id && $item['kind'] !== 'question') array_push($out, ...academyCatalogSubtree($items, $item['id']));
    return $out;
}

/** Adds several lessons (or any named kind) at once, one "عربي | English" title per line. */
function academyCatalogBulk(PDO $db, array $user, string $kind, string $parent, string $lines): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($kind, ['subject', 'unit', 'lesson'], true)) throw new InvalidArgumentException('الإضافة الجماعية للمواد والوحدات والدروس فقط.');
    $titles = array_values(array_filter(array_map('trim', explode("\n", academyCatalogText($lines, 'العناوين', 40000, true))), static fn (string $l): bool => $l !== ''));
    if ($titles === [] || count($titles) > ACADEMY_CATALOG_UNIT_ITEMS) throw new InvalidArgumentException('اكتب من عنوان إلى ' . ACADEMY_CATALOG_UNIT_ITEMS . '، كل عنوان في سطر.');
    return academyTx($db, static function () use ($db, $user, $kind, $parent, $titles): array {
        $ids = [];
        foreach ($titles as $n => $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') throw new InvalidArgumentException('السطر ' . ($n + 1) . ': اكتب «العنوان بالعربية | English title». لم يُضف شيء.');
            $ids[] = academyCatalogSave($db, $user, $kind, '', $parent, ['title' => ['ar' => $parts[0], 'en' => $parts[1]], 'ordered' => true], 0)['id'];
        }
        return $ids;
    });
}

/** Writes a question and puts it at the end of its exam or short quiz in one step. */
function academyCatalogAddQuestion(PDO $db, array $user, string $owner, array $input): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, static function () use ($db, $user, $owner, $input): array {
        $item = academyCatalogItem($db, $owner);
        $field = ['exam' => 'questions', 'lesson' => 'quiz'][$item['kind'] ?? ''] ?? throw new InvalidArgumentException('السؤال يضاف إلى امتحان أو درس.');
        if (count($item['body'][$field]) >= ($field === 'quiz' ? 40 : ACADEMY_CATALOG_EXAM_QUESTIONS)) throw new InvalidArgumentException('وصل عدد الأسئلة إلى الحد الأقصى.');
        $question = academyCatalogSave($db, $user, 'question', '', '', ['use' => $field === 'quiz' ? 'quiz' : 'exam'] + $input, 0);
        $body = $item['body'];
        $body[$field][] = $question['id'];
        academyCatalogWrite($db, academyActor($user), $owner, $item['kind'], $item['parent'], $body, $item['revision']);
        return $question;
    });
}

/** Moves a record one step among its siblings of the same kind. */
function academyCatalogMove(PDO $db, array $user, string $id, string $direction): void
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    academyTx($db, static function () use ($db, $user, $id, $direction): void {
        $item = academyCatalogItem($db, $id) ?? throw new InvalidArgumentException('السجل غير موجود.');
        $siblings = array_values(array_filter(academyCatalogItems($db), static fn (array $i): bool => $i['parent'] === $item['parent'] && $i['kind'] === $item['kind'] && ($i['state'] === 'archived') === ($item['state'] === 'archived')));
        $at = array_search($id, array_column($siblings, 'id'), true);
        $to = $at + ($direction === 'up' ? -1 : 1);
        if (!isset($siblings[$to])) return;
        [$siblings[$at], $siblings[$to]] = [$siblings[$to], $siblings[$at]];
        $set = $db->prepare('UPDATE academy_catalog_items SET position = ? WHERE id = ?');
        foreach ($siblings as $n => $sibling) $set->execute([$n + 1, $sibling['id']]);
        academyCatalogEvent($db, $id, 'moved', academyActor($user), $direction);
    });
}

/** Links a record to another place, or unlinks it ('' keeps it in the private store). Its id, and so every result, stays. */
function academyCatalogLink(PDO $db, array $user, string $id, string $parent): void
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    academyTx($db, static function () use ($db, $user, $id, $parent): void {
        $item = academyCatalogItem($db, $id) ?? throw new InvalidArgumentException('السجل غير موجود.');
        if ($item['kind'] === 'question' || $item['kind'] === 'core' || $item['kind'] === 'level') throw new InvalidArgumentException('هذا النوع لا يُربط بمكان.');
        academyCatalogParentAllowed($db, $item['kind'], $parent);
        $q = $db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM academy_catalog_items WHERE parent = ? AND kind = ?');
        $q->execute([$parent, $item['kind']]);
        $db->prepare('UPDATE academy_catalog_items SET parent = ?, position = ?, updated_by = ?, updated_at = ? WHERE id = ?')->execute([$parent, (int) $q->fetchColumn(), academyActor($user), time(), $id]);
        academyCatalogEvent($db, $id, $parent === '' ? 'unlinked' : 'linked', academyActor($user), $item['parent'] . ' -> ' . $parent);
    });
}

/** draft, ready or archived, for a record and everything under it. Only the next published version is affected. */
function academyCatalogState(PDO $db, array $user, string $id, string $state): int
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($state, ACADEMY_CATALOG_STATES, true)) throw new InvalidArgumentException('حالة غير معروفة.');
    return academyTx($db, static function () use ($db, $user, $id, $state): int {
        $items = academyCatalogItems($db);
        if (!isset($items[$id]) || $id === ACADEMY_CATALOG_CORE) throw new InvalidArgumentException('السجل غير موجود.');
        $set = $db->prepare('UPDATE academy_catalog_items SET state = ?, updated_by = ?, updated_at = ? WHERE id = ?');
        $n = 0;
        foreach (academyCatalogSubtree($items, $id) as $each) {
            // An archived child stays archived when its parent becomes ready; only its own button brings it back.
            if ($items[$each]['state'] === $state || ($each !== $id && $state !== 'archived' && $items[$each]['state'] === 'archived')) continue;
            $set->execute([$state, academyActor($user), time(), $each]);
            academyCatalogEvent($db, $each, 'state', academyActor($user), $items[$each]['state'] . ' -> ' . $state);
            $n++;
        }
        return $n;
    });
}

/** Copies a record and everything under it, with new ids; rules inside the copy point at the copy. Files are not copied. */
function academyCatalogCopy(PDO $db, array $user, string $id): string
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, static function () use ($db, $user, $id): string {
        $items = academyCatalogItems($db);
        if (!isset($items[$id]) || $id === ACADEMY_CATALOG_CORE) throw new InvalidArgumentException('السجل غير موجود.');
        $ids = academyCatalogSubtree($items, $id);
        // Questions belong to one quiz or exam: the copy gets its own, so editing it never changes the original.
        foreach ($ids as $each) foreach ([...($items[$each]['body']['quiz'] ?? []), ...($items[$each]['body']['questions'] ?? [])] as $q) if (isset($items[$q])) $ids[] = $q;
        $map = [];
        foreach (array_unique($ids) as $each) $map[$each] = academyCatalogNewId($db, $items[$each]['kind']);
        $swap = static fn (array $list): array => array_map(static fn (string $r): string => $map[$r] ?? $r, $list);
        foreach ($map as $from => $to) {
            $item = $items[$from];
            $body = $item['body'];
            foreach (['requires', 'quiz', 'questions'] as $field) if (isset($body[$field])) $body[$field] = $swap($body[$field]);
            if (isset($body['requires'])) sort($body['requires']);
            if (($body['after'] ?? '') !== '') $body['after'] = $map[$body['after']] ?? $body['after'];
            if ($from === $id && isset($body['title'])) $body['title'] = ['ar' => mb_substr($body['title']['ar'], 0, 150) . ' (نسخة)', 'en' => mb_substr($body['title']['en'], 0, 150) . ' (copy)'];
            academyCatalogWrite($db, academyActor($user), $to, $item['kind'], $from === $id ? $item['parent'] : ($map[$item['parent']] ?? $item['parent']), $body, 0, $from === $id ? null : $item['position']);
        }
        academyCatalogEvent($db, $map[$id], 'copied', academyActor($user), 'from ' . $id);
        return $map[$id];
    });
}

/** Brings the words of an earlier revision back as a new revision. */
function academyCatalogRestoreRevision(PDO $db, array $user, string $id, int $revision, int $expected): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, static function () use ($db, $user, $id, $revision, $expected): array {
        $item = academyCatalogItem($db, $id) ?? throw new InvalidArgumentException('السجل غير موجود.');
        $q = $db->prepare('SELECT body FROM academy_catalog_revisions WHERE id = ? AND revision = ?');
        $q->execute([$id, $revision]);
        $body = $q->fetchColumn();
        if ($body === false) throw new InvalidArgumentException('النسخة غير موجودة.');
        return academyCatalogWrite($db, academyActor($user), $id, $item['kind'], $item['parent'], json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR), $expected);
    });
}

// ---------- Files of new lessons ----------

function academyCatalogMediaDirectory(): string
{
    $dir = defined('ACADEMY_CATALOG_MEDIA_DIR') ? ACADEMY_CATALOG_MEDIA_DIR : dirname(academyMediaDirectory()) . '/academy-catalog-media';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('Academy catalog media storage unavailable');
    return $dir;
}

function academyCatalogMedia(PDO $db, string $lesson, bool $detached = false): array
{
    $q = $db->prepare('SELECT * FROM academy_catalog_media WHERE lesson_id = ? AND file IS NOT NULL' . ($detached ? '' : ' AND detached_at IS NULL') . ' ORDER BY created_at, id');
    $q->execute([$lesson]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Opens a chunked upload for a lesson; the chunks themselves go through academyMediaUploadChunk(). */
function academyCatalogMediaStart(PDO $db, array $user, string $lesson, string $language, string $type, int $bytes, string $sha256): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (($item = academyCatalogItem($db, $lesson)) === null || $item['kind'] !== 'lesson') throw new InvalidArgumentException('الدرس غير موجود.');
    if (!in_array($language, ['ar', 'en'], true) || !in_array($type, ['audio', 'video'], true)) throw new InvalidArgumentException('اختر اللغة ونوع الملف.');
    if ($bytes < ACADEMY_MEDIA_MIN_BYTES || $bytes > ACADEMY_MEDIA_MAX_BYTES) throw new InvalidArgumentException('حجم الملف غير مقبول (من 1 كيلوبايت إلى ١٫٥ جيجابايت).');
    if (preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) throw new InvalidArgumentException('بصمة SHA-256 غير صالحة.');
    if (count(academyCatalogMedia($db, $lesson)) >= 8) throw new InvalidArgumentException('الدرس له ٨ ملفات بالفعل.');
    academyMediaPurgeStale($db);
    $db->exec('DELETE FROM academy_catalog_media WHERE file IS NULL AND id NOT IN (SELECT slot_id FROM academy_media_uploads)');
    if ((int) $db->query('SELECT COUNT(*) FROM academy_media_uploads')->fetchColumn() >= ACADEMY_MEDIA_MAX_OPEN_UPLOADS) throw new InvalidArgumentException('عمليات رفع مفتوحة كثيرة. أكمل ما بدأته أو انتظر انتهاءها.');
    academyMediaDiskCheck(academyMediaDirectory(), $bytes);
    $held = (int) $db->query('SELECT COALESCE(SUM(bytes), 0) FROM academy_catalog_media WHERE file IS NOT NULL')->fetchColumn();
    academyMediaQuotaCheck($db, $bytes + $held);
    $media = academyCatalogNewId($db, 'media');
    $id = bin2hex(random_bytes(16));
    if (file_put_contents(academyMediaUploadPath($id), '') === false) throw new RuntimeException('Upload could not start');
    chmod(academyMediaUploadPath($id), 0600);
    $db->prepare('INSERT INTO academy_catalog_media(id, lesson_id, language, type, actor, created_at) VALUES (?,?,?,?,?,?)')->execute([$media, $lesson, $language, $type, academyActor($user), time()]);
    $db->prepare('INSERT INTO academy_media_uploads(id, slot_id, bytes, sha256, received, actor, created_at) VALUES (?,?,?,?,0,?,?)')->execute([$id, $media, $bytes, $sha256, academyActor($user), time()]);
    return ['uploadId' => $id, 'mediaId' => $media, 'chunkBytes' => ACADEMY_MEDIA_CHUNK_BYTES, 'received' => 0];
}

function academyCatalogMediaFinish(PDO $db, array $user, string $upload, mixed $duration = null): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    $row = academyMediaUpload($db, $upload, academyActor($user));
    if ((int) $row['received'] !== (int) $row['bytes']) throw new InvalidArgumentException('الرفع غير مكتمل: المستلَم ' . $row['received'] . ' من ' . $row['bytes'] . ' بايت.');
    $q = $db->prepare('SELECT * FROM academy_catalog_media WHERE id = ? AND file IS NULL');
    $q->execute([$row['slot_id']]);
    $media = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('الرفع لا يخص درسًا جديدًا.');
    $path = academyMediaUploadPath($upload);
    try {
        $facts = academyMediaVerify($path, $media);
        if (!hash_equals((string) $row['sha256'], $facts['sha256'])) throw new InvalidArgumentException('بصمة الملف لا تطابق ما أُعلن عند البدء. أعد الرفع.');
        $seconds = academyMediaDuration($duration);
    } catch (InvalidArgumentException $error) {
        academyMediaDropUpload($db, $upload);
        $db->prepare('DELETE FROM academy_catalog_media WHERE id = ? AND file IS NULL')->execute([$media['id']]);
        throw $error;
    }
    $name = 'Catalog-' . bin2hex(random_bytes(16)) . ($media['type'] === 'audio' ? '.mp3' : '.mp4');
    if (!rename($path, academyCatalogMediaDirectory() . '/' . $name)) throw new RuntimeException('Media file could not be stored');
    @chmod(academyCatalogMediaDirectory() . '/' . $name, 0600);
    try {
        academyTx($db, static function () use ($db, $user, $upload, $media, $name, $facts, $seconds): void {
            $db->prepare('UPDATE academy_catalog_media SET file = ?, sha256 = ?, bytes = ?, duration_seconds = ? WHERE id = ?')->execute([$name, $facts['sha256'], $facts['bytes'], $seconds, $media['id']]);
            $db->prepare('DELETE FROM academy_media_uploads WHERE id = ?')->execute([$upload]);
            academyCatalogEvent($db, $media['lesson_id'], 'file_added', academyActor($user), $media['id']);
        });
    } catch (Throwable $error) {
        @rename(academyCatalogMediaDirectory() . '/' . $name, $path);
        throw $error;
    }
    return ['media' => $media['id'], 'lesson' => $media['lesson_id'], 'bytes' => $facts['bytes']];
}

/** Takes a file off a lesson, or puts it back. The file itself stays: a published version may still name it. */
function academyCatalogMediaDetach(PDO $db, array $user, string $id, bool $detach): void
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    academyTx($db, static function () use ($db, $user, $id, $detach): void {
        $q = $db->prepare('UPDATE academy_catalog_media SET detached_at = ? WHERE id = ? AND file IS NOT NULL');
        $q->execute([$detach ? time() : null, $id]);
        if ($q->rowCount() !== 1) throw new InvalidArgumentException('الملف غير موجود.');
        academyCatalogEvent($db, $id, $detach ? 'file_unlinked' : 'file_linked', academyActor($user));
    });
}

/** A file is served only while the published version names it. */
function academyCatalogMediaServable(PDO $db, string $id): ?array
{
    if (!academyCatalogIdValid($id, 'media') || !academyCatalogReady($db)) return null;
    $live = academyCatalogLive($db);
    if ($live === null || !isset($live['pins']['media'][$id])) return null;
    $q = $db->prepare('SELECT * FROM academy_catalog_media WHERE id = ? AND file IS NOT NULL');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false || preg_match('/\ACatalog-[a-f0-9]{32}\.(mp3|mp4)\z/', (string) $row['file']) !== 1 || $row['sha256'] !== $live['pins']['media'][$id]) return null;
    $path = academyCatalogMediaDirectory() . '/' . $row['file'];
    if (!is_file($path) || is_link($path) || filesize($path) !== (int) $row['bytes']) return null;
    return ['path' => $path, 'bytes' => (int) $row['bytes'], 'type' => $row['type'], 'sha256' => $row['sha256']];
}

// ---------- Building a version ----------

/** The learner's view of a question; [$key] adds the answer and its explanation (lesson quizzes only). */
function academyCatalogPublicQuestion(string $id, array $q, bool $key): array
{
    return ['id' => $id, 'type' => $q['type'], 'prompt' => $q['prompt'], 'options' => $q['options']] + (isset($q['matches']) ? ['matches' => $q['matches']] : [])
        + ($key ? ['answer' => $q['answer'], 'explanation' => $q['explanation'], 'reference' => $q['reference']] : []);
}

/**
 * What the next version would be: [outline] for readers, [contents] id => body kept on the server (lessons as readers get
 * them, exams with their keys), [media] id => sha256, and every reason it cannot be published.
 */
function academyCatalogBuild(PDO $db): array
{
    $items = academyCatalogItems($db);
    $errors = [];
    $contents = $media = $used = [];
    $secret = academyExamSecret($db);
    $rev = static fn (array $body): string => substr(hash_hmac('sha256', m4PreviewCanonical($body), $secret), 0, 32);   // keyed: a plain hash would let a reader test guesses at the answers
    $name = static fn (array $i): string => ACADEMY_CATALOG_KINDS[$i['kind']] . ' «' . ($i['body']['title']['ar'] ?? $i['id']) . '»';
    $children = static function (string $parent, string $kind) use ($items): array {
        return array_values(array_filter($items, static fn (array $i): bool => $i['parent'] === $parent && $i['kind'] === $kind && $i['state'] === 'ready'));
    };
    $questions = static function (array $owner, array $ids, string $use) use ($items, $name, &$errors, &$used): array {
        $out = [];
        foreach ($ids as $id) {
            $q = $items[$id] ?? null;
            if ($q === null || $q['kind'] !== 'question' || $q['state'] === 'archived') { $errors[] = $name($owner) . ": السؤال {$id} غير موجود أو مؤرشف."; continue; }
            if ($q['body']['use'] !== $use) { $errors[] = $name($owner) . ": السؤال {$id} مخصص " . ($use === 'exam' ? 'للاختبار القصير وإجابته تظهر للدارس، فلا يدخل امتحانًا.' : 'للامتحانات، فلا يدخل اختبارًا تظهر إجاباته.'); continue; }
            $used[$id] = true;
            $out[$id] = $q['body'];
        }
        return $out;
    };
    $exam = static function (array $i) use ($name, $questions, $rev, &$contents, &$errors): array {
        $b = $i['body'];
        $list = $questions($i, $b['questions'], 'exam');
        if ($b['questions'] === []) $errors[] = $name($i) . ': بلا أسئلة.';
        if ($b['passMark'] > count($b['questions'])) $errors[] = $name($i) . ': درجة النجاح ' . $b['passMark'] . ' أكبر من عدد الأسئلة ' . count($b['questions']) . '، فلا يمكن النجاح فيه.';
        if ($b['maxAttempts'] > 0 && $b['cooldownHours'] === 0) $errors[] = $name($i) . ': حد المحاولات يحتاج ساعات انتظار، وإلا يُقفل الطريق نهائيًا على من لم ينجح.';
        if ($b['maxAttempts'] === 0 && $b['cooldownHours'] > 0) $errors[] = $name($i) . ': ساعات الانتظار تعمل مع حد محاولات فقط.';
        if ($b['cooldownHours'] > 0 && $b['durationMinutes'] > $b['cooldownHours'] * 60) $errors[] = $name($i) . ': مدة الامتحان أطول من مدة الانتظار بين المحاولات.';
        if ($b['durationMinutes'] * 60 > ACADEMY_EXAM_ATTEMPT_TTL) $errors[] = $name($i) . ': مدة الامتحان أطول من عمر المحاولة.';
        $contents[$i['id']] = ['id' => $i['id'], 'kind' => 'exam', 'title' => $b['title'], 'passMark' => $b['passMark'], 'durationMinutes' => $b['durationMinutes'], 'shuffle' => $b['shuffle'], 'review' => $b['review'],
            'questions' => array_map(static fn (string $id, array $q): array => ['id' => $id] + $q, array_keys($list), array_values($list))];
        return ['type' => 'exam', 'id' => $i['id'], 'title' => $b['title'], 'description' => $b['description'], 'rev' => $rev($contents[$i['id']]), 'questionCount' => count($list), 'passMark' => $b['passMark'],
            'required' => $b['required'], 'requires' => $b['requires'], 'maxAttempts' => $b['maxAttempts'], 'cooldownHours' => $b['cooldownHours'], 'durationMinutes' => $b['durationMinutes']];
    };
    $lesson = static function (array $i) use ($db, $name, $questions, $rev, &$contents, &$errors, &$media): array {
        $b = $i['body'];
        $quiz = $questions($i, $b['quiz'], 'quiz');
        $files = [];
        foreach (academyCatalogMedia($db, $i['id']) as $m) {
            $path = academyCatalogMediaDirectory() . '/' . $m['file'];
            if (!is_file($path) || filesize($path) !== (int) $m['bytes']) $errors[] = $name($i) . ": الملف {$m['id']} غير موجود على الخادم.";
            $media[$m['id']] = $m['sha256'];
            $files[] = ['id' => $m['id'], 'language' => $m['language'], 'type' => $m['type'], 'bytes' => (int) $m['bytes'], 'sha256' => $m['sha256'], 'durationSeconds' => $m['duration_seconds'] === null ? null : (int) $m['duration_seconds']];
        }
        if (array_filter($b['blocks'], static fn (array $block): bool => $block['language'] === 'ar') === []) $errors[] = $name($i) . ': بلا نص عربي.';
        if ($b['completion'] === 'quiz' && $b['quiz'] === []) $errors[] = $name($i) . ': إتمامه مشروط باختبار قصير، ولا أسئلة فيه.';
        if ($b['quizPass'] > count($b['quiz'])) $errors[] = $name($i) . ': درجة نجاح الاختبار القصير أكبر من عدد أسئلته.';
        if ($b['quiz'] !== [] && $b['quizPass'] < 1) $errors[] = $name($i) . ': حدد درجة نجاح الاختبار القصير.';
        $contents[$i['id']] = ['schema' => ACADEMY_CATALOG_SCHEMA, 'id' => $i['id'], 'kind' => 'lesson', 'title' => $b['title'], 'description' => $b['description'], 'minutes' => $b['minutes'], 'blocks' => $b['blocks'],
            'references' => $b['references'], 'media' => $files, 'quiz' => $quiz === [] ? null : ['passMark' => $b['quizPass'], 'questions' => array_map(static fn (string $id, array $q): array => academyCatalogPublicQuestion($id, $q, true), array_keys($quiz), array_values($quiz))]];
        return ['type' => 'lesson', 'id' => $i['id'], 'title' => $b['title'], 'description' => $b['description'], 'minutes' => $b['minutes'], 'rev' => $rev($contents[$i['id']]), 'completion' => $b['completion'], 'requires' => $b['requires'],
            'quiz' => $quiz === [] ? null : ['count' => count($quiz), 'passMark' => $b['quizPass']], 'media' => array_values(array_unique(array_column($files, 'type')))];
    };
    $unit = static function (array $u) use ($children, $lesson, $exam, $name, &$errors): array {
        $exams = $children($u['id'], 'exam');
        $lessons = $children($u['id'], 'lesson');
        $ids = array_column($lessons, 'id');
        $list = [];
        foreach ($lessons as $l) {
            $list[] = $lesson($l);
            foreach ($exams as $x) if ($x['body']['after'] === $l['id']) $list[] = $exam($x);
        }
        foreach ($exams as $x) {
            if ($x['body']['after'] !== '' && !in_array($x['body']['after'], $ids, true)) $errors[] = $name($x) . ': الدرس الذي يأتي بعده ليس ضمن الوحدة نفسها في هذه النسخة.';
            if ($x['body']['after'] === '' || !in_array($x['body']['after'], $ids, true)) $list[] = $exam($x);
        }
        if ($lessons === []) $errors[] = $name($u) . ': بلا دروس جاهزة.';
        if (count($list) > ACADEMY_CATALOG_UNIT_ITEMS) $errors[] = $name($u) . ': أكثر من ' . ACADEMY_CATALOG_UNIT_ITEMS . ' عنصرًا.';
        if ($u['body']['minLessons'] > count($lessons)) $errors[] = $name($u) . ': تشترط إتمام ' . $u['body']['minLessons'] . ' درسًا وفيها ' . count($lessons) . ' فقط.';
        return ['id' => $u['id']] + $u['body'] + ['items' => $list];
    };
    $holder = static function (array $n, array $units, string $field) use ($children, $exam, $name, &$errors): array {
        $exams = [];
        foreach ($children($n['id'], 'exam') as $x) {
            if ($x['body']['after'] !== '') $errors[] = $name($x) . ': الامتحان خارج الوحدة يأتي في آخرها ولا يتبع درسًا.';
            $exams[] = $exam($x);
        }
        if ($units === []) $errors[] = $name($n) . ': فارغ.';
        if ($units !== [] && $field === 'units' && array_filter($units, static fn (array $u): bool => !$u['optional']) === [] && $exams === []) $errors[] = $name($n) . ': كل وحداته اختيارية ولا امتحان، فلا معنى لإتمامه.';
        return ['id' => $n['id']] + $n['body'] + [$field => $units, 'exams' => $exams];
    };
    $subjects = static fn (string $parent): array => array_map(static fn (array $s): array => $holder($s, array_map($unit, $children($s['id'], 'unit')), 'units'), $children($parent, 'subject'));
    $core = $items[ACADEMY_CATALOG_CORE]['body'] ?? academyCatalogCoreDefault();
    $attached = [];
    foreach (array_keys(ACADEMY_LEVELS) as $code) if (($list = $subjects($code)) !== []) $attached[$code] = $list;
    $outline = ['schema' => ACADEMY_CATALOG_SCHEMA, 'minReader' => ACADEMY_CATALOG_READER, 'core' => $core, 'attached' => $attached,
        'levels' => array_map(static fn (array $l): array => $holder($l, $subjects($l['id']), 'subjects'), $children('', 'level'))];
    $outline['certificate'] = academyCertificateLiveProjection($db);
    $published = academyCurriculumCore($db);
    array_push($errors, ...academyCatalogRuleErrors($outline, $published));
    foreach ($used as $id => $_) unset($items[$id]);
    return ['outline' => $outline, 'contents' => $contents, 'media' => $media, 'errors' => array_values(array_unique($errors)), 'unused' => count(array_filter($items, static fn (array $i): bool => $i['kind'] === 'question' && $i['state'] !== 'archived'))];
}

// ---------- Versions ----------

function academyCatalogVersion(PDO $db, int $version): ?array
{
    $q = $db->prepare('SELECT * FROM academy_catalog_versions WHERE version = ?');
    $q->execute([$version]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ['version' => (int) $row['version'], 'outline' => json_decode((string) $row['outline'], true, 64, JSON_THROW_ON_ERROR), 'pins' => json_decode((string) $row['pins'], true, 16, JSON_THROW_ON_ERROR)] + $row;
}

function academyCatalogLive(PDO $db): ?array
{
    $version = $db->query("SELECT version FROM academy_catalog_versions WHERE status = 'published'")->fetchColumn();
    return $version === false ? null : academyCatalogVersion($db, (int) $version);
}

/** The exact content [id] had in [version]. */
function academyCatalogContent(PDO $db, array $version, string $id): ?array
{
    $hash = $version['pins']['contents'][$id] ?? null;
    if ($hash === null) return null;
    $q = $db->prepare('SELECT body FROM academy_catalog_blobs WHERE hash = ?');
    $q->execute([$hash]);
    $body = $q->fetchColumn();
    return $body === false ? null : json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR);
}

/** @internal the only writer of a published version; reached through the publication gate */
function academyCatalogStore(PDO $db, string $actor, array $outline, array $pins, ?int $source): int
{
    if (!m1PublishActive('academy.catalog')) throw new RuntimeException('النشر يمر بالمعاينة والتأكيد فقط.');
    $now = time();
    $db->prepare("UPDATE academy_catalog_versions SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE status = 'published'")->execute([$now, $actor]);
    $json = m4PreviewCanonical($outline);
    $db->prepare("INSERT INTO academy_catalog_versions(status, outline, outline_hash, pins, source, published_at, published_by) VALUES ('published', ?, ?, ?, ?, ?, ?)")
        ->execute([$json, hash('sha256', $json), m4PreviewCanonical($pins), $source, $now, $actor]);
    return (int) $db->lastInsertId();
}

/** What readers get now, for the gate: every node, every lesson and exam, and the untouched legacy projection. */
function academyCatalogLiveSet(PDO $db): array
{
    $set = ['legacy' => m1LiveEntry('ما يقرؤه التطبيق الحالي (المستويات والمواد القديمة)', academyCurriculumLegacyFingerprint($db))];
    $live = academyCatalogLive($db);
    if ($live === null) return $set;
    $set['core'] = m1LiveEntry('أسماء وترتيب وقواعد المسار الأساسي', [$live['outline']['core'], $live['outline']['certificate']]);
    foreach (academyCatalogNodes($live['outline']) as $id => $node) {
        $facts = $node;
        unset($facts['items'], $facts['units'], $facts['subjects'], $facts['exams'], $facts['parent'], $facts['path']);
        $order = array_column([...($node['subjects'] ?? []), ...($node['units'] ?? []), ...($node['items'] ?? []), ...($node['exams'] ?? [])], 'id');
        $set[$id] = m1LiveEntry(ACADEMY_CATALOG_KINDS[$node['kind']] . ': ' . $node['path'], [$facts, $order, $live['pins']['contents'][$id] ?? null]);
    }
    return $set;
}

/** One node as the owner compares it. Answers are named as changed, never printed. */
function academyCatalogLiveDetail(PDO $db, string $key): ?array
{
    $live = academyCatalogLive($db);
    if ($live === null || $key === 'legacy') return null;
    if ($key === 'core') return $live['outline']['core'] + ['certificate' => $live['outline']['certificate']];
    $node = academyCatalogNodes($live['outline'])[$key] ?? null;
    if ($node === null) return null;
    $children = array_map(static fn (array $c): string => $c['title']['ar'], [...($node['subjects'] ?? []), ...($node['units'] ?? []), ...($node['items'] ?? []), ...($node['exams'] ?? [])]);
    unset($node['items'], $node['units'], $node['subjects'], $node['exams'], $node['parent'], $node['kind'], $node['type']);
    $content = academyCatalogContent($db, $live, $key);
    if ($content !== null) {
        if (isset($content['questions'])) $node['questions'] = array_map(static fn (array $q): string => $q['prompt']['ar'], $content['questions']);
        if (isset($content['blocks'])) $node['text'] = ['ar' => academyCatalogBlocksText($content['blocks'], 'ar'), 'en' => academyCatalogBlocksText($content['blocks'], 'en')];
        if (isset($content['media'])) $node['files'] = array_column($content['media'], 'id');
    }
    return $node + ($children === [] ? [] : ['contents' => $children]);
}

function academyCatalogSpec(string $name, string $action, array $subject, callable $inputs, callable $work): array
{
    return m1PublishSpec('academy.catalog', 'academy-catalog/1', $name, $action, $subject, [
        'live' => 'academyCatalogLiveSet', 'detail' => 'academyCatalogLiveDetail', 'inputs' => $inputs, 'work' => $work, 'tx' => 'academyTx', 'prepare' => 'academyMigrate', 'always' => true,
        'audience' => 'catalog-aware-only',
    ]);
}

/** Checks, inside the publishing transaction, that no learner loses anything and that old readers notice nothing. */
function academyCatalogGuard(PDO $db, string $legacy, ?array $before, array $after): void
{
    if (!hash_equals($legacy, academyCurriculumLegacyFingerprint($db))) throw new RuntimeException('كان النشر سيغيّر ما يقرؤه التطبيق الحالي. لم يُنشر شيء.');
    foreach (academyCatalogLearners($before['outline'] ?? null, $after) as $who => $learner) {
        if ($learner['lost'] !== []) throw new InvalidArgumentException("دارس ({$who}) كان سيفقد ما وصل إليه: " . implode('، ', $learner['lost']) . '. لم يُنشر شيء.');
    }
}

function academyCatalogPublish(PDO $db, array $user): string
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return m1PublishRun($db, $user, academyCatalogSpec('academy_cat_publish', 'publish', ['next'],
        static fn (PDO $db): array => $db->query('SELECT id, revision, hash, state, parent, position FROM academy_catalog_items ORDER BY id')->fetchAll(PDO::FETCH_NUM),
        static function (PDO $db) use ($user): string {
            $legacy = academyCurriculumLegacyFingerprint($db);
            $next = academyCatalogBuild($db);
            $before = academyCatalogLive($db);
            if ($next['errors'] !== []) throw new InvalidArgumentException('لا يمكن النشر: ' . implode(' ', array_slice($next['errors'], 0, 8)));
            if ($next['contents'] === [] && $before === null && m4PreviewCanonical($next['outline']['core']) === m4PreviewCanonical(academyCatalogCoreDefault())) throw new InvalidArgumentException('لا شيء جاهز للنشر. علّم المنهج «جاهز» أولًا.');
            $pins = ['contents' => [], 'media' => $next['media']];
            $keep = $db->prepare('INSERT OR IGNORE INTO academy_catalog_blobs(hash, body) VALUES (?, ?)');
            foreach ($next['contents'] as $id => $body) {
                $json = m4PreviewCanonical($body);
                $keep->execute([$pins['contents'][$id] = hash('sha256', $json), $json]);
            }
            if ($before !== null && m4PreviewCanonical([$before['outline'], $before['pins']]) === m4PreviewCanonical([$next['outline'], $pins])) throw new InvalidArgumentException('النسخة المنشورة هي نفسها. لا شيء جديد للنشر.');
            $version = academyCatalogStore($db, academyActor($user), $next['outline'], $pins, null);
            academyCatalogGuard($db, $legacy, $before, $next['outline']);
            academyCatalogEvent($db, (string) $version, 'published', academyActor($user));
            return 'نُشر المنهج الجديد (نسخة ' . $version . '): ' . academyCatalogCountText($next['outline']) . '. المستويات القديمة لم تتغير.';
        }));
}

function academyCatalogWithdraw(PDO $db, array $user): string
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return m1PublishRun($db, $user, academyCatalogSpec('academy_cat_withdraw', 'withdraw', ['live'],
        static fn (PDO $db): mixed => academyCatalogLive($db)['version'] ?? null,
        static function (PDO $db) use ($user): string {
            $live = academyCatalogLive($db) ?? throw new InvalidArgumentException('لا توجد نسخة منشورة.');
            $legacy = academyCurriculumLegacyFingerprint($db);
            $db->prepare("UPDATE academy_catalog_versions SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE version = ?")->execute([time(), academyActor($user), $live['version']]);
            if (!hash_equals($legacy, academyCurriculumLegacyFingerprint($db))) throw new RuntimeException('كان السحب سيغيّر ما يقرؤه التطبيق الحالي. لم يُسحب شيء.');
            academyCatalogEvent($db, (string) $live['version'], 'withdrawn', academyActor($user));
            return 'سُحبت النسخة ' . $live['version'] . '. نتائج الدارسين محفوظة على أجهزتهم، ومن بدأ امتحانًا يستطيع تسليمه.';
        }));
}

/** Publishes an earlier version again, exactly as it was. The records being edited are not touched. */
function academyCatalogRollback(PDO $db, array $user, int $version): string
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return m1PublishRun($db, $user, academyCatalogSpec('academy_cat_rollback', 'rollback', [$version],
        static fn (PDO $db): array => [$version, academyCatalogLive($db)['version'] ?? null],
        static function (PDO $db) use ($user, $version): string {
            $old = academyCatalogVersion($db, $version) ?? throw new InvalidArgumentException('النسخة غير موجودة.');
            $live = academyCatalogLive($db);
            if (($live['version'] ?? null) === $version) throw new InvalidArgumentException('هذه النسخة هي المنشورة الآن.');
            $legacy = academyCurriculumLegacyFingerprint($db);
            // The world may have moved since: a core level it leans on may be gone, or a file.
            $errors = academyCatalogRuleErrors($old['outline'], academyCurriculumCore($db));
            foreach ($old['pins']['contents'] as $id => $_) if (academyCatalogContent($db, $old, $id) === null) $errors[] = "محتوى {$id} مفقود.";
            foreach ($old['pins']['media'] as $id => $sha) {
                $q = $db->prepare('SELECT file, bytes FROM academy_catalog_media WHERE id = ? AND sha256 = ?');
                $q->execute([$id, $sha]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                $path = $row === false ? '' : academyCatalogMediaDirectory() . '/' . $row['file'];
                if ($path === '' || !is_file($path) || filesize($path) !== (int) $row['bytes']) $errors[] = "الملف {$id} مفقود.";
            }
            if ($errors !== []) throw new InvalidArgumentException('لا يمكن الرجوع: ' . implode(' ', array_slice($errors, 0, 8)));
            $new = academyCatalogStore($db, academyActor($user), $old['outline'], $old['pins'], $version);
            academyCatalogGuard($db, $legacy, $live, $old['outline']);
            academyCatalogEvent($db, (string) $new, 'rolled_back', academyActor($user), 'to ' . $version);
            return 'عاد المنهج إلى النسخة ' . $version . ' (نُشرت كنسخة ' . $new . '). مسوداتك كما هي.';
        }));
}

// ---------- Reading and exams ----------

/** The outline a compatible reader gets. No version published (or withdrawn) is an explicit empty answer, not an error. */
function academyCatalogProjection(PDO $db): array
{
    $live = academyCatalogReady($db) ? academyCatalogLive($db) : null;
    $outline = $live['outline'] ?? ['schema' => ACADEMY_CATALOG_SCHEMA, 'minReader' => ACADEMY_CATALOG_READER, 'core' => academyCatalogCoreDefault(), 'attached' => [], 'levels' => [], 'certificate' => null];
    // Maps stay maps in JSON even when they are empty.
    $outline['attached'] = (object) $outline['attached'];
    foreach (['levels', 'subjects'] as $map) $outline['core'][$map] = (object) $outline['core'][$map];
    return ['version' => $live['version'] ?? 0] + $outline;
}

function academyCatalogLessonFor(PDO $db, string $id): ?array
{
    $live = academyCatalogReady($db) && academyCatalogIdValid($id, 'lesson') ? academyCatalogLive($db) : null;
    return $live === null ? null : academyCatalogContent($db, $live, $id);
}

/** Starts an attempt on the published version. The signed id names that version, so grading always uses it. */
function academyCatalogExamStart(PDO $db, string $exam, ?int $now = null): array
{
    $now ??= time();
    if (!academyCatalogIdValid($exam, 'exam')) throw new AcademyExamError('EXAM_NOT_FOUND', 'Unknown exam id');
    $live = academyCatalogLive($db);
    $body = $live === null ? null : academyCatalogContent($db, $live, $exam);
    if ($body === null) throw new AcademyExamError('EXAM_NOT_PUBLISHED', 'This exam is not published');
    $head = implode('.', ['c1', $exam, $live['version'], $now, bin2hex(random_bytes(8))]);
    $questions = array_map(static function (array $q): array {
        $public = academyCatalogPublicQuestion($q['id'], $q, false);
        if ($q['type'] !== 'true_false') shuffle($public['options']);
        if ($q['type'] === 'ordering' && count($public['options']) > 1 && implode(',', array_column($public['options'], 'id')) === $q['answer']) $public['options'] = array_reverse($public['options']);   // never shown already solved
        if (isset($public['matches'])) shuffle($public['matches']);
        return $public;
    }, $body['questions']);
    if ($body['shuffle']) shuffle($questions);
    return ['examId' => $exam, 'version' => $live['version'], 'attemptId' => $head . '.' . substr(hash_hmac('sha256', $head, academyExamSecret($db)), 0, 32), 'startedAt' => $now,
        'expiresAt' => $now + ($body['durationMinutes'] > 0 ? $body['durationMinutes'] * 60 : ACADEMY_EXAM_ATTEMPT_TTL), 'questionCount' => count($questions), 'passMark' => $body['passMark'], 'questions' => $questions];
}

/** @param list<array{id: string, answer: mixed}> $answers */
function academyCatalogExamGrade(PDO $db, string $attempt, array $answers, ?int $now = null): array
{
    $now ??= time();
    $parts = explode('.', $attempt);
    if (strlen($attempt) > 160 || count($parts) !== 6 || $parts[0] !== 'c1' || !ctype_digit($parts[2]) || !ctype_digit($parts[3])) throw new AcademyExamError('ATTEMPT_NOT_FOUND', 'Unknown attempt');
    $mac = array_pop($parts);
    if (!hash_equals(substr(hash_hmac('sha256', implode('.', $parts), academyExamSecret($db)), 0, 32), $mac)) throw new AcademyExamError('ATTEMPT_NOT_FOUND', 'Unknown attempt');
    if (count($answers) > ACADEMY_CATALOG_EXAM_QUESTIONS) throw new AcademyExamError('INVALID_ANSWER', 'Too many answers');
    [, $exam, $version, $started] = [$parts[0], $parts[1], (int) $parts[2], (int) $parts[3]];
    $sha = hash('sha256', academyCanonical(array_map(static fn (mixed $a): array => is_array($a) ? ['id' => $a['id'] ?? null, 'answer' => $a['answer'] ?? null] : [], $answers)));
    return academyTx($db, static function () use ($db, $attempt, $answers, $now, $exam, $version, $started, $sha): array {
        $q = $db->prepare('SELECT answers_sha256, result FROM academy_catalog_attempts WHERE attempt_id = ?');
        $q->execute([$attempt]);
        if (($stored = $q->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!hash_equals($stored['answers_sha256'], $sha)) throw new AcademyExamError('ATTEMPT_ALREADY_SUBMITTED', 'This attempt was already submitted with other answers');
            return json_decode((string) $stored['result'], true) + ['replayed' => true];
        }
        $pinned = academyCatalogVersion($db, $version);
        $body = $pinned === null ? null : academyCatalogContent($db, $pinned, $exam);
        if ($body === null) throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', 'The version of this attempt is not stored');
        $limit = $body['durationMinutes'] > 0 ? $body['durationMinutes'] * 60 + ACADEMY_CATALOG_GRACE_SECONDS : ACADEMY_EXAM_ATTEMPT_TTL;
        if ($now - $started > $limit) throw new AcademyExamError('ATTEMPT_EXPIRED', 'The time of this attempt is over; start a new one');
        $byId = array_column($body['questions'], null, 'id');
        if (count($answers) !== count($byId)) throw new AcademyExamError('INVALID_ANSWER', 'An attempt must contain exactly ' . count($byId) . ' questions');
        $score = 0;
        $review = $seen = [];
        foreach ($answers as $entry) {
            $id = is_array($entry) ? (string) ($entry['id'] ?? '') : '';
            if (!isset($byId[$id]) || isset($seen[$id])) throw new AcademyExamError('INVALID_QUESTION', 'Invalid or repeated question in the attempt');
            $seen[$id] = true;
            $raw = $entry['answer'] ?? null;
            $blank = $raw === null || $raw === '' || $raw === [];
            // The same normal form and the same comparison as every other exam (academy-exam-runtime.php).
            $given = $blank ? null : academyExamNormalizeAnswer($byId[$id], $raw);
            if (!$blank && $given === null) throw new AcademyExamError('INVALID_ANSWER', 'The answer to ' . $id . ' does not fit its question');
            $key = academyExamNormalizeAnswer($byId[$id], $byId[$id]['answer']);
            $correct = $given !== null && $given === $key;
            $score += $correct ? 1 : 0;
            $review[] = ['id' => $id, 'given' => $given, 'correct' => $correct, 'answer' => $key, 'feedback' => $byId[$id]['explanation'], 'reference' => $byId[$id]['reference']];
        }
        $result = ['examId' => $exam, 'version' => $version, 'attemptId' => $attempt, 'score' => $score, 'total' => count($byId), 'passMark' => $body['passMark'],
            'percent' => round(100 * $score / count($byId), 1), 'passed' => $score >= $body['passMark']];
        if ($body['review'] === 'score' && !$result['passed']) $review = array_map(static fn (array $r): array => ['answer' => null, 'feedback' => null, 'reference' => ''] + $r, $review);
        $result['review'] = $review;
        $db->prepare('INSERT INTO academy_catalog_attempts(attempt_id, exam_id, version, answers_sha256, result, submitted_at) VALUES (?,?,?,?,?,?)')
            ->execute([$attempt, $exam, $version, $sha, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $now]);
        return $result + ['replayed' => false];
    });
}

const ACADEMY_CATALOG_GRACE_SECONDS = 300;
const ACADEMY_CATALOG_FEEDS = ['academy-catalog', 'academy-catalog-lesson', 'academy-catalog-exam', 'academy-catalog-grade'];

/** ?feed=academy-catalog&reader=1 | academy-catalog-lesson&id=… | academy-catalog-exam&exam=… | POST academy-catalog-grade */
function serveAcademyCatalog(PDO $db, string $feed, array $query, string $method, ?string $ifNoneMatch, ?string $postBody): never
{
    academyMigrate($db);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    $post = $feed === 'academy-catalog-grade';
    if (!in_array($method, $post ? ['POST'] : ['GET', 'HEAD'], true)) {
        header('Allow: ' . ($post ? 'POST' : 'GET, HEAD'));
        http_response_code(405);
        exit;
    }
    $exam = $post || $feed === 'academy-catalog-exam';
    if ($exam) {
        header('Cache-Control: no-store');
        $wait = academyRateHit($db, $feed, (string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
        if ($wait > 0) { header('Retry-After: ' . $wait); academyFeedRefuse('RATE_LIMITED', 'Too many exam requests; try again later'); }
    }
    try {
        $reader = $query['reader'] ?? '1';
        if (!is_string($reader) || !ctype_digit($reader) || strlen($reader) > 4) academyFeedRefuse('BAD_REQUEST', 'Unknown reader');
        if ((int) $reader < ACADEMY_CATALOG_READER) academyFeedRefuse('READER_TOO_OLD', 'This app version cannot read the catalog', 409);
        $id = static fn (string $name): string => is_string($query[$name] ?? null) ? $query[$name] : '';
        if ($feed === 'academy-catalog') {
            $body = libraryV2Json(academyCatalogProjection($db));
        } elseif ($feed === 'academy-catalog-lesson') {
            $lesson = academyCatalogLessonFor($db, $id('id'));
            if ($lesson === null) { http_response_code(404); echo '{"error":"Lesson not published","code":"LESSON_NOT_PUBLISHED"}'; exit; }
            $body = libraryV2Json($lesson);
        } elseif ($feed === 'academy-catalog-exam') {
            $body = libraryV2Json(academyCatalogExamStart($db, $id('exam')));
        } else {
            if ($postBody === null || strlen($postBody) > 65536) academyFeedRefuse('PAYLOAD_TOO_LARGE', 'The attempt is too large');
            $input = json_decode($postBody, true, 8);
            if (!is_array($input) || !is_array($input['answers'] ?? null) || !is_string($input['attemptId'] ?? null)) academyFeedRefuse('BAD_REQUEST', 'The attempt is not readable');
            $body = libraryV2Json(academyCatalogExamGrade($db, $input['attemptId'], array_values($input['answers'])));
        }
    } catch (AcademyExamError $error) {
        academyFeedRefuse($error->errorCode, $error->getMessage());
    } catch (Throwable $error) {
        error_log('academy catalog feed: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        academyFeedRefuse('SERVER_ERROR', 'The request could not be completed');
    }
    if (!$exam) {
        $tag = '"' . hash('sha256', $body) . '"';
        header('ETag: ' . $tag);
        if (trim((string) $ifNoneMatch) === $tag) { http_response_code(304); exit; }
    }
    if ($method !== 'HEAD') echo $body;
    exit;
}
