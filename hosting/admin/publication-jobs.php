<?php
declare(strict_types=1);

require_once __DIR__ . '/m2.php';
require_once __DIR__ . '/library-m4.php';
require_once __DIR__ . '/campaign-schedule.php';

/*
 * M5-04 (REQ-205): publication at a time the owner chose.
 *
 * What is approved is ONE item exactly as it was previewed — never "the draft as it will be then". The job keeps that item, the live
 * value it was approved against and the time; when the time comes only this item changes for readers. Until then, and until an item
 * with an end has ended, every other publication leaves the item as readers have it (publicationHold), so nothing appears early.
 *
 * The worker decides from the state, not from a list of things to do: at any moment the live value of an item is the approved item of
 * the highest-priority window that is open, or the value from before. Running it twice, or again after an interruption, gives the
 * same result. Anything the owner did not see (another live version, a withdrawn approval, a missing file) stops the job with a reason.
 */

const PUBLICATION_DOMAIN = 'publication.schedule';
const PUBLICATION_RENDERER = 'publication-schedule/1';
const PUBLICATION_ZONE = 'Africa/Cairo';
const PUBLICATION_MAX_AHEAD = 400 * 86400;
const PUBLICATION_MAX_OPEN = 100;
const PUBLICATION_ATTEMPTS = 5;
const PUBLICATION_LEASE = 120;
const PUBLICATION_LATE = 900;
const PUBLICATION_KINDS = ['article', 'announcement', 'card', 'dua', 'release'];
const PUBLICATION_OPEN = ['scheduled', 'live'];

function publicationTables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS publication_jobs (
        id TEXT PRIMARY KEY, kind TEXT NOT NULL, subject TEXT NOT NULL, label TEXT NOT NULL, item_json TEXT NOT NULL, item_sha TEXT NOT NULL, base_sha TEXT NOT NULL,
        start_at INTEGER NOT NULL, end_at INTEGER, start_local TEXT NOT NULL, end_local TEXT NOT NULL DEFAULT "", zone TEXT NOT NULL, priority INTEGER NOT NULL,
        status TEXT NOT NULL, actor INTEGER NOT NULL, fingerprint TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, next_run_at INTEGER NOT NULL DEFAULT 0,
        lease_owner TEXT NOT NULL DEFAULT "", lease_until INTEGER NOT NULL DEFAULT 0, applied_at INTEGER, finished_at INTEGER, result TEXT NOT NULL DEFAULT "",
        replaces TEXT NOT NULL DEFAULT "", created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS publication_jobs_due ON publication_jobs(status, start_at)');
    // The same item at the same time is one job, however often the button is pressed.
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS publication_jobs_once ON publication_jobs(kind, subject, item_sha, start_at, COALESCE(end_at, 0)) WHERE status IN ('scheduled', 'live')");
    // What readers had before the first open window of an item, and what the worker put in its place.
    $db->exec('CREATE TABLE IF NOT EXISTS publication_slots (kind TEXT NOT NULL, subject TEXT NOT NULL, base_json TEXT NOT NULL, applied_sha TEXT NOT NULL, PRIMARY KEY(kind, subject))');
    $db->exec('CREATE TABLE IF NOT EXISTS publication_log (id INTEGER PRIMARY KEY AUTOINCREMENT, job TEXT NOT NULL, at INTEGER NOT NULL, event TEXT NOT NULL, note TEXT NOT NULL, revision INTEGER)');
    $db->exec('CREATE TABLE IF NOT EXISTS publication_worker (id INTEGER PRIMARY KEY, last_run INTEGER NOT NULL, done INTEGER NOT NULL)');
}

function publicationReady(PDO $db): bool
{
    return $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'publication_jobs'")->fetchColumn() !== false;
}

function publicationSha(mixed $item): string { return hash('sha256', m4PreviewCanonical($item)); }
function publicationNote(PDO $db, string $job, int $at, string $event, string $note = '', ?int $revision = null): void
{
    $db->prepare('INSERT INTO publication_log(job, at, event, note, revision) VALUES(?,?,?,?,?)')->execute([$job, $at, $event, mb_substr($note, 0, 500), $revision]);
}

// ---- Time ---------------------------------------------------------------------------------------------------------------------

/**
 * A wall-clock time of the zone ("2027-02-05T06:00") as one moment. An hour the clocks jump over does not exist and is refused; an
 * hour that comes twice means its first time, and the caller is told.
 *
 * @return array{at: int, twice: bool}
 */
function publicationMoment(string $local, string $zone = PUBLICATION_ZONE): array
{
    $tz = new DateTimeZone($zone);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, $tz);
    if ($d === false || preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d$/D', $local, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) throw new InvalidArgumentException(m2L('اكتب اليوم والساعة كاملين.', 'Give the full day and time.'));
    $read = static fn (int $at): string => (new DateTimeImmutable("@$at"))->setTimezone($tz)->format('Y-m-d\TH:i');
    $at = $d->getTimestamp();
    if ($read($at) !== $local) throw new InvalidArgumentException(m2L('هذه الساعة غير موجودة في هذا اليوم، لأن التوقيت الصيفي يبدأ فيها. اختر ساعة بعدها.', 'This hour does not exist on this day: summer time starts then. Choose a later one.'));
    if ($read($at - 3600) === $local) return ['at' => $at - 3600, 'twice' => true];
    return ['at' => $at, 'twice' => $read($at + 3600) === $local];
}

function publicationLocal(int $at, string $zone = PUBLICATION_ZONE): string { return (new DateTimeImmutable("@$at"))->setTimezone(new DateTimeZone($zone))->format('Y-m-d\TH:i'); }

// ---- Items --------------------------------------------------------------------------------------------------------------------

/** A card is known by what it says, not by the day it stops showing. */
function publicationCardId(array $card): string { unset($card['until']); return substr(publicationSha($card), 0, 24); }

