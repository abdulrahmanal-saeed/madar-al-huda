<?php
declare(strict_types=1);
require_once __DIR__.'/m1.php';
require_once __DIR__.'/fiqh-agent.php';
require_once __DIR__.'/articles-agent.php';
require_once __DIR__.'/hadith-agent.php';
require_once __DIR__.'/academy-agent.php';
require_once __DIR__.'/academy-drive-agent.php';
require_once __DIR__.'/agent-limits.php';
require_once __DIR__.'/catalog-agent.php';
require_once __DIR__.'/tafsir-journey-agent.php';
require_once __DIR__.'/journeys-agent.php';
require_once __DIR__.'/widget-content-agent.php';
require_once __DIR__.'/ops-agent.php';
require_once __DIR__.'/episode-texts.php';

/*
 * The ChatGPT connector: an MCP server (Streamable HTTP, plain JSON-RPC over
 * POST) reached at /admin/mcp/<64-hex secret>.
 *
 * ChatGPT's custom-connector dialog offers OAuth or "no authentication", so
 * the secret lives in the address. That is a known cost: the address lands in
 * the web server's log. What keeps it tolerable: only the secret's hash is
 * stored, a key is revoked in one click on the «ChatGPT» page, every call is
 * logged, and a key can do only what is listed below. It edits the DRAFT,
 * through the same functions and checks as the dashboard; it can never
 * publish. Publishing is a request the owner approves on the «ChatGPT» page.
 */

/** Sections the connector may read and edit, and what each holds. */
const AGENT_SECTIONS = [
    'daily' => 'أذكار اليوم (adhkar entries; each belongs to one or more groups such as morning, evening)',
    'merits' => 'فضائل الذكر (merits of remembrance)',
    'daily_duas' => 'دعاء اليوم (independent home screen supplications)',
    'hisn' => 'حصن المسلم (Fortress of the Muslim topics, with their own adhkar)',
    'duas' => 'الأدعية القرآنية (Quranic supplications by topic: verse ranges)',
    'names' => 'أسماء الله الحسنى (the Beautiful Names of Allah)',
    'articles' => 'المقالات (articles)',
    'fiqh' => 'الفقه المقارن القديم (legacy read-only; no edits or publication until migration)',
];

/** The form fields each section's save takes, for the model to read. */
const AGENT_FIELDS = [
    'daily' => [
        'id' => 'New items only: an English id, lowercase letters, digits and dashes, e.g. "my-dua-1".',
        'ar' => 'Arabic title (required).',
        'en' => 'English title (required).',
        'wording' => 'The dhikr text in Arabic. Required unless hadith is given.',
        'meaning' => 'English meaning (optional).',
        'source_ar' => 'Arabic source line shown under the text, e.g. «رواه مسلم» (optional).',
        'source_en' => 'English source line (optional).',
        'hadith' => 'HadeethEnc hadith number to take the text from instead of wording (optional; leave empty when you write the text).',
        'groups' => 'Array of group ids the dhikr appears in, at least one: see list_items daily (groups).',
        'prayers' => 'Optional array, for the after-prayer group only: the prayers it is said after (fajr, dhuhr, asr, maghrib, isha). [] or all five = every prayer. Left out = unchanged.',
        'repeat' => 'Optional JSON list of repetition steps, e.g. [{"unit":"tasbih","count":33}].',
        'quran' => 'Optional JSON list of verse ranges [[surah, first, last]].',
    ],
    'daily_duas' => [
        'id' => 'New items only: English id (lowercase, digits, dashes).',
        'ar' => 'Arabic title (required).', 'en' => 'English title (required).',
        'wording' => 'Exact Arabic supplication text (required).',
        'meaning' => 'English meaning (required).',
        'source_ar' => 'Arabic Quran or authentic hadith reference (required).',
        'source_en' => 'English Quran or authentic hadith reference (required).',
        'drive_url' => 'For an existing dua, pass only this field to save_item to import an MP3 from a downloadable Google Drive file link. You can also call attach_dua_audio.',
    ],
    'merits' => [
        'id' => 'New items only: English id (lowercase, digits, dashes).',
        'ar' => 'Arabic title.', 'en' => 'English title.',
        'wording' => 'Arabic text (required unless hadith).', 'meaning' => 'English meaning (optional).',
        'source_ar' => 'Arabic source line (optional).', 'source_en' => 'English source line (optional).',
        'hadith' => 'HadeethEnc number instead of wording (optional).',
    ],
    'hisn' => [
        'ar' => 'Arabic topic title.', 'en' => 'English topic title.',
        'own_items' => "The topic's own adhkar as text: blocks separated by a line ---; inside a block optional lines «العنوان: …», «المصدر: …», «Title: …», «Source: …», «English: …», every other line is the Arabic text.",
        'chapters' => 'Optional comma-separated Hisn al-Muslim chapter numbers.',
        'hadiths' => 'Optional comma-separated HadeethEnc numbers.',
    ],
    'duas' => [
        'surah' => 'Surah number 1–114.', 'first' => 'First verse.', 'last' => 'Last verse.',
    ],
    'names' => [
        'number' => 'Order number 1–999.',
        'ar' => 'The name without vowel marks.', 'en' => 'English transliteration.',
        'vocalized' => 'The name with vowel marks (optional).',
        'body_ar' => 'Short meaning in Arabic (required).', 'body_en' => 'Short meaning in English (optional).',
        'description_ar' => 'Detailed explanation, Arabic.', 'description_en' => 'Detailed explanation, English.',
        'evidence_ar' => 'Evidence from Quran or Sunnah, Arabic.', 'evidence_en' => 'Evidence, English.',
        'impact_ar' => 'Effect of believing in the name, Arabic.', 'impact_en' => 'Effect, English.',
        'dua_ar' => 'Supplication, Arabic.', 'dua_en' => 'Supplication, English.',
        'source' => 'Optional https source link.',
    ],
    'articles' => [
        'record' => 'Use article_preview_import and article_commit_import for all article draft writes. Bilingual title/body/references and category required for publication; optional external HTTPS source, description, tags, relatedIds, coverImage, order, featured.',
    ],
    'fiqh' => [
        'ar' => 'Arabic title.', 'en' => 'English title.',
        'ar_hanafi' => 'Hanafi position, Arabic (each school optional, at least one).', 'en_hanafi' => 'Hanafi, English.', 'source_hanafi' => 'Hanafi https source.',
        'ar_maliki' => 'Maliki, Arabic.', 'en_maliki' => 'Maliki, English.', 'source_maliki' => 'Maliki source.',
        'ar_shafii' => "Shafi'i, Arabic.", 'en_shafii' => "Shafi'i, English.", 'source_shafii' => "Shafi'i source.",
        'ar_hanbali' => 'Hanbali, Arabic.', 'en_hanbali' => 'Hanbali, English.', 'source_hanbali' => 'Hanbali source.',
    ],
];

class AgentError extends RuntimeException
{
}

/**
 * How ChatGPT publishes: 'chat' - a publish tool that ChatGPT confirms with
 * the owner every time (Always ask); 'dashboard' - only a request the owner
 * approves on the «ChatGPT» page.
 */
function agentPublishMode(PDO $db): string
{
    if (m1Enabled()) return 'dashboard';
    return adminSetting($db, 'agent_publish_mode') === 'dashboard' ? 'dashboard' : 'chat';
}

