<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/academy-feed-v3.php';
require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/academy-progression.php';

/*
 * M4-01 / REQ-044: a versioned curriculum graph with optional units.
 *
 * What exists today is a fixed shape: three levels, ten subjects (tracks), lessons ordered inside a track. The
 * required path (which lesson opens which, what clears a track) is computed in the app from the published lessons
 * (apps/mobile/lib/features/academy/domain/academy_path.dart). Anything published in a track therefore becomes
 * required for every installed app, so a new lesson cannot simply be "optional".
 *
 * This module adds the missing layer without touching that path:
 *  - The core graph is derived, read only, from the published lessons exactly as the legacy feeds serve them.
 *  - An optional unit is a named group of NEW lessons (ids numbered 100 and above, never published through the
 *    legacy lesson path) pinned to an immutable revision each. It never gates anything.
 *  - A curriculum version is the full set of optional units. One draft at a time, one published version at a time.
 *  - Publishing a version changes only the additive projection below. The legacy projections (manifest, outline,
 *    track pages, exam blueprints) are fingerprinted before and after, and the change is refused if they differ.
 *  - Nothing is public here: the projection has no route, feed or sitemap entry. A reader that understands units
 *    is a later, separate release (M4 delivers server semantics first; "new semantics wait for compatible builds").
 */

const ACADEMY_CURRICULUM_SCHEMA = 1;
const ACADEMY_UNIT_KEY_PATTERN = '/^[a-z0-9][a-z0-9-]{2,39}$/D';
const ACADEMY_UNIT_MIN_NUMBER = 100;
const ACADEMY_UNIT_MAX_LESSONS = 30;
const ACADEMY_UNIT_MAX_PER_VERSION = 40;
const ACADEMY_CURRICULUM_DOMAIN = 'academy.curriculum';

/** @return array<string, array<string, list<array{id:string,revision:int}>>> published lessons by level then track, in legacy order */
function academyCurriculumCore(PDO $db): array
{
    $core = [];
    foreach (academyV3Tracks($db) as $row) {
        $level = (string) $row['level'];
        $track = (string) $row['track'];
        foreach (academyV3TrackItems($db, $level, $track) as $item) {
            $core[$level][$track][] = ['id' => (string) $item['id'], 'revision' => (int) $item['published_revision']];
        }
    }
    ksort($core);
    foreach ($core as &$tracks) ksort($tracks);
    return $core;
}

function academyCurriculumCoreHash(PDO $db): string
{
    return hash('sha256', m4PreviewCanonical(academyCurriculumCore($db)));
}

/**
 * One hash over everything an installed app reads today: the version, the manifest, the outline, every track page
 * and the published exam question set. If this does not move, no installed app can tell anything happened.
 */
