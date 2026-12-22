<?php
declare(strict_types=1);

require __DIR__ . '/../admin/quran-resources.php';

/*
 * M4-05 (REQ-012/013/014/015/020, M4-Q1, M4-Q2): the Quran resources the owner controls, their rules, and what they never do.
 * Two kinds of evidence are kept apart on purpose: INDEX checks (bookkeeping on page numbers) and FILE checks (real bytes in a folder;
 * here synthetic sample files, because no real edition is stored locally).
 */
function mq(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function mqrefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}
function sfnt(int $length = 4): string
{
    return pack('N', 0x00010000) . pack('n', 1) . pack('n3', 0, 0, 0) . 'head' . pack('N', 0) . pack('N', 28) . pack('N', $length) . str_repeat("\0", $length);
}
function pageJson(int $edition, int $page, bool $dup = false): string
{
    $verses = [['key' => '1:1', 'words' => [[1, 'ﱁ']]], ['key' => $dup ? '1:1' : '1:2', 'words' => [[1, 'ﱂ']]]];
    return json_encode(['edition' => $edition, 'page' => $page, 'verses' => $verses], JSON_UNESCAPED_UNICODE);
}
function proposalInput(array $over = []): array
{
    return $over + ['key' => 'trial-hafs', 'name_ar' => 'طبعة تجريبية', 'name_en' => 'Trial edition', 'riwaya' => 'hafs', 'source' => 'quran-foundation', 'version' => '1.0',
        'template' => 'qcf-v2-pages', 'pages' => 604, 'verseIndex' => 6236, 'juzIndex' => 30, 'downloadBytes' => 90_000_000, 'sha256' => str_repeat('a', 64), 'fontKeys' => ['trial-pages']];
}
function fontInput(array $over = []): array
{
    return $over + ['key' => 'trial-pages', 'kind' => 'mushaf-page', 'name_ar' => 'خط الصفحات', 'name_en' => 'Page font', 'source' => 'Quran Foundation', 'license' => 'open',
        'style' => 'normal', 'weight' => 400, 'languages' => ['ar'], 'coverage' => ['letters', 'diacritics'], 'edition' => 'trial-hafs', 'editionVersion' => '1.0', 'charmap' => 'qcf-v2'];
}

// 1. The installed editions: ids and folders are fixed; availability can change, but never to «nothing».
$fixed = quranFixedEditions();
mq($fixed['tajweed']['id'] === 19 && $fixed['madinah']['id'] === 1 && $fixed['tanzil']['id'] === 0, 'ids of the installed editions are stable');
mq($fixed['tajweed']['folder'] === 'tajweed' && $fixed['madinah']['folder'] === 'madinah' && $fixed['tanzil']['folder'] === 'tanzil', 'folders are stable');
mq(array_column(quranEditionsFor([], 1), 'key') === ['tajweed', 'madinah'], 'untouched draft offers both editions');
$p = quranEditionAvailability([], 'madinah', false);
mq(array_column(quranEditionsFor($p, 1), 'key') === ['tajweed'], 'a switched-off edition is not offered');
mqrefused(fn () => quranEditionAvailability($p, 'tajweed', false), 'واحدة على الأقل');
mqrefused(fn () => quranEditionAvailability([], 'tanzil', false), 'مثبّتة');
mq(quranEditionAvailability($p, 'madinah', true) === [], 'switching back leaves no trace in the draft');
mq(quranEditionResolve($p, 'madinah') === 'tajweed', 'a reader who saved the withdrawn edition opens the default, never nothing');
mq(quranEditionResolve([], 'madinah') === 'madinah' && quranEditionResolve([], null) === 'tajweed', 'a still-offered saved edition is kept; otherwise the default');

