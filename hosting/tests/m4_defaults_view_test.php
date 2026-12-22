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
require_once __DIR__ . '/../admin/defaults-m4-admin.php';

/*
 * M4-06: the defaults and calendar dashboard page and its df_* actions, run for real against an in-memory library. The three helpers index.php owns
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

$payload = ['reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true]], 'app' => ['features' => ['qibla' => true]]];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($payload), json_encode($payload)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$render = static function (?array $result = null) use ($db, $owner): string { ob_start(); dfM4View($db, $owner, $result); return (string) ob_get_clean(); };
$rev = static fn (): string => (string) (int) $db->query('SELECT revision FROM library')->fetchColumn();
$draftNow = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$refused = static function (string $action, array $post, string $why) use ($db, $owner, $draftNow, $rev): void {
    $before = $draftNow();
    $beforeRevision = $rev();
    $_POST = $post;
    try { dfM4Action($db, $owner, $action); throw new RuntimeException('FAILED: ' . $why . ' was accepted'); } catch (InvalidArgumentException) { }
    mv($draftNow() === $before && $rev() === $beforeRevision, $why . ': refused with no partial effect');
};

// 1. The page renders with nothing saved: every section, in Arabic, with its forms.
$html = $render();
foreach (['القراءة', 'التحفيظ والتشغيل', 'الصلاة والإقامة حسب الدولة', 'القبلة', 'التقويم الهجري والمناسبات', 'محاكاة يوم وبلد', 'name="action" value="df_reading_save"', 'name="action" value="df_memorize_save"',
    'name="action" value="df_playback_save"', 'name="action" value="df_prayer_set"', 'name="action" value="df_qibla_save"', 'name="action" value="df_calendar_save"', 'name="action" value="df_override_set"',
    'name="action" value="df_simulate"', 'معاينة نشر المكتبة', 'رحلة رمضان'] as $needle) mv(str_contains($html, $needle), "the page shows: $needle");
mv(!str_contains($html, 'm4_token'), 'no confirmation on a fresh page');
mv(str_contains($html, 'لا تغيّر ما اختاره المستخدم') && str_contains($html, 'اتجاه القبلة'), 'the page says a default never overrides a choice and the direction is not a setting');

// 2. Reading, memorising, playback: saved in the draft; bad values refused with no partial effect.
$_POST = ['font_size' => '32', 'paper' => 'warm', 'mode' => 'swipe', 'revision' => $rev()];
mv(str_contains(dfM4Action($db, $owner, 'df_reading_save')['notice'], 'المسودة'), 'a reading default is saved in the draft');
mv($draftNow()['library']['defaults']['reading'] === ['fontSize' => 32, 'mode' => 'swipe', 'paper' => 'warm'], 'and stored canonically (sorted keys)');
$refused('df_reading_save', ['font_size' => '99', 'paper' => '', 'mode' => '', 'revision' => $rev()], 'a font size outside the app range');
$refused('df_reading_save', ['font_size' => '30', 'paper' => 'neon', 'mode' => '', 'revision' => $rev()], 'an unknown background');
$refused('df_reading_save', ['font_size' => '30', 'paper' => '', 'mode' => '', 'revision' => '1'], 'an older window');
$_POST = ['target' => '12', 'view' => 'hidden', 'revision' => $rev()];
dfM4Action($db, $owner, 'df_memorize_save');
$refused('df_memorize_save', ['target' => '60', 'view' => '', 'revision' => $rev()], 'a repeat target outside the app range');
$_POST = ['speed' => '1.5', 'revision' => $rev()];
mv(str_contains(dfM4Action($db, $owner, 'df_playback_save')['notice'], 'الصوت الجاري'), 'a speed is saved and the page says active audio is untouched');
$refused('df_playback_save', ['speed' => '3', 'revision' => $rev()], 'a speed the app does not offer');

// 3. Prayer by region.
$_POST = ['country' => 'AE', 'method' => 'muslimWorldLeague', 'hanafi' => '', 'iqama_fajr' => '30', 'iqama_dhuhr' => '', 'iqama_asr' => '', 'iqama_maghrib' => '', 'iqama_isha' => '', 'revision' => $rev()];
mv(str_contains(dfM4Action($db, $owner, 'df_prayer_set')['notice'], 'لا يرفع موقع'), 'a regional default is saved and no location is involved');
$refused('df_prayer_set', ['country' => 'AE', 'method' => 'karachi', 'hanafi' => '', 'iqama_fajr' => '', 'iqama_dhuhr' => '', 'iqama_asr' => '', 'iqama_maghrib' => '', 'iqama_isha' => '', 'revision' => $rev()], 'a method that is not the country\'s authority');
$refused('df_prayer_set', ['country' => 'AE', 'method' => '', 'hanafi' => '', 'iqama_fajr' => '75', 'iqama_dhuhr' => '', 'iqama_asr' => '', 'iqama_maghrib' => '', 'iqama_isha' => '', 'revision' => $rev()], 'an iqama gap of an hour and more');
$refused('df_prayer_set', ['country' => 'ZZ', 'method' => '', 'hanafi' => '', 'iqama_fajr' => '', 'iqama_dhuhr' => '', 'iqama_asr' => '', 'iqama_maghrib' => '', 'iqama_isha' => '', 'revision' => $rev()], 'a country outside the list');
$html = $render();
mv(str_contains($html, 'muslimWorldLeague') && str_contains($html, 'name="action" value="df_prayer_remove"'), 'the page lists the regional default with its remove button');

// 4. Qibla guidance: text only.
$_POST = ['guidance_ar' => 'ضع الهاتف أفقيًا وابتعد عن المعادن', 'guidance_en' => 'Hold the phone flat', 'revision' => $rev()];
mv(str_contains(dfM4Action($db, $owner, 'df_qibla_save')['notice'], 'اتجاه القبلة لا يتغيّر'), 'guidance is saved and the direction is declared untouched');
$refused('df_qibla_save', ['guidance_ar' => '', 'guidance_en' => 'go to https://x.example', 'revision' => $rev()], 'a link in the guidance');
mv(!str_contains(implode(' ', array_keys($_POST)), 'bearing'), 'the form has no bearing field');
mv(!str_contains($render(), 'name="bearing"') && !str_contains($render(), 'name="latitude"'), 'and neither does the page');

// 5. Calendar.
$_POST = ['hijri_adjust' => '1', 'hidden' => ['ashura'], 'revision' => $rev()];
mv(str_contains(dfM4Action($db, $owner, 'df_calendar_save')['notice'], 'منفصل عن ثيم رمضان'), 'the calendar is saved and the page says it is apart from the theme and notifications');
$refused('df_calendar_save', ['hijri_adjust' => '5', 'revision' => $rev()], 'a shift of five days');
$_POST = ['occasion' => 'eid-al-fitr', 'hijri_year' => '1448', 'gregorian' => '2027-03-11', 'revision' => $rev()];
dfM4Action($db, $owner, 'df_override_set');
mv(count($draftNow()['library']['defaults']['calendar']['overrides']) === 1 && $draftNow()['library']['defaults']['calendar']['hijriAdjust'] === 1, 'a sighting date is stored and the shift is kept');
$refused('df_override_set', ['occasion' => 'eid-al-fitr', 'hijri_year' => '1448', 'gregorian' => '2027-04-01', 'revision' => $rev()], 'a date a month from the calendar');
$_POST = ['hijri_adjust' => '1', 'hidden' => [], 'revision' => $rev()];
dfM4Action($db, $owner, 'df_calendar_save');
mv(count($draftNow()['library']['defaults']['calendar']['overrides']) === 1, 'saving the shift again keeps the sighting dates');
$html = $render();
mv(str_contains($html, '2027-03-11') && str_contains($html, 'name="action" value="df_override_remove"'), 'the page lists the date with its remove button');
$_POST = ['occasion' => 'eid-al-fitr', 'hijri_year' => '1448', 'revision' => $rev()];
dfM4Action($db, $owner, 'df_override_remove');
mv(!isset($draftNow()['library']['defaults']['calendar']['overrides']), 'removed');

// 6. The simulation of a day and a country.
$_POST = ['today' => '2027-02-07', 'country' => 'EG'];
$sim = dfM4Action($db, $owner, 'df_simulate');
mv($sim['kind'] === 'simulation' && $sim['hijri']['after'] === '1448-09-01' && $sim['prayer']['method'] === 'egyptian' && count($sim['effective']) === 4, 'the simulation answers for the day and the country');
$html = $render($sim);
foreach (['النتيجة لـ', '1448-09-01', 'اختيار المستخدم (يبقى)', 'افتراضي المالك', 'مستخدم جديد'] as $needle) mv(str_contains($html, $needle), "the simulation shows: $needle");
$_POST = ['today' => '2027-02-07', 'country' => 'ZZ'];
try { dfM4Action($db, $owner, 'df_simulate'); mv(false, 'a country outside the list was simulated'); } catch (InvalidArgumentException) { }

// 7. The publication preview shows the defaults block.
$_POST = [];
$pub = dfM4Action($db, $owner, 'df_publish_preview');
mv($pub['kind'] === 'publish' && in_array('defaults', $pub['preview']['areas'], true), 'the preview sees the defaults change');
$html = $render($pub);
foreach (['الإعدادات الافتراضية والتقويم: ما يراه كل مستخدم', 'مستخدم جديد', 'مستخدم اختار', 'ما يبقى كما هو', 'name="m4_token"', 'يحتاج إصدار تطبيق أحدث', 'ثيم رمضان'] as $needle) mv(str_contains($html, $needle), "the preview shows: $needle");
$_POST = ['token' => $pub['preview']['confirmation']['token']];
mv(str_contains(dfM4Action($db, $owner, 'df_cancel')['notice'], 'أُلغيت'), 'cancelling leaves no effect');
$_POST = [];
try { dfM4Action($db, $owner, 'qr_cancel'); mv(false, 'a foreign action ran'); } catch (InvalidArgumentException) { }

// 8. Wiring: roles, audit, owner-only section, the branch in the dashboard, the three exclusion lists.
foreach (DF_M4_ACTIONS as $action) mv(ACTION_ROLES[$action] === ['owner'] && isset(AUDIT_ACTIONS[$action]) && dfM4Handles($action), "$action is owner-only, audited and routed");
mv(in_array('defaults_catalog', OWNER_SECTIONS, true) && !dfM4Handles('save') && !dfM4Handles('publish'), 'the section is owner-only and the ordinary actions are not hijacked');
$source = (string) file_get_contents(__DIR__ . '/../admin/index.php');
mv(str_contains($source, 'dfM4Handles($action)') && str_contains($source, "\$sections['defaults_catalog']") && str_contains($source, 'dfM4View($db, $user, $libResult ?? null)') && substr_count($source, "'library_catalog', 'quran_catalog', 'defaults_catalog'") === 3, 'the dashboard routes the actions, lists the section and renders the page');
echo "m4 defaults view and actions: all checks passed\n";
