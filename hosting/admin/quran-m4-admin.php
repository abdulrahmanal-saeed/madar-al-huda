<?php
declare(strict_types=1);

require_once __DIR__ . '/library-m4-admin.php';
require_once __DIR__ . '/quran-m4.php';

/*
 * M4-05: the dashboard page «القرآن: المصاحف والقراء والترجمات والخدمة» (section quran_catalog) and its actions (qr_*). Owner only.
 * Every action here changes the PRIVATE draft only (or shows a preview / a check). Publishing is the library's publication, which
 * for these settings runs only with its previewed, single-use confirmation (library-m4.php).
 */

const QR_M4_ACTIONS = ['qr_publish_preview', 'qr_cancel', 'qr_edition_toggle', 'qr_proposal_save', 'qr_proposal_remove', 'qr_font_save', 'qr_font_remove',
    'qr_font_assign', 'qr_reciter_save', 'qr_translation_set', 'qr_translation_check', 'qr_hosted_build', 'qr_hosted_use', 'qr_hosted_toggle', 'qr_audio_save', 'qr_health_probe'];
/** Answered as JSON to quran-editions uploads (academy-builder.js). */
const QR_M4_UPLOADS = ['qr_upload_start', 'qr_upload_chunk', 'qr_upload_finish'];

function qrM4Upload(PDO $db, array $user, string $action): array
{
    if (($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('رفع ملفات المصاحف للمالك فقط.');
    $actor = libraryM4Actor($user);
    if ($action === 'qr_upload_start') return quranEditionUploadStart($db, $actor, field('key'), field('kind'), integer(field('bytes'), 1, PHP_INT_MAX), field('sha256'));
    if ($action === 'qr_upload_finish') return quranEditionUploadFinish($db, $actor, field('uploadId'));
    $tmp = $_FILES['chunk']['tmp_name'] ?? '';
    if (($_FILES['chunk']['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) throw new InvalidArgumentException('تعذّر استلام الجزء.');
    return quranEditionUploadChunk($db, $actor, field('uploadId'), integer(field('offset'), 0, PHP_INT_MAX), (string) file_get_contents($tmp, false, null, 0, QURAN_EDITION_CHUNK + 1));
}

function qrM4Handles(string $action): bool
{
    return in_array($action, QR_M4_ACTIONS, true);
}

/** Checked values of a multi-checkbox field, as clean strings. */
function qrM4List(string $name): array
{
    $raw = $_POST[$name] ?? [];
    return is_array($raw) ? array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => $v !== '')) : [];
}

/** Numbers separated by commas, spaces or Arabic commas. */
function qrM4Numbers(string $text): array
{
    return preg_split('/[\s,،]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/**
 * Runs one qr_* action. Returns ['notice' => string] when it finished, or ['kind' => ..., ...] for a result shown in place
 * (a publication preview, or the verdict of a translation map check).
 */
function qrM4Action(PDO $db, array $user, string $action): array
{
    if (!qrM4Handles($action)) throw new InvalidArgumentException('Unknown Quran action');
    $revision = static fn (): int => integer(field('revision'), 1, PHP_INT_MAX);
    $draft = static fn (callable $change) => quranM4Draft($db, $revision(), $change);
    switch ($action) {
        case 'qr_publish_preview':
            return ['kind' => 'publish', 'preview' => libraryM4Preview($db, $user)];
        case 'qr_cancel':
            m4PreviewRevoke($db, libraryM4Actor($user), field('token'));
            return ['notice' => 'أُلغيت المعاينة. لم يتغيّر شيء.'];
        case 'qr_edition_toggle':
            $on = field('available') === '1';
            $draft(static fn (array $p): array => quranEditionAvailability($p, field('key'), $on));
            return ['notice' => ($on ? 'أُتيحت' : 'أُوقفت') . ' الطبعة في المسودة؛ لا يراها القرّاء قبل نشر المكتبة بعد معاينتها، ولا يقرؤها التطبيق الحالي قبل إصدار أحدث.'];
        case 'qr_proposal_save':
            $input = ['key' => field('key'), 'name_ar' => field('name_ar'), 'name_en' => field('name_en'), 'riwaya' => field('riwaya'), 'source' => field('source'),
                'version' => field('version'), 'template' => field('template'), 'pages' => field('pages'), 'verseIndex' => field('verse_index'), 'juzIndex' => field('juz_index'),
                'downloadBytes' => field('download_bytes'), 'sha256' => field('sha256'), 'cover' => field('cover'), 'fontKeys' => qrM4Numbers(field('font_keys'))];
            $draft(static fn (array $p): array => quranProposalSave($p, $input));
            return ['notice' => 'حُفظت مسودة الطبعة. تبقى خاصة: لا تدخل التغذية ولا يراها أي قارئ، وتحتاج إصدارًا يعرفها.'];
        case 'qr_proposal_remove':
            $draft(static fn (array $p): array => quranProposalRemove($p, field('key')));
            return ['notice' => 'أُزيلت مسودة الطبعة وخطوطها من المسودة.'];
        case 'qr_font_save':
            $input = ['key' => field('key'), 'kind' => field('kind'), 'name_ar' => field('name_ar'), 'name_en' => field('name_en'), 'source' => field('source'),
                'license' => field('license'), 'style' => field('style'), 'weight' => field('weight'), 'languages' => qrM4List('languages'), 'coverage' => qrM4List('coverage'),
                'family' => field('family'), 'edition' => field('edition'), 'editionVersion' => field('edition_version'), 'charmap' => field('charmap'),
                'bytes' => field('bytes'), 'sha256' => field('sha256')];
            $draft(static fn (array $p): array => quranFontSave($p, $input));
            return ['notice' => 'سُجّل الخط في المسودة. الخط العام الجديد يبقى «بانتظار إصدار يدعمه» حتى يضمّنه بناء معتمد.'];
        case 'qr_font_remove':
            $draft(static fn (array $p): array => quranFontRemove($p, field('key')));
            return ['notice' => 'أُزيل الخط من المسودة.'];
        case 'qr_font_assign':
            $draft(static fn (array $p): array => quranFontAssign($p, field('edition'), field('key')));
            return ['notice' => 'رُبط خط الصفحات بمسودة الطبعة.'];
        case 'qr_reciter_save':
            $input = ['id' => field('id'), 'riwaya' => field('riwaya'), 'license' => field('license'), 'timing' => field('timing'), 'portrait' => field('portrait'),
                'disabledSurahs' => qrM4Numbers(field('disabled'))];
            $catalog = quranReaderCatalog();
            $draft(static fn (array $p): array => quranReciterDetailsSave($p, $input, $catalog));
            return ['notice' => 'حُفظت تفاصيل القارئ في المسودة؛ لا تظهر للقرّاء قبل نشر المكتبة بعد معاينتها.'];
        case 'qr_hosted_build':
            $built = quranEditionBuildUploaded($db, libraryM4Actor($user), field('key'), ['name_ar' => field('name_ar'), 'name_en' => field('name_en'), 'riwaya' => field('riwaya'),
                'source' => field('source'), 'license' => field('license'), 'attribution_ar' => field('attribution_ar'), 'attribution_en' => field('attribution_en')]);
            return ['notice' => 'بُنيت نسخة ' . $built['version'] . ' من الطبعة «' . $built['key'] . '»: ' . $built['pages'] . ' صفحة، وكل كلمة موجودة في خط صفحتها. راجع الصفحات ثم اخترها للمسودة.'
                . ($built['warnings'] === [] ? '' : ' تنبيه: ' . implode(' ', $built['warnings']))];
        case 'qr_hosted_use':
            $draft(static fn (array $p): array => quranHostedUse($p, field('key'), integer(field('version'), 1, 9999), field('rights')));
            return ['notice' => 'أُضيفت الطبعة إلى المسودة. تصل القرّاء بعد نشر المكتبة من المعاينة، في إصدار يدعم البروتوكول.'];
        case 'qr_hosted_toggle':
            $on = field('available') === '1';
            $draft(static fn (array $p): array => quranHostedToggle($p, field('key'), $on));
            return ['notice' => ($on ? 'أُتيحت' : 'أُوقفت') . ' الطبعة في المسودة. علامات القرّاء وموضعهم وملفاتهم لا تُحذف.'];
        case 'qr_audio_save':
            $draft(static fn (array $p): array => quranAudioSourcesSet($p, [field('first'), ...array_values(array_diff(array_keys(quranAudioSources()), [field('first')]))], qrM4List('enabled')));
            return ['notice' => 'حُفظ ترتيب مصادر الصوت في المسودة. التلاوة الجارية عند أي قارئ لا تتأثر.'];
        case 'qr_health_probe':
            $probe = quranHealthProbe($db, time());
            return ['notice' => 'قيست ' . count($probe['measured']) . ' من ' . count(QURAN_HEALTH_RESOURCES) . ' موارد.' . ($probe['skipped'] === [] ? '' : ' بلا عنوان قياس مضبوط على الخادم: ' . implode('، ', $probe['skipped']) . '.')];
        case 'qr_translation_set':
            $on = field('enabled') === '1';
            $draft(static fn (array $p): array => quranTranslationSet($p, field('key'), $on));
            return ['notice' => 'حُفظ حال الترجمة في المسودة؛ لا يقرؤه التطبيق الحالي قبل إصدار أحدث.'];
        default:
            $rows = json_decode(field('rows'), true);
            if (!is_array($rows) || $rows === [] || strlen(field('rows')) > 4_000_000) throw new InvalidArgumentException('الصق مصفوفة JSON من الصفوف (sura, aya, translation).');
            return ['kind' => 'translation', 'problems' => quranTranslationMapProblems($rows), 'rows' => count($rows)];
    }
}

// ---- The page -------------------------------------------------------------------------------------------------------------------------------

function qrM4StateLabel(string $state): string
{
    return ['draft' => 'مسودة (الترخيص غير مثبت)', 'activatable' => 'مضمّن: يُفعَّل بإعداد', 'awaiting-release' => 'بانتظار إصدار يدعمه'][$state] ?? $state;
}

function qrM4HealthLine(array $h): string
{
    if (!$h['available']) return 'غير متاح';
    $parts = [['ok' => 'سليم', 'degraded' => 'متدهور', 'down' => 'متوقف', 'quota_exhausted' => 'نفدت الحصة'][$h['state']] ?? $h['state'], 'قيس: ' . gmdate('Y-m-d H:i', $h['measuredAt']) . ' UTC' . ($h['stale'] ? ' (قياس قديم)' : '')];
    if ($h['quotaLimit'] !== null && $h['quotaRemaining'] !== null) $parts[] = 'الحصة: ' . $h['quotaRemaining'] . ' من ' . $h['quotaLimit'];
    if ($h['lastFailureCode'] !== null) $parts[] = 'آخر فشل: ' . $h['lastFailureCode'] . ($h['lastFailureAt'] !== null ? ' (' . gmdate('Y-m-d H:i', $h['lastFailureAt']) . ' UTC)' : '');
    return implode(' · ', $parts);
}

/** One printed page of a built edition, drawn with its own font. The words are the original glyphs, untouched. */
function qrM4Page(array $data): void
{
    $names = require __DIR__ . '/quran-surahs.php';
    ?><div class="mushaf-sheet" lang="ar" dir="rtl"><?php foreach ($data['lines'] as $line): ?>
      <?php if ($line['t'] === 'surah'): ?><div class="mushaf-head">سورة <?= e((string) $names[$line['s'] - 1][0]) ?></div>
      <?php elseif ($line['t'] === 'basmala'): ?><div class="mushaf-head">بِسْمِ ٱللَّهِ ٱلرَّحْمَٰنِ ٱلرَّحِيمِ</div>
      <?php else: ?><div class="glyphs<?= $line['c'] ? ' centered' : '' ?>"><?php foreach ($line['w'] as [$verse, $glyph]): ?><span title="<?= e($verse) ?>"><?= e($glyph) ?></span><?php endforeach; ?></div><?php endif; ?>
    <?php endforeach; ?></div><?php
}

/** The private look at a built version before it is offered to anyone. */
function qrM4EditionPreview(string $key, int $version, int $page, int $revision, array $store): void
{
    $manifest = preg_match('/\A[a-z][a-z0-9-]{2,40}\z/', $key) === 1 && !isset(quranFixedEditions()[$key]) ? quranEditionManifest($key, $version) : null;
    if ($manifest === null) { echo '<p class="alert warn" role="alert">هذه النسخة غير موجودة.</p>'; return; }
    $page = max(1, min($manifest['pages'], $page));
    $data = quranEditionPage($key, $version, $page);
    $link = static fn (int $p): string => './?section=quran_catalog&mushaf=' . rawurlencode($key) . '&v=' . $version . '&p=' . $p . '#mushaf-preview';
    $hosted = array_column($store['hosted'], null, 'key')[$key] ?? null;
    ?>
    <section class="panel" id="mushaf-preview">
      <link rel="stylesheet" href="?quran_edition_preview=css&amp;key=<?= e(rawurlencode($key)) ?>&amp;version=<?= $version ?>&amp;page=<?= $page ?>">
      <h2>معاينة <?= e($manifest['name']['ar']) ?> — نسخة <?= e(arabicDigits((string) $version)) ?>، صفحة <?= e(arabicDigits((string) $page)) ?> من <?= e(arabicDigits((string) $manifest['pages'])) ?></h2>
      <p>المصدر: <?= e(quranEditionSources()[$manifest['source']]['ar']) ?> · الترخيص كما كُتب: <?= e($manifest['license']) ?> · <?= e(arabicDigits((string) $manifest['words'])) ?> كلمة · <?= e(arabicDigits((string) round($manifest['bytes'] / 1048576, 1))) ?> م.ب</p>
      <nav aria-label="صفحات المعاينة" class="builder-actions">
        <?php if ($page > 1): ?><a class="button quiet" href="<?= e($link($page - 1)) ?>">الصفحة السابقة</a><?php endif; ?>
        <?php if ($page < $manifest['pages']): ?><a class="button quiet" href="<?= e($link($page + 1)) ?>">الصفحة التالية</a><?php endif; ?>
      </nav>
      <form method="get" action="./"><input type="hidden" name="section" value="quran_catalog"><input type="hidden" name="mushaf" value="<?= e($key) ?>"><input type="hidden" name="v" value="<?= $version ?>">
        <label>اذهب إلى صفحة <input type="number" name="p" min="1" max="<?= $manifest['pages'] ?>" value="<?= $page ?>"></label>
        <button class="quiet">عرض</button></form>
      <p><small>أول صفحة لكل جزء: <?php foreach ($manifest['juzPages'] as $i => $p): ?><a href="<?= e($link($p)) ?>"><?= e(arabicDigits((string) ($i + 1))) ?></a> <?php endforeach; ?></small></p>
      <?php if ($data === null): ?><p class="alert warn" role="alert">ملف هذه الصفحة غير موجود.</p><?php else: qrM4Page($data); endif; ?>
      <p><small>الرسم هنا بخط الصفحة الأصلي وتوزيع أسطر المطبوع. عنوان السورة والبسملة يرسمهما القارئ بخطه.</small></p>
      <form method="post"><?php controls('qr_hosted_use'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($key) ?>"><input type="hidden" name="version" value="<?= $version ?>">
        <label>ما تأكدت منه بخصوص الترخيص <input name="rights" required maxlength="300" value="<?= e((string) ($hosted['rights'] ?? '')) ?>"></label>
        <button><?= $hosted === null ? 'إضافة إلى المسودة' : 'استخدام هذه النسخة في المسودة' ?></button></form>
    </section>
    <?php
}

/** Upload, build, preview and availability of the editions this site serves. */
function qrM4Editions(PDO $db, array $user, array $store, int $revision): void
{
    $hosted = array_column($store['hosted'], null, 'key');
    $ready = quranEditionReadyFiles($db, libraryM4Actor($user));
    $kinds = ['layout' => 'تخطيط الصفحات (SQLite أو zip)', 'words' => 'رموز الكلمات (JSON أو SQLite أو zip)', 'fonts' => 'خطوط الصفحات (zip فيه ملف TTF لكل صفحة)'];
    ?>
    <section class="panel">
      <h2>إضافة مصحف من ملفاته الأصلية</h2>
      <p>ثلاثة ملفات من طقم واحد: التخطيط ورموز الكلمات وخطوط الصفحات. يفحص الخادم كل كلمة في خط صفحتها ولا يعدّل النص ولا الخطوط، ويرفض أي ملف من طقم آخر. مصحفا المدينة والتجويد لا يتأثران.</p>
      <?php foreach (quranEditionKeys() as $key): $h = $hosted[$key] ?? null; $versions = quranEditionVersions($key); $last = quranEditionManifest($key, end($versions)); if ($last === null) continue; ?>
        <div><strong><?= e($last['name']['ar']) ?></strong> <bdi>(<?= e($key) ?>)</bdi> —
          <?= $h === null ? 'مبنية وليست في المسودة' : 'نسخة ' . e(arabicDigits((string) $h['version'])) . ($h['available'] ? ' متاحة' : ' موقوفة') ?>
          <span class="builder-actions">
          <?php foreach ($versions as $v): ?><a class="button quiet" href="./?section=quran_catalog&amp;mushaf=<?= e(rawurlencode($key)) ?>&amp;v=<?= $v ?>&amp;p=1#mushaf-preview">معاينة نسخة <?= e(arabicDigits((string) $v)) ?></a><?php endforeach; ?>
          <?php if ($h !== null): ?><form method="post" class="inline"><?php controls('qr_hosted_toggle'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($key) ?>"><input type="hidden" name="available" value="<?= $h['available'] ? '0' : '1' ?>">
            <button class="quiet"><?= $h['available'] ? 'إيقاف في المسودة' : 'إتاحة في المسودة' ?></button></form><?php endif; ?>
          </span></div>
      <?php endforeach; ?>
      <h3>١. رفع الملفات</h3>
      <noscript><p class="alert warn">الرفع يحتاج JavaScript.</p></noscript>
      <form method="post" action="./?section=quran_catalog" data-builder-upload data-start="qr_upload_start" data-chunk="qr_upload_chunk" data-finish="qr_upload_finish" hidden><?php controls('qr_upload_start'); ?>
        <label>معرّف الطبعة <input name="key" dir="ltr" required pattern="[a-z][a-z0-9\-]{2,40}" placeholder="qpc-v1-1405"></label>
        <label>الملف <select name="kind"><?php foreach ($kinds as $kind => $label): ?><option value="<?= e($kind) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
        <label>من جهازك <input type="file" name="file" required></label>
        <button>رفع</button> <progress max="100" value="0" hidden></progress> <span role="status"></span></form>
      <h3>٢. البناء والفحص</h3>
      <?php if ($ready === []): ?><p>لا ملفات مكتملة بعد.</p><?php endif; ?>
      <?php foreach ($ready as $key => $files): $missing = array_diff_key($kinds, $files); ?>
        <p><strong><bdi><?= e((string) $key) ?></bdi></strong>: وصل <?= e(implode('، ', array_intersect_key($kinds, $files))) ?>. <?= $missing === [] ? 'الملفات الثلاثة مكتملة.' : 'الناقص: ' . e(implode('، ', $missing)) . '.' ?></p>
        <?php if ($missing === []): $was = in_array($key, quranEditionKeys(), true) ? quranEditionManifest((string) $key, max(quranEditionVersions((string) $key))) : null; ?>
        <form method="post"><?php controls('qr_hosted_build'); ?><input type="hidden" name="key" value="<?= e((string) $key) ?>">
          <label>الاسم بالعربية <input name="name_ar" required maxlength="80" value="<?= e((string) ($was['name']['ar'] ?? '')) ?>"></label>
          <label>الاسم بالإنجليزية <input name="name_en" dir="ltr" required maxlength="80" value="<?= e((string) ($was['name']['en'] ?? '')) ?>"></label>
          <label>الرواية <select name="riwaya"><?php foreach (QURAN_RIWAYAT as $r): ?><option<?= ($was['riwaya'] ?? 'hafs') === $r ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label>
          <label>المصدر <select name="source"><?php foreach (quranEditionSources() as $id => $label): ?><option value="<?= e($id) ?>"<?= ($was['source'] ?? '') === $id ? ' selected' : '' ?>><?= e($label['ar']) ?></option><?php endforeach; ?></select></label>
          <label>الترخيص كما كتبه المصدر <input name="license" required maxlength="200" value="<?= e((string) ($was['license'] ?? '')) ?>"></label>
          <label>العزو بالعربية <input name="attribution_ar" required maxlength="200" value="<?= e((string) ($was['attribution']['ar'] ?? '')) ?>"></label>
          <label>العزو بالإنجليزية <input name="attribution_en" dir="ltr" required maxlength="200" value="<?= e((string) ($was['attribution']['en'] ?? '')) ?>"></label>
          <button>بناء نسخة خاصة وفحصها</button></form>
        <?php endif; ?>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>مصادر صوت التلاوة</h2>
      <p>من القائمة المعتمدة فقط. يجرّب القارئ المصدر الأول، ثم الآخر إن تعذّر.</p>
      <form method="post"><?php controls('qr_audio_save'); ?><input type="hidden" name="revision" value="<?= $revision ?>">
        <label>يُجرَّب أولًا <select name="first"><?php foreach ($store['audioSources'] as $s): ?><option value="<?= e($s['key']) ?>"><?= e(quranAudioSources()[$s['key']]['ar']) ?></option><?php endforeach; ?></select></label>
        <fieldset><legend>المفعّل</legend><?php foreach ($store['audioSources'] as $s): ?><label><input type="checkbox" name="enabled[]" value="<?= e($s['key']) ?>"<?= $s['enabled'] ? ' checked' : '' ?>> <?= e(quranAudioSources()[$s['key']]['ar']) ?></label> <?php endforeach; ?></fieldset>
        <button>حفظ في المسودة</button></form>
    </section>
    <?php
}

function qrM4View(PDO $db, array $user, ?array $result): void
{
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
    $revision = (int) $row['revision'];
    $store = quranStoreOf($draft);
    $catalog = quranReaderCatalog();
    $areas = libraryM4Areas($draft, $published);
    $details = array_column($store['reciterDetails'], null, 'id');
    $problems = quranResourcesProblems($draft);
    if ($result !== null && ($result['kind'] ?? '') === 'publish') libM4PreviewView('publish', $result['preview']);
    ?>
    <section class="panel">
      <h2>النشر</h2>
      <p>تُنشر إعدادات القرآن مع المكتبة. الفروق الآن: <?= in_array('quran', $areas, true) ? 'موارد القرآن' : '— لا شيء في القرآن' ?>.</p>
      <?php foreach ($problems as $problem): ?><p class="alert warn" role="alert"><?= e($problem) ?></p><?php endforeach; ?>
      <form method="post" class="inline"><?php controls('qr_publish_preview'); ?><button class="primary">معاينة نشر المكتبة (تشمل القرآن)</button></form>
      <p><small>أي حفظ هنا مسودة خاصة. لا يتغيّر شيء عند القرّاء قبل معاينة النشر وتأكيدها.</small></p>
    </section>
    <section class="panel">
      <h2>المصاحف المثبّتة</h2>
      <p>مصحفا التجويد والمدينة (٦٠٤ صفحة) يأتيان من خدمة القرآن، ومعرّفاهما ومجلداهما ثابتة. الإيقاف يُحفظ في المسودة، ويصل بعد نشر المكتبة إلى التطبيق الذي يدعمه؛ التطبيق المثبّت الأقدم لا يقرؤه. المصاحف المضافة من ملفاتها في القسم التالي.</p>
      <?php foreach (quranFixedEditions() as $key => $edition): if (!$edition['selectable']) continue; ?>
        <form method="post" class="inline"><?php controls('qr_edition_toggle'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($key) ?>">
          <strong><?= e($edition['ar']) ?></strong> <bdi>(<?= e((string) $edition['id']) ?> · <?= e($key) ?>)</bdi> — <?= $store['editions'][$key] ? 'متاحة' : 'موقوفة' ?>
          <input type="hidden" name="available" value="<?= $store['editions'][$key] ? '0' : '1' ?>"><button class="quiet"><?= $store['editions'][$key] ? 'إيقاف في المسودة' : 'إتاحة في المسودة' ?></button></form>
      <?php endforeach; ?>
    </section>
    <?php
    if (is_string($_GET['mushaf'] ?? null)) qrM4EditionPreview($_GET['mushaf'], (int) (is_string($_GET['v'] ?? null) ? $_GET['v'] : 0), (int) (is_string($_GET['p'] ?? null) ? $_GET['p'] : 1), $revision, $store);
    qrM4Editions($db, $user, $store, $revision);
    ?>
    <section class="panel">
      <h2>اقتراحات مصاحف (سجل بيانات فقط)</h2>
      <p>هذا السجل لا يرفع ملفات ولا يصل القرّاء. لإضافة مصحف فعلي استخدم «إضافة مصحف من ملفاته الأصلية».</p>
      <p>يقبل المعالج قالب الصفحات (<bdi>qcf-v2-pages</bdi>) و٦٠٤ صفحة ومصدرًا معتمدًا فقط. أي قالب أو عدد صفحات آخر يحتاج بناءً جديدًا للقارئ ويُرفض. تبقى المسودة خاصة ولا تدخل التغذية ولا يراها القارئ الحالي.</p>
      <?php foreach ($store['proposals'] as $proposal): $why = quranProposalProblems($store, $proposal); ?>
        <details><summary><strong><?= e($proposal['name']['ar']) ?></strong> <bdi>(<?= e($proposal['key']) ?> · <?= e($proposal['version']) ?>)</bdi> — <?= $why === [] ? 'مكتملة (بانتظار قارئ يعرفها)' : 'غير مكتملة' ?></summary>
          <?php foreach ($why as $line): ?><p class="alert warn"><?= e($line) ?></p><?php endforeach; ?>
          <ul><?php foreach (quranEditionPreviewPlan($proposal) as $step): ?><li><?= e($step['step']) ?> — <?= $step['proven'] ? 'مثبتة' : 'غير مثبتة' ?>: <?= e($step['basis']) ?></li><?php endforeach; ?></ul>
          <form method="post" class="inline"><?php controls('qr_proposal_remove'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($proposal['key']) ?>"><button class="quiet danger">إزالة المسودة</button></form>
        </details>
      <?php endforeach; ?>
      <form method="post"><?php controls('qr_proposal_save'); ?><input type="hidden" name="revision" value="<?= $revision ?>">
        <label>المعرّف <input name="key" dir="ltr" required></label> <label>الاسم بالعربية <input name="name_ar" required></label> <label>الاسم بالإنجليزية <input name="name_en" dir="ltr" required></label>
        <label>الرواية <select name="riwaya"><?php foreach (QURAN_RIWAYAT as $r): ?><option><?= e($r) ?></option><?php endforeach; ?></select></label>
        <label>المصدر <select name="source"><?php foreach (quranApprovedSources() as $id => $label): ?><option value="<?= e($id) ?>"><?= e($label['ar']) ?></option><?php endforeach; ?></select></label>
        <label>الإصدار <input name="version" dir="ltr" value="1.0" required></label>
        <label>القالب <input name="template" dir="ltr" value="qcf-v2-pages" required></label> <label>عدد الصفحات <input name="pages" dir="ltr" value="604" required></label>
        <label>فهرس الآيات <input name="verse_index" dir="ltr" value="6236" required></label> <label>فهرس الأجزاء <input name="juz_index" dir="ltr" value="30" required></label>
        <label>حجم التنزيل (بايت) <input name="download_bytes" dir="ltr" required></label> <label>بصمة SHA-256 <input name="sha256" dir="ltr" required></label>
        <label>غلاف (رابط https اختياري) <input name="cover" dir="ltr"></label> <label>معرّفات خطوط الصفحات (مفصولة بفاصلة) <input name="font_keys" dir="ltr"></label>
        <button>حفظ المسودة</button></form>
    </section>
    <section class="panel">
      <h2>الخطوط (سجل مسودات)</h2>
      <p>خط الواجهة والقراءة غير خط صفحات المصحف. لا رابط لخط ولا تنزيل: الخط يُسجَّل ببصمته ويصل الجهاز عبر بناء معتمد أو بروتوكول الصفحات المعتمد فقط. خط صفحات لا يُستبدل بخط عام. حزم الخطوط الموقّعة قرار منفصل غير مفعّل.</p>
      <?php foreach ($store['fonts'] as $font): $st = quranFontState($font); $sample = quranFontSample($font); ?>
        <details><summary><strong><?= e($font['name']['ar']) ?></strong> <bdi>(<?= e($font['key']) ?> · <?= e($font['kind']) ?>)</bdi> — <?= e(qrM4StateLabel($st['state'])) ?></summary>
          <p><?= e($st['note']) ?> <?= $st['minRelease'] !== null ? 'يحتاج إصدارًا يدعمه.' : '' ?></p>
          <p><?= e($sample['note']) ?></p>
          <?php if ($sample['real']): ?><p lang="ar" dir="rtl"><?= e($sample['samples']['diacritics']) ?> — <?= e($sample['samples']['digits']) ?></p><?php endif; ?>
          <?php if ($font['kind'] === 'mushaf-page'): ?>
            <form method="post" class="inline"><?php controls('qr_font_assign'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($font['key']) ?>"><input type="hidden" name="edition" value="<?= e((string) $font['edition']) ?>"><button class="quiet">ربط بمسودة طبعته</button></form>
          <?php endif; ?>
          <form method="post" class="inline"><?php controls('qr_font_remove'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($font['key']) ?>"><button class="quiet danger">إزالة</button></form>
        </details>
      <?php endforeach; ?>
      <form method="post"><?php controls('qr_font_save'); ?><input type="hidden" name="revision" value="<?= $revision ?>">
        <label>المعرّف <input name="key" dir="ltr" required></label> <label>النوع <select name="kind"><option value="ui">واجهة</option><option value="reading">قراءة</option><option value="mushaf-page">صفحات مصحف</option></select></label>
        <label>الاسم بالعربية <input name="name_ar" required></label> <label>الاسم بالإنجليزية <input name="name_en" dir="ltr" required></label>
        <label>المصدر <input name="source" required></label> <label>الترخيص <select name="license"><option value="open">مفتوح</option><option value="licensed">مرخّص</option><option value="pending">قيد التحقق</option><option value="unknown">غير معروف</option></select></label>
        <label>النمط <select name="style"><option>normal</option><option>italic</option></select></label> <label>الوزن <input name="weight" dir="ltr" value="400"></label>
        <fieldset><legend>اللغة</legend><label><input type="checkbox" name="languages[]" value="ar" checked> ar</label> <label><input type="checkbox" name="languages[]" value="en"> en</label></fieldset>
        <fieldset><legend>التغطية</legend><?php foreach (QURAN_FONT_COVERAGE as $c): ?><label><input type="checkbox" name="coverage[]" value="<?= e($c) ?>"> <?= e($c) ?></label> <?php endforeach; ?></fieldset>
        <label>عائلة مضمّنة (للعام فقط) <select name="family"><option value="">—</option><?php foreach (quranBundledFonts() as $f): ?><option><?= e($f) ?></option><?php endforeach; ?></select></label>
        <label>طبعة الخط (لخط الصفحات) <input name="edition" dir="ltr"></label> <label>إصدار الطبعة <input name="edition_version" dir="ltr"></label> <label>خريطة المحارف <input name="charmap" dir="ltr"></label>
        <label>الحجم (بايت) <input name="bytes" dir="ltr"></label> <label>بصمة SHA-256 <input name="sha256" dir="ltr"></label>
        <button>تسجيل الخط في المسودة</button></form>
    </section>
    <section class="panel">
      <h2>القرّاء: التفاصيل والتحقق من الصوت</h2>
      <p>تُقارَن السور المدّعاة بالتسجيلات التي يملكها مصدر كل قارئ. إيقاف سورة لقارئ مرخّص يصل التطبيق الحالي (قائمة سوره)؛ أما القرّاء الافتراضيون ورواية القارئ وصورته وسياسة التوقيت فتُحفظ ولا يقرؤها التطبيق الحالي.</p>
      <?php foreach ($draft['reciters'] ?? defaultReaders() as $reader): if (empty($reader['enabled'])) continue; $d = $details[$reader['id']] ?? ['riwaya' => 'hafs', 'license' => 'listed', 'timing' => 'inherit', 'disabledSurahs' => []]; ?>
        <details><summary><strong><?= e($reader['ar']) ?></strong> <bdi>(<?= e((string) $reader['id']) ?>)</bdi> — <?= e(arabicDigits((string) count(quranCatalogSurahs($reader)))) ?> سورة</summary>
          <form method="post"><?php controls('qr_reciter_save'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="id" value="<?= e((string) $reader['id']) ?>">
            <label>الرواية <select name="riwaya"><?php foreach (QURAN_RIWAYAT as $r): ?><option<?= $d['riwaya'] === $r ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label>
            <label>الترخيص <select name="license"><?php foreach (['listed' => 'مذكور في المصدر', 'verified' => 'موثّق', 'restricted' => 'مقيَّد'] as $k => $v): ?><option value="<?= e($k) ?>"<?= $d['license'] === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
            <label>التوقيت <select name="timing"><option value="inherit"<?= $d['timing'] === 'inherit' ? ' selected' : '' ?>>من المزوّد المعتمد</option><option value="none"<?= $d['timing'] === 'none' ? ' selected' : '' ?>>بلا تظليل</option></select></label>
            <label>صورة القارئ (رابط https من mp3quran.net أو quran.foundation) <input name="portrait" dir="ltr" value="<?= e((string) ($d['portrait'] ?? '')) ?>"></label>
            <label>سور موقوفة (أرقام مفصولة بفاصلة) <input name="disabled" dir="ltr" value="<?= e(implode(', ', $d['disabledSurahs'])) ?>"></label>
            <button>حفظ في المسودة</button></form>
        </details>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>الترجمات</h2>
      <p>الفهرس ثابت ومدعوم؛ اللغة والمزوّد والعزو من الفهرس لا من الإدخال. تُرفض أي خريطة آيات لا تطابق المصحف.</p>
      <?php foreach (quranTranslations() as $key => $t): ?>
        <form method="post" class="inline"><?php controls('qr_translation_set'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="key" value="<?= e($key) ?>">
          <strong><?= e($t['name']['ar']) ?></strong> (<?= e($t['language']) ?>) — <?= e($t['attribution']['ar']) ?> — <?= $store['translations'][$key] ? 'مفعّلة' : 'موقوفة' ?>
          <input type="hidden" name="enabled" value="<?= $store['translations'][$key] ? '0' : '1' ?>"><button class="quiet"><?= $store['translations'][$key] ? 'إيقاف في المسودة' : 'تفعيل في المسودة' ?></button></form>
      <?php endforeach; ?>
      <form method="post"><?php controls('qr_translation_check'); ?><input type="hidden" name="revision" value="<?= $revision ?>">
        <label>تحقق من خريطة ترجمة (JSON: sura وaya وtranslation لكل آية) <textarea name="rows" rows="3" dir="ltr"></textarea></label><button>تحقق دون حفظ</button></form>
      <?php if ($result !== null && ($result['kind'] ?? '') === 'translation'): ?>
        <?php if ($result['problems'] === []): ?><p class="alert" role="status">الخريطة تطابق المصحف (<?= e(arabicDigits((string) $result['rows'])) ?> صفًا).</p>
        <?php else: ?><p class="alert warn" role="alert">الخريطة لا تطابق المصحف وتُرفض:</p><ul><?php foreach ($result['problems'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php endif; ?>
    </section>
    <section class="panel">
      <h2>صحة خدمة القرآن وحصتها</h2>
      <p>يُعرض ما قيس فعلًا فقط. بلا قياس مسجّل يظهر «غير متاح»؛ لا مفاتيح ولا سجلات طلبات.</p>
      <form method="post" class="inline"><?php controls('qr_health_probe'); ?><button class="quiet">قياس الآن</button></form>
      <?php foreach (quranHealthView($db, time()) as $resource => $h): ?><div><strong><?= e(['catalog' => 'الفهرس', 'recitation' => 'التلاوة', 'mushaf' => 'صفحات المصحف', 'translation' => 'الترجمة', 'timing' => 'التوقيت'][$resource]) ?></strong>: <?= e(qrM4HealthLine($h)) ?></div><?php endforeach; ?>
    </section>
    <?php
}
