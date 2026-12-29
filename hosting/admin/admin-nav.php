<?php
declare(strict_types=1);

/*
 * The admin menu: seven areas, each with a short list of pages, and one page can hold several related links that show as tabs above it.
 * Every link the dashboard has stays reachable from here. The library sections the owner adds in «ترتيب المكتبة» get a link of their own too.
 *
 * A link is ['id', 'section', 'label', 'href', 'words', 'hidden']. Its id is the section, or section:tab / section:item for a page inside
 * one, and it decides which link, page and area are current. «words» are the older names it is also found by.
 */

/** Area => [name, icon, what it is for]. «account» is not in the menu: it opens from the top bar. */
const ADMIN_AREAS = [
    'home' => ['الرئيسية', 'M4 11 12 4l8 7v9h-5v-6H9v6H4z', ''],
    'content' => ['المحتوى', 'M4 4h7a3 3 0 0 1 3 3v13a3 3 0 0 0-3-3H4zM20 4h-7a3 3 0 0 0-3 3v13a3 3 0 0 1 3-3h7z', 'كل ما يقرؤه المستخدم أو يسمعه.'],
    'academy' => ['الأكاديمية', 'M3 9l9-5 9 5-9 5zM7 11v5c3 2 7 2 10 0v-5', 'الدروس والمنهج والامتحانات.'],
    'look' => ['شكل التطبيق', 'M9 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zM11 18h2', 'الألوان والشاشات وما يظهر للمستخدم.'],
    'publish' => ['النشر والتواصل', 'M4 5h16v15H4zM4 10h16M8 3v4M16 3v4', 'متى يصل المحتوى للناس، وكيف تكلّمهم.'],
    'support' => ['الدعم والمتابعة', 'M4 5h16v11h-8l-5 4v-4H4zM8 9h8M8 12h5', 'رسائل المستخدمين وحالة المشروع.'],
    'advanced' => ['أدوات متقدمة', 'M12 9a3 3 0 1 1 0 6 3 3 0 0 1 0-6zM12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1', 'أدوات تقنية لا تحتاجها كل يوم.'],
    'account' => ['حسابي', 'M12 4a4 4 0 1 1 0 8 4 4 0 0 1 0-8zM4 21c0-4 4-6 8-6s8 2 8 6', ''],
];

/**
 * Area => its pages: id => [name, what is in it, its links]. A link is a section, or «academy:tab».
 * «library:series» stands for the story sections the owner added; the other added sections get a page each, after the stories.
 */
