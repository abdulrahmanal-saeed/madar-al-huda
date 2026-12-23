<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

use PDO;

/** What the website shows from the app's own published content: read at the moment of the visit, never copied into a page. */
final class Shared
{
    /** What the app calls its own three levels and ten subjects until the owner renames them. A test holds these to the app's own words. */
    public const ACADEMY = [
        'ar' => ['FND' => 'المستوى التأسيسي', 'INT' => 'المستوى المتوسط', 'ADV' => 'المستوى المتقدم', 'AQD' => 'العقيدة', 'PUR' => 'الطهارة', 'SAL' => 'الصلاة', 'FST' => 'الصيام', 'ZAK' => 'الزكاة',
            'HAJ' => 'الحج والعمرة', 'ETH' => 'الآداب والأخلاق', 'QUR' => 'علوم القرآن', 'HAD' => 'علوم الحديث', 'USL' => 'أصول الفقه'],
        'en' => ['FND' => 'Foundation', 'INT' => 'Intermediate', 'ADV' => 'Advanced', 'AQD' => 'Creed', 'PUR' => 'Purification', 'SAL' => 'Prayer', 'FST' => 'Fasting', 'ZAK' => 'Zakat',
            'HAJ' => 'Hajj and Umrah', 'ETH' => 'Ethics and manners', 'QUR' => 'Quran sciences', 'HAD' => 'Hadith sciences', 'USL' => 'Principles of jurisprudence'],
    ];
    /** Where the app's fiqh pages list themselves, with their own full layout. */
    public const FIQH_SITEMAP = Seo::ORIGIN . '/admin/fiqh/sitemap.xml';
    private ?array $library = null;
    private ?string $raw = null;
    private ?array $academy = null;

    /** @param \Closure(): PDO $open a read-only connection, made only when a page needs it */
    public function __construct(private readonly \Closure $open, private readonly ?string $today = null)
    {
    }

    public static function file(string $path): self
    {
        return new self(static function () use ($path): PDO {
            if (!is_file($path) || is_link($path)) {
                throw new \RuntimeException('No library');
            }
            $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
            $db->exec('PRAGMA query_only = ON');
            return $db;
        });
    }

    /** The published library. A page never fails because of it: without it, its section is simply left out. */
    private function library(): array
    {
        if ($this->library === null) {
            try {
                $raw = ($this->open)()->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
                $data = is_string($raw) ? json_decode($raw, true, 64) : null;
                $this->raw = is_array($data) ? $raw : null;
            } catch (\Throwable) {
                $data = null;
            }
            $this->library = is_array($data) ? $data : [];
        }
        return $this->library;
    }

    /** The published library as it is stored, or null. */
    public function snapshot(): ?string
    {
        $this->library();
        return $this->raw;
    }

    /** Whether the app's fiqh pages answer now. */
    public function fiqh(): bool
    {
        try {
            return ($this->open)()->query("SELECT body FROM fiqh_settings WHERE key = 'public_enabled'")->fetchColumn() === 'true';
        } catch (\Throwable) {
            return false;
        }
    }

    /** The cards the owner made for the app's library, still running today. @return list<array{title: string, text: string, href: string}> */
    public function cards(string $locale): array
    {
        $promo = $this->library()['app']['promo'] ?? null;
        if (!is_array($promo) || ($promo['enabled'] ?? true) !== true) {
            return [];
        }
        $out = [];
        foreach (is_array($promo['custom'] ?? null) ? $promo['custom'] : [] as $card) {
            $href = $card['link'] ?? $card['route'] ?? (is_string($card['section'] ?? null) ? '/library/s/' . $card['section'] : null);
            $safe = is_string($href) && (preg_match('#\A/[a-z][A-Za-z0-9/._-]{0,120}\z#', $href) === 1 || SourceLink::fromHttps('link', $href) !== null);
            if ($safe && $this->running($card) && ($card[$locale] ?? '') !== '') {
                $out[] = ['title' => (string) $card[$locale], 'text' => (string) ($card['subtitle_' . $locale] ?? ''), 'href' => $href];
            }
        }
        return $out;
    }

    /** The announcement on the app's Home. @return ?array{title: string, text: string, href: ?string} */
    public function announcement(string $locale): ?array
    {
        $a = $this->library()['app']['announcement'] ?? null;
        if (!is_array($a) || ($a[$locale] ?? '') === '' || !$this->running($a)) {
            return null;
        }
        $link = SourceLink::fromHttps('link', $a['link'] ?? null);
        return ['title' => (string) $a[$locale], 'text' => '', 'href' => $link?->url];
    }

    /**
     * The academy as readers have it now: its levels in order, each with the subjects that hold a published lesson, under the names the owner gave them.
     *
     * @return list<array{title: string, text: string, subjects: list<string>}>
     */
    public function academy(string $locale): array
    {
        [$lessons, $outline] = $this->published();
        $core = $outline['core'] ?? [];
        $name = static fn (array $node, string $code = ''): string => (string) (($node['title'][$locale] ?? '') ?: (self::ACADEMY[$locale][$code] ?? ''));
        $made = static fn (mixed $subjects): array => array_map(static fn (array $s): string => $name($s), array_values(array_filter(is_array($subjects) ? $subjects : [], 'is_array')));
        $out = [];
        foreach ($core['levelOrder'] ?? ['FND', 'INT', 'ADV'] as $level) {
            $node = $core['levels'][$level] ?? [];
            if (($node['hidden'] ?? false) === true) {
                continue;
            }
            $subjects = [];
            foreach ($core['subjectOrder'] ?? array_keys(array_slice(self::ACADEMY['ar'], 3)) as $subject) {
                if (isset($lessons[$level][$subject]) && ($core['subjects'][$subject]['hidden'] ?? false) !== true) {
                    $subjects[] = $name($core['subjects'][$subject] ?? [], (string) $subject);
                }
            }
            $subjects = [...$subjects, ...$made($outline['attached'][$level] ?? [])];
            if ($subjects !== []) {
                $out[] = ['title' => $name($node, (string) $level), 'text' => (string) ($node['description'][$locale] ?? ''), 'subjects' => $subjects];
            }
        }
        foreach ($outline['levels'] ?? [] as $node) {
            $out[] = ['title' => $name($node), 'text' => (string) ($node['description'][$locale] ?? ''), 'subjects' => $made($node['subjects'] ?? [])];
        }
        return array_values(array_filter($out, static fn (array $l): bool => $l['title'] !== ''));
    }

    /** Published lessons by level and subject, and the outline the owner published. Drafts are never asked for. @return array{0: array, 1: array} */
    private function published(): array
    {
        if ($this->academy === null) {
            try {
                $db = ($this->open)();
                $lessons = [];
                foreach ($db->query("SELECT DISTINCT level, track FROM academy_items WHERE kind = 'lesson' AND published_revision IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $lessons[$r['level']][$r['track']] = true;
                }
                $made = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'academy_catalog_versions'")->fetchColumn() === false ? false
                    : $db->query("SELECT outline FROM academy_catalog_versions WHERE status = 'published'")->fetchColumn();
                $this->academy = [$lessons, is_string($made) ? json_decode($made, true, 64, JSON_THROW_ON_ERROR) : []];
            } catch (\Throwable) {
                $this->academy = [[], []];
            }
        }
        return $this->academy;
    }

    private function running(array $row): bool
    {
        $today = $this->today ?? (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Cairo')))->format('Y-m-d');
        return !is_string($row['until'] ?? null) || $row['until'] === '' || $row['until'] >= $today;
    }
}
