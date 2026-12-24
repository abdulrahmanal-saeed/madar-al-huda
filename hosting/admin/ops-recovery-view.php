<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-recovery.php';
require_once __DIR__ . '/backup-retention.php';

/* M7-02: the page «النسخ والاستعادة». It says what would come back if the server were lost now, and never offers to put a copy over the live site. */

const OPS_DATA_NAMES = [
    'database' => [['قاعدة البيانات', 'Database'], ['المكتبة والمسودات والحسابات والسجل. ملف واحد، يُنسخ مشفرًا.', 'The library, drafts, accounts and the log. One file, copied encrypted.']],
    'snapshots' => [['لقطات قبل الاستيراد', 'Snapshots before imports'], ['نسخ من القاعدة تُؤخذ قبل كل استيراد كبير، وتُحفظ آخر 5 على نفس الخادم.', 'Copies of the database taken before each large import; the last 5 are kept on this same server.']],
    'stories_archive' => [['أرشيف القصص القديم', 'Old stories archive'], ['ملفات صوت قديمة نُقلت إلى Drive مرة واحدة.', 'Old audio files that were moved to Drive once.']],
    'academy' => [['صور وصوتيات الأكاديمية', 'Academy pictures and audio'], ['ملفات الدروس المرفوعة أو المستوردة.', 'Lesson files that were uploaded or imported.']],
    'library' => [['صوتيات المكتبة', 'Library audio'], ['الملفات الصوتية المرفوعة للمكتبة.', 'The audio files uploaded to the library.']],
    'stories' => [['قصص الأنبياء الصوتية', 'Prophet stories audio'], ['الملفات التي يستمع لها الناس الآن.', 'The files people listen to now.']],
    'files' => [['صور الموقع ومركز الوسائط', 'Site pictures and media centre'], ['الأغلفة وصور التصميم وما رُفع لمركز الوسائط.', 'Covers, design pictures and uploads to the media centre.']],
    'quran' => [['مصاحف مستضافة', 'Hosted mushafs'], ['ملفات المصاحف المحفوظة على الخادم، إن وُجدت.', 'Mushaf files kept on the server, if there are any.']],
];
const OPS_PLACES = ['drive' => ['Google Drive', 'Google Drive'], 'server' => ['نفس الخادم فقط', 'This same server only'], 'none' => ['لا وجهة', 'Nowhere']];
const OPS_RHYTHMS = ['periodic' => ['مهمة دورية كل 6 ساعات', 'A repeating job, every 6 hours'], 'before_import' => ['قبل كل استيراد كبير', 'Before each large import'], 'once' => ['نسخة لمرة واحدة، ليست دورية', 'A one-time copy, not a repeating one'], 'never' => ['لا يوجد نسخ', 'Not copied']];
/** Words and the colour of the health page that fits them. */
const OPS_VERDICTS = ['covered' => ['له نسخة حديثة', 'Has a recent copy', 'healthy'], 'old' => ['نسخته قديمة', 'Its copy is old', 'degraded'], 'once' => ['نُسخ مرة واحدة', 'Copied once', 'degraded'], 'partly' => ['منسوخ جزئيًا', 'Partly copied', 'degraded'], 'server_only' => ['على نفس الخادم', 'On this same server', 'degraded'], 'none' => ['بلا نسخة', 'No copy', 'down'], 'empty' => ['لا توجد ملفات', 'No files', 'unknown']];
const OPS_CASE_NAMES = [
    'sound' => ['نسخة سليمة ترجع كاملة', 'A sound copy comes back whole'], 'resumed' => ['استعادة توقفت ثم أكملت من مكانها', 'A restore that stopped goes on from where it was'], 'part_damaged' => ['جزء تالف: تُرفض', 'A damaged part: refused'],
    'part_missing' => ['جزء ناقص: تُرفض', 'A missing part: refused'], 'media_missing' => ['قاعدة كاملة وصور ناقصة: تُرفض', 'A whole database with missing media: refused'], 'newer_there' => ['في الوجهة ملف أحدث: لا يُلمس', 'A newer file is there: left alone'],
    'occupied' => ['الوجهة فيها ملفات: لا تُلمس', 'The destination has files: left alone'], 'wrong_key' => ['مفتاح خطأ: تُرفض', 'A wrong key: refused'],
];

const OPS_RECOVERY_ACTIONS = ['ops_drill'];

