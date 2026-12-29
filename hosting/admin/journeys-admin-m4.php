<?php
declare(strict_types=1);

require_once __DIR__ . '/journeys-control.php';
require_once __DIR__ . '/journeys-editor.php';
require_once __DIR__ . '/m4-screen.php';

/*
 * Dashboard handlers and views of M4-03 (owner only): activation and availability of journeys, the preview that
 * stands in front of every release or withdrawal, and the journey explorer / lesson editor.
 *
 * Nothing here publishes without a preview: the buttons that change what readers get (apply, only-this-journey,
 * restore, release, withdraw, lesson publish/withdraw/rollback) first show the before/after of exactly what will change,
 * and the confirmation is a single-use token bound to what was shown.
 */

const JRN_M4_ACTIONS = [...JRN_CONTROL_ACTIONS, ...JRN_CONTROL_PREVIEW_ACTIONS, ...JRN_CONTROL_RELEASE_PREVIEW_ACTIONS,
    ...JRN_EDITOR_ACTIONS, ...JRN_EDITOR_PREVIEW_ACTIONS];
/** The actions that only show a preview; index.php renders it instead of redirecting. */
const JRN_M4_PREVIEW_ACTIONS = [...JRN_CONTROL_PREVIEW_ACTIONS, ...JRN_CONTROL_RELEASE_PREVIEW_ACTIONS, ...JRN_EDITOR_PREVIEW_ACTIONS];

function jrnM4Handles(string $action): bool
{
    return in_array($action, JRN_M4_ACTIONS, true);
}

function jrnM4Int(string $name, int $max = PHP_INT_MAX): int
{
    $value = field($name);
    if (preg_match('/^\d{1,12}$/D', $value) !== 1 || (int) $value > $max) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد المحاولة.');
    return (int) $value;
}

/** A draft token ("<draft id>:<revision>") or '' (the window saw no draft), validated before anything uses it. */
function jrnM4DraftToken(string $name): string
{
    $value = field($name);
    if (preg_match('/^(?:[a-f0-9]{16}:\d{1,9})?$/D', $value) !== 1) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد المحاولة.');
    return $value;
}

/** A settings revision token ("<event id>:<hash>") from a form field, validated before anything uses it. */
function jrnM4Revision(string $name): string
{
    $value = field($name);
    if (preg_match('/^\d{1,12}:[a-z0-9]{1,16}$/D', $value) !== 1) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد المحاولة.');
    return $value;
}

/** Fields of the settings form, read the same way for the draft save. */
function jrnM4SettingsFromForm(): array
{
    $priority = field('home_priority');
    if (preg_match('/^\d{1,3}$/D', $priority) !== 1) throw new InvalidArgumentException('الترتيب رقم من 0 إلى 999.');
    $out = ['enabled' => field('enabled') === 'yes', 'homeVisible' => field('home_visible') === 'yes', 'homePriority' => (int) $priority,
        'offline' => field('offline') === 'yes', 'cover' => trim(field('cover')) ?: null];
    foreach (['availableFrom' => 'available_from', 'availableUntil' => 'available_until'] as $key => $name) {
        if (!array_key_exists($name, $_POST)) continue;
        $value = trim(field($name));
        if ($value === '') {
            $out[$key] = null;
            continue;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1 || ($ts = strtotime($value . ' 00:00:00 UTC')) === false || gmdate('Y-m-d', $ts) !== $value) {
            throw new InvalidArgumentException('التاريخ بصيغة YYYY-MM-DD.');
        }
        $out[$key] = $value;
    }
    return $out;
}

/**
 * Run one M4-03 action. A preview action returns ['preview' => …] for index.php to render; every other action
 * returns a result for the notice and the redirect.
 */