/** One item of a library payload, or null when it is not there. */
function publicationItem(?array $payload, string $kind, string $subject): mixed
{
    $rows = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    switch ($kind) {
        case 'article': foreach ($rows($payload['library']['articles'] ?? null) as $r) if (($r['id'] ?? null) === $subject) return $r; return null;
        case 'dua': foreach ($rows($payload['dailyDuas'] ?? null) as $r) if (($r['id'] ?? null) === $subject) return $r; return null;
        case 'card': foreach ($rows($payload['app']['promo']['custom'] ?? null) as $r) if (publicationCardId($r) === $subject) return $r; return null;
        case 'announcement':
            $a = $payload['app']['announcement'] ?? null;
            return is_array($a) && trim(($a['ar'] ?? '') . ($a['en'] ?? '')) !== '' ? $a : null;
        default: throw new InvalidArgumentException('Unknown item.');
    }
}

/** The payload with [$item] in the place of this item (null takes it out). Nothing else moves. */
function publicationWith(array $payload, string $kind, string $subject, mixed $item): array
{
    if (m4PreviewCanonical(publicationItem($payload, $kind, $subject)) === m4PreviewCanonical($item)) return $payload;
    if ($kind === 'announcement') {
        if ($item === null) unset($payload['app']['announcement']); else $payload['app']['announcement'] = $item;
        return $payload;
    }
    $of = static fn (array $r): string => $kind === 'card' ? publicationCardId($r) : (string) ($r['id'] ?? '');
    $list = match ($kind) { 'article' => $payload['library']['articles'] ?? [], 'dua' => $payload['dailyDuas'] ?? [], 'card' => $payload['app']['promo']['custom'] ?? [] };
    $out = [];
    $placed = $item === null;
    foreach ($list as $row) {
        if (!is_array($row) || $of($row) !== $subject) { $out[] = $row; continue; }
        if (!$placed) $out[] = $item;
        $placed = true;
    }
    // A new card is what the owner wants seen now; an article or a supplication takes its place at the end, as saving one does.
    if (!$placed) $kind === 'card' ? array_unshift($out, $item) : $out[] = $item;
    match ($kind) { 'article' => $payload['library']['articles'] = $out, 'dua' => $payload['dailyDuas'] = $out, 'card' => $payload['app']['promo']['custom'] = $out };
    return $payload;
}

function publicationTitle(string $kind, mixed $item): string
{
    $text = match ($kind) {
        'article', 'dua' => $item['title'] ?? $item['id'] ?? '', 'release' => 'Gen ' . ($item['generation'] ?? ''), default => $item['ar'] ?? $item['en'] ?? '',
    };
    if (is_array($text)) $text = $text['ar'] ?? $text['en'] ?? reset($text);
    return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', (string) $text) ?? ''), 0, 90, '…');
}

function publicationState(PDO $db): array
{
    $row = $db->query('SELECT draft, published, revision FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if ($row === false) throw new RuntimeException('Library is not initialized');
    return ['draft' => json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR), 'live' => is_string($row['published']) ? json_decode($row['published'], true, 64, JSON_THROW_ON_ERROR) : null, 'revision' => (int) $row['revision']];
}

