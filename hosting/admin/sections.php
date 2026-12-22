<?php
declare(strict_types=1);
require_once __DIR__ . '/bulk.php';
require_once __DIR__ . '/library-catalog.php';

/*
 * Library sections managed from the dashboard: order, visibility, and new
 * sections made of titled links (for example a series of tafsir videos).
 * Stored in the draft under "appearance.sections" and published with it.
 */

/** Built-in library entries; they can be hidden or moved, never deleted. */
const BUILTIN_SECTIONS = [
    'duas' => 'الأدعية القرآنية',
    'names' => 'أسماء الله الحسنى',
    'hadith' => 'الحديث',
    'fiqh' => 'الفقه المقارن',
    'articles' => 'المقالات',
    'stories' => 'قصص الأنبياء',
    'radio' => 'إذاعة القرآن من القاهرة',
];

const MAX_CUSTOM_SECTIONS = 20;
const MAX_SECTION_ITEMS = 200;

function defaultSections(): array
{
    return array_map(
        static fn (string $id): array => ['id' => $id, 'kind' => 'builtin', 'visible' => true],
        array_keys(BUILTIN_SECTIONS),
    );
}

/** The draft's sections, with any built-in entry missing from it appended. */
function currentSections(array $draft): array
{
    $sections = $draft['appearance']['sections'] ?? null;
    if (!is_array($sections)) {
        return defaultSections();
    }
    // A built-in entry the dashboard no longer knows (the old lessons book) is dropped.
    $sections = array_values(array_filter(
        $sections,
        static fn (mixed $s): bool => !is_array($s) || ($s['kind'] ?? null) !== 'builtin' || array_key_exists((string) ($s['id'] ?? ''), BUILTIN_SECTIONS),
    ));
    $present = array_column($sections, 'id');
    foreach (array_keys(BUILTIN_SECTIONS) as $id) {
        if (!in_array($id, $present, true)) {
            $sections[] = ['id' => $id, 'kind' => 'builtin', 'visible' => true];
        }
    }
    return array_values($sections);
}

function sectionLabel(array $section): string
{
    return $section['kind'] === 'builtin'
        ? BUILTIN_SECTIONS[$section['id']] ?? $section['id']
        : (string) ($section['title']['ar'] ?? $section['id']);
}

function sectionIndex(array $sections, string $id): int
{
    foreach ($sections as $index => $section) {
        if ($section['id'] === $id) {
            return $index;
        }
    }
    throw new InvalidArgumentException('القسم غير موجود في المسودة.');
}

function httpsLink(string $key): string
{
    $url = field($key);
    $parts = parse_url($url);
    if ($url === '' || strlen($url) > 2048 || $parts === false ||
        ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('أدخل رابطًا صالحًا يبدأ بـ HTTPS.');
    }
    return $url;
}

function bilingual(string $prefix, bool $required = true, int $limit = 300): array
{
    $ar = field($prefix . '_ar');
    $en = field($prefix . '_en');
    if (($required && ($ar === '' || $en === '')) || strlen($ar) > $limit || strlen($en) > $limit) {
        throw new InvalidArgumentException('اكتب العنوان بالعربية والإنجليزية.');
    }
    return ['ar' => $ar, 'en' => $en];
}

const HADITH_LIBRARY_SECTION_TYPES = ['s-9ca73c08c3bd' => 'seerah', 's-01a2e7096093' => 'companions'];

/** Explicit one-time upgrade for the two verified stable section IDs. Draft only. */
function declareHadithLibrarySectionTypes(array $sections): array
{
    foreach (HADITH_LIBRARY_SECTION_TYPES as $id => $type) {
        $index = sectionIndex($sections, $id);
        $section = $sections[$index];
        if (($section['kind'] ?? null) !== 'links' || empty($section['seasons'])) {
            throw new InvalidArgumentException('Expected an existing library series: ' . $id);
        }
        if (isset($section['contentType']) && $section['contentType'] !== $type) {
            throw new InvalidArgumentException('Resolve the conflicting contentType manually: ' . $id);
        }
        $sections[$index]['contentType'] = $type;
    }
    return $sections;
}