function agentTables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS agent_keys (
        id INTEGER PRIMARY KEY, label TEXT NOT NULL, key_hash TEXT NOT NULL UNIQUE,
        created_at INTEGER NOT NULL, last_used_at INTEGER, use_count INTEGER NOT NULL DEFAULT 0,
        revoked_at INTEGER
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS agent_log (
        id INTEGER PRIMARY KEY, key_id INTEGER NOT NULL, at INTEGER NOT NULL,
        tool TEXT NOT NULL, ok INTEGER NOT NULL, detail TEXT NOT NULL DEFAULT \'\'
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS admin_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS publish_requests (
        id INTEGER PRIMARY KEY, at INTEGER NOT NULL, key_id INTEGER NOT NULL, label TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT \'\', revision INTEGER NOT NULL, status TEXT NOT NULL DEFAULT \'pending\',
        decided_at INTEGER, decided_by TEXT
    )');
    agentLimitsMigrate($db);
}

/** A new key; the raw secret exists only in this return value. */
function agentKeyCreate(PDO $db, string $label, ?array $limits = null): string
{
    agentTables($db);
    $raw = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO agent_keys (label, key_hash, created_at) VALUES (?, ?, ?)')
        ->execute([mb_substr(trim($label) ?: 'ChatGPT', 0, 60), hash('sha256', $raw), time()]);
    if ($limits !== null) {
        // Validated like any later change; a bad value leaves no half-made key behind.
        try {
            agentLimitsSave($db, (int) $db->lastInsertId(), $limits);
        } catch (Throwable $error) {
            $db->prepare('DELETE FROM agent_keys WHERE key_hash = ?')->execute([hash('sha256', $raw)]);
            throw $error;
        }
    }
    return $raw;
}

function agentKeyVerify(PDO $db, string $raw): ?array
{
    if (strlen($raw) !== 64 || !ctype_xdigit($raw)) {
        return null;
    }
    agentTables($db);
    $query = $db->prepare('SELECT * FROM agent_keys WHERE key_hash = ? AND revoked_at IS NULL');
    $query->execute([hash('sha256', strtolower($raw))]);
    $key = $query->fetch();
    // Finish the read before writing: an open read statement keeps its lock, and requests arriving together would wait for each other ("database is locked").
    $query->closeCursor();
    if ($key === false || !hash_equals((string) $key['key_hash'], hash('sha256', strtolower($raw)))) {
        return null;
    }
    $db->prepare('UPDATE agent_keys SET last_used_at = ?, use_count = use_count + 1 WHERE id = ?')
        ->execute([time(), $key['id']]);
    return $key;
}

function agentLog(PDO $db, array $key, string $tool, bool $ok, string $detail = ''): void
{
    try {
        $db->prepare('INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (?, ?, ?, ?, ?)')
            ->execute([$key['id'], time(), $tool, $ok ? 1 : 0, mb_substr($detail, 0, 300)]);
    } catch (Throwable) {
        // Bookkeeping never costs the caller the request.
    }
}

/** Who a change by this key is recorded as in the audit log. */
function agentActor(array $key): string
{
    return 'ChatGPT · ' . $key['label'];
}

function agentSection(array $args): string
{
    $section = (string) ($args['section'] ?? '');
    if (!isset(AGENT_SECTIONS[$section])) {
        throw new AgentError('Unknown section "' . $section . '". Use one of: ' . implode(', ', array_keys(AGENT_SECTIONS)) . '.');
    }
    return $section;
}

function agentTopic(array $args): string
{
    $topic = (string) ($args['topic'] ?? '');
    if (!isset(topics()[$topic])) {
        throw new AgentError('The duas section needs topic, one of: ' . implode(', ', array_keys(topics())) . '.');
    }
    return $topic;
}

/** The draft's rows of a section, keyed the way the editor keys them. */
function agentRows(array $draft, string $section, string $topic): array
{
    $rows = in_array($section, BOOK_SECTIONS, true)
        ? ($draft['library'][$section] ?? [])
        : contentRows($draft, $section, $topic);
    $keyed = [];
    foreach ($rows as $index => $row) {
        $id = in_array($section, ['daily', 'merits'], true) || in_array($section, BOOK_SECTIONS, true)
            ? (string) ($row['id'] ?? $index)
            : (string) ($row['id'] ?? $index);
        $keyed[$id] = $row;
    }
    return $keyed;
}

function agentSummary(string $section, mixed $row): string
{
    if ($section === 'duas' && is_array($row)) {
        return verseRangeLabel($row);
    }
    $title = is_array($row) ? ($row['title'] ?? []) : [];
    return trim(($title['ar'] ?? '') . ' · ' . ($title['en'] ?? ''), ' ·');
}

/** Runs the dashboard's own save/delete with the given form fields. */
function agentChange(PDO $db, array $key, string $action, string $section, string $topic, array $fields): void
{
    $state = library($db);
    $_POST = array_map(static fn ($value) => is_array($value) ? array_map('strval', $value) : (string) $value, $fields);
    $_POST['revision'] = (string) $state['revision'];
    try {
        updateLibrary($db, $action, require __DIR__ . '/seed.php', $section, $topic,
            ['id' => 0, 'username' => agentActor($key), 'role' => 'editor']);
    } catch (InvalidArgumentException $failure) {
        throw new AgentError($failure->getMessage());
    } catch (JsonException) {
        throw new AgentError('A JSON field (repeat, quran or variants) is not valid JSON.');
    } finally {
        $_POST = [];
    }
    audit($db, agentActor($key), $action, $section, (string) ($fields['original'] ?? $fields['id'] ?? $fields['ar'] ?? ''));
}


/** The connector may inspect custom library sections, but only edit episode titles. */
function agentLibraryId(array $args, string $field): string
{
    $id = $args[$field] ?? null;
    if (!is_string($id) || $id === '' || strlen($id) > 128) {
        throw new AgentError('Invalid or missing ' . $field . '.');
    }
    return $id;
}

function agentLibraryIndexes(array $draft, array $args, bool $withSeason = true): array
{
    $sectionId = agentLibraryId($args, 'section_id');
    foreach ($draft['appearance']['sections'] ?? [] as $i => $section) {
        if (($section['id'] ?? null) !== $sectionId || ($section['kind'] ?? '') !== 'links') continue;
        if (!$withSeason) return [$i];
        $seasonId = agentLibraryId($args, 'season_id');
        foreach ($section['seasons'] ?? [] as $j => $season) {
            if (($season['id'] ?? null) === $seasonId) return [$i, $j];
        }
        throw new AgentError('Season not found. Call list_seasons.');
    }
    throw new AgentError('Custom library section not found. Call list_library_sections.');
}

function agentLibraryTitle(array $row): array
{
    $ar = $row['ar'] ?? null;
    $en = $row['en'] ?? null;
    if (!is_string($ar) || !is_string($en) || trim($ar) === '' || trim($en) === ''
        || strlen(trim($ar)) > 300 || strlen(trim($en)) > 300
        || preg_match('/[\x00-\x1f\x7f]/u', $ar . $en) !== 0) {
        throw new AgentError('Both titles are required, with no control characters and at most 300 UTF-8 bytes each.');
    }
    return ['ar' => trim($ar), 'en' => trim($en)];
}

/** All-or-nothing title update; IDs, numbers, media and all other metadata stay untouched. */
function agentLibraryRename(array $draft, array $args, array $updates): array
{
    if (!array_is_list($updates) || count($updates) < 1 || count($updates) > MAX_SEASON_EPISODES) {
        throw new AgentError('Supply between 1 and 200 episode title updates for one season.');
    }
    [$i, $j] = agentLibraryIndexes($draft, $args);
    $episodes = &$draft['appearance']['sections'][$i]['seasons'][$j]['episodes'];
    $indexes = array_column($episodes ?? [], null, 'id');
    $titles = [];
    foreach ($updates as $row) {
        if (!is_array($row)) throw new AgentError('Invalid episode update.');
        $id = agentLibraryId($row, 'episode_id');
        if (!isset($indexes[$id])) throw new AgentError('Episode not found: ' . $id);
        if (isset($titles[$id])) throw new AgentError('Duplicate episode: ' . $id);
        $titles[$id] = agentLibraryTitle($row);
    }
    foreach ($episodes as &$episode) {
        if (isset($titles[$episode['id']])) {
            $episode['title'] = $titles[$episode['id']];
        }
    }
    unset($episode, $episodes);
    return $draft;
}

/** Use the same transaction and revision guard as updateLibrary, for a narrow title-only patch. */
function agentLibrarySave(PDO $db, array $key, array $args, array $updates): array
{
    $expected = $args['revision'] ?? null;
    if (!is_int($expected) || $expected < 1) throw new AgentError('Read list_episodes and pass its revision.');
    return locked($db, function () use ($db, $key, $args, $updates, $expected): array {
        $state = library($db);
        if ((int) $state['revision'] !== $expected) {
            throw new AgentError('Draft changed. Read list_episodes again and review the titles before retrying.');
        }
        $draft = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
        $next = agentLibraryRename($draft, $args, $updates);
        $changed = $next !== $draft;
        if ($changed) {
            $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')
                ->execute([encode($next)]);
            audit($db, agentActor($key), 'save', 'library_sections',
                $args['section_id'] . ' / ' . $args['season_id'] . ' / ' . count($updates) . ' episode titles');
        }
        return ['saved' => true, 'changed' => $changed, 'count' => count($updates),
            'revision' => $expected + ($changed ? 1 : 0), 'published' => false,
            'note' => 'Titles saved in the draft only. Media and episode numbers are unchanged.'];
    });
}

function agentLibraryTools(): array
{
    $id = ['type' => 'string', 'minLength' => 1, 'maxLength' => 128];
    $section = ['section_id' => $id];
    $season = $section + ['season_id' => $id];
    $target = $season + ['revision' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Revision returned by list_episodes.']];
    $title = ['type' => 'string', 'minLength' => 1, 'maxLength' => 300];
    $row = ['episode_id' => $id, 'ar' => $title, 'en' => $title];
    $schema = static fn (array $props): array => ['type' => 'object',
        'properties' => $props ?: new stdClass(), 'required' => array_keys($props), 'additionalProperties' => false];
    $read = ['readOnlyHint' => true];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false];
    return [
        ['name' => 'list_library_sections', 'description' => 'List custom library sections in the draft (including Seerah), with IDs and titles.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'list_seasons', 'description' => 'List the seasons of a custom library section, with IDs and titles.',
            'inputSchema' => $schema($section), 'annotations' => $read],
        ['name' => 'list_episodes', 'description' => 'List episodes of a season with stable IDs, numbers, bilingual titles, media metadata and the current draft revision.',
            'inputSchema' => $schema($season), 'annotations' => $read],
        ['name' => 'update_episode', 'description' => 'Rename one existing episode in the draft only. Show the owner both proposed titles and get approval before calling. IDs, number and media stay unchanged.',
            'inputSchema' => $schema($target + $row), 'annotations' => $write],
        ['name' => 'bulk_update_episode_titles', 'description' => 'Rename 1–200 existing episodes in one season atomically, in the draft only. Show the owner the complete list and get approval first. Read list_episodes for IDs and revision. No media, numbers or order are changed.',
            'inputSchema' => $schema($target + ['updates' => ['type' => 'array', 'minItems' => 1,
                'maxItems' => MAX_SEASON_EPISODES, 'items' => $schema($row)]]), 'annotations' => $write],
    ];
}

/** Tools for the written text of episodes (prophet stories and library series). */
function agentEpisodeTextTools(): array
{
    $series = ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9-]{0,120}$',
        'description' => 'Series id from list_text_series: a prophet id (e.g. "adam") or "<section_id>-<season_id>".'];
    $episode = ['type' => 'integer', 'minimum' => 1, 'maximum' => 999999, 'description' => 'Episode number.'];
    $text = ['type' => 'string', 'maxLength' => EPISODE_TEXT_MAX_CHARS,
        'description' => 'Plain text. Blank line = new paragraph; "# " heading, "> " quote, "- " bullet, **bold**.'];
    $row = ['series' => $series, 'episode' => $episode, 'text_ar' => $text, 'text_en' => $text];
    $object = static fn (array $props, array $required): array => ['type' => 'object',
        'properties' => $props ?: new stdClass(), 'required' => $required, 'additionalProperties' => false];
    $read = ['readOnlyHint' => true];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    return [
        ['name' => 'list_text_series', 'description' => 'List every series that can carry episode texts (prophet stories, Seerah, Companions and other library seasons), with episode numbers, titles and which episodes already have text.',
            'inputSchema' => $object([], []), 'annotations' => $read],
        ['name' => 'get_episode_text', 'description' => 'Read the draft and published text of one episode.',
            'inputSchema' => $object(['series' => $series, 'episode' => $episode], ['series', 'episode']), 'annotations' => $read],
        ['name' => 'update_episode_text', 'description' => 'Write the readable text of one episode, in the draft only. Show the owner the full text and get approval before calling. text_en is optional; empty text_ar and text_en remove the text on the next publish.',
            'inputSchema' => $object($row, ['series', 'episode', 'text_ar']), 'annotations' => $write],
        ['name' => 'bulk_update_episode_texts', 'description' => 'Write the texts of 1–' . EPISODE_TEXT_BULK_MAX . ' episodes atomically (all or none), in the draft only. Show the owner every text and get approval first.',
            'inputSchema' => $object(['texts' => ['type' => 'array', 'minItems' => 1, 'maxItems' => EPISODE_TEXT_BULK_MAX,
                'items' => $object($row, ['series', 'episode', 'text_ar'])]], ['texts']), 'annotations' => $write],
    ];
}

