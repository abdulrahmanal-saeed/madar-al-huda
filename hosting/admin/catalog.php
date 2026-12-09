<?php
declare(strict_types=1);

/*
 * Universal content catalog (MCP V2).
 *
 * The catalog is an INDEX. It never stores a second copy of the content:
 * every record is built from the store that already owns it (the library
 * draft/published payload, the hadith tables, the fiqh tables, the academy
 * tables), or from a metadata overlay imported from a content package.
 * Descriptive metadata can be corrected here; the original text cannot.
 *
 * Canonical ids are deterministic: "<content type>:<original id>". The
 * original id is always preserved next to it, so a link written before MCP V2
 * keeps pointing at the same record.
 *
 * All data is read through the same functions the dashboard and MCP use.
 */

const CATALOG_SCHEMA_VERSION = 1;
const CATALOG_LIST_MAX = 50;
const CATALOG_LIST_DEFAULT = 20;
const CATALOG_BATCH_MAX = 50;
const CATALOG_BATCH_BYTES = 262144;
const CATALOG_TEXT_MAX_BYTES = 524288;

/** Publication states shared by the catalog. Unknown is null, never guessed. */
const CATALOG_PUBLICATION_STATUSES = ['draft', 'pending_review', 'approved', 'published', 'rejected', 'withdrawn', 'archived', 'unavailable'];
const CATALOG_REVIEW_STATUSES = ['not_reviewed', 'pending', 'in_review', 'approved', 'changes_requested', 'rejected'];
const CATALOG_DIFFICULTY_LEVELS = ['beginner', 'intermediate', 'advanced'];

/** Target ids accepted by the catalog imports, kept in one place. */
const CATALOG_TAFSIR_WORKS = [
    'ar-tafsir-ibn-kathir' => ['ar' => 'تفسير ابن كثير', 'en' => 'Tafsir Ibn Kathir'],
    'ar-tafsir-al-tabari' => ['ar' => 'تفسير الطبري', 'en' => 'Tafsir al-Tabari'],
];

/**
 * The supported content types, with how each is owned.
 *
 * `source` is the store that owns the record. `parent` is the type a record
 * hangs under in the hierarchy. `extensible` means a package may add records
 * of this type even when this server has no local store for it.
 */
function catalogTypes(): array
{
    static $types = null;
    if ($types !== null) return $types;
    $row = static fn (string $section, ?string $parent, string $source, bool $extensible, string $labelAr, string $labelEn): array =>
        ['section' => $section, 'parent' => $parent, 'source' => $source, 'extensible' => $extensible,
            'label' => ['ar' => $labelAr, 'en' => $labelEn]];
    $types = [
        'quran_surah' => $row('quran', null, 'quran', false, 'سورة', 'Quran surah'),
        'quran_verse' => $row('quran', 'quran_surah', 'quran', false, 'آية', 'Quran verse'),
        'quran_verse_range' => $row('quran', 'quran_surah', 'quran', false, 'مقطع من الآيات', 'Quran verse range'),
        'tafsir' => $row('tafsir', 'quran_verse', 'tafsir', false, 'تفسير', 'Tafsir'),
        'hadith_book' => $row('hadith', null, 'hadith', false, 'كتاب حديث', 'Hadith book'),
        'hadith_chapter' => $row('hadith', 'hadith_book', 'hadith', false, 'باب حديث', 'Hadith chapter'),
        'hadith' => $row('hadith', 'hadith_chapter', 'hadith', false, 'حديث', 'Hadith'),
        'fiqh_category' => $row('fiqh', null, 'fiqh', false, 'تصنيف فقهي', 'Fiqh category'),
        'fiqh_issue' => $row('fiqh', 'fiqh_category', 'fiqh', false, 'مسألة فقهية', 'Fiqh issue'),
        'adhkar' => $row('adhkar', null, 'library', false, 'ذكر', 'Dhikr'),
        'hisn' => $row('adhkar', null, 'library', false, 'موضوع حصن المسلم', 'Hisn al-Muslim topic'),
        'dua' => $row('adhkar', null, 'library', false, 'دعاء', 'Dua'),
        'merit' => $row('adhkar', null, 'library', false, 'فضل', 'Merit'),
        'name_of_allah' => $row('names', null, 'library', false, 'اسم من أسماء الله', 'Name of Allah'),
        'article' => $row('articles', null, 'library', false, 'مقال', 'Article'),
        'lesson' => $row('lessons', null, 'library', false, 'درس', 'Lesson'),
        'quiz' => $row('lessons', 'lesson', 'library', false, 'اختبار درس', 'Lesson quiz'),
        'prophet_story' => $row('stories', null, 'library', false, 'قصة نبي', 'Prophet story'),
        'prophet_episode' => $row('stories', 'prophet_story', 'library', false, 'حلقة قصة نبي', 'Prophet story episode'),
        'seerah_season' => $row('library', null, 'library', false, 'موسم سيرة', 'Seerah season'),
        'seerah_episode' => $row('library', 'seerah_season', 'library', false, 'حلقة سيرة', 'Seerah episode'),
        'companion_story' => $row('library', null, 'library', false, 'قصة صحابي', 'Companion story'),
        'companion_episode' => $row('library', 'companion_story', 'library', false, 'حلقة قصة صحابي', 'Companion episode'),
        'library_series' => $row('library', null, 'library', false, 'سلسلة مكتبة', 'Library series'),
        'library_episode' => $row('library', 'library_series', 'library', false, 'حلقة مكتبة', 'Library episode'),
        'academy_level' => $row('academy', null, 'academy', false, 'مستوى أكاديمي', 'Academy level'),
        'academy_track' => $row('academy', 'academy_level', 'academy', false, 'مسار أكاديمي', 'Academy track'),
        'academy_lesson' => $row('academy', 'academy_track', 'academy', false, 'درس أكاديمي', 'Academy lesson'),
        'academy_activity' => $row('academy', 'academy_lesson', 'academy', false, 'نشاط أكاديمي', 'Academy activity'),
        'academy_flashcard' => $row('academy', 'academy_lesson', 'academy', false, 'بطاقة أكاديمية', 'Academy flashcard'),
        'academy_assessment' => $row('academy', 'academy_lesson', 'academy', false, 'تقييم أكاديمي', 'Academy assessment'),
        'academy_question' => $row('academy', 'academy_assessment', 'academy', false, 'سؤال أكاديمي', 'Academy question'),
        'ramadan_session' => $row('ramadan', null, 'package', true, 'جلسة رمضان', 'Ramadan session'),
        'tafsir_journey_unit' => $row('tafsir_journey', null, 'package', true, 'وحدة ختمة التفسير', 'Tafsir Journey unit'),
        'tafsir_media_episode' => $row('tafsir_journey', 'tafsir_journey_unit', 'package', true, 'حلقة تفسير صوتية/مرئية', 'Tafsir media episode'),
        'future_journey_session' => $row('journeys', null, 'package', true, 'جلسة رحلة مستقبلية', 'Future journey session'),
    ];
    return $types;
}

function catalogType(string $type): ?array
{
    return catalogTypes()[$type] ?? null;
}

