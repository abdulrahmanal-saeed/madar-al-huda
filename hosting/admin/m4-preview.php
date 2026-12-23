<?php
declare(strict_types=1);

/*
 * M4-PRE: the shared "preview, then confirm" contract for every owner-driven change that reaches the live app.
 *
 * Rules this file enforces for each domain that uses it (Academy curriculum first, later domains reuse it):
 *  - A change stays a private draft until the owner looks at the preview and confirms.
 *  - The confirmation is bound, on the server, to a fingerprint of everything the owner saw: the immutable draft
 *    revision, the assets it pins, its dependencies, the live version it was based on, the renderer that produced
 *    the preview, the audience and the schedule. Any difference makes the confirmation useless.
 *  - It is checked again at the moment of execution (publish, scheduled run, bulk run, withdrawal, rollback), is
 *    single use, expires quickly and only works for the owner who asked for it.
 *  - A preview is never a public route: tokens are stored hashed and are never part of a feed, sitemap or cache key.
 *
 * Nothing here publishes anything. It only decides whether a publish is allowed to proceed.
 */

require_once __DIR__ . '/m4-targets.php';

const M4_PREVIEW_TTL = 900;
const M4_PREVIEW_ACTIONS = ['publish', 'withdraw', 'rollback', 'schedule', 'bulk'];
const M4_PREVIEW_PARTS = ['revision', 'assets', 'dependencies', 'liveBase', 'renderer', 'audience', 'schedule'];

function m4PreviewMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS m4_preview_confirmations(
        token_hash TEXT PRIMARY KEY, domain TEXT NOT NULL, subject TEXT NOT NULL, action TEXT NOT NULL,
        fingerprint TEXT NOT NULL, actor TEXT NOT NULL, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL,
        consumed_at INTEGER, revoked_at INTEGER)');
    $db->exec('CREATE INDEX IF NOT EXISTS m4_preview_confirmations_expiry ON m4_preview_confirmations(expires_at)');
}

