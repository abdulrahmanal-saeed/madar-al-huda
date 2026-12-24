<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-deploys.php';

/* M7-03: the page «الإصدارات والنشر». It reads and compares; it has no button that deploys, starts a run, or touches a key. */

const OPS_COMPONENT_NAMES = [
    'dashboard' => [['لوحة الإدارة والموقع التعريفي', 'Dashboard and website code'], ['ملفات الخادم التي ينشرها Hostinger workflow.', 'The server files that the Hostinger workflow deploys.']],
    'webapp' => [['التطبيق على الويب', 'Web app'], ['نسخة المتصفح من التطبيق.', 'The browser version of the app.']],
    'android' => [['تطبيق أندرويد', 'Android app'], ['حزمة AAB التي يبنيها GitHub، وتُرفع إلى Play يدويًا.', 'The AAB that GitHub builds; it is uploaded to Play by hand.']],
    'functions' => [['دوال Supabase', 'Supabase functions'], ['خدمة القرآن في السحابة.', 'The Quran service in the cloud.']],
];
const OPS_CHANNEL_NAMES = ['internal' => ['داخلي', 'Internal'], 'closed' => ['مغلق', 'Closed'], 'open' => ['مفتوح', 'Open'], 'production' => ['عام للناس', 'Production']];
const OPS_PLAY_NAMES = ['uploaded' => ['مرفوع ولم يُرسل', 'Uploaded, not sent', 'unknown'], 'in_review' => ['عند Google للمراجعة', 'In Google’s review', 'degraded'], 'available' => ['متاح', 'Available', 'healthy'], 'rejected' => ['مرفوض', 'Rejected', 'down'], 'halted' => ['موقوف', 'Halted', 'down']];
const OPS_DEPLOY_NAMES = [
    'started' => ['بدأ', 'Started', 'unknown'], 'running' => ['يعمل الآن', 'Running', 'unknown'], 'deployed' => ['نُشر', 'Deployed', 'healthy'], 'rolled_back' => ['فشل ورجع لما قبله', 'Failed and rolled back', 'degraded'],
    'rollback_incomplete' => ['فشل ولم يرجع كاملًا', 'Failed, rollback incomplete', 'down'], 'run_ok' => ['التشغيل نجح', 'Run passed', 'healthy'], 'build_failed' => ['فشل البناء', 'Build failed', 'down'], 'deploy_failed' => ['بُني وفشل نشره', 'Built, deployment failed', 'down'], 'cancelled' => ['أُلغي', 'Cancelled', 'unknown'],
];
const OPS_STEP_NAMES = ['built' => ['اتبنى', 'Built'], 'uploaded' => ['اترفع', 'Uploaded'], 'deployed' => ['اتنشر', 'Deployed'], 'available' => ['شغال فعلًا', 'Really running']];
const OPS_STEP_WORDS = ['yes' => ['نعم', 'Yes', 'healthy'], 'no' => ['لا', 'No', 'down'], 'wait' => ['جارٍ', 'In progress', 'degraded'], 'unknown' => ['غير معروف', 'Not known', 'unknown']];
const OPS_FLAGS = [
    'build_failed' => ['فشل بناء آخر تشغيل. النسخة السابقة هي الشغالة.', 'The last run failed to build. The earlier version is the one running.'],
    'deploy_failed' => ['البناء نجح والنشر فشل. لا تعتبر التغيير موجودًا.', 'The build passed and the deployment failed. Do not count the change as live.'],
    'rolled_back' => ['آخر نشر فشل، ورجعت الملفات السابقة وحدها.', 'The last deployment failed and the earlier files came back by themselves.'],
    'rollback_incomplete' => ['آخر نشر فشل ولم ترجع كل الملفات. راجع مجلد النسخة الاحتياطية على الخادم.', 'The last deployment failed and not every file came back. See the backup folder on the server.'],
    'interrupted' => ['نشر بدأ ولم يكتب نهايته منذ أكثر من نصف ساعة.', 'A deployment began and has not written its end for over half an hour.'],
    'files_differ' => ['ملفات شغالة لا تطابق بصمة آخر نشر. إما عُدّلت يدويًا أو لم تكتمل.', 'Running files do not match the last deployment’s fingerprints. They were edited by hand or are incomplete.'],
    'green_but_old' => ['GitHub يقول نجح، ولا يوجد سجل على الخادم يؤكد أنه نُشر.', 'GitHub says it passed, and no record on the server confirms it was deployed.'],
    'older_running' => ['الشغال الآن من تشغيل أقدم نُشر بعد الأحدث: تراجع مقصود، أو تشغيل وصل متأخرًا.', 'What is running came from an older run that finished after the newer one: a deliberate step back, or a late run.'],
];
const OPS_READER_WORDS = ['' => ['قُرئ', 'Read'], 'no_record' => ['لا يوجد سجل نشر على الخادم بعد. يُكتب مع أول نشر بعد M7.', 'No deployment record on the server yet. The first deployment after M7 writes one.'], 'unreadable' => ['السجل موجود ولا يمكن قراءته.', 'The record exists and cannot be read.'], 'refused' => ['المصدر رفض القراءة: لا توجد صلاحية.', 'The source refused: no permission.'], 'limited' => ['وصلنا لحد القراءة المسموح. نعيد بعد ساعتين.', 'The reading limit was reached. It tries again in two hours.'],
    'timeout' => ['انتهت مهلة الانتظار.', 'The wait ended.'], 'no_answer' => ['لا يوجد رد.', 'No answer.'], 'server_error' => ['خطأ عند المصدر.', 'An error at the source.'], 'unexpected' => ['رد غير متوقع.', 'An unexpected answer.']];

