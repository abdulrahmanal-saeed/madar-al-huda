<?php
declare(strict_types=1);

/* M2 editing workspace view, including per-tab/server recovery comparison and explicit controls (M2-R03-01). */

function m2WorkspaceView(PDO $db, array $user, int $revision, array $viewData = []): void
{
    $articles = m2WorkspaceList($db);
    $edit = is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '';
    $state = $edit !== '' ? m2WorkspaceState($db, $edit) : null;
    $canSave = m2Can($user, 'm2_workspace_save', 'workspace');
    $canAutosave = m2Can($user, 'm2_workspace_autosave', 'workspace');
    $canDiscard = m2Can($user, 'm2_workspace_recovery_discard', 'workspace');
    $recoveries = [];
    $selectedRecovery = null;
    if ($state !== null && $canAutosave) {
        $recoveries = m2WorkspaceRecoveries($db, $user, $edit, $state);
        if (($_GET['recover'] ?? '') === '1') {
            $wanted = is_string($_GET['recover_draft'] ?? null) ? $_GET['recover_draft'] : '';
            foreach ($recoveries as $candidate) {
                if ($wanted !== '' && $candidate['draftId'] === $wanted) { $selectedRecovery = $candidate; break; }
            }
        }
    }
    $revisions = $state !== null ? m2WorkspaceRevisions($db, $edit, 20) : [];
    $savedDraft = '';
    if (isset($_SESSION['m2_saved_recovery']) && is_array($_SESSION['m2_saved_recovery'])) {
        $savedMarker = $_SESSION['m2_saved_recovery'];
        if (($savedMarker['actor'] ?? '') === m2Actor($user) && ($savedMarker['record'] ?? '') === $edit) {
            $savedDraft = (string) ($savedMarker['draftId'] ?? '');
            unset($_SESSION['m2_saved_recovery']);
        }
    }
    ?>
    <section class="panel">
      <h2><?= e(m2L('مساحة التحرير الموحدة — مسودات فقط', 'Unified editing workspace — draft only')) ?></h2>
      <p><?= e(m2L('محرر ثنائي اللغة مع حفظ تلقائي قابل للاسترداد، مقارنة إصدارات، تراجع، وكشف تعارض المراجعات. الحفظ هنا يعدّل مسودة المكتبة فقط ولا ينشر.', 'Bilingual editor with recoverable autosave, revision compare, undo and stale-write conflict detection. Saving changes the library draft only and never publishes.')) ?></p>
      <p><?= e(m2L('مقالات المسودة', 'Draft articles')) ?>: <?= e(m2Number((string) count($articles))) ?></p>
    </section>
    <div class="m2-workspace-grid">
      <section class="panel">
        <h2><?= e(m2L('المقالات', 'Articles')) ?></h2>
        <?php foreach ($articles as $article): ?>
          <div class="row">
            <span class="section-name"><strong><?= e(($GLOBALS['adminLang'] ?? 'ar') === 'en' ? ($article['title']['en'] ?? '') : ($article['title']['ar'] ?? $article['id'])) ?></strong><br><bdi><?= e($article['id']) ?></bdi></span>
            <span class="badge <?= $article['published'] ? 'published' : 'warn' ?>"><?= e($article['published'] ? m2L('منشور مطابق', 'published') : m2L('مسودة/تغيير', 'draft')) ?></span>
            <?php if ($article['missingRequired'] !== []): ?><span class="badge warn" title="<?= e(implode(' · ', $article['missingRequired'])) ?>"><?= e(m2L('يلزم استكمال', 'incomplete')) ?></span><?php endif; ?>
            <a class="button quiet" href="./?section=workspace&amp;edit=<?= e($article['id']) ?>"><?= e(m2L('فتح', 'Open')) ?></a>
          </div>
        <?php endforeach; ?>
        <?php if ($articles === []): ?><p class="empty-state"><?= e(m2L('لا مقالات في المسودة الحالية.', 'No articles in the current draft.')) ?></p><?php endif; ?>
      </section>
      <div>
        <?php if ($state !== null): $current = $state['record']; $cats = $state['categories']; ?>
        <section class="panel m2-editor-panel">
          <h2><?= e(m2L('تحرير المقال', 'Edit article')) ?> · <bdi><?= e($edit) ?></bdi></h2>
          <p class="hint"><?= e(m2L('مراجعة المكتبة', 'Library revision')) ?>: <bdi><?= e((string) $state['libraryRevision']) ?></bdi> · <?= e(m2L('بصمة المقال', 'Article hash')) ?>: <bdi><?= e(substr($state['hash'], 0, 12)) ?>…</bdi> · <?= e($state['published'] ? m2L('مطابق للمنشور', 'matches published') : m2L('غير منشور', 'not published')) ?></p>
          <?php if ($selectedRecovery !== null): ?>
            <div class="alert <?= $selectedRecovery['stale'] ? 'warn' : '' ?>" role="alert">
              <?= e(m2L('أُدرجت قيم نسخة الاستعادة المختارة في النموذج للمراجعة فقط؛ لم تُحفظ بعد.', 'Selected recovery values were loaded into the form for review only; nothing is saved yet.')) ?>
              <?php if ($selectedRecovery['stale']): ?><strong><?= e(m2L('تحذير: هذه النسخة مبنية على مراجعة أقدم من الحالية. راجع الفروق ثم احفظ فقط بعد تأكيدك الصريح.', 'Warning: this copy is based on an older revision. Review the differences and save only after explicit confirmation.')) ?></strong><?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if (!$canAutosave): ?><p class="alert warn" role="status"><?= e(m2L('لا تسمح صلاحياتك الحالية بعرض أو استرداد نسخ الحفظ التلقائي.', 'Your current permissions do not allow listing or recovering autosave copies.')) ?></p><?php endif; ?>
          <?php $use = $selectedRecovery !== null ? m2WorkspaceRecoveryBody($selectedRecovery['body'], $current) : $current; ?>
          <form method="post" class="m2-editor" data-m2-autosave data-m2-lang="<?= e(m2CurrentAdminLang()) ?>" data-m2-record="<?= e($edit) ?>" data-m2-user="<?= e(m2Actor($user)) ?>" data-m2-revision="<?= e((string) $state['libraryRevision']) ?>" data-m2-hash="<?= e($state['hash']) ?>" data-m2-privacy="editable-draft-fields-only" data-m2-saved-draft="<?= e($savedDraft) ?>">
            <?php controls('m2_workspace_save', $state['libraryRevision']); ?>
            <input type="hidden" name="id" value="<?= e($edit) ?>">
            <input type="hidden" name="base_hash" value="<?= e($state['hash']) ?>">
            <input type="hidden" name="revision" value="<?= e((string) $state['libraryRevision']) ?>">
            <input type="hidden" name="draft_id" value="">
            <label><?= e(m2L('التصنيف', 'Category')) ?><select name="categoryId"><option value=""><?= e(m2L('بدون تصنيف', 'No category')) ?></option>
              <?php foreach ($cats as $cat): $catTitle = m2CurrentAdminLang() === 'en' ? ($cat['title']['en'] ?? $cat['id']) : ($cat['title']['ar'] ?? $cat['id']); ?><option value="<?= e($cat['id']) ?>" <?= ($use['categoryId'] ?? null) === $cat['id'] ? 'selected' : '' ?>><?= e($catTitle) ?></option><?php endforeach; ?>
            </select></label>
            <div class="m2-field-pair">
              <label><?= e(m2L('العنوان بالعربية', 'Title AR')) ?><input name="title[ar]" dir="rtl" required value="<?= e($use['title']['ar'] ?? '') ?>"></label>
              <label><?= e(m2L('العنوان بالإنجليزية', 'Title EN')) ?><input name="title[en]" dir="ltr" required value="<?= e($use['title']['en'] ?? '') ?>"></label>
            </div>
            <div class="m2-field-pair">
              <label><?= e(m2L('الوصف بالعربية', 'Description AR')) ?><textarea name="description[ar]" dir="rtl" rows="2"><?= e($use['description']['ar'] ?? '') ?></textarea></label>
              <label><?= e(m2L('الوصف بالإنجليزية', 'Description EN')) ?><textarea name="description[en]" dir="ltr" rows="2"><?= e($use['description']['en'] ?? '') ?></textarea></label>
            </div>
            <div class="m2-field-pair">
              <label><?= e(m2L('النص بالعربية', 'Body AR')) ?><textarea name="body[ar]" dir="rtl" rows="10"><?= e($use['body']['ar'] ?? '') ?></textarea></label>
              <label><?= e(m2L('النص بالإنجليزية', 'Body EN')) ?><textarea name="body[en]" dir="ltr" rows="10"><?= e($use['body']['en'] ?? '') ?></textarea></label>
            </div>
            <div class="m2-field-pair">
              <label><?= e(m2L('المراجع بالعربية', 'References AR')) ?><textarea name="references[ar]" dir="rtl" rows="3"><?= e($use['references']['ar'] ?? '') ?></textarea></label>
              <label><?= e(m2L('المراجع بالإنجليزية', 'References EN')) ?><textarea name="references[en]" dir="ltr" rows="3"><?= e($use['references']['en'] ?? '') ?></textarea></label>
            </div>
            <div class="m2-field-pair">
              <label><?= e(m2L('وسوم العربية (سطر لكل وسم)', 'Tags AR (one per line)')) ?><textarea name="tags_ar" dir="rtl" rows="2"><?= e(implode("\n", $use['tags']['ar'] ?? [])) ?></textarea></label>
              <label><?= e(m2L('وسوم الإنجليزية', 'Tags EN')) ?><textarea name="tags_en" dir="ltr" rows="2"><?= e(implode("\n", $use['tags']['en'] ?? [])) ?></textarea></label>
            </div>
            <label><?= e(m2L('المقالات المرتبطة (مفصولة بفاصلة)', 'Related article IDs')) ?><input name="related_ids" dir="ltr" value="<?= e(implode(', ', $use['relatedIds'] ?? [])) ?>"></label>
            <div class="m2-field-pair">
              <label><?= e(m2L('رابط المصدر HTTPS', 'Source HTTPS URL')) ?><input name="source" dir="ltr" value="<?= e($use['source'] ?? '') ?>"></label>
              <label><?= e(m2L('رابط الغلاف HTTPS', 'Cover HTTPS URL')) ?><input name="coverImage" dir="ltr" value="<?= e($use['coverImage'] ?? '') ?>"></label>
            </div>
            <div class="m2-field-pair">
              <label><?= e(m2L('الترتيب', 'Order')) ?><input type="number" name="order" min="0" value="<?= e((string) ($use['order'] ?? 0)) ?>"></label>
              <label class="check"><input type="hidden" name="featured_present" value="1"><input type="checkbox" name="featured" value="1" <?= !empty($use['featured']) ? 'checked' : '' ?>><?= e(m2L('مقال مميز', 'Featured')) ?></label>
            </div>
            <label class="check"><input type="checkbox" data-m2-autosave-toggle checked> <?= e(m2L('تفعيل الحفظ التلقائي في المسودة', 'Enable draft autosave')) ?></label>
            <p class="hint"><?= e(m2L('سياسة النسخة المحلية: تُحفظ حقول المسودة القابلة للتحرير فقط، بمفتاح منفصل لكل مستخدم/مقال/مراجعة/جلسة تبويب، ولا تُستعاد الحقول المخفية أو بيانات المراجعة أو الأمان من المتصفح. لا تُشارك النسخة عبر الأجهزة ولا تُحذف نسخ التبويبات الأخرى تلقائيًا؛ يمكنك مقارنتها ثم استردادها أو تجاهلها صراحة.', 'Local draft privacy: only editable draft fields are stored, keyed per user/article/revision/tab session; hidden, security or review fields are never restored from the browser. The copy stays on this device and other tabs\' copies are not auto-deleted; compare, recover or discard explicitly.')) ?></p>
            <div class="m2-local-recovery" data-m2-local-recovery hidden></div>
            <div class="row"><button class="primary" <?= $canSave ? '' : 'disabled' ?>><?= e(m2L('حفظ في مسودة المكتبة', 'Save to library draft')) ?></button>
              <span class="hint" role="status" data-m2-autosave-status><?= e(m2L('الحفظ التلقائي جاهز.', 'Autosave ready.')) ?></span>
              <?php if (!$canSave): ?><span class="badge warn"><?= e(m2L('غير مصرّح بالحفظ', 'Not allowed to save')) ?></span><?php endif; ?>
            </div>
          </form>
          <div class="m2-preview-card"><strong><?= e(m2L('معاينة العنوان', 'Title preview')) ?>:</strong> <?= e($use['title']['ar'] ?? '') ?> · <?= e($use['title']['en'] ?? '') ?></div>
        </section>
        <?php if ($recoveries !== []): ?>
        <section class="panel m2-recovery-panel">
          <h2><?= e(m2L('نسخ الاستعادة المحفوظة على الخادم', 'Server recovery copies')) ?> (<?= e(m2Number((string) count($recoveries))) ?>)</h2>
          <p class="hint"><?= e(m2L('كل تبويب/جلسة تحرير تحفظ نسختها بشكل منفصل. النسخة المبنية على مراجعة أحدث محفوظة ولا تستبدلها طلبات قديمة؛ قارن ثم اختر الاسترداد أو التجاهل صراحة.', 'Each editing tab/session keeps its own copy. A newer-base copy is protected from older requests; compare and explicitly recover or discard it.')) ?></p>
          <div class="m2-recovery-list">
          <?php foreach ($recoveries as $rec): $diff = m2FieldDiff($current, $rec['body']); $recHash = substr(hash('sha256', $rec['draftId']), 0, 10); ?>
            <article class="m2-recovery-card <?= $rec['stale'] ? 'warn' : '' ?>">
              <header>
                <strong><?= e(m2L('جلسة/تبويب', 'Session/tab')) ?> <bdi><?= e($recHash) ?></bdi></strong>
                <span class="badge"><?= e(m2L('أساس', 'base')) ?> r<bdi><?= e((string) $rec['baseRevision']) ?></bdi></span>
                <span class="badge <?= $rec['stale'] ? 'warn' : 'published' ?>"><?= e($rec['stale'] ? m2L('متعارضة/قديمة الأساس', 'stale base') : m2L('أساس مطابق حاليًا', 'current base')) ?></span>
                <small><?= e(m2ViewDate($rec['updatedAt'])) ?><?php if ($rec['clientGeneration'] > 0): ?> · <?= e(m2L('جيل', 'gen')) ?> <bdi><?= e((string) $rec['clientGeneration']) ?></bdi><?php endif; ?></small>
              </header>
              <?php if ($rec['stale']): ?><p class="alert warn" role="alert"><?= e(m2L('تعارض: الأساس مختلف عن المقال الحالي. لن تُستبدل المسودة تلقائيًا؛ الاسترداد هنا يعرض القيم فقط للمراجعة.', 'Conflict: base differs from the current article. Nothing overwrites automatically; recovery only loads values for review.')) ?></p><?php endif; ?>
              <details class="m2-conflict">
                <summary><?= e(m2L('مقارنة مع المقال الحالي', 'Compare with current article')) ?> (<?= e(m2Number((string) count($diff))) ?>)</summary>
                <?php foreach ($diff as $field => $change): ?><p><strong><?= e($field) ?></strong>: <del><?= e(is_scalar($change['before']) ? (string) $change['before'] : json_encode($change['before'], JSON_UNESCAPED_UNICODE)) ?></del> → <ins><?= e(is_scalar($change['after']) ? (string) $change['after'] : json_encode($change['after'], JSON_UNESCAPED_UNICODE)) ?></ins></p><?php endforeach; ?>
                <?php if ($diff === []): ?><p><?= e(m2L('لا فروق في الحقول المدعومة.', 'No differences in supported fields.')) ?></p><?php endif; ?>
              </details>
              <div class="m2-recovery-actions">
                <?php if ($canSave): ?><a class="button quiet" href="./?section=workspace&amp;edit=<?= e(rawurlencode($edit)) ?>&amp;recover=1&amp;recover_draft=<?= e(rawurlencode($rec['draftId'])) ?>"><?= e(m2L('استرداد هذه النسخة للمراجعة', 'Recover this copy for review')) ?></a><?php endif; ?>
                <?php if ($canDiscard): ?>
                <form method="post" class="inline"><?php controls('m2_workspace_recovery_discard', $revision); ?><input type="hidden" name="id" value="<?= e($edit) ?>"><input type="hidden" name="draft_id" value="<?= e($rec['draftId']) ?>">
                  <label class="check"><input type="checkbox" name="confirm" value="yes" required> <?= e(m2L('أؤكد تجاهل هذه النسخة صراحة.', 'I explicitly confirm discarding this copy.')) ?></label>
                  <button class="quiet danger"><?= e(m2L('تجاهل النسخة', 'Discard copy')) ?></button></form>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>
        <section class="panel">
          <h2><?= e(m2L('الإصدارات والمقارنة والتراجع', 'Revisions, compare and undo')) ?></h2>
          <?php if ($revisions === []): ?><p class="empty-state"><?= e(m2L('لا إصدارات محفوظة من مساحة التحرير بعد.', 'No workspace revisions yet.')) ?></p><?php endif; ?>
          <?php foreach (array_slice($revisions, 0, 10) as $rev): ?>
            <details class="m2-revision">
              <summary>v<?= e((string) $rev['revision']) ?> · <?= e(m2ViewDate($rev['at'])) ?> · <?= e($rev['reason'] ?: m2L('حفظ', 'save')) ?></summary>
              <?php $diff = m2FieldDiff($current, $rev['body']); ?>
              <?php foreach ($diff as $field => $change): ?><p><strong><?= e($field) ?></strong>: <del><?= e(is_scalar($change['before']) ? (string) $change['before'] : json_encode($change['before'], JSON_UNESCAPED_UNICODE)) ?></del> → <ins><?= e(is_scalar($change['after']) ? (string) $change['after'] : json_encode($change['after'], JSON_UNESCAPED_UNICODE)) ?></ins></p><?php endforeach; ?>
              <?php if ($diff === []): ?><p><?= e(m2L('مطابق للحالي.', 'Identical to current.')) ?></p><?php endif; ?>
              <?php if (m2Can($user, 'm2_workspace_undo', 'workspace')): ?>
                <form method="post"><?php controls('m2_workspace_undo', $revision); ?><input type="hidden" name="id" value="<?= e($edit) ?>"><input type="hidden" name="history_id" value="<?= e((string) $rev['id']) ?>"><input type="hidden" name="revision" value="<?= e((string) $revision) ?>"><button class="quiet"><?= e(m2L('استعادة هذه النسخة كمسودة', 'Restore this revision as draft')) ?></button></form>
              <?php endif; ?>
            </details>
          <?php endforeach; ?>
        </section>
        <?php elseif ($edit !== ''): ?><section class="panel"><p class="empty-state"><?= e(m2L('المقال غير موجود في مسودة المكتبة.', 'Article not found in library draft.')) ?></p></section><?php endif; ?>
      </div>
    </div>
    <?php
}
