<?php
declare(strict_types=1);

/*
 * M6-07 (REQ-066, REQ-067): support tickets and privacy requests, over the reports of reports.php.
 *
 * A report keeps its row in `reports`; its ticket (reference, state, priority, who has it) and everything that happened to it are kept
 * beside it. A problem is not a report: several reports can belong to one problem, and be taken out of it again, with nothing of the
 * report changed. The sender follows a ticket with its number and a secret code, without an account, and sees the state and the
 * replies meant for them; supportPublic() is the only function that builds what they see, and it lists every field by name.
 *
 * Nothing here deletes an account. The owner does that in Firebase; the dashboard keeps the steps and a proof without personal data.
 */

const SUPPORT_STATUS = ['new' => ['جديد', 'New'], 'checking' => ['قيد الفحص', 'Being checked'], 'waiting' => ['بانتظار المستخدم', 'Waiting for the sender'], 'solved' => ['تم الحل', 'Solved'], 'closed' => ['مقفول', 'Closed']];
const SUPPORT_OPEN = ['new', 'checking', 'waiting'];
const SUPPORT_PRIORITY = ['urgent' => ['عاجل', 'Urgent'], 'high' => ['مرتفع', 'High'], 'normal' => ['عادي', 'Normal'], 'low' => ['منخفض', 'Low']];
const SUPPORT_CATEGORY = [
    'content' => ['خطأ في محتوى', 'An error in the content'], 'audio' => ['الصوت والتحميل', 'Audio and downloads'], 'prayer' => ['المواقيت والقبلة', 'Prayer times and qibla'],
    'notifications' => ['الإشعارات والتذكيرات', 'Notifications and reminders'], 'academy' => ['الأكاديمية', 'Academy'], 'library' => ['المكتبة والبحث', 'Library and search'],
    'account' => ['الحساب والمزامنة', 'Account and sync'], 'design' => ['الشكل والقراءة', 'Look and reading'], 'speed' => ['بطء أو توقف', 'Slow or stops'], 'other' => ['أخرى', 'Other'],
];
const SUPPORT_DECISION = ['fixed' => ['أُصلح أو أُضيف', 'Fixed or added'], 'answered' => ['أُجيب عنه', 'Answered'], 'planned' => ['سيُنفّذ لاحقًا', 'Planned'], 'unclear' => ['لم نتمكن من تكراره', 'Could not be repeated'], 'no' => ['لن يُنفّذ', 'Will not be done']];
const SUPPORT_TEXT = 1500;
/** DEC-06, decided by the owner on 2026-12-23: days after a ticket is closed. */
const SUPPORT_KEEP_PRIVATE = 90;
const SUPPORT_KEEP_TEXT = 365;
/** Wrong numbers or codes from one address in an hour, before every answer from it is "later". */
const SUPPORT_TRIES = 10;
const PRIVACY_KINDS = ['account deletion' => ['حذف الحساب والبيانات', 'Delete the account and its data'], 'data deletion' => ['حذف بيانات محددة', 'Delete specific data'], 'privacy inquiry' => ['استفسار أو تصحيح', 'A question or a correction']];
/** What deleting an account touches, in the order it is done. `by` says who does it. */
const PRIVACY_STEPS = [
    'account' => ['حساب الدخول في Firebase', 'The sign-in account in Firebase'],
    'progress' => ['تقدّم المستخدم المحفوظ في الحساب', 'Progress kept in the account'],
    'reports' => ['بلاغاته وصورها في لوحة التحكم', 'Their reports and pictures in the dashboard'],
    'backups' => ['النسخ الاحتياطية', 'Backup copies'],
];
const PRIVACY_CODES = 3;
const PRIVACY_CODE_LIFE = 86400;

function supportEnabled(): bool { return getenv('MADAR_M6') === '1'; }

function supportTables(PDO $db): void
{
    reportsTable($db);
    $db->exec("CREATE TABLE IF NOT EXISTS support_tickets(report INTEGER PRIMARY KEY, made INTEGER NOT NULL, ref TEXT NOT NULL UNIQUE, code TEXT NOT NULL DEFAULT '', status TEXT NOT NULL, priority TEXT NOT NULL DEFAULT 'normal', category TEXT NOT NULL DEFAULT '', owner INTEGER, issue INTEGER, decision TEXT NOT NULL DEFAULT '', draft TEXT NOT NULL DEFAULT '', private INTEGER NOT NULL DEFAULT 0, reopened INTEGER NOT NULL DEFAULT 0, revision INTEGER NOT NULL DEFAULT 1, updated_at INTEGER NOT NULL, closed_at INTEGER)");
    $db->exec('CREATE INDEX IF NOT EXISTS support_by_issue ON support_tickets(issue)');
    $db->exec("CREATE TABLE IF NOT EXISTS support_issues(id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, kind TEXT NOT NULL, first_report INTEGER, created_at INTEGER NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS support_events(id INTEGER PRIMARY KEY AUTOINCREMENT, report INTEGER NOT NULL, at INTEGER NOT NULL, actor TEXT NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '', shown INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS support_events_by_report ON support_events(report, id)');
    $db->exec('CREATE TABLE IF NOT EXISTS support_tries(sender TEXT NOT NULL, at INTEGER NOT NULL)');
    $db->exec("CREATE TABLE IF NOT EXISTS privacy_cases(report INTEGER PRIMARY KEY, kind TEXT NOT NULL, code TEXT NOT NULL DEFAULT '', code_at INTEGER, codes INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0, verified_at INTEGER, verified_how TEXT NOT NULL DEFAULT '', steps TEXT NOT NULL DEFAULT '{}', finished_at INTEGER, proof TEXT NOT NULL DEFAULT '')");
    // SQLite gives a deleted report's id to the next one. A ticket whose report is gone, or is another one, must not follow the new report.
    foreach ($db->query('SELECT t.report FROM support_tickets t LEFT JOIN reports r ON r.id = t.report WHERE r.id IS NULL OR r.at <> t.made')->fetchAll(PDO::FETCH_COLUMN) as $id) supportForget($db, (int) $id);
    // Reports from before M6 become tickets in place. Nobody has their code, so nobody can follow them; what was done stays closed.
    $old = $db->query('SELECT id, at, done, message FROM reports WHERE id NOT IN (SELECT report FROM support_tickets)')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($old as $r) supportOpen($db, (int) $r['id'], (string) $r['message'], false, (int) $r['done'] === 1 ? 'closed' : 'new', (int) $r['at']);
}

/** Letters and digits that are not mistaken for each other when read aloud or copied by hand. */
function supportRandom(int $length): string
{
    $set = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
    for ($out = '', $i = 0; $i < $length; $i++) $out .= $set[random_int(0, strlen($set) - 1)];
    return $out;
}

function supportTidy(mixed $typed): string { return is_string($typed) && strlen($typed) <= 64 ? strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $typed)) : ''; }

