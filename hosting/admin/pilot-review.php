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
 * the owner in the dashboard. Only a hash of the key is stored. A key has a
 * role; the role fixes which stage the person's decision counts for:
 *   scholar     human_scholarly_review   (religious accuracy)
 *   language    human_language_review    (Arabic and English language)
 *   translator  translation_review       (the two languages agree)
 *   tester      notes only; a note never changes a stage
 * Adding lessons: the reader's "add lesson" button sends lesson JSON with a
 * separate password the owner sets in the dashboard (only its hash is stored,
 * failures are counted and lock the key out for a while). The lessons join the
 * store as private drafts and appear to every reviewer; they are not published.
 * A decision names the lesson version and its content hash. A lesson that
 * changed since the reviewer read it is refused, so no one approves words they
 * did not see, and a decision stays attached to exactly the text it judged.
 */

require_once __DIR__ . '/lessons-model.php';

const PILOT_ROLES = [
    'scholar' => ['stage' => 'human_scholarly_review', 'label' => 'مراجع شرعي'],
    'language' => ['stage' => 'human_language_review', 'label' => 'مراجع لغوي'],
    'translator' => ['stage' => 'translation_review', 'label' => 'مراجع الترجمة'],
    'tester' => ['stage' => 'translation_review', 'label' => 'مختبر (ملاحظات فقط)'],
];
const PILOT_DECISIONS = ['approved', 'changes_requested', 'note'];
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
        last_seen INTEGER
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS pilot_settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS pilot_attempts (key_id INTEGER NOT NULL, at INTEGER NOT NULL)');
}

final class PilotLocked extends RuntimeException {}

const PILOT_ADD_MAX_LESSONS = 30;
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
function pilotKeyCreate(PDO $db, string $name, string $role): array
{
    pilotMigrate($db);
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 60) throw new InvalidArgumentException('اكتب اسم الشخص (حتى 60 حرفًا).');
    if (!isset(PILOT_ROLES[$role])) throw new InvalidArgumentException('دور غير معروف.');
    $same = $db->prepare('SELECT COUNT(*) FROM pilot_keys WHERE name = ?');
    $same->execute([$name]);
    if ((int) $same->fetchColumn() > 0) throw new InvalidArgumentException('هذا الاسم مستعمل في مفتاح آخر؛ اختر اسمًا مختلفًا.');
    $key = 'mpk_' . bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO pilot_keys(name, role, key_hash, created_at) VALUES (?,?,?,?)')
        ->execute([$name, $role, hash('sha256', $key), time()]);
    return ['id' => (int) $db->lastInsertId(), 'name' => $name, 'role' => $role, 'key' => $key];
}