function academyCurriculumLegacyFingerprint(PDO $db): string
{
    $parts = ['version' => academyFeedVersion($db), 'outline' => academyV3Outline($db), 'tracks' => [], 'questions' => []];
    foreach (academyV3Tracks($db) as $row) {
        $level = (string) $row['level'];
        $track = (string) $row['track'];
        $pages = (int) ceil(((int) $row['n']) / ACADEMY_V3_PAGE_MAX);
        for ($page = 0; $page < max(1, $pages); $page++) {
            $parts['tracks'][$level . '-' . $track . '#' . $page] = academyV3Track($db, $level, $track, $page, ACADEMY_V3_PAGE_MAX);
        }
    }
    $parts['questions'] = $db->query("SELECT id, published_revision FROM academy_items WHERE kind = 'question' AND published_revision IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    return hash('sha256', m4PreviewCanonical($parts));
}

function academyCurriculumCanonicalUnit(array $unit): array
{
    $lessons = [];
    foreach ((array) ($unit['lessons'] ?? []) as $lesson) {
        $lessons[] = ['id' => (string) ($lesson['id'] ?? ''), 'revision' => (int) ($lesson['revision'] ?? 0), 'hash' => (string) ($lesson['hash'] ?? '')];
    }
    $requires = array_values(array_unique(array_map('strval', (array) ($unit['requires'] ?? []))));
    sort($requires);
    $title = (array) ($unit['title'] ?? []);
    return [
        'key' => (string) ($unit['key'] ?? ''),
        'level' => (string) ($unit['level'] ?? ''),
        'track' => (string) ($unit['track'] ?? ''),
        'optional' => true,
        'title' => ['ar' => trim((string) ($title['ar'] ?? '')), 'en' => trim((string) ($title['en'] ?? ''))],
        'after' => isset($unit['after']) && $unit['after'] !== '' ? (string) $unit['after'] : null,
        'requires' => $requires,
        'lessons' => $lessons,
    ];
}

/** Units in a stable order so the same set always hashes the same. */
function academyCurriculumNormalize(array $units): array
{
    $out = array_map('academyCurriculumCanonicalUnit', array_values($units));
    usort($out, static fn (array $a, array $b): int => [$a['level'], $a['track'], $a['key']] <=> [$b['level'], $b['track'], $b['key']]);
    return $out;
}

function academyCurriculumUnitsHash(array $units): string
{
    return hash('sha256', m4PreviewCanonical(academyCurriculumNormalize($units)));
}

/**
 * Every reason this set of units cannot be published. An empty list means structurally sound; it does not mean
 * the content is reviewed (that stays a human decision in the editor).
 *
 * @return list<string>
 */
function academyCurriculumErrors(PDO $db, array $units): array
{
    $errors = [];
    $units = academyCurriculumNormalize($units);
    if (count($units) > ACADEMY_UNIT_MAX_PER_VERSION) $errors[] = 'Too many optional units in one version.';
    $core = academyCurriculumCore($db);
    $coreIds = [];
    foreach ($core as $tracks) foreach ($tracks as $lessons) foreach ($lessons as $lesson) $coreIds[$lesson['id']] = true;
    $keys = [];
    $seenLessons = [];
    foreach ($units as $unit) {
        $key = $unit['key'];
        $where = $key === '' ? 'unit' : "unit {$key}";
        if (preg_match(ACADEMY_UNIT_KEY_PATTERN, $key) !== 1) {
            $errors[] = "{$where}: the key must be 3-40 lowercase letters, digits or dashes.";
            continue;
        }
        if (isset($keys[$key])) $errors[] = "{$where}: duplicate unit key.";
        $keys[$key] = true;
        if (!isset(ACADEMY_LEVELS[$unit['level']]) || !in_array($unit['track'], ACADEMY_SUBJECTS, true)) {
            $errors[] = "{$where}: unknown level or subject.";
            continue;
        }
        if ($unit['title']['ar'] === '' || $unit['title']['en'] === '') $errors[] = "{$where}: the title is needed in Arabic and English.";
        if (mb_strlen($unit['title']['ar']) > 120 || mb_strlen($unit['title']['en']) > 120) $errors[] = "{$where}: the title is too long.";
        if ($unit['lessons'] === []) $errors[] = "{$where}: a unit needs at least one lesson.";
        if (count($unit['lessons']) > ACADEMY_UNIT_MAX_LESSONS) $errors[] = "{$where}: too many lessons.";
        if ($unit['after'] !== null) {
            $trackIds = array_column($core[$unit['level']][$unit['track']] ?? [], 'id');
            if (!in_array($unit['after'], $trackIds, true)) $errors[] = "{$where}: the lesson it follows is not a published lesson of {$unit['level']}-{$unit['track']}.";
        }
        foreach ($unit['lessons'] as $lesson) {
            $id = $lesson['id'];
            if (!academyIdValid('lesson', $id)) {
                $errors[] = "{$where}: {$id} is not a lesson id.";
                continue;
            }
            [$level, $track, $number] = academyParts($id);
            if ($level !== $unit['level'] || $track !== $unit['track']) $errors[] = "{$where}: {$id} is not in {$unit['level']}-{$unit['track']}.";
            if ($number === null || $number < ACADEMY_UNIT_MIN_NUMBER) $errors[] = "{$where}: {$id} must be numbered " . ACADEMY_UNIT_MIN_NUMBER . ' or higher so it cannot clash with the existing lessons.';
            if (isset($seenLessons[$id])) $errors[] = "{$where}: {$id} is already in unit {$seenLessons[$id]}.";
            $seenLessons[$id] = $key;
            if (isset($coreIds[$id])) {
                $errors[] = "{$where}: {$id} is already part of the required path.";
                continue;
            }
            $item = academyItem($db, 'lesson', $id);
            if ($item === null) {
                $errors[] = "{$where}: lesson {$id} does not exist (import or create it as a draft first).";
                continue;
            }
            if ($item['published_revision'] !== null) {
                $errors[] = "{$where}: {$id} is already published the legacy way, which would make it required.";
                continue;
            }
            if ($lesson['revision'] < 1 || academyRevisionBody($db, 'lesson', $id, $lesson['revision']) === null) {
                $errors[] = "{$where}: {$id} is not pinned to an existing revision.";
                continue;
            }
            $stored = $db->prepare('SELECT content_hash FROM academy_revisions WHERE kind = ? AND id = ? AND revision = ?');
            $stored->execute(['lesson', $id, $lesson['revision']]);
            if (!hash_equals((string) $stored->fetchColumn(), $lesson['hash'])) $errors[] = "{$where}: {$id} revision {$lesson['revision']} does not match its pinned hash.";
            $problems = academyTechnicalProblems($db, 'lesson', $id);
            if ($problems !== []) $errors[] = "{$where}: {$id} cannot work as it is: " . implode('; ', array_slice($problems, 0, 3));
        }
    }
    // Prerequisites between units of the same subject: known keys only, no cycles.
    $byKey = array_column($units, null, 'key');
    foreach ($units as $unit) {
        foreach ($unit['requires'] as $need) {
            if (!isset($byKey[$need])) $errors[] = "unit {$unit['key']}: requires {$need}, which is not in this version.";
            elseif ($byKey[$need]['level'] !== $unit['level'] || $byKey[$need]['track'] !== $unit['track']) $errors[] = "unit {$unit['key']}: requires {$need} from another subject.";
            elseif ($need === $unit['key']) $errors[] = "unit {$unit['key']}: requires itself.";
        }
    }
    $graph = [];
    foreach ($units as $unit) $graph[$unit['key']] = $unit['requires'];
    $cycle = academyPrerequisiteCycle($graph);
    if ($cycle !== null && count($cycle) > 2) $errors[] = 'prerequisite cycle through unit ' . $cycle[0] . ': ' . academyPrerequisiteCycleText($cycle) . '.';
    // A key keeps its level and subject for good.
    if (academyCurriculumTablesExist($db)) {
        $stmt = $db->prepare('SELECT level, track FROM academy_unit_keys WHERE unit_key = ?');
        foreach ($units as $unit) {
            $stmt->execute([$unit['key']]);
            $known = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($known && ($known['level'] !== $unit['level'] || $known['track'] !== $unit['track'])) $errors[] = "unit {$unit['key']}: this key already belongs to {$known['level']}-{$known['track']} and is never reused.";
        }
    }
    return array_values(array_unique($errors));
}

function academyCurriculumEvent(PDO $db, int $version, string $event, string $actor, string $detail = ''): void
{
    $db->prepare('INSERT INTO academy_curriculum_events(version, event, actor, detail, at) VALUES (?,?,?,?,?)')
        ->execute([$version, $event, $actor, mb_substr($detail, 0, 1000), time()]);
}

function academyCurriculumVersionRow(PDO $db, int $version): ?array
{
    $stmt = $db->prepare('SELECT * FROM academy_curriculum_versions WHERE version = ?');
    $stmt->execute([$version]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function academyCurriculumUnits(array $row): array
{
    return academyCurriculumNormalize((array) json_decode((string) $row['units'], true));
}

function academyCurriculumPublished(PDO $db): ?array
{
    $row = $db->query("SELECT * FROM academy_curriculum_versions WHERE status = 'published'")->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function academyCurriculumDraft(PDO $db): ?array
{
    $row = $db->query("SELECT * FROM academy_curriculum_versions WHERE status = 'draft'")->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Starts the one open draft from what is published now (or empty). Nothing live changes. */
function academyCurriculumOpenDraft(PDO $db, array $user): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user): array {
        $open = academyCurriculumDraft($db);
        if ($open !== null) return $open;
        $published = academyCurriculumPublished($db);
        $units = $published === null ? [] : academyCurriculumUnits($published);
        $actor = academyActor($user);
        $now = time();
        $db->prepare("INSERT INTO academy_curriculum_versions(status, units, units_hash, base_hash, revision, note, created_by, created_at, updated_by, updated_at)
            VALUES ('draft', ?, ?, ?, 1, '', ?, ?, ?, ?)")
            ->execute([m4PreviewCanonical($units), academyCurriculumUnitsHash($units), academyCurriculumCoreHash($db), $actor, $now, $actor, $now]);
        $version = (int) $db->lastInsertId();
        academyCurriculumEvent($db, $version, 'draft_opened', $actor, $published === null ? 'from nothing' : 'from version ' . $published['version']);
        return academyCurriculumVersionRow($db, $version);
    });
}

/**
 * Adds or replaces one optional unit in the open draft. [$input] carries key, level, track, title, after,
 * requires and the lesson ids; revisions and hashes are pinned here from the current stored revisions, never
 * taken from the request. [$baseRevision] is the draft revision the owner was looking at: a concurrent edit
 * makes this one fail instead of overwriting it.
 */
function academyCurriculumSaveUnit(PDO $db, array $user, int $version, int $baseRevision, array $input): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $version, $baseRevision, $input): array {
        $row = academyCurriculumVersionRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('There is no open draft with this number.');
        if ((int) $row['revision'] !== $baseRevision) throw new RuntimeException('The draft changed while you were editing (revision ' . $row['revision'] . '). Reload and apply your change again.');
        $lessons = [];
        foreach ((array) ($input['lessons'] ?? []) as $id) {
            $id = trim((string) $id);
            $item = academyIdValid('lesson', $id) ? academyItem($db, 'lesson', $id) : null;
            $lessons[] = ['id' => $id, 'revision' => $item === null ? 0 : (int) $item['revision'], 'hash' => $item === null ? '' : (string) $item['content_hash']];
        }
        $unit = academyCurriculumCanonicalUnit(['key' => $input['key'] ?? '', 'level' => $input['level'] ?? '', 'track' => $input['track'] ?? '',
            'title' => $input['title'] ?? [], 'after' => $input['after'] ?? null, 'requires' => $input['requires'] ?? [], 'lessons' => $lessons]);
        $units = array_values(array_filter(academyCurriculumUnits($row), static fn (array $u): bool => $u['key'] !== $unit['key']));
        $units[] = $unit;
        $errors = academyCurriculumErrors($db, $units);
        // Errors about this unit stop the save; problems elsewhere in the draft were already visible and do not.
        $mine = array_values(array_filter($errors, static fn (string $e): bool => str_contains($e, $unit['key']) || str_starts_with($e, 'Too many')));
        if ($mine !== []) throw new InvalidArgumentException(implode(' ', $mine));
        $units = academyCurriculumNormalize($units);
        $actor = academyActor($user);
        $db->prepare('UPDATE academy_curriculum_versions SET units = ?, units_hash = ?, base_hash = ?, revision = revision + 1, updated_by = ?, updated_at = ? WHERE version = ? AND revision = ?')
            ->execute([m4PreviewCanonical($units), academyCurriculumUnitsHash($units), academyCurriculumCoreHash($db), $actor, time(), $version, $baseRevision]);
        $db->prepare('INSERT OR IGNORE INTO academy_unit_keys(unit_key, level, track, first_version, created_at) VALUES (?,?,?,?,?)')
            ->execute([$unit['key'], $unit['level'], $unit['track'], $version, time()]);
        academyCurriculumEvent($db, $version, 'unit_saved', $actor, $unit['key']);
        return academyCurriculumVersionRow($db, $version);
    });
}