const ADMIN_PAGES = [
    'home' => ['home' => ['الرئيسية', '', ['home', 'ops_inbox', 'review', 'chatgpt']]],
    'content' => [
        'adhkar' => ['الأذكار والأدعية', 'أذكار اليوم وترتيبها، والأدعية، والحصن', ['daily', 'adhkar_groups', 'daily_duas', 'merits', 'hisn', 'duas', 'worship_catalog', 'widget_content']],
        'hadith' => ['الحديث', 'الكتب والأبواب والأحاديث', ['hadith_editor']],
        'fiqh' => ['الفقه المقارن', 'المسائل وأقسامها ومراجعها', ['fiqh_editor', 'fiqh']],
        'articles' => ['المقالات', 'المقالات وتصنيفاتها', ['articles']],
        'stories' => ['القصص والسيرة', 'الأنبياء والسيرة والصحابة', ['stories', 'story_titles', 'episode_texts', 'library:series']],
        'names' => ['أسماء الله الحسنى', 'الأسماء ومعانيها', ['names']],
        'minbar' => ['منبر الجمعة', 'الخطب ومصادرها', ['minbar']],
        'quran' => ['القرآن', 'القراء والتفاسير والمصاحف', ['reciters', 'tafsir', 'quran_catalog']],
        'journeys' => ['الرحلات الإيمانية', 'رمضان والقرآن وقصص الأطفال', ['journeys', 'tafsir_journey']],
        'books' => ['مكتبة الكتب', 'الكتب داخل التطبيق', ['books']],
        'media' => ['الصور والملفات', 'رفع الملفات والبحث فيها', ['media_center']],
        'order' => ['ترتيب المكتبة', 'ترتيب الأقسام وإخفاؤها وبطاقاتها', ['library_sections', 'library_promo']],
    ],
    'academy' => [
        'lessons' => ['الدروس', 'افتح درسًا وعدّله وانشره', ['academy:lessons', 'academy:editor']],
        'curriculum' => ['المنهج', 'المستويات والمواد', ['academy:curriculum', 'academy:builder']],
        'exams' => ['الامتحانات والأسئلة', 'الامتحانات وبنك الأسئلة', ['academy:exams', 'academy:bank']],
        'lesson_media' => ['وسائط الدروس', 'الصوت والصور وروابط الدروس', ['academy:media', 'academy:links', 'academy:storage']],
        'follow' => ['متابعة الأكاديمية', 'الأعداد والناقص والأخطاء', ['academy:overview', 'academy:center']],
    ],
    'look' => [
        'theme' => ['الثيم والألوان', 'الألوان والخط والحركة', ['app_look', 'appearance']],
        'screens' => ['ترتيب الشاشات', 'الرئيسية والمكتبة والتبويبات', ['screens']],
        'seasons' => ['المواسم ورمضان', 'مواعيد رمضان والعيد والحج وألوانها', ['season_dates', 'campaigns']],
        'settings' => ['إعدادات التطبيق', 'ما يظهر في التطبيق والقيم الافتراضية', ['app_settings', 'defaults_catalog']],
    ],
    'publish' => [
        'dates' => ['مواعيد النشر', 'التقويم والمحتوى المجدول', ['publication']],
        'notify' => ['الإشعارات', 'اكتب إشعارًا وحدد موعده', ['notifications']],
        'site' => ['الموقع', 'صفحات الموقع وسياساته', ['site']],
        'history' => ['سجل النشر', 'ارجع لنسخة سابقة', ['history']],
        'releases' => ['إصدارات التطبيق', 'النسخ المرفوعة وGoogle Play', ['releases', 'm3_release']],
    ],
    'support' => [
        'reports' => ['البلاغات والاقتراحات', 'رسائل المستخدمين وطلبات الخصوصية', ['reports']],
        'errors' => ['أخطاء التطبيق', 'ما تعطّل على هواتف المستخدمين', ['app_errors']],
        'health' => ['صحة المشروع', 'ما يعمل وما تأثر', ['ops_health']],
        'backup' => ['النسخ الاحتياطي', 'النسخ والاستعادة والتخزين', ['ops_recovery', 'cloud']],
    ],
    'advanced' => [
        'import' => ['الاستيراد', 'كل أنواع الاستيراد من باب واحد', ['import_wizard', 'import_center', 'academy:import', 'academy:drive', 'bulk_center']],
        'relations' => ['العلاقات والموضوعات', 'ما يربط المحتوى ببعضه', ['relationships', 'topics', 'graph']],
        'records' => ['فهرس المحتوى', 'كل السجلات في فهرس واحد', ['catalog', 'cms_registry', 'library_catalog']],
        'workspace' => ['مساحة التحرير', 'مقارنة نسخ المقالات', ['workspace']],
        'pilot' => ['مراجعة الدروس التجريبية', 'مفاتيح المختبرين وملاحظاتهم', ['pilot']],
        'studio' => ['استوديو التصميم', 'مسودات تصميم تقنية', ['design_studio']],
        'bin' => ['الأرشيف وسلة المحذوفات', 'استعد ما حذفته', ['recycle_bin']],
        'audit' => ['سجل التعديلات', 'من غيّر ماذا ومتى', ['audit']],
        'deploys' => ['الإصدارات والنشر', 'ما يعمل على الخادم الآن', ['ops_deploys']],
    ],
    'account' => ['account' => ['حسابي', '', ['account', 'users']]],
];

/** Sections the owner added that belong with the stories. */
const ADMIN_STORY_SERIES = ['seerah', 'companions'];

