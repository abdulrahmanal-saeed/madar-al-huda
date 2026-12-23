<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

final class Renderer
{
    public function __construct(private readonly Seo $seo, private readonly ?Site $site = null)
    {
    }

    public function page(ResolvedPage $resolved): string
    {
        $page = $resolved->page;
        $meta = $this->seo->metadata($resolved);
        $ar = $meta['language'] === 'ar';
        $brand = $this->site?->brand($meta['language']) ?? Site::BRAND[$meta['language']];
        $home = '/' . $meta['language'] . '/';
        $escape = self::escape(...);

        $alternates = [];
        $switcher = '';
        foreach ($meta['alternates'] as $locale => $url) {
            $alternates[] = '<link rel="alternate" hreflang="' . $escape($locale) . '" href="' . $escape($url) . '">';
            if ($locale !== $meta['language']) {
                $switcher = '<a lang="' . $escape($locale) . '" hreflang="' . $escape($locale) . '" href="'
                    . $escape(substr($url, strlen(Seo::ORIGIN))) . '">' . ($locale === 'ar' ? 'العربية' : 'English') . '</a>';
            }
        }

        if ($this->site !== null && $page->path === $home) {
            // The bare address sends each visitor to a language.
            $alternates[] = '<link rel="alternate" hreflang="x-default" href="' . Seo::ORIGIN . '/">';
        }

        $paragraphs = $this->paragraphs($page, $ar);
        $children = $this->childLinks($page);
        $references = '';
        if ($page->sources !== [] || $page->sourceLink !== null) {
            $references = '<section aria-labelledby="references"><h2 id="references">'
                . ($ar ? 'المصادر' : 'Sources') . '</h2><ul>';
            if ($page->sourceLink !== null) {
                $references .= '<li><a href="' . $escape($page->sourceLink->url) . '">'
                    . $escape($page->sourceLink->label) . '</a></li>';
            }
            foreach ($page->sources as $source) {
                $references .= '<li>' . nl2br($escape($source), false) . '</li>';
            }
            $references .= '</ul></section>';
        }

        $dates = '';
        foreach ([
            [$page->publishedAt, $ar ? 'تاريخ النشر' : 'Published'],
            [$page->modifiedAt, $ar ? 'آخر تحديث' : 'Updated'],
        ] as [$date, $label]) {
            if ($date !== null) {
                $dates .= '<p class="date">' . $label . ' <time datetime="' . $escape($date->format(DATE_ATOM)) . '">'
                    . $escape($date->format('Y-m-d')) . '</time></p>';
            }
        }

        $schema = [$meta['structuredData']];
        $breadcrumbs = $this->breadcrumbs($page, $meta['language'], $schema);
        if ($page->path === $home) {
            $schema[] = [
                '@type' => 'WebSite',
                '@id' => Seo::ORIGIN . '/#website',
                'name' => 'Madar Al-Huda',
                'alternateName' => 'مدار الهدى',
                'url' => Seo::ORIGIN . '/',
                'inLanguage' => PublicPath::LOCALES,
            ] + ($this->site === null ? [] : ['publisher' => ['@id' => Seo::ORIGIN . '/#organization']]);
            if ($this->site !== null) {
                $schema[] = $this->site->organization();
            }
        }
        unset($schema[0]['@context']);
        $json = json_encode(['@context' => 'https://schema.org', '@graph' => $schema],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        $links = $page->path === $home && $page->blocks === [] ? $this->hubLinks($ar) : '';
        $identity = $this->site?->identity();
        $share = $page->image ?? $identity['share'] ?? null;
        $socialImage = '';
        if ($share !== null || $page->path === $home) {
            $url = Seo::ORIGIN . $escape($share['path'] ?? '/madar-web/mark.png');
            $socialImage = '<meta property="og:image" content="' . $url . '">'
                . ($share === null ? '' : '<meta property="og:image:width" content="' . (int) $share['width'] . '"><meta property="og:image:height" content="' . (int) $share['height'] . '">')
                . '<meta name="twitter:image" content="' . $url . '">';
        }
        // A wide picture gets the wide card; a small mark stays beside the text.
        $card = $share !== null && $share['width'] >= 600 ? 'summary_large_image' : 'summary';
        $icon = $escape($identity['favicon']['path'] ?? '/madar-web/mark.png');
        $theme = $identity === null ? '' : "\n  " . '<meta name="theme-color" content="' . $escape($identity['theme']) . '">';
        $logo = self::logo($identity);
        $alternateHead = implode("\n  ", $alternates);
        $language = $escape($meta['language']);
        $direction = $escape($meta['direction']);
        $description = $escape($meta['description']);
        $title = $escape($meta['title']);
        $canonical = $escape($meta['canonical']);
        $headline = $escape($page->title);
        $robots = $meta['indexable'] ? 'index,follow' : 'noindex,follow';
        $navLabel = $ar ? 'روابط الموقع' : 'Site navigation';
        $footerLabel = $ar ? 'روابط أسفل الصفحة' : 'Footer links';
        $browserLabel = $ar ? 'افتح التطبيق في المتصفح' : 'Open the web app';
        $privacyLabel = $ar ? 'سياسة الخصوصية' : 'Privacy policy';
        $skip = $ar ? 'انتقل إلى المحتوى' : 'Skip to content';
        $version = $this->site === null || $this->site->assetVersion === '' ? '' : '?v=' . $escape($this->site->assetVersion);
        $menu = $this->menu('header', $meta['language'], $page->path) ?? '<a href="/home">' . $browserLabel . '</a>';
        $footer = $this->menu('footer', $meta['language'], $page->path) ?? '';
        // The privacy policy is reachable from every page, whatever the footer holds.
        if (!str_contains($footer, 'href="/privacy/"')) {
            $footer .= '<a href="/privacy/">' . $privacyLabel . '</a>';
        }
        $terms = $this->site?->href('site:/terms/', $meta['language']);
        if ($terms !== null && !str_contains($footer, 'href="' . $terms . '"')) {
            $footer .= '<a href="' . $terms . '">' . ($ar ? 'شروط الاستخدام' : 'Terms of use') . '</a>';
        }
        $content = $page->blocks !== [] && $this->site !== null
            ? '<main id="main" class="page" tabindex="-1">' . ($breadcrumbs === '' ? '' : '<div class="wrap crumbs">' . $breadcrumbs . '</div>')
                . Blocks::html($page->blocks, $this->site, $meta['language'], $page->title) . '</main>'
            : '<main id="main" class="wrap" tabindex="-1">' . $breadcrumbs . '<article><h1>' . $headline . '</h1><p class="intro">' . $description . '</p>'
                . $dates . $paragraphs . $children . $references . '</article>' . $links . '</main>';

        return <<<HTML
<!doctype html>
<html lang="$language" dir="$direction">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>$title</title>
  <meta name="description" content="$description">
  <meta name="robots" content="$robots">
  <link rel="canonical" href="$canonical">
  $alternateHead
  <meta property="og:type" content="website">
  <meta property="og:title" content="$title">
  <meta property="og:description" content="$description">
  <meta property="og:url" content="$canonical">
  <meta property="og:site_name" content="$brand">
  <meta name="twitter:card" content="$card">
  <meta name="twitter:title" content="$title">
  <meta name="twitter:description" content="$description">
  $socialImage
  <link rel="icon" href="$icon">$theme
  <link rel="stylesheet" href="/madar-web/brand.css">
  <link rel="stylesheet" href="/madar-public/site.css$version">
  <script type="application/ld+json">$json</script>
</head>
<body>
  <a class="skip" href="#main">$skip</a>
  <header class="site-header wrap">
    <a class="brand" href="$home">$logo<span>$brand</span></a>
    <nav aria-label="$navLabel">$menu$switcher</nav>
  </header>
  $content
  <footer class="wrap"><nav aria-label="$footerLabel">$footer</nav></footer>
</body>
</html>
HTML;
    }

    private static function logo(?array $identity): string
    {
        [$light, $dark] = [$identity['logoLight'] ?? null, $identity['logoDark'] ?? null];
        if ($light === null && $dark === null) {
            return '<img src="/madar-web/mark.png" width="44" height="44" alt="">';
        }
        $light ??= $dark;
        $height = 44;
        return '<picture>' . ($dark === null || $dark['path'] === $light['path'] ? '' : '<source media="(prefers-color-scheme: dark)" srcset="' . self::escape($dark['path']) . '">')
            . '<img class="own" src="' . self::escape($light['path']) . '" width="' . max(1, (int) round($light['width'] * $height / $light['height'])) . '" height="' . $height . '" alt=""></picture>';
    }

    /** The links of one menu, or null when the owner's menus are not there. */
    private function menu(string $name, string $locale, string $current): ?string
    {
        $links = $this->site?->menu($name, $locale) ?? [];
        if ($links === []) {
            return null;
        }
        $html = '';
        foreach ($links as $link) {
            $html .= '<a' . ($link['button'] ? ' class="button button-main"' : '') . ' href="' . self::escape($link['href']) . '"'
                . ($link['href'] === $current ? ' aria-current="page"' : '') . '>' . self::escape($link['label']) . '</a>';
        }
        return $html;
    }

    private function paragraphs(Page $page, bool $arabic): string
    {
        if (!$page->numberedVerses) {
            return implode('', array_map(
                static fn (string $text): string => '<p>' . nl2br(self::escape($text), false) . '</p>',
                $page->paragraphs,
            ));
        }

        $label = $arabic ? 'انتقل إلى آية' : 'Jump to a verse';
        $jump = '<details><summary>' . $label . '</summary><ol class="verse-jump">';
        $opening = '';
        $verses = '<ol class="verses">';
        foreach ($page->paragraphs as $index => $text) {
            $number = $index + 1;
            $anchor = 'ayah-' . $number;
            if ($index === 0 && $page->openingBasmala !== null && str_starts_with($text, $page->openingBasmala . ' ')) {
                $opening = '<p class="basmala">' . self::escape($page->openingBasmala) . '</p>';
                $text = substr($text, strlen($page->openingBasmala) + 1);
            }
            $jump .= '<li><a href="#' . $anchor . '">' . $number . '</a></li>';
            $verses .= '<li id="' . $anchor . '"><p>' . self::escape($text) . '</p></li>';
        }
        return $jump . '</ol></details>' . $opening . $verses . '</ol>';
    }

    private function childLinks(Page $page): string
    {
        $items = '';
        foreach ($page->childPaths as $path) {
            if (!is_string($path) || $path === $page->path || !str_starts_with($path, $page->path)) {
                continue;
            }
            $child = $this->seo->resolve($path);
            if ($child !== null && $child->page->path === $path && $child->indexable()) {
                $items .= '<li><a href="' . self::escape($path) . '">' . self::escape($child->page->title) . '</a></li>';
            }
        }
        return $items === '' ? '' : '<ul class="catalog-list">' . $items . '</ul>';
    }

    public static function error(int $status, bool $arabic): string
    {
        $title = match ($status) {
            405 => $arabic ? 'طريقة الطلب غير متاحة' : 'Method not allowed',
            503 => $arabic ? 'الخدمة غير متاحة مؤقتًا' : 'Service temporarily unavailable',
            default => $arabic ? 'الصفحة غير موجودة' : 'Page not found',
        };
        $language = $arabic ? 'ar' : 'en';
        $direction = $arabic ? 'rtl' : 'ltr';
        $home = $arabic ? 'مدار الهدى' : 'Madar Al-Huda';

        return '<!doctype html><html lang="' . $language . '" dir="' . $direction
            . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title><main><h1>' . $title . '</h1><a href="/'
            . $language . '/">' . $home . '</a></main></html>';
    }

    private function hubLinks(bool $ar): string
    {
        $heading = $ar ? 'ابدأ باستخدام مدار الهدى' : 'Explore Madar Al-Huda';
        $items = [
            ['/quran', $ar ? 'قراءة القرآن والاستماع إليه' : 'Read and listen to the Quran'],
            ['/worship/adhkar', $ar ? 'الأذكار والأدعية' : 'Adhkar and supplications'],
            ['/worship/prayer-times', $ar ? 'مواقيت الصلاة' : 'Prayer times'],
            ['/library', $ar ? 'المكتبة' : 'Library'],
            ['/download/', $ar ? 'تنزيل تطبيق أندرويد' : 'Download for Android'],
        ];
        $html = '<section aria-labelledby="explore"><h2 id="explore">' . $heading . '</h2><ul class="explore">';
        foreach ($items as [$path, $label]) {
            $html .= '<li><a href="' . self::escape($path) . '">' . self::escape($label) . '</a></li>';
        }
        return $html . '</ul></section>';
    }

    private function breadcrumbs(Page $page, string $language, array &$schema): string
    {
        $parts = explode('/', trim($page->path, '/'));
        $chain = [];
        while (count($parts) > 1) {
            array_pop($parts);
            $path = '/' . implode('/', $parts) . '/';
            $parent = $this->seo->resolve($path);
            if ($parent !== null) {
                $chain[] = $parent->page;
            }
        }
        if ($chain === []) {
            return '';
        }

        $items = [];
        $label = $language === 'ar' ? 'مسار التنقل' : 'Breadcrumb';
        $html = '<nav aria-label="' . $label . '"><ol class="breadcrumbs">';
        foreach ([...array_reverse($chain), $page] as $index => $crumb) {
            $title = self::escape($crumb->title);
            $html .= $crumb === $page
                ? '<li aria-current="page">' . $title . '</li>'
                : '<li><a href="' . self::escape($crumb->path) . '">' . $title . '</a></li>';
            $items[] = ['@type' => 'ListItem', 'position' => $index + 1,
                'name' => $crumb->title, 'item' => Seo::ORIGIN . $crumb->path];
        }
        $schema[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $items];

        return $html . '</ol></nav>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
