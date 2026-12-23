<?php
declare(strict_types=1);

use Madar\PublicWeb\{Articles, Seo, Shared, Site, Sitemap};

/*
 * M6-05: how the website appears in search. One record, «search», holds what the owner decides: pages kept out of search and why, titles and descriptions
 * for search only, the articles whose web rights the owner confirmed, and which crawlers may train on the site. Rights and publication come first: nothing
 * here can open a page that is a draft, scheduled, withdrawn or not cleared for the web.
 */

const SITE_SEARCH_TITLE = 70;
const SITE_SEARCH_TEXT = 200;
/** What the app holds that has no page on the website, and why. Shown as it is; there is no switch for it here. */
const SITE_NOT_ON_WEB = [
    [['القرآن والتفسير والتلاوات', 'Quran, tafsir and recitations'], ['ينتظر قرار نشر لكل نص وطبعة على الويب.', 'Waits for a web publication decision for each text and edition.']],
    [['الأحاديث', 'Hadith'], ['حقوق النص والترجمة على الويب لم تُؤكد.', 'Web rights of the text and its translation are not confirmed.']],
    [['الأذكار والأدعية وأسماء الله', 'Adhkar, duas and the Names of Allah'], ['تنتظر مراجعة لكل نص وحق نشره على الويب.', 'Wait for a review of each text and its web rights.']],
    [['دروس الأكاديمية والرحلات', 'Academy lessons and journeys'], ['تُقرأ داخل التطبيق. صفحة التعريف بالأكاديمية تظهر لو نُشرت.', 'Read inside the app. The page about the Academy appears when it is published.']],
    [['المسودات والمعاينات والبلاغات ولوحة التحكم', 'Drafts, previews, reports and the dashboard'], ['خاصة دائمًا.', 'Always private.']],
];

function siteSearchStart(): array
{
    return ['pages' => [], 'crawlers' => ['GPTBot' => false, 'Google-Extended' => false], 'articles' => ['on' => false, 'reference' => '', 'entries' => ['ar' => [], 'en' => []]], 'fiqh' => ['on' => false, 'reference' => '']];
}

/** Which records are pages a search engine could list. */
function siteSearchable(string $id): bool { return siteKind($id) === 'page' || isset(SITE_TEXT_PAGES[$id]); }

function siteSearchShape(array $doc): array
{
    $line = static function (mixed $v, string $what): string {
        $text = is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v) ?? '') : '';
        if (mb_strlen($text) > 200 || preg_match('/[\x00-\x1f\x7f]/', $text) === 1) throw new InvalidArgumentException(m2L('النص أطول من 200 حرف: ', 'Longer than 200 characters: ') . $what);
        return $text;
    };
    $out = siteSearchStart();
    foreach (is_array($doc['pages'] ?? null) ? $doc['pages'] : [] as $id => $r) {
        if (!is_array($r) || !siteSearchable((string) $id)) throw new InvalidArgumentException(m2L('هذه الصفحة ليست من صفحات الموقع.', 'This is not a page of the website.'));
        $one = ['hide' => ($r['hide'] ?? false) === true, 'reason' => $line($r['reason'] ?? '', m2L('سبب الاستبعاد', 'the reason')),
            'title' => siteText($r['title'] ?? null, SITE_SEARCH_TITLE, m2L('عنوان البحث', 'Search title')), 'description' => siteText($r['description'] ?? null, SITE_SEARCH_TEXT, m2L('وصف البحث', 'Search description'))];
        if (!$one['hide']) $one['reason'] = '';
        if ($one['hide'] || implode('', $one['title']) . implode('', $one['description']) !== '') $out['pages'][(string) $id] = $one;
    }
    ksort($out['pages']);
    foreach (array_keys($out['crawlers']) as $agent) $out['crawlers'][$agent] = ($doc['crawlers'][$agent] ?? false) === true;
    foreach (['articles', 'fiqh'] as $part) {
        $out[$part]['on'] = ($doc[$part]['on'] ?? false) === true;
        $out[$part]['reference'] = $line($doc[$part]['reference'] ?? '', m2L('مرجع حق النشر', 'the rights reference'));
    }
    foreach (['ar', 'en'] as $l) {
        foreach (is_array($doc['articles']['entries'][$l] ?? null) ? $doc['articles']['entries'][$l] : [] as $id => $sha) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,95}$/D', (string) $id) !== 1 || !is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1) throw new InvalidArgumentException(m2L('قائمة المقالات غير صالحة.', 'The list of articles is not valid.'));
            $out['articles']['entries'][$l][(string) $id] = $sha;
        }
        ksort($out['articles']['entries'][$l]);
    }
    return $out;
}

