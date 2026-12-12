<?php
declare(strict_types=1);

/*
 * Ramadan V2 package: a dry run only. It reads the owner's staging package,
 * builds the journey definition the engine would hold, and reports what still
 * stands before any import. It writes nothing, imports nothing and publishes
 * nothing. Session text is carried as the package holds it and never written
 * here; the report itself holds ids, counts and hashes only.
 */

require_once __DIR__ . '/journeys-model.php';

const RV2_JOURNEY_ID = 'ramadan-v2';
const RV2_PACKAGE_ID = 'madar-ramadan-v2';
const RV2_MAX_BYTES = 20 * 1024 * 1024;
const RV2_FILES = ['sessions', 'relationships', 'content-catalog', 'editorial-decisions'];
const RV2_SESSION_PATTERN = '/^RAM-(BEF|DAY|AFT)-\d{2}$/D';
const RV2_LOOKUP_PATTERN = '/^RAM-HLOOK-\d{2}$/D';
/** Where each phase sits in the year: before counts back from Ramadan, after counts from Eid. */
const RV2_PHASES = ['before' => ['prefix' => 'BEF', 'days' => 60], 'during' => ['prefix' => 'DAY', 'days' => 30],
    'after' => ['prefix' => 'AFT', 'days' => 7]];
/** Package conditions the engine can express, and how. */
const RV2_CONDITIONS = [
    'ramadan_length_is_30' => 'month-has-30-days',
    'confirmed_eid_al_fitr' => 'eid-date',
    'confirmed_eid_al_fitr_plus_day_index_minus_one' => 'eid-date',
];
/**
 * The owner's decisions on 2026-12-11. Eid comes straight after Ramadan, so
 * the after-Eid days open on the expected date with no confirmation step.
 * Where the package and the live site disagree on a record, the site wins.
 */
const RV2_DECISIONS = ['eidFollowsRamadan' => true, 'liveSiteWinsOverPackageFlags' => true];
/** Package target types and the engine reference kind for each. */
const RV2_KINDS = [
    'quran_verse' => 'quran-range', 'article' => 'article', 'fiqh_issue' => 'fiqh', 'hadith' => 'hadith',
    'hisn' => 'hisn', 'academy_lesson' => 'academy-lesson', 'academy_activity' => 'academy-activity',
    'ramadan_session' => 'journey-session',
];
/** Kinds the app does not show yet; such a block reads "not available yet". */
const RV2_APP_RENDERS = ['quran-range', 'article', 'fiqh', 'hadith', 'hisn', 'academy-lesson', 'academy-activity',
    'journey-session'];
const RV2_RELATION_TYPES = ['thematic', 'related_content', 'related_lesson', 'explanation', 'supporting_evidence'];

function rv2Json(string $raw, string $name): array
{
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($value) || array_is_list($value)) {
        throw new InvalidArgumentException("Ramadan package file $name must be a JSON object.");
    }
    return $value;
}

/**
 * Read and check the four package files. A broken envelope throws; every
 * other problem is listed under issues so the report shows all of them.
 */
