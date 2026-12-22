<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';
require __DIR__ . '/academy_builder_seed.php';

/*
 * The real dashboard with synthetic content published from its own pages, for the app to read.
 *
 *   php m4_app_site.php capture <file>   writes what the feeds answered, for the Flutter tests (academy_made_server_test.dart)
 *
 * Nothing in it is real content, and the store is a new one in the system's temporary folder, removed at the end.
 */
$say = static function (bool $ok, string $what): void { if (!$ok) { fwrite(STDERR, "FAILED: $what\n"); exit(1); } };
[$mode, $file] = [$argv[1] ?? '', $argv[2] ?? ''];
if ($mode !== 'capture' || $file === '') { fwrite(STDERR, "usage: php m4_app_site.php capture <file>\n"); exit(2); }
$site = new M4Site('app');
$B = 'section=academy&tab=builder';
$seed = academyBuilderSeed($site, $say);
$feed = static function (string $q) use ($site): array { $out = json_decode($site->get($q), true); if (!is_array($out)) throw new RuntimeException("{$q}: " . substr($site->last, 0, 200)); return $out; };
$confirm = static function (string $page) use ($site, $B): void {
    $form = M4Site::form($page, 'name="m4_token"', 'm4_confirmed') ?? throw new RuntimeException('no confirmation on the page');
    $site->send($B, [...$form[1], ['m4_confirmed', 'yes']]);
    if ($site->status !== 303) throw new RuntimeException('not confirmed: ' . $site->status);
    $site->get($site->location());
};
$publish = static function () use ($site, $B, $confirm): void { $confirm($site->submit($B, ['value="academy_cat_publish"'], [])); };

// Certificates for the level and the subject, in the owner's own wording.
foreach ([$seed['level'], $seed['subject']] as $id) $site->submit("{$B}&id={$id}", ['value="academy_cat_save"'], ['certificate' => '1']);
$C = 'section=academy&tab=exams';
$site->submit($C, ['value="academy_certificate_draft"'], []);
$site->submit($C, ['value="academy_certificate_save"'], ['title_ar' => 'شهادة إتمام {scope}', 'title_en' => 'Completion of {scope}', 'line_ar' => 'أتم الدراسة في {date}', 'line_en' => 'Completed on {date}']);
$page = $site->submit($C, ['value="academy_certificate_preview"', 'value="publish"'], []);
$form = M4Site::form($page, 'value="academy_certificate_publish"') ?? throw new RuntimeException('no certificate confirmation');
$site->send($C, [...$form[1], ['academy_confirm', 'yes']]);
$say($site->status === 303, 'the wording is published: ' . $site->status);
// Other names, another order and no order between subjects, for the built-in path.
$site->submit("{$B}&id=X-CORE", ['value="academy_cat_core_save"'], ['levels[FND][title][ar]' => 'مستوى البداية', 'levels[FND][title][en]' => 'Starting level', 'subjects[AQD][title][ar]' => 'اسم آخر للمادة', 'subjects[AQD][title][en]' => 'Renamed subject']);
$site->submit($B, ['value="academy_cat_state"', $seed['level']], []);
// A recording on the second lesson, through the page's own upload steps.
$bytes = "ID3\x04\0\0\0\0\0\0" . str_repeat("\xFF\xFB\x90\x64" . str_repeat("\0", 413), 12);
$here = "{$B}&id={$seed['all'][1]}";
$csrf = M4Site::csrf($site->get($here));
$start = $site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_cat_media_start', 'lesson' => $seed['all'][1], 'language' => 'ar', 'type' => 'audio', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], null);
$site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_media_chunk', 'uploadId' => $start['uploadId'] ?? '', 'offset' => 0], $bytes);
$site->multipart($here, ['csrf' => $csrf, 'action' => 'academy_cat_media_finish', 'uploadId' => $start['uploadId'] ?? '', 'duration' => '12'], null);
$publish();
$say($site->get('feed=academy-media&id=' . ($start['mediaId'] ?? '')) === $bytes, 'the recording is served once published');
$out = ['note' => 'Written by hosting/tests/m4_app_site.php from the real feeds; synthetic content only.', 'ids' => ['level' => $seed['level'], 'subject' => $seed['subject'], 'units' => array_values($seed['units']), 'lessons' => $seed['all'], 'exams' => array_combine(['middle', 'unit1', 'unit3', 'subject', 'level'], array_values($seed['exams']))]];
$out['outline'] = $feed('feed=academy-catalog&reader=1');
$out['recording'] = ['lesson' => $seed['all'][1], 'id' => $start['mediaId'], 'base64' => base64_encode($bytes)];
$say($out['outline']['version'] >= 1 && is_array($out['outline']['certificate']), 'published with its certificate wording');
foreach ($seed['all'] as $id) $out['lessons'][$id] = $feed("feed=academy-catalog-lesson&id={$id}&reader=1");
$text = static fn (array $list, string $t): string => $list[array_search($t, array_map(static fn (array $o): string => $o['text']['ar'], $list), true)]['id'];
foreach ($seed['exams'] as $id) {
    $attempt = $feed("feed=academy-catalog-exam&exam={$id}");
    $answers = [];
    foreach ($attempt['questions'] as $q) $answers[] = ['id' => $q['id'], 'answer' => match ($q['type']) {
        'multiple_choice' => $text($q['options'], 'صواب'),
        'ordering' => implode(',', array_map(static fn (string $t): string => $text($q['options'], $t), ['أولًا', 'ثانيًا', 'ثالثًا'])),
        'matching' => $text($q['options'], 'أ') . ':' . $text($q['matches'], '١') . ',' . $text($q['options'], 'ب') . ':' . $text($q['matches'], '٢'),
    }];
    $result = json_decode($site->request('feed=academy-catalog-grade', json_encode(['attemptId' => $attempt['attemptId'], 'answers' => $answers]), ['Content-Type: application/json']), true);
    $say(($result['passed'] ?? null) === true && $result['score'] === 3, "graded: {$id}");
    $out['exams'][$id] = ['attempt' => $attempt, 'answers' => array_column($answers, 'answer', 'id'), 'result' => $result];
}
// The owner then asks for more in the middle exam and adds a condition: a second version for the same learner.
$site->submit("{$B}&id={$seed['exams']['after a lesson']}", ['value="academy_cat_save"'], ['passMark' => '3', 'maxAttempts' => '1']);
$publish();
$out['later'] = $feed('feed=academy-catalog&reader=1');
$say($out['later']['version'] === $out['outline']['version'] + 1 && $site->complaints() === '', 'a later version, and no PHP complaint: ' . $site->complaints());
if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
echo 'captured ' . count($out['lessons']) . ' lessons and ' . count($out['exams']) . " exams\n";
