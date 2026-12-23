<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/m4-targets.php';
if (is_file(__DIR__ . '/site-engine.php')) require_once __DIR__ . '/site-engine.php';
else { require_once __DIR__ . '/../public-web/src/bootstrap.php'; require_once __DIR__ . '/../public-web/src/Renderer.php'; }

require_once __DIR__ . '/site-identity.php';

use Madar\PublicWeb\{Engine, Registry, Renderer, Seo, Shared, Site, Store};

/*
 * M6: the website the owner edits. A record (the home page, the menus…) has one draft and any number of published versions. Publishing writes one file
 * that the website reads (Site.php); the website never opens a draft. Nothing here changes what readers have except siteConfirm and siteSwitch, each
 * from its own previewed confirmation.
 */

const SITE_DOMAIN = 'site';
const SITE_RENDERER = 'site-page/1';
const SITE_PREVIEW_TTL = 900;
const SITE_MAX_BLOCKS = 24;
const SITE_MAX_ITEMS = 24;
const SITE_MAX_BUTTONS = 3;
/** What each kind of section holds. `text` limits are characters for each language. */
const SITE_BLOCKS = [
    'hero' => ['name' => ['واجهة كبيرة', 'Large opening'], 'fields' => ['eyebrow' => 60, 'title' => 120, 'text' => 600], 'image' => true, 'buttons' => true, 'needs' => ['title']],
    'text' => ['name' => ['نص', 'Text'], 'fields' => ['title' => 120, 'text' => 8000], 'image' => false, 'buttons' => true, 'needs' => ['text']],
    'image' => ['name' => ['صورة', 'Picture'], 'fields' => ['title' => 120, 'text' => 300], 'image' => true, 'buttons' => false, 'needs' => ['image']],
    'cards' => ['name' => ['بطاقات', 'Cards'], 'fields' => ['title' => 120, 'text' => 600], 'items' => ['title' => 100, 'text' => 600, 'image' => true, 'target' => true], 'needs' => ['items']],
    'features' => ['name' => ['مميزات', 'Features'], 'fields' => ['title' => 120, 'text' => 600], 'items' => ['title' => 100, 'text' => 600], 'needs' => ['items']],
    'faq' => ['name' => ['أسئلة وأجوبة', 'Questions and answers'], 'fields' => ['title' => 120, 'text' => 600], 'items' => ['title' => 200, 'text' => 2000], 'needs' => ['items']],
    'buttons' => ['name' => ['دعوة وزر', 'Call and button'], 'fields' => ['title' => 120, 'text' => 600], 'buttons' => true, 'needs' => ['title', 'buttons']],
    'shared' => ['name' => ['من محتوى التطبيق', 'From the app’s content'], 'fields' => ['title' => 120], 'needs' => ['title']],
];
const SITE_SHARED = ['library-cards' => ['بطاقات المكتبة التي صنعتها', 'The library cards you made'], 'announcement' => ['إعلان الرئيسية', 'The Home announcement']];
const SITE_MENUS = ['header' => ['قائمة أعلى الصفحة', 'Top menu'], 'footer' => ['قائمة أسفل الصفحة', 'Bottom menu']];
const SITE_FIXED_NAMES = ['/privacy/' => ['سياسة الخصوصية', 'Privacy policy'], '/download/' => ['تحميل التطبيق', 'Get the app']];
/** The app's screens as the website calls them: one list, used by menus, buttons and cards alike. A menu may show another name, for itself only. */
const SITE_ROUTE_NAMES = [
    '/home' => ['افتح التطبيق في المتصفح', 'Open the web app'], '/quran' => ['القرآن الكريم', 'Quran'], '/quran/read' => ['قراءة المصحف', 'Read the Quran'], '/quran/recitations' => ['التلاوات', 'Recitations'],
    '/quran/tafsir' => ['التفسير', 'Tafsir'], '/quran/tafsir-journey' => ['ختمة التفسير', 'Tafsir journey'], '/worship' => ['العبادات', 'Worship'], '/worship/prayer-times' => ['مواقيت الصلاة', 'Prayer times'], '/worship/prayer-times/month' => ['مواقيت الشهر', 'Monthly prayer times'], '/worship/travel' => ['صلاة المسافر', 'Prayer while travelling'],
    '/worship/qibla' => ['القبلة', 'Qibla'], '/worship/adhkar' => ['الأذكار', 'Adhkar'], '/worship/adhkar/morning' => ['أذكار الصباح', 'Morning adhkar'], '/worship/adhkar/listen' => ['الأذكار المسموعة', 'Listen to adhkar'],
    '/worship/adhkar/quran-duas' => ['أدعية من القرآن', 'Quranic supplications'], '/worship/daily-reading' => ['وردك اليومي', 'Daily reading'], '/worship/ramadan' => ['رمضان', 'Ramadan'], '/worship/tasbih' => ['المسبحة', 'Tasbih'],
    '/worship/cairo-radio' => ['إذاعة القرآن الكريم', 'Quran radio'], '/academy' => ['الأكاديمية', 'Academy'], '/library' => ['المكتبة', 'Library'], '/library/hadith' => ['الحديث', 'Hadith'], '/library/fiqh' => ['الفقه المقارن', 'Comparative fiqh'],
    '/library/articles' => ['المقالات', 'Articles'], '/library/names' => ['أسماء الله الحسنى', 'Names of Allah'], '/library/lessons' => ['الدروس', 'Lessons'], '/library/prophet-stories' => ['قصص الأنبياء', 'Stories of the prophets'],
    '/journeys' => ['الرحلات الإيمانية', 'Faith journeys'], '/search' => ['البحث', 'Search'], '/memorize' => ['الحفظ', 'Memorise'], '/zakat' => ['حاسبة الزكاة', 'Zakat calculator'], '/settings/feedback' => ['أرسل ملاحظة', 'Send feedback'],
];

function siteEnabled(): bool { return getenv('MADAR_M6') === '1'; }

function siteEngineVersion(): string { return defined('Madar\PublicWeb\ENGINE_VERSION') ? constant('Madar\PublicWeb\ENGINE_VERSION') : Engine::version(__DIR__ . '/../public-web'); }

