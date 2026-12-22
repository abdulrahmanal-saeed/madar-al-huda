<?php
declare(strict_types=1);

/*
 * M4-R04-CORRECTIONS, item 4: publishing from the shared review queue (journeys and Academy lessons) goes through the
 * M4-PRE contract. The queue can still approve without a preview, because approving changes no reader's view; only the
 * publication is bound. Other kinds of the queue (fiqh, tafsir, relations, hadith) belong to later batches and are
 * listed as unbound in m4PreviewCoverage().
 */

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/academy-lifecycle.php';
require_once __DIR__ . '/journeys-control.php';

const REVIEW_QUEUE_DOMAIN = 'review.queue';
function reviewQueueRenderer(): array { return m4PreviewRendererDescriptor('review-queue/1'); }

/** The fingerprint parts of publishing one journey from the queue, recomputed from live state. */
function reviewQueueJourneyParts(PDO $db, string $id, array $selected, string $note, ?int $now = null): array
{
    $heads = [];
    foreach (jrnSessionHeads($db, $id) as $sid => $head) $heads[$sid] = [$head['revision'], $head['hash']];
    $settings = jrnSettings($db, $id);
    $current = jrnCurrentRelease($db, $id);
    $readiness = jrnReadiness($db, $id);
    $media = [];
    foreach (jrnMediaRows($db, $id) as $mediaId => $row) $media[$mediaId] = $row['hash'];
    $decisions = array_map(static fn (array $d): array => [$d['decision'] ?? null, $d['body_hash'] ?? ($d['hash'] ?? null)], jrnLatestDecisions($db, $id, 'session'));
    $picked = $selected;
    sort($picked);
    return [
        'revision' => hash('sha256', m4PreviewCanonical([reviewJourneyStamp($db, $id), $picked, $note, $heads])),
        'assets' => $media,
        'dependencies' => ['ready' => $readiness['readyForRelease'], 'reviews' => $readiness['reviews'], 'decisions' => $decisions,
            'references' => $readiness['references'], 'media' => $readiness['media']],
        'liveBase' => ['release' => $current['id'] ?? null, 'settings' => jrnControlReaderView($settings), 'explicit' => $settings['explicit'], 'revision' => jrnControlRevision($db, $id)],
        'renderer' => reviewQueueRenderer(),
        'audience' => ['feed' => 'journeys', 'readers' => 'all', 'global' => jrnControlGlobalFingerprint(jrnControlGlobal($db, $now))],
        'schedule' => [$settings['availableFrom'] ?? null, $settings['availableUntil'] ?? null],
    ];
}

/**
 * What publishing this journey from the queue would do, by running the real code inside a transaction that is always
 * rolled back: the by-id difference of the feed, and what the activation settings would become.
 */
function reviewQueueJourneySimulate(PDO $db, string $id, array $selected, string $stamp, string $note, ?int $now = null): array
{
    $errors = [];
    $diff = ['journeys' => [], 'sessions' => []];
    $settings = ['before' => null, 'after' => null];
    $parts = null;
    try {
        if (!jrnAdminEnabled() || !jrnIsId($id) || $id === JRN_TAFSIR_ID) throw new InvalidArgumentException('راجع الرحلة قبل المتابعة.');
        if (jrnDefinition($db, $id) === null) throw new InvalidArgumentException('الرحلة غير موجودة.');
        if (!hash_equals(reviewJourneyStamp($db, $id), $stamp)) throw new InvalidArgumentException('تغيّرت الرحلة. حدّث الصفحة وراجع النسخة الجديدة.');
        $parts = reviewQueueJourneyParts($db, $id, $selected, $note, $now);
        $before = jrnControlFeedSnapshot($db, $now);
        $settings['before'] = jrnControlReaderView(jrnSettings($db, $id));
        $after = null;
        [$snapshot, $failure] = jrnControlTrial($db, static function () use ($db, $id, $selected, $stamp, $note, &$settings): void {
            reviewJourneySelectionLocked($db, $id, $selected, $stamp, $note, true, 'preview');
            $settings['after'] = jrnControlReaderView(jrnSettings($db, $id));
        }, $now);
        if ($failure !== null) throw new InvalidArgumentException($failure->getMessage());
        $diff = jrnControlSnapshotDiff($before, $snapshot);
    } catch (InvalidArgumentException | RuntimeException $error) {
        $errors[] = $error->getMessage();
    }
    return ['ok' => $errors === [], 'errors' => $errors, 'diff' => $diff, 'settings' => $settings, 'parts' => $parts ?? [],
        'global' => jrnControlGlobal($db, $now), 'facts' => jrnControlLearnerFacts(), 'renderer' => reviewQueueRenderer()];
}

