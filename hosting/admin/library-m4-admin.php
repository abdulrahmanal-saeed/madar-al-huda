<?php
declare(strict_types=1);

require_once __DIR__ . '/library-m4.php';
require_once __DIR__ . '/content-news.php';
require_once __DIR__ . '/m4-screen.php';

/*
 * M4-04: the dashboard page «المكتبة: السلاسل والمقالات والحديث» (section library_catalog) and its actions (lib_*).
 * Owner only. Nothing here publishes by itself: drafts are private; the three live-changing actions (library publication,
 * article withdrawal/restoration, hiding/showing story recordings) each show a preview first and run with its single-use confirmation.
 */

const LIB_M4_ACTIONS = ['lib_publish_preview', 'lib_cancel', 'lib_article_draft', 'lib_article_preview', 'lib_article_apply', 'lib_story_preview', 'lib_story_apply',
    'lib_provider_save', 'lib_provider_clear'];
/** The existing story actions that move recordings: they now start a preview instead of moving files. */
const LIB_M4_STORY_LEGACY = ['archive_story', 'restore_story', 'archive_stories', 'restore_stories'];

function libM4Handles(string $action): bool
{
    return in_array($action, LIB_M4_ACTIONS, true) || in_array($action, LIB_M4_STORY_LEGACY, true);
}

/** The episode key («Idris-007») a story file name refers to, or null. */
function libM4StoryKey(string $file): ?string
{
    $name = preg_match('/\A[a-f0-9]{16}--(.+)\z/', $file, $m) === 1 ? $m[1] : $file;
    return preg_match('/\AMadar-([A-Za-z][A-Za-z-]*-[0-9]{1,6})\.(mp3|mp4)\z/', $name, $m) === 1 ? $m[1] : null;
}

/** A local date-time field (UTC) as seconds, null when empty. */
function libM4Time(string $value): ?int
{
    if ($value === '') return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d\TH:i') !== $value) throw new InvalidArgumentException('تاريخ السماح غير صالح.');
    return $date->getTimestamp();
}

/** Saves (or removes) the Hadith provider choice in the draft. The draft revision the window saw must still be current. */
function libraryM4ProviderDraft(PDO $db, int $revision, ?array $selection): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $row = $db->query('SELECT draft, revision FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['revision'] !== $revision) throw new InvalidArgumentException('تغيّرت المسودة. أعِد فتح الصفحة ثم احفظ التعديل.');
        $next = hadithProviderDraft(json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR), $selection);
        $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode($next)]);
        $db->exec('COMMIT');
    } catch (Throwable $failure) {
        $db->exec('ROLLBACK');
        throw $failure;
    }
}

/**
 * Runs one lib_* action. Returns ['notice' => string] for an action that finished, or ['preview' => array, 'kind' => string]
 * for one that shows a preview in place.
 */
/** The preview every dashboard entry point to the library publication opens (header button, library page, ChatGPT request). */
function libM4PublishPreview(PDO $db, array $user, ?int $request = null): array
{
    return libraryM4Preview($db, $user) + ($request === null ? [] : ['request' => $request]) + (m1Enabled() ? ['candidate' => m1Digest($db, library($db))] : []);
}

function libM4Action(PDO $db, array $user, string $action): array
{
    if (!libM4Handles($action)) throw new InvalidArgumentException('Unknown library action');
    $actor = 'user:' . (int) ($user['id'] ?? 0);
    switch ($action) {
        case 'lib_publish_preview':
            return ['kind' => 'publish', 'preview' => libM4PublishPreview($db, $user)];
        case 'lib_cancel':
            m4PreviewRevoke($db, $actor, field('token'));
            return ['notice' => 'أُلغيت المعاينة. لم يتغيّر شيء.'];
        case 'lib_article_draft':
            $fallback = array_values(array_filter(['ar', 'en'], static fn (string $l): bool => field('fallback_' . $l) === '1'));
            $life = articleM4Draft($db, $user, field('id'), ['state' => field('state'), 'notBefore' => libM4Time(field('not_before')),
                'locales' => ['ar' => field('locale_ar') === '1', 'en' => field('locale_en') === '1'], 'fallback' => $fallback], integer(field('revision'), 1, PHP_INT_MAX));
            return ['notice' => 'حُفظت حالة المقال في المسودة (' . $life['state'] . '). لا يظهر للقرّاء قبل نشر المكتبة بعد معاينتها.'];
        case 'lib_article_preview':
            return ['kind' => 'article', 'preview' => articleM4Preview($db, $user, field('id'), field('mode'))];
        case 'lib_article_apply':
            $done = articleM4Apply($db, $user, field('id'), field('mode'), field('token'));
            return ['notice' => $done['action'] === 'withdraw' ? 'سُحب المقال من التغذيتين وصفحاته. نصّه محفوظ ويمكن استعادته.' : 'استُعيد المقال بنصّه المحفوظ.'];
        case 'lib_story_preview':
        case 'archive_story':
        case 'restore_story':
        case 'archive_stories':
        case 'restore_stories':
            [$mode, $keys] = match ($action) {
                'archive_story' => ['withdraw', [libM4StoryKey(field('file')) ?? throw new InvalidArgumentException('اسم الملف غير صالح.')]],
                'restore_story' => ['publish', [libM4StoryKey(field('file')) ?? throw new InvalidArgumentException('اسم الملف غير صالح.')]],
                'archive_stories' => ['withdraw', bulkSelection('episodes')],
                'restore_stories' => ['publish', bulkSelection('episodes')],
                default => [field('mode'), bulkSelection('episodes')],
            };
            return ['kind' => 'story', 'preview' => libraryM4StoryPreview($db, $user, $mode, $keys, storyMedia(), storyStaging())];
        case 'lib_story_apply':
            $keys = array_values(array_filter(explode(',', field('keys')), static fn (string $k): bool => $k !== ''));
            $moved = libraryM4StoryApply($db, $user, field('mode'), $keys, field('token'), storyMedia(), storyStaging());
            return ['notice' => (field('mode') === 'publish' ? 'أُظهرت ' : 'أُخفيت ') . arabicDigits((string) count($keys)) . ' حلقة (' . arabicDigits((string) $moved) . ' ملف) بنفس أرقامها.'];
        case 'lib_provider_save':
            libraryM4ProviderDraft($db, integer(field('revision'), 1, PHP_INT_MAX), ['primary' => field('primary'), 'secondary' => field('secondary'), 'useCached' => field('use_cached') === '1']);
            return ['notice' => 'حُفظ اختيار مزوّد الحديث في المسودة؛ لا يظهر للقرّاء قبل نشر المكتبة بعد معاينتها.'];
        default:
            libraryM4ProviderDraft($db, integer(field('revision'), 1, PHP_INT_MAX), null);
            return ['notice' => 'أُزيل اختيار المزوّد من المسودة؛ يعود التطبيق إلى سلوكه الحالي.'];
    }
}