/** Open jobs, of one item when it is named, by start time. */
function publicationOpenJobs(PDO $db, ?string $kind = null, ?string $subject = null): array
{
    if (!publicationReady($db)) return [];
    $q = $db->prepare("SELECT * FROM publication_jobs WHERE status IN ('scheduled', 'live')" . ($kind === null ? '' : ' AND kind = ? AND subject = ?') . ' ORDER BY start_at, id');
    $q->execute($kind === null ? [] : [$kind, $subject]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function publicationJob(PDO $db, string $id): array
{
    publicationTables($db);
    $q = $db->prepare('SELECT * FROM publication_jobs WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('هذا الموعد غير موجود.', 'This scheduled item does not exist.'));
}

/**
 * What the owner may schedule: approved items of the draft that differ from what readers have, and signed app designs that wait.
 *
 * @return list<array{kind: string, subject: string, title: string, new: bool, item: array}>
 */
function publicationCandidates(PDO $db): array
{
    ['draft' => $draft, 'live' => $live] = publicationState($db);
    $taken = [];
    foreach (publicationOpenJobs($db) as $j) if ($j['end_at'] === null) $taken["{$j['kind']}:{$j['subject']}"] = true;
    $found = [];
    foreach ($draft['library']['articles'] ?? [] as $r) if (is_array($r) && is_string($r['id'] ?? null) && articleLifecycleOf($r)['state'] === 'approved') $found[] = ['article', $r['id'], $r];
    foreach ($draft['dailyDuas'] ?? [] as $r) if (is_array($r) && is_string($r['id'] ?? null) && worshipEligibility($draft, 'dailyDua:' . $r['id'])['eligible']) $found[] = ['dua', $r['id'], $r];
    foreach ($draft['app']['promo']['custom'] ?? [] as $r) if (is_array($r)) $found[] = ['card', publicationCardId($r), $r];
    if (($a = publicationItem($draft, 'announcement', 'app')) !== null) $found[] = ['announcement', 'app', $a];
    $out = [];
    foreach ($found as [$kind, $subject, $item]) {
        $was = publicationItem($live, $kind, $subject);
        if (isset($taken["$kind:$subject"]) || m4PreviewCanonical($was) === m4PreviewCanonical($item)) continue;
        $out[] = ['kind' => $kind, 'subject' => $subject, 'title' => publicationTitle($kind, $item), 'new' => $was === null, 'item' => $item];
    }
    if (publicationReleases($db)) foreach ($db->query("SELECT generation, channel, platform, manifest_sha256 FROM m3_releases WHERE status = 'staged' AND twin_of IS NULL ORDER BY generation DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($taken['release:' . ($subject = "{$r['channel']}/{$r['platform']}")])) continue;
        $out[] = ['kind' => 'release', 'subject' => $subject, 'title' => "Gen {$r['generation']} · {$r['channel']}/{$r['platform']}", 'new' => false, 'item' => ['generation' => (int) $r['generation'], 'manifest' => $r['manifest_sha256']]];
    }
    return $out;
}

function publicationReleases(PDO $db): bool
{
    if (!function_exists('m3Enabled') || !m3Enabled() || $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'm3_releases'")->fetchColumn() === false) return false;
    m3Tables($db);
    return true;
}

/** Signed designs have one live release per channel and platform; that release is what a scheduled one was approved against. */
function publicationLiveRelease(PDO $db, string $subject): ?array
{
    [$channel, $platform] = explode('/', $subject . '/');
    $q = $db->prepare("SELECT generation, manifest_sha256 FROM m3_releases WHERE channel = ? AND platform = ? AND status = 'published' AND twin_of IS NULL ORDER BY generation DESC LIMIT 1");
    $q->execute([$channel, $platform]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : ['generation' => (int) $r['generation'], 'manifest' => $r['manifest_sha256']];
}

// ---- Holding what is scheduled ------------------------------------------------------------------------------------------------

/** Pages of the website (M6) are scheduled from their own page and applied by site-model.php; they are no part of the library. */
function publicationSite(): bool
{
    if (getenv('MADAR_M6') !== '1') return false;
    require_once __DIR__ . '/site-model.php';
    return true;
}

/** What readers have now of a scheduled thing that may be stopped. */
function publicationNow(PDO $db, string $kind, string $subject): mixed
{
    return $kind === 'site' ? (publicationSite() ? siteLive($db)[$subject]['body'] ?? null : null) : publicationItem(publicationState($db)['live'], $kind, $subject);
}

/** The payload another publication may send: every item with an open schedule stays exactly as readers have it. */
function publicationHold(PDO $db, array $payload, ?array $live): array
{
    foreach (publicationOpenJobs($db) as $j) if (!in_array($j['kind'], ['release', 'site'], true)) $payload = publicationWith($payload, $j['kind'], $j['subject'], publicationItem($live, $j['kind'], $j['subject']));
    return $payload;
}

// ---- May this item go out? ----------------------------------------------------------------------------------------------------

/** Pictures of an item that are ours and are not on the server any more. */
function publicationMissingFiles(mixed $item): array
{
    require_once __DIR__ . '/media-index.php';
    $missing = [];
    foreach (mediaStrings($item) as $text) foreach (mediaTokens($text) as $file) {
        if (($path = mediaPath("{$file['store']}:{$file['key']}")) !== null && !is_file($path)) $missing[] = basename($path);
    }
    return array_values(array_unique($missing));
}

/**
 * Everything that stops [$item] from being what readers get at [$at]: asked at the preview, at the confirmation and again by the worker.
 *
 * @return list<string>
 */
function publicationProblems(PDO $db, string $kind, string $subject, array $item, int $at, array $state): array
{
    if ($kind === 'release') {
        $row = publicationReleases($db) ? m3ReleaseRow($db, (int) ($item['generation'] ?? 0)) : null;
        if ($row === null || $row['manifest_sha256'] !== ($item['manifest'] ?? null)) return [m2L('إصدار التصميم المعتمد غير موجود.', 'The approved design release does not exist.')];
        return $row['status'] === 'staged' ? [] : [m2L('إصدار التصميم لم يعد في الانتظار.', 'The design release is no longer waiting.')];
    }
    $out = [];
    ['draft' => $draft, 'live' => $live] = $state;
    if ($live === null) return [m2L('المكتبة لم تُنشر من قبل. انشرها أول مرة، ثم حدد المواعيد.', 'The library was never published. Publish it once first.')];
    // Taking an item out of the draft (or rewriting a card) takes back the wish to publish it.
    $mine = publicationItem($draft, $kind, $subject);
    if ($mine === null) $out[] = m2L('العنصر لم يعد في المسودة: حُذف أو أُعيدت كتابته.', 'The item is no longer in the draft: it was deleted or rewritten.');
    elseif ($kind === 'article') {
        if (articleLifecycleOf($mine)['state'] !== 'approved') $out[] = m2L('سُحب اعتماد المقال من المسودة.', 'The article is no longer approved in the draft.');
        $notBefore = articleLifecycleOf($item)['notBefore'];
        if ($notBefore !== null && $notBefore > $at) $out[] = m2L('تاريخ السماح داخل المقال بعد هذا الموعد، فلن يظهر المقال فيه.', 'The article’s own release date is after this time, so it would not show.');
    }
    if (in_array($kind, ['announcement', 'card'], true) && (trim((string) ($item['ar'] ?? '')) === '' || trim((string) ($item['en'] ?? '')) === '')) $out[] = m2L('اكتب النص بالعربية والإنجليزية.', 'Write the text in both Arabic and English.');
    if (is_string($item['until'] ?? null) && $item['until'] !== '' && $item['until'] < substr(publicationLocal($at), 0, 10)) $out[] = m2L('تاريخ الانتهاء المكتوب داخله قبل موعد بدايته.', 'The end date written in it is before its start.');
    if ($kind === 'card') {
        if (($live['app']['promo']['enabled'] ?? false) !== true) $out[] = m2L('لوحة بطاقات المكتبة مغلقة في المنشور، فلن تظهر البطاقة.', 'The library cards are switched off in what readers have, so the card would not show.');
        if (publicationItem($live, 'card', $subject) === null && count($live['app']['promo']['custom'] ?? []) >= PROMO_CUSTOM_MAX) $out[] = m2L('عدد البطاقات المنشورة وصل للحد الأقصى.', 'The published cards are at their limit.');
    }
    if ($kind === 'dua' && worshipEligibility(publicationWith($draft, 'dua', $subject, $item), 'dailyDua:' . $subject)['reason'] !== null) $out[] = m2L('هذا النص من الدعاء غير معتمد، أو مصدره ناقص. اعتمده من صفحة الأذكار والأدعية.', 'This exact text is not approved, or its source is incomplete. Approve it on the adhkar and supplications page.');
    if ($kind === 'dua' && !is_array($live['dailyDuas'] ?? null)) $out[] = m2L('انشر قائمة أدعية اليوم مرة كاملة أولًا.', 'Publish the list of daily supplications once first.');
    foreach (publicationMissingFiles($item) as $file) $out[] = m2L("الملف {$file} غير موجود على الخادم.", "The file {$file} is not on the server.");
    if ($out === []) {
        $next = publicationWith($live, $kind, $subject, $item);
        // Approvals of supplications are kept in the draft only.
        $out = libraryM4Blockers($kind === 'dua' ? worshipStoreWrite($next, ['reviews' => worshipStore($draft)['reviews'] ?? []] + worshipStore($next)) : $next, $live);
        if (strlen(encode($next)) > libraryPublishLimit()) $out[] = m2L('حجم المكتبة يتجاوز الحد الذي يقبله التطبيق.', 'The library would be larger than the app accepts.');
    }
    return $out;
}

/** The person who approved it must still be an owner who can sign in. */
function publicationActor(PDO $db, int $id): ?array
{
    $q = $db->prepare("SELECT id, username, role, disabled FROM users WHERE id = ? AND role = 'owner' AND disabled = 0");
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---- Preview and confirmation -------------------------------------------------------------------------------------------------

/** What is asked for, worked out against the state now. The same facts are worked out again when the owner confirms. */
function publicationPlan(PDO $db, array $in, int $now, int $tolerance = 0): array
{
    publicationTables($db);
    $text = static fn (string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    [$kind, $subject] = explode(':', $text('ref'), 2) + [1 => ''];
    if (!in_array($kind, PUBLICATION_KINDS, true) || $subject === '' || strlen($subject) > 120) throw new InvalidArgumentException(m2L('اختر ما تريد نشره.', 'Choose what to publish.'));
    $replaces = null;
    if ($text('replaces') !== '') {
        $replaces = publicationJob($db, $text('replaces'));
        if ($replaces['status'] !== 'scheduled' || $replaces['kind'] !== $kind || $replaces['subject'] !== $subject) throw new InvalidArgumentException(m2L('هذا الموعد بدأ أو انتهى، فلا يُعدَّل.', 'This item has started or ended, so its time cannot change.'));
    }
    $state = publicationState($db);
    $item = null;
    foreach (publicationCandidates($db) as $c) if ($c['kind'] === $kind && $c['subject'] === $subject && ($kind !== 'release' || $text('generation') === '' || $c['item']['generation'] === (int) $text('generation'))) { $item = $c['item']; break; }
    // Changing only the time keeps the item that was approved, unless the draft has a newer one.
    if ($replaces !== null) $item ??= json_decode($replaces['item_json'], true, 64, JSON_THROW_ON_ERROR);
    if ($item === null) throw new InvalidArgumentException(m2L('هذا العنصر غير معتمد في المسودة، أو هو نفسه المنشور الآن، أو له موعد بلا نهاية.', 'This item is not approved in the draft, is already what readers have, or has a schedule without an end.'));
    $priority = filter_var($text('priority') === '' ? '10' : $text('priority'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
    if ($priority === false) throw new InvalidArgumentException(m2L('الأولوية رقم من 1 إلى 99.', 'The priority is a number from 1 to 99.'));
    // Empty means the next run of the worker; the preview fixes it to a minute, and that minute is what is confirmed.
    $startLocal = $text('start') === '' ? publicationLocal($now - $now % 60 + 60) : $text('start');
    $start = publicationMoment($startLocal);
    $end = $text('end') === '' ? null : publicationMoment($text('end'));
    if ($start['at'] < $now - $tolerance) throw new InvalidArgumentException(m2L('وقت البداية فات.', 'The start time has passed.'));
    if ($start['at'] > $now + PUBLICATION_MAX_AHEAD) throw new InvalidArgumentException(m2L('أبعد موعد بعد 400 يوم.', 'The furthest time is 400 days ahead.'));
    if ($end !== null && $end['at'] < $start['at'] + 300) throw new InvalidArgumentException(m2L('النهاية بعد البداية بخمس دقائق على الأقل.', 'The end is at least five minutes after the start.'));
    if ($kind === 'release' && $end !== null) throw new InvalidArgumentException(m2L('إصدار التصميم يُنشر في موعد ولا ينتهي وحده. للمواسم استخدم الحملات.', 'A design release starts at a time and has no end. Use campaigns for seasons.'));
    // A device without a connection still stops showing it: the last day is written in the item itself, which the app already reads.
    if ($end !== null && in_array($kind, ['announcement', 'card'], true) && ($item['until'] ?? '') === '') $item['until'] = substr(publicationLocal($end['at'] - 1), 0, 10);

    $others = array_values(array_filter(publicationOpenJobs($db, $kind, $subject), static fn (array $j): bool => $j['id'] !== ($replaces['id'] ?? '')));
    $problems = [];
    foreach ($others as $j) {
        if ($end === null || $j['end_at'] === null) $problems[] = m2L('لهذا العنصر موعد آخر، وأحدهما بلا نهاية. حدد نهاية لكل منهما أو ألغِ الأول.', 'This item has another schedule and one of them has no end. Give both an end, or cancel the first.');
        elseif ($j['start_at'] < $end['at'] && $start['at'] < $j['end_at'] && (int) $j['priority'] === $priority) $problems[] = m2L("يتداخل مع موعد آخر بنفس الأولوية ({$priority}). غيّر أولوية أحدهما.", "It overlaps another schedule with the same priority ({$priority}). Change one of them.");
    }
    if (count(publicationOpenJobs($db)) >= PUBLICATION_MAX_OPEN && $replaces === null) $problems[] = m2L('المواعيد المفتوحة وصلت 100.', 'There are already 100 open schedules.');
    $slot = publicationSlot($db, $kind, $subject);
    $now_ = $kind === 'release' ? publicationLiveRelease($db, $subject) : publicationItem($state['live'], $kind, $subject);
    $base = $slot === null ? $now_ : $slot['base'];
    $problems = [...$problems, ...publicationProblems($db, $kind, $subject, $item, $start['at'], $state)];
    $cover = is_array($item) ? ($item['coverImage'] ?? null) : null;
    $parts = [
        'revision' => ['item' => publicationSha($item), 'replaces' => $replaces['id'] ?? ''],
        'assets' => ['cover' => $cover],
        'dependencies' => ['others' => array_map(static fn (array $j): array => [$j['id'], (int) $j['start_at'], (int) $j['end_at'], (int) $j['priority']], $others),
            'category' => $kind === 'article' ? (array_column(articleCategories($state['live'] ?? []), null, 'id')[$item['categoryId'] ?? ''] ?? null) : null],
        'liveBase' => publicationSha($base),
        'renderer' => ['id' => PUBLICATION_RENDERER, 'visualChange' => $kind === 'article' && $cover !== null && $cover !== '' && $cover !== ($base['coverImage'] ?? null)],
        'audience' => ['readers' => $kind === 'release' ? [$subject] : ['shipped-app', 'newer-app', 'web'], 'locales' => ['ar', 'en']],
        'schedule' => ['start' => $start['at'], 'end' => $end['at'] ?? null, 'zone' => PUBLICATION_ZONE, 'priority' => $priority],
    ];
    return ['kind' => $kind, 'subject' => $subject, 'title' => publicationTitle($kind, $item), 'item' => $item, 'base' => $base, 'priority' => $priority, 'replaces' => $replaces,
        'start' => ['local' => $startLocal] + $start, 'end' => $end === null ? null : ['local' => $text('end')] + $end, 'problems' => array_values(array_unique($problems)), 'parts' => $parts,
        'timeline' => publicationTimeline([...$others, ['id' => '', 'label' => publicationTitle($kind, $item), 'start_at' => $start['at'], 'end_at' => $end['at'] ?? null, 'priority' => $priority]])];
}

/** Who shows when, among the windows of one item. @return list<array{from: int, to: ?int, id: ?string, label: ?string}> */
function publicationTimeline(array $windows): array
{
    $edges = [];
    foreach ($windows as $w) { $edges[] = (int) $w['start_at']; if ($w['end_at'] !== null) $edges[] = (int) $w['end_at']; }
    $edges = array_values(array_unique($edges));
    sort($edges);
    $out = [];
    foreach ($edges as $i => $from) {
        $w = publicationWinner($windows, $from);
        $last = array_key_last($out);
        if ($last !== null && $out[$last]['id'] === ($w['id'] ?? null)) { $out[$last]['to'] = $edges[$i + 1] ?? null; continue; }
        $out[] = ['from' => $from, 'to' => $edges[$i + 1] ?? null, 'id' => $w['id'] ?? null, 'label' => $w['label'] ?? null];
    }
    return $out;
}

/** The open window with the highest priority at [$at], or null: the value from before. */
function publicationWinner(array $windows, int $at): ?array
{
    $open = array_filter($windows, static fn (array $w): bool => (int) $w['start_at'] <= $at && ($w['end_at'] === null || $at < (int) $w['end_at']));
    usort($open, static fn (array $a, array $b): int => [(int) $b['priority'], $a['start_at'], $a['id']] <=> [(int) $a['priority'], $b['start_at'], $b['id']]);
    return $open[0] ?? null;
}

function publicationPreview(PDO $db, array $user, array $in, ?int $now = null): array
{
    $now ??= time();
    $plan = publicationPlan($db, $in, $now);
    $actor = libraryM4Actor($user);
    $verdict = m4PreviewVerdict($db, $actor, PUBLICATION_DOMAIN, "{$plan['kind']}:{$plan['subject']}", 'schedule', $plan['parts'], $now);
    $issued = $plan['problems'] === [] && $verdict['allowed'] ? m4PreviewIssue($db, $actor, PUBLICATION_DOMAIN, "{$plan['kind']}:{$plan['subject']}", 'schedule', $plan['parts'], $now) : null;
    return $plan + ['publication' => $verdict, 'confirmation' => $issued];
}

/** Records the approved item and its time. Nothing changes for readers here. */
function publicationSchedule(PDO $db, array $user, array $in, string $token, ?int $now = null): string
{
    $now ??= time();
    publicationTables($db);
    m4PreviewMigrate($db);
    return locked($db, static function () use ($db, $user, $in, $token, $now): string {
        $plan = publicationPlan($db, $in, $now, PUBLICATION_LATE);
        if ($plan['problems'] !== []) throw new InvalidArgumentException(implode(' ', $plan['problems']));
        m4PreviewConsume($db, libraryM4Actor($user), $token, PUBLICATION_DOMAIN, "{$plan['kind']}:{$plan['subject']}", 'schedule', $plan['parts'], $now);
        $id = 'pj-' . bin2hex(random_bytes(8));
        if ($plan['replaces'] !== null) {
            $db->prepare("UPDATE publication_jobs SET status = 'cancelled', result = 'replaced', finished_at = ?, updated_at = ? WHERE id = ? AND status = 'scheduled'")->execute([$now, $now, $plan['replaces']['id']]);
            publicationNote($db, $plan['replaces']['id'], $now, 'replaced', $id);
        }
        $db->prepare("INSERT INTO publication_jobs(id, kind, subject, label, item_json, item_sha, base_sha, start_at, end_at, start_local, end_local, zone, priority, status, actor, fingerprint, replaces, created_at, updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,'scheduled',?,?,?,?,?)")->execute([$id, $plan['kind'], $plan['subject'], $plan['title'], encode($plan['item']), publicationSha($plan['item']), $plan['parts']['liveBase'], $plan['start']['at'], $plan['end']['at'] ?? null,
            $plan['start']['local'], $plan['end']['local'] ?? '', PUBLICATION_ZONE, $plan['priority'], (int) $user['id'], m4PreviewFingerprint(PUBLICATION_DOMAIN, "{$plan['kind']}:{$plan['subject']}", 'schedule', $plan['parts']), $plan['replaces']['id'] ?? '', $now, $now]);
        publicationNote($db, $id, $now, 'approved', $plan['title']);
        return $id;
    });
}

/** Cancels an item that has not started. Readers never saw it, so there is nothing to put back. */
function publicationCancel(PDO $db, array $user, string $id, ?int $now = null): void
{
    $now ??= time();
    publicationTables($db);
    locked($db, static function () use ($db, $id, $now): void {
        $q = $db->prepare("UPDATE publication_jobs SET status = 'cancelled', result = 'cancelled', finished_at = ?, updated_at = ?, lease_owner = '', lease_until = 0 WHERE id = ? AND status = 'scheduled'");
        $q->execute([$now, $now, $id]);
        if ($q->rowCount() !== 1) throw new InvalidArgumentException(m2L('بدأ هذا الموعد أو انتهى. لإيقافه الآن استخدم «أوقف الآن».', 'This item has started or ended. Use “Stop now”.'));
        publicationNote($db, $id, $now, 'cancelled');
    });
}

function publicationStopParts(PDO $db, array $job): array
{
    $live = publicationNow($db, $job['kind'], $job['subject']);
    return ['revision' => ['job' => $job['id'], 'item' => $job['item_sha']], 'assets' => null,
        'dependencies' => array_map(static fn (array $j): array => [$j['id'], $j['status'], (int) $j['priority'], (int) $j['end_at']], publicationOpenJobs($db, $job['kind'], $job['subject'])),
        'liveBase' => publicationSha($live), 'renderer' => ['id' => PUBLICATION_RENDERER, 'visualChange' => false],
        'audience' => ['readers' => ['shipped-app', 'newer-app', 'web'], 'locales' => ['ar', 'en']], 'schedule' => null];
}

/** The preview of ending a running item before its time. */
function publicationStopPreview(PDO $db, array $user, string $id, ?int $now = null): array
{
    $now ??= time();
    $job = publicationJob($db, $id);
    if ($job['status'] !== 'live') throw new InvalidArgumentException(m2L('هذا العنصر غير منشور بموعد الآن.', 'This item is not running now.'));
    $others = array_filter(publicationOpenJobs($db, $job['kind'], $job['subject']), static fn (array $j): bool => $j['id'] !== $id && $j['status'] === 'live');
    $next = publicationWinner($others, $now);
    return ['job' => $job, 'now' => publicationNow($db, $job['kind'], $job['subject']), 'after' => $next === null ? publicationSlot($db, $job['kind'], $job['subject'])['base'] ?? null : json_decode($next['item_json'], true, 64, JSON_THROW_ON_ERROR),
        'confirmation' => m4PreviewIssue($db, libraryM4Actor($user), PUBLICATION_DOMAIN, $id, 'withdraw', publicationStopParts($db, $job), $now)];
}

function publicationStop(PDO $db, array $user, string $id, string $token, ?int $now = null): void
{
    $now ??= time();
    m4PreviewMigrate($db);
    locked($db, static function () use ($db, $user, $id, $token, $now): void {
        $job = publicationJob($db, $id);
        if ($job['status'] !== 'live') throw new InvalidArgumentException(m2L('هذا العنصر غير منشور بموعد الآن.', 'This item is not running now.'));
        m4PreviewConsume($db, libraryM4Actor($user), $token, PUBLICATION_DOMAIN, $id, 'withdraw', publicationStopParts($db, $job), $now);
        $db->prepare('UPDATE publication_jobs SET end_at = ?, updated_at = ? WHERE id = ?')->execute([$now, $now, $id]);
        publicationNote($db, $id, $now, 'stopped');
        publicationReconcile($db, $job['kind'], $job['subject'], $now);
    });
}

/** Puts the item of a finished schedule back in the draft, to be scheduled again. A newer item of the same name in the draft is not replaced. */
function publicationReuse(PDO $db, string $id, ?int $now = null): void
{
    $now ??= time();
    locked($db, static function () use ($db, $id, $now): void {
        $job = publicationJob($db, $id);
        if (in_array($job['kind'], ['release', 'site'], true) || in_array($job['status'], PUBLICATION_OPEN, true)) throw new InvalidArgumentException(m2L('هذا الموعد لم ينته بعد، أو لا يُعاد.', 'This schedule has not ended, or cannot be used again.'));
        $state = publicationState($db);
        $item = json_decode($job['item_json'], true, 64, JSON_THROW_ON_ERROR);
        if (in_array($job['kind'], ['announcement', 'card'], true) && ($item['until'] ?? '') < substr(publicationLocal($now), 0, 10)) unset($item['until']);
        $mine = publicationItem($state['draft'], $job['kind'], $job['subject']);
        $free = $mine === null || m4PreviewCanonical($mine) === m4PreviewCanonical(publicationItem($state['live'], $job['kind'], $job['subject'])) || ($job['kind'] === 'article' && articleLifecycleOf($mine)['state'] === 'withdrawn');
        if (!$free) throw new InvalidArgumentException(m2L('في المسودة نسخة أحدث من هذا العنصر، فلم تُستبدل.', 'The draft has a newer version of this item, so it was not replaced.'));
        $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode(publicationWith($state['draft'], $job['kind'], $job['subject'], $item))]);
        publicationNote($db, $id, $now, 'reused');
    });
}

// ---- The worker ---------------------------------------------------------------------------------------------------------------

function publicationSlot(PDO $db, string $kind, string $subject): ?array
{
    $q = $db->prepare('SELECT base_json, applied_sha FROM publication_slots WHERE kind = ? AND subject = ?');
    $q->execute([$kind, $subject]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : ['base' => json_decode($r['base_json'], true, 64, JSON_THROW_ON_ERROR), 'applied' => $r['applied_sha']];
}

function publicationFinish(PDO $db, array $job, string $status, string $result, int $now, ?int $revision = null): void
{
    $db->prepare("UPDATE publication_jobs SET status = ?, result = ?, updated_at = ?, applied_at = CASE WHEN ? IN ('live', 'done') THEN COALESCE(applied_at, ?) ELSE applied_at END, finished_at = CASE WHEN ? = 'live' THEN NULL ELSE ? END, lease_owner = '', lease_until = 0 WHERE id = ?")
        ->execute([$status, mb_substr($result, 0, 500), $now, $status, $now, $status, $now, $job['id']]);
    publicationNote($db, $job['id'], $now, $status, $result, $revision);
}

/** The item as the draft should keep it after its window: never something the next publication would silently send again. */
function publicationParked(string $kind, string $subject, array $draft, array $frozen, mixed $base, int $now): array
{
    $mine = publicationItem($draft, $kind, $subject);
    $same = static function (mixed $a, mixed $b): bool { if (is_array($a) && is_array($b)) { unset($a['until'], $b['until']); } return m4PreviewCanonical($a) === m4PreviewCanonical($b); };
    if ($mine === null || !$same($mine, $frozen)) return $draft;   // the owner has moved on; their draft is theirs
    // Readers had no such article (the live library also carries unapproved ones, unseen): the text stays, withdrawn.
    if ($kind === 'article' && ($base === null || articleLifecycleOf($base)['state'] !== 'approved')) {
        $mine['lifecycle'] = articleM4Next($mine, 'withdraw', $now);
        return publicationWith($draft, $kind, $subject, $mine);
    }
    return publicationWith($draft, $kind, $subject, $base);
}

/** Brings one item to what it should be at [$now]. The caller holds the write lock; the item, its jobs and its log change together or not at all. */
function publicationReconcile(PDO $db, string $kind, string $subject, int $now): void
{
    if ($kind === 'release') { publicationReconcileRelease($db, $subject, $now); return; }
    if ($kind === 'site') { if (publicationSite()) siteReconcile($db, $subject, $now); return; }
    $state = publicationState($db);
    $live = publicationItem($state['live'], $kind, $subject);
    $slot = publicationSlot($db, $kind, $subject);
    $jobs = publicationOpenJobs($db, $kind, $subject);
    if ($slot !== null && $slot['applied'] !== publicationSha($live)) {
        // Someone withdrew or changed it by hand since: their word is the last one, and nothing is put back over it.
        foreach ($jobs as $j) if ($j['status'] === 'live') publicationFinish($db, $j, 'ended', m2L('تغيّر العنصر يدويًا أثناء العرض، فتُرك كما هو.', 'The item was changed by hand while it ran, so it was left as it is.'), $now);
        $db->prepare('DELETE FROM publication_slots WHERE kind = ? AND subject = ?')->execute([$kind, $subject]);
        $slot = null;
        $jobs = array_values(array_filter($jobs, static fn (array $j): bool => $j['status'] !== 'live'));
    }
    $base = $slot === null ? $live : $slot['base'];
    $running = [];
    $started = [];
    $ended = [];
    foreach ($jobs as $j) {
        $over = $j['end_at'] !== null && (int) $j['end_at'] <= $now;
        if ($j['status'] === 'live') { if ($over) $ended[] = $j; else $running[] = $j; continue; }
        if ((int) $j['start_at'] > $now) continue;
        $item = json_decode($j['item_json'], true, 64, JSON_THROW_ON_ERROR);
        $why = match (true) {
            $over => m2L('مرّ الموعد كله والعامل متوقف، فلم يُنشر.', 'The whole window passed while the worker was not running, so it was not published.'),
            publicationSha($item) !== $j['item_sha'] => m2L('النسخة المعتمدة تالفة.', 'The approved copy is damaged.'),
            publicationSha($base) !== $j['base_sha'] => m2L('تغيّر المنشور منذ المعاينة. راجع العنصر وحدد موعدًا جديدًا.', 'What readers have changed since the preview. Review the item and choose a new time.'),
            publicationActor($db, (int) $j['actor']) === null => m2L('الحساب الذي اعتمد الموعد لم يعد مالكًا نشطًا.', 'The account that approved this is no longer an active owner.'),
            default => implode(' ', publicationProblems($db, $kind, $subject, $item, $now, $state)),
        };
        if ($why !== '') { publicationFinish($db, $j, $over ? 'missed' : 'blocked', $why, $now); continue; }
        $running[] = $started[] = $j;
    }
    $winner = publicationWinner($running, $now);
    $target = $winner === null ? $base : json_decode($winner['item_json'], true, 64, JSON_THROW_ON_ERROR);
    $revision = $state['revision'];
    $payload = publicationWith($state['live'] ?? [], $kind, $subject, $target);
    $draft = $state['draft'];
    // Another window of this item still needs it in the draft, and holds it there.
    $left = array_filter(publicationOpenJobs($db, $kind, $subject), static fn (array $j): bool => !in_array($j['id'], array_column($ended, 'id'), true));
    if ($left === []) foreach ($ended as $j) $draft = publicationParked($kind, $subject, $draft, json_decode($j['item_json'], true, 64, JSON_THROW_ON_ERROR), $base, $now);
    if ($payload !== $state['live'] || $draft !== $state['draft']) {
        $revision++;
        $db->prepare('UPDATE library SET published = ?, draft = ?, revision = ? WHERE id = 1')->execute([encode($payload), encode($draft), $revision]);
        if ($payload !== $state['live']) $db->prepare('INSERT OR IGNORE INTO publications(revision, body, published_at) VALUES(?, ?, ?)')->execute([$revision, encode($payload), $now]);
        libraryM4Finish($db, $now);
    }
    foreach ($ended as $j) publicationFinish($db, $j, 'ended', $winner === null ? m2L('انتهى وعاد ما قبله.', 'Ended; what was before is back.') : m2L('انتهى.', 'Ended.'), $now, $revision);
    foreach ($started as $j) publicationFinish($db, $j, $j['end_at'] === null ? 'done' : 'live', $j === $winner ? m2L('نُشر.', 'Published.') : m2L('بدأ، ويظهر بدلًا منه موعد أولويته أعلى.', 'Started; a schedule with a higher priority shows instead.'), $now, $revision);
    $open = array_filter($running, static fn (array $j): bool => $j['end_at'] !== null);
    if ($open === []) $db->prepare('DELETE FROM publication_slots WHERE kind = ? AND subject = ?')->execute([$kind, $subject]);
    else $db->prepare('INSERT OR REPLACE INTO publication_slots(kind, subject, base_json, applied_sha) VALUES(?,?,?,?)')->execute([$kind, $subject, json_encode($base, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), publicationSha($target)]);
}

function publicationReconcileRelease(PDO $db, string $subject, int $now): void
{
    foreach (publicationOpenJobs($db, 'release', $subject) as $j) {
        if ((int) $j['start_at'] > $now) continue;
        $item = json_decode($j['item_json'], true, 64, JSON_THROW_ON_ERROR);
        $actor = publicationActor($db, (int) $j['actor']);
        $why = $actor === null ? m2L('الحساب الذي اعتمد الموعد لم يعد مالكًا نشطًا.', 'The account that approved this is no longer an active owner.')
            : (publicationReleases($db) && publicationSha(publicationLiveRelease($db, $subject)) !== $j['base_sha'] ? m2L('تغيّر المنشور منذ المعاينة. راجع العنصر وحدد موعدًا جديدًا.', 'What readers have changed since the preview. Review the item and choose a new time.')
            : implode(' ', publicationProblems($db, 'release', $subject, $item, $now, [])));
        if ($why === '') {
            $db->exec('SAVEPOINT design');
            try { m3ActivateReleaseInTransaction($db, $actor, (string) $item['generation'], 'schedule ' . $j['id']); $db->exec('RELEASE design'); }
            catch (InvalidArgumentException $refused) { $db->exec('ROLLBACK TO design'); $db->exec('RELEASE design'); $why = $refused->getMessage(); }
        }
        publicationFinish($db, $j, $why === '' ? 'done' : 'blocked', $why === '' ? m2L('نُشر.', 'Published.') : $why, $now);
    }
}

/**
 * One run of the worker: every item whose time has come, each on its own. Two workers never share an item (a short lease), and an
 * item whose run broke is tried again later, up to five times.
 *
 * @return array{done: int, failed: int}
 */
function publicationTick(PDO $db, ?int $now = null, string $worker = '', ?callable $before = null): array
{
    $now ??= time();
    $worker = $worker !== '' ? $worker : 'w-' . bin2hex(random_bytes(6));
    publicationTables($db);
    $out = ['done' => 0, 'failed' => 0];
    $due = "((status = 'scheduled' AND start_at <= :now) OR (status = 'live' AND end_at <= :now))";
    // Off in this process says nothing about the release: cron may simply lack the switches. It waits, with its reason, for a run that has them.
    if (!(function_exists('m3Enabled') && m3Enabled() && m3Protected())) {
        $due = "(kind <> 'release' AND $due)";
        $db->prepare("UPDATE publication_jobs SET result = ?, updated_at = ? WHERE kind = 'release' AND status = 'scheduled' AND start_at <= CAST(? AS INTEGER) AND result <> ?")->execute([$why = m2L('حان الموعد، وتصميم التطبيق عن بُعد مغلق في العامل. أضف مفاتيح M1 وM2 وM3 إلى سطر cron، ويُنشر وحده.', 'Its time has come, but remote design is off in the worker. Add the M1, M2 and M3 switches to the cron line and it goes out by itself.'), $now, $now, $why]);
    }
    if (!publicationSite()) {
        $due = "(kind <> 'site' AND $due)";
        $db->prepare("UPDATE publication_jobs SET result = ?, updated_at = ? WHERE kind = 'site' AND status = 'scheduled' AND start_at <= CAST(? AS INTEGER) AND result <> ?")->execute([$why = m2L('حان الموعد، وتحرير الموقع مغلق في العامل. أضف MADAR_M6 إلى سطر cron، ويُنشر وحده.', 'Its time has come, but website editing is off in the worker. Add MADAR_M6 to the cron line and it goes out by itself.'), $now, $now, $why]);
    }
    for ($i = 0; $i < PUBLICATION_MAX_OPEN; $i++) {
        $job = locked($db, static function () use ($db, $now, $worker, $due): array|false {
            $q = $db->prepare("SELECT kind, subject FROM publication_jobs WHERE $due AND next_run_at <= :now AND lease_until <= :now ORDER BY COALESCE(CASE WHEN status = 'live' THEN end_at END, start_at), id LIMIT 1");
            $q->execute(['now' => $now]);
            $job = $q->fetch(PDO::FETCH_ASSOC);
            if ($job !== false) $db->prepare("UPDATE publication_jobs SET lease_owner = :w, lease_until = :until WHERE $due AND kind = :k AND subject = :s")->execute(['w' => $worker, 'until' => $now + PUBLICATION_LEASE, 'now' => $now, 'k' => $job['kind'], 's' => $job['subject']]);
            return $job;
        });
        if ($job === false) break;
        try {
            if ($before !== null) $before($job);
            locked($db, static function () use ($db, $job, $worker, $now): void {
                // The lease may have run out and gone to another worker, or the owner may have cancelled: then there is nothing left to do here.
                $q = $db->prepare("SELECT COUNT(*) FROM publication_jobs WHERE kind = ? AND subject = ? AND lease_owner = ? AND status IN ('scheduled', 'live')");
                $q->execute([$job['kind'], $job['subject'], $worker]);
                if ((int) $q->fetchColumn() > 0) publicationReconcile($db, $job['kind'], $job['subject'], $now);
            });
            $out['done']++;
        } catch (Throwable $failure) {
            $out['failed']++;
            error_log('Madar publication worker: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
            locked($db, static function () use ($db, $job, $worker, $now): void {
                $q = $db->prepare("SELECT * FROM publication_jobs WHERE kind = ? AND subject = ? AND lease_owner = ? AND status IN ('scheduled', 'live')");
                $q->execute([$job['kind'], $job['subject'], $worker]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $j) {
                    $n = (int) $j['attempts'] + 1;
                    // An item that is already with readers keeps trying to end; giving up on it would leave it there for ever.
                    if ($n >= PUBLICATION_ATTEMPTS && $j['status'] === 'scheduled') { publicationFinish($db, $j, 'blocked', m2L('فشل التنفيذ خمس مرات. لم يتغير شيء عند المستخدمين.', 'It failed five times. Nothing changed for readers.'), $now); continue; }
                    $db->prepare("UPDATE publication_jobs SET attempts = ?, next_run_at = ?, lease_owner = '', lease_until = 0, updated_at = ? WHERE id = ?")->execute([$n, $now + min(3600, 60 * 2 ** min($n, 6)), $now, $j['id']]);
                    publicationNote($db, $j['id'], $now, 'retry', "attempt $n");
                }
            });
        }
    }
    $db->prepare('INSERT OR REPLACE INTO publication_worker(id, last_run, done) VALUES(1, ?, ?)')->execute([$now, $out['done']]);
    return $out;
}