// 2. The «add a mushaf» wizard accepts only what the reader can draw, and says why a new build would be needed.
$ok = quranProposalValidate(proposalInput());
mq($ok['key'] === 'trial-hafs' && $ok['readerLevel'] === 2 && $ok['pages'] === 604, 'a compatible proposal is accepted at the next reader level');
mqrefused(fn () => quranProposalValidate(proposalInput(['template' => 'plain-text-lines'])), 'لا يرسمه القارئ الحالي');
mqrefused(fn () => quranProposalValidate(proposalInput(['pages' => 610])), 'عدد الصفحات');
mqrefused(fn () => quranProposalValidate(proposalInput(['pages' => 'x'])), 'عدد الصفحات');
mqrefused(fn () => quranProposalValidate(proposalInput(['key' => 'madinah'])), 'محجوز');
mqrefused(fn () => quranProposalValidate(proposalInput(['key' => 'tajweed'])), 'محجوز');
mqrefused(fn () => quranProposalValidate(proposalInput(['source' => 'https://evil.example/pages'])), 'المصدر غير معتمد');
mqrefused(fn () => quranProposalValidate(proposalInput(['riwaya' => 'invented'])), 'الرواية');
mqrefused(fn () => quranProposalValidate(proposalInput(['verseIndex' => 6000])), 'فهرس الآيات');
mqrefused(fn () => quranProposalValidate(proposalInput(['juzIndex' => 29])), 'الأجزاء');
mqrefused(fn () => quranProposalValidate(proposalInput(['sha256' => 'zz'])), 'SHA-256');
mqrefused(fn () => quranProposalValidate(proposalInput(['version' => 'latest'])), 'الإصدار');
mqrefused(fn () => quranProposalValidate(proposalInput(['cover' => 'http://cdn.mp3quran.net/a.jpg'])), 'الغلاف');
mqrefused(fn () => quranProposalValidate(proposalInput(['cover' => 'https://evil.example/a.jpg'])), 'الغلاف');
mq(quranProposalValidate(proposalInput(['cover' => 'https://cdn.mp3quran.net/covers/a.jpg']))['cover'] === 'https://cdn.mp3quran.net/covers/a.jpg', 'a cover on a supported host passes');

// 3. A proposal stays a private draft: not «ready» without a matching, licensed page font; never offered to the installed reader.
$draft = quranProposalSave([], proposalInput());
$store = quranStoreOf($draft);
mq(quranProposalProblems($store, $store['proposals'][0]) !== [], 'without its font the proposal is not ready');
mqrefused(fn () => quranFontSave($draft, fontInput(['edition' => 'unknown-edition'])), 'مسودات الطبعات');
$draft = quranFontSave($draft, fontInput());
$store = quranStoreOf($draft);
mq(quranProposalProblems($store, $store['proposals'][0]) === [], 'with a matching licensed page font the proposal is ready');
mq(array_column(quranEditionsFor($draft, 1), 'key') === ['tajweed', 'madinah'], 'the installed reader never sees a proposal, even a ready one');
mq(in_array('trial-hafs', array_column(quranEditionsFor($draft, 2), 'key'), true), 'a later reader level offers the ready proposal');
mq(quranEditionResolve($draft, 'trial-hafs', 1) === 'tajweed' && quranEditionResolve($draft, 'trial-hafs', 2) === 'trial-hafs', 'old reader falls back to the default; newer reader opens the new edition');
$mismatch = quranFontSave(quranProposalSave([], proposalInput(['version' => '2.0'])), fontInput());
$ms = quranStoreOf($mismatch);
mq(in_array('الخط «trial-pages» غير مطابق لهذه الطبعة وإصدارها.', quranProposalProblems($ms, $ms['proposals'][0]), true), 'a font of another edition version does not make a proposal ready');
$unlicensed = quranFontSave(quranProposalSave([], proposalInput()), fontInput(['license' => 'pending']));
$us = quranStoreOf($unlicensed);
mq(array_filter(quranProposalProblems($us, $us['proposals'][0]), static fn (string $m): bool => str_contains($m, 'ترخيص')) !== [], 'an unproven licence keeps the proposal from ready');
// removing the proposal takes its fonts and leaves no trace
mq(quranProposalRemove($draft, 'trial-hafs') === [], 'removing the trial edition rolls the draft back to untouched');
mqrefused(fn () => quranFontRemove($draft, 'trial-pages'), 'مرتبط');

// 4. Page indexes: each edition is checked on its own 1–604 index; duplicates, gaps and strays are named. This is INDEX evidence only.
$all = range(1, 604);
$report = quranPageIndexCheck($all);
mq($report['ok'] && $report['evidence'] === 'index-only' && $report['present'] === 604, 'a complete index is ok but only index evidence');
$gap = $all;
unset($gap[99]);
$gapped = quranPageIndexCheck(array_values($gap));
mq(!$gapped['ok'] && $gapped['missing'] === [100] && $gapped['missingCount'] === 1, 'a missing page is named');
$dup = quranPageIndexCheck(array_merge($all, [7, 7]));
mq(!$dup['ok'] && $dup['duplicates'] === [7], 'a duplicate page is named');
$stray = quranPageIndexCheck(array_merge($all, [605, 0, 'x']));
mq(!$stray['ok'] && count($stray['outOfRange']) === 3, 'strays are named');
mq(quranPageIndexCheck(range(1, 300), 300)['ok'], 'the page count is a parameter, not a fixed assumption');
mq(quranTemplates()['qcf-v2-pages']['pages'] === 604 && !isset(quranTemplates()['x']), 'the reader template says how many pages it draws');