/** Checks that the series and episode exist before a text is written. */
function agentEpisodeTextTarget(array $catalog, mixed $series, mixed $episode): void
{
    foreach ($catalog as $entry) {
        if ($entry['id'] === $series) {
            if (!array_key_exists((int) $episode, $entry['episodes'])) {
                throw new AgentError('Episode ' . (int) $episode . ' is not in ' . $series . '. Call list_text_series.');
            }
            return;
        }
    }
    throw new AgentError('Unknown series "' . (string) $series . '". Call list_text_series.');
}

function agentTools(string $mode = 'chat'): array
{
    $sectionProp = ['type' => 'string', 'enum' => array_keys(AGENT_SECTIONS)];
    $topicProp = ['type' => 'string', 'enum' => array_keys(topics()), 'description' => 'duas only.'];
    $tools = [
        ...agentLibraryTools(),
        ...agentEpisodeTextTools(),
        ...fiqhAgentTools(),
        ...articleAgentTools(),
        ...hadithAgentTools(),
        ...academyAgentTools(),
        ...academyDriveAgentTools(),
        ...catalogAgentTools(),
        ...qtjAgentTools(),
        ...jrnAgentTools(),
        ...lessonAgentTools(),
        ...widgetContentAgentTools(),
        ...opsAgentTools(),
        [
            'name' => 'list_sections',
            'description' => 'The content sections you can edit, with the fields each one takes. Call this first.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'required' => []],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'list_items',
            'description' => "The items in a section of the DRAFT, with the id to pass to get_item, save_item and delete_item. For duas pass topic. For daily it also lists the groups.",
            'inputSchema' => ['type' => 'object', 'properties' => ['section' => $sectionProp, 'topic' => $topicProp], 'required' => ['section']],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'get_item',
            'description' => 'One item of the draft, in full.',
            'inputSchema' => ['type' => 'object', 'properties' => ['section' => $sectionProp, 'topic' => $topicProp, 'id' => ['type' => 'string']], 'required' => ['section', 'id']],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'save_item',
            'description' => "Add a new item, or change one (pass id), in the DRAFT. Nothing reaches the app until the owner approves a publish. Show the owner the content and get a yes before calling. fields are the section's form fields from list_sections; when changing an item, send every field you want kept (read it with get_item first). For names, fields.bulk may instead hold lines «name | transliteration | meaning_ar | meaning_en | vocalized | description_ar | description_en | evidence_ar | evidence_en | impact_ar | impact_en | dua_ar | dua_en».",
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'section' => $sectionProp, 'topic' => $topicProp,
                    'id' => ['type' => 'string', 'description' => 'The item to change; leave out to add a new one.'],
                    'fields' => ['type' => 'object', 'description' => 'Form fields for the section (see list_sections).'],
                ],
                'required' => ['section', 'fields'],
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false],
        ],
        [
            'name' => 'order_adhkar_group',
            'description' => 'Set which adhkar one daily group (morning, evening, after-prayer…) shows and in what order, in the DRAFT. entries is the whole list of daily ids; one left out leaves the group but stays in the section. Show the owner the order and get a yes before calling.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'group' => ['type' => 'string', 'description' => 'Group id, see list_items daily (groups).'],
                'entries' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 200],
            ], 'required' => ['group', 'entries']],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false],
        ],
        [
            'name' => 'attach_dua_audio',
            'description' => 'Import or replace an MP3 for one existing daily_duas item from a downloadable Google Drive file link. Use list_items (section daily_duas) to find the id. The recording is saved to the draft for later publishing.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string', 'description' => 'The existing daily_duas item id.'],
                'drive_url' => ['type' => 'string', 'description' => 'Shareable Google Drive link to an MP3 file.', 'maxLength' => 2048],
            ], 'required' => ['id', 'drive_url']],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true],
        ],
        [
            'name' => 'delete_item',
            'description' => 'Remove an item from the DRAFT (any item, bundled or added). Confirm with the owner first.',
            'inputSchema' => ['type' => 'object', 'properties' => ['section' => $sectionProp, 'topic' => $topicProp, 'id' => ['type' => 'string']], 'required' => ['section', 'id']],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true],
        ],
        [
            'name' => 'draft_changes',
            'description' => 'What the draft changes compared with what the app has now.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'required' => []],
            'annotations' => ['readOnlyHint' => true],
        ],
        $mode === 'chat' ? [
            'name' => 'publish',
            'description' => "Publish the draft to the app, for every user. Right before calling: call draft_changes, show the owner the list of changes in the chat, and get an explicit yes for publishing. Never publish as part of another request, and never without that yes. The owner keeps this tool on Always ask.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'summary' => ['type' => 'string', 'description' => 'One or two lines on what is being published, for the audit log.'],
            ], 'required' => ['summary']],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true, 'title' => 'Publish to the app'],
        ] : [
            'name' => 'request_publish',
            'description' => "Ask the owner to publish the draft to the app. This does NOT publish: it creates a request the owner approves or rejects on the ChatGPT page of the dashboard, every time. Tell the owner to open the link that comes back.",
            'inputSchema' => ['type' => 'object', 'properties' => ['note' => ['type' => 'string', 'description' => 'A short summary of what changed, for the owner.']], 'required' => []],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false],
        ],
    ];
    return m1Enabled() ? array_values(array_filter($tools, 'm1AgentTool')) : $tools;
}

