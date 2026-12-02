<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-package.php';

/*
 * What stage each book's content is at, kept apart on purpose (dashboard and reports):
 *   imported   - every hadith record that belongs to the book, whatever its status;
 *   drafts     - saved but not yet sent for review;
 *   inReview   - sent for the scholarly review;
 *   approved   - scholarly-approved, not yet published;
 *   published  - the version users can receive (a published revision exists);
 *   observations - editorial/linguistic observations (separate records; they never change the hadith) and the hadiths they are about;
 *   reviewed   - hadiths with an editorial review a person approved or resolved, while its target is still the current text;
 *   package    - the latest VALID downloadable package (its real counts), and how many invalid (empty/unreadable) ones are hidden.
 * Figures come from indexed queries, not from reading every record, so the page stays fast with tens of thousands of records.
 */

/**
 * @return array{books: list<array<string, mixed>>, totals: array<string, int>, warnings: list<array{book: string, code: string, text: string}>}
 */
function hadithPipeline(PDO $db): array
{
    hadithPackageMigrate($db);
    hadithReviewMigrate($db);
    $per = static function (string $sql) use ($db): array {
        $out = [];
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(string) $row['book_id']][(string) $row['k']] = (int) $row['n'];
        return $out;
    };
    $byStatus = $per("SELECT e.book_id AS book_id, i.status AS k, COUNT(DISTINCT e.stable_id) AS n FROM hadith_entry_index e
        JOIN hadith_items i ON i.kind = 'hadith' AND i.id = e.stable_id GROUP BY e.book_id, i.status");
    $published = $per("SELECT e.book_id AS book_id, 'published' AS k, COUNT(DISTINCT e.stable_id) AS n FROM hadith_entry_index e
        JOIN hadith_items i ON i.kind = 'hadith' AND i.id = e.stable_id WHERE i.published_revision IS NOT NULL GROUP BY e.book_id");
    $imported = $per("SELECT e.book_id AS book_id, 'n' AS k, COUNT(DISTINCT e.stable_id) AS n FROM hadith_entry_index e GROUP BY e.book_id");
    $observations = $per("SELECT e.book_id AS book_id, 'reviews' AS k, COUNT(*) AS n FROM hadith_reviews r
        JOIN (SELECT DISTINCT book_id, stable_id FROM hadith_entry_index) e ON e.stable_id = r.hadith_id GROUP BY e.book_id");
    $observedHadiths = $per("SELECT e.book_id AS book_id, 'n' AS k, COUNT(DISTINCT r.hadith_id) AS n FROM hadith_reviews r
        JOIN (SELECT DISTINCT book_id, stable_id FROM hadith_entry_index) e ON e.stable_id = r.hadith_id GROUP BY e.book_id");
    $reviewed = $per("SELECT e.book_id AS book_id, 'n' AS k, COUNT(DISTINCT r.hadith_id) AS n FROM hadith_reviews r
        JOIN (SELECT DISTINCT book_id, stable_id FROM hadith_entry_index) e ON e.stable_id = r.hadith_id
        WHERE r.status IN ('approved','resolved') AND r.target_current = 1 GROUP BY e.book_id");
    hadithPublishedSync($db);
    $blocked = $per("SELECT e.book_id AS book_id, 'n' AS k, COUNT(DISTINCT e.stable_id) AS n FROM hadith_published_entries e JOIN hadith_published_index p ON p.stable_id = e.stable_id
        WHERE p.eligible = 0 GROUP BY e.book_id");
    $packages = [];
    foreach ($db->query('SELECT id, version, bytes, hadith_count, entry_count, valid, rowid, source_ids FROM hadith_packages ORDER BY id, rowid')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $p = &$packages[$row['id']];
        $p ??= ['latest' => null, 'invalid' => 0];
        if ((int) $row['valid'] === 1 && (int) $row['hadith_count'] >= HADITH_PACKAGE_MIN_HADITHS) {
            $p['latest'] = ['version' => $row['version'], 'bytes' => (int) $row['bytes'], 'hadiths' => (int) $row['hadith_count'], 'entries' => (int) $row['entry_count'],
                'withdrawn' => hadithPackageWithdrawal($db, $row)];
        } else {
            $p['invalid']++;
        }
        unset($p);
    }
    $books = [];
    $warnings = [];
    $totals = ['imported' => 0, 'drafts' => 0, 'inReview' => 0, 'approved' => 0, 'published' => 0, 'observations' => 0, 'reviewed' => 0, 'downloadable' => 0];
    foreach ($db->query("SELECT id, status, published_revision FROM hadith_items WHERE kind = 'book' ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (string) $row['id'];
        $title = hadithLatestBody($db, 'book', $id)['title'] ?? ['ar' => $id, 'en' => $id];
        $status = $byStatus[$id] ?? [];
        $pub = $published[$id]['published'] ?? 0;
        $isPublished = $row['published_revision'] !== null;
        $latest = $packages[$id]['latest'] ?? null;
        $line = ['id' => $id, 'title' => $title, 'bookStatus' => $row['status'], 'bookPublished' => $isPublished,
            'imported' => $imported[$id]['n'] ?? 0, 'drafts' => $status['draft'] ?? 0, 'inReview' => $status['pending_review'] ?? 0, 'approved' => $status['approved'] ?? 0,
            'published' => $pub, 'observations' => $observations[$id]['reviews'] ?? 0, 'observedHadiths' => $observedHadiths[$id]['n'] ?? 0, 'reviewed' => $reviewed[$id]['n'] ?? 0,
            'package' => $latest, 'invalidPackages' => $packages[$id]['invalid'] ?? 0, 'rightsBlocked' => $blocked[$id]['n'] ?? 0];
        $books[] = $line;
        foreach (['imported', 'drafts', 'inReview', 'approved', 'published', 'observations', 'reviewed'] as $k) $totals[$k] += $line[$k];
        $totals['downloadable'] += $latest === null ? 0 : 1;
        if ($isPublished && $pub === 0) {
            $warnings[] = ['book' => $id, 'code' => 'published_without_hadiths', 'text' => 'الكتاب منشور لكنه لا يحوي أي حديث منشور: لا يظهر للقراءة ولا يمكن تنزيله حتى تُنشر أحاديثه.'];
        }
        if ($latest !== null && $latest['hadiths'] !== $pub && $pub > 0) {
            $warnings[] = ['book' => $id, 'code' => 'package_out_of_date', 'text' => 'حزمة التنزيل (' . $latest['hadiths'] . ' حديثًا) لا تطابق المنشور الآن (' . $pub . '): أعد بناء الحزمة بعد النشر.'];
        }
        if ($isPublished && $pub > 0 && $latest === null) {
            $warnings[] = ['book' => $id, 'code' => 'no_package', 'text' => 'الكتاب منشور وفيه أحاديث منشورة لكن لا توجد حزمة تنزيل صالحة بعد: ابنِ الحزم.'];
        }
        if ($latest !== null && $latest['withdrawn'] !== null) {
            $warnings[] = ['book' => $id, 'code' => 'package_withdrawn', 'text' => 'حزمة التنزيل سُحبت من العرض (' . $latest['withdrawn'] . '): لا تُعرض ولا تُنزَّل، وتُحذف من أجهزة المستخدمين عند اتصالها. أعد بناء الحزمة بعد معالجة السبب.'];
        }
        if (($blocked[$id]['n'] ?? 0) > 0) {
            $warnings[] = ['book' => $id, 'code' => 'rights_blocked', 'text' => $blocked[$id]['n'] . ' حديثًا منشورًا لا يُقدَّم للمستخدمين لأن مصدرًا يعتمد عليه لا يسمح الآن بإعادة التوزيع.'];
        }
        if (($packages[$id]['invalid'] ?? 0) > 0) {
            $warnings[] = ['book' => $id, 'code' => 'invalid_packages', 'text' => 'أُخفيت ' . $packages[$id]['invalid'] . ' حزمة فارغة أو غير صالحة بُنيت سابقًا؛ لا تُعرض ولا تُنزَّل.'];
        }
    }
    return ['books' => $books, 'totals' => $totals, 'warnings' => $warnings];
}

/**
 * What a rebuild of the packages would do, before anyone presses the button: per published book, whether a new version would be built,
 * nothing changed, or the book is blocked and why. It builds nothing.
 *
 * @return list<array{book: string, action: string, reasons: list<string>, hadiths: int}>
 */
function hadithPackagePlan(PDO $db): array
{
    hadithPackageMigrate($db);
    $plan = [];
    foreach ($db->query("SELECT id FROM hadith_items WHERE kind = 'book' AND published_revision IS NOT NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $draft = hadithAssemble($db, (string) $id);
        if ($draft['package'] === null || $draft['errors'] !== []) {
            $plan[] = ['book' => (string) $id, 'action' => 'blocked', 'reasons' => $draft['errors'], 'hadiths' => count($draft['package']['hadiths'] ?? [])];
            continue;
        }
        $hash = hadithPackageContentHash($draft['package']);
        $last = $db->prepare('SELECT content_hash FROM hadith_packages WHERE id = ? AND valid = 1 ORDER BY rowid DESC LIMIT 1');
        $last->execute([(string) $id]);
        $plan[] = ['book' => (string) $id, 'action' => $last->fetchColumn() === $hash ? 'unchanged' : 'build', 'reasons' => [], 'hadiths' => count($draft['package']['hadiths'])];
    }
    return $plan;
}
