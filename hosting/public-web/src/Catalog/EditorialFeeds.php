<?php
declare(strict_types=1);

namespace Madar\PublicWeb\Catalog;

use Madar\PublicWeb\{PublicPath, Seo, SourceLink};

/** Project an already-published feed supplied by the caller. This adapter does not fetch or publish content. */
final class EditorialFeeds
{
    private const SCHOOLS = [
        'hanafi' => ['ar' => 'الحنفي', 'en' => 'Hanafi'],
        'maliki' => ['ar' => 'المالكي', 'en' => 'Maliki'],
        'shafii' => ['ar' => 'الشافعي', 'en' => "Shafi'i"],
        'hanbali' => ['ar' => 'الحنبلي', 'en' => 'Hanbali'],
    ];

    /** @return iterable<CatalogEntry> */
    public static function articles(array $feed, PublishedLibrary $library): iterable
    {
        if (!self::isFeed($feed, 'published_articles')) {
            return;
        }
        $categories = self::visibleCategories($feed['categories'] ?? null);
        $current = [];
        foreach ($library->articles() as $row) {
            $current[$row['id']] = $row;
        }
        foreach (self::rows($feed['articles'] ?? null) as $published) {
            $id = $published['id'] ?? null;
            $category = $published['categoryId'] ?? null;
            if (($published['status'] ?? null) !== 'published' || ($published['sharePage'] ?? null) !== true
                || ($published['access'] ?? 'public') !== 'public' || !is_string($id) || !isset($current[$id])
                || !self::knownCategory($categories, $category, true)
                || ($current[$id]['categoryId'] ?? null) !== $category) {
                continue;
            }
            $row = $current[$id];
            foreach (PublicPath::LOCALES as $locale) {
                // A language the publisher's feed does not list for this article right now (withdrawn, embargoed, switched off)
                // gets no page; a language that merely stands in for another in the feed is not a page of its own either.
                if (is_array($published['locales'] ?? null) && !in_array($locale, $published['locales'], true)) {
                    continue;
                }
                $title = self::localized($row, 'title', $locale);
                $body = self::localized($row, 'body', $locale);
                $references = self::localized($row, 'references', $locale);
                $url = $row['source'] ?? '';
                $link = SourceLink::fromHttps($locale === 'ar' ? 'مصدر المقال' : 'Article source', $url);
                if ($title === null || $body === null || $references === null || ($url !== '' && $link === null)) {
                    continue;
                }
                $description = self::localized($row, 'description', $locale) ?? $title;
                yield new CatalogEntry($row['id'], $locale, $title, $description, [$body], [$references], $link);
            }
        }
    }

    /**
     * First comparison layout. Issues with sparse rulings or without localized citations stay pending.
     * @return iterable<CatalogEntry>
     */
    public static function fiqh(array $feed): iterable
    {
        if (!self::isFeed($feed, 'published_fiqh')) {
            return;
        }
        $categories = self::visibleCategories($feed['categories'] ?? null);
        foreach (self::rows($feed['issues'] ?? null) as $row) {
            if (($row['status'] ?? null) !== 'published' || ($row['access'] ?? 'public') !== 'public'
                || !is_string($row['id'] ?? null) || !self::knownCategory($categories, $row['categoryId'] ?? null)
                || !self::knownCategory($categories, $row['subcategoryId'] ?? null, true)) {
                continue;
            }
            foreach (PublicPath::LOCALES as $locale) {
                $title = self::localized($row, 'title', $locale);
                $summary = self::localized($row, 'summary', $locale);
                $disclaimer = self::localized($feed, 'disclaimer', $locale);
                if ($title === null || $summary === null || $disclaimer === null) {
                    continue;
                }
                $body = [$disclaimer, ...self::localizedFields($row, $locale, ['introduction', 'scope'])];
                $references = [];
                $positions = is_array($row['positions'] ?? null) ? $row['positions'] : [];
                $sources = is_array($row['sources'] ?? null) ? $row['sources'] : [];
                foreach (self::SCHOOLS as $school => $label) {
                    $position = $positions[$school] ?? null;
                    if (!is_array($position) || self::localized($position, 'ruling', $locale) === null) {
                        continue 2;
                    }
                    $citations = self::fiqhCitations($position, $sources, $locale, $label[$locale]);
                    if ($citations === []) {
                        continue 2;
                    }
                    $qualifiers = self::fiqhQualifiers($position, $locale);
                    if ($qualifiers === null) {
                        continue 2;
                    }
                    $body[] = implode("\n", [
                        $label[$locale],
                        ...self::localizedFields($position, $locale, ['ruling', 'classification', 'explanation', 'reasoning']),
                        ...$qualifiers,
                    ]);
                    $references = [...$references, ...$citations];
                }
                $body = [...$body, ...self::localizedFields($row, $locale, ['scholarlySummary'])];
                yield new CatalogEntry($row['id'], $locale, $title, $summary, $body, $references);
            }
        }
    }

