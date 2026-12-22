<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/advanced.php';
require_once __DIR__ . '/../admin/stories.php';
require_once __DIR__ . '/../admin/manage.php';
require_once __DIR__ . '/../admin/appearance.php';
require_once __DIR__ . '/../admin/episode-texts.php';
require_once __DIR__ . '/../admin/fiqh-public.php';
require_once __DIR__ . '/../admin/bulk.php';
require_once __DIR__ . '/../admin/library-m4-admin.php';
require_once __DIR__ . '/../admin/worship-m4-admin.php';

/*
 * M4-07: the worship dashboard page (review, order, Hisn restore, zakat, defaults) and its ws_* actions, run for real against an in-memory library. The three helpers index.php owns
 * (e, controls) are the ones the page needs; they are defined here exactly as index.php defines them.
 */
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void
{
    echo '<input type="hidden" name="action" value="' . e($action) . '">';
    if ($revision !== null) echo '<input type="hidden" name="revision" value="' . e($revision) . '">';
}
function mv(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
set_error_handler(static function (int $no, string $message, string $file, int $line): bool { throw new RuntimeException("PHP warning: $message at $file:$line"); });

$entry = static fn (string $id, array $more = []): array => ['id' => $id, 'title' => ['ar' => "ذكر $id", 'en' => "Dhikr $id"]] + $more;
$payload = [
    'reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true]],
    'adhkar' => [
        'daily' => ['entries' => [$entry('a', ['hadith' => 11]), $entry('b', ['hadith' => 12]), $entry('c', ['hadith' => 13])], 'groups' => [['id' => 'morning', 'entries' => ['a', 'b', 'c']]]],
        'merits' => [$entry('m1', ['hadith' => 7]), $entry('m2', ['hadith' => 8])],
        'hisn' => ['chapterTitles' => [['ar' => 'باب', 'en' => 'Chapter']], 'topics' => [['id' => 'home', 'title' => ['ar' => 'الدخول', 'en' => 'Home'], 'chapterIds' => [0], 'hadiths' => [5]], ['id' => 'travel', 'title' => ['ar' => 'السفر', 'en' => 'Travel'], 'chapterIds' => [0], 'hadiths' => [6]]]],
    ],
    'duas' => ['forgiveness' => [[2, 286, 286]]],
    'library' => ['names' => [['id' => 'n1', 'number' => 1, 'title' => ['ar' => 'الله', 'en' => 'Allah'], 'body' => ['ar' => 'اسم', 'en' => 'name'], 'source' => 'https://example.org/names/1']]],
];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($payload), json_encode($payload)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$render = static function (?array $result = null) use ($db, $owner): string { ob_start(); wsM4View($db, $owner, $result); return (string) ob_get_clean(); };
$rev = static fn (): string => (string) (int) $db->query('SELECT revision FROM library')->fetchColumn();
$draftNow = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$refused = static function (string $action, array $post, string $why) use ($db, $owner, $draftNow, $rev): void {
    $before = $draftNow();
    $beforeRevision = $rev();
    $_POST = $post;
    try { wsM4Action($db, $owner, $action); throw new RuntimeException('FAILED: ' . $why . ' was accepted'); } catch (InvalidArgumentException) { }
    mv($draftNow() === $before && $rev() === $beforeRevision, $why . ': refused with no partial effect');
};
$ids = static fn (array $p): array => $p['adhkar']['daily']['groups'][0]['entries'];

// 1. The page renders: every section, in Arabic, with its forms.
$html = $render();
foreach (['النشر', 'مراجعة العناصر المتغيّرة', 'ترتيب الروتين والفضائل والحصن', 'حصن المسلم: النسخ المعتمدة', 'الزكاة: الإعدادات المسبقة ومصدر السعر', 'التسبيح والختمة: افتراضيات الخطط الجديدة', 'محاكاة',
    'name="action" value="ws_publish_preview"', 'name="action" value="ws_move"', 'name="action" value="ws_zakat_save"', 'name="action" value="ws_defaults_save"', 'name="action" value="ws_simulate"',
    'لا عنصر متغيّر', 'ولا تُدخل ولا تُعدَّل من الخادم'] as $needle) mv(str_contains($html, $needle), "the page shows: $needle");
mv(!str_contains($html, 'name="rate"') && !str_contains($html, 'name="nisab"') && !str_contains($html, 'name="formula"'), 'there is no field for the zakat formula');
mv(!str_contains($html, 'm4_token'), 'no confirmation on a fresh page');

// 2. Order: a move changes only the order; the entries and their ids are untouched; counters are keyed by those ids.
$_POST = ['scope' => 'group:morning', 'id' => 'c', 'dir' => 'up', 'revision' => $rev()];
mv(str_contains(wsM4Action($db, $owner, 'ws_move')['notice'], 'عدّادات'), 'a move is saved in the draft and the page says the counters stay');
mv($ids($draftNow()) === ['a', 'c', 'b'] && $draftNow()['adhkar']['daily']['entries'] === $payload['adhkar']['daily']['entries'], 'only the order moved');
$refused('ws_move', ['scope' => 'group:morning', 'id' => 'a', 'dir' => 'up', 'revision' => $rev()], 'moving the first one up');
$refused('ws_move', ['scope' => 'group:morning', 'id' => 'b', 'dir' => 'down', 'revision' => $rev()], 'moving the last one down');
$refused('ws_move', ['scope' => 'group:morning', 'id' => 'zz', 'dir' => 'up', 'revision' => $rev()], 'moving an id that is not there');
$refused('ws_move', ['scope' => 'group:morning', 'id' => 'a', 'dir' => 'sideways', 'revision' => $rev()], 'a direction that does not exist');
$refused('ws_move', ['scope' => 'group:morning', 'id' => 'c', 'dir' => 'up', 'revision' => '1'], 'an older window');
$_POST = ['scope' => 'merits', 'order' => 'm2,m1', 'revision' => $rev()];
wsM4Action($db, $owner, 'ws_reorder');
mv(array_column($draftNow()['adhkar']['merits'], 'id') === ['m2', 'm1'], 'a whole new order for the merits');
$refused('ws_reorder', ['scope' => 'merits', 'order' => 'm2', 'revision' => $rev()], 'an order that drops a merit');
$refused('ws_reorder', ['scope' => 'group:morning', 'order' => 'a,b,c,d', 'revision' => $rev()], 'an order that adds an entry');
$refused('ws_reorder', ['scope' => 'names', 'order' => 'n1', 'revision' => $rev()], 'a list this page cannot order');
$_POST = ['scope' => 'hisn', 'id' => 'travel', 'dir' => 'up', 'revision' => $rev()];
wsM4Action($db, $owner, 'ws_move');
mv(array_column($draftNow()['adhkar']['hisn']['topics'], 'id') === ['travel', 'home'], 'Hisn topics move too');

// 3. Review: an edited item shows up, the owner approves exactly that text, an edit after it asks again.
$edit = $draftNow();
$edit['adhkar']['daily']['entries'][0]['title']['ar'] = 'ذكر معدَّل';
$edit['library']['names'][0]['source'] = 'http://insecure.example/x';
$db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($edit)]);
$html = $render();
mv(str_contains($html, '<bdi>ذكر «ذكر معدَّل»</bdi>') && str_contains($html, 'غير معتمد') && str_contains($html, 'name="action" value="ws_approve"'), 'the edited dhikr is listed with its approve button');
mv(str_contains($html, 'اسم «الله»') && str_contains($html, 'بلا رابط مصدر صالح'), 'the name with an insecure source is listed with its problem');
$nameBlock = substr($html, strpos($html, '<bdi>اسم «الله»</bdi>'));
mv(!str_contains(substr($nameBlock, 0, strpos($nameBlock, '</div>')), 'ws_approve'), 'and it has no approve button until its source is fixed');
$refused('ws_approve', ['key' => 'name:n1', 'revision' => $rev()], 'approving a name with no valid source');
$refused('ws_approve', ['key' => 'dhikr:nope', 'revision' => $rev()], 'approving an item that is not there');
$_POST = ['key' => 'dhikr:a', 'revision' => $rev()];
mv(str_contains(wsM4Action($db, $owner, 'ws_approve')['notice'], 'لا ينشر شيئًا'), 'approving says it publishes nothing');
mv(worshipReviewState($draftNow(), 'dhikr:a')['state'] === 'approved' && worshipStore($draftNow())['reviews']['dhikr:a']['by'] === 'owner', 'recorded with the approver');
$html = $render();
mv(str_contains($html, 'معتمد') && str_contains($html, 'name="action" value="ws_revoke"') && str_contains($html, 'مؤهَّل للنشر المجدول لاحقًا'), 'the page shows it approved and eligible, with its revoke button');
$_POST = ['key' => 'dhikr:a', 'revision' => $rev()];
wsM4Action($db, $owner, 'ws_revoke');
mv(worshipReviewState($draftNow(), 'dhikr:a')['state'] === 'pending', 'an approval can be withdrawn');
$refused('ws_revoke', ['key' => 'dhikr:a', 'revision' => $rev()], 'withdrawing an approval that is not there');

