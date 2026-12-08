<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/academy-drive-import.php';
require_once __DIR__ . '/../admin/academy-activity-backfill.php';

/*
 * Activity backfill over lessons whose activity was kept only as internal text: dry run with a token, commit only
 * with that token, idempotent, missing-only, selected lessons, a person's edit never overwritten, the lesson and its
 * publication untouched, open activities ungraded with no key made up. Synthetic wording only.
 */
function abf(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/acdb-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$n = 'NORMAL_TEXT';
$lesson = static fn (string $id, ?array $raw): array => ['id' => $id, 'title' => ['ar' => 'درس تجريبي', 'en' => 'Sample lesson'],
    'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'فقرة.', 'en' => 'Paragraph.']]]] + ($raw === null ? [] : ['internal' => ['activityRaw' => $raw]]);
$open = [['TITLE', 'نشاط'], [$n, 'ADV-AQD-02-A01 • مشروع بحثي / Research project'], [$n, 'اقرأ ثم أجب. Read, then answer.'],
    [$n, '1. ما الفكرة؟ / What is the idea?'], [$n, 'الإجابة النموذجية: الفكرة كما وردت في النص.']];
$keyed = [[$n, 'ADV-AQD-03-A01 • مطابقة / Matching'], [$n, 'صل بين العمودين.']];
academySave($db, 'lesson', $lesson('ADV-AQD-02', $open), 0, 'mcp-key:1');
academySave($db, 'lesson', $lesson('ADV-AQD-03', $keyed), 0, 'mcp-key:1');
academySave($db, 'lesson', $lesson('ADV-AQD-04', null), 0, 'mcp-key:1');
// A published lesson keeps its published revision.
$db->exec("UPDATE academy_items SET status = 'published', published_revision = revision WHERE kind = 'lesson' AND id = 'ADV-AQD-02'");
$before = academyItem($db, 'lesson', 'ADV-AQD-02');

// Dry run: nothing saved, a token, the open activity read as written and ungraded.
$dry = academyActivityBackfill($db, ['prefix' => 'ADV-AQD-'], 'mcp-key:9', false);
abf($dry['dryRun'] && !$dry['saved'] && !$dry['published'] && preg_match('/^[a-f0-9]{64}$/', $dry['token']) === 1, 'a dry run returns a token');
abf(academyItem($db, 'activity', 'ADV-AQD-02-A01') === null, 'a dry run saves nothing');
$rows = array_column($dry['lessons'], null, 'lesson');
abf($rows['ADV-AQD-02']['reader'] === 'generic-open' && $rows['ADV-AQD-02']['activities'][0]['gradingMode'] === 'self_assessed', 'open activity, self-assessed against its model answer');
abf($rows['ADV-AQD-03']['activities'][0]['gradingMode'] === 'ungraded' && str_contains(implode('|', $rows['ADV-AQD-03']['warnings']), 'declared matching'), 'declared matching without a key is ungraded and says so');
abf($rows['ADV-AQD-04']['state'] === 'no_source' && $rows['ADV-AQD-04']['code'] === 'SOURCE_NOT_FOUND', 'a lesson with no stored lines is reported, not guessed');
abf($dry['created'] === 2 && $dry['conflicts'] === 0, 'two activities would be created');

// Commit needs the token; a wrong one is refused.
$refused = false;
try { academyActivityBackfill($db, ['prefix' => 'ADV-AQD-'], 'mcp-key:9', true, str_repeat('0', 64)); } catch (InvalidArgumentException) { $refused = true; }
abf($refused && academyItem($db, 'activity', 'ADV-AQD-02-A01') === null, 'a wrong token saves nothing');
$done = academyActivityBackfill($db, ['prefix' => 'ADV-AQD-'], 'mcp-key:9', true, $dry['token']);
abf($done['saved'] && !$done['published'] && $done['created'] === 2, 'the commit saves the two activities');
abf(is_file(ACADEMY_BACKUP_DIR . '/' . $done['backup']) && academyBackupVerify(ACADEMY_BACKUP_DIR . '/' . $done['backup'])['ok'], 'a verified snapshot is taken before the commit writes');
$item = academyItem($db, 'activity', 'ADV-AQD-02-A01');
abf($item !== null && $item['status'] === 'draft' && $item['published_revision'] === null, 'saved as a draft, not published');
$body = academyLatestBody($db, 'activity', 'ADV-AQD-02-A01');
abf(!isset($body['key']) && $body['prompts'][0]['text']['ar'] === 'ما الفكرة؟', 'no key made up; prompt as written');
abf(academyItem($db, 'lesson', 'ADV-AQD-02') == $before, 'the lesson row and its publication are untouched');
abf(!isset(academyActivityPublic($body)['internalLines']), 'provenance stays internal');

// Missing-only: lessons with an activity are skipped. Without it, identical content is unchanged (idempotent).
$again = academyActivityBackfill($db, ['prefix' => 'ADV-AQD-'], 'mcp-key:9', false);
abf($again['created'] === 0 && array_column($again['lessons'], 'state', 'lesson')['ADV-AQD-02'] === 'has_activity', 'missing-only skips lessons with an activity');
$all = academyActivityBackfill($db, ['lessons' => ['ADV-AQD-02'], 'missingOnly' => false], 'mcp-key:9', false);
abf($all['unchanged'] === 1 && $all['created'] === 0 && $all['updated'] === 0, 'a second run changes nothing');

// A person's edit in the dashboard is a conflict, never overwritten.
$edited = $body;
$edited['blocks'][0]['text']['ar'] = 'نص عدّله المالك.';
academySave($db, 'activity', $edited, (int) $item['revision'], 'user:1');
$c = academyActivityBackfill($db, ['lessons' => ['ADV-AQD-02'], 'missingOnly' => false], 'mcp-key:9', false);
abf($c['conflicts'] === 1 && ($c['lessons'][0]['results'][0]['outcome'] ?? '') === 'conflict', 'the owner edit is reported as a conflict');
$c2 = academyActivityBackfill($db, ['lessons' => ['ADV-AQD-02'], 'missingOnly' => false], 'mcp-key:9', true, $c['token']);
abf(academyLatestBody($db, 'activity', 'ADV-AQD-02-A01')['blocks'][0]['text']['ar'] === 'نص عدّله المالك.', 'the owner edit is kept');

// Selected lessons and scope checks.
$one = academyActivityBackfill($db, ['lessons' => ['ADV-AQD-04']], 'mcp-key:9', false);
abf(count($one['lessons']) === 1 && $one['lessons'][0]['lesson'] === 'ADV-AQD-04', 'only the selected lesson is read');
$bad = false;
try { academyActivityBackfill($db, ['prefix' => '%'], 'mcp-key:9', false); } catch (InvalidArgumentException) { $bad = true; }
abf($bad, 'a wildcard prefix is refused');

// From Drive: the caller-supplied reader is used only when nothing is stored.
$fromDrive = academyActivityBackfill($db, ['lessons' => ['ADV-AQD-04'], 'fromDrive' => true], 'mcp-key:9', false, null,
    static fn (string $id): array => [[['id' => "{$id}-A01", 'lessonId' => $id, 'schemaVersion' => 2, 'type' => 'guided_reading',
        'gradingMode' => 'ungraded', 'completionMode' => 'mark_complete', 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'اقرأ.', 'en' => 'Read.']]]]], []]);