function academyCurriculumRemoveUnit(PDO $db, array $user, int $version, int $baseRevision, string $key): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $version, $baseRevision, $key): array {
        $row = academyCurriculumVersionRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('There is no open draft with this number.');
        if ((int) $row['revision'] !== $baseRevision) throw new RuntimeException('The draft changed while you were editing (revision ' . $row['revision'] . '). Reload and apply your change again.');
        $before = academyCurriculumUnits($row);
        $units = array_values(array_filter($before, static fn (array $u): bool => $u['key'] !== $key));
        if (count($units) === count($before)) throw new InvalidArgumentException('That unit is not in the draft.');
        foreach ($units as $unit) if (in_array($key, $unit['requires'], true)) throw new InvalidArgumentException("Unit {$unit['key']} requires {$key}. Remove or change it first.");
        $actor = academyActor($user);
        $db->prepare('UPDATE academy_curriculum_versions SET units = ?, units_hash = ?, revision = revision + 1, updated_by = ?, updated_at = ? WHERE version = ? AND revision = ?')
            ->execute([m4PreviewCanonical($units), academyCurriculumUnitsHash($units), $actor, time(), $version, $baseRevision]);
        academyCurriculumEvent($db, $version, 'unit_removed', $actor, $key);
        return academyCurriculumVersionRow($db, $version);
    });
}

