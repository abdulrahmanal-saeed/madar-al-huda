<?php
declare(strict_types=1);

require_once __DIR__ . '/publication-jobs.php';
require_once __DIR__ . '/content-news.php';
require_once __DIR__ . '/site-model.php';

/*
 * M6-06 (REQ-057): the notifications the owner sends to phones that allowed them.
 *
 * A message is a draft or a template. Approving one freezes it and writes down every time it goes out, each as a run of its own, so one time
 * or a whole series can be cancelled before it is due. What the records say is only what is known: waiting, taken by the provider, failed and
 * why, or unknown. Nobody can know from here that a phone showed it, and nothing here claims so or asks the phone.
 *
 * Language and category are chosen on the phone: the server never learns who reads what. What was sent cannot be taken back.
 */

const NOTIFY_DOMAIN = 'news.campaign';
const NOTIFY_RENDERER = 'news-campaign/1';
const NOTIFY_TITLE = 80;
const NOTIFY_BODY = 220;
const NOTIFY_CATEGORIES = ['academy' => ['الأكاديمية والدروس', 'Academy and lessons'], 'library' => ['المكتبة والمقالات', 'Library and articles'], 'worship' => ['العبادة والمواسم', 'Worship and seasons'], 'app' => ['جديد التطبيق', 'New in the app']];
const NOTIFY_MAX_RUNS = 60;
const NOTIFY_LATE = 3 * 3600;
const NOTIFY_LEASE = 120;
const NOTIFY_ATTEMPTS = 5;
/** The most a message to a topic may weigh. Firebase's older limit for topics is used, because it is the smaller of the two it gives. */
const NOTIFY_BYTES = 2000;
const NOTIFY_WEEK = 7 * 86400;

function notifyTables(PDO $db): void
{
    contentNewsTable($db);
    $db->exec("CREATE TABLE IF NOT EXISTS notify_messages (id TEXT PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', revision INTEGER NOT NULL, doc TEXT NOT NULL, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL)");
    $db->exec('CREATE TABLE IF NOT EXISTS notify_series (id TEXT PRIMARY KEY, message TEXT NOT NULL, doc TEXT NOT NULL, doc_sha TEXT NOT NULL, plan TEXT NOT NULL, actor INTEGER NOT NULL, fingerprint TEXT NOT NULL, created_at INTEGER NOT NULL)');
    $db->exec("CREATE TABLE IF NOT EXISTS notify_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, series TEXT NOT NULL, due_at INTEGER NOT NULL, status TEXT NOT NULL, news_id INTEGER, note TEXT NOT NULL DEFAULT '', attempts INTEGER NOT NULL DEFAULT 0,
        doubt INTEGER NOT NULL DEFAULT 0, next_run_at INTEGER NOT NULL DEFAULT 0, lease_owner TEXT NOT NULL DEFAULT '', lease_until INTEGER NOT NULL DEFAULT 0, provider_ref TEXT NOT NULL DEFAULT '', opened_at INTEGER, updated_at INTEGER NOT NULL, UNIQUE(series, due_at))");
    $db->exec('CREATE INDEX IF NOT EXISTS notify_runs_due ON notify_runs(status, due_at)');
    // What newer phones read of a message, beside the plain row the shipped ones read.
    $db->exec('CREATE TABLE IF NOT EXISTS notify_items (news_id INTEGER PRIMARY KEY, item TEXT NOT NULL)');
}

