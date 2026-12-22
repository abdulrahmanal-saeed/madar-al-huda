<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-feed-v3.php';
require __DIR__ . '/../admin/academy-curriculum.php';

/*
 * M4-01 / REQ-044: a versioned curriculum with optional units.
 * Synthetic data only. The point of every case is the same: adding, changing and withdrawing an optional unit must
 * leave everything an installed app reads, and every learner's required path, exactly as it was.
 */
function acu(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function acuReject(callable $work, string $needle, string $label): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        acu(str_contains($error->getMessage(), $needle), $label . ': wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a rejection for ' . $label);
}

$file = tempnam(sys_get_temp_dir(), 'acu') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$editor = ['id' => 2, 'role' => 'editor'];
$save = static fn (string $kind, array $body) => academySave($db, $kind, $body, 0, 'user:9');
$publish = static function (string $kind, string $id) use ($db, $owner): void {
    academyPublish($db, $owner, $kind, $id, (int) academyItem($db, $kind, $id)['revision']);
};
$lesson = static fn (string $id, string $level, string $track): array => ['id' => $id, 'level' => $level, 'track' => $track,
    'title' => ['ar' => 'عنوان ' . $id, 'en' => 'Title ' . $id],
    'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص ' . $id, 'en' => 'Text ' . $id]]]];
$question = static fn (string $id, string $answer, array $eligible): array => ['id' => $id, 'type' => 'multiple_choice',
    'prompt' => ['ar' => 'سؤال ' . $id, 'en' => 'Q ' . $id],
    'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]],
    'answer' => $answer, 'feedback' => ['correct' => ['ar' => 'صحيح', 'en' => 'ok'], 'incorrect' => ['ar' => 'خطأ', 'en' => 'no']],
    'eligibleFor' => $eligible];

// ---- The existing academy: a returning learner's world (published) plus two optional-unit drafts.
foreach ([['FND-AQD-01', 'FND', 'AQD'], ['FND-AQD-02', 'FND', 'AQD'], ['FND-AQD-03', 'FND', 'AQD'], ['FND-PUR-01', 'FND', 'PUR'], ['INT-AQD-01', 'INT', 'AQD']] as [$id, $level, $track]) {
    $save('lesson', $lesson($id, $level, $track));
}
$save('question', $question('FND-AQD-01-Q01', 'O02', ['lesson_quiz', 'course_exam']));
$save('quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01'], 'questionCount' => 1, 'passMark' => 1]);
$save('exam', ['id' => 'FND-AQD-EXAM', 'level' => 'FND', 'track' => 'AQD', 'questionCount' => 1, 'passMark' => 1, 'questionIds' => ['FND-AQD-01-Q01']]);
foreach (['lesson' => ['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03', 'FND-PUR-01', 'INT-AQD-01'], 'question' => ['FND-AQD-01-Q01'], 'quiz' => ['FND-AQD-01-QUIZ'], 'exam' => ['FND-AQD-EXAM']] as $kind => $ids) {
    foreach ($ids as $id) $publish($kind, $id);
}
// New lessons for the optional units. They exist only as drafts, so the legacy projection cannot contain them.
foreach ([['FND-AQD-101', 'FND', 'AQD'], ['FND-AQD-102', 'FND', 'AQD'], ['FND-AQD-103', 'FND', 'AQD'], ['FND-PUR-101', 'FND', 'PUR']] as [$id, $level, $track]) {
    $save('lesson', $lesson($id, $level, $track));
}
$save('question', $question('FND-AQD-101-Q01', 'O01', ['lesson_quiz']));

$legacy0 = academyCurriculumLegacyFingerprint($db);
$core0 = academyCurriculumCoreHash($db);
$manifest0 = libraryV2Json(academyV3Manifest($db));
acu(strlen($legacy0) === 64 && strlen($core0) === 64, 'baseline fingerprints');
acu(academyCurriculumLiveProjection($db) === null, 'nothing is published to start with');
$count = static fn (string $table): int => (int) $db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();