/**
 * The preview of a queue publication. [$post] is the queue form (kind, journey, stamp, picked, note). Nothing is written
 * to the content; a confirmation is issued only for something that would work.
 */
function reviewQueuePreview(PDO $db, array $user, array $post, ?int $now = null): array
{
    [$kind, $selected, $note] = reviewSelectionPrepare($user, ['decision' => 'publish', 'confirmed' => 'yes'] + $post);
    $note = trim($note);
    $echo = ['kind' => $kind, 'picked' => $selected, 'note' => $note, 'journey' => is_string($post['journey'] ?? null) ? $post['journey'] : '',
        'stamp' => is_string($post['stamp'] ?? null) ? $post['stamp'] : ''];
    if ($kind === 'academy') {
        $preview = academyLifecyclePreview($db, $user, academyLifecycleRequest('publish_lessons', ['selected' => $selected]));
        return ['kind' => 'academy', 'post' => $echo, 'simulation' => $preview['simulation'], 'confirmation' => $preview['confirmation'], 'publication' => $preview['publication'] ?? null, 'lifecycle' => $preview];
    }
    if ($kind !== 'journey') throw new InvalidArgumentException('معاينة النشر متاحة هنا للرحلات والأكاديمية؛ بقية الأقسام تُربط في دفعاتها.');
    $simulation = reviewQueueJourneySimulate($db, $echo['journey'], $selected, $echo['stamp'], $note, $now);
    $publication = $simulation['ok'] ? m4PreviewPublication(REVIEW_QUEUE_DOMAIN, 'publish', $simulation['parts']) : null;
    $confirmation = $publication !== null && $publication['allowed'] ? m4PreviewIssue($db, 'user:' . (int) $user['id'], REVIEW_QUEUE_DOMAIN, 'journey:' . $echo['journey'], 'publish', $simulation['parts'], $now) : null;
    return ['kind' => 'journey', 'post' => $echo, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

/** The publication of a journey from the queue: the token is checked first thing inside the writing transaction. */
function reviewQueueJourneyConfirm(PDO $db, array $user, string $id, array $selected, string $stamp, string $note, string $token, ?int $now = null): string
{
    $actor = 'user:' . (int) $user['id'];
    $gate = static function (PDO $db, string $journeyId) use ($actor, $selected, $note, $token, $now): void {
        m4PreviewConsume($db, $actor, $token, REVIEW_QUEUE_DOMAIN, 'journey:' . $journeyId, 'publish', reviewQueueJourneyParts($db, $journeyId, $selected, $note, $now), $now);
    };
    return reviewJourneySelection($db, $id, $selected, $stamp, $note, true, $actor, $gate);
}

/** The publication of selected Academy lessons from the queue, bound to the same preview as the Academy page. */
function reviewQueueAcademyConfirm(PDO $db, array $user, array $selected, string $token): string
{
    $done = academyLifecycleConfirm($db, $user, academyLifecycleRequest('publish_lessons', ['selected' => $selected]), $token, true);
    return 'نُشرت الدروس بمكوّناتها. عدد الدروس ' . $done['outcome']['lessons'];
}