function siteTables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS site_records(id TEXT PRIMARY KEY, kind TEXT NOT NULL, revision INTEGER NOT NULL, draft TEXT NOT NULL, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS site_versions(id INTEGER PRIMARY KEY AUTOINCREMENT, record TEXT NOT NULL, body TEXT NOT NULL, sha TEXT NOT NULL, revision INTEGER NOT NULL, actor TEXT NOT NULL, created_at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS site_versions_record ON site_versions(record, id)');
    $db->exec('CREATE TABLE IF NOT EXISTS site_live(record TEXT PRIMARY KEY, version INTEGER NOT NULL, first_at INTEGER NOT NULL, at INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS site_views(token_hash TEXT PRIMARY KEY, actor TEXT NOT NULL, body TEXT NOT NULL, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL)');
}

function siteActor(array $user): string
{
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException('صلاحيتك لا تسمح بهذا الإجراء.');
    return 'user:' . (int) $user['id'];
}

// ---- The records ---------------------------------------------------------------------------------------------------------------------------

/** The first draft of a record: a proposal the owner reads and changes. Readers see nothing of it before it is published. */
function siteStart(string $id): array
{
    $t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
    $none = $t('', '');
    if ($id === 'menus') {
        $item = static fn (string $target, array $label = ['ar' => '', 'en' => ''], string $style = 'link'): array => ['id' => 'm-' . substr(hash('sha256', $target . $label['ar']), 0, 8), 'target' => $target, 'label' => $label, 'style' => $style, 'hidden' => false];
        return ['header' => [$item('app:/quran'), $item('app:/worship/prayer-times'), $item('app:/academy'), $item('app:/library'), $item('app:/home', $t('افتح من المتصفح', 'Open in the browser'), 'button')],
            'footer' => [$item('site:/download/'), $item('app:/settings/feedback'), $item('site:/privacy/')]];
    }
    if ($id === 'identity') return SITE_IDENTITY_START;
    $card = static fn (string $target, string $ar, string $en): array => ['id' => 'i-' . substr(hash('sha256', $target), 0, 8), 'title' => $t(...SITE_ROUTE_NAMES[$target]), 'text' => $t($ar, $en), 'image' => null, 'alt' => ['ar' => '', 'en' => ''], 'target' => 'app:' . $target];
    return ['slug' => '', 'locales' => ['ar', 'en'], 'share' => null, 'title' => $t('مدار الهدى', 'Madar Al-Huda'),
        'description' => $t('مدار الهدى منصة إسلامية مجانية بلا إعلانات لقراءة القرآن والاستماع إليه، ومتابعة الأذكار ومواقيت الصلاة.', 'Madar Al-Huda is a free, ad-free Islamic platform for reading and listening to the Quran, finding adhkar, and checking prayer times.'),
        'blocks' => [
            ['id' => 'start', 'type' => 'hero', 'hidden' => false, 'eyebrow' => $t('مجاني وبلا إعلانات', 'Free, with no ads'), 'title' => $t('القرآن والذكر في يومك', 'Quran and remembrance in your day'),
                'text' => $t('اقرأ القرآن واستمع إليه، تابع مواقيت الصلاة، واجعل لك وردًا من الأذكار والأدعية.', 'Read the Quran and listen to it, follow prayer times, and keep a daily share of adhkar and supplications.'), 'image' => null, 'alt' => $none,
                'buttons' => [['label' => $t('افتح من المتصفح', 'Open in the browser'), 'target' => 'app:/home'], ['label' => $t('تطبيق أندرويد', 'Android app'), 'target' => 'site:/download/']]],
            ['id' => 'inside', 'type' => 'cards', 'hidden' => false, 'title' => $t('ماذا تجد هنا', 'What you will find'), 'text' => $none, 'items' => [
                $card('/quran', 'اقرأ بالرسم العثماني أو من مصحف التجويد، وتابع الآية مع التلاوات المتزامنة.', 'Read in the Uthmani script or the Tajweed Mushaf, and follow each verse with synced recitations.'),
                $card('/worship/prayer-times', 'المواقيت حسب مدينتك، واتجاه القبلة، وصوت الأذان الذي تختاره.', 'Times for your city, the Qibla direction, and the adhan you choose.'),
                $card('/worship/adhkar', 'أذكار بعدّاد، وأدعية مسموعة، وأدعية من القرآن مرتبة حسب الموضوع.', 'Adhkar with a counter, recorded supplications, and Quranic supplications by topic.'),
                $card('/academy', 'دروس مرتبة في مستويات، مع اختبارات قصيرة ومتابعة لما أتممته.', 'Lessons in levels, with short quizzes and a record of what you finished.'),
                $card('/library', 'السيرة وقصص الأنبياء والحديث والفقه والمقالات.', 'The Seerah, stories of the prophets, Hadith, fiqh and articles.'),
                $card('/zakat', 'قدّر زكاة المال والذهب والتجارة.', 'Estimate zakat on money, gold and trade.')]],
            ['id' => 'news', 'type' => 'shared', 'hidden' => false, 'title' => $t('جديد التطبيق', 'New in the app'), 'source' => 'library-cards', 'limit' => 6],
        ]];
}

function siteKind(string $id): string
{
    return ['home' => 'page', 'menus' => 'menus', 'identity' => 'identity'][$id] ?? throw new InvalidArgumentException(m2L('هذا الجزء من الموقع غير موجود.', 'There is no such part of the website.'));
}

/** @return array{id: string, kind: string, revision: int, draft: array, updated_at: ?int, updated_by: ?string} revision 0: only the proposal exists */
function siteRecord(PDO $db, string $id): array
{
    $kind = siteKind($id);
    $q = $db->prepare('SELECT * FROM site_records WHERE id = ?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return ['id' => $id, 'kind' => $kind, 'revision' => 0, 'draft' => siteStart($id), 'updated_at' => null, 'updated_by' => null];
    return ['id' => $id, 'kind' => $kind, 'revision' => (int) $row['revision'], 'draft' => json_decode((string) $row['draft'], true, 32, JSON_THROW_ON_ERROR), 'updated_at' => (int) $row['updated_at'], 'updated_by' => (string) $row['updated_by']];
}

/** @return array<string, array{version: int, body: array, first_at: int, at: int}> what readers have, by record */
function siteLive(PDO $db): array
{
    $out = [];
    foreach ($db->query('SELECT l.record, l.version, l.first_at, l.at, v.body FROM site_live l JOIN site_versions v ON v.id = l.version ORDER BY l.record')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['record']] = ['version' => (int) $r['version'], 'body' => json_decode((string) $r['body'], true, 32, JSON_THROW_ON_ERROR), 'first_at' => (int) $r['first_at'], 'at' => (int) $r['at']];
    }
    return $out;
}

/** @return list<array> newest first */
function siteVersions(PDO $db, string $id, int $limit = 30): array
{
    $q = $db->prepare('SELECT id, sha, revision, actor, created_at FROM site_versions WHERE record = ? ORDER BY id DESC LIMIT ' . $limit);
    $q->execute([$id]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

// ---- Shape ---------------------------------------------------------------------------------------------------------------------------------

/** One text in both languages: plain, trimmed and within its limit. An empty language is allowed in a draft. */
function siteText(mixed $v, int $max, string $label): array
{
    $out = [];
    foreach (['ar', 'en'] as $l) {
        $text = is_array($v) ? ($v[$l] ?? '') : '';
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) throw new InvalidArgumentException(m2L('نص غير صالح: ', 'Invalid text: ') . $label);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $text) === 1) throw new InvalidArgumentException(m2L('في النص رموز غير مقروءة: ', 'The text holds unreadable characters: ') . $label);
        if (mb_strlen($text) > $max) throw new InvalidArgumentException(m2L("النص أطول من {$max} حرفًا: ", "Longer than {$max} characters: ") . $label);
        $out[$l] = $text;
    }
    return $out;
}