// 4. Hisn: versions and the restore.
$h = $draftNow();
$h = worshipApprove($h, 'hisn:home', 'owner', 1000);
$h['adhkar']['hisn']['topics'][1]['hadiths'] = [5, 6];
$h = worshipApprove($h, 'hisn:home', 'owner', 2000);
$fp1 = worshipHisnHistory($h, 'home')[0]['fp'];
$h['adhkar']['hisn']['topics'][1]['hadiths'] = [5, 9];
$h = worshipApprove($h, 'hisn:home', 'owner', 3000);
$db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($h)]);
$html = $render();
mv(str_contains($html, 'name="action" value="ws_hisn_restore"') && str_contains($html, '(الحالية)') && str_contains($html, 'استعادة للمراجعة'), 'the page lists approved Hisn versions; the current one cannot be restored');
$_POST = ['id' => 'home', 'fp' => $fp1, 'revision' => $rev()];
mv(str_contains(wsM4Action($db, $owner, 'ws_hisn_restore')['notice'], 'بانتظار الاعتماد'), 'a restore says it waits for approval');
mv($draftNow()['adhkar']['hisn']['topics'][1]['id'] === 'home' && $draftNow()['adhkar']['hisn']['topics'][1]['hadiths'] === [5, 6] && worshipReviewState($draftNow(), 'hisn:home')['state'] === 'pending', 'under the same id, pending');
$refused('ws_hisn_restore', ['id' => 'home', 'fp' => 'not-a-version', 'revision' => $rev()], 'restoring a version that was never approved');
$refused('ws_hisn_restore', ['id' => 'travel', 'fp' => $fp1, 'revision' => $rev()], 'restoring one topic\'s version into another');