const OPS_DEPLOY_ACTIONS = ['ops_deploy_check', 'ops_play_save'];

function opsDeployAction(PDO $db, array $user, string $action): string
{
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException(m2L('هذه الصفحة للمالك فقط.', 'This page is for the owner only.'));
    if ($action === 'ops_play_save') { opsPlaySave($db, $user, $_POST, time()); return m2L('سُجلت حالة Play.', 'The state of Play was recorded.'); }
    if ($action !== 'ops_deploy_check') throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.'));
    opsDeployRead($db, time());
    $differs = opsDeployVerify($db, time());
    return match (true) { $differs === null => m2L('لا يوجد سجل نشر نقارن به.', 'There is no deployment record to compare with.'), $differs === 0 => m2L('الملفات الشغالة تطابق آخر نشر.', 'The running files match the last deployment.'), default => m2L("ملفات لا تطابق آخر نشر: $differs", "Files that do not match the last deployment: $differs") };
}

function opsWordChip(array $word): string { return '<span class="ops-chip ops-' . $word[2] . '">' . e(m2L($word[0], $word[1])) . '</span>'; }

function opsCommit(string $sha): string { return $sha === '' ? '—' : '<bdi><code>' . e(substr($sha, 0, 7)) . '</code></bdi>'; }

/** The version the web app on this server says it is: [version, build, when it was put there]. */
function opsWebVersion(?string $file = null): ?array
{
    $file ??= dirname(__DIR__) . '/web-app/version.json';
    if (!is_file($file) || is_link($file) || (int) filesize($file) > 4096) return null;
    $v = json_decode((string) file_get_contents($file), true);
    if (!is_array($v) || preg_match('/^\d{1,4}(\.\d{1,4}){1,3}$/D', (string) ($v['version'] ?? '')) !== 1) return null;
    return ['version' => $v['version'], 'build' => preg_match('/^\d{1,10}$/D', (string) ($v['build_number'] ?? '')) === 1 ? (string) $v['build_number'] : '', 'at' => (int) filemtime($file)];
}