function siteImage(mixed $v): ?array
{
    if ($v === null) return null;
    if (!is_array($v) || preg_match('#^/uploads/m3/m-[a-f0-9]{32}\.(?:png|jpg|webp)$#D', (string) ($v['path'] ?? '')) !== 1 || preg_match('/^[a-f0-9]{64}$/D', (string) ($v['sha256'] ?? '')) !== 1
        || !is_int($v['width'] ?? null) || !is_int($v['height'] ?? null) || $v['width'] < 1 || $v['height'] < 1) throw new InvalidArgumentException(m2L('اختر الصورة من مركز الوسائط.', 'Choose the picture from the media centre.'));
    return ['path' => $v['path'], 'sha256' => $v['sha256'], 'width' => $v['width'], 'height' => $v['height']];
}

/** A destination is a screen of the app, a page of the site, or a full https address. Nothing else is a link. */
function siteTarget(PDO $db, mixed $v): string
{
    if (!is_string($v) || $v === '') return '';
    if (str_starts_with($v, 'app:') && m3IsKnownRoute(substr($v, 4), m3RouteRegistry($db))) return $v;
    if (str_starts_with($v, 'site:') && in_array(substr($v, 5), Site::FIXED, true)) return $v;
    if (preg_match('/^page:([a-z][a-z0-9-]{0,40})$/D', $v) === 1) return $v;
    if (strlen($v) <= 500 && Madar\PublicWeb\SourceLink::fromHttps('link', $v) !== null) return $v;
    throw new InvalidArgumentException(m2L('الرابط لا يفتح شاشة في التطبيق ولا صفحة في الموقع، وليس عنوان https كاملًا: ', 'This link opens no screen of the app and no page of the site, and is not a full https address: ') . mb_strimwidth($v, 0, 80, '…'));
}

/** The document as it is stored: known fields only, every text checked. Completeness is asked at publication (siteProblems), so that a draft may wait half-written. */
function siteShape(PDO $db, string $kind, array $doc): array
{
    $key = static function (mixed $v, string $prefix, array &$seen): string {
        $id = is_string($v) && preg_match('/^[a-z][a-z0-9-]{0,23}$/D', $v) === 1 ? $v : $prefix . '-' . bin2hex(random_bytes(4));
        if (isset($seen[$id])) $id = $prefix . '-' . bin2hex(random_bytes(4));
        $seen[$id] = true;
        return $id;
    };
    if ($kind === 'identity') return siteIdentityShape($doc);
    $seen = [];
    if ($kind === 'menus') {
        $out = [];
        foreach (SITE_MENUS as $menu => $name) {
            $rows = is_array($doc[$menu] ?? null) ? array_values($doc[$menu]) : [];
            if (count($rows) > ($menu === 'header' ? 8 : 16)) throw new InvalidArgumentException(m2L('القائمة طويلة. الحد 8 روابط أعلى الصفحة و16 أسفلها.', 'The menu is too long: 8 links at the top, 16 at the bottom.'));
            $out[$menu] = [];
            foreach ($rows as $r) {
                $target = siteTarget($db, $r['target'] ?? '');
                if ($target === '') throw new InvalidArgumentException(m2L('اختر وجهة لكل رابط في القائمة.', 'Choose where each menu link leads.'));
                $out[$menu][] = ['id' => $key($r['id'] ?? null, 'm', $seen), 'target' => $target, 'label' => siteText($r['label'] ?? null, 40, m2L('اسم الرابط', 'Link name')), 'style' => ($r['style'] ?? '') === 'button' ? 'button' : 'link', 'hidden' => ($r['hidden'] ?? false) === true];
            }
        }
        return $out;
    }
    $blocks = is_array($doc['blocks'] ?? null) ? array_values($doc['blocks']) : [];
    if (count($blocks) > SITE_MAX_BLOCKS) throw new InvalidArgumentException(m2L('الصفحة فيها أكثر من ' . SITE_MAX_BLOCKS . ' قسمًا.', 'The page has more than ' . SITE_MAX_BLOCKS . ' sections.'));
    $locales = array_values(array_intersect(['ar', 'en'], is_array($doc['locales'] ?? null) ? $doc['locales'] : ['ar', 'en']));
    $out = ['slug' => (string) ($doc['slug'] ?? ''), 'locales' => $locales, 'title' => siteText($doc['title'] ?? null, 80, m2L('عنوان الصفحة', 'Page title')), 'description' => siteText($doc['description'] ?? null, 300, m2L('وصف الصفحة', 'Page description')), 'share' => siteMade($doc['share'] ?? null, ['share']), 'blocks' => []];
    foreach ($blocks as $b) {
        $rule = SITE_BLOCKS[$b['type'] ?? ''] ?? throw new InvalidArgumentException(m2L('نوع القسم غير معروف.', 'Unknown kind of section.'));
        $one = ['id' => $key($b['id'] ?? null, 's', $seen), 'type' => $b['type'], 'hidden' => ($b['hidden'] ?? false) === true];
        foreach ($rule['fields'] as $field => $max) $one[$field] = siteText($b[$field] ?? null, $max, m2L(...$rule['name']));
        if ($rule['image'] ?? false) $one += ['image' => siteImage($b['image'] ?? null), 'alt' => siteText($b['alt'] ?? null, 200, m2L('وصف الصورة', 'Picture description'))];
        if ($rule['buttons'] ?? false) {
            $one['buttons'] = [];
            foreach (array_slice(array_values(is_array($b['buttons'] ?? null) ? $b['buttons'] : []), 0, SITE_MAX_BUTTONS) as $r) {
                $row = ['label' => siteText($r['label'] ?? null, 40, m2L('نص الزر', 'Button text')), 'target' => siteTarget($db, $r['target'] ?? '')];
                if ($row['target'] !== '' || implode('', $row['label']) !== '') $one['buttons'][] = $row;
            }
        }
        if (isset($rule['items'])) {
            $rows = array_values(is_array($b['items'] ?? null) ? $b['items'] : []);
            if (count($rows) > SITE_MAX_ITEMS) throw new InvalidArgumentException(m2L('القسم فيه أكثر من ' . SITE_MAX_ITEMS . ' عنصرًا.', 'The section has more than ' . SITE_MAX_ITEMS . ' items.'));
            $one['items'] = [];
            $inside = [];
            foreach ($rows as $r) {
                $item = ['id' => $key($r['id'] ?? null, 'i', $inside), 'title' => siteText($r['title'] ?? null, $rule['items']['title'], m2L('عنوان العنصر', 'Item title')), 'text' => siteText($r['text'] ?? null, $rule['items']['text'], m2L('نص العنصر', 'Item text'))];
                if ($rule['items']['image'] ?? false) $item += ['image' => siteImage($r['image'] ?? null), 'alt' => siteText($r['alt'] ?? null, 200, m2L('وصف الصورة', 'Picture description'))];
                if ($rule['items']['target'] ?? false) $item['target'] = siteTarget($db, $r['target'] ?? '');
                $one['items'][] = $item;
            }
        }
        if ($b['type'] === 'shared') {
            if (!isset(SITE_SHARED[$b['source'] ?? ''])) throw new InvalidArgumentException(m2L('اختر ما يُعرض من التطبيق.', 'Choose what to show from the app.'));
            $one += ['source' => $b['source'], 'limit' => max(1, min(12, (int) ($b['limit'] ?? 6)))];
        }
        $out['blocks'][] = $one;
    }
    return $out;
}