// 5. Zakat.
$zakat = ['basis' => 'silver', 'gold_currency' => 'EGP', 'gold_price' => '3500', 'gold_unit' => 'gram', 'gold_source' => 'سعر محلي', 'gold_url' => '', 'gold_asof' => '2026-12-01', 'gold_age' => '7',
    'silver_currency' => '', 'silver_price' => '', 'silver_unit' => '', 'silver_source' => '', 'silver_url' => '', 'silver_asof' => '', 'silver_age' => '', 'revision' => $rev()];
$_POST = $zakat;
mv(str_contains(wsM4Action($db, $owner, 'ws_zakat_save')['notice'], 'لا يُحفظ أي مبلغ شخصي'), 'zakat presets are saved and the page says no personal amount is stored');
mv((float) worshipStore($draftNow())['zakat']['gold']['perGram'] === 3500.0 && worshipStore($draftNow())['zakat']['basis'] === 'silver', 'stored');
foreach (['gold_unit' => 'ounce', 'gold_price' => '-1', 'gold_currency' => 'ZZZ', 'gold_asof' => '2999-01-01', 'gold_source' => ''] as $field => $value) {
    $refused('ws_zakat_save', [$field => $value, 'revision' => $rev()] + $zakat, 'zakat with ' . $field . ' = ' . $value);
}
$refused('ws_zakat_save', ['silver_currency' => 'USD', 'silver_price' => '40', 'silver_source' => 'x', 'silver_asof' => '2026-12-01', 'silver_age' => '7', 'revision' => $rev()] + $zakat, 'prices in two currencies');
$html = $render();
mv(str_contains($html, '3500') && str_contains($html, 'سعر الذهب'), 'the page shows the saved price');

