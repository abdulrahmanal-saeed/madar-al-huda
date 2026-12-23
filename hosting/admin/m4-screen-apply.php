<?php
declare(strict_types=1);

/*
 * M4-13: applying a change to a private copy of the store, so the app can be shown what it would read. Nothing is imitated: the copy
 * goes through the very preview and confirmation functions of the live action, with a confirmation issued in the copy itself.
 */

/** Actions of the shared gate whose whole effect is in the store, so a copy of the store shows it. */
const M4_SCREEN_GATED = ['fiqh_publish', 'fiqh_publish_bulk', 'fiqh_archive', 'fiqh_metadata_save', 'hadith_publish', 'hadith_archive', 'hadith_bulk_publish', 'hadith_rollback',
    'hadith_package_build', 'hadith_source_save', 'hadith_release_commit', 'hadith_workspace_commit', 'hadith_workspace_policy', 'hadith_workspace_exception', 'hadith_workspace_enroll',
    'hadith_editorial_ready', 'hadith_editorial_commit', 'relationship_bulk_publish', 'review_selected', 'academy_media_select', 'academy_relation_set',
    'academy_cat_publish', 'academy_cat_withdraw', 'academy_cat_rollback'];

/** The change, reduced to what the server knows how to repeat. */
function m4ScreenChange(array $in): array
{
    $text = static fn (string $key, int $max = 200): string => is_string($in[$key] ?? null) && strlen($in[$key]) <= $max ? $in[$key] : '';
    $int = static fn (string $key): ?int => is_int($in[$key] ?? null) ? $in[$key] : (is_string($in[$key] ?? null) && ctype_digit($in[$key]) && strlen($in[$key]) < 18 ? (int) $in[$key] : null);
    $start = preg_match('#^/[A-Za-z0-9/_:.%?=&-]{1,200}$#D', $text('start')) === 1 && !str_contains($text('start'), '..') && !str_starts_with($text('start'), '//') ? $text('start') : '';
    $out = match ($text('kind')) {
        'live' => ['kind' => 'live'],
        'library' => ['kind' => 'library'],
        'article' => ['kind' => 'article', 'id' => $text('id'), 'action' => $text('action')],
        'journey' => ['kind' => 'journey', 'mode' => $text('mode'), 'journey' => $text('journey'), 'event' => $int('event')],
        'journey-release' => ['kind' => 'journey-release', 'mode' => $text('mode'), 'journey' => $text('journey'), 'expected' => $int('expected') ?? 0],
        'journey-lesson' => ['kind' => 'journey-lesson', 'mode' => $text('mode'), 'lesson' => $text('lesson'), 'version' => $int('version') ?? 0],
        'publication' => ['kind' => 'publication', 'request' => array_filter(array_intersect_key(is_array($in['request'] ?? null) ? $in['request'] : [], array_flip(['ref', 'generation', 'start', 'end', 'priority', 'replaces'])), 'is_string')],
        'curriculum' => ['kind' => 'curriculum', 'version' => $int('version') ?? 0, 'action' => $text('action')],
        'certificate' => ['kind' => 'certificate', 'version' => $int('version') ?? 0, 'action' => $text('action')],
        'assessment' => ['kind' => 'assessment', 'of' => $text('of'), 'id' => $text('id')],
        'lifecycle' => ['kind' => 'lifecycle', 'request' => is_array($in['request'] ?? null) ? $in['request'] : []],
        'queue' => ['kind' => 'queue', 'post' => is_array($in['post'] ?? null) ? $in['post'] : []],
        'gated' => ['kind' => 'gated', 'section' => $text('section', 40), 'post' => is_array($in['post'] ?? null) ? $in['post'] : []],
        default => throw new InvalidArgumentException('هذا التغيير لا يُعرض على شاشة التطبيق؛ معاينته هي جدول الفروق قبل التنفيذ وبعده.'),
    };
    if ($out['kind'] === 'gated' && !in_array($out['post']['action'] ?? null, M4_SCREEN_GATED, true)) {
        throw new InvalidArgumentException('هذا الإجراء يكتب ملفات أو يرسل شيئًا خارج المخزن، فلا تُصنع له نسخة خاصة. معاينته هي جدول الفروق.');
    }
    if (strlen(m4PreviewCanonical($out)) > 262144) throw new InvalidArgumentException('طلب المعاينة كبير جدًا.');
    return $start === '' ? $out : $out + ['start' => $start];
}

