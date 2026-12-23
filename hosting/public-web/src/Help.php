<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/** The help page with its search, the ways to get in touch, and the terms: drawn from published content like every other section. */
final class Help
{
    private const FOLD = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه', 'ـ' => ''];

    /** The same letters for two spellings of one word: no vowel marks, no difference between the forms of alef, and no capitals. */
    public static function fold(string $text): string
    {
        return strtr(preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', mb_strtolower($text, 'UTF-8')) ?? '', self::FOLD);
    }

    /** The questions that hold every word of [$search], in the owner's order. */
    public static function find(array $block, string $search, string $locale): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', self::fold($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // «الحساب» also finds «حسابك».
        $words = array_map(static fn (string $w): string => mb_strlen($w) > 4 && str_starts_with($w, 'ال') ? mb_substr($w, 2) : $w, $words);
        $names = array_column($block['categories'] ?? [], 'title', 'id');
        return $words === [] ? [] : array_values(array_filter($block['items'] ?? [], static function (array $q) use ($words, $names, $locale): bool {
            $text = self::fold($q['title'][$locale] . ' ' . $q['text'][$locale] . ' ' . ($names[$q['category']][$locale] ?? ''));
            foreach ($words as $word) {
                if (!str_contains($text, $word)) {
                    return false;
                }
            }
            return true;
        }));
    }

    public static function questions(array $b, Site $site, string $locale): string
    {
        $ar = $locale === 'ar';
        $search = $site->search;
        $html = '<form class="find" role="search" method="get" action="' . Site::path('help', $locale) . '"><label for="find-q">' . ($ar ? 'ابحث في الأسئلة' : 'Search the questions') . '</label><div><input id="find-q" type="search" name="q" maxlength="80" value="'
            . self::e($search) . '"><button class="button button-main">' . ($ar ? 'ابحث' : 'Search') . '</button></div></form>';
        if ($search !== '') {
            $found = self::find($b, $search, $locale);
            $contact = $site->href('site:/contact/', $locale);
            $html .= '<p role="status">' . ($found === [] ? ($ar ? 'لا توجد أسئلة فيها هذه الكلمات. جرّب كلمة أقصر.' : 'No questions hold these words. Try a shorter word.') : ($ar ? 'عدد النتائج: ' : 'Results: ') . count($found))
                . ' <a href="' . Site::path('help', $locale) . '">' . ($ar ? 'كل الأسئلة' : 'All questions') . '</a></p>'
                . ($found === [] && $contact !== null ? '<p><a href="' . self::e($contact) . '">' . ($ar ? 'تواصل معنا' : 'Contact us') . '</a></p>' : '');
            return $html . self::list($found, $site, $locale);
        }
        $parts = [];
        foreach ($b['categories'] ?? [] as $c) {
            $rows = array_values(array_filter($b['items'] ?? [], static fn (array $q): bool => $q['category'] === $c['id']));
            if ($rows !== []) {
                $parts[] = [$c, $rows];
            }
        }
        if (count($parts) > 1) {
            $html .= '<nav class="topics" aria-label="' . ($ar ? 'أقسام المساعدة' : 'Help topics') . '">' . implode('', array_map(static fn (array $p): string => '<a href="#' . self::e($p[0]['id']) . '">' . self::e($p[0]['title'][$locale]) . '</a>', $parts)) . '</nav>';
        }
        foreach ($parts as [$c, $rows]) {
            $html .= '<h2 id="' . self::e($c['id']) . '">' . self::e($c['title'][$locale]) . '</h2>' . self::list($rows, $site, $locale);
        }
        return $html;
    }

    private static function list(array $rows, Site $site, string $locale): string
    {
        $html = '';
        foreach ($rows as $q) {
            $href = ($q['target'] ?? '') === '' ? null : $site->href($q['target'], $locale);
            $html .= '<details id="' . self::e($q['id']) . '"><summary>' . self::e($q['title'][$locale]) . '</summary>' . Blocks::paragraphs($q['text'][$locale])
                . ($href === null ? '' : '<p><a href="' . self::e($href) . '">' . self::e($q['label'][$locale]) . '</a></p>') . '</details>';
        }
        return $html === '' ? '' : '<div class="faq">' . $html . '</div>';
    }

