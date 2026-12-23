<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/diff.php';
require_once __DIR__ . '/library-catalog.php';
require_once __DIR__ . '/articles-m4.php';
require_once __DIR__ . '/hadith-providers.php';
require_once __DIR__ . '/quran-m4.php';
require_once __DIR__ . '/defaults-m4.php';
require_once __DIR__ . '/worship-m4.php';

/*
 * M4-04: the preview and confirmation that stand in front of what the library publication changes for readers.
 *
 * The library is published as ONE payload (series, seasons, aliases, covers, articles, the Hadith provider, and the content
 * of the other batches). This file binds the publication to a confirmation whenever the difference between the draft and the
 * live payload touches what batch 04 owns:
 *     series     appearance.sections (series, seasons, episodes, aliases, covers, order), storyProphets, stories
 *     articles   library.articles, library.articleCategories
 *     provider   library.hadithProvider
 *     quran      library.quran as readers receive it (installed-edition availability, reciter details, translations; proposals and fonts are private drafts and not a difference), reciters
 *     worship    adhkar, routines, supplications, Hisn topics, merits, the Names (as published), the zakat presets and the new tasbih/khatma defaults (library.worship as readers receive it; reviews and Hisn history are private)
 *     defaults   library.defaults as readers receive it (reading, memorising, playback, regional prayer, qibla guidance, calendar) and app.ramadan (the Ramadan journey dates)
 *     other      everything else in the payload (app settings, announcement, colours, widgets, story titles, library cards), so no reader-visible difference can pass without a preview (M4-09)
 *     texts      the readable episode texts, which are published together with the library (M4-09)
 * A publication that changes none of these changes nothing a reader can see.
 * The confirmation is the shared M4-PRE token: single use, short life, owner only, bound on the server to the draft revision,
 * the files and covers it pins, its dependencies, the live payload, the renderer, the audience and the embargo dates, and
 * checked again inside the publication's own transaction.
 *
 * The same file holds the second live-changing action of this batch: showing or hiding prophet-story recordings.
 */

const LIBRARY_M4_DOMAIN = 'library.content';
const LIBRARY_M4_SUBJECT = 'library';
const LIBRARY_M4_RENDERER = 'library-content/1';
const LIBRARY_STORY_DOMAIN = 'library.story';
const LIBRARY_STORY_RENDERER = 'library-story/1';

/** The slice of a payload one area is about. */
function libraryM4Slice(?array $payload, string $area): mixed
{
    $payload ??= [];
    return match ($area) {
        'series' => ['sections' => $payload['appearance']['sections'] ?? null, 'storyProphets' => $payload['storyProphets'] ?? null, 'stories' => $payload['stories'] ?? null],
        'articles' => ['articles' => $payload['library']['articles'] ?? null, 'categories' => $payload['library']['articleCategories'] ?? null],
        'provider' => $payload['library']['hadithProvider'] ?? null,
        'defaults' => ['defaults' => defaultsPublic($payload), 'ramadan' => $payload['app']['ramadan'] ?? null],   // as readers receive it; the Ramadan journey dates are read by the installed app
        'worship' => ['adhkar' => $payload['adhkar'] ?? null, 'duas' => $payload['duas'] ?? null, 'dailyDuas' => $payload['dailyDuas'] ?? null, 'names' => $payload['library']['names'] ?? null, 'worship' => worshipPublic($payload)],
        'quran' => ['quran' => quranResourcesPublic($payload), 'reciters' => $payload['reciters'] ?? null],   // private drafts (proposals, fonts) are not a change readers can see
        'other' => libraryM4Other($payload),
        default => throw new InvalidArgumentException('Unknown area'),
    };
}