/** The built-in library section each page edits, to mark the ones hidden in the app. */
const ADMIN_LIBRARY_PAGES = [
    'names' => 'names', 'hadith_editor' => 'hadith', 'fiqh_editor' => 'fiqh', 'articles' => 'articles', 'stories' => 'stories', 'duas' => 'duas',
];

/** Links (by id) whose menu label differs from the page's own title. */
const ADMIN_NAV_LABELS = [
    'hadith_editor' => 'الحديث',
    'fiqh_editor' => 'المسائل',
    'fiqh' => 'المسائل المنشورة',
    'story_titles' => 'عناوين الحلقات',
    'library_sections' => 'ترتيب أقسام المكتبة',
    'journeys' => 'الرحلات الإيمانية',
    'media_center' => 'الصور والملفات',
    'worship_catalog' => 'النشر والزكاة والتسبيح',
    'quran_catalog' => 'المصاحف والترجمات',
    'library_catalog' => 'السلاسل والمقالات والحديث',
    'defaults_catalog' => 'القيم الافتراضية والتقويم',
    'screens' => 'ترتيب الشاشات',
    'chatgpt' => 'طلبات ChatGPT و Claude',
    'academy:overview' => 'نظرة عامة',
    'academy:import' => 'استيراد الأكاديمية',
    'academy:drive' => 'الأكاديمية من Drive',
];

/** Other names a link is found by, beside its title: what the menu called it before, and what people call it. */
const ADMIN_NAV_WORDS = [
    'media_center' => 'مركز الوسائط صور', 'screens' => 'محرر الشاشات', 'journeys' => 'مراجعة الرحلات', 'review' => 'المراجعة', 'tafsir' => 'التفسير',
    'reports' => 'الدعم والبلاغات', 'cloud' => 'نسخة احتياطية', 'ops_recovery' => 'نسخة احتياطية', 'daily' => 'أذكار الصباح والمساء', 'account' => 'كلمة المرور', 'season_dates' => 'رحلة رمضان الهلال التقويم الهجري عيد الفطر الأضحى عرفة ذو الحجة 29 30 يوم',
    'worship_catalog' => 'المسبحة', 'defaults_catalog' => 'التقويم الهجري', 'appearance' => 'ألوان',
];

/** The groups of the menu before this one, which still find what stood in them. */
const ADMIN_NAV_OLD_GROUPS = [
    'اليوم' => ['home'],
    'المراجعة والنشر' => ['review', 'chatgpt', 'journeys', 'publication', 'campaigns', 'screens', 'pilot', 'history'],
    'المكتبة' => ['names', 'hadith_editor', 'fiqh_editor', 'fiqh', 'articles', 'stories', 'story_titles', 'episode_texts', 'minbar', 'reciters', 'tafsir', 'quran_catalog', 'books'],
    'المنهج والدروس' => ['academy:overview', 'academy:builder', 'academy:curriculum', 'academy:lessons', 'academy:editor'],
    'الوسائط والروابط' => ['academy:media', 'academy:links'],
    'المتابعة والتخزين' => ['academy:center', 'academy:storage'],
    'المعرفة والعلاقات' => ['catalog', 'relationships', 'topics', 'graph'],
    'التطبيق' => ['media_center'],
    'الموقع والتواصل' => ['notifications', 'reports'],
    'النظام المراقبة' => ['ops_inbox', 'app_errors', 'ops_health', 'ops_recovery', 'ops_deploys'],
    'النظام' => ['users', 'audit', 'cloud', 'account'],
];

function adminNavHref(string $section, array $query = []): string
{
    return './?' . http_build_query(['section' => $section] + $query);
}

/**
 * The whole menu for one user.
 *
 * @param array<string, string> $sections every page the dashboard knows (key => title)
 * @param list<array> $librarySections the draft's library sections, in app order (currentSections())
 * @param callable(string): bool $canSee whether this user may open a page
 * @param array<string, string> $academyTabs the academy page's tabs (key => label)
 * @return array<string, array{label: string, icon: string, note: string, href: string, pages: array<string, array{label: string, note: string, href: string, hidden: bool, links: list<array>}>}>
 */
