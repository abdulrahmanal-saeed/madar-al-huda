<?php
declare(strict_types=1);

/*
 * M4-04 (REQ-035): the life of an article, from a draft to a date that allows it to be shown, to withdrawal and restoration.
 *
 * An article row may carry  lifecycle = { state, notBefore, locales, fallback, withdrawnAt, previousState }.
 *   state       draft | review | approved | withdrawn   (only "approved" can ever be shown)
 *   notBefore   UTC seconds; before this moment an approved article is embargoed (this is a time test at read time,
 *               not a scheduler: REQ-205 runs jobs in M5, and M4 only fixes WHEN an approved article is eligible)
 *   locales     {ar: bool, en: bool}  a language the owner switched off is withdrawn on its own (default: both on)
 *   fallback    which language may stand in for a withdrawn or missing one (default ["ar"]: never English for an Arabic reader)
 * A row WITHOUT a lifecycle is a legacy article and behaves exactly as before: approved, no embargo, both languages.
 *
 * The shipped app refuses the whole article feed if one article lacks either language, so a row that is eligible in only one
 * language reaches it either with that language standing in for the other (when the fallback allows) or not at all.
 * Newer readers get `locales` (the languages the article really has) and `localeFallback` (which language stands in for which).
 *
 * Pure functions: no database, no clock (the caller passes `now`), nothing is written.
 */

const ARTICLE_STATES = ['draft', 'review', 'approved', 'withdrawn'];
const ARTICLE_LIFECYCLE_KEYS = ['state', 'notBefore', 'locales', 'fallback', 'withdrawnAt', 'previousState'];
const ARTICLE_MAX_TIME = 4102444800;   // 2100-01-01

/** A row's lifecycle in full, with the defaults of a legacy row. `legacy` tells the two apart. */
function articleLifecycleOf(array $row): array
{
    $stored = $row['lifecycle'] ?? null;
    if (!is_array($stored)) {
        return ['legacy' => true, 'state' => 'approved', 'notBefore' => null, 'locales' => ['ar' => true, 'en' => true], 'fallback' => ['ar'], 'withdrawnAt' => null, 'previousState' => null];
    }
    return ['legacy' => false, 'state' => $stored['state'] ?? 'draft', 'notBefore' => $stored['notBefore'] ?? null,
        'locales' => ['ar' => ($stored['locales']['ar'] ?? true) !== false, 'en' => ($stored['locales']['en'] ?? true) !== false],
        'fallback' => array_values($stored['fallback'] ?? ['ar']), 'withdrawnAt' => $stored['withdrawnAt'] ?? null, 'previousState' => $stored['previousState'] ?? null];
}

/** Throws when a stored lifecycle is not one of the shapes above. */
function articleLifecycleValidate(mixed $lifecycle): void
{
    if ($lifecycle === null) return;
    if (!is_array($lifecycle) || array_is_list($lifecycle) || array_diff(array_keys($lifecycle), ARTICLE_LIFECYCLE_KEYS) !== []) {
        throw new InvalidArgumentException('Invalid article lifecycle');
    }
    if (!in_array($lifecycle['state'] ?? null, ARTICLE_STATES, true)) throw new InvalidArgumentException('Invalid article state');
    foreach (['notBefore', 'withdrawnAt'] as $field) {
        $value = $lifecycle[$field] ?? null;
        if ($value !== null && (!is_int($value) || $value < 0 || $value > ARTICLE_MAX_TIME)) throw new InvalidArgumentException('Invalid article ' . $field);
    }
    if (isset($lifecycle['previousState']) && !in_array($lifecycle['previousState'], ARTICLE_STATES, true)) throw new InvalidArgumentException('Invalid previous state');
    if (isset($lifecycle['locales'])) {
        $locales = $lifecycle['locales'];
        if (!is_array($locales) || array_diff(array_keys($locales), ['ar', 'en']) !== []) throw new InvalidArgumentException('Invalid article locales');
        foreach ($locales as $on) if (!is_bool($on)) throw new InvalidArgumentException('Invalid article locales');
    }
    if (isset($lifecycle['fallback'])) {
        $fallback = $lifecycle['fallback'];
        if (!is_array($fallback) || !array_is_list($fallback) || array_diff($fallback, ['ar', 'en']) !== [] || count(array_unique($fallback)) !== count($fallback)) {
            throw new InvalidArgumentException('Invalid article fallback');
        }
    }
}