$unit = static fn (string $key, array $lessons, array $extra = []): array => $extra + ['key' => $key, 'level' => 'FND', 'track' => 'AQD',
    'title' => ['ar' => 'وحدة ' . $key, 'en' => 'Unit ' . $key], 'after' => 'FND-AQD-02', 'requires' => [], 'lessons' => $lessons];

// ---- 1. Only the owner works on the curriculum.
acuReject(fn () => academyCurriculumOpenDraft($db, $editor), 'role may not', 'editor cannot open a draft');
acuReject(fn () => academyCurriculumPreview($db, $editor, 1, 'publish'), 'role may not', 'editor cannot preview');

// ---- 2. A draft starts empty and changes nothing live.
$draft = academyCurriculumOpenDraft($db, $owner);
acu($draft['status'] === 'draft' && (int) $draft['revision'] === 1, 'open draft');
acu((int) academyCurriculumOpenDraft($db, $owner)['version'] === (int) $draft['version'], 'one open draft at a time');
$version = (int) $draft['version'];
acu(academyCurriculumLegacyFingerprint($db) === $legacy0 && academyCurriculumLiveProjection($db) === null, 'a draft changes nothing live');

// ---- 3. Validation: every way a unit can be wrong is refused, with nothing saved.
$rev = 1;
$bad = [
    'unit : the key' => $unit('Bad Key', ['FND-AQD-101']),
    'does not exist' => $unit('missing-ref', ['FND-AQD-109']),
    'already part of the required path' => $unit('legacy-lesson', ['FND-AQD-02']),
    'must be numbered' => $unit('low-number', ['FND-AQD-03'], ['after' => null]),
    'is not in FND-AQD' => $unit('wrong-track', ['FND-PUR-101']),
    'not a lesson id' => $unit('not-lesson', ['FND-AQD-101-Q01']),
    'at least one lesson' => $unit('empty-unit', []),
    'Arabic and English' => $unit('no-title', ['FND-AQD-101'], ['title' => ['ar' => 'عنوان', 'en' => '']]),
    'is not a published lesson' => $unit('bad-after', ['FND-AQD-101'], ['after' => 'FND-AQD-03-X']),
    'requires nope' => $unit('needs-nope', ['FND-AQD-101'], ['requires' => ['nope']]),
];
foreach ($bad as $needle => $input) {
    acuReject(fn () => academyCurriculumSaveUnit($db, $owner, $version, $rev, $input), $needle === 'unit : the key' ? 'the key must be' : $needle, 'rejects ' . $needle);
}
acu((int) academyCurriculumVersionRow($db, $version)['revision'] === 1 && academyCurriculumUnits(academyCurriculumVersionRow($db, $version)) === [], 'rejections left no partial draft');
acuReject(fn () => academyCurriculumSaveUnit($db, $owner, $version, $rev, $unit('self-need', ['FND-AQD-101'], ['requires' => ['self-need']])), 'requires', 'a unit cannot require itself');

// ---- 4. A good unit pins the lesson revision and hash itself; the request cannot supply them.
$draft = academyCurriculumSaveUnit($db, $owner, $version, $rev, $unit('extra-one', ['FND-AQD-101', 'FND-AQD-102'], ['lessons' => ['FND-AQD-101', 'FND-AQD-102']]));
$units = academyCurriculumUnits($draft);
acu(count($units) === 1 && $units[0]['lessons'][0]['revision'] === 1 && strlen($units[0]['lessons'][0]['hash']) === 64, 'revisions and hashes are pinned by the server');
acu((int) $draft['revision'] === 2, 'draft revision moves');
// Two people editing at once: the second save is refused rather than overwriting.
acuReject(fn () => academyCurriculumSaveUnit($db, $owner, $version, 1, $unit('extra-two', ['FND-AQD-103'])), 'changed while you were editing', 'concurrent edit');
// The same lesson cannot be in two units, and a unit key is never reused for another subject.
acuReject(fn () => academyCurriculumSaveUnit($db, $owner, $version, 2, $unit('extra-two', ['FND-AQD-101'])), 'already in unit extra-one', 'duplicate lesson');
$draft = academyCurriculumSaveUnit($db, $owner, $version, 2, $unit('extra-two', ['FND-AQD-103'], ['requires' => ['extra-one']]));
acuReject(fn () => academyCurriculumSaveUnit($db, $owner, $version, 3, $unit('extra-one', ['FND-PUR-101'], ['level' => 'FND', 'track' => 'PUR', 'after' => null])), 'never reused', 'key reuse for another subject');
// A prerequisite cycle is refused.
acuReject(fn () => academyCurriculumSaveUnit($db, $owner, $version, 3, $unit('extra-one', ['FND-AQD-101', 'FND-AQD-102'], ['requires' => ['extra-two']])), 'cycle', 'prerequisite cycle');
acu((int) academyCurriculumVersionRow($db, $version)['revision'] === 3, 'cycle left the draft alone');

