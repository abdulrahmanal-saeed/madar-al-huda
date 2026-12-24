<?php
declare(strict_types=1);

require_once __DIR__ . '/status-ui.php';

/*
 * Dashboard section for journeys, owner only, behind MADAR_JOURNEYS_ADMIN.
 *
 * Review: the owner previews each session draft and its media, then approves
 * or asks for changes on that exact revision. There is no text editor:
 * corrections are made in the source documents and imported again.
 * Approving publishes nothing.
 *
 * Manage: availability settings, the journey's own labels, session order,
 * definition history and the release decision.
 *
 * Import: a journey package is previewed first, saved as private drafts with
 * the preview's token and the owner's confirmation, and can be rolled back.
 */

require_once __DIR__ . '/journeys-imports.php';
require_once __DIR__ . '/journeys-admin-m4.php';

const JRN_PAGE_SIZE = 20;
/** Every dashboard action. None of them publishes or deploys. */
const JRN_ADMIN_ACTIONS = ['jrn_review', 'jrn_import_preview', 'jrn_import_commit', 'jrn_import_rollback', 'jrn_settings',
    'jrn_details', 'jrn_move', 'jrn_revert', 'jrn_release', 'jrn_withdraw'];
const JRN_REVIEW_LABELS = ['no_draft' => 'بلا مسودة', 'pending' => 'قيد المراجعة', 'changes_requested' => 'تحتاج تعديلًا',
    'stale' => 'تغيّرت بعد الاعتماد', 'approved' => 'معتمد'];

function jrnAdminEnabled(): bool
{
    // The hosted dashboard enables this owner-only section. An explicit
    // deployment setting still wins. CLI jobs and MCP get no new access.
    $flag = getenv('MADAR_JOURNEYS_ADMIN');
    return $flag === false ? defined('MADAR_JOURNEYS_DASHBOARD') && MADAR_JOURNEYS_DASHBOARD : $flag === '1';
}