/** The languages an article must have complete text in to be approved: the ones that are switched on. */
function articleNeededLocales(array $row): array
{
    $on = articleLifecycleOf($row)['locales'];
    return array_values(array_filter(['ar', 'en'], static fn (string $l): bool => $on[$l]));
}

/** Whether the row has a title and a body in [$locale]. */
function articleHasText(array $row, string $locale): bool
{
    return trim((string) ($row['title'][$locale] ?? '')) !== '' && trim((string) ($row['body'][$locale] ?? '')) !== '';
}

/**
 * Why [$locale] of [$row] is or is not eligible at [$now]. `reason` is null when eligible, otherwise one of
 * state (not approved), embargo (approved but not yet allowed), locale-off (switched off), text-missing.
 */
function articleLocaleStatus(array $row, string $locale, int $now): array
{
    $life = articleLifecycleOf($row);
    $reason = null;
    if ($life['state'] !== 'approved') $reason = 'state';
    elseif ($life['notBefore'] !== null && $now < $life['notBefore']) $reason = 'embargo';
    elseif (!$life['locales'][$locale]) $reason = 'locale-off';
    elseif (!articleHasText($row, $locale)) $reason = 'text-missing';
    return ['eligible' => $reason === null, 'reason' => $reason];
}

/** Both languages at once: ['ar' => status, 'en' => status]. */
function articleEligibility(array $row, int $now): array
{
    return ['ar' => articleLocaleStatus($row, 'ar', $now), 'en' => articleLocaleStatus($row, 'en', $now)];
}

/** The language that may stand in for [$locale], or null: eligible itself and allowed by the row's fallback. */
function articleSubstitute(array $row, string $locale, int $now): ?string
{
    $life = articleLifecycleOf($row);
    foreach ($life['fallback'] as $candidate) {
        if ($candidate !== $locale && articleLocaleStatus($row, $candidate, $now)['eligible']) return $candidate;
    }
    return null;
}

/**
 * The row as the public feeds may show it at [$now], or null when it must not appear at all.
 * A legacy row is returned unchanged. A lifecycle row is returned without its lifecycle (private), with `locales` and, when
 * a language stands in for another, `localeFallback`; the standing-in text is copied so the shipped app can still read it.
 *
 * [$reader] 2 (M4-12) reads one language: such an article reaches it with the text of the languages it really has and no other.
 */
function articleFeedRow(array $row, int $now, int $reader = 1): ?array
{
    $life = articleLifecycleOf($row);
    if ($life['legacy']) return $row;
    $status = articleEligibility($row, $now);
    $own = array_values(array_filter(['ar', 'en'], static fn (string $l): bool => $status[$l]['eligible']));
    if ($own === []) return null;
    unset($row['lifecycle']);
    $fallback = [];
    foreach (['ar', 'en'] as $locale) {
        if ($status[$locale]['eligible']) continue;
        $with = articleSubstitute(['lifecycle' => $life] + $row, $locale, $now);
        if ($with === null && $reader < 2) return null;   // the shipped app cannot read an article that lacks a language
        if ($reader >= 2) {
            foreach (['title', 'description', 'body', 'references', 'tags'] as $field) {
                if (is_array($row[$field] ?? null)) unset($row[$field][$locale]);
                if (($row[$field] ?? null) === []) unset($row[$field]);   // an empty map would be read as a list
            }
            if ($with !== null) $fallback[$locale] = $with;
            continue;
        }
        foreach (['title', 'description', 'body', 'references'] as $field) {
            $row[$field] = (array) ($row[$field] ?? []);
            $row[$field][$locale] = (string) ($row[$field][$with] ?? '');
        }
        if (isset($row['tags'][$with])) $row['tags'][$locale] = $row['tags'][$with];
        $fallback[$locale] = $with;
    }
    $row['locales'] = $own;
    if ($fallback !== []) $row['localeFallback'] = $fallback;
    return $row;
}

