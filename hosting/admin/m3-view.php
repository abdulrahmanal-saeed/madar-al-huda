<?php
declare(strict_types=1);

/*
 * M3 owner screen: paired themes, Home editor, bounded design tokens,
 * feature/maintenance controls, registered verification keys, signed releases,
 * higher-generation rollback and isolated private Flutter preview.
 * Every button writes only draft or staged history; activation is explicit.
 */

function m3ViewJson(mixed $value): string
{
    return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
}

function m3ViewTime(?int $stamp): string
{
    return $stamp ? gmdate('Y-m-d H:i', $stamp) . ' UTC' : '—';
}

function m3ViewDateInput(?int $stamp): string
{
    return $stamp ? gmdate('Y-m-d\TH:i', $stamp) : '';
}

/** The real Flutter web build opened on a private preview. [$more] is read by that preview only (a day, decorations off). */
function m3PreviewWebUrl(string $token, array $more = []): string
{
    $web = getenv('MADAR_M3_WEB_URL');
    $web = is_string($web) && trim($web) !== '' ? trim($web) : '/';
    // The real Flutter Web build is served at /; /app/ is the shared-link
    // landing page and must never host the private preview iframe.
    if ($web === '/app' || $web === '/app/' || str_starts_with($web, '/app?')) $web = '/';
    $base = $web === '/' ? '/' : rtrim($web, '/') . '/';
    return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query(['m3_preview' => $token] + $more);
}