/** MD-7K3Q-9FXW: easier to read out than ten letters in a row. */
function supportRef(string $ref): string { return substr($ref, 0, 2) . '-' . substr($ref, 2, 4) . '-' . substr($ref, 6); }

function supportHash(string $what, string $code): string { return hash('sha256', $what . '|' . $code); }

/** Gives a stored report its ticket. Returns the number and the code; the code is not kept and is never shown again. */
function supportOpen(PDO $db, int $report, string $message, bool $withCode, string $status = 'new', ?int $at = null): array
{
    $at ??= time();
    $code = $withCode ? supportRandom(12) : '';
    do { $ref = 'MD' . supportRandom(8); $q = $db->prepare('SELECT 1 FROM support_tickets WHERE ref = ?'); $q->execute([$ref]); } while ($q->fetchColumn() !== false);
    $kind = supportPrivacyKind($message);
    $db->prepare('INSERT INTO support_tickets(report, made, ref, code, status, private, updated_at, closed_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$report, $at, $ref, $code === '' ? '' : supportHash($ref, $code), $status, $kind === null ? 0 : 1, $at, $status === 'closed' ? time() : null]);
    if ($kind !== null) $db->prepare('INSERT INTO privacy_cases(report, kind) VALUES(?, ?)')->execute([$report, $kind]);
    supportLog($db, $report, '', 'opened', '', true, $at);
    return ['ref' => $ref, 'code' => $code];
}

/** The request form of the privacy page writes its kind at the start of the message, in a form that page already sends. */
function supportPrivacyKind(string $message): ?string
{
    return preg_match('/^\[Privacy request: ([a-z ]{1,40})\]/', $message, $m) === 1 && isset(PRIVACY_KINDS[$m[1]]) ? $m[1] : null;
}

function supportLog(PDO $db, int $report, string $actor, string $kind, string $detail = '', bool $shown = false, ?int $at = null): void
{
    $db->prepare('INSERT INTO support_events(report, at, actor, kind, detail, shown) VALUES(?, ?, ?, ?, ?, ?)')->execute([$report, $at ?? time(), $actor, $kind, $detail, $shown ? 1 : 0]);
}

/** @return array the report and its ticket in one row */
function supportTicket(PDO $db, string $ref): array
{
    $q = $db->prepare('SELECT r.id, r.at, r.kind, r.message, r.contact, r.app, t.*, i.title AS issue_title, EXISTS(SELECT 1 FROM report_images WHERE report = r.id) AS has_image FROM support_tickets t JOIN reports r ON r.id = t.report LEFT JOIN support_issues i ON i.id = t.issue WHERE t.ref = ?');
    $q->execute([supportTidy($ref)]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('هذا البلاغ غير موجود.', 'This report was not found.'));
}

function supportEvents(PDO $db, int $report): array
{
    $q = $db->prepare('SELECT * FROM support_events WHERE report = ? ORDER BY id');
    $q->execute([$report]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

// ---- What the sender sees ---------------------------------------------------------------------------------------------------------------------

/** All that leaves the dashboard about a ticket. [$draft] adds an unsent reply, for the owner's preview only. */
function supportPublic(PDO $db, array $ticket, string $draft = ''): array
{
    $lines = [];
    foreach (supportEvents($db, (int) $ticket['report']) as $e) {
        if ((int) $e['shown'] !== 1) continue;
        $line = ['at' => (int) $e['at'], 'kind' => $e['kind']];
        if ($e['kind'] === 'status') $line += ['status' => $e['detail']];
        elseif (in_array($e['kind'], ['reply', 'answer'], true)) $line += ['text' => $e['detail']];
        elseif (!in_array($e['kind'], ['opened', 'finished'], true)) continue;
        $lines[] = $line;
    }
    if ($draft !== '') $lines[] = ['at' => time(), 'kind' => 'reply', 'text' => $draft];
    $case = (int) $ticket['private'] === 1 ? privacyCase($db, (int) $ticket['report']) : null;
    return ['ref' => $ticket['ref'], 'status' => $ticket['status'], 'privacy' => $case !== null,
        'verify' => $case !== null && $case['verified_at'] === null && $case['code'] !== '' && $case['finished_at'] === null,
        'answer' => $ticket['status'] === 'waiting', 'lines' => $lines];
}

/**
 * POST ?ticket=1 with JSON {ref, code} and, when the ticket waits for its sender, {answer} or {verify}.
 * A wrong number and a wrong code get the same reply. Returns the status and the body.
 */
function supportFollow(PDO $db, array $data, string $sender, ?int $now = null): array
{
    $now ??= time();
    $none = [404, ['ok' => false, 'error' => 'not_found']];
    $db->prepare('DELETE FROM support_tries WHERE at < ?')->execute([$now - 3600]);
    $q = $db->prepare('SELECT COUNT(*) FROM support_tries WHERE sender = ?');
    $q->execute([$sender]);
    if ((int) $q->fetchColumn() >= SUPPORT_TRIES) return [429, ['ok' => false, 'error' => 'later']];
    $ref = supportTidy($data['ref'] ?? null);
    $code = supportTidy($data['code'] ?? null);
    $q = $db->prepare('SELECT code FROM support_tickets WHERE ref = ?');
    $q->execute([$ref]);
    $kept = (string) $q->fetchColumn();
    if (!hash_equals($kept === '' ? supportHash('none', 'none') : $kept, supportHash($ref, $code)) || $kept === '') {
        $db->prepare('INSERT INTO support_tries(sender, at) VALUES(?, ?)')->execute([$sender, $now]);
        return $none;
    }
    $ticket = supportTicket($db, $ref);
    $report = (int) $ticket['report'];
    if (isset($data['answer'])) {
        $text = supportText($data['answer'], SUPPORT_TEXT);
        if ($ticket['status'] !== 'waiting' || mb_strlen($text) < 2) return [422, ['ok' => false, 'error' => 'not_waiting']];
        supportLog($db, $report, '', 'answer', $text, true, $now);
        supportSet($db, $ticket, 'checking', '', $now);
    } elseif (isset($data['verify'])) {
        if (!privacyVerify($db, $report, supportTidy($data['verify']), $now)) return [422, ['ok' => false, 'error' => 'code']];
    }
    return [200, ['ok' => true, 'ticket' => ['ref' => supportRef($ref)] + supportPublic($db, supportTicket($db, $ref))]];
}

function serveSupport(PDO $db): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $status = 405; $body = ['ok' => false, 'error' => 'post'];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $raw = (string) file_get_contents('php://input', false, null, 0, 16385);
        $data = strlen($raw) > 16384 ? null : json_decode($raw, true);
        [$status, $body] = [400, ['ok' => false, 'error' => 'bad']];
        if (is_array($data)) {
            supportTables($db);
            try { [$status, $body] = locked($db, static fn (): array => supportFollow($db, $data, reportSender())); }
            catch (InvalidArgumentException) { [$status, $body] = [422, ['ok' => false, 'error' => 'long']]; }
        }
    } else header('Allow: POST');
    http_response_code($status);
    echo encode($body);
    exit;
}

/** Plain text on its way in: no control characters but new lines, and not longer than [$max]. */
function supportText(mixed $text, int $max): string
{
    $text = is_string($text) ? trim((string) preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $text))) : '';
    if (mb_strlen($text) > $max) throw new InvalidArgumentException(m2L('النص أطول من المسموح: ', 'The text is longer than allowed: ') . $max);
    return $text;
}