function rv2ReadPackage(array $files): array
{
    if (array_keys($files) !== RV2_FILES) {
        throw new InvalidArgumentException('Ramadan package needs exactly: ' . implode(', ', RV2_FILES));
    }
    if (array_sum(array_map('strlen', $files)) > RV2_MAX_BYTES) {
        throw new InvalidArgumentException('Ramadan package exceeds the size limit.');
    }
    $docs = [];
    foreach ($files as $name => $raw) {
        $doc = rv2Json($raw, $name);
        if (($doc['schemaVersion'] ?? null) !== 2 || ($doc['packageId'] ?? null) !== RV2_PACKAGE_ID
            || ($doc['publishAllowed'] ?? null) !== false) {
            throw new InvalidArgumentException("Ramadan package file $name: expected schema 2, package "
                . RV2_PACKAGE_ID . ' and publishAllowed false.');
        }
        $docs[$name] = $doc;
    }
    $sessions = $docs['sessions']['sessions'] ?? null;
    $relationships = $docs['relationships']['relationships'] ?? null;
    $lookups = $docs['relationships']['unresolvedLookups'] ?? null;
    $targets = $docs['content-catalog']['targets'] ?? null;
    $removed = $docs['editorial-decisions']['removedRelationships'] ?? null;
    foreach (['sessions' => $sessions, 'relationships' => $relationships, 'unresolvedLookups' => $lookups,
        'targets' => $targets, 'removedRelationships' => $removed] as $field => $list) {
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidArgumentException("Ramadan package: $field must be a list.");
        }
    }
    $issues = [];
    $byId = [];
    foreach ($sessions as $i => $session) {
        $id = is_array($session) ? $session['id'] ?? null : null;
        if (!is_string($id) || preg_match(RV2_SESSION_PATTERN, $id) !== 1) {
            $issues[] = "sessions[$i]: invalid id";
            continue;
        }
        if (isset($byId[$id])) $issues[] = "session $id: duplicate id";
        $byId[$id] = $session;
        $phase = RV2_PHASES[$session['phase'] ?? ''] ?? null;
        $day = $session['dayIndex'] ?? null;
        if ($phase === null || !is_int($day) || $day < 1 || $day > $phase['days']
            || $id !== sprintf('RAM-%s-%02d', $phase['prefix'], $day)) {
            $issues[] = "session $id: phase and day do not match the id";
        }
        if (($session['status'] ?? null) !== 'draft' || ($session['visibility'] ?? null) !== 'private') {
            $issues[] = "session $id: must be a private draft";
        }
        if (jrnText($session['title'] ?? null) === null || jrnText($session['body'] ?? null) === null) {
            $issues[] = "session $id: title and body need Arabic and English";
        }
        if (isset($session['activityDetails'])) {
            try {
                rv2ActivityText($session);
            } catch (InvalidArgumentException $e) {
                $issues[] = "session $id: " . $e->getMessage();
            }
        }
        $condition = $session['condition'] ?? null;
        if ($condition !== null && !isset(RV2_CONDITIONS[$condition])) {
            $issues[] = "session $id: unknown condition";
        }
        $privacy = $session['privacy'] ?? null;
        if (!is_array($privacy) || ($privacy['activitySubmission'] ?? null) !== false
            || ($privacy['mandatoryWorshipTracking'] ?? null) !== false) {
            $issues[] = "session $id: privacy must forbid activity submission and worship tracking";
        }
        if (!is_array($session['relationIds'] ?? null) || !array_is_list($session['relationIds'])) {
            $issues[] = "session $id: relationIds must be a list";
        }
    }
    $edges = [];
    foreach ($relationships as $i => $edge) {
        $key = is_array($edge) ? $edge['key'] ?? null : null;
        $source = $edge['sourceId'] ?? null;
        $type = $edge['targetType'] ?? null;
        $target = $edge['targetId'] ?? null;
        if (!is_string($key) || !is_string($source) || !is_string($type) || !is_string($target)
            || $key !== "$source|$type|$target" || ($edge['sourceType'] ?? null) !== 'ramadan_session') {
            $issues[] = "relationships[$i]: key must be session|type|target";
            continue;
        }
        if (isset($edges[$key])) $issues[] = "relationship $key: duplicate";
        if (!isset($byId[$source])) $issues[] = "relationship $key: unknown session";
        if (!isset(RV2_KINDS[$type])) $issues[] = "relationship $key: unknown target type";
        if (!in_array($edge['relationType'] ?? null, RV2_RELATION_TYPES, true)) $issues[] = "relationship $key: unknown relation type";
        if (!is_int($edge['position'] ?? null) || $edge['position'] < 1) $issues[] = "relationship $key: position must be 1 or more";
        if (($edge['publicationBlocked'] ?? null) !== true) $issues[] = "relationship $key: must stay publication-blocked";
        if ($type === 'ramadan_session' && $target === $source) $issues[] = "relationship $key: links a session to itself";
        $edges[$key] = $edge;
    }
    $listed = [];
    foreach ($byId as $id => $session) {
        foreach (is_array($session['relationIds'] ?? null) ? $session['relationIds'] : [] as $key) {
            if (!is_string($key) || !isset($edges[$key]) || $edges[$key]['sourceId'] !== $id) {
                $issues[] = "session $id: relationId without a matching relationship";
                continue;
            }
            $listed[$key] = true;
        }
    }
    foreach (array_diff_key($edges, $listed) as $key => $_) $issues[] = "relationship $key: not listed by its session";
    $positions = [];
    foreach ($edges as $key => $edge) {
        $slot = $edge['sourceId'] . '#' . ($edge['position'] ?? '');
        if (isset($positions[$slot])) $issues[] = "relationship $key: position already used in its session";
        $positions[$slot] = true;
    }
    foreach ($removed as $i => $row) {
        $key = is_array($row) ? $row['key'] ?? null : null;
        if (!is_string($key)) $issues[] = "removedRelationships[$i]: missing key";
        elseif (isset($edges[$key])) $issues[] = "relationship $key: was removed by an editorial decision but is still present";
    }
    $catalog = [];
    foreach ($targets as $i => $target) {
        $type = is_array($target) ? $target['type'] ?? null : null;
        $id = is_array($target) ? $target['id'] ?? null : null;
        if (!is_string($type) || !is_string($id)) {
            $issues[] = "targets[$i]: missing type or id";
            continue;
        }
        if (isset($catalog["$type|$id"])) $issues[] = "target $type|$id: duplicate";
        $catalog["$type|$id"] = $target;
    }
    $used = [];
    foreach ($edges as $edge) $used[$edge['targetType'] . '|' . $edge['targetId']] = true;
    foreach (array_diff_key($used, $catalog) as $ref => $_) $issues[] = "target $ref: used but not in the content catalog";
    foreach (array_diff_key($catalog, $used) as $ref => $_) $issues[] = "target $ref: in the catalog but never used";
    $lookupIds = [];
    foreach ($lookups as $i => $lookup) {
        $id = is_array($lookup) ? $lookup['lookupId'] ?? null : null;
        if (!is_string($id) || preg_match(RV2_LOOKUP_PATTERN, $id) !== 1 || isset($lookupIds[$id])) {
            $issues[] = "unresolvedLookups[$i]: invalid or duplicate id";
            continue;
        }
        $lookupIds[$id] = true;
        if (!isset($byId[$lookup['sessionId'] ?? ''])) $issues[] = "lookup $id: unknown session";
        if (($lookup['required'] ?? null) !== false || ($lookup['publicationBlocked'] ?? null) !== true) {
            $issues[] = "lookup $id: must be optional and publication-blocked";
        }
        if (!is_string($lookup['bookId'] ?? null) || !is_string($lookup['referenceNumber'] ?? null)
            || preg_match('/^\d{1,5}$/D', $lookup['referenceNumber']) !== 1) {
            $issues[] = "lookup $id: needs a book and a printed number";
        }
    }
    return ['sessions' => $byId, 'relationships' => $edges, 'targets' => $catalog, 'lookups' => $lookups,
        'removed' => count($removed), 'issues' => $issues,
        'digest' => hash('sha256', implode("\n", array_map(static fn (string $raw): string => hash('sha256', $raw), $files)))];
}

