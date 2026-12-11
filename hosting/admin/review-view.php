<?php
declare(strict_types=1);
// «قائمة المراجعة»: one read of what waits for a decision in every module. It reads the existing
// tables only, changes nothing, and every row opens the module's own page, where the decision is made.
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;

/**
 * Each group: title, page, count, up to five rows [label, chip HTML, href], and a line on what the group holds.
 * A group whose source cannot be read shows that, without stopping the rest of the page.
 */
$reviewGroups = [];
$reviewFailed = [];
$reviewAdd = static function (string $title, string $href, string $about, callable $read) use (&$reviewGroups, &$reviewFailed): void {
    try {
        [$count, $rows] = $read();
        $reviewGroups[] = ['title' => $title, 'href' => $href, 'about' => $about, 'count' => (int) $count, 'rows' => array_slice($rows, 0, 5)];
    } catch (Throwable $error) {
        error_log('review queue: ' . $title . ': ' . $error->getMessage());
        $reviewFailed[] = ['title' => $title, 'href' => $href];
    }
};
$reviewLink = static fn (string $section, array $query = []): string => './?' . http_build_query(['section' => $section] + $query);

if (canSee($user, 'history')) {
    $reviewAdd('تعديلات المكتبة قبل النشر', $reviewLink('history'), 'تعديلات في مسودة المكتبة لم تصل إلى التطبيق بعد. تُنشر من أعلى أي صفحة محتوى.',
        static function () use ($dirty, $publishedPayload, $publishableDraft, $db, $reviewLink): array {
            if (!$dirty) return [0, []];
            $changes = array_merge(libraryDiff($publishedPayload, $publishableDraft), episodeTextChanges($db));
            $rows = array_map(static fn (array $change): array => [
                (['added' => 'إضافة', 'removed' => 'حذف', 'changed' => 'تعديل'][$change['kind']] ?? 'تعديل') . ': '
                    . ($change['path'] !== '' ? $change['path'] : 'المكتبة'),
                adminChip('draft', 'غير منشور'), $reviewLink('history'),
            ], array_slice($changes, 0, 5));
            return [count($changes), $rows];
        });
}

if (canSee($user, 'chatgpt')) {
    $reviewAdd('طلبات نشر من ChatGPT و Claude', $reviewLink('chatgpt'), 'طلبات أرسلها مساعد متصل لنشر مسودة المكتبة، تنتظر قبولك أو رفضك.',
        static function () use ($db, $reviewLink): array {
            $count = agentPendingCount($db);
            if ($count === 0) return [0, []];
            $rows = [];
            foreach ($db->query("SELECT label, note FROM publish_requests WHERE status = 'pending' ORDER BY at DESC LIMIT 5") as $row) {
                $rows[] = [trim($row['label'] . ($row['note'] !== '' ? ' · ' . $row['note'] : '')), adminStateChip('pending'), $reviewLink('chatgpt')];
            }
            return [$count, $rows];
        });
}

if (canSee($user, 'fiqh_editor')) {
    $reviewAdd('مسائل فقهية جاهزة للنشر', $reviewLink('fiqh_editor'), 'مسودات مكتملة لا ينقصها حقل، لم تُنشر بعد أو فيها تعديل لم يُنشر.',
        static function () use ($db, $reviewLink): array {
            if (!fiqhAdminReady($db)) return [0, []];
            $ready = fiqhReadyToPublish($db, null, 200);
            $rows = array_map(static fn (array $state): array => [
                $state['title'], adminChip('draft', $state['everPublished'] ? 'تعديل غير منشور' : 'مسودة مكتملة'),
                $reviewLink('fiqh_editor', ['issue' => $state['id']]),
            ], array_slice($ready, 0, 5));
            return [count($ready), $rows];
        });
}

if (canSee($user, 'hadith_editor') && in_array($user['role'], HADITH_ROLES_REVIEW, true)) {
    $reviewAdd('ملاحظات مراجعة الحديث', $reviewLink('hadith_editor', ['tab' => 'archive']),
        'ملاحظات تحريرية على أحاديث، قيد المراجعة أو تحتاج تعديلًا أو تغيّر نصها بعد المراجعة.',
        static function () use ($db, $reviewLink): array {
            hadithReviewMigrate($db);
            $open = ['in_review', 'needs_changes', 'stale'];
            $counts = hadithReviewCounts($db, [], 'status');
            $count = array_sum(array_intersect_key($counts, array_flip($open)));
            if ($count === 0) return [0, []];
            $query = $db->query("SELECT hadith_id, field_path, status FROM hadith_reviews WHERE status IN ('in_review', 'needs_changes', 'stale') ORDER BY updated_at DESC LIMIT 5");
            $rows = [];
            foreach ($query as $row) {
                $rows[] = [$row['hadith_id'] . ' · ' . $row['field_path'], adminStateChip($row['status'], hadithReviewStatusLabel($row['status'])),
                    $reviewLink('hadith_editor', ['tab' => 'archive', 'id' => $row['hadith_id']])];
            }
            return [$count, $rows];
        });
}

if (canSee($user, 'academy')) {
    $reviewAdd('دروس الأكاديمية الجاهزة', $reviewLink('academy', ['tab' => 'lessons']),
        'دروس مكتملة الأجزاء ما زالت مسودة، ودروس منشورة فيها تعديل لم يُنشر.',
        static function () use ($db, $reviewLink): array {
            $waiting = array_filter(academyLessonCompleteness($db), static fn (array $lesson): bool =>
                ($lesson['status'] === 'draft' && $lesson['missing'] === []) || ($lesson['status'] === 'published' && $lesson['pendingChanges']));
            $rows = [];
            foreach (array_slice($waiting, 0, 5, true) as $id => $lesson) {
                $rows[] = [(string) $id, adminChip('draft', $lesson['status'] === 'draft' ? 'مسودة مكتملة' : 'تعديل غير منشور'),
                    $reviewLink('academy', ['tab' => 'lessons', 'kind' => 'lesson', 'id' => (string) $id])];
            }
            return [count($waiting), $rows];
        });
}

