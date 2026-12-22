<?php
declare(strict_types=1);
// Unified queue. Only the owner can submit publication decisions.
if (!defined('MADAR_ADMIN') || !$active || $user === null) exit;
require_once __DIR__ . '/review-selection.php';
$reviewOwner = $user['role'] === 'owner';
$reviewPage = max(1, min(100000, (int) ($_GET['queue_page'] ?? 1)));
$reviewFocus = is_string($_GET['queue'] ?? null) ? $_GET['queue'] : '';
$reviewStateFilter = is_string($_GET['state'] ?? null) && isset(ADMIN_STATES[$_GET['state']]) ? $_GET['state'] : '';
/** The shown state of a queue row, read from the chip every module already renders. */
$reviewRowState = static function (array $row): string {
    return preg_match('/class="state state-([a-z]+)"/', (string) ($row[1] ?? ''), $match) && isset(ADMIN_STATES[$match[1]])
        ? $match[1] : 'draft';
};
$reviewGroups = [];
$reviewFailed = [];
$reviewAdd = static function (string $title, string $href, string $about, callable $read, string $kind = '', array $journey = []) use ($db, &$reviewGroups, &$reviewFailed, $reviewOwner, $reviewPage, $reviewFocus, $reviewStateFilter, $reviewRowState): void {
    try {
        [$count, $rows] = $read();
        $key = $kind . ($journey['id'] ?? '');
        $size = !$reviewOwner || !$kind ? 5 : ($kind === 'journey' ? 200 : 50);
        if ($kind === 'relations') {
            $cache = [];
            foreach ($rows as $i => $item) {
                $relation = $item[4];
                unset($rows[$i][4]);
                $gate = reviewRelationGate($db, $relation, $cache);
                if ($gate['reason'] === '') continue;
                $approved = $relation['scientificReviewStatus'] === 'approved';
                if ($gate['blocked'] || $approved) $rows[$i][3] = null;
                $rows[$i][1] = adminChip('changes', $gate['reason'] . ($gate['blocked'] ? '' :
                    ($approved ? ' · معتمدة بانتظار النشر' : ' · متاحة للاعتماد فقط')));
            }
        }
        $total = $count;
        $allRows = $rows;
        if ($reviewStateFilter !== '') {
            $rows = array_values(array_filter($allRows, static fn (array $row): bool => $reviewRowState($row) === $reviewStateFilter));
            $count = count($rows);
        }
        $pages = max(1, (int) ceil($count / $size));
        $page = $reviewFocus === $key ? min($pages, $reviewPage) : 1;
        $rows = array_slice($rows, ($page - 1) * $size, $size);
        $reviewGroups[] = compact('title','href','about','count','total','allRows','size','rows','kind','journey','key','page','pages');
    } catch (Throwable $error) {
        error_log('review queue: ' . $title . ': ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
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
            ], $changes);
            return [count($changes), $rows];
        });
}

if (canSee($user, 'chatgpt')) {
    $reviewAdd('طلبات نشر من ChatGPT و Claude', $reviewLink('chatgpt'), 'طلبات أرسلها مساعد متصل لنشر مسودة المكتبة، تنتظر قبولك أو رفضك.',
        static function () use ($db, $reviewLink): array {
            $count = agentPendingCount($db);
            if ($count === 0) return [0, []];
            $rows = [];
            foreach ($db->query("SELECT label, note FROM publish_requests WHERE status = 'pending' ORDER BY at DESC") as $row) {
                $rows[] = [trim($row['label'] . ($row['note'] !== '' ? ' · ' . $row['note'] : '')), adminStateChip('pending'), $reviewLink('chatgpt')];
            }
            return [$count, $rows];
        });
}

if (canSee($user, 'fiqh_editor')) {
    $reviewAdd('مسائل فقهية جاهزة للنشر', $reviewLink('fiqh_editor'), 'مسودات مكتملة لا ينقصها حقل، لم تُنشر بعد أو فيها تعديل لم يُنشر.',
        static function () use ($db, $reviewLink): array {
            if (!fiqhAdminReady($db)) return [0, []];
            $ready = fiqhReadyToPublish($db, null, 10000);
            $rows = array_map(static fn (array $state): array => [
                $state['title'], adminChip('draft', $state['everPublished'] ? 'تعديل غير منشور' : 'مسودة مكتملة'),
                $reviewLink('fiqh_editor', ['issue' => $state['id']]), implode('|', [$state['id'], $state['revision'], $state['event']]),
            ], $ready);
            return [count($ready), $rows];
        }, 'fiqh');
}