/** "39:53" becomes "39:53-53"; a range stays as it is. */
function rv2QuranRange(string $id): ?string
{
    if (preg_match('/^(\d{1,3}):(\d{1,3})(?:-(\d{1,3}))?$/D', $id, $m) !== 1) return null;
    return "$m[1]:$m[2]-" . ($m[3] ?? $m[2]);
}

/** The engine anchor for one session, from its phase and day. */
function rv2Anchor(array $session): array
{
    $day = $session['dayIndex'];
    $anchor = match ($session['phase']) {
        'before' => ['event' => 'ramadan-start', 'offsetDays' => $day - RV2_PHASES['before']['days'] - 1],
        'during' => ['event' => 'ramadan-start', 'offsetDays' => $day - 1],
        'after' => ['event' => 'eid-al-fitr', 'offsetDays' => $day - 1],
    };
    if (($session['condition'] ?? null) !== null && RV2_CONDITIONS[$session['condition']] === 'month-has-30-days') {
        $anchor['condition'] = 'month-has-30-days';
    }
    return $anchor;
}

/**
 * The journey definition the engine would hold, built from structure only.
 * The session's own words are a text block; each link becomes an optional
 * reference block in the package's order.
 */
function rv2BuildDefinition(array $package): array
{
    $phases = [];
    foreach (array_keys(RV2_PHASES) as $phaseId) $phases[$phaseId] = ['id' => $phaseId, 'sessions' => []];
    $edgesBySession = [];
    foreach ($package['relationships'] as $edge) $edgesBySession[$edge['sourceId']][] = $edge;
    foreach ($package['sessions'] as $id => $session) {
        if (!isset(RV2_PHASES[$session['phase'] ?? '']) || !is_int($session['dayIndex'] ?? null)) continue;
        $blocks = [['id' => 'body', 'type' => 'overview']];
        if (jrnText($session['activity'] ?? null) !== null) $blocks[] = ['id' => 'activity', 'type' => 'note', 'required' => false];
        $edges = $edgesBySession[$id] ?? [];
        usort($edges, static fn (array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));
        foreach ($edges as $edge) {
            $kind = RV2_KINDS[$edge['targetType']] ?? null;
            if ($kind === null) continue;
            $ref = $kind === 'quran-range' ? rv2QuranRange($edge['targetId']) : $edge['targetId'];
            if ($ref === null) continue;
            $blocks[] = ['id' => sprintf('ref-%02d', $edge['position']), 'type' => $kind, 'required' => false,
                'ref' => ['kind' => $kind, 'id' => $ref]];
        }
        $item = ['id' => $id];
        if (jrnText($session['title'] ?? null) !== null) $item['title'] = jrnText($session['title']);
        if (is_int($session['estimatedMinutes'] ?? null) && $session['estimatedMinutes'] > 0) {
            $item['minutes'] = $session['estimatedMinutes'];
        }
        $item += ['anchor' => rv2Anchor($session), 'blocks' => $blocks];
        $phases[$session['phase']]['sessions'][$session['dayIndex']] = $item;
    }
    foreach ($phases as &$phase) {
        ksort($phase['sessions']);
        $phase['sessions'] = array_values($phase['sessions']);
    }
    unset($phase);
    return ['id' => RV2_JOURNEY_ID, 'version' => 1, 'title' => ['ar' => 'رحلة إلى رمضان', 'en' => 'Journey to Ramadan'],
        'category' => 'season', 'publication' => 'draft',
        'plans' => [['id' => 'ramadan', 'strategy' => 'conditional-calendar']],
        'phases' => array_values($phases)];
}

