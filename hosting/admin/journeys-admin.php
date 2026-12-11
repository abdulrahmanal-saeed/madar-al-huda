<?php
declare(strict_types=1);

/*
 * Dashboard review queue for journeys. The owner previews each session draft
 * and its media, then approves or asks for changes on that exact revision.
 * There is no text editor: corrections are made in the source documents and
 * imported again. Approving publishes nothing.
 */

require_once __DIR__ . '/journeys-model.php';

const JRN_PAGE_SIZE = 20;
const JRN_REVIEW_LABELS = ['no_draft' => 'بلا مسودة', 'pending' => 'بانتظار المراجعة', 'changes_requested' => 'مطلوب تعديل',
    'stale' => 'تغيّرت بعد الاعتماد', 'approved' => 'معتمدة'];

function jrnAdminEnabled(): bool
{
    return getenv('MADAR_JOURNEYS_ADMIN') === '1';
}

function jrnAdminAction(PDO $db, array $user, string $action): array
{
    if (!jrnAdminEnabled() || ($user['role'] ?? null) !== 'owner') {
        throw new InvalidArgumentException('هذا الإجراء متاح لمالك الموقع فقط.');
    }
    if ($action !== 'jrn_review') {
        throw new InvalidArgumentException('إجراء غير صالح للرحلات.');
    }
    if (field('owner_confirmed') !== 'yes') {
        throw new InvalidArgumentException('أكّد القرار قبل حفظه.');
    }
    $revision = field('revision');
    if (!jrnIsId(field('journey')) || !jrnIsId(field('target_id')) || preg_match('/^\d{1,9}$/D', $revision) !== 1
        || preg_match('/^[a-f0-9]{64}$/D', field('hash')) !== 1) {
        throw new InvalidArgumentException('بيانات المراجعة غير صالحة.');
    }
    return jrnRecordDecision($db, field('journey'), field('target'), field('target_id'), (int) $revision,
        field('hash'), field('decision'), field('note'), 'user:' . (int) $user['id']);
}

/** The decision form for one exact draft revision. */
function jrnDecisionForm(string $journeyId, string $target, string $id, int $revision, string $hash): void
{
    ?>
    <form method="post" class="journey-review">
      <?php controls('jrn_review'); ?>
      <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
      <input type="hidden" name="target" value="<?= e($target) ?>">
      <input type="hidden" name="target_id" value="<?= e($id) ?>">
      <input type="hidden" name="revision" value="<?= $revision ?>">
      <input type="hidden" name="hash" value="<?= e($hash) ?>">
      <label>ملاحظة للمراجعة <textarea name="note" maxlength="<?= JRN_MAX_NOTE ?>" rows="2"></textarea></label>
      <label><input type="checkbox" name="owner_confirmed" value="yes" required> راجعتُ هذه النسخة</label>
      <button name="decision" value="approved">اعتماد هذه النسخة</button>
      <button name="decision" value="changes_requested">طلب تعديل</button>
    </form>
    <?php
}