// 5. File checks: real bytes in a folder, per edition. Missing, damaged, wrong-edition and oversize files are listed by page.
$root = sys_get_temp_dir() . '/m4q-' . bin2hex(random_bytes(4));
mkdir($root);
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/*/*') ?: [] as $file) @unlink($file);
    foreach (glob($root . '/*') ?: [] as $dir) @rmdir($dir);
    @rmdir($root);
});
foreach (['madinah' => 1, 'tajweed' => 19] as $folder => $id) {
    mkdir($root . '/' . $folder);
    for ($page = 1; $page <= 8; $page++) {
        file_put_contents($root . '/' . $folder . '/p' . $page . '.json', pageJson($id, $page));
        file_put_contents($root . '/' . $folder . '/p' . $page . '.ttf', sfnt());
    }
}
foreach (['madinah' => 1, 'tajweed' => 19] as $folder => $id) {
    $r = quranEditionFolderCheck($root . '/' . $folder, $id, 8);
    mq($r['ok'] && $r['evidence'] === 'files' && $r['present'] === 8 && $r['bytes'] > 0, $folder . ' passes on its own files');
}
mq(!quranEditionFolderCheck($root . '/madinah', 19, 8)['ok'], 'files of one edition are not accepted as the other (identity mismatch)');
mq(quranEditionFolderCheck($root . '/madinah', 1, 9)['missing'] === [9], 'a missing page is named');
file_put_contents($root . '/madinah/p3.ttf', 'not a font at all');
file_put_contents($root . '/madinah/p4.json', pageJson(1, 4, true));
file_put_contents($root . '/madinah/p5.json', '{"edition":1,"page":5,"verses":[]}');
file_put_contents($root . '/madinah/p6.ttf', substr(sfnt(), 0, 24));
file_put_contents($root . '/madinah/p7.ttf', str_repeat('x', 2_000_000));
$bad = quranEditionFolderCheck($root . '/madinah', 1, 8);
mq($bad['damaged'] === [3, 4, 5, 6, 7] && !$bad['ok'], 'garbled font, duplicate verse, empty page, truncated font and oversize font are all damaged: ' . json_encode($bad['damaged']));
mq(quranEditionFolderCheck($root . '/tajweed', 19, 8)['ok'], 'damage to one edition leaves the other edition intact');
mq(quranFontSfntValid(sfnt()) && !quranFontSfntValid('') && !quranFontSfntValid(str_repeat("\x07", 64)) && !quranFontSfntValid(substr(sfnt(), 0, 30)) && !quranFontSfntValid(sfnt(1_100_000)), 'the PHP font check mirrors the reader');
$plan = quranEditionPreviewPlan(['key' => 'trial-hafs']);
mq(count($plan) === 8 && !in_array(true, array_column($plan, 'proven'), true), 'a proposal\'s preview makes no claim it cannot prove');
mq(!in_array(false, array_column(quranEditionPreviewPlan(null), 'proven'), true), 'an installed edition\'s preview is proven by the reader tests');

// 6. Fonts: a mushaf page font and a general font are different records; the page font cannot be swapped; a new general font waits for a release.
$ui = quranFontValidate(fontInput(['key' => 'brand-ui', 'kind' => 'ui', 'edition' => '', 'editionVersion' => '', 'charmap' => '', 'family' => 'Amiri']));
mq($ui['kind'] === 'ui' && $ui['family'] === 'Amiri' && !isset($ui['edition']), 'a general font keeps no edition');
mq(quranFontState($ui)['state'] === 'activatable', 'an embedded supported font is switched by setting');
$new = quranFontValidate(fontInput(['key' => 'new-ui', 'kind' => 'ui', 'edition' => '', 'editionVersion' => '', 'charmap' => '']));
$state = quranFontState($new);
mq($state['state'] === 'awaiting-release' && $state['minRelease'] === 'next', 'a new general font is registered and waits for a release that embeds it');
mq(quranFontState(['license' => 'pending'] + $ui)['state'] === 'draft' && quranFontState(['license' => 'unknown'] + $ui)['state'] === 'draft', 'an unproven licence stays a draft');
mqrefused(fn () => quranFontValidate(fontInput(['key' => 'brand-ui', 'kind' => 'ui', 'edition' => '', 'editionVersion' => '', 'charmap' => '', 'family' => 'Papyrus'])), 'غير مضمّنة');
mqrefused(fn () => quranFontValidate(fontInput(['kind' => 'ui', 'edition' => 'trial-hafs'])), 'لا يرتبط بطبعة');
mqrefused(fn () => quranFontValidate(fontInput(['family' => 'Amiri'])), 'عائلة عامة');
mqrefused(fn () => quranFontValidate(fontInput(['charmap' => ''])), 'خريطة المحارف');
mqrefused(fn () => quranFontValidate(fontInput(['editionVersion' => ''])), 'إصدار الطبعة');
mqrefused(fn () => quranFontValidate(fontInput(['edition' => 'madinah'])), 'من خدمة القرآن');
mqrefused(fn () => quranFontValidate(fontInput(['kind' => 'script'])), 'نوع الخط');
mqrefused(fn () => quranFontValidate(fontInput(['coverage' => ['emoji']])), 'التغطية');
mqrefused(fn () => quranFontValidate(fontInput(['weight' => 450])), 'الوزن');
mqrefused(fn () => quranFontValidate(fontInput(['bytes' => 5_000_000])), 'حجم الخط');
mqrefused(fn () => quranFontValidate(fontInput(['sha256' => 'abc'])), 'SHA-256');
mq(!array_key_exists('url', quranFontValidate(fontInput(['url' => 'https://evil.example/f.ttf']))), 'there is no URL field: a free font address is never kept');
$sample = quranFontSample($new);
mq($sample['real'] === false && str_contains($sample['note'], 'لا معاينة حقيقية'), 'a font the renderer lacks gets no pretend preview');
mq(quranFontSample($ui)['real'] === true, 'an embedded font can be previewed for real');
// swapping: general font into a mushaf edition, into an installed edition, a font of another version
$withProposal = quranFontSave(quranProposalSave([], proposalInput(['fontKeys' => []])), fontInput());
$withUi = quranFontSave($withProposal, fontInput(['key' => 'brand-ui', 'kind' => 'ui', 'edition' => '', 'editionVersion' => '', 'charmap' => '', 'family' => 'Amiri']));
mqrefused(fn () => quranFontAssign($withUi, 'trial-hafs', 'brand-ui'), 'لا يُستبدل خط صفحات مصحف بخط عام');
mqrefused(fn () => quranFontAssign($withUi, 'madinah', 'trial-pages'), 'لا يُستبدل');
mqrefused(fn () => quranFontAssign($withUi, 'tajweed', 'brand-ui'), 'لا يُستبدل');
$assigned = quranFontAssign($withUi, 'trial-hafs', 'trial-pages');
mq(quranStoreOf($assigned)['proposals'][0]['fontKeys'] === ['trial-pages'], 'the matching page font is linked to its edition');
mq(quranStoreOf($withUi)['proposals'][0]['fontKeys'] === [], 'a refused swap leaves the store as it was (the last good edition stays)');

// 7. Translations: the supported catalog only; a map that does not match the Mushaf is refused.
mq(array_keys(quranTranslations()) === ['quranenc:english_rwwad'], 'the translation catalog is fixed');
$t = quranTranslations()['quranenc:english_rwwad'];
mq($t['language'] === 'en' && $t['host'] === 'quranenc.com' && $t['attribution']['ar'] !== '' && $t['attribution']['en'] !== '', 'language, host and attribution come from the catalog');
mqrefused(fn () => quranTranslationSet([], 'quranenc:made_up', true), 'الفهرس المدعوم');
mq(quranStoreOf(quranTranslationSet([], 'quranenc:english_rwwad', false))['translations']['quranenc:english_rwwad'] === false, 'a translation can be switched off');
$counts = quranSurahVerses();
mq(count($counts) === 114 && array_sum($counts) === 6236 && $counts[0] === 7 && $counts[1] === 286, 'the ground truth is the Mushaf: 114 surahs, 6236 verses');
$map = [];
foreach ($counts as $i => $n) for ($aya = 1; $aya <= $n; $aya++) $map[] = ['sura' => $i + 1, 'aya' => $aya, 'translation' => 'text ' . ($i + 1) . ':' . $aya];
mq(quranTranslationMapProblems($map) === [], 'a map that matches the Mushaf passes');
$short = $map;
array_pop($short);
mq(quranTranslationMapProblems($short) !== [], 'a missing last verse is refused');
$extra = $map;
$extra[] = ['sura' => 1, 'aya' => 8, 'translation' => 'extra'];
mq(quranTranslationMapProblems($extra) !== [], 'an extra verse is refused');
$swapped = $map;
[$swapped[10], $swapped[11]] = [$swapped[11], $swapped[10]];
mq(quranTranslationMapProblems($swapped) !== [], 'verses out of order are refused');
$empty = $map;
$empty[5]['translation'] = '  ';
mq(quranTranslationMapProblems($empty) !== [], 'an empty translation is refused');
$wrong = $map;
$wrong[0]['sura'] = 115;
mq(quranTranslationMapProblems($wrong) !== [], 'a surah outside 1–114 is refused');
$other = array_slice($map, 0, 6);
mq(count(quranTranslationMapProblems($other)) >= 1, 'a partial map is refused with the surahs that are short');

// 8. Reciters: details are checked against the audio the source really has; per-surah switches follow into the reader row.
$catalog = quranReaderCatalog();
mq(isset($catalog['159']) && isset($catalog['mp3quran-1-1']), 'the reciter catalog holds the defaults and the licensed sources');
$licensedId = 'mp3quran-1-1';
$row = $catalog[$licensedId];
$draft = ['reciters' => [['id' => $licensedId, 'ar' => $row['ar'], 'en' => $row['en'], 'source' => $row['source'], 'base' => $row['base'], 'chapters' => $row['chapters'], 'enabled' => true]]];
mq(quranReciterProblems($draft, $catalog) === [], 'a licensed reciter as listed has no problems');
$saved = quranReciterDetailsSave($draft, ['id' => $licensedId, 'riwaya' => 'hafs', 'license' => 'verified', 'timing' => 'none', 'disabledSurahs' => [2, 3], 'portrait' => 'https://cdn.mp3quran.net/img/akhdar.jpg'], $catalog);
mq(!in_array(2, $saved['reciters'][0]['chapters'], true) && in_array(1, $saved['reciters'][0]['chapters'], true) && count($saved['reciters'][0]['chapters']) === 112, 'switched-off surahs leave the reader row the shipped app reads');
mq(quranStoreOf($saved)['reciterDetails'][0]['disabledSurahs'] === [2, 3] && quranStoreOf($saved)['reciterDetails'][0]['portrait'] === 'https://cdn.mp3quran.net/img/akhdar.jpg', 'the details are stored');
mq(quranReciterEffective(quranStoreOf($saved)['reciterDetails'][0], $row) === array_values(array_diff(range(1, 114), [2, 3])), 'effective surahs = source minus switched off');
$defaults = quranReciterDetailsSave(['reciters' => [['id' => '159', 'ar' => 'ماهر', 'en' => 'M', 'enabled' => true]]], ['id' => '159', 'disabledSurahs' => [5]], $catalog);
mq(!isset($defaults['reciters'][0]['chapters']), 'a default reader\'s row gets no surah list the shipped app could misread');
mqrefused(fn () => quranReciterDetailsValidate(['id' => 'nobody'], $catalog), 'غير موجود');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'disabledSurahs' => [115]], $catalog), 'رقم سورة');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'disabledSurahs' => range(1, 114)], $catalog), 'كل سور');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'riwaya' => 'x'], $catalog), 'الرواية');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'license' => 'maybe'], $catalog), 'الترخيص');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'timing' => 'invent'], $catalog), 'التوقيت');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'portrait' => 'http://cdn.mp3quran.net/a.jpg'], $catalog), 'صورة القارئ');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'portrait' => 'https://evil.example/a.jpg'], $catalog), 'صورة القارئ');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'portrait' => 'https://cdn.mp3quran.net/a.svg'], $catalog), 'صورة القارئ');
mqrefused(fn () => quranReciterDetailsValidate(['id' => '159', 'portrait' => 'https://cdn.mp3quran.net/a.jpg?k=secret'], $catalog), 'صورة القارئ');
// a reciter claiming more than its source has, a restricted licence, no audio, a source that left the list
$claims = $draft;
$claims['reciters'][0]['chapters'] = array_merge($row['chapters'], [200]);
mq(str_contains(quranReciterProblems($claims, $catalog)[0] ?? '', 'يدّعي سورًا بلا تسجيل'), 'a claim beyond the real audio is named');
$none = $draft;
$none['reciters'][0]['chapters'] = [];
mq(array_filter(quranReciterProblems($none, $catalog), static fn (string $m): bool => str_contains($m, 'بلا أي سورة')) !== [], 'a reciter with no surah is named');
$restricted = quranReciterDetailsSave($draft, ['id' => $licensedId, 'license' => 'restricted'], $catalog);
mq(array_filter(quranReciterProblems($restricted, $catalog), static fn (string $m): bool => str_contains($m, 'مقيَّد')) !== [], 'a restricted licence cannot be published enabled');
$restricted['reciters'][0]['enabled'] = false;
mq(quranReciterProblems($restricted, $catalog) === [], 'the same reciter switched off is not a problem');
$gone = ['reciters' => [['id' => 'mp3quran-9999-9999', 'ar' => 'غائب', 'enabled' => true]]];
mq(str_contains(quranReciterProblems($gone, $catalog)[0], 'لم يعد في قائمة المصادر'), 'a reciter that left the sources is named');

// 9. Verse timing: complete times drive the highlight; missing, regressing, partial or overlong times mean NO highlight and the audio plays on.
$good = [[1, 0, 4000], [2, 4000, 9000], [3, 9000, 15000]];
mq(quranTimingCheck($good, 3, 20000) === ['status' => 'complete', 'usable' => true, 'highlight' => 'verse', 'problem' => null], 'complete times are usable');
mq(quranTimingCheck([], 3, 20000)['status'] === 'missing' && quranTimingCheck([], 3, 20000)['highlight'] === 'none', 'missing times: no highlight');
$back = [[1, 0, 4000], [2, 4000, 9000], [3, 3000, 15000]];
mq(quranTimingCheck($back, 3, 20000)['status'] === 'regressive' && !quranTimingCheck($back, 3, 20000)['usable'], 'a time going backwards is rejected');
mq(quranTimingCheck([[1, 0, 4000], [3, 4000, 9000]], 3, 20000)['status'] === 'regressive', 'a skipped verse is rejected');
mq(quranTimingCheck([[1, 0, 4000], [2, 4000, 9000]], 3, 20000)['status'] === 'partial', 'times for some verses only are partial, not usable');
mq(quranTimingCheck([[1, 0, 4000], [2, 4000, 25000], [3, 25000, 26000]], 3, 20000)['status'] === 'regressive', 'an end beyond the recording is rejected');
mq(quranTimingCheck([[0, 0, 500], [1, 500, 4000], [2, 4000, 9000], [3, 9000, 15000]], 3, 20000)['usable'], 'the invocation line (verse 0) is ignored, as in the reader');
mq(quranTimingCheck([[1, 0, 4000], [1, 4000, 6000], [2, 6000, 9000], [3, 9000, 15000]], 3, 20000)['usable'], 'a verse recited again before the next is allowed, as in the reader');

// 10. Service health: only what was measured; no measurement means «unavailable»; nothing secret has a place to be stored.
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$view = quranHealthView($db, 1_800_000_000);
mq(array_column($view, 'label') === array_fill(0, 5, 'غير متاح') && !in_array(true, array_column($view, 'available'), true), 'with no measurement every resource says unavailable');
quranHealthRecord($db, ['resource' => 'recitation', 'state' => 'quota_exhausted', 'measuredAt' => 1_799_990_000, 'quotaLimit' => 1000, 'quotaRemaining' => 0, 'lastFailureCode' => 'rate_limited', 'lastFailureAt' => 1_799_989_900]);
$view = quranHealthView($db, 1_800_000_000);
mq($view['recitation']['state'] === 'quota_exhausted' && $view['recitation']['quotaRemaining'] === 0 && $view['recitation']['stale'] === false && $view['recitation']['lastFailureCode'] === 'rate_limited', 'a measurement is shown with its quota, time and last failure');
mq($view['catalog']['available'] === false, 'a resource never measured stays unavailable while another has data');
mq(quranHealthView($db, 1_800_200_000)['recitation']['stale'] === true, 'an old measurement is marked stale');
mqrefused(fn () => quranHealthRecord($db, ['resource' => 'catalog', 'state' => 'ok', 'measuredAt' => 1, 'apiKey' => 'secret']), 'حقول غير مسموحة');
mqrefused(fn () => quranHealthRecord($db, ['resource' => 'catalog', 'state' => 'ok', 'measuredAt' => 1, 'requestLog' => 'ip 1.2.3.4']), 'حقول غير مسموحة');
mqrefused(fn () => quranHealthRecord($db, ['resource' => 'secrets', 'state' => 'ok', 'measuredAt' => 1]), 'المورد');
mqrefused(fn () => quranHealthRecord($db, ['resource' => 'catalog', 'state' => 'fine', 'measuredAt' => 1]), 'حالة المورد');
mqrefused(fn () => quranHealthRecord($db, ['resource' => 'catalog', 'state' => 'ok', 'measuredAt' => 1, 'quotaLimit' => 5, 'quotaRemaining' => 9]), 'أكبر');
mqrefused(fn () => quranHealthRecord($db, ['resource' => 'catalog', 'state' => 'down', 'measuredAt' => 1, 'lastFailureCode' => 'GET https://x?key=abc']), 'رمز الفشل');
mq(!str_contains(json_encode($db->query('SELECT * FROM quran_service_status')->fetchAll(PDO::FETCH_ASSOC)), 'secret'), 'no secret reached the table');
$columns = array_column($db->query('PRAGMA table_info(quran_service_status)')->fetchAll(PDO::FETCH_ASSOC), 'name');
mq($columns === ['resource', 'state', 'measured_at', 'quota_limit', 'quota_remaining', 'last_failure_code', 'last_failure_at'], 'the table has no column that could hold a key, an address or a request');

// 11. What readers receive is rebuilt from the fixed lists: proposals and font drafts never leave the dashboard.
$full = quranFontSave(quranProposalSave($saved, proposalInput()), fontInput());
$full = quranTranslationSet($full, 'quranenc:english_rwwad', false);
$full = quranEditionAvailability($full, 'madinah', false);
$public = quranResourcesPublic($full);
mq(array_keys($public) === ['readerLevel', 'editions', 'translations', 'reciters'], 'the public form has only the four parts');
mq($public['editions'] === [['key' => 'tajweed', 'id' => 19, 'available' => true], ['key' => 'madinah', 'id' => 1, 'available' => false]], 'edition availability is published; proposals are not');
mq($public['translations'][0]['enabled'] === false && $public['translations'][0]['attribution']['en'] !== '' && $public['translations'][0]['host'] === 'quranenc.com', 'translation switch, attribution and host are published from the catalog');
mq(!str_contains(json_encode($public), 'trial-hafs') && !str_contains(json_encode($public), 'trial-pages') && !str_contains(json_encode($public), 'sha256'), 'a trial edition and its font never reach the feed');
$tampered = $full;
$tampered['library']['quran']['reciterDetails'][0]['portrait'] = 'https://evil.example/x.jpg';
mq(quranResourcesPublic($tampered)['reciters'] === [], 'a tampered stored value is dropped, not repaired');
mq(quranResourcesPublic(quranFontSave(quranProposalSave([], proposalInput()), fontInput())) === null, 'private drafts alone (a proposal and its font) publish nothing');
mq(!isset(quranResourcesProject(quranFontSave(quranProposalSave([], proposalInput()), fontInput()))['library']['quran']), 'and leave no quran key in the feed');
$projected = quranResourcesProject($full);
mq($projected['library']['quran'] === $public && quranResourcesProject([]) === [], 'projection replaces the stored form and leaves an untouched draft alone');
mq(quranResourcesProblems($full) === [] && quranResourcesProblems($tampered) !== [], 'publication validation passes the good draft and stops the tampered one');
mqrefused(fn () => quranResourcesValidate($tampered), 'صورة القارئ');
$legacy = ['reciters' => [['id' => '159', 'enabled' => true, 'ar' => 'ماهر']]];
mq(quranStoreWrite($legacy, quranStoreOf($legacy)) === $legacy, 'a draft without Quran settings is unchanged by reading it');
echo "m4 quran (REQ-012/013/014/015/020, M4-Q1, M4-Q2): all checks passed\n";
