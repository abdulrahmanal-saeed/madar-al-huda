<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-catalog.php';

/*
 * M4-10: the forms of the curriculum builder (academy-admin-builder-view.php). Each action reads the posted form and calls
 * academy-catalog.php; nothing here writes by itself, and the three publishing actions stop at their preview first.
 */

/** The names the app itself shows for the levels and subjects that exist (its Arabic text; checked by academy_catalog_test.php). */
const ACADEMY_BUILDER_CORE_NAMES = ['FND' => 'المستوى التأسيسي', 'INT' => 'المستوى المتوسط', 'ADV' => 'المستوى المتقدم',
    'AQD' => 'العقيدة', 'PUR' => 'الطهارة', 'SAL' => 'الصلاة', 'FST' => 'الصيام', 'ZAK' => 'الزكاة', 'HAJ' => 'الحج والعمرة', 'ETH' => 'الآداب والأخلاق', 'QUR' => 'علوم القرآن', 'HAD' => 'علوم الحديث', 'USL' => 'أصول الفقه'];

/** FND -> its name; FND-AQD -> level / subject. */
function academyBuilderCoreName(string $ref): string
{
    return implode(' / ', array_map(static fn (string $code): string => ACADEMY_BUILDER_CORE_NAMES[$code] ?? $code, explode('-', $ref)));
}

/** Rows of a list with an "in" box and a position, in the order the owner numbered them. */
function academyBuilderOrdered(mixed $rows): array
{
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $id => $row) if (is_array($row) && ($row['on'] ?? '') === '1') $out[(string) $id] = (int) ($row['pos'] ?? 0);
    asort($out);   // stable: equal numbers keep the order of the page
    return array_map(strval(...), array_keys($out));
}

/** What the form posted, in the shape academyCatalogBody() reads. */
function academyBuilderInput(string $kind): array
{
    $in = $_POST;
    $list = academyBuilderOrdered($_POST['q'] ?? null);
    $more = array_filter(is_array($_POST['more'] ?? null) ? $_POST['more'] : [], 'is_string');
    if ($kind === 'exam') $in['questions'] = [...$list, ...$more];
    if ($kind === 'lesson') $in['quiz'] = [...$list, ...$more];
    if ($kind === 'question' && ($in['type'] ?? '') === 'ordering' && is_array($in['options'] ?? null)) {
        uasort($in['options'], static fn (mixed $a, mixed $b): int => (int) (is_array($a) ? $a['pos'] ?? 0 : 0) <=> (int) (is_array($b) ? $b['pos'] ?? 0 : 0));
    }
    if ($kind === 'core') {
        foreach (['levelOrder', 'subjectOrder'] as $field) if (is_array($in[$field] ?? null)) {
            asort($in[$field]);
            $in[$field] = array_map(strval(...), array_keys($in[$field]));
        }
    }
    return $in;
}