function adminNavigation(array $sections, array $librarySections, callable $canSee, array $academyTabs = [], string $lang = 'ar'): array
{
    $tr = static fn (string $label): string => adminTranslateLabel($label, $lang);
    $hidden = [];
    $series = $added = [];
    foreach ($librarySections as $entry) {
        if (!is_array($entry) || !is_string($entry['id'] ?? null)) continue;
        $id = $entry['id'];
        $isHidden = !($entry['visible'] ?? true);
        if (($entry['kind'] ?? '') === 'builtin') $hidden[$id] = $isHidden;
        if (($entry['kind'] ?? '') !== 'links') continue;
        $title = (string) ($entry['title']['ar'] ?? $id);
        if ($lang === 'en' && ($entry['title']['en'] ?? '') !== '') $title = (string) $entry['title']['en'];
        $link = ['id' => 'library_sections:' . $id, 'section' => 'library_sections', 'label' => $title, 'href' => adminNavHref('library_sections', ['edit' => $id]), 'words' => 'المكتبة', 'hidden' => $isHidden];
        if (in_array($id, ADMIN_STORY_SERIES, true)) $series[] = $link; else $added[$id] = $link;
    }
    $link = static function (string $id) use ($sections, $academyTabs, $hidden, $tr, $lang): array {
        [$section, $tab] = [...explode(':', $id, 2), ''];
        $title = $tab === '' ? ($sections[$section] ?? $section) : ($academyTabs[$tab] ?? $tab);
        // An older name is Arabic, so it is searched beside the Arabic title whatever the language of the menu.
        $words = trim(($lang === 'en' || isset(ADMIN_NAV_LABELS[$id]) ? $title : '') . ' ' . ($lang === 'en' ? ADMIN_NAV_LABELS[$id] ?? '' : '') . ' ' . (ADMIN_NAV_WORDS[$id] ?? ''));
        foreach (ADMIN_NAV_OLD_GROUPS as $group => $ids) if (in_array($id, $ids, true)) $words .= ' ' . $group;
        return [
            'id' => $id, 'section' => $section, 'label' => $tr(ADMIN_NAV_LABELS[$id] ?? $title), 'href' => adminNavHref($section, $tab === '' ? [] : ['tab' => $tab]),
            'words' => $words, 'hidden' => $hidden[ADMIN_LIBRARY_PAGES[$id] ?? ''] ?? false,
        ];
    };
    // An academy tab is shown only when the academy page itself exists.
    $visible = static fn (array $one): bool => isset($sections[$one['section']]) && $canSee($one['section']);

    $navigation = [];
    foreach (ADMIN_PAGES as $area => $pages) {
        $kept = [];
        foreach ($pages as $key => [$label, $note, $ids]) {
            $links = [];
            foreach ($ids as $id) array_push($links, ...($id === 'library:series' ? $series : [$link($id)]));
            $links = array_values(array_filter($links, $visible));
            if ($links !== []) $kept[$key] = ['label' => $tr($label), 'note' => $tr($note), 'links' => $links];
            if ($key === 'stories') foreach (array_filter($added, $visible) as $id => $one) $kept['added:' . $id] = ['label' => $one['label'], 'note' => $tr('قسم أضفته إلى المكتبة'), 'links' => [$one]];
        }
        if ($kept === []) continue;
        // «مخفي» stands beside a page only when everything in it is hidden in the app.
        foreach ($kept as &$page) $page += ['href' => $page['links'][0]['href'], 'hidden' => array_filter($page['links'], static fn (array $one): bool => !$one['hidden']) === []];
        unset($page);
        [$name, $icon, $about] = ADMIN_AREAS[$area];
        // An area of several pages opens on a page that names them; an area of one page opens it.
        $navigation[$area] = ['label' => $tr($name), 'icon' => $icon, 'note' => $tr($about), 'href' => count($kept) > 1 ? adminNavHref('home', ['area' => $area]) : reset($kept)['href'], 'pages' => $kept];
    }
    return $navigation;
}

