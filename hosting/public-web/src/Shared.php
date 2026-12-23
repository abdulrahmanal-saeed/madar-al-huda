<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

use PDO;

/** What the website shows from the app's own published content: read at the moment of the visit, never copied into a page. */
final class Shared
{
    private ?array $library = null;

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
            } catch (\Throwable) {
                $data = null;
            }
            $this->library = is_array($data) ? $data : [];
        }
        return $this->library;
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

    private function running(array $row): bool
    {
        $today = $this->today ?? (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Cairo')))->format('Y-m-d');
        return !is_string($row['until'] ?? null) || $row['until'] === '' || $row['until'] >= $today;
    }
}