// 6. Tasbih and khatma defaults.
$_POST = ['tasbih_phrase' => '2', 'tasbih_goal' => '99', 'khatma_pages' => '10', 'revision' => $rev()];
mv(str_contains(wsM4Action($db, $owner, 'ws_defaults_save')['notice'], 'لا يمسّ عدّادًا جاريًا'), 'defaults are saved and the notice says running counters are not touched');
mv(worshipStore($draftNow())['defaults'] === ['khatma' => ['pagesPerSession' => 10], 'tasbih' => ['goal' => 99, 'phrase' => 2]], 'stored');
$refused('ws_defaults_save', ['tasbih_phrase' => '9', 'tasbih_goal' => '', 'khatma_pages' => '', 'revision' => $rev()], 'a phrase outside the app list');
$refused('ws_defaults_save', ['tasbih_phrase' => '', 'tasbih_goal' => '34', 'khatma_pages' => '', 'revision' => $rev()], 'a goal the app does not offer');
$refused('ws_defaults_save', ['tasbih_phrase' => '', 'tasbih_goal' => '', 'khatma_pages' => '700', 'revision' => $rev()], 'a pace past the Mushaf');

// 7. Simulation and the publication preview.
$_POST = ['today' => '2026-12-21'];
$sim = wsM4Action($db, $owner, 'ws_simulate');
mv($sim['kind'] === 'simulation' && $sim['changes']['zakat']['example']['result']['due'] >= 0 && count($sim['changes']['defaults']['personas']) === 4, 'the simulation answers on four sample devices with an invented zakat amount');
$html = $render($sim);
foreach (['مثال الزكاة', 'مستخدم جديد', 'عدّاده جارٍ', 'ختمة جارية', 'سبحان الله ٤١'] as $needle) mv(str_contains($html, $needle), "the simulation shows: $needle");
$_POST = [];
$pub = wsM4Action($db, $owner, 'ws_publish_preview');
mv($pub['kind'] === 'publish' && in_array('worship', $pub['preview']['areas'], true), 'the preview sees the worship change');
$html = $render($pub);
foreach (['الأذكار والأدعية والحصن والأسماء والزكاة: ما يراه كل مستخدم', 'عناصر تتغيّر', 'ما يبقى كما هو', 'يحتاج إصدار تطبيق أحدث', 'zakat-presets', 'tasbih-khatma-defaults'] as $needle) mv(str_contains($html, $needle), "the preview shows: $needle");
if ($pub['preview']['confirmation'] !== null) {
    $_POST = ['token' => $pub['preview']['confirmation']['token']];
    mv(str_contains(wsM4Action($db, $owner, 'ws_cancel')['notice'], 'أُلغيت'), 'cancelling leaves no effect');
}
$_POST = [];
try { wsM4Action($db, $owner, 'df_cancel'); mv(false, 'a foreign action ran'); } catch (InvalidArgumentException) { }

// 8. Wiring: roles, audit, owner-only section, the branch in the dashboard, the three exclusion lists.
foreach (WS_M4_ACTIONS as $action) mv(ACTION_ROLES[$action] === ['owner'] && isset(AUDIT_ACTIONS[$action]) && wsM4Handles($action), "$action is owner-only, audited and routed");
mv(in_array('worship_catalog', OWNER_SECTIONS, true) && !wsM4Handles('save') && !wsM4Handles('publish') && !wsM4Handles('df_publish_preview'), 'the section is owner-only and the ordinary actions are not hijacked');
$source = (string) file_get_contents(__DIR__ . '/../admin/index.php');
mv(str_contains($source, 'wsM4Handles($action)') && str_contains($source, "\$sections['worship_catalog']") && str_contains($source, 'wsM4View($db, $user, $libResult ?? null)') && substr_count($source, "'defaults_catalog', 'worship_catalog'") === 3, 'the dashboard routes the actions, lists the section and renders the page');
echo "m4 worship view and actions: all checks passed\n";
