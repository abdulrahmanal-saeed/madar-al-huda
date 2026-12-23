<?php
declare(strict_types=1);

/* M6-04: the legal texts and their days, help with its search, and the ways of contact. Synthetic SQLite only; nothing is sent or opened. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-legal-' . bin2hex(random_bytes(5));
mkdir("$root/public/uploads/m3", 0700, true);
mkdir("$root/.madar-admin", 0700, true);
define('ROOT', "$root/public");
register_shutdown_function(static function () use ($root): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($root);
});
require __DIR__ . '/hadith_support.php';
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'reports', 'publication-jobs', 'site-admin'] as $file) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);
use Madar\PublicWeb\{Help, Legal, Site};

function sp(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function spRefused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { sp(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    sp(false, "$m (was accepted)");
}
sp(ROOT === "$root/public", 'the temporary folders');
putenv('MADAR_M6=1');
$db = hdb();
$db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE IF NOT EXISTS publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 1, ?)')->execute([encode(['schemaVersion' => 1]), encode(['schemaVersion' => 1])]);
$db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER NOT NULL DEFAULT 0)");
$db->exec("INSERT OR IGNORE INTO users(id, username, role) VALUES(1, 'owner', 'owner')");
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
m4PreviewMigrate($db);
siteTables($db);
publicationTables($db);
$rev = static fn (string $id): int => siteRecord($db, $id)['revision'];
$edit = static fn (string $id, array $change): array => siteEdit($db, $owner, $id, $rev($id), static fn (array $d): array => $change + $d);
$publish = static function (string $id, string $mode = 'publish', ?int $now = null) use ($db, $owner): array {
    $p = sitePreview($db, $owner, $id, $mode, $now);
    sp($p['confirmation'] !== null, "$id: a confirmation is offered: " . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return siteConfirm($db, $owner, $id, $mode, $p['confirmation']['token'], $now);
};
$see = static fn (string $path): ?string => siteHtml($db, siteServed() ?? ['schema' => 1, 'pages' => [], 'menus' => []], $path);
$site = static fn (): Site => new Site(siteServed(), siteShared($db));
$why = static fn (string $id): string => implode(' ', sitePlan($db, $id)['problems']);

$db->exec('CREATE TABLE IF NOT EXISTS admin_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
$db->exec("INSERT INTO admin_settings(key, value) VALUES('report_email', 'Private.Box@mail.madar-owner.com')");
$db->exec("INSERT OR IGNORE INTO users(id, username, role) VALUES(3, 'second@madar-owner.com', 'editor')");
$t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
$noon = static fn (string $day): int => (new DateTimeImmutable($day . ' 12:00', new DateTimeZone('Africa/Cairo')))->getTimestamp();
$day = static fn (int $days): string => Legal::today(time() + $days * 86400);
$approve = $publish;

// ---- The policy from before M6, to the letter
$plain = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '</h1>', '</h2>'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
$built = siteBuiltPolicy();
// Digests of the words of the page as main had it before this batch (without its form).
$words = static fn (string $page, string $l): string => preg_match('#<section id="' . $l . '".*?</section>#s', $page, $m) === 1 ? hash('sha256', $plain($m[0])) : '';
$first = privacyPageHtml([]);
sp($words($first, 'ar') === 'c0b8ad47dae226b0033d1ad764dc06cebc08d6d0a40ec77f1db2a7ac42c03daf' && $words($first, 'en') === 'fcd3fa6593845505d7a292c5b82ee7980ca91ce1cbffe50f9c40cfa3fec0b2f8', 'the built policy says what the page said, word for word');
sp(str_contains($first, 'Madar Al-Huda Privacy Policy') && str_contains($first, 'id="privacy-request"') && !str_contains($first, 'class="next"'), 'what the deployment looks for is there');
sp(privacyInForce([], '2030-01-01') === $built && siteLegalNow($db, 'legal-privacy')['version'] === 0, 'without an approval the built policy is in force');

// ---- The marks: text stays text
$html = Legal::html("## A <b>\n\nline **one**\nline `two`\n- [in](#request)\n- [out](https://example.org/x?a=1&b=2)\n- [bad](javascript:alert(1)) [worse](http://example.org) <script>\n\nend");
sp($html === '<h2>A &lt;b&gt;</h2><p>line <strong>one</strong><br>line <bdi>two</bdi></p><ul><li><a href="#request">in</a></li><li><a href="https://example.org/x?a=1&amp;b=2">out</a></li><li>bad) worse &lt;script&gt;</li></ul><p>end</p>', 'only the known marks become HTML');
sp(Legal::badLinks('[a](#request) [b](https://example.org/) [c](http://example.org/) [d](/x)') === ['http://example.org/', '/x'], 'links that lead nowhere allowed');
sp(Legal::date('2026-12-23', 'ar') === '23 ديسمبر 2026' && Legal::date('2026-12-23', 'en') === 'December 23, 2026', 'dates');

// ---- What an approval needs
spRefused(static fn () => siteEdit($db, $editor, 'legal-privacy', 0, static fn (array $d): array => $d), 'صلاحيتك', 'only the owner writes legal texts');
$blank = $why('legal-privacy');
sp(str_contains($blank, 'مرجع الاعتماد') && str_contains($blank, 'تاريخ السريان'), 'a reference and a day are needed');
sp(sitePreview($db, $owner, 'legal-privacy')['confirmation'] === null, 'nothing to confirm without them');
$two = "## 1\n\nنص جديد\n\n- بند";
$new = ['effective' => $day(0), 'reference' => 'مراجعة 1', 'title' => $t('سياسة الخصوصية', 'Privacy Policy'), 'text' => $t($two, "## 1\n\nNew words MARK-ONE\n\n- item")];
$edit('legal-privacy', ['text' => $t($two, '')] + $new);
sp(str_contains($why('legal-privacy'), 'ناقص بلغة الإنجليزية: النص'), 'a missing translation stops it');
$edit('legal-privacy', ['effective' => $day(-1)] + $new);
sp(str_contains($why('legal-privacy'), 'فات'), 'it does not take effect in the past');
$edit('legal-privacy', ['effective' => $day(500)] + $new);
sp(str_contains($why('legal-privacy'), '400'), 'nor too far ahead');
foreach (['2026-02-30', '23/12/2026', 'soon'] as $bad) spRefused(static fn () => $edit('legal-privacy', ['effective' => $bad] + $new), 'غير صحيح', "the day $bad");
$edit('legal-privacy', ['text' => $t($two, "## 1\n\n[x](http://example.org/)\n\n- item")] + $new);
sp(str_contains($why('legal-privacy'), 'رابط غير صالح'), 'a link that is not https');
$edit('legal-privacy', ['text' => $t($two, "## 1\n\nshort")] + $new);
sp(sitePlan($db, 'legal-privacy')['problems'] === [] && str_contains(implode(' ', sitePlan($db, 'legal-privacy')['legal']['notes']), '1 بالعربية و0 بالإنجليزية'), 'a translation that looks incomplete is pointed out');

// ---- Two people edit, and the text changes after the preview
$edit('legal-privacy', $new);
$at = $rev('legal-privacy');
siteEdit($db, $owner, 'legal-privacy', $at, static fn (array $d): array => ['reference' => 'مراجعة 1 ب'] + $d);
spRefused(static fn () => siteEdit($db, $owner, 'legal-privacy', $at, static fn (array $d): array => ['reference' => 'other'] + $d), 'تغيّرت المسودة', 'the second of two edits is refused');
$p = sitePreview($db, $owner, 'legal-privacy');
$edit('legal-privacy', ['reference' => 'مراجعة 1']);
spRefused(static fn () => siteConfirm($db, $owner, 'legal-privacy', 'publish', $p['confirmation']['token']), '', 'an approval is for the text that was previewed');
sp(siteLegalVersions($db, 'legal-privacy') === [] && siteServed() === null, 'and nothing was approved');

// ---- In effect at once, without the website or its Home page
$approve('legal-privacy');
$row = siteLegalVersions($db, 'legal-privacy')[0];
sp($row['approved_by'] === 'user:1' && $row['reference'] === 'مراجعة 1' && $row['effective'] === $day(0) && $row['withdrawn_at'] === null, 'who approved, the reference and the day');
sp(!isset(siteLive($db)['home']) && siteServedRight($db) && str_contains(privacyPageHtml(siteServed()['legal']['privacy']), 'MARK-ONE'), 'the policy page has it while the website is not published');
sp(!str_contains(json_encode(siteServed(), JSON_UNESCAPED_UNICODE), 'مراجعة 1') && !str_contains(json_encode(siteServed()), 'user:1'), 'the reference and the approver stay private');
sp(str_contains($why('legal-privacy'), 'مثل المنشور'), 'the same text is not approved twice');

// ---- A later day: announced now, in effect by itself
$edit('legal-privacy', ['effective' => $day(10), 'reference' => 'مراجعة 2', 'text' => $t($two . "\n- آخر", "## 1\n\nNew words MARK-TWO\n\n- item\n- more")]);
$plan = sitePlan($db, 'legal-privacy');
$diff = siteTextDiff($plan['before']['text']['en'], $plan['after']['text']['en']);
sp($diff === [['=', '## 1'], ['-', 'New words MARK-ONE'], ['+', 'New words MARK-TWO'], ['=', '- item'], ['+', '- more']], 'the comparison, line by line');
$p = sitePreview($db, $owner, 'legal-privacy');
$seen = siteViewHtml($db, $owner, $p['views']['after'], '/privacy/');
sp(str_contains($seen, 'MARK-TWO') && !str_contains($seen, 'MARK-ONE'), 'the preview is the page on the day it takes effect');
sp(str_contains(siteViewHtml($db, $owner, $p['views']['before'], '/privacy/'), 'MARK-ONE'), 'beside the page of today');
siteConfirm($db, $owner, 'legal-privacy', 'publish', $p['confirmation']['token']);
$versions = siteServed()['legal']['privacy'];
$today = privacyPageHtml($versions);
sp(str_contains($today, 'MARK-ONE') && str_contains($today, 'class="next"') && str_contains($today, 'A new version of this policy takes effect on ' . Legal::date($day(10), 'en')), 'today: the old text, and the new one announced');
sp(str_contains(privacyPageHtml($versions, $day(9)), 'class="next"') && str_contains(privacyPageHtml($versions, $day(9)), 'MARK-ONE'), 'the day before');
$then = privacyPageHtml($versions, $day(10));
sp(str_contains($then, 'MARK-TWO') && !str_contains($then, 'MARK-ONE') && !str_contains($then, 'class="next"'), 'on its day it is the policy, with nothing run in between');
sp(siteLegalNow($db, 'legal-privacy')['body']['text']['en'] === $new['text']['en'] && str_contains(siteLegalNow($db, 'legal-privacy', time() + 11 * 86400)['body']['text']['en'], 'MARK-TWO'), 'the dashboard says the same');
// Midnight in Cairo, not in London.
sp(Legal::today((new DateTimeImmutable('2027-01-10 22:30', new DateTimeZone('UTC')))->getTimestamp()) === '2027-01-11', 'the day begins at midnight in Cairo');
// An earlier day than one already approved is pointed out.
$edit('legal-privacy', ['effective' => $day(5), 'reference' => 'مراجعة 3']);
sp(str_contains(implode(' ', sitePlan($db, 'legal-privacy')['legal']['notes']), 'تسري بعد هذه'), 'a later approved version is mentioned');
sp(Legal::current([['effective' => '2027-01-01', 'n' => 1], ['effective' => '2027-01-01', 'n' => 2], ['effective' => '2026-01-01', 'n' => 3]], '2027-02-01')['n'] === 2, 'of two for one day the later approval is in force');

// ---- Withdrawing the last version, twice, down to the built policy
$p = sitePreview($db, $owner, 'legal-privacy', 'withdraw');
sp($p['legal']['last']['effective'] === $day(10) && $p['legal']['then']['effective'] === $day(0), 'which one goes, and which one readers have then');
siteConfirm($db, $owner, 'legal-privacy', 'withdraw', $p['confirmation']['token']);
sp(!str_contains(privacyPageHtml(siteServed()['legal']['privacy'], $day(20)), 'MARK-TWO') && !str_contains(privacyPageHtml(siteServed()['legal']['privacy']), 'class="next"'), 'its announcement goes with it, and it never takes effect');
$approve('legal-privacy', 'withdraw');
sp(!isset(siteServed()['legal']) && $words(privacyPageHtml([]), 'en') === 'fcd3fa6593845505d7a292c5b82ee7980ca91ce1cbffe50f9c40cfa3fec0b2f8' && siteLegalNow($db, 'legal-privacy')['version'] === 0, 'then the built policy again: the page never goes away');
$all = siteLegalVersions($db, 'legal-privacy', true);
sp(count($all) === 2 && $all[0]['withdrawn_by'] === 'user:1' && $all[1]['withdrawn_at'] !== null && str_contains($all[1]['body']['text']['en'], 'MARK-TWO'), 'both stay in the record with their texts');
sp(str_contains(implode(' ', sitePlan($db, 'legal-privacy', 'withdraw')['problems']), 'لا توجد نسخة معتمدة'), 'nothing is left to withdraw');
// An old wording comes back as a draft that needs its own approval.
siteRestore($db, $owner, 'legal-privacy', $rev('legal-privacy'), $all[0]['version']);
$back = siteRecord($db, 'legal-privacy')['draft'];
sp(str_contains($back['text']['en'], 'MARK-ONE') && $back['effective'] === '' && $back['reference'] === '' && $why('legal-privacy') !== '', 'its text, without its day and reference');
siteRestore($db, $owner, 'legal-privacy', $rev('legal-privacy'), 0);
sp(siteRecord($db, 'legal-privacy')['draft']['text'] === $built['text'], 'and the original one');
spRefused(static fn () => siteRestore($db, $owner, 'legal-terms', $rev('legal-terms'), $all[0]['version']), 'غير موجودة', 'a version belongs to its own text');
sp(!str_contains((string) file_get_contents(__DIR__ . '/../admin/privacy-page.php'), 'siteRecord'), 'the public page reads no draft');

// ---- Too many waiting
foreach ([20, 21, 22] as $n) { $edit('legal-privacy', ['effective' => $day($n), 'reference' => "r$n"]); $approve('legal-privacy'); }
$edit('legal-privacy', ['effective' => $day(23), 'reference' => 'r23']);
sp(str_contains($why('legal-privacy'), 'تنتظر تاريخها'), 'no more than three wait');
foreach ([1, 2, 3] as $_) $approve('legal-privacy', 'withdraw');

// ---- Terms: a page of the website, only once approved
$edit('legal-terms', ['effective' => $day(3), 'reference' => 'مستشار 1', 'title' => $t('شروط الاستخدام', 'Terms of use'), 'text' => $t("## أولًا\n\nنص", "## First\n\nTERMS-ONE")]);
sp(str_contains($why('legal-terms'), 'انشر الرئيسية'), 'terms wait for the website');
$publish('home');
sp($see('/ar/terms/') === null && !str_contains($see('/ar/'), '/terms/'), 'no page and no link before an approval');
$approve('legal-terms');
$page = $see('/en/terms/');
sp(str_contains($page, 'TERMS-ONE') && str_contains($page, 'In effect from ' . Legal::date($day(3), 'en')) && str_contains($see('/ar/'), 'href="/ar/terms/"'), 'approved ahead: shown with its day, and linked at the bottom of every page');
$edit('menus', ['footer' => [['id' => 'm-1', 'target' => 'site:/terms/', 'label' => $t('', ''), 'style' => 'link', 'hidden' => false], ['id' => 'm-2', 'target' => 'site:/help/', 'label' => $t('', ''), 'style' => 'link', 'hidden' => false]]]);
sp(str_contains($why('menus'), 'لم تُنشر بعد') && str_contains($why('menus'), 'المساعدة'), 'a menu does not lead to a page that is not there');

// ---- Help
$doc = siteRecord($db, 'help')['draft'];
$one = static fn (string $id, string $category, string $ar, string $en, array $more = []): array => $more + ['id' => $id, 'category' => $category, 'hidden' => false, 'title' => $t($ar, $en), 'text' => $t("جواب $ar", "Answer $en"), 'target' => ''];
$edit('help', ['categories' => [['id' => 'c-a', 'title' => $t('الصلاة', 'Prayer')], ['id' => 'c-b', 'title' => $t('الحساب', 'Account')], ['id' => 'c-c', 'title' => $t('', '')]],
    'questions' => [$one('q-1', 'c-a', 'كيف أضبط المواقيت؟', 'How do I set the times?', ['target' => 'app:/worship/prayer-times']), $one('q-2', 'c-b', 'هل أُنشئ حسابًا؟', 'Do I make an account?'), $one('q-3', 'c-a', 'سؤال HIDDEN-ONE', 'HIDDEN-ONE', ['hidden' => true]), $one('q-4', 'c-a', 'ما القبلة؟', 'What is the Qibla? <i>')]]);
sp($why('help') === '', 'a topic without questions may wait for its name: ' . $why('help'));
spRefused(static fn () => $edit('help', ['categories' => [['id' => 'c-a', 'title' => $t('الصلاة', 'Prayer')]]]), 'انقل أسئلته', 'a topic with questions is not removed');
$publish('help');
$page = $see('/ar/help/');
sp(str_contains($page, '<h2 id="c-a">الصلاة</h2>') && strpos($page, 'المواقيت؟') < strpos($page, 'القبلة؟') && !str_contains($page, 'HIDDEN-ONE') && !str_contains(json_encode(siteServed()), 'HIDDEN-ONE') && !str_contains($page, 'id="c-c"'), 'topics and questions in order; hidden ones are not even in the file');
sp(str_contains($page, 'href="/worship/prayer-times">مواقيت الصلاة</a>') && substr_count($page, '<h1') === 1 && !str_contains($see('/en/help/'), '<i>'), 'an answer’s link has the screen’s own name');
$block = siteServed()['pages']['help']['blocks'][0];
$found = static fn (string $q, string $l): array => array_column(Help::find($block, $q, $l), 'id');
sp($found('الحساب', 'ar') === ['q-2'] && $found('أنشيء', 'ar') === [] && $found('انشئ', 'ar') === ['q-2'] && $found('مُواقيت أضبط', 'ar') === ['q-1'] && $found('QIBLA', 'en') === ['q-4'] && $found('الصلاة', 'ar') === ['q-1', 'q-4'] && $found('zzz', 'en') === [] && $found('؟!', 'ar') === [], 'search: marks, alefs, «ال», capitals, two words, the topic’s name');
$asked = $site(); $asked->search = '"><script>x';
$html = Madar\PublicWeb\Blocks::html([$block], $asked, 'en', '');
sp(!str_contains($html, '<script') && str_contains($html, 'No questions hold these words'), 'what is searched for stays text');
sp(siteQuestionMove(['questions' => $doc4 = siteRecord($db, 'help')['draft']['questions']], 'q-4', -1)['questions'][2]['id'] === 'q-4' && array_column(siteQuestionMove(['questions' => $doc4], 'q-3', -1)['questions'], 'id') === ['q-3', 'q-2', 'q-1', 'q-4'], 'a question moves within its topic');
$edit('help', ['questions' => [...$doc4, $one('q-5', 'c-b', 'التواصل؟', 'Contact?', ['target' => 'site:/contact/'])]]);
sp(str_contains($why('help'), 'لم تُنشر بعد'), 'an answer does not lead to a page that is not there');

// ---- Contact: no private address, and a way that fails
$way = static fn (string $type, string $address, array $more = []): array => $more + ['id' => 'w-' . $type, 'type' => $type, 'address' => $address, 'label' => $t("اسم $type", "Name $type"), 'note' => $t('', ''), 'down' => false, 'hidden' => false];
$form = $way('form', '');
foreach (['private.box@mail.madar-owner.com' => 'بريد خاص', 'SECOND@madar-owner.com' => 'بريد خاص', 'me@localhost' => 'غير صحيح', 'me@office.local' => 'داخلي', 'nothing' => 'غير صحيح'] as $address => $say) spRefused(static fn () => $edit('contact', ['methods' => [$form, $way('email', $address)]]), $say, "the e-mail $address");
foreach (['http://example.org/' => 'https', 'https://localhost/x' => 'داخلي', 'https://192.168.1.5/' => 'داخلي', 'https://[::1]/' => 'داخلي', 'https://2130706433/' => 'داخلي', 'https://nas.lan/' => 'داخلي', 'https://user:pass@example.org/' => 'https', 'https://example.org:8443/' => 'منفذ', 'https://' . MEDIA_SITE_HOST . '/admin/' => 'لوحة التحكم', 'javascript:alert(1)' => 'https'] as $address => $say) spRefused(static fn () => $edit('contact', ['methods' => [$form, $way('link', $address)]]), $say, "the link $address");
spRefused(static fn () => $edit('contact', ['methods' => [$way('email', 'hello@madar-contact.com')]]), 'نموذج الرسائل', 'the form is always there');
$edit('contact', ['methods' => [$way('email', 'hello@madar-contact.com', ['down' => true]), ['hidden' => true] + $form]]);
sp(str_contains($why('contact'), 'لا توجد وسيلة ظاهرة تعمل'), 'one way at least must work');
$edit('contact', ['methods' => [$way('email', 'hello@madar-contact.com'), $form, $way('link', 'https://madar-contact.com/page')]]);
$publish('contact');
$page = $see('/en/contact/');
sp(str_contains($page, 'href="mailto:hello@madar-contact.com"') && str_contains($page, 'href="/settings/feedback"') && str_contains($page, 'href="https://madar-contact.com/page"') && str_contains($page, 'href="/privacy/#request"'), 'the ways, and the privacy form');
$edit('contact', ['methods' => [$way('email', 'hello@madar-contact.com', ['down' => true]), $form, $way('link', 'https://madar-contact.com/page', ['hidden' => true])]]);
$publish('contact');
$page = $see('/en/contact/');
sp(!str_contains($page, 'hello@madar-contact.com') && str_contains($page, 'Not working now.') && str_contains($page, 'Use instead: <a class="" href="/settings/feedback">Name form</a>') && !str_contains($page, 'madar-contact.com/page'), 'a way that fails shows the one to use instead, not its own address');
sp($why('help') === '', 'now the answer’s link is there');
$publish('help');
$p = sitePreview($db, $owner, 'contact', 'withdraw');
sp($p['linked'] === ['help'], 'withdrawing names the pages that link to it');
siteConfirm($db, $owner, 'contact', 'withdraw', $p['confirmation']['token']);
sp($see('/en/contact/') === null && !str_contains($see('/en/help/'), '/contact/'), 'and their links go with it');
foreach (['help' => 'site_page_save', 'contact' => 'site_block_add'] as $id => $_) spRefused(static fn () => siteCreate($db, $owner, 'n' . $id, 'blank', $id), 'لا يُنسخ', "$id is not copied as a page");
sp(siteServedRight($db) && $db->query("SELECT COUNT(*) FROM site_versions WHERE record = 'contact'")->fetchColumn() == 2, 'the file is what the records say, and the versions are kept');
echo "legal texts and their days, help and its search, and the ways of contact passed\n";