// ---- 5. Legacy publishing cannot sneak an optional lesson into the required path.
acuReject(fn () => academyPublish($db, $owner, 'lesson', 'FND-AQD-101', 1), 'optional unit extra-one', 'legacy publish of a unit lesson');
acuReject(fn () => academyPublish($db, $owner, 'question', 'FND-AQD-101-Q01', 1), 'optional unit extra-one', 'legacy publish of a unit record');
acuReject(fn () => $publish('lesson', 'FND-AQD-103'), 'optional unit extra-two', 'legacy publish through the same helper');
acu(academyItem($db, 'lesson', 'FND-AQD-101')['published_revision'] === null, 'unit lessons stay unpublished the legacy way');

// ---- 6. A missing or tampered pin is refused (the stored revisions are immutable, so only a forged draft could do this).
$row = academyCurriculumVersionRow($db, $version);
$forged = academyCurriculumUnits($row);
$forged[0]['lessons'][0]['revision'] = 9;
acu(in_array(true, array_map(static fn (string $e): bool => str_contains($e, 'not pinned to an existing revision'), academyCurriculumErrors($db, $forged)), true), 'a pin to a missing revision is an error');
$forged = academyCurriculumUnits($row);
$forged[0]['lessons'][0]['hash'] = str_repeat('0', 64);
acu(in_array(true, array_map(static fn (string $e): bool => str_contains($e, 'does not match its pinned hash'), academyCurriculumErrors($db, $forged)), true), 'a wrong hash is an error');

// ---- 7. Diff and simulation: everything legacy and every learner stays exactly the same.
$diff = academyCurriculumDiff($db, $version);
acu($diff['added'] === ['extra-one', 'extra-two'] && $diff['removed'] === [] && $diff['lessonCount'] === 3 && $diff['liveVersion'] === null, 'diff lists the added units');
acu($diff['excludedReaders'] !== [], 'excluded readers are named');
$tablesBefore = [$count('academy_items'), $count('academy_revisions'), $count('academy_curriculum_events')];
$sim = academyCurriculumSimulate($db, $version);
acu($sim['errors'] === [], 'simulation: no errors: ' . implode('|', $sim['errors']));
acu($sim['legacyUnchangedByPublish'] && $sim['legacyUnchangedByWithdraw'], 'simulation: legacy projection identical after publish and after withdraw');
acu($sim['requiredPathUnchanged'] && $sim['learners']['identical'], 'simulation: required path and learners identical');
acu($sim['learners']['before']['new']['nextRequired'] === 'FND-AQD-01' && $sim['learners']['after']['advanced']['completed'] !== [], 'simulation covers a new and an advanced learner');
acu($sim['optionalLessons'] === ['FND-AQD-101', 'FND-AQD-102', 'FND-AQD-103'], 'simulation lists the optional lessons');
acu($sim['rolledBack'] && academyCurriculumVersionRow($db, $version)['status'] === 'draft', 'simulation rolled everything back');
acu([$count('academy_items'), $count('academy_revisions'), $count('academy_curriculum_events')] === $tablesBefore, 'simulation wrote nothing');
acu(academyCurriculumLegacyFingerprint($db) === $legacy0 && libraryV2Json(academyV3Manifest($db)) === $manifest0, 'legacy manifest unchanged by simulation');
acu(academyCurriculumLiveProjection($db) === null, 'simulation published nothing');

