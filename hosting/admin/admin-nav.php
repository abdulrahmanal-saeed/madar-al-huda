<?php
declare(strict_types=1);

/*
 * The admin menu: eleven areas on a fixed rail, each with a short menu of its
 * own pages. Every page the dashboard has stays reachable from here, and each
 * library section (built-in or added from «ترتيب أقسام المكتبة») gets its own
 * direct link in «المكتبة», in the order the app shows them.
 *
 * A link is ['id', 'section', 'label', 'href', 'children', 'hidden', 'extra'].
 * Its id is the section, or section:tab / section:item for a page inside one,
 * and it is what decides which link and area are current.
 */

const ADMIN_AREAS = [
    'home' => ['الرئيسية', 'M4 11 12 4l8 7v9h-5v-6H9v6H4z'],
    'review' => ['المراجعة', 'M5 5h14v14H5zM8 12l3 3 5-6'],
    'adhkar' => ['الأذكار والأدعية', 'M12 21s-7-4.6-9.3-9A5.5 5.5 0 0 1 12 6.5 5.5 5.5 0 0 1 21.3 12C19 16.4 12 21 12 21z'],
    'library' => ['المكتبة', 'M4 4h7a3 3 0 0 1 3 3v13a3 3 0 0 0-3-3H4zM20 4h-7a3 3 0 0 0-3 3v13a3 3 0 0 1 3-3h7z'],
    'journeys' => ['الرحلات الإيمانية', 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 4l3 7 7 3-7 3-3 7-3-7-7-3 7-3z'],
    'academy' => ['الأكاديمية', 'M3 9l9-5 9 5-9 5zM7 11v5c3 2 7 2 10 0v-5'],
    'knowledge' => ['المعرفة', 'M8 7l8 1M7 8l2 8M12 17l5-7M6 3.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM18 5.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM10 15.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5z'],
    'import' => ['الاستيراد', 'M12 4v11M7 10l5 5 5-5M5 20h14'],
    'app' => ['التطبيق', 'M9 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zM11 18h2'],
    'website' => ['الموقع والتواصل', 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18'],
    'system' => ['النظام', 'M12 9a3 3 0 1 1 0 6 3 3 0 0 1 0-6zM12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1'],
];

/** Built-in library sections of the app and the admin page that edits each. «radio» has no content to edit. */
const ADMIN_LIBRARY_PAGES = [
    'names' => 'names', 'hadith' => 'hadith_editor', 'fiqh' => 'fiqh_editor',
    'articles' => 'articles', 'stories' => 'stories',
];

const ADMIN_ACADEMY_GROUPS = [
    'المنهج والدروس' => ['overview', 'builder', 'curriculum', 'lessons', 'editor'],
    'الامتحانات' => ['exams', 'bank'],
    'الوسائط والروابط' => ['media', 'links'],
    'المتابعة والتخزين' => ['center', 'storage'],
];

/** Links (by id) whose menu label differs from the page's own title. */
const ADMIN_NAV_LABELS = [
    'library_sections' => 'ترتيب أقسام المكتبة',
    'fiqh' => 'المسائل المنشورة',
    'story_titles' => 'عناوين الحلقات',
    'chatgpt' => 'طلبات ChatGPT و Claude',
    'account' => 'حسابي',
    'academy:import' => 'استيراد الأكاديمية',
    'academy:drive' => 'الأكاديمية من Drive',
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
 * @return array<string, array{label: string, icon: string, href: string, groups: array<string, list<array>>}>
 */
function adminNavigation(array $sections, array $librarySections, callable $canSee, array $academyTabs = [], string $lang = 'ar'): array
{
    $tr = static fn (string $label): string => adminTranslateLabel($label, $lang);
    $link = static function (string $section, string $id = '', array $query = [], ?string $label = null) use ($sections, $tr): array {
        $id = $id === '' ? $section : $id;
        return [
            'id' => $id, 'section' => $section,
            'label' => $tr($label ?? ADMIN_NAV_LABELS[$id] ?? $sections[$section] ?? $section),
            'href' => adminNavHref($section, $query), 'children' => [], 'hidden' => false, 'extra' => false,
        ];
    };
    $page = static fn (string $section, ?string $label = null): array => $link($section, '', [], $label);
    $tab = static fn (string $key) => $link('academy', 'academy:' . $key, ['tab' => $key], ADMIN_NAV_LABELS['academy:' . $key] ?? $academyTabs[$key] ?? $key);

    // «المكتبة»: one link per section, as the app orders them.
    $library = [];
        foreach ($librarySections as $entry) {
        if (!is_array($entry) || !is_string($entry['id'] ?? null)) continue;
        $id = $entry['id'];
        if (($entry['kind'] ?? '') === 'builtin') {
            if (!isset(ADMIN_LIBRARY_PAGES[$id])) continue;
            $item = $page(ADMIN_LIBRARY_PAGES[$id], BUILTIN_SECTIONS[$id] ?? null);
            if ($id === 'stories') $item['children'] = [$page('story_titles'), $page('episode_texts')];
            if ($id === 'fiqh') $item['children'] = [$page('fiqh')];
        } elseif (($entry['kind'] ?? '') === 'links') {
            $customTitle = $lang === 'en' ? (string) ($entry['title']['en'] ?? $entry['title']['ar'] ?? $id) : (string) ($entry['title']['ar'] ?? $id);
            $item = $link('library_sections', 'library_sections:' . $id, ['edit' => $id], $customTitle);
        } else {
            continue;
        }
        $item['hidden'] = !($entry['visible'] ?? true);
        $library[] = $item;
    }
    // Pages that edit library content but are not one of the app's library tiles.
    foreach (['minbar', 'reciters', 'tafsir'] as $section) $library[] = $page($section);
    // Library management pages live with the library content.
    $library[] = $page('library_sections');
    $library[] = $page('library_promo');
    // M4: the owner-only catalogue pages (series, articles and the Hadith provider; Quran resources).
    $library[] = $page('library_catalog');
    $library[] = $page('quran_catalog');
    if (getenv('MADAR_M7') === '1') $library[] = $page('books');
    $add = $link('library_sections', 'library_sections:new', [], '+ قسم جديد');
    $add['extra'] = true;
    $library[] = $add;

    $journeysHub = $link('journeys', 'journeys:home', [], 'الرحلات الإيمانية');

    $areas = [
        'home' => ['اليوم' => [$page('home')]],
        'review' => ['المراجعة والنشر' => [$page('review'), $page('chatgpt'), $page('journeys'), $page('publication'), $page('campaigns'), $page('screens'), $page('pilot'), $page('history')]],
        'adhkar' => ['الأذكار والأدعية' => [$page('daily'), $page('adhkar_groups'), $page('daily_duas'), $page('merits'), $page('hisn'), $page('duas'), $page('worship_catalog'), $page('widget_content')]],
        'library' => ['المكتبة' => $library],
        'journeys' => ['الرحلات الإيمانية' => [$journeysHub, $page('tafsir_journey')]],
        'academy' => array_map(static fn (array $keys): array => array_map($tab, $keys), ADMIN_ACADEMY_GROUPS),
        'knowledge' => ['المعرفة والعلاقات' => [$page('catalog'), $page('relationships'), $page('topics'), $page('graph')]],
        'import' => ['الاستيراد' => [$page('import_wizard'), $page('import_center'), $tab('import'), $tab('drive')]],
        'app' => ['التطبيق' => [$page('app_look'), $page('appearance'), $page('media_center'), $page('app_settings'), $page('defaults_catalog'), $page('releases')]],
        'website' => ['الموقع والتواصل' => [$page('site'), $page('notifications'), ...(getenv('MADAR_M6') === '1' ? [$page('reports')] : [])]],
        'system' => [...(getenv('MADAR_M7') === '1' ? ['المراقبة' => [$page('ops_inbox'), $page('app_errors'), $page('ops_health'), $page('ops_recovery'), $page('ops_deploys')]] : []), 'النظام' => [...(getenv('MADAR_M6') === '1' ? [] : [$page('reports')]), $page('users'), $page('audit'), $page('cloud'), $page('account')]],
    ];
    if (function_exists('m2Enabled') && m2Enabled()) {
        $areas['review']['المراجعة والنشر'][] = $page('workspace');
        $areas['review']['المراجعة والنشر'][] = $page('recycle_bin');
        $areas['knowledge']['المعرفة والعلاقات'][] = $page('cms_registry');
        $areas['import']['الاستيراد'][] = $page('bulk_center');
        $areas['app']['التطبيق'][] = $page('design_studio');
    }

    $visible = static function (array $item) use ($sections, $canSee): bool {
        return isset($sections[$item['section']]) && $canSee($item['section']);
    };
    $navigation = [];
    foreach ($areas as $area => $groups) {
        $kept = [];
        foreach ($groups as $label => $items) {
            $items = array_values(array_filter($items, $visible));
            foreach ($items as &$item) $item['children'] = array_values(array_filter($item['children'], $visible));
            unset($item);
            // An academy tab is shown only when the academy page itself exists.
            if ($items !== [] && array_filter($items, static fn (array $i): bool => !$i['extra']) !== []) $kept[$tr($label)] = $items;
        }
        if ($kept === []) continue;
        $first = array_values($kept)[0][0];
        $navigation[$area] = ['label' => $tr(ADMIN_AREAS[$area][0]), 'icon' => ADMIN_AREAS[$area][1], 'href' => $first['href'], 'groups' => $kept];
    }
    return $navigation;
}

/** Every link of the menu, children included, each with the label of its area. */
function adminNavLinks(array $navigation): array
{
    $links = [];
    foreach ($navigation as $area => $entry) {
        foreach ($entry['groups'] as $group => $items) {
            foreach ($items as $item) {
                foreach ([$item, ...$item['children']] as $one) {
                    if ($one['extra']) continue;
                    $links[] = $one + ['area' => $area, 'area_label' => $entry['label'], 'group' => $group];
                }
            }
        }
    }
    return $links;
}

/** The id of the page being shown, in the same form as a link's id. */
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
    return $section;
}

/** The area that holds the current page; falls back to the area of its section. */
function adminCurrentArea(array $navigation, string $currentId, string $section): ?string
{
    $fallback = null;
    foreach (adminNavLinks($navigation) as $link) {
        if ($link['id'] === $currentId) return $link['area'];
        if ($fallback === null && $link['section'] === $section) $fallback = $link['area'];
    }
    return $fallback;
}

/** Folds Arabic spelling variants so «الاذكار» finds «الأذكار». */
function adminSearchFold(string $text): string
{
    $text = mb_strtolower($text, 'UTF-8');
    $text = (string) preg_replace('/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $text);
    $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** Menu links whose page, group or area name holds every word of the query. */
function adminSearch(array $links, string $query, int $limit = 12): array
{
    $words = array_values(array_filter(explode(' ', adminSearchFold($query)), static fn (string $w): bool => $w !== ''));
    if ($words === []) return [];
    $found = [];
    $seen = [];
    foreach ($links as $link) {
        $haystack = adminSearchFold($link['label'] . ' ' . $link['group'] . ' ' . $link['area_label']);
        foreach ($words as $word) {
            if (!str_contains($haystack, $word)) continue 2;
        }
        if (isset($seen[$link['href']])) continue;
        $seen[$link['href']] = true;
        // Matches in the page's own name come first.
        $found[] = [str_contains(adminSearchFold($link['label']), $words[0]) ? 0 : 1, count($found), $link];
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
];

function adminTranslateLabel(string $label, string $lang): string
{
    if ($lang !== 'en') return $label;
    return ADMIN_SHELL_EN[$label] ?? $label;
}