// ---- The page -------------------------------------------------------------------------------------------------------------------------------

function libM4Time2(?int $t): string
{
    return $t === null ? '—' : gmdate('Y-m-d H:i', $t) . ' UTC';
}

function libM4Reading(?array $r): string
{
    if ($r === null) return 'لا يوجد (غير منشور)';
    return $r['feed'] . ' · العربية: ' . $r['pages']['ar'] . ' · English: ' . $r['pages']['en'];
}

function libM4PublicationNote(array $publication): void
{
    ?>
    <p class="alert <?= $publication['allowed'] ? '' : 'warn' ?>" role="status">
      <strong><?= e($publication['type']) ?></strong> — <?= e($publication['proves']) ?><br>
      <?= $publication['allowed'] ? 'يمكن نشره نهائيًا.' : e((string) $publication['reason']) ?>
      <br><small>غير مُثبَت بعد: <?= e($publication['remaining']) ?><?= $publication['release'] !== '' ? ' — يحتاج: ' . e($publication['release']) : '' ?></small>
    </p>
    <?php
}

function libM4ConfirmForm(string $action, array $fields, ?array $confirmation, string $label): void
{
    if ($confirmation === null) return;
    ?>
    <form method="post" class="inline">
      <?php controls($action); ?>
      <?php foreach ($fields as $name => $value): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>"><?php endforeach; ?>
      <input type="hidden" name="token" value="<?= e($confirmation['token']) ?>">
      <button class="primary"><?= e($label) ?></button>
    </form>
    <form method="post" class="inline">
      <?php controls('lib_cancel'); ?>
      <input type="hidden" name="token" value="<?= e($confirmation['token']) ?>">
      <button class="quiet">إلغاء بلا أي أثر</button>
    </form>
    <p><small>التأكيد لمرة واحدة وينتهي بعد قليل ويرتبط بما تراه الآن؛ أي تغيير في المسودة أو الملفات أو النسخة الحية يلغيه.</small></p>
    <?php
}

/** The «Quran» block of a publication preview (added to the library preview). */
function dfM4Value(mixed $value): string
{
    if ($value === null) return '—';
    if (is_bool($value)) return $value ? 'نعم' : 'لا';
    if (is_float($value)) return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    return (string) $value;
}

function dfM4SourceLabel(string $source): string
{
    return ['user' => 'اختيار المستخدم (يبقى)', 'owner-default' => 'افتراضي المالك', 'app-default' => 'افتراضي التطبيق'][$source] ?? $source;
}