// ---- 8. M4-PRE: no token, no publish. A token is single use, short lived, owner bound and tied to what was previewed.
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, ''), 'المعاينة مفقودة', 'publish without a confirmation');
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, str_repeat('a', 48)), 'غير معروفة', 'publish with an invented token');
$preview = academyCurriculumPreview($db, $owner, $version, 'publish');
acu($preview['simulation']['ok'] && $preview['confirmation'] !== null && strlen($preview['confirmation']['token']) === 48, 'preview issues a confirmation');
acuReject(fn () => academyCurriculumPublish($db, ['id' => 3, 'role' => 'owner'], $version, $preview['confirmation']['token']), 'مستخدمًا آخر', 'confirmation belongs to the owner who asked');
acuReject(fn () => m4PreviewConsume($db, 'user:1', $preview['confirmation']['token'], ACADEMY_CURRICULUM_DOMAIN, (string) $version, 'publish',
    academyCurriculumPreviewParts($db, $version, 'publish'), time() + M4_PREVIEW_TTL + 5), 'انتهت صلاحية', 'confirmation expires');
// Stale preview: anything that moves the draft invalidates the confirmation.
$stale = $preview['confirmation']['token'];
$draft = academyCurriculumRemoveUnit($db, $owner, $version, 3, 'extra-two');
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, $stale), 'تغيّر شيء منذ المعاينة', 'stale preview after a draft edit');
$draft = academyCurriculumSaveUnit($db, $owner, $version, (int) $draft['revision'], $unit('extra-two', ['FND-AQD-103'], ['requires' => ['extra-one']]));
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, $stale), 'تغيّر شيء منذ المعاينة', 'still stale after restoring the same content (revision moved)');
// A change to the lessons the draft was based on also invalidates it (concurrent edit by someone else on the live side).
$preview = academyCurriculumPreview($db, $owner, $version, 'publish');
$token = $preview['confirmation']['token'];
$save('lesson', $lesson('FND-AQD-04', 'FND', 'AQD'));
$publish('lesson', 'FND-AQD-04');
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, $token), 'تغيّر شيء منذ المعاينة', 'live base moved after the preview');
acu(academyCurriculumPublished($db) === null, 'a refused publish published nothing');
// A cancelled preview cannot be used.
$legacy1 = academyCurriculumLegacyFingerprint($db);
$preview = academyCurriculumPreview($db, $owner, $version, 'publish');
acu(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token']), 'cancel works');
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, $preview['confirmation']['token']), 'أُلغيت', 'cancelled confirmation');
acu(academyCurriculumLegacyFingerprint($db) === $legacy1 && academyCurriculumPublished($db) === null, 'cancel left no trace on the content');
// The draft is now based on an older core: re-saving a unit re-bases it, which is what the owner is asked to do.
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, academyCurriculumPreview($db, $owner, $version, 'publish')['confirmation']['token']), 'changed since this draft was written', 'base hash guard');
$draft = academyCurriculumVersionRow($db, $version);
$draft = academyCurriculumSaveUnit($db, $owner, $version, (int) $draft['revision'], $unit('extra-one', ['FND-AQD-101', 'FND-AQD-102']));
$legacy1 = academyCurriculumLegacyFingerprint($db);
$manifest1 = libraryV2Json(academyV3Manifest($db));

