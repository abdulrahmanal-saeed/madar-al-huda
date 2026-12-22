<?php
declare(strict_types=1);

/* Dashboard handlers of the Academy publication paths, all behind the M4-PRE preview (M4-R04-CORRECTIONS item 4). */

require_once __DIR__ . '/academy-lifecycle.php';

/** The request an admin form describes. [$action] is the execute or the preview action name. */
function academyAdminLifecycleRequest(string $action): array
{
    $base = preg_replace('/_preview$/D', '', $action);
    $mode = match ($base) {
        'academy_publish' => isset($_POST['selected_lessons']) ? 'publish_lessons' : 'publish',
        'academy_unpublish' => 'unpublish',
        'academy_restore' => 'restore',
        'academy_archive', 'academy_withdraw' => 'archive',
        default => throw new InvalidArgumentException('إجراء غير معروف.'),
    };
    $selected = $_POST['selected_lessons'] ?? [];
    if ($mode === 'publish' && academyPost('kind') === 'lesson') throw new InvalidArgumentException('اختر الدرس من قائمة النشر الحالية وأعد المحاولة.');
    return academyLifecycleRequest($mode, ['selected' => is_array($selected) ? array_values($selected) : null, 'kind' => academyPost('kind'),
        'id' => academyPost('id'), 'revision' => academyPost('revision'), 'reason' => academyPost('reason')]);
}

function academyAdminLifecyclePreview(PDO $db, array $user, string $action): array
{
    academyMigrate($db);
    return ['lifecycle' => academyLifecyclePreview($db, $user, academyAdminLifecycleRequest($action))];
}

/** The execute step: needs the single-use token of the preview and the confirmation box. */
function academyAdminLifecycle(PDO $db, array $user, string $action): string
{
    academyMigrate($db);
    $request = academyAdminLifecycleRequest($action);
    $done = academyLifecycleConfirm($db, $user, $request, academyPost('token'), academyPost('academy_confirm') === 'yes');
    $starts = count(array_filter($done['changes'], static fn (array $c): bool => $c['change'] === 'starts_listing'));
    $stops = count(array_filter($done['changes'], static fn (array $c): bool => $c['change'] === 'stops_listing'));
    return match ($request['mode']) {
        'publish', 'publish_lessons' => "نُشر ما راجعته في المعاينة ($starts سجلًا يبدأ بالظهور). يظهر في التطبيق فقط إذا كان مفتاح الأكاديمية مفعّلًا.",
        'unpublish' => "أُلغي النشر ($stops سجلًا) وأصبح مسودة. لم يُحذف شيء.",
        'restore' => 'أُعيد من الأرشيف مسودةً. لا يظهر للمتعلمين قبل نشره بمعاينة.',
        'archive' => "أُرشف ($stops سجلًا). لا يظهر في التطبيق، ويبقى بسجله كاملًا ويمكن إعادته مسودة.",
    };
}
