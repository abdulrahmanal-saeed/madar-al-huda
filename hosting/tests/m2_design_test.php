<?php
declare(strict_types=1);

/*
 * M2 Design Studio checks: REQ-132, REQ-135, six reference profiles and
 * isolated preview fallback. Synthetic SQLite and local repository fixtures.
 */

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
require_once __DIR__ . '/../admin/m2.php';

function m2d(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function m2dReject(callable $work, string $needle = ''): void
{
    try { $work(); }
    catch (InvalidArgumentException | RuntimeException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for wrong reason: ' . $error->getMessage() . ' (wanted ' . $needle . ')');
        }
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ' containing ' . $needle : ''));
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0];
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$legacyDraft = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => [], 'articleSchemaVersion' => 1],
    'appearance' => ['theme' => ['preset' => 'brand', 'primary' => '#0F4A43', 'gold' => '#B8893A', 'background' => '#F5F0E6',
        'ink' => '#12332F', 'radius' => 22, 'textScale' => 108, 'ramadanAuto' => true]]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 4, NULL)')->execute([encode($legacyDraft)]);

// Snapshot parity with design/brand/tokens.json.
$tokensFile = __DIR__ . '/../../design/brand/tokens.json';
m2d(is_file($tokensFile), 'repository tokens fixture exists');
$sourceTokens = json_decode((string) file_get_contents($tokensFile), true, 64, JSON_THROW_ON_ERROR);
$tokens = m2DesignTokens();
m2d($tokens === $sourceTokens, 'compiled token snapshot equals design/brand/tokens.json');
m2d(hash('sha256', encode($tokens)) === M2_DESIGN_TOKENS_SHA256, 'snapshot digest matches');
m2d(count($tokens['palettes']) === 6, 'six profiles exist');
$roles = m2ThemeRoles();
m2d(count($roles) === 38, 'each profile has 38 roles');
$totalRoles = 0;
foreach ($tokens['palettes'] as $profile => $palette) {
    m2d(array_keys($palette) === $roles, 'profile role order matches: ' . $profile);
    $totalRoles += count($palette);
}
m2d($totalRoles === 228, 'six profiles x 38 roles = 228 values');
m2d(count($tokens['paletteContrastPairs']) === 17, '17 baseline contrast pairs');
m2d(count($tokens['readingPapers']) === 4 && isset($tokens['readingPapers']['light'], $tokens['readingPapers']['night'], $tokens['readingPapers']['warm'], $tokens['readingPapers']['amber']), 'four reading sheets including light/dark');
m2d(($tokens['colors']['primaryGreen'] ?? null) === '#0F4A43' && ($tokens['colors']['ivory'] ?? null) === '#F5F0E6', 'legacy brand colors unchanged');
$defaults = m2DesignDefaults();
m2d($defaults['palettes'] === $tokens['palettes'] && $defaults['readingPapers'] === $tokens['readingPapers'], 'default design document carries all compiled values');
m2d(count($defaults['assets']) === 4, 'four approved vector assets referenced');
m2ValidateDesignDocument($defaults);
foreach (PALETTE_PROFILES as $profile => $_) {
    foreach (paletteChecks($tokens['palettes'][$profile]) as $check) m2d($check['ok'], 'contrast passes ' . $profile . ' ' . $check['label']);
}
$beforeDefaults = m2DesignDefaults();

// Compiled defaults are immutable/protected; custom themes are drafts only.
$list = m2ThemeList($db);
m2d(count($list) === 6, 'six compiled defaults registered');
foreach ($list as $row) m2d($row['status'] === 'compiled', 'default row is compiled');
m2dReject(fn () => m2ThemeSetLifecycle($db, $owner, 'compiled-regular-light', 'archived'), 'محمية');
m2dReject(fn () => m2ThemeUpdate($db, $owner, 'compiled-regular-light', ['nameAr' => 'x', 'nameEn' => 'x'], 1), 'افتراضي');
m2dReject(fn () => m2ThemeCreate($db, $editor, 'x', 'x', 'regular-light'), 'صلاحيات');

