<?php
declare(strict_types=1);

require_once __DIR__ . '/app-errors.php';
require_once __DIR__ . '/ops-health-view.php';

/* The page «أخطاء التطبيق»: what failed on people's phones, newest first. It works without scripts. */

/** @return array{notice: string, to: string} */
function appErrorAction(PDO $db, array $user, string $action): array
{
    appErrorTables($db);
    $key = field('error');
    if (preg_match('/^[0-9a-f]{32}$/D', $key) !== 1) throw new InvalidArgumentException(m2L('هذا الخطأ غير موجود.', 'This error does not exist.'));
    if ($action === 'ops_error_done') {
        $q = $db->prepare('SELECT builds FROM app_errors WHERE key = ?');
        $q->execute([$key]);
        $builds = array_map('intval', explode("\n", (string) $q->fetchColumn()));
        $db->prepare('UPDATE app_errors SET done_at = ?, done_build = ? WHERE key = ?')->execute([time(), max($builds), $key]);
        return ['notice' => m2L('عُلّم كمحلول. يعود لو ظهر في نسخة أحدث.', 'Marked as solved. It comes back if a newer build has it.'), 'to' => opsLink('app_errors')];
    }
    $db->prepare('UPDATE app_errors SET done_at = NULL WHERE key = ?')->execute([$key]);
    return ['notice' => m2L('فُتح من جديد.', 'Opened again.'), 'to' => opsLink('app_errors')];
}

function appErrorsView(PDO $db, array $user, ?int $now = null): void
{
    $now ??= time();
    appErrorTables($db);
    $solved = ($_GET['solved'] ?? '') === '1';
    $rows = $db->query('SELECT * FROM app_errors WHERE done_at IS ' . ($solved ? 'NOT ' : '') . 'NULL ORDER BY last_at DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
    $open = count(appErrorsOpen($db, $now));
    $action = $solved ? 'ops_error_open' : 'ops_error_done';
    $list = static fn (string $v): string => str_replace("\n", '، ', $v);
    ?>
    <section class="panel ops-sum ops-sum-<?= $open > 0 ? 'degraded' : 'healthy' ?>">
      <div><h2><?= e($open === 0 ? m2L('لا توجد أخطاء تنتظر', 'No error is waiting') : m2L("أخطاء لم تُحل: $open", "Errors not solved: $open")) ?></h2>
        <p class="muted"><?= e(m2L('يرسلها التطبيق من هواتف المستخدمين: نوع الخطأ ومكانه في الكود ورقم النسخة وموديل الهاتف، بلا أسماء ولا موقع.', 'The app sends them from people’s phones: the type of the error, its place in the code, the build and the phone model, with no names and no location.')) ?></p></div>
      <a class="quiet" href="<?= e(opsLink('app_errors', ['solved' => $solved ? '' : '1'])) ?>"><?= e($solved ? m2L('اعرض ما لم يُحل', 'Show what is not solved') : m2L('اعرض المحلول', 'Show the solved')) ?></a>
    </section>
    <?php if ($rows === []): ?><section class="panel"><p><?= e($solved ? m2L('لا يوجد شيء محلول.', 'Nothing is solved yet.') : m2L('لم يصل أي خطأ.', 'No error has arrived.')) ?></p></section><?php return; endif; ?>
    <ul class="ops-events">
      <?php foreach ($rows as $r): ?>
        <li class="ops-event ops-edge-<?= $solved ? 'healthy' : 'degraded' ?>"><div>
          <h3><bdi dir="ltr"><?= e($r['type']) ?></bdi></h3>
          <p><bdi dir="ltr"><?= e($r['message']) ?></bdi></p>
          <?php if ($r['place'] !== ''): ?><p class="muted"><?= e(m2L('المكان: ', 'Where: ')) ?><bdi dir="ltr"><?= e($r['place']) ?></bdi></p><?php endif; ?>
          <p class="ops-meta"><span><?= e(m2L("تكرر {$r['n']} مرة", "Happened {$r['n']} times")) ?></span> <span><?= e(m2L('آخر مرة: ', 'Last: ') . opsAge(max(0, $now - (int) $r['last_at']))) ?></span>
            <?php if ($r['builds'] !== ''): ?> <span><?= e(m2L('النسخ: ', 'Builds: ') . $list($r['builds'])) ?></span><?php endif; ?></p>
          <details><summary><?= e(m2L('التفاصيل', 'Details')) ?></summary>
            <?php if ($r['devices'] !== ''): ?><p><?= e(m2L('الهواتف: ', 'Phones: ')) ?><bdi dir="ltr"><?= e($list($r['devices'])) ?></bdi></p><?php endif; ?>
            <?php if ($r['stack'] !== ''): ?><pre dir="ltr" style="white-space: pre-wrap; overflow-wrap: anywhere"><?= e($r['stack']) ?></pre><?php endif; ?></details>
          <?php if (allowedAction($user, $action, 'app_errors')): ?><form method="post" action="<?= e(opsLink('app_errors')) ?>"><?php controls($action); ?><input type="hidden" name="error" value="<?= e($r['key']) ?>"><button class="quiet"><?= e($solved ? m2L('افتحه من جديد', 'Open again') : m2L('تم حله', 'Solved')) ?></button></form><?php endif; ?>
        </div></li>
      <?php endforeach; ?>
    </ul>
    <?php
}
