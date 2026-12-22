<?php
declare(strict_types=1);
// Backups go to a temporary folder, never into the repository.
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
require __DIR__ . '/../admin/governance.php';
require __DIR__ . '/../admin/storage.php';
require __DIR__ . '/../admin/academy-admin.php';

/*
 * M4-R04-CORRECTIONS item 4: the Academy publication paths (publish, publish selected lessons, unpublish, archive,
 * restore) cannot run without a server-issued confirmation bound to what the owner saw. Synthetic placeholder lessons,
 * in-memory data. The journey side of the queue is covered by review_selection_test and journeys_control_test.
 */
const MADAR_ADMIN = true;
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function mb(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
/** The action is refused, whatever the specific reason, and the content is left exactly as it was. */
function mbRefuses(callable $f, callable $world, string $m): void
{
    $before = $world();
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { mb($world() === $before, "$m: content changed after the refusal"); return; }
    throw new RuntimeException("FAILED: expected a refusal: $m");
}
function mbRejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { mb(str_contains($e->getMessage(), $c), "wanted '$c', got: " . $e->getMessage()); return; }
    throw new RuntimeException("FAILED: expected a rejection containing: $c");
}
$db = new PDO('sqlite:' . sys_get_temp_dir() . '/m4pre-' . bin2hex(random_bytes(4)) . '.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->prepare('INSERT INTO library VALUES (1, ?, 1, NULL)')->execute([json_encode(['app' => ['features' => ['academy' => false]]])]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$other = ['id' => 7, 'role' => 'owner', 'name' => 'p'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];

$lesson = static fn (string $id, string $text): array => ['kind' => 'lesson', 'body' => ['id' => $id, 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => $text]]]]];
academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't', 'items' => [$lesson('FND-AQD-01', 'نص أول'), $lesson('FND-AQD-02', 'نص ثان'), $lesson('FND-AQD-03', 'نص ثالث')]], 'user:1', true, false);
$item = static fn (string $id): array => academyItem($db, 'lesson', $id);
$world = static fn (): string => hash('sha256', json_encode([$db->query('SELECT * FROM academy_items ORDER BY kind, id')->fetchAll(), (int) $db->query('SELECT COUNT(*) FROM academy_publications')->fetchColumn(),
    (int) $db->query('SELECT COUNT(*) FROM academy_events')->fetchColumn()]));
$sel = static fn (string $id): string => $id . ':' . academyPublicationSnapshot(academyPublicationBundle($db, $id));
$publishReq = static fn (array $ids): array => academyLifecycleRequest('publish_lessons', ['selected' => array_map($sel, $ids)]);
$expire = static fn (string $token) => $db->prepare('UPDATE m4_preview_confirmations SET expires_at = 1 WHERE token_hash = ?')->execute([hash('sha256', $token)]);

// ---- The old doors are shut: a checkbox alone does nothing, for every action.
$_POST = ['selected_lessons' => [$sel('FND-AQD-01')], 'academy_confirm' => 'yes'];
mbRejects(fn () => academyAdminChange($db, $owner, 'academy_publish'), 'المعاينة مفقودة');
$_POST = ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => 'سبب أرشفة', 'academy_confirm' => 'yes'];
foreach (['academy_unpublish', 'academy_restore', 'academy_archive', 'academy_withdraw'] as $door) mbRejects(fn () => academyAdminChange($db, $owner, $door), 'المعاينة مفقودة');
mb((int) $db->query("SELECT COUNT(*) FROM academy_items WHERE published_revision IS NOT NULL")->fetchColumn() === 0, 'no door published anything');

// ---- A preview writes nothing at all to the content and is not a public route.
$before = $world();
$staleReq = $publishReq(['FND-AQD-01']);
$preview = academyLifecyclePreview($db, $owner, $staleReq);
mb($world() === $before && $preview['confirmation'] !== null && !$db->inTransaction(), 'previewing changed no content and left no open transaction');
mb(array_keys($preview['simulation']['changes']) === ['lesson:FND-AQD-01'] && $preview['simulation']['changes']['lesson:FND-AQD-01']['change'] === 'starts_listing', 'the preview names the lesson by id and says it starts to appear');
mb($preview['simulation']['renderer']['flutterParity'] === 'not-claimed', 'the preview says it is a server simulation, not Flutter parity');
mb(!str_contains(json_encode(academyFeedManifest($db)), $preview['confirmation']['token']), 'the token never reaches a feed');

