<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/**
 * The privacy policy and the terms. A text is written in a few marks, never in HTML: «## » a heading, «- » a list item, **strong**, `a name or code`,
 * [words](https://…) or [words](#request). An empty line begins a new paragraph. Every version has the day it takes effect; the one in force is
 * chosen at the visit, so nothing has to run at midnight.
 */
final class Legal
{
    private const MONTHS = ['ar' => ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']];

    /** The day it is for the owner and most readers. */
    public static function today(?int $now = null): string
    {
        return (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone('Africa/Cairo'))->format('Y-m-d');
    }

    /** The version in force on [$day]. @param list<array{effective: string}> $versions in the order they were approved */
    public static function current(array $versions, string $day): ?array
    {
        $found = null;
        foreach ($versions as $v) {
            if ($v['effective'] <= $day && ($found === null || $v['effective'] >= $found['effective'])) {
                $found = $v;
            }
        }
        return $found;
    }

    /** The approved version that takes effect after [$day], or null. */
    public static function next(array $versions, string $day): ?array
    {
        $found = null;
        foreach ($versions as $v) {
            if ($v['effective'] > $day && ($found === null || $v['effective'] < $found['effective'])) {
                $found = $v;
            }
        }
        return $found;
    }

    public static function date(string $day, string $locale): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $day));
        $month = self::MONTHS[$locale][$m - 1];
        return $locale === 'ar' ? "$d $month $y" : "$month $d, $y";
    }

    public static function html(string $text): string
    {
        $html = '';
        $list = $lines = [];
        $close = static function () use (&$html, &$list, &$lines): void {
            if ($list !== []) {
                $html .= '<ul><li>' . implode('</li><li>', $list) . '</li></ul>';
            }
            if ($lines !== []) {
                $html .= '<p>' . implode('<br>', $lines) . '</p>';
            }
            $list = $lines = [];
        };
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '## ')) {
                $close();
                $html .= '<h2>' . self::inline(substr($line, 3)) . '</h2>';
            } elseif (str_starts_with($line, '- ')) {
                if ($lines !== []) {
                    $close();
                }
                $list[] = self::inline(substr($line, 2));
            } elseif ($line === '') {
                $close();
            } else {
                if ($list !== []) {
                    $close();
                }
                $lines[] = self::inline($line);
            }
        }
        $close();
        return $html;
    }

    /** Links of [$text] that lead nowhere allowed. @return list<string> */
    public static function badLinks(string $text): array
    {
        preg_match_all('/\[[^\]\n]+\]\(([^)\n]*)\)/u', $text, $m);
        return array_values(array_filter($m[1], static fn (string $to): bool => !self::allowed($to)));
    }

    private static function allowed(string $to): bool
    {
        return $to === '#request' || SourceLink::fromHttps('link', $to) !== null;
    }

    private static function inline(string $text): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $parts = preg_split('/(\*\*[^*\n]+\*\*|`[^`\n]+`|\[[^\]\n]+\]\([^)\n]*\))/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $html = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $html .= $e($part);
            } elseif ($part[0] === '*') {
                $html .= '<strong>' . $e(substr($part, 2, -2)) . '</strong>';
            } elseif ($part[0] === '`') {
                $html .= '<bdi>' . $e(substr($part, 1, -1)) . '</bdi>';
            } else {
                [$words, $to] = explode('](', substr($part, 1, -1), 2);
                $html .= self::allowed($to) ? '<a href="' . $e($to) . '">' . $e($words) . '</a>' : $e($words);
            }
        }
        return $html;
    }
}