if (canSee($user, 'hadith_editor') && in_array($user['role'], HADITH_ROLES_REVIEW, true)) {
    $reviewAdd('ملاحظات مراجعة الحديث', $reviewLink('hadith_editor', ['tab' => 'archive']),
        'ملاحظات تحريرية على أحاديث، قيد المراجعة أو تحتاج تعديلًا أو تغيّر نصها بعد المراجعة. اعتماد الملاحظة لا ينشر الحديث.',
        static function () use ($db, $reviewLink): array {
            return hadithQueueRows($db, $reviewLink);
        }, 'hadith');
}

if (canSee($user, 'academy')) {
    $reviewAdd('دروس الأكاديمية الجاهزة', $reviewLink('academy', ['tab' => 'lessons']),
        'دروس مكتملة الأجزاء ما زالت مسودة، ودروس منشورة فيها تعديل لم يُنشر. يُنشر الدرس مع مكوّناته.',
        static function () use ($db, $reviewLink): array {
            $waiting = array_filter(academyLessonCompleteness($db), static fn (array $lesson): bool =>
                ($lesson['status'] === 'draft' && $lesson['missing'] === []) || ($lesson['status'] === 'published' && $lesson['pendingChanges']));
            $rows = [];
            foreach ($waiting as $id => $lesson) {
                try {
                    $token = $id . ':' . academyPublicationSnapshot(academyPublicationBundle($db, (string) $id));
                } catch (InvalidArgumentException) {
                    $token = null;
                }
                $rows[] = [(string) $id, adminChip('draft', $lesson['status'] === 'draft' ? 'مسودة مكتملة' : 'تعديل غير منشور'),
                    $reviewLink('academy', ['tab' => 'lessons', 'kind' => 'lesson', 'id' => (string) $id]),
                    $token];
            }
            return [count($waiting), $rows];
        }, 'academy');
}

if (canSee($user, 'tafsir')) {
    $reviewAdd('نسخ التفاسير قيد المراجعة', $reviewLink('tafsir'), 'نسخ تفسير رُفعت وتنتظر قرار النشر.',
        static function () use ($db, $reviewLink): array {
            tafsirMigrate($db);
            $waiting = array_values(array_filter(tafsirVersions($db), static fn (array $version): bool => $version['status'] === 'review'));
            $rows = array_map(static fn (array $version): array => [$version['book_id'] . ' · ' . $version['version'], adminStateChip('review'),
                $reviewLink('tafsir'), $version['book_id'] . '|' . $version['version']], $waiting);
            return [count($waiting), $rows];
        }, 'tafsir');
}

if (jrnAdminEnabled() && canSee($user, 'journeys')) {
    try {
        foreach (jrnList($db) as $journey) {
            $jid = $journey['id'];
            $link = $reviewLink('journeys', ['journey' => $jid]);
            $title = $journey['title']['ar'] ?? $jid;
            $about = $journey['builtIn'] ? 'اعتماد الجلسات هنا، وإصدار ختمة التفسير من صفحتها.' :
                'اعتمد الجلسات على دفعات أو حدّد كل المتبقي لنشر الرحلة كاملة وإظهارها في الرئيسية. لا تظهر رحلة ناقصة.';
            $reviewAdd('جلسات الرحلات · ' . $title, $link, $about, static function () use ($db, $jid, $link, $journey): array {
                $rows = [];
                $heads = jrnSessionHeads($db, $jid, true);
                $release = jrnCurrentRelease($db, $jid);
                $needsRelease = !$release || $release['definitionRevision'] !== $journey['definitionRevision'];
                $approved = 0;
                foreach (jrnSessionRows($db, $jid) as $item) {
                    $sid = $item['id'];
                    if ($item['review'] === 'no_draft') continue;
                    if ($item['review'] === 'approved') {
                        $approved++;
                        if (($release['sessions'][$sid]['hash'] ?? '') !== $heads[$sid]['hash']) $needsRelease = true;
                        continue;
                    }
                    $body = qtjReadJson($heads[$sid]['body']);
                    $rows[] = [$sid . ' · ' . ($body['title']['ar'] ?? $sid), adminStateChip($item['review'], JRN_REVIEW_LABELS[$item['review']]),
                        $link . '&review=' . $item['review'], $sid, $body['documents'] ?? []];
                }
                if (!$rows && !$journey['builtIn'] && $needsRelease && $approved === $journey['sessions']) {
                    $rows[] = ['الرحلة كاملة جاهزة لفحص النشر', adminStateChip('approved'), $link . '&view=manage', null];
                }
                return [count($rows), $rows];
            }, 'journey', $journey + ['stamp' => reviewJourneyStamp($db, $jid)]);
        }
    } catch (Throwable $err) {
        error_log('Journey queue: ' . get_class($err) . ' at ' . basename($err->getFile()) . ':' . $err->getLine());
        $reviewFailed[] = ['title' => 'جلسات الرحلات', 'href' => $reviewLink('journeys')];
    }
}