function m4ScreenLabel(array $change): string
{
    $id = mb_strimwidth((string) ($change['id'] ?? $change['journey'] ?? $change['lesson'] ?? ($change['post']['id'] ?? $change['request']['id'] ?? '')), 0, 60, '…');
    $name = match ($change['kind']) {
        'live' => 'التطبيق كما هو الآن', 'library' => 'مسودة المكتبة كلها', 'article' => 'المقال', 'journey' => 'ظهور الرحلة', 'journey-release' => 'إصدار الرحلة', 'journey-lesson' => 'درس الرحلة',
        'publication' => 'نشر في موعد', 'curriculum' => 'المنهج', 'certificate' => 'قالب الشهادة', 'assessment' => 'الاختبار', 'lifecycle' => 'نشر الأكاديمية', 'queue' => 'اختيار قائمة المراجعة',
        default => 'التغيير المطلوب',
    };
    return $id === '' ? $name : "{$name}: {$id}";
}

/** Repeats the change on [$copy] for real: its own preview, then its own confirmation. Throws the reason when it is not ready. */
function m4ScreenApply(PDO $copy, array $user, array $change): void
{
    $keep = [$_POST, $_FILES, $_SESSION ?? []];
    $_FILES = [];
    $_POST = [];
    $token = static function (?array $preview, ?array $errors = null): string {
        $issued = $preview['confirmation'] ?? null;
        if ($issued !== null) return (string) $issued['token'];
        $why = $errors ?? $preview['simulation']['errors'] ?? [];
        $why = $why !== [] ? implode(' ', array_map(static fn (mixed $e): string => is_string($e) ? $e : '', $why)) : (string) ($preview['publication']['reason'] ?? '');
        throw new InvalidArgumentException($why !== '' ? $why : 'لا يوجد فرق يُعرض بين المسودة والمنشور.');
    };
    try {
        switch ($change['kind']) {
            case 'live':
                break;
            case 'library':
                $preview = libraryM4Preview($copy, $user);
                if ($preview['areas'] === []) throw new InvalidArgumentException('لا يوجد فرق بين مسودة المكتبة والمنشور؛ تعرض المعاينة التطبيق كما هو.');
                $_POST = ['revision' => (string) $preview['revision'], 'm4_token' => $token($preview, $preview['blockers'])] + (m1Enabled() ? ['candidate' => m1Digest($copy, library($copy))] : []);
                updateLibrary($copy, 'publish', require __DIR__ . '/seed.php', 'library_catalog', '', $user);
                break;
            case 'article':
                $preview = articleM4Preview($copy, $user, $change['id'], $change['action']);
                articleM4Apply($copy, $user, $change['id'], $change['action'], $token($preview));
                break;
            case 'journey':
                $preview = jrnControlPreview($copy, $user, $change['mode'], $change['journey'], $change['event']);
                jrnControlConfirm($copy, $user, $change['mode'], $change['journey'], $token($preview), true, $change['event']);
                break;
            case 'journey-release':
                $preview = jrnControlReleasePreview($copy, $user, $change['mode'], $change['journey'], $change['expected']);
                jrnControlReleaseConfirm($copy, $user, $change['mode'], $change['journey'], $change['expected'], $token($preview), true);
                break;
            case 'journey-lesson':
                $preview = jrnEditorLessonPreview($copy, $user, $change['mode'], $change['lesson'], $change['version']);
                jrnEditorLessonConfirm($copy, $user, $change['mode'], $change['lesson'], $change['version'], $token($preview), true, 'معاينة خاصة');
                break;
            case 'publication':
                // What readers will have once the time comes: the schedule, then the worker's own run at that minute.
                $preview = publicationPreview($copy, $user, $change['request']);
                publicationSchedule($copy, $user, $change['request'], $token($preview, $preview['problems']));
                publicationTick($copy, $preview['start']['at']);
                break;
            case 'curriculum':
                academyMigrate($copy);
                $code = $token(academyCurriculumPreview($copy, $user, $change['version'], $change['action']));
                $change['action'] === 'withdraw' ? academyCurriculumWithdraw($copy, $user, $code) : academyCurriculumPublish($copy, $user, $change['version'], $code);
                break;
            case 'certificate':
                academyMigrate($copy);
                $code = $token(academyCertificatePreview($copy, $user, $change['version'], $change['action']));
                $change['action'] === 'withdraw' ? academyCertificateWithdraw($copy, $user, $code) : academyCertificatePublish($copy, $user, $change['version'], $code);
                break;
            case 'assessment':
                academyMigrate($copy);
                academyAssessmentPublish($copy, $user, $change['of'], $change['id'], $token(academyAssessmentPreview($copy, $user, $change['of'], $change['id'])));
                break;
            case 'lifecycle':
                academyMigrate($copy);
                $request = academyLifecycleRequest((string) ($change['request']['mode'] ?? ''), $change['request']);
                academyLifecycleConfirm($copy, $user, $request, $token(academyLifecyclePreview($copy, $user, $request)), true);
                break;
            case 'queue':
                require_once __DIR__ . '/review-selection.php';
                require_once __DIR__ . '/review-queue-m4.php';
                $code = $token(reviewQueuePreview($copy, $user, $change['post']));
                $_POST = ['decision' => 'publish', 'confirmed' => 'yes', 'm4_token' => $code] + $change['post'];
                reviewSelection($copy, $user, $_POST);
                break;
            case 'gated':
                $_POST = array_diff_key($change['post'], array_flip(M1_PUBLISH_FIELDS));
                try {
                    m4ScreenGated($copy, $user, $change['section'], (string) $_POST['action']);
                } catch (M1PublishPreview $needs) {
                    if ($needs->preview['token'] === null) throw new InvalidArgumentException((string) ($needs->preview['publication']['reason'] ?? 'لا يمكن عرض هذا التغيير.'));
                    $_POST += ['m4_token' => $needs->preview['token'], 'm4_promise' => $needs->preview['promise'], 'm4_confirmed' => 'yes'];
                    m4ScreenGated($copy, $user, $change['section'], (string) $_POST['action']);
                }
                break;
        }
    } finally {
        [$_POST, $_FILES] = $keep;
        $_SESSION = $keep[2];
        catalogCacheClear();
    }
}