/**
 * Throws the draft away. Lessons stay as drafts; nothing live existed to change. [$baseRevision] is the revision the window
 * was looking at: a window holding an older revision cannot throw away edits made since. The version number is the draft's
 * permanent identity (autoincrement, never reused), and every unused confirmation for it dies with it.
 */
function academyCurriculumDiscard(PDO $db, array $user, int $version, int $baseRevision): void
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    academyTx($db, function () use ($db, $user, $version, $baseRevision): void {
        $row = academyCurriculumVersionRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('There is no open draft with this number.');
        if ((int) $row['revision'] !== $baseRevision) throw new RuntimeException('The draft changed while you were looking at it (revision ' . $row['revision'] . '). Reload; nothing was discarded.');
        m4PreviewRevokeSubject($db, ACADEMY_CURRICULUM_DOMAIN, (string) $version);
        $db->prepare("UPDATE academy_curriculum_versions SET status = 'archived', updated_by = ?, updated_at = ? WHERE version = ?")->execute([academyActor($user), time(), $version]);
        academyCurriculumEvent($db, $version, 'draft_discarded', academyActor($user));
    });
}

/** What a compatible reader would receive. Lesson bodies are not included: ids, pinned revisions and hashes only. */
function academyCurriculumProjection(array $units, int $version): array
{
    $units = academyCurriculumNormalize($units);
    return [
        'schema' => ACADEMY_CURRICULUM_SCHEMA,
        'version' => $version,
        'unitsHash' => academyCurriculumUnitsHash($units),
        'units' => $units,
    ];
}

