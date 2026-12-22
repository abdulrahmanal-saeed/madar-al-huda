<?php
declare(strict_types=1);

/*
 * M4-04 (REQ-038): which source a hadith comes from, chosen from a FIXED list of supported sources.
 *
 * Two kinds exist and must not be confused:
 *   internal   Madar's own archive (the installed hadith packages). It needs no connection and each record carries its own
 *              source, licence and grading; this is what an offline reader has.
 *   external   a publisher's online API that the app already supports (HadeethEnc). Its address is part of the SUPPORTED entry,
 *              never of the owner's input, and its attribution is a fact of the entry, not something typed.
 * The owner's choice is only {primary, secondary, useCached}. There is no field for an address, an attribution text, a grading
 * or a licence: such keys are refused outright. The grading shown for a hadith is whatever the source says; nothing here reads
 * or changes it. What readers get is rebuilt from the supported list at the moment of reading, so a stored choice can never
 * carry a made-up attribution.
 *
 * The shipped app does not read this choice (it asks HadeethEnc and reads installed packages itself); a newer release must adopt
 * it, which is why the admin publishes it under library.hadithProvider where the shipped app ignores it.
 */

const HADITH_PROVIDER_KEYS = ['primary', 'secondary', 'useCached'];

/** The supported sources. The keys are stable ids. */
function hadithProviders(): array
{
    return [
        'internal-archive' => [
            'kind' => 'internal',
            'label' => ['ar' => 'أرشيف مدار الهدى الداخلي (الحزم المثبتة)', 'en' => 'Madar Al-Huda internal archive (installed packages)'],
            'host' => null,
            'attribution' => ['ar' => 'تُعرض كل رواية بمصدرها ودرجتها المسجّلين في سجلها داخل الأرشيف.', 'en' => 'Every record shows the source and grading recorded in its own archive entry.'],
            'terms' => ['ar' => 'شروط إتاحة كل مصدر مسجّلة في سجل المصدر داخل الأرشيف.', 'en' => 'The availability terms of each source are recorded in its source record in the archive.'],
            'needsConnection' => false, 'cacheDays' => null,
        ],
        'hadeethenc' => [
            'kind' => 'external',
            'label' => ['ar' => 'موسوعة الأحاديث النبوية (HadeethEnc)', 'en' => 'HadeethEnc encyclopedia'],
            'host' => 'hadeethenc.com',
            'attribution' => ['ar' => 'المصدر: موقع HadeethEnc.com، ويجب إظهار هذا العزو مع كل نص منه.', 'en' => 'Source: HadeethEnc.com. This credit must be shown with every text from it.'],
            'terms' => ['ar' => 'يُستخدم عبر واجهته العامة وفق شروط الناشر المعلنة على موقعه.', 'en' => 'Used through its public API under the publisher\'s terms stated on its site.'],
            'needsConnection' => true, 'cacheDays' => 365,
        ],
    ];
}

/**
 * The owner's choice, checked against the supported list. Returns it in its stored form.
 *
 * @return array{primary: string, secondary: ?string, useCached: bool}
 */
function hadithProviderValidate(mixed $selection): array
{
    if (!is_array($selection) || array_is_list($selection)) throw new InvalidArgumentException('اختيار مزوّد الحديث غير صالح.');
    $extra = array_diff(array_keys($selection), HADITH_PROVIDER_KEYS);
    if ($extra !== []) {
        throw new InvalidArgumentException('لا يمكن تحديد «' . implode('، ', array_map('strval', $extra)) . '» هنا: المزوّد من القائمة المدعومة فقط، وعنوانه وعزوه وشروطه ودرجة الحديث من المصدر نفسه.');
    }
    $providers = hadithProviders();
    $primary = $selection['primary'] ?? null;
    $secondary = $selection['secondary'] ?? null;
    if (!is_string($primary) || !isset($providers[$primary])) throw new InvalidArgumentException('المزوّد الأساسي ليس من القائمة المدعومة.');
    if ($secondary !== null && $secondary !== '' && (!is_string($secondary) || !isset($providers[$secondary]))) throw new InvalidArgumentException('المزوّد الاحتياطي ليس من القائمة المدعومة.');
    if ($secondary === '') $secondary = null;
    if ($secondary === $primary) throw new InvalidArgumentException('المزوّد الاحتياطي يجب أن يختلف عن الأساسي.');
    if (!is_bool($selection['useCached'] ?? true)) throw new InvalidArgumentException('اختيار النسخة المخزّنة غير صالح.');
    return ['primary' => $primary, 'secondary' => $secondary, 'useCached' => ($selection['useCached'] ?? true) === true];
}