// ---- What the owner does ----------------------------------------------------------------------------------------------------------------------

function supportActor(array $user): string
{
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException(m2L('هذه الصفحة خارج صلاحيتك.', 'This page is outside your permission.'));
    return (string) $user['username'];
}

function supportSet(PDO $db, array $ticket, string $status, string $actor, ?int $now = null): void
{
    $now ??= time();
    $was = $ticket['status'];
    $open = in_array($status, SUPPORT_OPEN, true);
    $again = $open && !in_array($was, SUPPORT_OPEN, true);
    $db->prepare('UPDATE support_tickets SET status = ?, updated_at = ?, revision = revision + 1, closed_at = CASE WHEN ? THEN NULL WHEN closed_at IS NULL THEN ? ELSE closed_at END, reopened = reopened + ?, decision = CASE WHEN ? THEN \'\' ELSE decision END WHERE report = ?')
        ->execute([$status, $now, $open ? 1 : 0, $now, $again ? 1 : 0, $again ? 1 : 0, $ticket['report']]);
    // The screen of before M6 reads this column, so turning M6 off shows the same reports as done.
    $db->prepare('UPDATE reports SET done = ? WHERE id = ?')->execute([$open ? 0 : 1, $ticket['report']]);
    if ($was !== $status) supportLog($db, (int) $ticket['report'], $actor, 'status', $status, true, $now);
}

/** Checks the owner, that nobody changed the ticket since the page was drawn, and runs [$work] with the row. */
function supportChange(PDO $db, array $user, string $ref, int $revision, callable $work): mixed
{
    $actor = supportActor($user);
    return locked($db, static function () use ($db, $ref, $revision, $work, $actor): mixed {
        $ticket = supportTicket($db, $ref);
        if ((int) $ticket['revision'] !== $revision) throw new InvalidArgumentException(m2L('تغيّر هذا البلاغ من نافذة أخرى. راجع حالته الآن ثم أعد المحاولة.', 'This report was changed in another window. Look at it as it is now, then try again.'));
        $out = $work($ticket, $actor);
        $db->prepare('UPDATE support_tickets SET revision = ?, updated_at = ? WHERE report = ?')->execute([$revision + 1, time(), $ticket['report']]);
        return $out;
    });
}

