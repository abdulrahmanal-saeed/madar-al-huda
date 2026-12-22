<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-certificates.php';

/*
 * M4-02 / REQ-049: certificate templates use known fields only, never carry a name, never replace the disclaimer, are
 * drafts until previewed and confirmed, and rolling back restores the exact earlier wording. Synthetic wording only.
 */
function acc(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function accRejects(callable $f, string $needle, string $label): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acc(str_contains($e->getMessage(), $needle), "{$label}: wrong reason: " . $e->getMessage()); return; }
    throw new RuntimeException("FAILED: expected a rejection for {$label}");
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$editor = ['id' => 2, 'role' => 'editor'];
$good = ['schema' => 1, 'title' => ['ar' => 'شهادة إتمام', 'en' => 'Certificate of Completion'], 'line' => ['ar' => 'أتم {scope} بتاريخ {date}', 'en' => 'Completed {scope} on {date}'], 'criteria' => ACADEMY_CERTIFICATE_CRITERIA];

// The app's own wording is the one in certificate_content.dart: a drift here would change every certificate unannounced.
$renderer = (string) file_get_contents(__DIR__ . '/../../apps/mobile/lib/features/academy/domain/certificate_content.dart');
acc(str_contains($renderer, "'" . ACADEMY_CERTIFICATE_DEFAULT_TITLE['ar'] . "'") && str_contains($renderer, "'" . ACADEMY_CERTIFICATE_DEFAULT_TITLE['en'] . "'"), 'the default title matches the app');
acc(academyCertificateErrors(academyCertificateDefault()) === [], 'the default template is valid');
acc(academyCertificateErrors($good) === [], 'a good template is valid: ' . implode('|', academyCertificateErrors($good)));

// ---- Validation: every way a template can go wrong, with the reason.
$bad = [
    'field "name" is not allowed' => $good + ['name' => 'x'],
    'personal details never appear' => $good + ['learnerName' => 'x'],
    'the disclaimer is fixed' => $good + ['disclaimer' => ['ar' => 'لا شيء', 'en' => 'none']],
    'field "logoUrl" is not allowed' => $good + ['logoUrl' => 'x'],
    'unknown field {name}' => ['line' => ['ar' => 'يا {name}', 'en' => 'Dear {name}']] + $good,
    'unknown field {email}' => ['title' => ['ar' => 'شهادة {email}', 'en' => 'Certificate']] + $good,
    'unbalanced braces' => ['line' => ['ar' => 'أتم {scope', 'en' => 'Completed {scope']] + $good,
    'markup, links or control' => ['title' => ['ar' => 'شهادة <b>', 'en' => 'Certificate']] + $good,
    'title.en is required' => ['title' => ['ar' => 'شهادة', 'en' => '']] + $good,
    'must be Arabic text' => ['title' => ['ar' => 'Certificate', 'en' => 'Certificate']] + $good,
    'must be English text' => ['title' => ['ar' => 'شهادة', 'en' => 'شهادة']] + $good,
    'both Arabic and English, or neither' => ['line' => ['ar' => 'أتم {scope}', 'en' => '']] + $good,
    'longer than 120' => ['title' => ['ar' => str_repeat('ش', 121), 'en' => 'Certificate']] + $good,
    'needs a newer reader' => ['criteria' => ['track' => 'streak_7_days', 'level' => 'level_final_passed', 'academy' => 'academy_final_passed']] + $good,
    'unknown template schema' => ['schema' => 2] + $good,
];
$bad['markup, links or control '] = ['line' => ['ar' => 'زر https://example.test', 'en' => 'Visit now']] + $good;
foreach ($bad as $needle => $template) {
    $errors = implode(' | ', academyCertificateErrors($template));
    acc(str_contains($errors, trim($needle)), "refuses ({$needle}): {$errors}");
}
$extra = $good;
$extra['criteria']['future'] = 'badge_100_lessons';
acc(str_contains(implode('|', academyCertificateErrors($extra)), 'needs a newer reader'), 'a future achievement criterion is refused with the reason');