/** Before/after of the draft against what is live: units added, removed or changed, and the legacy facts that must not move. */
function academyCurriculumDiff(PDO $db, int $version): array
{
    $row = academyCurriculumVersionRow($db, $version) ?? throw new InvalidArgumentException('Unknown curriculum version.');
    $live = academyCurriculumPublished($db);
    $liveUnits = $live === null ? [] : array_column(academyCurriculumUnits($live), null, 'key');
    $next = array_column(academyCurriculumUnits($row), null, 'key');
    $added = $removed = $changed = [];
    foreach ($next as $key => $unit) {
        if (!isset($liveUnits[$key])) $added[] = $key;
        elseif (m4PreviewCanonical($liveUnits[$key]) !== m4PreviewCanonical($unit)) $changed[] = $key;
    }
    foreach ($liveUnits as $key => $_) if (!isset($next[$key])) $removed[] = $key;
    $lessons = [];
    foreach ($next as $unit) foreach ($unit['lessons'] as $lesson) $lessons[] = $lesson['id'];
    return [
        'version' => $version, 'liveVersion' => $live === null ? null : (int) $live['version'],
        'added' => $added, 'removed' => $removed, 'changed' => $changed,
        'unitCount' => count($next), 'lessonCount' => count($lessons),
        'excludedReaders' => ['every installed reader before the curriculum release (they never receive units, by design)'],
        'dependencies' => ['lessons' => $lessons],
    ];
}