if (canSee($user, 'tafsir')) {
    $reviewAdd('نسخ التفاسير قيد المراجعة', $reviewLink('tafsir'), 'نسخ تفسير رُفعت وتنتظر قرار النشر.',
        static function () use ($db, $reviewLink): array {
            tafsirMigrate($db);
            $waiting = array_values(array_filter(tafsirVersions($db), static fn (array $version): bool => $version['status'] === 'review'));
            $rows = array_map(static fn (array $version): array => [$version['book_id'] . ' · ' . $version['version'], adminStateChip('review'),
                $reviewLink('tafsir')], array_slice($waiting, 0, 5));
            return [count($waiting), $rows];
        });
}

if (jrnAdminEnabled() && canSee($user, 'journeys')) {
    $reviewAdd('جلسات الرحلات', $reviewLink('journeys'), 'جلسات تنتظر المراجعة، أو طُلب تعديلها، أو تغيّرت بعد اعتمادها.',
        static function () use ($db, $reviewLink): array {
            $count = 0;
            $rows = [];
            foreach (jrnList($db) as $journey) {
                foreach (jrnSessionRows($db, $journey['id']) as $session) {
                    if (!in_array($session['review'], ['pending', 'stale', 'changes_requested'], true)) continue;
                    $count++;
                    $title = is_array($journey['title']) ? (string) ($journey['title']['ar'] ?? $journey['id']) : (string) $journey['title'];
                    $rows[] = [$title, $session['id'], $session['review'], $journey['id']];
                }
            }
            $rows = array_map(static fn (array $row): array => [$row[0] . ' · ' . $row[1], adminStateChip($row[2], JRN_REVIEW_LABELS[$row[2]]),
                $reviewLink('journeys', ['journey' => $row[3], 'view' => 'review', 'review' => $row[2]])], array_slice($rows, 0, 5));
            return [$count, $rows];
        });
}

if (canSee($user, 'relationships')) {
    $reviewAdd('علاقات تنتظر المراجعة العلمية', $reviewLink('relationships'), 'علاقات في المسودة لم تُعتمد علميًا أو فيها ما يمنع نشرها.',
        static function () use ($db, $reviewLink): array {
            $queue = array_values(array_filter(relationshipAll($db), static fn (array $row): bool => $row['publicationStatus'] === 'draft'
                && ($row['scientificReviewStatus'] !== 'approved' || $row['blockers'] !== [])));
            $rows = array_map(static fn (array $row): array => [$row['sourceId'] . ' ← ' . $row['targetId'],
                $row['blockers'] !== [] ? adminChip('changes', 'فيها ما يمنع النشر') : adminStateChip('pending'),
                $reviewLink('relationships')], array_slice($queue, 0, 5));
            return [count($queue), $rows];
        });
}

$reviewWaiting = array_values(array_filter($reviewGroups, static fn (array $group): bool => $group['count'] > 0));
$reviewClear = array_values(array_filter($reviewGroups, static fn (array $group): bool => $group['count'] === 0));
$reviewTotal = array_sum(array_column($reviewWaiting, 'count'));
?>
<section class="panel review-summary" aria-labelledby="review-title">
  <h2 id="review-title"><?= $reviewTotal > 0 ? 'ما ينتظر قرارًا: ' . e(arabicDigits((string) $reviewTotal)) : 'لا شيء ينتظر قرارًا الآن' ?></h2>
  <p>هذه الصفحة تقرأ فقط. القرار يُتخذ في صفحة كل قسم كما هو الآن، وكل سطر هنا يفتحها.</p>
  <ul class="state-legend" aria-label="معاني الحالات">
    <?php foreach (ADMIN_STATES as $state => $label): ?><li><?= adminChip($state, $label) ?></li><?php endforeach; ?>
  </ul>
</section>

<?php foreach ($reviewWaiting as $group): ?>
  <section class="panel review-group">
    <header class="review-group-head">
      <h2><a href="<?= e($group['href']) ?>"><?= e($group['title']) ?></a></h2>
      <strong class="review-count"><?= e(arabicDigits((string) $group['count'])) ?></strong>
    </header>
    <p><?= e($group['about']) ?></p>
    <ul class="review-rows">
      <?php foreach ($group['rows'] as [$label, $chip, $href]): ?>
        <li><a href="<?= e($href) ?>"><bdi><?= e($label) ?></bdi></a><?= $chip ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($group['count'] > count($group['rows'])): ?>
      <p><a href="<?= e($group['href']) ?>">عرض الكل في صفحة القسم (<?= e(arabicDigits((string) $group['count'])) ?>)</a></p>
    <?php endif; ?>
  </section>
<?php endforeach; ?>

<?php if ($reviewClear !== [] || $reviewFailed !== []): ?>
  <section class="panel" aria-labelledby="review-clear-title">
    <h2 id="review-clear-title">لا شيء ينتظر هنا</h2>
    <ul class="review-clear">
      <?php foreach ($reviewClear as $group): ?><li><a href="<?= e($group['href']) ?>"><?= e($group['title']) ?></a></li><?php endforeach; ?>
      <?php foreach ($reviewFailed as $group): ?><li><a href="<?= e($group['href']) ?>"><?= e($group['title']) ?></a> · تعذّرت قراءتها الآن، افتح القسم مباشرة</li><?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