function m4ScreenGated(PDO $db, array $user, string $section, string $action): void
{
    if ($action === 'review_selected') {
        require_once __DIR__ . '/review-selection.php';
        reviewSelection($db, $user, $_POST);
    } elseif ($action === 'hadith_release_commit') {
        hadithAdminReleaseCommit($db, $user);
    } elseif (str_starts_with($action, 'hadith_')) {
        hadithAdminChange($db, $user, $action);
    } elseif (str_starts_with($action, 'fiqh_')) {
        fiqhAdminChange($db, $user, $action);
    } elseif (str_starts_with($action, 'academy_')) {
        academyAdminChange($db, $user, $action);
    } else {
        catalogAdminChange($db, $user, $section, $action);
    }
}

// ---- What must be seen --------------------------------------------------------------------------------------------------------

/**
 * Every picture the live content of [$db] asks the app to draw: url => where to look for it. Read from the public shapes, so a
 * picture that readers cannot get is not asked for.
 *
 * @return array<string, array{url: string, label: string, start: string}>
 */
function m4ScreenPictures(PDO $db): array
{
    $out = [];
    $add = static function (mixed $url, string $label, string $start) use (&$out): void {
        if (is_string($url) && $url !== '' && !isset($out[$url])) $out[$url] = ['url' => $url, 'label' => $label, 'start' => $start];
    };
    $published = $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
    $payload = is_string($published) ? json_decode($published, true, 64, JSON_THROW_ON_ERROR) : [];
    if ($payload !== []) {
        foreach (articleVisiblePayload($payload)['library']['articles'] ?? [] as $row) $add($row['coverImage'] ?? null, 'غلاف المقال ' . (string) ($row['id'] ?? ''), '/library/articles');
        foreach (libraryLinkSections($payload) as $section) {
            $id = (string) $section['id'];
            $add($section['cover'] ?? null, "غلاف السلسلة {$id}", '/library');
            foreach ($section['seasons'] ?? [] as $season) $add($season['cover'] ?? null, 'غلاف الموسم ' . (string) ($season['id'] ?? ''), '/library/s/' . rawurlencode($id));
        }
        foreach (quranM4Portraits($payload) as $id => $url) $add($url, "صورة القارئ {$id}", '/quran/recitations');
    }
    foreach (jrnPublicPayload($db, 'journeys', [])['journeys'] ?? [] as $row) {
        $cover = $row['cover'] ?? null;
        $add(is_string($cover) && str_starts_with($cover, '/') ? 'https://' . JRN_MEDIA_HOST . $cover : $cover, 'غلاف الرحلة ' . $row['id'], '/journeys');
    }
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hadith_items'")->fetchColumn()) {
        foreach ($db->query("SELECT i.id, r.body FROM hadith_items i JOIN hadith_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.published_revision WHERE i.kind = 'book'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $add(json_decode((string) $row['body'], true)['coverUrl'] ?? null, 'غلاف كتاب الحديث ' . $row['id'], '/library/hadith');
        }
    }
    return $out;
}

