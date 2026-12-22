<?php
declare(strict_types=1);

/*
 * M4-R04-CORRECTIONS, item 4: the existing Academy publication paths (publish one record, publish selected lessons,
 * unpublish, archive, restore) go through the M4-PRE contract. Nothing here decides what is allowed: the original
 * functions in academy-review.php still do that. This file only
 *  - runs the real action inside a transaction that is always rolled back, to show the owner what it would do by id;
 *  - issues a single-use server-side confirmation bound to the content, assets, dependencies, live base, renderer,
 *    audience and schedule the owner saw; and
 *  - re-checks that binding, inside the transaction that writes, before the real action runs.
 */

require_once __DIR__ . '/m4-preview.php';
const ACADEMY_LIFECYCLE_DOMAIN = 'academy.lifecycle';
const ACADEMY_LIFECYCLE_MODES = ['publish', 'publish_lessons', 'unpublish', 'archive', 'restore'];
const ACADEMY_LIFECYCLE_PREVIEW_ACTIONS = ['academy_publish_preview', 'academy_unpublish_preview', 'academy_restore_preview', 'academy_archive_preview'];
const ACADEMY_LIFECYCLE_ACTIONS = ['academy_publish', 'academy_unpublish', 'academy_restore', 'academy_archive', 'academy_withdraw'];
/** What produced the preview. It is a server simulation of the real action; it does not claim to be the Flutter reader. */
function academyLifecycleRenderer(): array { return m4PreviewRendererDescriptor('academy-lifecycle/1'); }