/**
 * The write tools the restricted connector offers. Each was read down to the rows it writes: it prepares a draft (or
 * the working lists behind one) and leaves everything readers receive as it was. See docs/admin-platform/M5_10_CONNECTOR_TOOLS.md.
 */
const M1_AGENT_WRITES = [
    // Library, episodes, articles, widget lines
    'save_item', 'order_adhkar_group', 'attach_dua_audio', 'update_episode_text', 'bulk_update_episode_texts', 'update_episode',
    'bulk_update_episode_titles', 'article_commit_import', 'request_publish', 'widget_content_add',
    // Follow-up: says that an issue was dealt with, taken or opened again; nothing readers receive
    'issue_mark',
    // Fiqh: a changed source gives the issues that cite it a new draft revision; the published one keeps its own copy
    'fiqh_commit_import', 'fiqh_create_source', 'fiqh_update_source', 'fiqh_bulk_upsert_sources',
    // Hadith
    'hadith_commit_import', 'hadith_commit_relationships', 'hadith_commit_reviews',
    // Academy: drafts, the Drive inventory and its jobs. Media of a lesson learners already have waits for the owner (m1AttachmentAssert)
    'academy_commit_import', 'academy_drive_scan', 'academy_drive_job_step', 'academy_drive_job_control', 'academy_drive_reclassify',
    'academy_drive_import_preview', 'academy_drive_import_commit', 'academy_bulk_import_preview', 'academy_bulk_import_commit',
    'academy_complete_missing', 'academy_media_import_from_drive', 'academy_media_select_active', 'academy_exam_import',
    'academy_activity_backfill', 'academy_ai_submit', 'academy_storage_health',
    // Catalog, topics and relationships. A decision inside the payload is refused (catalogRefuseDecisions); published relationships are owner only
    'catalog_commit_metadata_updates', 'catalog_commit_import', 'catalog_drive_commit_import',
    'topics_commit_upsert', 'topics_commit_content_mapping',
    'relationships_commit_create', 'relationships_commit_update', 'relationships_commit_batch', 'relationships_commit_import',
    'relationships_commit_broken_queue', 'relationships_commit_remediation', 'relationships_commit_remediation_rollback',
];

/** Reviewed and kept out of the restricted connector: a person does these in the dashboard. */
const M1_AGENT_WITHHELD = [
    'publish' => 'changes what readers see',
    'delete_item' => 'removes an item',
    'relationships_commit_archive' => 'takes a relationship out, and the connector cannot bring it back',
    'relationships_commit_rollback' => 'deletes the imported rows and their history',
    'academy_ai_run' => 'sends lesson text to an outside provider and spends its quota',
];

function m1AgentTool(array $tool): bool
{
    if (isset(M1_AGENT_WITHHELD[$tool['name']]) || in_array($tool['name'], ['approve', 'agent_publish_approve'], true)) return false;
    // Fail closed: a write tool in neither list stays hidden until its effects have been reviewed.
    return ($tool['annotations']['readOnlyHint'] ?? false) === true || in_array($tool['name'], M1_AGENT_WRITES, true);
}