abf($fromDrive['created'] === 1 && $fromDrive['lessons'][0]['source'] === 'drive', 'Drive reading fills a lesson with no stored lines');

// Validation of the canonical schema.
abf(academyValidate('activity', ['id' => 'ADV-AQD-02-A02', 'schemaVersion' => 2, 'type' => 'research_project', 'gradingMode' => 'automatic',
    'completionMode' => 'submit_answer', 'prompts' => [['id' => 'P01', 'text' => ['ar' => 'س', 'en' => 'Q']]]]) !== [], 'a research project cannot be graded automatically');
abf(academyValidate('activity', ['id' => 'ADV-AQD-02-A02', 'schemaVersion' => 2, 'type' => 'matching', 'gradingMode' => 'automatic', 'completionMode' => 'submit_answer',
    'items' => [['id' => 'I1', 'text' => ['ar' => 'أ', 'en' => 'a']]], 'categories' => [['id' => 'C1', 'text' => ['ar' => 'ب', 'en' => 'b']]], 'key' => []]) !== [], 'automatic grading needs a key');
abf(academyValidate('activity', ['id' => 'ADV-AQD-02-A02', 'schemaVersion' => 2, 'type' => 'matching', 'gradingMode' => 'automatic', 'completionMode' => 'submit_answer',
    'items' => [['id' => 'I1', 'text' => ['ar' => 'أ', 'en' => 'a']]], 'categories' => [['id' => 'C1', 'text' => ['ar' => 'ب', 'en' => 'b']]], 'key' => ['I1' => ['C9']]]) !== [], 'a key to an unknown target is refused');
abf(academyValidate('activity', ['id' => 'ADV-AQD-02-A02', 'schemaVersion' => 2, 'type' => 'matching', 'gradingMode' => 'automatic', 'completionMode' => 'submit_answer',
    'items' => [['id' => 'I1', 'text' => ['ar' => 'أ', 'en' => 'a']]], 'categories' => [['id' => 'C1', 'text' => ['ar' => 'ب', 'en' => 'b']]], 'key' => ['I1' => ['C1']]]) === [], 'a complete key passes');
abf(academyValidate('activity', ['id' => 'ADV-AQD-02-A02', 'type' => 'matching', 'items' => [], 'key' => []]) === [], 'legacy records keep their former checks');

echo "Academy activity backfill tests passed\n";