/** Every link of the menu, each with the name of its page and of its area. */
function adminNavLinks(array $navigation): array
{
    $links = [];
    foreach ($navigation as $area => $entry) {
        foreach ($entry['pages'] as $key => $page) {
            foreach ($page['links'] as $i => $one) $links[] = $one + ['first' => $i === 0, 'area' => $area, 'area_label' => $entry['label'], 'page' => (string) $key, 'page_label' => $page['label']];
        }
    }
    return $links;
}

/** Where a link stands, in words: its area, then its page when that says something more. */
function adminNavPlace(array $link): string
{
    return $link['page_label'] === $link['label'] || $link['page_label'] === $link['area_label'] ? $link['area_label'] : $link['area_label'] . ' ← ' . $link['page_label'];
}

/** The id of the page being shown, in the same form as a link's id. A page that names what an area holds is «area:name». */
function adminCurrentId(string $section, array $query): string
{
    if ($section === 'academy') {
        $tab = $query['tab'] ?? 'overview';
        if ($tab === 'review') $tab = 'lessons';
        return 'academy:' . (is_string($tab) ? $tab : 'overview');
    }
    if ($section === 'library_sections' && is_string($query['edit'] ?? null) && $query['edit'] !== '') {
        return 'library_sections:' . $query['edit'];
    }
    if ($section === 'home' && is_string($query['area'] ?? null) && isset(ADMIN_AREAS[$query['area']])) return 'area:' . $query['area'];
    return $section;
}

/** The link being shown; when none has this id, the first one of its section. */
function adminCurrentLink(array $navigation, string $currentId, string $section): ?array
{
    $fallback = null;
    foreach (adminNavLinks($navigation) as $link) {
        if ($link['id'] === $currentId) return $link;
        if ($fallback === null && $link['section'] === $section) $fallback = $link;
    }
    return $fallback;
}

/** The area that holds the current page; falls back to the area of its section. */
function adminCurrentArea(array $navigation, string $currentId, string $section): ?string
{
    if (str_starts_with($currentId, 'area:') && isset($navigation[substr($currentId, 5)])) return substr($currentId, 5);
    return adminCurrentLink($navigation, $currentId, $section)['area'] ?? null;
}