/** The request in one shape, from either the admin form or the review queue. */
function academyLifecycleRequest(string $mode, array $input): array
{
    if (!in_array($mode, ACADEMY_LIFECYCLE_MODES, true)) throw new InvalidArgumentException('نوع الإجراء غير معروف.');
    $request = ['mode' => $mode, 'kind' => '', 'id' => '', 'revision' => null, 'selected' => [], 'reason' => ''];
    if ($mode === 'publish_lessons') {
        $selected = $input['selected'] ?? null;
        if (!is_array($selected) || !array_is_list($selected) || $selected === []) throw new InvalidArgumentException('اختر درسًا واحدًا على الأقل.');
        foreach ($selected as $value) {
            if (!is_string($value) || preg_match('/^((?:FND|INT|ADV)-[A-Z]{3}-\d{2,3}):([a-f0-9]{64})$/D', $value) !== 1) throw new InvalidArgumentException('اختيار الدروس غير صالح.');
        }
        if (count(array_unique($selected)) !== count($selected)) throw new InvalidArgumentException('تكرّر اختيار درس.');
        $request['selected'] = $selected;
        return $request;
    }
    $kind = (string) ($input['kind'] ?? '');
    $id = (string) ($input['id'] ?? '');
    if ($kind === '' || $id === '' || strlen($id) > 80) throw new InvalidArgumentException('اختر سجلًا صالحًا.');
    $request['kind'] = $kind;
    $request['id'] = $id;
    if ($mode === 'publish') {
        $revision = filter_var($input['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($revision === false) throw new InvalidArgumentException('رقم النسخة غير صالح.');
        $request['revision'] = $revision;
    }
    $request['reason'] = mb_substr(trim((string) ($input['reason'] ?? '')), 0, 500);
    return $request;
}

function academyLifecycleSubject(array $request): string
{
    $key = $request['mode'] === 'publish_lessons' ? $request['selected'] : [$request['kind'], $request['id']];
    sort($key);
    return $request['mode'] . ':' . substr(hash('sha256', json_encode($key, JSON_THROW_ON_ERROR)), 0, 32);
}

function academyLifecycleAction(string $mode): string
{
    return match ($mode) { 'publish', 'publish_lessons' => 'publish', 'restore' => 'rollback', default => 'withdraw' };
}

/** The real action, exactly as the owner would run it. Used for the trial and for the confirmed execution. */
function academyLifecycleApply(PDO $db, array $user, array $request): array
{
    return match ($request['mode']) {
        'publish' => academyPublish($db, $user, $request['kind'], $request['id'], (int) $request['revision']),
        'publish_lessons' => academyPublishLessons($db, $user, $request['selected']),
        'unpublish', 'restore' => academyUnpublish($db, $user, $request['kind'], $request['id'], $request['reason']),
        'archive' => academyArchive($db, $user, $request['kind'], $request['id'], $request['reason']),
    };
}

/** @return array<string, array{status: string, revision: int, hash: string}> id => what learners get from the feed */
function academyLifecyclePublishedSet(PDO $db): array
{
    $set = [];
    foreach ($db->query("SELECT kind, id, status, published_revision, content_hash FROM academy_items WHERE published_revision IS NOT NULL AND status = 'published' ORDER BY kind, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $set[$row['kind'] . ':' . $row['id']] = ['revision' => (int) $row['published_revision'], 'hash' => (string) $row['content_hash']];
    }
    return $set;
}

/** The records an action acts on: [kind, id, revision, hash, status, published revision]. */
function academyLifecycleRecords(PDO $db, array $request): array
{
    $records = [];
    $push = static function (array $row) use (&$records): void {
        $records[$row['kind'] . ':' . $row['id']] = ['kind' => (string) $row['kind'], 'id' => (string) $row['id'], 'revision' => (int) $row['revision'], 'hash' => (string) $row['content_hash'],
            'status' => (string) $row['status'], 'published' => $row['published_revision'] === null ? null : (int) $row['published_revision']];
    };
    if ($request['mode'] === 'publish_lessons') {
        foreach ($request['selected'] as $value) {
            [$lesson] = explode(':', $value, 2);
            foreach (academyPublicationBundle($db, $lesson) as $part) {
                $row = academyItem($db, $part['kind'], $part['id']);
                if ($row !== null) $push($row);
            }
        }
    } elseif ($request['mode'] === 'publish') {
        $row = academyItem($db, $request['kind'], $request['id']);
        if ($row !== null) $push($row);
    } else {
        foreach (academyLifecycleTargets($db, $request['kind'], $request['id']) as $row) $push($row);
    }
    ksort($records);
    return $records;
}

/** The lessons the records belong to (a lesson itself, or the lesson a quiz/question/activity hangs from). */
function academyLifecycleLessons(array $records): array
{
    $lessons = [];
    foreach ($records as $record) $lessons[academyLessonOfRecord($record['id']) ?? $record['id']] = true;
    $ids = array_keys($lessons);
    sort($ids);
    return $ids;
}

/** Facts that are not content: the media, variants and links a lesson serves. Missing tables read as empty. */
function academyLifecycleAssets(PDO $db, array $lessons): array
{
    $out = [];
    foreach ($lessons as $lesson) {
        $deps = [];
        foreach ([
            'SELECT id, file, sha256, bytes, status FROM academy_media WHERE lesson_id = ? ORDER BY id',
            'SELECT id, target_type, target_ref, status FROM academy_relationships WHERE from_id = ? ORDER BY id',
            'SELECT media_id, path, sha256, status FROM academy_media_variants WHERE lesson_id = ? AND is_active = 1 ORDER BY media_id',
        ] as $sql) {
            try {
                $query = $db->prepare($sql);
                $query->execute([$lesson]);
                $deps[] = $query->fetchAll(PDO::FETCH_NUM);
            } catch (Throwable) {
                $deps[] = [];
            }
        }
        $out[$lesson] = hash('sha256', json_encode($deps, JSON_THROW_ON_ERROR));
    }
    return $out;
}

/** Published curriculum units that list one of these lessons: what an unpublish would leave dangling. */
function academyLifecycleDependents(PDO $db, array $lessons): array
{
    $live = academyCurriculumPublished($db);
    if ($live === null) return [];
    $found = [];
    foreach (academyCurriculumUnits($live) as $unit) {
        foreach ($unit['lessons'] as $lesson) {
            $base = academyLessonOfRecord((string) $lesson['id']) ?? (string) $lesson['id'];
            if (in_array($base, $lessons, true)) $found[] = $unit['key'] . '/' . $lesson['id'];
        }
    }
    sort($found);
    return $found;
}

/** The M4-PRE fingerprint parts, recomputed from the live state every time they are needed. */
function academyLifecycleParts(PDO $db, array $request): array
{
    $records = academyLifecycleRecords($db, $request);
    $lessons = academyLifecycleLessons($records);
    $problems = [];
    if (in_array($request['mode'], ['publish', 'publish_lessons'], true)) {
        foreach ($records as $key => $record) $problems[$key] = academyTechnicalProblems($db, $record['kind'], $record['id']);
    }
    $liveBase = [];
    foreach ($records as $key => $record) $liveBase[$key] = [$record['status'], $record['published'], $record['hash']];
    $curriculum = academyCurriculumPublished($db);
    return [
        'revision' => hash('sha256', m4PreviewCanonical([$request, array_map(static fn (array $r): array => [$r['revision'], $r['hash']], $records)])),
        'assets' => academyLifecycleAssets($db, $lessons),
        'dependencies' => ['problems' => $problems, 'dependents' => academyLifecycleDependents($db, $lessons), 'curriculum' => $curriculum === null ? null : (string) $curriculum['units_hash']],
        'liveBase' => $liveBase,
        'renderer' => academyLifecycleRenderer(),
        'audience' => ['feed' => 'academy', 'readers' => 'all-shipped-readers', 'action' => academyLifecycleAction($request['mode'])],
        'schedule' => null,
    ];
}

/**
 * Run the real action in a transaction that is always rolled back and describe what it would do, by id.
 * Must be called outside any open transaction.
 *
 * @return array{ok: bool, errors: list<string>, before: array, after: array, changes: array, dependents: list<string>, facts: array, parts: array}
 */
function academyLifecycleSimulate(PDO $db, array $user, array $request): array
{
    academyMigrate($db);
    $errors = [];
    $before = academyLifecyclePublishedSet($db);
    $after = $before;
    $parts = null;
    $dependents = [];
    try {
        academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
        $parts = academyLifecycleParts($db, $request);
        $dependents = $parts['dependencies']['dependents'];
        $result = academyTx($db, static function () use ($db, $user, $request): never {
            $outcome = academyLifecycleApply($db, $user, $request);
            throw new AcademyRollback(['outcome' => $outcome, 'after' => academyLifecyclePublishedSet($db)]);
        });
        $after = $result['after'];
    } catch (RuntimeException | InvalidArgumentException $error) {
        $errors[] = 'لا يمكن تنفيذ هذا الإجراء: ' . $error->getMessage();
    }
    $changes = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
        $was = $before[$key] ?? null;
        $will = $after[$key] ?? null;
        if ($was === $will) continue;
        $changes[$key] = ['before' => $was, 'after' => $will, 'change' => $was === null ? 'starts_listing' : ($will === null ? 'stops_listing' : 'changes_revision')];
    }
    ksort($changes);
    $notes = $errors === [] && $changes === [] ? ['لا يغيّر هذا الإجراء ما يراه المتعلمون الآن (المنشور هو نفسه)؛ يُسجَّل فقط حالة السجل في اللوحة.'] : [];
    return ['ok' => $errors === [], 'errors' => $errors, 'notes' => $notes, 'before' => $before, 'after' => $after, 'changes' => $changes, 'dependents' => $dependents,
        'facts' => ['recordsDeleted' => false, 'learnerProgressTouchedByServer' => false, 'certificatesTouchedByServer' => false,
            'historyKept' => true, 'unpublishedBecomesDraft' => in_array($request['mode'], ['unpublish', 'restore'], true), 'archivedKeepsEverything' => $request['mode'] === 'archive'],
        'parts' => $parts ?? [], 'renderer' => academyLifecycleRenderer()];
}

/** The preview step: nothing is written to the content; a confirmation is issued only for an action that would work. */
function academyLifecyclePreview(PDO $db, array $user, array $request): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    $simulation = academyLifecycleSimulate($db, $user, $request);
    $publication = $simulation['ok'] ? m4PreviewPublication(ACADEMY_LIFECYCLE_DOMAIN, academyLifecycleAction($request['mode']), $simulation['parts']) : null;
    $confirmation = $publication !== null && $publication['allowed'] ? m4PreviewIssue($db, academyActor($user), ACADEMY_LIFECYCLE_DOMAIN, academyLifecycleSubject($request),
        academyLifecycleAction($request['mode']), $simulation['parts']) : null;
    return ['request' => $request, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

/**
 * The only way these actions reach the live feed. Inside the writing transaction the parts are recomputed from the
 * live state, the single-use confirmation is checked against them, the real action runs, and the published set must
 * equal what the preview promised, otherwise everything rolls back.
 */
function academyLifecycleConfirm(PDO $db, array $user, array $request, string $token, bool $confirmed): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!$confirmed) throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
    if (!preg_match('/^[a-f0-9]{48}$/D', $token)) {
        if ($token === '') throw new InvalidArgumentException('المعاينة مفقودة. اعرض المعاينة وأكّدها أولًا.');
        throw new InvalidArgumentException('هذه المعاينة غير معروفة. اعرض المعاينة من جديد.');
    }
    academyMigrate($db);
    // The promise is recomputed now, outside the write, from the real action (and rolled back).
    $simulation = academyLifecycleSimulate($db, $user, $request);
    if (!$simulation['ok']) throw new InvalidArgumentException(implode(' ', $simulation['errors']));
    return academyTx($db, function () use ($db, $user, $request, $token, $simulation): array {
        $parts = academyLifecycleParts($db, $request);
        m4PreviewConsume($db, academyActor($user), $token, ACADEMY_LIFECYCLE_DOMAIN, academyLifecycleSubject($request), academyLifecycleAction($request['mode']), $parts);
        $outcome = academyLifecycleApply($db, $user, $request);
        if (academyLifecyclePublishedSet($db) !== $simulation['after']) {
            throw new RuntimeException('لم تتحقق النتيجة المعلنة داخل المعاينة فأُلغي التغيير كله ولم يتغير شيء.');
        }
        return ['outcome' => $outcome, 'changes' => $simulation['changes']];
    });
}

function academyLifecycleCancel(PDO $db, array $user, string $token): bool
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return m4PreviewRevoke($db, academyActor($user), $token);
}