/** Category, priority, who has it, state and, for a finished one, the decision. */
function supportSave(PDO $db, array $user, string $ref, int $revision, array $in): void
{
    supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $in): void {
        [$status, $priority, $category, $decision] = [(string) ($in['status'] ?? ''), (string) ($in['priority'] ?? ''), (string) ($in['category'] ?? ''), (string) ($in['decision'] ?? '')];
        if (!isset(SUPPORT_STATUS[$status], SUPPORT_PRIORITY[$priority]) || ($category !== '' && !isset(SUPPORT_CATEGORY[$category])) || ($decision !== '' && !isset(SUPPORT_DECISION[$decision]))) throw new InvalidArgumentException(m2L('اختر من القوائم.', 'Choose from the lists.'));
        if (in_array($status, SUPPORT_OPEN, true)) $decision = '';
        elseif ($decision === '' && (int) $t['private'] === 0) throw new InvalidArgumentException(m2L('اختر ما الذي تقرر قبل إنهاء البلاغ.', 'Choose what was decided before finishing the report.'));
        if ((int) $t['private'] === 1 && !in_array($status, SUPPORT_OPEN, true) && privacyCase($db, (int) $t['report'])['finished_at'] === null && ($in['refuse'] ?? '') !== '1') throw new InvalidArgumentException(m2L('طلب الخصوصية ينتهي من خطواته، أو بتأكيد أنه لن يُنفّذ.', 'A privacy request ends through its steps, or by confirming that it will not be carried out.'));
        $owner = (int) ($in['owner'] ?? 0);
        $q = $db->prepare("SELECT username FROM users WHERE id = ? AND disabled = 0 AND role = 'owner'");
        $q->execute([$owner]);
        $name = $q->fetchColumn();
        if ($owner !== 0 && $name === false) throw new InvalidArgumentException(m2L('المسؤول من حسابات المالك المفعّلة.', 'The person must be an enabled owner account.'));
        foreach (['priority' => $priority, 'category' => $category] as $field => $value) if ($t[$field] !== $value) supportLog($db, (int) $t['report'], $actor, $field, $value);
        if ((int) $t['owner'] !== $owner) supportLog($db, (int) $t['report'], $actor, 'owner', (string) $name);
        if ($t['status'] !== $status) supportSet($db, $t, $status, $actor);
        if ($t['decision'] !== $decision && $decision !== '') supportLog($db, (int) $t['report'], $actor, 'decision', $decision);
        $db->prepare('UPDATE support_tickets SET priority = ?, category = ?, owner = ?, decision = ? WHERE report = ?')->execute([$priority, $category, $owner ?: null, $decision, $t['report']]);
    });
}

function supportNote(PDO $db, array $user, string $ref, int $revision, string $text): void
{
    supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $text): void {
        $text = supportText($text, SUPPORT_TEXT);
        if ($text === '') throw new InvalidArgumentException(m2L('اكتب الملاحظة.', 'Write the note.'));
        supportLog($db, (int) $t['report'], $actor, 'note', $text);
    });
}

/** A reply is saved first and sent only as it was shown: what goes to the sender is what the preview's fingerprint covers. */
function supportDraft(PDO $db, array $user, string $ref, int $revision, string $text): void
{
    supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $text): void {
        if ($t['code'] === '') throw new InvalidArgumentException(m2L('هذا البلاغ من غير رقم متابعة، فلن يرى صاحبه ردًّا هنا.', 'This report has no follow-up code, so its sender would not see a reply here.'));
        $db->prepare('UPDATE support_tickets SET draft = ? WHERE report = ?')->execute([supportText($text, SUPPORT_TEXT), $t['report']]);
    });
}

function supportSend(PDO $db, array $user, string $ref, int $revision, string $seen, bool $wait): void
{
    supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $seen, $wait): void {
        if ($t['draft'] === '' || !hash_equals(hash('sha256', $t['draft']), $seen)) throw new InvalidArgumentException(m2L('الرد تغيّر بعد المعاينة. راجعه ثم أرسله.', 'The reply changed after the preview. Look at it, then send it.'));
        supportLog($db, (int) $t['report'], $actor, 'reply', $t['draft'], true);
        $db->prepare("UPDATE support_tickets SET draft = '' WHERE report = ?")->execute([$t['report']]);
        if ($wait) supportSet($db, $t, 'waiting', $actor);
    });
}

// ---- One problem, several reports ----------------------------------------------------------------------------------------------------------------

/** Puts a report under a problem: an existing one, or a new one with [$title] that starts from this report. */
function supportLink(PDO $db, array $user, string $ref, int $revision, int $issue, string $title = ''): int
{
    return supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $issue, $title): int {
        if ((int) $t['private'] === 1) throw new InvalidArgumentException(m2L('طلبات الخصوصية لا تُربط بمشكلة.', 'Privacy requests are not linked to a problem.'));
        if ($issue === 0) {
            $title = supportText(str_replace("\n", ' ', $title), 120);
            if (mb_strlen($title) < 3) throw new InvalidArgumentException(m2L('اكتب اسمًا للمشكلة من عندك، من غير بيانات صاحب البلاغ.', 'Write a name for the problem in your own words, without the sender’s details.'));
            $db->prepare('INSERT INTO support_issues(title, kind, first_report, created_at) VALUES(?, ?, ?, ?)')->execute([$title, $t['kind'], $t['report'], time()]);
            $issue = (int) $db->lastInsertId();
        }
        $q = $db->prepare('SELECT * FROM support_issues WHERE id = ?');
        $q->execute([$issue]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('هذه المشكلة غير موجودة.', 'This problem was not found.'));
        if ($row['kind'] !== $t['kind']) throw new InvalidArgumentException(m2L('البلاغ والاقتراح لا يجتمعان تحت عنوان واحد.', 'A problem and a suggestion are not kept under one title.'));
        $db->prepare('UPDATE support_tickets SET issue = ? WHERE report = ?')->execute([$issue, $t['report']]);
        supportLog($db, (int) $t['report'], $actor, 'linked', $row['title']);
        return $issue;
    });
}