$created = m2ThemeCreate($db, $owner, 'ثيم تجريبي', 'Test theme', 'regular-light', 20, 110, ['primary' => '#4A2D8F']);
m2d(str_starts_with($created['id'], 'th-') && $created['revision'] === 1, 'theme created as new draft');
$row = m2ThemeRow($db, $created['id']);
m2d($row['status'] === 'draft' && (int) $row['revision'] === 1 && $row['body']['radius'] === 20 && $row['body']['textScale'] === 110, 'theme stored as draft with radius/scale');
m2d($row['body']['palettes']['regular-light']['primary'] === '#4A2D8F', 'palette override saved');
m2d($row['body']['palettes']['regular-dark'] === $tokens['palettes']['regular-dark'], 'other profiles untouched');
m2d(m2DesignDefaults() === $beforeDefaults, 'creating themes does not mutate compiled defaults');

$dup = m2ThemeDuplicate($db, $owner, $created['id'], 'نسخة تجريبية', 'Test copy');
m2d($dup['id'] !== $created['id'] && $dup['revision'] === 1 && $dup['body']['palettes'] === $row['body']['palettes'], 'duplicate copies draft independently');
m2d(m2ThemeRow($db, $dup['id'])['status'] === 'draft', 'duplicate starts as draft');

m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x', 'unknown' => 1], 1), 'غير معروفة');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x', 'palette' => ['primary' => '#F6F4EF']], 1), 'تباين');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x', 'radius' => 99], 1), '4');
$updated = m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'ثيم معدل', 'nameEn' => 'Edited theme', 'radius' => 24, 'textScale' => 115, 'palette' => ['secondary' => '#C43F23']], 1, 'synthetic edit');
m2d($updated['revision'] === 2 && $updated['body']['name']['en'] === 'Edited theme' && $updated['body']['radius'] === 24, 'draft update creates revision 2');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x'], 1), 'تعارض');
m2d((int) $db->query('SELECT COUNT(*) FROM m2_theme_revisions WHERE theme_id=' . $db->quote($created['id']))->fetchColumn() === 2, 'revision history recorded');

// Archive, soft delete and restore; active/compiled defaults always protected.
m2dReject(fn () => m2ThemeUpdate($db, $owner, $dup['id'], ['nameAr' => 'x', 'nameEn' => 'x'], 2), 'تعارض');
$arch = m2ThemeSetLifecycle($db, $owner, $dup['id'], 'archived');
m2d($arch['status'] === 'archived' && m2ThemeRow($db, $dup['id'])['status'] === 'archived', 'archive draft');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $dup['id'], ['nameAr' => 'x', 'nameEn' => 'x'], 1), 'مؤرشف');
$rest = m2ThemeSetLifecycle($db, $owner, $dup['id'], 'draft');
m2d($rest['status'] === 'draft' && m2ThemeRow($db, $dup['id'])['status'] === 'draft', 'restore archived draft');
$del = m2ThemeSetLifecycle($db, $owner, $dup['id'], 'deleted');
m2d($del['status'] === 'deleted' && m2ThemeRow($db, $dup['id'])['deleted_at'] !== null, 'soft delete marks deleted_at');
m2d(!in_array($dup['id'], array_column(m2ThemeList($db), 'id'), true), 'deleted hidden from default list');
m2d(in_array($dup['id'], array_column(m2ThemeList($db, true), 'id'), true), 'deleted visible when including deleted');
$rest2 = m2ThemeSetLifecycle($db, $owner, $dup['id'], 'draft');
m2d(m2ThemeRow($db, $dup['id'])['status'] === 'draft' && m2ThemeRow($db, $dup['id'])['deleted_at'] === null, 'restore soft-deleted draft');
m2dReject(fn () => m2ThemeSetLifecycle($db, $editor, $dup['id'], 'archived'), 'صلاحيات');

