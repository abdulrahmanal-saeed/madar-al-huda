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
require_once __DIR__ . '/../admin/quran-m4-admin.php';

/*
 * M4-05: the Quran dashboard page and its qr_* actions, run for real against an in-memory library. The three helpers index.php owns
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

$catalog = quranReaderCatalog();
$licensed = 'mp3quran-1-1';
$row = $catalog[$licensed];
$payload = ['reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true],
    ['id' => $licensed, 'ar' => $row['ar'], 'en' => $row['en'], 'source' => $row['source'], 'base' => $row['base'], 'chapters' => $row['chapters'], 'enabled' => true]]];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($payload), json_encode($payload)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$render = static function (?array $result = null) use ($db, $owner): string { ob_start(); qrM4View($db, $owner, $result); return (string) ob_get_clean(); };
$rev = static fn (): string => (string) (int) $db->query('SELECT revision FROM library')->fetchColumn();
$draftNow = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$refused = static function (string $action, array $post, string $why) use ($db, $owner, $draftNow, $rev): void {
    $before = $draftNow();
    $beforeRevision = $rev();
    $_POST = $post;
    try { qrM4Action($db, $owner, $action); throw new RuntimeException('FAILED: ' . $why . ' was accepted'); } catch (InvalidArgumentException) { }
    mv($draftNow() === $before && $rev() === $beforeRevision, $why . ': refused with no partial effect');
};

// 1. The page renders with nothing saved: every section is there, in Arabic, with its forms, and health says «unavailable».
$html = $render();
foreach (['المصاحف المثبّتة', 'مصحف التجويد', 'مصحف المدينة', 'إضافة مصحف', 'qcf-v2-pages', 'الخطوط', 'القرّاء: التفاصيل', 'الترجمات', 'name="action" value="qr_edition_toggle"', 'name="action" value="qr_proposal_save"',
    'name="action" value="qr_font_save"', 'name="action" value="qr_reciter_save"', 'name="action" value="qr_translation_check"', 'صحة خدمة القرآن', 'غير متاح', 'معاينة نشر المكتبة'] as $needle) {
    mv(str_contains($html, $needle), "the page shows: $needle");
}
mv(substr_count($html, 'غير متاح') >= 5, 'every service resource says unavailable until something is measured');
mv(!str_contains($html, 'm4_token') && !str_contains($html, 'apikey'), 'no confirmation and no secret on a fresh page');
mv(str_contains($html, 'لا رابط لخط'), 'the page says a font has no URL');

// 2. Editions: switch one off in the draft; the last one cannot be switched off.
$_POST = ['key' => 'madinah', 'available' => '0', 'revision' => $rev()];
mv(str_contains(qrM4Action($db, $owner, 'qr_edition_toggle')['notice'], 'المسودة'), 'an edition is switched off in the draft');
mv(str_contains($render(), 'موقوفة'), 'the page shows it as off');
$refused('qr_edition_toggle', ['key' => 'tajweed', 'available' => '0', 'revision' => $rev()], 'switching off the last edition');
$refused('qr_edition_toggle', ['key' => 'tanzil', 'available' => '0', 'revision' => $rev()], 'switching off the fall-back');
$refused('qr_edition_toggle', ['key' => 'madinah', 'available' => '1', 'revision' => '1'], 'an older window');

// 3. The wizard: a compatible proposal is a private draft; an incompatible one is refused with the reason.
$good = ['key' => 'trial-hafs', 'name_ar' => 'طبعة تجريبية', 'name_en' => 'Trial', 'riwaya' => 'hafs', 'source' => 'quran-foundation', 'version' => '1.0', 'template' => 'qcf-v2-pages', 'pages' => '604',
    'verse_index' => '6236', 'juz_index' => '30', 'download_bytes' => '90000000', 'sha256' => str_repeat('c', 64), 'cover' => '', 'font_keys' => 'trial-pages'];
$_POST = $good + ['revision' => $rev()];
mv(str_contains(qrM4Action($db, $owner, 'qr_proposal_save')['notice'], 'تبقى خاصة'), 'a compatible proposal is saved as a private draft');
$refused('qr_proposal_save', array_merge($good, ['key' => 'other', 'template' => 'text-lines', 'revision' => $rev()]), 'an unsupported template');
$refused('qr_proposal_save', array_merge($good, ['key' => 'other', 'pages' => '610', 'revision' => $rev()]), 'an unsupported page count');
$refused('qr_proposal_save', array_merge($good, ['key' => 'madinah', 'revision' => $rev()]), 'a reserved id');
$html = $render();
mv(str_contains($html, 'trial-hafs') && str_contains($html, 'غير مكتملة') && str_contains($html, 'خط الصفحات «trial-pages» غير مسجّل'), 'the page lists the proposal and what it still lacks');
mv(str_contains($html, 'غير مثبتة') && str_contains($html, 'لا يرسم هذه الطبعة') && !str_contains($html, '— مثبتة:'), 'its preview claims nothing the reader cannot prove');

// 4. Fonts: a page font bound to the proposal makes it complete; a general font and a swap are refused; a new general font waits.
$pageFont = ['key' => 'trial-pages', 'kind' => 'mushaf-page', 'name_ar' => 'خط الصفحات', 'name_en' => 'Page font', 'source' => 'Quran Foundation', 'license' => 'open', 'style' => 'normal', 'weight' => '400',
    'family' => '', 'edition' => 'trial-hafs', 'edition_version' => '1.0', 'charmap' => 'qcf-v2', 'bytes' => '', 'sha256' => ''];
$_POST = $pageFont + ['languages' => ['ar'], 'coverage' => ['letters', 'diacritics'], 'revision' => $rev()];
qrM4Action($db, $owner, 'qr_font_save');
mv(str_contains($render(), 'مكتملة'), 'a matching licensed page font completes the proposal');
$refused('qr_font_save', array_merge($pageFont, ['key' => 'x-font', 'edition' => 'madinah', 'languages' => ['ar'], 'coverage' => ['letters'], 'revision' => $rev()]), 'a font for an installed edition');
$refused('qr_font_save', array_merge($pageFont, ['key' => 'x-font', 'kind' => 'ui', 'languages' => ['ar'], 'coverage' => ['letters'], 'revision' => $rev()]), 'a general font carrying an edition');
$refused('qr_font_save', array_merge($pageFont, ['key' => 'x-font', 'license' => 'maybe', 'languages' => ['ar'], 'coverage' => ['letters'], 'revision' => $rev()]), 'an unknown licence');
$ui = ['key' => 'new-ui', 'kind' => 'ui', 'name_ar' => 'خط جديد', 'name_en' => 'New UI', 'source' => 'Vendor', 'license' => 'open', 'style' => 'normal', 'weight' => '500', 'family' => '', 'edition' => '', 'edition_version' => '',
    'charmap' => '', 'bytes' => '', 'sha256' => ''];
$_POST = $ui + ['languages' => ['ar', 'en'], 'coverage' => ['letters', 'digits'], 'revision' => $rev()];
qrM4Action($db, $owner, 'qr_font_save');
$html = $render();
mv(str_contains($html, 'بانتظار إصدار يدعمه') && str_contains($html, 'لا معاينة حقيقية'), 'a new general font waits for a release and gets no pretend preview');
$_POST = ['key' => 'new-ui', 'edition' => 'trial-hafs', 'revision' => $rev()];
$refused('qr_font_assign', ['key' => 'new-ui', 'edition' => 'trial-hafs', 'revision' => $rev()], 'a general font taking a page font\'s place');
$refused('qr_font_remove', ['key' => 'trial-pages', 'revision' => $rev()], 'removing a font an edition still uses');
$_POST = ['key' => 'new-ui', 'revision' => $rev()];
qrM4Action($db, $owner, 'qr_font_remove');
$_POST = ['key' => 'trial-hafs', 'revision' => $rev()];
qrM4Action($db, $owner, 'qr_proposal_remove');
mv(!isset($draftNow()['library']['quran']['proposals']) && !isset($draftNow()['library']['quran']['fonts']), 'removing the proposal takes its fonts with it');

// 5. Reciters: details are saved and the audit refuses what the audio does not back.
$_POST = ['id' => $licensed, 'riwaya' => 'hafs', 'license' => 'verified', 'timing' => 'none', 'portrait' => '', 'disabled' => '2, 3', 'revision' => $rev()];
mv(str_contains(qrM4Action($db, $owner, 'qr_reciter_save')['notice'], 'المسودة'), 'reciter details are saved in the draft');
mv(!in_array(2, $draftNow()['reciters'][1]['chapters'], true), 'the licensed reciter\'s surah list follows');
$refused('qr_reciter_save', ['id' => $licensed, 'riwaya' => 'hafs', 'license' => 'verified', 'timing' => 'none', 'portrait' => '', 'disabled' => '115', 'revision' => $rev()], 'a surah that does not exist');
$refused('qr_reciter_save', ['id' => $licensed, 'riwaya' => 'hafs', 'license' => 'verified', 'timing' => 'none', 'portrait' => 'https://evil.example/a.jpg', 'disabled' => '', 'revision' => $rev()], 'a portrait from a foreign host');
$refused('qr_reciter_save', ['id' => 'nobody', 'revision' => $rev()], 'a reciter that is not in the sources');
mv(str_contains($render(), $row['ar']) && str_contains($render(), 'name="disabled"'), 'the page shows the reciter and the switch-off field');

// 6. Translations: the supported catalog; the map check refuses a map that does not match the Mushaf.
$_POST = ['key' => 'quranenc:english_rwwad', 'enabled' => '0', 'revision' => $rev()];
qrM4Action($db, $owner, 'qr_translation_set');
$refused('qr_translation_set', ['key' => 'quranenc:made_up', 'enabled' => '1', 'revision' => $rev()], 'an unsupported translation');
$_POST = ['rows' => json_encode([['sura' => 1, 'aya' => 1, 'translation' => 'x']])];
$check = qrM4Action($db, $owner, 'qr_translation_check');
mv($check['kind'] === 'translation' && $check['problems'] !== [] && str_contains($render($check), 'لا تطابق المصحف'), 'a short map is shown as not matching');
$map = [];
foreach (quranSurahVerses() as $i => $n) for ($a = 1; $a <= $n; $a++) $map[] = ['sura' => $i + 1, 'aya' => $a, 'translation' => 't'];
$_POST = ['rows' => json_encode($map)];
$check = qrM4Action($db, $owner, 'qr_translation_check');
mv($check['problems'] === [] && str_contains($render($check), 'تطابق المصحف'), 'a matching map is accepted');
mv(!str_contains((string) json_encode($draftNow()), '"translation":"t"'), 'checking a map saves nothing');
$_POST = ['rows' => 'not json'];
try { qrM4Action($db, $owner, 'qr_translation_check'); mv(false, 'garbage accepted'); } catch (InvalidArgumentException) { }

// 7. Health: a measurement shows; nothing else does.
quranHealthRecord($db, ['resource' => 'recitation', 'state' => 'quota_exhausted', 'measuredAt' => time() - 60, 'quotaLimit' => 100, 'quotaRemaining' => 0, 'lastFailureCode' => 'rate_limited', 'lastFailureAt' => time() - 120]);
$html = $render();
mv(str_contains($html, 'نفدت الحصة') && str_contains($html, 'الحصة: 0 من 100') && str_contains($html, 'rate_limited') && substr_count($html, 'غير متاح') >= 4, 'a measured resource shows its state, quota and last failure; the others stay unavailable');

// 8. The publication preview: the Quran block shows what each reader gets, and the publication stays the library\'s.
$_POST = [];
$pub = qrM4Action($db, $owner, 'qr_publish_preview');
mv($pub['kind'] === 'publish' && in_array('quran', $pub['preview']['areas'], true), 'the preview sees the Quran change');
$html = $render($pub);
foreach (['موارد القرآن: ما يراه كل قارئ', 'قارئ يفتح (new reader)', 'مستمع اختار', 'الترجمات المفعّلة', 'name="m4_token"', 'يحتاج إصدار تطبيق أحدث'] as $needle) mv(str_contains($html, $needle), "the preview shows: $needle");
$_POST = ['token' => $pub['preview']['confirmation']['token']];
mv(str_contains(qrM4Action($db, $owner, 'qr_cancel')['notice'], 'أُلغيت'), 'cancelling leaves no effect');
$_POST = [];
try { qrM4Action($db, $owner, 'lib_article_apply'); mv(false, 'a foreign action ran'); } catch (InvalidArgumentException) { }

// 9. Wiring: roles, audit, owner-only section, the branch in the dashboard, the three exclusion lists.
foreach (QR_M4_ACTIONS as $action) mv(ACTION_ROLES[$action] === ['owner'] && isset(AUDIT_ACTIONS[$action]) && qrM4Handles($action), "$action is owner-only, audited and routed");
mv(in_array('quran_catalog', OWNER_SECTIONS, true) && !qrM4Handles('save') && !qrM4Handles('publish'), 'the section is owner-only and the ordinary actions are not hijacked');
$source = (string) file_get_contents(__DIR__ . '/../admin/index.php');
mv(str_contains($source, "qrM4Handles(\$action)") && str_contains($source, "\$sections['quran_catalog']") && str_contains($source, "qrM4View(\$db, \$user, \$libResult ?? null)") && substr_count($source, "'library_catalog', 'quran_catalog', 'defaults_catalog', 'worship_catalog'], true") === 3, 'the dashboard routes the actions, lists the section and renders the page');
echo "m4 quran view and actions: all checks passed\n";