if (canSee($user, 'relationships')) {
    $reviewAdd('علاقات تنتظر المراجعة والنشر', $reviewLink('relationships'), 'اعتماد ونشر المحدد ينشر الجاهز فقط ويحفظ اعتماد الباقي دون نشر. بعد نشر المصدر والهدف، حدّد العلاقة المعتمدة وانشرها. لا يحدث نشر تلقائي.',
        static function () use ($db, $reviewLink): array {
            $rows = [];
            $blockedRows = [];
            foreach (relationshipAll($db) as $row) {
                if ($row['publicationStatus'] !== 'draft' || $row['readOnly']) continue;
                $blocked = (bool) array_diff($row['blockers'], ['the source is not published', 'the target is not published']);
                $item = [$row['sourceId'] . ' ← ' . $row['targetId'] . ' · ' . ($row['description']['ar'] ?: $row['relationType']),
                    $blocked ? adminChip('changes', 'فيها ما يمنع النشر') : adminStateChip($row['scientificReviewStatus']),
                    $reviewLink('relationships', ['q' => $row['id']]), $blocked ? null : $row['id'] . '|' . $row['revision'], $row];
                if ($blocked) $blockedRows[] = $item;
                else $rows[] = $item;
            }
            return [count($rows) + count($blockedRows), array_merge($rows, $blockedRows)];
        }, 'relations');
}

$reviewStateTotals = array_fill_keys(array_keys(ADMIN_STATES), 0);
foreach ($reviewGroups as $group) {
    foreach ($group['allRows'] as $row) $reviewStateTotals[$reviewRowState($row)]++;
}
$reviewTotal = array_sum(array_column($reviewGroups, 'total'));
$reviewWaiting = array_values(array_filter($reviewGroups, static fn (array $group): bool => $group['count'] > 0));
$reviewClear = $reviewStateFilter === '' ? array_values(array_filter($reviewGroups, static fn (array $group): bool => $group['count'] === 0)) : [];
$reviewFilteredEmpty = $reviewStateFilter !== '' && $reviewWaiting === [] && $reviewTotal > 0;
?>
<section class="panel review-summary" aria-labelledby="review-title">
  <h2 id="review-title"><?= $reviewTotal > 0 ? 'ما ينتظر قرارًا: ' . e(arabicDigits((string) $reviewTotal)) : 'لا شيء ينتظر قرارًا الآن' ?></h2>
  <p><?= $reviewOwner ? 'حدّد العناصر داخل كل قسم وأكّد قرارك. التحديد يخص الصفحة الحالية فقط. تظل تعديلات المكتبة وطلبات النشر في صفحاتها لأنها تخص نسخة المكتبة كاملة.' : 'افتح العنصر من صفحته لمراجعته.' ?></p>
  <ul class="state-legend" aria-label="تصفية الحالات">
    <li><a class="state state-all state-filter<?= $reviewStateFilter === '' ? ' is-active' : '' ?>" href="<?= e($reviewLink('review')) ?>"<?= $reviewStateFilter === '' ? ' aria-current="true"' : '' ?>>الكل <span class="state-filter-count"><?= e(arabicDigits((string) $reviewTotal)) ?></span></a></li>
    <?php foreach (ADMIN_STATES as $state => $label): $stateCount = $reviewStateTotals[$state]; ?>
      <li><a class="state state-<?= e($state) ?> state-filter<?= $reviewStateFilter === $state ? ' is-active' : '' ?><?= $stateCount === 0 ? ' is-empty' : '' ?>" href="<?= e($reviewLink('review', ['state' => $state])) ?>"<?= $reviewStateFilter === $state ? ' aria-current="true"' : '' ?>><?= e($label) ?> <span class="state-filter-count"><?= e(arabicDigits((string) $stateCount)) ?></span></a></li>
    <?php endforeach ?>
  </ul>
</section>