// ---- Rendering fills only known fields; the name has no way in.
$render = academyCertificateRender($good, 'ar', ['scope' => 'النطاق', 'date' => '2026-01-01', 'id' => 'MAH-X', 'name' => 'فلان']);
acc($render === ['title' => 'شهادة إتمام', 'line' => 'أتم النطاق بتاريخ 2026-01-01'], 'tokens filled');
acc(!str_contains(json_encode(academyCertificateSamples($good), JSON_UNESCAPED_UNICODE), 'فلان'), 'a name supplied to the renderer never appears in the wording');
$def = academyCertificateRender(null, 'en', ['scope' => 'S', 'date' => 'D', 'id' => 'I']);
acc($def === ['title' => 'Self-study Completion Certificate', 'line' => ''], 'no template: the app\'s own words');

// ---- Owner only; a draft is not live; stale edits and invalid fields save nothing.
accRejects(fn () => academyCertificateOpenDraft($db, $editor), 'role', 'editor');
$draft = academyCertificateOpenDraft($db, $owner);
acc($draft['status'] === 'draft' && academyCertificateOpenDraft($db, $owner)['version'] === $draft['version'], 'one open draft');
$v = (int) $draft['version'];
accRejects(fn () => academyCertificateSave($db, $owner, $v, 1, $good + ['name' => 'x']), 'not allowed', 'a forbidden field saves nothing');
accRejects(fn () => academyCertificateSave($db, $owner, $v, 5, $good), 'changed while you were editing', 'stale revision');
acc((int) academyCertificateRow($db, $v)['revision'] === 1, 'rejections left the draft alone');
$draft = academyCertificateSave($db, $owner, $v, 1, $good);
acc((int) $draft['revision'] === 2 && academyCertificateLiveProjection($db) === null, 'saved; nothing live');