function jrnAdminAction(PDO $db, array $user, string $action): array
{
    if (!jrnAdminEnabled() || ($user['role'] ?? null) !== 'owner') {
        throw new InvalidArgumentException('هذا الإجراء متاح لمالك الموقع فقط.');
    }
    if (jrnM4Handles($action)) return jrnM4Action($db, $user, $action);
    if (!in_array($action, JRN_ADMIN_ACTIONS, true)) {
        throw new InvalidArgumentException('إجراء غير صالح للرحلات.');
    }
    $actor = 'user:' . (int) $user['id'];
    $journey = field('journey');
    $confirmed = field('owner_confirmed') === 'yes';
    $expected = static function (): int {
        $value = field('expected');
        if (preg_match('/^\d{1,9}$/D', $value) !== 1) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد المحاولة.');
        return (int) $value;
    };
    if ($action === 'jrn_review' && !$confirmed) throw new InvalidArgumentException('أكّد القرار قبل حفظه.');
    if (!in_array($action, ['jrn_import_preview', 'jrn_import_commit', 'jrn_import_rollback'], true) && !jrnIsId($journey)) {
        throw new InvalidArgumentException('رحلة غير معروفة.');
    }
    switch ($action) {
        case 'jrn_review':
            $revision = field('revision');
            if (!jrnIsId(field('target_id')) || preg_match('/^\d{1,9}$/D', $revision) !== 1
                || preg_match('/^[a-f0-9]{64}$/D', field('hash')) !== 1) {
                throw new InvalidArgumentException('بيانات المراجعة غير صالحة.');
            }
            return jrnRecordDecision($db, $journey, field('target'), field('target_id'), (int) $revision,
                field('hash'), field('decision'), field('note'), $actor);
        case 'jrn_import_preview':
        case 'jrn_import_commit':
            $package = jrnUploadedPackage($_FILES);
            // Dashboard accounts and MCP keys keep separate confirmation namespaces.
            if ($action === 'jrn_import_preview') return jrnPreviewImport($db, $package, -(int) $user['id']);
            return jrnCommitImport($db, $package, -(int) $user['id'], $actor, field('confirmation'), $confirmed);
        case 'jrn_import_rollback':
            if (!$confirmed || preg_match('/^[a-f0-9]{64}$/D', field('digest')) !== 1) {
                throw new InvalidArgumentException('يتطلب التراجع تأكيدك وبصمة الاستيراد.');
            }
            return jrnRollbackImport($db, field('digest'), $actor);
        case 'jrn_settings':
            // Saving the form only writes a private draft; what readers get changes after the preview and its confirmation.
            jrnControlDraftSave($db, $user, $journey, jrnM4SettingsFromForm(), jrnM4Revision('base'), jrnM4DraftToken('draft_token'));
            return ['journeyId' => $journey, 'draft' => true];
        case 'jrn_details':
            return jrnUpdateDetails($db, $journey, ['title' => ['ar' => trim(field('title_ar')), 'en' => trim(field('title_en'))],
                'description' => ['ar' => trim(field('description_ar')), 'en' => trim(field('description_en'))],
                'category' => field('category'), 'icon' => trim(field('icon')) ?: null], $expected(), $actor);
        case 'jrn_move':
            if (!jrnIsId(field('session'))) throw new InvalidArgumentException('جلسة غير معروفة.');
            return jrnMoveSession($db, $journey, field('session'), field('step') === 'up' ? -1 : 1, $expected(), $actor);
        case 'jrn_revert':
            if (!$confirmed || preg_match('/^\d{1,9}$/D', field('revision')) !== 1) throw new InvalidArgumentException('أكّد استعادة هذه النسخة.');
            return jrnRevertDefinition($db, $journey, (int) field('revision'), $expected(), $actor);
        case 'jrn_release':
            // The release itself needs the preview's single-use confirmation (M4-PRE); the old one-step form no longer exists.
            return jrnControlReleaseConfirm($db, $user, 'release', $journey, $expected(), field('token'), $confirmed);
        case 'jrn_withdraw':
            return jrnControlReleaseConfirm($db, $user, 'withdraw', $journey, $expected(), field('token'), $confirmed);
        default:
            throw new InvalidArgumentException('إجراء غير صالح للرحلات.');
    }
}

function jrnUploadedPackage(array $files): array
{
    $upload = $files['jrn_package'] ?? null;
    if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
        throw new InvalidArgumentException('ارفع ملف حزمة الرحلة (JSON).');
    }
    $size = filesize($upload['tmp_name']);
    if ($size === false || $size > JRN_PACKAGE_MAX_BYTES) throw new InvalidArgumentException('تجاوزت الحزمة الحجم المسموح.');
    $content = file_get_contents($upload['tmp_name']);
    if ($content === false) throw new InvalidArgumentException('تعذّرت قراءة الحزمة.');
    try {
        return jrnReadPackage($content);
    } catch (JsonException) {
        throw new InvalidArgumentException('الحزمة ليست JSON صالحًا.');
    }
}

/** The notice after an action. None of them publishes. */
function jrnAdminNotice(string $action, array $result): string
{
    return match ($action) {
        'jrn_review' => ($result['decision'] ?? null) === 'approved' ? 'اعتُمدت هذه النسخة. لم يُنشر شيء.' : 'سُجّل طلب التعديل.',
        'jrn_import_commit' => !empty($result['replayed']) ? 'هذه الحزمة محفوظة من قبل.' : 'حُفظت الحزمة مسوداتٍ خاصة. لم يُنشر شيء.',
        'jrn_import_rollback' => 'استُعيدت المسودات السابقة لهذا الاستيراد.',
        'jrn_settings' => 'حُفظت مسودة خاصة لإعدادات الظهور. لم يتغيّر ما يراه المستخدمون؛ عاين الأثر في «التفعيل والظهور» ثم أكّد.',
        'jrn_details', 'jrn_move', 'jrn_revert' => !empty($result['saved']) ? 'حُفظت نسخة جديدة من تعريف الرحلة.' : 'لا تغيير.',
        'jrn_release' => 'سُجّل الإصدار. تظهر الرحلة للمستخدمين عند تفعيل إتاحتها.',
        'jrn_withdraw' => 'سُحب الإصدار.',
        default => jrnM4Notice($action, $result),
    };
}