// ---- Content changes after the preview kill the confirmation (stale preview), and nothing is published.
academyOwnerSaveItem($db, $owner, 'lesson', 'FND-AQD-01', (int) $item('FND-AQD-01')['revision'], json_encode(['id' => 'FND-AQD-01', 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص معدّل بعد المعاينة']]]], JSON_UNESCAPED_UNICODE));
$beforeStale = $world();
// The form still carries what the owner saw (the old selection), and the freshly built request too: both are refused.
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $staleReq, $preview['confirmation']['token'], true), 'لا يمكن');
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $publishReq(['FND-AQD-01']), $preview['confirmation']['token'], true), 'تخص تغييرًا آخر');
mb($world() === $beforeStale && $item('FND-AQD-01')['published_revision'] === null, 'a stale preview published nothing');

// ---- Wrong actor, wrong action, wrong record, no tick, unknown token, expiry, cancel, reuse.
$request = $publishReq(['FND-AQD-01']);
$p = academyLifecyclePreview($db, $owner, $request);
mbRejects(fn () => academyLifecycleConfirm($db, $other, $request, $p['confirmation']['token'], true), 'مستخدمًا آخر');
mbRejects(fn () => academyLifecycleConfirm($db, $reviewer, $request, $p['confirmation']['token'], true), 'role');
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $request, $p['confirmation']['token'], false), 'علامة التأكيد');
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $request, str_repeat('b', 48), true), 'غير معروفة');
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $publishReq(['FND-AQD-02']), $p['confirmation']['token'], true), 'تخص تغييرًا آخر');
mbRejects(fn () => academyLifecycleConfirm($db, $owner, academyLifecycleRequest('archive', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => 'سبب أرشفة']), $p['confirmation']['token'], true), 'تخص تغييرًا آخر');
mb($item('FND-AQD-01')['published_revision'] === null, 'every refused confirmation left the lesson unpublished');
$expire($p['confirmation']['token']);
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $request, $p['confirmation']['token'], true), 'انتهت صلاحية');
$p = academyLifecyclePreview($db, $owner, $request);
mb(academyLifecycleCancel($db, $owner, $p['confirmation']['token']), 'cancel works');
mbRejects(fn () => academyLifecycleConfirm($db, $owner, $request, $p['confirmation']['token'], true), 'أُلغيت');
mb($item('FND-AQD-01')['published_revision'] === null, 'a cancelled preview left no trace');

// ---- A good confirmation publishes exactly what was shown, once.
$p = academyLifecyclePreview($db, $owner, $request);
$p2 = academyLifecyclePreview($db, $owner, $request);
$done = academyLifecycleConfirm($db, $owner, $request, $p['confirmation']['token'], true);
mb($item('FND-AQD-01')['published_revision'] !== null && $done['outcome']['lessons'] === 1 && array_keys($done['changes']) === ['lesson:FND-AQD-01'], 'the confirmed publication happened and matches the preview');
mbRefuses(fn () => academyLifecycleConfirm($db, $owner, $request, $p['confirmation']['token'], true), $world, 'a used token cannot publish again');
mb(count(array_filter($db->query('SELECT * FROM m4_preview_confirmations')->fetchAll(), fn ($r) => $r['consumed_at'] !== null)) === 1, 'the token was consumed exactly once');
// A second window's older preview of the same thing cannot publish it again.
mbRefuses(fn () => academyLifecycleConfirm($db, $owner, $request, $p2['confirmation']['token'], true), $world, 'an older preview of the same publication cannot publish it again');