/** Canonical JSON: keys sorted at every level so the same facts always give the same bytes. */
function m4PreviewCanonical(mixed $value): string
{
    $sort = static function (mixed $v) use (&$sort): mixed {
        if (!is_array($v)) return $v;
        if (array_is_list($v)) return array_map($sort, $v);
        ksort($v, SORT_STRING);
        return array_map($sort, $v);
    };
    return json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * The fingerprint of one candidate change. [parts] must carry every key in M4_PREVIEW_PARTS (null is a valid value
 * for "not applicable", a missing key is not): a caller that forgets to bind something is refused instead of
 * silently weakening the confirmation.
 */
function m4PreviewFingerprint(string $domain, string $subject, string $action, array $parts): string
{
    if (!in_array($action, M4_PREVIEW_ACTIONS, true)) throw new InvalidArgumentException('Unknown preview action');
    if (preg_match('/^[a-z][a-z0-9._-]{1,47}$/D', $domain) !== 1 || $subject === '' || strlen($subject) > 128) {
        throw new InvalidArgumentException('Invalid preview subject');
    }
    foreach (M4_PREVIEW_PARTS as $part) {
        if (!array_key_exists($part, $parts)) throw new InvalidArgumentException("The preview does not bind {$part}");
    }
    $extra = array_diff(array_keys($parts), M4_PREVIEW_PARTS);
    if ($extra !== []) throw new InvalidArgumentException('Unknown preview part: ' . implode(',', $extra));
    return hash('sha256', m4PreviewCanonical(['domain' => $domain, 'subject' => $subject, 'action' => $action, 'parts' => $parts]));
}

/**
 * Marks a connection as a private copy made by the screen preview (m4-screen.php). There the layout proof is not asked for: the copy
 * exists so the owner can look. [$issued] collects what the copy's own confirmations were bound to. Nothing else may call this.
 */
function m4PreviewSandbox(PDO $db, ?ArrayObject $issued = null): ?ArrayObject
{
    static $copies = null;
    $copies ??= new WeakMap();
    if ($issued !== null) $copies[$db] = $issued;
    return $copies[$db] ?? null;
}

/** Whether this owner saw exactly this change in the app's own renderer, in every required look (m4-screen.php). Default: no. */
function m4PreviewSeen(PDO $db, string $actor, string $fingerprint, ?int $now = null): bool
{
    return m4PreviewSandbox($db) !== null || (function_exists('m4ScreenProven') && m4ScreenProven($db, $actor, $fingerprint, $now))
        // M5-05: a campaign is seen in the private preview of the signed design, which is the app itself.
        || (function_exists('campaignSeen') && campaignSeen($db, $actor, $fingerprint, $now));
}

/** The verdict of m4PreviewPublication() for this owner now, counting a layout proof made for exactly this change. */
function m4PreviewVerdict(PDO $db, string $actor, string $domain, string $subject, string $action, array $parts, ?int $now = null): array
{
    $verdict = m4PreviewPublication($domain, $action, $parts);
    if (!$verdict['visual']) return $verdict;
    $fingerprint = m4PreviewFingerprint($domain, $subject, $action, $parts);
    if (m4PreviewSeen($db, $actor, $fingerprint, $now)) return m4PreviewPublication($domain, $action, $parts, null, null, true);
    if ($verdict['missing'] === ['layout'] && function_exists('m4ScreenProofMoved') && m4ScreenProofMoved($db, $actor, $domain, $subject, $fingerprint, $now)) {
        $verdict['reason'] = 'تغيّر شيء بعد أن راجعت شاشات هذا التغيير، فسقط إثباتها. افتح «معاينة كما يراها المستخدم» من جديد.';
    }
    return $verdict;
}

/** Issues a single-use token after the owner has been shown the preview. The token itself is returned once. */
function m4PreviewIssue(PDO $db, string $actor, string $domain, string $subject, string $action, array $parts, ?int $now = null): array
{
    $fingerprint = m4PreviewFingerprint($domain, $subject, $action, $parts);
    m4PreviewAssertTarget($parts, $domain, $action, m4PreviewSeen($db, $actor, $fingerprint, $now));
    m4PreviewMigrate($db);
    $now ??= time();
    $token = bin2hex(random_bytes(24));
    $expires = $now + M4_PREVIEW_TTL;
    $db->prepare('INSERT INTO m4_preview_confirmations(token_hash, domain, subject, action, fingerprint, actor, created_at, expires_at) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([hash('sha256', $token), $domain, $subject, $action, $fingerprint, $actor, $now, $expires]);
    $db->prepare('DELETE FROM m4_preview_confirmations WHERE expires_at < ?')->execute([$now - 86400]);
    m4PreviewSandbox($db)?->append(['fingerprint' => $fingerprint, 'domain' => $domain, 'subject' => $subject, 'action' => $action, 'visual' => m4PreviewPublication($domain, $action, $parts)['visual']]);
    return ['token' => $token, 'fingerprint' => $fingerprint, 'expiresAt' => $expires];
}

/**
 * The execution-time check. [currentParts] are recomputed from the live state by the caller at this moment, never
 * taken from the request. Marks the confirmation used; call it inside the same transaction as the change.
 */
function m4PreviewConsume(PDO $db, string $actor, string $token, string $domain, string $subject, string $action, array $currentParts, ?int $now = null): void
{
    m4PreviewMigrate($db);
    $now ??= time();
    $current = m4PreviewFingerprint($domain, $subject, $action, $currentParts);
    m4PreviewAssertTarget($currentParts, $domain, $action, m4PreviewSeen($db, $actor, $current, $now));
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) throw new InvalidArgumentException('المعاينة مفقودة. اعرض المعاينة وأكّدها أولًا.');
    $stmt = $db->prepare('SELECT * FROM m4_preview_confirmations WHERE token_hash = ?');
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('المعاينة غير معروفة. اعرضها وأكّدها من جديد.');
    if ($row['revoked_at'] !== null) throw new InvalidArgumentException('أُلغيت هذه المعاينة.');
    if ($row['consumed_at'] !== null) throw new InvalidArgumentException('استُخدم هذا التأكيد من قبل. اعرض المعاينة من جديد.');
    if ((int) $row['expires_at'] < $now) throw new InvalidArgumentException('انتهت صلاحية المعاينة. اعرضها وأكّدها من جديد.');
    if (!hash_equals((string) $row['actor'], $actor)) throw new InvalidArgumentException('المعاينة تخص مستخدمًا آخر.');
    if ($row['domain'] !== $domain || $row['subject'] !== $subject || $row['action'] !== $action) {
        throw new InvalidArgumentException('المعاينة تخص تغييرًا آخر.');
    }
    if (!hash_equals((string) $row['fingerprint'], $current)) {
        throw new InvalidArgumentException('تغيّر شيء منذ المعاينة (المسودة أو الأصول أو النسخة الحية أو المستهدف). اعرض المعاينة من جديد.');
    }
    $mark = $db->prepare('UPDATE m4_preview_confirmations SET consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND revoked_at IS NULL');
    $mark->execute([$now, hash('sha256', $token)]);
    if ($mark->rowCount() !== 1) throw new InvalidArgumentException('استُخدم هذا التأكيد من قبل. اعرض المعاينة من جديد.');
}

/** Whether the confirmation [$token] was given for exactly these parts. Only an answer; it does not use the confirmation. */
function m4PreviewBoundTo(PDO $db, string $token, string $domain, string $subject, string $action, array $parts): bool
{
    m4PreviewMigrate($db);
    $q = $db->prepare('SELECT fingerprint FROM m4_preview_confirmations WHERE token_hash = ?');
    $q->execute([hash('sha256', $token)]);
    return hash_equals(m4PreviewFingerprint($domain, $subject, $action, $parts), (string) $q->fetchColumn());
}

/** Cancels an unused confirmation (the owner pressed cancel): no effect, no trace on the content. */
function m4PreviewRevoke(PDO $db, string $actor, string $token, ?int $now = null): bool
{
    m4PreviewMigrate($db);
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) return false;
    $stmt = $db->prepare('UPDATE m4_preview_confirmations SET revoked_at = ? WHERE token_hash = ? AND actor = ? AND consumed_at IS NULL AND revoked_at IS NULL');
    $stmt->execute([$now ?? time(), hash('sha256', $token), $actor]);
    return $stmt->rowCount() === 1;
}