function jrnM4Action(PDO $db, array $user, string $action): array
{
    if (!jrnAdminEnabled() || ($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('هذا الإجراء متاح لمالك الموقع فقط.');
    if (!jrnM4Handles($action)) throw new InvalidArgumentException('إجراء غير صالح للرحلات.');
    $journey = field('journey');
    $confirmed = field('owner_confirmed') === 'yes';
    $token = field('token');
    $lesson = field('lesson');
    if (!in_array($action, JRN_EDITOR_ACTIONS, true) && $action !== 'jrn_editor_lesson_preview' && !jrnIsId($journey)) throw new InvalidArgumentException('رحلة غير معروفة.');
    $restore = field('restore_event') === '' ? null : jrnM4Int('restore_event');
    switch ($action) {
        case 'jrn_control_draft':
            jrnControlDraftSave($db, $user, $journey, jrnM4SettingsFromForm(), jrnM4Revision('base'), jrnM4DraftToken('draft_token'));
            return ['journeyId' => $journey, 'saved' => true];
        case 'jrn_control_discard':
            jrnControlDraftDiscard($db, $user, $journey, jrnM4DraftToken('draft_token'));
            return ['journeyId' => $journey];
        case 'jrn_control_preview':
            return ['journeyId' => $journey, 'preview' => ['kind' => 'control'] + jrnControlPreview($db, $user, 'apply', $journey, null, null, jrnM4DraftToken('draft_token'))];
        case 'jrn_control_only_preview':
            return ['journeyId' => $journey, 'preview' => ['kind' => 'control'] + jrnControlPreview($db, $user, 'only', $journey)];
        case 'jrn_control_restore_preview':
            return ['journeyId' => $journey, 'preview' => ['kind' => 'control'] + jrnControlPreview($db, $user, 'restore', $journey, $restore)];
        case 'jrn_control_apply':
            return ['journeyId' => $journey] + jrnControlConfirm($db, $user, 'apply', $journey, $token, $confirmed);
        case 'jrn_control_only_apply':
            return ['journeyId' => $journey] + jrnControlConfirm($db, $user, 'only', $journey, $token, $confirmed);
        case 'jrn_control_restore_apply':
            return ['journeyId' => $journey] + jrnControlConfirm($db, $user, 'restore', $journey, $token, $confirmed, $restore);
        case 'jrn_control_cancel':
            jrnControlCancel($db, $user, $token);
            return ['journeyId' => $journey, 'cancelled' => true];
        case 'jrn_release_preview':
            return ['journeyId' => $journey, 'preview' => ['kind' => 'release'] + jrnControlReleasePreview($db, $user, 'release', $journey, jrnM4Int('expected'))];
        case 'jrn_withdraw_preview':
            return ['journeyId' => $journey, 'preview' => ['kind' => 'release'] + jrnControlReleasePreview($db, $user, 'withdraw', $journey, jrnM4Int('expected'))];
        case 'jrn_editor_lesson_save':
            return ['journeyId' => $journey, 'lesson' => $lesson] + jrnEditorLessonSave($db, $user, $lesson, jrnM4Int('base_version'),
                array_filter(['ar' => field('markup_ar'), 'en' => field('markup_en')], static fn (string $m): bool => $m !== ''), field('reason'), field('autosave_hash'));
        case 'jrn_editor_autosave':
            return ['journeyId' => $journey, 'lesson' => $lesson] + jrnEditorAutosave($db, $user, $lesson, jrnM4Int('base_version'),
                array_filter(['ar' => field('markup_ar'), 'en' => field('markup_en')], static fn (string $m): bool => $m !== ''), field('autosave_hash'));
        case 'jrn_editor_autosave_discard':
            jrnEditorAutosaveDiscard($db, $user, $lesson, field('autosave_hash'));
            return ['journeyId' => $journey, 'lesson' => $lesson];
        case 'jrn_editor_sync_copy':
            return ['journeyId' => $journey] + jrnEditorSyncCopy($db, $user, $journey, field('session'), jrnM4Int('version'), jrnM4Int('revision'));
        case 'jrn_editor_schedule':
            $anchor = field('event') === '' ? null : ['event' => field('event'), 'offsetDays' => (int) field('offset_days'), 'unlock' => field('unlock') ?: 'day-start'];
            return ['journeyId' => $journey] + jrnEditorSchedule($db, $user, $journey, field('session'), $anchor, jrnM4Int('expected'));
        case 'jrn_editor_prerequisites':
            $ids = array_values(array_filter(array_map('trim', explode(',', field('prerequisites'))), static fn (string $id): bool => $id !== ''));
            return ['journeyId' => $journey] + jrnEditorPrerequisites($db, $user, $journey, field('session'), $ids, jrnM4Int('expected'));
        case 'jrn_editor_unlink':
            return ['journeyId' => $journey] + jrnEditorUnlink($db, $user, $journey, field('session'), field('block'), jrnM4Int('expected'));
        case 'jrn_editor_lesson_preview':
            return ['journeyId' => $journey, 'preview' => ['kind' => 'lesson'] + jrnEditorLessonPreview($db, $user, field('mode'), $lesson, jrnM4Int('version'))];
        case 'jrn_editor_lesson_apply':
            return ['journeyId' => $journey, 'lesson' => $lesson] + jrnEditorLessonConfirm($db, $user, field('mode'), $lesson, jrnM4Int('version'), $token, $confirmed, field('reason'));
    }
    throw new InvalidArgumentException('إجراء غير صالح للرحلات.');
}

function jrnM4Notice(string $action, array $result): string
{
    return match ($action) {
        'jrn_control_draft' => 'حُفظت مسودة خاصة لإعدادات الظهور. لم يتغيّر ما يراه المستخدمون. راجع المعاينة ثم أكّد.',
        'jrn_control_discard' => 'أُلغيت المسودة.',
        'jrn_control_apply' => 'طُبّقت الإعدادات بعد المعاينة.',
        'jrn_control_only_apply' => 'فُعّلت هذه الرحلة وحدها وأُوقفت الأخرى بعد المعاينة.',
        'jrn_control_restore_apply' => 'استُعيدت الإعدادات السابقة بعد المعاينة.',
        'jrn_control_cancel' => 'أُلغيت المعاينة ولم يتغيّر شيء.',
        'jrn_editor_lesson_save' => ($result['status'] ?? '') === 'unchanged' ? 'لا تغيير في النص.' : 'حُفظت نسخة جديدة من الدرس. لم يُنشر شيء ولم تتغيّر نسخة الرحلة.',
        'jrn_editor_autosave' => 'حُفظت نسخة عمل مؤقتة (ليست نسخة من الدرس).',
        'jrn_editor_autosave_discard' => 'أُلغيت نسخة العمل.',
        'jrn_editor_sync_copy' => !empty($result['saved']) ? 'حُدّثت نسخة الدرس داخل مسودة الجلسة. تحتاج اعتمادًا جديدًا ولا تصل للمستخدمين قبل الإصدار.' : 'لا تغيير.',
        'jrn_editor_schedule', 'jrn_editor_prerequisites', 'jrn_editor_unlink' => !empty($result['saved']) ? 'حُفظت نسخة جديدة من تعريف الرحلة (مسودة).' : 'لا تغيير.',
        'jrn_editor_lesson_apply' => 'نُفّذ التغيير على الدرس بعد المعاينة.',
        default => 'تم.',
    };
}

/** The tab to open after an action, and the query it needs. */
function jrnM4After(string $action, array $result): array
{
    if (str_starts_with($action, 'jrn_control')) return ['view' => 'control'];
    $out = ['view' => 'explorer'];
    if (isset($result['lesson']) && is_string($result['lesson'])) $out['lesson'] = $result['lesson'];
    return $out;
}

function jrnM4Hidden(string $action, array $fields): void
{
    controls($action);
    foreach ($fields as $name => $value) echo '<input type="hidden" name="', e($name), '" value="', e((string) $value), '">';
}

/** The preview a confirmation stands on: what changes by id, what stays, and the single-use confirmation. */
function jrnM4PreviewView(array $preview): void
{
    $sim = $preview['simulation'];
    ?>
    <section class="journey-m4-preview" aria-labelledby="m4-preview-title">
      <h3 id="m4-preview-title">معاينة قبل التنفيذ — لم يتغيّر شيء بعد</h3>
      <?php if (!$sim['ok']): ?>
        <p role="alert"><strong>لا يمكن المتابعة:</strong></p>
        <ul><?php foreach ($sim['errors'] as $line): ?><li><?= e($line) ?></li><?php endforeach ?></ul>
      <?php endif ?>
      <?php if (!empty($sim['warnings'])): ?>
        <ul role="note"><?php foreach ($sim['warnings'] as $line): ?><li><?= e($line) ?></li><?php endforeach ?></ul>
      <?php endif ?>
      <?php if (!empty($sim['stops'])): ?>
        <p>ستتوقف هذه الرحلات عن الظهور للمستخدمين:</p>
        <ul><?php foreach ($sim['stops'] as $id): ?><li><bdi><?= e((string) $id) ?></bdi></li><?php endforeach ?></ul>
      <?php endif ?>
      <?php
      $journeyDiff = $sim['diff']['journeys'] ?? ($sim['simulation']['diff'] ?? []);
      $sessionDiff = $sim['diff']['sessions'] ?? [];
      $changeLabels = ['starts_listing' => 'تبدأ بالظهور', 'stops_listing' => 'تتوقف عن الظهور', 'changes' => 'تتغيّر', 'changes_home_or_order' => 'يتغيّر ظهورها في الرئيسية أو ترتيبها',
          'added' => 'تُضاف', 'removed' => 'تُزال', 'changed' => 'يتغيّر نصها'];
      ?>
      <?php if (isset($sim['diff']) || isset($sim['simulation'])): ?>
        <h4>الرحلات التي يتغيّر ظهورها (<?= count($journeyDiff) ?>)</h4>
        <ul><?php foreach ($journeyDiff as $id => $row): ?><li><bdi><?= e((string) $id) ?></bdi> · <?= e($changeLabels[$row['change'] ?? ''] ?? (string) ($row['change'] ?? '')) ?></li><?php endforeach ?></ul>
        <?php if ($journeyDiff === []): ?><p>لا تتغيّر قائمة الرحلات التي يراها المستخدمون.</p><?php endif ?>
      <?php endif ?>
      <?php if (!empty($sim['covers'])): ?>
        <h4>الأغلفة التي تتغيّر (<?= count($sim['covers']) ?>)</h4>
        <ul><?php foreach ($sim['covers'] as $id => $cover): ?><li><bdi><?= e((string) $id) ?></bdi> · من <bdi dir="ltr"><?= e($cover['before'] ?? 'دون غلاف') ?></bdi> إلى <bdi dir="ltr"><?= e($cover['after'] ?? 'دون غلاف') ?></bdi></li><?php endforeach ?></ul>
      <?php endif ?>
      <?php if ($sessionDiff !== []): ?>
        <h4>الجلسات (<?= count($sessionDiff) ?>)</h4>
        <ul><?php foreach (array_slice($sessionDiff, 0, 60, true) as $id => $row): ?>
          <li><bdi><?= e((string) $id) ?></bdi> · <?= e($changeLabels[$row['change']] ?? $row['change']) ?>
            · قارئ قديم: <bdi dir="ltr"><?= e(implode('+', $row['oldReader']['after']['ar'] ?? [])) ?></bdi>
            · قارئ جديد: <bdi dir="ltr"><?= e(implode('+', $row['newReader']['after']['ar'] ?? [])) ?></bdi></li>
        <?php endforeach ?></ul>
      <?php endif ?>
      <?php if (isset($sim['facts'])): ?>
        <h4>ما يبقى عند المتعلمين</h4>
        <ul><li>لا تُحذف التنزيلات ولا التقدّم ولا الاشتراكات.</li>
          <li>الرحلة الموقوفة تبقى على الأجهزة حتى تتزامن، وتحتفظ الأجهزة دون إنترنت بآخر قائمة عندها.</li>
          <li>الأجهزة القديمة لا تعرف فترة الإتاحة؛ الخادم هو الذي يقرّرها.</li></ul>
      <?php endif ?>
      <?php if (isset($sim['impact'])): ?>
        <h4>أثر الدرس على الرحلات</h4>
        <p><?= e($sim['impact']['effects']['note']) ?></p>
        <ul><?php foreach ($sim['impact']['uses'] as $use): ?>
          <li><bdi><?= e($use['journeyId'] . ' / ' . $use['sessionId']) ?></bdi> · نسخة الجلسة <?= e((string) ($use['copyVersion'] ?? '-')) ?>
            <?= $use['copyIsLatest'] ? '(مطابقة لآخر نسخة)' : '(أقدم من آخر نسخة)' ?><?= $use['released'] ? ' · مُصدرة' : '' ?></li>
        <?php endforeach ?></ul>
      <?php endif ?>
      <?php
      $screenMode = $preview['mode'] ?? '';
      m4ScreenButton(match ($preview['kind'] ?? '') {
          'lesson' => ['kind' => 'journey-lesson', 'mode' => $screenMode, 'lesson' => $preview['lessonId'], 'version' => $preview['version']],
          'release' => ['kind' => 'journey-release', 'mode' => $screenMode, 'journey' => $preview['journeyId'], 'expected' => $preview['expected']],
          default => ['kind' => 'journey', 'mode' => $screenMode, 'journey' => $preview['journeyId'] ?? field('journey'), 'event' => $preview['restoreEvent'] ?? null],
      });
      ?>
      <?php m4PreviewBlockedNotice($preview['publication'] ?? null); ?>
      <?php if ($preview['confirmation'] !== null): ?>
        <?php
        $c = $preview['confirmation'];
        $kind = $preview['kind'];
        $mode = $preview['mode'] ?? '';
        $apply = $kind === 'lesson' ? 'jrn_editor_lesson_apply' : ($kind === 'release' ? ($mode === 'withdraw' ? 'jrn_withdraw' : 'jrn_release')
            : ['apply' => 'jrn_control_apply', 'only' => 'jrn_control_only_apply', 'restore' => 'jrn_control_restore_apply'][$mode]);
        $fields = ['journey' => $preview['journeyId'] ?? field('journey'), 'token' => $c['token']];
        if ($kind === 'release') $fields['expected'] = $preview['expected'];
        if ($kind === 'lesson') $fields += ['mode' => $mode, 'lesson' => $preview['lessonId'], 'version' => $preview['version']];
        if (($preview['restoreEvent'] ?? null) !== null) $fields['restore_event'] = $preview['restoreEvent'];
        ?>
        <p>التأكيد صالح لمرة واحدة ولمدة <?= (int) round(((int) $c['expiresAt'] - time()) / 60) ?> دقيقة تقريبًا، ويبطل إن تغيّر أي شيء بعد هذه المعاينة.</p>
        <form method="post">
          <?php jrnM4Hidden($apply, $fields); ?>
          <?php if ($kind === 'lesson' && $mode !== 'publish'): ?><label>السبب <input name="reason" required maxlength="300"></label><?php endif ?>
          <label><input type="checkbox" name="owner_confirmed" value="yes" required> راجعتُ المعاينة وأوافق على التنفيذ</label>
          <button>تنفيذ</button>
        </form>
        <form method="post">
          <?php jrnM4Hidden('jrn_control_cancel', ['journey' => $fields['journey'], 'token' => $c['token']]); ?>
          <button>إلغاء دون تغيير</button>
        </form>
      <?php endif ?>
    </section>
    <?php
}

/** Activation, availability and Home visibility of every journey, from one place. */
function jrnM4ControlView(PDO $db, ?array $preview): void
{
    jrnControlMigrate($db);
    $global = jrnControlGlobal($db);
    $statusRows = jrnControlStatus($db);
    $status = [];
    foreach ($statusRows['journeys'] as $row) $status[$row['id']] = $row;
    $labels = ['live' => 'ظاهرة للمستخدمين', 'off' => 'موقوفة', 'not_released' => 'غير مُصدرة', 'outside_window' => 'خارج فترة الإتاحة', 'held' => 'محجوزة (غير مكتملة)',
        'paused_global' => 'متوقفة مؤقتًا (مفتاح القسم)', 'independent' => 'تُدار من قسم «رحلة مع القرآن»'];
    ?>
    <h2>الرحلات الإيمانية: التفعيل والظهور</h2>
    <p role="note">كل تعديل هنا يُحفظ مسودةً خاصة أولًا، ثم تعاين أثره على المستخدمين قبل أن تؤكّده. لا يُحذف شيء من تنزيلات المتعلمين ولا من تقدّمهم.</p>
    <?php if ($preview !== null): jrnM4PreviewView($preview); endif ?>
    <table><thead><tr><th>الرحلة</th><th>الحالة</th><th>سبب الحالة</th><th>الرئيسية</th><th>مسودة</th><th></th></tr></thead><tbody>
    <?php foreach ($status as $id => $row): ?>
      <?php $draft = jrnControlDraft($db, $id); ?>
      <tr><td><strong><?= e((string) ($row['title']['ar'] ?? $id)) ?></strong></td>
        <td><?= adminChip($row['state'] === 'live' ? 'published' : 'draft', $labels[$row['state']] ?? $row['state']) ?></td><td><?= e((string) ($row['reason'] ?? '')) ?></td>
        <td><?= !empty($row['homeListed']) ? 'تظهر' : 'لا تظهر' ?></td><td><?= $draft === null ? '—' : 'موجودة' ?></td>
        <td><?php if ($row['state'] !== 'independent'): ?>
          <a href="?<?= e(http_build_query(['section' => 'journeys', 'view' => 'control', 'journey' => $id])) ?>">إدارة</a>
        <?php endif ?></td></tr>
    <?php endforeach ?>
    </tbody></table>
    <?php $overallLabel = ['on' => 'يعمل', 'off' => 'متوقف مؤقتًا', 'mixed' => 'يختلف بين القنوات والإصدارات', 'unknown' => 'غير معروف']; ?>
    <details class="journey-technical"<?= $global['overall'] === 'on' ? '' : ' open' ?>>
      <summary>مفتاح القسم حسب القناة: <?= e($overallLabel[$global['overall']]) ?></summary>
      <p><strong>المنشور الآن: <?= e($overallLabel[$global['overall']]) ?></strong>
        <?php if ($global['reason'] !== ''): ?> — <?= e($global['reason']) ?><?php endif ?></p>
      <?php if ($global['targets'] !== []): ?>
        <table><thead><tr><th>القناة</th><th>المنصة</th><th>الإصدار المنشور</th><th>البنى المتوافقة</th><th>الرحلات</th></tr></thead><tbody>
        <?php foreach ($global['targets'] as $target): ?>
          <tr><td><bdi><?= e($target['channel']) ?></bdi></td><td><bdi><?= e($target['platform']) ?></bdi></td><td><?= (int) $target['generation'] ?></td>
            <td><?= (int) $target['minBuild'] ?>–<?= $target['maxBuild'] === null ? '∞' : (int) $target['maxBuild'] ?></td>
            <td><?= e(['on' => 'تعمل', 'off' => $target['source'] === 'emergency' ? 'متوقفة (طوارئ)' : 'متوقفة', 'unknown' => 'غير معروفة (' . $target['source'] . ')'][$target['state']]) ?></td></tr>
        <?php endforeach ?>
        </tbody></table>
      <?php endif ?>
      <p>المسودة (لم تُنشر):
        <?php if (!$global['draft']['present']): ?>لا توجد مسودة.
        <?php elseif ($global['draft']['on'] === null): ?>لا تحدد مفتاح الرحلات.
        <?php else: ?>تجعل المفتاح <?= $global['draft']['on'] ? 'يعمل' : 'متوقفًا' ?><?= $global['draft']['differs'] === true ? ' — وهذا يختلف عن المنشور ولن يتغير شيء قبل نشر إصدار M3' : '' ?>.
        <?php endif ?>
        إيقاف المفتاح المنشور يوقف القسم كله مؤقتًا مع حفظ اختياراتك، وتشغيله يعيد ما اخترتَه فقط. يُدار من قسم الميزات (M3).</p>
    </details>
    <?php
    $journeyId = is_string($_GET['journey'] ?? null) && isset($status[$_GET['journey']]) && $status[$_GET['journey']]['state'] !== 'independent' ? $_GET['journey'] : null;
    if ($journeyId === null) return;
    $settings = jrnSettings($db, $journeyId);
    $draft = jrnControlDraft($db, $journeyId);
    $form = ($draft['body'] ?? []) + $settings;
    ?>
    <section>
      <h3>إعدادات <?= e((string) ($status[$journeyId]['title']['ar'] ?? $journeyId)) ?> <?= $draft === null ? '' : '(مسودة غير مطبّقة)' ?></h3>
      <form method="post">
        <?php jrnM4Hidden('jrn_control_draft', ['journey' => $journeyId, 'base' => jrnControlRevision($db, $journeyId), 'draft_token' => jrnControlDraftToken($draft)]); ?>
        <label><input type="checkbox" name="enabled" value="yes" <?= $form['enabled'] ? 'checked' : '' ?>> متاحة للمستخدمين</label>
        <label><input type="checkbox" name="home_visible" value="yes" <?= $form['homeVisible'] ? 'checked' : '' ?>> تظهر في «الرحلات الإيمانية» على الرئيسية (مستقلة عن الإتاحة)</label>
        <label>الترتيب في الرئيسية <input type="number" name="home_priority" min="0" max="999" value="<?= (int) $form['homePriority'] ?>"></label>
        <label><input type="checkbox" name="offline" value="yes" <?= $form['offline'] ? 'checked' : '' ?>> يمكن تنزيلها</label>
        <label>صورة الغلاف <input name="cover" dir="ltr" value="<?= e((string) $form['cover']) ?>"></label>
        <label>تتاح من (اختياري، UTC) <input name="available_from" dir="ltr" placeholder="YYYY-MM-DD" value="<?= e((string) ($form['availableFrom'] ?? '')) ?>"></label>
        <label>تتاح حتى (اختياري، UTC، شاملًا) <input name="available_until" dir="ltr" placeholder="YYYY-MM-DD" value="<?= e((string) ($form['availableUntil'] ?? '')) ?>"></label>
        <button>حفظ كمسودة خاصة</button>
      </form>
      <?php if ($draft !== null): ?>
        <form method="post"><?php jrnM4Hidden('jrn_control_preview', ['journey' => $journeyId, 'draft_token' => jrnControlDraftToken($draft)]); ?><button>معاينة الأثر قبل التطبيق</button></form>
        <form method="post"><?php jrnM4Hidden('jrn_control_discard', ['journey' => $journeyId, 'draft_token' => jrnControlDraftToken($draft)]); ?><button>إلغاء المسودة</button></form>
      <?php endif ?>
      <form method="post"><?php jrnM4Hidden('jrn_control_only_preview', ['journey' => $journeyId]); ?>
        <button>معاينة «فعّل هذه الرحلة وحدها»</button> <small>تُوقف كل ما عداها، وتُعرض لك قائمة ما سيتوقف قبل التأكيد.</small></form>
      <h4>السجل والاستعادة</h4>
      <ul><?php foreach (jrnControlHistory($db, $journeyId, 10) as $event): ?>
        <li><?= e(gmdate('Y-m-d H:i', $event['at'])) ?> · <?= e($event['action']) ?> · <bdi><?= e($event['actor']) ?></bdi>
          <form method="post" class="inline"><?php jrnM4Hidden('jrn_control_restore_preview', ['journey' => $journeyId, 'restore_event' => $event['event']]); ?>
            <button>معاينة العودة لما قبله</button></form></li>
      <?php endforeach ?></ul>
    </section>
    <?php
}

/** Searchable journey list → journey → plan → sessions → lesson with its whole text. */
function jrnM4ExplorerView(PDO $db, ?array $preview): void
{
    jrnEditorMigrate($db);
    $query = is_string($_GET['q'] ?? null) ? mb_substr($_GET['q'], 0, 80) : '';
    $journeyId = is_string($_GET['journey'] ?? null) && jrnIsId($_GET['journey']) ? $_GET['journey'] : null;
    $sessionId = is_string($_GET['session'] ?? null) && jrnIsId($_GET['session']) ? $_GET['session'] : null;
    ?>
    <h2>الرحلات الإيمانية: المستكشف ومحرر الدروس</h2>
    <p role="note">«درس عام» في مكتبة الدروس، و«درس رحلة» (<bdi dir="ltr">lesson:رحلة:جلسة</bdi>)، و«درس أكاديمية» ثلاثة أنواع بمعرّفات مختلفة ولا تُدمج.
      هنا تحرّر دروس الرحلات فقط. كل تعديل نسخة جديدة من الدرس، ولا يصل للمستخدمين قبل تحديث نسخة الجلسة واعتمادها وإصدار الرحلة.</p>
    <form method="get"><input type="hidden" name="section" value="journeys"><input type="hidden" name="view" value="explorer">
      <label>بحث في الرحلات <input name="q" value="<?= e($query) ?>" maxlength="80"></label><button>بحث</button></form>
    <ul><?php foreach (jrnEditorSearch($db, $query) as $journey): ?>
      <li><a href="?<?= e(http_build_query(['section' => 'journeys', 'view' => 'explorer', 'journey' => $journey['id']])) ?>"><bdi><?= e($journey['id']) ?></bdi> · <?= e($journey['title']['ar']) ?></a> · <?= $journey['sessions'] ?> جلسة</li>
    <?php endforeach ?></ul>
    <?php
    if ($preview !== null) jrnM4PreviewView($preview);
    if ($journeyId === null) return;
    $entry = jrnDefinition($db, $journeyId);
    if ($entry === null || $entry['builtIn']) {
        echo '<p>هذه الرحلة تُدار من قسم «رحلة مع القرآن».</p>';
        return;
    }
    $tree = jrnEditorTree($db, $journeyId);
    ?>
    <h3><?= e($tree['title']['ar']) ?> · نسخة التعريف <?= (int) $tree['revision'] ?></h3>
    <p>الخطط: <?= e(implode('، ', array_map(static fn (array $p): string => $p['id'] . ' (' . $p['strategy'] . ')', $tree['plans']))) ?></p>
    <?php foreach ($tree['phases'] as $phase): ?>
      <h4><bdi><?= e($phase['id']) ?></bdi></h4>
      <ol><?php foreach ($phase['sessions'] as $s): ?>
        <li><a href="?<?= e(http_build_query(['section' => 'journeys', 'view' => 'explorer', 'journey' => $journeyId, 'session' => $s['id']])) ?>"><bdi><?= e($s['id']) ?></bdi> · <?= e((string) ($s['title']['ar'] ?? '')) ?></a>
          · <?= e(JRN_REVIEW_LABELS[$s['review']] ?? $s['review']) ?><?= $s['lesson'] === null ? '' : ' · درس v' . (int) $s['lesson']['latestVersion'] ?><?= $s['optional'] ? ' · اختيارية' : '' ?></li>
      <?php endforeach ?></ol>
    <?php endforeach ?>
    <?php
    if ($sessionId === null) return;
    $session = jrnEditorSession($db, $journeyId, $sessionId);
    ?>
    <section>
      <h3>الجلسة <bdi><?= e($sessionId) ?></bdi> — النص الكامل</h3>
      <?php foreach (['ar' => 'العربية', 'en' => 'English'] as $language => $label): ?>
        <?php foreach ($session['texts'][$language] as $kind => $text): ?>
          <details open><summary><?= e($label) ?> · <bdi><?= e($kind) ?></bdi></summary>
            <div dir="<?= $language === 'ar' ? 'rtl' : 'ltr' ?>" class="journey-preview"><?= nl2br(e($text), false) ?></div></details>
        <?php endforeach ?>
      <?php endforeach ?>
      <h4>المراجع والوسائط والأسئلة</h4>
      <ul><?php foreach ($session['references'] as $ref): ?><li><bdi dir="ltr"><?= e($ref['kind'] . ':' . $ref['id'] . ' · ' . $ref['status']) ?></bdi></li><?php endforeach ?>
        <?php foreach ($session['media'] as $id => $item): ?><li>وسيط <bdi><?= e((string) $id) ?></bdi> · <?= e((string) $item['title']) ?></li><?php endforeach ?>
        <?php foreach ($session['questions'] as $q): ?><li>سؤال/اختبار <bdi><?= e($q['id']) ?></bdi></li><?php endforeach ?></ul>
      <?php $lesson = $session['lesson']; ?>
      <?php if ($lesson !== null): ?>
        <h4>درس الرحلة <bdi dir="ltr"><?= e($lesson['id']) ?></bdi> · النسخة <?= (int) $lesson['version'] ?><?= $lesson['publishedVersion'] === null ? ' · غير منشور' : ' · المنشور v' . (int) $lesson['publishedVersion'] ?></h4>
        <p>نسخة الجلسة: <?= $session['copy']['matchesLatest'] ? 'مطابقة لآخر نسخة' : 'تختلف عن آخر نسخة' ?> · المصادر: <?= count($lesson['sources']) ?>.
          فقرات الآيات والأحاديث وهوامش المصادر <strong>محمية</strong> (<?= count($lesson['protected']['ar']) ?> عربي · <?= count($lesson['protected']['en']) ?> إنجليزي) ولا يقبل المحرر تعديلها.
          النسخة المشتركة: تعديل الدرس يغيّر نسخة المخزن، أما نسخة الجلسة فمستقلة حتى تحدّثها أنت.</p>
        <?php $auto = $session['autosave']; $ar = $auto['markup']['ar'] ?? $lesson['content']['ar']['markup']; $en = $auto['markup']['en'] ?? $lesson['content']['en']['markup']; ?>
        <?php if ($auto !== null): ?><p role="status">يوجد عمل غير محفوظ كنسخة (<?= $auto['stale'] ? 'مبني على نسخة أقدم' : 'مبني على آخر نسخة' ?>).</p><?php endif ?>
        <form method="post" data-leave-warning="1">
          <input type="hidden" name="journey" value="<?= e($journeyId) ?>"><input type="hidden" name="lesson" value="<?= e($lesson['id']) ?>"><input type="hidden" name="base_version" value="<?= (int) $lesson['version'] ?>"><input type="hidden" name="autosave_hash" value="<?= e((string) ($auto['hash'] ?? '')) ?>">
          <?php controls('jrn_editor_lesson_save'); ?>
          <label>النص العربي <textarea name="markup_ar" dir="rtl" rows="14"><?= e($ar) ?></textarea></label>
          <label>English text <textarea name="markup_en" dir="ltr" rows="14"><?= e($en) ?></textarea></label>
          <label>سبب التعديل <input name="reason" required maxlength="300"></label>
          <button>حفظ كنسخة جديدة</button>
          <button formaction="?<?= e(http_build_query(['section' => 'journeys', 'view' => 'explorer', 'journey' => $journeyId, 'session' => $sessionId])) ?>" name="action" value="jrn_editor_autosave">حفظ مؤقت</button>
        </form>
        <p><small>تنبيه: إن غادرتَ الصفحة قبل «حفظ كنسخة جديدة» فاستخدم «حفظ مؤقت» حتى لا يضيع عملك؛ المتصفح يحذّرك من المغادرة بدونه.</small></p>
        <form method="post"><?php jrnM4Hidden('jrn_editor_sync_copy', ['journey' => $journeyId, 'session' => $sessionId, 'version' => $lesson['version'], 'revision' => $session['draftRevision']]); ?>
          <button>حدّث نسخة الجلسة من النسخة <?= (int) $lesson['version'] ?></button></form>
        <?php foreach (['publish' => 'معاينة نشر هذه النسخة', 'withdraw' => 'معاينة سحب الدرس', 'rollback' => 'معاينة الرجوع لهذه النسخة'] as $mode => $label): ?>
          <form method="post" class="inline"><?php jrnM4Hidden('jrn_editor_lesson_preview', ['journey' => $journeyId, 'lesson' => $lesson['id'], 'mode' => $mode, 'version' => $lesson['version']]); ?>
            <button><?= e($label) ?></button></form>
        <?php endforeach ?>
        <h4>السجل</h4>
        <ul><?php foreach (jrnEditorLessonHistory($db, $lesson['id']) as $v): ?>
          <li>v<?= (int) $v['version'] ?> · <?= e((string) ($v['changeReason'] ?? '')) ?> · <bdi><?= e((string) ($v['createdBy'] ?? '')) ?></bdi><?= $v['published'] ? ' · منشورة' : '' ?><?= $v['gaps'] === [] ? '' : ' · ينقصها: ' . e(implode('، ', $v['gaps'])) ?></li>
        <?php endforeach ?></ul>
        <?php $impact = jrnEditorLessonImpact($db, $lesson['id']); ?>
        <p>يستخدم هذا الدرس <?= count($impact['uses']) ?> جلسة. <?= e($impact['effects']['note']) ?></p>
      <?php else: ?>
        <p>لا يوجد درس مرتبط بهذه الجلسة في مخزن الدروس.</p>
      <?php endif ?>
    </section>
    <?php
}
