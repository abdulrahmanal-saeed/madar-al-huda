<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/articles-model.php';

/*
 * M4-04 (REQ-035), owner actions on the life of an article: draft change of its lifecycle, and the two actions that change
 * what readers get RIGHT NOW without publishing the rest of the library: withdrawal and restoration.
 *
 *   - Draft change (state, embargo date, languages, fallback): private, nothing goes live. An approved article is shown by the
 *     next library publication (see library-m4.php, which shows its preview) and never earlier.
 *   - Withdrawal and restoration act on that ONE article in the published payload (and mirror its lifecycle in the draft), after
 *     a preview whose confirmation is bound to the article, its live row, its dependencies and its schedule, and single use.
 * Nothing here deletes an article or its text; a withdrawn article can be restored exactly as it was.
 */

const ARTICLE_M4_DOMAIN = 'library.article';
const ARTICLE_M4_RENDERER = 'library-article/1';

function articleM4Migrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS article_lifecycle_events(
        id INTEGER PRIMARY KEY AUTOINCREMENT, article_id TEXT NOT NULL, action TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL,
        before_json TEXT NOT NULL, after_json TEXT NOT NULL)');
}

/** @return array{state: array, draft: array, published: array} */
function articleM4State(PDO $db): array
{
    $row = $db->query('SELECT draft, revision, published FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if ($row === false) throw new RuntimeException('Library is not initialized');
    return ['state' => $row, 'draft' => json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR),
        'published' => is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : []];
}

function articleM4Find(array $payload, string $id): ?array
{
    foreach ($payload['library']['articles'] ?? [] as $row) if (is_array($row) && ($row['id'] ?? null) === $id) return $row;
    return null;
}

function articleM4Replace(array $payload, string $id, array $row): array
{
    foreach ($payload['library']['articles'] ?? [] as $i => $existing) {
        if (($existing['id'] ?? null) === $id) { $payload['library']['articles'][$i] = $row; return $payload; }
    }
    return $payload;
}

/** The lifecycle a row has after [$action], keeping the owner's embargo, languages and fallback. */
function articleM4Next(array $row, string $action, int $now): array
{
    $life = articleLifecycleOf($row);
    $next = ['state' => $life['state'], 'notBefore' => $life['notBefore'], 'locales' => $life['locales'], 'fallback' => $life['fallback']];
    if ($action === 'withdraw') {
        $next['state'] = 'withdrawn';
        $next['previousState'] = 'approved';
        $next['withdrawnAt'] = $now;
    } else {
        $next['state'] = 'approved';
    }
    return $next;
}

/** The facts the confirmation binds to. Recomputed from the live state when the action runs. */
function articleM4Parts(array $published, array $draft, string $id, string $action): array
{
    $row = articleM4Find($published, $id) ?? [];
    $mine = articleM4Find($draft, $id);
    $cats = array_column(articleCategories($published), null, 'id');
    $category = $row['categoryId'] ?? null;
    return [
        'revision' => ['article' => $id, 'lifecycle' => articleLifecycleOf($row), 'draftLifecycle' => $mine === null ? null : articleLifecycleOf($mine)],
        'assets' => ['cover' => $row['coverImage'] ?? null],
        'dependencies' => ['category' => $category, 'categoryVisible' => $category === null ? true : (($cats[$category]['visible'] ?? true) === true), 'related' => $row['relatedIds'] ?? []],
        'liveBase' => hash('sha256', m4PreviewCanonical($row)),
        'renderer' => ['id' => ARTICLE_M4_RENDERER, 'visualChange' => false],
        'audience' => ['readers' => ['shipped-app', 'newer-app', 'web'], 'locales' => ['ar', 'en']],
        'schedule' => ['notBefore' => articleLifecycleOf($row)['notBefore'], 'action' => $action],
    ];
}