/** Render the private exercises as text. No answers or reflections are collected. */
function rv2ActivityText(array $session): ?array
{
    $summary = jrnText($session['activity'] ?? null);
    $details = $session['activityDetails'] ?? null;
    if ($details === null) return $summary;
    $pair = static function (mixed $raw): array {
        $value = jrnText($raw);
        if (!$value || trim($value['ar']) === '' || trim($value['en']) === '') {
            throw new InvalidArgumentException('activityDetails: both languages are required');
        }
        return $value;
    };
    if (!is_array($details) || !jrnIsId($details['id'] ?? null)) throw new InvalidArgumentException('activityDetails: invalid id');
    foreach (['submission', 'mandatoryStorage', 'collectSensitiveData', 'score'] as $flag) {
        if (($details['privacy'][$flag] ?? null) !== false) throw new InvalidArgumentException("activityDetails: disable $flag");
    }
    $parts = [$pair($summary)];
    $worksheet = match ($details['kind'] ?? null) {
        'optional_worksheet' => true,
        'reuse_existing_card' => false,
        default => throw new InvalidArgumentException('activityDetails: unknown kind'),
    };
    if ($worksheet) $parts[] = $pair($details['content'] ?? null);
    $rows = $details[$worksheet ? 'checks' : 'fields'] ?? null;
    if (!is_array($rows) || !array_is_list($rows) || !$rows) throw new InvalidArgumentException('activityDetails: missing checks or fields');
    foreach ($rows as $row) {
        $parts[] = $pair($row);
        if ($worksheet) $parts[] = $pair(['ar' => $row['answerAr'] ?? null, 'en' => $row['answerEn'] ?? null]);
    }
    return ['ar' => implode("\n\n", array_column($parts, 'ar')), 'en' => implode("\n\n", array_column($parts, 'en'))];
}