<?php if ($reviewFilteredEmpty): ?>
  <section class="panel" aria-labelledby="review-filter-empty-title">
    <h2 id="review-filter-empty-title">لا عناصر بحالة «<?= e(ADMIN_STATES[$reviewStateFilter]) ?>» الآن</h2>
    <p><a href="<?= e($reviewLink('review')) ?>">عرض كل ما ينتظر قرارًا (<?= e(arabicDigits((string) $reviewTotal)) ?>)</a></p>
  </section>
<?php endif ?>

<?php if (is_array($reviewQueuePreview ?? null)):
    $rq = $reviewQueuePreview;
    $rqSim = $rq['simulation'];
    $rqPost = $rq['post'];
    $rqLabels = ['starts_listing' => 'يبدأ بالظهور', 'stops_listing' => 'يتوقف عن الظهور', 'changes' => 'يتغيّر', 'changes_revision' => 'تتغير النسخة المنشورة'];
    $rqDiff = $rq['kind'] === 'journey' ? $rqSim['diff']['journeys'] : $rqSim['changes']; ?>
  <section class="panel" id="queue-publish-preview" aria-labelledby="queue-publish-preview-title">
    <h2 id="queue-publish-preview-title">معاينة النشر قبل التنفيذ — لم يتغيّر شيء بعد</h2>
    <?php if (!$rqSim['ok']): ?>
      <p role="alert"><strong>لا يمكن المتابعة:</strong></p>
      <ul><?php foreach ($rqSim['errors'] as $problem): ?><li><?= e($problem) ?></li><?php endforeach ?></ul>
    <?php endif ?>
    <ul><?php foreach ($rqDiff as $key => $change): ?>
      <li><bdi><?= e((string) $key) ?></bdi> — <?= e($rqLabels[$change['change']] ?? $change['change']) ?></li>
    <?php endforeach ?></ul>
    <?php if ($rq['kind'] === 'journey' && $rqSim['ok']): ?>
      <ul><?php foreach ($rqSim['diff']['sessions'] as $key => $change): ?>
        <li><bdi><?= e((string) $key) ?></bdi> — <?= e($change['change']) ?> · القارئ القديم: <bdi><?= e(implode('/', array_merge($change['oldReader']['after']['ar'] ?? [], $change['oldReader']['after']['en'] ?? []))) ?></bdi></li>
      <?php endforeach ?></ul>
      <?php if (($rqSim['settings']['before'] ?? null) !== ($rqSim['settings']['after'] ?? null)): ?>
        <p role="note">ستتغيّر خيارات التفعيل والظهور لهذه الرحلة كما في السلوك القديم قبل أول قرار صريح منك: تفعيل وإظهار في الرئيسية.</p>
      <?php else: ?><p role="note">خيارات التفعيل والظهور تبقى كما اخترتها.</p><?php endif ?>
    <?php endif ?>
    <p>هذه محاكاة على الخادم تنفّذ الإجراء الحقيقي ثم تتراجع، ولا تدّعي تطابق شاشات Flutter. التأكيد لمرة واحدة وينتهي بعد 15 دقيقة.</p>
    <?php m4ScreenButton(['kind' => 'queue', 'post' => $rqPost]); ?>
    <?php m4PreviewBlockedNotice($rq['publication'] ?? null); ?>
    <?php if ($rq['confirmation'] !== null): ?>
      <form method="post"><?php controls('review_selected'); ?>
        <input type="hidden" name="kind" value="<?= e($rqPost['kind']) ?>"><input type="hidden" name="decision" value="publish"><input type="hidden" name="note" value="<?= e($rqPost['note']) ?>">
        <?php if ($rqPost['journey'] !== ''): ?><input type="hidden" name="journey" value="<?= e($rqPost['journey']) ?>"><input type="hidden" name="stamp" value="<?= e($rqPost['stamp']) ?>"><?php endif ?>
        <?php foreach ($rqPost['picked'] as $picked): ?><input type="hidden" name="picked[]" value="<?= e($picked) ?>"><?php endforeach ?>
        <input type="hidden" name="m4_token" value="<?= e($rq['confirmation']['token']) ?>">
        <label><input type="checkbox" required name="confirmed" value="yes"> راجعت المعاينة وأؤكد النشر</label>
        <button class="primary">نشر</button>
      </form>
    <?php endif ?>
  </section>
<?php endif ?>