/** The pictures the change adds: each one must really be drawn before the change can be called seen. */
function m4ScreenNeeds(PDO $before, PDO $after): array
{
    return array_values(array_diff_key(m4ScreenPictures($after), m4ScreenPictures($before)));
}

/** The screen of the app the change is about. */
function m4ScreenStart(array $change, array $needs): string
{
    if (isset($change['start'])) return $change['start'];
    if ($needs !== []) return $needs[0]['start'];
    $post = $change['post'] ?? [];
    return match ($change['kind']) {
        'library' => '/library',
        'article' => '/library/articles',
        'publication' => str_starts_with((string) ($change['request']['ref'] ?? ''), 'article:') ? '/library/articles' : (str_starts_with((string) ($change['request']['ref'] ?? ''), 'card:') ? '/library' : '/home'),
        'journey', 'journey-release' => '/journeys/' . rawurlencode($change['journey']),
        'journey-lesson' => '/journeys',
        'curriculum', 'certificate', 'assessment', 'lifecycle' => '/academy',
        'queue' => ($post['kind'] ?? '') === 'journey' ? '/journeys' : '/academy',
        'gated' => match (true) {
            str_starts_with((string) $post['action'], 'fiqh_') => '/library/fiqh', str_starts_with((string) $post['action'], 'hadith_') => '/library/hadith',
            str_starts_with((string) $post['action'], 'academy_') => '/academy', default => '/home',
        },
        default => '/home',
    };
}

/**
 * A made-up learner for the lessons and exams of the copy: the first half finished, or everything finished. No real learner is
 * read: the server has none.
 *
 * @return array{lessons: list<string>, exams: list<array{id: string, version: int, score: int, total: int, passMark: int}>}
 */
function m4ScreenLearner(PDO $copy, string $kind): array
{
    $out = ['lessons' => [], 'quizzes' => [], 'exams' => []];
    $live = $kind === 'new' || !academyCatalogReady($copy) ? null : academyCatalogLive($copy);
    if ($live === null) return $out;
    $nodes = array_filter(academyCatalogNodes($live['outline']), static fn (array $n): bool => in_array($n['kind'], ['lesson', 'exam'], true));
    // Half of a learner is the first half in the order it is studied.
    if ($kind === 'half') $nodes = array_slice($nodes, 0, intdiv(count($nodes), 2), true);
    foreach ($nodes as $id => $node) {
        if ($node['kind'] === 'lesson') {
            $out['lessons'][] = (string) $id;
            if (is_array($node['quiz'] ?? null)) $out['quizzes'][] = ['id' => (string) $id, 'version' => (int) $live['version'], 'score' => (int) $node['quiz']['count'], 'total' => (int) $node['quiz']['count'], 'passMark' => (int) $node['quiz']['passMark']];
            continue;
        }
        $total = (int) ($node['questionCount'] ?? $node['questions'] ?? $node['passMark'] ?? 1);
        $out['exams'][] = ['id' => (string) $id, 'version' => (int) $live['version'], 'score' => max($total, (int) ($node['passMark'] ?? 1)), 'total' => $total, 'passMark' => (int) ($node['passMark'] ?? 1)];
    }
    return $out;
}
