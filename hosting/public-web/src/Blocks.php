<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/** The sections a page is made of. Text is always text: no HTML, script or style comes from the dashboard. */
final class Blocks
{
    /** @return list<string> the visible words of a page, for the engine's own checks */
    public static function text(array $blocks, string $locale): array
    {
        $out = [];
        foreach ($blocks as $block) {
            foreach ([$block, ...($block['items'] ?? [])] as $part) {
                foreach (['title', 'text'] as $field) {
                    if (($part[$field][$locale] ?? '') !== '') {
                        $out[] = $part[$field][$locale];
                    }
                }
            }
        }
        return $out;
    }

    public static function html(array $blocks, Site $site, string $locale, string $pageTitle): string
    {
        $html = '';
        $headed = false;
        foreach ($blocks as $block) {
            $one = self::one($block, $site, $locale, !$headed, $pageTitle);
            $headed = $headed || str_contains($one, '<h1');
            $html .= $one;
        }
        // Every page has one main heading, even when it opens with a picture.
        return $headed ? $html : '<header class="wrap block page-head"><h1>' . self::e($pageTitle) . '</h1></header>' . $html;
    }

    private static function one(array $b, Site $site, string $locale, bool $first, string $pageTitle): string
    {
        $t = static fn (string $field): string => (string) ($b[$field][$locale] ?? '');
        $level = $first && $b['type'] !== 'shared' ? 'h1' : 'h2';
        $id = 'b-' . $b['id'];
        $title = $t('title') === '' ? '' : "<$level id=\"$id-title\">" . self::e($t('title')) . "</$level>";
        $text = self::paragraphs($t('text'));
        $buttons = self::buttons($b['buttons'] ?? [], $site, $locale);
        $body = match ($b['type']) {
            'hero' => '<div class="hero-copy">' . ($t('eyebrow') === '' ? '' : '<p class="eyebrow">' . self::e($t('eyebrow')) . '</p>') . $title . $text . $buttons . '</div>' . self::picture($b, $locale, true),
            'text' => $title . $text . $buttons,
            'image' => $title . '<figure>' . self::picture($b, $locale) . ($t('text') === '' ? '' : '<figcaption>' . self::e($t('text')) . '</figcaption>') . '</figure>',
            'cards', 'features' => $title . $text . self::items($b, $site, $locale, $title === '' ? 'h2' : 'h3'),
            'faq' => $title . $text . self::questions($b, $locale),
            'buttons' => $title . $text . $buttons,
            'shared' => self::shared($b, $site, $locale, $title),
            'academy' => self::academy($b, $site, $locale, $title . $text),
            'download' => $title . $text . self::downloads($site, $locale),
            'help' => $title . $text . Help::questions($b, $site, $locale),
            'contact' => $title . $text . Help::contact($b, $locale),
            'legal' => Help::legal($b, $site->day(), $locale, $pageTitle),
            default => '',
        };
        if ($body === '' || $body === $title) {
            return '';
        }
        $label = $title === '' ? '' : " aria-labelledby=\"$id-title\"";
        return "<section id=\"$id\" class=\"block block-{$b['type']}\"$label><div class=\"wrap\">$body</div></section>";
    }

    private static function items(array $b, Site $site, string $locale, string $heading): string
    {
        $html = '';
        foreach ($b['items'] ?? [] as $item) {
            $title = (string) ($item['title'][$locale] ?? '');
            $text = (string) ($item['text'][$locale] ?? '');
            if ($title === '' && $text === '') {
                continue;
            }
            $href = ($item['target'] ?? '') === '' ? null : $site->href($item['target'], $locale);
            $name = self::e($title);
            $html .= '<li>' . self::picture($item, $locale) . "<$heading>" . ($href === null ? $name : '<a href="' . self::e($href) . '">' . $name . '</a>') . "</$heading>" . self::paragraphs($text) . '</li>';
        }
        return $html === '' ? '' : '<ul class="' . ($b['type'] === 'cards' ? 'cards' : 'features') . '" role="list">' . $html . '</ul>';
    }

    private static function questions(array $b, string $locale): string
    {
        $html = '';
        foreach ($b['items'] ?? [] as $item) {
            if (($item['title'][$locale] ?? '') !== '' && ($item['text'][$locale] ?? '') !== '') {
                $html .= '<details><summary>' . self::e($item['title'][$locale]) . '</summary>' . self::paragraphs($item['text'][$locale]) . '</details>';
            }
        }
        return $html === '' ? '' : '<div class="faq">' . $html . '</div>';
    }