/** JSON for the new tables; independent of the dashboard's catalogJson() so the engine works in CLI tests too. */
function catalogJson(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Rolls back a manual BEGIN; PDO does not report it as a transaction, so a failed ROLLBACK is ignored. */
function catalogRollback(PDO $db): void
{
    try { $db->exec('ROLLBACK'); } catch (Throwable) { /* no open transaction */ }
}

/** The stable catalog id of a record. The original id is always kept beside it. */
function catalogCanonicalId(string $type, string $originalId): string
{
    return $type . ':' . $originalId;
}

/** A catalog id split into type and original id, or null when it is not written that way. */
function catalogSplitId(string $value): ?array
{
    $at = strpos($value, ':');
    if ($at === false || $at === 0) return null;
    $type = substr($value, 0, $at);
    $original = substr($value, $at + 1);
    return catalogType($type) !== null && $original !== '' ? ['type' => $type, 'originalId' => $original] : null;
}

/** Arabic-insensitive search form: tashkeel, tatweel and letter variants removed. Never written back. */
function catalogFold(string $text): string
{
    $text = strtr($text, [
        "\u{064B}" => '', "\u{064C}" => '', "\u{064D}" => '', "\u{064E}" => '', "\u{064F}" => '',
        "\u{0650}" => '', "\u{0651}" => '', "\u{0652}" => '', "\u{0653}" => '', "\u{0654}" => '',
        "\u{0655}" => '', "\u{0670}" => '', "\u{0640}" => '',
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه',
    ]);
    return mb_strtolower(trim($text));
}

/** The ground-truth verse count per surah, from the Mushaf metadata the app ships. */
function catalogSurahData(): array
{
    static $surahs = null;
    $surahs ??= require __DIR__ . '/quran-surahs.php';
    return $surahs;
}

function catalogVerseId(mixed $value): ?string
{
    if (!is_string($value) || preg_match('/^(\d{1,3}):(\d{1,3})(?:-(\d{1,3}))?$/D', $value, $m) !== 1) return null;
    $surah = (int) $m[1];
    $from = (int) $m[2];
    $to = isset($m[3]) ? (int) $m[3] : $from;
    $surahs = catalogSurahData();
    if ($surah < 1 || $surah > 114 || $from < 1 || $to < $from || $to > (int) ($surahs[$surah - 1][1] ?? 0)) return null;
    return $from === $to ? $surah . ':' . $from : $surah . ':' . $from . '-' . $to;
}

function catalogTafsirId(mixed $value): ?string
{
    if (!is_string($value) || preg_match('/^([a-z0-9][a-z0-9_-]{0,63}):(\d{1,3}):(\d{1,3})$/D', $value, $m) !== 1) return null;
    $works = catalogTafsirWorks();
    if (!isset($works[$m[1]])) return null;
    return catalogVerseId($m[2] . ':' . $m[3]) === null ? null : $value;
}

function catalogTafsirWorks(): array
{
    return defined('HADITH_TAFSIR_REGISTRY') ? HADITH_TAFSIR_REGISTRY : CATALOG_TAFSIR_WORKS;
}

/** Whether a reference is written the way its type is written (structure only; existence is resolved with the stores). */
function catalogReferenceGrammar(string $type, mixed $value): bool
{
    if (!is_string($value) || $value === '' || strlen($value) > 190) return false;
    switch ($type) {
        case 'quran_surah':
            return preg_match('/^\d{1,3}$/D', $value) === 1 && (int) $value >= 1 && (int) $value <= 114;
        case 'quran_verse':
        case 'quran_verse_range':
            return catalogVerseId($value) !== null;
        case 'tafsir':
            return catalogTafsirId($value) !== null;
        case 'hadith':
            return function_exists('hadithStableId') ? hadithStableId($value) : preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,90}$/D', $value) === 1;
        case 'tafsir_media_episode':
        case 'ramadan_session':
        case 'tafsir_journey_unit':
        case 'future_journey_session':
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,180}$/D', $value) === 1;
        default:
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,180}$/D', $value) === 1;
    }
}