/** The payload without what the other areas own, the frozen legacy fiqh (a publication never changes it) and the private drafts. */
function libraryM4Other(array $payload): array
{
    unset($payload['appearance']['sections'], $payload['storyProphets'], $payload['stories'], $payload['adhkar'], $payload['duas'], $payload['dailyDuas'], $payload['reciters'], $payload['app']['ramadan']);
    foreach (['articles', 'articleCategories', 'hadithProvider', 'quran', 'defaults', 'worship', 'names', 'fiqh'] as $key) unset($payload['library'][$key]);
    foreach (['appearance', 'app', 'library'] as $key) if (($payload[$key] ?? null) === []) unset($payload[$key]);
    return $payload;
}

/** Episode texts whose draft differs from the published text: [draft side, published side]. */
function libraryM4Texts(?PDO $db): array
{
    if ($db === null) return [[], []];
    episodeTextsTable($db);
    $rows = $db->query("SELECT series, episode, draft_ar, draft_en, published_ar, published_en FROM episode_texts
        WHERE draft_ar IS NOT COALESCE(published_ar, '') OR draft_en IS NOT COALESCE(published_en, '') ORDER BY series, episode")->fetchAll(PDO::FETCH_NUM);
    return [array_map(static fn (array $r): array => [$r[0], $r[1], hash('sha256', $r[2] . "\0" . $r[3])], $rows), array_map(static fn (array $r): array => [$r[0], $r[1], hash('sha256', $r[4] . "\0" . $r[5])], $rows)];
}

/** The areas in which the draft differs from what readers have; with [$db] the episode texts count too. */
function libraryM4Areas(array $draft, ?array $published, ?PDO $db = null): array
{
    $out = [];
    foreach (['series', 'articles', 'provider', 'quran', 'defaults', 'worship', 'other'] as $area) {
        if (m4PreviewCanonical(libraryM4Slice($draft, $area)) !== m4PreviewCanonical(libraryM4Slice($published, $area))) $out[] = $area;
    }
    if (libraryM4Texts($db)[0] !== []) $out[] = 'texts';
    return $out;
}

/** Everything that would stop the publication, as the publication itself would find it. Empty means it can go ahead. */
function libraryM4Blockers(array $draft, ?array $published): array
{
    $out = [];
    $checks = [
        static fn () => libraryAssertPlaybackStable($draft, $published),
        static function () use ($draft): void {
            if (($c = libraryAliasCollisions($draft)) !== []) throw new InvalidArgumentException('تعارض في أسماء السلاسل القديمة: «' . $c[0]['name'] . '».');
        },
        static fn () => articleValidatePublication($draft, $published),
        static function () use ($draft): void {
            if (isset($draft['library']['hadithProvider'])) hadithProviderValidate($draft['library']['hadithProvider']);
        },
    ];
    // Only when this publication changes the Quran settings: an older, untouched problem must not stop unrelated content.
    if (in_array('quran', libraryM4Areas($draft, $published), true)) foreach (quranResourcesProblems($draft) as $problem) $out[] = $problem;
    if (in_array('defaults', libraryM4Areas($draft, $published), true)) foreach (defaultsProblems($draft) as $problem) $out[] = $problem;
    if (in_array('worship', libraryM4Areas($draft, $published), true)) foreach (worshipProblems($draft, $published) as $problem) $out[] = $problem;
    foreach ($checks as $check) {
        try { $check(); } catch (InvalidArgumentException $failure) { $out[] = $failure->getMessage(); }
    }
    return $out;
}

/** The embargo dates the publication carries: every approved article that is not yet allowed or becomes allowed later. */
function libraryM4Schedule(array $draft): array
{
    $out = [];
    foreach ($draft['library']['articles'] ?? [] as $row) {
        $life = articleLifecycleOf($row);
        if (!$life['legacy'] && $life['notBefore'] !== null) $out[] = [(string) ($row['id'] ?? ''), $life['notBefore']];
    }
    sort($out);
    return $out;
}

/** Files and covers the publication pins: a change in any of them makes an old confirmation useless. */
function libraryM4Assets(array $draft): array
{
    $files = [];
    foreach (libraryPlaybackKeys($draft) as $key => $row) {
        foreach ($row['files'] as $format => $file) $files[$key . '|' . $format] = $file;
    }
    $covers = [];
    foreach (libraryLinkSections($draft) as $section) {
        $covers['section:' . $section['id']] = $section['cover'] ?? null;
        foreach ($section['seasons'] ?? [] as $season) $covers['season:' . $section['id'] . ':' . ($season['id'] ?? '')] = $season['cover'] ?? null;
    }
    foreach ($draft['library']['articles'] ?? [] as $row) $covers['article:' . ($row['id'] ?? '')] = $row['coverImage'] ?? null;
    ksort($files);
    ksort($covers);
    return ['files' => $files, 'covers' => array_filter($covers, static fn ($c): bool => $c !== null && $c !== ''), 'portraits' => quranM4Portraits($draft), 'mushafs' => quranHostedAssets($draft)];
}

/** True when a picture that readers SEE differs from the live one: a series or season cover, or an article's cover. */
function libraryM4VisualChange(array $draft, ?array $published): bool
{
    if (libraryCoverChanges($draft, $published) !== []) return true;
    if (quranM4Portraits($draft) !== quranM4Portraits($published)) return true;   // a reciter's portrait is a picture readers see
    // Colours restyle every screen of the installed app (a first publication replaces nothing).
    if ($published !== null) foreach (['theme', 'palettes'] as $look) {
        if (m4PreviewCanonical($draft['appearance'][$look] ?? null) !== m4PreviewCanonical($published['appearance'][$look] ?? null)) return true;
    }
    $was = array_column($published['library']['articles'] ?? [], 'coverImage', 'id');
    foreach ($draft['library']['articles'] ?? [] as $row) {
        if (($row['coverImage'] ?? null) !== ($was[$row['id'] ?? ''] ?? null)) {
            $life = articleLifecycleOf($row);
            if ($life['state'] === 'approved' || $life['legacy']) return true;   // an unapproved draft's cover is not shown to anyone
        }
    }
    return false;
}

/** The facts the confirmation binds to, recomputed from the live state whenever the publication runs. */
function libraryM4Parts(array $draft, ?array $published, int $revision, ?PDO $db = null): array
{
    $areas = libraryM4Areas($draft, $published);
    [$texts, $liveTexts] = libraryM4Texts($db);
    return [
        'revision' => ['draftRevision' => $revision, 'texts' => $texts, 'areas' => $areas, 'draft' => hash('sha256', m4PreviewCanonical(array_map(static fn (string $a): mixed => libraryM4Slice($draft, $a), $areas)))],
        'assets' => libraryM4Assets($draft),
        'dependencies' => ['collisions' => libraryAliasCollisions($draft), 'removed' => array_keys(array_diff_key($published === null ? [] : libraryPlaybackKeys($published), libraryPlaybackKeys($draft))),
            'provider' => $draft['library']['hadithProvider'] ?? null,
            'quran' => ['readerCatalog' => array_keys(quranReaderCatalog()), 'editions' => array_keys(quranFixedEditions()), 'translations' => array_keys(quranTranslations())],
            'defaults' => ['methods' => array_keys(defaultsMethods()), 'countries' => defaultsCountries(), 'occasions' => array_keys(defaultsOccasions()), 'limits' => defaultsLimits()],
            'worship' => ['limits' => worshipLimits(), 'currencies' => WORSHIP_CURRENCIES, 'topics' => WORSHIP_DUA_TOPICS, 'surahs' => array_sum(worshipAyahCounts())]],
        'liveBase' => hash('sha256', m4PreviewCanonical([array_map(static fn (string $a): mixed => libraryM4Slice($published, $a), $areas), $liveTexts])),
        'renderer' => ['id' => LIBRARY_M4_RENDERER, 'visualChange' => libraryM4VisualChange($draft, $published)],
        'audience' => ['readers' => ['shipped-app', 'newer-app', 'web'], 'locales' => ['ar', 'en']],
        'schedule' => libraryM4Schedule($draft),
    ];
}

function libraryM4Actor(?array $user): string
{
    return 'user:' . (int) ($user['id'] ?? 0);
}

/**
 * Called by the publication, INSIDE its transaction, before anything is written: when the draft touches this batch's areas,
 * the confirmation must match what is about to be published. Without it, or after any change, nothing is published.
 */
function libraryM4Gate(PDO $db, ?array $user, string $token, array $draft, ?array $published, int $revision, ?int $now = null): void
{
    if (libraryM4Areas($draft, $published, $db) === []) return;
    if ($token === '') throw new InvalidArgumentException('هذا النشر يغيّر السلاسل أو المقالات أو مزوّد الحديث أو موارد القرآن (الطبعات والقراء والترجمات)؛ اعرض «معاينة النشر» وأكّدها أولًا.');
    m4PreviewConsume($db, libraryM4Actor($user), $token, LIBRARY_M4_DOMAIN, LIBRARY_M4_SUBJECT, 'publish', libraryM4Parts($draft, $published, $revision, $db), $now);
}

/** After a successful publication: no unused confirmation of the library outlives what it described. */
function libraryM4Finish(PDO $db, ?int $now = null): void
{
    m4PreviewRevokeSubject($db, LIBRARY_M4_DOMAIN, LIBRARY_M4_SUBJECT, $now);
}

/** What changes in the series, seasons and episodes, in terms an owner and a reviewer can read. */
function libraryM4SeriesChanges(array $draft, ?array $published, array $transcripts): array
{
    $was = array_column($published === null ? [] : libraryLinkSections($published), null, 'id');
    $now = array_column(libraryLinkSections($draft), null, 'id');
    $out = ['added' => [], 'removed' => [], 'changed' => [], 'orderChanged' => [], 'aliases' => [], 'covers' => libraryCoverChanges($draft, $published),
        'playbackAdded' => [], 'playbackRemoved' => libraryRemovalImpact($draft, $published, $transcripts), 'playbackUnchanged' => 0];
    foreach ($now as $id => $section) {
        if (!isset($was[$id])) { $out['added'][] = $id; continue; }
        if (m4PreviewCanonical($section) !== m4PreviewCanonical($was[$id])) $out['changed'][] = $id;
        if (($section['aliases'] ?? []) !== ($was[$id]['aliases'] ?? [])) $out['aliases'][$id] = ['before' => $was[$id]['aliases'] ?? [], 'after' => $section['aliases'] ?? []];
        $seasonsNow = array_column($section['seasons'] ?? [], null, 'id');
        $seasonsWas = array_column($was[$id]['seasons'] ?? [], null, 'id');
        // Order is compared among what both sides have, so adding or removing one does not look like a reordering.
        if (array_values(array_intersect(array_keys($seasonsNow), array_keys($seasonsWas))) !== array_values(array_intersect(array_keys($seasonsWas), array_keys($seasonsNow)))) {
            $out['orderChanged'][] = $id . ' (المواسم)';
        }
        foreach ($seasonsNow as $seasonId => $season) {
            if (!isset($seasonsWas[$seasonId])) continue;
            $order = static fn (array $s): array => array_map(static fn (array $e): string => (string) ($e['id'] ?? ''), libraryDisplayOrder($s));
            $a = $order($season);
            $b = $order($seasonsWas[$seasonId]);
            if (array_values(array_intersect($a, $b)) !== array_values(array_intersect($b, $a))) $out['orderChanged'][] = $id . ' / ' . $seasonId;
        }
    }
    foreach (array_keys($was) as $id) if (!isset($now[$id])) $out['removed'][] = $id;
    $before = $published === null ? [] : libraryPlaybackKeys($published);
    foreach (libraryPlaybackKeys($draft) as $key => $row) {
        if (!isset($before[$key])) $out['playbackAdded'][] = ['playbackKey' => $key, 'files' => $row['files']];
        elseif ($before[$key]['files'] === $row['files']) $out['playbackUnchanged']++;
    }
    return $out;
}

/** The articles that differ, with what each reader gets before and after, now and when the embargo ends. */
function libraryM4ArticleChanges(array $draft, ?array $published, int $now): array
{
    $was = array_column($published['library']['articles'] ?? [], null, 'id');
    $out = [];
    foreach ($draft['library']['articles'] ?? [] as $row) {
        $id = (string) ($row['id'] ?? '');
        $before = $was[$id] ?? null;
        if ($before !== null && m4PreviewCanonical($before) === m4PreviewCanonical($row)) continue;
        $life = articleLifecycleOf($row);
        $times = ['now' => $now];
        if ($life['notBefore'] !== null && $life['notBefore'] > $now) $times['atNotBefore'] = $life['notBefore'];
        $reading = [];
        foreach ($times as $label => $at) $reading[$label] = ['before' => $before === null ? null : articleM4Reading($before, $at), 'after' => articleM4Reading($row, $at)];
        $out[] = ['id' => $id, 'change' => $before === null ? 'new' : 'changed', 'state' => $life['legacy'] ? 'legacy' : $life['state'], 'notBefore' => $life['notBefore'], 'reading' => $reading];
    }
    foreach ($was as $id => $row) {
        if (articleM4Find($draft, (string) $id) === null) $out[] = ['id' => (string) $id, 'change' => 'removed', 'state' => articleLifecycleOf($row)['state'], 'notBefore' => null, 'reading' => []];
    }
    return $out;
}

/** The Hadith provider choice and what it does when the sources misbehave (sample state, no network). */
function libraryM4ProviderChange(array $draft, ?array $published, int $now): ?array
{
    $after = $draft['library']['hadithProvider'] ?? null;
    $before = $published['library']['hadithProvider'] ?? null;
    if (m4PreviewCanonical($after) === m4PreviewCanonical($before)) return null;
    $scenarios = [];
    if ($after !== null) {
        try {
            $choice = hadithProviderValidate($after);
            $primary = $choice['primary'];
            $scenarios = [
                'الجميع يعمل' => hadithProviderResolve($choice, [], [], true, $now),
                'تعطّل المزوّد الأساسي مع نسخة مخزّنة منشورة' => hadithProviderResolve($choice, [$primary => 'down'], [['provider' => 'hadeethenc', 'status' => 'published', 'fetchedAt' => $now - 86400]], false, $now),
                'انتهت المهلة بلا نسخة ولا حزمة' => hadithProviderResolve($choice, [$primary => 'timeout', (string) $choice['secondary'] => 'timeout'], [], false, $now),
            ];
        } catch (InvalidArgumentException) {
            $scenarios = [];
        }
    }
    return ['before' => $before, 'after' => $after, 'public' => hadithProviderPublic($draft), 'scenarios' => $scenarios];
}

/**
 * The preview in front of a library publication. Writes only the single-use confirmation, and only when nothing blocks the
 * publication and the server's table allows its final publication.
 */
function libraryM4Preview(PDO $db, array $user, ?int $now = null): array
{
    $now ??= time();
    $row = $db->query('SELECT draft, revision, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if ($row === false) throw new RuntimeException('Library is not initialized');
    $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null;
    $revision = (int) $row['revision'];
    require_once __DIR__ . '/publication-jobs.php';
    $draft = publicationHold($db, $draft, $published);   // M5-04: an item with a schedule waits for its own time
    $areas = libraryM4Areas($draft, $published, $db);
    $transcripts = libraryTranscriptIndex($db);
    $parts = libraryM4Parts($draft, $published, $revision, $db);
    $blockers = libraryM4Blockers($draft, $published);
    $publication = m4PreviewVerdict($db, libraryM4Actor($user), LIBRARY_M4_DOMAIN, LIBRARY_M4_SUBJECT, 'publish', $parts, $now);
    $issued = null;
    if ($areas !== [] && $blockers === [] && $publication['allowed']) $issued = m4PreviewIssue($db, libraryM4Actor($user), LIBRARY_M4_DOMAIN, LIBRARY_M4_SUBJECT, 'publish', $parts, $now);
    return ['areas' => $areas, 'revision' => $revision, 'blockers' => $blockers, 'series' => libraryM4SeriesChanges($draft, $published, $transcripts),
        'articles' => libraryM4ArticleChanges($draft, $published, $now), 'provider' => libraryM4ProviderChange($draft, $published, $now),
        'quran' => in_array('quran', $areas, true) ? quranM4Changes($draft, $published) : null,
        'defaults' => in_array('defaults', $areas, true) ? defaultsM4Changes($draft, $published, gmdate('Y-m-d', $now)) : null,
        'worship' => in_array('worship', $areas, true) ? worshipM4Changes($draft, $published, gmdate('Y-m-d', $now)) : null,
        'other' => in_array('other', $areas, true) ? libraryDiff(libraryM4Other($published ?? []), libraryM4Other($draft)) : [], 'texts' => in_array('texts', $areas, true) ? episodeTextChanges($db) : [],
        'content' => $draft, 'publication' => $publication, 'confirmation' => $issued, 'parts' => $parts,
        'effect' => 'الحلقات المنشورة تحتفظ برقمها وملفها ونصها ومرجع تشغيلها؛ تغيير الترتيب والأغلفة والأسماء القديمة وحالة المقال بلغة واحدة واختيار المزوّد لا يظهر على التطبيق الحالي إلا بإصدار أحدث.'];
}

// ---- Prophet-story recordings: hiding (archive) and showing (restore, or releasing an upload that waits) -------------------------

/**
 * What hiding ('withdraw') or showing ('publish') the recordings of [$keys] would do, without moving anything.
 *
 * @return array{files: list<array{from: string, to: string}>, problems: list<string>}
 */
function libraryM4StoryPlan(string $mode, string $media, string $archive, array $keys): array
{
    $restore = $mode === 'publish';
    $problems = [];
    $files = [];
    $found = [];
    if ($keys === []) $problems[] = 'حدّد حلقة واحدة على الأقل.';
    foreach ($keys as $key) if (preg_match('/\A[A-Za-z][A-Za-z-]*-[0-9]{1,6}\z/', (string) $key) !== 1) $problems[] = 'اسم حلقة غير صالح.';
    if ($problems !== []) return ['files' => [], 'problems' => array_values(array_unique($problems))];
    foreach (listStoryFiles($restore ? $archive : $media, $restore) as $file) {
        $name = $restore ? substr($file, 18) : $file;
        if (preg_match('/\AMadar-([A-Za-z][A-Za-z-]*-[0-9]{1,6})\.(mp3|mp4)\z/', $name, $m) !== 1 || !in_array($m[1], $keys, true)) continue;
        $found[$m[1]] = true;
        $to = $restore ? $media . '/' . $name : $archive . '/<hex>--' . $name;
        if ($restore && (file_exists($to) || is_link($to))) $problems[] = 'الحلقة ' . $m[1] . ' ظاهرة بالفعل بنفس الاسم؛ أخفِ القديمة أولًا.';
        $files[] = ['from' => ($restore ? $archive : $media) . '/' . $file, 'to' => $to, 'name' => $name];
    }
    foreach ($keys as $key) if (!isset($found[$key])) $problems[] = 'الحلقة ' . $key . ' غير موجودة.';
    return ['files' => $files, 'problems' => array_values(array_unique($problems))];
}

function libraryM4StoryParts(string $mode, string $media, string $archive, array $keys, array $payload): array
{
    sort($keys);
    $plan = libraryM4StoryPlan($mode, $media, $archive, $keys);
    $assets = [];
    foreach ($plan['files'] as $f) $assets[$f['name']] = is_file($f['from']) ? [filesize($f['from']) ?: 0, filemtime($f['from']) ?: 0] : null;
    ksort($assets);
    $live = array_map('strval', listStoryFiles($media, false));
    $held = array_map('strval', listStoryFiles($archive, true));
    sort($live);
    sort($held);
    return [
        'revision' => ['mode' => $mode, 'keys' => $keys],
        'assets' => $assets,
        'dependencies' => ['stories' => array_map(static fn (string $k): ?array => libraryStoryEpisode($k, $payload), $keys)],
        'liveBase' => hash('sha256', m4PreviewCanonical(['live' => $live, 'held' => array_map(static fn (string $f): string => substr($f, 18), $held)])),
        'renderer' => ['id' => LIBRARY_STORY_RENDERER, 'visualChange' => false],
        'audience' => ['readers' => ['shipped-app', 'newer-app'], 'locales' => ['ar', 'en']],
        'schedule' => null,
    ];
}

function libraryM4StorySubject(string $mode, array $keys): string
{
    sort($keys);
    return substr(hash('sha256', $mode . '|' . implode(',', $keys)), 0, 32);
}

/** The preview of hiding or showing recordings. Writes only the confirmation, and only when the plan has no problem. */
function libraryM4StoryPreview(PDO $db, array $user, string $mode, array $keys, string $media, string $archive, ?int $now = null): array
{
    $now ??= time();
    if (!in_array($mode, ['withdraw', 'publish'], true)) throw new InvalidArgumentException('إجراء غير معروف.');
    $row = $db->query('SELECT draft FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $payload = $row === false ? [] : json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    $keys = array_values(array_unique(array_map('strval', $keys)));
    sort($keys);
    $plan = libraryM4StoryPlan($mode, $media, $archive, $keys);
    $parts = libraryM4StoryParts($mode, $media, $archive, $keys, $payload);
    $publication = m4PreviewPublication(LIBRARY_STORY_DOMAIN, $mode, $parts);
    $issued = null;
    if ($plan['problems'] === [] && $publication['allowed']) $issued = m4PreviewIssue($db, libraryM4Actor($user), LIBRARY_STORY_DOMAIN, libraryM4StorySubject($mode, $keys), $mode, $parts, $now);
    return ['mode' => $mode, 'keys' => $keys, 'problems' => $plan['problems'], 'impact' => libraryStoryImpact($payload, $keys, libraryTranscriptIndex($db), $mode),
        'files' => array_map(static fn (array $f): string => $f['name'], $plan['files']), 'publication' => $publication, 'confirmation' => $issued];
}

/** Runs the previewed move. The confirmation is checked against the folders as they are NOW; then the files move all or nothing. */
function libraryM4StoryApply(PDO $db, array $user, string $mode, array $keys, string $token, string $media, string $archive, ?int $now = null): int
{
    $now ??= time();
    if (!in_array($mode, ['withdraw', 'publish'], true)) throw new InvalidArgumentException('إجراء غير معروف.');
    $keys = array_values(array_unique(array_map('strval', $keys)));
    sort($keys);
    $row = $db->query('SELECT draft FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $payload = $row === false ? [] : json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
    m4PreviewMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        m4PreviewConsume($db, libraryM4Actor($user), $token, LIBRARY_STORY_DOMAIN, libraryM4StorySubject($mode, $keys), $mode, libraryM4StoryParts($mode, $media, $archive, $keys, $payload), $now);
        $moved = changeStoryBulk($mode === 'publish' ? 'restore_stories' : 'archive_stories', $media, $archive, $keys);
        m4PreviewRevokeSubject($db, LIBRARY_STORY_DOMAIN, libraryM4StorySubject($mode, $keys), $now);
        $db->exec('COMMIT');
    } catch (Throwable $failure) {
        $db->exec('ROLLBACK');
        throw $failure;
    }
    return $moved;
}
