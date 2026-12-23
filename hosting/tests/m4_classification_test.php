<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/m1.php';
require_once __DIR__ . '/../admin/m4-classification.php';
require_once __DIR__ . '/../admin/fiqh-admin.php';
require_once __DIR__ . '/../admin/hadith-admin.php';
require_once __DIR__ . '/../admin/tafsir-admin.php';

/*
 * M4-09: a dashboard action cannot appear without deciding what it does to readers, and a function that writes the live
 * copy cannot gain a caller nobody looked at. Both lists are read from the source, not repeated by hand.
 */
function mc(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }

/** Every action name the code knows, and where it was found. */
function mcKnownActions(string $index): array
{
    $known = array_fill_keys(array_keys(ACTION_ROLES), 'ACTION_ROLES') + array_fill_keys(M1_OWNER_ACTIONS, 'M1_OWNER_ACTIONS') + array_fill_keys(array_keys(AUDIT_ACTIONS), 'AUDIT_ACTIONS');
    preg_match_all('/\$action === \'([a-z0-9_]+)\'/', $index, $single);
    preg_match_all('/in_array\(\$action, \[([^\]]*)\]/', $index, $lists);
    foreach ($single[1] as $name) $known += [$name => 'index.php'];
    foreach ($lists[1] as $list) { preg_match_all('/\'([a-z0-9_]+)\'/', $list, $names); foreach ($names[1] as $name) $known += [$name => 'index.php']; }
    return $known;
}
$classes = m4ActionClasses();
$admin = dirname(__DIR__) . '/admin';
$index = (string) file_get_contents($admin . '/index.php');
// Audit labels that are not posted actions: outcomes the code logs, and the sign-in forms that run before any session exists.
$notActions = ['login', 'setup'];
$missing = static function (array $known) use ($classes, $notActions): array {
    return array_values(array_filter(array_keys($known), static fn (string $name): bool => !isset($classes[$name]) && !in_array($name, $notActions, true)));
};
$actions = array_filter(mcKnownActions($index), static fn (string $from): bool => $from !== 'AUDIT_ACTIONS');
mc($missing($actions) === [], 'actions without a class: ' . implode(', ', $missing($actions)));
mc($missing($actions + ['brand_new_publish' => 'x']) === ['brand_new_publish'], 'the check sees a new action');
mc(count($actions) > 250, 'the scan really found the registries');
foreach ([...FIQH_GATED_ACTIONS, ...HADITH_GATED_ACTIONS, ...TAFSIR_GATED_ACTIONS] as $name) mc(($classes[$name] ?? '') === 'gated', "$name is gated in its handler and says so");
// Anything named like a publication must not be filed as a harmless draft.
foreach ($classes as $name => $class) {
    if (preg_match('/(^|_)(publish|unpublish|withdraw|rollback|archive|restore)(_|$)/', $name) !== 1 || preg_match('/_(preview|cancel|draft)$/', $name) === 1) continue;
    if (in_array($class, ['gated', 'bound', 'contract', 'protect'], true)) continue;
    // media_restore puts back a file that nothing uses (it could only be held while unused): no reader sees a change.
    // site_restore puts an earlier version of the website back in its draft.
    $harmless = ['media_restore', 'site_restore', 'dsg_restore', 'dsg_archive', 'restore', 'm1_text_restore', 'academy_editor_restore', 'academy_cat_revision_restore', 'academy_assessment_rollback', 'academy_certificate_rollback', 'ws_hisn_restore', 'jrn_import_rollback', 'catalog_import_rollback', 'relationship_archive',
        'qtj_rollback', 'm2_recycle_archive', 'm2_recycle_restore', 'm2_theme_archive', 'm2_theme_restore', 'm2_theme_restore_revision', 'agent_publish_mode'];
    mc(in_array($name, $harmless, true), "$name reads like a live change but is classed $class: check the code, then list it here");
}

// The functions that write what readers get, and the only files that may call them.
$writers = [
    'fiqhPublishDraft' => ['fiqh-review.php', 'fiqh-admin.php'], 'fiqhPublishBulk' => ['fiqh-admin.php', 'review-selection.php'], 'fiqhArchivePublication' => ['fiqh-admin.php'],
    'fiqhReviewTransition' => [], 'hadithReleaseRun' => ['hadith-release-admin.php'], 'hadithRollback' => ['hadith-admin.php'], 'hadithBuildPackages' => ['hadith-admin.php', 'hadith-release-admin.php'],
    'tafsirPublish' => ['tafsir-model.php', 'tafsir-admin.php', 'review-selection.php'], 'tafsirUnpublish' => ['tafsir-admin.php'], 'tafsirRegisterRelease' => ['tafsir-register-cli.php'],
    'academyMediaUploadFinish' => ['academy-media.php'], 'academyMediaFillSlot' => ['academy-media-variants.php'], 'academyMediaAttach' => ['academy-media.php'],
];
// Statements that move a live pointer, wherever they are typed: file => how many. A new one must be looked at first.
$statements = '/UPDATE library SET published|(?:INSERT INTO|DELETE FROM) site_live|INSERT INTO fiqh_published|INSERT (?:OR IGNORE )?INTO content_news|UPDATE relationship_records SET publication_status = \'published\'|UPDATE (?:academy_items|academy_curriculum_versions|academy_certificate_templates|tafsir_versions) SET status = \'published\'/';
$liveSql = [];
$callers = [];
foreach (glob($admin . '/*.php') as $file) {
    $code = '';
    foreach (token_get_all((string) file_get_contents($file)) as $token) $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
    if (($n = preg_match_all($statements, $code)) > 0) $liveSql[basename($file)] = $n;
    foreach ($writers as $name => $_) if (preg_match('/(?<!function )\b' . $name . '\s*\(/', $code) === 1) $callers[$name][] = basename($file);
}
foreach ($writers as $name => $allowed) {
    $extra = array_diff($callers[$name] ?? [], $allowed);
    mc($extra === [], "$name gained a caller outside the reviewed list: " . implode(', ', $extra));
}
ksort($liveSql);
// publication-jobs.php puts one approved, frozen item live at its time (publication_jobs_test.php).
// site-model.php publishes or withdraws one part of the website, only from its previewed confirmation (site_test.php).
// news-campaigns.php makes an approved notification available at its time, once for each time (news_campaigns_test.php).
// hisn-ids.php is the one-off id migration: it adds missing ids to the live copy once and changes no wording or order.
$reviewed = ['academy-certificates.php' => 1, 'academy-curriculum.php' => 2, 'academy-review.php' => 1, 'articles-m4.php' => 1, 'catalog-admin.php' => 1, 'content-news.php' => 1,
    'fiqh-review.php' => 2, 'hisn-ids.php' => 1, 'news-campaigns.php' => 1, 'publication-jobs.php' => 1, 'site-model.php' => 2, 'storage.php' => 1, 'tafsir-model.php' => 2];
mc($liveSql === $reviewed, 'statements that publish differ from the reviewed list: ' . json_encode($liveSql));
echo 'M4 action classification: ' . count($actions) . " actions, all classed\n";