/** The preview block the publication preview shows for the defaults area. */
function dfM4PreviewBlock(array $d): void
{
    ?>
    <section class="panel"><h3>الإعدادات الافتراضية والتقويم: ما يراه كل مستخدم</h3>
      <p><small><?= e($d['simulation']) ?></small></p>
      <p>اليوم <bdi><?= e($d['today']['day']) ?></bdi> — التاريخ الهجري: قبل <bdi><?= e((string) ($d['today']['before'] ?? '—')) ?></bdi> · بعد <bdi><?= e((string) ($d['today']['after'] ?? '—')) ?></bdi> (إزاحة <?= e((string) $d['today']['adjustBefore']) ?> ← <?= e((string) $d['today']['adjustAfter']) ?>)</p>
      <?php foreach ($d['personas'] as $persona): ?>
        <details open><summary><strong><?= e($persona['label']) ?></strong> — <?= $persona['changes'] === [] ? 'لا يتغيّر عنده شيء' : e(arabicDigits((string) count($persona['changes']))) . ' تغيير' ?></summary>
          <ul><?php foreach ($persona['changes'] as $c): ?><li><bdi><?= e($c['setting']) ?></bdi>: <?= e(dfM4Value($c['before'])) ?> ← <?= e(dfM4Value($c['after'])) ?> (<?= e(dfM4SourceLabel($c['source'])) ?>)</li><?php endforeach; ?></ul>
          <?php if ($persona['keptAsChosen'] !== []): ?><p>يبقى كما اختاره: <?php foreach ($persona['keptAsChosen'] as $k): ?><bdi><?= e($k) ?></bdi> <?php endforeach; ?></p><?php endif; ?>
        </details>
      <?php endforeach; ?>
      <?php foreach ($d['regions'] as $r): ?>
        <p><strong><bdi><?= e($r['country']) ?></bdi></strong>: الطريقة <bdi><?= e($r['before']['method']) ?></bdi> ← <bdi><?= e($r['after']['method']) ?></bdi>
          <?php if ($r['after']['fixture'] !== null): ?>(فجر <?= e(dfM4Value($r['after']['fixture']['fajr'])) ?>° · عشاء <?= e($r['after']['fixture']['interval'] > 0 ? $r['after']['fixture']['interval'] . ' دقيقة' : dfM4Value($r['after']['fixture']['isha']) . '°') ?>)<?php endif; ?>
          — الإقامة: <bdi><?= e(implode('/', $r['after']['iqama'])) ?></bdi> — عصر الحنفية: <?= e(dfM4Value($r['after']['hanafiAsr'])) ?></p>
      <?php endforeach; ?>
      <?php if ($d['occasions'] !== []): ?><h4>المناسبات</h4><ul><?php foreach ($d['occasions'] as $o): ?>
        <li><bdi><?= e($o['id']) ?> <?= e((string) $o['hijriYear']) ?></bdi>: <?= e((string) ($o['beforeDate'] ?? '—')) ?> ← <?= e($o['afterDate']) ?><?= $o['hidden'] ? ' (مخفية)' : '' ?></li>
      <?php endforeach; ?></ul><?php endif; ?>
      <?php if ($d['ramadan']['changed']): ?><p class="alert warn">تواريخ رحلة رمضان تتغيّر، والتطبيق الحالي <strong>يقرؤها فعلًا</strong>: <bdi><?= e(json_encode($d['ramadan']['after'] ?? new stdClass(), JSON_UNESCAPED_UNICODE)) ?></bdi></p><?php endif; ?>
      <?php $reminders = [$d['values']['before']['reminders'], $d['values']['after']['reminders']]; if ($reminders[0] !== $reminders[1]): ?><h4><?= e(m2L('بداية تذكيرات الجهاز', 'Starting points of the phone’s reminders')) ?></h4><ul>
        <?php foreach (DEFAULTS_REMINDER_TIMES as $k => $rule): $of = static fn (array $r): string => $rule['max'] === 1439 ? defaultsClock($r['times'][$k] ?? $rule['default']) : (string) ($r['times'][$k] ?? $rule['default']); if ($of($reminders[0]) !== $of($reminders[1])): ?><li><?= e(m2L(...DEFAULTS_REMINDER_NAMES[$k])) ?>: <bdi dir="ltr"><?= e($of($reminders[0])) ?></bdi> ← <bdi dir="ltr"><?= e($of($reminders[1])) ?></bdi></li><?php endif; endforeach; ?>
        <?php foreach (DEFAULTS_REMINDER_TEXTS as $k => $shipped): foreach (['ar', 'en'] as $i => $l): $of = static fn (array $r): string => $r['texts'][$k][$l] ?? $shipped[$i]; if ($of($reminders[0]) !== $of($reminders[1])): ?><li><?= e(m2L(...DEFAULTS_REMINDER_NAMES[$k]) . ($l === 'ar' ? m2L(' — عربي', ' — Arabic') : m2L(' — إنجليزي', ' — English'))) ?>: <bdi><?= e($of($reminders[0])) ?></bdi> ← <bdi><?= e($of($reminders[1])) ?></bdi></li><?php endif; endforeach; endforeach; ?></ul>
        <p><?= e(m2L('لا يشغّل هذا أي تذكير. الأوقات لمن لم يحفظ إعدادات تذكيراته، والنصوص لمن شغّل التذكير بنفسه.', 'This turns no reminder on. The times are for those who saved no reminder settings; the wording is for those who turned a reminder on themselves.')) ?></p><?php endif; ?>
      <?php if ($d['releaseNeeds'] !== []): ?><p>يحتاج إصدار تطبيق أحدث ليقرأه: <?php foreach ($d['releaseNeeds'] as $need): ?><bdi><?= e($need) ?></bdi> <?php endforeach; ?></p><?php endif; ?>
      <h4>ما يبقى كما هو</h4><ul><?php foreach ($d['stays'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    </section>
    <?php
}

/** The preview block the publication preview shows for the worship area. */
function wsM4PreviewBlock(array $w): void
{
    $kinds = ['dhikr' => 'ذكر', 'merit' => 'فضيلة', 'hisn' => 'موضوع حصن', 'dua' => 'دعاء قرآني', 'dailyDua' => 'دعاء يومي', 'name' => 'اسم'];
    $reviews = ['approved' => 'معتمد', 'stale' => 'عُدِّل بعد اعتماده', 'pending' => 'غير معتمد'];
    ?>
    <section class="panel"><h3>الأذكار والأدعية والحصن والأسماء والزكاة: ما يراه كل مستخدم</h3>
      <p><small><?= e($w['simulation']) ?></small></p>
      <?php if ($w['items'] !== []): ?><h4>عناصر تتغيّر (<?= e(arabicDigits((string) count($w['items']))) ?>)</h4><ul>
        <?php foreach ($w['items'] as $i): ?><li><bdi><?= e($kinds[$i['kind']] ?? $i['kind']) ?> «<?= e($i['label']) ?>»</bdi> — <?= $i['change'] === 'new' ? 'جديد' : 'معدَّل' ?> — <?= e($reviews[$i['review']] ?? $i['review']) ?><?= $i['eligible'] ? ' — مؤهَّل للنشر المجدول لاحقًا' : '' ?>
          <?php foreach ($i['problems'] as $problem): ?><br><span class="alert warn"><?= e($problem) ?></span><?php endforeach; ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php if ($w['removed'] !== []): ?><h4>عناصر تُزال من النشر</h4><ul><?php foreach ($w['removed'] as $r): ?><li><bdi><?= e($kinds[$r['kind']] ?? $r['kind']) ?> «<?= e($r['label']) ?>»</bdi></li><?php endforeach; ?></ul>
        <p class="alert warn">عدّادات الأجهزة والمفضلة المحفوظة لهذه المعرّفات لن تظهر بعد التحديث (تبقى على الجهاز ولا تُمسح).</p><?php endif; ?>
      <?php foreach ($w['order']['groups'] as $g): ?>
        <p>المجموعة <bdi><?= e($g['group']) ?></bdi>: <?= ['reordered' => 'أُعيد ترتيبها فقط', 'changed' => 'تغيّر محتواها', 'new' => 'جديدة', 'removed' => 'محذوفة'][$g['kind']] ?>
          — بعد: <bdi><?= e(implode(' ← ', $g['after'])) ?></bdi><?= $g['kind'] === 'reordered' ? ' — العدّادات محفوظة بالمعرّفات فلا تتأثر' : '' ?></p>
      <?php endforeach; ?>
      <?php if ($w['order']['meritsReordered']): ?><p>الفضائل أُعيد ترتيبها فقط.</p><?php endif; ?>
      <?php if ($w['order']['hisnReordered']): ?><p>مواضيع الحصن أُعيد ترتيبها فقط.</p><?php endif; ?>
      <?php if ($w['zakat']['changed']): $ex = $w['zakat']['example']; ?>
        <h4>الزكاة (مثال بأرقام مخترعة، لا يُحفظ أي مدخل شخصي)</h4>
        <p>الأساس <bdi><?= e((string) $ex['basis']) ?></bdi><?= $ex['currency'] !== '' ? ' بعملة ' . e($ex['currency']) : '' ?><?= $ex['demoPrices'] ? ' — أسعار توضيحية لأن السعر المرجعي ناقص' : '' ?>:
          الثروة <bdi><?= e(dfM4Value($ex['result']['wealth'])) ?></bdi> · النصاب <bdi><?= e(dfM4Value($ex['result']['nisab'])) ?></bdi> · المستحق <bdi><?= e(dfM4Value($ex['result']['due'])) ?></bdi> (٢٫٥٪)</p>
        <?php foreach (['gold' => 'الذهب', 'silver' => 'الفضة'] as $metal => $name): ?><p><?= e($name) ?>: <?= ['missing' => 'لا سعر مرجعي', 'fresh' => 'سعر حديث', 'stale' => 'سعر متقادم'][$ex['status'][$metal]['status']] ?><?= $ex['status'][$metal]['ageDays'] !== null ? ' (عمره ' . e(arabicDigits((string) $ex['status'][$metal]['ageDays'])) . ' يومًا)' : '' ?></p><?php endforeach; ?>
      <?php endif; ?>
      <?php foreach ($w['defaults']['personas'] as $persona): ?>
        <details><summary><strong><?= e($persona['label']) ?></strong> — <?= $persona['changes'] === [] ? 'لا يتغيّر عنده شيء' : e(arabicDigits((string) count($persona['changes']))) . ' تغيير' ?></summary>
          <ul><?php foreach ($persona['changes'] as $c): ?><li><bdi><?= e($c['setting']) ?></bdi>: <?= e(dfM4Value($c['before'])) ?> ← <?= e(dfM4Value($c['after'])) ?></li><?php endforeach; ?></ul>
          <?php if ($persona['keptOnDevice'] !== []): ?><p>يبقى كما على جهازه: <?php foreach ($persona['keptOnDevice'] as $k): ?><bdi><?= e($k) ?></bdi> <?php endforeach; ?></p><?php endif; ?>
        </details>
      <?php endforeach; ?>
      <?php if ($w['releaseNeeds'] !== []): ?><p>يحتاج إصدار تطبيق أحدث ليقرأه: <?php foreach ($w['releaseNeeds'] as $need): ?><bdi><?= e($need) ?></bdi> <?php endforeach; ?></p><?php endif; ?>
      <h4>ما يبقى كما هو</h4><ul><?php foreach ($w['stays'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    </section>
    <?php
}

function qrM4AudioLine(array $rows): string
{
    return implode(' ← ', array_map(static fn (array $s): string => quranAudioSources()[$s['key']]['ar'] . ($s['enabled'] ? '' : ' (موقوف)'), $rows));
}

function qrM4PreviewBlock(array $q): void
{
    ?>
    <h3>موارد القرآن: ما يراه كل قارئ</h3>
    <p>الطبعات المتاحة: قبل — <bdi><?= e(implode('، ', $q['editions']['before']) ?: '—') ?></bdi> | بعد — <bdi><?= e(implode('، ', $q['editions']['after']) ?: '—') ?></bdi></p>
    <?php foreach ($q['editions']['samples'] as $who => $s): ?><div>قارئ يفتح (<?= e($who) ?>): قبل — <bdi><?= e((string) $s['before']) ?></bdi> | بعد — <bdi><?= e((string) $s['after']) ?></bdi></div><?php endforeach; ?>
    <p><small><?= e($q['editions']['note']) ?></small></p>
    <?php if ($q['hosted']['before'] !== $q['hosted']['after']): foreach (['before' => 'قبل', 'after' => 'بعد'] as $side => $label): ?>
      <p>المصاحف المضافة من الإدارة (<?= e($label) ?>): <?php foreach ($q['hosted'][$side] as $h): ?><bdi><?= e($h['name']) ?></bdi> — نسخة <?= e(arabicDigits((string) $h['version'])) ?>، <?= e(arabicDigits((string) $h['pages'])) ?> صفحة، <?= e(arabicDigits((string) round($h['bytes'] / 1048576, 1))) ?> م.ب، <?= $h['available'] ? 'متاحة' : 'موقوفة' ?>. <?php endforeach; ?><?= $q['hosted'][$side] === [] ? '—' : '' ?></p>
    <?php endforeach; endif; ?>
    <?php if ($q['audioSources']['before'] !== $q['audioSources']['after']): ?><p>مصادر الصوت بالترتيب: قبل — <?= e(qrM4AudioLine($q['audioSources']['before'])) ?> | بعد — <?= e(qrM4AudioLine($q['audioSources']['after'])) ?></p><?php endif; ?>
    <p>القرّاء: يُضاف <?= e(arabicDigits((string) count($q['reciters']['added']))) ?> · يُزال <?= e(arabicDigits((string) count($q['reciters']['removed']))) ?> · كما هو <?= e(arabicDigits((string) $q['reciters']['unchanged'])) ?></p>
    <?php foreach ($q['reciters']['returning'] as $r): ?><div>مستمع اختار <bdi><?= e($r['name']) ?></bdi>: <?= $r['stillOffered'] ? 'ما زال في القائمة' : 'لم يعد في القائمة' ?></div><?php endforeach; ?>
    <?php foreach ($q['reciters']['details'] as $d): ?>
      <div><bdi><?= e($d['name']) ?></bdi>: السور المتاحة <?= e(arabicDigits((string) ($d['surahsBefore'] ?? '—'))) ?> ← <?= e(arabicDigits((string) ($d['surahsAfter'] ?? '—'))) ?> —
        <?= $d['shippedAppHonoursSurahList'] ? 'يقرأ التطبيق الحالي قائمة سوره' : 'لا يقرأ التطبيق الحالي هذه التفاصيل (يحتاج إصدارًا أحدث)' ?></div>
    <?php endforeach; ?>
    <?php if ($q['reciters']['portraits']['before'] !== $q['reciters']['portraits']['after']): ?><p class="alert warn">صور القرّاء تتغيّر (تغيير بصري): لا نشر نهائي قبل إثبات التخطيط.</p><?php endif; ?>
    <p>الترجمات المفعّلة: قبل — <bdi><?= e(implode('، ', $q['translations']['before']) ?: '—') ?></bdi> | بعد — <bdi><?= e(implode('، ', $q['translations']['after']) ?: '—') ?></bdi></p>
    <?php if ($q['releaseNeeds'] !== []): ?><p><small>يحتاج إصدار تطبيق أحدث ليظهر: <bdi><?= e(implode('، ', $q['releaseNeeds'])) ?></bdi></small></p><?php endif; ?>
    <?php
}

function libM4PreviewView(string $kind, array $p): void
{
    ?>
    <section class="panel" id="preview">
      <?php if ($kind === 'publish'): ?>
        <h2>معاينة نشر المكتبة</h2>
        <?php if ($p['areas'] === []): ?><p>لا فرق بين المسودة والنسخة المنشورة في السلاسل أو المقالات أو مزوّد الحديث أو موارد القرآن أو الإعدادات الافتراضية والتقويم أو الأذكار والأدعية والأسماء والزكاة؛ النشر عادي.</p><?php endif; ?>
        <?php foreach ($p['blockers'] as $blocker): ?><p class="alert warn" role="alert"><?= e($blocker) ?></p><?php endforeach; ?>
        <?php $s = $p['series']; ?>
        <?php if (in_array('series', $p['areas'], true)): ?>
          <h3>السلاسل والمواسم والحلقات</h3>
          <ul>
            <?php foreach ($s['added'] as $id): ?><li>سلسلة جديدة: <bdi><?= e($id) ?></bdi></li><?php endforeach; ?>
            <?php foreach ($s['removed'] as $id): ?><li>تُزال من التطبيق: <bdi><?= e($id) ?></bdi></li><?php endforeach; ?>
            <?php foreach ($s['changed'] as $id): ?><li>تغيير في: <bdi><?= e($id) ?></bdi></li><?php endforeach; ?>
            <?php foreach ($s['orderChanged'] as $where): ?><li>ترتيب جديد: <bdi><?= e($where) ?></bdi> — الأرقام ومراجع التشغيل كما هي</li><?php endforeach; ?>
            <?php foreach ($s['aliases'] as $id => $a): ?><li>أسماء قديمة لـ <bdi><?= e($id) ?></bdi>: <bdi><?= e(implode('، ', $a['before']) ?: '—') ?></bdi> ← <bdi><?= e(implode('، ', $a['after']) ?: '—') ?></bdi></li><?php endforeach; ?>
            <?php foreach ($s['covers'] as $c): ?><li>غلاف يتغيّر (تغيير بصري): <bdi><?= e(is_array($c) ? json_encode($c, JSON_UNESCAPED_UNICODE) : (string) $c) ?></bdi></li><?php endforeach; ?>
          </ul>
          <p>مراجع التشغيل الباقية كما هي: <strong><?= e(arabicDigits((string) $s['playbackUnchanged'])) ?></strong> — الجديدة: <strong><?= e(arabicDigits((string) count($s['playbackAdded']))) ?></strong> — التي تختفي: <strong><?= e(arabicDigits((string) count($s['playbackRemoved']))) ?></strong></p>
          <?php foreach ($s['playbackRemoved'] as $gone): ?>
            <p class="alert warn"><bdi><?= e($gone['playbackKey']) ?></bdi>: <?= e($gone['effect']) ?> النص المكتوب: <?= e($gone['transcript']) ?>.</p>
          <?php endforeach; ?>
        <?php endif; ?>
        <?php if (in_array('articles', $p['areas'], true)): ?>
          <h3>المقالات: ما يراه كل قارئ</h3>
          <?php foreach ($p['articles'] as $a): ?>
            <div class="row"><strong><bdi><?= e($a['id']) ?></bdi></strong> (<?= e($a['change']) ?> · <?= e($a['state']) ?><?= $a['notBefore'] !== null ? ' · يُسمح من ' . e(libM4Time2($a['notBefore'])) : '' ?>)
              <?php foreach ($a['reading'] as $when => $r): ?>
                <div><?= $when === 'now' ? 'الآن' : 'عند تاريخ السماح' ?>: قبل — <?= e(libM4Reading($r['before'])) ?> | بعد — <?= e(libM4Reading($r['after'])) ?></div>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($p['provider'] !== null): ?>
          <h3>مزوّد الحديث</h3>
          <?php foreach ($p['provider']['public']['providers'] ?? [] as $prov): ?>
            <p><strong><?= e($prov['label']['ar']) ?></strong> (<?= e($prov['kind'] === 'internal' ? 'أرشيف داخلي' : 'مزوّد خارجي') ?><?= $prov['host'] !== null ? ' · ' . e($prov['host']) : '' ?>) — <?= e($prov['attribution']['ar']) ?> <?= e($prov['terms']['ar']) ?></p>
          <?php endforeach; ?>
          <ul><?php foreach ($p['provider']['scenarios'] as $name => $sim): ?><li><?= e($name) ?>: <?= e($sim['message']) ?></li><?php endforeach; ?></ul>
          <p><small>درجة الحديث تبقى كما يقولها المصدر؛ لا يغيّرها هذا الاختيار.</small></p>
        <?php endif; ?>
        <?php if (($p['quran'] ?? null) !== null) qrM4PreviewBlock($p['quran']); ?>
        <?php if (($p['defaults'] ?? null) !== null) dfM4PreviewBlock($p['defaults']); ?>
        <?php if (($p['worship'] ?? null) !== null) wsM4PreviewBlock($p['worship']); ?>
        <?php foreach ([['الإعدادات والألوان وباقي المحتوى', $p['other'] ?? []], ['نصوص الحلقات', $p['texts'] ?? []]] as [$heading, $changes]): if ($changes !== []): ?>
          <h3><?= e($heading) ?></h3>
          <?php require __DIR__ . '/diff-view.php'; ?>
        <?php endif; endforeach; ?>
        <p><?= e($p['effect']) ?></p>
        <?php if (!isset($p['request'])) m4ScreenButton(['kind' => 'library']); ?>
        <?php libM4PublicationNote($p['publication']); ?>
        <?php if ($p['confirmation'] !== null): ?>
          <form method="post" action="./?section=<?= isset($p['request']) ? 'chatgpt' : 'library_catalog' ?>"<?= isset($p['request']) ? ' class="inline"' : '' ?>>
            <?php controls(isset($p['request']) ? 'agent_publish_approve' : 'publish', $p['revision']); ?>
            <?php if (isset($p['request'])): ?><input type="hidden" name="request" value="<?= e($p['request']) ?>"><?php endif; ?>
            <?php if (isset($p['candidate'])): ?><input type="hidden" name="candidate" value="<?= e($p['candidate']) ?>"><?php endif; ?>
            <input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
            <?php if (!isset($p['request'])): $optionalNews = true; $newsContent = $p['content']; require __DIR__ . '/content-news-fields.php'; endif; ?>
            <button class="primary">نعم، انشر المكتبة بما رأيته</button>
          </form>
          <form method="post" class="inline"><?php controls('lib_cancel'); ?><input type="hidden" name="token" value="<?= e($p['confirmation']['token']) ?>"><button class="quiet">إلغاء بلا أي أثر</button></form>
        <?php endif; ?>
      <?php elseif ($kind === 'article'): ?>
        <h2>معاينة <?= $p['action'] === 'withdraw' ? 'سحب' : 'استعادة' ?> المقال <bdi><?= e($p['article']) ?></bdi></h2>
        <?php foreach ($p['simulation']['before'] as $when => $before): ?>
          <p><?= $when === 'now' ? 'الآن' : 'عند ' . e(libM4Time2($p['times']['atNotBefore'] ?? null)) ?> — قبل: <?= e(libM4Reading($before)) ?> ← بعد: <?= e(libM4Reading($p['simulation']['after'][$when])) ?></p>
        <?php endforeach; ?>
        <p><?= e($p['effect']) ?></p>
        <p><?= e($p['cachedCopies']) ?></p>
        <?php m4ScreenButton(['kind' => 'article', 'id' => $p['article'], 'action' => $p['action']]); ?>
        <?php libM4PublicationNote($p['publication']); ?>
        <?php libM4ConfirmForm('lib_article_apply', ['id' => $p['article'], 'mode' => $p['action']], $p['confirmation'], $p['action'] === 'withdraw' ? 'نعم، اسحب المقال' : 'نعم، استعد المقال'); ?>
      <?php else: ?>
        <h2>معاينة <?= $p['mode'] === 'withdraw' ? 'إخفاء' : 'إظهار' ?> تسجيلات القصص</h2>
        <?php foreach ($p['problems'] as $problem): ?><p class="alert warn" role="alert"><?= e($problem) ?></p><?php endforeach; ?>
        <ul><?php foreach ($p['files'] as $name): ?><li><bdi><?= e($name) ?></bdi></li><?php endforeach; ?></ul>
        <?php foreach ($p['impact'] as $line): ?><p><bdi><?= e($line['key']) ?></bdi><?= $line['playback'] !== null ? ' — مرجع التشغيل <bdi>' . e($line['playback']) . '</bdi>' : '' ?> — النص: <?= e($line['transcript']) ?> — <?= e($line['effect']) ?></p><?php endforeach; ?>
        <p>الملفات لا تُحذف؛ الأرقام ومراجع التشغيل والنصوص كما هي.</p>
        <?php libM4PublicationNote($p['publication']); ?>
        <?php libM4ConfirmForm('lib_story_apply', ['mode' => $p['mode'], 'keys' => implode(',', $p['keys'])], $p['confirmation'], $p['mode'] === 'withdraw' ? 'نعم، أخفِ الحلقات' : 'نعم، أظهر الحلقات'); ?>
      <?php endif; ?>
    </section>
    <?php
}

function libM4View(PDO $db, array $user, ?array $result): void
{
    $row = library($db);
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
    $revision = (int) $row['revision'];
    $now = time();
    $transcripts = libraryTranscriptIndex($db);
    $stories = [];
    $held = [];
    try {
        $stories = groupStoryFiles(listStoryFiles(storyMedia(), false), false);
        $held = groupStoryFiles(listStoryFiles(storyStaging(), true), true);
    } catch (Throwable) {
        // The media folders are only absent on a fresh install; the page still lists the rest.
    }
    $catalog = libraryCatalog($draft, $published, ['transcripts' => $transcripts, 'stories' => $stories, 'held' => $held]);
    $areas = libraryM4Areas($draft, $published);
    if ($result !== null && isset($result['preview'])) libM4PreviewView($result['kind'], $result['preview']);
    ?>
    <section class="panel">
      <h2>النشر</h2>
      <p>الفروق بين المسودة والنسخة المنشورة في: <?= $areas === [] ? '— لا شيء' : e(implode('، ', array_map(static fn (string $a): string => ['series' => 'السلاسل', 'articles' => 'المقالات', 'provider' => 'مزوّد الحديث', 'quran' => 'موارد القرآن', 'defaults' => 'الإعدادات الافتراضية والتقويم', 'worship' => 'الأذكار والأدعية والحصن والأسماء والزكاة'][$a], $areas))) ?>.</p>
      <?php foreach ($catalog['collisions'] as $c): ?><p class="alert warn" role="alert">تعارض في الاسم «<bdi><?= e($c['name']) ?></bdi>» — يمنع النشر.</p><?php endforeach; ?>
      <form method="post" class="inline"><?php controls('lib_publish_preview'); ?><button class="primary">معاينة نشر المكتبة</button></form>
      <p><small>أي نشر يغيّر السلاسل أو المقالات أو مزوّد الحديث لا يتم إلا بهذه المعاينة وتأكيدها.</small></p>
    </section>
    <section class="panel">
      <h2>السلاسل والمواسم والحلقات</h2>
      <p>أنواع المحتوى: <?= e(implode('، ', array_map(static fn (array $t): string => $t['ar'], libraryContentTypes()))) ?>. النوع غير الموسم وغير الحلقة: السلسلة تحوي مواسم والموسم يحوي حلقات.</p>
      <?php foreach ($catalog['series'] as $s): ?>
        <details>
          <summary><strong><?= e($s['title']['ar'] ?? $s['id']) ?></strong> <bdi>(<?= e($s['id']) ?>)</bdi> — <?= e($catalog['types'][$s['type']]['ar'] ?? $s['type']) ?><?= $s['visible'] ? '' : ' — مخفية' ?></summary>
          <?php if ($s['aliases'] !== []): ?><p>أسماء قديمة: <bdi><?= e(implode('، ', $s['aliases'])) ?></bdi> ← <bdi><?= e($s['id']) ?></bdi></p><?php endif; ?>
          <?php if ($s['kind'] === 'section'): ?>
            <form method="post" action="./?section=library_sections" class="inline">
              <?php controls('save', $revision); ?><input type="hidden" name="op" value="aliases"><input type="hidden" name="id" value="<?= e($s['id']) ?>">
              <label>الأسماء القديمة (سطر لكل اسم) <textarea name="aliases" rows="2" dir="ltr"><?= e(implode("\n", $s['aliases'])) ?></textarea></label><button>حفظ في المسودة</button>
            </form>
            <form method="post" action="./?section=library_sections" class="inline">
              <?php controls('save', $revision); ?><input type="hidden" name="op" value="series_cover"><input type="hidden" name="id" value="<?= e($s['id']) ?>">
              <label>غلاف السلسلة (رابط HTTPS) <input name="cover" dir="ltr" value="<?= e((string) ($s['cover'] ?? '')) ?>"></label><button>حفظ في المسودة</button>
            </form>
            <?php foreach ($s['seasons'] as $season): ?>
              <h3><?= e($season['title']['ar'] ?? '') ?> <bdi>(<?= e((string) $season['id']) ?>)</bdi></h3>
              <ol>
                <?php foreach ($season['episodes'] as $ep): ?>
                  <li><bdi>#<?= e((string) $ep['number']) ?></bdi> <?= e($ep['title']['ar'] ?? '') ?> — <bdi><?= e($ep['playbackKey']) ?></bdi> — النص: <?= e($ep['transcript']) ?> — <?= $ep['state'] === 'published' ? 'منشورة' : 'مسودة' ?>
                    <?php foreach (['up' => 'أعلى', 'down' => 'أسفل'] as $dir => $label): ?>
                      <form method="post" action="./?section=library_sections" class="inline"><?php controls('save', $revision); ?>
                        <input type="hidden" name="op" value="episode_<?= e($dir) ?>"><input type="hidden" name="id" value="<?= e($s['id']) ?>"><input type="hidden" name="season" value="<?= e((string) $season['id']) ?>"><input type="hidden" name="episode" value="<?= e((string) $ep['id']) ?>">
                        <button class="quiet" aria-label="نقل <?= e($label) ?>"><?= $dir === 'up' ? '↑' : '↓' ?></button></form>
                    <?php endforeach; ?>
                  </li>
                <?php endforeach; ?>
              </ol>
              <form method="post" action="./?section=library_sections" class="inline"><?php controls('save', $revision); ?>
                <input type="hidden" name="op" value="season_cover"><input type="hidden" name="id" value="<?= e($s['id']) ?>"><input type="hidden" name="season" value="<?= e((string) $season['id']) ?>">
                <label>غلاف الموسم <input name="cover" dir="ltr" value="<?= e((string) ($season['cover'] ?? '')) ?>"></label><button>حفظ في المسودة</button></form>
            <?php endforeach; ?>
          <?php else: ?>
            <ul>
              <?php foreach ($s['episodes'] ?? [] as $ep): ?>
                <li><bdi><?= e($ep['key']) ?></bdi> — <bdi><?= e($ep['playbackKey']) ?></bdi> — النص: <?= e($ep['transcript']) ?> — <?= $ep['state'] === 'live' ? 'ظاهرة' : 'مخفية' ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
      <p><small>تغيير الترتيب والغلاف والأسماء القديمة يظهر في التطبيق الحالي بعد إصدار أحدث فقط؛ لا يتغيّر رقم أي حلقة منشورة ولا تقدّم أحد.</small></p>
    </section>
    <section class="panel">
      <h2>تسجيلات قصص الأنبياء</h2>
      <p>الرفع والنقل من Drive يبقيان مخفيين حتى تعرض معاينة الإظهار وتؤكدها.</p>
      <?php foreach ([['withdraw', 'ظاهرة', $stories, 'معاينة إخفاء المحدد'], ['publish', 'مخفية (في الانتظار أو الأرشيف)', $held, 'معاينة إظهار المحدد']] as [$mode, $heading, $list, $label]): ?>
        <h3><?= e($heading) ?></h3>
        <?php if ($list === []): ?><p>لا توجد حلقات.</p><?php else: ?>
          <form method="post"><?php controls('lib_story_preview'); ?><input type="hidden" name="mode" value="<?= e($mode) ?>">
            <?php foreach ($list as $ep): ?><label><input type="checkbox" name="episodes[]" value="<?= e($ep['key']) ?>"> <?= e($ep['label']) ?></label><br><?php endforeach; ?>
            <button><?= e($label) ?></button></form>
        <?php endif; ?>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>المقالات: الحالة والسماح والسحب</h2>
      <?php foreach ($draft['library']['articles'] ?? [] as $article):
          $life = articleLifecycleOf($article);
          $isLive = articleM4Find($published ?? [], (string) $article['id']) !== null; ?>
        <details>
          <summary><strong><?= e($article['title']['ar'] ?? $article['id']) ?></strong> <bdi>(<?= e($article['id']) ?>)</bdi> — <?= $life['legacy'] ? 'قديم (معتمد دائمًا)' : e($life['state']) ?><?= $life['notBefore'] !== null ? ' · من ' . e(libM4Time2($life['notBefore'])) : '' ?></summary>
          <?php if ($life['state'] !== 'withdrawn'): ?>
            <form method="post"><?php controls('lib_article_draft'); ?>
              <input type="hidden" name="id" value="<?= e($article['id']) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
              <label>الحالة <select name="state"><?php foreach (['draft' => 'مسودة', 'review' => 'قيد المراجعة', 'approved' => 'معتمد'] as $k => $v): ?><option value="<?= e($k) ?>"<?= $life['state'] === $k || ($life['legacy'] && $k === 'approved') ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
              <label>يُسمح بظهوره من (UTC) <input type="datetime-local" name="not_before" value="<?= e($life['notBefore'] === null ? '' : gmdate('Y-m-d\TH:i', $life['notBefore'])) ?>"></label>
              <label><input type="checkbox" name="locale_ar" value="1"<?= $life['locales']['ar'] ? ' checked' : '' ?>> العربية مفعّلة</label>
              <label><input type="checkbox" name="locale_en" value="1"<?= $life['locales']['en'] ? ' checked' : '' ?>> English مفعّلة</label>
              <label><input type="checkbox" name="fallback_ar" value="1"<?= in_array('ar', $life['fallback'], true) ? ' checked' : '' ?>> يجوز للعربية أن تحل محل لغة موقوفة</label>
              <label><input type="checkbox" name="fallback_en" value="1"<?= in_array('en', $life['fallback'], true) ? ' checked' : '' ?>> يجوز للإنجليزية أن تحل محل لغة موقوفة</label>
              <button>حفظ في المسودة</button></form>
          <?php endif; ?>
          <?php if ($isLive): ?>
            <?php $liveLife = articleLifecycleOf(articleM4Find($published ?? [], (string) $article['id']) ?? []); ?>
            <?php if ($liveLife['state'] === 'approved'): ?>
              <form method="post" class="inline"><?php controls('lib_article_preview'); ?><input type="hidden" name="id" value="<?= e($article['id']) ?>"><input type="hidden" name="mode" value="withdraw"><button class="danger">معاينة سحب المقال</button></form>
            <?php elseif ($liveLife['state'] === 'withdrawn'): ?>
              <form method="post" class="inline"><?php controls('lib_article_preview'); ?><input type="hidden" name="id" value="<?= e($article['id']) ?>"><input type="hidden" name="mode" value="rollback"><button>معاينة استعادة المقال</button></form>
            <?php endif; ?>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>مزوّد الحديث</h2>
      <p>الأرشيف الداخلي غير المزوّد الخارجي. تُختار القائمة المدعومة فقط؛ العنوان والعزو وشروط الإتاحة من المصدر نفسه، ولا يتغيّر تخريج أي حديث.</p>
      <?php $choice = $draft['library']['hadithProvider'] ?? ['primary' => '', 'secondary' => null, 'useCached' => true]; ?>
      <form method="post"><?php controls('lib_provider_save'); ?><input type="hidden" name="revision" value="<?= $revision ?>">
        <label>الأساسي <select name="primary"><?php foreach (hadithProviders() as $id => $prov): ?><option value="<?= e($id) ?>"<?= ($choice['primary'] ?? '') === $id ? ' selected' : '' ?>><?= e($prov['label']['ar']) ?> (<?= e($prov['kind'] === 'internal' ? 'أرشيف داخلي' : 'خارجي') ?>)</option><?php endforeach; ?></select></label>
        <label>الاحتياطي <select name="secondary"><option value="">— بلا —</option><?php foreach (hadithProviders() as $id => $prov): ?><option value="<?= e($id) ?>"<?= ($choice['secondary'] ?? '') === $id ? ' selected' : '' ?>><?= e($prov['label']['ar']) ?></option><?php endforeach; ?></select></label>
        <label><input type="checkbox" name="use_cached" value="1"<?= ($choice['useCached'] ?? true) ? ' checked' : '' ?>> يجوز عرض نسخة مخزّنة منشورة عند الانقطاع</label>
        <button>حفظ في المسودة</button></form>
      <?php if (isset($draft['library']['hadithProvider'])): ?><form method="post" class="inline"><?php controls('lib_provider_clear'); ?><input type="hidden" name="revision" value="<?= $revision ?>"><button class="quiet">إزالة الاختيار</button></form><?php endif; ?>
    </section>
    <?php
}