// ---- M4-PRE.
accRejects(fn () => academyCertificatePublish($db, $owner, $v, ''), 'المعاينة مفقودة', 'no confirmation');
accRejects(fn () => academyCertificatePreview($db, $editor, $v, 'publish'), 'role', 'editor preview');
$preview = academyCertificatePreview($db, $owner, $v, 'publish');
acc($preview['simulation']['ok'] && $preview['simulation']['changed'] && $preview['confirmation'] !== null, 'preview ok');
acc($preview['simulation']['before']['track']['ar']['title'] === 'شهادة إتمام دراسة ذاتية' && $preview['simulation']['after']['track']['ar']['title'] === 'شهادة إتمام', 'before and after wording in the preview');
$stale = $preview['confirmation']['token'];
$draft = academyCertificateSave($db, $owner, $v, 2, ['title' => ['ar' => 'شهادة إتمام الدراسة', 'en' => 'Study Completion Certificate']] + $good);
accRejects(fn () => academyCertificatePublish($db, $owner, $v, $stale), 'تغيّر شيء منذ المعاينة', 'stale preview after an edit');
$preview = academyCertificatePreview($db, $owner, $v, 'publish');
acc(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token']), 'cancel');
accRejects(fn () => academyCertificatePublish($db, $owner, $v, $preview['confirmation']['token']), 'أُلغيت', 'cancelled');
acc(academyCertificateLiveProjection($db) === null, 'cancel left nothing');
$preview = academyCertificatePreview($db, $owner, $v, 'publish');
acc(academyCertificatePublish($db, $owner, $v, $preview['confirmation']['token'])['status'] === 'published', 'published');
$projection = academyCertificateLiveProjection($db);
acc($projection['title']['ar'] === 'شهادة إتمام الدراسة' && !array_key_exists('name', $projection) && !array_key_exists('disclaimer', $projection), 'projection has wording only');
$sampleLive = academyCertificateSamples(academyCertificateBody(academyCertificateByStatus($db, 'published')));

// ---- A second version, then back: the exact earlier wording returns.
$d2 = academyCertificateOpenDraft($db, $owner);
$d2 = academyCertificateSave($db, $owner, (int) $d2['version'], 1, ['title' => ['ar' => 'شهادة جديدة', 'en' => 'New certificate']] + $good);
$p2 = academyCertificatePreview($db, $owner, (int) $d2['version'], 'publish');
academyCertificatePublish($db, $owner, (int) $d2['version'], $p2['confirmation']['token']);
acc(academyCertificateLiveProjection($db)['title']['en'] === 'New certificate' && academyCertificateRow($db, $v)['status'] === 'archived', 'version 2 replaced version 1');
accRejects(fn () => academyCertificateRollbackDraft($db, $owner, 99), 'published once', 'rollback to nothing');
$back = academyCertificateRollbackDraft($db, $owner, $v);
acc(academyCertificateLiveProjection($db)['title']['en'] === 'New certificate', 'a rollback draft changes nothing live');
$pb = academyCertificatePreview($db, $owner, (int) $back['version'], 'publish');
academyCertificatePublish($db, $owner, (int) $back['version'], $pb['confirmation']['token']);
acc(academyCertificateSamples(academyCertificateBody(academyCertificateByStatus($db, 'published'))) === $sampleLive, 'after the rollback every sample certificate is identical to before');

// ---- M4-R05: discarding needs the revision the window saw; its confirmations die with it; numbers are never reused.
$dd = academyCertificateOpenDraft($db, $owner);
$ddv = (int) $dd['version'];
$ddPreview = academyCertificatePreview($db, $owner, $ddv, 'publish');
$ddNew = academyCertificateSave($db, $owner, $ddv, (int) $dd['revision'], ['title' => ['ar' => 'عنوان آخر', 'en' => 'Another title']] + $good);
accRejects(fn () => academyCertificateDiscard($db, $owner, $ddv, (int) $dd['revision']), 'changed while you were looking', 'an old revision cannot discard newer edits');
acc(academyCertificateRow($db, $ddv)['status'] === 'draft', 'the refused discard kept the draft');
academyCertificateDiscard($db, $owner, $ddv, (int) $ddNew['revision']);
acc((int) $db->query("SELECT COUNT(*) FROM m4_preview_confirmations WHERE domain = 'academy.certificate' AND subject = '{$ddv}' AND revoked_at IS NOT NULL")->fetchColumn() === 1, 'discarding revoked the unused confirmation of that draft');
accRejects(fn () => academyCertificatePublish($db, $owner, $ddv, $ddPreview['confirmation']['token']), '', 'the discarded template cannot be published with its old confirmation');
$ddAgain = academyCertificateOpenDraft($db, $owner);
acc((int) $ddAgain['version'] > $ddv, 'a recreated template draft is a new version number');
academyCertificateDiscard($db, $owner, (int) $ddAgain['version'], (int) $ddAgain['revision']);

// ---- Withdraw returns the app's own wording; a publish confirmation cannot withdraw.
$cross = m4PreviewIssue($db, 'user:1', ACADEMY_CERTIFICATE_DOMAIN, (string) $back['version'], 'publish', academyCertificatePreviewParts($db, (int) $back['version'], 'publish'))['token'];
accRejects(fn () => academyCertificateWithdraw($db, $owner, $cross), 'تخص تغييرًا آخر', 'a publish confirmation cannot withdraw');
$w = academyCertificatePreview($db, $owner, (int) $back['version'], 'withdraw');
acc($w['simulation']['after']['track']['en']['title'] === 'Self-study Completion Certificate', 'withdraw preview shows the app\'s own wording');
acc(academyCertificateWithdraw($db, $owner, $w['confirmation']['token'])['status'] === 'archived' && academyCertificateLiveProjection($db) === null, 'withdrawn');
acc(academyCertificateSamples(null)['level']['ar']['title'] === 'شهادة إتمام دراسة ذاتية', 'default samples');
$events = $db->query("SELECT event FROM academy_m4_events WHERE domain = '" . ACADEMY_CERTIFICATE_DOMAIN . "'")->fetchAll(PDO::FETCH_COLUMN);
acc(in_array('published', $events, true) && in_array('withdrawn', $events, true) && in_array('rollback_drafted', $events, true), 'audit trail');
accRejects(fn () => $db->exec("DELETE FROM academy_m4_events"), 'immutable', 'audit is immutable');
// The server has nowhere to put a learner's name: no column, no token, no field.
$columns = array_column($db->query('PRAGMA table_info(academy_certificate_templates)')->fetchAll(), 'name');
acc(array_values(array_intersect($columns, ['name', 'learner', 'learner_name', 'email', 'phone', 'device_id'])) === [], 'the template table has no personal column');
acc(!in_array('name', ACADEMY_CERTIFICATE_TOKENS, true) && !in_array('name', ACADEMY_CERTIFICATE_FIELDS, true), 'name is neither a token nor a field');
echo "academy certificates: all checks passed\n";