function pilotKeyRevoke(PDO $db, int $id): void
{
    pilotMigrate($db);
    $db->prepare('UPDATE pilot_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute([time(), $id]);
}

function pilotKeys(PDO $db): array
{
    pilotMigrate($db);
    return $db->query('SELECT id, name, role, created_at, revoked_at, last_seen FROM pilot_keys ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

/** The person behind a plain key, or null (unknown or revoked). */
function pilotAuthenticate(PDO $db, string $key): ?array
{
    pilotMigrate($db);
    if (preg_match('/^mpk_[0-9a-f]{40}$/D', $key) !== 1) return null;
    $query = $db->prepare('SELECT id, name, role FROM pilot_keys WHERE key_hash = ? AND revoked_at IS NULL');
    $query->execute([hash('sha256', $key)]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $db->prepare('UPDATE pilot_keys SET last_seen = ? WHERE id = ?')->execute([time(), $row['id']]);
    return ['id' => (int) $row['id'], 'name' => $row['name'], 'role' => $row['role']];
}

/** What one lesson is for the reader: both texts, the stage states and the reviews of this exact text. */
function pilotLessonPayload(PDO $db, array $listed, ?array $person): array
{
    $row = lessonVersion($db, $listed['lessonId'], $listed['latestVersion']);
    $reviews = array_values(array_filter(lessonReviews($db, $listed['lessonId'], $listed['latestVersion']),
        static fn (array $r): bool => $r['contentHash'] === $row['contentHash']));
    $state = lessonReviewState($db, $listed['lessonId'], $listed['latestVersion']);
    $mine = null;
    $needsMe = false;
    if ($person !== null) {
        $stage = PILOT_ROLES[$person['role']]['stage'];
        foreach (array_reverse($reviews) as $r) {
            if ($r['reviewer'] === $person['name'] && $r['stage'] === $stage && $r['decision'] !== 'note') {
                $mine = $r['decision'];
                break;
            }
        }
        $needsMe = $person['role'] !== 'tester' && !in_array($state[$stage]['decision'], ['approved', 'passed'], true) && $mine === null;
    }
    return [
        'id' => $listed['lessonId'], 'version' => $listed['latestVersion'], 'hash' => $row['contentHash'],
        'ar' => $row['body']['content']['ar']['markup'], 'en' => $row['body']['content']['en']['markup'],
        'state' => array_map(static fn (array $s): string => (string) $s['decision'], $state),
        'mine' => $mine, 'needsMe' => $needsMe,
        // A reviewer sees their own name only; the owner's dashboard (no person) sees every name.
        'reviews' => array_map(static fn (array $r): array => ['stage' => $r['stage'], 'decision' => $r['decision'],
            'reviewer' => $person === null || $r['reviewer'] === $person['name'] ? $r['reviewer'] : PILOT_OTHER_REVIEWER,
            'notes' => $r['notes'], 'at' => $r['at']], $reviews),
    ];
}

function pilotPayload(PDO $db, array $person): array
{
    lessonMigrate($db);
    $lessons = array_map(static fn (array $l): array => pilotLessonPayload($db, $l, $person), lessonList($db));
    return ['person' => ['name' => $person['name'], 'role' => $person['role'], 'label' => PILOT_ROLES[$person['role']]['label']],
        'stage' => PILOT_ROLES[$person['role']]['stage'], 'lessons' => $lessons];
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
    if (!in_array($decision, PILOT_DECISIONS, true)) throw new InvalidArgumentException('Unknown decision');
    if ($person['role'] === 'tester' && $decision !== 'note') throw new InvalidArgumentException('A tester may only leave notes');
    if (mb_strlen($notes) > PILOT_MAX_NOTE) throw new InvalidArgumentException('Note too long');
    if ($decision !== 'approved' && $notes === '') throw new InvalidArgumentException('A note or a requested change needs its words');
    $listed = null;
    foreach (lessonList($db) as $l) if ($l['lessonId'] === $id) $listed = $l;
    if ($listed === null) throw new InvalidArgumentException('No such lesson');
    $row = lessonVersion($db, $id, $listed['latestVersion']);
    if ($listed['latestVersion'] !== $version || $row['contentHash'] !== $hash) {
        throw new LogicException('stale');
    }
    lessonRecordReview($db, $id, $version, PILOT_ROLES[$person['role']]['stage'], 'human', $person['name'], $decision, $notes === '' ? null : $notes);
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
        $made = pilotKeyCreate($db, field('name'), field('role'));
        $_SESSION['pilot_new_key'] = $made;
        return ['detail' => $made['name'] . ' · ' . $made['role']];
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
    throw new InvalidArgumentException('إجراء غير صالح.');
}

const PILOT_STAGE_LABELS = ['translation_review' => 'الترجمة', 'human_scholarly_review' => 'شرعي', 'human_language_review' => 'لغوي'];
const PILOT_DECISION_LABELS = ['not_started' => 'لم تبدأ', 'approved' => 'سليم', 'passed' => 'سليم', 'changes_requested' => 'يحتاج تعديلًا', 'rejected' => 'مرفوض'];

function pilotAdminView(PDO $db): void
{
    $new = $_SESSION['pilot_new_key'] ?? null;
    unset($_SESSION['pilot_new_key']);
    $keys = pilotKeys($db);
    $lessons = array_map(static fn (array $l): array => pilotLessonPayload($db, $l, null), lessonList($db));
    $focus = is_string($_GET['lesson'] ?? null) ? $_GET['lesson'] : null;
    ?>
    <h2>مراجعة الدروس من التطبيق التجريبي</h2>
    <p>المراجعون يعملون من «مدار - تجربة الدروس» بمفاتيحهم. لا شيء هنا ينشر درسًا، والاعتماد الشرعي واللغوي يسجّله المراجع البشري فقط.</p>
    <?php if (is_array($new)): ?>
      <div class="notice"><strong>المفتاح الجديد لـ <?= e($new['name']) ?>:</strong>
        <code dir="ltr"><?= e($new['key']) ?></code><br>انسخه الآن وأرسله لصاحبه؛ لن يظهر مرة أخرى.</div>
    <?php endif; ?>
    <h3>المفاتيح</h3>
    <form method="post">
      <?php controls('pilot_key_create'); ?>
      <label>الاسم <input name="name" maxlength="60" required></label>
      <label>الدور <select name="role"><?php foreach (PILOT_ROLES as $key => $role): ?><option value="<?= e($key) ?>"><?= e($role['label']) ?></option><?php endforeach; ?></select></label>
      <button>إنشاء مفتاح</button>
    </form>
    <table>
      <thead><tr><th>الاسم</th><th>الدور</th><th>آخر ظهور</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($keys as $k): ?>
        <tr><td><?= e($k['name']) ?></td><td><?= e(PILOT_ROLES[$k['role']]['label'] ?? $k['role']) ?></td>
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
      <thead><tr><th>الدرس</th><th>الإصدار</th><?php foreach (PILOT_STAGE_LABELS as $label): ?><th><?= e($label) ?></th><?php endforeach; ?><th>ملاحظات</th></tr></thead>
      <tbody>
      <?php foreach ($lessons as $l):
          $notes = array_filter($l['reviews'], static fn (array $r): bool => $r['notes'] !== null && $r['notes'] !== ''); ?>
        <tr>
          <td><a href="<?= e(route('pilot') . '&' . http_build_query(['lesson' => $l['id']])) ?>"><?= e(substr($l['id'], strrpos($l['id'], ':') + 1)) ?></a></td>
          <td><?= (int) $l['version'] ?></td>
          <?php foreach (array_keys(PILOT_STAGE_LABELS) as $stage): ?><td><?= e(PILOT_DECISION_LABELS[$l['state'][$stage]] ?? $l['state'][$stage]) ?></td><?php endforeach; ?>
          <td><?= count($notes) ?></td>
        </tr>
        <?php if ($focus === $l['id']): ?>
        <tr><td colspan="<?= 3 + count(PILOT_STAGE_LABELS) ?>">
          <?php foreach ($l['reviews'] as $r): ?>
            <p><strong><?= e($r['reviewer']) ?></strong> · <?= e(PILOT_STAGE_LABELS[$r['stage']] ?? $r['stage']) ?> · <?= e(PILOT_DECISION_LABELS[$r['decision']] ?? $r['decision']) ?>
              · <?= e(date('Y-m-d H:i', $r['at'])) ?><?= $r['notes'] !== null ? '<br>' . nl2br(e($r['notes'])) : '' ?></p>
          <?php endforeach; ?>
          <?php if ($l['reviews'] === []): ?><p>لا مراجعات على هذا الإصدار بعد.</p><?php endif; ?>
        </td></tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php
}
