<?php
declare(strict_types=1);

/*
 * M2 Design Studio view (M2-R03-04 / M2-R03-05).
 * Uses only validated design documents, compiled assets and controlled HTML;
 * the consumer preview is isolated from the administrative theme.
 */

function m2DesignViewStatusLabel(string $status): string
{
    return match ($status) {
        'draft' => m2L('مسودة', 'Draft'),
        'compiled' => m2L('افتراضي مجمّع', 'Compiled default'),
        'archived' => m2L('مؤرشف', 'Archived'),
        'deleted' => m2L('محذوف ناعمًا', 'Soft deleted'),
        default => $status,
    };
}

function m2DesignViewDiff(array $before, array $after): array
{
    $flatten = static function (array $doc): array {
        $out = [];
        foreach (['name','tagline','radius','textScale','icon','approvals','provenance','rights','paletteContrastPairs'] as $key) {
            $out[$key] = $doc[$key] ?? null;
        }
        foreach ($doc['colors'] ?? [] as $role => $value) $out['colors.' . $role] = $value;
        foreach ($doc['palettes'] ?? [] as $profile => $colors) {
            if (!is_array($colors)) continue;
            foreach ($colors as $role => $value) $out['palette.' . $profile . '.' . $role] = $value;
        }
        foreach ($doc['readingPapers'] ?? [] as $paper => $values) {
            if (!is_array($values)) continue;
            foreach ($values as $role => $value) $out['paper.' . $paper . '.' . $role] = $value;
        }
        foreach ($doc['typography'] ?? [] as $key => $value) $out['typography.' . $key] = $value;
        foreach ($doc['assets'] ?? [] as $asset => $meta) $out['asset.' . $asset] = $meta;
        return $out;
    };
    $a = $flatten($before); $b = $flatten($after);
    $keys = array_values(array_unique(array_merge(array_keys($a), array_keys($b))));
    sort($keys);
    $out = [];
    foreach ($keys as $key) {
        $old = $a[$key] ?? null; $new = $b[$key] ?? null;
        if ($old !== $new) $out[] = ['field' => $key, 'before' => $old, 'after' => $new];
    }
    return $out;
}

