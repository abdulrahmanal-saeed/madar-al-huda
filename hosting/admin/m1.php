<?php
declare(strict_types=1);

require_once __DIR__ . '/episode-texts.php';
require_once __DIR__ . '/library-media.php';

// Server switch only. No request parameter or dashboard setting can enable this.
function m1Enabled(): bool
{
    return getenv('MADAR_M1') === '1';
}

// DEC-02: the sole owner has not enabled a second-person publication requirement.
function m1DualReview(): bool
{
    return m1Enabled() && getenv('MADAR_M1_DUAL_REVIEW') === '1';
}

function m1Install(PDO $db): void
{
    if (!m1Enabled()) return;
    episodeTextsTable($db);
    // Connection-local triggers disappear on rollback to the legacy code.
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS m1_epochs (uid INTEGER PRIMARY KEY, generation INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS m1_denials (uid INTEGER, action TEXT, PRIMARY KEY(uid, action));
CREATE TABLE IF NOT EXISTS m1_log (
 id INTEGER PRIMARY KEY, at INTEGER NOT NULL, actor INTEGER NOT NULL, event TEXT NOT NULL,
 trace TEXT NOT NULL, reference TEXT NOT NULL);
CREATE TRIGGER IF NOT EXISTS m1_log_immutable BEFORE UPDATE ON m1_log
 BEGIN SELECT RAISE(ABORT,'M1 audit is append-only'); END;
CREATE TRIGGER IF NOT EXISTS m1_log_retained BEFORE DELETE ON m1_log
 BEGIN SELECT RAISE(ABORT,'M1 audit is append-only'); END;
CREATE TABLE IF NOT EXISTS m1_texts (
 id INTEGER PRIMARY KEY, series TEXT NOT NULL, episode INTEGER NOT NULL,
 ar TEXT NOT NULL, en TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS m1_text_lookup ON m1_texts(series,episode,id);
CREATE TABLE IF NOT EXISTS m1_reviews (
 digest TEXT PRIMARY KEY, reviewer INTEGER NOT NULL, generation INTEGER NOT NULL, expires INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS m1_media_cache (
 file TEXT PRIMARY KEY, bytes INTEGER NOT NULL, sha256 TEXT NOT NULL,
 dev TEXT NOT NULL, ino TEXT NOT NULL, mtime INTEGER NOT NULL, ctime INTEGER NOT NULL,
 validated_at INTEGER NOT NULL);
CREATE TEMP TRIGGER IF NOT EXISTS m1_history_insert AFTER INSERT ON main.episode_texts BEGIN
 INSERT INTO m1_texts(series,episode,ar,en,actor,at)
 VALUES(NEW.series,NEW.episode,NEW.draft_ar,NEW.draft_en,NEW.updated_by,NEW.updated_at);
END;
CREATE TEMP TRIGGER IF NOT EXISTS m1_history_update AFTER UPDATE OF draft_ar,draft_en ON main.episode_texts
 WHEN OLD.draft_ar IS NOT NEW.draft_ar OR OLD.draft_en IS NOT NEW.draft_en BEGIN
 INSERT INTO m1_texts(series,episode,ar,en,actor,at)
 SELECT OLD.series,OLD.episode,OLD.draft_ar,OLD.draft_en,OLD.updated_by,OLD.updated_at
 WHERE NOT EXISTS(SELECT 1 FROM m1_texts WHERE series=OLD.series AND episode=OLD.episode);
 INSERT INTO m1_texts(series,episode,ar,en,actor,at)
 VALUES(NEW.series,NEW.episode,NEW.draft_ar,NEW.draft_en,NEW.updated_by,NEW.updated_at);
END;
SQL);
    m1AttachAudit($db);
}

// Reattach after module migrations too. A new table has no TEMP triggers until
// the current connection installs them, even when other connections are guarded.
function m1AttachAudit(PDO $db): void
{
    // Append the outcome in the same transaction, including paths that redirect early.
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users','app_releases','app_update_policy','agent_keys','academy_publications',
              'academy_media','academy_media_variants','academy_exam_forms','library','episode_texts',
              'tafsir_versions','publish_requests','fiqh_events','hadith_packages','hadith_events',
              'lesson_publications','publications','cloud_jobs','cloud_manifests','cloud_audit',
              'admin_settings','academy_media_gc_runs','academy_media_gc_items','academy_events',
              'tafsir_books','tafsir_edits','tafsir_events','lesson_items','lesson_versions',
              'lesson_reviews','journey_schema','journey_reviews','journey_settings',
              'journey_releases','journey_events','qtj_imports','qtj_unit_heads',
              'm2_workspace_autosaves','m2_workspace_recoveries','m2_workspace_revisions','m2_bulk_jobs','m2_bulk_items',
              'm2_recycle_bin','m2_theme_documents','m2_theme_revisions','m2_theme_imports',
              'm2_rights_clearances','m2_events','m2_legacy_appearance_snapshots','m2_saved_filters'] as $table) {
        if (!in_array($table, $tables, true)) continue;
        foreach (['INSERT','UPDATE','DELETE'] as $verb) {
            // Exclude high-frequency authentication counters and connector usage.
            $operation = match ($table . '.' . $verb) {
                'users.UPDATE' => 'UPDATE OF role,password,disabled,totp_secret',
                'agent_keys.UPDATE' => 'UPDATE OF revoked_at,scope,rate_limit,max_concurrent,allow_large',
                default => $verb,
            };
            $db->exec("CREATE TEMP TRIGGER IF NOT EXISTS m1_{$table}_{$verb} AFTER $operation ON main.$table BEGIN
                INSERT INTO m1_log(at,actor,event,trace,reference)
                VALUES(strftime('%s','now'),m1_actor(),'$table.$verb',m1_trace(),'');
                END");
        }
    }
    if (in_array('academy_media_variants', $tables, true)) {
        $db->exec("CREATE TEMP TRIGGER IF NOT EXISTS m1_variant BEFORE UPDATE OF path,sha256 ON main.academy_media_variants
            WHEN OLD.path<>'' AND (NEW.path IS NOT OLD.path OR NEW.sha256 IS NOT OLD.sha256)
            BEGIN SELECT RAISE(ABORT,'Retained variant requires a new version'); END");
        $db->exec("CREATE TEMP TRIGGER IF NOT EXISTS m1_variant_delete BEFORE DELETE ON main.academy_media_variants
            WHEN OLD.path<>'' BEGIN SELECT RAISE(ABORT,'Unresolved media dependencies'); END");
    }
    if (in_array('academy_media', $tables, true)) {
        $db->exec("CREATE TEMP TRIGGER IF NOT EXISTS m1_slot BEFORE UPDATE OF file,sha256 ON main.academy_media
            WHEN OLD.file IS NOT NULL AND OLD.file<>'' AND (OLD.sha256 IS NULL OR NEW.sha256 IS NOT OLD.sha256)
            BEGIN SELECT RAISE(ABORT,'Unresolved media dependencies'); END");
        $db->exec("CREATE TEMP TRIGGER IF NOT EXISTS m1_media_delete BEFORE DELETE ON main.academy_media
            WHEN OLD.file IS NOT NULL AND OLD.file<>'' BEGIN SELECT RAISE(ABORT,'Unresolved media dependencies'); END");
    }
    if (in_array('users', $tables, true)) {
        $db->exec(<<<'SQL'
CREATE TEMP TRIGGER IF NOT EXISTS m1_credentials AFTER UPDATE OF role,password,disabled,totp_secret ON main.users BEGIN
 INSERT INTO m1_epochs VALUES(NEW.id,1) ON CONFLICT(uid) DO UPDATE SET generation=generation+1;
 INSERT INTO m1_log(at,actor,event,trace,reference)
 VALUES(strftime('%s','now'),m1_actor(),'identity.changed',m1_trace(),NEW.id);
END;
SQL);
    }
}

function m1Trace(): string
{
    static $trace;
    return $_SESSION['m1_trace'] ?? ($trace ??= bin2hex(random_bytes(12)));
}

function m1Boot(PDO $db): void
{
    if (!m1Enabled()) return;
    $db->sqliteCreateFunction('m1_actor', static fn(): int => (int) ($_SESSION['user'] ?? 0), 0);
    $db->sqliteCreateFunction('m1_trace', 'm1Trace', 0);
    m1Install($db);
}

// Offline maintenance writers use a dedicated PDO, not the dashboard session.
// An attempt is mandatory before any mutations. Never record command arguments.
function m1CliWriter(PDO $db, string $operation): void
{
    if (!m1Enabled()) return;
    if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
    m1Boot($db);
    m1Log($db, 0, 'cli.attempt.' . $operation);
}

function m1Log(PDO $db, int $actor, string $event, string $reference = ''): void
{
    if (!preg_match('/^[a-z0-9_.]{1,80}$/D', $event) || !preg_match('/^[0-9a-f]{0,64}$/D', $reference)) {
        throw new InvalidArgumentException('Invalid audit fields');
    }
    $db->prepare('INSERT INTO m1_log(at,actor,event,trace,reference) VALUES(?,?,?,?,?)')
        ->execute([time(), $actor, $event, m1Trace(), $reference]);
}

function m1Epoch(PDO $db, int $uid): int
{
    $q = $db->prepare('SELECT generation FROM m1_epochs WHERE uid=?');
    $q->execute([$uid]);
    return (int) $q->fetchColumn();
}

function m1Identity(PDO $db, int $uid): ?array
{
    $user = userById($db, $uid);
    if (!$user) return null;
    $q = $db->prepare('SELECT action FROM m1_denials WHERE uid=?');
    $q->execute([$uid]);
    $user['denied'] = $q->fetchAll(PDO::FETCH_COLUMN);
    return $user;
}

function m1Session(PDO $db): ?array
{
    $uid = (int) ($_SESSION['user'] ?? 0);
    if (!$uid || ($_SESSION['generation'] ?? null) !== m1Epoch($db, $uid)) return null;
    return m1Identity($db, $uid);
}

// Existing owner-only routes outside ACTION_ROLES. New actions require explicit registration.
const M1_OWNER_ACTIONS = [
    'news_publish', 'news_retry', 'qtj_commit', 'qtj_preview', 'qtj_rollback',
    'jrn_details', 'jrn_import_commit', 'jrn_import_preview', 'jrn_import_rollback',
    'jrn_move', 'jrn_release', 'jrn_revert', 'jrn_review', 'jrn_settings', 'jrn_withdraw',
    'relationship_remediation_batch_close', 'relationship_remediation_batch_commit',
    'relationship_remediation_batch_load', 'relationship_remediation_batch_preview',
    'relationship_remediation_batch_skip', 'relationship_remediation_close',
    'relationship_remediation_commit', 'relationship_remediation_preview',
    'relationship_remediation_rollback', 'relationship_remediation_rollback_preview',
    'pilot_key_create', 'pilot_key_revoke', 'pilot_add_password', 'pilot_audio_settings', 'pilot_audio_delete',
];

function m1Authorize(PDO $db, string $action, string $section): void
{
    $user = m1Session($db);
    if ($action === 'logout' && $user) return;
    if (!$user || !allowedAction($user, $action, $section)) {
        throw new InvalidArgumentException('انتهت الجلسة أو تغيّرت الصلاحيات.');
    }
    if (in_array($action, ['agent_key_create','agent_publish_mode','agent_publish_approve'], true)) {
        throw new InvalidArgumentException('استخدم مسار مراجعة المكتبة. إدارة أسرار الربط خارج اللوحة.');
    }
    $privileged = !in_array($action, ['save','episode_text_save','fiqh_autosave','fiqh_draft_save','cmp_save','scr_start','scr_edit','scr_move','scr_add','scr_save','scr_tabs','scr_undo','dsg_copy','dsg_use','dsg_colours','dsg_theme','dsg_style','dsg_words','dsg_undo','ops_check','ops_drill','ops_deploy_check','ops_error_done','ops_error_open','ops_event_read','ops_event_ack','ops_event_assign','ops_event_resolve','ops_event_reopen','ops_filter_save','ops_filter_delete','ops_inbox_look','scr_redo','dsg_redo','scr_view_save','dsg_view_save','scr_view_delete','dsg_view_delete','book_new','book_save'], true);
    if (!in_array($action, ['logout','totp_enable'], true) &&
        (!$user['totp_secret'] || empty($_SESSION['mfa_at']) ||
        ($privileged && $_SESSION['mfa_at'] < time() - 600))) {
        throw new InvalidArgumentException('فعّل التحقق بخطوتين ثم سجّل الدخول مجددًا. الإجراءات الحساسة تتطلب تحققًا خلال آخر عشر دقائق.');
    }
    m1Log($db, (int) $user['id'], 'attempt.' . $action);
}

function m1Manage(PDO $db, int $uid, string $permission, bool $deny): void
{
    locked($db, static function () use ($db, $uid, $permission, $deny): void {
        m1Authorize($db, 'm1_access', 'users');
        if ($uid === $_SESSION['user'] || !userById($db, $uid)) throw new InvalidArgumentException('حساب غير متاح.');
        if ($permission !== '') {
            if (!isset(ACTION_ROLES[$permission]) || in_array($permission, ['logout','totp_enable'], true)) {
                throw new InvalidArgumentException('صلاحية غير متاحة.');
            }
            $db->prepare($deny ? 'INSERT OR IGNORE INTO m1_denials VALUES(?,?)' :
                'DELETE FROM m1_denials WHERE uid=? AND action=?')->execute([$uid, $permission]);
        }
        $db->prepare('INSERT INTO m1_epochs VALUES(?,1) ON CONFLICT(uid) DO UPDATE SET generation=generation+1')->execute([$uid]);
        m1Log($db, $_SESSION['user'], $permission === '' ? 'revoke' : ($deny ? 'deny.' : 'reset.') . $permission, (string) $uid);
    });
}

function m1Radio(string $url): void
{
    if (!in_array($url, ['', 'https://stream.radiojar.com/8s5u5tpdtwzuv'], true)) {
        throw new InvalidArgumentException('وجهة البث غير معتمدة. اترك الحقل فارغًا لاستخدام البث الافتراضي.');
    }
}

function m1Inventory(): ?array
{
    $file = __DIR__ . '/m1-inventory.php';
    if (!is_file($file)) return null;
    $inventory = require $file;
    foreach (['quran-uthmani.php','tafsir-journey-metadata.php'] as $name) {
        $path = __DIR__ . '/' . $name;
        if (is_link($path) || !is_file($path) ||
            !hash_equals($inventory[$name], (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Packaged source failed integrity verification');
        }
    }
    return $inventory;
}

// On-demand inventory, never a deletion permit. Process one historical publication at a time.
function m1LibraryFiles(array $body): Generator
{
    foreach ($body as $key => $value) {
        if (is_array($value)) {
            yield from m1LibraryFiles($value);
        } elseif ($key === 'file' && is_string($value) && str_starts_with($value, 'Library-')) {
            if (!preg_match('/^Library-[a-f0-9]{32}\\.(mp3|mp4)$/D', $value) ||
                !is_int($body['bytes'] ?? null) || $body['bytes'] < 1) {
                throw new InvalidArgumentException('بيانات ملف المكتبة غير مكتملة.');
            }
            $digest = $body['sha256'] ?? null;
            if ($digest !== null && (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest))) {
                throw new InvalidArgumentException('بصمة ملف المكتبة غير صالحة.');
            }
            yield $value => ['bytes' => $body['bytes'], 'sha256' => $digest];
        }
    }
}

/**
 * The media readers already have, as the live library names it: file => reference.
 *
 * A publication reads every byte of the media it adds or changes. Media that is live and stays the same is answered from the
 * validation cache, which holds only while the file's device, inode, size, mtime and ctime are untouched; any write to it means a
 * full read again. Reading the whole library (gigabytes) on each confirmation outlived the web server's time limit, so nothing
 * could be published at all.
 *
 * @return array<string, array{bytes: int, sha256: ?string}>
 */
function m1LiveMedia(?string $published): array
{
    if (!is_string($published)) return [];
    $live = [];
    try {
        $body = json_decode($published, true, 64, JSON_THROW_ON_ERROR);
        if (is_array($body)) foreach (m1LibraryFiles($body) as $name => $reference) $live[$name] = $reference;
    } catch (Throwable) {
        return [];
    }
    return $live;
}

/** Actual media bytes for a publication candidate, including legacy references without a stored digest. */
function m1MediaFingerprint(string $json, ?PDO $db = null, bool $forceFresh = false, array $live = []): array
{
    $references = [];
    try {
        $body = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($body)) return ['invalid' => true];
        foreach (m1LibraryFiles($body) as $name => $reference) {
            if (!array_key_exists($name, $references)) {
                $actual = null;
                $path = storage() . '/library-media/' . $name;
                $size = !is_link($path) && is_file($path) ? @filesize($path) : false;
                if (is_int($size) && $size > 0 && $db !== null && function_exists('libraryMediaInspect')) {
                    $checked = libraryMediaInspect($db, $name, ['bytes' => $size, 'sha256' => null],
                        $forceFresh && ($live[$name] ?? null) !== $reference, true);
                    if (($checked['ok'] ?? false) && is_string($checked['actual'] ?? null)) $actual = $checked['actual'];
                } elseif (is_int($size) && $size > 0) {
                    $hashed = hash_file('sha256', $path);
                    if (is_string($hashed)) $actual = $hashed;
                }
                $references[$name] = ['actual' => $actual, 'declared' => []];
            }
            $references[$name]['declared'][] = [$reference['bytes'], $reference['sha256']];
        }
        foreach ($references as &$item) sort($item['declared'], SORT_REGULAR);
        unset($item);
        ksort($references);
        return $references;
    } catch (Throwable) {
        return ['invalid' => true];
    }
}

function m1DependencyCounts(PDO $db): array
{
    $counts = ['draft'=>0,'published'=>0,'retained'=>0,'slots'=>0,'variants'=>0];
    $state = library($db);
    foreach (['draft','published'] as $key) {
        if ($state[$key] !== null) {
            $counts[$key] = iterator_count(m1LibraryFiles(json_decode($state[$key], true, 64, JSON_THROW_ON_ERROR)));
        }
    }
    foreach ($db->query('SELECT body FROM publications') as $row) {
        $counts['retained'] += iterator_count(m1LibraryFiles(json_decode($row['body'], true, 64, JSON_THROW_ON_ERROR)));
    }
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('academy_media', $tables, true)) {
        $counts['slots'] = (int) $db->query("SELECT COUNT(*) FROM academy_media WHERE file<>''")->fetchColumn();
    }
    if (in_array('academy_media_variants', $tables, true)) {
        $counts['variants'] = (int) $db->query("SELECT COUNT(*) FROM academy_media_variants WHERE path<>''")->fetchColumn();
    }
    return $counts;
}

function m1ValidateFiles(array $body, ?PDO $db = null, bool $forceFresh = false, array $live = []): void
{
    foreach (m1LibraryFiles($body) as $name => $reference) {
        if ($db !== null && function_exists('libraryMediaInspect')) {
            $checked = libraryMediaInspect($db, $name, $reference,
                $forceFresh && ($live[$name] ?? null) !== $reference, false);
            if (!($checked['ok'] ?? false)) {
                if (($checked['reason'] ?? '') === 'reference') {
                    throw new InvalidArgumentException('بيانات ملف المكتبة غير مكتملة.');
                }
                throw new InvalidArgumentException('ملف مكتبة مفقود أو تغيّر حجمه. لم يتم النشر.');
            }
            if ($reference['sha256'] !== null) {
                $actual = $checked['actual'] ?? null;
                if (!is_string($actual) || !hash_equals($reference['sha256'], $actual)) {
                    throw new InvalidArgumentException('تغيّر محتوى ملف المكتبة. لم يتم النشر.');
                }
            }
            continue;
        }
        $dir = storage() . '/library-media';
        $file = $dir . '/' . $name;
        clearstatcache(true, $file);
        if (is_link($dir) || is_link($file) || !is_file($file) || filesize($file) !== $reference['bytes']) {
            throw new InvalidArgumentException('ملف مكتبة مفقود أو تغيّر حجمه. لم يتم النشر.');
        }
        $actual = hash_file('sha256', $file);
        if (!is_string($actual) ||
            ($reference['sha256'] !== null && !hash_equals($reference['sha256'], $actual))) {
            throw new InvalidArgumentException('تغيّر محتوى ملف المكتبة. لم يتم النشر.');
        }
    }
}

/**
 * Refuses settings and section kinds this version has no editor for.
 *
 * [$live] is what readers already have: a built-in section the dashboard has since retired (the old lessons book) stays in a saved order
 * until that order is next edited. Carrying the very same entry forward changes nothing, so it does not stop a publication; the same
 * entry added or altered is still refused.
 */
function m1CheckPayload(array $body, ?array $live = null): void
{
    $liveSections = is_array($live['appearance']['sections'] ?? null) ? $live['appearance']['sections'] : [];
    foreach (['app'=>['features','announcement','radio_url','prayer_verses','ramadan','promo','widget_content'],
              'appearance'=>['theme','palettes','sections']] as $key=>$fields) {
        if (isset($body[$key]) && (!is_array($body[$key]) || array_diff(array_keys($body[$key]), $fields))) {
            throw new InvalidArgumentException('إعداد غير مدعوم في هذه النسخة.');
        }
    }
    $radio = $body['app']['radio_url'] ?? '';
    if (!is_string($radio)) throw new InvalidArgumentException('رابط البث غير صالح.');
    m1Radio($radio);
    $sections = $body['appearance']['sections'] ?? [];
    if (!is_array($sections)) throw new InvalidArgumentException('قائمة غير صالحة.');
    foreach ($sections as $section) {
        if (!in_array($section['kind'] ?? null, ['builtin','links'], true) ||
            ($section['kind'] === 'builtin' && !isset(BUILTIN_SECTIONS[$section['id'] ?? '']) && !in_array($section, $liveSections, true))) {
            throw new InvalidArgumentException('نوع القسم غير مدعوم.');
        }
    }
    // These namespaces have no writable adapter in the legacy client.
    foreach (['quran','mushaf','launcher','android','splash','renderer','script','executable','native',
              'play','location','bookmarks','statistics','learner','password','credentials'] as $key) {
        if (array_key_exists($key, $body)) throw new InvalidArgumentException('حقل محمي.');
    }
}

// Include both the published base and the ordered bilingual transcript revisions.
function m1Digest(PDO $db, array $state, bool $forceFreshMedia = false): string
{
    $live = $forceFreshMedia ? m1LiveMedia($state['published']) : [];
    $hash = hash_init('sha256');
    hash_update($hash, serialize(['library-v2', (int) $state['revision'], $state['draft'], $state['published'],
        m1MediaFingerprint(is_string($state['draft']) ? $state['draft'] : '', $db, $forceFreshMedia, $live),
        m1MediaFingerprint(is_string($state['published']) ? $state['published'] : '', $db, $forceFreshMedia, $live)]));
    $rows = $db->query('SELECT series,episode,draft_ar,draft_en,published_ar,published_en,
        (SELECT max(id) FROM m1_texts h WHERE h.series=t.series AND h.episode=t.episode)
        FROM episode_texts t ORDER BY series,episode');
    while ($row = $rows->fetch(PDO::FETCH_NUM)) hash_update($hash, serialize($row));
    return hash_final($hash);
}

function m1Review(PDO $db, string $section, string $digest, bool $publish): void
{
    // Caller owns BEGIN IMMEDIATE. Approval consumption rolls back on any publication failure.
    m1Authorize($db, $publish ? 'publish' : 'm1_review', $section);
    $uid = $_SESSION['user'];
    $state = library($db);
    if (!hash_equals(m1Digest($db, $state, true), $digest)) throw new InvalidArgumentException('تغيّرت النسخة. راجعها مجددًا.');
    $body = json_decode($state['draft'], true, 64, JSON_THROW_ON_ERROR);
    m1CheckPayload($body, is_string($state['published']) ? json_decode($state['published'], true, 64, JSON_THROW_ON_ERROR) : null);
    m1ValidateFiles($body, $db, true, m1LiveMedia($state['published']));
    if (m1Inventory() === null && (PHP_SAPI !== 'cli' || $db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'] !== '')) {
        throw new RuntimeException('Build inventory unavailable');
    }
    if (!$publish && !m1DualReview()) throw new InvalidArgumentException('المراجعة الثنائية غير مفعّلة.');
    if (!$publish) {
        $db->prepare('INSERT OR REPLACE INTO m1_reviews VALUES(?,?,?,?)')
            ->execute([$digest, $uid, m1Epoch($db, $uid), time()+86400]);
        m1Log($db, $uid, 'library.review', $digest);
        return;
    }
    if (m1DualReview()) {
        $q = $db->prepare('SELECT * FROM m1_reviews WHERE digest=? AND expires>?');
        $q->execute([$digest, time()]);
        $review = $q->fetch(PDO::FETCH_ASSOC);
        $other = (int) ($review['reviewer'] ?? 0);
        if (!$review || $uid === $other || !($reviewer = m1Identity($db, $other)) ||
            !allowedAction($reviewer, 'm1_review', $section) || (int) $review['generation'] !== m1Epoch($db, $other)) {
            throw new InvalidArgumentException('يلزم اعتماد النسخة الحالية من حساب آخر مخوّل قبل النشر.');
        }
    }
    $db->prepare('DELETE FROM m1_reviews WHERE digest=?')->execute([$digest]);
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='publish_requests'")->fetchColumn()) {
        $db->exec("UPDATE publish_requests SET status='superseded' WHERE status='pending'");
    }
    m1Log($db, $uid, 'library.publish', $digest);
}

function m1RestoreText(PDO $db, string $series, int $episode, int $id, int $expected): void
{
    locked($db, static function () use ($db, $series, $episode, $id, $expected): void {
        m1Authorize($db, 'm1_text_restore', 'episode_texts');
        $q = $db->prepare('SELECT ar,en FROM m1_texts WHERE id=? AND series=? AND episode=?
            AND CAST(? AS INTEGER)=(SELECT max(id) FROM m1_texts WHERE series=? AND episode=?)');
        $q->execute([$id,$series,$episode,$expected,$series,$episode]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new InvalidArgumentException('تغيّر سجل الحلقة أو النسخة غير متاحة.');
        episodeTextSave($db, $series, $episode, $row['ar'], $row['en'], 'user:' . $_SESSION['user']);
        m1Log($db, $_SESSION['user'], 'transcript.restore', (string) $id);
    });
}