function notifyReady(PDO $db): bool { return $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'notify_runs'")->fetchColumn() !== false; }

// ---- Where a notification leads ------------------------------------------------------------------------------------------------------------

/** The titles of what is published now, by kind. A draft or a withdrawn item is not in the list, so it cannot be chosen. @return array<string, array<string, array{ar: string, en: string}>> */
function notifyPublished(PDO $db): array
{
    $has = static fn (string $table): bool => $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '$table'")->fetchColumn() !== false;
    $title = static function (mixed $t, string $id): array {
        $pick = static fn (string $l): string => is_array($t) && is_string($t[$l] ?? null) ? trim($t[$l]) : '';
        return ['ar' => $pick('ar') ?: ($pick('en') ?: $id), 'en' => $pick('en') ?: ($pick('ar') ?: $id)];
    };
    $out = ['lesson' => [], 'journey' => [], 'article' => []];
    if ($has('academy_items')) foreach ($db->query("SELECT i.id, json_extract(r.body, '$.title') AS title FROM academy_items i JOIN academy_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.published_revision WHERE i.kind = 'lesson' ORDER BY i.level, i.track, i.sort_order, i.id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D', (string) $r['id']) === 1) $out['lesson'][$r['id']] = $title(is_string($r['title']) ? (json_decode($r['title'], true) ?? ['ar' => $r['title']]) : null, $r['id']);
    }
    if ($has('journey_releases')) {
        require_once __DIR__ . '/journeys-imports.php';
        // The very list the app asks for: released, turned on, and within its dates.
        foreach (json_decode(jrnStageBundle($db)['files']['catalog.json'], true, 32, JSON_THROW_ON_ERROR)['journeys'] as $j) if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', (string) $j['id']) === 1) $out['journey'][$j['id']] = $title($j['title'], $j['id']);
    }
    require_once __DIR__ . '/articles-model.php';
    $library = library($db)['published'] ?? null;
    foreach (is_string($library) ? articleVisiblePayload(json_decode($library, true, 64, JSON_THROW_ON_ERROR), time(), 2)['library']['articles'] : [] as $r) {
        if (is_string($r['id'] ?? null) && preg_match('/^[a-z0-9][a-z0-9_-]{0,95}$/D', $r['id']) === 1) $out['article'][$r['id']] = $title($r['title'] ?? null, $r['id']);
    }
    return $out;
}

/** The screens a notification may open: the app's own, the library's sections, and their seasons and episodes. @return array<string, array{0: string, 1: string}> route => names */
function notifyScreens(PDO $db): array
{
    $out = SITE_ROUTE_NAMES;
    $published = library($db)['published'] ?? null;
    foreach (contentNewsTargets(is_string($published) ? json_decode($published, true, 64, JSON_THROW_ON_ERROR) : []) as $route => $name) if (!str_starts_with($route, '/learning/')) $out[$route] ??= [$name, $name];
    $out['/settings/reminders'] = ['التذكيرات', 'Reminders'];
    $out['/settings/downloads'] = ['مركز التحميل', 'Downloads'];
    return $out;
}

/**
 * A destination as it stands now.
 *
 * @return ?array{route: string, section: string, old: string, name: array, open: bool} route for this app version and later; section opens instead when the item itself is gone; old for the versions before it
 */
function notifyTarget(PDO $db, string $target, ?array $published = null, ?array $screens = null): ?array
{
    [$kind, $id] = explode(':', $target, 2) + [1 => ''];
    if ($kind === 'screen') {
        $screens ??= notifyScreens($db);
        if (!isset($screens[$id])) return null;
        $known = is_string($raw = library($db)['published'] ?? null) ? contentNewsTargets(json_decode($raw, true, 64, JSON_THROW_ON_ERROR)) : contentNewsTargets([]);
        $old = ['/library/lessons' => '/learning/lessons', '/library/prophet-stories' => '/learning/prophet-stories'][$id] ?? $id;
        return ['route' => $id, 'section' => str_starts_with($id, '/library/s/') ? '/library' : $id, 'old' => isset($known[$old]) ? $old : '/home', 'name' => array_combine(['ar', 'en'], $screens[$id]), 'open' => true];
    }
    $place = ['lesson' => ['/academy/lesson/', '/academy', '/home'], 'journey' => ['/journeys/', '/journeys', '/home'], 'article' => ['/library/articles?id=', '/library/articles', '/library/articles']][$kind] ?? null;
    if ($place === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,95}$/D', $id) !== 1) return null;
    $name = ($published ?? notifyPublished($db))[$kind][$id] ?? null;
    return ['route' => $name === null ? $place[1] : $place[0] . $id, 'section' => $place[1], 'old' => $place[2], 'name' => $name ?? ['ar' => $id, 'en' => $id], 'open' => $name !== null];
}

// ---- Drafts and templates ------------------------------------------------------------------------------------------------------------------

function notifyBlank(): array { return ['title' => ['ar' => '', 'en' => ''], 'body' => ['ar' => '', 'en' => ''], 'image' => null, 'category' => 'app', 'locales' => ['ar', 'en'], 'target' => 'screen:/home', 'audience' => 'dev']; }

/** Starting points. They say nothing about a particular lesson, so every one is finished by hand. @return array<string, array{0: array, 1: array}> */
function notifyStarters(): array
{
    $t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
    return [
        'blank' => [$t('إشعار فارغ', 'Empty notification'), []],
        'lesson' => [$t('درس جديد', 'New lesson'), ['title' => $t('درس جديد في الأكاديمية', 'New Academy lesson'), 'category' => 'academy', 'target' => 'screen:/academy']],
        'article' => [$t('مقال جديد', 'New article'), ['title' => $t('مقال جديد في المكتبة', 'New article in the library'), 'category' => 'library', 'target' => 'screen:/library/articles']],
        'season' => [$t('موسم', 'Season'), ['title' => $t('رمضان في مدار الهدى', 'Ramadan in Madar Al-Huda'), 'category' => 'worship', 'target' => 'screen:/worship/ramadan']],
    ];
}

function notifyShape(PDO $db, array $doc): array
{
    $target = is_string($doc['target'] ?? null) ? $doc['target'] : '';
    if (notifyTarget($db, $target) === null) throw new InvalidArgumentException(m2L('اختر ما يفتحه الإشعار من القائمة.', 'Choose from the list what the notification opens.'));
    if (!isset(NOTIFY_CATEGORIES[$doc['category'] ?? ''])) throw new InvalidArgumentException(m2L('اختر فئة الإشعار.', 'Choose the notification’s category.'));
    $line = static function (array $t): array { foreach ($t as &$x) $x = trim(preg_replace('/\s+/u', ' ', $x) ?? ''); return $t; };
    return ['title' => $line(siteText($doc['title'] ?? null, NOTIFY_TITLE, m2L('العنوان', 'Title'))), 'body' => siteText($doc['body'] ?? null, NOTIFY_BODY, m2L('النص', 'Text')), 'image' => siteImage($doc['image'] ?? null), 'category' => $doc['category'],
        'locales' => array_values(array_intersect(['ar', 'en'], is_array($doc['locales'] ?? null) ? $doc['locales'] : [])), 'target' => $target, 'audience' => ($doc['audience'] ?? '') === 'live' ? 'live' : 'dev'];
}

/** @return array{id: string, kind: string, name: string, revision: int, doc: array, updated_at: int} */
function notifyMessage(PDO $db, string $id): array
{
    $q = $db->prepare('SELECT * FROM notify_messages WHERE id = ?');
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('هذا الإشعار غير موجود.', 'There is no such notification.'));
    return ['doc' => json_decode($r['doc'], true, 32, JSON_THROW_ON_ERROR), 'revision' => (int) $r['revision'], 'updated_at' => (int) $r['updated_at']] + $r;
}

/** A new draft: empty, from a starting point, or a copy of a draft, a template or something already sent. */
function notifyNew(PDO $db, array $user, string $from = 'blank', string $kind = 'draft', string $name = ''): string
{
    $actor = siteActor($user);
    $starter = notifyStarters()[$from] ?? null;
    if ($starter !== null) $doc = $starter[1] + notifyBlank();
    elseif (str_starts_with($from, 's-')) {
        $q = $db->prepare('SELECT doc FROM notify_series WHERE id = ?');
        $q->execute([$from]);
        $doc = json_decode((string) $q->fetchColumn(), true, 32) ?? throw new InvalidArgumentException(m2L('هذا الإشعار غير موجود.', 'There is no such notification.'));
    } else $doc = notifyMessage($db, $from)['doc'];
    // A copy goes to the test phones until the owner chooses everyone again, and opens a place that is still there.
    $doc['audience'] = 'dev';
    if (notifyTarget($db, (string) $doc['target']) === null) $doc['target'] = 'screen:/home';
    if ($kind === 'template' && trim($name) === '') throw new InvalidArgumentException(m2L('اكتب اسم القالب.', 'Write the template’s name.'));
    $id = ($kind === 'template' ? 't-' : 'n-') . bin2hex(random_bytes(6));
    $db->prepare('INSERT INTO notify_messages(id, kind, name, revision, doc, updated_at, updated_by) VALUES(?,?,?,1,?,?,?)')->execute([$id, $kind === 'template' ? 'template' : 'draft', mb_substr(trim($name), 0, 60), m4PreviewCanonical(notifyShape($db, $doc)), time(), $actor]);
    return $id;
}

function notifySave(PDO $db, array $user, string $id, int $revision, array $doc): void
{
    $actor = siteActor($user);
    $made = m4PreviewCanonical(notifyShape($db, $doc));
    $q = $db->prepare('UPDATE notify_messages SET doc = ?, revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ? AND revision = ?');
    $q->execute([$made, time(), $actor, $id, $revision]);
    if ($q->rowCount() !== 1) throw new InvalidArgumentException(m2L('حُفظ هذا الإشعار من نافذة أخرى بعد أن فتحته. حدّث الصفحة وراجع قبل الحفظ.', 'This notification was saved from another window after you opened it. Refresh the page and check before saving.'));
}

/** Removes a draft or a template. What was approved from it keeps its own copy. */
function notifyDelete(PDO $db, array $user, string $id): void
{
    siteActor($user);
    notifyMessage($db, $id);
    $db->prepare('DELETE FROM notify_messages WHERE id = ?')->execute([$id]);
}

// ---- When ----------------------------------------------------------------------------------------------------------------------------------

/**
 * The times a plan means, in Cairo's clock. Each day of a series keeps the hour on the wall, summer or winter; an hour the clocks jump over on
 * one day goes out an hour later that day.
 *
 * @param array{mode: string, start?: string, every?: string, days?: list<int>, until?: string} $when
 * @return array{plan: array, runs: list<array{at: int, moved: bool}>}
 */
function notifyWhen(array $when, int $now, int $tolerance = 0): array
{
    $mode = in_array($when['mode'] ?? '', ['now', 'once', 'repeat'], true) ? $when['mode'] : 'now';
    if ($mode === 'now') return ['plan' => ['mode' => 'now'], 'runs' => [['at' => $now, 'moved' => false]]];
    $start = is_string($when['start'] ?? null) ? $when['start'] : '';
    $first = publicationMoment($start)['at'];
    if ($first < $now - $tolerance) throw new InvalidArgumentException(m2L('وقت الإرسال فات.', 'The time to send has passed.'));
    if ($first > $now + PUBLICATION_MAX_AHEAD) throw new InvalidArgumentException(m2L('أبعد موعد بعد 400 يوم.', 'The furthest time is 400 days ahead.'));
    if ($mode === 'once') return ['plan' => ['mode' => 'once', 'start' => $start], 'runs' => [['at' => $first, 'moved' => false]]];
    $every = in_array($when['every'] ?? '', ['day', 'week', 'month'], true) ? $when['every'] : throw new InvalidArgumentException(m2L('اختر التكرار: كل يوم أو أسبوع أو شهر.', 'Choose how it repeats: each day, week or month.'));
    $until = is_string($when['until'] ?? null) ? $when['until'] : '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $until) !== 1 || !checkdate((int) substr($until, 5, 2), (int) substr($until, 8, 2), (int) substr($until, 0, 4))) throw new InvalidArgumentException(m2L('حدد آخر يوم للتكرار.', 'Give the last day of the series.'));
    $days = array_values(array_unique(array_filter(array_map('intval', is_array($when['days'] ?? null) ? $when['days'] : []), static fn (int $d): bool => $d >= 1 && $d <= 7)));
    sort($days);
    [$day, $clock] = explode('T', $start);
    $date = new DateTimeImmutable($day, new DateTimeZone('UTC'));
    if ($days === [] || $every !== 'week') $days = $every === 'week' ? [(int) $date->format('N')] : [];
    $runs = [];
    for ($i = 0; $i <= 400; $i++) {
        $d = $date->modify("+$i days");
        if ($d->format('Y-m-d') > $until) break;
        // The 31st of a month that has none is its last day.
        if ($every === 'week' && !in_array((int) $d->format('N'), $days, true)) continue;
        if ($every === 'month' && (int) $d->format('j') !== min((int) $date->format('j'), (int) $d->format('t'))) continue;
        $moved = false;
        try { $at = publicationMoment($d->format('Y-m-d') . 'T' . $clock)['at']; } catch (InvalidArgumentException) { $at = publicationMoment($d->format('Y-m-d') . 'T' . sprintf('%02d', (int) substr($clock, 0, 2) + 1) . substr($clock, 2))['at']; $moved = true; }
        $runs[] = ['at' => $at, 'moved' => $moved];
        if (count($runs) > NOTIFY_MAX_RUNS) throw new InvalidArgumentException(m2L('السلسلة أطول من ' . NOTIFY_MAX_RUNS . ' موعدًا. قرّب آخر يوم.', 'The series is longer than ' . NOTIFY_MAX_RUNS . ' times. Choose an earlier last day.'));
    }
    if (count($runs) < 2) throw new InvalidArgumentException(m2L('التكرار ينتهي قبل الموعد الثاني. اختر موعدًا واحدًا، أو أبعد آخر يوم.', 'The series ends before its second time. Choose a single time, or a later last day.'));
    return ['plan' => ['mode' => 'repeat', 'start' => $start, 'every' => $every, 'days' => $days, 'until' => $until], 'runs' => $runs];
}

// ---- What phones get -----------------------------------------------------------------------------------------------------------------------

/** The message as phones read it. @return array{old: array{title: string, body: string, route: string}, item: array} */
function notifyItem(array $doc, array $target): array
{
    $only = static fn (array $t): array => array_intersect_key($t, array_flip($doc['locales']));
    return ['old' => ['title' => $only($doc['title'])['ar'] ?? '', 'body' => $only($doc['body'])['ar'] ?? '', 'route' => $target['old']],
        'item' => ['title' => $only($doc['title']), 'body' => $only($doc['body']), 'image' => $doc['image']['path'] ?? '', 'category' => $doc['category'], 'route' => $target['route'], 'section' => $target['section']]];
}

/** The body of the request to the provider. One topic for everyone: which language and which categories is decided on the phone. The Arabic text goes once, in the fields every version reads. */
function notifyPayload(int $id, string $channel, int $created, array $made): array
{
    unset($made['item']['title']['ar'], $made['item']['body']['ar']);
    return ['message' => ['topic' => 'madar-content-' . $channel, 'data' => ['id' => (string) $id, 'channel' => $channel, 'created_at' => (string) $created] + $made['old'] + ['v2' => encode($made['item'])],
        'android' => ['priority' => 'high', 'ttl' => NOTIFY_WEEK . 's']]];
}

/**
 * Hands one message to Firebase. The answer says what is known: accepted, refused (asking again changes nothing), retry (it was not taken), or
 * unknown (the request left and no answer came).
 *
 * @return array{state: string, ref: string, why: string}
 */
function notifyFirebase(array $payload): array
{
    $answer = static fn (string $state, string $why = '', string $ref = ''): array => ['state' => $state, 'ref' => $ref, 'why' => $why];
    try {
        $account = json_decode((string) file_get_contents(storage() . '/firebase-messaging.json'), true, 19, JSON_THROW_ON_ERROR);
        $project = $account['project_id'] ?? '';
        if (!is_string($project) || preg_match('/\A[a-z0-9][a-z0-9-]{3,63}\z/', $project) !== 1) return $answer('refused', 'firebase-messaging.json');
        $token = contentNewsToken($account);
    } catch (JsonException) { return $answer('refused', 'firebase-messaging.json'); } catch (Throwable) { return $answer('retry', 'token'); }
    $curl = curl_init("https://fcm.googleapis.com/v1/projects/$project/messages:send");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => encode($payload), CURLOPT_HTTPHEADER => ["Authorization: Bearer $token", 'Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($curl);
    return notifyAnswer((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), curl_errno($curl), is_string($body) ? $body : '');
}

/** What an answer of the provider means. Kept apart so that it can be tried without one. */
function notifyAnswer(int $status, int $error, string $body): array
{
    $data = json_decode($body, true);
    if ($status >= 200 && $status < 300) return ['state' => 'accepted', 'ref' => is_string($data['name'] ?? null) ? substr($data['name'], -60) : '', 'why' => ''];
    $why = trim($status . ' ' . (is_string($data['error']['status'] ?? null) && preg_match('/^[A-Z_]{1,40}$/D', $data['error']['status']) === 1 ? $data['error']['status'] : ''));
    if ($status === 0) return in_array($error, [5, 6, 7, 35, 60], true) ? ['state' => 'retry', 'ref' => '', 'why' => 'connection'] : ['state' => 'unknown', 'ref' => '', 'why' => 'no answer'];
    return ['state' => $status === 429 || $status >= 500 ? 'retry' : 'refused', 'ref' => '', 'why' => $why];
}

function notifyProviderReady(): bool { $f = storage() . '/firebase-messaging.json'; return is_file($f) && !is_link($f); }
function notifyLive(): bool { return getenv('MADAR_NEWS_LIVE') === '1'; }

// ---- Preview and confirmation --------------------------------------------------------------------------------------------------------------

/** @return list<string> everything that stops this message from going out */
function notifyProblems(PDO $db, array $doc, ?array $target): array
{
    $why = [];
    if ($doc['locales'] === []) $why[] = m2L('اختر لغة واحدة على الأقل.', 'Choose at least one language.');
    foreach ($doc['locales'] as $l) foreach (['title' => m2L('العنوان', 'the title'), 'body' => m2L('النص', 'the text')] as $f => $name) if (trim($doc[$f][$l]) === '') $why[] = ($l === 'ar' ? m2L('ناقص بالعربية: ', 'Missing in Arabic: ') : m2L('ناقص بالإنجليزية: ', 'Missing in English: ')) . $name;
    if ($target === null || !$target['open']) $why[] = m2L('ما يفتحه الإشعار لم يعد منشورًا. اختر وجهة أخرى.', 'What the notification opens is no longer published. Choose another.');
    if ($doc['image'] !== null) {
        $file = ROOT . $doc['image']['path'];
        if (!is_file($file) || hash_file('sha256', $file) !== $doc['image']['sha256']) $why[] = m2L('الصورة غير موجودة على الخادم.', 'The picture is not on the server.');
        elseif (filesize($file) > 1048576) $why[] = m2L('الصورة أكبر من 1 ميجا، فلن يحمّلها الهاتف.', 'The picture is over 1 MB, so phones will not load it.');
    }
    if ($doc['audience'] === 'live' && !notifyLive()) $why[] = m2L('الإرسال لكل المستخدمين غير مفعّل على هذا الخادم. جرّب على أجهزة الاختبار.', 'Sending to everyone is not turned on on this server. Try the test phones.');
    if ($target !== null && strlen(encode(notifyPayload(PHP_INT_MAX, 'live', time(), notifyItem($doc, $target)))) > NOTIFY_BYTES) $why[] = m2L('الإشعار أكبر من الحد الذي يقبله المزوّد. قصّر النص.', 'The notification is larger than the provider accepts. Shorten it.');
    return array_values(array_unique($why));
}

/** What the owner should know and may still go past. */
function notifyWarnings(PDO $db, array $doc, array $runs): array
{
    $out = [];
    if ($doc['audience'] === 'live') {
        $q = $db->prepare("SELECT COUNT(*) FROM notify_runs r JOIN notify_series s ON s.id = r.series WHERE json_extract(s.doc, '$.audience') = 'live' AND r.status NOT IN ('cancelled', 'missed', 'blocked') AND r.due_at BETWEEN ? AND ?");
        foreach ($runs as $r) { $q->execute([$r['at'] - 43200, $r['at'] + 43200]); if ((int) $q->fetchColumn() > 0) { $out[] = m2L('يوجد إشعار آخر لكل المستخدمين خلال نفس نصف اليوم. كثرة الإشعارات تجعل الناس يغلقونها.', 'Another notification to everyone goes out within the same half day. Too many make people turn them off.'); break; } }
    }
    if (!notifyProviderReady()) $out[] = m2L('مزوّد الإرسال غير مجهّز على هذا الخادم. يصل الإشعار فقط عندما يسأل التطبيق الخادم، كل نصف ساعة تقريبًا.', 'No provider is set up on this server. The notification is found only when the app asks the server, about every half hour.');
    if (count($doc['locales']) === 1) $out[] = $doc['locales'] === ['ar'] ? m2L('لن يصل لمن يستخدم التطبيق بالإنجليزية من نسخة 9.', 'Those who use the app in English from version 9 will not get it.') : m2L('لن يصل لمن يستخدم التطبيق بالعربية، ولا للنسخ الأقدم من 9.', 'Those who use the app in Arabic, and versions before 9, will not get it.');
    foreach ($runs as $r) if ($r['moved']) { $out[] = m2L('في يوم بداية التوقيت الصيفي يخرج بعد الساعة المكتوبة بساعة، لأن ساعته غير موجودة في ذلك اليوم.', 'On the day summer time starts it goes out one hour after the hour written, because that hour does not exist on that day.'); break; }
    return $out;
}

function notifyPlan(PDO $db, string $id, array $when, int $now, int $tolerance = 0): array
{
    if (!siteEnabled()) throw new InvalidArgumentException(m2L('مركز الإشعارات غير مفعّل على هذا الخادم.', 'The notification centre is not turned on on this server.'));
    $message = notifyMessage($db, $id);
    if ($message['kind'] !== 'draft') throw new InvalidArgumentException(m2L('القالب لا يُرسل. أنشئ منه إشعارًا.', 'A template is not sent. Make a notification from it.'));
    $times = notifyWhen($when, $now, $tolerance);
    $target = notifyTarget($db, $message['doc']['target']);
    $doc = $message['doc'];
    return ['message' => $message, 'doc' => $doc, 'target' => $target, 'plan' => $times['plan'], 'runs' => $times['runs'], 'problems' => notifyProblems($db, $doc, $target), 'warnings' => notifyWarnings($db, $doc, $times['runs']),
        'made' => $target === null ? null : notifyItem($doc, $target),
        'parts' => ['revision' => ['message' => $id, 'revision' => $message['revision'], 'doc' => hash('sha256', m4PreviewCanonical($doc))], 'assets' => $doc['image']['sha256'] ?? null, 'dependencies' => ['target' => $target, 'provider' => notifyProviderReady()], 'liveBase' => null,
            'renderer' => ['id' => NOTIFY_RENDERER, 'visualChange' => false], 'audience' => ['target' => $doc['audience'], 'locales' => $doc['locales']], 'schedule' => $times['plan']]];
}

function notifyPreview(PDO $db, array $user, string $id, array $when, ?int $now = null): array
{
    $now ??= time();
    $actor = siteActor($user);
    $plan = notifyPlan($db, $id, $when, $now);
    $verdict = m4PreviewVerdict($db, $actor, NOTIFY_DOMAIN, $id, 'publish', $plan['parts'], $now);
    return $plan + ['when' => $when, 'publication' => $verdict, 'confirmation' => $plan['problems'] === [] && $verdict['allowed'] ? m4PreviewIssue($db, $actor, NOTIFY_DOMAIN, $id, 'publish', $plan['parts'], $now) : null];
}

/** Approves the message as it was previewed and writes down its times. The worker sends it; [$id] stays a draft that can be used again. */
function notifyApprove(PDO $db, array $user, string $id, array $when, string $token, ?int $now = null): string
{
    $now ??= time();
    $actor = siteActor($user);
    notifyTables($db);
    m4PreviewMigrate($db);
    return locked($db, static function () use ($db, $user, $actor, $id, $when, $token, $now): string {
        $plan = notifyPlan($db, $id, $when, $now, PUBLICATION_LATE);
        if ($plan['problems'] !== []) throw new InvalidArgumentException(implode(' ', $plan['problems']));
        m4PreviewConsume($db, $actor, $token, NOTIFY_DOMAIN, $id, 'publish', $plan['parts'], $now);
        $series = 's-' . bin2hex(random_bytes(8));
        $doc = m4PreviewCanonical($plan['doc']);
        $db->prepare('INSERT INTO notify_series(id, message, doc, doc_sha, plan, actor, fingerprint, created_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$series, $id, $doc, hash('sha256', $doc), m4PreviewCanonical($plan['plan']), (int) $user['id'], m4PreviewFingerprint(NOTIFY_DOMAIN, $id, 'publish', $plan['parts']), $now]);
        $q = $db->prepare("INSERT INTO notify_runs(series, due_at, status, updated_at) VALUES(?, ?, 'scheduled', ?)");
        foreach ($plan['runs'] as $r) $q->execute([$series, $r['at'], $now]);
        return $series;
    });
}

/** Cancels one time that has not come, or with [$run] null all that are left of a series. @return int how many */
function notifyCancel(PDO $db, array $user, string $series, ?int $run = null, ?int $now = null): int
{
    siteActor($user);
    $now ??= time();
    return locked($db, static function () use ($db, $series, $run, $now): int {
        // A run in the hands of a worker is no longer only waiting: its own check of the state decides, not this.
        $q = $db->prepare("UPDATE notify_runs SET status = 'cancelled', updated_at = ? WHERE series = ? AND status = 'scheduled'" . ($run === null ? '' : ' AND id = ?'));
        $q->execute($run === null ? [$now, $series] : [$now, $series, $run]);
        if ($q->rowCount() === 0) throw new InvalidArgumentException(m2L('لم يبقَ موعد لإلغائه: خرج الإشعار أو أُلغي. ما خرج لا يمكن سحبه.', 'No time is left to cancel: it went out or was cancelled. What went out cannot be taken back.'));
        return $q->rowCount();
    });
}

/** Stops phones that have not asked yet from finding a message. Those that already have it keep it. */
function notifyStop(PDO $db, array $user, int $run, ?int $now = null): void
{
    siteActor($user);
    $now ??= time();
    locked($db, static function () use ($db, $run, $now): void {
        $q = $db->prepare("SELECT r.news_id FROM notify_runs r JOIN content_news c ON c.id = r.news_id WHERE r.id = ? AND c.state <> 'stopped'");
        $q->execute([$run]);
        $news = $q->fetchColumn();
        if ($news === false) throw new InvalidArgumentException(m2L('هذا الإشعار لم يخرج، أو أُوقف من قبل.', 'This notification did not go out, or was stopped before.'));
        $db->prepare("UPDATE content_news SET state = 'stopped' WHERE id = ?")->execute([$news]);
        $db->prepare("UPDATE notify_runs SET next_run_at = 0, note = ?, status = CASE WHEN status = 'sending' THEN 'stopped' ELSE status END, updated_at = ? WHERE id = ?")->execute([m2L('أوقفته بعد خروجه. من وصله يبقى عنده.', 'You stopped it after it went out. Those who have it keep it.'), $now, $run]);
    });
}

/** Asks the provider again about a run that failed or whose answer was lost. The same number goes with it, so a phone that has it shows nothing twice. */
function notifyAgain(PDO $db, array $user, int $run, ?int $now = null): void
{
    siteActor($user);
    $now ??= time();
    $q = $db->prepare("UPDATE notify_runs SET status = 'sending', attempts = 0, doubt = CASE WHEN status = 'unknown' THEN 1 ELSE 0 END, next_run_at = ?, lease_owner = '', lease_until = 0, updated_at = ? WHERE id = ? AND status IN ('failed', 'unknown', 'feed') AND news_id IN (SELECT id FROM content_news WHERE state <> 'stopped' AND created_at > ?)");
    $q->execute([$now, $now, $run, $now - NOTIFY_WEEK]);
    if ($q->rowCount() !== 1) throw new InvalidArgumentException(m2L('لا يُعاد إلا إشعار فشل أو لم تُعرف نتيجته خلال أسبوع.', 'Only a notification that failed, or whose result is unknown, can be tried again, within a week.'));
}

// ---- The worker ----------------------------------------------------------------------------------------------------------------------------

/**
 * One run of the worker. Every due time is claimed by one worker, put where phones that ask will find it, and handed to the provider. The row
 * phones read is written once and before the provider is asked, so a broken run never makes a second notification.
 *
 * @param ?callable(array): array{state: string, ref: string, why: string} $provider null: Firebase when it is set up
 * @return array{sent: int, failed: int}
 */
function notifyTick(PDO $db, ?int $now = null, ?callable $provider = null, string $worker = ''): array
{
    $now ??= time();
    $out = ['sent' => 0, 'failed' => 0];
    if (!siteEnabled() || !notifyReady($db)) return $out;
    notifyTables($db);
    $worker = $worker !== '' ? $worker : 'w-' . bin2hex(random_bytes(6));
    $provider ??= notifyProviderReady() ? notifyFirebase(...) : null;
    for ($i = 0; $i < NOTIFY_MAX_RUNS; $i++) {
        $job = locked($db, static fn (): ?array => notifyClaim($db, $now, $worker));
        if ($job === null) break;
        if (!isset($job['payload'])) continue;
        try { $answer = $provider === null ? ['state' => 'feed', 'ref' => '', 'why' => ''] : $provider($job['payload']); } catch (Throwable) { $answer = ['state' => 'unknown', 'ref' => '', 'why' => 'broken run']; }
        $out[in_array($answer['state'], ['accepted', 'feed'], true) ? 'sent' : 'failed']++;
        locked($db, static fn () => notifyRecord($db, $job, $answer, $worker, $now));
    }
    return $out;
}

/** The next run whose time has come, or null. One without a payload was settled here (missed or not allowed) and nothing goes out for it. */
function notifyClaim(PDO $db, int $now, string $worker): ?array
{
    $q = $db->prepare("SELECT r.*, s.doc, s.doc_sha, s.actor FROM notify_runs r JOIN notify_series s ON s.id = r.series WHERE r.lease_until <= :now AND ((r.status = 'scheduled' AND r.due_at <= :now) OR (r.status = 'sending' AND r.next_run_at <= :now)) ORDER BY r.due_at, r.id LIMIT 1");
    $q->execute(['now' => $now]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if ($r === false) return null;
    $set = static function (string $status, string $note) use ($db, $r, $now): array { $db->prepare("UPDATE notify_runs SET status = ?, note = ?, updated_at = ?, lease_owner = '', lease_until = 0 WHERE id = ?")->execute([$status, $note, $now, $r['id']]); return ['id' => (int) $r['id']]; };
    $doc = json_decode($r['doc'], true, 32, JSON_THROW_ON_ERROR);
    $note = $r['note'];
    // A worker that stopped in the middle never wrote its answer: the try is counted, and what it did is not known.
    if ($r['status'] === 'sending' && $r['lease_owner'] !== '') $r['doubt'] = 1;
    if ((int) $r['attempts'] >= NOTIFY_ATTEMPTS) return $set((int) $r['doubt'] === 1 ? 'unknown' : 'failed', $note);
    if ($r['status'] === 'sending' && $doc['audience'] === 'live' && !notifyLive()) return $set((int) $r['doubt'] === 1 ? 'unknown' : 'failed', m2L('أُوقف الإرسال لكل المستخدمين على هذا الخادم قبل أن يقبله المزوّد.', 'Sending to everyone was turned off on this server before the provider accepted it.'));
    if ($r['status'] === 'scheduled') {
        if ($r['due_at'] < $now - NOTIFY_LATE) return $set('missed', m2L('مرّ الموعد بأكثر من 3 ساعات والعامل متوقف، فلم يخرج.', 'More than 3 hours passed while the worker was not running, so it did not go out.'));
        if (hash('sha256', $r['doc']) !== $r['doc_sha']) return $set('blocked', m2L('النسخة المعتمدة تالفة.', 'The approved copy is damaged.'));
        if (publicationActor($db, (int) $r['actor']) === null) return $set('blocked', m2L('الحساب الذي اعتمد الموعد لم يعد مالكًا نشطًا.', 'The account that approved this is no longer an active owner.'));
        if ($doc['audience'] === 'live' && !notifyLive()) return $set('blocked', m2L('الإرسال لكل المستخدمين متوقف على هذا الخادم.', 'Sending to everyone is off on this server.'));
        $target = notifyTarget($db, $doc['target']);
        if ($target === null) return $set('blocked', m2L('ما يفتحه الإشعار لم يعد موجودًا.', 'What the notification opens is no longer there.'));
        if (!$target['open']) $note = m2L('ما يفتحه الإشعار سُحب قبل الموعد، فخرج يفتح القسم بدلًا منه.', 'What it opens was withdrawn before the time, so it went out opening the section instead.');
        $made = notifyItem($doc, $target);
        $db->prepare("INSERT INTO content_news(digest, channel, title, body, route, created_at, state) VALUES(?,?,?,?,?,?,'m6')")->execute(['m6:' . hash('sha256', $r['series'] . '|' . $r['due_at']), $doc['audience'], $made['old']['title'], $made['old']['body'], $made['old']['route'], $now]);
        $r['news_id'] = (int) $db->lastInsertId();
        $db->prepare('INSERT INTO notify_items(news_id, item) VALUES(?, ?)')->execute([$r['news_id'], encode($made['item'])]);
    }
    $q = $db->prepare('SELECT c.created_at, c.channel, c.title, c.body, c.route, c.state, i.item FROM content_news c JOIN notify_items i ON i.news_id = c.id WHERE c.id = ?');
    $q->execute([$r['news_id']]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if ($c === false || $c['state'] === 'stopped') return $set('stopped', $note);
    $db->prepare("UPDATE notify_runs SET status = 'sending', news_id = ?, note = ?, opened_at = COALESCE(opened_at, ?), attempts = attempts + 1, doubt = ?, lease_owner = ?, lease_until = ?, updated_at = ? WHERE id = ?")->execute([$r['news_id'], $note, $now, (int) $r['doubt'], $worker, $now + NOTIFY_LEASE, $now, $r['id']]);
    return ['id' => (int) $r['id'], 'attempts' => (int) $r['attempts'] + 1, 'doubt' => (int) $r['doubt'], 'due_at' => (int) $r['due_at'], 'payload' => notifyPayload((int) $r['news_id'], $c['channel'], (int) $c['created_at'], ['old' => ['title' => $c['title'], 'body' => $c['body'], 'route' => $c['route']], 'item' => json_decode($c['item'], true, 16, JSON_THROW_ON_ERROR)])];
}

/** Writes down what the provider said. Only the worker that holds the run may. */
function notifyRecord(PDO $db, array $job, array $answer, string $worker, int $now): void
{
    $n = $job['attempts'];
    $doubt = $job['doubt'] === 1 || $answer['state'] === 'unknown' ? 1 : 0;
    $more = in_array($answer['state'], ['retry', 'unknown'], true) && $n < NOTIFY_ATTEMPTS;
    // A lost answer stays unknown even when a later try fails: the first one may have been taken.
    $status = match (true) { $more => 'sending', $answer['state'] === 'accepted' => 'accepted', $answer['state'] === 'feed' => 'feed', $doubt === 1 => 'unknown', default => 'failed' };
    $db->prepare("UPDATE notify_runs SET status = ?, doubt = ?, provider_ref = ?, next_run_at = ?, note = CASE WHEN ? = '' THEN note ELSE ? END, lease_owner = '', lease_until = 0, updated_at = ? WHERE id = ? AND lease_owner = ? AND status = 'sending'")
        ->execute([$status, $doubt, $answer['ref'], $more ? $now + min(3600, 60 * 2 ** $n) : 0, $answer['why'], $answer['why'], $now, $job['id'], $worker]);
}

// ---- Reading -------------------------------------------------------------------------------------------------------------------------------

/** What phones from version 9 read when they ask: every message that went out this week, the older kind included. Nothing that waits is in it. */
function notifyFeed(PDO $db, string $channel, ?int $now = null): array
{
    contentNewsTable($db);
    $items = notifyReady($db);
    $q = $db->prepare('SELECT c.id, c.title, c.body, c.route, c.created_at, c.channel' . ($items ? ', i.item FROM content_news c LEFT JOIN notify_items i ON i.news_id = c.id' : ", NULL AS item FROM content_news c") . " WHERE c.channel = ? AND c.created_at >= ? AND c.state <> 'stopped' ORDER BY c.id DESC LIMIT 24");
    $q->execute([$channel, ($now ?? time()) - NOTIFY_WEEK]);
    return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'channel' => $r['channel'], 'created_at' => (int) $r['created_at']]
        + (is_string($r['item']) ? json_decode($r['item'], true, 16, JSON_THROW_ON_ERROR) : ['title' => ['ar' => $r['title'], 'en' => $r['title']], 'body' => ['ar' => $r['body'], 'en' => $r['body']], 'image' => '', 'category' => 'app', 'route' => $r['route'], 'section' => $r['route']]), $q->fetchAll(PDO::FETCH_ASSOC));
}

/** The runs, newest first; with [$waiting] those that have not gone out, soonest first. */
function notifyRuns(PDO $db, bool $waiting, int $limit = 60): array
{
    $rows = $db->query("SELECT r.*, s.doc, s.plan, s.message, (SELECT COUNT(*) FROM notify_runs x WHERE x.series = r.series) AS total FROM notify_runs r JOIN notify_series s ON s.id = r.series WHERE r.status " . ($waiting ? "= 'scheduled' ORDER BY r.due_at, r.id" : "<> 'scheduled' ORDER BY r.updated_at DESC, r.id DESC") . ' LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['doc'] = json_decode($r['doc'], true, 32, JSON_THROW_ON_ERROR); $r['plan'] = json_decode($r['plan'], true, 8, JSON_THROW_ON_ERROR); }
    return $rows;
}

/** The pictures notifications use: drafts, templates, what waits, and what phones may still ask for. */
function notifyMediaRefs(PDO $db): array
{
    if (!notifyReady($db)) return [];
    $refs = [];
    $read = static fn (string $json, string $state): array => mediaUniqueRefs(mediaDocumentRefs(json_decode($json, true, 32, JSON_THROW_ON_ERROR), $state, static fn (array $p): array => ['notifications', 'الإشعارات', 'section=notifications']));
    foreach ($db->query('SELECT doc FROM notify_messages')->fetchAll(PDO::FETCH_COLUMN) as $doc) $refs = [...$refs, ...$read((string) $doc, 'draft')];
    $q = $db->prepare("SELECT DISTINCT s.doc FROM notify_series s JOIN notify_runs r ON r.series = s.id WHERE r.status = 'scheduled' OR r.opened_at > ?");
    $q->execute([time() - NOTIFY_WEEK]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $doc) $refs = [...$refs, ...$read((string) $doc, 'published')];
    return $refs;
}