/**
 * Synthetic learners. The required path of the app is computed from the published lessons only; this models it with
 * the ids the server publishes, for a brand-new learner and for one who is part way through. Real progress is never read.
 */
function academyCurriculumLearners(array $core): array
{
    $ordered = [];
    foreach ($core as $level => $tracks) foreach ($tracks as $track => $lessons) foreach ($lessons as $lesson) $ordered[] = $lesson['id'];
    $half = array_slice($ordered, 0, intdiv(count($ordered), 2));
    $learners = ['new' => [], 'advanced' => $half];
    $result = [];
    foreach ($learners as $name => $completed) {
        $next = null;
        foreach ($ordered as $id) if (!in_array($id, $completed, true)) { $next = $id; break; }
        $result[$name] = ['completed' => array_values($completed), 'requiredLessons' => $ordered, 'nextRequired' => $next];
    }
    return $result;
}

/**
 * Applies the version to a scratch copy of the decision (inside a transaction that is always rolled back) and
 * reports what changed for installed apps and for the optional layer. Publishing and withdrawing are simulated;
 * nothing is written.
 */
function academyCurriculumSimulate(PDO $db, int $version): array
{
    $row = academyCurriculumVersionRow($db, $version) ?? throw new InvalidArgumentException('Unknown curriculum version.');
    $units = academyCurriculumUnits($row);
    $errors = academyCurriculumErrors($db, $units);
    $coreBefore = academyCurriculumCore($db);
    $legacyBefore = academyCurriculumLegacyFingerprint($db);
    $learnersBefore = academyCurriculumLearners($coreBefore);
    $report = academyTx($db, function () use ($db, $version, $units, $legacyBefore, $coreBefore, $learnersBefore): never {
        $live = academyCurriculumPublished($db);
        if ($live !== null) $db->prepare("UPDATE academy_curriculum_versions SET status = 'archived' WHERE version = ?")->execute([$live['version']]);
        $db->prepare("UPDATE academy_curriculum_versions SET status = 'published' WHERE version = ?")->execute([$version]);
        $coreAfter = academyCurriculumCore($db);
        $legacyAfterPublish = academyCurriculumLegacyFingerprint($db);
        $projection = academyCurriculumProjection($units, $version);
        $reserved = academyCurriculumReservedLessons($db);
        $overlap = array_values(array_filter(array_keys($reserved), static function (string $id) use ($coreAfter): bool {
            foreach ($coreAfter as $tracks) foreach ($tracks as $lessons) foreach ($lessons as $lesson) if ($lesson['id'] === $id) return true;
            return false;
        }));
        $db->prepare("UPDATE academy_curriculum_versions SET status = 'archived' WHERE version = ?")->execute([$version]);
        $legacyAfterWithdraw = academyCurriculumLegacyFingerprint($db);
        throw new AcademyRollback([
            'legacyUnchangedByPublish' => hash_equals($legacyBefore, $legacyAfterPublish),
            'legacyUnchangedByWithdraw' => hash_equals($legacyBefore, $legacyAfterWithdraw),
            'coreUnchanged' => m4PreviewCanonical($coreBefore) === m4PreviewCanonical($coreAfter),
            'unitLessonsInRequiredPath' => $overlap,
            'learnersAfter' => academyCurriculumLearners($coreAfter),
            'projection' => $projection,
        ]);
    });
    $stillDraft = academyCurriculumVersionRow($db, $version)['status'];
    $learnersIdentical = m4PreviewCanonical($learnersBefore) === m4PreviewCanonical($report['learnersAfter']);
    $optional = [];
    foreach ($units as $unit) foreach ($unit['lessons'] as $lesson) $optional[] = $lesson['id'];
    return [
        'version' => $version,
        'errors' => $errors,
        'legacyFingerprint' => $legacyBefore,
        'legacyUnchangedByPublish' => $report['legacyUnchangedByPublish'],
        'legacyUnchangedByWithdraw' => $report['legacyUnchangedByWithdraw'],
        'requiredPathUnchanged' => $report['coreUnchanged'] && $learnersIdentical && $report['unitLessonsInRequiredPath'] === [],
        'learners' => ['before' => $learnersBefore, 'after' => $report['learnersAfter'], 'identical' => $learnersIdentical],
        'optionalLessons' => $optional,
        'projection' => $report['projection'],
        'rolledBack' => $stillDraft === $row['status'] && academyCurriculumLegacyFingerprint($db) === $legacyBefore,
        'ok' => $errors === [] && $report['legacyUnchangedByPublish'] && $report['legacyUnchangedByWithdraw'] && $report['coreUnchanged'] && $learnersIdentical && $report['unitLessonsInRequiredPath'] === [],
    ];
}

