<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-screen.php';

/* M4-09: what "live" means in each domain the publication gate covers. Every function here only reads. */

/** One entry of a live set. */
function m1LiveEntry(string $label, mixed $facts, array $extra = []): array
{
    return ['label' => $label, 'hash' => m1PublishHash($facts)] + $extra;
}

function m1TitleOf(mixed $title, string $fallback): string
{
    if (is_array($title)) $title = ($title['ar'] ?? '') !== '' ? $title['ar'] : ($title['en'] ?? '');
    return is_string($title) && trim($title) !== '' ? mb_substr(trim($title), 0, 120) : $fallback;
}

/** The common part of a spec built from the posted form. */
function m1PublishSpec(string $domain, string $renderer, string $name, string $action, mixed $subject, array $rest): array
{
    return ['domain' => $domain, 'renderer' => $renderer, 'name' => $name, 'action' => $action, 'subject' => $subject,
        'request' => $rest['request'] ?? m1PublishRequest($_POST), 'form' => $rest['form'] ?? m1PublishRequest($_POST)] + $rest;
}

// ---- Comparative fiqh ----------------------------------------------------------------

/** The public catalogue as the app and the site read it (publication times left out), plus every publication pointer. */
function m1FiqhLive(PDO $db): array
{
    require_once __DIR__ . '/fiqh-public.php';
    $live = [];
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='fiqh_published'")->fetchColumn()) {
        foreach ($db->query('SELECT p.issue_id, p.revision, r.content_hash, r.body FROM fiqh_published p JOIN fiqh_revisions r ON r.issue_id = p.issue_id AND r.revision = p.revision')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $live['issue:' . $row['issue_id']] = m1LiveEntry(m1TitleOf(json_decode($row['body'], true)['title'] ?? null, $row['issue_id']), [(int) $row['revision'], $row['content_hash'], 'unlisted'], ['revision' => (int) $row['revision']]);
        }
    }
    if (!fiqhPublicEnabled($db)) return $live;
    $catalog = fiqhPublicCatalog($db);
    foreach ($catalog['issues'] as $issue) {
        $facts = array_diff_key($issue, ['publishedAt' => 1]);
        $live['issue:' . $issue['id']] = m1LiveEntry(m1TitleOf($issue['title'], $issue['id']), $facts, ['revision' => $issue['revision']]);
    }
    foreach ($catalog['categories'] as $category) $live['category:' . $category['id']] = m1LiveEntry('تصنيف: ' . m1TitleOf($category['title'], $category['id']), $category, ['icon' => (string) $category['icon']]);
    $live['disclaimer'] = m1LiveEntry('تنبيه القسم', $catalog['disclaimer']);
    return $live;
}

function m1FiqhDetail(PDO $db, string $key): ?array
{
    if (!fiqhPublicEnabled($db)) return null;
    [$type, $id] = array_pad(explode(':', $key, 2), 2, '');
    $catalog = fiqhPublicCatalog($db);
    foreach ($type === 'issue' ? $catalog['issues'] : ($type === 'category' ? $catalog['categories'] : []) as $row) {
        if ($row['id'] === $id) return array_diff_key(json_decode(json_encode($row, JSON_THROW_ON_ERROR), true), ['publishedAt' => 1]);
    }
    return null;
}