    /** Where one way of contact leads. The form is a screen of the app, so it needs neither an account nor an e-mail program. */
    public static function address(array $method): ?string
    {
        return match ($method['type'] ?? '') {
            'form' => '/settings/feedback',
            'email' => filter_var($method['address'], FILTER_VALIDATE_EMAIL) === false ? null : 'mailto:' . $method['address'],
            'link' => SourceLink::fromHttps('link', $method['address'])?->url,
            default => null,
        };
    }

    /** A way that does not work now stays in the list with the one to use instead, so that nobody writes to a dead address. */
    public static function contact(array $b, string $locale): string
    {
        $ar = $locale === 'ar';
        $works = array_values(array_filter($b['items'] ?? [], static fn (array $m): bool => !$m['down'] && self::address($m) !== null));
        $link = static fn (array $m, string $class): string => '<a class="' . $class . '" href="' . self::e((string) self::address($m)) . '"' . ($m['type'] === 'link' ? ' rel="noopener"' : '') . '>' . self::e($m['label'][$locale]) . '</a>';
        $html = '';
        foreach ($b['items'] ?? [] as $m) {
            $note = Blocks::paragraphs($m['note'][$locale] ?? '');
            $html .= '<li><h2>' . self::e($m['label'][$locale]) . '</h2>' . (!in_array($m, $works, true)
                ? '<p><strong>' . ($ar ? 'متوقفة الآن.' : 'Not working now.') . '</strong>' . ($works === [] ? '' : ' ' . ($ar ? 'استخدم بدلًا منها: ' : 'Use instead: ') . $link($works[0], '')) . '</p>'
                : $note . ($m['type'] === 'email' ? '<p><bdi dir="ltr">' . self::e($m['address']) . '</bdi></p>' : '') . '<p class="actions">' . str_replace('>' . self::e($m['label'][$locale]) . '</a>', '>' . match ($m['type']) {
                    'form' => $ar ? 'اكتب رسالتك' : 'Write your message', 'email' => $ar ? 'أرسل بريدًا' : 'Send an e-mail', default => $ar ? 'افتح' : 'Open',
                } . '<span class="sr"> — ' . self::e($m['label'][$locale]) . '</span></a>', $link($m, 'button')) . '</p>') . '</li>';
        }
        return ($html === '' ? '' : '<ul class="cards ways" role="list">' . $html . '</ul>')
            . '<p class="privacy-way">' . ($ar ? 'لطلب يخص بياناتك أو حذفها: ' : 'For a request about your data or its deletion: ') . '<a href="/privacy/#request">' . ($ar ? 'نموذج طلبات الخصوصية' : 'the privacy request form') . '</a></p>'
            . '<p class="privacy-way">' . ($ar ? 'أرسلت رسالة ومعك رقمها: ' : 'You sent a message and have its number: ') . '<a href="/admin/?support=1' . ($ar ? '' : '&amp;lang=en') . '">' . ($ar ? 'تابعها هنا' : 'follow it here') . '</a></p>';
    }

    /** The terms in force on the day of the visit, and the version that comes after them. */
    public static function legal(array $b, string $day, string $locale, string $title): string
    {
        $ar = $locale === 'ar';
        $now = Legal::current($b['versions'] ?? [], $day);
        $next = Legal::next($b['versions'] ?? [], $day);
        $shown = $now ?? $next;
        if ($shown === null) {
            return '';
        }
        return '<h1>' . self::e($shown['title'][$locale] ?: $title) . '</h1><p class="date">' . ($now === null ? ($ar ? 'تسري من ' : 'In effect from ') : ($ar ? 'سارية منذ ' : 'In effect since ')) . Legal::date($shown['effective'], $locale) . '</p>'
            . ($now === null || $next === null ? '' : '<details class="next"><summary>' . ($ar ? 'نسخة جديدة تسري من ' : 'A new version takes effect on ') . Legal::date($next['effective'], $locale) . '. ' . ($ar ? 'اقرأها الآن' : 'Read it now') . '</summary>' . Legal::html($next['text'][$locale]) . '</details>')
            . '<div class="legal">' . Legal::html($shown['text'][$locale]) . '</div>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