/** What visitors and crawlers get of the record. The reasons and references stay here. @param array<string, array> $pages the pages of the projection */
function siteSearchProjection(array $doc, array $pages): array
{
    $out = ['crawlers' => $doc['crawlers']];
    foreach (array_intersect_key($doc['pages'], $pages) as $id => $r) $out['search'][$id] = array_diff_key($r, ['reason' => 1]);
    $entries = $doc['articles']['on'] ? array_filter($doc['articles']['entries']) : [];
    if ($entries !== []) $out['articles'] = $entries;
    if ($doc['fiqh']['on']) $out['fiqh'] = true;
    return $out;
}

function siteSearchProblems(PDO $db, array $doc): array
{
    $why = [];
    $langs = ['ar' => m2L('العربية', 'Arabic'), 'en' => m2L('الإنجليزية', 'English')];
    foreach ($doc['pages'] as $id => $r) {
        $name = siteSearchName($db, (string) $id);
        if ($r['hide'] && $r['reason'] === '') $why[] = m2L('اكتب سبب استبعاد الصفحة: ', 'Write why the page is kept out: ') . $name;
        $locales = isset(SITE_TEXT_PAGES[$id]) || $id === 'home' ? ['ar', 'en'] : (siteLive($db)[$id]['body']['locales'] ?? ['ar', 'en']);
        foreach (['title' => m2L('عنوان البحث', 'search title'), 'description' => m2L('وصف البحث', 'search description')] as $f => $what) {
            if (implode('', $r[$f]) !== '') foreach ($locales as $l) if ($r[$f][$l] === '') $why[] = m2L("ناقص بلغة {$langs[$l]}: ", "Missing in {$langs[$l]}: ") . "$what — $name";
        }
    }
    if ($doc['articles']['on'] && implode('', array_map(static fn (array $x): string => implode('', $x), $doc['articles']['entries'])) === '') $why[] = m2L('لم تؤكد أي مقال.', 'No article is confirmed.');
    foreach (['articles' => m2L('المقالات', 'Articles'), 'fiqh' => m2L('الفقه المقارن', 'Comparative fiqh')] as $part => $name) if ($doc[$part]['on'] && $doc[$part]['reference'] === '') $why[] = m2L('اكتب مرجع حق النشر على الويب: ', 'Write the reference for the web rights: ') . $name;
    return $why;
}

function siteSearchName(PDO $db, string $id): string
{
    if (isset(SITE_TEXT_PAGES[$id])) return siteRecordTitle($id);
    if ($id === 'home') return m2L('الرئيسية', 'Home');
    try { $doc = siteRecord($db, $id)['draft']; } catch (InvalidArgumentException) { return $id; }
    return m2L($doc['title']['ar'] ?: $doc['title']['en'], $doc['title']['en'] ?: $doc['title']['ar']) ?: $id;
}

/** For the list of differences: the digests of the articles as a count, not two hundred lines. */
function siteSearchBrief(?array $doc): ?array
{
    if ($doc === null) return null;
    foreach (['ar', 'en'] as $l) $doc['articles']['entries'][$l] = (string) count($doc['articles']['entries'][$l]);
    return $doc;
}

// ---- Articles ------------------------------------------------------------------------------------------------------------------------------

/** The articles the app's readers have now that could have a page. @return array<string, array{title: array, sha: array<string, string>}> */
function siteSearchArticles(PDO $db, ?int $now = null): array
{
    require_once __DIR__ . '/articles-model.php';
    $raw = siteShared($db)->snapshot();
    $out = [];
    foreach ($raw === null ? [] : Articles::entries($raw, $now ?? time()) as $entry) {
        $out[$entry->id]['title'][$entry->locale] = $entry->title;
        $out[$entry->id]['sha'][$entry->locale] = $entry->digest('articles');
    }
    return $out;
}

/** How each article stands against what was confirmed. @return array{rows: array<string, array{title: array, sha: array, state: string}>, gone: int} state: confirmed, changed or new */
function siteSearchArticleStates(PDO $db, array $entries): array
{
    $rows = siteSearchArticles($db);
    foreach ($rows as $id => &$r) {
        $had = array_filter(['ar' => $entries['ar'][$id] ?? null, 'en' => $entries['en'][$id] ?? null]);
        $r['state'] = $had === [] ? 'new' : ($had == $r['sha'] ? 'confirmed' : 'changed');
    }
    unset($r);
    return ['rows' => $rows, 'gone' => count(array_diff_key($entries['ar'] + $entries['en'], $rows))];
}