/** Revision, creation time and last decision of the issues an action names. */
function m1FiqhInputs(PDO $db, array $ids): array
{
    $out = [];
    $row = $db->prepare('SELECT r.revision, r.content_hash, r.created_at, i.created_at AS issue_created, (SELECT MAX(id) FROM fiqh_events e WHERE e.issue_id = r.issue_id) AS event,
        (SELECT MAX(id) FROM fiqh_review_events v WHERE v.issue_id = r.issue_id) AS review FROM fiqh_revisions r JOIN fiqh_issues i ON i.id = r.issue_id WHERE r.issue_id = ? ORDER BY r.revision DESC LIMIT 1');
    foreach ($ids as $id) {
        $row->execute([$id]);
        $out[$id] = $row->fetch(PDO::FETCH_NUM) ?: null;
    }
    ksort($out);
    return $out;
}

function m1FiqhSpec(string $name, string $action, mixed $subject, callable $ids, callable $work): array
{
    return m1PublishSpec('fiqh.publication', 'fiqh-publication/1', $name, $action, $subject, [
        'live' => 'm1FiqhLive', 'detail' => 'm1FiqhDetail', 'inputs' => static fn (PDO $db): array => m1FiqhInputs($db, $ids($db)), 'work' => $work,
        'prepare' => static function (PDO $db): void { $db->exec('PRAGMA foreign_keys = ON'); }, 'tx' => 'nestedTx',
    ]);
}

// ---- Hadith --------------------------------------------------------------------------

/** Published pointers, what the feed may show of them, the sources they cite, and the packages devices download. */
function m1HadithLive(PDO $db): array
{
    hadithPublishedSync($db);
    $eligible = $db->query('SELECT stable_id, eligible FROM hadith_published_index')->fetchAll(PDO::FETCH_KEY_PAIR);
    $live = [];
    $body = $db->prepare('SELECT body FROM hadith_revisions WHERE kind = ? AND id = ? AND revision = ?');
    foreach ($db->query('SELECT kind, id, published_revision, sort_order FROM hadith_items WHERE published_revision IS NOT NULL ORDER BY kind, id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['kind'] === 'source') continue;
        $extra = ['revision' => (int) $row['published_revision']];
        $label = $row['id'];
        if ($row['kind'] !== 'relationship') {
            $body->execute([$row['kind'], $row['id'], $row['published_revision']]);
            $decoded = json_decode((string) $body->fetchColumn(), true) ?: [];
            $label = m1TitleOf($decoded['title'] ?? null, $label);
            if ($row['kind'] === 'book') $extra['cover'] = (string) ($decoded['coverUrl'] ?? '');
        }
        $shown = $row['kind'] === 'hadith' ? (int) ($eligible[$row['id']] ?? 0) : 1;
        $live[$row['kind'] . ':' . $row['id']] = m1LiveEntry($label . ($shown ? '' : ' (محجوب: الترخيص أو قرار المراجعة)'), [(int) $row['published_revision'], $shown], $extra + ['shown' => $shown]);
    }
    $cited = [];
    foreach ($db->query('SELECT DISTINCT source_ids FROM hadith_published_index')->fetchAll(PDO::FETCH_COLUMN) as $ids) foreach (json_decode((string) $ids, true) ?: [] as $id) $cited[$id] = true;
    foreach (array_intersect_key(hadithSources($db), $cited) as $id => $source) $live['source:' . $id] = m1LiveEntry('مصدر: ' . m1TitleOf($source['title'] ?? $source['name'] ?? null, (string) $id), $source);
    $manifest = hadithManifest($db);
    // Without the moment of writing (a package built before that was kept has only its content hash).
    $hash = $db->prepare("SELECT CASE WHEN reader_hash = '' THEN content_hash ELSE reader_hash END FROM hadith_packages WHERE id = ? AND version = ?");
    foreach ($manifest['packages'] as $package) {
        $hash->execute([$package['id'], $package['version']]);
        $live['package:' . $package['id']] = m1LiveEntry('حزمة التنزيل: ' . m1TitleOf($package['titles'], $package['id']), [$hash->fetchColumn(), $package['hadithCount'], $package['entryCount'], $package['titles']]);
    }
    foreach ($manifest['withdrawn'] as $package) $live['withdrawn:' . $package['id'] . ':' . $package['version']] = m1LiveEntry('حزمة مسحوبة: ' . $package['id'] . ' ' . $package['version'], $package);
    return $live;
}

function m1HadithDetail(PDO $db, string $key): ?array
{
    [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');
    if ($kind === 'source') return hadithSources($db)[$id] ?? null;
    return in_array($kind, HADITH_KINDS, true) ? hadithPublishedBody($db, $kind, $id) : null;
}

/** @param list<array{kind: string, id: string}> $items */
function m1HadithInputs(PDO $db, array $items): array
{
    $out = [];
    $row = $db->prepare('SELECT i.revision, i.status, i.published_revision, i.updated_at, r.created_at, (SELECT MAX(id) FROM hadith_events e WHERE e.kind = i.kind AND e.item_id = i.id) AS event
        FROM hadith_items i LEFT JOIN hadith_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.revision WHERE i.kind = ? AND i.id = ?');
    foreach ($items as $item) {
        $row->execute([$item['kind'], $item['id']]);
        $out[$item['kind'] . ':' . $item['id']] = $row->fetch(PDO::FETCH_NUM) ?: null;
    }
    ksort($out);
    return $out;
}

/** A book cover is something the reader looks at: a server page cannot show it faithfully (layout, M4-13). Removing one is not. */
function m1HadithVisual(array $before, array $after): bool
{
    foreach ($after as $key => $entry) {
        if (($entry['cover'] ?? '') !== '' && $entry['cover'] !== ($before[$key]['cover'] ?? '')) return true;
    }
    return false;
}

function m1HadithSpec(string $name, string $action, mixed $subject, array $items, callable $work, array $more = []): array
{
    return m1PublishSpec('hadith.publication', 'hadith-publication/1', $name, $action, $subject, $more + [
        'live' => 'm1HadithLive', 'detail' => 'm1HadithDetail', 'visual' => 'm1HadithVisual', 'inputs' => static fn (PDO $db): array => m1HadithInputs($db, $items), 'work' => $work, 'tx' => 'hadithTx',
        'prepare' => static function (PDO $db): void { hadithMigrate($db); hadithReviewMigrate($db); hadithFeedMigrate($db); hadithPackageMigrate($db); },
    ]);
}

// ---- Tafsir --------------------------------------------------------------------------

/** @return array{0: ?string, 1: ?string} the private and public folders: the real ones, or a trial's temporary ones */
function m1TafsirRoots(): array
{
    return [m1PublishContext('tafsirRoot'), m1PublishContext('tafsirPublic')];
}

/** The manifest devices read, book by book, plus the attribution the site shows. The build time is not content. */
function m1TafsirLive(PDO $db): array
{
    [$root] = m1TafsirRoots();
    $live = [];
    foreach (tafsirManifest($db, null, $root)['books'] as $entry) {
        $book = tafsirBook($db, (string) $entry['id']);
        $live['book:' . $entry['id']] = m1LiveEntry(m1TitleOf($entry['name_ar'], (string) $entry['id']) . ' · ' . $entry['version'],
            [$entry, array_intersect_key($book, array_flip(['source', 'source_url', 'licence', 'description_ar', 'description_en']))], ['version' => (string) $entry['version']]);
    }
    return $live;
}

function m1TafsirDetail(PDO $db, string $key): ?array
{
    [$root] = m1TafsirRoots();
    $id = substr($key, 5);
    foreach (tafsirManifest($db, null, $root)['books'] as $entry) {
        if ($entry['id'] === $id) return $entry + array_intersect_key(tafsirBook($db, $id), array_flip(['source', 'source_url', 'licence', 'description_ar', 'description_en']));
    }
    return null;
}

/** @param ?list<array{0: string, 1: string}> $versions book and version pairs; null means every published one */
function m1TafsirInputs(PDO $db, ?array $versions): array
{
    if ($versions === null) {
        $versions = [];
        foreach (tafsirBooks($db) as $book) if (($current = tafsirCurrentVersion($db, (string) $book['id'])) !== null) $versions[] = [(string) $book['id'], (string) $current['version']];
    }
    $out = [];
    foreach ($versions as [$book, $version]) {
        $row = tafsirVersion($db, $book, $version);
        $edits = $db->prepare('SELECT id, ayah_key, text, reverted_at FROM tafsir_edits WHERE book_id = ? ORDER BY id');
        $edits->execute([$book]);
        $out[$book . '|' . $version] = [$row === null ? null : array_intersect_key($row, array_flip(['id', 'status', 'source_db_sha256', 'created_at', 'reviewed_at', 'problems'])), m1PublishHash($edits->fetchAll(PDO::FETCH_NUM)),
            tafsirBook($db, $book)['updated_at'] ?? null];
    }
    return $out;
}

/** A trial builds into its own private folder, so neither the served files nor the private copies are touched. */
function m1TafsirTrial(PDO $db, callable $run): array
{
    $storage = tafsirStorage();
    $base = $storage . '/staging/preview-' . bin2hex(random_bytes(8));
    tafsirMakeDirectory($storage . '/staging');
    tafsirMakeDirectory($base);
    tafsirMakeDirectory($base . '/private');
    tafsirMakeDirectory($base . '/public');
    try {
        foreach ($db->query('SELECT book_id, version FROM tafsir_versions')->fetchAll(PDO::FETCH_NUM) as [$book, $version]) {
            $metadata = "$storage/builds/$book/$version/metadata.json";
            if (!is_file($metadata)) continue;
            tafsirMakeDirectory("$base/private/builds/$book/$version");
            if (!copy($metadata, "$base/private/builds/$book/$version/metadata.json")) throw new RuntimeException('تعذّر تجهيز المعاينة.');
        }
        return $run(['tafsirRoot' => $base . '/private', 'tafsirPublic' => $base . '/public']);
    } finally {
        tafsirRemoveTree($base);
    }
}

/** Everything a confirmed run may rewrite in place. New build files have names of their own and are never overwritten. */
function m1TafsirFiles(PDO $db): array
{
    $public = tafsirPublicRoot();
    $private = tafsirStorage() . '/builds';
    $files = [$public . '/manifest.json', $public . '/.htaccess'];
    foreach ($db->query('SELECT book_id, version FROM tafsir_versions')->fetchAll(PDO::FETCH_NUM) as [$book, $version]) {
        array_push($files, "$public/$book/$version/metadata.json", "$private/$book/$version/metadata.json", "$private/$book/$version/edits.json");
    }
    return $files;
}

/** What is on the disk must be what the database says is published. A site that never published has no manifest yet. */
function m1TafsirVerify(PDO $db): void
{
    $path = tafsirPublicRoot() . '/manifest.json';
    $disk = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    $expected = json_decode(json_encode(tafsirManifest($db), JSON_THROW_ON_ERROR), true);
    if ($disk === null && $expected['books'] === []) return;
    if (!is_array($disk) || m4PreviewCanonical(array_diff_key($disk, ['generated_at' => 1])) !== m4PreviewCanonical(array_diff_key($expected, ['generated_at' => 1]))) {
        throw new RuntimeException('ملف manifest على الخادم لا يطابق ما نُشر، فأُلغي التغيير كله.');
    }
}

function m1TafsirSpec(string $name, string $action, mixed $subject, ?array $versions, callable $work, bool $always = true): array
{
    return m1PublishSpec('tafsir.publication', 'tafsir-publication/1', $name, $action, $subject, [
        'live' => 'm1TafsirLive', 'detail' => 'm1TafsirDetail', 'inputs' => static fn (PDO $db): array => m1TafsirInputs($db, $versions), 'work' => $work, 'tx' => 'nestedTx', 'always' => $always,
        'prepare' => 'tafsirMigrate', 'trial' => 'm1TafsirTrial', 'files' => 'm1TafsirFiles', 'verify' => 'm1TafsirVerify',
    ]);
}

// ---- Relationships -------------------------------------------------------------------

function m1RelationshipLive(PDO $db): array
{
    $live = [];
    foreach ($db->query("SELECT * FROM relationship_records WHERE publication_status = 'published' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $facts = array_diff_key($row, array_flip(['revision', 'updated_at', 'updated_by', 'created_at', 'created_by', 'import_id', 'scientific_review_status', 'editorial_status', 'blockers']));
        $live['relationship:' . $row['id']] = m1LiveEntry($row['source_type'] . ' ' . $row['source_id'] . ' ← ' . $row['relation_type'] . ' → ' . $row['target_type'] . ' ' . $row['target_id'], $facts, ['revision' => (int) $row['revision']]);
    }
    return $live;
}

function m1RelationshipDetail(PDO $db, string $key): ?array
{
    $row = relationshipRow($db, substr($key, 13));
    return $row === null ? null : array_intersect_key($row, array_flip(['sourceType', 'sourceId', 'relationType', 'targetType', 'targetId', 'direction', 'description', 'evidence', 'references']));
}

/** @param ?list<string> $ids null means every draft: the bulk action decides from all of them */
function m1RelationshipInputs(PDO $db, ?array $ids): string
{
    $rows = $db->query("SELECT r.id, r.revision, r.updated_at, r.created_at, r.publication_status, r.blockers, (SELECT MAX(v.id) FROM relationship_reviews v WHERE v.relationship_id = r.id) AS review FROM relationship_records r ORDER BY r.id")->fetchAll(PDO::FETCH_NUM);
    $wanted = $ids === null ? null : array_flip($ids);
    return m1PublishHash(array_values(array_filter($rows, static fn (array $row): bool => $wanted === null ? $row[4] === 'draft' : isset($wanted[$row[0]]))));
}

function m1RelationshipSpec(string $name, string $action, mixed $subject, ?array $ids, callable $work): array
{
    return m1PublishSpec('relationships.publication', 'relationships-publication/1', $name, $action, $subject, [
        'live' => 'm1RelationshipLive', 'detail' => 'm1RelationshipDetail', 'inputs' => static fn (PDO $db): string => m1RelationshipInputs($db, $ids), 'work' => $work, 'tx' => 'nestedTx',
        'prepare' => 'relationshipTables', 'clear' => static function (PDO $db): void { relationshipCacheClear($db); catalogCacheClear($db); },
    ]);
}

// ---- Lesson attachments (media and links of a lesson learners already have) ------------

function m1AttachmentsLive(PDO $db): array
{
    $live = [];
    foreach ($db->query("SELECT id FROM academy_items WHERE kind = 'lesson' AND published_revision IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach (academyMediaForLesson($db, (string) $id) as $media) $live['media:' . $media['id']] = m1LiveEntry('ملف الدرس ' . $id . ': ' . $media['id'], $media);
        foreach (academyRelationsForLesson($db, (string) $id) as $link) $live['link:' . $id . ':' . $link['targetType'] . ':' . $link['targetRef']] = m1LiveEntry('رابط الدرس ' . $id . ': ' . $link['targetType'] . ' ' . $link['targetRef'], $link);
    }
    return $live;
}

function m1AttachmentsDetail(PDO $db, string $key): ?array
{
    if (!str_starts_with($key, 'media:')) return null;
    $row = academyMediaSlot($db, substr($key, 6));
    return $row === null ? null : array_intersect_key($row, array_flip(['id', 'type', 'language', 'bytes', 'sha256', 'duration_seconds']));
}

/** Whether learners already have this lesson: only then does attaching or linking show at once. */
function m1AttachmentIsLive(PDO $db, string $lesson): bool
{
    $row = $db->prepare("SELECT 1 FROM academy_items WHERE kind = 'lesson' AND id = ? AND published_revision IS NOT NULL");
    $row->execute([$lesson]);
    return (bool) $row->fetchColumn();
}

/**
 * The storage layer asks here before it changes a served slot. Folder and Drive imports and the MCP tools reach the
 * same slots without a person looking at a preview, so for a lesson learners already have they stop here: the file is
 * kept as a private version and the owner makes it the active one from the dashboard.
 */
function m1AttachmentAssert(PDO $db, string $lesson): void
{
    if (m1PublishActive('academy.attachments') || !m1AttachmentIsLive($db, $lesson)) return;
    throw new InvalidArgumentException('الدرس ' . $lesson . ' منشور، فتغيير ملفاته يظهر للمتعلمين فورًا. نفّذه من صفحة الدرس في لوحة الإدارة لتظهر معاينة وتأكيد.');
}

function m1AttachmentsSpec(string $name, mixed $subject, callable $inputs, callable $work, array $more = []): array
{
    return m1PublishSpec('academy.attachments', 'academy-attachments/1', $name, 'publish', $subject, $more + [
        'live' => 'm1AttachmentsLive', 'detail' => 'm1AttachmentsDetail', 'inputs' => $inputs, 'work' => $work, 'tx' => 'academyTx', 'prepare' => 'academyMigrate',
    ]);
}

// ---- Content notifications ------------------------------------------------------------

function m1NewsLive(PDO $db): array
{
    contentNewsTable($db);
    $live = [];
    foreach ($db->query('SELECT digest, channel, title, body, route FROM content_news ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $live['news:' . $row['digest']] = m1LiveEntry('إشعار (' . ($row['channel'] === 'live' ? 'كل المستخدمين' : 'أجهزة الاختبار') . '): ' . $row['title'], $row);
    }
    return $live;
}

function m1NewsDetail(PDO $db, string $key): ?array
{
    $row = $db->prepare('SELECT channel, title, body, route FROM content_news WHERE digest = ?');
    $row->execute([substr($key, 5)]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Queues one notification after its own preview. Sending happens after the commit: it cannot be taken back. */
function m1NewsPublish(PDO $db, array $user): int
{
    $id = m1PublishRun($db, $user, m1PublishSpec('content.news', 'content-news/1', 'news_publish', 'publish', [field('news_title'), field('news_route'), field('news_channel')], [
        'request' => array_map('field', array_combine($keys = ['news_title', 'news_body', 'news_route', 'news_channel'], $keys)),
        'form' => ['action' => 'news_publish'] + array_map('field', array_combine($keys, $keys)),
        'live' => 'm1NewsLive', 'detail' => 'm1NewsDetail', 'tx' => 'nestedTx', 'prepare' => 'contentNewsTable',
        'inputs' => static fn (PDO $db): array => [(int) library($db)['revision'], hash('sha256', (string) library($db)['published'])],
        'work' => static function (PDO $db): int {
            $data = library($db);
            if (!is_string($data['published'])) throw new InvalidArgumentException('انشر المحتوى أولًا.');
            return enqueueContentNews($db, json_decode($data['published'], true, 64, JSON_THROW_ON_ERROR), (int) $data['revision']);
        },
    ]));
    return (int) $id;
}

// ---- The page --------------------------------------------------------------------------

/** Field-level differences of two reader bodies, as [path, before, after], bounded. */
function m1PublishDiff(mixed $before, mixed $after, string $path = '', int $limit = 14): array
{
    if ($before === $after) return [];
    if (is_array($before) || is_array($after)) {
        $rows = [];
        foreach (array_keys((array) $before + (array) $after) as $key) {
            if (count($rows) >= $limit) break;
            $rows = array_merge($rows, m1PublishDiff(is_array($before) ? ($before[$key] ?? null) : null, is_array($after) ? ($after[$key] ?? null) : null, $path === '' ? (string) $key : $path . '.' . $key, $limit - count($rows)));
        }
        return $rows;
    }
    return [[$path, $before, $after]];
}

/** The owner's word for a changed field, from the last named part of its path; empty when there is none, and the path alone is shown. */
function m1PublishFieldName(string $path): string
{
    static $names = ['title' => 'العنوان', 'name' => 'الاسم', 'description' => 'الوصف', 'summary' => 'الملخص', 'text' => 'النص', 'body' => 'المحتوى', 'blocks' => 'فقرات المحتوى',
        'certificate' => 'شهادة عند الإتمام', 'ordered' => 'بالترتيب', 'optional' => 'اختياري', 'passMark' => 'درجة النجاح', 'questionCount' => 'عدد الأسئلة', 'questions' => 'الأسئلة',
        'attempts' => 'عدد المحاولات', 'cooldownHours' => 'الانتظار بين المحاولات (ساعات)', 'durationMinutes' => 'المدة (دقائق)', 'minutes' => 'المدة (دقائق)', 'requires' => 'يشترط قبله',
        'completion' => 'شرط الإتمام', 'quiz' => 'الاختبار القصير', 'exams' => 'الامتحانات', 'media' => 'المرفقات', 'references' => 'المراجع', 'grade' => 'الدرجة', 'source' => 'المصدر',
        'visible' => 'ظاهر', 'cover' => 'الغلاف', 'url' => 'الرابط', 'enabled' => 'مُفعّل', 'order' => 'الترتيب', 'version' => 'النسخة', 'license' => 'الترخيص', 'category' => 'التصنيف'];
    static $languages = ['ar' => 'عربي', 'en' => 'إنجليزي'];
    $language = '';
    foreach (array_reverse(preg_split('/[^A-Za-z0-9_-]+/', $path, -1, PREG_SPLIT_NO_EMPTY)) as $part) {
        if (isset($languages[$part]) && $language === '') { $language = ' (' . $languages[$part] . ')'; continue; }
        if (isset($names[$part])) return $names[$part] . $language;
        if (!ctype_digit($part)) return '';
    }
    return '';
}

function m1PublishHidden(string $name, mixed $value): void
{
    if (is_array($value)) { foreach ($value as $key => $one) m1PublishHidden($name . '[' . $key . ']', $one); return; }
    if (is_scalar($value)) echo '<input type="hidden" name="' . e($name) . '" value="' . e((string) $value) . '">';
}

function m1PublishView(array $preview): void
{
    $kinds = ['starts' => 'يبدأ ظهوره', 'stops' => 'يتوقف ظهوره', 'changes' => 'يتغيّر'];
    $show = static function (mixed $v): string {
        if ($v === null || $v === '') return '—';
        if (is_bool($v)) return $v ? 'نعم' : 'لا';
        $v = (string) $v;
        return mb_strlen($v) > 400 ? mb_substr($v, 0, 400) . '…' : $v;
    };
    ?>
    <section class="panel confirm" id="confirm-action" aria-labelledby="m1-preview-title" tabindex="-1" dir="rtl" lang="ar">
      <h2 id="m1-preview-title">معاينة قبل التنفيذ</h2>
      <p>لم يتغير شيء بعد. هذا ما سيراه المستخدمون بعد التأكيد.</p>
      <?php if ($preview['outcome'] !== ''): ?><p><strong>نتيجة التجربة:</strong> <?= e($preview['outcome']) ?></p><?php endif; ?>
      <p>يبدأ: <?= e(arabicDigits((string) $preview['counts']['starts'])) ?> · يتغيّر: <?= e(arabicDigits((string) $preview['counts']['changes'])) ?> · يتوقف: <?= e(arabicDigits((string) $preview['counts']['stops'])) ?></p>
      <?php if ($preview['changes'] === []): ?><p>لا يتغيّر ما يراه المستخدمون الآن. سيُعاد بناء الملفات نفسها فقط.</p><?php endif; ?>
      <?php foreach (array_slice($preview['changes'], 0, 100, true) as $key => $change): ?>
        <?php $detail = $preview['detail'][$key] ?? null; $rows = $detail === null ? [] : m1PublishDiff($detail['before'], $detail['after']); ?>
        <?php if ($rows === []): ?>
          <p><?= e($kinds[$change['change']]) ?>: <bdi><?= e($change['label']) ?></bdi></p>
        <?php else: ?>
          <details<?= count($preview['changes']) <= 3 ? ' open' : '' ?>><summary><?= e($kinds[$change['change']]) ?>: <bdi><?= e($change['label']) ?></bdi></summary>
            <div class="table-scroll"><table><thead><tr><th scope="col">الحقل</th><th scope="col">الآن</th><th scope="col">بعد التأكيد</th></tr></thead><tbody>
              <?php foreach ($rows as [$path, $was, $will]): ?><tr><th scope="row"><?php if (($word = m1PublishFieldName((string) $path)) !== ''): ?><?= e($word) ?><br><?php endif; ?><small><bdi dir="ltr"><?= e($path) ?></bdi></small></th><td dir="auto"><?= e($show($was)) ?></td><td dir="auto"><?= e($show($will)) ?></td></tr><?php endforeach; ?>
            </tbody></table></div></details>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php if (count($preview['changes']) > 100): ?><p>و<?= e(arabicDigits((string) (count($preview['changes']) - 100))) ?> عنصرًا آخر داخل التأكيد نفسه.</p><?php endif; ?>
      <p><small><?= e($preview['publication']['type']) ?>. لم يُثبت بعد: <?= e($preview['publication']['remaining']) ?></small></p>
      <?php if (in_array($preview['request']['action'] ?? null, M4_SCREEN_GATED, true)) m4ScreenButton(['kind' => 'gated', 'section' => (string) ($_GET['section'] ?? 'home'), 'post' => $preview['request']]); ?>
      <?php m4PreviewBlockedNotice($preview['publication']); ?>
      <?php if ($preview['token'] !== null): ?>
      <form method="post">
        <?php foreach ($preview['request'] as $name => $value) m1PublishHidden((string) $name, $value); ?>
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="m4_token" value="<?= e($preview['token']) ?>">
        <input type="hidden" name="m4_promise" value="<?= e($preview['promise']) ?>">
        <label class="check"><input type="checkbox" name="m4_confirmed" value="yes" required>راجعت المعاينة وأؤكد التنفيذ</label>
        <button class="primary">تأكيد وتنفيذ</button>
      </form>
      <form method="post"><?php controls('m4_publish_cancel'); ?>
        <input type="hidden" name="m4_token" value="<?= e($preview['token']) ?>">
        <button class="quiet">إلغاء دون أي تغيير</button>
      </form>
      <p><small>التأكيد صالح ١٥ دقيقة ولمرة واحدة، ويسقط إذا تغيّر أي شيء مما ظهر هنا.</small></p>
      <?php endif; ?>
    </section>
    <?php
}