    /** What the app shows now, from the app's own published content. The page chooses only its heading and how many. */
    private static function shared(array $b, Site $site, string $locale, string $title): string
    {
        if ($site->shared === null) {
            return '';
        }
        $rows = ($b['source'] ?? '') === 'announcement' ? array_filter([$site->shared->announcement($locale)]) : array_slice($site->shared->cards($locale), 0, (int) ($b['limit'] ?? 6));
        $html = '';
        foreach ($rows as $row) {
            $name = self::e($row['title']);
            $html .= '<li><h3>' . ($row['href'] === null ? $name : '<a href="' . self::e($row['href']) . '">' . $name . '</a>') . '</h3>' . self::paragraphs($row['text']) . '</li>';
        }
        return $html === '' ? '' : $title . '<ul class="cards" role="list">' . $html . '</ul>';
    }

    /** The academy's published levels and subjects. Without its source the section is left out, like any other. */
    private static function academy(array $b, Site $site, string $locale, string $intro): string
    {
        $html = '';
        foreach ($site->shared?->academy($locale) ?? [] as $level) {
            $subjects = ($b['subjects'] ?? true) === true ? implode('', array_map(static fn (string $s): string => '<li>' . self::e($s) . '</li>', $level['subjects'])) : '';
            $html .= '<li><h3>' . self::e($level['title']) . '</h3>' . self::paragraphs($level['text']) . ($subjects === '' ? '' : '<ul class="subjects">' . $subjects . '</ul>') . '</li>';
        }
        return $html === '' ? '' : $intro . '<ul class="cards levels" role="list">' . $html . '</ul>';
    }

    /** The ways to get the app that are open to everyone. A test version is never one of them: the projection cannot even name it. */
    private static function downloads(Site $site, string $locale): string
    {
        $ar = $locale === 'ar';
        $play = $site->play();
        return '<ul class="cards downloads" role="list"><li><h3>' . ($ar ? 'أندرويد' : 'Android') . '</h3>'
            . ($play === null ? '<p>' . ($ar ? 'قريبًا على Google Play' : 'Soon on Google Play') . '</p>'
                : '<p class="actions"><a class="button button-main" href="' . self::e($play) . '">' . ($ar ? 'نزّله من Google Play' : 'Get it on Google Play') . '</a></p>')
            . '</li><li><h3>' . ($ar ? 'من المتصفح' : 'In the browser') . '</h3><p>' . ($ar ? 'على الهاتف أو الكمبيوتر، بلا تنزيل.' : 'On a phone or a computer, with nothing to download.') . '</p><p class="actions"><a class="button'
            . ($play === null ? ' button-main' : '') . '" href="/home">' . ($ar ? 'افتح من المتصفح' : 'Open in the browser') . '</a></p></li></ul>';
    }

    private static function buttons(array $buttons, Site $site, string $locale): string
    {
        $html = '';
        foreach ($buttons as $button) {
            $href = $site->href((string) ($button['target'] ?? ''), $locale);
            if ($href !== null && ($button['label'][$locale] ?? '') !== '') {
                $html .= '<a class="button' . ($html === '' ? ' button-main' : '') . '" href="' . self::e($href) . '">' . self::e($button['label'][$locale]) . '</a>';
            }
        }
        return $html === '' ? '' : '<p class="actions">' . $html . '</p>';
    }

    private static function picture(array $holder, string $locale, bool $eager = false): string
    {
        $image = $holder['image'] ?? null;
        if (!is_array($image)) {
            return '';
        }
        return '<img src="' . self::e($image['path']) . '" width="' . (int) $image['width'] . '" height="' . (int) $image['height'] . '" alt="' . self::e((string) ($holder['alt'][$locale] ?? '')) . '"'
            . ($eager ? ' fetchpriority="high"' : ' loading="lazy"') . '>';
    }

    public static function paragraphs(string $text): string
    {
        $html = '';
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $part) {
            if (trim($part) !== '') {
                $html .= '<p>' . nl2br(self::e(trim($part)), false) . '</p>';
            }
        }
        return $html;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