function supportUnlink(PDO $db, array $user, string $ref, int $revision): void
{
    supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db): void {
        if ($t['issue'] === null) throw new InvalidArgumentException(m2L('هذا البلاغ غير مربوط.', 'This report is not linked.'));
        $db->prepare('UPDATE support_tickets SET issue = NULL WHERE report = ?')->execute([$t['report']]);
        supportLog($db, (int) $t['report'], $actor, 'unlinked', (string) $t['issue_title']);
    });
}

/** Problems of one kind with how many reports each has. The title is the owner's; nothing a sender wrote is in it. */
function supportIssues(PDO $db, string $kind = ''): array
{
    $q = $db->prepare("SELECT i.*, COUNT(t.report) AS reports, SUM(t.status IN ('new','checking','waiting')) AS open FROM support_issues i LEFT JOIN support_tickets t ON t.issue = i.id WHERE :kind = '' OR i.kind = :kind GROUP BY i.id ORDER BY reports DESC, i.id DESC");
    $q->execute(['kind' => $kind]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function supportFilter(array $f): array
{
    $where = ['t.private = ' . (($f['private'] ?? false) ? 1 : 0)]; $args = [];
    foreach (['status' => SUPPORT_STATUS, 'priority' => SUPPORT_PRIORITY, 'category' => SUPPORT_CATEGORY] as $k => $known) if (isset($known[$f[$k] ?? ''])) { $where[] = "t.$k = ?"; $args[] = $f[$k]; }
    if (($f['status'] ?? '') === 'open') $where[] = "t.status IN ('new','checking','waiting')";
    if (($f['category'] ?? '') === 'none') $where[] = "t.category = ''";
    if (isset(REPORT_KINDS[$f['kind'] ?? ''])) { $where[] = 'r.kind = ?'; $args[] = $f['kind']; }
    if ((int) ($f['issue'] ?? 0) > 0) { $where[] = 't.issue = ?'; $args[] = (int) $f['issue']; }
    if ((int) ($f['owner'] ?? 0) > 0) { $where[] = 't.owner = ?'; $args[] = (int) $f['owner']; }
    if ((int) ($f['days'] ?? 0) > 0) { $where[] = 'r.at >= ?'; $args[] = ($f['now'] ?? time()) - (int) $f['days'] * 86400; }
    $find = trim((string) ($f['find'] ?? ''));
    if ($find !== '') {
        $like = '%' . strtr(mb_substr($find, 0, 100), ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $where[] = "(r.message LIKE ? ESCAPE '\\' OR r.contact LIKE ? ESCAPE '\\' OR t.ref = ?)";
        array_push($args, $like, $like, supportTidy($find));
    }
    return [implode(' AND ', $where), $args];
}

function supportList(PDO $db, array $f, int $limit = 100): array
{
    [$where, $args] = supportFilter($f);
    $q = $db->prepare("SELECT r.id, r.at, r.kind, r.message, r.contact, r.app, t.*, i.title AS issue_title, EXISTS(SELECT 1 FROM report_images WHERE report = r.id) AS has_image FROM support_tickets t JOIN reports r ON r.id = t.report LEFT JOIN support_issues i ON i.id = t.issue WHERE $where ORDER BY CASE WHEN t.status IN ('new','checking','waiting') THEN 0 ELSE 1 END, CASE t.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END, r.id DESC LIMIT $limit");
    $q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Numbers from the tickets alone. A report under no problem counts as a problem of its own. */
function supportNumbers(PDO $db, array $f): array
{
    [$where, $args] = supportFilter(['private' => false, 'find' => ''] + $f);
    $from = "FROM support_tickets t JOIN reports r ON r.id = t.report LEFT JOIN support_issues i ON i.id = t.issue WHERE $where";
    $all = static function (string $sql) use ($db, $args): array { $q = $db->prepare($sql); $q->execute($args); return $q->fetchAll(PDO::FETCH_ASSOC); };
    $one = "COUNT(*) AS reports, COUNT(DISTINCT COALESCE('i' || t.issue, 'r' || t.report)) AS problems";
    $out = ['total' => $all("SELECT $one $from")[0]];
    foreach (['kind' => 'r.kind', 'category' => 't.category', 'status' => 't.status'] as $name => $column) $out[$name] = $all("SELECT $column AS name, $one $from GROUP BY $column ORDER BY reports DESC");
    $out['top'] = $all("SELECT i.id, i.title, r.kind, COUNT(*) AS reports, SUM(t.status IN ('new','checking','waiting')) AS open $from AND t.issue IS NOT NULL GROUP BY i.id ORDER BY reports DESC, i.id LIMIT 20");
    return $out;
}

/** Removes a report with its picture, its ticket and all that was written about it. */
function supportErase(PDO $db, int $report): void
{
    $db->prepare('DELETE FROM report_images WHERE report = ?')->execute([$report]);
    $db->prepare('DELETE FROM reports WHERE id = ?')->execute([$report]);
    supportForget($db, $report);
}

/** Removes the ticket alone, and a problem that no report is left under. */
function supportForget(PDO $db, int $report): void
{
    foreach (['support_events', 'privacy_cases', 'support_tickets'] as $table) $db->prepare("DELETE FROM $table WHERE report = ?")->execute([$report]);
    $db->exec('DELETE FROM support_issues WHERE id NOT IN (SELECT issue FROM support_tickets WHERE issue IS NOT NULL)');
}

// ---- Privacy requests ------------------------------------------------------------------------------------------------------------------------------

function privacyCase(PDO $db, int $report): array
{
    $q = $db->prepare('SELECT * FROM privacy_cases WHERE report = ?');
    $q->execute([$report]);
    $case = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('طلب الخصوصية غير موجود.', 'The privacy request was not found.'));
    $steps = json_decode($case['steps'], true) ?: [];
    $case['list'] = [];
    foreach ($case['kind'] === 'account deletion' ? array_keys(PRIVACY_STEPS) : ($case['kind'] === 'data deletion' ? ['reports', 'backups'] : []) as $step) $case['list'][$step] = ($steps[$step] ?? []) + ['state' => 'todo', 'at' => null, 'note' => '', 'count' => null];
    return $case;
}

/**
 * Sends a code to the account's own address: whoever can read it is its owner. The owner of the dashboard asks for it, never a visitor,
 * and the visitor is not told whether an account exists. [$mail] is what sends; it answers whether the message was handed over.
 */
function privacySendCode(PDO $db, array $user, string $ref, int $revision, string $email, ?callable $mail = null, ?int $now = null): bool
{
    $now ??= time();
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new InvalidArgumentException(m2L('اكتب بريد الحساب.', 'Write the account’s e-mail.'));
    $code = supportRandom(8);
    $report = supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $code, $now): int {
        $case = privacyCase($db, (int) $t['report']);
        if ($case['finished_at'] !== null || $case['verified_at'] !== null) throw new InvalidArgumentException(m2L('الملكية ثبتت بالفعل.', 'Ownership is already confirmed.'));
        if ((int) $case['codes'] >= PRIVACY_CODES) throw new InvalidArgumentException(m2L('أُرسل الرمز ثلاث مرات. تأكد من الملكية بطريقة أخرى.', 'The code was sent three times. Confirm ownership another way.'));
        $db->prepare('UPDATE privacy_cases SET code = ?, code_at = ?, codes = codes + 1, tries = 0 WHERE report = ?')->execute([supportHash('verify' . $t['report'], $code), $now, $t['report']]);
        return (int) $t['report'];
    });
    $sent = ($mail ?? privacyMail(...))($email, $code);
    supportLog($db, $report, (string) $user['username'], $sent ? 'code_sent' : 'code_failed', '', false, $now);
    if (!$sent) $db->prepare("UPDATE privacy_cases SET code = '', codes = codes - 1 WHERE report = ?")->execute([$report]);
    return $sent;
}

function privacyMail(string $to, string $code): bool
{
    if (!function_exists('mail')) return false;
    $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    $body = "وصلنا طلب يخص بياناتك في مدار الهدى. لتأكيد أن هذا البريد لك، اكتب هذا الرمز في صفحة متابعة الطلب خلال 24 ساعة:\n\n$code\n\nإن لم تطلب ذلك فتجاهل هذه الرسالة، ولن يُحذف شيء.\n\n--\n\nWe received a request about your data in Madar Al-Huda. To confirm that this address is yours, enter this code on the follow-up page within 24 hours:\n\n$code\n\nIf you did not ask for this, ignore this message and nothing is deleted.";
    try {
        return @mail($to, '=?UTF-8?B?' . base64_encode('مدار الهدى · رمز التأكيد / Confirmation code') . '?=', chunk_split(base64_encode($body)), implode("\r\n", ['From: =?UTF-8?B?' . base64_encode('مدار الهدى') . '?= <no-reply@' . $host . '>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64']));
    } catch (Throwable) { return false; }
}

function privacyVerify(PDO $db, int $report, string $code, int $now): bool
{
    $q = $db->prepare('SELECT * FROM privacy_cases WHERE report = ?');
    $q->execute([$report]);
    $case = $q->fetch(PDO::FETCH_ASSOC);
    if (!$case || $case['code'] === '' || $case['verified_at'] !== null || $case['finished_at'] !== null || (int) $case['code_at'] < $now - PRIVACY_CODE_LIFE || (int) $case['tries'] >= 5) return false;
    if (!hash_equals($case['code'], supportHash('verify' . $report, $code))) {
        $db->prepare('UPDATE privacy_cases SET tries = tries + 1 WHERE report = ?')->execute([$report]);
        return false;
    }
    $db->prepare("UPDATE privacy_cases SET code = '', verified_at = ?, verified_how = 'code' WHERE report = ?")->execute([$now, $report]);
    $db->prepare('UPDATE support_tickets SET revision = revision + 1, updated_at = ? WHERE report = ?')->execute([$now, $report]);
    supportLog($db, $report, '', 'verified', 'code', false, $now);
    return true;
}

/** Ownership confirmed another way, for example an answer from the account's own address. Why is written down. */
function privacyConfirm(PDO $db, array $user, string $ref, int $revision, string $why): void
{
    supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $why): void {
        $why = supportText($why, 200);
        if (mb_strlen($why) < 5) throw new InvalidArgumentException(m2L('اكتب كيف تأكدت من ملكية الحساب.', 'Write how you confirmed who owns the account.'));
        if (privacyCase($db, (int) $t['report'])['verified_at'] !== null) throw new InvalidArgumentException(m2L('الملكية ثبتت بالفعل.', 'Ownership is already confirmed.'));
        $db->prepare("UPDATE privacy_cases SET code = '', verified_at = ?, verified_how = 'owner' WHERE report = ?")->execute([time(), $t['report']]);
        supportLog($db, (int) $t['report'], $actor, 'verified', $why);
    });
}