/**
 * Everything the owner's confirmation is bound to (M4-PRE). Recomputed from the database at every call, so the
 * preview and the execution compare real state, never request fields.
 */
function academyCurriculumPreviewParts(PDO $db, int $version, string $action): array
{
    $row = academyCurriculumVersionRow($db, $version) ?? throw new InvalidArgumentException('Unknown curriculum version.');
    $live = academyCurriculumPublished($db);
    $units = academyCurriculumUnits($row);
    $assets = [];
    $dependencies = [];
    foreach ($units as $unit) foreach ($unit['lessons'] as $lesson) {
        $assets[] = $lesson['id'] . '@' . $lesson['revision'] . ':' . $lesson['hash'];
        $dependencies[] = $lesson['id'];
    }
    if ($action === 'withdraw') {
        // Withdrawal is bound to the live version it removes; the draft is irrelevant to it.
        $units = $live === null ? [] : academyCurriculumUnits($live);
        $assets = [];
    }
    return [
        'revision' => $action === 'withdraw' ? ($live === null ? null : (string) $live['units_hash']) : (string) $row['units_hash'] . '#' . (int) $row['revision'],
        'assets' => $assets,
        'dependencies' => ['lessons' => $dependencies, 'coreHash' => academyCurriculumCoreHash($db)],
        'liveBase' => ['version' => $live === null ? null : (int) $live['version'], 'unitsHash' => $live === null ? null : (string) $live['units_hash'], 'legacy' => academyCurriculumLegacyFingerprint($db)],
        'renderer' => m4PreviewRendererDescriptor('academy-curriculum/1') + ['projectionSchema' => ACADEMY_CURRICULUM_SCHEMA, 'legacyProtocol' => ACADEMY_V3_SCHEMA],
        'audience' => ['learners' => 'synthetic-new-and-returning', 'readers' => 'curriculum-aware-only'],
        'schedule' => null,
    ];
}

/**
 * The owner opens the preview: structure diff, simulation and a single-use confirmation. A version that fails the
 * simulation gets no token, so there is nothing to confirm.
 */