/** Confirms the chosen articles, word for word as they are now, in every language they have. @param list<string> $ids */
function siteSearchConfirmArticles(PDO $db, array $doc, array $ids, bool $on, string $reference): array
{
    $now = siteSearchArticles($db);
    $entries = ['ar' => [], 'en' => []];
    foreach ($ids as $id) foreach ($now[$id]['sha'] ?? throw new InvalidArgumentException(m2L('تغيّرت قائمة المقالات. حدّث الصفحة وراجعها.', 'The list of articles changed. Refresh the page and review it.')) as $l => $sha) $entries[$l][$id] = $sha;
    return ['articles' => ['on' => $on, 'reference' => $reference, 'entries' => $entries]] + $doc;
}

// ---- What a search engine gets -------------------------------------------------------------------------------------------------------------

/** The whole address space of a projection, as the website answers it. @return array{urls: list<string>, robots: string, others: list<string>} */
function siteSearchMap(PDO $db, array $projection): array
{
    if (!isset($projection['pages']['home'])) return ['urls' => [], 'robots' => Seo::robots($projection['crawlers'] ?? []), 'others' => []];
    [$site, $seo, $registry] = siteEngine($db, $projection);
    $map = new Sitemap($registry, $seo);
    $urls = [];
    preg_match_all('#<loc>https?://[^/]+/sitemap-([^.<]+)\.([^.<]+)\.xml</loc>#', (string) $map->index(), $parts, PREG_SET_ORDER);
    foreach ($parts as [, $feature, $part]) {
        preg_match_all('#<loc>([^<]+)</loc>#', (string) $map->section($feature, $part), $found);
        $urls = [...$urls, ...$found[1]];
    }
    return ['urls' => $urls, 'robots' => Seo::robots($site->crawlers() ?? ['GPTBot' => getenv('MADAR_GPTBOT') === 'allow', 'Google-Extended' => getenv('MADAR_GOOGLE_EXTENDED') === 'allow']), 'others' => $site->otherSitemaps()];
}