    private static function fiqhQualifiers(array $position, string $locale): ?array
    {
        $qualifiers = [];
        $labels = [
            'conditions' => ['ar' => 'الشروط', 'en' => 'Conditions'],
            'exceptions' => ['ar' => 'الاستثناءات', 'en' => 'Exceptions'],
            'alternativeOpinions' => ['ar' => 'أقوال أخرى', 'en' => 'Other opinions'],
        ];
        foreach ($labels as $field => $label) {
            $items = [];
            foreach (self::rows($position[$field] ?? null) as $pair) {
                $value = self::localeValue($pair, $locale);
                if ($value === null) {
                    return null;
                }
                $items[] = $value;
            }
            if ($items !== []) {
                $qualifiers[] = $label[$locale];
                array_push($qualifiers, ...$items);
            }
        }
        return $qualifiers;
    }

    private static function fiqhCitations(array $position, array $sources, string $locale, string $label): array
    {
        $citations = [];
        foreach (self::rows($position['sourceReferences'] ?? null) as $reference) {
            $sourceId = $reference['sourceId'] ?? null;
            $source = is_string($sourceId) ? ($sources[$sourceId] ?? null) : null;
            $book = is_array($source) ? self::localized($source, 'title', $locale) : null;
            $locator = self::localized($reference, 'locator', $locale);
            if ($book === null || $locator === null) {
                return [];
            }
            $parts = [$label, $book, ...self::localizedFields($source, $locale, ['author', 'editor'])];
            foreach (['edition', 'publisher', 'license'] as $field) {
                $value = self::value($source[$field] ?? null);
                if ($value !== null) {
                    $parts[] = $value;
                }
            }
            $citations[] = implode(' · ', [...$parts, $locator]);
        }
        return $citations;
    }

    /** @return iterable<CatalogEntry> */
    public static function hadithRecord(array $feed): iterable
    {
        if (!self::isFeed($feed, 'hadith_package')) {
            return;
        }
        $records = iterator_to_array(self::rows($feed['hadiths'] ?? null), false);
        if (count($records) !== 1 || ($records[0]['reviewStatus'] ?? null) !== 'published'
            || ($records[0]['access'] ?? 'public') !== 'public') {
            return;
        }
        $record = $records[0];
        $stableId = $record['stableId'] ?? null;
        if (!is_string($stableId) || preg_match('/\A[a-z][a-z0-9]{1,15}:[A-Za-z0-9_.-]{1,64}\z/', $stableId) !== 1) {
            return;
        }
        $sources = [];
        foreach (self::rows($feed['sources'] ?? null) as $source) {
            if (!is_string($source['id'] ?? null) || ($source['redistribution'] ?? null) !== 'allowed'
                || isset($sources[$source['id']])) {
                return;
            }
            $sources[$source['id']] = $source;
        }
        $books = [];
        foreach (self::rows($feed['books'] ?? null) as $book) {
            if (is_string($book['id'] ?? null) && ($book['visibility'] ?? 'visible') === 'visible') {
                $books[$book['id']] = $book;
            }
        }

        foreach (PublicPath::LOCALES as $locale) {
            $ar = $locale === 'ar';
            $title = self::localized($record, 'title', $locale);
            $wording = self::localized($record, 'text', $locale);
            $sourceIds = is_array($record['sources'] ?? null) ? $record['sources'] : [];
            $sourceId = $sourceIds[$ar ? 'text' : 'translation'] ?? null;
            $source = is_string($sourceId) ? ($sources[$sourceId] ?? null) : null;
            if ($title === null || $wording === null || $source === null) {
                continue;
            }
            $credit = self::localized($source, 'credit', $locale) ?? self::localized($source, 'name', $locale);
            if ($credit === null) {
                continue;
            }
            $references = self::hadithLocations($feed['entries'] ?? null, $books, $stableId, $locale);
            if ($references === []) {
                continue;
            }
            $citations = self::hadithCitations($record, $locale);
            $sourceUrl = $source['url'] ?? '';
            $link = SourceLink::fromHttps($ar ? 'مصدر النص' : 'Text source', $sourceUrl);
            if ($sourceUrl !== '' && $link === null) {
                continue;
            }
            $recordVersion = $sourceId === ($sourceIds['text'] ?? null) ? self::value($record['sourceVersion'] ?? null) : null;
            $credit = implode(' · ', array_filter([
                $credit, self::value($source['publisher'] ?? null), $recordVersion ?? self::value($source['version'] ?? null),
                self::value($source['license'] ?? null),
            ], static fn (?string $part): bool => $part !== null));
            $body = [...self::localizedFields($record, $locale, ['narrator']), $wording];
            $description = ($ar ? 'نص الحديث ومراجعه: ' : 'Hadith text and references for ') . $title;
            yield new CatalogEntry(
                'h-' . hash('sha256', $stableId), $locale, $title, $description, $body,
                [$credit, ...$references, ...$citations, $stableId], $link,
            );
        }
    }

