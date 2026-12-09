<?php
declare(strict_types=1);
if (!function_exists('storage')) { function storage(): string { return sys_get_temp_dir() . '/.madar-admin-test'; } } // stands in for the private folder
require_once __DIR__ . '/../admin/academy-drive.php';

/* Drive source: inventory, change detection, resume, retry, credentials. Fake Drive only; synthetic names. */
function acd(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
acd((int) $db->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION && ACADEMY_SCHEMA_VERSION >= 4 && (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'academy_drive_files'")->fetchColumn() === 1, 'schema has the drive tables');

$root = 'ROOTFOLDER0001';
$sub = 'SUBFOLDER00001';
$doc = static fn(string $id, string $name, string $mod = '2026-12-03T00:00:00Z'): array =>
    ['id' => $id, 'name' => $name, 'mimeType' => ACADEMY_DRIVE_DOC_MIME, 'modifiedTime' => $mod, 'version' => '1'];
$tree = [
    $root => [
        ['id' => $sub, 'name' => 'INT-AQD-01', 'mimeType' => ACADEMY_DRIVE_FOLDER_MIME],
        $doc('REL0000000001', 'REL-ACADEMY-EVIDENCE-029 — Intermediate creed evidence INT-AQD-01–03 (JSON source)'),
        ['id' => 'BADID', 'name' => 'x', 'mimeType' => 'text/plain'], // invalid id: skipped, never trusted
    ],
    $sub => [
        $doc('DOC0000000001', 'INT-AQD-01 - 01 - Lesson AR'), $doc('DOC0000000002', 'INT-AQD-01 - 02 - Lesson EN'),
        $doc('DOC0000000003', 'INT-AQD-01 - 03 - Voiceover AR'), $doc('DOC0000000004', 'INT-AQD-01 - 04 - Voiceover EN'),
        $doc('DOC0000000005', 'INT-AQD-01 - 05 - Activity'), $doc('DOC0000000006', 'INT-AQD-01 - 06 - Quiz'),
        $doc('DOC0000000007', 'INT-AQD-01 - 07 - Flashcards'), $doc('DOC0000000008', 'INT-AQD-01 - 08 - Evidence & Sources'),
        $doc('DOC0000000010', 'INT-AQD-01 - 10 - Review'),
        ['id' => 'MEDIA00000001', 'name' => 'INT-AQD-01-AR.mp3', 'mimeType' => 'audio/mpeg', 'size' => '4096', 'md5Checksum' => 'abc'],
        $doc('FND0000000001', 'FND-AQD-04 — 05 - Activity — v1.0'),
        $doc('FND0000000002', 'FND-AQD-04 — الأدلة والمصادر والربط الداخلي — v1.0'),
    ],
];
$drive = new AcademyFakeDrive($tree, [], [], 4); // 4 per page forces pagination

// Classification of real-shaped names.
foreach ([
    ['INT-AQD-01 - 01 - Lesson AR', 'INT-AQD-01', 'article_ar'], ['INT-AQD-01 - 04 - Voiceover EN', 'INT-AQD-01', 'script_en'],
    ['ADV-AQD-01 - Voiceover-AR', 'ADV-AQD-01', 'script_ar'], ['ADV-AQD-01 - 08 - Evidence & Sources', 'ADV-AQD-01', 'evidence'],
    ['FND-AQD-04 — 05 - Activity — v1.0', 'FND-AQD-04', 'activity'], ['FND-AQD-04 — الأدلة والمصادر والربط الداخلي — v1.0', 'FND-AQD-04', 'evidence'],
    ['INT-AQD-01 - 10 - Review', 'INT-AQD-01', 'review'], ['FND-AQD-01-EN.mp4', 'FND-AQD-01', 'media'],
] as [$name, $lesson, $part]) {
    [$l, $p] = academyDriveClassify($name, ACADEMY_DRIVE_DOC_MIME);
    acd($l === $lesson && $p === $part, "classify {$name}: got " . json_encode([$l, $p]));
}
// Path-aware classification of the real FND layout (one folder per part, names without part words) and the flat
// INT/ADV layout; media with "_" after the id; subtitles; images. File names are never required to change.
foreach ([
    ['FND-AQD-01 — ما الإسلام؟ وما غاية وجود الإنسان؟ — v1.0', '01 - Lesson AR/FND-AQD-01 — ما الإسلام؟ وما غاية وجود الإنسان؟ — v1.0', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'article_ar'],
    ['FND-AQD-01 — What Is Islam and the Purpose of Life? — v1.0', '02 - Lesson EN/FND-AQD-01 — What Is Islam and the Purpose of Life? — v1.0', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'article_en'],
    ['FND-AQD-01 — نص التسجيل العربي — v1.0', '03 - Voiceover AR/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'script_ar'],
    ['FND-AQD-01 — English recording script — v1.0', '04 - Voiceover EN/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'script_en'],
    ['FND-AQD-01 — نشاط التصنيف | Classification — v1.0', '05 - Activity/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'activity'],
    ['FND-AQD-01 — الاختبار ومفتاح الإجابة | Quiz — v1.0', '06 - Quiz/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'quiz'],
    ['FND-AQD-01 — بطاقات المراجعة | Flashcards — v1.0', '07 - Flashcards/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'flashcards'],
    ['FND-AQD-01 — سجل الأدلة والمصادر والربط الداخلي — v1.0', '08 - Evidence & Sources/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'evidence'],
    ['FND-AQD-02 — الخريطة التعليمية والنص البديل — v1.0', '09 - Media Production/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-02', 'visual'],
    ['FND-AQD-01 — بطاقة الدرس وسجل المراجعة — v1.0', '10 - Review/x', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'review'],
    ['FND-AQD-01 — بطاقة الدرس وسجل المراجعة — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'review'],
    ['FND-AQD-01 — بطاقات المراجعة | Flashcards — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-01', 'flashcards'],
    ['FND-AQD-02 — المقال العربي — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-02', 'article_ar'],
    ['FND-AQD-02 — English article — v1.0', '', ACADEMY_DRIVE_DOC_MIME, 'FND-AQD-02', 'article_en'],
    ['ADV-AQD-01 - Voiceover-EN', 'ADV-AQD-01/ADV-AQD-01 - Voiceover-EN', ACADEMY_DRIVE_DOC_MIME, 'ADV-AQD-01', 'script_en'],
    ['INT-AQD-01 - 02 - Lesson EN', 'INT-AQD-01/INT-AQD-01 - 02 - Lesson EN', ACADEMY_DRIVE_DOC_MIME, 'INT-AQD-01', 'article_en'],
    ['Lesson notes', 'INT-AQD-03/06 - Quiz/Lesson notes', ACADEMY_DRIVE_DOC_MIME, 'INT-AQD-03', 'quiz'],
    ['FND-AQD-01_AR.mp3', '03 - Voiceover AR/FND-AQD-01_AR.mp3', 'audio/mpeg', 'FND-AQD-01', 'media'],
    ['FND-AQD-01_EN_illustrated_v3.mp4', '04 - Voiceover EN/FND-AQD-01_EN_illustrated_v3.mp4', 'video/mp4', 'FND-AQD-01', 'media'],
    ['FND-AQD-01_AR.srt', '03 - Voiceover AR/FND-AQD-01_AR.srt', 'application/octet-stream', 'FND-AQD-01', 'subtitle'],
    ['INT-AQD-01_EN.vtt', '', 'text/vtt', 'INT-AQD-01', 'subtitle'],
    ['FND-AQD-02-map-EN.png', '09 - Media Production/FND-AQD-02-map-EN.png', 'image/png', 'FND-AQD-02', 'image'],
    ['FND-AQD-01 notes.docx', '', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'FND-AQD-01', 'other'],
] as [$name, $path, $mime, $lesson, $part]) {
    [$l, $p, $why] = academyDriveClassify($name, $mime, $path);
    acd($l === $lesson && $p === $part && $why !== '', "path classify {$path}|{$name}: got " . json_encode([$l, $p, $why], JSON_UNESCAPED_UNICODE));
}
foreach (['FND-AQD-01_AR.mp3' => 'FND-AQD-01', 'fnd-aqd-01-en.mp4' => 'FND-AQD-01', 'x_INT-HAD-12_EN' => 'INT-HAD-12', 'FND-AQD-012' => 'FND-AQD-012', 'FND-AQD-0123' => null, 'FND-XYZ-01' => null] as $text => $want) {
    acd(academyDriveLessonId($text) === $want, "lesson id from {$text}");
}
$names = ['FND-AQD-01_AR.mp3' => ['AR', 'audio', 'plain', 1], 'FND-AQD-01_EN.mp4' => ['EN', 'video', 'plain', 1],
    'FND-AQD-01_AR_illustrated.mp4' => ['AR', 'video', 'illustrated', 1], 'FND-AQD-01_EN_illustrated_v2.mp4' => ['EN', 'video', 'illustrated', 2],
    'FND-AQD-01_AR_illustrated_v3.mp4' => ['AR', 'video', 'illustrated', 3], 'FND-AQD-01-AR.mp3' => ['AR', 'audio', 'plain', 1],
    'FND-AQD-01_EN.srt' => ['EN', 'subtitle', 'plain', 1], 'FND-AQD-02-map-AR.png' => ['AR', 'image', 'map', 1]];
foreach ($names as $name => [$lang, $type, $variant, $version]) {
    $m = academyMediaParseName($name);
    acd($m !== null && [$m['lang'], $m['type'], $m['variant'], $m['version']] === [$lang, $type, $variant, $version], "media name {$name}: " . json_encode($m));
}
acd(academyMediaParseName('FND-AQD-01.mp3', 'FND-AQD-01/04 - Voiceover EN')['lang'] === 'EN', 'language from the voiceover folder');
[, $p, $why] = academyDriveClassify('random.docx', 'application/msword', 'a/random.docx');
acd($p === 'other' && str_contains($why, 'Google Doc') && str_contains($why, 'no lesson id'), 'other explains itself: ' . $why);

[$l, $p] = academyDriveClassify('REL-ACADEMY-EVIDENCE-029 — Intermediate creed evidence INT-AQD-01–03 (JSON source)', ACADEMY_DRIVE_DOC_MIME);
acd($p === 'group_source', 'group evidence source is not attached to one lesson');


 // Regression inventory: all 96 formerly unclassified production files, using titles/path/type only.
foreach ([
    ['ADV-AQD-17 - 09 - Text Concept Map', '01 - AQD - Islamic Creed/ADV-AQD-17/ADV-AQD-17 - 09 - Text Concept Map', ACADEMY_DRIVE_DOC_MIME, 'ADV-AQD-17', 'visual'],
    ['ADV-AQD-18 - 09 - Text Comparison', '01 - AQD - Islamic Creed/ADV-AQD-18/ADV-AQD-18 - 09 - Text Comparison', ACADEMY_DRIVE_DOC_MIME, 'ADV-AQD-18', 'visual'],
    ['ADV-AQD-19 - 09 - Text Concept Map', '01 - AQD - Islamic Creed/ADV-AQD-19/ADV-AQD-19 - 09 - Text Concept Map', ACADEMY_DRIVE_DOC_MIME, 'ADV-AQD-19', 'visual'],
    ['ADV-AQD-20 - 11 - Research Project P01', '01 - AQD - Islamic Creed/ADV-AQD-20/ADV-AQD-20 - 11 - Research Project P01', ACADEMY_DRIVE_DOC_MIME, 'ADV-AQD-20', 'research_project'],
    ['FND-AQD-06 | خريطة الكتب والرسل • Books and prophets', '01 - AQD - Islamic Creed/FND-AQD-06/09 - Visual production/FND-AQD-06 | خريطة الكتب والرسل • Books and prophets', 'application/vnd.google-apps.presentation', 'FND-AQD-06', 'visual_presentation'],
    ['ADV-PUR-01 - 09 - Comparative Worksheet', '02 - PUR - Purification/ADV-PUR-01/ADV-PUR-01 - 09 - Comparative Worksheet', ACADEMY_DRIVE_DOC_MIME, 'ADV-PUR-01', 'visual'],
    ['ADV-PUR-02 - 09 - Case Matrix', '02 - PUR - Purification/ADV-PUR-02/ADV-PUR-02 - 09 - Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-PUR-02', 'visual'],
    ['ADV-PUR-15 - 11 - Research Project', '02 - PUR - Purification/ADV-PUR-15/ADV-PUR-15 - 11 - Research Project', ACADEMY_DRIVE_DOC_MIME, 'ADV-PUR-15', 'research_project'],
    ['FND-PUR-02 | البطاقات المصورة | Illustrated activity cards', '02 - PUR - Purification/FND-PUR-02/09 - Visuals/FND-PUR-02 | البطاقات المصورة | Illustrated activity cards', 'application/vnd.google-apps.presentation', 'FND-PUR-02', 'visual_presentation'],
    ['INT-PUR-05 - 09 - Comparison Matrix', '02 - PUR - Purification/INT-PUR-05/INT-PUR-05 - 09 - Comparison Matrix', ACADEMY_DRIVE_DOC_MIME, 'INT-PUR-05', 'visual'],
    ['INT-PUR-08 - 09 - Flowchart', '02 - PUR - Purification/INT-PUR-08/INT-PUR-08 - 09 - Flowchart', ACADEMY_DRIVE_DOC_MIME, 'INT-PUR-08', 'visual'],
    ['INT-PUR-09 - 09 - Decision Flowchart & Video Production', '02 - PUR - Purification/INT-PUR-09/INT-PUR-09 - 09 - Decision Flowchart & Video Production', ACADEMY_DRIVE_DOC_MIME, 'INT-PUR-09', 'visual'],
    ['INT-PUR-11 - 09 - Referral Flowchart', '02 - PUR - Purification/INT-PUR-11/INT-PUR-11 - 09 - Referral Flowchart', ACADEMY_DRIVE_DOC_MIME, 'INT-PUR-11', 'visual'],
    ['ADV-SAL-04 - 09 - Specialist Audio Scripts', '03 - SAL - Prayer/ADV-SAL-04/ADV-SAL-04 - 09 - Specialist Audio Scripts', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-04', 'audio_model'],
    ['ADV-SAL-09 - 09B - Visual Comparison Draft', '03 - SAL - Prayer/ADV-SAL-09/ADV-SAL-09 - 09B - Visual Comparison Draft', 'application/vnd.google-apps.presentation', 'ADV-SAL-09', 'visual_presentation'],
    ['ADV-SAL-10 - 09B - Performance Diagram Draft', '03 - SAL - Prayer/ADV-SAL-10/ADV-SAL-10 - 09B - Performance Diagram Draft', 'application/vnd.google-apps.presentation', 'ADV-SAL-10', 'visual_presentation'],
    ['ADV-SAL-11 - 09 - Specialized Audio Models', '03 - SAL - Prayer/ADV-SAL-11/ADV-SAL-11 - 09 - Specialized Audio Models', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-11', 'audio_model'],
    ['ADV-SAL-12 - 09 - Decision Tree', '03 - SAL - Prayer/ADV-SAL-12/ADV-SAL-12 - 09 - Decision Tree', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-12', 'visual'],
    ['ADV-SAL-13 - 09 - Comparative Matrix', '03 - SAL - Prayer/ADV-SAL-13/ADV-SAL-13 - 09 - Comparative Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-13', 'visual'],
    ['ADV-SAL-14 - 09 - Simulation Media', '03 - SAL - Prayer/ADV-SAL-14/ADV-SAL-14 - 09 - Simulation Media', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-14', 'visual'],
    ['ADV-SAL-14 - 09B - Following Simulation Draft', '03 - SAL - Prayer/ADV-SAL-14/ADV-SAL-14 - 09B - Following Simulation Draft', 'application/vnd.google-apps.presentation', 'ADV-SAL-14', 'visual_presentation'],
    ['ADV-SAL-15 - 09 - Simulation Media', '03 - SAL - Prayer/ADV-SAL-15/ADV-SAL-15 - 09 - Simulation Media', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-15', 'visual'],
    ['ADV-SAL-15 - 09B - Rakah Simulation Draft', '03 - SAL - Prayer/ADV-SAL-15/ADV-SAL-15 - 09B - Rakah Simulation Draft', 'application/vnd.google-apps.presentation', 'ADV-SAL-15', 'visual_presentation'],
    ['ADV-SAL-16 - 09 - Comparative Matrix', '03 - SAL - Prayer/ADV-SAL-16/ADV-SAL-16 - 09 - Comparative Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-16', 'visual'],
    ['ADV-SAL-17 - 09 - Travel Case Matrix', '03 - SAL - Prayer/ADV-SAL-17/ADV-SAL-17 - 09 - Travel Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-17', 'visual'],
    ['ADV-SAL-18 - 09 - Referral Flow', '03 - SAL - Prayer/ADV-SAL-18/ADV-SAL-18 - 09 - Referral Flow', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-18', 'visual'],
    ['ADV-SAL-19 - 09 - Occasion Matrix & Visual Script', '03 - SAL - Prayer/ADV-SAL-19/ADV-SAL-19 - 09 - Occasion Matrix & Visual Script', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-19', 'visual'],
    ['ADV-SAL-19 - 09B - Occasion Visual Draft', '03 - SAL - Prayer/ADV-SAL-19/ADV-SAL-19 - 09B - Occasion Visual Draft', 'application/vnd.google-apps.presentation', 'ADV-SAL-19', 'visual_presentation'],
    ['ADV-SAL-20 - 09 - Research Worksheet', '03 - SAL - Prayer/ADV-SAL-20/ADV-SAL-20 - 09 - Research Worksheet', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-20', 'visual'],
    ['ADV-SAL-20 - 11 - Research Project P01', '03 - SAL - Prayer/ADV-SAL-20/ADV-SAL-20 - 11 - Research Project P01', ACADEMY_DRIVE_DOC_MIME, 'ADV-SAL-20', 'research_project'],
    ['FND-SAL-03 | نصوص النماذج الصوتية | Audio model scripts', '03 - SAL - Prayer/FND-SAL-03/09 - Audio Models/FND-SAL-03 | نصوص النماذج الصوتية | Audio model scripts', ACADEMY_DRIVE_DOC_MIME, 'FND-SAL-03', 'audio_model'],
    ['INT-SAL-01 - 09 - Fictional Prayer Timetable', '03 - SAL - Prayer/INT-SAL-01/INT-SAL-01 - 09 - Fictional Prayer Timetable', ACADEMY_DRIVE_DOC_MIME, 'INT-SAL-01', 'visual'],
    ['INT-SAL-02 - 09 - Specialised Audio Models', '03 - SAL - Prayer/INT-SAL-02/INT-SAL-02 - 09 - Specialised Audio Models', ACADEMY_DRIVE_DOC_MIME, 'INT-SAL-02', 'audio_model'],
    ['INT-SAL-05 - 09 - Recitation Roles Matrix', '03 - SAL - Prayer/INT-SAL-05/INT-SAL-05 - 09 - Recitation Roles Matrix', ACADEMY_DRIVE_DOC_MIME, 'INT-SAL-05', 'visual'],
    ['INT-SAL-07 - 09 - Specialised Audio Models', '03 - SAL - Prayer/INT-SAL-07/INT-SAL-07 - 09 - Specialised Audio Models', ACADEMY_DRIVE_DOC_MIME, 'INT-SAL-07', 'audio_model'],
    ['INT-SAL-09 - 09 - Decision Chart', '03 - SAL - Prayer/INT-SAL-09/INT-SAL-09 - 09 - Decision Chart', ACADEMY_DRIVE_DOC_MIME, 'INT-SAL-09', 'visual'],
    ['INT-SAL-13 - 09 - Decision Chart', '03 - SAL - Prayer/INT-SAL-13/INT-SAL-13 - 09 - Decision Chart', ACADEMY_DRIVE_DOC_MIME, 'INT-SAL-13', 'visual'],
    ['ADV-FST-01 - 09 - Decision Comparison', '04 - FST - Fasting/ADV-FST-01/ADV-FST-01 - 09 - Decision Comparison', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-01', 'visual'],
    ['ADV-FST-02 - 09 - Case Matrix', '04 - FST - Fasting/ADV-FST-02/ADV-FST-02 - 09 - Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-02', 'visual'],
    ['ADV-FST-03 - 09 - Timeline Case Matrix', '04 - FST - Fasting/ADV-FST-03/ADV-FST-03 - 09 - Timeline Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-03', 'visual'],
    ['ADV-FST-04 - 09 - Table Analysis', '04 - FST - Fasting/ADV-FST-04/ADV-FST-04 - 09 - Table Analysis', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-04', 'visual'],
    ['ADV-FST-05 - 09 - Case Matrix', '04 - FST - Fasting/ADV-FST-05/ADV-FST-05 - 09 - Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-05', 'visual'],
    ['ADV-FST-06 - 09 - Medical Referral Card', '04 - FST - Fasting/ADV-FST-06/ADV-FST-06 - 09 - Medical Referral Card', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-06', 'visual'],
    ['ADV-FST-07 - 09 - Case Matrix', '04 - FST - Fasting/ADV-FST-07/ADV-FST-07 - 09 - Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-07', 'visual'],
    ['ADV-FST-08 - 09 - Referral Flow', '04 - FST - Fasting/ADV-FST-08/ADV-FST-08 - 09 - Referral Flow', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-08', 'visual'],
    ['ADV-FST-09 - 09 - Case Matrix', '04 - FST - Fasting/ADV-FST-09/ADV-FST-09 - 09 - Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-09', 'visual'],
    ['ADV-FST-10 - 09 - Educational Simulation', '04 - FST - Fasting/ADV-FST-10/ADV-FST-10 - 09 - Educational Simulation', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-10', 'visual'],
    ['ADV-FST-11 - 09 - Classification Calendar', '04 - FST - Fasting/ADV-FST-11/ADV-FST-11 - 09 - Classification Calendar', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-11', 'visual'],
    ['ADV-FST-12 - 09 - Research Worksheet', '04 - FST - Fasting/ADV-FST-12/ADV-FST-12 - 09 - Research Worksheet', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-12', 'visual'],
    ['ADV-FST-12 - 11 - Research Project P01', '04 - FST - Fasting/ADV-FST-12/ADV-FST-12 - 11 - Research Project P01', ACADEMY_DRIVE_DOC_MIME, 'ADV-FST-12', 'research_project'],
    ['INT-FST-03 - 09 - Timeline & Media', '04 - FST - Fasting/INT-FST-03/INT-FST-03 - 09 - Timeline & Media', ACADEMY_DRIVE_DOC_MIME, 'INT-FST-03', 'visual'],
    ['INT-FST-08 - 09 - Case Table & Media', '04 - FST - Fasting/INT-FST-08/INT-FST-08 - 09 - Case Table & Media', ACADEMY_DRIVE_DOC_MIME, 'INT-FST-08', 'visual'],
    ['ADV-ZAK-01 - 09 - Ownership Classification', '05 - ZAK - Zakah/ADV-ZAK-01/ADV-ZAK-01 - 09 - Ownership Classification', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-01', 'visual'],
    ['ADV-ZAK-02 - 09 - Hypothetical Budget Matrix', '05 - ZAK - Zakah/ADV-ZAK-02/ADV-ZAK-02 - 09 - Hypothetical Budget Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-02', 'visual'],
    ['ADV-ZAK-03 - 09 - Hypothetical Balance Timeline', '05 - ZAK - Zakah/ADV-ZAK-03/ADV-ZAK-03 - 09 - Hypothetical Balance Timeline', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-03', 'visual'],
    ['ADV-ZAK-04 - 09 - Guardianship Case Matrix', '05 - ZAK - Zakah/ADV-ZAK-04/ADV-ZAK-04 - 09 - Guardianship Case Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-04', 'visual'],
    ['ADV-ZAK-07 - 09 - Hypothetical Shop Balance Sheet', '05 - ZAK - Zakah/ADV-ZAK-07/ADV-ZAK-07 - 09 - Hypothetical Shop Balance Sheet', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-07', 'visual'],
    ['ADV-ZAK-08 - 09 - Synthetic Financial Report', '05 - ZAK - Zakah/ADV-ZAK-08/ADV-ZAK-08 - 09 - Synthetic Financial Report', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-08', 'visual'],
    ['ADV-ZAK-09 - 09 - Property Case Comparison', '05 - ZAK - Zakah/ADV-ZAK-09/ADV-ZAK-09 - 09 - Property Case Comparison', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-09', 'visual'],
    ['ADV-ZAK-10 - 09 - Selected Zakah Schedules', '05 - ZAK - Zakah/ADV-ZAK-10/ADV-ZAK-10 - 09 - Selected Zakah Schedules', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-10', 'visual'],
    ['ADV-ZAK-11 - 09 - Classification and Referral Matrix', '05 - ZAK - Zakah/ADV-ZAK-11/ADV-ZAK-11 - 09 - Classification and Referral Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-11', 'visual'],
    ['ADV-ZAK-12 - 09 - Recipient Case Cards', '05 - ZAK - Zakah/ADV-ZAK-12/ADV-ZAK-12 - 09 - Recipient Case Cards', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-12', 'visual'],
    ['ADV-ZAK-13 - 09 - Disbursement Workflow', '05 - ZAK - Zakah/ADV-ZAK-13/ADV-ZAK-13 - 09 - Disbursement Workflow', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-13', 'visual'],
    ['ADV-ZAK-14 - 09 - Giving Types Comparison', '05 - ZAK - Zakah/ADV-ZAK-14/ADV-ZAK-14 - 09 - Giving Types Comparison', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-14', 'visual'],
    ['ADV-ZAK-15 - 06 - Research Project Brief and Model Answer', '05 - ZAK - Zakah/ADV-ZAK-15/ADV-ZAK-15 - 06 - Research Project Brief and Model Answer', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-15', 'research_project'],
    ['ADV-ZAK-15 - 09 - Project Dataset and Worksheet', '05 - ZAK - Zakah/ADV-ZAK-15/ADV-ZAK-15 - 09 - Project Dataset and Worksheet', ACADEMY_DRIVE_DOC_MIME, 'ADV-ZAK-15', 'visual'],
    ['ADV-HAJ-01 - 09 - Ability Case Cards', '06 - HAJ - Hajj and Umrah/ADV-HAJ-01/ADV-HAJ-01 - 09 - Ability Case Cards', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-01', 'visual'],
    ['ADV-HAJ-02 - 09 - Proxy Pilgrimage Case Table', '06 - HAJ - Hajj and Umrah/ADV-HAJ-02/ADV-HAJ-02 - 09 - Proxy Pilgrimage Case Table', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-02', 'visual'],
    ['ADV-HAJ-03 - 09 - Fictional Miqat Route', '06 - HAJ - Hajj and Umrah/ADV-HAJ-03/ADV-HAJ-03 - 09 - Fictional Miqat Route', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-03', 'visual'],
    ['ADV-HAJ-04 - 09 - Pilgrimage Types Comparison', '06 - HAJ - Hajj and Umrah/ADV-HAJ-04/ADV-HAJ-04 - 09 - Pilgrimage Types Comparison', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-04', 'visual'],
    ['ADV-HAJ-05 - 09 - Restrictions and Excuses Matrix', '06 - HAJ - Hajj and Umrah/ADV-HAJ-05/ADV-HAJ-05 - 09 - Restrictions and Excuses Matrix', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-05', 'visual'],
    ['ADV-HAJ-06 - 11 - Video Script AR EN and Storyboard', '06 - HAJ - Hajj and Umrah/ADV-HAJ-06/ADV-HAJ-06 - 11 - Video Script AR EN and Storyboard', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-06', 'video_storyboard'],
    ['ADV-HAJ-06 - 12 - Captions AR EN Draft', '06 - HAJ - Hajj and Umrah/ADV-HAJ-06/ADV-HAJ-06 - 12 - Captions AR EN Draft', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-06', 'caption_draft'],
    ['ADV-HAJ-07 - 09 - Alternative Paths', '06 - HAJ - Hajj and Umrah/ADV-HAJ-07/ADV-HAJ-07 - 09 - Alternative Paths', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-07', 'visual'],
    ['ADV-HAJ-07 - 11 - Video Script AR EN and Storyboard', '06 - HAJ - Hajj and Umrah/ADV-HAJ-07/ADV-HAJ-07 - 11 - Video Script AR EN and Storyboard', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-07', 'video_storyboard'],
    ['ADV-HAJ-07 - 12 - Captions AR EN Draft', '06 - HAJ - Hajj and Umrah/ADV-HAJ-07/ADV-HAJ-07 - 12 - Captions AR EN Draft', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-07', 'caption_draft'],
    ['ADV-HAJ-08 - 09 - Comparative Timeline', '06 - HAJ - Hajj and Umrah/ADV-HAJ-08/ADV-HAJ-08 - 09 - Comparative Timeline', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-08', 'visual'],
    ['ADV-HAJ-08 - 11 - Video Script AR EN and Storyboard', '06 - HAJ - Hajj and Umrah/ADV-HAJ-08/ADV-HAJ-08 - 11 - Video Script AR EN and Storyboard', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-08', 'video_storyboard'],
    ['ADV-HAJ-08 - 12 - Captions AR EN Draft', '06 - HAJ - Hajj and Umrah/ADV-HAJ-08/ADV-HAJ-08 - 12 - Captions AR EN Draft', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-08', 'caption_draft'],
    ['ADV-HAJ-09 - 09 - Sequence Simulation', '06 - HAJ - Hajj and Umrah/ADV-HAJ-09/ADV-HAJ-09 - 09 - Sequence Simulation', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-09', 'visual'],
    ['ADV-HAJ-09 - 11 - Video Script AR EN and Storyboard', '06 - HAJ - Hajj and Umrah/ADV-HAJ-09/ADV-HAJ-09 - 11 - Video Script AR EN and Storyboard', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-09', 'video_storyboard'],
    ['ADV-HAJ-09 - 12 - Captions AR EN Draft', '06 - HAJ - Hajj and Umrah/ADV-HAJ-09/ADV-HAJ-09 - 12 - Captions AR EN Draft', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-09', 'caption_draft'],
    ['ADV-HAJ-11 - 09 - Comparative Cases', '06 - HAJ - Hajj and Umrah/ADV-HAJ-11/ADV-HAJ-11 - 09 - Comparative Cases', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-11', 'visual'],
    ['ADV-HAJ-12 - P01 - Model Answer AR EN', '06 - HAJ - Hajj and Umrah/ADV-HAJ-12/ADV-HAJ-12 - P01 - Model Answer AR EN', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-12', 'research_project'],
    ['ADV-HAJ-12 - P01 - Research Project and Worksheet', '06 - HAJ - Hajj and Umrah/ADV-HAJ-12/ADV-HAJ-12 - P01 - Research Project and Worksheet', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAJ-12', 'research_project'],
    ['ADV-ETH-15 - 11 - Guided Project', '07 - ETH - Ethics and Spiritual Purification/ADV-ETH-15/ADV-ETH-15 - 11 - Guided Project', ACADEMY_DRIVE_DOC_MIME, 'ADV-ETH-15', 'research_project'],
    ['ADV-QUR-15 - 11 - Research Project P01', '08 - QUR - Quranic Sciences/ADV-QUR-15/ADV-QUR-15 - 11 - Research Project P01', ACADEMY_DRIVE_DOC_MIME, 'ADV-QUR-15', 'research_project'],
    ['INT-QUR-05 - 09 - Specialist Audio Model AR EN', '08 - QUR - Quranic Sciences/INT-QUR-05/INT-QUR-05 - 09 - Specialist Audio Model AR EN', ACADEMY_DRIVE_DOC_MIME, 'INT-QUR-05', 'audio_model'],
    ['ADV-HAD-15 - 11 - Research Project', '09 - HAD - Hadith Sciences/ADV-HAD-15/ADV-HAD-15 - 11 - Research Project', ACADEMY_DRIVE_DOC_MIME, 'ADV-HAD-15', 'research_project'],
    ['ADV-USL-20 - 09 - Comparative Table', '10 - USL - Usul al-Fiqh and Legal Maxims/ADV-USL-20/ADV-USL-20 - 09 - Comparative Table', ACADEMY_DRIVE_DOC_MIME, 'ADV-USL-20', 'visual'],
    ['ADV-USL-20 - 11 - Research Project', '10 - USL - Usul al-Fiqh and Legal Maxims/ADV-USL-20/ADV-USL-20 - 11 - Research Project', ACADEMY_DRIVE_DOC_MIME, 'ADV-USL-20', 'research_project'],
    ['INT-USL-07 - 09 - Comparison', '10 - USL - Usul al-Fiqh and Legal Maxims/INT-USL-07/INT-USL-07 - 09 - Comparison', ACADEMY_DRIVE_DOC_MIME, 'INT-USL-07', 'visual'],
    ['INT-USL-10 - 09 - Comparison', '10 - USL - Usul al-Fiqh and Legal Maxims/INT-USL-10/INT-USL-10 - 09 - Comparison', ACADEMY_DRIVE_DOC_MIME, 'INT-USL-10', 'visual'],
    ['Advanced Production Tracker', 'Advanced Production Tracker', ACADEMY_DRIVE_DOC_MIME, null, 'production_tracker'],
    ['Foundation Production Tracker', 'Foundation Production Tracker', ACADEMY_DRIVE_DOC_MIME, null, 'production_tracker'],
    ['Intermediate Production Tracker', 'Intermediate Production Tracker', ACADEMY_DRIVE_DOC_MIME, null, 'production_tracker'],
] as [$name, $path, $mime, $lesson, $part]) {
    [$l, $p, $why, $media] = academyDriveClassify($name, $mime, $path);
    acd($l === $lesson && $p === $part && $media === null, "supplemental classify {$name}: " . json_encode([$l, $p, $why], JSON_UNESCAPED_UNICODE));
}
foreach ([
    ['ADV-AQD-01 - 09 - Unknown draft', ACADEMY_DRIVE_DOC_MIME],
    ['ADV-AQD-01 - unrelated slides', 'application/vnd.google-apps.presentation'],
    ['Random Production Tracker', ACADEMY_DRIVE_DOC_MIME],
] as [$name, $mime]) {
    [, $p] = academyDriveClassify($name, $mime);
    acd($p === 'other', "unknown source still requires review: {$name}");
}
// Supplemental materials are neither imported lesson parts nor media.
require_once __DIR__ . '/../admin/academy-drive-import.php';
foreach (['visual', 'visual_presentation', 'research_project', 'audio_model', 'video_storyboard', 'caption_draft', 'production_tracker'] as $p) {
    acd(!in_array($p, ACADEMY_IMPORT_PARTS, true), "supplemental part must not change lesson imports: {$p}");
}

// Scan with a tiny call budget: it must resume across calls and finish.
$job = academyDriveScanStart($db, $root, 'user:1');
$steps = 0;
do {
    $j = academyDriveScanStep($db, $drive, $job, 1);
    $steps++;
} while ($j['status'] === 'running' && $steps < 20);
acd($j['status'] === 'done' && $steps > 2, "scan resumed over {$steps} calls");
acd($j['counts']['files'] === 13 && $j['counts']['new'] === 13 && $j['counts']['folders'] === 1, 'counts ' . json_encode($j['counts']));
$inv = academyDriveInventory($db, ['lesson' => 'INT-AQD-01', 'part' => 'quiz']);
acd($inv['total'] === 1 && $inv['items'][0]['file_id'] === 'DOC0000000006' && $inv['items'][0]['path'] === 'INT-AQD-01/INT-AQD-01 - 06 - Quiz', 'inventory path');
acd(academyDriveInventory($db, ['prefix' => 'FND'], 1)['total'] === 2, 'prefix filter and pagination total');
acd(academyDriveInventory($db, [], 3, 3)['items'] !== [] && count(academyDriveInventory($db, [], 3, 3)['items']) === 3, 'paging');
acd(academyDriveSummary($db)['quiz']['new'] === 1, 'summary');

// Re-scan with nothing changed: still "new" until imported; mark one as imported and one changed.
$db->prepare("UPDATE academy_drive_files SET imported_modified = modified_time, state = 'unchanged' WHERE file_id IN ('DOC0000000005','DOC0000000006')")->execute();
$drive->tree[$sub][5] = $doc('DOC0000000006', 'INT-AQD-01 - 06 - Quiz', '2026-12-09T00:00:00Z'); // edited upstream
unset($drive->tree[$sub][4]);                                                                      // quiz sibling deleted upstream
$drive->tree[$sub] = array_values($drive->tree[$sub]);
$job2 = academyDriveScanStart($db, $root, 'user:1');
do { $j = academyDriveScanStep($db, $drive, $job2, 50); } while ($j['status'] === 'running');
$state = static fn(string $id): array => $db->query("SELECT state, removed FROM academy_drive_files WHERE file_id = '{$id}'")->fetch();
acd($state('DOC0000000006')['state'] === 'changed', 'edited upstream is detected as changed');
acd($state('DOC0000000005')['removed'] === 1, 'deleted upstream is marked removed');
acd($j['counts']['removed'] === 1 && $j['counts']['changed'] === 1, 'second scan counts ' . json_encode($j['counts']));

// Transient errors retry with backoff; a hard failure fails the job and is logged.
$flaky = new AcademyFakeDrive($tree);
$flaky->fail["list:{$root}"] = 2;
$sleeps = [];
$tries = 0;
$out = academyDriveRetry(function () use ($flaky, $root, &$tries) { $tries++; return $flaky->listFolder($root, null); }, function (float $s) use (&$sleeps): void { $sleeps[] = $s; });
acd($tries === 3 && count($sleeps) === 2 && $sleeps[1] > $sleeps[0], 'exponential backoff: ' . json_encode($sleeps));
$never = new AcademyFakeDrive($tree);
$never->fail["list:{$root}"] = 99;
try { academyDriveRetry(fn() => $never->listFolder($root, null), fn(float $s) => null); acd(false, 'must give up'); } catch (RuntimeException $e) { acd(str_contains($e->getMessage(), '5 attempts'), 'gives up after 5'); }
$broken = new AcademyFakeDrive([]);
$brokenDrive = new class($broken) implements AcademyDriveClient {
    public function __construct(private AcademyFakeDrive $inner) {}
    public function listFolder(string $folderId, ?string $pageToken): array { throw new RuntimeException('Drive refused the request (HTTP 403)'); }
    public function exportDocument(string $fileId): array { return []; }
    public function downloadTo(string $fileId, string $path, int $maxBytes): int { return 0; }
    public function downloadRange(string $fileId, string $path, int $offset, int $length): int { return 0; }
};
$job3 = academyDriveScanStart($db, $root, 'user:1');
$j = academyDriveScanStep($db, $brokenDrive, $job3);
acd($j['status'] === 'failed' && str_contains($j['error'], '403'), 'hard failure recorded');
acd(count(array_filter(academyJobLogLines($db, $job3), fn($l) => $l['level'] === 'error')) === 1, 'failure logged per job');

// Jobs are listed, pageable and independent logs.
acd(count(academyJobList($db, 2)) === 2 && count(academyJobList($db, 10, 0, 'scan')) === 3, 'job list');
acd(academyJobLogLines($db, $job)[0]['message'] === 'created scan job', 'per-job log');

// Invalid ids never reach a URL.
try { academyDriveScanStart($db, "x'; drop", 'u'); acd(false, 'bad id'); } catch (InvalidArgumentException $e) { acd(true, 'ok'); }
$g = new AcademyGoogleDrive(['type' => 'service_account', 'client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => 'k'], fn() => [200, '{}']);
try { $g->listFolder("a' or '1'='1", null); acd(false, 'bad folder id'); } catch (InvalidArgumentException $e) { acd(true, 'ok'); }

// Google client: signs a real RS256 assertion with the least-privilege scope, calls only Google hosts, caches the token.
$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($res, $pem);
$public = openssl_pkey_get_details($res)['key'];
$requests = [];
$http = function (string $method, string $url, array $headers, ?string $body, ?string $sink) use (&$requests, $root): array {
    $requests[] = [$method, $url, $headers, $body];
    if (str_contains($url, 'oauth2.googleapis.com')) return [200, json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
    return [200, json_encode(['files' => [['id' => 'DOC0000000001', 'name' => 'n', 'mimeType' => 'text/plain']], 'nextPageToken' => null])];
};
$real = new AcademyGoogleDrive(['type' => 'service_account', 'client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => $pem], $http);
$assertion = $real->assertion(1_800_000_000);
[$h, $c, $sig] = explode('.', $assertion);
$claims = json_decode(base64_decode(strtr($c, '-_', '+/')), true);
acd($claims['scope'] === ACADEMY_DRIVE_SCOPE && $claims['aud'] === 'https://oauth2.googleapis.com/token' && $claims['exp'] - $claims['iat'] === 3600, 'claims');
acd(openssl_verify("{$h}.{$c}", base64_decode(strtr($sig, '-_', '+/')), $public, OPENSSL_ALGO_SHA256) === 1, 'signature verifies');
$real->listFolder($root, null);
$real->listFolder($root, null);
$tokenCalls = count(array_filter($requests, fn($r) => str_contains($r[1], 'oauth2')));
acd($tokenCalls === 1, 'token cached');
acd(str_contains($requests[1][1], 'supportsAllDrives=true') && in_array('Authorization: Bearer tok', $requests[1][2], true), 'bearer on list');
acd(strpos(json_encode($requests), 'BEGIN PRIVATE KEY') === false, 'key never sent anywhere');

// Setup status says what is missing without revealing secrets.
// The default key place is the private folder next to library.sqlite3, never the web root.
if (function_exists('storage') && getenv('MADAR_DRIVE_CREDENTIALS') === false && !defined('ACADEMY_DRIVE_CREDENTIALS')) {
    acd(academyDriveCredentialsPath() === rtrim(storage(), '/') . '/drive-service-account.json', 'default key path is the private storage folder');
}
$none = academyDriveSetupStatus('/nonexistent/key.json');
acd($none['configured'] === false, 'not configured');
$keyFile = tempnam(sys_get_temp_dir(), 'dk');
file_put_contents($keyFile, json_encode(['type' => 'service_account', 'client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => $pem]));
chmod($keyFile, 0644);
$ok = academyDriveSetupStatus($keyFile);
acd($ok['configured'] === true && $ok['shareWith'] === 'svc@x.iam.gserviceaccount.com' && $ok['warning'] !== '' && !str_contains(json_encode($ok), 'PRIVATE'), 'setup status, no secrets, warns on perms');
chmod($keyFile, 0600);
acd(academyDriveSetupStatus($keyFile)['warning'] === '', 'no warning at 0600');
unlink($keyFile);
echo "Academy drive tests passed\n";