function opsRecoveryAction(PDO $db, array $user, string $action): string
{
    if (($user['role'] ?? '') !== 'owner' || $action !== 'ops_drill') throw new InvalidArgumentException(m2L('تجربة الاستعادة للمالك فقط.', 'Only the owner can run a restore drill.'));
    $r = opsDrill($db);
    return $r['ok'] ? m2L('نجحت التجربة: النسخة السليمة رجعت، وكل نسخة معيبة رُفضت.', 'The drill passed: the sound copy came back and every bad one was refused.') : m2L('التجربة لم تنجح. اقرأ الحالات بالأسفل.', 'The drill did not pass. Read the cases below.');
}

function opsVerdictChip(string $verdict): string { [$ar, $en, $tone] = OPS_VERDICTS[$verdict]; return '<span class="ops-chip ops-' . $tone . '">' . e(m2L($ar, $en)) . '</span>'; }

function opsRecoveryView(PDO $db, array $user, ?int $now = null): void
{
    $now ??= time();
    $copy = $_GET['copy'] ?? null;
    if (is_string($copy) && $copy !== '') { opsCopyView(preg_match('/^[A-Za-z0-9._-]{1,160}$/D', $copy) === 1 ? opsCopyPlan($db, $copy, $now) : null, $now); return; }
    $state = opsRecoveryState($db, $now);
    $verdicts = array_map(static fn (array $r): string => opsRecoveryVerdict($r, $now), $state);
    $drills = opsDrills($db);
    $scan = mediaLatestScan($db);
    $bare = array_filter($state, static fn (array $r): bool => $r['id'] !== 'database' && $r['id'] !== 'snapshots' && $r['covered'] < $r['files']);
    $bareFiles = array_sum(array_map(static fn (array $r): int => $r['files'] - $r['covered'], $bare));
    $bareBytes = array_sum(array_map(static fn (array $r): int => $r['bytes'] - $r['coveredBytes'], $bare));
    $dbCopy = $state['database']['okAt'];
    $lastGood = array_values(array_filter($drills, static fn (array $d): bool => $d['ok']))[0] ?? null;
    ?>
    <section class="panel ops-sum ops-sum-<?= $dbCopy === null ? 'down' : ($bareFiles > 0 || $verdicts['database'] !== 'covered' || $scan === null ? 'degraded' : 'healthy') ?>">
      <div><h2><?= e(m2L('لو ضاع الخادم الآن', 'If the server were lost now')) ?></h2>
        <ul class="ops-lines">
          <li><strong><?= e(m2L('يرجع: ', 'Comes back: ')) ?></strong><?= e($dbCopy === null ? m2L('لا شيء مؤكد. لا توجد نسخة لقاعدة البيانات خارج الخادم.', 'Nothing certain. There is no copy of the database outside the server.') : m2L('قاعدة البيانات كما كانت ', 'The database as it was ') . opsWhen($dbCopy, $now)) ?></li>
          <li><strong><?= e(m2L('لا يرجع: ', 'Does not come back: ')) ?></strong><?= e($scan === null ? m2L('غير معروف. لم يكتمل فحص للملفات بعد.', 'Not known. No file scan has finished yet.') : ($bareFiles === 0 ? m2L('لا توجد ملفات معروفة بلا نسخة.', 'No known file is without a copy.') : m2L("$bareFiles ملف بلا نسخة، حجمها ", "$bareFiles files without a copy, ") . opsSize($bareBytes))) ?></li>
          <li><strong><?= e(m2L('هل جُرّبت الاستعادة؟ ', 'Has restoring been tried? ')) ?></strong><?= e($lastGood === null ? m2L('لا. لم تنجح أي تجربة بعد.', 'No. No drill has passed yet.') : m2L('نجحت في المعمل على بيانات وهمية ', 'It passed in the laboratory on made-up data ') . opsWhen($lastGood['at'], $now)) ?></li>
          <li><strong><?= e(m2L('غلاف مفتاح الاستعادة: ', 'Recovery key wrapper: ')) ?></strong><?= e(cloudHasPassphraseWrap() ? m2L('محفوظ. جملة المرور عندك أنت فقط.', 'Saved. Only you hold the passphrase.') : m2L('غير محفوظ. النسخ المشفرة لن تُفتح لو ضاع الخادم.', 'Not saved. The encrypted copies cannot be opened if the server is lost.')) ?></li>
        </ul></div>
    </section>
    <ul class="ops-cards">
      <?php foreach ($state as $id => $r): $v = $verdicts[$id]; ?>
        <li class="ops-card ops-edge-<?= e(OPS_VERDICTS[$v][2]) ?>">
          <h3><?= e(m2L(...OPS_DATA_NAMES[$id][0])) ?> <?= opsVerdictChip($v) ?></h3>
          <p><?= e(m2L(...OPS_DATA_NAMES[$id][1])) ?></p>
          <dl>
            <div><dt><?= e(m2L('وجهة النسخ', 'Copied to')) ?></dt><dd><?= e(m2L(...OPS_PLACES[$r['copies']])) ?></dd></div>
            <div><dt><?= e(m2L('النوع', 'Kind')) ?></dt><dd><?= e(m2L(...OPS_RHYTHMS[$r['rhythm']])) ?></dd></div>
            <div><dt><?= e(m2L('الحجم', 'Size')) ?></dt><dd><?= e(opsSize($r['bytes'])) ?></dd></div>
            <div><dt><?= e(m2L('المغطى', 'Covered')) ?></dt><dd><?= e($r['covered']) ?> / <?= e($r['files']) ?></dd></div>
            <?php if ($r['copies'] !== 'none'): ?>
              <div><dt><?= e(m2L('آخر محاولة', 'Last attempt')) ?></dt><dd><?= e(opsWhen($r['attemptAt'], $now)) ?><?php if ($r['attemptAt'] !== null && $r['attemptOk'] === false): ?> · <?= e(m2L('لم تكتمل', 'Not finished')) ?><?php endif; ?></dd></div>
              <div><dt><?= e(m2L('آخر نسخة مؤكدة', 'Last verified copy')) ?></dt><dd><?= e(opsWhen($r['okAt'], $now)) ?></dd></div>
              <div><dt><?= e(m2L('آخر استعادة لهذه البيانات', 'Last restore of this data')) ?></dt><dd><?= e(m2L('لم تحدث', 'Never')) ?></dd></div>
              <?php if ($id === 'database'): ?><div><dt><?= e(m2L('أطول مدة بلا نسخة (30 يومًا)', 'Longest time without a copy (30 days)')) ?></dt><dd><?= e($r['gap'] === null ? m2L('غير معروف', 'Not known') : opsSpan($r['gap'])) ?></dd></div><?php endif; ?>
              <?php if ($r['waiting'] > 0): ?><div><dt><?= e(m2L('نسخ لم تكتمل', 'Unfinished copies')) ?></dt><dd><?= e($r['waiting']) ?></dd></div><?php endif; ?>
              <?php if ($r['twins'] > 0): ?><div><dt><?= e(m2L('نسخ مكررة', 'Repeated copies')) ?></dt><dd><?= e($r['twins']) ?></dd></div><?php endif; ?>
            <?php endif; ?>
            <?php if ($r['lost'] > 0): ?><div><dt><?= e(m2L('مفقودة من الخادم', 'Missing from the server')) ?></dt><dd><?= e($r['lost']) ?></dd></div><?php endif; ?>
          </dl>
          <?php if ($r['why'] !== ''): ?><p class="muted"><?= e($r['why']) ?></p><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="hint"><?= e($scan === null ? m2L('أعداد الملفات تأتي من فحص مركز الوسائط، ولم يكتمل بعد. الصفر هنا لا يعني أنه لا توجد ملفات.', 'File counts come from the media centre’s scan, which has not finished yet. A zero here does not mean there are no files.') : m2L('أعداد الملفات من فحص مركز الوسائط ', 'File counts are from the media centre’s scan ') . opsWhen((int) $scan['finished_at'], $now)) ?> <?= e(m2L('مساحة Drive المتبقية غير متاحة هنا.', 'The room left in Drive is not available here.')) ?></p>
    <section class="panel"><h2><?= e(m2L('نسخ قاعدة البيانات', 'Copies of the database')) ?></h2>
      <?php $copies = opsCopies($db); if ($copies === []): ?><p class="muted"><?= e(m2L('لا توجد نسخ.', 'There are no copies.')) ?></p><?php else: ?>
      <div class="site-table"><table><thead><tr><th scope="col"><?= e(m2L('الوقت', 'Time')) ?></th><th scope="col"><?= e(m2L('المكان', 'Place')) ?></th><th scope="col"><?= e(m2L('الحجم', 'Size')) ?></th><th scope="col"><?= e(m2L('الحالة', 'State')) ?></th><th scope="col"><?= e(m2L('خطة', 'Plan')) ?></th></tr></thead><tbody>
        <?php foreach ($copies as $c): ?><tr><td><?= e(opsWhen($c['at'], $now)) ?></td><td><?= e(m2L(...OPS_PLACES[$c['where']])) ?></td><td><?= e(opsSize($c['bytes'])) ?></td><td><?= e($c['sound'] ? m2L('مؤكدة', 'Verified') : m2L('لم تكتمل', 'Not finished')) ?></td>
          <td><a href="<?= e(opsLink('ops_recovery', ['copy' => $c['id']])) ?>"><?= e(m2L('ماذا لو رجعنا لها؟', 'What if we went back to it?')) ?></a></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
      <p class="hint"><?= e(m2L('النسخة تُحذف بعد ' . BACKUP_KEEP_DAYS . ' يومًا، على الخادم وفي Drive. ومن نسخ النشر تبقى آخر ' . BACKUP_KEEP_DEPLOYS . ' فقط. الأحدث من كل نوع تبقى دائمًا.', 'A copy is deleted after ' . BACKUP_KEEP_DAYS . ' days, on the server and on Drive. Of the deployment copies only the newest ' . BACKUP_KEEP_DEPLOYS . ' stay. The newest of each kind always stays.')) ?></p>
    </section>
    <section class="panel"><h2><?= e(m2L('تجربة الاستعادة في المعمل', 'Restore drill in the laboratory')) ?></h2>
      <p><?= e(m2L('تصنع مشروعًا وهميًا صغيرًا، تشفّره، تفسده بعدة طرق، ثم تستعيده في مجلد معزول وتمسحه. لا تقرأ بياناتك ولا مفتاحك ولا Drive.', 'It makes a small made-up project, encrypts it, spoils it in several ways, restores it in an isolated folder, then removes it. It reads neither your data nor your key nor Drive.')) ?></p>
      <?php if (allowedAction($user, 'ops_drill', 'ops_recovery')): ?><form method="post" action="<?= e(opsLink('ops_recovery')) ?>#drill"><?php controls('ops_drill'); ?><button class="primary"><?= e(m2L('جرّب الاستعادة الآن', 'Run the drill now')) ?></button></form><?php endif; ?>
      <div id="drill"><?php if ($drills === []): ?><p class="muted"><?= e(m2L('لم تُجرَ أي تجربة.', 'No drill has been run.')) ?></p><?php else: $d = $drills[0]; ?>
        <p><?= opsChip($d['ok'] ? 'healthy' : 'down') ?> <?= e(opsWhen($d['at'], $now)) ?> · <?= e(m2L("رجع {$d['facts']['files']} ملفات و{$d['facts']['rows']} صفًا في {$d['ms']} مللي ثانية", "{$d['facts']['files']} files and {$d['facts']['rows']} rows came back in {$d['ms']} ms")) ?></p>
        <ul class="ops-lines"><?php foreach ($d['cases'] as $case => $c): ?><li><?= $c['ok'] ? '✓' : '✗' ?> <?= e(m2L(...(OPS_CASE_NAMES[$case] ?? [$case, $case]))) ?> <span class="muted"><?= e($c['ok'] ? m2L('كما يجب', 'as it should') : m2L('نتيجة غير متوقعة', 'not as expected')) ?></span></li><?php endforeach; ?></ul>
        <p class="hint"><?= e(m2L('الزمن لبيانات صغيرة في المعمل، وليس تقديرًا لاستعادة المشروع.', 'The time is for a little data in the laboratory; it does not estimate a restore of the project.')) ?></p>
      <?php endif; ?></div>
    </section>
    <?php
}