/** The dashboard's own reports that came with [$email], other than the request itself. */
function privacyReports(PDO $db, string $email, int $except): array
{
    $q = $db->prepare('SELECT r.id FROM reports r WHERE lower(trim(r.contact)) = ? AND r.id <> ?');
    $q->execute([strtolower(trim($email)), $except]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}

/** Backup copies on the server, by kind: how many and how old. Read only: backup-retention.php removes them after 90 days. */
function privacyBackups(PDO $db): array
{
    $out = [];
    foreach (['backups' => ['نسخ ما قبل كل نشر على الخادم', 'Copies made before each deployment'], 'academy-backups' => ['نسخ ما قبل استيراد الأكاديمية (آخر 5)', 'Copies made before an Academy import (the last 5)']] as $folder => $names) {
        $files = array_values(array_filter(glob(storage() . "/$folder/*") ?: [], static fn (string $p): bool => !is_link($p)));
        $times = array_filter(array_map(static fn (string $p) => @filemtime($p), $files));
        $out[$folder] = ['names' => $names, 'count' => count($files), 'oldest' => $times === [] ? null : min($times)];
    }
    $cloud = ['count' => 0, 'oldest' => null];
    if ($db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'cloud_manifests'")->fetchColumn() !== false) {
        $row = $db->query("SELECT COUNT(*) AS n, MIN(source_mtime) AS t FROM cloud_manifests WHERE kind = 'backup_db' AND status <> 'deleted'")->fetch(PDO::FETCH_ASSOC);
        $cloud = ['count' => (int) $row['n'], 'oldest' => $row['t'] === null ? null : (int) $row['t']];
    }
    return $out + ['cloud' => ['names' => ['نسخ مشفّرة في التخزين السحابي', 'Encrypted copies in cloud storage']] + $cloud];
}

/**
 * Records one step of a deletion. The account and its progress are deleted by the owner in Firebase and only recorded here; the
 * dashboard's own reports are deleted here. A step that failed keeps its reason and can be tried again.
 * [$erase] stands in for the deletion of one report in tests.
 */
function privacyStep(PDO $db, array $user, string $ref, int $revision, string $step, string $state, string $note = '', string $email = '', ?callable $erase = null): array
{
    return supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db, $step, $state, $note, $email, $erase): array {
        $report = (int) $t['report'];
        $case = privacyCase($db, $report);
        if ($case['finished_at'] !== null || !isset($case['list'][$step]) || !in_array($state, ['done', 'failed', 'none'], true)) throw new InvalidArgumentException(m2L('هذه الخطوة غير متاحة.', 'This step is not available.'));
        if ($case['verified_at'] === null) throw new InvalidArgumentException(m2L('أثبت ملكية الحساب أولًا.', 'Confirm who owns the account first.'));
        $note = supportText($note, 200);
        if ($state === 'failed' && $note === '') throw new InvalidArgumentException(m2L('اكتب سبب الفشل.', 'Write why it failed.'));
        if ($case['kind'] === 'account deletion' && $step === 'progress' && $state === 'done' && $case['list']['account']['state'] !== 'done') throw new InvalidArgumentException(m2L('التقدم يُحذف بعد الحساب. سجّل حذف الحساب أولًا.', 'Progress is deleted after the account. Record the account first.'));
        $row = ['state' => $state, 'at' => time(), 'note' => $note, 'count' => null];
        if ($step === 'reports' && $state === 'done') {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new InvalidArgumentException(m2L('اكتب البريد الذي أُرسلت منه البلاغات.', 'Write the address the reports came with.'));
            $gone = 0; $left = 0;
            foreach (privacyReports($db, $email, $report) as $id) {
                $db->exec('SAVEPOINT one_report');
                try { ($erase ?? supportErase(...))($db, $id); $db->exec('RELEASE one_report'); $gone++; }
                catch (Throwable) { $db->exec('ROLLBACK TO one_report'); $db->exec('RELEASE one_report'); $left++; }
            }
            $row['count'] = $gone + (int) ($case['list']['reports']['count'] ?? 0);
            if ($left > 0) { $row['state'] = 'failed'; $row['note'] = m2L("بقي $left لم يُحذف", "$left not deleted"); }
        }
        // A copy made earlier still holds what was deleted: it is never recorded as deleted, only as left until the copies are replaced.
        if ($step === 'backups') { $row['state'] = 'later'; $row['count'] = array_sum(array_column(privacyBackups($db), 'count')); }
        $list = $case['list']; $list[$step] = $row;
        $db->prepare('UPDATE privacy_cases SET steps = ? WHERE report = ?')->execute([encode($list), $report]);
        supportLog($db, $report, $actor, 'step', $step . ':' . $row['state']);
        return $row;
    });
}