/** Packages and aliases written before the catalog, read through a table the importer fills. */
function catalogTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec('CREATE TABLE IF NOT EXISTS catalog_metadata (
        content_type TEXT NOT NULL, original_id TEXT NOT NULL, canonical_id TEXT NOT NULL,
        section_id TEXT, parent_id TEXT, body TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
        updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL,
        PRIMARY KEY(content_type, original_id)
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS catalog_metadata_section ON catalog_metadata(content_type, section_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS catalog_aliases (
        alias TEXT NOT NULL, content_type TEXT NOT NULL, original_id TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT \'\', created_at INTEGER NOT NULL,
        PRIMARY KEY(alias, content_type, original_id)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS catalog_imports (
        id TEXT PRIMARY KEY, package_hash TEXT NOT NULL, schema_version INTEGER NOT NULL,
        state TEXT NOT NULL, manifest TEXT NOT NULL DEFAULT \'{}\', created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS catalog_import_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT, import_id TEXT NOT NULL, content_type TEXT NOT NULL,
        original_id TEXT NOT NULL, outcome TEXT NOT NULL, detail TEXT NOT NULL DEFAULT \'\', revision INTEGER
    )');
    $done[$db] = true;
}

/** Descriptive fields that a package or the owner may set; never the original text. */
function catalogEditableFields(): array
{
    return ['sectionId', 'parentId', 'title', 'description', 'topics', 'keywords', 'difficultyLevel',
        'learningObjectives', 'sequenceOrder', 'prerequisites', 'availableLanguages', 'availableMedia',
        'estimatedReadingDuration', 'actualAudioDuration', 'actualVideoDuration', 'sourceReferences',
        'linguisticReviewStatus', 'rightsStatus', 'publicEligibility', 'sourceLocation', 'lastVerifiedAt'];
}

function catalogBlankRecord(string $type, string $originalId): array
{
    return [
        'canonicalId' => catalogCanonicalId($type, $originalId),
        'originalId' => $originalId,
        'contentType' => $type,
        'sectionId' => catalogType($type)['section'] ?? null,
        'parentId' => null,
        'title' => ['ar' => null, 'en' => null],
        'description' => ['ar' => null, 'en' => null],
        'topics' => [],
        'keywords' => [],
        'difficultyLevel' => null,
        'learningObjectives' => [],
        'sequenceOrder' => null,
        'prerequisites' => [],
        'availableLanguages' => [],
        'availableMedia' => [],
        'estimatedReadingDuration' => null,
        'actualAudioDuration' => null,
        'actualVideoDuration' => null,
        'sourceReferences' => [],
        'contentRevision' => null,
        'publicationStatus' => null,
        'scientificReviewStatus' => null,
        'linguisticReviewStatus' => null,
        'rightsStatus' => null,
        'publicationBlockers' => [],
        'publicEligibility' => null,
        'sourceLocation' => null,
        'lastVerifiedAt' => null,
    ];
}

function catalogBilingual(mixed $value): array
{
    if (is_string($value)) return ['ar' => $value !== '' ? $value : null, 'en' => null];
    if (!is_array($value)) return ['ar' => null, 'en' => null];
    $text = static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? $v : null;
    return ['ar' => $text($value['ar'] ?? null), 'en' => $text($value['en'] ?? null)];
}

/** The text a source row already holds. Never generated, never translated. */
function catalogSourceText(array $row, string $type): ?array
{
    $pick = static function (array $keys) use ($row): ?array {
        foreach ($keys as $key) {
            if (isset($row[$key]) && is_array($row[$key]) && (($row[$key]['ar'] ?? '') !== '' || ($row[$key]['en'] ?? '') !== '')) return catalogBilingual($row[$key]);
            if (isset($row[$key]) && is_string($row[$key]) && $row[$key] !== '') return catalogBilingual($row[$key]);
        }
        return null;
    };
    if (in_array($type, ['article', 'lesson', 'name_of_allah'], true)) return $pick(['body', 'text', 'wording']);
    if (in_array($type, ['adhkar', 'merit', 'dua', 'hisn'], true)) return $pick(['wording', 'text', 'body']);
    if ($type === 'hadith') return $pick(['text']);
    return null;
}

function catalogLanguageList(array $row): array
{
    $languages = [];
    foreach (['ar', 'en'] as $language) {
        foreach (['title', 'body', 'text', 'wording', 'description', 'meaning'] as $key) {
            $value = $row[$key] ?? null;
            if (is_array($value) && is_string($value[$language] ?? null) && trim($value[$language]) !== '') { $languages[] = $language; break; }
            if ($key === $key && is_string($value) && $language === 'ar' && trim($value) !== '') { $languages[] = $language; break; }
        }
    }
    return array_values(array_unique($languages));
}

function catalogMediaList(array $row): array
{
    $media = [];
    foreach (['audio', 'audioUrl', 'recording', 'video', 'videoUrl', 'media'] as $key) {
        if (!empty($row[$key])) $media[] = str_starts_with($key, 'video') ? 'video' : 'audio';
    }
    if (is_array($row['media'] ?? null)) {
        foreach ($row['media'] as $entry) {
            $kind = is_array($entry) ? ($entry['type'] ?? $entry['kind'] ?? null) : null;
            if (is_string($kind) && in_array($kind, ['audio', 'video', 'text'], true)) $media[] = $kind;
        }
    }
    return array_values(array_unique($media));
}

function catalogDuration(mixed $value): ?int
{
    if (is_int($value) && $value >= 0) return $value;
    if (is_string($value) && ctype_digit($value)) return (int) $value;
    if (is_float($value) && $value >= 0) return (int) round($value);
    return null;
}

/** The library payloads, or empty arrays when the library table is absent. */
function catalogLibraryPayloads(PDO $db): array
{
    $has = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'library'")->fetchColumn();
    if (!$has) return ['draft' => [], 'published' => []];
    $row = $db->query('SELECT draft, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $decode = static function (mixed $raw): array {
        if (!is_string($raw) || $raw === '') return [];
        try { $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); } catch (JsonException) { return []; }
        return is_array($value) ? $value : [];
    };
    return ['draft' => $decode($row['draft'] ?? null), 'published' => $decode($row['published'] ?? null)];
}

/** Library rows that are visible to users (owner hiding is respected). */
function catalogLibraryVisible(array $row): bool
{
    return ($row['visible'] ?? true) !== false && ($row['hidden'] ?? false) !== true
        && ($row['published'] ?? true) !== false && ($row['visibility'] ?? 'visible') !== 'hidden';
}

/**
 * Records the library payload itself owns, keyed by type.
 *
 * @return array<string, list<array{row: array, parent: ?string, section: ?string, order: ?int}>>
 */
function catalogLibrarySource(PDO $db): array
{
    $payloads = catalogLibraryPayloads($db);
    $union = static function (array $draft, array $published, callable $read): array {
        $out = [];
        foreach ($read($draft) as $row) if (is_array($row)) $out[] = $row;
        foreach ($read($published) as $row) {
            if (!is_array($row)) continue;
            $id = (string) ($row['id'] ?? '');
            $exists = false;
            foreach ($out as $seen) if ((string) ($seen['id'] ?? '') === $id) { $exists = true; break; }
            if (!$exists) $out[] = $row;
        }
        return $out;
    };
    $records = [];
    $add = static function (string $type, array $row, ?string $parent, ?string $section, ?int $order) use (&$records): void {
        $id = $row['id'] ?? null;
        if (!is_string($id) || $id === '') return;
        $records[$type][] = ['row' => $row, 'parent' => $parent, 'section' => $section, 'order' => $order];
    };
    $daily = $union($payloads['draft'], $payloads['published'], static fn (array $p): array => $p['adhkar']['daily']['entries'] ?? []);
    foreach ($daily as $row) $add('adhkar', $row, null, 'daily', null);
    foreach ($union($payloads['draft'], $payloads['published'], static fn (array $p): array => $p['adhkar']['merits'] ?? []) as $row) $add('merit', $row, null, 'merits', null);
    foreach ($union($payloads['draft'], $payloads['published'], static fn (array $p): array => $p['adhkar']['hisn']['topics'] ?? []) as $row) {
        $id = function_exists('hisnTopicId') ? hisnTopicId($row) : ($row['id'] ?? null);
        if (is_string($id) && $id !== '') { $copy = $row; $copy['id'] = $id; $add('hisn', $copy, null, 'hisn', null); }
    }
    foreach ($union($payloads['draft'], $payloads['published'], static fn (array $p): array => $p['dailyDuas'] ?? []) as $row) $add('dua', $row, null, 'daily_duas', null);
    $duas = $payloads['draft']['duas'] ?? $payloads['published']['duas'] ?? [];
    if (is_array($duas)) {
        foreach ($duas as $topic => $ranges) {
            if (!is_array($ranges)) continue;
            foreach ($ranges as $range) {
                if (!is_array($range)) continue;
                $value = catalogVerseId(is_array($range) ? implode(':', [$range[0] ?? 0, $range[1] ?? 0, $range[2] ?? 0]) : null);
                if ($value === null) continue;
                $label = function_exists('verseRangeLabel') ? verseRangeLabel($range) : $value;
                $copy = ['id' => $value, 'title' => ['ar' => $label, 'en' => null], 'topic' => $topic, 'range' => $range];
                $add('dua', $copy, null, 'duas', null);
            }
        }
    }
    foreach (['name_of_allah' => 'names', 'article' => 'articles', 'lesson' => 'lessons'] as $type => $key) {
        foreach ($union($payloads['draft'], $payloads['published'], static fn (array $p): array => $p['library'][$key] ?? []) as $row) $add($type, $row, null, $key, null);
        if ($type === 'lesson') {
            foreach ($union($payloads['draft'], $payloads['published'], static fn (array $p): array => $p['library'][$key] ?? []) as $row) {
                if (is_array($row['questions'] ?? null) && $row['questions'] !== []) $add('quiz', $row, 'lesson:' . (string) ($row['id'] ?? ''), $key, null);
            }
        }
    }
    $sections = $payloads['draft']['appearance']['sections'] ?? $payloads['published']['appearance']['sections'] ?? [];
    if (is_array($sections)) {
        foreach ($sections as $section) {
            if (!is_array($section) || ($section['kind'] ?? '') !== 'links' || !is_string($section['id'] ?? null)) continue;
            $type = (string) ($section['contentType'] ?? '');
            $episodeType = match ($type) {
                'seerah' => 'seerah_episode',
                'companions' => 'companion_episode',
                'prophets', 'prophet_stories' => 'prophet_episode',
                default => 'library_episode',
            };
            $seasonType = match ($type) {
                'seerah' => 'seerah_season',
                'companions' => 'companion_story',
                'prophets', 'prophet_stories' => 'prophet_story',
                default => 'library_series',
            };
            if ($seasonType === 'companion_story') {
                // Existing links treat the companion episode itself as the target; keep its own id.
                foreach ($section['seasons'] ?? [] as $season) {
                    if (!is_array($season)) continue;
                    foreach ($season['episodes'] ?? [] as $episode) {
                        if (!is_array($episode) || !is_string($episode['id'] ?? null)) continue;
                        $copy = $episode;
                        $copy['id'] = $section['id'] . '/' . $episode['id'];
                        $copy['seriesTitle'] = $season['title'] ?? null;
                        $add('companion_story', $copy, null, $section['id'], is_int($episode['number'] ?? null) ? $episode['number'] : null);
                    }
                }
                continue;
            }
            foreach ($section['seasons'] ?? [] as $season) {
                if (!is_array($season) || !is_string($season['id'] ?? null)) continue;
                $copy = $season;
                $copy['id'] = $section['id'] . '/' . $season['id'];
                $add($seasonType, $copy, null, $section['id'], null);
                foreach ($season['episodes'] ?? [] as $episode) {
                    if (!is_array($episode) || !is_string($episode['id'] ?? null)) continue;
                    $copy = $episode;
                    $copy['id'] = $section['id'] . '/' . $season['id'] . '/' . $episode['id'];
                    $copy['seriesTitle'] = $season['title'] ?? null;
                    $add($episodeType, $copy, $seasonType . ':' . $section['id'] . '/' . $season['id'], $section['id'], is_int($episode['number'] ?? null) ? $episode['number'] : null);
                }
            }
        }
    }
    return $records;
}

/** Whether a library row is present in the published payload. */
function catalogLibraryPublished(PDO $db, string $type, string $originalId, array $publishedIndex): bool
{
    return isset($publishedIndex[$type . ':' . $originalId]);
}

/** Build a catalog record from one library row. */
function catalogLibraryRecord(string $type, array $row, bool $published): array
{
    $id = (string) $row['id'];
    $record = catalogBlankRecord($type, $id);
    $record['title'] = catalogBilingual($row['title'] ?? null);
    $record['description'] = catalogBilingual($row['description'] ?? $row['meaning'] ?? null);
    if ($record['title']['ar'] === null && $record['title']['en'] === null && isset($row['title'])) {
        $record['title'] = catalogBilingual($row['title']);
    }
    $record['topics'] = array_values(array_filter(array_merge(
        isset($row['topic']) && is_string($row['topic']) ? [$row['topic']] : [],
        is_array($row['topics'] ?? null) ? $row['topics'] : [],
        is_array($row['tags'] ?? null) ? array_merge($row['tags']['ar'] ?? [], $row['tags']['en'] ?? []) : [],
    ), 'is_string'));
    $record['keywords'] = array_values(array_filter(
        is_array($row['tags'] ?? null) ? array_merge($row['tags']['ar'] ?? [], $row['tags']['en'] ?? []) : [], 'is_string'));
    $record['availableLanguages'] = catalogLanguageList($row);
    $record['availableMedia'] = catalogMediaList($row);
    $record['estimatedReadingDuration'] = catalogDuration($row['readingMinutes'] ?? $row['estimatedReadingDuration'] ?? null);
    $record['actualAudioDuration'] = catalogDuration($row['audioDuration'] ?? $row['audioSeconds'] ?? null);
    $record['actualVideoDuration'] = catalogDuration($row['videoDuration'] ?? $row['videoSeconds'] ?? null);
    $record['publicationStatus'] = $published ? 'published' : 'draft';
    // Publishing in the library is not by itself a scientific-review record: use the source field if it has one.
    $record['scientificReviewStatus'] = is_string($row['scientificReviewStatus'] ?? null) ? $row['scientificReviewStatus']
        : (is_string($row['reviewStatus'] ?? null) ? $row['reviewStatus'] : null);
    $record['rightsStatus'] = is_string($row['rightsStatus'] ?? null) ? $row['rightsStatus'] : null;
    $record['contentRevision'] = null;
    $record['sourceLocation'] = 'library';
    if ($type === 'article' && is_array($row['references'] ?? null)) {
        $record['sourceReferences'] = array_values(array_filter([$row['source'] ?? null, $row['references']['ar'] ?? null, $row['references']['en'] ?? null], 'is_string'));
    }
    return $record;
}

/**
 * Records the hadith encyclopedia owns. Read through the same tables the
 * hadith tools use; ids keep their stable form.
 */
function catalogHadithSource(PDO $db): array
{
    $has = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hadith_items'")->fetchColumn();
    if (!$has) return [];
    $out = [];
    $rows = $db->query('SELECT id, kind, revision, status, published_revision, sort_order FROM hadith_items ORDER BY kind, sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $kind = (string) $row['kind'];
        $type = match ($kind) { 'book' => 'hadith_book', 'chapter' => 'hadith_chapter', 'hadith' => 'hadith', default => null };
        if ($type === null) continue;
        $revision = (int) ($row['published_revision'] ?? $row['revision']);
        $body = function_exists('hadithRevisionBody') ? hadithRevisionBody($db, $kind, (string) $row['id'], $revision) : null;
        if (!is_array($body)) $body = [];
        // The hierarchy is in the record body, not in a column.
        $parent = null;
        if ($type === 'hadith_chapter' && is_string($body['bookId'] ?? null)) $parent = 'hadith_book:' . $body['bookId'];
        if ($type === 'hadith') {
            $entry = is_array($body['entries'][0] ?? null) ? $body['entries'][0] : [];
            if (is_string($entry['chapterId'] ?? null) && $entry['chapterId'] !== '') $parent = 'hadith_chapter:' . $entry['chapterId'];
            elseif (is_string($entry['bookId'] ?? null)) $parent = 'hadith_book:' . $entry['bookId'];
        }
        $out[] = ['type' => $type, 'row' => $body, 'id' => (string) $row['id'], 'parent' => $parent,
            'status' => (string) $row['status'], 'revision' => (int) $row['revision'], 'publishedRevision' => $row['published_revision'] !== null ? (int) $row['published_revision'] : null];
    }
    return $out;
}

function catalogHadithRecord(array $source): array
{
    $body = $source['row'];
    $record = catalogBlankRecord($source['type'], $source['id']);
    $record['title'] = catalogBilingual($body['title'] ?? null);
    $record['description'] = catalogBilingual($body['explanation'] ?? null);
    $record['topics'] = array_values(array_filter(is_array($body['topics'] ?? null) ? $body['topics'] : [], 'is_string'));
    $record['availableLanguages'] = catalogLanguageList($body);
    $record['availableMedia'] = [];
    $record['contentRevision'] = $source['revision'];
    $record['publicationStatus'] = $source['status'] === 'published' ? 'published' : ($source['status'] === 'archived' ? 'archived' : ($source['status'] === 'rejected' ? 'rejected' : ($source['status'] === 'approved' ? 'approved' : ($source['status'] === 'pending_review' ? 'pending_review' : 'draft'))));
    $record['scientificReviewStatus'] = in_array($source['status'], ['approved', 'published'], true) ? 'approved' : ($source['status'] === 'pending_review' ? 'pending' : 'not_reviewed');
    $record['sourceLocation'] = 'hadith';
    $record['parentId'] = $source['parent'] !== null ? catalogCanonicalId(explode(':', $source['parent'])[0], explode(':', $source['parent'])[1] ?? '') : null;
    return $record;
}

/** Records the fiqh store owns. */
function catalogFiqhSource(PDO $db): array
{
    $has = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'fiqh_issues'")->fetchColumn();
    if (!$has) return ['categories' => [], 'issues' => []];
    $out = [];
    $categories = [];
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'fiqh_categories'")->fetchColumn()) {
        foreach ($db->query('SELECT id, parent_id, body FROM fiqh_categories ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $body = json_decode((string) $row['body'], true);
            $categories[] = ['id' => (string) $row['id'], 'parent' => $row['parent_id'] !== null ? (string) $row['parent_id'] : null, 'body' => is_array($body) ? $body : []];
        }
    }
    $issues = $db->query('SELECT i.id, i.number, i.slug, MAX(r.revision) AS revision FROM fiqh_issues i LEFT JOIN fiqh_revisions r ON r.issue_id = i.id GROUP BY i.id ORDER BY i.id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($issues as $row) {
        $revision = (int) ($row['revision'] ?? 0);
        $body = $revision > 0 ? $db->prepare('SELECT body, category_id, created_at, actor FROM fiqh_revisions WHERE issue_id = ? AND revision = ?') : null;
        $detail = [];
        $category = null;
        if ($body !== null) {
            $body->execute([(string) $row['id'], $revision]);
            $detail = $body->fetch(PDO::FETCH_ASSOC) ?: [];
            $decoded = json_decode((string) ($detail['body'] ?? ''), true);
            $detail = is_array($decoded) ? $decoded : [];
            $category = $detail['categoryId'] ?? ($detail['category'] ?? null);
        }
        $out[] = ['type' => 'fiqh_issue', 'id' => (string) $row['id'], 'number' => (string) $row['number'], 'slug' => (string) $row['slug'],
            'body' => $detail, 'revision' => $revision, 'category' => is_string($category) ? $category : null, 'published' => null];
    }
    $publishedIds = [];
    if (function_exists('fiqhPublicCatalog')) {
        try {
            foreach (fiqhPublicCatalog($db)['issues'] ?? [] as $issue) $publishedIds[(string) ($issue['id'] ?? '')] = true;
        } catch (Throwable) { $publishedIds = []; }
    }
    foreach ($out as &$issue) $issue['published'] = isset($publishedIds[$issue['id']]);
    unset($issue);
    return ['categories' => $categories, 'issues' => $out];
}

function catalogFiqhRecord(array $category): array
{
    $record = catalogBlankRecord('fiqh_category', $category['id']);
    $record['title'] = catalogBilingual($category['body']['title'] ?? null);
    $record['description'] = catalogBilingual($category['body']['description'] ?? null);
    $record['parentId'] = $category['parent'] !== null ? catalogCanonicalId('fiqh_category', $category['parent']) : null;
    $record['publicationStatus'] = 'published';
    $record['scientificReviewStatus'] = 'approved';
    $record['sourceLocation'] = 'fiqh';
    return $record;
}

function catalogFiqhIssueRecord(array $issue): array
{
    $body = $issue['body'];
    $record = catalogBlankRecord('fiqh_issue', $issue['id']);
    $record['title'] = catalogBilingual($body['title'] ?? null);
    $record['description'] = catalogBilingual($body['summary'] ?? $body['description'] ?? null);
    $record['topics'] = array_values(array_filter(is_array($body['topics'] ?? null) ? $body['topics'] : [], 'is_string'));
    $record['availableLanguages'] = catalogLanguageList($body);
    $record['contentRevision'] = $issue['revision'];
    $record['publicationStatus'] = $issue['published'] ? 'published' : 'draft';
    $record['scientificReviewStatus'] = $issue['published'] ? 'approved' : 'not_reviewed';
    $record['sourceLocation'] = 'fiqh';
    $record['parentId'] = $issue['category'] !== null ? catalogCanonicalId('fiqh_category', $issue['category']) : null;
    return $record;
}

/** Records the academy store owns. */
function catalogAcademySource(PDO $db): array
{
    $has = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'academy_items'")->fetchColumn();
    if (!$has) return ['items' => [], 'levels' => [], 'tracks' => []];
    $out = [];
    $levels = [];
    $tracks = [];
    $rows = $db->query('SELECT kind, id, level, track, parent_id, revision, status, published_revision, sort_order FROM academy_items ORDER BY kind, sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $kind = (string) $row['kind'];
        $type = match ($kind) {
            'lesson' => 'academy_lesson', 'activity' => 'academy_activity', 'flashcard' => 'academy_flashcard',
            'quiz', 'exam' => 'academy_assessment', 'question' => 'academy_question', default => null,
        };
        if ($type === null) continue;
        $revision = (int) ($row['published_revision'] ?? $row['revision']);
        $body = $db->prepare('SELECT body FROM academy_revisions WHERE kind = ? AND id = ? AND revision = ?');
        $body->execute([$kind, (string) $row['id'], $revision]);
        $decoded = json_decode((string) ($body->fetchColumn() ?: ''), true);
        $out[] = ['type' => $type, 'id' => (string) $row['id'], 'row' => is_array($decoded) ? $decoded : [],
            'level' => $row['level'] !== null ? (string) $row['level'] : null, 'track' => $row['track'] !== null ? (string) $row['track'] : null,
            'parent' => $row['parent_id'] !== null ? (string) $row['parent_id'] : null,
            'status' => (string) $row['status'], 'revision' => (int) $row['revision'], 'publishedRevision' => $row['published_revision'] !== null ? (int) $row['published_revision'] : null];
        if ($row['level'] !== null) $levels[(string) $row['level']] = true;
        if ($row['track'] !== null) $tracks[(string) $row['track']] = true;
    }
    return ['items' => $out, 'levels' => array_keys($levels), 'tracks' => array_keys($tracks)];
}

function catalogAcademyRecord(array $source): array
{
    $row = $source['row'];
    $record = catalogBlankRecord($source['type'], $source['id']);
    $record['title'] = catalogBilingual($row['title'] ?? $row['prompt'] ?? null);
    $record['description'] = catalogBilingual($row['description'] ?? $row['summary'] ?? null);
    $record['topics'] = array_values(array_filter(is_array($row['topics'] ?? null) ? $row['topics'] : [], 'is_string'));
    $record['learningObjectives'] = array_values(array_filter(is_array($row['objectives'] ?? $row['learningObjectives'] ?? null) ? $row['objectives'] ?? $row['learningObjectives'] : [], 'is_string'));
    $record['difficultyLevel'] = in_array($source['level'], CATALOG_DIFFICULTY_LEVELS, true) ? $source['level'] : null;
    $record['sequenceOrder'] = is_int($row['sortOrder'] ?? null) ? $row['sortOrder'] : null;
    $record['availableLanguages'] = catalogLanguageList($row);
    $record['contentRevision'] = $source['revision'];
    $record['publicationStatus'] = $source['status'] === 'published' ? 'published' : (in_array($source['status'], CATALOG_PUBLICATION_STATUSES, true) ? $source['status'] : 'draft');
    $record['scientificReviewStatus'] = in_array($source['status'], ['approved', 'published'], true) ? 'approved' : ($source['status'] === 'pending_review' ? 'pending' : 'not_reviewed');
    $record['sourceLocation'] = 'academy';
    $record['parentId'] = null;
    if ($source['parent'] !== null) {
        $parentType = match ($source['type']) {
            'academy_activity', 'academy_flashcard', 'academy_assessment' => 'academy_lesson',
            'academy_question' => 'academy_assessment',
            default => 'academy_track',
        };
        $record['parentId'] = catalogCanonicalId($parentType, $source['parent']);
    }
    return $record;
}

/** The metadata overlay imported from a package, keyed by type and original id. */
function catalogOverlay(PDO $db): array
{
    catalogTables($db);
    $out = [];
    foreach ($db->query('SELECT * FROM catalog_metadata ORDER BY content_type, original_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = json_decode((string) $row['body'], true);
        if (!is_array($body)) continue;
        $out[(string) $row['content_type']][(string) $row['original_id']] = ['body' => $body, 'revision' => (int) $row['revision'], 'updatedAt' => (int) $row['updated_at']];
    }
    return $out;
}

function catalogApplyOverlay(array $record, ?array $overlay): array
{
    if ($overlay === null) return $record;
    $sourceStatus = $record['publicationStatus'];
    $extensible = catalogType((string) $record['contentType'])['extensible'] ?? false;
    foreach (catalogEditableFields() as $field) {
        if (!array_key_exists($field, $overlay['body'])) continue;
        $value = $overlay['body'][$field];
        if ($field === 'title' || $field === 'description') {
            $record[$field] = catalogBilingual($value);
            continue;
        }
        $record[$field] = $value;
    }
    // An imported status never promotes locally owned content: the owning store decides publication.
    if (isset($overlay['body']['publicationStatus']) && in_array($overlay['body']['publicationStatus'], CATALOG_PUBLICATION_STATUSES, true)
        && ($extensible || $sourceStatus === null)) {
        $record['publicationStatus'] = $overlay['body']['publicationStatus'];
    }
    if (isset($overlay['body']['scientificReviewStatus']) && in_array($overlay['body']['scientificReviewStatus'], CATALOG_REVIEW_STATUSES, true)) {
        $record['scientificReviewStatus'] = $overlay['body']['scientificReviewStatus'];
    }
    // The source revision stays the source's own; a package-owned record has none, so the metadata revision is used.
    if ($record['contentRevision'] === null) $record['contentRevision'] = $overlay['revision'];
    $record['lastVerifiedAt'] = $overlay['updatedAt'];
    return $record;
}

/**
 * Every catalog record this server can currently see.
 *
 * @param list<string>|null $types only these content types (null: all)
 * @return list<array<string, mixed>>
 */
function catalogRecords(PDO $db, ?array $types = null, bool $withText = false): array
{
    $GLOBALS['catalogRecordsCache'] ??= [];
    $key = spl_object_id($db) . '|' . ($types === null ? '*' : implode(',', $types)) . '|' . ($withText ? 'text' : 'summary');
    if (isset($GLOBALS['catalogRecordsCache'][$key])) return $GLOBALS['catalogRecordsCache'][$key];
    $records = catalogRecordsBuild($db, $types, $withText);
    $GLOBALS['catalogRecordsCache'][$key] = $records;
    return $records;
}

/** Clears the per-request catalog cache after a metadata write or before a new tool call. */
function catalogCacheClear(?PDO $db = null): void
{
    if (isset($GLOBALS['catalogRecordsCache'])) $GLOBALS['catalogRecordsCache'] = [];
}

function catalogRecordsBuild(PDO $db, ?array $types = null, bool $withText = false): array
{
    catalogTables($db);
    $allowed = $types === null ? null : array_flip(array_values(array_filter($types, static fn (string $t): bool => catalogType($t) !== null)));
    $records = [];
    $overlay = catalogOverlay($db);
    $published = [];
    $payloads = catalogLibraryPayloads($db);
    foreach (catalogLibrarySource($db) as $type => $rows) {
        if ($allowed !== null && !isset($allowed[$type])) continue;
        foreach ($rows as $entry) {
            $row = $entry['row'];
            $id = (string) $row['id'];
            // Which copy is published is decided by the source row itself and by the published payload index.
            $isPublished = isset($payloads['published']) && catalogLibraryRowPublished($payloads['published'], $type, $id);
            $record = catalogLibraryRecord($type, $row, $isPublished);
            $record = catalogApplyOverlay($record, $overlay[$type][$id] ?? null);
            $parent = $entry['parent'] !== null ? catalogSplitId($entry['parent']) : null;
            $record['parentId'] = $parent !== null ? catalogCanonicalId($parent['type'], $parent['originalId']) : $record['parentId'];
            if ($record['sectionId'] === null) $record['sectionId'] = $entry['section'];
            $records[] = $record + ($withText ? ['text' => catalogSourceText($row, $type)] : []);
        }
    }
    foreach (catalogHadithSource($db) as $source) {
        if ($allowed !== null && !isset($allowed[$source['type']])) continue;
        $record = catalogApplyOverlay(catalogHadithRecord($source), $overlay[$source['type']][$source['id']] ?? null);
        $records[] = $record + ($withText ? ['text' => catalogSourceText($source['row'], $source['type'])] : []);
    }
    $fiqh = catalogFiqhSource($db);
    foreach ($fiqh['categories'] as $category) {
        if ($allowed !== null && !isset($allowed['fiqh_category'])) continue;
        $record = catalogApplyOverlay(catalogFiqhRecord($category), $overlay['fiqh_category'][$category['id']] ?? null);
        $records[] = $record;
    }
    foreach ($fiqh['issues'] as $issue) {
        if ($allowed !== null && !isset($allowed['fiqh_issue'])) continue;
        $record = catalogApplyOverlay(catalogFiqhIssueRecord($issue), $overlay['fiqh_issue'][$issue['id']] ?? null);
        $records[] = $record + ($withText ? ['text' => catalogSourceText($issue['body'], 'fiqh_issue')] : []);
    }
    $academy = catalogAcademySource($db);
    foreach ($academy['items'] as $source) {
        if ($allowed !== null && !isset($allowed[$source['type']])) continue;
        $record = catalogApplyOverlay(catalogAcademyRecord($source), $overlay[$source['type']][$source['id']] ?? null);
        if ($source['track'] !== null) $record['sectionId'] = $source['track'];
        $records[] = $record + ($withText ? ['text' => catalogSourceText($source['row'], $source['type'])] : []);
    }
    if ($allowed === null || isset($allowed['academy_level'])) {
        foreach ($academy['levels'] as $level) {
            $record = catalogApplyOverlay(catalogBlankRecord('academy_level', $level), $overlay['academy_level'][$level] ?? null);
            $records[] = $record;
        }
    }
    if ($allowed === null || isset($allowed['academy_track'])) {
        foreach ($academy['tracks'] as $track) {
            $record = catalogApplyOverlay(catalogBlankRecord('academy_track', $track), $overlay['academy_track'][$track] ?? null);
            $records[] = $record;
        }
    }
    // The 114 surahs are small enough to enumerate; verses resolve from the Mushaf grammar instead of filling every answer.
    if ($allowed === null || isset($allowed['quran_surah'])) {
        for ($surah = 1; $surah <= 114; $surah++) $records[] = catalogVerseSurahRecord($surah);
    }
    // Types with no local store: the imported overlay is their whole catalog.
    $seen = array_fill_keys(array_map(static fn (array $r): string => $r['canonicalId'], $records), true);
    foreach ($overlay as $type => $entries) {
        if ($allowed !== null && !isset($allowed[$type])) continue;
        foreach ($entries as $id => $entry) {
            $canonical = catalogCanonicalId($type, (string) $id);
            if (isset($seen[$canonical])) continue;
            $record = catalogApplyOverlay(catalogBlankRecord($type, (string) $id), $entry);
            if ($record['publicationStatus'] === null) $record['publicationStatus'] = 'draft';
            $records[] = $record;
            $seen[$canonical] = true;
        }
    }
    return $records;
}

/** Whether a library row id is in the published payload under a type. */
function catalogLibraryRowPublished(array $published, string $type, string $id): bool
{
    $read = static function (array $rows): array {
        $out = [];
        foreach ($rows as $row) if (is_array($row) && is_string($row['id'] ?? null)) $out[$row['id']] = true;
        return $out;
    };
    switch ($type) {
        case 'adhkar': return isset($read($published['adhkar']['daily']['entries'] ?? [])[$id]);
        case 'merit': return isset($read($published['adhkar']['merits'] ?? [])[$id]);
        case 'hisn':
            foreach ($published['adhkar']['hisn']['topics'] ?? [] as $topic) {
                if (!is_array($topic)) continue;
                $topicId = function_exists('hisnTopicId') ? hisnTopicId($topic) : ($topic['id'] ?? null);
                if ($topicId === $id) return true;
            }
            return false;
        case 'dua':
            if (isset($read($published['dailyDuas'] ?? [])[$id])) return true;
            foreach ($published['duas'] ?? [] as $ranges) {
                if (!is_array($ranges)) continue;
                foreach ($ranges as $range) {
                    if (is_array($range) && catalogVerseId(implode(':', [$range[0] ?? 0, $range[1] ?? 0, $range[2] ?? 0])) === $id) return true;
                }
            }
            return false;
        case 'name_of_allah': return isset($read($published['library']['names'] ?? [])[$id]);
        case 'article': return isset($read($published['library']['articles'] ?? [])[$id]);
        case 'lesson':
        case 'quiz':
            $rows = $read($published['library']['lessons'] ?? []);
            return isset($rows[$id]);
        default:
            foreach ($published['appearance']['sections'] ?? [] as $section) {
                if (!is_array($section) || ($section['kind'] ?? '') !== 'links') continue;
                foreach ($section['seasons'] ?? [] as $season) {
                    if (!is_array($season)) continue;
                    $candidate = $section['id'] . '/' . $season['id'];
                    if (in_array($type, ['seerah_season', 'prophet_story', 'library_series'], true) && $candidate === $id) return true;
                    foreach ($season['episodes'] ?? [] as $episode) {
                        if (!is_array($episode) || !is_string($episode['id'] ?? null)) continue;
                        $full = $section['id'] . '/' . $season['id'] . '/' . $episode['id'];
                        $short = $section['id'] . '/' . $episode['id'];
                        if (($type === 'seerah_episode' || $type === 'prophet_episode' || $type === 'library_episode') && $full === $id) return true;
                        if ($type === 'companion_story' && $short === $id) return true;
                    }
                }
            }
            return false;
    }
}

/** Matches one record against search filters. */
function catalogMatches(array $record, array $filters): bool
{
    foreach (['contentType' => 'contentType', 'sectionId' => 'sectionId', 'parentId' => 'parentId',
        'publicationStatus' => 'publicationStatus', 'scientificReviewStatus' => 'scientificReviewStatus'] as $filter => $field) {
        if (isset($filters[$filter]) && $filters[$filter] !== '' && $record[$field] !== $filters[$filter]) return false;
    }
    if (isset($filters['difficulty']) && $filters['difficulty'] !== '' && $record['difficultyLevel'] !== $filters['difficulty']) return false;
    if (isset($filters['language']) && $filters['language'] !== '' && !in_array($filters['language'], $record['availableLanguages'], true)) return false;
    if (isset($filters['media']) && $filters['media'] !== '' && !in_array($filters['media'], $record['availableMedia'], true)) return false;
    if (isset($filters['maxDuration']) && is_numeric($filters['maxDuration'])) {
        $limit = (int) $filters['maxDuration'];
        $durations = array_filter([$record['estimatedReadingDuration'], $record['actualAudioDuration'], $record['actualVideoDuration']], static fn ($v): bool => is_int($v));
        if ($durations === [] || min($durations) > $limit) return false;
    }
    if (isset($filters['query']) && trim((string) $filters['query']) !== '') {
        $needle = catalogFold((string) $filters['query']);
        $haystack = catalogFold(implode(' ', array_filter([
            $record['title']['ar'], $record['title']['en'], $record['description']['ar'], $record['description']['en'],
            $record['originalId'], $record['canonicalId'], implode(' ', $record['topics']), implode(' ', $record['keywords']),
        ], static fn ($v): bool => is_string($v) && $v !== '')));
        if (!str_contains($haystack, $needle)) return false;
    }
    return true;
}

/** A small summary, safe for list answers. */
function catalogSummary(array $record): array
{
    return array_intersect_key($record, array_flip(['canonicalId', 'originalId', 'contentType', 'sectionId', 'parentId',
        'title', 'publicationStatus', 'scientificReviewStatus', 'difficultyLevel', 'sequenceOrder', 'availableLanguages',
        'availableMedia', 'estimatedReadingDuration', 'actualAudioDuration', 'actualVideoDuration', 'contentRevision']));
}

/**
 * Search the whole catalog.
 *
 * @return array{items: list<array>, total: int, nextCursor: ?string, filters: array}
 */
function catalogSearch(PDO $db, array $filters, int $limit = CATALOG_LIST_DEFAULT, int $offset = 0): array
{
    $limit = max(1, min(CATALOG_LIST_MAX, $limit));
    $offset = max(0, $offset);
    $type = isset($filters['contentType']) && is_string($filters['contentType']) ? [$filters['contentType']] : null;
    $all = catalogRecords($db, $type);
    $matched = array_values(array_filter($all, static fn (array $record): bool => catalogMatches($record, $filters)));
    usort($matched, static function (array $a, array $b): int {
        $section = strcmp((string) $a['sectionId'], (string) $b['sectionId']);
        if ($section !== 0) return $section;
        $order = ($a['sequenceOrder'] ?? PHP_INT_MAX) <=> ($b['sequenceOrder'] ?? PHP_INT_MAX);
        return $order !== 0 ? $order : strcmp($a['canonicalId'], $b['canonicalId']);
    });
    $items = array_map('catalogSummary', array_slice($matched, $offset, $limit));
    $next = $offset + count($items) < count($matched) ? (string) ($offset + count($items)) : null;
    return ['items' => $items, 'total' => count($matched), 'nextCursor' => $next, 'filters' => $filters];
}

/** Counts per type and status, for the overview. */
function catalogOverview(PDO $db): array
{
    $records = catalogRecords($db);
    $byType = [];
    $bySection = [];
    $byStatus = [];
    foreach ($records as $record) {
        $type = (string) $record['contentType'];
        $byType[$type] ??= ['contentType' => $type, 'label' => catalogType($type)['label'], 'total' => 0, 'published' => 0, 'draft' => 0, 'reviewed' => 0, 'withMedia' => 0];
        $byType[$type]['total']++;
        if ($record['publicationStatus'] === 'published') $byType[$type]['published']++;
        if ($record['publicationStatus'] === 'draft') $byType[$type]['draft']++;
        if (in_array($record['scientificReviewStatus'], ['approved'], true)) $byType[$type]['reviewed']++;
        if ($record['availableMedia'] !== []) $byType[$type]['withMedia']++;
        $section = (string) ($record['sectionId'] ?? 'unassigned');
        $bySection[$section] = ($bySection[$section] ?? 0) + 1;
        $status = (string) ($record['publicationStatus'] ?? 'unknown');
        $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
    }
    ksort($byType);
    ksort($bySection);
    ksort($byStatus);
    return ['schemaVersion' => CATALOG_SCHEMA_VERSION, 'total' => count($records),
        'types' => array_values($byType), 'sections' => $bySection, 'publicationStatus' => $byStatus];
}

/** The section tree the catalog knows: content type sections and library series. */
function catalogSections(PDO $db): array
{
    $sections = [];
    foreach (catalogTypes() as $type => $definition) {
        $sections[$definition['section']] ??= ['id' => $definition['section'], 'title' => ['ar' => $definition['section'], 'en' => $definition['section']],
            'contentTypes' => [], 'children' => []];
        $sections[$definition['section']]['contentTypes'][] = $type;
    }
    foreach (catalogRecords($db) as $record) {
        $sectionId = $record['sectionId'];
        if ($sectionId === null || isset($sections[$sectionId])) continue;
        $sections[$sectionId] = ['id' => $sectionId, 'title' => ['ar' => $sectionId, 'en' => $sectionId], 'contentTypes' => [], 'children' => []];
    }
    return array_values($sections);
}

/** Find records by any id form. */
function catalogResolveOne(PDO $db, string $reference, ?string $type = null, ?int $revision = null, bool $requirePublished = false): array
{
    $reference = trim($reference);
    $fail = static fn (string $code, string $message, array $extra = []): array => ['success' => false, 'code' => $code, 'message' => $message] + $extra;
    if ($reference === '') return $fail('NOT_FOUND', 'Empty reference');
    if ($type !== null && catalogType($type) === null) return $fail('UNSUPPORTED_TYPE', 'Unknown content type: ' . $type);
    $split = catalogSplitId($reference);
    $explicit = $split;
    if ($explicit !== null && ($type === null || $type === $explicit['type'])) {
        $type = $explicit['type'];
        $reference = $explicit['originalId'];
    }
    $types = $type !== null ? [$type] : array_keys(catalogTypes());
    $candidates = [];
    foreach (catalogRecords($db, $types) as $record) {
        if ($record['originalId'] === $reference) $candidates[] = $record;
    }
    if ($candidates === [] && $type === null) {
        // A raw reference may match one type's grammar. Resolve only what the stores can confirm.
        foreach (catalogRecords($db) as $record) {
            if ($record['canonicalId'] === $reference) { $candidates[] = $record; continue; }
            if ($record['originalId'] === $reference) $candidates[] = $record;
        }
    }
    if ($candidates === []) {
        // Quran surahs, verses and ranges are not enumerated as rows: they resolve from the Mushaf grammar.
        if (($type === null || $type === 'quran_surah') && preg_match('/^\d{1,3}$/D', $reference) === 1) {
            $surah = (int) $reference;
            if ($surah >= 1 && $surah <= 114) return ['success' => true, 'record' => catalogVerseSurahRecord($surah), 'resolvedBy' => 'grammar'];
        }
        if ($type === null || $type === 'quran_verse' || $type === 'quran_verse_range') {
            $verse = catalogVerseId($reference);
            if ($verse !== null) {
                $resolvedType = str_contains($verse, '-') ? 'quran_verse_range' : 'quran_verse';
                return ['success' => true, 'record' => catalogVerseRecord($verse, $resolvedType), 'resolvedBy' => 'grammar'];
            }
        }
        if ($type === null || $type === 'tafsir') {
            $tafsir = catalogTafsirId($reference);
            if ($tafsir !== null) return ['success' => true, 'record' => catalogTafsirRecord($tafsir), 'resolvedBy' => 'grammar'];
        }
        return $fail('NOT_FOUND', 'No content matches "' . $reference . '"', ['reference' => $reference, 'type' => $type]);
    }
    $unique = [];
    foreach ($candidates as $candidate) $unique[$candidate['canonicalId']] = $candidate;
    $candidates = array_values($unique);
    if (count($candidates) > 1) {
        return $fail('AMBIGUOUS', 'More than one content type matches; pass contentType', ['candidates' => array_map(
            static fn (array $r): array => ['canonicalId' => $r['canonicalId'], 'contentType' => $r['contentType'], 'originalId' => $r['originalId']], $candidates)]);
    }
    $record = $candidates[0];
    if ($revision !== null && $record['contentRevision'] !== null && $record['contentRevision'] !== $revision) {
        return $fail('REVISION_MISMATCH', 'The record is at revision ' . $record['contentRevision'] . ', not ' . $revision, ['record' => $record]);
    }
    if ($requirePublished && $record['publicationStatus'] !== 'published') {
        return $fail('UNPUBLISHED', 'The record is not published', ['record' => $record]);
    }
    return ['success' => true, 'record' => $record, 'resolvedBy' => 'store'];
}

function catalogVerseSurahRecord(int $surah): array
{
    $record = catalogBlankRecord('quran_surah', (string) $surah);
    $names = catalogSurahData();
    $record['title'] = ['ar' => $names[$surah - 1][0] ?? null, 'en' => null];
    $record['availableLanguages'] = ['ar'];
    $record['publicationStatus'] = 'published';
    $record['scientificReviewStatus'] = 'approved';
    $record['sourceLocation'] = 'quran';
    return $record;
}

function catalogVerseRecord(string $verse, string $type): array
{
    $record = catalogBlankRecord($type, $verse);
    [$surah] = array_map('intval', explode(':', $verse));
    $names = catalogSurahData();
    $record['title'] = ['ar' => ($names[$surah - 1][0] ?? '') . ' ' . $verse, 'en' => null];
    $record['parentId'] = catalogCanonicalId('quran_surah', (string) $surah);
    $record['availableLanguages'] = ['ar'];
    $record['publicationStatus'] = 'published';
    $record['scientificReviewStatus'] = 'approved';
    $record['sourceLocation'] = 'quran';
    return $record;
}

function catalogTafsirRecord(string $id): array
{
    $record = catalogBlankRecord('tafsir', $id);
    $parts = explode(':', $id);
    $work = catalogTafsirWorks()[$parts[0]] ?? null;
    $record['title'] = ['ar' => ($work['ar'] ?? '') . ' ' . $parts[1] . ':' . $parts[2], 'en' => ($work['en'] ?? null)];
    $record['parentId'] = catalogCanonicalId('quran_verse', $parts[1] . ':' . $parts[2]);
    $record['availableLanguages'] = ['ar'];
    $record['publicationStatus'] = 'published';
    $record['scientificReviewStatus'] = 'approved';
    $record['sourceLocation'] = 'tafsir';
    return $record;
}

/** @param list<string> $references */
function catalogResolveMany(PDO $db, array $references, ?string $type = null, bool $requirePublished = false): array
{
    $out = [];
    foreach (array_values($references) as $reference) {
        if (!is_string($reference)) { $out[] = ['success' => false, 'code' => 'UNSUPPORTED_TYPE', 'message' => 'Reference must be a string']; continue; }
        $result = catalogResolveOne($db, $reference, $type, null, $requirePublished);
        $out[] = ['reference' => $reference] + $result;
    }
    return $out;
}

/** Descriptive metadata update: allowed fields only, explicit revision, never the text. */
function catalogValidateMetadata(array $record): array
{
    $errors = [];
    if (!is_array($record) || array_is_list($record)) return ['contentType: object required'];
    $type = $record['contentType'] ?? null;
    if (!is_string($type) || catalogType($type) === null) $errors[] = 'contentType: one of ' . implode(', ', array_keys(catalogTypes()));
    if (!is_string($record['originalId'] ?? null) || $record['originalId'] === '') $errors[] = 'originalId: required';
    foreach (array_keys($record) as $key) {
        if (in_array($key, ['contentType', 'originalId', 'expectedRevision', 'id', 'publicationStatus', 'scientificReviewStatus'], true)) continue;
        if (!in_array($key, catalogEditableFields(), true)) $errors[] = 'unknown field: ' . $key;
    }
    if (isset($record['publicationStatus']) && !in_array($record['publicationStatus'], CATALOG_PUBLICATION_STATUSES, true)) {
        $errors[] = 'publicationStatus: one of ' . implode(', ', CATALOG_PUBLICATION_STATUSES);
    }
    if (isset($record['scientificReviewStatus']) && !in_array($record['scientificReviewStatus'], CATALOG_REVIEW_STATUSES, true)) {
        $errors[] = 'scientificReviewStatus: one of ' . implode(', ', CATALOG_REVIEW_STATUSES);
    }
    foreach (['title', 'description'] as $field) {
        if (isset($record[$field]) && !is_array($record[$field])) $errors[] = $field . ': object {ar,en}';
    }
    foreach (['topics', 'keywords', 'learningObjectives', 'prerequisites', 'availableLanguages', 'availableMedia', 'sourceReferences'] as $field) {
        if (isset($record[$field]) && (!is_array($record[$field]) || !array_is_list($record[$field]))) $errors[] = $field . ': list';
    }
    if (isset($record['difficultyLevel']) && $record['difficultyLevel'] !== null && !in_array($record['difficultyLevel'], CATALOG_DIFFICULTY_LEVELS, true)) {
        $errors[] = 'difficultyLevel: one of ' . implode(', ', CATALOG_DIFFICULTY_LEVELS);
    }
    if (isset($record['estimatedReadingDuration']) && $record['estimatedReadingDuration'] !== null && (!is_int($record['estimatedReadingDuration']) || $record['estimatedReadingDuration'] < 0)) {
        $errors[] = 'estimatedReadingDuration: whole minutes, or null';
    }
    foreach (['actualAudioDuration', 'actualVideoDuration'] as $field) {
        if (isset($record[$field]) && $record[$field] !== null && (!is_int($record[$field]) || $record[$field] < 0)) $errors[] = $field . ': whole seconds, or null';
    }
    if (array_key_exists('publicEligibility', $record) && $record['publicEligibility'] !== null && !is_bool($record['publicEligibility'])) {
        $errors[] = 'publicEligibility: true, false or null';
    }
    return $errors;
}

/** Writes a metadata overlay row and a revision. Never touches the source record. */
function catalogSaveMetadata(PDO $db, string $actor, array $record, bool $requireRevision = false): array
{
    $errors = catalogValidateMetadata($record);
    if ($errors !== []) return ['saved' => false, 'errors' => $errors];
    catalogTables($db);
    $type = (string) $record['contentType'];
    $id = (string) $record['originalId'];
    $expected = $record['expectedRevision'] ?? null;
    $existing = $db->prepare('SELECT body, revision FROM catalog_metadata WHERE content_type = ? AND original_id = ?');
    $existing->execute([$type, $id]);
    $current = $existing->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($current !== null && $requireRevision && !is_int($expected)) {
        return ['saved' => false, 'conflict' => true, 'currentRevision' => (int) $current['revision'],
            'errors' => ['expectedRevision: required when metadata already exists (current revision ' . (int) $current['revision'] . ')']];
    }
    if (is_int($expected) && $current !== null && (int) $current['revision'] !== $expected) {
        return ['saved' => false, 'conflict' => true, 'currentRevision' => (int) $current['revision'],
            'errors' => ['expectedRevision: the metadata is at revision ' . (int) $current['revision']]];
    }
    $body = [];
    foreach (catalogEditableFields() as $field) if (array_key_exists($field, $record)) $body[$field] = $record[$field];
    foreach (['publicationStatus', 'scientificReviewStatus'] as $field) if (array_key_exists($field, $record)) $body[$field] = $record[$field];
    $revision = $current === null ? 1 : (int) $current['revision'] + 1;
    $canonical = catalogCanonicalId($type, $id);
    $db->prepare('INSERT INTO catalog_metadata (content_type, original_id, canonical_id, section_id, parent_id, body, revision, updated_at, updated_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(content_type, original_id) DO UPDATE SET section_id = excluded.section_id, parent_id = excluded.parent_id,
            body = excluded.body, revision = excluded.revision, updated_at = excluded.updated_at, updated_by = excluded.updated_by')
        ->execute([$type, $id, $canonical, $record['sectionId'] ?? null, $record['parentId'] ?? null, catalogJson($body), $revision, time(), $actor]);
    if (function_exists('audit')) audit($db, $actor, 'catalog_metadata_save', 'catalog', $canonical);
    catalogCacheClear($db);
    return ['saved' => true, 'canonicalId' => $canonical, 'revision' => $revision];
}

/** Metadata revisions of one record. */
function catalogRevisions(PDO $db, string $type, string $id): array
{
    catalogTables($db);
    $row = $db->prepare('SELECT * FROM catalog_metadata WHERE content_type = ? AND original_id = ?');
    $row->execute([$type, $id]);
    $current = $row->fetch(PDO::FETCH_ASSOC);
    return $current === false ? [] : [['revision' => (int) $current['revision'], 'at' => (int) $current['updated_at'],
        'by' => (string) $current['updated_by'], 'body' => json_decode((string) $current['body'], true)]];
}

/** A stable hash of a payload, for confirmation tokens. */
function catalogPayloadHash(array $payload): string
{
    return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
