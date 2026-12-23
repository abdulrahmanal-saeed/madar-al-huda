<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/quran-m4.php';
require_once __DIR__ . '/defaults-resources.php';

/*
 * M4-06: the preview facts of the defaults: what each setting becomes for a new user and for users who already chose, per region and per
 * day. The defaults are published with the library, so the confirmation is the library's (library-m4.php, area «defaults»).
 * Saving only ever changes the private draft (quranM4Draft is the library's draft writer: one transaction, the revision the owner saw).
 * Every figure here is a SIMULATION on sample users and a sample day: no device, no network, no reader screen is claimed.
 */

/** What stays exactly as it is, whatever the defaults say. Shown with every preview. */
function defaultsStays(): array
{
    return [
        'خيار حفظه المستخدم بنفسه (حتى لو طابق القيمة الافتراضية القديمة) يبقى له',
        'صوت يعمل الآن: لا يتوقف ولا يتغيّر موضعه ولا سرعته ولا قائمته؛ الافتراضي يُطبَّق في الجلسة التالية فقط',
        'تقدّم الحفظ والعلامات وآخر موضع في المصحف',
        'اتجاه القبلة (حسابه هندسي ولا يُعدَّل هنا) وقراءة البوصلة',
        'ثيم رمضان والزينة الموسمية (M3): قرار منفصل لا يتغير بتغيير التقويم',
        'موافقة الإشعارات، وتشغيل أي تذكير أو إيقافه: للمستخدم وحده. ومن حفظ إعدادات تذكيراته تبقى أوقاته كما هي',
        'النصوص الثابتة والآيات والأذكار ومنطق الدرجات',
    ];
}

/** The Hijri date today, before and after the owner's shift, for the sample day. */
function defaultsM4Today(array $draft, ?array $published, string $today): array
{
    $before = defaultsStoreOf($published ?? [])['calendar']['hijriAdjust'];
    $after = defaultsStoreOf($draft)['calendar']['hijriAdjust'];
    $fmt = static fn (?array $h): ?string => $h === null ? null : $h['year'] . '-' . str_pad((string) $h['month'], 2, '0', STR_PAD_LEFT) . '-' . str_pad((string) $h['day'], 2, '0', STR_PAD_LEFT);
    return ['day' => $today, 'before' => $fmt(defaultsHijriShifted($today, $before)), 'after' => $fmt(defaultsHijriShifted($today, $after)),
        'adjustBefore' => $before, 'adjustAfter' => $after];
}

/** The release needs a change in each part brings. Ids come from m4ReleaseNeeds(). */
function defaultsM4Needs(array $draft, ?array $published): array
{
    $was = defaultsStoreOf($published ?? []);
    $now = defaultsStoreOf($draft);
    $needs = [];
    if (m4PreviewCanonical([$was['reading'], $was['memorize'], $was['playback']]) !== m4PreviewCanonical([$now['reading'], $now['memorize'], $now['playback']])) $needs[] = 'reader-defaults';
    if (m4PreviewCanonical($was['prayer']) !== m4PreviewCanonical($now['prayer'])) $needs[] = 'regional-prayer-defaults';
    if (m4PreviewCanonical($was['qibla']) !== m4PreviewCanonical($now['qibla'])) $needs[] = 'qibla-guidance';
    if (m4PreviewCanonical($was['reminders']) !== m4PreviewCanonical($now['reminders'])) $needs[] = 'reminder-defaults';
    if (m4PreviewCanonical($was['calendar']) !== m4PreviewCanonical($now['calendar'])) $needs[] = 'calendar-overrides';
    return $needs;
}

/**
 * What the defaults part of a publication changes, in terms an owner and a reviewer can read.
 *
 * @return array<string, mixed>
 */
function defaultsM4Changes(array $draft, ?array $published, ?string $today = null): array
{
    $today ??= gmdate('Y-m-d');
    $was = $published ?? [];
    $before = defaultsStoreOf($was);
    $after = defaultsStoreOf($draft);
    $personas = [];
    foreach (defaultsPersonas($before) as $id => $persona) {
        $rows = [];
        $effBefore = defaultsEffective($was, $persona['explicit'], 'EG');
        $effAfter = defaultsEffective($draft, $persona['explicit'], 'EG');
        foreach ($effAfter as $setting => $row) {
            if ($effBefore[$setting] === $row) continue;
            $rows[] = ['setting' => $setting, 'before' => $effBefore[$setting]['value'], 'after' => $row['value'], 'source' => $row['source']];
        }
        $kept = [];
        foreach ($effAfter as $setting => $row) if ($row['source'] === 'user') $kept[] = $setting;
        $personas[$id] = ['label' => $persona['label'], 'changes' => $rows, 'keptAsChosen' => $kept];
    }
    $regions = [];
    foreach (array_unique(array_merge(array_keys($before['prayer']), array_keys($after['prayer']))) as $country) {
        $b = defaultsPrayerFor($was, (string) $country);
        $a = defaultsPrayerFor($draft, (string) $country);
        if (m4PreviewCanonical($b) === m4PreviewCanonical($a)) continue;
        $regions[] = ['country' => (string) $country, 'before' => $b, 'after' => $a];
    }
    $beforeDates = defaultsOccasionDates($was, $today);
    $afterDates = defaultsOccasionDates($draft, $today);
    $occasions = [];
    foreach ($afterDates as $i => $row) {
        $old = null;
        foreach ($beforeDates as $o) if ($o['id'] === $row['id'] && $o['hijriYear'] === $row['hijriYear']) $old = $o;
        if ($old === null || $old['date'] !== $row['date'] || $old['hidden'] !== $row['hidden']) $occasions[] = ['id' => $row['id'], 'hijriYear' => $row['hijriYear'], 'beforeDate' => $old['date'] ?? null, 'afterDate' => $row['date'], 'hidden' => $row['hidden'], 'source' => $row['source']];
    }
    $ramadanBefore = $was['app']['ramadan'] ?? null;
    $ramadanAfter = $draft['app']['ramadan'] ?? null;
    return [
        'today' => defaultsM4Today($draft, $published, $today),
        'values' => ['before' => ['reading' => $before['reading'], 'memorize' => $before['memorize'], 'playback' => $before['playback'], 'qibla' => $before['qibla'], 'reminders' => $before['reminders']],
            'after' => ['reading' => $after['reading'], 'memorize' => $after['memorize'], 'playback' => $after['playback'], 'qibla' => $after['qibla'], 'reminders' => $after['reminders']]],
        'personas' => $personas,
        'regions' => $regions,
        'occasions' => $occasions,
        'ramadan' => ['before' => $ramadanBefore, 'after' => $ramadanAfter, 'changed' => m4PreviewCanonical($ramadanBefore) !== m4PreviewCanonical($ramadanAfter), 'reachesInstalledApp' => true],
        'releaseNeeds' => defaultsM4Needs($draft, $published),
        'stays' => defaultsStays(),
        'simulation' => 'محاكاة على مستخدمين نموذجيين ويوم وبلد عيّنة؛ لا جهاز ولا شاشة قارئ.',
    ];
}