// ---- Assets and live base are part of the binding.
$unpub = academyLifecyclePreview($db, $owner, academyLifecycleRequest('unpublish', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']));
$db->prepare("INSERT INTO academy_media(id, lesson_id, language, type, file, sha256, bytes, status, updated_at) VALUES ('M1','FND-AQD-01','ar','audio','a.mp3',?,10,'ready',1)")->execute([str_repeat('a', 64)]);
$beforeAsset = $world();
mbRejects(fn () => academyLifecycleConfirm($db, $owner, academyLifecycleRequest('unpublish', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']), $unpub['confirmation']['token'], true), 'تغيّر');
mb($world() === $beforeAsset && $item('FND-AQD-01')['status'] === 'published', 'an asset added after the preview refused the confirmation');
$db->exec("DELETE FROM academy_media WHERE id = 'M1'");

// ---- Unpublish, archive, restore: each needs its own preview; archive asks for a reason; nothing is deleted.
$u = academyLifecyclePreview($db, $owner, academyLifecycleRequest('unpublish', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']));
mb($u['simulation']['changes']['lesson:FND-AQD-01']['change'] === 'stops_listing', 'the unpublish preview says the lesson stops appearing');
academyLifecycleConfirm($db, $owner, academyLifecycleRequest('unpublish', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']), $u['confirmation']['token'], true);
mb($item('FND-AQD-01')['status'] === 'draft' && $item('FND-AQD-01')['published_revision'] === null, 'unpublished: back to an editable draft');
$noReason = academyLifecyclePreview($db, $owner, academyLifecycleRequest('archive', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']));
mb($noReason['confirmation'] === null && str_contains(implode(' ', $noReason['simulation']['errors']), 'reason'), 'archiving without a reason gets no confirmation');
$a = academyLifecyclePreview($db, $owner, academyLifecycleRequest('archive', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => 'سبب أرشفة']));
academyLifecycleConfirm($db, $owner, academyLifecycleRequest('archive', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => 'سبب أرشفة']), $a['confirmation']['token'], true);
mb($item('FND-AQD-01')['status'] === 'archived' && (int) $db->query("SELECT COUNT(*) FROM academy_revisions WHERE id = 'FND-AQD-01'")->fetchColumn() >= 2, 'archived: the revisions are all still there');
$r = academyLifecyclePreview($db, $owner, academyLifecycleRequest('restore', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']));
mb($r['confirmation'] !== null && !empty($r['simulation']['notes']), 'the restore preview says it changes nothing learners see');
academyLifecycleConfirm($db, $owner, academyLifecycleRequest('restore', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'reason' => '']), $r['confirmation']['token'], true);
mb($item('FND-AQD-01')['status'] === 'draft', 'restored to draft');

// ---- Several lessons are all-or-nothing: a change to one of them after the preview refuses the whole thing.
$both = $publishReq(['FND-AQD-02', 'FND-AQD-03']);
$pp = academyLifecyclePreview($db, $owner, $both);
mb($pp['confirmation'] !== null && count($pp['simulation']['changes']) === 2, 'two lessons, one preview');
academyOwnerSaveItem($db, $owner, 'lesson', 'FND-AQD-03', (int) $item('FND-AQD-03')['revision'], json_encode(['id' => 'FND-AQD-03', 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'غُيّر']]]], JSON_UNESCAPED_UNICODE));
$beforeBoth = $world();
mbRefuses(fn () => academyLifecycleConfirm($db, $owner, $both, $pp['confirmation']['token'], true), $world, 'stale selection');
mb($world() === $beforeBoth && $item('FND-AQD-02')['published_revision'] === null, 'no partial effect: the first lesson was not published either');

// ---- The review queue's Academy publication is bound the same way.
require_once __DIR__ . '/../admin/review-selection.php';
require_once __DIR__ . '/../admin/review-queue-m4.php';
$queuePost = ['kind' => 'academy', 'decision' => 'publish', 'confirmed' => 'yes', 'picked' => [$sel('FND-AQD-02')], 'note' => ''];
mbRejects(fn () => reviewSelection($db, $owner, $queuePost), 'المعاينة مفقودة');
$qp = reviewQueuePreview($db, $owner, $queuePost);
mb($qp['kind'] === 'academy' && $qp['confirmation'] !== null && array_keys($qp['simulation']['changes']) === ['lesson:FND-AQD-02'], 'the queue preview shows the lesson');
mb($item('FND-AQD-02')['published_revision'] === null, 'the queue preview published nothing');
mbRejects(fn () => reviewSelection($db, $owner, ['m4_token' => str_repeat('c', 48)] + $queuePost), 'غير معروفة');
mb(str_contains(reviewSelection($db, $owner, ['m4_token' => $qp['confirmation']['token']] + $queuePost), 'نُشرت الدروس') && $item('FND-AQD-02')['published_revision'] !== null, 'the queue publishes with its token');
mbRefuses(fn () => reviewSelection($db, $owner, ['m4_token' => $qp['confirmation']['token']] + $queuePost), $world, 'the queue token is single-use');

// ---- The governance table knows every new action and the coverage table no longer calls these paths unbound.
foreach (['academy_publish_preview', 'academy_unpublish_preview', 'academy_archive_preview', 'academy_restore_preview', 'review_selected_preview'] as $action) {
    mb(allowedAction($owner, $action, $action === 'review_selected_preview' ? 'review' : 'academy') && !allowedAction($reviewer, $action, 'academy') && isset(AUDIT_ACTIONS[$action]), "$action: owner only and audited");
}
$unbound = array_filter(m4PreviewCoverage(), static fn (array $row): bool => $row['status'] === 'legacy-unbound' && (str_contains($row['action'], 'academy_publish') || str_contains($row['action'], 'jrn') || str_contains($row['action'], 'journey')));
mb($unbound === [], 'the coverage table lists no unbound Academy or journey publication path');

echo "m4 pre bindings (item 4): all checks passed\n";