/** What every reader gets for [$row] at [$now]: the shipped app's feed, newer readers and each web language. */
function articleM4Reading(array $row, int $now): array
{
    $feed = articleFeedRow($row, $now);
    // An article with one eligible language and no allowed stand-in reaches the app from the release that reads a single language.
    $newer = $feed === null ? articleFeedRow($row, $now, 2) : null;
    $view = static fn (string $l): string => ($v = articleLocaleView($row, $l, $now)) === null ? 'غير متاح (404)' : ($v['fallback'] ? 'يعرض ' . ($v['lang'] === 'ar' ? 'العربية' : 'الإنجليزية') . ' بدلًا منها' : 'متاح');
    return ['feed' => $feed !== null ? 'ظاهر في التغذية' : ($newer !== null ? 'غائب عن التغذية الحالية، ويظهر بلغته وحدها في إصدار التطبيق القادم' : 'غائب عن التغذية'), 'locales' => ($feed ?? $newer)['locales'] ?? ['ar', 'en'], 'fallback' => $feed['localeFallback'] ?? [],
        'pages' => ['ar' => $view('ar'), 'en' => $view('en')]];
}

/**
 * The preview in front of a withdrawal ('withdraw') or restoration ('rollback'). Writes only the single-use confirmation, and only
 * if the server's table allows the final action. Returns what the owner reads: before and after, now and at the embargo date.
 */
function articleM4Preview(PDO $db, array $user, string $id, string $action, ?int $now = null): array
{
    $now ??= time();
    if (!in_array($action, ['withdraw', 'rollback'], true)) throw new InvalidArgumentException('إجراء غير معروف.');
    $actor = 'user:' . (int) ($user['id'] ?? 0);
    $loaded = articleM4State($db);
    $row = articleM4Find($loaded['published'], $id);
    if ($row === null) throw new InvalidArgumentException('المقال غير منشور؛ لا يوجد ما يُسحب أو يُستعاد.');
    $life = articleLifecycleOf($row);
    if ($action === 'withdraw' && ($life['state'] === 'withdrawn' || $life['state'] !== 'approved')) throw new InvalidArgumentException('المقال ليس معتمدًا ومنشورًا، فلا يُسحب.');
    if ($action === 'rollback' && $life['state'] !== 'withdrawn') throw new InvalidArgumentException('المقال ليس مسحوبًا، فلا يُستعاد.');
    $nextLife = articleM4Next($row, $action, $now);
    $after = $row;
    $after['lifecycle'] = $nextLife;
    if ($action === 'rollback') {
        try { articleValidate($after, articleCategories($loaded['published']), true); }
        catch (InvalidArgumentException $failure) { throw new InvalidArgumentException('لا يمكن استعادته: ' . $failure->getMessage()); }
    }
    $times = ['now' => $now];
    if ($nextLife['notBefore'] !== null && $nextLife['notBefore'] > $now) $times['atNotBefore'] = $nextLife['notBefore'];
    $simulation = ['before' => [], 'after' => []];
    foreach ($times as $label => $at) {
        $simulation['before'][$label] = articleM4Reading($row, $at);
        $simulation['after'][$label] = articleM4Reading($after, $at);
    }
    $parts = articleM4Parts($loaded['published'], $loaded['draft'], $id, $action);
    $publication = m4PreviewPublication(ARTICLE_M4_DOMAIN, $action, $parts);
    $issued = null;
    if ($publication['allowed']) $issued = m4PreviewIssue($db, $actor, ARTICLE_M4_DOMAIN, $id, $action, $parts, $now);
    return ['article' => $id, 'action' => $action, 'title' => $row['title'] ?? null, 'simulation' => $simulation, 'times' => $times,
        'effect' => $action === 'withdraw'
            ? 'يختفي المقال من التغذيتين ومن صفحاته على الويب فورًا؛ تبقى نسخ الأجهزة المخزّنة إلى أن تُحدَّث. نصّه ومرجعه محفوظان ويمكن استعادته.'
            : 'يعود المقال بنصّه المحفوظ كما كان، بشرط تاريخ السماح واللغات المفعّلة.',
        'cachedCopies' => 'الأجهزة التي حمّلت التغذية من قبل تحتفظ بآخر نسخة سليمة عندها حتى تتصل وتُحدَّث؛ الخادم لا يعيد المقال المسحوب بعد الآن (ETag وإصدار المحتوى يتغيّران).',
        'publication' => $publication, 'confirmation' => $issued, 'parts' => $parts];
}