function opsDeploysView(PDO $db, array $user, ?int $now = null): void
{
    $now ??= time();
    opsDeployTables($db); releaseTable($db);
    $parts = [];
    foreach (OPS_COMPONENTS as $c) $parts[$c] = opsComponent($db, $c, $now);
    $play = opsPlayChannels($db);
    $flags = array_merge(...array_values(array_column($parts, 'flags')));
    $server = opsReader($db, 'server'); $github = opsReader($db, 'github');
    $live = $parts['dashboard']['live']; $running = $parts['dashboard']['steps']['available'][0];
    $tone = array_intersect($flags, ['rollback_incomplete', 'files_differ']) !== [] ? 'down' : ($flags !== [] ? 'degraded' : ($running === 'yes' ? 'healthy' : 'stale'));
    $web = opsWebVersion();
    ?>
    <section class="panel ops-sum ops-sum-<?= $tone ?>">
      <div><h2><?= e(match (true) { $running === 'yes' && $flags === [] => m2L('الشغال على الخادم هو آخر ما نُشر', 'What runs on the server is what was last deployed'), $flags !== [] => m2L('يوجد ما لا يتطابق', 'Something does not match'), default => m2L('لا يوجد دليل يكفي بعد', 'There is not enough evidence yet') }) ?></h2>
        <?php if ($flags !== []): ?><ul class="ops-lines"><?php foreach ($parts as $c => $p) foreach ($p['flags'] as $flag): ?><li><strong><?= e(m2L(...OPS_COMPONENT_NAMES[$c][0])) ?>:</strong> <?= e(m2L(...OPS_FLAGS[$flag])) ?></li><?php endforeach; ?></ul>
        <?php elseif ($live === null): ?><p><?= e(m2L('نجاح تشغيل على GitHub لا يثبت أن الموقع تغيّر. الدليل هو السجل الذي يتركه النشر على الخادم.', 'A passing run on GitHub does not prove the site changed. The proof is the record a deployment leaves on the server.')) ?></p><?php endif; ?></div>
      <?php if (allowedAction($user, 'ops_deploy_check', 'ops_deploys')): ?><form method="post" action="<?= e(opsLink('ops_deploys')) ?>"><?php controls('ops_deploy_check'); ?><button class="primary"><?= e(m2L('قارن الملفات الآن', 'Compare the files now')) ?></button></form><?php endif; ?>
    </section>
    <ul class="ops-cards">
      <?php foreach ($parts as $c => $p): $steps = $p['steps']; ?>
        <li class="ops-card ops-edge-<?= $p['flags'] !== [] ? 'degraded' : ($steps['available'][0] === 'yes' ? 'healthy' : 'unknown') ?>">
          <h3><?= e(m2L(...OPS_COMPONENT_NAMES[$c][0])) ?></h3>
          <p><?= e(m2L(...OPS_COMPONENT_NAMES[$c][1])) ?></p>
          <?php if ($c === 'functions'): ?>
            <p><?= opsWordChip(OPS_STEP_WORDS['unknown']) ?></p>
            <p class="muted"><?= e(m2L('غير متاح: لا يوجد مصدر قراءة لإصدار الدوال. حالة الخدمة نفسها في', 'Not available: nothing here can read which version of the functions runs. Whether the service works is in')) ?> <a href="<?= e(opsLink('ops_health', ['part' => 'quran'])) ?>"><?= e(m2L('صحة المشروع', 'Project health')) ?></a>.</p>
          <?php else: ?>
          <dl>
            <?php foreach ($c === 'android' ? ['built'] : ($c === 'webapp' ? ['built', 'deployed'] : array_keys(OPS_STEP_NAMES)) as $step): ?><div><dt><?= e(m2L(...OPS_STEP_NAMES[$step])) ?></dt><dd><?= opsWordChip(OPS_STEP_WORDS[$steps[$step][0]]) ?></dd></div><?php endforeach; ?>
            <?php if ($p['latest'] !== null): ?><div><dt><?= e(m2L('آخر تشغيل', 'Last run')) ?></dt><dd><bdi><?= e((string) $p['latest']['run']) ?></bdi> · <?= opsCommit($p['latest']['commit_sha']) ?></dd></div><?php endif; ?>
            <?php if ($p['live'] !== null): ?>
              <div><dt><?= e(m2L('الشغال الآن', 'Running now')) ?></dt><dd><?= opsCommit($p['live']['commit_sha']) ?></dd></div>
              <div><dt><?= e(m2L('نُشر', 'Deployed')) ?></dt><dd><?= e(opsWhen((int) $p['live']['at'], $now)) ?></dd></div>
              <div><dt><?= e(m2L('آخر مطابقة', 'Last compared')) ?></dt><dd><?= e(opsWhen($p['live']['verified_at'] === null ? null : (int) $p['live']['verified_at'], $now)) ?><?php if ($p['live']['verified_at'] !== null): ?> · <?= e(m2L("{$p['live']['files']} ملف، المختلف {$p['live']['differs']}", "{$p['live']['files']} files, {$p['live']['differs']} differ")) ?><?php endif; ?></dd></div>
              <div><dt><?= e(m2L('البصمة', 'Fingerprint')) ?></dt><dd><bdi><code><?= e(substr($p['live']['print'], 0, 12) ?: '—') ?></code></bdi></dd></div>
            <?php endif; ?>
            <?php if ($c === 'webapp' && $web !== null): ?><div><dt><?= e(m2L('النسخة على الخادم', 'Version on the server')) ?></dt><dd><bdi><?= e($web['version'] . ($web['build'] === '' ? '' : " ({$web['build']})")) ?></bdi> · <?= e(opsWhen($web['at'], $now)) ?></dd></div><?php endif; ?>
            <?php if ($c === 'android'): $min = releaseMinimum($db, 'play'); $dev = currentRelease($db, 'dev'); ?>
              <div><dt><?= e(m2L('أقل نسخة مسموحة', 'Lowest version allowed')) ?></dt><dd><?= e($min === 0 ? m2L('لا يوجد حد', 'No limit') : (string) $min) ?></dd></div>
              <div><dt><?= e(m2L('نسخة المختبرين', 'Testers’ build')) ?></dt><dd><?= $dev === null ? e(m2L('لا توجد', 'None')) : '<bdi>' . e("{$dev['name']} ({$dev['code']})") . '</bdi>' ?></dd></div>
            <?php endif; ?>
          </dl>
          <?php if ($c === 'webapp' && $steps['deployed'][0] === 'unknown'): ?><p class="muted"><?= e(m2L('هذا النشر لا يترك سجلًا على الخادم، فلا يثبت من هنا أي commit يعمل.', 'This deployment leaves no record on the server, so which commit runs cannot be proved from here.')) ?></p><?php endif; ?>
          <?php if ($c === 'android'): ?><p><a href="#play"><?= e(m2L('هل وصل للناس؟ راجع قنوات Play', 'Has it reached people? See the Play channels')) ?></a></p><?php endif; ?>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <section class="panel" id="play"><h2><?= e(m2L('قنوات Google Play', 'Google Play channels')) ?></h2>
      <p class="hint"><?= e(m2L('لا يوجد مصدر تلقائي موثوق لحالة Play. ما تراه هنا هو ما سجلته أنت، بتاريخه.', 'There is no trusted automatic source for the state of Play. What you see here is what you wrote down, with its date.')) ?></p>
      <div class="site-table"><table><thead><tr><th scope="col"><?= e(m2L('القناة', 'Channel')) ?></th><th scope="col"><?= e(m2L('المتاح للناس فيها', 'What people in it can get')) ?></th><th scope="col"><?= e(m2L('آخر حالة مسجلة', 'Last recorded state')) ?></th><th scope="col"><?= e(m2L('وقتها', 'When')) ?></th></tr></thead><tbody>
        <?php foreach ($play as $channel => $p): ?><tr><th scope="row"><?= e(m2L(...OPS_CHANNEL_NAMES[$channel])) ?></th>
          <td><?= $p['available'] === null ? e(m2L('غير متاح', 'Not available')) : '<bdi>' . e("{$p['available']['version']} ({$p['available']['build']})") . '</bdi>' ?></td>
          <td><?= $p['last'] === null ? e(m2L('لم تُسجل', 'Not recorded')) : opsWordChip(OPS_PLAY_NAMES[$p['last']['state']]) . ' <bdi>' . e("{$p['last']['version']} ({$p['last']['build']})") . '</bdi>' ?></td>
          <td><?= $p['last'] === null ? '—' : e(opsWhen((int) $p['last']['at'], $now)) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php if (allowedAction($user, 'ops_play_save', 'ops_deploys')): ?><details><summary><?= e(m2L('سجّل ما تراه في Play Console', 'Record what you see in Play Console')) ?></summary>
        <form method="post" action="<?= e(opsLink('ops_deploys')) ?>#play"><?php controls('ops_play_save'); ?><div class="fields">
          <label><?= e(m2L('القناة', 'Channel')) ?><select name="channel" required><?php foreach (OPS_CHANNEL_NAMES as $id => $n): ?><option value="<?= e($id) ?>"><?= e(m2L(...$n)) ?></option><?php endforeach; ?></select></label>
          <label><?= e(m2L('الحالة', 'State')) ?><select name="state" required><?php foreach (OPS_PLAY_NAMES as $id => $n): ?><option value="<?= e($id) ?>"><?= e(m2L($n[0], $n[1])) ?></option><?php endforeach; ?></select></label>
          <label><?= e(m2L('الإصدار', 'Version')) ?><input name="version" required maxlength="19" placeholder="1.2.0" dir="ltr"></label>
          <label><?= e(m2L('رقم البناء', 'Build number')) ?><input name="build" required inputmode="numeric" maxlength="10" dir="ltr"></label>
          <label><?= e(m2L('منذ (بتوقيت القاهرة)', 'Since (Cairo time)')) ?><input type="datetime-local" name="at" required value="<?= e((new DateTimeImmutable("@$now"))->setTimezone(new DateTimeZone(PUBLICATION_ZONE))->format('Y-m-d\TH:i')) ?>"></label>
        </div><button class="primary"><?= e(m2L('سجّل الحالة', 'Record the state')) ?></button></form></details><?php endif; ?>
    </section>
    <section class="panel"><h2><?= e(m2L('من أين تأتي هذه المعلومات', 'Where this comes from')) ?></h2>
      <dl class="ops-facts">
        <div><dt><?= e(m2L('سجل الخادم', 'Server record')) ?></dt><dd><?= e($server === null ? m2L('لم يُقرأ بعد.', 'Not read yet.') : m2L(...(OPS_READER_WORDS[$server['code']] ?? OPS_READER_WORDS['unexpected'])) . ' · ' . opsWhen((int) $server['at'], $now)) ?></dd></div>
        <div><dt>GitHub Actions</dt><dd><?= e(!opsGithubEnabled() ? m2L('غير متاح: القراءة مقفولة حتى توافق عليها.', 'Not available: reading is off until you agree to it.') : ($github === null ? m2L('لم يُقرأ بعد.', 'Not read yet.') : m2L(...(OPS_READER_WORDS[$github['code']] ?? OPS_READER_WORDS['unexpected'])) . ' · ' . opsWhen((int) $github['at'], $now) . ($github['code'] !== '' && $github['ok_at'] !== null ? ' · ' . m2L('آخر قراءة ناجحة: ', 'Last good reading: ') . opsWhen((int) $github['ok_at'], $now) : ''))) ?></dd></div>
        <div><dt>Google Play</dt><dd><?= e(m2L('تسجيل يدوي منك.', 'Written down by you.')) ?></dd></div>
        <div><dt><?= e(m2L('دوال Supabase', 'Supabase functions')) ?></dt><dd><?= e(m2L('غير متاح: تحتاج مفتاح قراءة منفصلًا.', 'Not available: it needs a separate reading key.')) ?></dd></div>
      </dl></section>
    <section class="panel"><h2><?= e(m2L('السجل', 'Record')) ?></h2>
      <?php $rows = opsDeployHistory($db); if ($rows === []): ?><p class="muted"><?= e(m2L('لا يوجد شيء مسجل بعد.', 'Nothing is recorded yet.')) ?></p><?php else: ?>
      <div class="site-table"><table><thead><tr><?php foreach ([['الوقت', 'Time'], ['البيئة', 'Environment'], ['المكوّن', 'Component'], ['القناة', 'Channel'], ['الحالة', 'State'], ['Commit', 'Commit'], ['التشغيل', 'Run'], ['البصمة', 'Fingerprint'], ['المصدر', 'Source']] as $h): ?><th scope="col"><?= e(m2L(...$h)) ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($rows as $r): $word = $r['source'] === 'owner' ? OPS_PLAY_NAMES[$r['state']] : OPS_DEPLOY_NAMES[$r['state']]; ?><tr>
          <td><?= e(opsWhen((int) $r['at'], $now)) ?></td>
          <td><?= e($r['source'] === 'server' ? 'Hostinger' : ($r['source'] === 'owner' ? 'Google Play' : 'GitHub')) ?></td>
          <td><?= e(m2L(...OPS_COMPONENT_NAMES[$r['component']][0])) ?></td><td><?= $r['channel'] === '' ? '—' : e(m2L(...OPS_CHANNEL_NAMES[$r['channel']])) ?></td>
          <td><?= opsWordChip($word) ?></td><td><?= $r['source'] === 'owner' ? '<bdi>' . e("{$r['version']} ({$r['build']})") . '</bdi>' : opsCommit($r['commit_sha']) ?></td>
          <td><?= (int) $r['run'] === 0 ? '—' : '<bdi>' . e($r['run'] . ((int) $r['attempt'] > 1 ? " / {$r['attempt']}" : '')) . '</bdi>' ?></td>
          <td><bdi><code><?= e(substr($r['print'], 0, 12) ?: '—') ?></code></bdi></td><td><?= e(match ($r['source']) { 'server' => m2L('سجل الخادم', 'Server record'), 'github' => 'GitHub', default => m2L('منك', 'You') }) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>
    <?php
}