function jrnAdminView(PDO $db): void
{
    $journeys = jrnList($db);
    $journeyId = is_string($_GET['journey'] ?? null) && jrnIsId($_GET['journey']) ? $_GET['journey'] : JRN_TAFSIR_ID;
    $entry = jrnDefinition($db, $journeyId);
    if ($entry === null) {
        $journeyId = JRN_TAFSIR_ID;
        $entry = jrnDefinition($db, $journeyId);
    }
    $filter = is_string($_GET['review'] ?? null) && isset(JRN_REVIEW_LABELS[$_GET['review']]) ? $_GET['review'] : 'pending';
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $rows = jrnSessionRows($db, $journeyId);
    $readiness = jrnReadiness($db, $journeyId);
    $matching = array_values(array_filter($rows, static fn (array $row): bool => $row['review'] === $filter));
    $shown = array_slice($matching, ($page - 1) * JRN_PAGE_SIZE, JRN_PAGE_SIZE);
    $link = static fn (array $query): string => '?' . http_build_query(['section' => 'journeys', 'journey' => $journeyId] + $query);
    ?>
    <h2>الرحلات الإيمانية: المراجعة</h2>
    <p role="note">الاعتماد يسجّل قرارك على هذه النسخة بالذات، ولا ينشر شيئًا. النشر خطوة منفصلة بعد اكتمال المراجعة.
      لا يوجد محرر نصوص هنا: التصحيح يكون في المستند الأصلي ثم يُستورد من جديد.</p>
    <nav aria-label="الرحلات">
      <ul>
        <?php foreach ($journeys as $journey): ?>
          <li><a href="?<?= e(http_build_query(['section' => 'journeys', 'journey' => $journey['id']])) ?>"
            <?= $journey['id'] === $journeyId ? 'aria-current="page"' : '' ?>><?= e($journey['title']['ar']) ?></a>
            · <?= $journey['sessions'] ?> جلسة</li>
        <?php endforeach ?>
      </ul>
    </nav>
    <h3><?= e($entry['definition']['title']['ar']) ?></h3>
    <p>معتمدة <?= $readiness['reviews']['approved'] ?> من <?= $readiness['sessions'] ?>
      · بانتظار المراجعة <?= $readiness['reviews']['pending'] ?>
      · مطلوب تعديل <?= $readiness['reviews']['changes_requested'] ?>
      · تغيّرت بعد الاعتماد <?= $readiness['reviews']['stale'] ?>
      · بلا مسودة <?= $readiness['reviews']['no_draft'] ?>
      · وسائط بانتظار المراجعة <?= $readiness['media']['pending'] ?></p>
    <?php if ($readiness['definitionIssues'] !== []): ?>
      <ul><?php foreach ($readiness['definitionIssues'] as $issue): ?><li><bdi><?= e($issue) ?></bdi></li><?php endforeach ?></ul>
    <?php endif ?>
    <nav aria-label="حالة المراجعة">
      <?php foreach (JRN_REVIEW_LABELS as $state => $label): ?>
        <a href="<?= e($link(['review' => $state])) ?>" <?= $state === $filter ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach ?>
    </nav>
    <?php if ($shown === []): ?>
      <p>لا توجد جلسات في هذه الحالة.</p>
    <?php endif ?>
    <?php foreach ($shown as $row): ?>
      <?php $draft = jrnSessionDraft($db, $journeyId, $row['id']); ?>
      <article class="journey-session">
        <h4><bdi><?= e($row['id']) ?></bdi>
          <?php if (isset($draft['title'])): ?> · <?= e($draft['title']['ar']) ?><?php endif ?>
          · <?= e(JRN_REVIEW_LABELS[$row['review']]) ?></h4>
        <?php if (isset($draft['decision']['note']) && $draft['decision']['note'] !== ''): ?>
          <p>آخر ملاحظة: <?= e($draft['decision']['note']) ?></p>
        <?php endif ?>
        <?php foreach ($draft['documents'] ?? [] as $doc): ?>
          <details>
            <summary><?= e($doc['title'] ?? ('مستند ' . (string) ($doc['kind'] ?? ''))) ?></summary>
            <div dir="auto" class="journey-preview"><?= nl2br(e($doc['plainText']), false) ?></div>
          </details>
        <?php endforeach ?>
        <?php if ($draft['hash'] !== null): ?>
          <?php jrnDecisionForm($journeyId, 'session', $row['id'], $draft['draftRevision'], $draft['hash']); ?>
        <?php endif ?>
      </article>
    <?php endforeach ?>
    <?php if (count($matching) > $page * JRN_PAGE_SIZE): ?>
      <a href="<?= e($link(['review' => $filter, 'page' => $page + 1])) ?>">الصفحة التالية</a>
    <?php endif ?>
    <?php $media = jrnMediaRows($db, $journeyId); ?>
    <?php if ($media !== []): ?>
      <h3>الوسائط</h3>
      <?php $decisions = jrnLatestDecisions($db, $journeyId, 'media'); ?>
      <?php foreach ($media as $id => $row): ?>
        <?php $state = jrnReviewState($decisions[$id] ?? null, $row['hash']); ?>
        <article class="journey-media">
          <h4><bdi><?= e($id) ?></bdi> · <?= e($row['item']['title']) ?> · <?= e(JRN_REVIEW_LABELS[$state]) ?></h4>
          <p><bdi><?= e($row['sessionId']) ?></bdi> · <?= e($row['item']['format']) ?> · <?= e($row['item']['language']) ?>
            · <?= number_format($row['item']['bytes']) ?> بايت · الحقوق: <?= e($row['item']['rights']) ?></p>
          <p><bdi dir="ltr"><?= e($row['item']['url']) ?></bdi></p>
          <?php if ($state !== 'approved'): ?>
            <?php jrnDecisionForm($journeyId, 'media', $id, 0, $row['hash']); ?>
          <?php endif ?>
        </article>
      <?php endforeach ?>
    <?php endif ?>
    <?php
}