function agentCall(PDO $db, array $key, string $tool, array $args): array
{
    if (m1Enabled()) {
        $definition = array_column(agentTools('dashboard'), null, 'name')[$tool] ?? null;
        if (!$definition) throw new AgentError('Tool unavailable in restricted mode.');
        $q = $db->prepare('SELECT scope FROM agent_keys WHERE id=? AND revoked_at IS NULL');
        $q->execute([(int) ($key['id'] ?? 0)]);
        $scope = $q->fetchColumn();
        $q->closeCursor();
        if (!in_array($scope, ['read_only','draft_write'], true)) {
            throw new AgentError('Connector unavailable.');
        }
        if (($definition['annotations']['readOnlyHint'] ?? false) !== true) {
            if ($scope !== 'draft_write' || ($key['scope'] ?? '') !== 'draft_write') {
                throw new AgentError('Draft permission required.');
            }
            m1Log($db, 0, 'connector.' . $tool, (string) $key['id']);
        }
    }
    if (in_array($tool, ['issues_list', 'issue_get', 'issue_mark'], true)) return opsAgentCall($db, $key, $tool, $args);
    if (in_array($tool, ['widget_content_list', 'widget_content_add'], true)) return widgetContentAgentCall($db, $key, $tool, $args);
    if (str_starts_with($tool,'fiqh_')) return fiqhAgentCall($db,$key,$tool,$args);
    if (str_starts_with($tool,'article_')) return articleAgentCall($db,$key,$tool,$args);
    if (str_starts_with($tool,'hadith_')) return hadithAgentCall($db,$key,$tool,$args);
    if (str_starts_with($tool, 'tafsir_journey_')) return qtjAgentCall($db, $key, $tool, $args);
    if (str_starts_with($tool, 'journeys_')) return jrnAgentCall($db, $key, $tool, $args);
    if (str_starts_with($tool, 'lessons_')) return lessonAgentCall($db, $key, $tool, $args);
    if (preg_match('/^(catalog|relationships|topics|knowledge_graph)_/', $tool) === 1) return catalogAgentCall($db, $key, $tool, $args);
    if (in_array($tool, array_column(academyDriveAgentTools(),'name'), true)) return academyDriveAgentCall($db,$key,$tool,$args);
    if (str_starts_with($tool,'academy_')) return academyAgentCall($db,$key,$tool,$args);
    if (in_array($tool, ['list_text_series', 'get_episode_text', 'update_episode_text', 'bulk_update_episode_texts'], true)) {
        $draft = json_decode(library($db)['draft'], true, 64, JSON_THROW_ON_ERROR);
        $catalog = episodeTextCatalog($draft, is_dir(ROOT . '/Prophet Stories') ? ROOT . '/Prophet Stories' : null);
        try {
            switch ($tool) {
                case 'list_text_series':
                    return ['series' => array_map(static function (array $entry) use ($db): array {
                        $texts = episodeTextsFor($db, $entry['id']);
                        return ['id' => $entry['id'], 'kind' => $entry['kind'], 'title' => $entry['title'],
                            'episodes' => array_map(static fn (int $n, string $title): array => [
                                'number' => $n, 'title' => $title,
                                'has_text' => ($texts[$n]['draft_ar'] ?? '') !== '',
                                'published' => ($texts[$n]['published_ar'] ?? null) !== null,
                            ], array_keys($entry['episodes']), array_values($entry['episodes']))];
                    }, $catalog)];
                case 'get_episode_text':
                    agentEpisodeTextTarget($catalog, $args['series'] ?? null, $args['episode'] ?? 0);
                    $row = episodeTextGet($db, (string) $args['series'], (int) $args['episode']);
                    return ['series' => $args['series'], 'episode' => (int) $args['episode'],
                        'draft' => ['ar' => $row['draft_ar'] ?? '', 'en' => $row['draft_en'] ?? ''],
                        'published' => ['ar' => $row['published_ar'] ?? null, 'en' => $row['published_en'] ?? null]];
                case 'update_episode_text':
                    agentEpisodeTextTarget($catalog, $args['series'] ?? null, $args['episode'] ?? 0);
                    $saved = episodeTextSave($db, (string) $args['series'], (int) $args['episode'],
                        (string) ($args['text_ar'] ?? ''), (string) ($args['text_en'] ?? ''), agentActor($key));
                    audit($db, agentActor($key), 'save', 'episode_texts', $saved['series'] . ' · ' . $saved['episode']);
                    return $saved + ['published' => false, 'note' => 'Saved in the draft. It reaches the app after publication.'];
                case 'bulk_update_episode_texts':
                    $rows = $args['texts'] ?? null;
                    if (!is_array($rows)) throw new AgentError('Expected a list of texts.');
                    foreach ($rows as $row) agentEpisodeTextTarget($catalog, $row['series'] ?? null, $row['episode'] ?? 0);
                    $saved = episodeTextSaveMany($db, $rows, agentActor($key));
                    audit($db, agentActor($key), 'save', 'episode_texts', count($saved) . ' texts');
                    return ['saved' => count($saved), 'published' => false,
                        'note' => 'Saved in the draft. They reach the app after publication.'];
            }
        } catch (InvalidArgumentException $failure) {
            throw new AgentError($failure->getMessage());
        }
    }
    $state = library($db);
    $draft = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
    $published = json_decode($state['published'] ?? 'null',true,64,JSON_THROW_ON_ERROR);
    $publishable = fiqhGeneralPublication($draft,$published);
    switch ($tool) {
        case 'list_sections':
            return ['sections' => array_map(
                static fn (string $about, string $section) => ['section' => $section, 'about' => $about, 'fields' => AGENT_FIELDS[$section]],
                AGENT_SECTIONS, array_keys(AGENT_SECTIONS),
            ), 'duas_topics' => topics(), 'custom_library_tools' => array_column(agentLibraryTools(), 'name'),
                'episode_text_tools' => array_column(agentEpisodeTextTools(), 'name'),
                'widget_content_tools' => array_column(widgetContentAgentTools(), 'name'), 'project_issue_tools' => array_column(opsAgentTools(), 'name'),
                'daily_dua_audio_tool' => 'attach_dua_audio', 'structured_fiqh_tools'=>array_column(fiqhAgentTools(),'name'),'article_tools'=>array_column(articleAgentTools(),'name'),'hadith_tools'=>array_column(hadithAgentTools(),'name'),'academy_tools'=>array_column(academyAgentTools(),'name'),'academy_drive_tools'=>array_column(academyDriveAgentTools(),'name'),
                'catalog_graph_tools'=>array_column(catalogAgentTools(),'name')];
        case 'list_library_sections':
            $sections = [];
            foreach ($draft['appearance']['sections'] ?? [] as $section) {
                if (($section['kind'] ?? '') !== 'links') continue;
                $sections[] = ['id' => $section['id'], 'title' => $section['title'],
                    'visible' => $section['visible'] ?? true, 'season_count' => count($section['seasons'] ?? [])];
            }
            return ['sections' => $sections, 'revision' => (int) $state['revision']];
        case 'list_seasons':
            [$i] = agentLibraryIndexes($draft, $args, false);
            $seasons = array_map(static fn (array $season): array => [
                'id' => $season['id'], 'title' => $season['title'], 'episode_count' => count($season['episodes'] ?? []),
            ], $draft['appearance']['sections'][$i]['seasons'] ?? []);
            return ['seasons' => $seasons, 'revision' => (int) $state['revision']];
        case 'list_episodes':
            [$i, $j] = agentLibraryIndexes($draft, $args);
            return ['episodes' => $draft['appearance']['sections'][$i]['seasons'][$j]['episodes'] ?? [],
                'revision' => (int) $state['revision']];
        case 'update_episode':
            return agentLibrarySave($db, $key, $args, [$args]);
        case 'bulk_update_episode_titles':
            if (!is_array($args['updates'] ?? null)) throw new AgentError('Expected a list of updates.');
            return agentLibrarySave($db, $key, $args, $args['updates']);
        case 'list_items':
            $section = agentSection($args);
            $topic = $section === 'duas' ? agentTopic($args) : '';
            $items = [];
            foreach (agentRows($draft, $section, $topic) as $id => $row) {
                $item = ['id' => (string) $id, 'title' => agentSummary($section, $row)];
                if ($section === 'daily_duas') $item['has_recording'] = isset($row['recording']);
                $items[] = $item;
            }
            $out = ['section' => $section, 'count' => count($items), 'items' => $items];
            if ($section === 'daily') {
                $out['groups'] = array_map(static fn (array $g) => ['id' => $g['id'], 'title' => $g['title']['ar'] ?? $g['id']], $draft['adhkar']['daily']['groups'] ?? []);
            }
            return $out;
        case 'get_item':
            $section = agentSection($args);
            $topic = $section === 'duas' ? agentTopic($args) : '';
            $rows = agentRows($draft, $section, $topic);
            $id = (string) ($args['id'] ?? '');
            if (!array_key_exists($id, $rows)) {
                throw new AgentError('No item "' . $id . '" in ' . $section . '. Use list_items.');
            }
            $item = ['id' => $id, 'item' => $rows[$id]];
            if ($section === 'daily') {
                $item['groups'] = array_values(array_map(static fn (array $g) => $g['id'], array_filter(
                    $draft['adhkar']['daily']['groups'] ?? [], static fn (array $g) => in_array($id, $g['entries'] ?? [], true),
                )));
            }
            return $item;
        case 'save_item':
            $section = agentSection($args);
            if ($section === 'fiqh') throw new AgentError('Legacy fiqh is read-only pending migration.');
            if ($section === 'articles') throw new AgentError('Use article_preview_import and article_commit_import to protect article fields and revision.');
            $topic = $section === 'duas' ? agentTopic($args) : '';
            $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
            $id = (string) ($args['id'] ?? '');
            if ($id !== '' && !array_key_exists($id, agentRows($draft, $section, $topic))) {
                throw new AgentError('No item "' . $id . '" to change in ' . $section . '. Leave id out to add a new one.');
            }
            if ($section === 'daily_duas' && array_key_exists('drive_url', $fields)) {
                if ($id === '' || count($fields) !== 1) {
                    throw new AgentError('To import a recording through save_item, pass the existing id and only the drive_url field.');
                }
                return agentCall($db, $key, 'attach_dua_audio', ['id' => $id, 'drive_url' => $fields['drive_url']]);
            }
            unset($fields['original'], $fields['revision'], $fields['action'], $fields['csrf']);
            agentChange($db, $key, 'save', $section, $topic, ['original' => $id] + $fields);
            return ['saved' => true, 'section' => $section, 'note' => 'Saved in the draft. Call request_publish when the owner wants it in the app.'];
        case 'order_adhkar_group':
            $entries = $args['entries'] ?? null;
            if (!is_array($entries) || !array_is_list($entries) || array_filter($entries, static fn ($e) => !is_string($e) || preg_match('/\R/', $e)) !== []) {
                throw new AgentError('entries must be a list of daily ids.');
            }
            $group = array_column($draft['adhkar']['daily']['groups'] ?? [], null, 'id')[(string) ($args['group'] ?? '')] ?? null;
            if ($group === null) throw new AgentError('Unknown group. See list_items daily (groups).');
            agentChange($db, $key, 'save', 'adhkar_groups', '', ['original' => $group['id'], 'group' => $group['id'],
                'title_ar' => $group['title']['ar'], 'title_en' => $group['title']['en'], 'entries' => implode("\n", $entries)]);
            return ['saved' => true, 'group' => $group['id'], 'before' => $group['entries'], 'after' => $entries];
        case 'attach_dua_audio':
            $id = $args['id'] ?? null;
            $link = $args['drive_url'] ?? null;
            if (!is_string($id) || $id === '' || !is_string($link) || $link === '' || strlen($link) > 2048) {
                throw new AgentError('Pass an existing daily dua id and a downloadable Google Drive MP3 link.');
            }
            if (!array_key_exists($id, agentRows($draft, 'daily_duas', ''))) {
                throw new AgentError('No daily dua with this id in the draft. Use list_items (daily_duas).');
            }
            $actor = ['id' => 0, 'username' => agentActor($key), 'role' => 'editor'];
            set_time_limit(120);
            try {
                importDailyDuaAudio(
                    $db, require __DIR__ . '/seed.php', (int) $state['revision'], $id, $link, $actor,
                    function () use ($db, $key, $actor): array {
                        $access = $db->prepare('SELECT 1 FROM agent_keys WHERE id = ? AND revoked_at IS NULL');
                        $access->execute([$key['id']]);
                        if (!$access->fetchColumn()) {
                            throw new InvalidArgumentException('This connector no longer has access.');
                        }
                        return $actor;
                    },
                );
            } catch (InvalidArgumentException $failure) {
                throw new AgentError($failure->getMessage());
            }
            audit($db, agentActor($key), 'save', 'daily_duas', $id . ' · Drive MP3');
            return ['saved' => true, 'id' => $id, 'published' => false,
                'note' => 'Recording saved in the draft. It reaches the app after publication.'];
        case 'delete_item':
            $section = agentSection($args);
            if ($section==='articles') throw new AgentError('Article deletion is available from the dashboard only.');
            if ($section === 'fiqh') throw new AgentError('Legacy fiqh is read-only pending migration.');
            $topic = $section === 'duas' ? agentTopic($args) : '';
            $id = (string) ($args['id'] ?? '');
            if (!array_key_exists($id, agentRows($draft, $section, $topic))) {
                throw new AgentError('No item "' . $id . '" in ' . $section . '.');
            }
            agentChange($db, $key, 'delete', $section, $topic, ['original' => $id]);
            return ['deleted' => true, 'note' => 'Removed from the draft.'];
        case 'draft_changes':
            $changes = array_merge(libraryDiff($published,$publishable), episodeTextChanges($db));
            return ['changes' => count($changes), 'lines' => array_slice($changes, 0, 80)];
        case 'publish':
            // Article changes require the existing dashboard approval, not a chat-side publish.
            if (articleChangesPending($draft,$published))
                throw new AgentError('Article changes require request_publish and dashboard approval.');
            if (agentPublishMode($db) !== 'chat') {
                throw new AgentError('Publishing from ChatGPT is turned off. Use request_publish; the owner approves it in the dashboard.');
            }
            if (!fiqhGeneralChanged($draft,$published) && !episodeTextsDirty($db)) {
                throw new AgentError('The draft has no changes to publish.');
            }
            // A tool call cannot look at a before/after: every publication needs the owner's previewed confirmation.
            throw new AgentError('Publishing changes what readers see, so it needs a preview and a one-time confirmation in the dashboard. Use request_publish; the owner previews and approves it there. Nothing was published.');
        case 'request_publish':
            if (!fiqhGeneralChanged($draft,$published) && !episodeTextsDirty($db)) {
                throw new AgentError('The draft has no changes to publish.');
            }
            $db->prepare('UPDATE publish_requests SET status = ? WHERE status = ?')->execute(['superseded', 'pending']);
            $db->prepare('INSERT INTO publish_requests (at, key_id, label, note, revision) VALUES (?, ?, ?, ?, ?)')
                ->execute([time(), $key['id'], $key['label'], mb_substr(trim((string) ($args['note'] ?? '')), 0, 1000), $state['revision']]);
            $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?: 'quran.abdulrahmanalsaeed.com';
            return ['requested' => true, 'published' => false,
                'approve_at' => 'https://' . $host . '/admin/?section=chatgpt',
                'note' => 'Waiting for the owner to approve on the ChatGPT page of the dashboard. Nothing is published until then.'];
    }
    throw new AgentError('No tool named "' . $tool . '".');
}