// ---- Editing the draft ---------------------------------------------------------------------------------------------------------------------

/** Changes a draft and nothing else. [$revision] is the draft the owner was looking at: another change since then refuses this one. */
function siteEdit(PDO $db, array $user, string $id, int $revision, callable $work): array
{
    $actor = siteActor($user);
    return locked($db, static function () use ($db, $actor, $id, $revision, $work): array {
        $now = siteRecord($db, $id);
        if ($now['revision'] !== $revision) throw new InvalidArgumentException(m2L('تغيّرت المسودة منذ فتحت الصفحة، في تبويب آخر أو من شخص آخر. راجعها ثم أعد الحفظ.', 'The draft changed since you opened this page, in another tab or by someone else. Look again, then save.'));
        $doc = siteShape($db, $now['kind'], $work($now['draft']));
        $db->prepare('INSERT INTO site_records(id, kind, revision, draft, updated_at, updated_by) VALUES(?, ?, 1, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET revision = site_records.revision + 1, draft = excluded.draft, updated_at = excluded.updated_at, updated_by = excluded.updated_by')
            ->execute([$id, $now['kind'], m4PreviewCanonical($doc), time(), $actor]);
        return siteRecord($db, $id);
    });
}

/** @param callable(array): ?array $change null removes the section */
function siteBlockChange(array $doc, string $block, callable $change): array
{
    foreach ($doc['blocks'] as $i => $b) if ($b['id'] === $block) {
        $new = $change($b);
        if ($new === null) array_splice($doc['blocks'], $i, 1); else $doc['blocks'][$i] = $new;
        return $doc;
    }
    throw new InvalidArgumentException(m2L('القسم لم يعد في الصفحة.', 'The section is no longer in the page.'));
}

function siteBlockNew(string $type): array
{
    $rule = SITE_BLOCKS[$type] ?? throw new InvalidArgumentException(m2L('اختر نوع القسم.', 'Choose the kind of section.'));
    $new = ['id' => 's-' . bin2hex(random_bytes(4)), 'type' => $type, 'hidden' => false];
    if ($type === 'shared') $new += ['source' => 'library-cards', 'limit' => 6];
    return $new + ['title' => ['ar' => '', 'en' => ''], 'items' => isset($rule['items']) ? [] : null];
}

function siteMove(array $list, string $id, int $by): array
{
    $list = array_values($list);
    foreach ($list as $i => $row) if ($row['id'] === $id) {
        $to = max(0, min(count($list) - 1, $i + $by));
        array_splice($list, $i, 1);
        array_splice($list, $to, 0, [$row]);
        return $list;
    }
    throw new InvalidArgumentException(m2L('العنصر لم يعد في القائمة.', 'The item is no longer in the list.'));
}

/** Puts a published version back in the draft. Readers keep what they have until it is published again. */
function siteRestore(PDO $db, array $user, string $id, int $revision, int $version): array
{
    $q = $db->prepare('SELECT body FROM site_versions WHERE id = ? AND record = ?');
    $q->execute([$version, $id]);
    $body = $q->fetchColumn();
    if ($body === false) throw new InvalidArgumentException(m2L('النسخة غير موجودة.', 'There is no such version.'));
    return siteEdit($db, $user, $id, $revision, static fn (): array => json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR));
}

// ---- What the website reads -----------------------------------------------------------------------------------------------------------------

/** The name of a destination, from its own source. */
function siteTargetName(string $target, array $pages): array
{
    if (str_starts_with($target, 'app:')) return ($n = SITE_ROUTE_NAMES[substr($target, 4)] ?? null) === null ? ['ar' => '', 'en' => ''] : ['ar' => $n[0], 'en' => $n[1]];
    if (str_starts_with($target, 'site:')) return ['ar' => SITE_FIXED_NAMES[substr($target, 5)][0], 'en' => SITE_FIXED_NAMES[substr($target, 5)][1]];
    if (str_starts_with($target, 'page:')) return $pages[substr($target, 5)]['title'] ?? ['ar' => '', 'en' => ''];
    return ['ar' => '', 'en' => ''];
}