function m3RenderSection(PDO $db, array $user, string $section): void
{
    if (!m3Enabled() || !m3Protected()) {
        echo '<section class="panel"><p>' . e(m3L('وحدة M3 غير مفعّلة في هذه البيئة.', 'M3 is not enabled in this environment.')) . '</p></section>';
        return;
    }
    if ($section !== 'm3_release') {
        echo '<section class="panel"><p>' . e(m3L('قسم غير معروف.', 'Unknown section.')) . '</p></section>';
        return;
    }
    m3Prepare($db);
    $draftState = m3Draft($db);
    $draft = m3ValidateDraft($draftState['body'], null, true);
    $pairs = m3PairList($db);
    $keys = m3KeyList($db);
    // The schema 2 half of a pair is shown on the row of the release it was signed with.
    $all = m3ReleaseList($db, 80);
    $twins = [];
    foreach (array_reverse($all) as $r) if ($r['twin_of'] !== null) $twins[$r['twin_of']][] = $r['generation'];
    $releases = array_slice(array_filter($all, static fn (array $r): bool => $r['twin_of'] === null), 0, 40);
    $themes = m2ThemeList($db);
    $activeKey = 0;
    foreach ($keys as $key) if (($key['status'] ?? '') === 'active') $activeKey++;
    $signingConfigured = is_string(getenv('MADAR_M3_SIGNING_KEY')) && trim((string) getenv('MADAR_M3_SIGNING_KEY')) !== '';
    $previewToken = $_SESSION['m3_preview_token'] ?? null;
    if (!is_string($previewToken) || preg_match('/^[a-f0-9]{48}$/D', $previewToken) !== 1) $previewToken = null;
    $previewUrl = $previewToken === null ? null : m3PreviewWebUrl($previewToken);
    $draftRevision = (int) $draftState['revision'];
    ?>
    <section class="panel m3-panel" aria-labelledby="m3-title">
      <div class="m3-head">
        <div>
          <h2 id="m3-title"><?= e(m3L('إصدار وتكوين Google Play', 'Google Play configuration and release')) ?></h2>
          <p class="hint"><?= e(m3L('كل التعديلات هنا تبقى مسودة أو إصدارًا مرحليًا حتى تضغط تفعيل إصدار موقّع. لا يوجد رفع إلى Play ولا كود بعيد.', 'Every change stays a draft or staged release until you explicitly activate a signed release. Nothing here uploads to Play or sends executable code.')) ?></p>
        </div>
        <dl class="m3-facts">
          <div><dt><?= e(m3L('مراجعة المسودة', 'Draft revision')) ?></dt><dd><?= e((string) $draftRevision) ?></dd></div>
          <div><dt><?= e(m3L('مفاتيح نشطة', 'Active keys')) ?></dt><dd><?= e((string) $activeKey) ?></dd></div>
          <div><dt><?= e(m3L('مفتاح التوقيع', 'Signing key')) ?></dt><dd class="badge <?= $signingConfigured ? 'published' : 'warn' ?>"><?= e($signingConfigured ? m3L('مُهيأ في البيئة', 'Configured in environment') : m3L('غير مُهيأ', 'Not configured')) ?></dd></div>
        </dl>
      </div>

      <?php if ($previewToken !== null && $previewUrl !== null): ?>
      <div class="m3-preview-box" id="m3-private-preview">
        <h3><?= e(m3L('معاينة Flutter الخاصة', 'Private Flutter preview')) ?></h3>
        <p class="hint"><?= e(m3L('رابط مؤقت مرتبط بجلستك ولمراجعة هذه المراجعة من المسودة فقط. غير مفهرس وممنوع الوصول بدون جلسة المالك.', 'Temporary link tied to your session and this draft revision only. Noindex and denied without the owner session.')) ?></p>
        <p><a href="<?= e($previewUrl) ?>" target="_blank" rel="noopener"><?= e(m3L('فتح المعاينة في نافذة خاصة', 'Open preview in a private window')) ?></a></p>
        <fieldset class="m3-sizes">
          <legend><?= e(m3L('مقاس المعاينة', 'Preview viewport')) ?></legend>
          <?php foreach (['auto'=>['تلقائي','Fit'], '320'=>['هاتف صغير','Small phone'], '390'=>['هاتف متوسط','Medium phone'], '430'=>['هاتف كبير','Large phone'], '768'=>['جهاز لوحي','Tablet'], '1200'=>['شاشة واسعة','Wide']] as $size=>$labels): ?>
            <label><input type="radio" name="m3_size" value="<?= e((string)$size) ?>" <?= $size==='auto'?'checked':'' ?>>
              <?= e(m3L($labels[0],$labels[1])) ?><?= $size==='auto'?'':' · '.(int)$size ?></label>
          <?php endforeach; ?>
        </fieldset>
        <div class="m3-screen" tabindex="0" role="region" aria-label="<?= e(m3L('معاينة قابلة للتمرير', 'Scrollable preview')) ?>">
        <iframe class="m3-preview-frame" src="<?= e($previewUrl) ?>" title="<?= e(m3L('معاينة Flutter الخاصة', 'Private Flutter preview')) ?>" referrerpolicy="no-referrer" loading="eager"></iframe>
        </div>
        <form method="post"><?php controls('m3_preview_revoke'); ?><input type="hidden" name="token" value="<?= e($previewToken) ?>"><button class="quiet"><?= e(m3L('إلغاء رابط المعاينة', 'Revoke preview link')) ?></button></form>
      </div>
      <?php endif; ?>

      <div class="m3-grid">
        <article class="m3-card">
          <h3><?= e(m3L('أزواج السمات', 'Paired themes')) ?></h3>
          <p class="hint"><?= e(m3L('اختر سمتَين من استوديو التصميم: فاتحة وغامقة. لكل سمة 6 ملفات × 38 دورًا = 228 قيمة ألوان.', 'Choose light and dark documents from Design Studio. Each theme keeps 6 profiles × 38 roles = 228 colour values.')) ?></p>
          <?php if ($pairs === []): ?><p class="hint"><?= e(m3L('لا توجد أزواج بعد؛ الافتراضي المجمّع يعمل.', 'No pairs yet; the compiled default is active.')) ?></p><?php endif; ?>
          <table class="m3-table">
            <thead><tr><th><?= e(m3L('الزوج', 'Pair')) ?></th><th><?= e(m3L('فاتحة', 'Light')) ?></th><th><?= e(m3L('غامقة', 'Dark')) ?></th><th><?= e(m3L('الحالة', 'Status')) ?></th><th></th></tr></thead>
            <tbody>
              <?php foreach ($pairs as $pair): ?>
              <tr>
                <td><bdi><?= e($pair['name_en']) ?></bdi> / <bdi><?= e($pair['name_ar']) ?></bdi><br><code><?= e($pair['id']) ?></code></td>
                <td><code><?= e($pair['light_theme_id']) ?></code></td>
                <td><code><?= e($pair['dark_theme_id']) ?></code></td>
                <td><span class="badge"><?= e($pair['status']) ?></span></td>
                <td>
                  <?php if (($draft['design']['pairId'] ?? null) !== $pair['id']): ?>
                  <form method="post"><?php controls('m3_pair_activate'); ?><input type="hidden" name="pair" value="<?= e($pair['id']) ?>"><button class="quiet"><?= e(m3L('اختيار في المسودة', 'Select in draft')) ?></button></form>
                  <?php else: ?><span class="badge published"><?= e(m3L('مختار في المسودة', 'Selected in draft')) ?></span><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <?php if (($draft['design']['pairId'] ?? null) !== null): ?>
          <form method="post"><?php controls('m3_pair_deactivate'); ?><button class="quiet"><?= e(m3L('إلغاء الزوج والرجوع للافتراضي', 'Deactivate pair and use default')) ?></button></form>
          <?php endif; ?>
          <form method="post" class="m3-form">
            <?php controls('m3_pair_create'); ?>
            <label><?= e(m3L('اسم الزوج بالعربية', 'Pair name (Arabic)')) ?><input name="name_ar" maxlength="160" required></label>
            <label><?= e(m3L('اسم الزوج بالإنجليزية', 'Pair name (English)')) ?><input name="name_en" maxlength="160" required></label>
            <label><?= e(m3L('سمة الوضع الفاتح', 'Light theme')) ?><select name="light_theme"><?php foreach ($themes as $theme): ?><option value="<?= e($theme['id']) ?>"><?= e($theme['name_en']) ?> (<?= e((string) $theme['base_profile']) ?>)</option><?php endforeach; ?></select></label>
            <label><?= e(m3L('سمة الوضع الغامق', 'Dark theme')) ?><select name="dark_theme"><?php foreach ($themes as $theme): ?><option value="<?= e($theme['id']) ?>"><?= e($theme['name_en']) ?> (<?= e((string) $theme['base_profile']) ?>)</option><?php endforeach; ?></select></label>
            <button class="quiet"><?= e(m3L('إنشاء زوج في المسودة', 'Create pair in draft')) ?></button>
          </form>
        </article>

        <article class="m3-card">
          <h3><?= e(m3L('الهوية وشاشة البدء والمؤشر', 'Brand marks, splash and loader')) ?></h3>
          <p class="hint"><?= e(m3L('الموارد الأصلية للأيقونة واسم التطبيق وشاشة Android لا تتغير من هنا؛ هذه مواضع Flutter المسموح بها فقط.', 'Native launcher icon, app label and Android launch screen are not changed here; only approved Flutter slots.')) ?></p>
          <form method="post" class="m3-form">
            <?php controls('m3_design_splash_save'); ?>
            <label><?= e(m3L('مدة شاشة Flutter (مللي ثانية، 0–1800)', 'Flutter splash duration (ms, 0–1800)')) ?><input type="number" name="splash_duration" min="0" max="1800" value="<?= e((string) $draft['design']['splash']['durationMs']) ?>" required></label>
            <label><?= e(m3L('الانتقال', 'Transition')) ?><select name="splash_transition"><option value="fade" <?= $draft['design']['splash']['transition'] === 'fade' ? 'selected' : '' ?>>fade</option><option value="none" <?= $draft['design']['splash']['transition'] === 'none' ? 'selected' : '' ?>>none</option></select></label>
            <label><?= e(m3L('نمط المؤشر', 'Loader style')) ?><select name="loader_style"><option value="orbit" <?= $draft['design']['loader']['style'] === 'orbit' ? 'selected' : '' ?>>orbit</option><option value="static" <?= $draft['design']['loader']['style'] === 'static' ? 'selected' : '' ?>>static</option></select></label>
            <label class="m3-check"><input type="checkbox" name="loader_enabled" value="1" <?= $draft['design']['loader']['enabled'] ? 'checked' : '' ?>> <?= e(m3L('تفعيل تخصيص المؤشر', 'Enable custom loader branding')) ?></label>
            <p class="hint"><?= e(m3L('شاشة البدء قابلة للتخطي دائمًا ولا تنتظر الشبكة.', 'Splash is always skippable and never waits for the network.')) ?></p>
            <button class="quiet"><?= e(m3L('حفظ شاشة البدء والمؤشر', 'Save splash and loader')) ?></button>
          </form>
          <details class="m3-details">
            <summary><?= e(m3L('رموز الخطوط والزوايا والمسافات', 'Typography, radii, spacing and components JSON')) ?></summary>
            <form method="post" class="m3-form">
              <?php controls('m3_design_tokens_save'); ?>
              <label><?= e(m3L('رموز التصميم (JSON)', 'Design tokens (JSON)')) ?><textarea name="tokens_json" rows="12" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['design']['tokens'])) ?></textarea></label>
              <button class="quiet"><?= e(m3L('حفظ الرموز', 'Save tokens')) ?></button>
            </form>
          </details>
          <details class="m3-details">
            <summary><?= e(m3L('مواضع الصور والشعارات', 'Artwork slots JSON')) ?></summary>
            <form method="post" class="m3-form">
              <?php controls('m3_design_artwork_save'); ?>
              <label><?= e(m3L('مواضع الهوية (JSON)', 'Artwork slots (JSON)')) ?><textarea name="artwork_json" rows="10" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['design']['artwork'])) ?></textarea></label>
              <button class="quiet"><?= e(m3L('حفظ مواضع الهوية', 'Save artwork slots')) ?></button>
            </form>
          </details>
        </article>
      </div>

      <article class="m3-card" id="m3-home-editor">
        <h3><?= e(m3L('محرر الرئيسية والاختصارات والبطاقات', 'Home, shortcuts and cards editor')) ?></h3>
        <p class="hint"><?= e(m3L('أعد الترتيب، أخفِ، انسخ الأقسام المسموحة، وعدّل العناوين. الوضع الافتراضي يعيد ترتيب التطبيق الحالي دون تغيير. الوجهات غير المسجلة تُرفض.', 'Reorder, hide, duplicate allowed sections and edit headers. Default mode preserves the current app order. Unregistered destinations are rejected.')) ?></p>
        <form method="post" class="m3-inline">
          <?php controls('m3_home_enable'); ?><button class="quiet" <?= $draft['home']['enabled'] ? 'disabled' : '' ?>><?= e(m3L('تفعيل ترتيب الرئيسية في المسودة', 'Use custom Home order in draft')) ?></button>
        </form>
        <form method="post" class="m3-inline">
          <?php controls('m3_home_disable'); ?><button class="quiet" <?= !$draft['home']['enabled'] ? 'disabled' : '' ?>><?= e(m3L('الرجوع لترتيب التطبيق الافتراضي', 'Restore bundled Home order')) ?></button>
        </form>
        <form method="post" class="m3-inline">
          <?php controls('m3_home_reset'); ?><button class="quiet"><?= e(m3L('إعادة ضبط الرئيسية للافتراضي', 'Reset Home to bundled default')) ?></button>
        </form>
        <p class="hint"><?= e($draft['home']['enabled'] ? m3L('الوضع المخصص مُفعّل في المسودة.', 'Custom Home mode is enabled in the draft.') : m3L('الوضع الافتراضي محفوظ للمقارنة.', 'Bundled Home parity mode is active in the draft.')) ?></p>
        <div class="m3-scroll">
        <table class="m3-table">
          <thead><tr><th><?= e(m3L('القسم', 'Section')) ?></th><th><?= e(m3L('المكوّن', 'Component')) ?></th><th><?= e(m3L('ظاهر', 'Visible')) ?></th><th><?= e(m3L('العنوان', 'Title')) ?></th><th><?= e(m3L('ترتيب', 'Order')) ?></th></tr></thead>
          <tbody>
            <?php foreach ($draft['home']['sections'] as $index => $item): ?>
            <tr>
              <td><code><?= e($item['id']) ?></code></td>
              <td><code><?= e($item['component']) ?></code></td>
              <td><span class="badge <?= $item['visible'] ? 'published' : '' ?>"><?= e($item['visible'] ? m3L('ظاهر', 'Shown') : m3L('مخفي', 'Hidden')) ?></span></td>
              <td>
                <form method="post" class="m3-inline">
                  <?php controls('m3_home_title'); ?><input type="hidden" name="item" value="<?= e($item['id']) ?>">
                  <input name="title_ar" dir="rtl" maxlength="80" placeholder="العنوان" value="<?= e($item['title']['ar']) ?>">
                  <input name="title_en" dir="ltr" maxlength="80" placeholder="Title" value="<?= e($item['title']['en']) ?>">
                  <button class="quiet"><?= e(m3L('حفظ العنوان', 'Save title')) ?></button>
                </form>
              </td>
              <td class="m3-actions">
                <form method="post"><?php controls('m3_home_move'); ?><input type="hidden" name="item" value="<?= e($item['id']) ?>"><input type="hidden" name="direction" value="up"><button class="quiet" aria-label="up" <?= $index === 0 ? 'disabled' : '' ?>>↑</button></form>
                <form method="post"><?php controls('m3_home_move'); ?><input type="hidden" name="item" value="<?= e($item['id']) ?>"><input type="hidden" name="direction" value="down"><button class="quiet" aria-label="down" <?= $index === count($draft['home']['sections']) - 1 ? 'disabled' : '' ?>>↓</button></form>
                <form method="post"><?php controls('m3_home_toggle'); ?><input type="hidden" name="item" value="<?= e($item['id']) ?>"><button class="quiet"><?= e($item['visible'] ? m3L('إخفاء', 'Hide') : m3L('إظهار', 'Show')) ?></button></form>
                <?php if (in_array($item['component'], m3DuplicatableComponents(), true)): ?>
                <form method="post"><?php controls('m3_home_duplicate'); ?><input type="hidden" name="item" value="<?= e($item['id']) ?>"><button class="quiet"><?= e(m3L('نسخ', 'Duplicate')) ?></button></form>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <details class="m3-details" open>
          <summary><?= e(m3L('الاختصارات المسجلة', 'Registered shortcuts')) ?></summary>
          <form method="post" class="m3-form">
            <?php controls('m3_home_list_save'); ?><input type="hidden" name="list_kind" value="shortcuts">
            <label><?= e(m3L('قائمة الاختصارات (JSON)', 'Shortcuts list (JSON)')) ?><textarea name="list_json" rows="10" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['home']['shortcuts'])) ?></textarea></label>
            <p class="hint"><?= e(m3L('المسارات المسموحة: ', 'Allowed routes: ') . implode(', ', array_keys(m3RouteRegistry($db)))) ?></p>
            <button class="quiet"><?= e(m3L('حفظ الاختصارات', 'Save shortcuts')) ?></button>
          </form>
        </details>
        <details class="m3-details">
          <summary><?= e(m3L('ترتيب تبويبات التطبيق', 'Bottom tab order')) ?></summary>
          <p class="hint"><?= e(m3L('ترتيب التبويبات المخصص متاح للمعاينة الخاصة فقط في M3. لا يمكن إنشاء إصدار منشور أو تفعيله أو الرجوع إليه بترتيب مخصص قبل M5؛ أعد الترتيب الافتراضي قبل نشر الإصدار.', 'Custom tab order is available for private preview only in M3. A published release cannot be created, activated or rolled back with custom order before M5; restore the bundled order before publishing.')) ?></p>
          <form method="post" class="m3-form">
            <?php controls('m3_home_list_save'); ?><input type="hidden" name="list_kind" value="tabs">
            <label><?= e(m3L('ترتيب التبويبات (JSON لجميع الوجهات الخمس مرة واحدة)', 'Tab order (JSON, all five destinations once)')) ?><textarea name="list_json" rows="4" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['home']['tabs'])) ?></textarea></label>
            <button class="quiet"><?= e(m3L('حفظ ترتيب التبويبات في المسودة', 'Save tab order in draft')) ?></button>
          </form>
        </details>
        <details class="m3-details">
          <summary><?= e(m3L('البطاقات واللافتات', 'Cards and banners')) ?></summary>
          <form method="post" class="m3-form">
            <?php controls('m3_home_list_save'); ?><input type="hidden" name="list_kind" value="cards">
            <label><?= e(m3L('البطاقات (JSON)', 'Cards (JSON)')) ?><textarea name="list_json" rows="10" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['home']['cards'])) ?></textarea></label>
            <button class="quiet"><?= e(m3L('حفظ البطاقات', 'Save cards')) ?></button>
          </form>
        </details>
        <details class="m3-details">
          <summary><?= e(m3L('كل أقسام الرئيسية JSON', 'Full Home sections JSON')) ?></summary>
          <form method="post" class="m3-form">
            <?php controls('m3_home_list_save'); ?><input type="hidden" name="list_kind" value="sections">
            <label><?= e(m3L('الأقسام (JSON)', 'Sections (JSON)')) ?><textarea name="list_json" rows="10" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['home']['sections'])) ?></textarea></label>
            <button class="quiet"><?= e(m3L('حفظ الأقسام', 'Save sections')) ?></button>
          </form>
        </details>
      </article>

      <div class="m3-grid">
        <article class="m3-card">
          <h3><?= e(m3L('الميزات والصيانة والإيقاف الطارئ', 'Features, maintenance and emergency disable')) ?></h3>
          <p class="hint"><?= e(m3L('المفاتيح غير المذكورة تظل مفعّلة. الإيقاف الطارئ يتقدم على الجميع. الصيانة محددة بوقت ونطاق وقناة وجهاز وجيل.', 'Unlisted features stay enabled. Emergency disable wins. Maintenance is scoped by time, target, channel, platform, build and cohort.')) ?></p>
          <form method="post" class="m3-form">
            <?php controls('m3_features_save'); ?>
            <label><?= e(m3L('الميزات (JSON)', 'Features (JSON)')) ?><textarea name="features_json" rows="14" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft['features'])) ?></textarea></label>
            <p class="hint"><?= e(m3L('مفاتيح الميزات: ', 'Feature keys: ') . implode(', ', m3FeatureKeys())) ?></p>
            <button class="quiet"><?= e(m3L('حفظ الميزات', 'Save features')) ?></button>
          </form>
        </article>

        <article class="m3-card">
          <h3><?= e(m3L('سياسة التحديث والتوزيع', 'Update policy and rollout')) ?></h3>
          <form method="post" class="m3-form">
            <?php controls('m3_update_policy_save'); ?>
            <p class="hint"><?= e(m3L('التحديث عبر Google Play فقط للبناء المنشور من المتجر. القيم الافتراضية لا تفرض حدًا.', 'Updates are Play-only for Play builds. Defaults enforce no floor.')) ?></p>
            <input type="hidden" name="play_only" value="1">
            <label><?= e(m3L('أقل بناء مدعوم (versionCode)', 'Minimum supported build (versionCode)')) ?><input type="number" name="min_supported_build" min="0" max="2100000000" value="<?= e((string) $draft['updatePolicy']['minSupportedBuild']) ?>" required></label>
            <label><?= e(m3L('البناء الموصى به', 'Recommended build')) ?><input type="number" name="recommended_build" min="0" max="2100000000" value="<?= e((string) $draft['updatePolicy']['recommendedBuild']) ?>" required></label>
            <label><?= e(m3L('يصبح إلزاميًا من (UTC)', 'Mandatory from (UTC)')) ?><input type="datetime-local" name="mandatory_from" value="<?= e(m3ViewDateInput($draft['updatePolicy']['mandatoryFrom'])) ?>"></label>
            <label><?= e(m3L('ينتهي في (UTC)', 'Expires at (UTC)')) ?><input type="datetime-local" name="expires_at" value="<?= e(m3ViewDateInput($draft['updatePolicy']['expiresAt'])) ?>"></label>
            <label><?= e(m3L('فترة السماح دون اتصال (ساعات)', 'Offline grace (hours)')) ?><input type="number" name="offline_grace_hours" min="0" max="168" value="<?= e((string) $draft['updatePolicy']['offlineGraceHours']) ?>" required></label>
            <button class="quiet"><?= e(m3L('حفظ السياسة', 'Save policy')) ?></button>
          </form>
          <form method="post" class="m3-form">
            <?php controls('m3_rollout_save'); ?>
            <label><?= e(m3L('معرّف الحملة', 'Campaign id')) ?><input name="campaign" dir="ltr" maxlength="64" value="<?= e($draft['rollout']['campaign']) ?>" required></label>
            <label><?= e(m3L('نسبة الأجهزة المحلية (0–100)', 'Local cohort percent (0–100)')) ?><input type="number" name="percent" min="0" max="100" value="<?= e((string) $draft['rollout']['percent']) ?>" required></label>
            <button class="quiet"><?= e(m3L('حفظ التوزيع', 'Save rollout')) ?></button>
          </form>
        </article>
      </div>

      <article class="m3-card">
        <h3><?= e(m3L('بوابات البحث', 'Search gates')) ?></h3>
        <p class="hint"><?= e(m3L('معرّفات المحتوى المخفي أو المسحوب تُستبعد من البحث المباشر والاقتراحات دون حذف أي بيانات محلية.', 'Hidden or withdrawn content ids are excluded from direct search and suggestions without deleting local data.')) ?></p>
        <form method="post" class="m3-form m3-two">
          <?php controls('m3_search_save'); ?>
          <label><?= e(m3L('معرّفات مخفية (سطر لكل معرّف)', 'Hidden ids (one per line)')) ?><textarea name="hidden_ids" rows="5" dir="ltr" spellcheck="false"><?= e(implode("\n", $draft['search']['hiddenIds'])) ?></textarea></label>
          <label><?= e(m3L('معرّفات مسحوبة', 'Withdrawn ids')) ?><textarea name="withdrawn_ids" rows="5" dir="ltr" spellcheck="false"><?= e(implode("\n", $draft['search']['withdrawnIds'])) ?></textarea></label>
          <button class="quiet"><?= e(m3L('حفظ بوابات البحث', 'Save search gates')) ?></button>
        </form>
      </article>

      <article class="m3-card" id="m3-keys">
        <h3><?= e(m3L('مفاتيح التحقق العامة', 'Public verification keys')) ?></h3>
        <p class="hint"><?= e(m3L('يُسجّل المفتاح العام فقط. المفتاح الخاص يُقرأ من مسار البيئة MADAR_M3_SIGNING_KEY ولا يُخزّن في قاعدة البيانات ولا يُعرض.', 'Only public keys are registered. The private key is read from MADAR_M3_SIGNING_KEY and is never stored in the database or shown.')) ?></p>
        <div class="m3-scroll">
        <table class="m3-table">
          <thead><tr><th><?= e(m3L('المعرّف', 'Key id')) ?></th><th><?= e(m3L('الحالة', 'Status')) ?></th><th><?= e(m3L('أُنشئ', 'Created')) ?></th><th><?= e(m3L('متقاعد', 'Retired')) ?></th><th></th></tr></thead>
          <tbody>
            <?php foreach ($keys as $key): ?>
            <tr>
              <td><code><?= e($key['key_id']) ?></code></td>
              <td><span class="badge <?= $key['status'] === 'active' ? 'published' : ($key['status'] === 'revoked' ? 'warn' : '') ?>"><?= e($key['status']) ?></span></td>
              <td><?= e(m3ViewTime((int) $key['created_at'])) ?></td>
              <td><?= e(m3ViewTime($key['retired_at'] !== null ? (int) $key['retired_at'] : null)) ?></td>
              <td class="m3-actions">
                <?php if ($key['status'] === 'retired'): ?>
                <form method="post"><?php controls('m3_key_status'); ?><input type="hidden" name="key_id" value="<?= e($key['key_id']) ?>"><input type="hidden" name="status" value="active"><button class="quiet"><?= e(m3L('تنشيط', 'Activate')) ?></button></form>
                <?php endif; ?>
                <?php if ($key['status'] !== 'revoked'): ?>
                <form method="post"><?php controls('m3_key_status'); ?><input type="hidden" name="key_id" value="<?= e($key['key_id']) ?>"><input type="hidden" name="status" value="revoked"><button class="quiet danger"><?= e(m3L('إبطال نهائي', 'Revoke')) ?></button></form>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <details class="m3-details">
          <summary><?= e(m3L('تسجيل مفتاح عام', 'Register public key')) ?></summary>
          <form method="post" class="m3-form">
            <?php controls('m3_key_register'); ?>
            <label><?= e(m3L('معرّف المفتاح', 'Key id')) ?><input name="key_id" dir="ltr" pattern="[A-Za-z0-9._-]{3,64}" required></label>
            <label><?= e(m3L('المفتاح العام PEM', 'Public key PEM')) ?><textarea name="public_pem" dir="ltr" rows="6" spellcheck="false" placeholder="-----BEGIN PUBLIC KEY-----" required></textarea></label>
            <label><?= e(m3L('ملاحظة', 'Note')) ?><input name="note" maxlength="160"></label>
            <button class="quiet"><?= e(m3L('تسجيل المفتاح', 'Register key')) ?></button>
          </form>
        </details>
        <details class="m3-details">
          <summary><?= e(m3L('تدوير المفتاح', 'Rotate key')) ?></summary>
          <form method="post" class="m3-form">
            <?php controls('m3_key_rotate'); ?>
            <label><?= e(m3L('المفتاح القديم', 'Old key')) ?><select name="old_key_id"><?php foreach ($keys as $key): if ($key['status'] !== 'revoked'): ?><option value="<?= e($key['key_id']) ?>"><?= e($key['key_id']) ?> (<?= e($key['status']) ?>)</option><?php endif; endforeach; ?></select></label>
            <label><?= e(m3L('معرّف المفتاح الجديد', 'New key id')) ?><input name="new_key_id" dir="ltr" pattern="[A-Za-z0-9._-]{3,64}" required></label>
            <label><?= e(m3L('المفتاح العام الجديد PEM', 'New public key PEM')) ?><textarea name="public_pem" dir="ltr" rows="6" spellcheck="false" required></textarea></label>
            <button class="quiet"><?= e(m3L('تدوير', 'Rotate')) ?></button>
          </form>
        </details>
      </article>

      <article class="m3-card" id="m3-releases">
        <h3><?= e(m3L('الإصدارات الموقّعة', 'Signed releases')) ?></h3>
        <p class="hint"><?= e(m3L('الإنشاء ينشئ جيلًا موقّعًا مرحليًا فقط. التفعيل يغير مؤشر المنشور ذريًا. الرجوع ينشئ جيلًا أعلى جديدًا ويعيد التحقق من الحقوق والأصول المسحوبة.', 'Create stages a signed generation only. Activation atomically moves the published pointer. Rollback creates a fresh higher generation and revalidates rights and withdrawn assets.')) ?></p>
        <?php if (!$signingConfigured): ?><p class="alert warn"><?= e(m3L('مفتاح التوقيع غير مُهيأ؛ يمكن تجهيز المسودة لكن لا يمكن إنشاء إصدار موقّع.', 'Signing key is not configured; drafts work but signed release creation is blocked.')) ?></p><?php endif; ?>
        <form method="post" class="m3-form m3-two">
          <?php controls('m3_release_create'); ?>
          <label><?= e(m3L('القناة', 'Channel')) ?><select name="channel"><?php foreach (M3_RELEASE_CHANNELS as $channel): ?><option value="<?= e($channel) ?>" <?= $channel === 'play' ? 'selected' : '' ?>><?= e($channel) ?></option><?php endforeach; ?></select></label>
          <label><?= e(m3L('المنصة', 'Platform')) ?><select name="platform"><?php foreach (M3_RELEASE_PLATFORMS as $platform): ?><option value="<?= e($platform) ?>"><?= e($platform) ?></option><?php endforeach; ?></select></label>
          <label><?= e(m3L('أقل بناء تطبيق', 'Minimum app build')) ?><input type="number" name="min_build" min="0" max="2100000000" value="0"></label>
          <label><?= e(m3L('أعلى بناء (اختياري)', 'Maximum app build (optional)')) ?><input type="number" name="max_build" min="0" max="2100000000"></label>
          <label><?= e(m3L('السبب', 'Reason')) ?><input name="reason" maxlength="240"></label>
          <button class="quiet" <?= $signingConfigured ? '' : 'disabled' ?>><?= e(m3L('إنشاء إصدار موقّع مرحلي', 'Stage signed release')) ?></button>
        </form>
        <div class="m3-scroll">
        <table class="m3-table">
          <thead><tr><th><?= e(m3L('الجيل', 'Gen')) ?></th><th><?= e(m3L('القناة/المنصة', 'Channel/platform')) ?></th><th><?= e(m3L('البناء', 'Build')) ?></th><th><?= e(m3L('المفتاح', 'Key')) ?></th><th><?= e(m3L('البصمات', 'Digests')) ?></th><th><?= e(m3L('الحالة', 'Status')) ?></th><th></th></tr></thead>
          <tbody>
            <?php foreach ($releases as $release): ?>
            <tr>
              <td><b><?= e((string) $release['generation']) ?></b><?php if (isset($twins[$release['generation']])): ?><br><small><?= e(m3L('ومعه حملات للنسخ الجديدة: ', 'with campaigns for newer builds: ') . implode(' + ', $twins[$release['generation']])) ?></small><?php endif; ?><?php if ($release['based_on_generation'] !== null): ?><br><small><?= e(m3L('رجوع من ', 'from ') . $release['based_on_generation']) ?></small><?php endif; ?></td>
              <td><?= e($release['channel']) ?> / <?= e($release['platform']) ?><br><small><?= e($release['renderer']) ?></small></td>
              <td><?= e((string) $release['min_app_build']) ?><?= $release['max_app_build'] !== null ? ' – ' . e((string) $release['max_app_build']) : '+' ?></td>
              <td><code><?= e($release['key_id']) ?></code></td>
              <td><small>payload <code><?= e(substr((string) $release['payload_sha256'], 0, 12)) ?></code><br>manifest <code><?= e(substr((string) $release['manifest_sha256'], 0, 12)) ?></code></small></td>
              <td><span class="badge <?= $release['status'] === 'published' ? 'published' : ($release['status'] === 'revoked' ? 'warn' : '') ?>"><?= e($release['status']) ?></span><br><small><?= e(m3ViewTime((int) $release['created_at'])) ?></small><?php if ($release['status'] === 'published'): foreach (m3DeltaList($db, (int) $release['generation']) as $d): ?><br><small><?= e(m3L('من الجيل ', 'From gen ') . $d['base'] . ': ' . number_format($d['bytes'] / 1024, 1) . m3L(' ك.ب بدل ', ' KB instead of ') . number_format($d['full'] / 1024, 1)) ?></small><?php endforeach; endif; ?></td>
              <td class="m3-actions">
                <?php if ($release['status'] === 'staged'): ?>
                <form method="post"><?php controls('m3_release_activate'); ?><input type="hidden" name="generation" value="<?= e((string) $release['generation']) ?>"><button class="quiet"><?= e(m3L('تفعيل', 'Activate')) ?></button></form>
                <?php endif; ?>
                <?php if (in_array($release['status'], ['published', 'superseded'], true)): ?>
                <form method="post"><?php controls('m3_release_rollback'); ?><input type="hidden" name="generation" value="<?= e((string) $release['generation']) ?>"><button class="quiet"><?= e(m3L('رجوع بجيل أعلى', 'Rollback higher')) ?></button></form>
                <?php endif; ?>
                <?php if ($release['status'] !== 'revoked'): ?>
                <form method="post"><?php controls('m3_release_revoke'); ?><input type="hidden" name="generation" value="<?= e((string) $release['generation']) ?>"><button class="quiet danger"><?= e(m3L('سحب', 'Revoke')) ?></button></form>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
            <?php if ($releases === []): ?><tr><td colspan="7"><?= e(m3L('لا توجد إصدارات بعد.', 'No releases yet.')) ?></td></tr><?php endif; ?>
          </tbody>
        </table>
        </div>
        <form method="post" class="m3-inline">
          <?php controls('m3_preview_create'); ?><button class="quiet"><?= e(m3L('إنشاء معاينة خاصة للمسودة الحالية', 'Create private preview of current draft')) ?></button>
        </form>
        <p class="hint"><?= e(m3L('تغذية الإصدارات الموقّعة: ', 'Signed release feed: ')) ?><code dir="ltr">?feed=m3-config&amp;channel=play&amp;platform=android&amp;renderer=flutter&amp;build=3&amp;schema=1</code></p>
        <details class="m3-details">
          <summary><?= e(m3L('سحب أصل من الاستخدام', 'Withdraw an artwork asset')) ?></summary>
          <form method="post" class="m3-form">
            <?php controls('m3_asset_withdraw'); ?>
            <label><?= e(m3L('مفتاح الأصل (bundled:... أو url:... أو sha:...)', 'Asset key (bundled:..., url:... or sha:...)')) ?><input name="asset_key" dir="ltr" maxlength="600" required></label>
            <label><?= e(m3L('ملاحظة', 'Note')) ?><input name="note" maxlength="200"></label>
            <button class="quiet danger"><?= e(m3L('سحب الأصل', 'Withdraw asset')) ?></button>
          </form>
        </details>
      </article>

      <details class="m3-details">
        <summary><?= e(m3L('كل مسودة التكوين JSON (للمراجعة والاستيراد)', 'Full configuration draft JSON (review/import)')) ?></summary>
        <form method="post" class="m3-form">
          <?php controls('m3_draft_save'); ?>
          <input type="hidden" name="revision" value="<?= e((string) $draftRevision) ?>">
          <label><?= e(m3L('المسودة', 'Draft')) ?><textarea name="draft_json" rows="18" dir="ltr" spellcheck="false"><?= e(m3ViewJson($draft)) ?></textarea></label>
          <label><?= e(m3L('السبب', 'Reason')) ?><input name="reason" maxlength="200"></label>
          <button class="quiet"><?= e(m3L('حفظ المسودة', 'Save draft')) ?></button>
        </form>
      </details>
    </section>
    <?php
}