// Export/import sanitization, round-trip and rejection rules.
$exported = m2ThemeExport($db, $owner, $created['id']);
m2d(($exported['kind'] ?? '') === 'madar-design-theme/1' && !isset($exported['id']), 'export bundle is data-only');
m2d($exported['theme']['palettes'] === $updated['body']['palettes'], 'export contains current sanitized values');
$json = m2ThemeExportJson($db, $owner, $created['id']);
$imported = m2ThemeImport($db, $owner, $json);
m2d($imported['id'] !== $created['id'], 'import creates a new draft record');
$impRow = m2ThemeRow($db, $imported['id']);
m2d($impRow['status'] === 'draft' && $impRow['body']['palettes'] === $updated['body']['palettes'] && $impRow['body']['readingPapers'] === $updated['body']['readingPapers'], 'round-trip preserves all six palettes and reading sheets');
m2d($impRow['body']['radius'] === 24 && $impRow['body']['textScale'] === 115, 'round-trip preserves radius/scale');
m2d($impRow['body']['typography'] === $updated['body']['typography'] && $impRow['body']['assets'] === $updated['body']['assets'], 'round-trip preserves typography and assets');
$bundle = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
$unknownTop = $bundle + ['unexpected' => true];
m2dReject(fn () => m2ThemeImportValidate(json_encode($unknownTop)), 'غير معروفة');
$unknownTheme = $bundle;
$unknownTheme['theme']['themeScript'] = 'alert(1)';
m2dReject(fn () => m2ThemeImportValidate(json_encode($unknownTheme)), 'تنفيذي');
$badField = $bundle;
$badField['theme']['extra'] = true;
m2dReject(fn () => m2ThemeImportValidate(json_encode($badField)), 'غير معروفة');
$expired = $bundle;
$expired['theme']['rights']['status'] = 'cleared';
$expired['theme']['rights']['expiresAt'] = time() - 60;
m2dReject(fn () => m2ThemeImportValidate(json_encode($expired)), 'منتهي');
$badRights = $bundle;
$badRights['theme']['rights']['status'] = 'test';
m2dReject(fn () => m2ThemeImportValidate(json_encode($badRights)), 'الحقوق');
$badColor = $bundle;
$badColor['theme']['palettes']['regular-light']['primary'] = '#12345';
m2dReject(fn () => m2ThemeImportValidate(json_encode($badColor)), 'لون');
$badAsset = $bundle;
$badAsset['theme']['assets']['evil.svg'] = ['role' => 'x'];
m2dReject(fn () => m2ThemeImportValidate(json_encode($badAsset)), 'أصول');
$badFont = $bundle;
$badFont['theme']['typography']['quran'] = 'RemoteFont.ttf';
m2dReject(fn () => m2ThemeImportValidate(json_encode($badFont)), 'خط');
$badProfiles = $bundle;
unset($badProfiles['theme']['palettes']['eid-dark']);
m2dReject(fn () => m2ThemeImportValidate(json_encode($badProfiles)), 'البروفايلات');
$scriptString = $bundle;
$scriptString['theme']['tagline']['en'] = '<script>alert(1)</script>';
m2dReject(fn () => m2ThemeImportValidate(json_encode($scriptString)), 'تنفيذية');
$tooBig = str_repeat(' ', M2_THEME_IMPORT_MAX_BYTES + 1) . $json;
m2dReject(fn () => m2ThemeImportValidate($tooBig), 'الحد');
$future = $bundle;
$future['theme']['rights'] = ['status' => 'cleared', 'expiresAt' => time() + 3600, 'note' => 'active synthetic licence'];
$future['digest'] = hash('sha256', encode($future['theme']));
m2d(is_array(m2ThemeImportValidate(json_encode($future))), 'future-dated clearance accepted');
m2dReject(fn () => m2ThemeImport($db, $editor, $json), 'صلاحيات');

// Preview CSS stays isolated and falls back safely for damaged themes.
$css = m2ThemePreviewCss($updated['body'], 'ramadan-dark', 'en', 'dark');
m2d(str_contains($css, '.m2-specimen[data-profile="ramadan-dark"]') && str_contains($css, 'direction:ltr'), 'preview CSS uses selected profile and language');
m2d(!str_contains($css, ':root') && !str_contains($css, '--page:') && !str_contains($css, 'body{'), 'preview CSS does not touch admin theme variables');
$fallback = m2ThemePreviewCss(['broken' => true], 'regular-light', 'ar', 'light');
m2d(str_contains($fallback, '(fallback: invalid/unknown theme)') && str_contains($fallback, '.m2-specimen'), 'invalid theme falls back to compiled specimen');
$nullFallback = m2ThemePreviewCss(null, 'not-a-profile', 'ar', 'light');
m2d(str_contains($nullFallback, '.m2-specimen[data-profile="regular-light"]'), 'missing theme uses compiled fallback and profile fallback');
m2d(m2DesignDefaults() === $beforeDefaults, 'all lifecycle/import operations left compiled defaults intact');