function academyCurriculumPreview(PDO $db, array $user, int $version, string $action): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($action, ['publish', 'withdraw'], true)) throw new InvalidArgumentException('Unknown action.');
    academyCurriculumVersionRow($db, $version) ?? throw new InvalidArgumentException('Unknown curriculum version.');
    if ($action === 'withdraw') {
        $live = academyCurriculumPublished($db) ?? throw new InvalidArgumentException('Nothing is published, so there is nothing to withdraw.');
        $version = (int) $live['version'];
        $simulation = ['errors' => [], 'ok' => true, 'note' => 'Withdrawing only removes the additive projection; the required path is not involved.'];
        $diff = ['removed' => array_column(academyCurriculumUnits($live), 'key'), 'liveVersion' => $version];
    } else {
        $simulation = academyCurriculumSimulate($db, $version);
        $diff = academyCurriculumDiff($db, $version);
    }
    $parts = academyCurriculumPreviewParts($db, $version, $action);
    $publication = m4PreviewPublication(ACADEMY_CURRICULUM_DOMAIN, $action, $parts);
    $confirmation = $simulation['ok'] && $publication['allowed'] ? m4PreviewIssue($db, academyActor($user), ACADEMY_CURRICULUM_DOMAIN, (string) $version, $action, $parts) : null;
    return ['action' => $action, 'version' => $version, 'diff' => $diff, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

/** Publishes the draft after re-checking, at this moment, that nothing moved since the owner confirmed. */
function academyCurriculumPublish(PDO $db, array $user, int $version, string $token): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $version, $token): array {
        $row = academyCurriculumVersionRow($db, $version);
        if ($row === null || $row['status'] !== 'draft') throw new InvalidArgumentException('Only the open draft can be published.');
        $actor = academyActor($user);
        m4PreviewConsume($db, $actor, $token, ACADEMY_CURRICULUM_DOMAIN, (string) $version, 'publish', academyCurriculumPreviewParts($db, $version, 'publish'));
        $units = academyCurriculumUnits($row);
        $errors = academyCurriculumErrors($db, $units);
        if ($errors !== []) throw new InvalidArgumentException(implode(' ', $errors));
        if (!hash_equals((string) $row['base_hash'], academyCurriculumCoreHash($db))) {
            throw new RuntimeException('The published lessons changed since this draft was written. Re-save its units and preview again.');
        }
        $before = academyCurriculumLegacyFingerprint($db);
        $live = academyCurriculumPublished($db);
        if ($live !== null) $db->prepare("UPDATE academy_curriculum_versions SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE version = ?")->execute([time(), $actor, $live['version']]);
        $db->prepare("UPDATE academy_curriculum_versions SET status = 'published', published_at = ?, published_by = ? WHERE version = ?")->execute([time(), $actor, $version]);
        if (!hash_equals($before, academyCurriculumLegacyFingerprint($db))) throw new RuntimeException('Publishing would have changed what installed apps read. Nothing was published.');
        academyCurriculumEvent($db, $version, 'published', $actor, $live === null ? '' : 'replaced ' . $live['version']);
        return ['version' => $version, 'status' => 'published', 'units' => count($units)];
    });
}

/** Withdraws the published version. The units return to being invisible; lessons and the required path are untouched. */
function academyCurriculumWithdraw(PDO $db, array $user, string $token): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $token): array {
        $live = academyCurriculumPublished($db) ?? throw new InvalidArgumentException('Nothing is published.');
        $version = (int) $live['version'];
        $actor = academyActor($user);
        m4PreviewConsume($db, $actor, $token, ACADEMY_CURRICULUM_DOMAIN, (string) $version, 'withdraw', academyCurriculumPreviewParts($db, $version, 'withdraw'));
        $before = academyCurriculumLegacyFingerprint($db);
        $db->prepare("UPDATE academy_curriculum_versions SET status = 'archived', withdrawn_at = ?, withdrawn_by = ? WHERE version = ?")->execute([time(), $actor, $version]);
        if (!hash_equals($before, academyCurriculumLegacyFingerprint($db))) throw new RuntimeException('Withdrawing would have changed what installed apps read. Nothing was withdrawn.');
        academyCurriculumEvent($db, $version, 'withdrawn', $actor);
        return ['version' => $version, 'status' => 'archived'];
    });
}

/** The additive projection a compatible reader would fetch, or null when no version is published. */
function academyCurriculumLiveProjection(PDO $db): ?array
{
    if (!academyCurriculumTablesExist($db)) return null;
    $live = academyCurriculumPublished($db);
    return $live === null ? null : academyCurriculumProjection(academyCurriculumUnits($live), (int) $live['version']);
}