/** The projection: published bodies, minus everything hidden. [$change] puts one record's document in place of the published one, for a preview or a publication. */
function siteProjection(PDO $db, array $change = [], ?int $now = null): array
{
    $now ??= time();
    $live = siteLive($db);
    foreach ($change as $id => $doc) {
        if ($doc === null) unset($live[$id]);
        else $live[$id] = ['version' => 0, 'body' => $doc, 'first_at' => $live[$id]['first_at'] ?? $now, 'at' => $now];
    }
    $shown = static fn (array $rows): array => array_values(array_map(static fn (array $r): array => array_diff_key($r, ['hidden' => 1]), array_filter($rows, static fn (array $r): bool => !($r['hidden'] ?? false))));
    $pages = [];
    foreach ($live as $id => $r) if (siteKind($id) === 'page') {
        $pages[$id] = ['slug' => $r['body']['slug'], 'locales' => $r['body']['locales'], 'title' => $r['body']['title'], 'description' => $r['body']['description'], 'share' => $r['body']['share']['made']['share'] ?? null, 'blocks' => $shown($r['body']['blocks']), 'publishedAt' => $r['first_at'], 'modifiedAt' => $r['at']];
    }
    $menus = [];
    foreach (isset($live['menus']) ? SITE_MENUS : [] as $menu => $_) {
        $menus[$menu] = array_map(static function (array $item) use ($pages): array {
            $name = siteTargetName($item['target'], $pages);
            foreach (['ar', 'en'] as $l) if ($item['label'][$l] === '') $item['label'][$l] = $name[$l];
            return array_diff_key($item, ['id' => 1]);
        }, $shown($live['menus']['body'][$menu]));
    }
    return ['schema' => Site::SCHEMA, 'pages' => $pages, 'menus' => $menus] + (isset($live['identity']) ? ['identity' => siteIdentityShown($live['identity']['body'])] : []);
}

function siteFolder(): string { return storage() . '/site'; }