/** The draft with the choice stored under library.hadithProvider (or removed with null). Draft only. */
function hadithProviderDraft(array $payload, ?array $selection): array
{
    if ($selection === null) {
        unset($payload['library']['hadithProvider']);
        return $payload;
    }
    $payload['library']['hadithProvider'] = hadithProviderValidate($selection);
    return $payload;
}

/**
 * What a reader receives for a stored choice: rebuilt from the supported list (labels, fixed host, attribution and terms),
 * or null when nothing valid is stored. A stored choice that is no longer supported is dropped, never repaired by guessing.
 */
function hadithProviderPublic(array $payload): ?array
{
    $stored = $payload['library']['hadithProvider'] ?? null;
    if ($stored === null) return null;
    try { $choice = hadithProviderValidate($stored); } catch (InvalidArgumentException) { return null; }
    $providers = hadithProviders();
    $ids = array_values(array_filter([$choice['primary'], $choice['secondary']]));
    $out = ['primary' => $choice['primary'], 'secondary' => $choice['secondary'], 'useCached' => $choice['useCached'], 'providers' => []];
    foreach ($ids as $id) {
        $p = $providers[$id];
        $out['providers'][] = ['id' => $id, 'kind' => $p['kind'], 'label' => $p['label'], 'host' => $p['host'], 'attribution' => $p['attribution'], 'terms' => $p['terms']];
    }
    return $out;
}

/** The same projection applied to a whole payload: the stored choice is replaced by what readers may get. */
function hadithProviderProject(array $payload): array
{
    $public = hadithProviderPublic($payload);
    if ($public === null) unset($payload['library']['hadithProvider']);
    else $payload['library']['hadithProvider'] = $public;
    return $payload;
}

/**
 * What would happen to a hadith request when the sources misbehave. A SIMULATION on sample state, not a network call.
 *
 * @param array{primary: string, secondary: ?string, useCached: bool} $choice
 * @param array<string, string> $state provider id => up | down | timeout | invalid
 * @param list<array{provider: string, status: string, fetchedAt: int}> $cache entries the device holds (status: published|withdrawn|draft)
 * @param bool $bundled whether an installed internal package holds a published copy of the hadith
 * @return array{source: string, provider: ?string, tried: list<array{provider: string, outcome: string}>, attribution: ?array, message: string}
 */
function hadithProviderResolve(array $choice, array $state, array $cache, bool $bundled, int $now): array
{
    $choice = hadithProviderValidate($choice);
    $providers = hadithProviders();
    $tried = [];
    foreach (array_values(array_filter([$choice['primary'], $choice['secondary']])) as $id) {
        $outcome = $state[$id] ?? 'up';
        if ($providers[$id]['kind'] === 'internal' && !$bundled && $outcome === 'up') $outcome = 'invalid';   // nothing installed to read
        $tried[] = ['provider' => $id, 'outcome' => $outcome];
        if ($outcome === 'up') {
            return ['source' => $providers[$id]['kind'] === 'internal' ? 'bundled' : 'live', 'provider' => $id, 'tried' => $tried, 'attribution' => $providers[$id]['attribution'],
                'message' => 'قُرئ من ' . $providers[$id]['label']['ar'] . '.'];
        }
    }
    if ($choice['useCached']) {
        foreach ($cache as $entry) {
            $p = $providers[$entry['provider'] ?? ''] ?? null;
            if ($p === null || ($entry['status'] ?? '') !== 'published') continue;       // a withdrawn or draft copy is never shown from a cache
            $days = $p['cacheDays'];
            if ($days === null || $now - (int) ($entry['fetchedAt'] ?? 0) > $days * 86400) continue;   // expired copies are not eligible
            return ['source' => 'cache', 'provider' => $entry['provider'], 'tried' => $tried, 'attribution' => $p['attribution'],
                'message' => 'تعذّر الوصول إلى المزوّد؛ عُرضت نسخة مخزّنة صالحة منشورة مع عزوها.'];
        }
    }
    if ($bundled) {
        $p = $providers['internal-archive'];
        return ['source' => 'bundled', 'provider' => 'internal-archive', 'tried' => $tried, 'attribution' => $p['attribution'],
            'message' => 'تعذّر الوصول إلى المزوّد؛ عُرضت الرواية من الأرشيف الداخلي المثبّت.'];
    }
    return ['source' => 'none', 'provider' => null, 'tried' => $tried, 'attribution' => null,
        'message' => 'لا يوجد بديل صالح (لا نسخة منشورة غير منتهية ولا حزمة مثبّتة). تُعرض رسالة «غير متاح الآن» بدل أي نص.'];
}
