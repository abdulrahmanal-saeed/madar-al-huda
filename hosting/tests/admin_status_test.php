<?php
declare(strict_types=1);
// Unified state names and colours, and the read-only review queue. Synthetic data only.
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function st(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
require __DIR__ . '/../admin/status-ui.php';

// The six states, in the order content moves through them.
st(array_values(ADMIN_STATES) === ['مسودة', 'قيد المراجعة', 'تحتاج تعديلًا', 'معتمد', 'منشور', 'مسحوب'], 'six state names');
// Every module's stored values fall in one of the six; nothing in the database is renamed.
foreach (['draft' => 'draft', 'pending_review' => 'review', 'in_review' => 'review', 'pending' => 'review', 'review' => 'review',
    'needs_changes' => 'changes', 'changes_requested' => 'changes', 'stale' => 'changes', 'rejected' => 'changes',
    'approved' => 'approved', 'resolved' => 'approved', 'published' => 'published', 'archived' => 'withdrawn',
    'withdrawn' => 'withdrawn', 'no_draft' => 'draft', 'anything-else' => 'draft'] as $stored => $shown) {
    st(adminState($stored) === $shown, "{$stored} is shown as {$shown}");
}
// «مؤرشف» and «مسحوب» are one state, shown as «مسحوب».
st(adminStateLabel('archived') === 'مسحوب' && adminStateLabel('archived', 'مؤرشف') === 'مسحوب', 'archived reads مسحوب');
// A value that means more than its state keeps the module's words, in its state's colour.
st(adminStateLabel('rejected', 'مرفوضة') === 'مرفوضة', 'rejected keeps its own word');
st(adminStateLabel('needs_changes', 'أي كلمة') === 'تحتاج تعديلًا', 'a plain synonym takes the shared name');
st(adminStateChip('stale', 'قديمة') === '<span class="state state-changes">قديمة</span>', 'stale chip');
st(adminStateChip('published') === '<span class="state state-published">منشور</span>', 'published chip');
st(adminChip('nonsense', '<b>x</b>') === '<span class="state state-draft">&lt;b&gt;x&lt;/b&gt;</span>', 'unknown state is a draft, words escaped');

// The review queue reads only, and only what the signed-in role may open.
$visible = ['chatgpt', 'tafsir', 'history'];
function canSee(array $user, string $section): bool { return in_array($section, $GLOBALS['visible'], true); }
function jrnAdminEnabled(): bool { return false; }
function arabicDigits(string $value): string { return strtr($value, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']); }
function agentPendingCount(PDO $db): int { return (int) $db->query("SELECT COUNT(*) FROM publish_requests WHERE status = 'pending'")->fetchColumn(); }
function tafsirMigrate(PDO $db): void {}
function tafsirVersions(PDO $db): array
{
    if ($GLOBALS['tafsirBroken']) throw new RuntimeException('unreadable');
    return [['book_id' => 'synthetic-book', 'version' => 'v2', 'status' => 'review'], ['book_id' => 'synthetic-book', 'version' => 'v1', 'status' => 'published']];
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE publish_requests (id INTEGER PRIMARY KEY, at INTEGER NOT NULL, key_id INTEGER NOT NULL, label TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '', revision INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'pending', decided_at INTEGER, decided_by TEXT)");
$db->exec("INSERT INTO publish_requests (at, key_id, label, note, revision, status) VALUES (1, 1, 'طلب <تجريبي>', 'ملاحظة', 3, 'pending'), (2, 1, 'قديم', '', 2, 'accepted')");
$before = $db->query('SELECT COUNT(*) FROM publish_requests')->fetchColumn();

$render = static function () use ($db): string {
    $active = true;
    $user = ['id' => 2, 'role' => 'editor', 'name' => 'e'];
    $dirty = false;
    $publishedPayload = $publishableDraft = [];
    ob_start();
    require __DIR__ . '/../admin/review-view.php';
    return (string) ob_get_clean();
};
$tafsirBroken = false;
$html = $render();
st(str_contains($html, 'ما ينتظر قرارًا: ٢'), 'total of the waiting groups');
st(str_contains($html, 'طلب &lt;تجريبي&gt; · ملاحظة') && !str_contains($html, 'قديم'), 'only pending requests, escaped');
st(str_contains($html, 'synthetic-book · v2') && !str_contains($html, 'synthetic-book · v1'), 'only versions in review');
st(str_contains($html, '<span class="state state-review">قيد المراجعة</span>'), 'review chip');
st(str_contains($html, 'تعديلات المكتبة قبل النشر'), 'a clean library is listed as nothing waiting');
st(!str_contains($html, 'مسائل فقهية') && !str_contains($html, 'ملاحظات مراجعة الحديث') && !str_contains($html, 'دروس الأكاديمية'), 'groups the role cannot open are left out');
st(!str_contains($html, '<form') && !str_contains($html, 'method="post"'), 'the queue changes nothing');
st(str_contains($html, 'href="./?section=chatgpt"') && str_contains($html, 'href="./?section=tafsir"'), 'rows open the module pages');
st($db->query('SELECT COUNT(*) FROM publish_requests')->fetchColumn() === $before, 'no rows written');

// A module that cannot be read is named, and the rest of the page still shows.
$tafsirBroken = true;
$html = $render();
st(str_contains($html, 'تعذّرت قراءتها الآن') && str_contains($html, 'طلب &lt;تجريبي&gt;'), 'a failing source does not stop the page');

// The state chips are filters with the count of each state.
$tafsirBroken = false;
$_GET = [];
$html = $render();
st(str_contains($html, 'class="state state-all state-filter is-active"') && str_contains($html, 'href="./?section=review&amp;state=review"'), 'every state chip filters the queue');
st(str_contains($html, '<span class="state-filter-count">٢</span>'), 'the chips carry their counts');
st(str_contains($html, ' aria-current="true"'), 'the active filter is announced');
$_GET = ['state' => 'review'];
$html = $render();
st(str_contains($html, 'طلب &lt;تجريبي&gt;') && str_contains($html, 'synthetic-book · v2'), 'the review filter keeps the rows in review');
$_GET = ['state' => 'draft'];
$html = $render();
st(str_contains($html, 'لا عناصر بحالة «مسودة» الآن') && !str_contains($html, 'طلب &lt;تجريبي&gt;'), 'a filter with no rows says so');
$_GET = ['state' => 'not-a-state'];
$html = $render();
st(str_contains($html, 'طلب &lt;تجريبي&gt;'), 'an unknown state shows everything');
$_GET = [];

// The module pages use the shared names.
$journeys = (string) file_get_contents(__DIR__ . '/../admin/journeys-admin.php');
st(str_contains($journeys, "'pending' => 'قيد المراجعة', 'changes_requested' => 'تحتاج تعديلًا'") && str_contains($journeys, "'approved' => 'معتمد']"), 'journey review names');
st(str_contains((string) file_get_contents(__DIR__ . '/../admin/admin-nav.php'), "['home', 'ops_inbox', 'review', 'chatgpt']"), 'the queue stands with the home page');

echo "admin status tests passed\n";