// M2-R02-08 — immutable actual library appearance snapshot, identity/logo editing, strict digest/nested checks,
// untrusted imported approvals/provenance, supported asset preview, corrupted theme recovery and legacy projection.
$snap1 = m2LegacyAppearanceSnapshot($db, 'user:1');
m2d($snap1['body']['radius'] === 22 && $snap1['body']['textScale'] === 108 && $snap1['body']['capturedLibraryRevision'] === 4, 'snapshot captures actual library draft appearance radius/textScale');
m2d($snap1['body']['colors']['primary'] === '#0F4A43' && $snap1['body']['colors']['ink'] === '#12332F', 'snapshot captures actual legacy theme colors');
m2d(isset($snap1['body']['assets']['icon-master.svg']) && count($snap1['body']['assets']) === 4 && strlen($snap1['digest']) === 64, 'snapshot records supported assets and digest');
$legacyDraft['appearance']['theme']['radius'] = 30;
$legacyDraft['appearance']['theme']['textScale'] = 120;
$db->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([encode($legacyDraft)]);
$snap2 = m2LegacyAppearanceSnapshot($db, 'user:1');
m2d($snap2['digest'] === $snap1['digest'] && $snap2['body']['radius'] === 22 && $snap2['body']['textScale'] === 108, 'existing appearance snapshot is immutable after later library edits');
m2d(m2LegacyProjection($db)['radius'] === 30, 'legacy projection reflects the actual current library appearance');
$supported = m2ThemeSupportedAssets();
m2d(($supported['icon-master.svg']['exists'] ?? false) === true && ($supported['icon-master.svg']['safe'] ?? false) === true && str_starts_with((string) ($supported['icon-master.svg']['preview'] ?? ''), 'data:image/svg+xml;base64,'), 'actual supported SVG asset has safe data-URI preview');

// Identity and reference-logo editing as drafts.
$identityUpdated = m2ThemeUpdate($db, $owner, $created['id'], [
    'nameAr' => 'هوية تجريبية', 'nameEn' => 'Identity draft',
    'taglineAr' => 'شعار تجريبي', 'taglineEn' => 'Synthetic tagline',
    'iconSource' => 'icon-monochrome.svg',
    'assets' => [
        'wordmark-ar.svg' => ['role' => 'wordmark', 'locale' => 'ar'],
        'icon-master.svg' => ['role' => 'primary-mark', 'mode' => 'dark'],
    ],
], 2, 'identity and logos');
m2d($identityUpdated['revision'] === 3 && $identityUpdated['body']['tagline']['en'] === 'Synthetic tagline'
    && $identityUpdated['body']['icon']['source'] === 'icon-monochrome.svg'
    && $identityUpdated['body']['assets']['icon-master.svg']['mode'] === 'dark', 'identity and reference logos edited as draft revision');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x', 'iconSource' => 'wordmark-en.svg'], 3), 'الأيقونة');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x', 'assets' => ['icon-master.svg' => ['role' => 'x']]], 3), 'أصل');
m2dReject(fn () => m2ThemeUpdate($db, $owner, $created['id'], ['nameAr' => 'x', 'nameEn' => 'x', 'radius' => '24'], 3), 'عدد');