/** Applies one sections change to the draft ("save" ops, or "delete"). */
function changeSections(array $payload, bool $delete, ?string $staged = null, ?string $filename = null): array
{
    $sections = currentSections($payload);
    // A delete with an `op` is a multiple delete of what that op names (sections, links, seasons, episodes), taken from `selected[]`.
    $operation = $delete ? (field('op') === '' ? 'delete' : 'bulk_' . field('op')) : field('op');
    $id = field('id');
    switch ($operation) {
        case 'toggle':
            $index = sectionIndex($sections, $id);
            $sections[$index]['visible'] = !($sections[$index]['visible'] ?? true);
            break;
        case 'up':
        case 'down':
            $index = sectionIndex($sections, $id);
            $target = $operation === 'up' ? $index - 1 : $index + 1;
            if ($target >= 0 && $target < count($sections)) {
                [$sections[$index], $sections[$target]] = [$sections[$target], $sections[$index]];
            }
            break;
        case 'add':
            $custom = array_filter($sections, static fn (array $s): bool => $s['kind'] !== 'builtin');
            if (count($custom) >= MAX_CUSTOM_SECTIONS) {
                throw new InvalidArgumentException('وصلت للحد الأقصى من الأقسام الإضافية.');
            }
            $sections[] = [
                'id' => 's-' . bin2hex(random_bytes(6)),
                'kind' => 'links',
                'visible' => true,
                'title' => bilingual('title'),
                'subtitle' => bilingual('subtitle', false),
                'items' => [],
            ];
            break;
        case 'rename':
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] === 'builtin') {
                throw new InvalidArgumentException('لا يمكن تغيير اسم قسم أساسي.');
            }
            $sections[$index]['title'] = bilingual('title');
            $sections[$index]['subtitle'] = bilingual('subtitle', false);
            break;
        case 'declare_hadith_types':
            $stored = $payload['appearance']['sections'] ?? null;
            if (!is_array($stored)) throw new InvalidArgumentException('No saved library sections to classify');
            $payload['appearance']['sections'] = declareHadithLibrarySectionTypes($stored);
            return $payload;
        case 'content_type':
            // What a library series is (used to verify links from the hadith encyclopedia): seerah, companion stories, or neither.
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] !== 'links') throw new InvalidArgumentException('النوع للأقسام الإضافية فقط.');
            $type = field('content_type');
            if (!in_array($type, ['', ...LIBRARY_LINK_CONTENT_TYPES], true)) throw new InvalidArgumentException('نوع القسم غير صالح.');
            if ($type === '') unset($sections[$index]['contentType']);
            else $sections[$index]['contentType'] = $type;
            break;
        case 'aliases':
            // M4-04: old names that still reach this series. Stored by stable id; a name another series or story owns is refused.
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] !== 'links') throw new InvalidArgumentException('الأسماء القديمة للأقسام الإضافية فقط.');
            $check = $payload;
            $check['appearance']['sections'] = $sections;
            $list = array_values(array_filter(array_map('trim', preg_split('/[\r\n,،]+/u', field('aliases')) ?: []), static fn (string $a): bool => $a !== ''));
            $clean = libraryAssertAliases($check, $id, $list);
            if ($clean === []) unset($sections[$index]['aliases']);
            else $sections[$index]['aliases'] = $clean;
            break;
        case 'series_cover':
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] !== 'links') throw new InvalidArgumentException('الغلاف للأقسام الإضافية فقط.');
            if (trim(field('cover')) === '') unset($sections[$index]['cover']);
            else $sections[$index]['cover'] = httpsLink('cover');
            break;
        case 'add_item':
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] !== 'links') {
                throw new InvalidArgumentException('أضف الروابط إلى قسم إضافي فقط.');
            }
            if (count($sections[$index]['items']) >= MAX_SECTION_ITEMS) {
                throw new InvalidArgumentException('وصل القسم للحد الأقصى من الروابط.');
            }
            $sections[$index]['items'][] = ['title' => bilingual('item'), 'url' => httpsLink('url')];
            break;
        case 'remove_item':
            $index = sectionIndex($sections, $id);
            $item = integer(field('item'), 0, MAX_SECTION_ITEMS);
            if (!isset($sections[$index]['items'][$item])) {
                throw new InvalidArgumentException('الرابط غير موجود.');
            }
            array_splice($sections[$index]['items'], $item, 1);
            break;
        case 'add_season':
        case 'rename_season':
        case 'remove_season':
        case 'season_up':
        case 'season_down':
        case 'episode_up':
        case 'episode_down':
        case 'season_cover':
        case 'add_episode':
        case 'rename_episode':
        case 'remove_episode':
        case 'bulk_upload':
        case 'bulk_drive':
        case 'upload_episode':
        case 'remove_media':
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] !== 'links') {
                throw new InvalidArgumentException('المواسم متاحة للأقسام الإضافية فقط.');
            }
            $sections[$index] = changeLibrarySeason($sections[$index], $operation, $staged, $filename);
            break;
        case 'bulk_sections':
            $chosen = bulkSelection();
            if ($chosen === []) throw new InvalidArgumentException('حدّد قسمًا واحدًا على الأقل.');
            foreach ($chosen as $one) {
                if ($sections[sectionIndex($sections, $one)]['kind'] === 'builtin') throw new InvalidArgumentException('الأقسام الأساسية تُخفى ولا تُحذف.');
            }
            $sections = array_values(array_filter($sections, static fn (array $s): bool => !in_array($s['id'], $chosen, true)));
            break;
        case 'bulk_links':
            $index = sectionIndex($sections, $id);
            $chosen = bulkSelection();
            if ($chosen === []) throw new InvalidArgumentException('حدّد رابطًا واحدًا على الأقل.');
            foreach ($chosen as $one) {
                if (preg_match('/\A\d{1,6}\z/', $one) !== 1 || !isset($sections[$index]['items'][(int) $one])) throw new InvalidArgumentException('الرابط غير موجود.');
            }
            $sections[$index]['items'] = array_values(array_filter($sections[$index]['items'], static fn (int $position): bool => !in_array((string) $position, $chosen, true), ARRAY_FILTER_USE_KEY));
            break;
        case 'bulk_seasons':
        case 'bulk_episodes':
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] !== 'links') {
                throw new InvalidArgumentException('المواسم متاحة للأقسام الإضافية فقط.');
            }
            $sections[$index] = changeLibrarySeason($sections[$index], $operation === 'bulk_seasons' ? 'remove_seasons' : 'remove_episodes', $staged, $filename);
            break;
        case 'delete':
            $index = sectionIndex($sections, $id);
            if ($sections[$index]['kind'] === 'builtin') {
                throw new InvalidArgumentException('الأقسام الأساسية تُخفى ولا تُحذف.');
            }
            array_splice($sections, $index, 1);
            break;
        default:
            throw new InvalidArgumentException('الإجراء غير متاح.');
    }
    $payload['appearance']['sections'] = array_values($sections);
    return $payload;
}