/** A length of time without «ago». */
function opsSpan(int $seconds): string
{
    if ($seconds < 3600) return max(1, intdiv($seconds, 60)) . ' ' . m2L('دقيقة', 'min');
    return $seconds < 172800 ? intdiv($seconds, 3600) . ' ' . m2L('ساعة', 'h') : intdiv($seconds, 86400) . ' ' . m2L('يوم', 'days');
}

function opsCopyView(?array $p, int $now): void
{
    ?><p><a href="<?= e(opsLink('ops_recovery')) ?>"><?= e(m2L('النسخ والاستعادة', 'Backups and restore')) ?></a></p><?php
    if ($p === null) { ?><section class="panel"><p><?= e(m2L('هذه النسخة غير موجودة.', 'This copy does not exist.')) ?></p></section><?php return; }
    ?>
    <section class="panel ops-sum ops-sum-<?= $p['sound'] && !$p['newer'] ? 'healthy' : ($p['sound'] ? 'degraded' : 'down') ?>">
      <div><h2><?= e(m2L('ماذا لو رجعنا إلى هذه النسخة؟', 'What if we went back to this copy?')) ?></h2>
        <p><?= e(m2L('هذه معاينة فقط. لا يوجد هنا زر يستبدل الموقع الحقيقي.', 'This is only a preview. Nothing here can replace the live site.')) ?></p>
        <?php if (!$p['sound']): ?><p class="alert warn"><?= e(m2L('النسخة غير مؤكدة. لا يُعتمد عليها.', 'This copy is not verified. Do not rely on it.')) ?></p><?php endif; ?>
        <?php if ($p['newer']): ?><p class="alert warn"><?= e(m2L('الموقع الحالي أحدث منها. الرجوع يمسح كل ما كُتب بعدها، أي آخر ', 'The live site is newer. Going back would erase everything written since, the last ') . opsSpan($p['behind'])) ?></p><?php endif; ?>
        <dl class="ops-facts">
          <div><dt><?= e(m2L('وقت النسخة', 'Copy taken')) ?></dt><dd><?= e(opsWhen($p['at'], $now)) ?></dd></div>
          <div><dt><?= e(m2L('المكان', 'Place')) ?></dt><dd><?= e(m2L(...OPS_PLACES[$p['where']])) ?></dd></div>
          <div><dt><?= e(m2L('الحجم', 'Size')) ?></dt><dd><?= e(opsSize($p['bytes'])) ?></dd></div>
          <div><dt><?= e(m2L('لا تشمل', 'Does not hold')) ?></dt><dd><?= e(m2L('الصور والصوتيات. لو ضاعت من الخادم فلن ترجع مع القاعدة.', 'Pictures and audio. If they are lost from the server they do not come back with the database.')) ?></dd></div>
        </dl></div>
    </section>
    <section class="panel"><h2><?= e(m2L('ما الذي يختلف', 'What differs')) ?></h2>
      <?php if ($p['tables'] === null): ?><p><?= e(m2L('النسخة مشفرة في Drive ولا تُنزّل من هنا، فلا نعرف محتواها بالتفصيل.', 'The copy is encrypted in Drive and is not downloaded from here, so its contents are not known in detail.')) ?></p>
      <?php elseif ($p['tables'] === []): ?><p><?= e(m2L("عدد الصفوف متطابق في كل الجداول ({$p['same']}). قد يختلف نص داخلها.", "Every table has the same number of rows ({$p['same']}). Text inside them may still differ.")) ?></p>
      <?php else: ?>
      <div class="site-table"><table><thead><tr><th scope="col"><?= e(m2L('الجدول', 'Table')) ?></th><th scope="col"><?= e(m2L('الآن', 'Now')) ?></th><th scope="col"><?= e(m2L('في النسخة', 'In the copy')) ?></th></tr></thead><tbody>
        <?php foreach ($p['tables'] as $t => $n): ?><tr><td><bdi><?= e((string) $t) ?></bdi></td><td><?= e($n['now']) ?></td><td><?= e($n['copy'] === null ? m2L('الجدول غير موجود', 'No such table') : (string) $n['copy']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <p class="hint"><?= e(m2L("جداول أخرى متساوية العدد: {$p['same']}. قد يختلف نص داخلها.", "Other tables with equal counts: {$p['same']}. Text inside them may still differ.")) ?></p><?php endif; ?>
    </section>
    <section class="panel"><h2><?= e(m2L('لو احتجت الرجوع فعلًا', 'If you really need to go back')) ?></h2>
      <ol class="ops-lines"><li><?= e(m2L('خذ نسخة من الوضع الحالي أولًا.', 'Take a copy of the present state first.')) ?></li><li><?= e(m2L('استعد النسخة في مجلد جديد فارغ، لا فوق الموقع.', 'Restore the copy into a new, empty folder, not over the site.')) ?></li><li><?= e(m2L('قارن الأعداد، وافتح اللوحة على المجلد الجديد.', 'Compare the counts, and open the dashboard on the new folder.')) ?></li><li><?= e(m2L('التبديل على الخادم خطوة منفصلة باعتمادك، ولا تتم من هنا.', 'Switching the server is a separate step with your approval, and is not done here.')) ?></li></ol>
    </section>
    <?php
}