/**
 * The staging body for one session: the package's own words, unchanged, in
 * the shape the review queue shows. Nothing here writes it anywhere.
 */
function rv2SessionDraftBody(array $session): array
{
    $documents = [];
    foreach (['body' => 'overview', 'activity' => 'note'] as $field => $kind) {
        $text = $field === 'activity' ? rv2ActivityText($session) : jrnText($session[$field] ?? null);
        if ($text === null) continue;
        foreach (['ar', 'en'] as $lang) {
            $documents[] = ['kind' => $kind, 'language' => $lang, 'title' => null, 'plainText' => $text[$lang]];
        }
    }
    return ['title' => jrnText($session['title'] ?? null), 'documents' => $documents,
        'source' => ['packageId' => RV2_PACKAGE_ID, 'sessionId' => $session['id'],
            'sourceDocumentId' => is_string($session['sourceDocumentId'] ?? null) ? $session['sourceDocumentId'] : null]
            + (isset($session['activityDetails']) ? [
                'activityId' => $session['activityDetails']['id'],
                'activitySource' => $session['activityDetails']['sourceDocumentId'] ?? null,
                'activityRevision' => $session['activityDetails']['sourceRevisionId'] ?? null,
            ] : [])];
}

/**
 * Reconcile the package with what the live site holds. $live comes from
 * read-only checks; without it, every live status reads not_checked.
 */