    private static function hadithLocations(mixed $rows, array $books, string $stableId, string $locale): array
    {
        $locations = [];
        foreach (self::rows($rows) as $entry) {
            $bookId = $entry['bookId'] ?? null;
            $book = is_string($bookId) ? ($books[$bookId] ?? null) : null;
            $number = self::value($entry['number'] ?? null);
            if (($entry['hadithId'] ?? null) !== $stableId || $book === null || $number === null) {
                continue;
            }
            $bookTitle = self::localized($book, 'title', $locale);
            if ($bookTitle !== null) {
                $edition = self::value($entry['edition'] ?? null);
                $locations[] = implode(' · ', $edition === null ? [$bookTitle, $number] : [$bookTitle, $edition, $number]);
            }
        }
        return $locations;
    }

    private static function hadithCitations(array $record, string $locale): array
    {
        $citations = [];
        foreach (self::rows($record['references'] ?? null) as $reference) {
            $parts = self::localizedFields($reference, $locale, ['book', 'author']);
            foreach (['chapter', 'number', 'volume', 'page', 'edition'] as $field) {
                $item = self::value($reference[$field] ?? null);
                if ($item !== null) {
                    $parts[] = $item;
                }
            }
            if ($parts !== []) {
                $citations[] = implode(' · ', $parts);
            }
        }
        return $citations;
    }

    private static function isFeed(array $feed, string $kind): bool
    {
        return ($feed['schemaVersion'] ?? null) === 1 && ($feed['kind'] ?? null) === $kind;
    }

    private static function knownCategory(array $categories, mixed $id, bool $optional = false): bool
    {
        return ($optional && $id === null) || (is_string($id) && isset($categories[$id]));
    }

    private static function visibleCategories(mixed $rows): array
    {
        $categories = [];
        foreach (self::rows($rows) as $category) {
            if (is_string($category['id'] ?? null) && ($category['visible'] ?? true) === true) {
                $categories[$category['id']] = true;
            }
        }
        return $categories;
    }

    private static function rows(mixed $value): iterable
    {
        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }
        }
    }

    private static function localizedFields(array $record, string $locale, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = self::localized($record, $field, $locale);
            if ($value !== null) {
                $values[] = $value;
            }
        }
        return $values;
    }

    private static function localized(array $record, string $field, string $locale): ?string
    {
        return self::localeValue($record[$field] ?? null, $locale);
    }

    private static function localeValue(mixed $pair, string $locale): ?string
    {
        return is_array($pair) ? self::value($pair[$locale] ?? null) : null;
    }

    private static function value(mixed $value): ?string
    {
        return Seo::hasText([$value]) ? $value : null;
    }
}