// ---- 9. Publish: only the additive projection changes.
$preview = academyCurriculumPreview($db, $owner, $version, 'publish');
acu($preview['confirmation'] !== null, 'preview after re-base');
$done = academyCurriculumPublish($db, $owner, $version, $preview['confirmation']['token']);
acu($done['status'] === 'published' && $done['units'] === 2, 'published');
acuReject(fn () => academyCurriculumPublish($db, $owner, $version, $preview['confirmation']['token']), 'Only the open draft', 'cannot publish twice');
$projection = academyCurriculumLiveProjection($db);
acu($projection !== null && count($projection['units']) === 2 && $projection['schema'] === 1, 'projection for compatible readers');
acu(!str_contains(json_encode($projection), 'Text FND-AQD-101'), 'the projection carries ids and pins, not lesson bodies');
acu(academyCurriculumLegacyFingerprint($db) === $legacy1 && libraryV2Json(academyV3Manifest($db)) === $manifest1, 'legacy projections byte-identical after publish');
acu(academyItem($db, 'lesson', 'FND-AQD-101')['published_revision'] === null, 'optional lessons were not published the legacy way');
$outline = academyV3Outline($db);
acu(!in_array('FND-AQD-101', array_column($outline['outline'], 'id'), true), 'the legacy outline has no optional lesson');
// Old-reader view: the required path of a returning learner is unchanged.
$learners = academyCurriculumLearners(academyCurriculumCore($db));
acu($learners['advanced']['nextRequired'] !== null && !in_array('FND-AQD-101', $learners['advanced']['requiredLessons'], true), 'optional lessons are not required');

// ---- 10. Editing the next version while one is live: the draft starts from the live units; the live version is untouched.
$next = academyCurriculumOpenDraft($db, $owner);
acu((int) $next['version'] !== $version && count(academyCurriculumUnits($next)) === 2, 'new draft starts from the live units');
$before = academyCurriculumLiveProjection($db);
$next = academyCurriculumRemoveUnit($db, $owner, (int) $next['version'], (int) $next['revision'], 'extra-two');
acu(academyCurriculumLiveProjection($db) === $before, 'editing a draft does not touch the live projection');
$diff = academyCurriculumDiff($db, (int) $next['version']);
acu($diff['removed'] === ['extra-two'] && $diff['added'] === [] && $diff['liveVersion'] === $version, 'diff against live shows the removed unit');
acuReject(fn () => academyCurriculumWithdraw($db, $owner, 'f' . str_repeat('0', 47)), 'غير معروفة', 'withdraw needs a real confirmation');
academyCurriculumDiscard($db, $owner, (int) $next['version'], (int) academyCurriculumVersionRow($db, (int) $next['version'])['revision']);
acu(academyCurriculumDraft($db) === null && academyCurriculumLiveProjection($db) === $before, 'discarding a draft leaves the live version');

// ---- 10b. M4-R05: discarding needs the revision the window saw; a discarded draft's confirmations die with it.
$late = academyCurriculumOpenDraft($db, $owner);
$lateVersion = (int) $late['version'];
$lateOld = (int) $late['revision'];
$latePreview = academyCurriculumPreview($db, $owner, $lateVersion, 'publish');
acu($latePreview['confirmation'] !== null, 'a draft with no change can be previewed');
$late = academyCurriculumRemoveUnit($db, $owner, $lateVersion, $lateOld, 'extra-two');   // another window moves it on
acuReject(fn () => academyCurriculumDiscard($db, $owner, $lateVersion, $lateOld), 'changed while you were looking', 'a window holding an old revision cannot discard newer edits');
acu(academyCurriculumDraft($db) !== null && count(academyCurriculumUnits(academyCurriculumDraft($db))) === 1, 'the refused discard kept the newer edits');
academyCurriculumDiscard($db, $owner, $lateVersion, (int) $late['revision']);
acu((int) $db->query("SELECT COUNT(*) FROM m4_preview_confirmations WHERE domain = 'academy.curriculum' AND subject = '{$lateVersion}' AND revoked_at IS NOT NULL")->fetchColumn() === 1, 'discarding revoked the unused confirmation of that draft');
acuReject(fn () => academyCurriculumPublish($db, $owner, $lateVersion, $latePreview['confirmation']['token']), '', 'the discarded draft can no longer be published with its old confirmation');
$recreated = academyCurriculumOpenDraft($db, $owner);
acu((int) $recreated['version'] > $lateVersion, 'a recreated draft is a new version number (never reused)');
academyCurriculumDiscard($db, $owner, (int) $recreated['version'], (int) $recreated['revision']);