/** Closes the request, wipes what identified the person from it, and keeps a proof with times and counts only. */
function privacyFinish(PDO $db, array $user, string $ref, int $revision): array
{
    return supportChange($db, $user, $ref, $revision, static function (array $t, string $actor) use ($db): array {
        $report = (int) $t['report'];
        $case = privacyCase($db, $report);
        if ($case['finished_at'] !== null) throw new InvalidArgumentException(m2L('انتهى هذا الطلب بالفعل.', 'This request is already finished.'));
        if ($case['kind'] !== 'privacy inquiry' && $case['verified_at'] === null) throw new InvalidArgumentException(m2L('أثبت ملكية الحساب أولًا.', 'Confirm who owns the account first.'));
        $open = array_keys(array_filter($case['list'], static fn (array $s): bool => !in_array($s['state'], ['done', 'none', 'later'], true)));
        if ($open !== []) throw new InvalidArgumentException(m2L('بقيت خطوات: ', 'Steps left: ') . implode(m2L('، ', ', '), array_map(static fn (string $s): string => m2L(...PRIVACY_STEPS[$s]), $open)));
        $now = time();
        $utc = static fn (mixed $at): ?string => $at === null ? null : gmdate('Y-m-d H:i', (int) $at) . ' UTC';
        $proof = ['ref' => supportRef($t['ref']), 'kind' => $case['kind'], 'asked_at' => $utc($t['at']), 'verified_at' => $utc($case['verified_at']), 'verified_how' => $case['verified_how'], 'finished_at' => $utc($now),
            'steps' => array_map(static fn (array $s): array => ['state' => $s['state'], 'at' => $utc($s['at']), 'count' => $s['count']], $case['list'])];
        $proof['sha256'] = hash('sha256', encode($proof));
        $steps = array_map(static fn (array $s): array => ['note' => ''] + $s, $case['list']);
        $db->prepare("UPDATE privacy_cases SET code = '', finished_at = ?, proof = ?, steps = ? WHERE report = ?")->execute([$now, encode($proof), encode($steps), $report]);
        supportScrub($db, $report);
        supportSet($db, $t, 'closed', $actor, $now);
        supportLog($db, $report, $actor, 'finished', '', true, $now);
        return $proof;
    });
}