function rv2Readiness(array $package, ?array $live): array
{
    $definition = rv2BuildDefinition($package);
    try {
        $parsed = jrnParseDefinition($definition);
        $definitionIssues = jrnValidateDefinition($parsed);
    } catch (InvalidArgumentException $e) {
        $parsed = null;
        $definitionIssues = [$e->getMessage()];
    }
    $liveSessions = is_array($live['sessions'] ?? null) ? $live['sessions'] : null;
    $liveTargets = is_array($live['targets'] ?? null) ? $live['targets'] : null;
    $liveLookups = is_array($live['lookups'] ?? null) ? $live['lookups'] : null;

    $sessions = ['total' => count($package['sessions']), 'matched' => 0, 'missing' => [], 'notDraft' => [],
        'byPhase' => [], 'conditions' => [], 'bodySha256' => []];
    foreach ($package['sessions'] as $id => $session) {
        $phase = (string) ($session['phase'] ?? '');
        $sessions['byPhase'][$phase] = ($sessions['byPhase'][$phase] ?? 0) + 1;
        $condition = $session['condition'] ?? null;
        if ($condition !== null) $sessions['conditions'][$condition] = ($sessions['conditions'][$condition] ?? 0) + 1;
        $sessions['bodySha256'][$id] = hash('sha256', json_encode(rv2SessionDraftBody($session), JSON_UNESCAPED_UNICODE));
        if ($liveSessions === null) continue;
        $status = $liveSessions[$id] ?? null;
        if ($status === null) $sessions['missing'][] = $id;
        else {
            $sessions['matched']++;
            if ($status !== 'draft') $sessions['notDraft'][] = $id;
        }
    }
    if ($liveSessions === null) $sessions['matched'] = null;

    $references = ['edges' => count($package['relationships']), 'uniqueTargets' => count($package['targets']),
        'byType' => [], 'relationTypes' => [], 'displayModes' => [], 'notShownByApp' => []];
    $blockers = ['missing' => [], 'unpublished' => [], 'noScientificReview' => []];
    foreach ($package['targets'] as $ref => $target) {
        $type = $target['type'];
        $row = &$references['byType'][$type];
        $row ??= ['targets' => 0, 'edges' => 0, 'live' => []];
        $row['targets']++;
        $state = $liveTargets === null ? 'not_checked' : ($liveTargets[$ref]['status'] ?? 'missing');
        $row['live'][$state] = ($row['live'][$state] ?? 0) + 1;
        if ($liveTargets !== null) {
            if ($state === 'missing') $blockers['missing'][] = $ref;
            elseif ($state !== 'published') $blockers['unpublished'][] = $ref;
            elseif (($liveTargets[$ref]['review'] ?? null) !== 'approved') $blockers['noScientificReview'][] = $ref;
        }
        unset($row);
    }
    foreach ($package['relationships'] as $edge) {
        $type = $edge['targetType'];
        if (isset($references['byType'][$type])) $references['byType'][$type]['edges']++;
        $references['relationTypes'][$edge['relationType']] = ($references['relationTypes'][$edge['relationType']] ?? 0) + 1;
        $mode = (string) ($edge['displayMode'] ?? 'unset');
        $references['displayModes'][$mode] = ($references['displayModes'][$mode] ?? 0) + 1;
        $kind = RV2_KINDS[$type] ?? null;
        if ($kind !== null && !in_array($kind, RV2_APP_RENDERS, true)) {
            $references['notShownByApp'][$kind] = ($references['notShownByApp'][$kind] ?? 0) + 1;
        }
    }
    ksort($references['byType']);
    // The site wins: list where the package still calls a published record a draft.
    $outdated = ['targets' => [], 'links' => 0];
    if ($liveTargets !== null) {
        foreach ($package['targets'] as $ref => $target) {
            if (($liveTargets[$ref]['status'] ?? null) === 'published'
                && str_starts_with((string) ($target['publication'] ?? ''), 'draft')) {
                $outdated['targets'][] = $ref;
            }
        }
        $stale = array_flip($outdated['targets']);
        foreach ($package['relationships'] as $edge) {
            if (isset($stale[$edge['targetType'] . '|' . $edge['targetId']])) $outdated['links']++;
        }
    }
    // Draft session targets are links inside this journey, not catalog records.
    $blockers['internalSessionLinks'] = array_values(array_filter($blockers['unpublished'],
        static fn (string $ref): bool => str_starts_with($ref, 'ramadan_session|')));
    $blockers['unpublished'] = array_values(array_diff($blockers['unpublished'], $blockers['internalSessionLinks']));

    $lookups = ['total' => count($package['lookups']), 'convertedToBlocks' => 0, 'pending' => 0, 'reasons' => [], 'items' => []];
    foreach ($package['lookups'] as $lookup) {
        $id = $lookup['lookupId'] ?? null;
        if (!is_string($id)) continue;
        $result = $liveLookups[$id] ?? null;
        $reasons = is_array($result['reasons'] ?? null) ? array_values(array_filter($result['reasons'], 'is_string')) : ['not_checked'];
        $lookups['pending']++;
        foreach ($reasons as $reason) $lookups['reasons'][$reason] = ($lookups['reasons'][$reason] ?? 0) + 1;
        $lookups['items'][] = ['lookupId' => $id, 'sessionId' => $lookup['sessionId'] ?? null,
            'bookId' => $lookup['bookId'] ?? null, 'referenceNumber' => $lookup['referenceNumber'] ?? null,
            'reasons' => $reasons];
    }

    $gaps = [];
    $singles = 0;
    foreach ($package['relationships'] as $edge) {
        if ($edge['targetType'] === 'quran_verse' && !str_contains($edge['targetId'], '-')) $singles++;
    }
    if ($singles > 0) {
        $gaps[] = ['code' => 'single_verse_as_range', 'count' => $singles,
            'detail' => 'Single verses are written as a one-verse range (39:53-53) because the app reads quran-range only. The catalog validates the single form as quran_verse.'];
    }
    if ($references['notShownByApp'] !== []) {
        $gaps[] = ['code' => 'kinds_not_shown_by_app', 'kinds' => $references['notShownByApp'],
            'detail' => 'The app shows these blocks as not available yet until it can open them.'];
    }
    if (count($references['displayModes']) > 1) {
        $gaps[] = ['code' => 'display_mode_not_in_engine',
            'detail' => 'The engine has no inline or expandable setting, so every link shows the same way.'];
    }
    if ($blockers['noScientificReview'] !== []) {
        $gaps[] = ['code' => 'targets_without_scientific_review', 'count' => count($blockers['noScientificReview']),
            'detail' => 'These records are published but carry no scientific review status.'];
    }
    if ($lookups['pending'] > 0) {
        $gaps[] = ['code' => 'hadith_lookups_pending', 'count' => $lookups['pending'],
            'detail' => 'No lookup became a block. Each needs a match by printed number and a person to confirm it, and the books are not published.'];
    }

    $structurallyValid = $package['issues'] === [] && $definitionIssues === [];
    return ['journeyId' => RV2_JOURNEY_ID, 'packageId' => RV2_PACKAGE_ID, 'packageDigest' => $package['digest'],
        'liveCheckedOn' => is_string($live['checkedOn'] ?? null) ? $live['checkedOn'] : null,
        'packageIssues' => $package['issues'], 'definitionIssues' => $definitionIssues,
        'definitionSessions' => $parsed === null ? 0 : count(jrnSessions($parsed)),
        'sessions' => $sessions, 'references' => $references, 'blockers' => $blockers,
        'removedRelationshipsAbsent' => $package['removed'], 'lookups' => $lookups, 'gaps' => $gaps,
        'decisions' => RV2_DECISIONS, 'packageFlagsOutOfDate' => $outdated,
        'structurallyValid' => $structurallyValid,
        'readyToStage' => $structurallyValid && $liveSessions !== null && $sessions['missing'] === []
            && $blockers['missing'] === [],
        'readyToPublish' => false, 'imported' => false, 'published' => false];
}

/**
 * The Ramadan V2 package as a generic journey package, for the shared
 * import preview. It carries the package's own words and ids unchanged and
 * says publishAllowed false. Building it saves nothing.
 */
function rv2JourneyPackage(array $package): array
{
    $sessions = [];
    foreach ($package['sessions'] as $id => $session) {
        $body = rv2SessionDraftBody($session);
        $item = ['id' => $id];
        if ($body['title'] !== null) $item['title'] = $body['title'];
        $item['documents'] = array_values(array_map(static fn (array $doc): array => ['kind' => $doc['kind'],
            'language' => $doc['language'], 'plainText' => $doc['plainText']],
            array_filter($body['documents'], static fn (array $doc): bool => trim($doc['plainText']) !== '')));
        $item['source'] = $body['source'];
        $sessions[] = $item;
    }
    return ['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => RV2_PACKAGE_ID,
        'journeyId' => RV2_JOURNEY_ID, 'publishAllowed' => false, 'definition' => rv2BuildDefinition($package),
        'sessions' => $sessions];
}
