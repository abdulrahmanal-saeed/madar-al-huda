<?php
declare(strict_types=1);

/*
 * The pilot review channel: the private pilot reader app (lib/main_pilot.dart)
 * reads every lesson in the lesson store, newest version, and its reviewers
 * record their decisions from the phone. Nothing here publishes a lesson:
 * the public feeds still show only what the owner published, and the
 * decisions go to the same append-only lesson_reviews table the stages use.
 *
 * Access: a personal key per person (header X-Pilot-Key), made and revoked by
 * the owner in the dashboard. Only a hash of the key is stored. Every key is
 * a tester: they read the lessons and leave notes, and a note never changes a
 * publication stage. The owner may limit a key to the first N lessons or give
 * it every lesson.
 * Adding lessons: the reader's "add lesson" button sends lesson JSON with a
 * separate password the owner sets in the dashboard (only its hash is stored,
 * failures are counted and lock the key out for a while). The lessons join the
 * store as private drafts and appear to every reviewer; they are not published.
 * A decision names the lesson version and its content hash. A lesson that
 * changed since the reviewer read it is refused, so no one approves words they
 * did not see, and a decision stays attached to exactly the text it judged.
 */

require_once __DIR__ . '/lessons-model.php';
require_once __DIR__ . '/pilot-audio.php';

const PILOT_STAGE = 'translation_review';
const PILOT_LABEL = 'مختبر';
const PILOT_DECISIONS = ['note'];
const PILOT_MAX_NOTE = 2000;
/** How another person's decision is signed in the reader. */
const PILOT_OTHER_REVIEWER = 'مراجع آخر';
const PILOT_MAX_BODY = 16384;

function pilotMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS pilot_keys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        role TEXT NOT NULL,
        key_hash TEXT NOT NULL UNIQUE,
        created_at INTEGER NOT NULL,
        revoked_at INTEGER,
        last_seen INTEGER,
        lesson_limit INTEGER
    )');
    $columns = $db->query('PRAGMA table_info(pilot_keys)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('lesson_limit', $columns, true)) {
        $db->exec('ALTER TABLE pilot_keys ADD COLUMN lesson_limit INTEGER');
    }
    $db->exec('CREATE TABLE IF NOT EXISTS pilot_settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS pilot_attempts (key_id INTEGER NOT NULL, at INTEGER NOT NULL)');
}

final class PilotLocked extends RuntimeException {}

const PILOT_ADD_MAX_LESSONS = 100;
const PILOT_ADD_MAX_BODY = 2097152;
const PILOT_ADD_MAX_FAILS = 5;
const PILOT_ADD_LOCK_SECONDS = 900;

function pilotSetAddPassword(PDO $db, string $password): void
{
    pilotMigrate($db);
    if (mb_strlen($password) < 6) throw new InvalidArgumentException('كلمة السر قصيرة: ست خانات على الأقل.');
    $db->prepare('INSERT INTO pilot_settings(name, value) VALUES (\'add_password\', ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value')
        ->execute([password_hash($password, PASSWORD_DEFAULT)]);
}

function pilotAddPasswordIsSet(PDO $db): bool
{
    pilotMigrate($db);
    return (int) $db->query('SELECT COUNT(*) FROM pilot_settings WHERE name = \'add_password\'')->fetchColumn() > 0;
}

/** True when the password is right. Throws "locked" after too many wrong tries by this key. */
function pilotCheckAddPassword(PDO $db, array $person, string $password): bool
{
    pilotMigrate($db);
    $since = time() - PILOT_ADD_LOCK_SECONDS;
    $db->prepare('DELETE FROM pilot_attempts WHERE at < ?')->execute([$since]);
    $count = $db->prepare('SELECT COUNT(*) FROM pilot_attempts WHERE key_id = ?');
    $count->execute([$person['id']]);
    if ((int) $count->fetchColumn() >= PILOT_ADD_MAX_FAILS) throw new PilotLocked('locked');
    $hash = $db->query('SELECT value FROM pilot_settings WHERE name = \'add_password\'')->fetchColumn();
    if (!is_string($hash)) throw new DomainException('not_configured');
    if (password_verify($password, $hash)) {
        $db->prepare('DELETE FROM pilot_attempts WHERE key_id = ?')->execute([$person['id']]);
        return true;
    }
    $db->prepare('INSERT INTO pilot_attempts(key_id, at) VALUES (?, ?)')->execute([$person['id'], time()]);
    return false;
}