/**
 * What a reader of [$lang] gets for one article at [$now]: ['row' => the row, 'lang' => the language of the text,
 * 'fallback' => bool] or null (not found). Used by the share page; never returns a withdrawn, embargoed or draft article.
 */
function articleLocaleView(array $row, string $lang, int $now): ?array
{
    $life = articleLifecycleOf($row);
    if ($life['legacy']) return ['row' => $row, 'lang' => $lang, 'fallback' => false];
    if (articleLocaleStatus($row, $lang, $now)['eligible']) return ['row' => $row, 'lang' => $lang, 'fallback' => false];
    $with = articleSubstitute($row, $lang, $now);
    return $with === null ? null : ['row' => $row, 'lang' => $with, 'fallback' => true];
}

/** True while the article is in the published payload as something the public may see now (any language). */
function articleIsLive(array $row, int $now): bool
{
    $status = articleEligibility($row, $now);
    return $status['ar']['eligible'] || $status['en']['eligible'];
}

/**
 * The owner's draft change of one article's lifecycle: state, embargo date, languages and fallback. Nothing goes live from
 * here; an approved article is shown by the next publication of the library (after its preview) and not before.
 * Returns the payload with the row changed.
 *
 * @param array{state?: string, notBefore?: ?int, locales?: array, fallback?: list<string>} $patch
 */
function articleLifecycleDraft(array $payload, string $id, array $patch, int $now): array
{
    $rows = $payload['library']['articles'] ?? [];
    foreach ($rows as $i => $row) {
        if (($row['id'] ?? null) !== $id) continue;
        $was = articleLifecycleOf($row);
        if ($was['state'] === 'withdrawn' && ($patch['state'] ?? 'withdrawn') !== 'withdrawn') {
            throw new InvalidArgumentException('المقال مسحوب. استعده من زر «استعادة» بعد المعاينة ثم عدّله.');
        }
        $next = ['state' => $patch['state'] ?? $was['state'], 'notBefore' => array_key_exists('notBefore', $patch) ? $patch['notBefore'] : $was['notBefore'],
            'locales' => $patch['locales'] ?? $was['locales'], 'fallback' => $patch['fallback'] ?? $was['fallback']];
        if ($was['withdrawnAt'] !== null) $next['withdrawnAt'] = $was['withdrawnAt'];
        if ($was['previousState'] !== null) $next['previousState'] = $was['previousState'];
        articleLifecycleValidate($next);
        $allowed = ['draft' => ['draft', 'review', 'approved'], 'review' => ['draft', 'review', 'approved'], 'approved' => ['draft', 'review', 'approved'], 'withdrawn' => ['withdrawn']];
        if (!in_array($next['state'], $allowed[$was['state']], true)) throw new InvalidArgumentException('لا يمكن الانتقال من هذه الحالة إلى الحالة المطلوبة.');
        if (!in_array(true, $next['locales'], true)) throw new InvalidArgumentException('اترك لغة واحدة على الأقل مفعّلة.');
        $candidate = $row;
        $candidate['lifecycle'] = $next;
        if ($next['state'] === 'approved') {
            // Approval needs the same completeness a publication needs, for the languages that are switched on.
            articleValidate($candidate, articleCategories($payload), true);
            if ($next['notBefore'] !== null && $next['notBefore'] < $now - 86400) throw new InvalidArgumentException('تاريخ السماح في الماضي البعيد؛ اتركه فارغًا إن أردت الإتاحة فور النشر.');
        } else {
            articleValidate($candidate, articleCategories($payload), false);
        }
        if ($next !== ($row['lifecycle'] ?? null)) $candidate['updatedAt'] = $now;
        $payload['library']['articles'][$i] = $candidate;
        return $payload;
    }
    throw new InvalidArgumentException('المقال غير موجود في المسودة.');
}
