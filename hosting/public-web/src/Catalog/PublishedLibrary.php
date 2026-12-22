<?php
declare(strict_types=1);

namespace Madar\PublicWeb\Catalog;

use Madar\PublicWeb\{PublicPath, SourceLink};
use PDO;

final class PublishedLibrary
{
    // The maximum size accepted by the canonical library publication flow.
    private const MAX_BYTES = 16 * 1024 * 1024;

    private function __construct(private readonly array $snapshot)
    {
    }

    /** Use a read-only connection to the existing library. Read only its published column. */
    public static function read(PDO $db): self
    {
        $query = $db->query('SELECT published FROM library WHERE id = 1');
        if ($query === false) {
            throw new \RuntimeException('Could not read the published library');
        }
        $raw = $query->fetchColumn();
        if ($raw === null || $raw === false) {
            return new self([]);
        }
        return self::fromPublishedJson($raw);
    }

    /** Read a local export of the published column or the existing public library feed. */
    public static function fromPublishedJson(string $raw): self
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new \UnexpectedValueException('Invalid published library snapshot');
        }
        $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \UnexpectedValueException('Invalid published library snapshot');
        }
        return new self($data);
    }

    /** @return iterable<CatalogEntry> */
    public function adhkar(): iterable
    {
        return self::devotionalEntries($this->snapshot['adhkar']['daily']['entries'] ?? null, 'نص الذكر ومصدره: ');
    }

    /** @return iterable<CatalogEntry> */
    public function dailyDuas(): iterable
    {
        return self::devotionalEntries($this->snapshot['dailyDuas'] ?? null, 'نص الدعاء ومصدره: ');
    }

    /** @return iterable<CatalogEntry> */
    private static function devotionalEntries(mixed $rows, string $arabicSummary): iterable
    {
        foreach (self::publicRows($rows) as $row) {
            // Project direct daily wording. Linked records need their own source resolver.
            $row += ['variants' => [], 'quran' => [], 'repeat' => []];
            if (array_key_exists('hadith', $row) || $row['variants'] !== [] || $row['quran'] !== []) {
                continue;
            }

            $repeat = self::repeat($row['repeat']);
            if ($repeat === null) {
                continue;
            }

            foreach (PublicPath::LOCALES as $locale) {
                $title = self::localized($row, 'title', $locale);
                $wording = self::localized($row, 'wording', $locale);
                $source = self::localized($row, 'source', $locale);
                if ($title === null || $wording === null || $source === null) {
                    continue;
                }

                $ar = $locale === 'ar';
                $summary = ($ar ? $arabicSummary : 'Text and source for ') . $title;
                yield new CatalogEntry($row['id'], $locale, $title, $summary, [$wording, ...$repeat], [$source]);
            }
        }
    }

    /**
     * @param array<string, array{evidenceSha256: string, sourceUrl: string}> $references
     * @return iterable<CatalogEntry>
     */
    public function names(array $references = []): iterable
    {
        if (!$this->sectionVisible('names')) {
            return;
        }
        foreach (self::publicRows($this->snapshot['library']['names'] ?? null) as $row) {
            $arabicName = self::localized($row, 'title', 'ar');
            if ($arabicName === null) {
                continue;
            }
            $arabicName = self::text($row['vocalized'] ?? null) ?? $arabicName;
            $transliteration = self::localized($row, 'title', 'en');
            $url = $row['source'] ?? self::verifiedEvidenceUrl($row, $references[$row['id']] ?? []);
            foreach (PublicPath::LOCALES as $locale) {
                $ar = $locale === 'ar';
                $title = $ar ? $arabicName : $transliteration;
                $meaning = self::localized($row, 'body', $locale);
                $evidence = self::localized($row, 'evidence', $locale);
                $link = SourceLink::fromHttps($ar ? 'مرجع المصدر' : 'Source reference', $url);
                if ($title === null || $meaning === null || $evidence === null || $link === null) {
                    continue;
                }

                $alternateName = $ar ? $transliteration : $arabicName;
                $body = $alternateName === null ? [$meaning] : [$alternateName, $meaning];
                foreach (['description', 'impact', 'dua'] as $field) {
                    $paragraph = self::localized($row, $field, $locale);
                    if ($paragraph !== null) {
                        $body[] = $paragraph;
                    }
                }
                $summary = $ar ? 'معنى الاسم ودليله: ' . $title : 'Meaning and source for ' . $title;
                yield new CatalogEntry($row['id'], $locale, $title, $summary, $body, [$evidence], $link);
            }
        }
    }

    private static function verifiedEvidenceUrl(array $row, array $reference): ?string
    {
        $ar = self::localized($row, 'evidence', 'ar');
        $en = self::localized($row, 'evidence', 'en');
        if ($ar === null || $en === null || !is_string($reference['evidenceSha256'] ?? null)
            || !is_string($reference['sourceUrl'] ?? null)) {
            return null;
        }
        $digest = hash('sha256', json_encode([$ar, $en], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return hash_equals($digest, $reference['evidenceSha256']) ? $reference['sourceUrl'] : null;
    }

    /** @return iterable<CatalogEntry> */
    public function lessons(): iterable
    {
        if (!$this->sectionVisible('lessons')) {
            return;
        }
        foreach (self::publicRows($this->snapshot['library']['lessons'] ?? null) as $row) {
            foreach (PublicPath::LOCALES as $locale) {
                $ar = $locale === 'ar';
                $title = self::localized($row, 'title', $locale);
                $body = self::localized($row, 'body', $locale);
                $source = SourceLink::fromHttps($ar ? 'مرجع الدرس' : 'Lesson source', $row['source'] ?? null);
                if ($title === null || $body === null || $source === null) {
                    continue;
                }
                $summary = ($ar ? 'درس من مكتبة مدار الهدى: ' : 'A lesson from the Madar Al-Huda library: ') . $title;
                yield new CatalogEntry($row['id'], $locale, $title, $summary, [$body], [], $source);
            }
        }
    }

    /** @return iterable<array> Current published article rows, subject to section and category visibility. */
    public function articles(): iterable
    {
        $library = $this->snapshot['library'] ?? null;
        if (!is_array($library) || !$this->sectionVisible('articles')) {
            return;
        }
        $visible = null;
        if (array_key_exists('articleCategories', $library)) {
            $visible = [];
            foreach (self::publicRows($library['articleCategories']) as $category) {
                if (($category['visible'] ?? true) === true) {
                    $visible[$category['id']] = true;
                }
            }
        }
        foreach (self::publicRows($library['articles'] ?? null) as $row) {
            $category = $row['categoryId'] ?? null;
            // An article with a lifecycle that is not approved (draft, in review, withdrawn) is never a public row.
            if (is_array($row['lifecycle'] ?? null) && ($row['lifecycle']['state'] ?? null) !== 'approved') {
                continue;
            }
            if (($row['sharePage'] ?? true) === true
                && ($category === null || (is_string($category) && ($visible === null || isset($visible[$category]))))) {
                yield $row;
            }
        }
    }

    public function sectionVisible(string $id): bool
    {
        $appearance = ($this->snapshot + ['appearance' => []])['appearance'];
        if (!is_array($appearance)) {
            return false;
        }
        $sections = ($appearance + ['sections' => []])['sections'];
        if (!is_array($sections) || !array_is_list($sections)) {
            return false;
        }
        foreach ($sections as $section) {
            if (is_array($section) && ($section['id'] ?? null) === $id
                && ($section + ['visible' => true])['visible'] !== true) {
                return false;
            }
        }
        return true;
    }

    private static function publicRows(mixed $rows): iterable
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            return;
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                continue;
            }
            $row += ['status' => 'published', 'access' => 'public'];
            if ($row['status'] === 'published' && $row['access'] === 'public') {
                yield $row;
            }
        }
    }

    private static function localized(array $row, string $field, string $locale): ?string
    {
        $value = $row[$field] ?? null;
        return is_array($value) ? self::text($value[$locale] ?? null) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && preg_match('/[^\p{Z}\p{C}]/u', $value) === 1 ? $value : null;
    }

    /** @return list<string>|null */
    private static function repeat(mixed $steps): ?array
    {
        if (!is_array($steps) || !array_is_list($steps) || count($steps) > 25) {
            return null;
        }

        $text = [];
        foreach ($steps as $step) {
            if (!is_array($step) || self::text($step['unit'] ?? null) === null || strlen($step['unit']) > 120
                || !is_int($step['count'] ?? null) || $step['count'] < 1 || $step['count'] > 1000) {
                return null;
            }
            $text[] = $step['unit'] . ' × ' . $step['count'];
        }
        return $text;
    }
}