/**
 * Runs a previewed withdrawal or restoration. One transaction: the confirmation is checked against the CURRENT live state, the
 * published article and its mirror in the draft change, an event is written, and every other confirmation of the article is revoked.
 */
function articleM4Apply(PDO $db, array $user, string $id, string $action, string $token, ?int $now = null): array
{
    $now ??= time();
    if (!in_array($action, ['withdraw', 'rollback'], true)) throw new InvalidArgumentException('إجراء غير معروف.');
    $actor = 'user:' . (int) ($user['id'] ?? 0);
    articleM4Migrate($db);
    m4PreviewMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $loaded = articleM4State($db);
        $row = articleM4Find($loaded['published'], $id);
        if ($row === null) throw new InvalidArgumentException('المقال لم يعد منشورًا.');
        $life = articleLifecycleOf($row);
        if (($action === 'withdraw' && $life['state'] !== 'approved') || ($action === 'rollback' && $life['state'] !== 'withdrawn')) {
            throw new InvalidArgumentException('تغيّرت حالة المقال منذ المعاينة. اعرض المعاينة من جديد.');
        }
        m4PreviewConsume($db, $actor, $token, ARTICLE_M4_DOMAIN, $id, $action, articleM4Parts($loaded['published'], $loaded['draft'], $id, $action), $now);
        $after = $row;
        $after['lifecycle'] = articleM4Next($row, $action, $now);
        if ($action === 'rollback') {
            $clean = $after['lifecycle'];
            unset($clean['withdrawnAt'], $clean['previousState']);
            $after['lifecycle'] = $clean;
            articleValidate($after, articleCategories($loaded['published']), true);
        }
        $published = articleM4Replace($loaded['published'], $id, $after);
        $draft = $loaded['draft'];
        $mine = articleM4Find($draft, $id);
        $draftChanged = false;
        if ($mine !== null && ($action === 'withdraw' || articleLifecycleOf($mine)['state'] === 'withdrawn')) {
            $mirror = $mine;
            $mirror['lifecycle'] = $after['lifecycle'];
            $draft = articleM4Replace($draft, $id, $mirror);
            $draftChanged = true;
        }
        $db->prepare('UPDATE library SET published = ?' . ($draftChanged ? ', draft = ?, revision = revision + 1' : '') . ' WHERE id = 1')
            ->execute($draftChanged ? [encode($published), encode($draft)] : [encode($published)]);
        $db->prepare('INSERT INTO article_lifecycle_events(article_id, action, actor, at, before_json, after_json) VALUES(?,?,?,?,?,?)')
            ->execute([$id, $action, $actor, $now, encode($row['lifecycle'] ?? null), encode($after['lifecycle'])]);
        m4PreviewRevokeSubject($db, ARTICLE_M4_DOMAIN, $id, $now);
        $db->exec('COMMIT');
    } catch (Throwable $failure) {
        $db->exec('ROLLBACK');
        throw $failure;
    }
    return ['article' => $id, 'action' => $action, 'lifecycle' => $after['lifecycle']];
}

/** Draft-only change of one article's lifecycle. Nothing goes live; the library revision the window saw must still be current. */
function articleM4Draft(PDO $db, array $user, string $id, array $patch, int $revision, ?int $now = null): array
{
    $now ??= time();
    articleM4Migrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $loaded = articleM4State($db);
        if ((int) $loaded['state']['revision'] !== $revision) throw new InvalidArgumentException('تغيّرت المسودة. أعِد فتح الصفحة ثم احفظ التعديل.');
        $next = articleLifecycleDraft($loaded['draft'], $id, $patch, $now);
        $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode($next)]);
        $db->exec('COMMIT');
    } catch (Throwable $failure) {
        $db->exec('ROLLBACK');
        throw $failure;
    }
    return articleLifecycleOf(articleM4Find($next, $id) ?? []);
}