/** Puts the projection in place of the old one in a single step. The old one stays beside it, for the site to fall back on. */
function siteWrite(array $projection): void
{
    $folder = siteFolder();
    if (!is_dir($folder) && !@mkdir($folder, 0700) && !is_dir($folder)) throw new RuntimeException('Website storage is unavailable');
    if (is_link($folder)) throw new RuntimeException('Website storage is invalid');
    $body = json_encode($projection, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $file = json_encode(['sha256' => hash('sha256', $body), 'body' => $body], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    // The app's first page asks for this file before it looks for an identity (root.htaccess). It comes before the identity and leaves after it.
    $flag = siteIdentityFile();
    $has = isset($projection['identity']);
    if ($has && (is_link($flag) || (!is_file($flag) && (@file_put_contents($flag, '') === false || !@chmod($flag, 0644))))) throw new RuntimeException('The identity file was not written');
    $temp = $folder . '/next-' . bin2hex(random_bytes(6));
    try {
        if (@file_put_contents($temp, $file, LOCK_EX) !== strlen($file) || Store::open($temp) === null) throw new RuntimeException('The website file was not written');
        if (Store::open("$folder/live.json") !== null) {
            // Copied, not moved: a visit at this moment still finds the live file.
            $keep = $temp . '-old';
            if (!@copy("$folder/live.json", $keep) || !@rename($keep, "$folder/previous.json")) throw new RuntimeException('The previous website file was not kept');
        }
        if (!@rename($temp, "$folder/live.json")) throw new RuntimeException('The website file was not replaced');
        if (!$has && is_file($flag)) @unlink($flag);
    } finally {
        foreach ([$temp, $temp . '-old'] as $f) if (is_file($f)) @unlink($f);
    }
}

/** What the website's file holds now, or null. */
function siteServed(): ?array { return Store::open(siteFolder() . '/live.json'); }

/** Whether the file readers get is the one these records say. The times of a page are part of it, so any other edit shows too. */
function siteServedRight(PDO $db): bool
{
    $served = siteServed();
    $live = siteLive($db);
    // Nothing published yet, or everything withdrawn.
    if ($served === null) return $live === [];
    return hash_equals(hash('sha256', m4PreviewCanonical(siteProjection($db))), hash('sha256', m4PreviewCanonical($served)));
}

// ---- Drawing a page ------------------------------------------------------------------------------------------------------------------------

function siteShared(PDO $db): Shared { return new Shared(static fn (): PDO => $db); }

/** The very HTML the website would answer with, or null when there is no such page. */
function siteHtml(PDO $db, array $projection, string $path): ?string
{
    if (!isset($projection['pages']['home'])) $projection['pages']['home'] = ['slug' => ''] + array_diff_key(siteStart('home'), ['slug' => 1]) + ['publishedAt' => 0, 'modifiedAt' => 0];
    $site = new Site($projection, siteShared($db), siteEngineVersion());
    $registry = new Registry();
    $site->register($registry);
    $seo = new Seo($registry);
    $page = $seo->resolve($path);
    return $page === null ? null : (new Renderer($seo, $site))->page($page);
}

// ---- Publishing ----------------------------------------------------------------------------------------------------------------------------

/** Every picture of a document that readers get. @return list<array{0: array, 1: array}> the picture and its description */
function sitePictures(array $doc): array
{
    $out = [];
    foreach (['logoLight', 'logoDark', 'icon', 'share'] as $k) foreach ($doc[$k]['made'] ?? [] as $image) $out[] = [$image, ['ar' => '', 'en' => '']];
    foreach ($doc['blocks'] ?? [] as $b) foreach ([$b, ...($b['items'] ?? [])] as $r) if (is_array($r['image'] ?? null)) $out[] = [$r['image'], $r['alt'] ?? ['ar' => '', 'en' => '']];
    return $out;
}

function sitePictureThere(array $image): bool { $file = ROOT . $image['path']; return is_file($file) && !is_link($file) && hash_equals($image['sha256'], (string) hash_file('sha256', $file)); }

/** Why this document may not go to readers yet. */
function siteProblems(PDO $db, string $id, array $doc): array
{
    $why = [];
    if (siteKind($id) === 'identity') {
        foreach (sitePictures($doc) as [$image]) if (!sitePictureThere($image)) $why[] = m2L('صورة ناقصة أو تغيّرت: ', 'A picture is missing or changed: ') . basename($image['path']);
        return [...array_values(array_unique($why)), ...($why === [] ? siteIdentityProblems($doc) : [])];
    }
    $live = siteLive($db);
    $pages = siteProjection($db, siteKind($id) === 'page' ? [$id => $doc] : [])['pages'];
    $langs = ['ar' => m2L('العربية', 'Arabic'), 'en' => m2L('الإنجليزية', 'English')];
    $locales = siteKind($id) === 'page' ? $doc['locales'] : ['ar', 'en'];
    if ($locales === []) $why[] = m2L('اختر لغة واحدة على الأقل للصفحة.', 'Choose at least one language for the page.');
    if ($id === 'home' && count($locales) < 2) $why[] = m2L('الرئيسية تُنشر باللغتين معًا.', 'Home is published in both languages together.');
    $missing = static function (array $text, string $what) use (&$why, $locales, $langs): void {
        foreach ($locales as $l) if ($text[$l] === '') $why[] = m2L("ناقص بلغة {$langs[$l]}: ", "Missing in {$langs[$l]}: ") . $what;
    };
    $partial = static function (array $text, string $what) use ($missing, $locales): void { if (implode('', array_intersect_key($text, array_flip($locales))) !== '') $missing($text, $what); };
    $leads = static function (string $target, string $what) use (&$why, $pages, $locales): void {
        if (!str_starts_with($target, 'page:')) return;
        $page = $pages[substr($target, 5)] ?? null;
        if ($page === null) $why[] = m2L('رابط لصفحة غير منشورة: ', 'A link to a page that is not published: ') . $what;
        elseif (array_diff($locales, $page['locales']) !== []) $why[] = m2L('رابط لصفحة ليست بكل لغات هذه الصفحة: ', 'A link to a page that lacks one of these languages: ') . $what;
    };
    if (siteKind($id) === 'menus') {
        foreach (SITE_MENUS as $menu => $name) foreach ($doc[$menu] as $item) {
            if ($item['hidden']) continue;
            $label = siteTargetName($item['target'], $pages);
            foreach (['ar', 'en'] as $l) if ($item['label'][$l] !== '') $label[$l] = $item['label'][$l];
            $missing($label, m2L(...$name) . ' — ' . $item['target']);
            $leads($item['target'], m2L(...$name));
        }
        return array_values(array_unique($why));
    }
    $missing($doc['title'], m2L('عنوان الصفحة', 'page title'));
    $missing($doc['description'], m2L('وصف الصفحة', 'page description'));
    $shown = array_filter($doc['blocks'], static fn (array $b): bool => !$b['hidden']);
    if ($shown === []) $why[] = m2L('الصفحة بلا أقسام ظاهرة.', 'The page shows no sections.');
    foreach ($shown as $b) {
        $rule = SITE_BLOCKS[$b['type']];
        $name = m2L(...$rule['name']) . ($b['title']['ar'] === '' ? '' : ' «' . mb_strimwidth(m2L($b['title']['ar'], $b['title']['en'] ?: $b['title']['ar']), 0, 40, '…') . '»');
        foreach (array_keys($rule['fields']) as $f) in_array($f, $rule['needs'], true) ? $missing($b[$f], $name) : $partial($b[$f], $name);
        if (in_array('image', $rule['needs'], true) && $b['image'] === null) $why[] = m2L('اختر الصورة: ', 'Choose the picture: ') . $name;
        foreach (['items' => m2L('أضف عنصرًا واحدًا على الأقل: ', 'Add at least one item: '), 'buttons' => m2L('أضف زرًا: ', 'Add a button: ')] as $list => $say) if (in_array($list, $rule['needs'], true) && $b[$list] === []) $why[] = $say . $name;
        foreach ($b['buttons'] ?? [] as $r) { $missing($r['label'], m2L('زر في ', 'a button in ') . $name); if ($r['target'] === '') $why[] = m2L('زر بلا وجهة: ', 'A button leads nowhere: ') . $name; $leads($r['target'], $name); }
        foreach ($b['items'] ?? [] as $r) { $missing($r['title'], m2L('عنصر في ', 'an item in ') . $name); $b['type'] === 'faq' ? $missing($r['text'], m2L('جواب في ', 'an answer in ') . $name) : $partial($r['text'], m2L('عنصر في ', 'an item in ') . $name); $leads($r['target'] ?? '', $name); }
    }
    foreach (sitePictures(['blocks' => $shown] + $doc) as [$image, $alt]) {
        if (!sitePictureThere($image)) $why[] = m2L('صورة ناقصة أو تغيّرت: ', 'A picture is missing or changed: ') . basename($image['path']);
        $partial($alt, m2L('وصف الصورة', 'picture description'));
    }
    return array_values(array_unique($why));
}

/** Differences the owner reads before confirming, in words. @return list<array{what: string, before: string, after: string}> */
function siteDiff(?array $before, ?array $after): array
{
    $flat = static function (?array $doc): array {
        $out = [];
        $walk = static function (mixed $v, string $path) use (&$walk, &$out): void {
            if (is_array($v)) {
                if (isset($v['path'], $v['sha256'])) { $out[$path] = basename($v['path']); return; }
                foreach ($v as $k => $c) $walk($c, ($path === '' ? '' : $path . ' › ') . (is_int($k) && is_array($c) && isset($c['id']) ? $c['id'] : $k));
                return;
            }
            if ($v !== '' && $v !== null && $v !== false) $out[$path] = $v === true ? '✓' : (string) $v;
        };
        if ($doc !== null) $walk($doc, '');
        return array_filter($out, static fn (string $k): bool => !str_ends_with($k, '› id'), ARRAY_FILTER_USE_KEY);
    };
    [$a, $b] = [$flat($before), $flat($after)];
    $order = static fn (?array $doc): string => implode(' ← ', array_map(static fn (array $x): string => (string) $x['id'], [...($doc['blocks'] ?? []), ...($doc['header'] ?? []), ...($doc['footer'] ?? [])]));
    $out = [];
    if ($before !== null && $after !== null && $order($before) !== $order($after)) $out[] = ['what' => m2L('الترتيب', 'Order'), 'before' => $order($before), 'after' => $order($after)];
    foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $k) if (($a[$k] ?? null) !== ($b[$k] ?? null)) $out[] = ['what' => $k, 'before' => $a[$k] ?? '', 'after' => $b[$k] ?? ''];
    return $out;
}

/** Everything one publication depends on. Computed for the preview, and again inside the transaction that publishes. */
function sitePlan(PDO $db, string $id, string $mode = 'publish'): array
{
    if (!siteEnabled()) throw new InvalidArgumentException(m2L('تحرير الموقع غير مفعّل على هذا الخادم.', 'Website editing is not turned on on this server.'));
    if (!in_array($mode, ['publish', 'withdraw'], true)) throw new InvalidArgumentException('Unknown mode');
    $record = siteRecord($db, $id);
    $live = siteLive($db);
    $before = $live[$id]['body'] ?? null;
    $after = $mode === 'withdraw' ? null : $record['draft'];
    $problems = $mode === 'publish' ? siteProblems($db, $id, $after) : [];
    if ($mode === 'withdraw' && $before === null) $problems[] = m2L('هذا الجزء غير منشور.', 'This part is not published.');
    if ($mode === 'withdraw' && $id === 'home') $problems[] = m2L('الرئيسية لا تُسحب. أوقف الموقع كله، أو انشر نسخة سابقة.', 'Home cannot be withdrawn. Turn the website off, or publish an earlier version.');
    if ($mode === 'publish' && $before !== null && m4PreviewCanonical($before) === m4PreviewCanonical($after)) $problems[] = m2L('المسودة مثل المنشور تمامًا.', 'The draft is the same as what readers have.');
    if (!in_array($id, ['home', 'identity'], true) && !isset($live['home'])) $problems[] = m2L('انشر الرئيسية أولًا.', 'Publish Home first.');
    $public = ROOT . '/madar-public';
    if (is_dir($public) && !hash_equals(Engine::version($public), siteEngineVersion())) $problems[] = m2L('كود الموقع المنشور ليس بنفس نسخة لوحة التحكم، فالمعاينة قد تختلف عن الحقيقة. أكمل نشر الكود أولًا.', 'The website’s code is not the same version as the dashboard’s, so the preview could differ from the truth. Finish deploying first.');
    $now = siteProjection($db);
    $times = static function (array $p): array { foreach ($p['pages'] as &$page) unset($page['publishedAt'], $page['modifiedAt']); return $p; };
    $projection = siteProjection($db, [$id => $after]);
    $parts = ['revision' => ['record' => $id, 'mode' => $mode, 'revision' => $record['revision'], 'body' => hash('sha256', m4PreviewCanonical($after))], 'assets' => array_map(static fn (array $p): string => $p[0]['sha256'], $after === null ? [] : sitePictures($after)),
        'dependencies' => ['screens' => hash('sha256', implode("\n", array_keys(m3RouteRegistry($db)))), 'names' => hash('sha256', m4PreviewCanonical([SITE_ROUTE_NAMES, SITE_FIXED_NAMES])), 'app' => $record['kind'] === 'identity' ? hash('sha256', m4PreviewCanonical(siteAppFiles())) : null], 'liveBase' => $live === [] ? 'none' : hash('sha256', m4PreviewCanonical($times($now))),
        'renderer' => ['id' => SITE_RENDERER, 'engine' => siteEngineVersion(), 'visualChange' => $mode === 'publish'], 'audience' => ['target' => 'website', 'locales' => $after['locales'] ?? ['ar', 'en']], 'schedule' => null];
    return ['id' => $id, 'mode' => $mode, 'record' => $record, 'before' => $before, 'after' => $after, 'problems' => array_values(array_unique($problems)), 'projection' => $projection, 'now' => $now, 'parts' => $parts, 'diff' => siteDiff($before, $after)];
}

/** The page in front of a publication. @return array the plan, its verdict, its confirmation and the private links that draw it */
function sitePreview(PDO $db, array $user, string $id, string $mode = 'publish', ?int $now = null): array
{
    $actor = siteActor($user);
    $plan = sitePlan($db, $id, $mode);
    $verdict = m4PreviewVerdict($db, $actor, SITE_DOMAIN, $id, $mode, $plan['parts'], $now);
    $issued = $plan['problems'] === [] && $verdict['allowed'] ? m4PreviewIssue($db, $actor, SITE_DOMAIN, $id, $mode, $plan['parts'], $now) : null;
    return $plan + ['publication' => $verdict, 'confirmation' => $issued, 'views' => ['after' => siteViewOpen($db, $actor, $plan['projection'], $now), 'before' => $plan['before'] === null ? null : siteViewOpen($db, $actor, $plan['now'], $now)]];
}

/** Publishes, or withdraws, exactly what the confirmation describes. */
function siteConfirm(PDO $db, array $user, string $id, string $mode, string $token, ?int $now = null): array
{
    $actor = siteActor($user);
    $now ??= time();
    return locked($db, static function () use ($db, $actor, $id, $mode, $token, $now): array {
        $plan = sitePlan($db, $id, $mode);
        if ($plan['problems'] !== []) throw new InvalidArgumentException(implode(' ', $plan['problems']));
        m4PreviewConsume($db, $actor, $token, SITE_DOMAIN, $id, $mode, $plan['parts'], $now);
        if ($mode === 'withdraw') $db->prepare('DELETE FROM site_live WHERE record = ?')->execute([$id]);
        else {
            $body = m4PreviewCanonical($plan['after']);
            if ($plan['record']['revision'] === 0) $db->prepare('INSERT INTO site_records(id, kind, revision, draft, updated_at, updated_by) VALUES(?, ?, 1, ?, ?, ?)')->execute([$id, $plan['record']['kind'], $body, $now, $actor]);
            $db->prepare('INSERT INTO site_versions(record, body, sha, revision, actor, created_at) VALUES(?, ?, ?, ?, ?, ?)')->execute([$id, $body, hash('sha256', $body), $plan['record']['revision'], $actor, $now]);
            $db->prepare('INSERT INTO site_live(record, version, first_at, at) VALUES(?, ?, ?, ?) ON CONFLICT(record) DO UPDATE SET version = excluded.version, at = excluded.at')->execute([$id, (int) $db->lastInsertId(), $now, $now]);
        }
        // Last, so that a refused write takes the records back with it.
        siteWrite(siteProjection($db));
        return $plan;
    });
}

// ---- Looking at a draft --------------------------------------------------------------------------------------------------------------------

/** A private address for one projection: this owner, signed in, for a quarter of an hour. */
function siteViewOpen(PDO $db, string $actor, array $projection, ?int $now = null): string
{
    $now ??= time();
    $db->prepare('DELETE FROM site_views WHERE expires_at < CAST(? AS INTEGER)')->execute([$now]);
    $token = bin2hex(random_bytes(24));
    $db->prepare('INSERT INTO site_views(token_hash, actor, body, created_at, expires_at) VALUES(?, ?, ?, ?, ?)')->execute([hash('sha256', $token), $actor, json_encode($projection, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $now, $now + SITE_PREVIEW_TTL]);
    return $token;
}

/** The page behind a private address: the website's own HTML with its links kept inside the preview. */
function siteViewHtml(PDO $db, array $user, string $token, string $path, ?int $now = null, bool $dark = false): ?string
{
    $q = $db->prepare('SELECT body FROM site_views WHERE token_hash = ? AND actor = ? AND expires_at >= CAST(? AS INTEGER)');
    $q->execute([hash('sha256', $token), siteActor($user), $now ?? time()]);
    $body = $q->fetchColumn();
    if ($body === false) return null;
    $projection = json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
    if ($path === '/home') return siteLoaderHtml($projection['identity'] ?? null, $dark);
    $html = siteHtml($db, $projection, $path);
    if ($html === null) return null;
    $html = preg_replace('/<meta name="robots" content="[^"]*">/', '<meta name="robots" content="noindex,nofollow">', $html, 1);
    return preg_replace_callback('#<a([^>]*) href="(/(?:ar|en)/(?:[a-z0-9_-]+/)*)"#', static fn (array $m): string => '<a' . $m[1] . ' href="' . htmlspecialchars('./?site_view=' . $token . '&path=' . rawurlencode($m[2]), ENT_QUOTES) . '"', $html);
}

function siteServeView(PDO $db, array $user, string $token, string $path, bool $dark = false): never
{
    $html = siteEnabled() && preg_match('/^[a-f0-9]{48}$/D', $token) === 1 ? siteViewHtml($db, $user, $token, $path, null, $dark) : null;
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: text/html; charset=utf-8');
    // The app's first page carries its styles and its base inside it. Nothing runs in either.
    $own = $path === '/home' ? "style-src 'self' 'unsafe-inline'; base-uri 'self'" : "style-src 'self'; base-uri 'none'";
    header("Content-Security-Policy: default-src 'none'; $own; img-src 'self'; font-src 'self'; frame-ancestors 'self'; form-action 'none'");
    header('X-Frame-Options: SAMEORIGIN');
    http_response_code($html === null ? 404 : 200);
    echo $html ?? '<!doctype html><meta charset="utf-8"><title>404</title><p>' . htmlspecialchars(m2L('انتهت هذه المعاينة أو الصفحة غير موجودة فيها.', 'This preview has ended, or the page is not in it.')) . '</p>';
    exit;
}

// ---- The switch ----------------------------------------------------------------------------------------------------------------------------

function siteSwitchFile(): string { return ROOT . '/.madar-site-on'; }
function siteIsOn(): bool { return is_file(siteSwitchFile()) && !is_link(siteSwitchFile()); }

function siteSwitchPlan(PDO $db, bool $on): array
{
    if (!siteEnabled()) throw new InvalidArgumentException(m2L('تحرير الموقع غير مفعّل على هذا الخادم.', 'Website editing is not turned on on this server.'));
    $problems = [];
    if ($on === siteIsOn()) $problems[] = $on ? m2L('الموقع يعمل بالفعل.', 'The website is already on.') : m2L('الموقع متوقف بالفعل.', 'The website is already off.');
    if ($on && !isset(siteLive($db)['home'], siteLive($db)['menus'])) $problems[] = m2L('انشر الرئيسية والقوائم أولًا.', 'Publish Home and the menus first.');
    if ($on && !siteServedRight($db)) $problems[] = m2L('ملف الموقع لا يطابق المنشور. اضغط «أعد كتابة ملف الموقع».', 'The website’s file does not match what was published. Use “Write the website’s file again”.');
    if ($on && (!is_file(ROOT . '/madar-public/index.php') || !hash_equals(Engine::version(ROOT . '/madar-public'), siteEngineVersion()))) $problems[] = m2L('كود الموقع غير موجود على الخادم أو بنسخة مختلفة. انشر الكود أولًا.', 'The website’s code is not on the server, or is another version. Deploy it first.');
    $parts = ['revision' => ['switch' => $on], 'assets' => null, 'dependencies' => null, 'liveBase' => hash('sha256', m4PreviewCanonical([siteIsOn(), siteServed()])), 'renderer' => ['id' => SITE_RENDERER, 'engine' => siteEngineVersion(), 'visualChange' => $on], 'audience' => ['target' => 'website', 'locales' => ['ar', 'en']], 'schedule' => null];
    return ['on' => $on, 'problems' => $problems, 'parts' => $parts, 'mode' => $on ? 'publish' : 'withdraw'];
}

function siteSwitchPreview(PDO $db, array $user, bool $on): array
{
    $actor = siteActor($user);
    $plan = siteSwitchPlan($db, $on);
    $verdict = m4PreviewVerdict($db, $actor, SITE_DOMAIN, 'switch', $plan['mode'], $plan['parts']);
    return $plan + ['publication' => $verdict, 'confirmation' => $plan['problems'] === [] && $verdict['allowed'] ? m4PreviewIssue($db, $actor, SITE_DOMAIN, 'switch', $plan['mode'], $plan['parts']) : null,
        'view' => isset(siteLive($db)['home']) ? siteViewOpen($db, $actor, siteProjection($db)) : null];
}

/** Turns the public pages on, or gives every address back to the app. One empty file; nothing published is touched. */
function siteSwitch(PDO $db, array $user, bool $on, string $token): void
{
    $actor = siteActor($user);
    locked($db, static function () use ($db, $actor, $on, $token): void {
        $plan = siteSwitchPlan($db, $on);
        if ($plan['problems'] !== []) throw new InvalidArgumentException(implode(' ', $plan['problems']));
        m4PreviewConsume($db, $actor, $token, SITE_DOMAIN, 'switch', $plan['mode'], $plan['parts']);
        $file = siteSwitchFile();
        if (is_link($file)) throw new RuntimeException('The switch is a link');
        if ($on ? (@file_put_contents($file, '') === false || !@chmod($file, 0644)) : !@unlink($file)) throw new RuntimeException('The switch was not changed');
        clearstatcache(true, $file);
    });
}

// ---- The media centre ----------------------------------------------------------------------------------------------------------------------

/** The files the website names, so that none of them can be held or removed while a page needs it. */
function siteMediaRefs(PDO $db): array
{
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'site_records'")->fetchColumn() === false) return [];
    $refs = [];
    $read = static function (string $json, string $state, string $id): array {
        $label = 'الموقع: ' . (['home' => 'الرئيسية', 'identity' => 'الهوية'][$id] ?? $id);
        return mediaUniqueRefs(mediaDocumentRefs(json_decode($json, true, 32, JSON_THROW_ON_ERROR), $state, static fn (array $p): array => ['site', $label, 'section=site&record=' . rawurlencode($id)]));
    };
    foreach ($db->query('SELECT id, draft FROM site_records')->fetchAll(PDO::FETCH_ASSOC) as $r) $refs = [...$refs, ...$read((string) $r['draft'], 'draft', $r['id'])];
    foreach ($db->query('SELECT v.record, v.body, l.version IS NOT NULL AS live FROM site_versions v LEFT JOIN site_live l ON l.version = v.id')->fetchAll(PDO::FETCH_ASSOC) as $r) $refs = [...$refs, ...$read((string) $r['body'], $r['live'] ? 'published' : 'retained', $r['record'])];
    return $refs;
}