/**
 * Add lessons from the reader's plain JSON ({"id","ar","en"} each) as private
 * drafts. A lesson that fails the lesson checks is refused with its reasons;
 * the others are still saved. Same id, changed words: a new version, which
 * needs review again. Same words: unchanged.
 */
function pilotAddLessons(PDO $db, array $person, array $lessons): array
{
    $out = [];
    foreach ($lessons as $item) {
        $id = is_array($item) ? ($item['id'] ?? null) : null;
        $label = is_string($id) ? $id : '?';
        try {
            if (!is_array($item) || !lessonIsId($id) || !is_string($item['ar'] ?? null) || !is_string($item['en'] ?? null)) {
                throw new InvalidArgumentException('each lesson needs id, ar and en');
            }
            preg_match(LESSON_ID_PATTERN, $id, $m);
            $content = [];
            foreach (['ar' => $item['ar'], 'en' => $item['en']] as $language => $markup) {
                $markup = str_replace("\r\n", "\n", $markup);
                preg_match('/^@title (.+)$/mu', $markup, $t);
                preg_match('/^@subtitle (.+)$/mu', $markup, $st);
                $words = max(1, preg_match_all('/\S+/u', $markup));
                $content[$language] = ['title' => trim($t[1] ?? ''), 'subtitle' => isset($st[1]) ? trim($st[1]) : null, 'markup' => $markup,
                    'readingMinutes' => max(1, (int) ceil($words / 180)), 'wordCount' => $words];
            }
            $body = ['lessonId' => $id, 'journeyId' => $m[1], 'sessionId' => $m[2], 'content' => $content,
                'sources' => [['id' => 'pilot-upload', 'kind' => 'pilot_upload', 'reference' => 'added from the pilot reader',
                    'internalStatus' => 'sources not recorded in the upload; the reviewer checks the lesson itself']],
                'composition' => ['lessonId' => $id, 'addedFrom' => 'pilot reader', 'addedBy' => $person['name']]];
            $saved = lessonSaveVersion($db, $body, 'added from the pilot reader by ' . $person['name'], 'pilot:' . $person['name']);
            $out[] = ['id' => $id, 'status' => $saved['status'], 'version' => $saved['version']];
        } catch (InvalidArgumentException $bad) {
            $out[] = ['id' => $label, 'status' => 'refused', 'problems' => array_slice(explode('; ', preg_replace('/^Lesson is not valid: /', '', $bad->getMessage())), 0, 8)];
        }
    }
    return $out;
}

/** A new key. The plain text is returned once and never stored. */
function pilotKeyCreate(PDO $db, string $name, ?int $lessonLimit = null): array
{
    pilotMigrate($db);
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 60) throw new InvalidArgumentException('اكتب اسم الشخص (حتى 60 حرفًا).');
    if ($lessonLimit !== null && $lessonLimit < 1) throw new InvalidArgumentException('عدد الدروس يجب أن يكون 1 أو أكثر، أو اتركه فارغًا لكل الدروس.');
    $same = $db->prepare('SELECT COUNT(*) FROM pilot_keys WHERE name = ?');
    $same->execute([$name]);
    if ((int) $same->fetchColumn() > 0) throw new InvalidArgumentException('هذا الاسم مستعمل في مفتاح آخر؛ اختر اسمًا مختلفًا.');
    $key = 'mpk_' . bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO pilot_keys(name, role, key_hash, created_at, lesson_limit) VALUES (?,?,?,?,?)')
        ->execute([$name, 'tester', hash('sha256', $key), time(), $lessonLimit]);
    return ['id' => (int) $db->lastInsertId(), 'name' => $name, 'role' => 'tester',
        'label' => PILOT_LABEL, 'lessonLimit' => $lessonLimit, 'key' => $key];
}