/**
 * Kills every unused confirmation of one subject (one draft, one record). Called when the thing the owner looked at stops
 * existing or is replaced: a discarded draft, a new draft, an applied change. Inside the same transaction as that change.
 */
function m4PreviewRevokeSubject(PDO $db, string $domain, string $subject, ?int $now = null): int
{
    m4PreviewMigrate($db);
    $stmt = $db->prepare('UPDATE m4_preview_confirmations SET revoked_at = ? WHERE domain = ? AND subject = ? AND consumed_at IS NULL AND revoked_at IS NULL');
    $stmt->execute([$now ?? time(), $domain, $subject]);
    return $stmt->rowCount();
}

/**
 * The coverage table of M4: every owner action that changes what a user sees, and how the contract applies.
 * [status] is honest: "bound" means the action refuses to run without a matching confirmation; "pending" means the
 * domain batch that owns it has not been built yet. Batches 02..07 add their rows; 08 re-checks all of them.
 */
function m4PreviewCoverage(): array
{
    return [
        ['batch' => 'M6', 'req' => 'REQ-061 · M4-PRE', 'action' => 'site_publish / site_switch (every part of the website, and the website itself)', 'effect' => 'What visitors of the website see', 'status' => 'bound', 'preview' => 'the website\'s own page drawn from the draft, before and after, on a phone and a computer'],
        ['batch' => 'M6', 'req' => 'REQ-110 · M4-PRE', 'action' => 'site_publish (record identity)', 'effect' => 'Logo, icons, share picture and loading screen of the website and the web app', 'status' => 'bound', 'preview' => 'the web app\'s own first page in light and dark, every icon size, the website\'s page, and cards like those of WhatsApp and Facebook'],
        ['batch' => 'M6', 'req' => 'REQ-062 · M4-PRE', 'action' => 'site_publish (a page, now or at a time; the download channels)', 'effect' => 'A landing page appears, changes or goes away; Google Play is offered to everyone', 'status' => 'bound', 'preview' => 'the page itself at its own address, its share cards, its times, and the pages whose links to it disappear'],
        ['batch' => 'M6', 'req' => 'REQ-063 · M4-PRE', 'action' => 'site_legal_approve (privacy policy, terms); site_publish (help, contact)', 'effect' => 'A legal text takes effect on its day or is taken back; help and contact change', 'status' => 'bound', 'preview' => 'the text compared line by line in both languages, the page as it is on the day it takes effect, and the page visitors have now'],
        ['batch' => 'M6', 'req' => 'REQ-057 · M4-PRE', 'action' => 'ntf_send', 'effect' => 'A push notification to users, now, at a time or as a series with an end', 'status' => 'bound', 'preview' => 'exact text in both languages, picture, destination for new and old versions, audience and every time; each time can be cancelled before it comes', 'guard' => 'm4PreviewConsume(news.campaign)'],
        ['batch' => 'M6', 'req' => 'REQ-064 · M4-PRE', 'action' => 'site_publish (search)', 'effect' => 'What search engines are given: pages kept out, search titles, article pages, sitemap and robots.txt', 'status' => 'bound', 'preview' => 'addresses that enter or leave the sitemap, each result as it may appear, robots.txt, and the pages themselves', 'guard' => 'm4PreviewConsume(site)'],
        ['batch' => '01', 'req' => 'REQ-044', 'action' => 'academy_curriculum_publish', 'effect' => 'Publishes a curriculum version with optional units', 'status' => 'bound', 'preview' => 'before/after structure, synthetic new and returning learner, legacy projection fingerprint'],
        ['batch' => '01', 'req' => 'REQ-044', 'action' => 'academy_curriculum_withdraw', 'effect' => 'Withdraws the published curriculum version', 'status' => 'bound', 'preview' => 'same simulation in reverse'],
        ['batch' => '10', 'req' => 'REQ-044/046/048/049 · M4-PRE', 'action' => 'academy_cat_publish / academy_cat_withdraw / academy_cat_rollback', 'effect' => 'Levels, subjects, units, lessons and exams made in the dashboard, and the names, order and rules of the core path (new readers only)', 'status' => 'bound', 'preview' => 'every node before/after, the legacy fingerprint, and a new, an advanced and a graduated learner'],
        ['batch' => '02', 'req' => 'REQ-046/048', 'action' => 'academy_assessment_publish', 'effect' => 'Publishes a quiz or exam pass-mark change (also a rollback)', 'status' => 'bound', 'preview' => 'student view without answers, verdict of every score before/after, pinned questions, reference audit'],
        ['batch' => '02', 'req' => 'REQ-049', 'action' => 'academy_certificate_publish', 'effect' => 'Publishes a certificate template (also a rollback)', 'status' => 'bound', 'preview' => 'sample certificates per kind and language before/after'],
        ['batch' => '02', 'req' => 'REQ-049', 'action' => 'academy_certificate_withdraw', 'effect' => 'Withdraws the published certificate template', 'status' => 'bound', 'preview' => 'sample certificates with the app\'s own wording'],
        ['batch' => '02', 'req' => 'REQ-046 · M4-PRE', 'action' => 'academy_publish / academy_publish_preview, academy_unpublish, academy_restore, academy_archive (+ academy_withdraw, lessons, questions, activities)', 'effect' => 'Publication of lesson bundles and records', 'status' => 'bound', 'preview' => 'academy-lifecycle.php (M4-R04): runs the real action inside a rolled-back transaction and lists by id what starts or stops appearing; a single-use token bound to revision, assets, dependents, live set, actor and renderer; the checkbox alone does nothing. The renderer is a server simulation and says it does not claim Flutter parity.'],
        ['batch' => '03', 'req' => 'REQ-040/041/042/043 · M4-J1/J2', 'action' => 'jrn_control_apply / jrn_control_only_apply / jrn_control_restore_apply (journey activation, Home visibility, availability window)', 'effect' => 'Which journeys readers see, and when', 'status' => 'bound', 'preview' => 'feed before/after by journey id, the list of journeys that stop, what stays on devices'],
        ['batch' => '03', 'req' => 'REQ-040/043', 'action' => 'jrn_release / jrn_withdraw (journey release and withdrawal)', 'effect' => 'Publishes or withdraws the approved sessions of a journey', 'status' => 'bound', 'preview' => 'trial inside a rolled-back transaction: every session that appears or disappears, with what an older and a newer reader will read'],
        ['batch' => '03', 'req' => 'REQ-043', 'action' => 'jrn_editor_lesson_apply (journey lesson publish / withdraw / rollback)', 'effect' => 'Publishes a journey lesson in the lesson store', 'status' => 'bound', 'preview' => 'before/after of the published lesson, review gaps, the journeys and sessions that use it'],
        ['batch' => '03', 'req' => 'REQ-040 · M4-PRE', 'action' => 'review queue: publish of a journey or Academy selection (review_selected_preview → reviewSelection)', 'effect' => 'Existing multi-domain queue that can also publish a journey or Academy lessons', 'status' => 'bound', 'preview' => 'review-queue-m4.php (M4-R04): journey publication is a trial inside a rolled-back transaction (feed difference by id, activation settings before and after) and the token is consumed inside the writing transaction before anything is written. Academy lessons share the lifecycle preview. Approving without publishing stays direct because it changes no reader view.'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'review queue: publish of fiqh, tafsir and relations selections (reviewSelection); hadith selections only record an approval', 'effect' => 'The shared queue for the other domains', 'status' => 'bound', 'preview' => 'm1-publish-m4.php: the same gate as the domain\'s own page, bound to the exact selection'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'fiqh_publish / fiqh_publish_bulk / fiqh_archive / fiqh_metadata_save', 'effect' => 'Comparative-fiqh questions and the categories the app and site read', 'status' => 'bound', 'preview' => 'public catalogue before/after from a rolled-back run; a category save that changes nothing visible commits at once'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'hadith_publish / hadith_archive / hadith_bulk_publish / hadith_rollback / hadith_package_build / hadith_source_save / hadith_workspace_* / hadith_editorial_ready / hadith_release_commit', 'effect' => 'Hadith records, sources, eligibility and offline packages', 'status' => 'bound', 'preview' => 'feed, sources and packages before/after from a rolled-back run; the release page posts the same single-use confirmation; a new cover of a published book waits for the layout proof of m4-screen.php (M4-13)'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'tafsir_publish / tafsir_unpublish / tafsir_rebuild / tafsir_book_save, tafsir-register-cli.php', 'effect' => 'Tafsir versions, files, manifest and attribution', 'status' => 'bound', 'preview' => 'a real build in a private temporary folder; a confirmed run restores the served files if anything fails and checks the manifest on disk; the CLI prints the change and a code first and runs only with that code'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'relationship_bulk_publish', 'effect' => 'Publishes relationships in bulk (owner override of per-record review)', 'status' => 'bound', 'preview' => 'published set before/after from a rolled-back run'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'academy_media_finish / academy_media_select / academy_relation_set on a published lesson (folder and Drive imports and MCP stop before it)', 'effect' => 'Media files and links learners already have', 'status' => 'bound', 'preview' => 'lesson media and links before/after; imports keep the new file as a private version for the owner to activate'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'news_publish and the notification sent with a library publication', 'effect' => 'A push notification to users', 'status' => 'bound', 'preview' => 'exact text, destination and audience; sent only after its own confirmation'],
        ['batch' => '09', 'req' => 'M4-PRE', 'action' => 'library publication, areas other and texts: app settings, announcement, colours, widgets, cards, story titles, episode texts; publish by MCP is refused', 'effect' => 'Everything in the library payload the other areas do not own', 'status' => 'bound', 'preview' => 'field-level differences; a colour change waits for the layout proof of m4-screen.php (M4-13)'],
        ['batch' => 'M5-07', 'req' => 'REQ-010/103/104/114/121/125–130', 'action' => 'dsg_approve / dsg_stop (campaign-release.php, screen-release.php)', 'effect' => 'The theme, the drawing of the parts or the changed words reach the app inside a signed release, or give way to the app as it came', 'status' => 'bound'],
        ['batch' => 'M5-06', 'req' => 'REQ-001/124/138', 'action' => 'scr_approve / scr_stop (campaign-release.php, screen-release.php)', 'effect' => 'The arrangement of one screen or of the main tabs reaches the app inside a signed release, or gives way to the one the app came with', 'status' => 'bound', 'preview' => 'the same release opened in the private Flutter preview, with the arrangement before and after; what readers have, the pictures and the key are checked again when it is confirmed'],
        ['batch' => 'M5-05', 'req' => 'REQ-004/005/006/102', 'action' => 'cmp_approve / cmp_stop (campaign-release.php)', 'effect' => 'A season’s look, banners, greeting and order of Home reach the app inside a signed release, or leave it', 'status' => 'bound', 'preview' => 'the same release opened in the private Flutter preview, with the campaign before and after; readers’ release, pictures, key and dates are checked again when it is confirmed'],
        ['batch' => 'M5-04', 'req' => 'REQ-205', 'action' => 'pub_schedule / pub_stop (publication-worker.php applies them; pub_cancel stops one before its time)', 'effect' => 'One approved item goes live at its time, and what was before comes back at its end', 'status' => 'bound', 'preview' => 'the frozen item, the live value it replaces, the local and UTC times and the priority; all of them are checked again when the time comes'],
        ['batch' => 'M5-02', 'req' => 'REQ-207', 'action' => 'media_replace_apply / media_hold_apply (media_replace_undo, media_restore put back what these changed)', 'effect' => 'Another file in the library, design and journey-settings drafts that name one; unused files moved to the quarantine', 'status' => 'bound', 'preview' => 'every use read at the preview and again inside the writing transaction; a new use stops it. Replacements write drafts only'],
        ['batch' => '08', 'req' => 'M1/M2 generic ports', 'action' => 'agent_publish_approve (agent.php), m2_bulk_commit / m2_recycle_restore / m2_recycle_archive (m2.php)', 'effect' => 'Approves an agent-drafted library publication; bulk edit, archive and restore of library items', 'status' => 'bound', 'preview' => 'checked by the independent review of M4-08: agent_publish_approve ends in updateLibrary(publish), the same storage.php branch that calls libraryM4Gate, so a gated area is refused without the m4 token; the m2 ports write only the library DRAFT (UPDATE library SET draft), never the live copy.'],
        ['batch' => '04', 'req' => 'REQ-032/033/035/038 · M4-PRE', 'action' => 'library publication (publish with m4_token): series, seasons, episode order, aliases, covers, articles, Hadith provider', 'effect' => 'Library content readers see', 'status' => 'bound', 'preview' => 'library-m4.php: before/after of series, playback references, article reading per language now and at the embargo date, provider outage scenarios; a cover is a declared visual change: published only with the layout proof of m4-screen.php (M4-13)'],
        ['batch' => '04', 'req' => 'REQ-035 · M4-PRE', 'action' => 'lib_article_apply (article withdrawal and restoration)', 'effect' => 'Withdraws or restores one published article', 'status' => 'bound', 'preview' => 'articles-m4.php: feed and page state of every language before/after, now and at the embargo date'],
        ['batch' => '04', 'req' => 'REQ-032 · M4-PRE', 'action' => 'lib_story_apply, archive_story/restore_story/archive_stories/restore_stories (hide and show prophet-story recordings), upload_story and drive_import (land hidden)', 'effect' => 'Which story recordings the app lists', 'status' => 'bound', 'preview' => 'library-m4.php: files moved, playback reference and transcript per episode; uploads wait hidden until their showing is confirmed'],
        ['batch' => '05', 'req' => 'REQ-012/013/014/015/020 · M4-Q1/Q2 · M4-PRE', 'action' => 'library publication (publish with m4_token), Quran area: installed-edition availability, reciters and their details, translations (+ qr_* drafts: edition wizard, fonts)', 'effect' => 'Which editions, reciters and translations readers are offered; reciter details; wizard and font records stay private drafts', 'status' => 'bound', 'preview' => 'quran-m4.php: before/after of editions, reciters and translations with sample new and returning readers, reciter audit against real audio, portraits as a declared visual change, what needs an app release'],
        ['batch' => '06', 'req' => 'REQ-017/018/021/023/024/052 · M4-PRE', 'action' => 'library publication (publish with m4_token), defaults area: reading, memorising, playback, regional prayer methods and iqama, qibla guidance, Hijri calendar and Ramadan journey dates (+ df_* drafts)', 'effect' => 'The defaults a new user starts with and the calendar readers see; a user\'s own choices never change', 'status' => 'bound', 'preview' => 'defaults-m4.php: simulated sample users (new, chose, chose the same value, written by an older app) per setting, regions with method fixtures, the Hijri date of a sample day, occasions, what stays fixed and what needs an app release'],
        ['batch' => '07', 'req' => 'REQ-025/026/027/028/029/030 · M4-PRE', 'action' => 'library publication (publish with m4_token), worship area: adhkar order, supplications, Hisn topics, merits and the Names with their sources and approvals, zakat presets and reference-price provenance, tasbih and khatma defaults (+ ws_* drafts)', 'effect' => 'Adhkar, duas, Hisn, names, zakat, tasbih/khatma', 'status' => 'bound', 'preview' => 'worship area of the library preview (changed items and their review, order and counters, zakat example, new-plan defaults on four sample devices)'],
    ];
}