// ---- 11. Withdraw (rollback): its own confirmation, and a publish confirmation cannot be reused for it.
$legacy2 = academyCurriculumLegacyFingerprint($db);
$crossToken = m4PreviewIssue($db, 'user:1', ACADEMY_CURRICULUM_DOMAIN, (string) $version, 'publish', academyCurriculumPreviewParts($db, $version, 'publish'))['token'];
acuReject(fn () => academyCurriculumWithdraw($db, $owner, $crossToken), 'تخص تغييرًا آخر', 'a publish confirmation cannot withdraw');
$withdrawPreview = academyCurriculumPreview($db, $owner, $version, 'withdraw');
acu($withdrawPreview['confirmation'] !== null && $withdrawPreview['diff']['removed'] === ['extra-one', 'extra-two'], 'withdraw preview names what disappears');
acuReject(fn () => academyCurriculumWithdraw($db, ['id' => 2, 'role' => 'editor'], $withdrawPreview['confirmation']['token']), 'role may not', 'editor cannot withdraw');
$gone = academyCurriculumWithdraw($db, $owner, $withdrawPreview['confirmation']['token']);
acu($gone['status'] === 'archived' && academyCurriculumLiveProjection($db) === null, 'withdrawn: no projection');
acu(academyCurriculumLegacyFingerprint($db) === $legacy2, 'legacy projections identical after withdraw');
acuReject(fn () => academyCurriculumWithdraw($db, $owner, $withdrawPreview['confirmation']['token']), 'Nothing is published', 'cannot withdraw twice');
$row = academyCurriculumVersionRow($db, $version);
acu($row['status'] === 'archived' && $row['published_at'] !== null && $row['withdrawn_at'] !== null && $row['withdrawn_by'] === 'user:1', 'history keeps who and when');
$events = $db->query('SELECT event FROM academy_curriculum_events WHERE version = ' . $version . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
acu(in_array('published', $events, true) && in_array('withdrawn', $events, true) && $events[0] === 'draft_opened', 'the audit trail is complete');
acuReject(fn () => $db->exec("UPDATE academy_curriculum_events SET detail = 'x'"), 'immutable', 'the audit trail cannot be edited');
$fresh = academyCurriculumOpenDraft($db, $owner);
acu(academyCurriculumUnits($fresh) === [] && (int) $fresh['version'] !== $version, 'after a withdrawal a new draft starts empty');

// ---- 12. A database written before this schema opens cleanly and keeps every legacy fact.
$legacy3 = academyCurriculumLegacyFingerprint($db);
// Its own file and connection: Xdebug keeps the statements of recent exceptions open, and an open statement blocks DROP TABLE.
copy($file, $file . '.old');
$db = new PDO('sqlite:' . $file . '.old', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['academy_curriculum_events', 'academy_curriculum_versions', 'academy_unit_keys'] as $table) $db->exec("DROP TABLE {$table}");
$db->exec('DELETE FROM academy_migrations WHERE version = 14');
acu(academyCurriculumReservedLessons($db) === [], 'no curriculum tables means nothing is reserved');
academyAssertNotOptionalUnit($db, 'FND-AQD-101');
academyMigrate($db);
acu(academyCurriculumTablesExist($db) && academyCurriculumLegacyFingerprint($db) === $legacy3, 'migration adds the tables and changes no legacy fact');
academyMigrate($db);
acu((int) $db->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION && ACADEMY_SCHEMA_VERSION >= 14, 'migration is idempotent');
acu(count(m4PreviewCoverage()) >= 8 && m4PreviewCoverage()[0]['status'] === 'bound', 'coverage table lists the bound action');
unset($db);
@unlink($file . '.old');
@unlink($file);
echo "academy curriculum: all checks passed\n";