/** What a page tells search engines and shared links, read back from its own HTML. */
function siteSearchCard(PDO $db, array $projection, string $path): ?array
{
    $html = siteHtml($db, $projection, $path);
    if ($html === null) return null;
    $take = static fn (string $pattern): string => preg_match($pattern, $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    preg_match_all('#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">#', $html, $m);
    return ['title' => $take('#<title>([^<]*)</title>#'), 'description' => $take('#<meta name="description" content="([^"]*)">#'), 'canonical' => $take('#<link rel="canonical" href="([^"]*)">#'), 'robots' => $take('#<meta name="robots" content="([^"]*)">#'),
        'image' => $take('#<meta property="og:image" content="([^"]*)">#'), 'alternates' => array_combine($m[1], $m[2]), 'graph' => json_decode($take('#<script type="application/ld\+json">(.*?)</script>#s'), true, 32)['@graph'] ?? []];
}

/** Each structured fact of a page with the place it comes from. A property without a known source is a mistake a test catches. @return list<array{0: string, 1: string, 2: string}> what, value, source */
function siteSearchFacts(array $graph, string $id): array
{
    $page = isset(SITE_TEXT_PAGES[$id]) ? siteRecordTitle($id) : m2L('محرر الصفحة', 'the page’s editor');
    $built = m2L('ثابت في كود الموقع', 'fixed in the website’s code');
    $contact = m2L('صفحة التواصل المنشورة', 'the published contact page');
    $sources = [
        'name' => $page, 'headline' => $page, 'description' => m2L('وصف الصفحة أو وصف البحث', 'the page’s or the search description'), 'url' => $built, 'inLanguage' => m2L('لغة الصفحة', 'the page’s language'), 'image' => m2L('صورة مشاركة الصفحة', 'the page’s share picture'),
        'datePublished' => m2L('أول نشر من لوحة التحكم', 'the first publication here'), 'dateModified' => m2L('آخر نشر من لوحة التحكم', 'the last publication here'),
        'Question.name' => m2L('سؤال ظاهر في الصفحة', 'a question the page shows'), 'Answer.text' => m2L('جواب ظاهر في الصفحة', 'an answer the page shows'),
        'Organization.name' => $built, 'Organization.alternateName' => $built, 'Organization.logo' => m2L('الهوية المنشورة', 'the published identity'), 'Organization.email' => $contact, 'Organization.sameAs' => $contact,
        'WebSite.name' => $built, 'WebSite.alternateName' => $built, 'WebSite.inLanguage' => $built, 'WebSite.publisher' => $built,
        'WebApplication.name' => $built, 'WebApplication.applicationCategory' => $built, 'WebApplication.operatingSystem' => m2L('يعمل من المتصفح', 'it runs in the browser'), 'WebApplication.isAccessibleForFree' => m2L('سياسة الخصوصية: التطبيق مجاني', 'the privacy policy: the app is free'), 'WebApplication.installUrl' => m2L('«التحميل»: مفتوح على Google Play', '“Downloads”: open on Google Play'),
        'ListItem.name' => m2L('مسار الصفحة في الموقع', 'the page’s place in the site'), 'ListItem.item' => $built, 'ListItem.position' => $built,
    ];
    $out = [];
    $walk = static function (array $node) use (&$walk, &$out, $sources): void {
        $type = (string) ($node['@type'] ?? '');
        foreach ($node as $k => $v) {
            if (in_array($k, ['@type', '@id', '@context'], true)) continue;
            $rows = is_array($v) && array_is_list($v) ? $v : [$v];
            foreach ($rows as $x) {
                if (is_array($x) && isset($x['@type'])) { $walk($x); continue; }
                $out[] = [($type === '' ? '' : $type . ' · ') . $k, is_array($x) ? (string) ($x['@id'] ?? '') : (is_bool($x) ? ($x ? 'true' : 'false') : (string) $x), $sources["$type.$k"] ?? $sources[$k] ?? ''];
            }
        }
    };
    foreach ($graph as $node) if (is_array($node)) $walk($node);
    return $out;
}

/** Advice about a page's title, description and picture. None of it stops a publication, and none of it promises a place in the results. */
function siteSearchAdvice(array $card, string $title): array
{
    $out = [];
    if (mb_strlen($title) > 60) $out[] = m2L('العنوان طويل، وقد يُقص في النتائج.', 'The title is long and may be cut in the results.');
    if (mb_strlen($card['description']) < 50) $out[] = m2L('الوصف قصير. جملة أو جملتان توضحان محتوى الصفحة.', 'The description is short. One or two sentences say what the page holds.');
    if (mb_strlen($card['description']) > 160) $out[] = m2L('الوصف طويل، وقد يُقص في النتائج.', 'The description is long and may be cut in the results.');
    if ($card['image'] === '') $out[] = m2L('بلا صورة مشاركة.', 'No share picture.');
    return $out;
}

/**
 * Every page there is and how it stands: what decides comes first (published or not, then the owner's exclusion).
 *
 * @return list<array{id: string, name: string, paths: list<string>, state: string, why: string, at: ?int}> state: listed, excluded or private
 */
function siteSearchRows(PDO $db, array $projection, array $doc): array
{
    $live = siteLive($db);
    $out = [];
    foreach (['home', ...array_keys(sitePages($db)), 'help', 'contact', 'legal-terms'] as $id) {
        $page = $projection['pages'][$id] ?? null;
        $slug = $page['slug'] ?? SITE_TEXT_PAGES[$id] ?? ($id === 'home' ? '' : siteRecord($db, $id)['draft']['slug']);
        $locales = $page['locales'] ?? ['ar', 'en'];
        $hidden = $projection['search'][$id]['hide'] ?? false;
        $job = $page === null ? siteJob($db, $id) : null;
        [$state, $why] = match (true) {
            $page === null && $job !== null => ['private', m2L('تُنشر في موعد: ', 'Goes out at a time: ') . publicationWhen((int) $job['start_at'])],
            $page === null && siteVersions($db, $id, 1) !== [] => ['private', m2L('سُحبت من الموقع. عنوانها يعطي 404.', 'Withdrawn. Its address answers 404.')],
            $page === null => ['private', m2L('مسودة لم تُنشر.', 'A draft, never published.')],
            $hidden => ['excluded', m2L('استبعدتها أنت: ', 'You kept it out: ') . ($doc['pages'][$id]['reason'] ?? '')],
            default => ['listed', m2L('منشورة ومسموح بها.', 'Published and allowed.')],
        };
        $out[] = ['id' => $id, 'name' => siteSearchName($db, $id), 'paths' => $slug === '' && $id !== 'home' ? [] : array_map(static fn (string $l): string => Site::path($slug, $l), $locales), 'state' => $state, 'why' => $why, 'at' => $page['modifiedAt'] ?? null];
    }
    return $out;
}

// ---- The app's older public pages ----------------------------------------------------------------------------------------------------------

/** The one address search engines should keep for a shared article: its page on the website, or null when it has none. */
function siteSearchArticlePage(PDO $db, string $id, string $locale): ?string
{
    $projection = siteServed();
    if (!isset($projection['articles'][$locale][$id])) return null;
    $path = "/$locale/articles/$id/";
    return siteEngine($db, $projection)[1]->resolve($path) === null ? null : Seo::ORIGIN . $path;
}
