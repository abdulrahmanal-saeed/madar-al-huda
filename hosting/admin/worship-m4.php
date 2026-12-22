<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/quran-m4.php';
require_once __DIR__ . '/worship-resources.php';

/*
 * M4-07: the preview facts of the worship content: what the routine's order does to the devices' counters, which edited items still
 * need their source or approval, what the zakat presets and the new-plan defaults become for a new user and for a user who already has a
 * counter or a plan, and a worked zakat example with invented figures. The worship content is published with the library, so the
 * confirmation is the library's (library-m4.php, area «worship»). Saving only changes the private draft.
 * Every figure here is a SIMULATION on invented devices and an invented amount: no device, no network, no personal figure.
 */

/** What stays exactly as it is, whatever the owner edits here. Shown with every preview. */
function worshipStays(): array
{
    return [
        'عدّادات الأذكار والإنجاز والمفضلة على الأجهزة: تُحفظ بمعرّفات المجموعة والذكر، فلا يغيّرها الترتيب',
        'عدّاد التسبيح الجاري والختمة الجارية: ما خزّنه الجهاز يبقى كما هو؛ الافتراضي الجديد لمن لا عدّاد ولا خطة عنده',
        'نصوص الأذكار والأدعية والآيات والأسماء الثابتة: لا تُنشأ ولا تُعدَّل هنا، ولا يُمنح اعتماد إلا بيد المالك',
        'معادلة الزكاة (٢٫٥٪، نصاب ٨٥ جم ذهب أو ٥٩٥ جم فضة): ثابتة في التطبيق ولا تُدخل من الخادم',
        'أي مبلغ أو ذهب أو دين يدخله المستخدم في حاسبة الزكاة: لا يُحفظ ولا يُرفع',
        'التقويم والمواقيت والقبلة وثيم رمضان والإشعارات (الدفعتان ٠٦ وM3)',
    ];
}

/** The release needs a change brings. Ids come from m4ReleaseNeeds(). Order, review and Hisn restore need none: the installed reader already shows them. */
function worshipM4Needs(array $draft, ?array $published, ?string $today = null): array
{
    $was = worshipPublic($published ?? [], $today) ?? [];
    $now = worshipPublic($draft, $today) ?? [];
    $needs = [];
    if (m4PreviewCanonical($was['zakat'] ?? null) !== m4PreviewCanonical($now['zakat'] ?? null)) $needs[] = 'zakat-presets';
    if (m4PreviewCanonical($was['defaults'] ?? null) !== m4PreviewCanonical($now['defaults'] ?? null)) $needs[] = 'tasbih-khatma-defaults';
    return $needs;
}

/**
 * What the worship part of a publication changes.
 *
 * @return array<string, mixed>
 */
function worshipM4Changes(array $draft, ?array $published, ?string $today = null): array
{
    $today ??= gmdate('Y-m-d');
    $was = $published ?? [];
    $items = [];
    foreach (worshipChangedItems($draft, $published) as $key => $row) {
        $problems = worshipItemProblems($row['kind'], $row['item']);
        $state = worshipReviewState($draft, $key)['state'];
        $live = $published !== null && isset(worshipItems($published)[$key]);
        $items[] = ['key' => $key, 'kind' => $row['kind'], 'label' => $row['label'], 'change' => $live ? 'edited' : 'new', 'review' => $state, 'problems' => $problems,
            'eligible' => $problems === [] && $state === 'approved'];
    }
    $removed = [];
    foreach (worshipRemovedItems($draft, $published) as $key => $row) $removed[] = ['key' => $key, 'kind' => $row['kind'], 'label' => $row['label']];
    $order = worshipOrderChanges($draft, $published);
    $zakatBefore = worshipStore($was)['zakat'];
    $zakatAfter = worshipStore($draft)['zakat'];
    $defBefore = worshipStore($was)['defaults'];
    $defAfter = worshipStore($draft)['defaults'];
    $personas = [];
    foreach (worshipPersonas() as $id => $persona) {
        $b = worshipDefaultsEffective($defBefore, $persona['device']);
        $a = worshipDefaultsEffective($defAfter, $persona['device']);
        $rows = [];
        foreach ($a as $setting => $row) if ($b[$setting] !== $row) $rows[] = ['setting' => $setting, 'before' => $b[$setting]['value'], 'after' => $row['value'], 'source' => $row['source']];
        $kept = [];
        foreach ($a as $setting => $row) if ($row['source'] === 'device') $kept[] = $setting;
        $personas[$id] = ['label' => $persona['label'], 'changes' => $rows, 'keptOnDevice' => $kept];
    }
    return [
        'order' => $order,
        'counters' => ['keyedBy' => 'اليوم/المجموعة/الذكر/الصيغة', 'keptOnReorder' => true, 'orphaned' => $order['orphaned']],
        'items' => $items,
        'removed' => $removed,
        'zakat' => ['before' => $zakatBefore, 'after' => $zakatAfter, 'changed' => m4PreviewCanonical($zakatBefore) !== m4PreviewCanonical($zakatAfter),
            'example' => worshipZakatExample($zakatAfter, $today)],
        'defaults' => ['before' => $defBefore, 'after' => $defAfter, 'personas' => $personas],
        'releaseNeeds' => worshipM4Needs($draft, $published, $today),
        'stays' => worshipStays(),
        'simulation' => 'محاكاة على أجهزة نموذجية ومثال زكاة بأرقام مخترعة؛ لا جهاز ولا شاشة قارئ ولا بيانات شخصية.',
    ];
}