// Exported identity round-trips; imported approvals/provenance are untrusted and never promoted.
$identityExport = m2ThemeExportJson($db, $owner, $created['id']);
$identityBundle = json_decode($identityExport, true, 64, JSON_THROW_ON_ERROR);
$identityBundle['theme']['approvals']['creative'] = 'approved';
$identityBundle['theme']['provenance'] = ['tokensSha256' => M2_DESIGN_TOKENS_SHA256, 'importedFrom' => 'madar-design-theme/1'];
$identityBundle['digest'] = hash('sha256', encode($identityBundle['theme']));
$libraryBeforeImport = (string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn();
$projectionBeforeImport = m2LegacyProjection($db);
$identityImported = m2ThemeImport($db, $owner, json_encode($identityBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
m2d($identityImported['body']['tagline']['ar'] === 'شعار تجريبي' && $identityImported['body']['icon']['source'] === 'icon-monochrome.svg'
    && $identityImported['body']['assets']['icon-master.svg']['mode'] === 'dark', 'identity and logo selections round-trip through import');
m2d($identityImported['body']['approvals'] === m2DesignDefaults()['approvals'] && $identityImported['body']['provenance']['importedFrom'] === 'madar-design-theme/1'
    && !isset($identityImported['body']['provenance']['compiledDefault']), 'imported approvals/provenance are not trusted');
m2d($identityImported['legacyProjectionUnchanged'] === true && $projectionBeforeImport === $identityImported['legacyProjectionAfter']
    && (string) $db->query('SELECT draft FROM library WHERE id=1')->fetchColumn() === $libraryBeforeImport, 'legacy projection before/after import is unchanged and library draft untouched');
m2d(m2LegacyAppearanceSnapshot($db, 'user:1')['digest'] === $snap1['digest'], 'import never rewrites the immutable legacy snapshot');

// Digest and strict nested-field validation.
$noDigest = $identityBundle; unset($noDigest['digest']);
m2dReject(fn () => m2ThemeImportValidate(json_encode($noDigest)), 'بصمة');
$badDigest = $identityBundle; $badDigest['digest'] = 'zzzz';
m2dReject(fn () => m2ThemeImportValidate(json_encode($badDigest)), 'بصمة');
$wrongDigest = $identityBundle; $wrongDigest['digest'] = str_repeat('0', 64);
m2dReject(fn () => m2ThemeImportValidate(json_encode($wrongDigest)), 'لا تطابق');
$badMeta = $identityBundle; $badMeta['theme']['assets']['icon-master.svg']['extra'] = 1;
m2dReject(fn () => m2ThemeImportValidate(json_encode($badMeta)), 'أصل');
$badRole = $identityBundle; $badRole['theme']['assets']['icon-master.svg']['role'] = 'wordmark';
m2dReject(fn () => m2ThemeImportValidate(json_encode($badRole)), 'دور');
$badApproval = $identityBundle; $badApproval['theme']['approvals']['creative'] = ['approved'];
m2dReject(fn () => m2ThemeImportValidate(json_encode($badApproval)), 'الاعتماد');
$badProv = $identityBundle; $badProv['theme']['provenance']['adminOverride'] = true;
m2dReject(fn () => m2ThemeImportValidate(json_encode($badProv)), 'غير معروفة');
$badPaper = $identityBundle; $badPaper['theme']['readingPapers']['light']['ink'] = '#FAF7FF';
m2dReject(fn () => m2ThemeImportValidate(json_encode($badPaper)), 'تباين');

// Corrupted theme recovery and protection of compiled/linked defaults.
$db->prepare("INSERT INTO m2_theme_documents(id,name_ar,name_en,base_profile,status,body,revision,created_at,updated_at,created_by,updated_by) VALUES('th-corrupt','تالف','Corrupt','regular-light','draft','{not-json',1,1,1,'test','test')")->execute();
$corruptRow = m2ThemeRow($db, 'th-corrupt');
m2d($corruptRow !== null && $corruptRow['body'] === null, 'corrupted theme row has null decoded body');
$recoveredTheme = m2ThemeRecover($db, $owner, 'th-corrupt');
m2d($recoveredTheme['recovered'] === true && $recoveredTheme['revision'] === 2 && $recoveredTheme['body']['name']['ar'] === 'تالف', 'corrupted draft theme recovered from compiled snapshot');
m2ValidateDesignDocument(m2ThemeRow($db, 'th-corrupt')['body']);
m2dReject(fn () => m2ThemeRecover($db, $editor, 'th-corrupt'), 'صلاحيات');
m2dReject(fn () => m2ThemeRecover($db, $owner, 'compiled-regular-light'), 'محمية');
m2d(m2DesignDefaults() === $beforeDefaults, 'compiled defaults remain unchanged after recovery checks');

echo "M2 Design Studio checks passed (REQ-132/135 + R02-08)\n";