<?php foreach ($reviewWaiting as $index => $group):
    $form = 'queue-' . $index;
    $kind = $group['kind'];
    $journey = $group['journey'];
    $releaseOnly = $kind === 'journey' && !$group['journey']['builtIn'] && count($group['rows']) === 1 && !isset($group['rows'][0][3]);
    $selectable = $reviewOwner && $kind !== '' && ($releaseOnly || array_filter(array_column($group['rows'], 3)));
    $anchor = 'review-' . $group['key'];
    ?>
  <section class="panel review-group" id="<?= e($kind ? $anchor : $form) ?>" aria-labelledby="<?= $form ?>-title">
    <header class="review-group-head">
      <h2 id="<?= $form ?>-title"><a href="<?= e($group['href']) ?>"><?= e($group['title']) ?></a></h2>
      <strong class="review-count"><?= e(arabicDigits((string) $group['count'])) ?></strong>
    </header>
    <p><?= e($group['about']) ?></p>
    <?php if ($selectable): ?>
      <form method="post" id="<?= $form ?>" class="queue-actions" <?= $releaseOnly ? '' : 'data-bulk' ?>>
        <?php controls('review_selected'); ?>
        <input type="hidden" name="kind" value="<?= e($kind) ?>">
        <?php if ($journey): ?>
          <input type="hidden" name="journey" value="<?= e($journey['id']) ?>">
          <input type="hidden" name="stamp" value="<?= e($journey['stamp']) ?>">
        <?php endif ?>
        <?php if (!$releaseOnly): ?>
          <label hidden><input type="checkbox" data-bulk-all> تحديد الكل في الصفحة</label>
          <span data-bulk-count role="status"></span>
        <?php endif ?>
        <?php if (in_array($kind, ['journey', 'relations', 'hadith'], true) && !$releaseOnly): ?>
          <label>ملاحظة اختيارية <input name="note" maxlength="500" type="text"></label>
          <button name="decision" value="approve" data-bulk-submit>اعتماد المحدد</button>
        <?php endif ?>
        <?php if ($kind !== 'hadith' && empty($journey['builtIn'])): ?>
          <button <?= in_array($kind, ['journey', 'academy'], true) ? 'name="action" value="review_selected_preview"' : 'name="decision" value="publish"' ?> data-bulk-submit class="primary"><?= $releaseOnly ? 'نشر الرحلة' :
            ($journey ? 'اعتماد المحدد ونشر الرحلة كاملة' : 'اعتماد ونشر المحدد') ?></button>
        <?php endif ?>
        <label><input type="checkbox" required name="confirmed" value="yes"> <?= $kind === 'relations' ? 'أؤكد المراجعة العلمية للعلاقات المحددة' : 'أؤكد قراري لهذا القسم' ?></label>
      </form>
    <?php endif ?>
    <ul class="review-rows queue-items">
      <?php foreach ($group['rows'] as $row): [$label, $chip, $href] = $row; ?>
        <li>
          <?php if ($selectable && isset($row[3])): ?>
            <input type="checkbox" form="<?= $form ?>" data-bulk-item name="picked[]" value="<?= e($row[3]) ?>" aria-label="<?= e($label) ?>">
          <?php endif ?>
          <div>
            <a href="<?= e($href) ?>"><bdi><?= e($label) ?></bdi></a>
            <?php if (!empty($row[4])): ?>
              <details><summary>قراءة الجلسة باللغتين</summary>
                <?php foreach ($row[4] as $doc): ?>
                  <p dir="auto" lang="<?= e($doc['language']) ?>"><?= e($doc['plainText']) ?></p>
                <?php endforeach ?>
              </details>
            <?php endif ?>
          </div><?= $chip ?>
        </li>
      <?php endforeach ?>
    </ul>
    <?php if ($reviewOwner && $kind && $group['pages'] > 1): ?>
      <nav class="queue-actions" aria-label="صفحات <?= e($group['title']) ?>">
        <span>صفحة <?= $group['page'] ?> من <?= $group['pages'] ?></span>
        <?php foreach ([-1 => 'السابق', 1 => 'التالي'] as $delta => $name):
            $next = $group['page'] + $delta;
            if ($next < 1 || $next > $group['pages']) continue; ?>
          <?php $pageQuery = ['queue' => $group['key'], 'queue_page' => $next] + ($reviewStateFilter !== '' ? ['state' => $reviewStateFilter] : []); ?>
          <a href="<?= e($reviewLink('review', $pageQuery) . '#' . $anchor) ?>"><?= $name ?></a>
        <?php endforeach ?>
      </nav>
    <?php elseif ($group['count'] > count($group['rows'])): ?>
      <p><a href="<?= e($group['href']) ?>">عرض الكل في صفحة القسم (<?= e(arabicDigits((string) $group['count'])) ?>)</a></p>
    <?php endif ?>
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