/** Empties a report of what a person wrote or sent, and of what was written about it; the number, the state and the times stay. */
function supportScrub(PDO $db, int $report): void
{
    $db->prepare("UPDATE reports SET message = '', contact = '', sender = '', app = '' WHERE id = ?")->execute([$report]);
    $db->prepare('DELETE FROM report_images WHERE report = ?')->execute([$report]);
    $db->prepare("UPDATE support_tickets SET draft = '' WHERE report = ?")->execute([$report]);
    $db->prepare("DELETE FROM support_events WHERE report = ? AND kind IN ('note', 'reply', 'answer')")->execute([$report]);
    $db->prepare("UPDATE support_events SET detail = '' WHERE report = ? AND kind = 'verified'")->execute([$report]);
}

// ---- How long it is kept --------------------------------------------------------------------------------------------------------------------------------

/** Off until a policy the owner approved is in force and says both times in both languages, and the owner has turned it on in the server's own command. */
function supportRetentionOn(PDO $db): bool
{
    if (!supportEnabled() || getenv('MADAR_SUPPORT_RETENTION') !== '1') return false;
    siteTables($db);
    $now = siteLegalNow($db, 'legal-privacy');
    if ($now === null || $now['version'] === 0) return false;
    foreach (['ar', 'en'] as $language) {
        $text = strtr((string) ($now['body']['text'][$language] ?? ''), array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)));
        foreach ([SUPPORT_KEEP_PRIVATE, intdiv(SUPPORT_KEEP_TEXT, 30)] as $time) if (preg_match('/(?<!\d)' . $time . '(?!\d)/', $text) !== 1) return false;
    }
    return true;
}

/** What is past its time. A ticket still open is never in it. */
function supportExpired(PDO $db, ?int $now = null): array
{
    $now ??= time();
    $ids = static function (string $sql, int $before) use ($db): array { $q = $db->prepare($sql); $q->execute([$before]); return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); };
    $closed = "FROM support_tickets t JOIN reports r ON r.id = t.report WHERE t.status IN ('solved','closed') AND t.closed_at IS NOT NULL AND t.closed_at <= ?";
    return [
        'private' => $ids("SELECT t.report $closed AND (r.contact <> '' OR EXISTS(SELECT 1 FROM report_images WHERE report = t.report))", $now - SUPPORT_KEEP_PRIVATE * 86400),
        'text' => $ids("SELECT t.report $closed AND (r.message <> '' OR EXISTS(SELECT 1 FROM support_events WHERE report = t.report AND kind IN ('note','reply','answer')))", $now - SUPPORT_KEEP_TEXT * 86400),
    ];
}

/** Run by the scheduled worker. Does nothing at all until supportRetentionOn(). */
function supportRetention(PDO $db, ?int $now = null): array
{
    if (!supportRetentionOn($db)) return ['on' => false, 'private' => 0, 'text' => 0];
    return locked($db, static function () use ($db, $now): array {
        $due = supportExpired($db, $now);
        foreach ($due['private'] as $id) {
            $db->prepare("UPDATE reports SET contact = '', sender = '' WHERE id = ?")->execute([$id]);
            $db->prepare('DELETE FROM report_images WHERE report = ?')->execute([$id]);
            supportLog($db, $id, '', 'expired', 'private', false, $now);
        }
        foreach ($due['text'] as $id) { supportScrub($db, $id); supportLog($db, $id, '', 'expired', 'text', false, $now); }
        return ['on' => true, 'private' => count($due['private']), 'text' => count($due['text'])];
    });
}
