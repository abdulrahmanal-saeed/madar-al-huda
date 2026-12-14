<?php
declare(strict_types=1);

/*
 * Where a session sits in its journey, read from the journey definition
 * itself: the journey, its phase, the position inside the phase and the
 * journey, the previous and next session, the session's objectives and the
 * prerequisites the definition declares. Order alone never makes a
 * prerequisite, and no relation or id is created here.
 */

require_once __DIR__ . '/journeys-imports.php';

/** The definition that holds a Ramadan session: the released edition, else the current draft. */
function catalogSequenceDefinition(PDO $db, string $journeyId): ?array
{
    if ($journeyId === JRN_TAFSIR_ID) return ['definition' => jrnTafsirDefinition(), 'source' => 'built-in', 'revision' => 0];
    $release = jrnCurrentRelease($db, $journeyId);
    if ($release !== null) {
        $files = jrnStageBundle($db)['files'];
        $def = qtjReadJson($files["$journeyId/definition.json"] ?? '{}');
        if ($def) return ['definition' => jrnParseDefinition($def), 'source' => 'release', 'revision' => $release['definitionRevision'] ?? null];
    }
    $draft = jrnDefinition($db, $journeyId);
    return $draft === null ? null : ['definition' => $draft['definition'], 'source' => 'draft', 'revision' => $draft['revision']];
}

/** The session id and journey that a catalog record stands for, or null. */
function catalogSequenceTarget(array $record): ?array
{
    return match ($record['contentType']) {
        'ramadan_session' => ['ramadan-v2', $record['originalId']],
        'tafsir_journey_unit' => [JRN_TAFSIR_ID, $record['originalId']],
        'journey_lesson' => (static function (string $id): ?array {
            $parts = explode(':', $id, 2);
            if (count($parts) !== 2) return null;
            return [$parts[0] === 'quran-tafsir-journey' ? JRN_TAFSIR_ID : $parts[0], $parts[1]];
        })($record['originalId']),
        default => null,
    };
}

function catalogStructuralSequence(PDO $db, array $record): ?array
{
    $target = catalogSequenceTarget($record);
    if ($target === null) return null;
    [$journeyId, $sessionId] = $target;
    $entry = catalogSequenceDefinition($db, $journeyId);
    if ($entry === null) return ['journeyId' => $journeyId, 'found' => false, 'note' => 'No released or draft definition of this journey.'];
    $def = $entry['definition'];
    $sessions = jrnSessions($def);
    if (!isset($sessions[$sessionId])) return ['journeyId' => $journeyId, 'found' => false, 'note' => 'The session is not in this journey definition.'];
    $order = array_keys($sessions);
    $position = array_search($sessionId, $order, true);
    $session = $sessions[$sessionId];
    $phaseIndex = 0;
    $phase = null;
    foreach ($def['phases'] as $i => $candidate) {
        if ($candidate['id'] === $session['phaseId']) { $phaseIndex = $i; $phase = $candidate; break; }
    }
    $phaseIds = array_map(static fn (array $s): string => $s['id'], $phase['sessions']);
    $type = $journeyId === JRN_TAFSIR_ID ? 'tafsir_journey_unit' : 'ramadan_session';
    $units = $journeyId === JRN_TAFSIR_ID ? qtjMushaf()['units'] : [];
    $describe = static function (?string $id) use ($sessions, $type, $units): ?array {
        if ($id === null) return null;
        $s = $sessions[$id];
        return ['id' => $id, 'canonicalId' => catalogCanonicalId($type, $id), 'title' => $s['title'] ?? null,
            'phaseId' => $s['phaseId']] + (isset($units[$id]) ? ['verseRange' => $units[$id]['verseRange']] : []);
    };
    // Objectives: what the session record states, then the live store lesson's objectives. Nothing is inferred.
    $objectives = ['record' => $record['learningObjectives'] ?? [], 'lesson' => null];
    $lessonRef = null;
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='lesson_versions'")->fetchColumn()) {
        foreach ($journeyId === JRN_TAFSIR_ID ? [JRN_TAFSIR_ID, 'quran-tafsir-journey'] : [$journeyId] as $alias) {
            $lessonId = lessonIdFor($alias, $sessionId);
            $live = lessonRead($db, $lessonId, 'published');
            if ($live !== null) {
                $objectives['lesson'] = $live['lesson']['objectives'];
                $lessonRef = ['lessonId' => $lessonId, 'publishedVersion' => $live['version']];
                break;
            }
            if (lessonLatestVersion($db, $lessonId) !== null) { $lessonRef = ['lessonId' => $lessonId, 'publishedVersion' => null]; break; }
        }
    }
    $out = [
        'found' => true,
        'journeyId' => $journeyId,
        'journeyTitle' => $def['title'],
        'definitionSource' => $entry['source'],
        'definitionRevision' => $entry['revision'],
        'session' => $describe($sessionId) + (isset($session['minutes']) ? ['minutes' => $session['minutes']] : [])
            + (!empty($session['optional']) ? ['optional' => true] : []) + (isset($session['anchor']) ? ['anchor' => $session['anchor']] : []),
        'phase' => ['id' => $phase['id'], 'title' => $phase['title'] ?? null, 'index' => $phaseIndex + 1, 'count' => count($def['phases']),
            'sessions' => count($phaseIds)],
        'positionInPhase' => array_search($sessionId, $phaseIds, true) + 1,
        'positionInJourney' => $position + 1,
        'sessionsInJourney' => count($order),
        'previous' => $describe($order[$position - 1] ?? null),
        'next' => $describe($order[$position + 1] ?? null),
        'objectives' => $objectives,
        'prerequisites' => array_map(static fn (string $id): array => ['id' => $id, 'canonicalId' => catalogCanonicalId($type, $id),
            'inJourney' => isset($sessions[$id])], $session['prerequisites'] ?? []),
        'prerequisitesNote' => 'Only prerequisites the journey definition declares. The order of sessions is not a prerequisite.',
        'lesson' => $lessonRef,
    ];
    if (isset($units[$sessionId])) $out['unit'] = ['verseRange' => $units[$sessionId]['verseRange'], 'ranges' => $units[$sessionId]['ranges'],
        'juz' => $units[$sessionId]['juz'], 'unitInJuz' => $units[$sessionId]['unitInJuz'], 'verseCount' => $units[$sessionId]['verseCount']];
    return $out;
}