function academyAdminBuilder(PDO $db, array $user, string $action): string
{
    academyMigrate($db);
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    $id = academyPost('record_id');
    $int = static fn (string $name): int => (int) (filter_var(academyPost($name), FILTER_VALIDATE_INT) ?: 0);
    $go = static function (string $to): void {   // where the page returns after the save
        unset($_GET['kind'], $_GET['part']);
        $_GET['id'] = $to;
    };
    switch ($action) {
        case 'academy_cat_save':
            $kind = academyPost('record_kind');
            if ($kind === 'core') throw new InvalidArgumentException('نوع غير معروف.');
            $saved = academyCatalogSave($db, $user, $kind, $id, academyPost('parent'), academyBuilderInput($kind), $int('base_revision'));
            if ($id === '') {
                $go($saved['id']);
                return 'أُنشئ ' . ACADEMY_CATALOG_KINDS[$kind] . ' كمسودة. لا يراه أحد حتى يصبح جاهزًا ثم يُنشر.';
            }
            return $saved['changed'] ? 'حُفظت النسخة ' . $saved['revision'] . '. المنشور لم يتغير حتى تنشر.' : 'لا تغيير لحفظه.';
        case 'academy_cat_core_save':
            $saved = academyCatalogSave($db, $user, 'core', '', '', academyBuilderInput('core'), $int('base_revision'));
            return $saved['changed'] ? 'حُفظت أسماء وقواعد المسار الأساسي. تصل إلى التطبيق الجديد بعد النشر.' : 'لا تغيير لحفظه.';
        case 'academy_cat_question_add':
            academyCatalogAddQuestion($db, $user, $id, academyBuilderInput('question'));
            $go($id);
            return 'أُضيف السؤال.';
        case 'academy_cat_bulk':
            $made = academyCatalogBulk($db, $user, academyPost('record_kind'), academyPost('parent'), academyPost('lines'));
            return 'أُضيف ' . count($made) . ' كمسودات.';
        case 'academy_cat_move':
            academyCatalogMove($db, $user, $id, academyPost('direction') === 'up' ? 'up' : 'down');
            return 'تغيّر الترتيب في المسودة.';
        case 'academy_cat_link':
            academyCatalogLink($db, $user, $id, academyPost('parent'));
            return academyPost('parent') === '' ? 'فُك الارتباط. السجل محفوظ في «غير مرتبط» بمعرّفه ونسخه.' : 'نُقل السجل بمعرّفه نفسه.';
        case 'academy_cat_state':
            $n = academyCatalogState($db, $user, $id, academyPost('state'));
            return 'تغيّرت حالة ' . $n . ' سجل. المنشور لم يتغير حتى تنشر.';
        case 'academy_cat_copy':
            $go(academyCatalogCopy($db, $user, $id));
            return 'هذه نسخة جديدة بمعرّفات جديدة. ملفات الصوت والفيديو لا تُنسخ.';
        case 'academy_cat_revision_restore':
            $saved = academyCatalogRestoreRevision($db, $user, $id, $int('restore_revision'), $int('base_revision'));
            return $saved['changed'] ? 'عاد نص النسخة ' . $int('restore_revision') . ' كنسخة جديدة ' . $saved['revision'] . '.' : 'النسخة المختارة مطابقة للحالية.';
        case 'academy_cat_media_detach':
            academyCatalogMediaDetach($db, $user, academyPost('media'), academyPost('detach') === '1');
            return academyPost('detach') === '1' ? 'فُك الملف من الدرس. الملف نفسه محفوظ.' : 'عاد الملف إلى الدرس.';
        case 'academy_cat_publish':
            return academyCatalogPublish($db, $user);
        case 'academy_cat_withdraw':
            return academyCatalogWithdraw($db, $user);
        case 'academy_cat_rollback':
            return academyCatalogRollback($db, $user, $int('version'));
    }
    throw new InvalidArgumentException('إجراء غير معروف.');
}

/** Everything a condition may name, for the picker: records that hold or teach something, and the core path. */
function academyBuilderTargets(array $items, string $self): array
{
    $out = [];
    $path = static function (array $i) use ($items): string {
        $names = [$i['body']['title']['ar']];
        for ($p = $items[$i['parent']] ?? null; $p !== null; $p = $items[$p['parent']] ?? null) array_unshift($names, $p['body']['title']['ar']);
        return implode(' ← ', $names);
    };
    foreach ($items as $id => $i) if ($id !== $self && $i['state'] !== 'archived' && in_array($i['kind'], ['level', 'subject', 'unit', 'lesson', 'exam'], true)) $out[$id] = ACADEMY_CATALOG_KINDS[$i['kind']] . ': ' . $path($i);
    asort($out);
    foreach (array_keys(ACADEMY_LEVELS) as $level) {
        $out[$level] = 'المسار الأساسي: ' . academyBuilderCoreName($level);
        foreach (ACADEMY_SUBJECTS as $subject) $out["{$level}-{$subject}"] = 'المسار الأساسي: ' . academyBuilderCoreName("{$level}-{$subject}");
    }
    return $out;
}

/** Each exam of an outline: where it stands and what opens it, in names. */
function academyBuilderExams(array $outline): array
{
    $nodes = academyCatalogNodes($outline);
    $out = [];
    foreach ($nodes as $id => $node) {
        if ($node['kind'] !== 'exam') continue;
        $needs = array_map(static fn (string $n): string => isset($nodes[$n]) ? $nodes[$n]['title']['ar'] : academyBuilderCoreName($n), academyCatalogNeeds($nodes, $outline, $id));
        $out[] = ['id' => $id, 'path' => $node['path'], 'where' => 'امتحان ' . ACADEMY_CATALOG_KINDS[$nodes[$node['parent']]['kind']], 'needs' => $needs, 'questions' => $node['questionCount'], 'passMark' => $node['passMark'],
            'required' => $node['required'], 'attempts' => $node['maxAttempts'] === 0 ? 'بلا حد' : $node['maxAttempts'] . ' ثم انتظار ' . $node['cooldownHours'] . ' ساعة', 'minutes' => $node['durationMinutes']];
    }
    return $out;
}