function jrnAdminViewAfter(string $action): string
{
    return match ($action) {
        'jrn_review' => 'review',
        'jrn_import_commit', 'jrn_import_rollback' => 'import',
        'jrn_settings' => 'control',
        'jrn_release', 'jrn_withdraw' => 'manage',
        default => jrnM4Handles($action) ? jrnM4After($action, [])['view'] : 'manage',
    };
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

function jrnAdminView(PDO $db, ?array $preview = null): void
{
    $journeys = jrnList($db);
    $journeyId = is_string($_GET['journey'] ?? null) && jrnIsId($_GET['journey']) ? $_GET['journey'] : JRN_TAFSIR_ID;
    $entry = jrnDefinition($db, $journeyId);
    if ($entry === null) {
        $journeyId = JRN_TAFSIR_ID;
        $entry = jrnDefinition($db, $journeyId);
    }
    $m4Preview = $preview !== null && isset($preview['simulation']) ? $preview : null;
    $m4Kinds = ['control' => 'control', 'release' => 'manage', 'lesson' => 'explorer'];
    $view = $m4Preview !== null ? $m4Kinds[$m4Preview['kind']] : ($preview !== null ? 'import'
        : (in_array($_GET['view'] ?? null, ['review', 'manage', 'import', 'control', 'explorer'], true) ? $_GET['view'] : 'review'));
    ?>
    <nav aria-label="أقسام الرحلات">
      <?php foreach (['review' => 'المراجعة', 'manage' => 'الإدارة والإصدار', 'control' => 'التفعيل والظهور', 'explorer' => 'المستكشف والمحرر', 'import' => 'الاستيراد والسجل'] as $key => $label): ?>
        <a href="?<?= e(http_build_query(['section' => 'journeys', 'journey' => $journeyId, 'view' => $key])) ?>"
          <?= $key === $view ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach ?>
    </nav>
    <?php
    if ($view === 'manage') {
        if ($m4Preview !== null) jrnM4PreviewView($m4Preview);
        jrnManageView($db, $journeys, $journeyId, $entry);
        return;
    }
    if ($view === 'control') {
        jrnM4ControlView($db, $m4Preview);
        return;
    }
    if ($view === 'explorer') {
        jrnM4ExplorerView($db, $m4Preview);
        return;
    }
    if ($view === 'import') {
        jrnImportView($db, $journeyId, $preview);
        return;
    }
    $filter = is_string($_GET['review'] ?? null) && isset(JRN_REVIEW_LABELS[$_GET['review']]) ? $_GET['review'] : 'pending';
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $rows = jrnSessionRows($db, $journeyId);
    $readiness = jrnReadiness($db, $journeyId);
    $matching = array_values(array_filter($rows, static fn (array $row): bool => $row['review'] === $filter));
    $shown = array_slice($matching, ($page - 1) * JRN_PAGE_SIZE, JRN_PAGE_SIZE);
    $link = static fn (array $query): string => '?' . http_build_query(['section' => 'journeys', 'journey' => $journeyId, 'view' => 'review'] + $query);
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
      · وسائط بانتظار المراجعة <?= $readiness['media']['pending'] ?><?= $readiness['missingPictures'] === [] ? '' : ' · صور حكايات لم تُرفع بعد ' . count($readiness['missingPictures']) ?></p>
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
          · <?= adminStateChip($row['review'], JRN_REVIEW_LABELS[$row['review']]) ?></h4>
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
          <h4><bdi><?= e($id) ?></bdi> · <?= e($row['item']['title']) ?> · <?= adminStateChip($state, JRN_REVIEW_LABELS[$state]) ?></h4>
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

const JRN_CATEGORY_LABELS = ['quran' => 'القرآن', 'season' => 'المواسم', 'worship' => 'العبادة', 'learning' => 'التعلّم',
    'character' => 'الأخلاق'];
const JRN_EVENT_LABELS = ['import' => 'استيراد حزمة', 'import_rollback' => 'تراجع عن استيراد', 'settings' => 'إعدادات الظهور',
    'definition_details' => 'تعديل بيانات الرحلة', 'session_move' => 'تغيير ترتيب جلسة', 'definition_revert' => 'استعادة نسخة تعريف',
    'release' => 'إصدار', 'withdraw' => 'سحب الإصدار'];

function jrnOwnerCheck(string $label): void
{
    ?><label><input type="checkbox" name="owner_confirmed" value="yes" required> <?= e($label) ?></label><?php
}

/** Availability, labels, order, history and the release decision for one journey. */
function jrnManageView(PDO $db, array $journeys, string $journeyId, array $entry): void
{
    $def = $entry['definition'];
    ?>
    <h2>الرحلات الإيمانية: الإدارة والإصدار</h2>
    <nav aria-label="الرحلات"><ul>
      <?php foreach ($journeys as $journey): ?>
        <li><a href="?<?= e(http_build_query(['section' => 'journeys', 'journey' => $journey['id'], 'view' => 'manage'])) ?>"
          <?= $journey['id'] === $journeyId ? 'aria-current="page"' : '' ?>><?= e($journey['title']['ar']) ?></a>
          · <?= $journey['sessions'] ?> جلسة · نسخة التعريف <?= $journey['definitionRevision'] ?></li>
      <?php endforeach ?>
    </ul></nav>
    <h3><?= e($def['title']['ar']) ?></h3>
    <?php if ($entry['builtIn']): ?>
      <p>رحلة مع القرآن مبنية في التطبيق، وتُدار وحداتها ومفاتيحها من قسم «رحلة مع القرآن». هنا تراجع جلساتها فقط.</p>
      <?php return; ?>
    <?php endif ?>
    <?php
    $settings = jrnSettings($db, $journeyId);
    $readiness = jrnReadiness($db, $journeyId);
    $release = jrnCurrentRelease($db, $journeyId);
    ?>
    <section>
      <h4>الإصدار</h4>
      <p><?= $release === null ? 'غير مُصدرة.' : 'مُصدرة منذ ' . e(gmdate('Y-m-d H:i', $release['decidedAt'])) . ' UTC، بنسخة التعريف ' . $release['definitionRevision'] . '.' ?>
        معتمدة <?= $readiness['reviews']['approved'] ?> من <?= $readiness['sessions'] ?> جلسة.
        <?= $readiness['readyForRelease'] ? 'لا شيء مفتوح في تقرير الجاهزية.' : 'تقرير الجاهزية فيه بنود مفتوحة، فالإصدار غير متاح.' ?></p>
      <?php if ($readiness['readyForRelease']): ?>
        <form method="post">
          <?php controls('jrn_release_preview'); ?>
          <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
          <input type="hidden" name="expected" value="<?= $entry['revision'] ?>">
          <p>الإصدار يحفظ النسخ المعتمدة الآن ويعرضها للمستخدمين إذا كانت الرحلة متاحة. ستعاين أثره على كل جلسة قبل التأكيد.</p>
          <button>معاينة الإصدار</button>
        </form>
      <?php endif ?>
      <?php if ($release !== null): ?>
        <form method="post">
          <?php controls('jrn_withdraw_preview'); ?>
          <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
          <input type="hidden" name="expected" value="<?= $entry['revision'] ?>">
          <button>معاينة سحب الإصدار</button>
        </form>
      <?php endif ?>
    </section>
    <section>
      <h4>الظهور</h4>
      <p>حفظ هذا النموذج يكتب مسودة خاصة فقط. المعاينة والتأكيد في تبويب «التفعيل والظهور».</p>
      <form method="post">
        <?php controls('jrn_settings'); ?>
        <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
        <input type="hidden" name="base" value="<?= e(jrnControlRevision($db, $journeyId)) ?>">
        <input type="hidden" name="draft_token" value="<?= e(jrnControlDraftToken(jrnControlDraft($db, $journeyId))) ?>">
        <label><input type="checkbox" name="enabled" value="yes" <?= $settings['enabled'] ? 'checked' : '' ?>> متاحة في التطبيق والموقع</label>
        <label><input type="checkbox" name="home_visible" value="yes" <?= $settings['homeVisible'] ? 'checked' : '' ?>> تظهر في «الرحلات الإيمانية» على الرئيسية</label>
        <label>الترتيب في الرئيسية (الأصغر أولًا) <input type="number" name="home_priority" min="0" max="999" value="<?= $settings['homePriority'] ?>"></label>
        <label><input type="checkbox" name="offline" value="yes" <?= $settings['offline'] ? 'checked' : '' ?>> يمكن تنزيلها للاستخدام دون إنترنت</label>
        <label>صورة الغلاف <input name="cover" dir="ltr" value="<?= e((string) $settings['cover']) ?>" placeholder="/journey-media/<?= e($journeyId) ?>/cover.webp"></label>
        <button>حفظ كمسودة خاصة</button>
      </form>
    </section>
    <section>
      <h4>بيانات الرحلة</h4>
      <form method="post">
        <?php controls('jrn_details'); ?>
        <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
        <input type="hidden" name="expected" value="<?= $entry['revision'] ?>">
        <label>العنوان بالعربية <input name="title_ar" required maxlength="300" value="<?= e($def['title']['ar']) ?>"></label>
        <label>العنوان بالإنجليزية <input name="title_en" dir="ltr" required maxlength="300" value="<?= e($def['title']['en']) ?>"></label>
        <label>الوصف بالعربية <input name="description_ar" maxlength="300" value="<?= e($def['description']['ar'] ?? '') ?>"></label>
        <label>الوصف بالإنجليزية <input name="description_en" dir="ltr" maxlength="300" value="<?= e($def['description']['en'] ?? '') ?>"></label>
        <label>التصنيف <select name="category">
          <?php foreach (JRN_CATEGORY_LABELS as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $def['category'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach ?>
        </select></label>
        <label>الأيقونة <input name="icon" dir="ltr" pattern="[a-z0-9_]{1,64}" value="<?= e($def['icon'] ?? '') ?>"></label>
        <button>حفظ نسخة جديدة</button>
      </form>
    </section>
    <section>
      <h4>ترتيب الجلسات</h4>
      <?php foreach ($def['phases'] as $phase): ?>
        <details>
          <summary><bdi><?= e($phase['id']) ?></bdi> · <?= count($phase['sessions']) ?> جلسة</summary>
          <ol>
            <?php foreach ($phase['sessions'] as $session): ?>
              <li><bdi><?= e($session['id']) ?></bdi><?= isset($session['title']) ? ' · ' . e($session['title']['ar']) : '' ?>
                <?php if (isset($session['anchor'])): ?> · <bdi dir="ltr"><?= e($session['anchor']['event']) ?> <?= (int) ($session['anchor']['offsetDays'] ?? 0) ?></bdi><?php endif ?>
                <?php foreach (['up' => 'أعلى', 'down' => 'أسفل'] as $step => $label): ?>
                  <form method="post" class="inline">
                    <?php controls('jrn_move'); ?>
                    <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
                    <input type="hidden" name="expected" value="<?= $entry['revision'] ?>">
                    <input type="hidden" name="session" value="<?= e($session['id']) ?>">
                    <button name="step" value="<?= $step ?>"><?= $label ?></button>
                  </form>
                <?php endforeach ?></li>
            <?php endforeach ?>
          </ol>
        </details>
      <?php endforeach ?>
      <p>في الرحلات المرتبطة بالتقويم يحدّد التاريخُ موعدَ الجلسة، والترتيب هنا لترتيب العرض فقط.</p>
    </section>
    <section>
      <h4>نسخ التعريف</h4>
      <table><thead><tr><th>النسخة</th><th>عن</th><th>بواسطة</th><th>الوقت (UTC)</th><th></th></tr></thead><tbody>
        <?php foreach (jrnDefinitionRevisions($db, $journeyId) as $row): ?>
          <tr><td><?= $row['revision'] ?><?= $row['current'] ? ' (الحالية)' : '' ?></td><td><?= $row['previousRevision'] ?></td>
            <td><bdi><?= e($row['actor']) ?></bdi></td><td><?= e(gmdate('Y-m-d H:i', $row['createdAt'])) ?></td>
            <td><?php if (!$row['current']): ?>
              <form method="post">
                <?php controls('jrn_revert'); ?>
                <input type="hidden" name="journey" value="<?= e($journeyId) ?>">
                <input type="hidden" name="expected" value="<?= $entry['revision'] ?>">
                <input type="hidden" name="revision" value="<?= $row['revision'] ?>">
                <?php jrnOwnerCheck('استعادة هذه النسخة كنسخة جديدة'); ?>
                <button>استعادة</button>
              </form>
            <?php endif ?></td></tr>
        <?php endforeach ?>
      </tbody></table>
    </section>
    <section>
      <h4>السجل</h4>
      <ul>
        <?php foreach (jrnEvents($db, $journeyId, 30) as $event): ?>
          <li><?= e(gmdate('Y-m-d H:i', $event['at'])) ?> · <?= e(JRN_EVENT_LABELS[$event['action']] ?? $event['action']) ?>
            · <bdi><?= e($event['actor']) ?></bdi></li>
        <?php endforeach ?>
      </ul>
    </section>
    <?php
}

/** Upload, preview, confirm, history and rollback of journey packages. */
function jrnImportView(PDO $db, string $journeyId, ?array $preview): void
{
    $labels = ['created' => 'جديدة', 'updated' => 'محدّثة', 'unchanged' => 'بلا تغيير', 'conflicts' => 'تعارض'];
    $blocked = ['invalid' => 'في الحزمة مشكلات تمنع الحفظ.', 'conflicts' => 'توجد تعارضات مع مسودات أحدث.',
        'nothing_to_save' => 'لا جديد في هذه الحزمة.', 'rolled_back' => 'هذه الحزمة نفسها تُرُوجع عنها من قبل. جهّز حزمة جديدة.'];
    ?>
    <h2>الرحلات الإيمانية: الاستيراد</h2>
    <p role="note">الحزمة ملف JSON واحد فيه تعريف الرحلة ونصوص جلساتها كما هي في المستندات. كل ما يُستورد يبقى مسودة خاصة
      حتى تراجعه وتعتمده، ولا ينشر الاستيراد شيئًا. تُعاين الحزمة أولًا، ثم تُحفظ بعد تأكيدك.</p>
    <form method="post" enctype="multipart/form-data">
      <?php controls('jrn_import_preview'); ?>
      <label>حزمة الرحلة <input type="file" name="jrn_package" accept="application/json,.json" required></label>
      <button>معاينة</button>
    </form>
    <?php if ($preview !== null): ?>
      <section class="journey-import-preview">
        <h3>معاينة: <bdi><?= e($preview['journeyId']) ?></bdi> · <bdi><?= e($preview['packageId']) ?></bdi></h3>
        <p><?= $preview['sessions'] ?> جلسة في التعريف · <?= $preview['drafts'] ?> مسودة في الحزمة ·
          التعريف: <?= e($labels[$preview['definition']['outcome']] ?? $preview['definition']['outcome']) ?></p>
        <p><?php foreach ($preview['counts'] as $key => $count): ?><?= e($labels[$key]) ?> <?= $count ?> · <?php endforeach ?>
          مسودات لم تعد في التعريف <?= count($preview['orphanedDrafts']) ?></p>
        <p>المراجع: <?php foreach ($preview['references']['counts'] as $status => $count): ?><bdi><?= e($status) ?></bdi> <?= $count ?> · <?php endforeach ?></p>
        <?php foreach (['invalid' => 'مشكلات', 'warnings' => 'تنبيهات'] as $key => $title): ?>
          <?php if ($preview[$key] !== []): ?>
            <details open><summary><?= $title ?> (<?= count($preview[$key]) ?>)</summary>
              <ul><?php foreach (array_slice($preview[$key], 0, 100) as $line): ?><li><bdi><?= e($line) ?></bdi></li><?php endforeach ?></ul>
            </details>
          <?php endif ?>
        <?php endforeach ?>
        <?php if ($preview['references']['unresolved'] !== []): ?>
          <details><summary>مراجع لم تُحسم (<?= count($preview['references']['unresolved']) ?>)</summary>
            <ul><?php foreach (array_slice($preview['references']['unresolved'], 0, 100) as $ref): ?>
              <li><bdi dir="ltr"><?= e($ref['sessionId'] . ' · ' . $ref['kind'] . ':' . $ref['id'] . ' · ' . $ref['status']) ?></bdi></li>
            <?php endforeach ?></ul>
          </details>
        <?php endif ?>
        <?php if (isset($preview['confirmation'])): ?>
          <form method="post" enctype="multipart/form-data">
            <?php controls('jrn_import_commit'); ?>
            <input type="hidden" name="confirmation" value="<?= e($preview['confirmation']) ?>">
            <label>ارفع الحزمة نفسها مرة أخرى للتأكيد <input type="file" name="jrn_package" accept="application/json,.json" required></label>
            <?php jrnOwnerCheck('راجعتُ المعاينة وأوافق على حفظها مسوداتٍ خاصة'); ?>
            <button>حفظ المسودات</button>
          </form>
        <?php else: ?>
          <p><?= e($blocked[$preview['blocked']] ?? 'لا يمكن حفظ هذه الحزمة.') ?></p>
        <?php endif ?>
      </section>
    <?php endif ?>
    <h3>سجل الاستيراد</h3>
    <table><thead><tr><th>الرحلة</th><th>الحزمة</th><th>جديدة/محدّثة</th><th>الوقت (UTC)</th><th>الحالة</th><th></th></tr></thead><tbody>
      <?php foreach (jrnImportHistory($db, null, 30) as $row): ?>
        <tr><td><bdi><?= e($row['journeyId']) ?></bdi></td><td><bdi><?= e($row['packageId']) ?></bdi></td>
          <td><?= (int) ($row['counts']['created'] ?? 0) ?> / <?= (int) ($row['counts']['updated'] ?? 0) ?></td>
          <td><?= e(gmdate('Y-m-d H:i', $row['committedAt'])) ?></td>
          <td><?= $row['rolledBackAt'] === null ? 'سارٍ' : 'تُرُوجع عنه' ?></td>
          <td><?php if ($row['rolledBackAt'] === null): ?>
            <form method="post">
              <?php controls('jrn_import_rollback'); ?>
              <input type="hidden" name="digest" value="<?= e($row['digest']) ?>">
              <?php jrnOwnerCheck('أعِد المسودات السابقة لهذا الاستيراد'); ?>
              <button>تراجع</button>
            </form>
          <?php endif ?></td></tr>
      <?php endforeach ?>
    </tbody></table>
    <?php
}