function m2DesignViewValue(mixed $value): string
{
    if (is_string($value)) return $value;
    if (is_int($value) || is_float($value)) return (string) $value;
    if (is_bool($value)) return $value ? 'true' : 'false';
    if ($value === null) return '—';
    return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function m2DesignPhoneView(array $doc, string $profile, string $lang, array $supportedAssets): string
{
    $variants = ['regular-light'=>['عادي · فاتح','Regular · Light'], 'regular-dark'=>['عادي · داكن','Regular · Dark'],
        'ramadan-light'=>['رمضان · فاتح','Ramadan · Light'], 'ramadan-dark'=>['رمضان · داكن','Ramadan · Dark'],
        'eid-light'=>['العيد · فاتح','Eid · Light'], 'eid-dark'=>['العيد · داكن','Eid · Dark']];
    $season = $variants[$profile][$lang === 'en' ? 1 : 0] ?? $profile;
    $tr = static fn (string $ar, string $en): string => $lang === 'en' ? $en : $ar;
    $name = (string) ($doc['name'][$lang] ?? $doc['name']['ar'] ?? 'Madar Al-Huda');
    $tagline = (string) ($doc['tagline'][$lang] ?? $doc['tagline']['ar'] ?? '');
    $iconSource = (string) ($doc['icon']['source'] ?? 'icon-master.svg');
    $iconInfo = $supportedAssets[$iconSource] ?? null;
    $palettesJson = json_encode($doc['palettes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $papersJson = json_encode($doc['readingPapers'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    ob_start(); ?>
<div class="m2-phone-preview" data-m2-phone data-profile="<?= e($profile) ?>" data-m2-phone-profile="<?= e($profile) ?>"
     dir="<?= $lang === 'en' ? 'ltr' : 'rtl' ?>" lang="<?= e($lang) ?>"
     data-m2-phone-lang="<?= e($lang) ?>"
     data-m2-phone-palettes="<?= e($palettesJson) ?>" data-m2-phone-papers="<?= e($papersJson) ?>"
     data-m2-phone-radius="<?= e((string) $doc['radius']) ?>" data-m2-phone-scale="<?= e((string) $doc['textScale']) ?>"
     data-m2-phone-name-ar="<?= e((string) ($doc['name']['ar'] ?? '')) ?>" data-m2-phone-name-en="<?= e((string) ($doc['name']['en'] ?? '')) ?>"
     data-m2-phone-tagline-ar="<?= e((string) ($doc['tagline']['ar'] ?? '')) ?>" data-m2-phone-tagline-en="<?= e((string) ($doc['tagline']['en'] ?? '')) ?>"
     data-m2-phone-icon-base="./?section=design_studio&amp;m2_asset=">
  <div class="m2-phone-notch" aria-hidden="true"></div>
  <div class="m2-phone-status" aria-hidden="true"><span>9:41</span><span>5G ▮▮▮</span></div>
  <div class="m2-phone-brand">
    <?php if (is_array($iconInfo) && !empty($iconInfo['safe']) && is_string($iconInfo['preview'] ?? null)): ?>
      <img class="m2-phone-logo" data-m2-phone-logo src="./?section=design_studio&amp;m2_asset=<?= e(rawurlencode($iconSource)) ?>" alt="" width="32" height="32">
    <?php endif; ?>
    <span data-m2-phone-brand-text><?= e($name) ?></span>
  </div>
  <div class="m2-phone-hero">
    <span class="m2-phone-kicker" data-m2-phone-season><?= e($season) ?></span>
    <strong data-m2-phone-tagline><?= e($tagline) ?></strong>
    <span><?= e($tr('بطاقة معاينة للواجهة الرئيسية', 'Preview card for the home screen')) ?></span>
    <span class="m2-phone-cta"><?= e($tr('ابدأ الورد', 'Start remembrance')) ?></span>
  </div>
  <div class="m2-phone-cards">
    <article class="m2-phone-card">
      <span class="m2-phone-chip"><?= e($tr('أذكار الصباح', 'Morning adhkar')) ?></span>
      <strong><?= e($tr('٧ أذكار', '7 remembrances')) ?></strong>
      <p><?= e($tr('نحو ٦ دقائق', 'About 6 minutes')) ?></p>
    </article>
    <article class="m2-phone-card m2-phone-paper">
      <span class="m2-phone-chip"><?= e($tr('ورقة القراءة', 'Reading paper')) ?></span>
      <strong><?= e($tr('نص تجريبي للمعاينة', 'Synthetic preview text')) ?></strong>
      <p><?= e($tr('تباين النص والخلفية من الثيم المحدد.', 'Text/background contrast from the selected theme.')) ?></p>
    </article>
  </div>
  <article class="m2-phone-card m2-phone-prayer">
    <div><span><?= e($tr('الصلاة القادمة', 'Next prayer')) ?></span><strong><?= e($tr('العصر', 'Asr')) ?></strong></div>
    <bdi dir="ltr">3:18 PM</bdi>
  </article>
  <div class="m2-phone-actions">
    <span class="m2-phone-action"><?= e($tr('زر أساسي', 'Primary action')) ?></span>
    <span class="m2-phone-action secondary"><?= e($tr('زر ثانوي', 'Secondary action')) ?></span>
  </div>
  <nav class="m2-phone-tabbar" aria-label="<?= e($tr('معاينة شريط التنقل', 'Preview tab bar')) ?>">
    <span aria-current="page"><?= e($tr('الرئيسية', 'Home')) ?></span><span><?= e($tr('القرآن', 'Quran')) ?></span><span><?= e($tr('المكتبة', 'Library')) ?></span>
  </nav>
</div>
<?php return (string) ob_get_clean();
}

function m2DesignStudioView(PDO $db, array $user, array $draft, array $viewData = []): void
{
    $allThemes = m2ThemeList($db, true);
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
    if (!in_array($statusFilter, ['', 'draft', 'compiled', 'archived', 'deleted'], true)) $statusFilter = '';
    $themes = array_values(array_filter($allThemes, static function (array $row) use ($q, $statusFilter): bool {
        if ($statusFilter !== '' && (string) $row['status'] !== $statusFilter) return false;
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $hay = mb_strtolower((string) $row['name_ar'] . ' ' . (string) $row['name_en'] . ' ' . (string) $row['id']);
            if (!str_contains($hay, $needle)) return false;
        }
        return true;
    }));
    $selectedId = is_string($_GET['theme'] ?? null) ? $_GET['theme'] : '';
    $selected = $selectedId !== '' ? m2ThemeRow($db, $selectedId) : null;
    if ($selected === null && $selectedId === '' && $themes !== []) {
        $selectedId = (string) $themes[0]['id']; $selected = m2ThemeRow($db, $selectedId);
    } elseif ($selected === null && $selectedId === '' && $allThemes !== []) {
        $selectedId = (string) $allThemes[0]['id']; $selected = m2ThemeRow($db, $selectedId);
    }
    $selectedValid = true;
    if ($selected !== null) {
        try { m2ValidateDesignDocument($selected['body']); }
        catch (Throwable) { $selectedValid = false; }
    }
    $profile = paletteProfile($_GET['profile'] ?? null);
    $previewLang = (($_GET['plang'] ?? 'ar') === 'en') ? 'en' : 'ar';
    $previewMode = (($_GET['pmode'] ?? 'light') === 'dark') ? 'dark' : 'light';
    $tokens = m2DesignTokens();
    $canCreate = m2Can($user, 'm2_theme_create', 'design_studio');
    $canUpdate = m2Can($user, 'm2_theme_update', 'design_studio');
    $canRecover = m2Can($user, 'm2_theme_recover', 'design_studio');
    $canReset = m2Can($user, 'm2_theme_reset', 'design_studio');
    $canRestoreRevision = m2Can($user, 'm2_theme_restore_revision', 'design_studio');
    $canExport = m2Can($user, 'm2_theme_export', 'design_studio');
    $importPreview = $viewData['import_preview'] ?? null;
    $legacySnapshot = null;
    try { $legacySnapshot = m2LegacyAppearanceSnapshot($db, m2Actor($user)); }
    catch (Throwable $failure) { $legacySnapshot = null; }
    $legacyBody = $legacySnapshot['body'] ?? null;
    $legacyProjection = is_array($legacyBody['legacyProjection'] ?? null) ? $legacyBody['legacyProjection'] : null;
    $supportedAssets = m2ThemeSupportedAssets();
    $assetSchema = m2ThemeAssetSchema();
    $previewDoc = $selectedValid && is_array($selected['body'] ?? null) ? $selected['body'] : m2DesignDefaults();
    $previewFallback = !$selectedValid || $selected === null;
    $themeRevisions = [];
    if ($selected !== null) {
        $trStmt = $db->prepare('SELECT revision, actor, at, reason, body FROM m2_theme_revisions WHERE theme_id=? ORDER BY revision DESC LIMIT 20');
        $trStmt->execute([$selected['id']]);
        $themeRevisions = $trStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    $compareDiff = null; $compareError = '';
    $compareFrom = filter_var($_GET['compare_from'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $compareTo = filter_var($_GET['compare_to'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($selected !== null && $compareFrom !== false && $compareTo !== false) {
        try {
            $qFrom = $db->prepare('SELECT body FROM m2_theme_revisions WHERE theme_id=? AND revision=?');
            $qFrom->execute([$selected['id'], $compareFrom]); $rowFrom = $qFrom->fetchColumn();
            $qTo = $db->prepare('SELECT body FROM m2_theme_revisions WHERE theme_id=? AND revision=?');
            $qTo->execute([$selected['id'], $compareTo]); $rowTo = $qTo->fetchColumn();
            if ($rowFrom === false || $rowTo === false) throw new InvalidArgumentException('إحدى المراجعتين غير موجودة.');
            $docFrom = m2ValidateDesignDocument(json_decode((string) $rowFrom, true));
            $docTo = m2ValidateDesignDocument(json_decode((string) $rowTo, true));
            $compareDiff = m2DesignViewDiff($docFrom, $docTo);
        } catch (Throwable $failure) {
            $compareError = m2L('تعذر عرض المقارنة: إحدى المراجعتين تالفة أو غير موجودة.', 'Unable to show comparison: one of the revisions is damaged or missing.');
        }
    }
    $toolQuery = static fn (array $extra = []): string => './?' . http_build_query(['section' => 'design_studio'] + $extra);
    ?>
    <div class="m2-design-root" data-m2-design-root data-m2-admin-lang="<?= e(m2CurrentAdminLang()) ?>">
    <nav class="m2-breadcrumb" aria-label="<?= e(m2L('مسار الصفحة', 'Breadcrumb')) ?>">
      <a href="./?section=home"><?= e(m2L('الإدارة', 'Admin')) ?></a><span aria-hidden="true">/</span><span aria-current="page"><?= e(m2L('استوديو التصميم', 'Design Studio')) ?></span>
    </nav>
    <section class="panel m2-design-hero">
      <div class="m2-design-hero-head">
        <div>
          <p class="m2-kicker"><?= e(m2L('مدار الهدى · مساحة تصميم محلية', 'Madar Al-Huda · Local design workspace')) ?></p>
          <h2><?= e(m2L('استوديو التصميم — مسودات فقط', 'Design Studio — drafts only')) ?></h2>
          <p><?= e(m2L('لقطة مرجعية ثابتة لستة بروفايلات × 38 دورًا و17 زوج تباين وأوراق القراءة الأربع. لا يكتب الاستوديو في أصول المستودع ولا يفعّل أي ثيم ولا يغيّر تطبيق المستخدم.', 'Immutable snapshot of six profiles × 38 roles, 17 contrast pairs and four reading sheets. The studio never writes repository assets, activates a theme or changes the consumer app.')) ?></p>
        </div>
        <div class="m2-design-badges">
          <span class="badge"><?= e(m2L('بصمة اللقطة', 'Snapshot digest')) ?>: <bdi><?= e(substr(M2_DESIGN_TOKENS_SHA256, 0, 16)) ?>…</bdi></span>
          <?php if (is_array($legacySnapshot)): ?><span class="badge published"><?= e(m2L('لقطة المظهر القديم ثابتة', 'Legacy snapshot immutable')) ?>: <bdi><?= e(substr((string) $legacySnapshot['digest'], 0, 16)) ?>…</bdi></span><?php endif; ?>
          <span class="badge muted"><?= e(m2L('المعاينة إدارية تقريبية — ليست مطابقة بكسلة لتطبيق Flutter', 'Administrative approximation — not pixel-verified Flutter parity')) ?></span>
        </div>
      </div>
      <?php if (is_array($legacySnapshot)): ?>
        <div class="m2-legacy-strip">
          <strong><?= e(m2L('لقطة المظهر الفعلي للمكتبة (ثابتة)', 'Immutable actual library appearance snapshot')) ?></strong>
          <span><?= e(m2L('مراجعة الالتقاط', 'captured revision')) ?>: <?= e(m2Number((string) ($legacyBody['capturedLibraryRevision'] ?? ''))) ?></span>
          <span><?= e(m2L('الاستدارة', 'radius')) ?>: <?= e(m2Number((string) ($legacyBody['radius'] ?? ''))) ?> · <?= e(m2L('مقياس الخط', 'text scale')) ?>: <?= e(m2Number((string) ($legacyBody['textScale'] ?? ''))) ?></span>
          <?php if (is_array($legacyProjection)): ?><small class="hint"><?= e(m2L('الإسقاط القديم قبل/بعد الاستيراد', 'Legacy projection before/after import')) ?>: <bdi dir="ltr">primary <?= e((string) ($legacyProjection['primary'] ?? '')) ?> · gold <?= e((string) ($legacyProjection['gold'] ?? '')) ?> · bg <?= e((string) ($legacyProjection['background'] ?? '')) ?> · ink <?= e((string) ($legacyProjection['ink'] ?? '')) ?></bdi></small><?php endif; ?>
        </div>
      <?php else: ?>
        <p class="alert warn"><?= e(m2L('لقطة المظهر القديم غير متاحة مؤقتًا؛ يلزم تفعيل حماية M1.', 'Legacy appearance snapshot is unavailable; M1 protection is required.')) ?></p>
      <?php endif; ?>
    </section>
    <div class="m2-studio-grid">
      <aside class="m2-design-aside">
        <section class="panel">
          <h2><?= e(m2L('الثيمات والمسودات', 'Themes and drafts')) ?></h2>
          <form method="get" action="./" class="m2-filters m2-theme-filter">
            <input type="hidden" name="section" value="design_studio">
            <label><?= e(m2L('بحث في الثيمات', 'Search themes')) ?><input type="search" name="q" value="<?= e($q) ?>" maxlength="120" placeholder="<?= e(m2L('الاسم أو المعرّف', 'Name or ID')) ?>"></label>
            <label><?= e(m2L('الحالة', 'Status')) ?><select name="status">
              <option value=""><?= e(m2L('الكل', 'All')) ?></option>
              <?php foreach (['draft','compiled','archived','deleted'] as $st): ?><option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(m2DesignViewStatusLabel($st)) ?></option><?php endforeach; ?>
            </select></label>
            <button class="quiet"><?= e(m2L('تصفية', 'Filter')) ?></button>
          </form>
          <?php if ($themes === []): ?><p class="empty-state"><?= e(m2L('لا توجد ثيمات مطابقة للبحث أو الفلتر.', 'No themes match this search or filter.')) ?></p><?php endif; ?>
          <div class="m2-theme-list" role="list">
          <?php foreach ($themes as $themeRow): $rowName = ($GLOBALS['adminLang'] ?? 'ar') === 'en' ? $themeRow['name_en'] : $themeRow['name_ar']; ?>
            <a class="m2-theme-item <?= $themeRow['id'] === $selectedId ? 'active' : '' ?>" role="listitem" href="<?= e($toolQuery(['theme' => $themeRow['id'], 'q' => $q, 'status' => $statusFilter])) ?>"<?= $themeRow['id'] === $selectedId ? ' aria-current="page"' : '' ?>>
              <span><strong><?= e($rowName) ?></strong><small><bdi><?= e($themeRow['id']) ?></bdi> · <?= e(m2PaletteProfileLabel((string) $themeRow['base_profile'])) ?> · v<?= e((string) $themeRow['revision']) ?></small></span>
              <span class="badge <?= $themeRow['status'] === 'compiled' ? 'published' : ($themeRow['status'] === 'draft' ? 'warn' : 'muted') ?>"><?= e(m2DesignViewStatusLabel((string) $themeRow['status'])) ?></span>
            </a>
          <?php endforeach; ?>
          </div>
        </section>
        <?php if ($canCreate): ?>
        <section class="panel">
          <h2><?= e(m2L('إنشاء ثيم مسودة', 'Create draft theme')) ?></h2>
          <form method="post" class="m2-form-grid">
            <?php controls('m2_theme_create'); ?>
            <label><?= e(m2L('الاسم بالعربية', 'Arabic name')) ?><input name="name_ar" required maxlength="120"></label>
            <label><?= e(m2L('الاسم بالإنجليزية', 'English name')) ?><input name="name_en" dir="ltr" required maxlength="120"></label>
            <label><?= e(m2L('بروفايل الأساس', 'Base profile')) ?><select name="base_profile"><?php foreach (PALETTE_PROFILES as $id => $label): ?><option value="<?= e($id) ?>"><?= e(m2PaletteProfileLabel($id)) ?></option><?php endforeach; ?></select></label>
            <label><?= e(m2L('استدارة الزوايا', 'Radius')) ?><input type="number" name="radius" min="4" max="32" value="16" required></label>
            <label><?= e(m2L('مقياس الخط', 'Text scale')) ?><input type="number" name="text_scale" min="90" max="125" value="100" required></label>
            <button class="primary"><?= e(m2L('حفظ كمسودة', 'Save draft')) ?></button>
          </form>
        </section>
        <?php endif; ?>
        <details class="panel m2-design-import"<?= $importPreview ? ' open' : '' ?>>
          <summary><?= e(m2L('استيراد حزمة JSON', 'Import JSON bundle')) ?></summary>
          <?php if (!$importPreview): ?>
          <form method="post">
            <?php controls('m2_theme_import_preview'); ?>
            <label><?= e(m2L('حزمة madar-design-theme/1', 'madar-design-theme/1 bundle')) ?><textarea name="theme_json" dir="ltr" rows="7" required></textarea></label>
            <button class="primary"><?= e(m2L('فحص قبل الاستيراد', 'Validate preview')) ?></button>
          </form>
          <?php else: ?>
            <p class="alert"><?= e(m2L('الحزمة صالحة للمعاينة: ', 'Bundle valid for preview: ')) ?><?= e($importPreview['name']['ar'] ?? '') ?> · <?= e($importPreview['baseProfile'] ?? '') ?> · <bdi><?= e(substr((string) $importPreview['digest'], 0, 16)) ?>…</bdi></p>
            <p class="hint"><?= e(m2L('الموافقات والمصدر داخل الملف غير موثوقين ولن يُستوردا؛ ستُستخدم قيم اللقطة المجمّعة ويُستبدل المصدر ببيانات الاستيراد الداخلية.', 'Approvals/provenance in the file are untrusted and will not be imported; compiled default values are used and provenance is replaced.')) ?>
              · creative: <?= e((string) ($importPreview['effectiveApprovals']['creative'] ?? '')) ?> · trademark: <?= e((string) ($importPreview['effectiveApprovals']['trademark'] ?? '')) ?> · androidId: <?= e((string) ($importPreview['effectiveApprovals']['androidId'] ?? '')) ?></p>
            <form method="post">
              <?php controls('m2_theme_import'); ?>
              <input type="hidden" name="theme_json" value="<?= e((string) $importPreview['raw']) ?>">
              <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد الحفظ كمسودة فقط دون تفعيل ومع تجاهل الموافقات/المصدر غير الموثوقين.', 'I confirm saving as a draft only without activation and ignoring untrusted approvals/provenance.')) ?></label>
              <button class="primary"><?= e(m2L('حفظ الثيم كمسودة', 'Save theme draft')) ?></button>
            </form>
          <?php endif; ?>
        </details>
      </aside>
      <div class="m2-design-main">
      <?php if ($selected === null): ?>
        <section class="panel"><p class="empty-state"><?= e(m2L('اختر ثيمًا من القائمة أو أنشئ مسودة جديدة.', 'Select a theme from the list or create a new draft.')) ?></p></section>
      <?php else: ?>
        <section class="panel m2-theme-header">
          <div class="m2-titleline">
            <div>
              <p class="m2-kicker"><?= e(m2DesignViewStatusLabel((string) $selected['status'])) ?> · <bdi><?= e($selected['id']) ?></bdi></p>
              <h2><?= e(($GLOBALS['adminLang'] ?? 'ar') === 'en' ? $selected['name_en'] : $selected['name_ar']) ?></h2>
            </div>
            <div class="m2-theme-header-badges">
              <span class="badge <?= $selected['status'] === 'compiled' ? 'published' : ($selected['status'] === 'draft' ? 'warn' : 'muted') ?>"><?= e(m2DesignViewStatusLabel((string) $selected['status'])) ?></span>
              <span class="badge">v<bdi><?= e((string) $selected['revision']) ?></bdi></span>
              <span class="badge muted"><?= e(m2PaletteProfileLabel((string) $selected['base_profile'])) ?></span>
            </div>
          </div>
          <p class="hint"><?= e(m2L('المعرّف الثابت', 'Stable ID')) ?>: <bdi><?= e($selected['id']) ?></bdi> · <?= e(m2L('الأساس', 'base')) ?>: <?= e(m2PaletteProfileLabel((string) $selected['base_profile'])) ?> · <?= e(m2L('آخر تحديث', 'updated')) ?>: <?= e(m2ViewDate((int) $selected['updated_at'])) ?></p>
          <div class="m2-theme-tools">
            <?php if ($selectedValid && $selected['status'] !== 'deleted' && $canExport): ?>
              <a class="button quiet" href="<?= e($toolQuery(['theme' => $selected['id'], 'm2_theme_export' => $selected['id']])) ?>"><?= e(m2L('تنزيل JSON', 'Download JSON')) ?></a>
            <?php endif; ?>
            <?php if ($selectedValid && $selected['status'] !== 'compiled' && $selected['status'] !== 'deleted'): ?>
              <form method="post" class="m2-lifecycle-inline"><?php controls('m2_theme_duplicate'); ?><input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>">
                <input name="name_ar" value="<?= e($selected['name_ar'] . ' — نسخة') ?>" aria-label="<?= e(m2L('اسم النسخة عربي', 'Copy Arabic name')) ?>" required maxlength="120">
                <input name="name_en" dir="ltr" value="<?= e($selected['name_en'] . ' copy') ?>" aria-label="<?= e(m2L('اسم النسخة إنجليزي', 'Copy English name')) ?>" required maxlength="120">
                <button class="quiet"><?= e(m2L('نسخ الثيم', 'Duplicate theme')) ?></button></form>
            <?php endif; ?>
            <?php if ($selected['status'] === 'draft'): ?>
              <form method="post" class="inline"><?php controls('m2_theme_archive'); ?><input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>"><button class="quiet"><?= e(m2L('أرشفة', 'Archive')) ?></button></form>
              <form method="post" class="inline"><?php controls('m2_theme_delete'); ?><input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>"><button class="quiet danger"><?= e(m2L('حذف ناعم', 'Soft delete')) ?></button></form>
            <?php elseif (in_array($selected['status'], ['archived','deleted'], true)): ?>
              <form method="post" class="inline"><?php controls('m2_theme_restore'); ?><input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>"><button class="primary"><?= e(m2L('استعادة كمسودة', 'Restore as draft')) ?></button></form>
            <?php endif; ?>
          </div>
        </section>
        <?php if ($compareDiff !== null || $compareError !== ''): ?>
        <section class="panel m2-compare-panel" id="m2-theme-compare">
          <h2><?= e(m2L('مقارنة المراجعات', 'Revision comparison')) ?> · v<?= e((string) $compareFrom) ?> ↔ v<?= e((string) $compareTo) ?></h2>
          <?php if ($compareError !== ''): ?><p class="alert warn" role="alert"><?= e($compareError) ?></p>
          <?php else: ?>
            <p><?= e(m2L('عدد القيم المختلفة', 'Changed values')) ?>: <?= e(m2Number((string) count($compareDiff))) ?></p>
            <?php if ($compareDiff === []): ?><p class="empty-state"><?= e(m2L('المراجعتان متطابقتان في القيم المدعومة.', 'Both revisions have identical supported values.')) ?></p><?php endif; ?>
            <div class="m2-table-wrap"><table class="m2-table"><thead><tr><th><?= e(m2L('الحقل', 'Field')) ?></th><th>v<?= e((string) $compareFrom) ?></th><th>v<?= e((string) $compareTo) ?></th></tr></thead><tbody>
            <?php foreach ($compareDiff as $change): ?><tr><td><bdi><?= e($change['field']) ?></bdi></td><td><del><bdi><?= e(m2DesignViewValue($change['before'])) ?></bdi></del></td><td><ins><bdi><?= e(m2DesignViewValue($change['after'])) ?></bdi></ins></td></tr><?php endforeach; ?>
            </tbody></table></div>
          <?php endif; ?>
          <p><a class="button quiet" href="<?= e($toolQuery(['theme' => $selected['id'], 'profile' => $profile, 'plang' => $previewLang, 'pmode' => $previewMode])) ?>"><?= e(m2L('إغلاق المقارنة', 'Close comparison')) ?></a></p>
        </section>
        <?php endif; ?>
        <?php if (!$selectedValid): ?>
          <section class="panel m2-damaged-theme">
            <p class="alert warn" role="alert"><?= e(m2L('مستند الثيم تالف؛ المعاينة تستخدم اللقطة المجمعة ولا يمكن تحريره.', 'Theme document is damaged; preview uses the compiled snapshot and editing is disabled.')) ?></p>
            <?php if ($canRecover && !str_starts_with((string) $selected['id'], 'compiled-') && !in_array($selected['status'], ['compiled','default'], true)): ?>
              <form method="post"><?php controls('m2_theme_recover'); ?><input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>">
                <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد استعادة المسودة التالفة من اللقطة المجمّعة دون تفعيل.', 'I confirm recovering the damaged draft from the compiled snapshot without activation.')) ?></label>
                <button class="quiet"><?= e(m2L('استعادة اللقطة المجمّعة كمسودة', 'Recover compiled snapshot as draft')) ?></button></form>
            <?php endif; ?>
          </section>
        <?php endif; ?>
        <div class="m2-design-workbench">
          <div class="m2-design-controls">
          <?php if ($selectedValid && $selected['status'] === 'draft'): ?>
            <section class="panel">
              <div class="m2-titleline"><h2><?= e(m2L('تحرير مسودة الثيم', 'Edit theme draft')) ?></h2>
                <span class="badge warn" data-m2-design-dirty role="status" hidden><?= e(m2L('تعديلات غير محفوظة (معاينة محلية)', 'Unsaved changes (local preview)')) ?></span>
                <span class="badge published" data-m2-design-saved role="status"><?= e(m2L('مسودة محفوظة', 'Saved draft')) ?></span>
              </div>
              <form method="post" class="m2-form-grid m2-design-editor" data-m2-design-editor
                    data-m2-contrast-pairs="<?= e(json_encode($tokens['paletteContrastPairs'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
                <?php controls('m2_theme_update'); ?>
                <input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>">
                <input type="hidden" name="revision" value="<?= e((string) $selected['revision']) ?>">
                <label><?= e(m2L('الاسم بالعربية', 'Arabic name')) ?><input name="name_ar" value="<?= e($selected['name_ar']) ?>" required maxlength="120"></label>
                <label><?= e(m2L('الاسم بالإنجليزية', 'English name')) ?><input name="name_en" dir="ltr" value="<?= e($selected['name_en']) ?>" required maxlength="120"></label>
                <label><?= e(m2L('الشعار النصي بالعربية', 'Tagline AR')) ?><input name="tagline_ar" dir="rtl" maxlength="300" value="<?= e((string) ($previewDoc['tagline']['ar'] ?? '')) ?>"></label>
                <label><?= e(m2L('الشعار النصي بالإنجليزية', 'Tagline EN')) ?><input name="tagline_en" dir="ltr" maxlength="300" value="<?= e((string) ($previewDoc['tagline']['en'] ?? '')) ?>"></label>
                <label><?= e(m2L('بروفايل الأساس', 'Base profile')) ?><select name="base_profile"><?php foreach (PALETTE_PROFILES as $id => $label): ?><option value="<?= e($id) ?>" <?= $id === $selected['base_profile'] ? 'selected' : '' ?>><?= e(m2PaletteProfileLabel($id)) ?></option><?php endforeach; ?></select></label>
                <label><?= e(m2L('الاستدارة', 'Radius')) ?><input type="number" name="radius" min="4" max="32" value="<?= e((string) ($previewDoc['radius'] ?? 16)) ?>" required></label>
                <label><?= e(m2L('مقياس الخط', 'Text scale')) ?><input type="number" name="text_scale" min="90" max="125" value="<?= e((string) ($previewDoc['textScale'] ?? 100)) ?>" required></label>
                <details class="m2-identity-edit"><summary><?= e(m2L('الهوية والشعارات المرجعية (مسودة)', 'Identity and reference logos (draft)')) ?></summary>
                  <label><?= e(m2L('مصدر الأيقونة المرجعية', 'Reference icon source')) ?><select name="icon_source">
                    <?php foreach (['icon-master.svg','icon-monochrome.svg'] as $iconOption): ?><option value="<?= e($iconOption) ?>" <?= ($previewDoc['icon']['source'] ?? '') === $iconOption ? 'selected' : '' ?>><?= e($iconOption) ?></option><?php endforeach; ?>
                  </select></label>
                  <?php foreach ($assetSchema as $assetKey => $assetMeta): $meta = $previewDoc['assets'][$assetKey] ?? []; ?>
                    <fieldset><legend><bdi><?= e($assetKey) ?></bdi></legend>
                      <?php foreach ($assetMeta['keys'] as $metaKey): ?>
                        <?php if ($metaKey === 'role'): ?><label><?= e(m2L('الدور', 'Role')) ?><input name="assets[<?= e($assetKey) ?>][role]" value="<?= e((string) ($meta['role'] ?? $assetMeta['role'])) ?>" readonly></label>
                        <?php elseif ($metaKey === 'mode'): ?><label><?= e(m2L('النمط', 'Mode')) ?><select name="assets[<?= e($assetKey) ?>][mode]"><?php foreach ($assetMeta['mode'] as $modeOption): ?><option value="<?= e($modeOption) ?>" <?= ($meta['mode'] ?? '') === $modeOption ? 'selected' : '' ?>><?= e($modeOption) ?></option><?php endforeach; ?></select></label>
                        <?php elseif ($metaKey === 'locale'): ?><label><?= e(m2L('اللغة', 'Locale')) ?><input name="assets[<?= e($assetKey) ?>][locale]" value="<?= e((string) ($meta['locale'] ?? $assetMeta['locale'])) ?>" readonly></label><?php endif; ?>
                      <?php endforeach; ?>
                    </fieldset>
                  <?php endforeach; ?>
                </details>
                <details class="m2-palette-edit"><summary><?= e(m2L('تعديل ألوان بروفايل الأساس', 'Edit base profile palette')) ?></summary>
                  <div class="m2-palette-roles">
                  <?php foreach (PALETTE_ROLE_GROUPS as $group => $roles): ?>
                    <fieldset><legend><?= e(m2PaletteGroupLabel($group)) ?></legend>
                    <?php foreach ($roles as $role => $label): $val = $previewDoc['palettes'][$selected['base_profile']][$role] ?? ''; ?>
                      <label><?= e(m2PaletteRoleLabel($role, $label)) ?><?php if (paletteAlpha($role)): ?><input name="palette[<?= e($role) ?>]" dir="ltr" value="<?= e($val) ?>" pattern="#([0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})"><?php else: ?><span class="color-row"><input type="color" name="palette[<?= e($role) ?>]" value="<?= e(strtolower(substr($val, 0, 7))) ?>"><bdi dir="ltr"><?= e($val) ?></bdi></span><?php endif; ?></label>
                    <?php endforeach; ?>
                    </fieldset>
                  <?php endforeach; ?>
                  </div>
                </details>
                <div class="alert" data-m2-contrast-status role="status"><?= e(m2L('فحص التباين الحي: 17/17 ناجح', 'Live contrast check: 17/17 pass')) ?></div>
                <button class="primary"><?= e(m2L('حفظ تعديل المسودة', 'Save draft changes')) ?></button>
              </form>
              <?php if ($canReset): ?>
              <details class="m2-reset-panel"><summary><?= e(m2L('إعادة ضبط قيم مدعومة', 'Reset supported values')) ?></summary>
                <form method="post" class="m2-reset-form">
                  <?php controls('m2_theme_reset'); ?>
                  <input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>">
                  <input type="hidden" name="revision" value="<?= e((string) $selected['revision']) ?>">
                  <label><?= e(m2L('القيمة المطلوب إرجاعها للافتراضي المدعوم', 'Value to reset to supported default')) ?><select name="scope">
                    <option value="palette"><?= e(m2L('ألوان بروفايل محدد', 'One palette profile colors')) ?></option>
                    <option value="radius"><?= e(m2L('استدارة الزوايا', 'Radius')) ?></option>
                    <option value="textScale"><?= e(m2L('مقياس الخط', 'Text scale')) ?></option>
                    <option value="tagline"><?= e(m2L('الشعار النصي', 'Tagline')) ?></option>
                    <option value="icon"><?= e(m2L('مصدر الأيقونة', 'Icon source')) ?></option>
                    <option value="assets"><?= e(m2L('بيانات الشعارات المرجعية', 'Reference logo metadata')) ?></option>
                    <option value="all"><?= e(m2L('كل القيم البصرية المدعومة (مع الإبقاء على الاسم والأساس)', 'All supported visual values (keep name/base)')) ?></option>
                  </select></label>
                  <label><?= e(m2L('بروفايل الألوان (لنطاق الألوان)', 'Palette profile (for palette scope)')) ?><select name="profile"><?php foreach (PALETTE_PROFILES as $id => $label): ?><option value="<?= e($id) ?>" <?= $id === $selected['base_profile'] ? 'selected' : '' ?>><?= e(m2PaletteProfileLabel($id)) ?></option><?php endforeach; ?></select></label>
                  <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد إعادة الضبط الصريحة دون تفعيل أو نشر.', 'I confirm this explicit reset without activation or publishing.')) ?></label>
                  <button class="quiet danger"><?= e(m2L('إعادة الضبط كمسودة جديدة', 'Reset as new draft revision')) ?></button>
                </form>
              </details>
              <?php endif; ?>
            </section>
          <?php elseif ($selectedValid): ?>
            <section class="panel"><p class="hint"><?= e(m2L('هذا الثيم غير قابل للتحرير في حالته الحالية.', 'This theme is not editable in its current state.')) ?> <?php if ($selected['status'] === 'compiled'): ?><?= e(m2L('الافتراضيات المجمعة محمية ولا تُعدّل.', 'Compiled defaults are protected.')) ?><?php endif; ?></p></section>
          <?php endif; ?>
            <section class="panel m2-theme-revisions">
              <h2><?= e(m2L('إصدارات الثيم والمقارنة والاستعادة', 'Theme revisions, compare and restore')) ?> (<?= e(m2Number((string) count($themeRevisions))) ?>)</h2>
              <?php if ($themeRevisions === []): ?><p class="empty-state"><?= e(m2L('لا إصدارات محفوظة بعد.', 'No saved revisions yet.')) ?></p><?php endif; ?>
              <?php foreach ($themeRevisions as $tr): $trRev = (int) $tr['revision']; ?>
                <details class="m2-revision">
                  <summary>v<?= e((string) $trRev) ?> · <?= e(m2ViewDate((int) $tr['at'])) ?> · <?= e((string) $tr['reason']) ?> · <bdi><?= e((string) $tr['actor']) ?></bdi></summary>
                  <p class="hint"><?= e(m2L('قارن هذه المراجعة بالحالية', 'Compare this revision with current')) ?>: <a class="button quiet" href="<?= e($toolQuery(['theme' => $selected['id'], 'compare_from' => $trRev, 'compare_to' => (int) $selected['revision']])) ?>">v<?= e((string) $trRev) ?> ↔ v<?= e((string) $selected['revision']) ?></a></p>
                  <?php if ($canRestoreRevision && $selectedValid && $selected['status'] === 'draft' && $trRev < (int) $selected['revision']): ?>
                  <form method="post" class="m2-restore-revision-form">
                    <?php controls('m2_theme_restore_revision'); ?>
                    <input type="hidden" name="theme_id" value="<?= e($selected['id']) ?>">
                    <input type="hidden" name="revision" value="<?= e((string) $selected['revision']) ?>">
                    <input type="hidden" name="target_revision" value="<?= e((string) $trRev) ?>">
                    <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد استعادة هذه المراجعة كمسودة جديدة دون تفعيل.', 'I confirm restoring this revision as a new draft without activation.')) ?></label>
                    <button class="quiet"><?= e(m2L('استعادة هذه المراجعة كمسودة', 'Restore this revision as draft')) ?></button>
                  </form>
                  <?php endif; ?>
                </details>
              <?php endforeach; ?>
            </section>
          </div>
          <div class="m2-design-preview">
            <section class="panel m2-preview-panel">
              <h2><?= e(m2L('المعاينة الحية والهاتف', 'Live preview and phone')) ?></h2>
              <div class="m2-preview-state-strip">
                <span class="badge published"><?= e($selected['status'] === 'compiled' ? m2L('افتراضي مجمّع', 'Compiled default') : m2L('مسودة محفوظة', 'Saved draft')) ?></span>
                <span class="badge warn" data-m2-preview-unsaved hidden><?= e(m2L('معاينة محلية غير محفوظة', 'Local unsaved preview')) ?></span>
                <span class="badge muted"><?= e(m2L('غير مفعّل على المستهلك', 'Not activated on consumers')) ?></span>
              </div>
              <form method="get" action="./" class="m2-filters m2-preview-controls">
                <input type="hidden" name="section" value="design_studio">
                <input type="hidden" name="theme" value="<?= e($selected['id']) ?>">
                <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
                <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
                <label><?= e(m2L('البروفايل / الموسم والوضع', 'Profile / season and mode')) ?><select name="profile"><?php foreach (PALETTE_PROFILES as $id => $label): ?><option value="<?= e($id) ?>" <?= $profile === $id ? 'selected' : '' ?>><?= e(m2PaletteProfileLabel($id)) ?></option><?php endforeach; ?></select></label>
                <label><?= e(m2L('اللغة', 'Language')) ?><select name="plang"><option value="ar" <?= $previewLang === 'ar' ? 'selected' : '' ?>>العربية RTL</option><option value="en" <?= $previewLang === 'en' ? 'selected' : '' ?>>English LTR</option></select></label>
                <label><?= e(m2L('الوضع', 'Mode')) ?><select name="pmode"><option value="light" <?= $previewMode === 'light' ? 'selected' : '' ?>>Light</option><option value="dark" <?= $previewMode === 'dark' ? 'selected' : '' ?>>Dark</option></select></label>
                <button class="quiet"><?= e(m2L('تحديث المعاينة', 'Update preview')) ?></button>
              </form>
              <?php if ($selectedValid && $selected['status'] === 'draft'): ?>
                <label class="m2-local-profile-label"><?= e(m2L('تبديل فوري لبروفايل المعاينة (محليًا)', 'Instant local preview profile switch')) ?><select data-m2-preview-local-profile><?php foreach (PALETTE_PROFILES as $id => $label): ?><option value="<?= e($id) ?>" <?= $profile === $id ? 'selected' : '' ?>><?= e(m2PaletteProfileLabel($id)) ?></option><?php endforeach; ?></select></label>
              <?php endif; ?>
              <link rel="stylesheet" href="./?section=design_studio&amp;m2_preview_css=1&amp;theme=<?= e($selected['id']) ?>&amp;profile=<?= e($profile) ?>&amp;lang=<?= e($previewLang) ?>&amp;mode=<?= e($previewMode) ?>">
              <?php if ($previewFallback): ?><p class="alert warn"><?= e(m2L('المعاينة تستخدم اللقطة المجمعة كاحتياطي آمن.', 'Preview uses the compiled snapshot as a safe fallback.')) ?></p><?php endif; ?>
              <div class="m2-phone-stage">
                <?= m2DesignPhoneView($previewDoc, $profile, $previewLang, $supportedAssets) ?>
              </div>
              <p class="hint"><?= e(m2L('معاينة الهاتف تمثيل إداري تقريبي للاتجاه والألوان والاستدارة ومقياس الخط والأصول؛ لا تُطبّق الثيم على هيكل الإدارة ولا تغيّر إعدادات التطبيق.', 'The phone preview is an administrative approximation of direction, colors, radius, scale and assets; it never applies the theme to the admin shell or changes app settings.')) ?></p>
              <details class="m2-specimen-details"><summary><?= e(m2L('معاينة المكونات الإضافية', 'Additional component specimen')) ?></summary>
                <div class="m2-specimen" dir="<?= $previewLang === 'en' ? 'ltr' : 'rtl' ?>" lang="<?= e($previewLang) ?>" data-profile="<?= e($profile) ?>">
                  <div class="m2-hero"><span class="m2-chip"><?= e($previewLang === 'en' ? 'Now' : 'الآن') ?></span><h3><?= e($previewLang === 'en' ? 'Morning adhkar' : 'أذكار الصباح') ?></h3><p><?= e($previewLang === 'en' ? '7 remembrances · about 6 minutes' : '٧ أذكار · نحو ٦ دقائق') ?></p><button type="button" class="m2-btn"><?= e($previewLang === 'en' ? 'Continue' : 'أكمل') ?></button></div>
                  <div class="m2-card"><strong><?= e($previewLang === 'en' ? 'Next prayer' : 'الصلاة القادمة') ?></strong><p><?= e($previewLang === 'en' ? 'Asr 3:18 PM' : 'العصر ٣:١٨ م') ?></p></div>
                  <div class="m2-card"><span class="m2-chip"><?= e($previewLang === 'en' ? 'Secondary action' : 'زر ثانوي') ?></span> <button type="button" class="m2-btn secondary"><?= e($previewLang === 'en' ? 'Open library' : 'افتح المكتبة') ?></button> <button type="button" class="m2-btn error"><?= e($previewLang === 'en' ? 'Error state' : 'حالة خطأ') ?></button></div>
                  <div class="m2-splash"><strong><?= e($previewLang === 'en' ? 'Launch background' : 'خلفية الإطلاق') ?></strong></div>
                </div>
              </details>
            </section>
          </div>
        </div>
        <section class="panel m2-design-tech">
          <details>
            <summary><?= e(m2L('معلومات اللقطة المرجعية والأصول المدعومة', 'Reference snapshot and supported assets')) ?></summary>
            <p><?= e(m2L('البروفايلات', 'Profiles')) ?>: <?= e(m2Number((string) count($tokens['palettes']))) ?> · <?= e(m2L('الأدوار لكل بروفايل', 'roles per profile')) ?>: <?= e(m2Number((string) count(m2ThemeRoles()))) ?> · <?= e(m2L('أزواج التباين', 'contrast pairs')) ?>: <?= e(m2Number((string) count($tokens['paletteContrastPairs']))) ?> · <?= e(m2L('أوراق القراءة', 'reading papers')) ?>: <?= e(m2Number((string) count($tokens['readingPapers']))) ?></p>
            <?php $allChecks = []; foreach ($tokens['palettes'] as $prof => $colors) { $bad = array_filter(paletteChecks($colors), static fn ($c) => !$c['ok']); if ($bad !== []) $allChecks[$prof] = count($bad); } ?>
            <p><?= $allChecks === [] ? e(m2L('جميع أزواج التباين الـ17 ناجحة في البروفايلات الستة.', 'All 17 contrast pairs pass in all six profiles.')) : e(json_encode($allChecks, JSON_UNESCAPED_UNICODE)) ?></p>
            <p><?= e(m2L('الخطوط', 'Typography')) ?>: <?= e(implode(' · ', array_unique(array_values(array_intersect_key($tokens['typography'], array_flip(['uiArabic','wordmark','quran','hadith'])))))) ?></p>
            <div class="m2-asset-grid">
            <?php foreach ($supportedAssets as $assetName => $assetInfo): ?>
              <div class="m2-asset-card">
                <?php if ($assetInfo['safe'] && is_string($assetInfo['preview'])): ?>
                  <img src="./?section=design_studio&amp;m2_asset=<?= e(rawurlencode($assetName)) ?>" alt="<?= e($assetName) ?>" width="72" height="72" loading="lazy">
                <?php else: ?><span class="badge warn"><?= e(m2L('غير متاح', 'unavailable')) ?></span><?php endif; ?>
                <strong><bdi><?= e($assetName) ?></bdi></strong><br>
                <small><?= e((string) ($assetInfo['role'] ?? '')) ?> · <?= e($assetInfo['exists'] ? m2L('مضمن', 'packaged') : m2L('مفقود', 'missing')) ?><?php if (!empty($assetInfo['sha256'])): ?> · <bdi><?= e(substr((string) $assetInfo['sha256'], 0, 12)) ?>…</bdi><?php endif; ?></small>
                <?php if (!empty($assetInfo['reason'])): ?><br><small><?= e((string) $assetInfo['reason']) ?></small><?php endif; ?>
              </div>
            <?php endforeach; ?>
            </div>
            <?php if (is_array($legacySnapshot)): ?><p class="hint"><?= e(m2L('المصدر', 'Source')) ?>: tokens.json (<?= e(m2L('نسخة ثابتة', 'immutable snapshot')) ?>) · <?= e(m2L('لقطة المظهر الفعلي', 'Actual appearance snapshot')) ?> <bdi><?= e((string) $legacySnapshot['digest']) ?></bdi></p><?php endif; ?>
            <p class="hint"><?= e(m2L('الترخيص/العلامة التجارية تظل قرارات بشرية؛ المعاينة لا تثبت مطابقة بصرية مع تطبيق Flutter.', 'Rights/trademark remain human decisions; the preview does not claim visual parity with the Flutter app.')) ?></p>
          </details>
        </section>
      <?php endif; ?>
      </div>
    </div>
    </div>
    <?php
}