/** Folds Arabic spelling variants so «الاذكار» finds «الأذكار». */
function adminSearchFold(string $text): string
{
    $text = mb_strtolower($text, 'UTF-8');
    $text = (string) preg_replace('/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $text);
    $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** Menu links whose own name, older names, page or area holds every word of the query. */
function adminSearch(array $links, string $query, int $limit = 12): array
{
    $words = array_values(array_filter(explode(' ', adminSearchFold($query)), static fn (string $w): bool => $w !== ''));
    if ($words === []) return [];
    $found = [];
    $seen = [];
    foreach ($links as $link) {
        $haystack = adminSearchFold($link['label'] . ' ' . $link['words'] . ' ' . $link['page_label'] . ' ' . $link['area_label']);
        foreach ($words as $word) {
            if (!str_contains($haystack, $word)) continue 2;
        }
        if (isset($seen[$link['href']])) continue;
        $seen[$link['href']] = true;
        // A name that begins with the word comes first, then a name that holds it. The first link of a page answers for the name of the page.
        $label = adminSearchFold($link['label']);
        $page = $link['first'] ? adminSearchFold($link['page_label']) : '';
        $found[] = [str_starts_with($label, $words[0]) || str_starts_with($page, $words[0]) ? 0 : (str_contains("{$label} {$page}", $words[0]) ? 1 : 2), count($found), $link];
    }
    usort($found, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_slice(array_column($found, 2), 0, $limit);
}

/** The colour mode chosen in the menu, kept in a cookie so the page is drawn in it without a flash. */
function adminTheme(array $cookies): string
{
    $theme = $cookies['madar_admin_theme'] ?? '';
    return in_array($theme, ['light', 'dark'], true) ? $theme : '';
}

/** M2 bilingual shell language: Arabic RTL by default, English LTR when chosen. */
function adminLanguage(array $cookies, array $query = []): string
{
    $requested = is_string($query['lang'] ?? null) ? $query['lang'] : '';
    if (in_array($requested, ['ar','en'], true)) return $requested;
    return ($cookies['madar_admin_lang'] ?? '') === 'en' ? 'en' : 'ar';
}

const ADMIN_SHELL_EN = [
    'منبر الجمعة' => 'Friday sermons',
    'الرئيسية' => 'Home', 'المراجعة' => 'Review', 'الأذكار والأدعية' => 'Adhkar & Duas',
    'المكتبة' => 'Library', 'الرحلات الإيمانية' => 'Faith Journeys', 'الأكاديمية' => 'Academy',
    'المعرفة' => 'Knowledge', 'الاستيراد' => 'Import', 'التطبيق' => 'App', 'النظام' => 'System',
    'اليوم' => 'Today', 'المراجعة والنشر' => 'Review & publishing', 'المعرفة والعلاقات' => 'Knowledge & relationships',
    'المنهج والدروس' => 'Curriculum & lessons', 'الامتحانات' => 'Exams', 'الوسائط والروابط' => 'Media & links',
    'المتابعة والتخزين' => 'Tracking & storage',
    'قائمة المراجعة' => 'Review queue', 'معالج الاستيراد' => 'Import wizard', 'أذكار اليوم' => 'Today adhkar',
    'دعاء اليوم' => 'Dua of the day', 'فضائل الذكر' => 'Merits of dhikr', 'حصن المسلم' => 'Hisn al-Muslim',
    'الأدعية القرآنية' => 'Quranic duas', 'قصص الأنبياء' => 'Prophet stories', 'سجل النشر' => 'Publication history',
    'الفقه المقارن' => 'Comparative Fiqh', 'إدارة الفقه المقارن' => 'Fiqh admin', 'موسوعة الحديث النبوي' => 'Hadith encyclopedia',
    'المقالات' => 'Articles', 'أسماء الله الحسنى' => 'Names of Allah', 'القراء' => 'Reciters',
    'الثيم والألوان' => 'Theme & colors', 'أقسام المكتبة' => 'Library sections', 'إصدارات التطبيق' => 'App releases',
    'إعدادات التطبيق' => 'App settings', 'محتوى الويدجت' => 'Widget content', 'بطاقات المكتبة' => 'Library cards',
    'عناوين القصص' => 'Story titles', 'نصوص الحلقات' => 'Episode texts', 'مجموعات الأذكار' => 'Adhkar groups',
    'البلاغات والاقتراحات' => 'Reports & feedback', 'الدعم والبلاغات' => 'Support and reports', 'الإشعارات' => 'Notifications', 'ChatGPT و Claude' => 'ChatGPT & Claude',
    'المستخدمون' => 'Users', 'سجل التعديلات' => 'Audit log', 'حسابي' => 'My account', 'التخزين السحابي' => 'Cloud storage',
    'كتالوج المحتوى' => 'Content catalog', 'مدير العلاقات' => 'Relationship manager', 'الموضوعات والتصنيف' => 'Topics & taxonomy',
    'مستكشف الشبكة المعرفية' => 'Knowledge graph explorer', 'مركز الاستيراد' => 'Import center', 'إدارة التفاسير' => 'Tafsir admin',
    'ختمة التفسير' => 'Tafsir Journey', 'مراجعة الرحلات' => 'Journeys review', 'ترتيب أقسام المكتبة' => 'Library section order',
    'المسائل المنشورة' => 'Published issues', 'عناوين الحلقات' => 'Episode titles', 'طلبات ChatGPT و Claude' => 'ChatGPT & Claude requests',
    'الأكاديمية من Drive' => 'Academy from Drive', 'استيراد الأكاديمية' => 'Academy import',
    'الحديث' => 'Hadith', 'الأقسام' => 'Sections', 'خروج' => 'Log out', 'الموقع' => 'Website',
    'فاتح' => 'Light', 'داكن' => 'Dark', 'تلقائي' => 'Auto', 'قسم جديد' => 'New section',
    'انتقل إلى المحتوى' => 'Skip to content', 'المالك' => 'Owner', 'مراجع علمي' => 'Scholarly reviewer', 'محرر' => 'Editor',
    'استوديو التصميم' => 'Design Studio', 'مساحة التحرير' => 'Editing workspace', 'العمليات الجماعية' => 'Bulk operations',
    'الأرشيف وسلة المحذوفات' => 'Archive & recycle bin', 'سجل المحتوى الموحد' => 'Unified content registry',
    'المكتبة: السلاسل والمقالات والحديث' => 'Library: series, articles & Hadith provider',
    'منشئ المناهج' => 'Curriculum builder', 'مركز الوسائط' => 'Media center', 'مواعيد النشر' => 'Scheduled publication', 'المواسم والحملات' => 'Seasons and campaigns', 'محرر الشاشات' => 'Screen editor', 'شكل التطبيق' => 'App look', 'الموقع والتواصل' => 'Website & contact',
    'القرآن: المصاحف والقراء والترجمات والخدمة' => 'Quran: editions, reciters, translations & service',
    'الإعدادات الافتراضية والتقويم' => 'Defaults & calendar',
    'مكتبة الكتب' => 'Books', 'المراقبة' => 'Monitoring', 'صحة المشروع' => 'Project health', 'النسخ والاستعادة' => 'Backups and restore', 'الإصدارات والنشر' => 'Releases and deployments', 'صندوق المتابعة' => 'Inbox', 'أخطاء التطبيق' => 'App errors',
    'الأذكار والأدعية والحصن والأسماء والزكاة' => 'Adhkar, duas, Hisn, Names & zakat',
    // The seven areas, their pages, and what each one holds.
    'المحتوى' => 'Content', 'النشر والتواصل' => 'Publishing & contact', 'الدعم والمتابعة' => 'Support & follow-up', 'أدوات متقدمة' => 'Advanced tools',
    'كل ما يقرؤه المستخدم أو يسمعه.' => 'Everything a user reads or hears.', 'الدروس والمنهج والامتحانات.' => 'Lessons, curriculum and exams.',
    'الألوان والشاشات وما يظهر للمستخدم.' => 'Colors, screens and what a user sees.', 'متى يصل المحتوى للناس، وكيف تكلّمهم.' => 'When content reaches people, and how you talk to them.',
    'رسائل المستخدمين وحالة المشروع.' => 'Messages from users and the state of the project.', 'أدوات تقنية لا تحتاجها كل يوم.' => 'Technical tools you do not need every day.',
    'أذكار اليوم وترتيبها، والأدعية، والحصن' => 'Daily adhkar and their order, duas and Hisn', 'الكتب والأبواب والأحاديث' => 'Books, chapters and hadiths', 'المسائل وأقسامها ومراجعها' => 'Issues, their sections and references',
    'المقالات وتصنيفاتها' => 'Articles and their categories', 'القصص والسيرة' => 'Stories & Seerah', 'الأنبياء والسيرة والصحابة' => 'Prophets, Seerah and Companions', 'الأسماء ومعانيها' => 'The names and their meanings',
    'الخطب ومصادرها' => 'Sermons and their sources', 'القرآن' => 'Quran', 'القراء والتفاسير والمصاحف' => 'Reciters, tafsirs and editions', 'رمضان والقرآن وقصص الأطفال' => 'Ramadan, Quran and children’s stories',
    'الكتب داخل التطبيق' => 'Books inside the app', 'الصور والملفات' => 'Pictures & files', 'رفع الملفات والبحث فيها' => 'Upload files and search them', 'ترتيب المكتبة' => 'Library order',
    'ترتيب الأقسام وإخفاؤها وبطاقاتها' => 'Order, hide and card the sections', 'قسم أضفته إلى المكتبة' => 'A section you added to the library',
    'الدروس' => 'Lessons', 'افتح درسًا وعدّله وانشره' => 'Open, edit and publish a lesson', 'المنهج' => 'Curriculum', 'المستويات والمواد' => 'Levels and subjects', 'الامتحانات والأسئلة' => 'Exams & questions',
    'الامتحانات وبنك الأسئلة' => 'Exams and the question bank', 'وسائط الدروس' => 'Lesson media', 'الصوت والصور وروابط الدروس' => 'Audio, pictures and lesson links', 'متابعة الأكاديمية' => 'Academy follow-up',
    'الأعداد والناقص والأخطاء' => 'Numbers, what is missing and errors',
    'الألوان والخط والحركة' => 'Colors, type and motion', 'ترتيب الشاشات' => 'Screen order', 'الرئيسية والمكتبة والتبويبات' => 'Home, library and tabs', 'المواسم ورمضان' => 'Seasons & Ramadan', 'مواعيد رمضان والعيد والحج وألوانها' => 'Ramadan, Eid and Hajj: days and colors', 'مواعيد رمضان والعيد' => 'Ramadan & Eid days', 'رمضان والعيد والحج' => 'Ramadan, Eid and Hajj',
    'ما يظهر في التطبيق والقيم الافتراضية' => 'What shows in the app, and default values', 'التقويم والمحتوى المجدول' => 'Calendar and scheduled content', 'اكتب إشعارًا وحدد موعده' => 'Write a notification and set its time',
    'صفحات الموقع وسياساته' => 'Website pages and policies', 'ارجع لنسخة سابقة' => 'Go back to an earlier version', 'النسخ المرفوعة وGoogle Play' => 'Uploaded builds and Google Play', 'إصدار وتكوين Google Play' => 'Google Play release & configuration',
    'رسائل المستخدمين وطلبات الخصوصية' => 'User messages and privacy requests', 'ما تعطّل على هواتف المستخدمين' => 'What failed on users’ phones', 'ما يعمل وما تأثر' => 'What works and what is affected',
    'النسخ الاحتياطي' => 'Backups', 'النسخ والاستعادة والتخزين' => 'Copies, restore and storage', 'كل أنواع الاستيراد من باب واحد' => 'Every kind of import in one place', 'العلاقات والموضوعات' => 'Relationships & topics',
    'ما يربط المحتوى ببعضه' => 'What ties content together', 'فهرس المحتوى' => 'Content index', 'كل السجلات في فهرس واحد' => 'Every record in one index', 'مقارنة نسخ المقالات' => 'Compare versions of articles',
    'مراجعة الدروس التجريبية' => 'Trial lessons review', 'مفاتيح المختبرين وملاحظاتهم' => 'Tester keys and notes', 'مسودات تصميم تقنية' => 'Technical design drafts', 'استعد ما حذفته' => 'Bring back what you deleted',
    'من غيّر ماذا ومتى' => 'Who changed what, and when', 'ما يعمل على الخادم الآن' => 'What runs on the server now',
    'نظرة عامة' => 'Overview', 'شجرة المنهج' => 'Curriculum tree', 'الدروس والنشر' => 'Lessons & publishing', 'محرر الدروس' => 'Lesson editor', 'بنك الأسئلة' => 'Question bank', 'الوسائط' => 'Media', 'الروابط' => 'Links',
    'إدارة التخزين' => 'Storage', 'مركز المتابعة' => 'Follow-up center', 'المسائل' => 'Issues', 'النشر والزكاة والتسبيح' => 'Publishing, zakat & tasbeeh', 'المصاحف والترجمات' => 'Editions & translations', 'السلاسل والمقالات والحديث' => 'Series, articles & hadith', 'القيم الافتراضية والتقويم' => 'Defaults & calendar',
];

function adminTranslateLabel(string $label, string $lang): string
{
    if ($lang !== 'en') return $label;
    return ADMIN_SHELL_EN[$label] ?? $label;
}