/** SQLite gave up waiting for a lock (SQLITE_BUSY / SQLITE_LOCKED). */
function agentIsBusyFailure(Throwable $failure): bool
{
    return $failure instanceof PDOException && preg_match('/database( table)? is (locked|busy)/i', $failure->getMessage()) === 1;
}

/** POST /admin/mcp/<secret>: JSON-RPC 2.0 for ChatGPT's connector. */
function serveMcp(PDO $db, string $secret): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $reply = static function (mixed $id, array $body, int $status = 200): never {
        http_response_code($status);
        if ($id === null && !isset($body['error'])) {
            http_response_code(202);
            exit;
        }
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    agentTables($db);
    auditTable($db);
    $key = agentKeyVerify($db, $secret);
    if ($key === null) {
        // 404, not 401: a wrong address does not confirm it is the right shape.
        http_response_code(404);
        echo '{"error":"Not found"}';
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo '{"error":"This MCP server uses Streamable HTTP. POST JSON-RPC to this URL."}';
        exit;
    }
    $limits = agentKeyLimits($key);
    $status = agentRateStatus($db, $key);
    // The state of the key is told on every answer, so a client can pace itself before it is refused.
    header('X-RateLimit-Limit: ' . $status['limit']);
    header('X-RateLimit-Remaining: ' . $status['remaining']);
    header('X-RateLimit-Reset: ' . $status['resetAt']);
    $refuse = static function (int $http, int $code, string $message, int $retryAfter = 0, array $data = []): never {
        if ($retryAfter > 0) header('Retry-After: ' . $retryAfter);
        http_response_code($http);
        echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message, 'data' => $data + ($retryAfter > 0 ? ['retryAfterSeconds' => $retryAfter] : [])]], JSON_UNESCAPED_UNICODE);
        exit;
    };
    // A request larger than the key allows is refused as a whole, never cut off (a cut JSON would be misread, not refused).
    $declared = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($declared > $limits['bytes']) {
        $refuse(413, -32001, 'Request too large: this connector accepts at most ' . agentBytesLabel($limits['bytes']) . ($limits['large'] ? '' : '; the owner can allow larger requests (up to 4 MiB) for this key in the dashboard'),
            0, ['maxBytes' => $limits['bytes'], 'receivedBytes' => $declared]);
    }
    $body = (string) file_get_contents('php://input', false, null, 0, $limits['bytes'] + 1);
    if (strlen($body) > $limits['bytes']) {
        $refuse(413, -32001, 'Request too large: this connector accepts at most ' . agentBytesLabel($limits['bytes']), 0, ['maxBytes' => $limits['bytes']]);
    }
    // Too many requests at once from one key (or from all of them) are told to retry, so the dashboard and other clients keep working.
    $slot = agentInflightAcquire($db, $key);
    if ($slot === null) {
        $refuse(429, -32002, 'Too many simultaneous requests on this connector. Retry in a moment.', 1, ['maxConcurrent' => $limits['concurrent']]);
    }
    register_shutdown_function(static function () use ($db, $slot): void { agentInflightRelease($db, $slot); });
    $request = json_decode($body, true);
    $method = is_array($request) ? (string) ($request['method'] ?? '') : '';
    // The id is echoed in every answer and counted in its size, so it must be a short string or an integer (nothing is spent on a refusal).
    if (is_array($request) && !agentRequestIdValid($request['id'] ?? null)) {
        $refuse(400, -32600, 'Invalid request: the JSON-RPC id must be a string or an integer of at most ' . AGENT_ID_MAX_BYTES . ' bytes.', 0, ['maxIdBytes' => AGENT_ID_MAX_BYTES]);
    }
    agentRequestId(is_array($request) && isset($request['id']) ? $request['id'] : null);
    $reservation = null;
    if ($method === 'tools/call') {
        // The call is taken from the allowance now, atomically, before the tool runs; the numbers below include it.
        $tool = is_array($request['params'] ?? null) ? (string) ($request['params']['name'] ?? '') : '';
        if (m1Enabled() && !in_array($tool, array_column(agentTools('dashboard'), 'name'), true)) {
            $tool = 'unregistered';
        }
        $status = agentRateReserve($db, $key, $tool);
        header('X-RateLimit-Remaining: ' . $status['remaining']);
        header('X-RateLimit-Reset: ' . $status['resetAt']);
        if ($status['reservation'] === null) {
            $refuse(429, -32000, 'RATE_LIMITED: this connector allows ' . $status['limit'] . ' tool calls per hour; the next is available in ' . max(1, $status['retryAfter']) . ' seconds.',
                max(1, $status['retryAfter']), ['limit' => $status['limit'], 'used' => $status['used'], 'remaining' => 0, 'resetAt' => $status['resetAt']]);
        }
        $reservation = $status['reservation'];
    }
    if (!is_array($request)) {
        $reply(null, ['error' => ['code' => -32700, 'message' => 'Parse error']]);
    }
    $id = $request['id'] ?? null;
    $method = (string) ($request['method'] ?? '');
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];
    switch ($method) {
        case 'initialize':
            $reply($id, ['result' => [
                'protocolVersion' => (string) ($params['protocolVersion'] ?? '2025-06-18'),
                'capabilities' => ['tools' => ['listChanged' => false]],
                // The version changes with the tool list, so a client that caches tool definitions sees that it must refresh them.
                'serverInfo' => ['name' => 'Madar Al-Huda dashboard', 'version' => '2.0.0+' . substr(hash('sha256', (string) json_encode(agentTools(agentPublishMode($db)))), 0, 12)],
                'instructions' => m1Enabled() ? 'When the owner asks what is broken, call issues_list, then issue_get. Use only tools/list. Read or prepare drafts within key scope. Confirm changes with the owner first. Publication requests are advisory only. Only authorized humans can approve and publish in the dashboard.' : 'Edit the content of the Madar Al-Huda app (adhkar, duas, Hisn al-Muslim, Names of Allah, articles, fiqh, custom library episode titles, and the readable text of episodes of prophet stories, the Seerah and other series). '
                    . 'Call list_sections first. Every content edit goes to the DRAFT only. Before save_item, attach_dua_audio, delete_item, update_episode, bulk_update_episode_titles, update_episode_text, bulk_update_episode_texts or article_commit_import, fiqh_commit_import, fiqh_create_source, fiqh_update_source or fiqh_bulk_upsert_sources (commit), show the owner exactly what you will write and wait for approval. Articles require article_preview_import before article_commit_import and dashboard approval for publishing. Structured fiqh requires fiqh_preview_import before fiqh_commit_import; it cannot be approved or published by MCP, including general publish. For the hadith encyclopedia (hadith_*), read with hadith_import_contract and hadith_get_coverage, find gaps and records with hadith_find_hadiths (by source, narrator, topic or a missing field), read up to 50 records at once with hadith_get_items (when a call is answered 429, wait the Retry-After seconds) and see who changed what with hadith_list_revisions, propose with hadith_preview_import, save actual draft fields with hadith_commit_import with confirmDraft=true and the preview token; patches require the exact current revision (stable ids and shown numbers are permanent: never change them; a different wording needs a different record; Hisn al-Muslim is not imported here); registered source licences and explicit publication are managed by people in the dashboard, and you must never invent hadith text, numbers, takhrij or gradings. For the Islamic Academy (academy_*), read academy_contract and academy_overview first, validate with academy_validate_package, show the owner academy_preview_import, then academy_commit_import with the preview token and ownerConfirmed=true; everything saved is a draft, there is no way to approve or publish by MCP, stable lesson, question and option ids are never renamed, and you must never write or alter lesson, quiz or source text yourself: carry what the owner\'s documents contain. '
                    . 'From Google Drive (academy_drive_*, read-only): academy_drive_status, academy_drive_scan with academy_drive_job_step until done, academy_drive_reclassify after a rule change, academy_drive_extract per lesson (importable must be true), academy_error_report for what stops a file, then academy_drive_import_preview (or academy_bulk_import_preview per level, academy_complete_missing for incomplete lessons) and commit the finished preview with its token and either ownerConfirmed=true or a grantId from academy_grant_status. A lesson first saved from an MCP package is completed, not replaced: missing parts are added and its existing text, questions, links and media slots are kept (the preview lists them under completion); never use force for that. A grant only waives the per-call confirmation inside its scope; it never allows force, approving or publishing, and you cannot create or widen one. Media: academy_media_variants, academy_media_import_from_drive, academy_media_select_active (never pick a version the owner did not choose or a grant does not allow), academy_subtitles_status, academy_images_status. Exams: academy_exams_status, academy_exam_extract, academy_exam_import; answer keys never leave the server and you must never write or change exam questions or keys. '
                    . 'For the universal catalog and knowledge graph (catalog_*, relationships_*, topics_*, knowledge_graph_*), start with catalog_list_types, catalog_overview and relationships_list_types. Resolve every source and target with catalog_resolve_id before proposing a link; an unresolved id is reported (NOT_FOUND, AMBIGUOUS, UNPUBLISHED, REVISION_MISMATCH) and is never replaced by a made-up record. Relationships are not all equal: thematic is not evidence, and supporting_evidence needs its own evidence. Thematic is never promoted automatically. Existing hadith and academy relationships appear read-only with readOnly=true in their original ids; never create a second copy of one. Every write follows validate/preview then commit with the preview token and explicit ownerConfirmed=true, and saves DRAFTS only; there is no MCP publish, approval, withdrawal or source-text edit. Package imports accept only the documented contract and queue unresolved identifiers. Coverage reports carry numerator and denominator; absence of a relationship is not proof that one is required. Knowledge Graph packages can be read from a Drive folder with catalog_drive_status, catalog_drive_inventory, catalog_drive_preview_import, then catalog_drive_commit_import with the token and ownerConfirmed=true; Drive is read-only and the same draft-only importer applies. To correct, replace, merge or retire an existing relationship use relationships_preview_remediation and then relationships_commit_remediation with an idempotencyKey; do not create a second copy with relationships_commit_create. This connector cannot change published or archived records: it stages drafts and the owner finishes in the dashboard. '
                    . (agentPublishMode($db) === 'chat'
                        ? 'To put changes in the app, call draft_changes, show the owner the changes, ask whether to publish, and call publish only after an explicit yes. Every publish needs its own yes. '
                        : 'To put changes in the app, call request_publish: the owner approves it in the dashboard; you cannot publish yourself. ')
                    . 'For the Android widget and in-app Home card, use widget_content_list, confirm the exact text and destination with the owner, then call widget_content_add with ownerConfirmed=true. Keep the supplied wording and attribution. It appends only to the draft. '
                    . 'When the owner asks what is broken, call issues_list, then issue_get. '
                    . 'Speak Egyptian Arabic unless the owner writes in English.',
            ]]);
        case 'notifications/initialized':
        case 'notifications/cancelled':
            http_response_code(202);
            exit;
        case 'ping':
            $reply($id, ['result' => new stdClass()]);
        case 'tools/list':
            $reply($id, ['result' => ['tools' => agentTools(agentPublishMode($db))]]);
        case 'tools/call':
            if (!m1Enabled()) $tool = (string) ($params['name'] ?? '');
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            // A key may be limited to reading: every tool that can write is refused for it, whichever family it belongs to.
            $definitions = array_column(agentTools(agentPublishMode($db)), null, 'name');
            $readOnlyTool = ($definitions[$tool]['annotations']['readOnlyHint'] ?? false) === true;
            if (!$readOnlyTool && ($key['scope'] ?? 'draft_write') === 'read_only') {
                $refuse(403, -32003, 'READ_ONLY_KEY: this connector key may read only.', 0, ['scope' => 'read_only', 'tool' => $tool]);
            }
            try {
                $out = agentCall($db, $key, $tool, $args);
                agentLogFinish($db, (int) $reservation, $tool, true, m1Enabled() ? '' : (string) ($args['section'] ?? '') . ' ' . (string) ($args['id'] ?? ''));
            } catch (AgentError $failure) {
                agentLogFinish($db, (int) $reservation, $tool, false, m1Enabled() ? 'refused' : $failure->getMessage());
                $reply($id, ['result' => ['content' => [['type' => 'text', 'text' => $failure->getMessage()]], 'isError' => true]]);
            } catch (Throwable $failure) {
                error_log('Madar MCP ' . $tool . ': ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
                agentLogFinish($db, (int) $reservation, $tool, false, 'server error');
                // A busy database is a passing condition the caller may retry; it is not "not found".
                $text = agentIsBusyFailure($failure) ? 'TIMEOUT: the database was busy; retry the same call shortly.' : 'Something went wrong on the server.';
                $reply($id, ['result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true]]);
            }
            $reply($id, ['result' => agentToolResult($out)]);
        default:
            $reply($id, ['error' => ['code' => -32601, 'message' => 'Method not found: ' . $method]]);
    }
}

function agentPendingCount(PDO $db): int
{
    try {
        agentTables($db);
        return (int) $db->query("SELECT COUNT(*) FROM publish_requests WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/** Owner actions on the «ChatGPT» page. */
function changeAgent(PDO $db, array $user, string $action): string
{
    agentTables($db);
    if (m1Enabled() && in_array($action, ['agent_key_create','agent_publish_mode','agent_publish_approve'], true)) {
        throw new InvalidArgumentException('هذا الإجراء غير متاح في الوضع المقيّد.');
    }
    if ($action === 'agent_key_limits') {
        agentLimitsSave($db, (int) field('key'), ['rate' => field('rate'), 'concurrent' => field('concurrent'),
            'large' => field('large') === '1', 'scope' => field('scope')]);
        return 'حُدِّثت حدود الرابط.';
    }
    if ($action === 'agent_key_create') {
        $raw = agentKeyCreate($db, field('label'), ['rate' => field('rate') !== '' ? field('rate') : AGENT_SUGGESTED_RATE,
            'concurrent' => field('concurrent') !== '' ? field('concurrent') : AGENT_DEFAULT_CONCURRENCY, 'large' => field('large') === '1',
            'scope' => field('scope')]);
        $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?: 'quran.abdulrahmanalsaeed.com';
        // Shown once, on the next page load only.
        $_SESSION['agent_url'] = 'https://' . $host . '/admin/mcp/' . $raw;
        return 'أُنشئ رابط جديد. انسخه الآن، فلن يظهر مرة أخرى.';
    }
    if ($action === 'agent_publish_mode') {
        $mode = field('mode') === 'dashboard' ? 'dashboard' : 'chat';
        setAdminSetting($db, 'agent_publish_mode', $mode);
        return $mode === 'chat'
            ? 'ChatGPT ينشر بعد تأكيدك في المحادثة كل مرة.'
            : 'النشر من ChatGPT يحتاج موافقتك من هذه الصفحة.';
    }
    if ($action === 'agent_key_revoke') {
        $db->prepare('UPDATE agent_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')
            ->execute([time(), (int) field('key')]);
        return 'أُلغي الرابط ولن يعمل بعد الآن.';
    }
    $request = (int) field('request');
    $row = $db->prepare('SELECT * FROM publish_requests WHERE id = ? AND status = ?');
    $row->execute([$request, 'pending']);
    $pending=$row->fetch();
    if ($pending === false) {
        throw new InvalidArgumentException('الطلب غير موجود أو انتهى.');
    }
    if ($action === 'agent_publish_approve') {
        // Article approvals must not silently include a later revision.
        $current=library($db);
        $draft=json_decode($current['draft'],true,64,JSON_THROW_ON_ERROR);
        $published=json_decode($current['published']??'null',true,64,JSON_THROW_ON_ERROR);
        if (articleChangesPending($draft,$published)&&(int)$pending['revision']!==(int)$current['revision'])
            throw new InvalidArgumentException('تغيرت مسودة المقالات بعد الطلب. اطلب موافقة جديدة.');
        $_POST['revision'] = (string)$current['revision'];
        updateLibrary($db, 'publish', require __DIR__ . '/seed.php', 'daily', 'forgiveness', $user);
        $status = 'approved';
        $notice = 'نُشرت المسودة للتطبيق.';
    } else {
        $status = 'rejected';
        $notice = 'رُفض طلب النشر، والمسودة كما هي.';
    }
    $db->prepare('UPDATE publish_requests SET status = ?, decided_at = ?, decided_by = ? WHERE id = ?')
        ->execute([$status, time(), $user['username'], $request]);
    return $notice;
}