function pilotKeyRevoke(PDO $db, int $id): void
{
    pilotMigrate($db);
    $db->prepare('UPDATE pilot_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute([time(), $id]);
}

function pilotKeys(PDO $db): array
{
    pilotMigrate($db);
    return $db->query('SELECT id, name, role, lesson_limit, created_at, revoked_at, last_seen FROM pilot_keys ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

/** The person behind a plain key, or null (unknown or revoked). Every key is a tester. */
function pilotAuthenticate(PDO $db, string $key): ?array
{
    pilotMigrate($db);
    if (preg_match('/^mpk_[0-9a-f]{40}$/D', $key) !== 1) return null;
    $query = $db->prepare('SELECT id, name, lesson_limit FROM pilot_keys WHERE key_hash = ? AND revoked_at IS NULL');
    $query->execute([hash('sha256', $key)]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $db->prepare('UPDATE pilot_keys SET last_seen = ? WHERE id = ?')->execute([time(), $row['id']]);
    return ['id' => (int) $row['id'], 'name' => $row['name'], 'role' => 'tester',
        'lessonLimit' => $row['lesson_limit'] === null ? null : (int) $row['lesson_limit']];
}

/** The lessons this key may see: the first N in store order, or all of them. */
function pilotAssignedLessons(array $lessons, array $person): array
{
    $limit = $person['lessonLimit'] ?? null;
    return is_int($limit) && $limit > 0 ? array_slice($lessons, 0, $limit) : $lessons;
}

/** What one lesson is for the reader: both texts and the notes on this exact text. */
function pilotLessonPayload(PDO $db, array $listed, ?array $person): array
{
    $row = lessonVersion($db, $listed['lessonId'], $listed['latestVersion']);
    $reviews = array_values(array_filter(lessonReviews($db, $listed['lessonId'], $listed['latestVersion']),
        static fn (array $r): bool => $r['contentHash'] === $row['contentHash']));
    $state = lessonReviewState($db, $listed['lessonId'], $listed['latestVersion']);
    $audioByReview = pilotAudioNotesForLesson($db, $listed['lessonId'], $listed['latestVersion'], (string) $row['contentHash']);
    $visibleReviews = [];
    foreach ($reviews as $r) {
        $audio = $audioByReview[(int) ($r['id'] ?? 0)] ?? null;
        $own = $person === null || ($audio !== null && (int) $audio['reviewer_key_id'] === (int) $person['id']);
        if ($audio !== null && $person !== null && !$own) {
            // Other reviewers never receive audio URLs/metadata; an audio-only
            // entry from someone else is omitted instead of appearing empty.
            if (trim((string) ($r['notes'] ?? '')) === '') continue;
        }
        $entry = ['stage' => $r['stage'], 'decision' => $r['decision'],
            'reviewer' => $person === null || $r['reviewer'] === $person['name'] ? $r['reviewer'] : PILOT_OTHER_REVIEWER,
            'notes' => $r['notes'], 'at' => $r['at']];
        if ($audio !== null && $own) $entry['audio'] = pilotAudioPublicMeta($audio);
        $visibleReviews[] = $entry;
    }
    return [
        'id' => $listed['lessonId'], 'version' => $listed['latestVersion'], 'hash' => $row['contentHash'],
        'ar' => $row['body']['content']['ar']['markup'], 'en' => $row['body']['content']['en']['markup'],
        'state' => array_map(static fn (array $s): string => (string) $s['decision'], $state),
        'mine' => null, 'needsMe' => false,
        'reviews' => $visibleReviews,
    ];
}

function pilotPayload(PDO $db, array $person): array
{
    lessonMigrate($db);
    $assigned = pilotAssignedLessons(lessonList($db), $person);
    $lessons = array_map(static fn (array $l): array => pilotLessonPayload($db, $l, $person), $assigned);
    $audio = pilotAudioSettings($db);
    return ['person' => ['name' => $person['name'], 'role' => 'tester', 'label' => PILOT_LABEL,
        'lessonLimit' => $person['lessonLimit'] ?? null], 'stage' => PILOT_STAGE,
        'audioLimits' => ['maxDurationMs' => $audio['audio_max_duration_seconds'] * 1000,
            'maxBytes' => $audio['audio_max_bytes'], 'maxNoteLength' => PILOT_MAX_NOTE],
        'lessons' => $lessons];
}

/** Record one decision from a pilot key. Returns the lesson as the reader should now show it. */
function pilotRecordReview(PDO $db, array $person, array $input): array
{
    $id = $input['lessonId'] ?? null;
    $version = $input['version'] ?? null;
    $hash = $input['hash'] ?? null;
    $decision = $input['decision'] ?? null;
    $notes = isset($input['notes']) && is_string($input['notes']) ? trim($input['notes']) : '';
    if (!is_string($id) || !lessonIsId($id) || !is_int($version) || !is_string($hash) || !is_string($decision)) {
        throw new InvalidArgumentException('Malformed review');
    }
    if (!in_array($decision, PILOT_DECISIONS, true)) throw new InvalidArgumentException('A tester may only leave notes');
    if (mb_strlen($notes) > PILOT_MAX_NOTE) throw new InvalidArgumentException('Note too long');
    if ($notes === '') throw new InvalidArgumentException('A note needs its words');
    $all = lessonList($db);
    $listed = null;
    foreach (pilotAssignedLessons($all, $person) as $l) if ($l['lessonId'] === $id) $listed = $l;
    if ($listed === null) {
        foreach ($all as $l) if ($l['lessonId'] === $id) throw new InvalidArgumentException('Lesson is not assigned to this key');
        throw new InvalidArgumentException('No such lesson');
    }
    $row = lessonVersion($db, $id, $listed['latestVersion']);
    if ($listed['latestVersion'] !== $version || $row['contentHash'] !== $hash) {
        throw new LogicException('stale');
    }
    lessonRecordReview($db, $id, $version, PILOT_STAGE, 'human', $person['name'], $decision, $notes);
    return pilotLessonPayload($db, $listed, $person);
}

function pilotJson(int $status, array $payload, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $h) header($h);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** ?feed=pilot-lessons (GET), ?feed=pilot-review and ?feed=pilot-add (POST), for the pilot reader only. */
function servePilot(PDO $db, string $feed): never
{
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $person = pilotAuthenticate($db, (string) ($_SERVER['HTTP_X_PILOT_KEY'] ?? ''));
    if ($person === null) pilotJson(401, ['error' => 'unauthorized']);
    try {
        if ($feed === 'pilot-lessons') {
            if ($method !== 'GET') pilotJson(405, ['error' => 'method'], ['Allow: GET']);
            // One short answer when nothing changed: the reader asks every half minute.
            $body = json_encode(pilotPayload($db, $person), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $etag = '"' . hash('sha256', $body) . '"';
            header('ETag: ' . $etag);
            if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
                http_response_code(304);
                exit;
            }
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            echo $body;
            exit;
        }
        if ($method !== 'POST') pilotJson(405, ['error' => 'method'], ['Allow: POST']);
        $limit = $feed === 'pilot-add' ? PILOT_ADD_MAX_BODY : PILOT_MAX_BODY;
        $raw = (string) file_get_contents('php://input', false, null, 0, $limit + 1);
        $input = strlen($raw) > $limit ? null : json_decode($raw, true);
        if ($feed === 'pilot-add') {
            if (!is_array($input) || !is_string($input['password'] ?? null) || !is_array($input['lessons'] ?? null)
                || $input['lessons'] === [] || count($input['lessons']) > PILOT_ADD_MAX_LESSONS) {
                pilotJson(400, ['error' => 'bad_request']);
            }
            if (!pilotCheckAddPassword($db, $person, $input['password'])) pilotJson(403, ['error' => 'wrong_password']);
            pilotJson(200, ['results' => pilotAddLessons($db, $person, $input['lessons'])]);
        }
        if (!is_array($input)) pilotJson(400, ['error' => 'bad_request']);
        pilotJson(200, ['lesson' => pilotRecordReview($db, $person, $input)]);
    } catch (DomainException $off) {
        pilotJson(403, ['error' => 'not_configured']);
    } catch (PilotLocked $locked) {
        pilotJson(429, ['error' => 'locked']);
    } catch (LogicException $stale) {
        pilotJson(409, ['error' => 'lesson_changed']);
    } catch (InvalidArgumentException $bad) {
        pilotJson(422, ['error' => $bad->getMessage()]);
    } catch (Throwable $error) {
        error_log('Madar pilot: ' . $error->getMessage());
        pilotJson(503, ['error' => 'unavailable']);
    }
}

/* ---------------- dashboard (owner only) ---------------- */

const PILOT_ADMIN_ACTIONS = ['pilot_key_create', 'pilot_key_revoke', 'pilot_add_password'];

function pilotAdminAction(PDO $db, array $user, string $action): array
{
    if (($user['role'] ?? null) !== 'owner') throw new InvalidArgumentException('هذا الإجراء متاح لمالك الموقع فقط.');
    if ($action === 'pilot_key_create') {
        $rawLimit = field('lesson_limit');
        $limit = null;
        if ($rawLimit !== '') {
            if (preg_match('/^\d{1,5}$/D', $rawLimit) !== 1 || (int) $rawLimit < 1) {
                throw new InvalidArgumentException('عدد الدروس يجب أن يكون 1 أو أكثر، أو اتركه فارغًا لكل الدروس.');
            }
            $limit = (int) $rawLimit;
        }
        $made = pilotKeyCreate($db, field('name'), $limit);
        $_SESSION['pilot_new_key'] = $made;
        return ['detail' => $made['name'] . ' · مختبر · ' . ($limit === null ? 'all' : $limit)];
    }
    if ($action === 'pilot_key_revoke') {
        $id = field('key_id');
        if (preg_match('/^\d{1,9}$/D', $id) !== 1) throw new InvalidArgumentException('مفتاح غير معروف.');
        pilotKeyRevoke($db, (int) $id);
        return ['detail' => 'revoke ' . $id];
    }
    if ($action === 'pilot_add_password') {
        pilotSetAddPassword($db, field('password'));
        return ['detail' => 'add-password set'];
    }
    if ($action === 'pilot_audio_settings') {
        $duration = field('audio_max_duration_seconds');
        $maxMb = field('audio_max_mb');
        $quotaMb = field('audio_quota_mb');
        foreach (['audio_max_duration_seconds' => $duration, 'audio_max_mb' => $maxMb, 'audio_quota_mb' => $quotaMb] as $name => $value) {
            if (preg_match('/^\d{1,10}$/D', $value) !== 1) throw new InvalidArgumentException('قيمة إعدادات الصوت غير صالحة: ' . $name);
        }
        $saved = pilotAudioSaveSettings($db, (int) $duration, (int) $maxMb * 1048576, (int) $quotaMb * 1048576);
        return ['detail' => 'audio settings ' . $saved['max_duration_seconds'] . 's/' . $saved['max_bytes'] . '/' . $saved['quota_bytes']];
    }
    if ($action === 'pilot_audio_delete') {
        $deleted = pilotAudioOwnerDelete($db, field('attachment_id'), 'dashboard:' . (string) ($user['username'] ?? 'owner'));
        return ['detail' => 'delete audio ' . $deleted['id'] . ($deleted['already'] ? ' (already deleted)' : '')];
    }
    throw new InvalidArgumentException('إجراء غير صالح.');
}

const PILOT_DECISION_LABELS = ['note' => 'ملاحظة', 'approved' => 'سليم', 'passed' => 'سليم', 'changes_requested' => 'يحتاج تعديلًا', 'rejected' => 'مرفوض'];
const PILOT_REVIEW_TYPE_LABELS = ['all' => 'الكل', 'written' => 'ملاحظات مكتوبة', 'voice' => 'ملاحظات صوتية', 'combined' => 'مكتوبة وصوتية'];

function pilotBytesLabel(int $bytes): string
{
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

function pilotDurationLabel(int $ms): string
{
    $seconds = max(0, (int) round($ms / 1000));
    return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
}

function pilotAdminView(PDO $db): void
{
    $new = $_SESSION['pilot_new_key'] ?? null;
    unset($_SESSION['pilot_new_key']);
    $keys = pilotKeys($db);
    $lessons = lessonList($db);
    $stats = pilotAudioStats($db);
    $settings = pilotAudioSettings($db);
    $options = pilotReviewFilterOptions($db);
    $filters = [
        'review_type' => is_string($_GET['review_type'] ?? null) ? $_GET['review_type'] : 'all',
        'reviewer' => is_string($_GET['reviewer'] ?? null) ? trim($_GET['reviewer']) : '',
        'lesson' => is_string($_GET['lesson'] ?? null) ? trim($_GET['lesson']) : '',
        'version' => is_string($_GET['version'] ?? null) && ctype_digit($_GET['version']) ? (int) $_GET['version'] : null,
        'date_from' => is_string($_GET['date_from'] ?? null) ? trim($_GET['date_from']) : '',
        'date_to' => is_string($_GET['date_to'] ?? null) ? trim($_GET['date_to']) : '',
    ];
    if (!isset(PILOT_REVIEW_TYPE_LABELS[$filters['review_type']])) $filters['review_type'] = 'all';
    $history = pilotReviewHistory($db, $filters, 200);
    ?>
    <h2>مراجعة الدروس من التطبيق التجريبي</h2>
    <p>المختبرون يعملون من «مدار - تجربة الدروس» بمفاتيحهم. كل مفتاح مختبر يقرأ الدروس ويترك ملاحظات مكتوبة أو صوتية فقط، ولا شيء هنا ينشر درسًا. يمكنك تحديد عدد دروس معيّن لكل مختبر (أول دروس القائمة) أو ترك الحقل فارغًا ليرى كل الدروس.</p>
    <?php if (is_array($new)): ?>
      <div class="notice"><strong>المفتاح الجديد لـ <?= e($new['name']) ?>:</strong>
        <code dir="ltr"><?= e($new['key']) ?></code><br>
        عدد الدروس: <?= $new['lessonLimit'] === null ? 'كل الدروس' : (int) $new['lessonLimit'] ?><br>
        انسخه الآن وأرسله لصاحبه؛ لن يظهر مرة أخرى.</div>
    <?php endif; ?>

    <h3>إحصاءات المراجعة والتخزين</h3>
    <table>
      <thead><tr><th>ملاحظات مكتوبة</th><th>ملاحظات صوتية</th><th>مكتوبة وصوتية معًا</th><th>إجمالي مدة التسجيلات</th><th>مساحة الصوت المستخدمة</th><th>من الحصة</th></tr></thead>
      <tbody><tr>
        <td><?= (int) $stats['written_notes'] ?></td>
        <td><?= (int) $stats['voice_notes'] ?></td>
        <td><?= (int) $stats['combined_reviews'] ?></td>
        <td><?= e(pilotDurationLabel($stats['total_duration_ms'])) ?></td>
        <td><?= e(pilotBytesLabel($stats['total_bytes'])) ?></td>
        <td><?= e((string) $stats['quota_percent']) ?>% من <?= e(pilotBytesLabel($stats['quota_bytes'])) ?><?php if ($stats['deleted_audio'] > 0): ?> · ملفات محذوفة: <?= (int) $stats['deleted_audio'] ?><?php endif; ?></td>
      </tr></tbody>
    </table>

    <h3>إعدادات الصوت</h3>
    <form method="post">
      <?php controls('pilot_audio_settings'); ?>
      <label>أقصى مدة للتسجيل (ثانية، 1 - 1800) <input type="number" name="audio_max_duration_seconds" min="1" max="1800" value="<?= (int) $settings['audio_max_duration_seconds'] ?>" required></label>
      <label>أقصى حجم للملف (ميغابايت، 1 - 100) <input type="number" name="audio_max_mb" min="1" max="100" value="<?= (int) max(1, (int) round($settings['audio_max_bytes'] / 1048576)) ?>" required></label>
      <label>حصة التخزين الصوتي (ميغابايت، حتى 10240) <input type="number" name="audio_quota_mb" min="1" max="10240" value="<?= (int) max(1, (int) round($settings['audio_quota_bytes'] / 1048576)) ?>" required></label>
      <button>حفظ إعدادات الصوت</button>
    </form>
    <p>الملفات الصوتية تُحفظ خارج مجلد الموقع في <bdi>.madar-admin/pilot-audio/</bdi> بأسماء مولّدة من الخادم وبصلاحيات 0600. الحد الافتراضي: 10 دقائق و15 ميغابايت لكل تسجيل.</p>

    <h3>المفاتيح</h3>
    <form method="post">
      <?php controls('pilot_key_create'); ?>
      <label>الاسم <input name="name" maxlength="60" required></label>
      <label>عدد الدروس (اتركه فارغًا لكل الدروس) <input type="number" name="lesson_limit" min="1" max="10000"></label>
      <button>إنشاء مفتاح</button>
    </form>
    <table>
      <thead><tr><th>الاسم</th><th>عدد الدروس</th><th>آخر ظهور</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($keys as $k): ?>
        <tr><td><?= e($k['name']) ?></td><td><?= $k['lesson_limit'] === null ? 'كل الدروس' : (int) $k['lesson_limit'] ?></td>
          <td><?= $k['last_seen'] ? e(date('Y-m-d H:i', (int) $k['last_seen'])) : '—' ?></td>
          <td><?php if ($k['revoked_at'] === null): ?>
            <form method="post"><?php controls('pilot_key_revoke'); ?><input type="hidden" name="key_id" value="<?= (int) $k['id'] ?>"><button>إلغاء</button></form>
          <?php else: ?>أُلغي<?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <h3>كلمة سر زر «إضافة درس»</h3>
    <p><?= pilotAddPasswordIsSet($db) ? 'كلمة السر مضبوطة.' : 'لم تُضبط بعد: الزر لا يعمل حتى تضبطها.' ?> تُحفظ مشفّرة ولا تظهر لأحد، وخمس محاولات خاطئة تقفل المفتاح 15 دقيقة.</p>
    <form method="post" autocomplete="off">
      <?php controls('pilot_add_password'); ?>
      <label>كلمة سر جديدة <input type="password" name="password" minlength="6" required></label>
      <button>حفظ</button>
    </form>

    <h3>الدروس (<?= count($lessons) ?>)</h3>
    <table>
      <thead><tr><th>الدرس</th><th>العنوان</th><th>الإصدار</th><th>الملاحظات</th></tr></thead>
      <tbody>
      <?php foreach ($lessons as $l):
          $countRow = $db->prepare('SELECT COUNT(*) FROM lesson_reviews r LEFT JOIN pilot_audio_notes a ON a.review_id = r.id WHERE r.lesson_id = ? AND r.version = ?');
          $countRow->execute([$l['lessonId'], $l['latestVersion']]);
          $reviewCount = (int) $countRow->fetchColumn(); ?>
        <tr>
          <td><code dir="ltr"><?= e($l['lessonId']) ?></code></td>
          <td><?= e((string) ($l['title']['ar'] ?? $l['title']['en'] ?? '')) ?></td>
          <td><?= (int) $l['latestVersion'] ?></td>
          <td><a href="<?= e(route('pilot') . '&lesson=' . rawurlencode($l['lessonId']) . '#pilot-reviews') ?>"><?= $reviewCount ?> ملاحظة</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <h3 id="pilot-reviews">سجل الملاحظات الصوتية والمكتوبة</h3>
    <form method="get">
      <input type="hidden" name="section" value="pilot">
      <label>النوع <select name="review_type"><?php foreach (PILOT_REVIEW_TYPE_LABELS as $value => $label): ?><option value="<?= e($value) ?>"<?= $filters['review_type'] === $value ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>المختبر <select name="reviewer"><option value="">الكل</option><?php foreach ($options['reviewers'] as $reviewer): ?><option value="<?= e($reviewer) ?>"<?= $filters['reviewer'] === $reviewer ? ' selected' : '' ?>><?= e($reviewer) ?></option><?php endforeach; ?></select></label>
      <label>الدرس <select name="lesson"><option value="">الكل</option><?php foreach ($options['lessons'] as $lesson): ?><option value="<?= e($lesson['id']) ?>"<?= $filters['lesson'] === $lesson['id'] ? ' selected' : '' ?>><?= e(substr($lesson['id'], strrpos($lesson['id'], ':') + 1) . ' — ' . ($lesson['title']['ar'] ?? $lesson['title']['en'] ?? '')) ?></option><?php endforeach; ?></select></label>
      <label>الإصدار <select name="version"><option value="">الكل</option><?php foreach ($options['versions'] as $version): ?><option value="<?= $version ?>"<?= $filters['version'] === $version ? ' selected' : '' ?>><?= $version ?></option><?php endforeach; ?></select></label>
      <label>من تاريخ <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
      <label>إلى تاريخ <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
      <button>تصفية</button> <a href="<?= e(route('pilot')) ?>">مسح الفلاتر</a>
    </form>
    <table>
      <thead><tr><th>الدرس</th><th>الإصدار</th><th>المختبر</th><th>التاريخ والوقت</th><th>النوع</th><th>الملاحظة المكتوبة</th><th>التسجيل الصوتي</th></tr></thead>
      <tbody>
      <?php foreach ($history as $r):
          $title = $r['title']['ar'] ?? $r['title']['en'] ?? '';
          $audio = $r['audio']; ?>
        <tr>
          <td><code dir="ltr"><?= e($r['lessonId']) ?></code><?php if ($title !== ''): ?><br><?= e((string) $title) ?><?php endif; ?></td>
          <td><?= (int) $r['lessonVersion'] ?></td>
          <td><?= e($r['reviewer']) ?></td>
          <td><?= e(date('Y-m-d H:i', $r['at'])) ?></td>
          <td><?= e(PILOT_REVIEW_TYPE_LABELS[$r['type']] ?? $r['type']) ?></td>
          <td><?= $r['notes'] !== null ? nl2br(e($r['notes'])) : '—' ?></td>
          <td>
            <?php if ($audio === null): ?>
              —
            <?php elseif ($audio['status'] !== 'ready'): ?>
              تم حذف الملف الصوتي<?= $audio['deletedAt'] !== null ? ' · ' . e(date('Y-m-d H:i', $audio['deletedAt'])) : '' ?><?= $audio['deletedBy'] !== null ? ' · ' . e($audio['deletedBy']) : '' ?>
            <?php else:
              $audioUrl = './?feed=pilot-audio-owner&id=' . rawurlencode($audio['id']); ?>
              المدة <?= e(pilotDurationLabel($audio['durationMs'])) ?> · الحجم <?= e(pilotBytesLabel($audio['bytes'])) ?> · <?= e(strtoupper($audio['format'])) ?><br>
              <audio controls preload="none" src="<?= e($audioUrl) ?>" aria-label="تشغيل الملاحظة الصوتية"></audio><br>
              <a href="<?= e($audioUrl . '&download=1') ?>">تنزيل التسجيل</a>
              <form method="post"><?php controls('pilot_audio_delete'); ?><input type="hidden" name="attachment_id" value="<?= e($audio['id']) ?>"><button>حذف الملف الصوتي</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if ($history === []): ?><tr><td colspan="7">لا ملاحظات مطابقة للفلاتر.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <?php
}
